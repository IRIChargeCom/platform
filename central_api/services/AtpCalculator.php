<?php
/**
 * Pure Available-To-Promise (ATP) calculator across Pachin warehouses.
 *
 * Enforces per-warehouse zero-clamping BEFORE summing so negative balances
 * in one warehouse (e.g. WH2 Pezhvak) never hide physical stock in another
 * warehouse (e.g. WH1 Vianza), and never leak negative stock to online channels.
 */
class AtpCalculator
{
    public const WAREHOUSE_VIANZA = 1;
    public const WAREHOUSE_PANDA = 1;
    public const WAREHOUSE_PEZHVAK = 2;
    public const WAREHOUSE_VIANZA_SECONDARY = 3;

    /**
     * Calculate clamped ATP using the exact Phase-1 formula:
     *   wh1_avail = max(0, wh1_on_hand - wh1_reserved)
     *   wh2_avail = max(0, wh2_on_hand - wh2_reserved)
     *   wh2_safe  = max(0, wh2_avail - pezhvak_safety_buffer)
     *   online_atp = wh1_avail + wh2_safe
     *
     * Signed raw balances (wh1_raw, wh2_raw) are preserved untouched for audit.
     *
     * @param int $wh1OnHand
     * @param int $wh2OnHand
     * @param int $wh1Reserved
     * @param int $wh2Reserved
     * @param int $pezhvakSafetyBuffer
     * @param int $extraAllowedAvail Optional non-negative availability from other allowed warehouses (e.g. WH3)
     * @return array{
     *   online_atp:int,
     *   wh1_raw:int,
     *   wh2_raw:int,
     *   wh1_avail:int,
     *   wh2_avail:int,
     *   wh2_safe:int,
     *   pezhvak_safety_buffer:int
     * }
     */
    public static function calculate(
        int $wh1OnHand,
        int $wh2OnHand,
        int $wh1Reserved = 0,
        int $wh2Reserved = 0,
        int $pezhvakSafetyBuffer = 0,
        int $extraAllowedAvail = 0
    ): array {
        $buffer = max(0, $pezhvakSafetyBuffer);
        $wh1Avail = max(0, $wh1OnHand - max(0, $wh1Reserved));
        $wh2Avail = max(0, $wh2OnHand - max(0, $wh2Reserved));
        $wh2Safe = max(0, $wh2Avail - $buffer);
        $onlineAtp = $wh1Avail + $wh2Safe + max(0, $extraAllowedAvail);

        return [
            'online_atp' => $onlineAtp,
            'wh1_raw' => $wh1OnHand,
            'wh2_raw' => $wh2OnHand,
            'wh1_avail' => $wh1Avail,
            'wh2_avail' => $wh2Avail,
            'wh2_safe' => $wh2Safe,
            'pezhvak_safety_buffer' => $buffer,
        ];
    }

    /**
     * Calculate ATP from inventory rows returned by InventoryRepository::getInventoryBySku()
     * or decoded from the `variants.php` `inventory` JSON array.
     *
     * @param array      $inventoryRows     Each row contains warehouse_id and quantity.
     * @param int|null   $pezhvakSafetyBuffer Null reads configured setting.
     * @param int        $wh1Reserved
     * @param int        $wh2Reserved
     * @param array|null $allowedWarehouses Null reads ALLOWED_WOO_WAREHOUSES or defaults to [1, 2, 3].
     * @return array
     */
    public static function calculateFromInventoryRows(
        array $inventoryRows,
        ?int $pezhvakSafetyBuffer = null,
        int $wh1Reserved = 0,
        int $wh2Reserved = 0,
        ?array $allowedWarehouses = null
    ): array {
        $allowed = $allowedWarehouses;
        if ($allowed === null) {
            $allowed = defined('ALLOWED_WOO_WAREHOUSES') ? (array) ALLOWED_WOO_WAREHOUSES : [1, 2, 3];
        }
        $allowedMap = [];
        foreach ($allowed as $wid) {
            $allowedMap[(int) $wid] = true;
        }

        $wh1Raw = 0;
        $wh2Raw = 0;
        $extraAvail = 0;

        foreach ($inventoryRows as $row) {
            if (!is_array($row) || !isset($row['warehouse_id'])) {
                continue;
            }
            $wid = (int) $row['warehouse_id'];
            $qty = (int) ($row['quantity'] ?? 0);

            if ($wid === self::WAREHOUSE_VIANZA) {
                $wh1Raw += $qty;
            } elseif ($wid === self::WAREHOUSE_PEZHVAK) {
                $wh2Raw += $qty;
            } elseif (isset($allowedMap[$wid])) {
                $extraAvail += max(0, $qty);
            }
        }

        $effectiveWh1 = isset($allowedMap[self::WAREHOUSE_VIANZA]) ? $wh1Raw : 0;
        $effectiveWh2 = isset($allowedMap[self::WAREHOUSE_PEZHVAK]) ? $wh2Raw : 0;
        $buffer = $pezhvakSafetyBuffer !== null
            ? max(0, $pezhvakSafetyBuffer)
            : self::getConfiguredPezhvakSafetyBuffer();

        $result = self::calculate(
            $effectiveWh1,
            $effectiveWh2,
            $wh1Reserved,
            $wh2Reserved,
            $buffer,
            $extraAvail
        );

        // Always expose true signed raw WH1 & WH2 regardless of allowed-warehouse filter.
        $result['wh1_raw'] = $wh1Raw;
        $result['wh2_raw'] = $wh2Raw;

        return $result;
    }

    /**
     * Calculate clamped ATP across OMS sellable locations:
     * every PHYSICAL_OWN location (W1, W3, W4, ...) is clamped individually via max(0, on_hand - reserved)
     * before summing with clamped W2_safe = max(0, max(0, w2_on_hand - w2_reserved) - safety_buffer).
     * Locations marked is_out_of_orbit = 1 are excluded automatically.
     *
     * @param array $ownLocations Each element: ['code'=>string, 'on_hand'=>int, 'reserved'=>int, 'is_out_of_orbit'?:int|bool]
     */
    public static function calculateForOmsLocations(
        array $ownLocations,
        int $w2OnHand,
        int $w2Reserved = 0,
        ?int $pezhvakSafetyBuffer = null,
        bool $w2OutOfOrbit = false
    ): array {
        $buffer = $pezhvakSafetyBuffer !== null
            ? max(0, $pezhvakSafetyBuffer)
            : self::getConfiguredPezhvakSafetyBuffer();

        $ownTotalAvail = 0;
        $ownBreakdown = [];
        $w1Raw = 0;
        $w1Avail = 0;
        $w3Raw = 0;
        $w3Avail = 0;

        foreach ($ownLocations as $loc) {
            if (!empty($loc['is_out_of_orbit'])) {
                continue;
            }
            $code = (string) ($loc['code'] ?? '');
            $onHand = (int) ($loc['on_hand'] ?? 0);
            $reserved = max(0, (int) ($loc['reserved'] ?? 0));
            $avail = max(0, $onHand - $reserved);
            $ownTotalAvail += $avail;

            $ownBreakdown[$code] = [
                'on_hand' => $onHand,
                'reserved' => $reserved,
                'avail' => $avail,
            ];

            if ($code === 'W1') {
                $w1Raw = $onHand;
                $w1Avail = $avail;
            } elseif ($code === 'W3') {
                $w3Raw = $onHand;
                $w3Avail = $avail;
            }
        }

        $w2Avail = $w2OutOfOrbit ? 0 : max(0, $w2OnHand - max(0, $w2Reserved));
        $w2Safe = $w2OutOfOrbit ? 0 : max(0, $w2Avail - $buffer);
        $onlineAtp = $ownTotalAvail + $w2Safe;

        return [
            'online_atp' => $onlineAtp,
            'own_avail_total' => $ownTotalAvail,
            'own_breakdown' => $ownBreakdown,
            'wh1_raw' => $w1Raw,
            'wh1_avail' => $w1Avail,
            'wh3_raw' => $w3Raw,
            'wh3_avail' => $w3Avail,
            'wh2_raw' => $w2OnHand,
            'wh2_avail' => $w2Avail,
            'wh2_safe' => $w2Safe,
            'pezhvak_safety_buffer' => $buffer,
        ];
    }

    /**
     * Authoritative SnappShop per-vendor desired_stock policy (100% parity with WSC_Stock_Policy).
     */
    public static function computeSnappDesiredStock(
        int $onlineAtp,
        int $apiWarehouseStock,
        array $vendorConfig = []
    ): int {
        $normalizedAtp = max(0, $onlineAtp);
        $warehouseStock = max(0, $apiWarehouseStock);
        $preferFbsDrain = !empty($vendorConfig['prefer_fbs_drain']);
        $lastUnitGuard = !isset($vendorConfig['last_unit_guard_enabled']) || !empty($vendorConfig['last_unit_guard_enabled']);
        $lastUnitThreshold = isset($vendorConfig['last_unit_threshold']) ? max(0, (int) $vendorConfig['last_unit_threshold']) : 1;
        $isPrimaryVendor = !empty($vendorConfig['is_primary']) || !empty($vendorConfig['is_primary_vendor']);

        if ($preferFbsDrain && $warehouseStock > 0) {
            return 0;
        }

        if ($lastUnitGuard && $normalizedAtp <= $lastUnitThreshold && !$isPrimaryVendor) {
            return 0;
        }

        return $normalizedAtp;
    }

    /**
     * Resolve configurable pezhvak_safety_buffer (default 0).
     * Precedence: woo_sync_settings.json -> PEZHVAK_SAFETY_BUFFER constant -> 0.
     */
    public static function getConfiguredPezhvakSafetyBuffer(): int
    {
        $settingsFile = __DIR__ . '/../config/woo_sync_settings.json';
        if (is_file($settingsFile)) {
            $raw = @file_get_contents($settingsFile);
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && array_key_exists('pezhvak_safety_buffer', $decoded)) {
                    return max(0, (int) $decoded['pezhvak_safety_buffer']);
                }
            }
        }

        if (defined('PEZHVAK_SAFETY_BUFFER')) {
            return max(0, (int) PEZHVAK_SAFETY_BUFFER);
        }

        return 0;
    }
}
