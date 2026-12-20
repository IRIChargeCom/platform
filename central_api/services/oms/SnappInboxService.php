<?php
/**
 * Service D: SnappInboxService
 *
 * Manages idempotent SnappShop event ingestion (oms_snapp_events_raw),
 * HashID-based VPI mappings (oms_snapp_vpi_map), and immutable commercial order items
 * (oms_snapp_order_items).
 */

require_once __DIR__ . '/OmsDb.php';
require_once __DIR__ . '/OmsExceptions.php';

class SnappInboxService
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * Resolve vendor_id from numeric ID or vendor_code.
     */
    public function resolveVendorId($vendorIdOrCode): int
    {
        if (is_int($vendorIdOrCode) || (is_string($vendorIdOrCode) && ctype_digit(trim($vendorIdOrCode)))) {
            $vid = (int) $vendorIdOrCode;
            if ($vid > 0) {
                $chk = $this->db->prepare("SELECT id FROM oms_vendors WHERE id = :id LIMIT 1");
                $chk->execute([':id' => $vid]);
                if ($chk->fetchColumn()) {
                    return $vid;
                }
            }
        }

        $code = trim((string) $vendorIdOrCode);
        if ($code !== '') {
            $stmt = $this->db->prepare("SELECT id FROM oms_vendors WHERE vendor_code = :code LIMIT 1");
            $stmt->execute([':code' => $code]);
            $found = $stmt->fetchColumn();
            if ($found) {
                return (int) $found;
            }
        }

        throw new OmsValidationException('Valid vendor_id or vendor_code is required.');
    }

    /**
     * Idempotently store a raw SnappShop webhook/polling event.
     * Generates a deterministic SHA-256 event_id when Snapp omits an event ID.
     */
    public function ingestRawEvent(
        int $vendorId,
        string $eventId,
        string $eventType,
        ?string $orderNumber,
        array $payload,
        ?string $occurredAt = null
    ): array {
        $eventId = trim($eventId);
        $eventType = strtoupper(trim($eventType));
        if ($vendorId <= 0 || $eventType === '') {
            throw new OmsValidationException('vendor_id and event_type are required.');
        }

        $normalizedOccurredAt = self::normalizeTimestamp($occurredAt);
        if ($eventId === '') {
            $eventId = 'det:' . hash('sha256', json_encode([
                'vendor_id' => $vendorId,
                'event_type' => $eventType,
                'order_number' => $orderNumber,
                'occurred_at' => $normalizedOccurredAt ?? $occurredAt,
                'payload' => $payload,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        return OmsDb::transactional($this->db, function () use ($vendorId, $eventId, $eventType, $orderNumber, $normalizedOccurredAt, $payload): array {
            $sel = $this->db->prepare(
                "SELECT * FROM oms_snapp_events_raw WHERE vendor_id = :vid AND event_id = :eid LIMIT 1 FOR UPDATE"
            );
            $sel->execute([':vid' => $vendorId, ':eid' => $eventId]);
            $existing = $sel->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                return [
                    'duplicate' => true,
                    'status' => 'IGNORED_DUPLICATE',
                    'id' => (int) $existing['id'],
                    'event_id' => $eventId,
                    'event' => $existing,
                ];
            }

            $ins = $this->db->prepare(
                "INSERT INTO oms_snapp_events_raw
                    (vendor_id, event_id, event_type, order_number, occurred_at, payload, status)
                 VALUES
                    (:vid, :eid, :etype, :onum, :occurred_at, :payload, 'PENDING')"
            );
            $ins->execute([
                ':vid' => $vendorId,
                ':eid' => $eventId,
                ':etype' => $eventType,
                ':onum' => $orderNumber,
                ':occurred_at' => $normalizedOccurredAt,
                ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            $id = (int) $this->db->lastInsertId();

            $sel->execute([':vid' => $vendorId, ':eid' => $eventId]);
            return [
                'duplicate' => false,
                'status' => 'PENDING',
                'id' => $id,
                'event_id' => $eventId,
                'event' => $sel->fetch(PDO::FETCH_ASSOC),
            ];
        });
    }

    public function markEventStatus(int $id, string $status, ?string $errorMessage = null): void
    {
        if (!in_array($status, ['PENDING', 'PROCESSED', 'IGNORED_DUPLICATE', 'DEAD_LETTER'], true)) {
            throw new OmsValidationException("Invalid event status: {$status}");
        }
        $stmt = $this->db->prepare(
            "UPDATE oms_snapp_events_raw
             SET status = :st,
                 error_message = :err,
                 processed_at = IF(:st_chk IN ('PROCESSED','IGNORED_DUPLICATE','DEAD_LETTER'), NOW(), processed_at)
             WHERE id = :id"
        );
        $stmt->execute([
            ':st' => $status,
            ':err' => $errorMessage,
            ':st_chk' => $status,
            ':id' => $id,
        ]);
    }

    public function getRawEventById(int $id, bool $forUpdate = false): ?array
    {
        $sql = "SELECT * FROM oms_snapp_events_raw WHERE id = :id LIMIT 1";
        if ($forUpdate) {
            $sql .= " FOR UPDATE";
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function listDeadLetters(?int $vendorId = null, int $limit = 50): array
    {
        $safeLimit = max(1, min(500, $limit));
        if ($vendorId !== null && $vendorId > 0) {
            $stmt = $this->db->prepare(
                "SELECT * FROM oms_snapp_events_raw
                 WHERE status = 'DEAD_LETTER' AND vendor_id = :vid
                 ORDER BY received_at ASC, id ASC
                 LIMIT :lim"
            );
            $stmt->bindValue(':vid', $vendorId, PDO::PARAM_INT);
        } else {
            $stmt = $this->db->prepare(
                "SELECT * FROM oms_snapp_events_raw
                 WHERE status = 'DEAD_LETTER'
                 ORDER BY received_at ASC, id ASC
                 LIMIT :lim"
            );
        }
        $stmt->bindValue(':lim', $safeLimit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Resolve local SKU strictly via (vendor_id, vendor_product_info_id) in oms_snapp_vpi_map.
     */
    public function resolveVpiMapping(int $vendorId, string $vendorProductInfoId): ?array
    {
        $vpi = trim($vendorProductInfoId);
        if ($vendorId <= 0 || $vpi === '') {
            return null;
        }
        $stmt = $this->db->prepare(
            "SELECT * FROM oms_snapp_vpi_map
             WHERE vendor_id = :vid AND vendor_product_info_id = :vpi
             LIMIT 1"
        );
        $stmt->execute([':vid' => $vendorId, ':vpi' => $vpi]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        $row['vendor_id'] = (int) $row['vendor_id'];
        $row['last_api_stock'] = (int) $row['last_api_stock'];
        $row['last_api_warehouse_stock'] = (int) $row['last_api_warehouse_stock'];
        $row['is_active'] = (int) $row['is_active'];
        return $row;
    }

    public function upsertVpiMapping(
        int $vendorId,
        string $vendorProductInfoId,
        string $localSku,
        ?string $snappInventoryProductId = null,
        ?bool $isActive = true,
        ?int $lastApiStock = null,
        ?int $lastApiWarehouseStock = null
    ): array {
        $isActive = ($isActive === null) ? true : (bool) $isActive;
        $vendorProductInfoId = trim($vendorProductInfoId);
        $localSku = trim($localSku);
        if ($vendorId <= 0 || $vendorProductInfoId === '' || $localSku === '') {
            throw new OmsValidationException('vendor_id, vendor_product_info_id, and local_sku are required.');
        }

        $stmt = $this->db->prepare(
            "INSERT INTO oms_snapp_vpi_map
                (vendor_id, vendor_product_info_id, snapp_inventory_product_id, local_sku, last_api_stock, last_api_warehouse_stock, is_active, last_synced_at)
             VALUES
                (:vid, :vpi, :inv_id, :sku, :api_stock, :wh_stock, :active, NOW())
             ON DUPLICATE KEY UPDATE
                snapp_inventory_product_id = COALESCE(VALUES(snapp_inventory_product_id), snapp_inventory_product_id),
                local_sku = VALUES(local_sku),
                last_api_stock = IF(:has_api_stock = 1, VALUES(last_api_stock), last_api_stock),
                last_api_warehouse_stock = IF(:has_wh_stock = 1, VALUES(last_api_warehouse_stock), last_api_warehouse_stock),
                is_active = VALUES(is_active),
                last_synced_at = NOW()"
        );
        $stmt->execute([
            ':vid' => $vendorId,
            ':vpi' => $vendorProductInfoId,
            ':inv_id' => $snappInventoryProductId !== null && trim($snappInventoryProductId) !== '' ? trim($snappInventoryProductId) : null,
            ':sku' => $localSku,
            ':api_stock' => $lastApiStock !== null ? max(0, $lastApiStock) : 0,
            ':wh_stock' => $lastApiWarehouseStock !== null ? max(0, $lastApiWarehouseStock) : 0,
            ':active' => $isActive ? 1 : 0,
            ':has_api_stock' => $lastApiStock !== null ? 1 : 0,
            ':has_wh_stock' => $lastApiWarehouseStock !== null ? 1 : 0,
        ]);

        return $this->resolveVpiMapping($vendorId, $vendorProductInfoId);
    }

    /**
     * Bulk upsert VPI mappings from WooCommerce wp_wsc_snappshop_mapping into oms_snapp_vpi_map.
     */
    public function bulkSyncVpiMap(array $rows): array
    {
        if (empty($rows)) {
            return ['synced_count' => 0, 'skipped_count' => 0, 'errors' => []];
        }

        return OmsDb::transactional($this->db, function () use ($rows): array {
            $skus = [];
            foreach ($rows as $row) {
                $sku = trim((string) ($row['local_sku'] ?? $row['sku'] ?? ''));
                if ($sku !== '') {
                    $skus[$sku] = true;
                }
            }

            $validSkus = [];
            if (!empty($skus)) {
                $skuList = array_keys($skus);
                foreach (array_chunk($skuList, 500) as $chunk) {
                    $ph = implode(',', array_fill(0, count($chunk), '?'));
                    $sStmt = $this->db->prepare("SELECT sku FROM product_variants WHERE sku IN ({$ph})");
                    $sStmt->execute($chunk);
                    foreach ($sStmt->fetchAll(PDO::FETCH_COLUMN) as $foundSku) {
                        $validSkus[(string) $foundSku] = true;
                    }
                }
            }

            $synced = 0;
            $skipped = 0;
            $errors = [];

            foreach ($rows as $idx => $row) {
                if (!is_array($row)) {
                    $skipped++;
                    continue;
                }
                $vpi = trim((string) ($row['vendor_product_info_id'] ?? ''));
                $invId = isset($row['snapp_inventory_product_id'])
                    ? trim((string) $row['snapp_inventory_product_id'])
                    : (isset($row['snapp_shop_id']) ? trim((string) $row['snapp_shop_id']) : null);
                $sku = trim((string) ($row['local_sku'] ?? $row['sku'] ?? ''));

                if ($vpi === '' || $sku === '' || str_starts_with($sku, '__no_sku__')) {
                    $skipped++;
                    continue;
                }
                if (!isset($validSkus[$sku])) {
                    $skipped++;
                    if (count($errors) < 25) {
                        $errors[] = "Row #{$idx}: local_sku '{$sku}' not found in product_variants.";
                    }
                    continue;
                }

                try {
                    $vendorId = $this->resolveVendorId($row['vendor_id'] ?? ($row['vendor_code'] ?? 0));
                    $this->upsertVpiMapping(
                        $vendorId,
                        $vpi,
                        $sku,
                        $invId,
                        !isset($row['is_active']) || !empty($row['is_active']),
                        array_key_exists('last_api_stock', $row) && $row['last_api_stock'] !== null ? (int) $row['last_api_stock'] : null,
                        array_key_exists('last_api_warehouse_stock', $row) && $row['last_api_warehouse_stock'] !== null ? (int) $row['last_api_warehouse_stock'] : null
                    );
                    $synced++;
                } catch (Throwable $e) {
                    $skipped++;
                    if (count($errors) < 25) {
                        $errors[] = "Row #{$idx}: " . $e->getMessage();
                    }
                }
            }

            return [
                'synced_count' => $synced,
                'skipped_count' => $skipped,
                'errors' => $errors,
            ];
        });
    }

    public static function normalizeTimestamp(?string $raw): ?string
    {
        $raw = $raw !== null ? trim($raw) : '';
        if ($raw === '') {
            return null;
        }
        try {
            $dt = new DateTimeImmutable($raw);
            return $dt->format('Y-m-d H:i:s');
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Upsert commercial SnappShop order item. ordered_sku is NEVER overwritten once created.
     */
    public function upsertOrderItem(array $data): array
    {
        $vendorId = (int) ($data['vendor_id'] ?? 0);
        $orderNumber = trim((string) ($data['order_number'] ?? ''));
        $externalItemId = trim((string) ($data['external_item_id'] ?? ''));
        $vpi = trim((string) ($data['vendor_product_info_id'] ?? ''));
        $orderedSku = trim((string) ($data['ordered_sku'] ?? ''));
        $itemOrigin = strtoupper(trim((string) ($data['item_origin'] ?? 'UNKNOWN')));
        $shippingType = strtoupper(trim((string) ($data['shipping_type'] ?? 'NORMAL')));
        $normalKind = strtoupper(trim((string) ($data['normal_kind'] ?? 'NONE')));
        $popEnabled = isset($data['pop_enabled']) ? ((int) !empty($data['pop_enabled'])) : 1;
        $qty = (int) ($data['qty'] ?? 1);
        $unitPrice = (string) round((float) ($data['unit_price'] ?? 0), 0);
        $discountAmount = (string) round((float) ($data['discount_amount'] ?? 0), 0);

        if ($vendorId <= 0 || $orderNumber === '' || $externalItemId === '' || $vpi === '' || $orderedSku === '' || $qty <= 0) {
            throw new OmsValidationException('vendor_id, order_number, external_item_id, vendor_product_info_id, ordered_sku, and qty (> 0) are required.');
        }

        $stmt = $this->db->prepare(
            "INSERT INTO oms_snapp_order_items
                (vendor_id, order_number, external_item_id, vendor_product_info_id, ordered_sku, item_origin, shipping_type, normal_kind, pop_enabled, qty, unit_price, discount_amount)
             VALUES
                (:vid, :onum, :ext_id, :vpi, :ordered_sku, :origin, :ship_type, :normal_kind, :pop, :qty, :uprice, :disc)
             ON DUPLICATE KEY UPDATE
                item_origin = IF(VALUES(item_origin) <> 'UNKNOWN', VALUES(item_origin), item_origin),
                normal_kind = IF(VALUES(normal_kind) <> 'NONE', VALUES(normal_kind), normal_kind),
                pop_enabled = VALUES(pop_enabled),
                unit_price = VALUES(unit_price),
                discount_amount = VALUES(discount_amount)"
        );
        $stmt->execute([
            ':vid' => $vendorId,
            ':onum' => $orderNumber,
            ':ext_id' => $externalItemId,
            ':vpi' => $vpi,
            ':ordered_sku' => $orderedSku,
            ':origin' => $itemOrigin,
            ':ship_type' => $shippingType,
            ':normal_kind' => $normalKind,
            ':pop' => $popEnabled,
            ':qty' => $qty,
            ':uprice' => $unitPrice,
            ':disc' => $discountAmount,
        ]);

        $sel = $this->db->prepare(
            "SELECT * FROM oms_snapp_order_items
             WHERE vendor_id = :vid AND order_number = :onum AND external_item_id = :ext_id
             LIMIT 1"
        );
        $sel->execute([':vid' => $vendorId, ':onum' => $orderNumber, ':ext_id' => $externalItemId]);
        $row = $sel->fetch(PDO::FETCH_ASSOC);
        $row['id'] = (int) $row['id'];
        $row['vendor_id'] = (int) $row['vendor_id'];
        $row['qty'] = (int) $row['qty'];
        $row['pop_enabled'] = (int) $row['pop_enabled'];
        return $row;
    }
}
