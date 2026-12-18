<?php
/**
 * Manages physical and virtual inventory locations (oms_locations).
 */

require_once __DIR__ . '/OmsExceptions.php';

class OmsLocationService
{
    public const CODE_W1 = 'W1';
    public const CODE_W3 = 'W3';
    public const CODE_W2 = 'W2';
    public const CODE_W1_QC = 'W1_QC';
    public const CODE_W1_DAMAGED = 'W1_DAMAGED';

    private const VENDOR_LOCATION_SPECS = [
        'TRANSIT_TO_SNAPP' => ['location_type' => 'TRANSIT_OUT',    'owner_type' => 'VIANZA'],
        'SNAPP_FBS'        => ['location_type' => 'SNAPP_FBS',      'owner_type' => 'VIANZA'],
        'RETURN_TRANSIT'   => ['location_type' => 'RETURN_TRANSIT', 'owner_type' => 'VIANZA'],
        'SNAPP_UNEXPLAINED'=> ['location_type' => 'UNEXPLAINED',    'owner_type' => 'VIANZA'],
        'CLAIM'            => ['location_type' => 'CLAIM',          'owner_type' => 'SNAPP_CLAIM'],
    ];

    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function getByCode(string $code): array
    {
        $stmt = $this->db->prepare("SELECT * FROM oms_locations WHERE code = :code LIMIT 1");
        $stmt->execute([':code' => $code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new OmsNotFoundException("OMS location not found: {$code}", ['code' => $code]);
        }
        return $this->normalizeRow($row);
    }

    public function getById(int $id): array
    {
        $stmt = $this->db->prepare("SELECT * FROM oms_locations WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new OmsNotFoundException("OMS location ID not found: {$id}", ['location_id' => $id]);
        }
        return $this->normalizeRow($row);
    }

    public function getByLegacyWarehouseId(int $legacyWarehouseId): array
    {
        $stmt = $this->db->prepare("SELECT * FROM oms_locations WHERE legacy_warehouse_id = :wid LIMIT 1");
        $stmt->execute([':wid' => $legacyWarehouseId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new OmsNotFoundException("OMS location not mapped for legacy warehouse_id={$legacyWarehouseId}");
        }
        return $this->normalizeRow($row);
    }

    /**
     * Returns sellable locations in dynamic allocation priority order,
     * skipping warehouses marked as is_out_of_orbit = 1 unless explicitly requested.
     */
    public function getSellableLocationsOrdered(bool $includeOutOfOrbit = false): array
    {
        $orbitFilter = (!$includeOutOfOrbit && $this->hasColumn('is_out_of_orbit'))
            ? ' AND is_out_of_orbit = 0 '
            : '';
        $stagingFilter = $this->hasColumn('is_staging') ? ' AND is_staging = 0 ' : '';
        $sellableFilter = $this->hasColumn('is_sellable') ? ' AND is_sellable = 1 ' : '';
        $activeFilter = $this->hasColumn('is_active') ? ' AND is_active = 1 ' : '';
        $stmt = $this->db->query(
            "SELECT * FROM oms_locations
             WHERE is_sellable_online = 1 {$orbitFilter} {$stagingFilter} {$sellableFilter} {$activeFilter}
             ORDER BY allocation_priority ASC, id ASC"
        );
        return array_map([$this, 'normalizeRow'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Returns sellable locations in reverse priority order for partial cancellation release.
     */
    public function getSellableLocationsReverseOrdered(bool $includeOutOfOrbit = false): array
    {
        $orbitFilter = (!$includeOutOfOrbit && $this->hasColumn('is_out_of_orbit'))
            ? ' AND is_out_of_orbit = 0 '
            : '';
        $stagingFilter = $this->hasColumn('is_staging') ? ' AND is_staging = 0 ' : '';
        $sellableFilter = $this->hasColumn('is_sellable') ? ' AND is_sellable = 1 ' : '';
        $activeFilter = $this->hasColumn('is_active') ? ' AND is_active = 1 ' : '';
        $stmt = $this->db->query(
            "SELECT * FROM oms_locations
             WHERE is_sellable_online = 1 {$orbitFilter} {$stagingFilter} {$sellableFilter} {$activeFilter}
             ORDER BY allocation_priority DESC, id DESC"
        );
        return array_map([$this, 'normalizeRow'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function getTopPrioritySellableLocation(): array
    {
        $active = $this->getSellableLocationsOrdered(false);
        if (!empty($active)) {
            return $active[0];
        }
        $allSellable = $this->getSellableLocationsOrdered(true);
        if (!empty($allSellable)) {
            return $allSellable[0];
        }
        return $this->getByCode(self::CODE_W1);
    }

    public function getPhysicalWarehouses(): array
    {
        $hasWarehousesTbl = $this->tableExists('warehouses');
        $whJoin = $hasWarehousesTbl ? "LEFT JOIN warehouses w ON w.id = l.legacy_warehouse_id" : "";
        $whSelect = $hasWarehousesTbl ? ", w.name AS legacy_warehouse_name, w.is_linked_to_accounting" : ", NULL AS legacy_warehouse_name, 0 AS is_linked_to_accounting";
        $sql = "
            SELECT l.* {$whSelect},
                   COALESCE((SELECT COUNT(*) FROM oms_stock_balances b WHERE b.location_id = l.id AND b.on_hand <> 0), 0) AS sku_count,
                   COALESCE((SELECT SUM(b.on_hand) FROM oms_stock_balances b WHERE b.location_id = l.id), 0) AS total_on_hand
            FROM oms_locations l
            {$whJoin}
            WHERE l.location_type IN ('PHYSICAL_OWN', 'PHYSICAL_CONSIGNMENT_IN', 'QUARANTINE', 'DAMAGED')
            ORDER BY l.is_sellable_online DESC, COALESCE(l.allocation_priority, 999) ASC, l.id ASC
        ";
        $rows = $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r = $this->normalizeRow($r);
            $r['legacy_warehouse_name'] = $r['legacy_warehouse_name'] ?? null;
            $r['is_linked_to_accounting'] = (int) ($r['is_linked_to_accounting'] ?? 0);
            $r['sku_count'] = (int) ($r['sku_count'] ?? 0);
            $r['total_on_hand'] = (int) ($r['total_on_hand'] ?? 0);
        }
        return $rows;
    }

    public function updateAllocationPriorities(array $orderedLocationIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $orderedLocationIds), static fn(int $id): bool => $id > 0)));
        if (empty($ids)) {
            throw new OmsValidationException('لیست مرتب‌سازی انبارها نمی‌تواند خالی باشد.');
        }

        return OmsDb::transactional($this->db, function () use ($ids): array {
            $prio = 1;
            $upd = $this->db->prepare(
                "UPDATE oms_locations SET allocation_priority = :p WHERE id = :id AND is_sellable_online = 1"
            );
            foreach ($ids as $locId) {
                $upd->execute([':p' => $prio++, ':id' => $locId]);
            }
            // Assign remaining sellable warehouses after explicit list
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $remStmt = $this->db->prepare(
                "SELECT id FROM oms_locations WHERE is_sellable_online = 1 AND id NOT IN ({$ph}) ORDER BY allocation_priority ASC, id ASC"
            );
            $remStmt->execute($ids);
            foreach ($remStmt->fetchAll(PDO::FETCH_COLUMN) as $remId) {
                $upd->execute([':p' => $prio++, ':id' => (int) $remId]);
            }
            return $this->getPhysicalWarehouses();
        });
    }

    public function setOutOfOrbit(int $locationId, bool $outOfOrbit): array
    {
        if (!$this->hasColumn('is_out_of_orbit')) {
            throw new OmsDomainException('ستون is_out_of_orbit در جدول oms_locations یافت نشد. ابتدا مایگریشن ۰۱۷ را اجرا کنید.', 500, 'MIGRATION_REQUIRED');
        }
        $loc = $this->getById($locationId);
        if ((int) $loc['is_sellable_online'] !== 1) {
            throw new OmsValidationException('فقط انبارهای فیزیکی قابل فروش آنلاین را می‌توان از مدار خارج یا وارد مدار کرد.');
        }

        require_once __DIR__ . '/OutboxService.php';

        return OmsDb::transactional($this->db, function () use ($locationId, $loc, $outOfOrbit): array {
            $this->db->prepare("UPDATE oms_locations SET is_out_of_orbit = :orb WHERE id = :id")
                ->execute([':orb' => $outOfOrbit ? 1 : 0, ':id' => $locationId]);

            $skuSet = [];
            $bStmt = $this->db->prepare("SELECT DISTINCT sku FROM oms_stock_balances WHERE location_id = :lid AND on_hand <> 0");
            $bStmt->execute([':lid' => $locationId]);
            foreach ($bStmt->fetchAll(PDO::FETCH_COLUMN) as $sku) {
                $skuSet[(string) $sku] = true;
            }
            if ($loc['legacy_warehouse_id'] !== null && $this->tableExists('inventory')) {
                $iStmt = $this->db->prepare("SELECT DISTINCT sku FROM inventory WHERE warehouse_id = :wid AND quantity <> 0");
                $iStmt->execute([':wid' => (int) $loc['legacy_warehouse_id']]);
                foreach ($iStmt->fetchAll(PDO::FETCH_COLUMN) as $sku) {
                    $skuSet[(string) $sku] = true;
                }
            }

            $outboxSvc = new OutboxService($this->db);
            $queuedSkus = 0;
            foreach (array_keys($skuSet) as $sku) {
                $outboxSvc->syncSkuPushTargets($sku, true, OutboxService::PRIORITY_HIGH);
                $queuedSkus++;
            }

            return [
                'location' => $this->getById($locationId),
                'is_out_of_orbit' => $outOfOrbit,
                'queued_skus_count' => $queuedSkus,
                'queued_sku_count' => $queuedSkus,
            ];
        });
    }

    public function createPhysicalWarehouse(array $input): array
    {
        $code = strtoupper(trim((string) ($input['code'] ?? '')));
        $name = trim((string) ($input['name'] ?? ''));
        $locationType = strtoupper(trim((string) ($input['location_type'] ?? 'PHYSICAL_OWN')));
        $ownerType = strtoupper(trim((string) ($input['owner_type'] ?? ($locationType === 'PHYSICAL_CONSIGNMENT_IN' ? 'PEZH_CONSIGNOR' : 'VIANZA'))));
        $isSellable = array_key_exists('is_sellable_online', $input) ? (!empty($input['is_sellable_online']) ? 1 : 0) : 1;
        $isLinkedAcc = !empty($input['is_linked_to_accounting']) ? 1 : 0;

        if (!preg_match('/^[A-Z0-9_]{2,30}$/', $code)) {
            throw new OmsValidationException('کد انبار باید ۲ تا ۳۰ کاراکتر انگلیسی بزرگ، عدد یا _ باشد (مثال: W4).');
        }
        if ($name === '') {
            throw new OmsValidationException('نام فارسی انبار الزامی است.');
        }
        if (!in_array($locationType, ['PHYSICAL_OWN', 'PHYSICAL_CONSIGNMENT_IN'], true)) {
            $locationType = 'PHYSICAL_OWN';
        }
        if (!in_array($ownerType, ['VIANZA', 'PEZH_CONSIGNOR'], true)) {
            $ownerType = ($locationType === 'PHYSICAL_CONSIGNMENT_IN') ? 'PEZH_CONSIGNOR' : 'VIANZA';
        }

        return OmsDb::transactional($this->db, function () use ($code, $name, $locationType, $ownerType, $isSellable, $isLinkedAcc): array {
            $dupStmt = $this->db->prepare("SELECT id FROM oms_locations WHERE code = :c LIMIT 1");
            $dupStmt->execute([':c' => $code]);
            if ($dupStmt->fetchColumn()) {
                throw new OmsDomainException("انبار با کد {$code} قبلاً ثبت شده است.", 409, 'DUPLICATE_WAREHOUSE_CODE');
            }

            $legacyWhId = null;
            if ($this->tableExists('warehouses')) {
                $maxWid = (int) $this->db->query("SELECT COALESCE(MAX(id), 0) FROM warehouses")->fetchColumn();
                $nextWid = $maxWid + 1;
                $insWh = $this->db->prepare("INSERT INTO warehouses (id, name, is_linked_to_accounting) VALUES (:id, :name, :acc)");
                $insWh->execute([':id' => $nextWid, ':name' => $name, ':acc' => $isLinkedAcc]);
                $legacyWhId = $nextWid;
            }

            $maxPrio = (int) $this->db->query("SELECT COALESCE(MAX(allocation_priority), 0) FROM oms_locations WHERE is_sellable_online = 1")->fetchColumn();
            $nextPrio = $isSellable ? ($maxPrio + 1) : null;

            $hasName = $this->hasColumn('oms_locations', 'name');
            $hasOrbit = $this->hasColumn('oms_locations', 'is_out_of_orbit');

            if ($hasName && $hasOrbit) {
                $insLoc = $this->db->prepare(
                    "INSERT INTO oms_locations
                        (code, name, legacy_warehouse_id, location_type, owner_type, vendor_id, is_sellable_online, is_out_of_orbit, allocation_priority)
                     VALUES
                        (:code, :name, :lwid, :ltype, :otype, NULL, :sell, 0, :prio)"
                );
                $insLoc->execute([
                    ':code' => $code,
                    ':name' => $name,
                    ':lwid' => $legacyWhId,
                    ':ltype' => $locationType,
                    ':otype' => $ownerType,
                    ':sell' => $isSellable,
                    ':prio' => $nextPrio,
                ]);
            } else {
                $insLoc = $this->db->prepare(
                    "INSERT INTO oms_locations
                        (code, legacy_warehouse_id, location_type, owner_type, vendor_id, is_sellable_online, allocation_priority)
                     VALUES
                        (:code, :lwid, :ltype, :otype, NULL, :sell, :prio)"
                );
                $insLoc->execute([
                    ':code' => $code,
                    ':lwid' => $legacyWhId,
                    ':ltype' => $locationType,
                    ':otype' => $ownerType,
                    ':sell' => $isSellable,
                    ':prio' => $nextPrio,
                ]);
            }

            return $this->getById((int) $this->db->lastInsertId());
        });
    }

    public static function defaultLabelForCode(string $code): string
    {
        return match ($code) {
            'W1' => 'پاندا (انبار ۱)',
            'W3' => 'ویانزا (انبار ۳)',
            'W2' => 'پژواک (امانی)',
            'W1_QC' => 'قرنطینه (QC)',
            'W1_DAMAGED' => 'ضایعات / آسیب‌دیده',
            default => $code,
        };
    }

    /**
     * Lazily and idempotently creates the 5 vendor-specific virtual locations for $vendorId.
     *
     * @return array<string, array> Keyed by prefix ('TRANSIT_TO_SNAPP', 'SNAPP_FBS', 'RETURN_TRANSIT', 'SNAPP_UNEXPLAINED', 'CLAIM')
     */
    public function ensureVendorLocations(int $vendorId): array
    {
        if ($vendorId <= 0) {
            throw new OmsValidationException('vendor_id must be a positive integer.');
        }

        $vStmt = $this->db->prepare("SELECT id FROM oms_vendors WHERE id = :vid LIMIT 1");
        $vStmt->execute([':vid' => $vendorId]);
        if (!$vStmt->fetchColumn()) {
            throw new OmsNotFoundException("Vendor not found in oms_vendors: {$vendorId}", ['vendor_id' => $vendorId]);
        }

        $codes = [];
        foreach (self::VENDOR_LOCATION_SPECS as $prefix => $spec) {
            $codes[$prefix] = "{$prefix}:{$vendorId}";
        }

        $existing = $this->fetchLocationsByCodes(array_values($codes));
        $missing = [];
        foreach ($codes as $prefix => $code) {
            if (!isset($existing[$code])) {
                $missing[$prefix] = $code;
            }
        }

        if (!empty($missing)) {
            $insertStmt = $this->db->prepare(
                "INSERT IGNORE INTO oms_locations
                    (code, legacy_warehouse_id, location_type, owner_type, vendor_id, is_sellable_online, allocation_priority)
                 VALUES
                    (:code, NULL, :loc_type, :owner_type, :vendor_id, 0, NULL)"
            );
            foreach ($missing as $prefix => $code) {
                $spec = self::VENDOR_LOCATION_SPECS[$prefix];
                $insertStmt->execute([
                    ':code' => $code,
                    ':loc_type' => $spec['location_type'],
                    ':owner_type' => $spec['owner_type'],
                    ':vendor_id' => $vendorId,
                ]);
            }
            $existing = $this->fetchLocationsByCodes(array_values($codes));
        }

        $byPrefix = [];
        foreach ($codes as $prefix => $code) {
            if (!isset($existing[$code])) {
                throw new OmsDomainException("Failed to create vendor virtual location {$code}.", 500, 'LOCATION_INIT_FAILED');
            }
            $byPrefix[$prefix] = $existing[$code];
        }

        return $byPrefix;
    }

    private function fetchLocationsByCodes(array $codes): array
    {
        if (empty($codes)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($codes), '?'));
        $stmt = $this->db->prepare("SELECT * FROM oms_locations WHERE code IN ({$placeholders})");
        $stmt->execute($codes);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[$row['code']] = $this->normalizeRow($row);
        }
        return $out;
    }

    private function hasColumn(string $tableOrCol, ?string $col = null): bool
    {
        $table = $col === null ? 'oms_locations' : $tableOrCol;
        $column = $col ?? $tableOrCol;
        $schema = (string) $this->db->query('SELECT DATABASE()')->fetchColumn();
        $key = $schema . '.' . $table . '.' . $column;
        static $cache = [];
        if (isset($cache[$key])) {
            return $cache[$key];
        }
        $st = $this->db->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND COLUMN_NAME = :col"
        );
        $st->execute([':tbl' => $table, ':col' => $column]);
        return $cache[$key] = ((int) $st->fetchColumn()) > 0;
    }

    private function tableExists(string $table): bool
    {
        $schema = (string) $this->db->query('SELECT DATABASE()')->fetchColumn();
        $key = $schema . '.' . $table;
        static $cache = [];
        if (isset($cache[$key])) {
            return $cache[$key];
        }
        $st = $this->db->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl"
        );
        $st->execute([':tbl' => $table]);
        return $cache[$key] = ((int) $st->fetchColumn()) > 0;
    }

    private function normalizeRow(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['legacy_warehouse_id'] = $row['legacy_warehouse_id'] !== null ? (int) $row['legacy_warehouse_id'] : null;
        $row['vendor_id'] = $row['vendor_id'] !== null ? (int) $row['vendor_id'] : null;
        $row['is_sellable_online'] = (int) $row['is_sellable_online'];
        $row['is_out_of_orbit'] = isset($row['is_out_of_orbit']) ? (int) $row['is_out_of_orbit'] : 0;
        $row['is_staging'] = isset($row['is_staging']) ? (int) $row['is_staging'] : 0;
        $row['is_sellable'] = isset($row['is_sellable']) ? (int) $row['is_sellable'] : $row['is_sellable_online'];
        $row['is_active'] = isset($row['is_active']) ? (int) $row['is_active'] : 1;
        $row['name'] = !empty($row['name']) ? (string) $row['name'] : self::defaultLabelForCode((string) $row['code']);
        $row['allocation_priority'] = $row['allocation_priority'] !== null ? (int) $row['allocation_priority'] : null;
        return $row;
    }
}
