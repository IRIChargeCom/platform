<?php
/**
 * Repository for Virtual Staging Warehouses ("انبار مجازی کنارگذاری / سبد ارسال")
 * and their movement ledger (`staging_warehouse_movements`).
 */

class StagingWarehouseRepository
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * Return all virtual staging warehouses (`is_staging = 1`) with live unit counts.
     */
    public function getStagingWarehouses(bool $activeOnly = false): array
    {
        $whereActive = $activeOnly ? " AND l.is_active = 1 " : "";
        $sql = "
            SELECT l.id, l.code, l.name, l.location_type, l.is_staging, l.is_sellable,
                   l.is_sellable_online, l.is_active, l.created_at,
                   COALESCE((
                       SELECT COUNT(*)
                       FROM oms_units u
                       WHERE u.staging_location_id = l.id
                         AND u.state IN ('PICKED_AND_PACKED','HANDOVER_PENDING_VERIFICATION')
                   ), 0) AS active_units_count,
                   COALESCE((
                       SELECT SUM(b.on_hand)
                       FROM oms_stock_balances b
                       WHERE b.location_id = l.id AND b.on_hand > 0
                   ), 0) AS balance_units_count
            FROM oms_locations l
            WHERE l.is_staging = 1 {$whereActive}
            ORDER BY l.id ASC
        ";
        $rows = $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['is_staging'] = (int) $r['is_staging'];
            $r['is_sellable'] = (int) $r['is_sellable'];
            $r['is_sellable_online'] = (int) $r['is_sellable_online'];
            $r['is_active'] = (int) $r['is_active'];
            $r['active_units_count'] = (int) $r['active_units_count'];
            $r['balance_units_count'] = (int) $r['balance_units_count'];
        }
        unset($r);
        return $rows;
    }

    public function getStagingWarehouseById(int $id): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT id, code, name, location_type, is_staging, is_sellable, is_sellable_online, is_active, created_at
             FROM oms_locations
             WHERE id = :id AND is_staging = 1
             LIMIT 1"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        $row['is_staging'] = (int) $row['is_staging'];
        $row['is_sellable'] = (int) $row['is_sellable'];
        $row['is_sellable_online'] = (int) $row['is_sellable_online'];
        $row['is_active'] = (int) $row['is_active'];
        return $row;
    }

    public function getLocationByCode(string $code): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM oms_locations WHERE code = :code LIMIT 1");
        $stmt->execute([':code' => $code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Create a new virtual staging warehouse (`is_staging = 1, is_sellable = 0`).
     */
    public function createStagingWarehouse(string $code, string $name): array
    {
        $stmt = $this->db->prepare(
            "INSERT INTO oms_locations
                (code, name, legacy_warehouse_id, location_type, owner_type, vendor_id,
                 is_sellable_online, is_out_of_orbit, is_staging, is_sellable, is_active, allocation_priority)
             VALUES
                (:code, :name, NULL, 'STAGING', 'VIANZA', NULL,
                 0, 0, 1, 0, 1, NULL)"
        );
        $stmt->execute([
            ':code' => $code,
            ':name' => $name,
        ]);
        $newId = (int) $this->db->lastInsertId();
        return $this->getStagingWarehouseById($newId) ?? ['id' => $newId, 'code' => $code, 'name' => $name];
    }

    public function getRoutingSettingsRaw(): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT setting_value FROM system_settings WHERE setting_key = 'staging_routing' LIMIT 1"
        );
        $stmt->execute();
        $raw = $stmt->fetchColumn();
        if ($raw === false || trim((string) $raw) === '') {
            return null;
        }
        $decoded = json_decode((string) $raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    public function saveRoutingSettings(array $config): array
    {
        $json = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $stmt = $this->db->prepare(
            "INSERT INTO system_settings (setting_key, setting_value, description)
             VALUES ('staging_routing', :val, :descr)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        );
        $stmt->execute([
            ':val' => $json,
            ':descr' => 'تنظیمات مسیریابی انبارهای مجازی کنارگذاری (سبد ارسال)',
        ]);
        return $config;
    }

    public function lockUnit(int $unitId): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM oms_units WHERE id = :id LIMIT 1 FOR UPDATE");
        $stmt->execute([':id' => $unitId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function setUnitStagingState(int $unitId, ?int $stagingLocationId, ?string $stagedAt): void
    {
        $stmt = $this->db->prepare(
            "UPDATE oms_units
             SET staging_location_id = :sloc,
                 staged_at = :sat
             WHERE id = :uid"
        );
        $stmt->bindValue(':sloc', $stagingLocationId, $stagingLocationId !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $stmt->bindValue(':sat', $stagedAt, $stagedAt !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $stmt->bindValue(':uid', $unitId, PDO::PARAM_INT);
        $stmt->execute();
    }

    /**
     * Maintain `(sku, location_id)` balance for virtual staging locations in `oms_stock_balances`.
     * Staging locations have `is_sellable = 0` and `is_sellable_online = 0`, so this never affects ATP.
     */
    public function adjustStagingBalance(int $stagingLocationId, string $sku, int $delta): void
    {
        if ($stagingLocationId <= 0 || $sku === '' || $delta === 0) {
            return;
        }
        $chk = $this->db->prepare(
            "SELECT on_hand FROM oms_stock_balances WHERE sku = :sku AND location_id = :lid FOR UPDATE"
        );
        $chk->execute([':sku' => $sku, ':lid' => $stagingLocationId]);
        $cur = $chk->fetchColumn();

        if ($cur === false) {
            $initQty = max(0, $delta);
            $this->db->prepare(
                "INSERT INTO oms_stock_balances (sku, location_id, on_hand, stock_version)
                 VALUES (:sku, :lid, :qty, 1)"
            )->execute([':sku' => $sku, ':lid' => $stagingLocationId, ':qty' => $initQty]);
            return;
        }

        $nextQty = max(0, ((int) $cur) + $delta);
        $this->db->prepare(
            "UPDATE oms_stock_balances
             SET on_hand = :qty, stock_version = stock_version + 1
             WHERE sku = :sku AND location_id = :lid"
        )->execute([':qty' => $nextQty, ':sku' => $sku, ':lid' => $stagingLocationId]);
    }

    public function findMovementByIdempotencyKey(string $key): ?array
    {
        if ($key === '') {
            return null;
        }
        $stmt = $this->db->prepare(
            "SELECT * FROM staging_warehouse_movements WHERE idempotency_key = :k LIMIT 1"
        );
        $stmt->execute([':k' => $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function insertMovement(array $data): int
    {
        $hasCreatedAt = !empty($data['created_at']);
        $sql = $hasCreatedAt
            ? "INSERT INTO staging_warehouse_movements
                (staging_location_id, source_location_id, unit_id, order_number, flow_type,
                 sku, product_name, size, quantity, movement_type, actor_id, actor_username, note, idempotency_key, reversed_berelian_batch_id, created_at)
               VALUES
                (:sloc, :srcloc, :uid, :onum, :flow,
                 :sku, :pname, :sz, :qty, :mtype, :aid, :auname, :note, :ikey, :rev_ber, :created_at)"
            : "INSERT INTO staging_warehouse_movements
                (staging_location_id, source_location_id, unit_id, order_number, flow_type,
                 sku, product_name, size, quantity, movement_type, actor_id, actor_username, note, idempotency_key, reversed_berelian_batch_id)
               VALUES
                (:sloc, :srcloc, :uid, :onum, :flow,
                 :sku, :pname, :sz, :qty, :mtype, :aid, :auname, :note, :ikey, :rev_ber)";

        $params = [
            ':sloc'   => (int) $data['staging_location_id'],
            ':srcloc' => !empty($data['source_location_id']) ? (int) $data['source_location_id'] : null,
            ':uid'    => !empty($data['unit_id']) ? (int) $data['unit_id'] : null,
            ':onum'   => $data['order_number'] ?? null,
            ':flow'   => $data['flow_type'] ?? 'EXPRESS',
            ':sku'    => (string) $data['sku'],
            ':pname'  => isset($data['product_name']) && $data['product_name'] !== '' ? mb_substr((string) $data['product_name'], 0, 250, 'UTF-8') : null,
            ':sz'     => isset($data['size']) && $data['size'] !== '' ? mb_substr((string) $data['size'], 0, 32, 'UTF-8') : null,
            ':qty'    => max(1, (int) ($data['quantity'] ?? 1)),
            ':mtype'  => (string) $data['movement_type'],
            ':aid'    => !empty($data['actor_id']) ? (int) $data['actor_id'] : null,
            ':auname' => isset($data['actor_username']) && $data['actor_username'] !== '' ? mb_substr((string) $data['actor_username'], 0, 64, 'UTF-8') : null,
            ':note'   => isset($data['note']) && $data['note'] !== '' ? mb_substr((string) $data['note'], 0, 500, 'UTF-8') : null,
            ':ikey'   => isset($data['idempotency_key']) && $data['idempotency_key'] !== '' ? (string) $data['idempotency_key'] : null,
            ':rev_ber' => !empty($data['reversed_berelian_batch_id']) ? (int) $data['reversed_berelian_batch_id'] : null,
        ];
        if ($hasCreatedAt) {
            $params[':created_at'] = (string) $data['created_at'];
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return (int) $this->db->lastInsertId();
    }

    public function getVariantMeta(string $sku): array
    {
        $stmt = $this->db->prepare(
            "SELECT pv.full_name, pv.size, m.name AS model_name, c.name AS color_name
             FROM product_variants pv
             LEFT JOIN products p ON p.id = pv.product_id
             LEFT JOIN models m ON m.id = p.model_id
             LEFT JOIN colors c ON c.id = pv.color_id
             WHERE pv.sku = :sku
             LIMIT 1"
        );
        $stmt->execute([':sku' => $sku]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['full_name' => $sku, 'size' => ''];
        }
        return [
            'full_name' => (string) ($row['full_name'] ?: $sku),
            'size'      => (string) ($row['size'] ?? ''),
        ];
    }

    /**
     * Query active staged units + KPI aggregates using consistent Asia/Tehran timestamps.
     */
    public function getOverviewStatsAndItems(array $filters, int $staleWarningHours): array
    {
        $tehranTz = new DateTimeZone('Asia/Tehran');
        $nowDt = new DateTimeImmutable('now', $tehranTz);
        $nowTs = $nowDt->getTimestamp();
        $staleHours = max(1, $staleWarningHours);
        $staleSeconds = $staleHours * 3600;
        $staleCutoffStr = $nowDt->modify("-{$staleHours} hours")->format('Y-m-d H:i:s');
        $todayDate = $nowDt->format('Y-m-d');
        $todayStart = $todayDate . ' 00:00:00';
        $todayEnd = $todayDate . ' 23:59:59';

        $flowExpr = "CASE
            WHEN oi.shipping_type = 'NORMAL' THEN 'NORMAL'
            WHEN oi.shipping_type = 'FBM' THEN 'FBM'
            WHEN u.manual_order_id IS NOT NULL THEN 'MANUAL'
            ELSE 'EXPRESS'
        END";

        $kpiStmt = $this->db->prepare(
            "SELECT
                COUNT(*) AS total_pairs,
                SUM(CASE WHEN ({$flowExpr}) IN ('EXPRESS','MANUAL','FBM') THEN 1 ELSE 0 END) AS express_pairs,
                SUM(CASE WHEN ({$flowExpr}) = 'NORMAL' THEN 1 ELSE 0 END) AS normal_pairs,
                SUM(CASE WHEN ({$flowExpr}) = 'MANUAL' THEN 1 ELSE 0 END) AS manual_pairs,
                SUM(CASE WHEN COALESCE(u.staged_at, u.updated_at, u.created_at) <= :stale_cutoff THEN 1 ELSE 0 END) AS stale_pairs
             FROM oms_units u
             LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
             WHERE u.staging_location_id IS NOT NULL
               AND u.state IN ('PICKED_AND_PACKED','HANDOVER_PENDING_VERIFICATION')"
        );
        $kpiStmt->execute([':stale_cutoff' => $staleCutoffStr]);
        $kpiRow = $kpiStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $todayStmt = $this->db->prepare(
            "SELECT
                COALESCE(SUM(CASE WHEN movement_type = 'STAGING_IN' THEN quantity ELSE 0 END), 0) AS today_in,
                COALESCE(SUM(CASE WHEN movement_type IN ('STAGING_OUT_HANDOVER','STAGING_RETURN_CANCEL','STAGING_RETURN_SUB','STAGING_MANUAL_OUT') THEN quantity ELSE 0 END), 0) AS today_out,
                COALESCE(SUM(CASE WHEN movement_type = 'STAGING_OUT_HANDOVER' THEN quantity ELSE 0 END), 0) AS today_handover,
                COALESCE(SUM(CASE WHEN movement_type IN ('STAGING_RETURN_CANCEL','STAGING_RETURN_SUB') THEN quantity ELSE 0 END), 0) AS today_returned
             FROM staging_warehouse_movements
             WHERE created_at BETWEEN :tstart AND :tend"
        );
        $todayStmt->execute([':tstart' => $todayStart, ':tend' => $todayEnd]);
        $todayRow = $todayStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $where = [
            "u.staging_location_id IS NOT NULL",
            "u.state IN ('PICKED_AND_PACKED','HANDOVER_PENDING_VERIFICATION')",
        ];
        $params = [':stale_cutoff' => $staleCutoffStr];

        if (!empty($filters['staging_location_id'])) {
            $where[] = "u.staging_location_id = :sloc";
            $params[':sloc'] = (int) $filters['staging_location_id'];
        }
        if (!empty($filters['flow_type'])) {
            $ft = strtoupper(trim((string) $filters['flow_type']));
            if (in_array($ft, ['EXPRESS', 'NORMAL', 'FBM', 'MANUAL'], true)) {
                $where[] = "({$flowExpr}) = :ftype";
                $params[':ftype'] = $ft;
            }
        }
        if (!empty($filters['stale_only'])) {
            $where[] = "COALESCE(u.staged_at, u.updated_at, u.created_at) <= :stale_cutoff2";
            $params[':stale_cutoff2'] = $staleCutoffStr;
        }
        if (!empty($filters['q'])) {
            $qRaw = trim((string) $filters['q']);
            $params[':q1'] = "%{$qRaw}%";
            $params[':q2'] = "%{$qRaw}%";
            $params[':q3'] = "%{$qRaw}%";
            $params[':q4'] = "%{$qRaw}%";
            $unitMatch = '';
            if (preg_match('/^U[\-\s]?(\d+)$/i', $qRaw, $um)) {
                $params[':qunit'] = (int) $um[1];
                $unitMatch = " OR u.id = :qunit ";
            } elseif (ctype_digit($qRaw)) {
                $params[':qunit'] = (int) $qRaw;
                $unitMatch = " OR u.id = :qunit ";
            }
            $where[] = "(COALESCE(u.shipped_sku, u.ordered_sku) LIKE :q1
                         OR u.order_number LIKE :q2
                         OR u.customer_name LIKE :q3
                         OR pv.full_name LIKE :q4 {$unitMatch})";
        }

        $whereSql = implode(' AND ', $where);
        $itemsSql = "
            SELECT u.id AS unit_id,
                   u.order_number,
                   u.channel,
                   u.channel_code,
                   u.customer_name,
                   u.ordered_sku,
                   u.shipped_sku,
                   COALESCE(u.shipped_sku, u.ordered_sku) AS effective_sku,
                   u.state,
                   u.source_location_id,
                   u.staging_location_id,
                   COALESCE(u.staged_at, u.updated_at, u.created_at) AS staged_at,
                   u.label_serial,
                   ({$flowExpr}) AS flow_type,
                   COALESCE(ch.name, v.label, u.channel_code, u.channel) AS channel_label,
                   l_src.code AS source_location_code,
                   l_src.name AS source_location_name,
                   l_stg.code AS staging_location_code,
                   l_stg.name AS staging_location_name,
                   pv.full_name,
                   pv.size,
                   m.name AS model_name,
                   b.name AS brand_name,
                   c.name AS color_name,
                   CASE WHEN COALESCE(u.staged_at, u.updated_at, u.created_at) <= :stale_cutoff THEN 1 ELSE 0 END AS is_stale,
                   COALESCE(
                       (SELECT pi.image_url FROM product_images pi WHERE pi.sku = COALESCE(u.shipped_sku, u.ordered_sku) ORDER BY pi.sort_order ASC, pi.id ASC LIMIT 1),
                       (SELECT pi2.image_url FROM product_images pi2 INNER JOIN product_variants pv2 ON pv2.sku = pi2.sku
                        WHERE pv2.product_id = pv.product_id AND (pv2.color_id <=> pv.color_id)
                        ORDER BY pi2.sort_order ASC, pi2.id ASC LIMIT 1)
                   ) AS image_url
            FROM oms_units u
            LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
            LEFT JOIN oms_vendors v ON v.id = u.vendor_id
            LEFT JOIN oms_sales_channels ch ON ch.code = COALESCE(u.channel_code, u.channel)
            LEFT JOIN oms_locations l_src ON l_src.id = u.source_location_id
            LEFT JOIN oms_locations l_stg ON l_stg.id = u.staging_location_id
            LEFT JOIN product_variants pv ON pv.sku = COALESCE(u.shipped_sku, u.ordered_sku)
            LEFT JOIN products p ON p.id = pv.product_id
            LEFT JOIN brands b ON b.id = p.brand_id
            LEFT JOIN models m ON m.id = p.model_id
            LEFT JOIN colors c ON c.id = pv.color_id
            WHERE {$whereSql}
            ORDER BY is_stale DESC, staged_at ASC, u.id ASC
            LIMIT 500
        ";
        $itemStmt = $this->db->prepare($itemsSql);
        $itemStmt->execute($params);
        $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($items as &$it) {
            $stagedAtStr = (string) ($it['staged_at'] ?? '');
            $ageSecs = 0;
            if ($stagedAtStr !== '') {
                $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $stagedAtStr, $tehranTz)
                    ?: new DateTimeImmutable($stagedAtStr, $tehranTz);
                $ageSecs = max(0, $nowTs - $dt->getTimestamp());
            }
            $ageMins = (int) floor($ageSecs / 60);
            $it['unit_id'] = (int) $it['unit_id'];
            $it['unit_barcode'] = 'U-' . $it['unit_id'];
            $it['source_location_id'] = $it['source_location_id'] !== null ? (int) $it['source_location_id'] : null;
            $it['staging_location_id'] = (int) $it['staging_location_id'];
            $it['age_minutes'] = $ageMins;
            $it['age_hours'] = round($ageSecs / 3600, 1);
            $it['is_stale'] = ($ageSecs >= $staleSeconds);
        }
        unset($it);

        return [
            'kpi' => [
                'total_pairs'    => (int) ($kpiRow['total_pairs'] ?? 0),
                'express_pairs'  => (int) ($kpiRow['express_pairs'] ?? 0),
                'normal_pairs'   => (int) ($kpiRow['normal_pairs'] ?? 0),
                'manual_pairs'   => (int) ($kpiRow['manual_pairs'] ?? 0),
                'stale_pairs'    => (int) ($kpiRow['stale_pairs'] ?? 0),
                'today_in'       => (int) ($todayRow['today_in'] ?? 0),
                'today_out'      => (int) ($todayRow['today_out'] ?? 0),
                'today_handover' => (int) ($todayRow['today_handover'] ?? 0),
                'today_returned' => (int) ($todayRow['today_returned'] ?? 0),
            ],
            'items' => $items,
        ];
    }

    /**
     * Paginated Kardex of staging warehouse movements.
     */
    public function getMovementsPaginated(array $filters, int $page = 1, int $limit = 50): array
    {
        $page = max(1, $page);
        $limit = max(1, min(200, $limit));
        $offset = ($page - 1) * $limit;

        $where = ['1=1'];
        $params = [];

        if (!empty($filters['staging_location_id'])) {
            $where[] = "m.staging_location_id = :sloc";
            $params[':sloc'] = (int) $filters['staging_location_id'];
        }
        if (!empty($filters['movement_type'])) {
            $mt = strtoupper(trim((string) $filters['movement_type']));
            $where[] = "m.movement_type = :mtype";
            $params[':mtype'] = $mt;
        }
        if (!empty($filters['flow_type'])) {
            $ft = strtoupper(trim((string) $filters['flow_type']));
            $where[] = "m.flow_type = :ftype";
            $params[':ftype'] = $ft;
        }
        if (!empty($filters['date_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $filters['date_from'])) {
            $where[] = "m.created_at >= :dfrom";
            $params[':dfrom'] = $filters['date_from'] . ' 00:00:00';
        }
        if (!empty($filters['date_to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $filters['date_to'])) {
            $where[] = "m.created_at <= :dto";
            $params[':dto'] = $filters['date_to'] . ' 23:59:59';
        }
        if (!empty($filters['q'])) {
            $qRaw = trim((string) $filters['q']);
            $params[':q1'] = "%{$qRaw}%";
            $params[':q2'] = "%{$qRaw}%";
            $params[':q3'] = "%{$qRaw}%";
            $params[':q4'] = "%{$qRaw}%";
            $unitMatch = '';
            if (preg_match('/^U[\-\s]?(\d+)$/i', $qRaw, $um)) {
                $params[':qunit'] = (int) $um[1];
                $unitMatch = " OR m.unit_id = :qunit ";
            } elseif (ctype_digit($qRaw)) {
                $params[':qunit'] = (int) $qRaw;
                $unitMatch = " OR m.unit_id = :qunit ";
            }
            $where[] = "(m.sku LIKE :q1 OR m.order_number LIKE :q2 OR m.product_name LIKE :q3 OR m.note LIKE :q4 {$unitMatch})";
        }

        $whereSql = implode(' AND ', $where);

        $cntStmt = $this->db->prepare("SELECT COUNT(*) FROM staging_warehouse_movements m WHERE {$whereSql}");
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $sql = "
            SELECT m.*,
                   l_stg.code AS staging_location_code,
                   l_stg.name AS staging_location_name,
                   l_src.code AS source_location_code,
                   l_src.name AS source_location_name
            FROM staging_warehouse_movements m
            LEFT JOIN oms_locations l_stg ON l_stg.id = m.staging_location_id
            LEFT JOIN oms_locations l_src ON l_src.id = m.source_location_id
            WHERE {$whereSql}
            ORDER BY m.id DESC
            LIMIT {$limit} OFFSET {$offset}
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['staging_location_id'] = (int) $r['staging_location_id'];
            $r['source_location_id'] = $r['source_location_id'] !== null ? (int) $r['source_location_id'] : null;
            $r['unit_id'] = $r['unit_id'] !== null ? (int) $r['unit_id'] : null;
            $r['unit_barcode'] = $r['unit_id'] ? ('U-' . $r['unit_id']) : null;
            $r['quantity'] = (int) $r['quantity'];
        }
        unset($r);

        return [
            'items'       => $rows,
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => max(1, (int) ceil($total / $limit)),
        ];
    }
}
