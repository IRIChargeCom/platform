<?php
/**
 * Phase 4 Online Operations Hub & Smart Negative Stock Workbench Service.
 *
 * Bridges Pachin WMS barcode terminals, BIXOLON thermal print confirmation,
 * Express POP / rapid substitution, Physical Return self-healing, and
 * audited sibling-size reconciliation to Phase 2/3 OMS SSOT services.
 */

require_once __DIR__ . '/OmsDb.php';
require_once __DIR__ . '/OmsExceptions.php';
require_once __DIR__ . '/OmsLocationService.php';
require_once __DIR__ . '/LedgerService.php';
require_once __DIR__ . '/AllocationService.php';
require_once __DIR__ . '/UnitLifecycleService.php';
require_once __DIR__ . '/OutboxService.php';
require_once __DIR__ . '/SnappInboxService.php';
require_once __DIR__ . '/SnappEventProcessorService.php';
require_once __DIR__ . '/FbsReconciliationService.php';
require_once __DIR__ . '/../AtpCalculator.php';
require_once __DIR__ . '/../StagingWarehouseService.php';
require_once __DIR__ . '/../../repositories/OrderPrintQueueRepository.php';
require_once __DIR__ . '/../../repositories/ProductVariantRepository.php';

class Phase4OpsService
{
    private PDO $db;
    private OmsLocationService $locationService;
    private LedgerService $ledgerService;
    private AllocationService $allocationService;
    private UnitLifecycleService $lifecycleService;
    private OutboxService $outboxService;
    private SnappInboxService $inboxService;
    private SnappEventProcessorService $eventProcessor;
    private FbsReconciliationService $fbsReconciliationService;
    private StagingWarehouseService $stagingService;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->locationService = new OmsLocationService($db);
        $this->ledgerService = new LedgerService($db);
        $this->allocationService = new AllocationService($db);
        $this->lifecycleService = new UnitLifecycleService($db);
        $this->outboxService = new OutboxService($db);
        $this->inboxService = new SnappInboxService($db);
        $this->eventProcessor = new SnappEventProcessorService($db);
        $this->fbsReconciliationService = new FbsReconciliationService($db);
        $this->stagingService = new StagingWarehouseService($db);
    }

    // =========================================================================
    // 1. GLOBAL HUB SUMMARY, URGENT RECALLS, BARCODE & DLQ HELPERS
    // =========================================================================

    public function getHubSummary(): array
    {
        $countsSql = "
            SELECT
                SUM(CASE WHEN u.state = 'RESERVED' AND COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) = 'NORMAL' THEN 1 ELSE 0 END) AS normal_pending,
                SUM(CASE WHEN u.state = 'PICKED_AND_PACKED' AND COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) = 'NORMAL' AND u.normal_staged_at IS NOT NULL AND u.label_status = 'NONE' THEN 1 ELSE 0 END) AS normal_staged_waiting_barcode,
                SUM(CASE WHEN u.state = 'RESERVED' AND (COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) IS NULL OR COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) NOT IN ('NORMAL','FBM')) THEN 1 ELSE 0 END) AS express_pending,
                SUM(CASE WHEN u.state = 'RESERVED' AND COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) = 'FBM' THEN 1 ELSE 0 END) AS fbm_pending,
                SUM(CASE WHEN u.state = 'PICKED_AND_PACKED' AND COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) = 'NORMAL' AND u.label_status = 'ACTIVE' THEN 1 ELSE 0 END) AS ready_handover_normal,
                SUM(CASE WHEN u.state IN ('PICKED_AND_PACKED','HANDOVER_PENDING_VERIFICATION') AND (COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) IS NULL OR COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) <> 'NORMAL') THEN 1 ELSE 0 END) AS ready_handover_express,
                SUM(CASE WHEN u.state IN ('RETURN_REQUESTED','RETURN_IN_TRANSIT','RETURNED_TO_SNAPP','SNAPP_UNEXPLAINED') THEN 1 ELSE 0 END) AS return_expected
            FROM oms_units u
            LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
            WHERE u.state IN ('RESERVED','PICKED_AND_PACKED','HANDOVER_PENDING_VERIFICATION','RETURN_REQUESTED','RETURN_IN_TRANSIT','RETURNED_TO_SNAPP','SNAPP_UNEXPLAINED')
        ";
        $counts = $this->db->query($countsSql)->fetch(PDO::FETCH_ASSOC) ?: [];

        $recallItems = $this->getUrgentRecallItems();
        $dlqCount = (int) $this->db->query("SELECT COUNT(*) FROM oms_snapp_events_raw WHERE status = 'DEAD_LETTER'")->fetchColumn();
        $fbsCfg = $this->fbsReconciliationService->getReconcileConfig();
        $fbsOpenDiscCount = (int) $this->db->query("SELECT COUNT(*) FROM oms_fbs_discrepancies WHERE status IN ('OPEN','LOST_SUSPECTED')")->fetchColumn();
        $fbsReadyClaimCount = (int) $this->db->query(
            "SELECT COUNT(*) FROM oms_units u
             WHERE u.state IN ('LOST_SUSPECTED','RECEIVED_DAMAGED','RECEIVED_QC')
               AND NOT EXISTS (SELECT 1 FROM oms_claims c WHERE c.unit_id = u.id AND c.status IN ('APPROVED','PAID','REJECTED','REVERSED_FOUND'))"
        )->fetchColumn();
        $vendors = $this->getActiveVendorsOrdered();
        $cancelCounts = [
            'open_post_handover_total' => 0,
            'express_open' => 0,
            'normal_open' => 0,
            'express_new_urgent' => 0,
            'pre_handover_open' => 0,
            'last_sync_at' => null,
        ];
        if ($this->tableExists('oms_cancellation_alerts')) {
            require_once __DIR__ . '/CancellationTrackingService.php';
            $cancelCounts = (new CancellationTrackingService($this->db, $this->lifecycleService))->getSummaryCounts();
        }

        return [
            'counts' => [
                'normal_pending' => (int) ($counts['normal_pending'] ?? 0),
                'normal_staged_waiting_barcode' => (int) ($counts['normal_staged_waiting_barcode'] ?? 0),
                'express_pending' => (int) ($counts['express_pending'] ?? 0),
                'fbm_pending' => (int) ($counts['fbm_pending'] ?? 0),
                'pack_pending_total' => (int) ($counts['normal_pending'] ?? 0) + (int) ($counts['express_pending'] ?? 0) + (int) ($counts['fbm_pending'] ?? 0),
                'ready_handover_normal' => (int) ($counts['ready_handover_normal'] ?? 0),
                'ready_handover_express' => (int) ($counts['ready_handover_express'] ?? 0),
                'ready_handover_total' => (int) ($counts['ready_handover_normal'] ?? 0) + (int) ($counts['ready_handover_express'] ?? 0),
                'return_expected' => (int) ($counts['return_expected'] ?? 0),
                'urgent_recall_count' => count($recallItems),
                'dlq_count' => $dlqCount,
                'fbs_open_discrepancies_count' => $fbsOpenDiscCount,
                'fbs_ready_for_claim_count' => $fbsReadyClaimCount,
                'fbs_reconcile_mode' => $fbsCfg['oms_fbs_reconcile_mode'],
                'cancellations' => $cancelCounts,
            ],
            'cancellations' => $cancelCounts,
            'urgent_recall_items' => $recallItems,
            'vendors' => $vendors,
            'sales_channels' => $this->listSalesChannels(true),
            'warehouses' => $this->locationService->getSellableLocationsOrdered(false),
            'all_physical_warehouses' => $this->locationService->getPhysicalWarehouses(),
            'hub_settings' => $this->getHubSettings(),
        ];
    }

    public function getHubSettings(): array
    {
        $defaults = [
            'require_mobile_manual_order' => '0',
            'require_neighborhood_manual_order' => '0',
            'require_mobile_express_pop' => '0',
            'require_neighborhood_express_pop' => '0',
            'unit_barcode_print_mode' => 'BIXOLON',
        ];
        if (!$this->tableExists('system_settings')) {
            return [
                'require_mobile_manual_order' => false,
                'require_neighborhood_manual_order' => false,
                'require_mobile_express_pop' => false,
                'require_neighborhood_express_pop' => false,
                'unit_barcode_print_mode' => 'BIXOLON',
            ];
        }
        $keys = array_keys($defaults);
        $ph = implode(',', array_fill(0, count($keys), '?'));
        $stmt = $this->db->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ({$ph})");
        $stmt->execute($keys);
        $map = $defaults;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[$row['setting_key']] = (string) $row['setting_value'];
        }
        $mode = strtoupper(trim($map['unit_barcode_print_mode']));
        if (!in_array($mode, ['BIXOLON', 'THERMAL_57_SLIP'], true)) {
            $mode = 'BIXOLON';
        }
        return [
            'require_mobile_manual_order' => ($map['require_mobile_manual_order'] === '1'),
            'require_neighborhood_manual_order' => ($map['require_neighborhood_manual_order'] === '1'),
            'require_mobile_express_pop' => ($map['require_mobile_express_pop'] === '1'),
            'require_neighborhood_express_pop' => ($map['require_neighborhood_express_pop'] === '1'),
            'unit_barcode_print_mode' => $mode,
        ];
    }

    public function saveHubSettings(array $input, array $actor = []): array
    {
        $curr = $this->getHubSettings();
        $boolKeys = [
            'require_mobile_manual_order',
            'require_neighborhood_manual_order',
            'require_mobile_express_pop',
            'require_neighborhood_express_pop',
        ];
        $updates = [];
        foreach ($boolKeys as $k) {
            $val = array_key_exists($k, $input)
                ? (!empty($input[$k]) && $input[$k] !== '0' ? '1' : '0')
                : ($curr[$k] ? '1' : '0');
            $updates[$k] = $val;
        }
        $mode = strtoupper(trim((string) ($input['unit_barcode_print_mode'] ?? $curr['unit_barcode_print_mode'])));
        if (!in_array($mode, ['BIXOLON', 'THERMAL_57_SLIP'], true)) {
            $mode = 'BIXOLON';
        }
        $updates['unit_barcode_print_mode'] = $mode;

        $stmt = $this->db->prepare(
            "INSERT INTO system_settings (setting_key, setting_value, description)
             VALUES (:k, :v, :k)
             ON DUPLICATE KEY UPDATE setting_value = :v2"
        );
        foreach ($updates as $k => $v) {
            $stmt->execute([':k' => $k, ':v' => $v, ':v2' => $v]);
        }

        // Sync unit_barcode_print_mode into unified print_settings
        try {
            require_once __DIR__ . '/../../repositories/PrintSettingsRepository.php';
            $psRepo = new PrintSettingsRepository($this->db);
            $psRepo->savePrintSettings([
                'unit_barcode_print_mode' => ($mode === 'BIXOLON') ? 'BIXOLON' : 'RECEIPT_57MM',
            ]);
        } catch (Throwable $ignore) {
        }

        return $this->getHubSettings();
    }

    public function getUrgentRecallItems(): array
    {
        $sql = "
            SELECT u.id AS unit_id, u.vendor_id, u.order_number, u.ordered_sku, u.shipped_sku,
                   u.substitution_type, u.state, u.updated_at,
                   v.vendor_code, v.label AS vendor_label,
                   pv_ord.full_name AS ordered_name, pv_ord.size AS ordered_size,
                   pv_ship.full_name AS shipped_name, pv_ship.size AS shipped_size
            FROM oms_units u
            LEFT JOIN oms_vendors v ON v.id = u.vendor_id
            LEFT JOIN product_variants pv_ord ON pv_ord.sku = u.ordered_sku
            LEFT JOIN product_variants pv_ship ON pv_ship.sku = u.shipped_sku
            WHERE u.requires_urgent_fbs_recall = 1
              AND u.state = 'RETURNED_TO_SNAPP'
            ORDER BY u.updated_at DESC, u.id DESC
        ";
        return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function acknowledgeUrgentRecall(int $unitId, ?int $actorId = null, ?string $note = null): array
    {
        if ($unitId <= 0) {
            throw new OmsValidationException('شناسه سفارش (unit_id) الزامی است.');
        }
        return OmsDb::transactional($this->db, function () use ($unitId, $actorId, $note): array {
            $stmt = $this->db->prepare("SELECT * FROM oms_units WHERE id = :id FOR UPDATE");
            $stmt->execute([':id' => $unitId]);
            $unit = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$unit) {
                throw new OmsNotFoundException("واحد سفارشی #{$unitId} یافت نشد.");
            }
            if ((int) $unit['requires_urgent_fbs_recall'] === 0) {
                return ['idempotent_replay' => true, 'unit' => $unit];
            }

            $this->db->prepare("UPDATE oms_units SET requires_urgent_fbs_recall = 0 WHERE id = :id")
                ->execute([':id' => $unitId]);

            $this->db->prepare(
                "INSERT INTO oms_unit_state_logs
                    (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
                 VALUES (:uid, :st, :st, 'MANAGER_ACTION', :ref, :aid, 'PACHIN', :note)"
            )->execute([
                ':uid' => $unitId,
                ':st' => $unit['state'],
                ':ref' => 'URGENT_RECALL_ACK:' . $unitId,
                ':aid' => $actorId,
                ':note' => $note ?: 'درخواست عودت از انبار اسنپ در پنل ثبت شد',
            ]);

            return ['idempotent_replay' => false, 'unit' => $this->lifecycleService->getUnit($unitId)];
        });
    }

    public function mapVpiAndReplayDeadLetter(array $params): array
    {
        $rawEventId = (int) ($params['raw_event_id'] ?? 0);
        $vendorId = (int) ($params['vendor_id'] ?? 0);
        $vpi = trim((string) ($params['vendor_product_info_id'] ?? ''));
        $localSku = trim((string) ($params['local_sku'] ?? ''));
        $snappInvId = isset($params['snapp_inventory_product_id']) ? trim((string) $params['snapp_inventory_product_id']) : null;
        $title = isset($params['title']) ? trim((string) $params['title']) : null;

        if ($rawEventId <= 0 || $vendorId <= 0 || $vpi === '' || $localSku === '') {
            throw new OmsValidationException('شناسه رویداد، پنل فروشنده، کد VPI و SKU محلی الزامی هستند.');
        }

        $variant = $this->resolveBarcodeToVariant($localSku);
        $mapped = $this->inboxService->upsertVpiMapping(
            $vendorId,
            $vpi,
            $variant['sku'],
            $snappInvId !== '' ? $snappInvId : null,
            true
        );
        $replay = $this->eventProcessor->replayDeadLetter($rawEventId);

        return [
            'vpi_mapping' => $mapped,
            'replay' => $replay,
        ];
    }

    public function searchSkus(string $query, int $limit = 20): array
    {
        $q = ProductVariantRepository::normalizeDigits(trim($query));
        $limit = max(1, min(50, $limit));
        $params = [':exact_q' => $q];
        $searchSql = '1=1';
        if ($q !== '') {
            $searchSql = ProductVariantRepository::buildMultiWordSearchSql(
                $q,
                $params,
                ['pv.full_name', 'm.name', 'b.name', 'c.name', 'pv.size'],
                'pv.sku',
                'pv.ItemCode',
                'pfs'
            );
        }

        $hasOrbitCol = $this->columnExists('oms_locations', 'is_out_of_orbit');
        $orbitFilter = $hasOrbitCol ? ' AND loc.is_out_of_orbit = 0 ' : '';
        $stgFilter = $this->columnExists('oms_locations', 'is_staging') ? ' AND loc.is_staging = 0 AND loc.is_sellable = 1 ' : '';

        $sql = "
            SELECT pv.sku, pv.ItemCode, pv.full_name, pv.size, pv.product_id, pv.color_id,
                   pv.purchase_price, pv.base_selling_price,
                   c.name AS color_name, m.name AS model_name, b.name AS brand_name,
                   COALESCE((
                       SELECT SUM(COALESCE(bal.on_hand, inv.quantity, 0))
                       FROM oms_locations loc
                       LEFT JOIN oms_stock_balances bal ON bal.location_id = loc.id AND bal.sku = pv.sku
                       LEFT JOIN inventory inv ON inv.warehouse_id = loc.legacy_warehouse_id AND inv.sku = pv.sku
                       WHERE loc.is_sellable_online = 1 {$orbitFilter} {$stgFilter}
                   ), 0) AS current_stock,
                   COALESCE(
                       (SELECT pi.image_url FROM product_images pi WHERE pi.sku = pv.sku ORDER BY pi.sort_order ASC, pi.id ASC LIMIT 1),
                       (SELECT pi2.image_url
                        FROM product_images pi2
                        INNER JOIN product_variants pv2 ON pv2.sku = pi2.sku
                        WHERE pv2.product_id = pv.product_id AND (pv2.color_id <=> pv.color_id)
                        ORDER BY pi2.sort_order ASC, pi2.id ASC LIMIT 1)
                   ) AS image_url
            FROM product_variants pv
            LEFT JOIN products p ON p.id = pv.product_id
            LEFT JOIN models m ON m.id = p.model_id
            LEFT JOIN brands b ON b.id = p.brand_id
            LEFT JOIN colors c ON c.id = pv.color_id
            WHERE {$searchSql}
            ORDER BY CASE WHEN pv.sku = :exact_q OR CAST(pv.ItemCode AS CHAR) = :exact_q THEN 0 ELSE 1 END ASC,
                     CASE WHEN current_stock > 0 THEN 0 ELSE 1 END ASC,
                     pv.sku ASC
            LIMIT {$limit}
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['current_stock'] = (int) ($r['current_stock'] ?? 0);
        }
        unset($r);
        return $this->attachWarehouseStocksToRows($rows, 'sku');
    }

    public function resolveBarcodeToVariant(string $barcode): array
    {
        $code = ProductVariantRepository::normalizeDigits(trim($barcode));
        if ($code === '') {
            throw new OmsValidationException('بارکد یا SKU الزامی است.');
        }
        $isNumeric = ctype_digit($code) && (int) $code > 0;
        $stmt = $this->db->prepare(
            "SELECT pv.sku, pv.ItemCode, pv.product_id, pv.color_id, pv.size, pv.full_name,
                    pv.purchase_price, pv.base_selling_price,
                    p.model_id, p.brand_id,
                    m.name AS model_name, b.name AS brand_name, c.name AS color_name, c.hex_code AS color_hex,
                    COALESCE(
                        (SELECT pi.image_url FROM product_images pi WHERE pi.sku = pv.sku ORDER BY pi.sort_order ASC, pi.id ASC LIMIT 1),
                        (SELECT pi2.image_url
                         FROM product_images pi2
                         INNER JOIN product_variants pv2 ON pv2.sku = pi2.sku
                         WHERE pv2.product_id = pv.product_id AND (pv2.color_id <=> pv.color_id)
                         ORDER BY pi2.sort_order ASC, pi2.id ASC LIMIT 1)
                    ) AS image_url
             FROM product_variants pv
             LEFT JOIN products p ON p.id = pv.product_id
             LEFT JOIN models m ON m.id = p.model_id
             LEFT JOIN brands b ON b.id = p.brand_id
             LEFT JOIN colors c ON c.id = pv.color_id
             WHERE pv.sku = :sku " . ($isNumeric ? " OR pv.ItemCode = :item_code" : "") . "
             LIMIT 1"
        );
        $params = [':sku' => $code];
        if ($isNumeric) {
            $params[':item_code'] = (int) $code;
        }
        $stmt->execute($params);
        $variant = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$variant) {
            throw new OmsNotFoundException("بارکد / کد کالای «{$code}» در سیستم یافت نشد.", ['barcode' => $code]);
        }
        return $variant;
    }

    // =========================================================================
    // 2. STATION 1 — NORMAL HANDOVER + BIXOLON PRINT-CONFIRMED COMMIT
    // =========================================================================

    public function getNormalQueue(int $vendorId): array
    {
        if ($vendorId <= 0) {
            throw new OmsValidationException('شناسه پنل فروشنده الزامی است.');
        }
        $this->expireStalePrintLocks();

        $hasRtsCols = $this->columnExists('oms_units', 'rts_shipment_id');
        $hasPickupDateCol = $this->columnExists('oms_snapp_order_items', 'pickup_date');
        $rtsSelect = $hasRtsCols ? ", u.rts_shipment_id, u.dispatched_at" : ", NULL AS rts_shipment_id, NULL AS dispatched_at";
        $pickupSelect = $hasPickupDateCol ? ", oi.pickup_date" : ", NULL AS pickup_date";

        $sql = "
            SELECT u.id AS unit_id, u.vendor_id, u.order_number, u.order_item_id, u.ordered_sku,
                   u.shipped_sku, u.state, u.label_serial, u.label_status, u.source_location_id,
                   u.normal_staged_at, u.normal_staged_by,
                   u.handed_over_at, u.created_at {$rtsSelect} {$pickupSelect},
                   COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) AS shipping_type, COALESCE(oi.normal_kind, 'COMMITMENT') AS normal_kind, oi.vendor_product_info_id, COALESCE(oi.qty, 1) AS item_qty,
                   pv.ItemCode, pv.full_name, pv.size, pv.product_id, pv.color_id,
                   c.name AS color_name, m.name AS model_name,
                   l_src.code AS source_location_code,
                   usr_st.username AS staged_by_username,
                   npl.print_token AS active_print_token, npl.status AS print_lock_status,
                   COALESCE(
                       (SELECT pi.image_url FROM product_images pi WHERE pi.sku = u.ordered_sku ORDER BY pi.sort_order ASC, pi.id ASC LIMIT 1),
                       (SELECT pi2.image_url FROM product_images pi2 INNER JOIN product_variants pv2 ON pv2.sku = pi2.sku
                        WHERE pv2.product_id = pv.product_id AND (pv2.color_id <=> pv.color_id)
                        ORDER BY pi2.sort_order ASC, pi2.id ASC LIMIT 1)
                   ) AS image_url
            FROM oms_units u
            LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
            LEFT JOIN product_variants pv ON pv.sku = u.ordered_sku
            LEFT JOIN products p ON p.id = pv.product_id
            LEFT JOIN models m ON m.id = p.model_id
            LEFT JOIN colors c ON c.id = pv.color_id
            LEFT JOIN oms_locations l_src ON l_src.id = u.source_location_id
            LEFT JOIN users usr_st ON usr_st.id = u.normal_staged_by
            LEFT JOIN oms_normal_print_locks npl ON npl.unit_id = u.id AND npl.status = 'LOCKED'
            WHERE u.vendor_id = :vid
              AND COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) = 'NORMAL'
              AND u.state IN ('RESERVED','PICKED_AND_PACKED')
              AND COALESCE(LOWER(u.snapp_status), '') NOT IN ('canceled','cancelled','nfc','auto_nfc')
              AND NOT EXISTS (
                  SELECT 1 FROM orders oc
                  WHERE (oc.id = u.order_number OR (u.snapp_order_number IS NOT NULL AND u.snapp_order_number <> '' AND oc.snapp_order_number LIKE CONCAT('%', u.snapp_order_number)))
                    AND LOWER(COALESCE(oc.current_status, '')) IN ('snapp-cancelled','cancelled','canceled')
              )
              AND NOT EXISTS (
                  SELECT 1 FROM oms_cancellation_alerts ca
                  WHERE ca.vendor_id = u.vendor_id
                    AND (
                        (u.snapp_order_number IS NOT NULL AND u.snapp_order_number <> '' AND ca.order_number = u.snapp_order_number)
                        OR ca.order_number = u.order_number
                    )
                    AND (ca.sku IS NULL OR ca.sku = '' OR ca.sku = u.ordered_sku)
              )
            ORDER BY FIELD(u.state, 'RESERVED', 'PICKED_AND_PACKED'),
                     FIELD(COALESCE(oi.normal_kind, 'COMMITMENT'), 'COMMITMENT', 'NONE', 'CONSIGNMENT'),
                     u.id ASC
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':vid' => $vendorId]);
        $rows = $this->attachWarehouseStocksToRows($stmt->fetchAll(PDO::FETCH_ASSOC), 'ordered_sku');

        $commitmentDue = [];
        $consignmentDue = [];
        $stagedUnits = [];
        $packedUnits = [];
        $commTotal = 0;
        $commPacked = 0;
        $consTotal = 0;
        $consPacked = 0;

        foreach ($rows as $r) {
            $kind = ($r['normal_kind'] === 'CONSIGNMENT') ? 'CONSIGNMENT' : 'COMMITMENT';
            $isLabeledPacked = ($r['state'] === 'PICKED_AND_PACKED' && $r['label_status'] === 'ACTIVE');
            $isStagedWaitingBarcode = ($r['state'] === 'PICKED_AND_PACKED' && $r['label_status'] !== 'ACTIVE' && !empty($r['normal_staged_at']));

            if ($kind === 'CONSIGNMENT') {
                $consTotal++;
                if ($isLabeledPacked) {
                    $consPacked++;
                } elseif (!$isStagedWaitingBarcode) {
                    $consignmentDue[] = $r;
                }
            } else {
                $commTotal++;
                if ($isLabeledPacked) {
                    $commPacked++;
                } elseif (!$isStagedWaitingBarcode) {
                    $commitmentDue[] = $r;
                }
            }

            if ($isStagedWaitingBarcode) {
                $stagedUnits[] = $r;
            } elseif ($r['state'] === 'PICKED_AND_PACKED') {
                $packedUnits[] = $r;
            }
        }

        $activeRtsShipments = $this->getActiveNormalRtsShipments($vendorId);

        return [
            'vendor_id' => $vendorId,
            'commitment_due' => $commitmentDue,
            'consignment_due' => $consignmentDue,
            'staged_units' => $stagedUnits,
            'packed_units' => $packedUnits,
            'active_rts_shipments' => $activeRtsShipments,
            'summary' => [
                'commitment_total' => $commTotal,
                'commitment_packed' => $commPacked,
                'consignment_total' => $consTotal,
                'consignment_packed' => $consPacked,
                'staged_count' => count($stagedUnits),
                'total_due' => $commTotal + $consTotal,
                'total_scanned' => $commPacked + $consPacked,
                'packed_ready_count' => count($packedUnits),
                'unassigned_packed_count' => count(array_filter($packedUnits, static fn($u) => empty($u['rts_shipment_id']) && ($u['label_status'] ?? '') === 'ACTIVE')),
                'rts_pending_gate_count' => array_sum(array_map(static fn($s) => max(0, (int) $s['unit_count'] - (int) $s['scanned_count']), $activeRtsShipments)),
            ],
        ];
    }

    public function normalScanLock(array $params): array
    {
        $vendorId = (int) ($params['vendor_id'] ?? 0);
        $barcode = trim((string) ($params['barcode'] ?? ($params['scanned_sku'] ?? '')));
        $mode = strtoupper(trim((string) ($params['mode'] ?? 'AUTO')));
        $expectedUnitId = isset($params['expected_unit_id']) && $params['expected_unit_id'] !== '' ? (int) $params['expected_unit_id'] : null;
        $allowAdhocConsignment = !empty($params['allow_adhoc_consignment']);
        $allowNoBarcode = !empty($params['allow_no_barcode']);
        $requestedSerial = isset($params['snapp_label_serial']) ? trim((string) $params['snapp_label_serial']) : '';
        $skipPrintQueue = !empty($params['skip_print_queue']);
        $overrideLocId = isset($params['source_location_id']) && $params['source_location_id'] !== '' ? (int) $params['source_location_id'] : null;
        $actorInfo = $this->resolveActorInfo(isset($params['actor_id']) ? (int) $params['actor_id'] : null, $params['actor_username'] ?? null);
        $actorId = $actorInfo['id'];

        if ($barcode !== '' && preg_match('/^U[\-\s]?(\d+)$/i', ProductVariantRepository::normalizeDigits($barcode), $um)) {
            $parsedUnitId = (int) $um[1];
            $uLookup = $this->db->prepare("SELECT id, vendor_id, ordered_sku, shipped_sku FROM oms_units WHERE id = :uid LIMIT 1");
            $uLookup->execute([':uid' => $parsedUnitId]);
            $uRow = $uLookup->fetch(PDO::FETCH_ASSOC);
            if (!$uRow) {
                throw new OmsNotFoundException("برچسب واحد U-{$parsedUnitId} در سیستم یافت نشد.");
            }
            $expectedUnitId = (int) $uRow['id'];
            $barcode = (string) ($uRow['shipped_sku'] ?: $uRow['ordered_sku']);
            if ($vendorId <= 0) {
                $vendorId = (int) $uRow['vendor_id'];
            }
        }

        if ($expectedUnitId !== null && ($barcode === '' || $allowNoBarcode)) {
            $uSkuStmt = $this->db->prepare("SELECT ordered_sku, vendor_id FROM oms_units WHERE id = :uid LIMIT 1");
            $uSkuStmt->execute([':uid' => $expectedUnitId]);
            $uMeta = $uSkuStmt->fetch(PDO::FETCH_ASSOC);
            if ($uMeta) {
                $barcode = (string) $uMeta['ordered_sku'];
                if ($vendorId <= 0) {
                    $vendorId = (int) $uMeta['vendor_id'];
                }
            }
        }

        if ($vendorId <= 0 || $barcode === '') {
            throw new OmsValidationException('vendor_id و بارکد کالا الزامی است.');
        }

        $scannedVariant = $this->resolveBarcodeToVariant($barcode);
        $scannedSku = $scannedVariant['sku'];

        return OmsDb::transactional($this->db, function () use (
            $vendorId,
            $scannedVariant,
            $scannedSku,
            $mode,
            $expectedUnitId,
            $allowAdhocConsignment,
            $requestedSerial,
            $skipPrintQueue,
            $overrideLocId,
            $actorId
        ): array {
            $this->expireStalePrintLocks();

            $vendorStmt = $this->db->prepare("SELECT * FROM oms_vendors WHERE id = :id LIMIT 1");
            $vendorStmt->execute([':id' => $vendorId]);
            $vendor = $vendorStmt->fetch(PDO::FETCH_ASSOC);
            if (!$vendor) {
                throw new OmsNotFoundException("پنل فروشنده #{$vendorId} یافت نشد.");
            }

            $unit = null;
            if ($expectedUnitId !== null) {
                $uStmt = $this->db->prepare(
                    "SELECT u.*, COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) AS shipping_type, COALESCE(oi.normal_kind, 'COMMITMENT') AS normal_kind, pv.product_id AS ord_product_id,
                            pv.color_id AS ord_color_id, pv.size AS ord_size, pv.full_name AS ord_name
                     FROM oms_units u
                     LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
                     LEFT JOIN product_variants pv ON pv.sku = u.ordered_sku
                     WHERE u.id = :uid AND u.vendor_id = :vid
                     FOR UPDATE"
                );
                $uStmt->execute([':uid' => $expectedUnitId, ':vid' => $vendorId]);
                $unit = $uStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                if (!$unit) {
                    throw new OmsNotFoundException("واحد سفارشی #{$expectedUnitId} برای این پنل یافت نشد.");
                }
                if ($unit['shipping_type'] !== 'NORMAL') {
                    throw new OmsValidationException("واحد #{$expectedUnitId} از نوع Normal نیست.");
                }
                $isStagedUnlabeled = ($unit['state'] === 'PICKED_AND_PACKED' && !empty($unit['normal_staged_at']) && ($unit['label_status'] ?? 'NONE') === 'NONE');
                if ($unit['state'] !== 'RESERVED' && !$isStagedUnlabeled) {
                    throw new InvalidStateTransitionException("واحد #{$expectedUnitId} در وضعیت {$unit['state']} است.");
                }
                if ($unit['ordered_sku'] !== $scannedSku) {
                    $ordSize = $unit['ord_size'] ?: $unit['ordered_sku'];
                    $scanSize = $scannedVariant['size'] ?: $scannedSku;
                    throw new SubstitutionForbiddenInNormalException(
                        "جایگزینی سایز در ارسال Normal اکیداً ممنوع است! (سفارش: {$ordSize} | اسکن‌شده: {$scanSize})",
                        [
                            'unit_id' => (int) $unit['id'],
                            'ordered_sku' => $unit['ordered_sku'],
                            'scanned_sku' => $scannedSku,
                            'ordered_size' => $ordSize,
                            'scanned_size' => $scanSize,
                        ]
                    );
                }
            } else {
                // Auto-match oldest open RESERVED NORMAL unit matching exact SKU and not currently print-locked
                $kindFilter = ($mode === 'CONSIGNMENT') ? " AND oi.normal_kind = 'CONSIGNMENT' " : (($mode === 'COMMITMENT') ? " AND (oi.normal_kind IS NULL OR oi.normal_kind IN ('COMMITMENT','NONE')) " : "");
                $mStmt = $this->db->prepare(
                    "SELECT u.*, COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) AS shipping_type, COALESCE(oi.normal_kind, 'COMMITMENT') AS normal_kind
                     FROM oms_units u
                     LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
                     LEFT JOIN oms_normal_print_locks npl ON npl.unit_id = u.id AND npl.status = 'LOCKED'
                     WHERE u.vendor_id = :vid
                       AND (
                           u.state = 'RESERVED'
                           OR (u.state = 'PICKED_AND_PACKED' AND u.normal_staged_at IS NOT NULL AND u.label_status = 'NONE')
                       )
                       AND COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) = 'NORMAL'
                       AND u.ordered_sku = :sku
                       AND npl.id IS NULL
                       {$kindFilter}
                     ORDER BY FIELD(u.state, 'PICKED_AND_PACKED', 'RESERVED'),
                              FIELD(COALESCE(oi.normal_kind, 'COMMITMENT'), 'COMMITMENT', 'NONE', 'CONSIGNMENT'), u.id ASC
                     LIMIT 1
                     FOR UPDATE"
                );
                $mStmt->execute([':vid' => $vendorId, ':sku' => $scannedSku]);
                $unit = $mStmt->fetch(PDO::FETCH_ASSOC) ?: null;

                // HARD BLOCK CHECK: If no exact match, check if vendor has a pending NORMAL unit of the SAME model+color in a DIFFERENT size!
                if (!$unit && $scannedVariant['product_id']) {
                    $sibStmt = $this->db->prepare(
                        "SELECT u.id, u.ordered_sku, pv.size AS ord_size, pv.full_name AS ord_name
                         FROM oms_units u
                         LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
                         INNER JOIN product_variants pv ON pv.sku = u.ordered_sku
                         LEFT JOIN oms_normal_print_locks npl ON npl.unit_id = u.id AND npl.status = 'LOCKED'
                         WHERE u.vendor_id = :vid
                           AND u.state = 'RESERVED'
                           AND COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) = 'NORMAL'
                           AND pv.product_id = :pid
                           AND (pv.color_id <=> :cid)
                           AND u.ordered_sku <> :sku
                           AND npl.id IS NULL
                         ORDER BY u.id ASC
                         LIMIT 1"
                    );
                    $sibStmt->execute([
                        ':vid' => $vendorId,
                        ':pid' => (int) $scannedVariant['product_id'],
                        ':cid' => $scannedVariant['color_id'],
                        ':sku' => $scannedSku,
                    ]);
                    $siblingDue = $sibStmt->fetch(PDO::FETCH_ASSOC);
                    if ($siblingDue) {
                        $ordSize = $siblingDue['ord_size'] ?: $siblingDue['ordered_sku'];
                        $scanSize = $scannedVariant['size'] ?: $scannedSku;
                        throw new SubstitutionForbiddenInNormalException(
                            "جایگزینی سایز در ارسال Normal اکیداً ممنوع است! (سفارش: {$ordSize} | اسکن‌شده: {$scanSize})",
                            [
                                'expected_unit_id' => (int) $siblingDue['id'],
                                'ordered_sku' => $siblingDue['ordered_sku'],
                                'scanned_sku' => $scannedSku,
                                'ordered_size' => $ordSize,
                                'scanned_size' => $scanSize,
                            ]
                        );
                    }
                }

                // Ad-hoc CONSIGNMENT creation if requested/mode=CONSIGNMENT
                if (!$unit && ($mode === 'CONSIGNMENT' || $allowAdhocConsignment)) {
                    $unit = $this->createAdhocNormalConsignmentUnit($vendorId, $scannedSku, $actorId);
                }

                if (!$unit) {
                    throw new OmsNotFoundException(
                        "هیچ تعهد Normal باز برای کد {$scannedSku} یافت نشد.",
                        ['sku' => $scannedSku, 'vendor_id' => $vendorId]
                    );
                }
            }

            $unitId = (int) $unit['id'];

            // Ensure unit isn't already locked by another active print lock
            $chkLock = $this->db->prepare("SELECT id FROM oms_normal_print_locks WHERE unit_id = :uid AND status = 'LOCKED' LIMIT 1 FOR UPDATE");
            $chkLock->execute([':uid' => $unitId]);
            if ($chkLock->fetchColumn()) {
                throw new OmsDomainException('این جفت هم‌اکنون در صف چاپ قفل شده است.', 409, 'PRINT_LOCK_CONFLICT');
            }

            // Resolve source warehouse via dynamic priority (or already-picked source_location_id if staged)
            $isAlreadyStaged = ($unit['state'] === 'PICKED_AND_PACKED' && !empty($unit['normal_staged_at']));
            $sourceLoc = $isAlreadyStaged && !empty($unit['source_location_id'])
                ? $this->locationService->getById((int) $unit['source_location_id'])
                : $this->resolveSourceLocationForSku($scannedSku, $unit['reservation_id'] ? (int) $unit['reservation_id'] : null, $overrideLocId);

            // Reserve real 8-char Snapp warehouse barcode (fallback: short <=10-char horizontal-safe code, never 21-char)
            $snappLblInfo = $this->resolveRealSnappWarehouseBarcode((string) ($vendor['vendor_code'] ?? ''), $scannedSku, (string) ($unit['snapp_order_number'] ?? $unit['order_number'] ?? ''));
            $labelSerial = $requestedSerial !== ''
                ? $this->reserveNextSnappSerial($vendor['vendor_code'], $unitId, $requestedSerial)
                : ($snappLblInfo['barcode'] ?? $this->reserveNextSnappSerial($vendor['vendor_code'], $unitId, ''));

            $printToken = bin2hex(random_bytes(16));
            $printQueueId = null;
            if (!$skipPrintQueue) {
                $repo = new OrderPrintQueueRepository($this->db);
                $printQueueId = $repo->enqueueWarehouseLabels([
                    'print_type' => 'WAREHOUSE_LABEL',
                    'order_id' => $unit['order_number'] ?: ('UNIT-' . $unitId),
                    'snapp_order_number' => $unit['order_number'] ?: ('UNIT-' . $unitId),
                    'inventory_product_id' => $snappLblInfo['inventory_product_id'] ?? '',
                    'buyer_name' => $vendor['label'] ?: 'اسنپ‌شاپ',
                    'product_name' => $scannedVariant['full_name'],
                    'snapp_title' => $snappLblInfo['snapp_title'] ?? '',
                    'sku' => $scannedSku,
                    'panel_label' => $vendor['label'],
                    'pickup_time' => $snappLblInfo['pickup_time'] ?? date('Y-m-d'),
                    'labels' => [[
                        'barcode' => $labelSerial,
                        'product_name' => $scannedVariant['full_name'],
                        'snapp_title' => $snappLblInfo['snapp_title'] ?? '',
                        'sku' => $scannedSku,
                        'panel_label' => $vendor['label'],
                        'pickup_time' => $snappLblInfo['pickup_time'] ?? date('Y-m-d'),
                    ]],
                ]);
            }

            $ins = $this->db->prepare(
                "INSERT INTO oms_normal_print_locks
                    (print_token, unit_id, vendor_id, scanned_sku, source_location_id, snapp_label_serial, print_queue_id, status, actor_id, expires_at)
                 VALUES
                    (:token, :uid, :vid, :sku, :loc_id, :serial, :pq_id, 'LOCKED', :aid, DATE_ADD(NOW(), INTERVAL 120 SECOND))"
            );
            $ins->execute([
                ':token' => $printToken,
                ':uid' => $unitId,
                ':vid' => $vendorId,
                ':sku' => $scannedSku,
                ':loc_id' => $sourceLoc['id'],
                ':serial' => $labelSerial,
                ':pq_id' => $printQueueId > 0 ? $printQueueId : null,
                ':aid' => $actorId,
            ]);

            return [
                'print_token' => $printToken,
                'print_queue_id' => $printQueueId > 0 ? $printQueueId : null,
                'unit_id' => $unitId,
                'order_number' => $unit['order_number'],
                'normal_kind' => $unit['normal_kind'] ?? 'COMMITMENT',
                'scanned_sku' => $scannedSku,
                'variant' => $scannedVariant,
                'source_location' => $sourceLoc,
                'snapp_label_serial' => $labelSerial,
                'label_payload' => [
                    'barcode' => $labelSerial,
                    'product_name' => $scannedVariant['full_name'],
                    'sku' => $scannedSku,
                    'size' => $scannedVariant['size'],
                    'panel_label' => $vendor['label'],
                    'vendor_code' => $vendor['vendor_code'],
                    'order_number' => $unit['order_number'],
                ],
            ];
        });
    }

    public function normalCheckPrintStatus(string $printToken): array
    {
        $printToken = trim($printToken);
        if ($printToken === '') {
            throw new OmsValidationException('توکن چاپ الزامی است.');
        }
        $stmt = $this->db->prepare(
            "SELECT npl.*, pq.status AS queue_status, pq.last_error AS queue_error, pq.printed_at
             FROM oms_normal_print_locks npl
             LEFT JOIN order_print_queue pq ON pq.id = npl.print_queue_id
             WHERE npl.print_token = :token
             LIMIT 1"
        );
        $stmt->execute([':token' => $printToken]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new OmsNotFoundException('قفل چاپ مورد نظر یافت نشد.');
        }
        return [
            'print_token' => $row['print_token'],
            'lock_status' => $row['status'],
            'queue_status' => $row['queue_status'] ?? 'PENDING',
            'queue_error' => $row['queue_error'],
            'printed_at' => $row['printed_at'],
            'unit_id' => (int) $row['unit_id'],
            'snapp_label_serial' => $row['snapp_label_serial'],
        ];
    }

    public function normalConfirmPrint(array $params): array
    {
        $printToken = trim((string) ($params['print_token'] ?? ''));
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;
        if ($printToken === '') {
            throw new OmsValidationException('توکن چاپ الزامی است.');
        }

        return OmsDb::transactional($this->db, function () use ($printToken, $actorId): array {
            $stmt = $this->db->prepare("SELECT * FROM oms_normal_print_locks WHERE print_token = :token FOR UPDATE");
            $stmt->execute([':token' => $printToken]);
            $lock = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$lock) {
                throw new OmsNotFoundException("قفل چاپ {$printToken} یافت نشد.");
            }
            if ($lock['status'] === 'CONFIRMED') {
                return [
                    'idempotent_replay' => true,
                    'print_token' => $printToken,
                    'unit' => $this->lifecycleService->getUnit((int) $lock['unit_id']),
                ];
            }
            if ($lock['status'] !== 'LOCKED') {
                throw new InvalidStateTransitionException(
                    "قفل چاپ {$printToken} در وضعیت {$lock['status']} است و قابل تایید نیست.",
                    ['print_token' => $printToken, 'status' => $lock['status']]
                );
            }

            $lockedUnit = $this->lifecycleService->getUnit((int) $lock['unit_id']);
            $effActor = $this->resolveActorInfo($actorId ?? ($lock['actor_id'] !== null ? (int) $lock['actor_id'] : null));
            $wasAlreadyStaged = ($lockedUnit['state'] === 'PICKED_AND_PACKED' && !empty($lockedUnit['normal_staged_at']) && ($lockedUnit['label_status'] ?? 'NONE') === 'NONE');
            if ($wasAlreadyStaged) {
                $lblRes = $this->lifecycleService->assignOrReprintLabel(
                    (int) $lock['unit_id'],
                    (string) $lock['snapp_label_serial'],
                    $actorId ?? ($lock['actor_id'] !== null ? (int) $lock['actor_id'] : null),
                    "norm_confirm:{$printToken}",
                    'PACHIN'
                );
                $pickResult = ['unit' => $lblRes['unit'], 'movement' => null, 'payable' => null];
            } else {
                $pickResult = $this->lifecycleService->scanPickUnit([
                    'unit_id' => (int) $lock['unit_id'],
                    'scanned_sku' => $lock['scanned_sku'],
                    'source_location_id' => (int) $lock['source_location_id'],
                    'substitution_type' => 'NONE',
                    'label_serial' => $lock['snapp_label_serial'],
                    'actor_id' => $actorId ?? ($lock['actor_id'] !== null ? (int) $lock['actor_id'] : null),
                    'actor_source' => 'PACHIN',
                    'idempotency_key' => "norm_confirm:{$printToken}",
                ]);
                if (empty($lockedUnit['staging_location_id'])) {
                    $this->stagingService->recordStagingIn([
                        'unit_id'            => (int) $lock['unit_id'],
                        'sku'                => (string) $lock['scanned_sku'],
                        'flow_type'          => 'NORMAL',
                        'source_location_id' => (int) $lock['source_location_id'],
                        'order_number'       => $lockedUnit['order_number'] ?? null,
                        'actor_id'           => $effActor['id'],
                        'actor_username'     => $effActor['username'],
                        'note'               => 'کنارگذاری خودکار هنگام چاپ لیبل انبار (Normal)',
                        'idempotency_key'    => 'stg_in:u' . (int) $lock['unit_id'] . ':norm',
                    ]);
                }
            }
            $this->stampUnitActorAudit((int) $lock['unit_id'], $effActor);

            $this->db->prepare(
                "UPDATE oms_normal_print_locks SET status = 'CONFIRMED', confirmed_at = NOW() WHERE id = :id"
            )->execute([':id' => (int) $lock['id']]);

            if (!empty($lock['print_queue_id'])) {
                $this->db->prepare(
                    "UPDATE order_print_queue SET status = 'PRINTED', printed_at = COALESCE(printed_at, NOW()) WHERE id = :qid AND status IN ('PENDING','PRINTING')"
                )->execute([':qid' => (int) $lock['print_queue_id']]);
            }

            return [
                'idempotent_replay' => false,
                'print_token' => $printToken,
                'unit' => $pickResult['unit'],
                'movement' => $pickResult['movement'] ?? null,
                'payable' => $pickResult['payable'] ?? null,
            ];
        });
    }

    public function normalRollbackPrint(array $params): array
    {
        $printToken = trim((string) ($params['print_token'] ?? ''));
        $reason = trim((string) ($params['reason'] ?? 'BIXOLON print failed or cancelled'));
        if ($printToken === '') {
            throw new OmsValidationException('توکن چاپ الزامی است.');
        }

        return OmsDb::transactional($this->db, function () use ($printToken, $reason): array {
            $stmt = $this->db->prepare("SELECT * FROM oms_normal_print_locks WHERE print_token = :token FOR UPDATE");
            $stmt->execute([':token' => $printToken]);
            $lock = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$lock) {
                throw new OmsNotFoundException("قفل چاپ {$printToken} یافت نشد.");
            }
            if ($lock['status'] === 'CONFIRMED') {
                throw new InvalidStateTransitionException('قفل چاپ قبلاً تایید شده و قابل بازگشت نیست.');
            }
            if ($lock['status'] === 'ROLLED_BACK') {
                return ['idempotent_replay' => true, 'print_token' => $printToken, 'status' => 'ROLLED_BACK'];
            }

            $this->db->prepare(
                "UPDATE oms_normal_print_locks SET status = 'ROLLED_BACK', error_message = :err WHERE id = :id"
            )->execute([':err' => mb_substr($reason, 0, 250), ':id' => (int) $lock['id']]);

            if (!empty($lock['print_queue_id'])) {
                $this->db->prepare(
                    "UPDATE order_print_queue SET status = 'FAILED', last_error = :err WHERE id = :qid AND status IN ('PENDING','PRINTING')"
                )->execute([':err' => mb_substr($reason, 0, 500), ':qid' => (int) $lock['print_queue_id']]);
            }

            return [
                'idempotent_replay' => false,
                'print_token' => $printToken,
                'unit_id' => (int) $lock['unit_id'],
                'released_serial' => $lock['snapp_label_serial'],
                'status' => 'ROLLED_BACK',
            ];
        });
    }

    public function normalReprintLabel(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        $sameSerial = !empty($params['same_serial']);
        $newSerial = isset($params['new_label_serial']) ? trim((string) $params['new_label_serial']) : '';
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;
        $skipPrintQueue = !empty($params['skip_print_queue']);

        if ($unitId <= 0) {
            throw new OmsValidationException('شناسه واحد سفارشی الزامی است.');
        }

        return OmsDb::transactional($this->db, function () use ($unitId, $sameSerial, $newSerial, $actorId, $skipPrintQueue): array {
            $unit = $this->lifecycleService->getUnit($unitId);
            $vendor = $this->resolveVendorByIdOrPrimary(!empty($unit['vendor_id']) ? (int) $unit['vendor_id'] : null)
                ?: ['id' => null, 'vendor_code' => '', 'label' => 'اسنپ‌شاپ'];

            $targetSerial = $unit['label_serial'] ?: '';
            if ($sameSerial && $targetSerial !== '') {
                // Safe same-serial reprint: log reprint event without violating active_label_serial unique constraint
                $this->db->prepare(
                    "INSERT INTO oms_unit_state_logs
                        (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
                     VALUES (:uid, :st, :st, 'MANAGER_ACTION', :ref, :aid, 'PACHIN', :note)"
                )->execute([
                    ':uid' => $unitId,
                    ':st' => $unit['state'],
                    ':ref' => 'REPRINT_SAME:' . uniqid('', true),
                    ':aid' => $actorId,
                    ':note' => "Same-serial BIXOLON reprint ({$targetSerial})",
                ]);
                $res = ['unit' => $unit, 'voided_label' => null, 'reprinted_serial' => $targetSerial];
            } else {
                $replacement = $newSerial !== '' ? $newSerial : $this->reserveNextSnappSerial($vendor['vendor_code'], $unitId);
                $assigned = $this->lifecycleService->assignOrReprintLabel(
                    $unitId,
                    $replacement,
                    $actorId,
                    'reprint:' . uniqid('', true),
                    'PACHIN'
                );
                $res = [
                    'unit' => $assigned['unit'],
                    'voided_label' => $assigned['voided_label'],
                    'reprinted_serial' => $replacement,
                ];
            }

            $sku = $res['unit']['shipped_sku'] ?: $res['unit']['ordered_sku'];
            $variant = $this->resolveBarcodeToVariant($sku);
            $snappLblInfo = $this->resolveRealSnappWarehouseBarcode((string) ($vendor['vendor_code'] ?? ''), $sku, (string) ($res['unit']['snapp_order_number'] ?? $res['unit']['order_number'] ?? ''));
            $printBarcode = $snappLblInfo['barcode'] ?? (mb_strlen((string) $res['reprinted_serial']) <= 12 ? (string) $res['reprinted_serial'] : $this->buildShortSafeLabelSerial($unitId));
            $printQueueId = null;
            if (!$skipPrintQueue) {
                $repo = new OrderPrintQueueRepository($this->db);
                $printQueueId = $repo->enqueueWarehouseLabels([
                    'print_type' => 'WAREHOUSE_LABEL',
                    'order_id' => $res['unit']['order_number'] ?: ('UNIT-' . $unitId),
                    'snapp_order_number' => $res['unit']['order_number'] ?: ('UNIT-' . $unitId),
                    'inventory_product_id' => $snappLblInfo['inventory_product_id'] ?? '',
                    'buyer_name' => $vendor['label'],
                    'product_name' => $variant['full_name'],
                    'snapp_title' => $snappLblInfo['snapp_title'] ?? '',
                    'sku' => $sku,
                    'panel_label' => $vendor['label'],
                    'pickup_time' => $snappLblInfo['pickup_time'] ?? date('Y-m-d'),
                    'labels' => [[
                        'barcode' => $printBarcode,
                        'product_name' => $variant['full_name'],
                        'snapp_title' => $snappLblInfo['snapp_title'] ?? '',
                        'sku' => $sku,
                        'panel_label' => $vendor['label'],
                        'pickup_time' => $snappLblInfo['pickup_time'] ?? date('Y-m-d'),
                    ]],
                ]);
            }
            $res['print_queue_id'] = $printQueueId;
            $res['printed_barcode'] = $printBarcode;
            $res['barcode_source'] = !empty($snappLblInfo['barcode']) ? 'SNAPP' : 'INTERNAL_SHORT';
            return $res;
        });
    }

    public function normalBatchHandover(array $params): array
    {
        $vendorId = (int) ($params['vendor_id'] ?? 0);
        $unitIds = isset($params['unit_ids']) && is_array($params['unit_ids']) ? array_map('intval', $params['unit_ids']) : [];
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;
        $batchKey = trim((string) ($params['idempotency_key'] ?? ('batch_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)))));

        if ($vendorId <= 0) {
            throw new OmsValidationException('شناسه پنل فروشنده الزامی است.');
        }

        return OmsDb::transactional($this->db, function () use ($vendorId, $unitIds, $actorId, $batchKey): array {
            $sql = "
                SELECT u.id, u.order_number, u.ordered_sku, u.shipped_sku, u.source_location_id, u.staging_location_id, u.label_serial
                FROM oms_units u
                LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
                WHERE u.vendor_id = :vid
                  AND u.state = 'PICKED_AND_PACKED'
                  AND u.label_status = 'ACTIVE'
                  AND COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) = 'NORMAL'
            ";
            $execParams = [':vid' => $vendorId];
            if (!empty($unitIds)) {
                $ph = implode(',', array_fill(0, count($unitIds), '?'));
                $stmt = $this->db->prepare(
                    "SELECT u.id, u.order_number, u.ordered_sku, u.shipped_sku, u.source_location_id, u.staging_location_id, u.label_serial
                     FROM oms_units u
                     LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
                     WHERE u.vendor_id = ?
                       AND u.state = 'PICKED_AND_PACKED'
                       AND u.label_status = 'ACTIVE'
                       AND COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) = 'NORMAL'
                       AND u.id IN ({$ph})
                     FOR UPDATE"
                );
                $stmt->execute(array_merge([$vendorId], $unitIds));
            } else {
                $stmt = $this->db->prepare($sql . " FOR UPDATE");
                $stmt->execute($execParams);
            }
            $units = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($units)) {
                throw new OmsValidationException('هیچ کالای لیبل‌خورده (PICKED_AND_PACKED) برای تحویل به اسنپ وجود ندارد.');
            }

            $handedOver = [];
            $orderNumbers = [];
            foreach ($units as $u) {
                $uid = (int) $u['id'];
                if (!empty($u['staging_location_id'])) {
                    $this->stagingService->recordStagingOut([
                        'unit_id'            => $uid,
                        'movement_type'      => StagingWarehouseService::MOVEMENT_OUT_HANDOVER,
                        'flow_type'          => 'NORMAL',
                        'sku'                => (string) ($u['shipped_sku'] ?: $u['ordered_sku']),
                        'source_location_id' => !empty($u['source_location_id']) ? (int) $u['source_location_id'] : null,
                        'order_number'       => $u['order_number'] ?? null,
                        'actor_id'           => $actorId,
                        'note'               => "خروج بابت تحویل محموله Normal ({$batchKey})",
                        'idempotency_key'    => "stg_out_batch:{$batchKey}:u{$uid}",
                    ]);
                }
                $res = $this->lifecycleService->handoverUnit([
                    'unit_id' => $uid,
                    'batch_handover_confirmed' => true,
                    'actor_id' => $actorId,
                    'actor_source' => 'PACHIN',
                    'idempotency_key' => "norm_handover:{$batchKey}:u{$uid}",
                    'note' => "Normal batch handover ({$batchKey})",
                ]);
                $handedOver[] = $res['unit'];
                if (!empty($u['order_number'])) {
                    $orderNumbers[$u['order_number']] = true;
                }
            }

            $this->outboxService->enqueue(
                'SNAPP',
                'SNAPP_READY_TO_SHIP_BATCH',
                "vendor:{$vendorId}:batch:{$batchKey}",
                [
                    'vendor_id' => $vendorId,
                    'batch_key' => $batchKey,
                    'unit_ids' => array_column($units, 'id'),
                    'order_numbers' => array_keys($orderNumbers),
                    'handed_over_at' => date('Y-m-d H:i:s'),
                ],
                "rts_batch:{$vendorId}:{$batchKey}",
                null,
                OutboxService::PRIORITY_HIGH
            );

            return [
                'batch_key' => $batchKey,
                'handed_over_count' => count($handedOver),
                'units' => $handedOver,
            ];
        });
    }

    public function getActiveNormalRtsShipments(int $vendorId): array
    {
        if (!$this->tableExists('oms_normal_rts_shipments')) {
            return [];
        }
        $stmt = $this->db->prepare(
            "SELECT s.*, v.label AS vendor_label, v.vendor_code
             FROM oms_normal_rts_shipments s
             LEFT JOIN oms_vendors v ON v.id = s.vendor_id
             WHERE s.vendor_id = :vid AND s.status IN ('CREATED','SCANNING')
             ORDER BY s.id DESC"
        );
        $stmt->execute([':vid' => $vendorId]);
        $shipments = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($shipments)) {
            return [];
        }

        $ids = array_map(static fn($s) => (int) $s['id'], $shipments);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $uStmt = $this->db->prepare(
            "SELECT u.id AS unit_id, u.rts_shipment_id, u.order_number, u.ordered_sku, u.shipped_sku,
                    u.label_serial, u.state, u.dispatched_at, u.handed_over_at,
                    u.gate_scan_username, u.gate_scan_manual_reason,
                    pv.full_name, pv.size, c.name AS color_name
             FROM oms_units u
             LEFT JOIN product_variants pv ON pv.sku = COALESCE(u.shipped_sku, u.ordered_sku)
             LEFT JOIN colors c ON c.id = pv.color_id
             WHERE u.rts_shipment_id IN ({$ph})
             ORDER BY (u.state = 'IN_TRANSIT_TO_SNAPP') ASC, u.id ASC"
        );
        $uStmt->execute($ids);
        $unitsByShipment = [];
        foreach ($uStmt->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $unitsByShipment[(int) $u['rts_shipment_id']][] = $u;
        }

        foreach ($shipments as &$s) {
            $sid = (int) $s['id'];
            $s['id'] = $sid;
            $s['shipment_code'] = $s['batch_key'];
            $s['vendor_id'] = (int) $s['vendor_id'];
            $s['unit_count'] = (int) $s['unit_count'];
            $s['scanned_count'] = (int) $s['scanned_count'];
            $s['units'] = $unitsByShipment[$sid] ?? [];
        }
        return $shipments;
    }

    public function normalCreateRtsShipment(array $params): array
    {
        $vendorId = (int) ($params['vendor_id'] ?? 0);
        $pickupDate = trim((string) ($params['pickup_date'] ?? date('Y-m-d')));
        $vehicleType = trim((string) ($params['vehicle_type'] ?? 'motorcycle'));
        $unitIds = isset($params['unit_ids']) && is_array($params['unit_ids']) ? array_values(array_filter(array_map('intval', $params['unit_ids']), static fn($id) => $id > 0)) : [];
        $snappResponse = $params['snapp_response'] ?? null;
        $actorInfo = $this->resolveActorInfo(isset($params['actor_id']) ? (int) $params['actor_id'] : null, $params['actor_username'] ?? null);

        if ($vendorId <= 0) {
            throw new OmsValidationException('شناسه پنل فروشنده الزامی است.');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $pickupDate)) {
            throw new OmsValidationException('فرمت تاریخ تحویل باید YYYY-MM-DD باشد.');
        }
        if (!in_array($vehicleType, ['motorcycle', 'pickup_truck'], true)) {
            $vehicleType = 'motorcycle';
        }

        $todayStr = date('Y-m-d');
        $batchKey = 'RTS-' . $vendorId . '-' . str_replace('-', '', $pickupDate) . '-' . strtoupper(bin2hex(random_bytes(3)));

        return OmsDb::transactional($this->db, function () use (
            $vendorId,
            $pickupDate,
            $todayStr,
            $vehicleType,
            $unitIds,
            $snappResponse,
            $actorInfo,
            $batchKey
        ): array {
            $hasPickupDateCol = $this->columnExists('oms_snapp_order_items', 'pickup_date');
            $hasRtsCol = $this->columnExists('oms_units', 'rts_shipment_id');
            $rtsFilter = $hasRtsCol ? " AND u.rts_shipment_id IS NULL " : "";

            if (!empty($unitIds)) {
                $ph = implode(',', array_fill(0, count($unitIds), '?'));
                $stmt = $this->db->prepare(
                    "SELECT u.id, u.order_number, u.ordered_sku, u.label_serial" . ($hasPickupDateCol ? ", oi.pickup_date" : ", NULL AS pickup_date") . "
                     FROM oms_units u
                     LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
                     WHERE u.vendor_id = ?
                       AND u.state = 'PICKED_AND_PACKED'
                       AND u.label_status = 'ACTIVE'
                       AND COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) = 'NORMAL'
                       {$rtsFilter}
                       AND u.id IN ({$ph})
                     FOR UPDATE"
                );
                $stmt->execute(array_merge([$vendorId], $unitIds));
                $units = $stmt->fetchAll(PDO::FETCH_ASSOC);

                // STRICT PANEL ISOLATION GUARDRAIL: reject mixed-panel or invalid unit_ids
                $foundIds = array_map('intval', array_column($units, 'id'));
                $missingIds = array_values(array_diff(array_unique($unitIds), $foundIds));
                if (!empty($missingIds)) {
                    throw new OmsValidationException(
                        'برخی از کالاهای انتخاب‌شده متعلق به این پنل نیستند یا آماده/بدون محموله نیستند (ID: ' . implode(', ', $missingIds) . ').'
                    );
                }
            } else {
                $dateCond = '';
                $execParams = [':vid' => $vendorId];
                if ($hasPickupDateCol) {
                    if ($pickupDate === $todayStr) {
                        $dateCond = " AND (oi.pickup_date = :pdate OR oi.pickup_date IS NULL) ";
                    } else {
                        $dateCond = " AND oi.pickup_date = :pdate ";
                    }
                    $execParams[':pdate'] = $pickupDate;
                }
                $stmt = $this->db->prepare(
                    "SELECT u.id, u.order_number, u.ordered_sku, u.label_serial" . ($hasPickupDateCol ? ", oi.pickup_date" : ", NULL AS pickup_date") . "
                     FROM oms_units u
                     LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
                     WHERE u.vendor_id = :vid
                       AND u.state = 'PICKED_AND_PACKED'
                       AND u.label_status = 'ACTIVE'
                       AND COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) = 'NORMAL'
                       {$rtsFilter}
                       {$dateCond}
                     FOR UPDATE"
                );
                $stmt->execute($execParams);
                $units = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }

            if (empty($units)) {
                throw new OmsValidationException("هیچ کالای لیبل‌خورده آماده‌ای برای تاریخ «{$pickupDate}» جهت ساخت محموله (RTS) یافت نشد.");
            }

            // بررسی تطابق تاریخ کالاهای انتخاب‌شده با تاریخ محموله
            foreach ($units as $u) {
                if (!empty($u['pickup_date']) && $u['pickup_date'] !== $pickupDate) {
                    throw new OmsValidationException("کالای سفارش #{$u['order_number']} متعلق به تاریخ {$u['pickup_date']} است و در محموله {$pickupDate} قرار نمی‌گیرد.");
                }
            }

            $ins = $this->db->prepare(
                "INSERT INTO oms_normal_rts_shipments
                    (vendor_id, batch_key, pickup_date, vehicle_type, status, unit_count, scanned_count, snapp_response_json, created_by_user_id, created_by_username)
                 VALUES
                    (:vid, :bkey, :pdate, :vtype, 'CREATED', :ucnt, 0, :sresp, :auid, :auname)"
            );
            $ins->execute([
                ':vid' => $vendorId,
                ':bkey' => $batchKey,
                ':pdate' => $pickupDate,
                ':vtype' => $vehicleType,
                ':ucnt' => count($units),
                ':sresp' => $snappResponse !== null ? json_encode($snappResponse, JSON_UNESCAPED_UNICODE) : null,
                ':auid' => $actorInfo['id'],
                ':auname' => $actorInfo['username'],
            ]);
            $shipmentId = (int) $this->db->lastInsertId();

            $updU = $this->db->prepare("UPDATE oms_units SET rts_shipment_id = :sid WHERE id = :uid");
            $logStmt = $this->db->prepare(
                "INSERT INTO oms_unit_state_logs
                    (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_user_id, actor_username, actor_source, note)
                 VALUES (:uid, 'PICKED_AND_PACKED', 'PICKED_AND_PACKED', 'MANAGER_ACTION', :ref, :aid, :auid, :auname, 'PACHIN', :note)"
            );
            foreach ($units as $u) {
                $uid = (int) $u['id'];
                $updU->execute([':sid' => $shipmentId, ':uid' => $uid]);
                $logStmt->execute([
                    ':uid' => $uid,
                    ':ref' => "RTS_CREATE:{$batchKey}",
                    ':aid' => $actorInfo['id'],
                    ':auid' => $actorInfo['id'],
                    ':auname' => $actorInfo['username'],
                    ':note' => "محموله RTS ({$batchKey}) برای تاریخ {$pickupDate} ساخته شد (در انتظار اسکن خروج)",
                ]);
            }

            $allActive = $this->getActiveNormalRtsShipments($vendorId);
            $createdShipment = null;
            foreach ($allActive as $as) {
                if ((int) $as['id'] === $shipmentId) {
                    $createdShipment = $as;
                    break;
                }
            }

            return [
                'shipment' => $createdShipment,
                'shipment_code' => $batchKey,
                'assigned_count' => count($units),
                'unit_count' => count($units),
                'batch_key' => $batchKey,
            ];
        });
    }

    public function normalGateScan(array $params): array
    {
        $rtsShipmentId = (int) ($params['rts_shipment_id'] ?? 0);
        $barcode = ProductVariantRepository::normalizeDigits(trim((string) ($params['barcode'] ?? '')));
        $manualConfirm = !empty($params['manual_confirm']);
        $targetUnitId = isset($params['unit_id']) ? (int) $params['unit_id'] : 0;
        $manualReason = trim((string) ($params['manual_reason'] ?? ''));
        $actorInfo = $this->resolveActorInfo(isset($params['actor_id']) ? (int) $params['actor_id'] : null, $params['actor_username'] ?? null);

        if ($rtsShipmentId <= 0) {
            throw new OmsValidationException('شناسه محموله (RTS) الزامی است.');
        }
        if ($manualConfirm) {
            if ($targetUnitId <= 0) {
                throw new OmsValidationException('شناسه کالا برای تایید دستی الزامی است.');
            }
            if (mb_strlen($manualReason, 'UTF-8') < 3) {
                throw new OmsValidationException('وارد کردن علت تایید دستی (مثلاً مخدوش بودن لیبل) الزامی است.');
            }
        } elseif ($barcode === '') {
            throw new OmsValidationException('بارکد لیبل اسنپ را اسکن کنید.');
        }

        return OmsDb::transactional($this->db, function () use (
            $rtsShipmentId,
            $barcode,
            $manualConfirm,
            $targetUnitId,
            $manualReason,
            $actorInfo
        ): array {
            $sStmt = $this->db->prepare("SELECT * FROM oms_normal_rts_shipments WHERE id = :id FOR UPDATE");
            $sStmt->execute([':id' => $rtsShipmentId]);
            $shipment = $sStmt->fetch(PDO::FETCH_ASSOC);
            if (!$shipment) {
                throw new OmsNotFoundException('محموله RTS مورد نظر یافت نشد.');
            }
            if (!in_array($shipment['status'], ['CREATED', 'SCANNING'], true)) {
                throw new OmsDomainException('این محموله قبلاً بسته و تحویل داده شده است.', 409, 'RTS_ALREADY_CLOSED');
            }

            if ($manualConfirm) {
                $uStmt = $this->db->prepare("SELECT * FROM oms_units WHERE id = :uid FOR UPDATE");
                $uStmt->execute([':uid' => $targetUnitId]);
                $unit = $uStmt->fetch(PDO::FETCH_ASSOC);
                if (!$unit) {
                    throw new OmsNotFoundException('کالای مورد نظر یافت نشد.');
                }
            } else {
                $unitByTagId = 0;
                if (preg_match('/^U[\-\s]?(\d+)$/i', $barcode, $um)) {
                    $unitByTagId = (int) $um[1];
                }
                $uStmt = $this->db->prepare(
                    "SELECT * FROM oms_units
                     WHERE active_label_serial = :b1 OR label_serial = :b2 " . ($unitByTagId > 0 ? " OR id = :uid_tag " : "") . "
                     ORDER BY (rts_shipment_id = :sid) DESC, id DESC
                     LIMIT 1 FOR UPDATE"
                );
                $uParams = [':b1' => $barcode, ':b2' => $barcode, ':sid' => $rtsShipmentId];
                if ($unitByTagId > 0) {
                    $uParams[':uid_tag'] = $unitByTagId;
                }
                $uStmt->execute($uParams);
                $unit = $uStmt->fetch(PDO::FETCH_ASSOC);
                if (!$unit) {
                    throw new OmsDomainException(
                        "هشدار: بارکد «{$barcode}» در هیچ محموله‌ای ثبت نشده است — خروج مسدود شد!",
                        409,
                        'GATE_SCAN_UNKNOWN_BARCODE'
                    );
                }
            }

            $uid = (int) $unit['id'];
            if ((int) ($unit['rts_shipment_id'] ?? 0) !== $rtsShipmentId) {
                $otherDate = '';
                if (!empty($unit['rts_shipment_id'])) {
                    $oStmt = $this->db->prepare("SELECT pickup_date, batch_key FROM oms_normal_rts_shipments WHERE id = :id LIMIT 1");
                    $oStmt->execute([':id' => (int) $unit['rts_shipment_id']]);
                    $other = $oStmt->fetch(PDO::FETCH_ASSOC);
                    if ($other) {
                        $otherDate = " (متعلق به محموله {$other['batch_key']} / تاریخ {$other['pickup_date']})";
                    }
                }
                throw new OmsDomainException(
                    "هشدار توقف خروج: این بسته متعلق به محموله فعلی (تاریخ {$shipment['pickup_date']}) نیست{$otherDate}!",
                    409,
                    'GATE_SCAN_WRONG_SHIPMENT'
                );
            }

            if ($unit['state'] === 'IN_TRANSIT_TO_SNAPP') {
                throw new OmsDomainException(
                    "این بسته قبلاً در تاریخ {$unit['dispatched_at']} اسکن خروج شده است.",
                    409,
                    'GATE_SCAN_ALREADY_SCANNED'
                );
            }
            if ($unit['state'] !== 'PICKED_AND_PACKED') {
                throw new InvalidStateTransitionException(
                    "وضعیت فعلی کالا ({$unit['state']}) برای اسکن خروج مجاز نیست."
                );
            }

            $note = $manualConfirm
                ? "تایید دستی خروج (لیبل مخدوش) توسط {$actorInfo['username']}: {$manualReason}"
                : "اسکن خروج و تحویل به راننده اسنپ (محموله {$shipment['batch_key']})";

            $hoRes = $this->lifecycleService->handoverUnit([
                'unit_id' => $uid,
                'batch_handover_confirmed' => true,
                'actor_id' => $actorInfo['id'],
                'actor_source' => 'PACHIN',
                'idempotency_key' => "gate_scan:{$shipment['batch_key']}:u{$uid}",
                'note' => $note,
            ]);

            if (!empty($unit['staging_location_id'])) {
                $this->stagingService->recordStagingOut([
                    'unit_id'            => $uid,
                    'movement_type'      => StagingWarehouseService::MOVEMENT_OUT_HANDOVER,
                    'flow_type'          => 'NORMAL',
                    'sku'                => (string) ($unit['shipped_sku'] ?: $unit['ordered_sku']),
                    'source_location_id' => !empty($unit['source_location_id']) ? (int) $unit['source_location_id'] : null,
                    'order_number'       => $unit['order_number'] ?? null,
                    'actor_id'           => $actorInfo['id'],
                    'actor_username'     => $actorInfo['username'],
                    'note'               => $note,
                    'idempotency_key'    => "stg_out_gate:{$shipment['batch_key']}:u{$uid}",
                ]);
            }

            $this->db->prepare(
                "UPDATE oms_units
                 SET dispatched_at = NOW(),
                     handed_over_at = NOW(),
                     gate_scan_by = :aid,
                     gate_scan_username = :auname,
                     gate_scan_manual_reason = :mreason
                 WHERE id = :uid"
            )->execute([
                ':aid' => $actorInfo['id'],
                ':auname' => $actorInfo['username'],
                ':mreason' => $manualConfirm ? mb_substr($manualReason, 0, 250, 'UTF-8') : null,
                ':uid' => $uid,
            ]);
            $this->stampUnitActorAudit($uid, $actorInfo);

            $scannedCount = (int) $this->db->query(
                "SELECT COUNT(*) FROM oms_units WHERE rts_shipment_id = {$rtsShipmentId} AND state = 'IN_TRANSIT_TO_SNAPP'"
            )->fetchColumn();
            $totalCount = (int) $shipment['unit_count'];
            $newStatus = ($scannedCount >= $totalCount) ? 'HANDED_OVER' : 'SCANNING';

            $this->db->prepare(
                "UPDATE oms_normal_rts_shipments
                 SET scanned_count = :sc,
                     status = :st,
                     handed_over_at = IF(:st2 = 'HANDED_OVER', NOW(), handed_over_at)
                 WHERE id = :id"
            )->execute([
                ':sc' => $scannedCount,
                ':st' => $newStatus,
                ':st2' => $newStatus,
                ':id' => $rtsShipmentId,
            ]);

            if ($newStatus === 'HANDED_OVER') {
                $uRows = $this->db->query(
                    "SELECT id, order_number FROM oms_units WHERE rts_shipment_id = {$rtsShipmentId}"
                )->fetchAll(PDO::FETCH_ASSOC);
                $this->outboxService->enqueue(
                    'SNAPP',
                    'SNAPP_READY_TO_SHIP_BATCH',
                    "vendor:{$shipment['vendor_id']}:batch:{$shipment['batch_key']}",
                    [
                        'vendor_id' => (int) $shipment['vendor_id'],
                        'batch_key' => $shipment['batch_key'],
                        'pickup_date' => $shipment['pickup_date'],
                        'vehicle_type' => $shipment['vehicle_type'],
                        'unit_ids' => array_column($uRows, 'id'),
                        'order_numbers' => array_values(array_unique(array_filter(array_column($uRows, 'order_number')))),
                        'handed_over_at' => date('Y-m-d H:i:s'),
                    ],
                    "rts_batch:{$shipment['vendor_id']}:{$shipment['batch_key']}",
                    null,
                    OutboxService::PRIORITY_HIGH
                );
            }

            $allActive = $this->getActiveNormalRtsShipments((int) $shipment['vendor_id']);
            $updatedShipment = null;
            foreach ($allActive as $as) {
                if ((int) $as['id'] === $rtsShipmentId) {
                    $updatedShipment = $as;
                    break;
                }
            }

            return [
                'scanned_unit' => $this->lifecycleService->getUnit($uid),
                'shipment_status' => $newStatus,
                'scanned_count' => $scannedCount,
                'unit_count' => $totalCount,
                'total_count' => $totalCount,
                'completed' => ($newStatus === 'HANDED_OVER'),
                'shipment' => $updatedShipment,
                'manual_confirm' => $manualConfirm,
            ];
        });
    }

    // =========================================================================
    // 3. STATION 2 — EXPRESS / FBM / SBS + VERIFY-POP + RAPID SUBSTITUTION
    // =========================================================================

    public function getExpressQueue(?int $vendorId = null): array
    {
        $whereVendor = ($vendorId && $vendorId > 0) ? " AND u.vendor_id = :vid " : "";
        $params = ($vendorId && $vendorId > 0) ? [':vid' => $vendorId] : [];

        $hasCrmUnitCols = $this->columnExists('oms_units', 'customer_mobile');
        $hasBasketCols = $this->columnExists('oms_units', 'basket_checked_at');
        $hasExpressMetaCols = $this->columnExists('oms_units', 'shipping_type') && $this->columnExists('oms_units', 'delivery_time');
        $hasOiDeliveryTime = $this->columnExists('oms_snapp_order_items', 'delivery_time');
        $hasOrdersTbl = $this->tableExists('orders');

        $basketSelect = $hasBasketCols ? ", u.basket_checked_at, u.basket_checked_by" : ", NULL AS basket_checked_at, NULL AS basket_checked_by";
        $expressMetaSelect = $hasExpressMetaCols
            ? ", u.snapp_order_number AS unit_snapp_order_number, u.shipping_type AS unit_shipping_type, u.delivery_time AS unit_delivery_time, u.snapp_status, u.snapp_approved_at, u.pop_enabled AS unit_pop_enabled"
            : ", NULL AS unit_snapp_order_number, NULL AS unit_shipping_type, NULL AS unit_delivery_time, NULL AS snapp_status, NULL AS snapp_approved_at, NULL AS unit_pop_enabled";
        $oiDeliverySelect = $hasOiDeliveryTime ? ", oi.delivery_time AS oi_delivery_time" : ", NULL AS oi_delivery_time";
        $ordersSelect = $hasOrdersTbl
            ? ", o.snapp_order_number AS legacy_snapp_order_number, o.snapp_delivery_type AS legacy_snapp_delivery_type"
            : ", NULL AS legacy_snapp_order_number, NULL AS legacy_snapp_delivery_type";
        $ordersJoin = $hasOrdersTbl ? "LEFT JOIN orders o ON o.id = u.order_number" : "";
        $normalExcludeFilter = $hasExpressMetaCols
            ? ($hasOrdersTbl
                ? "WHERE COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,''), NULLIF(o.snapp_delivery_type,''), 'EXPRESS') <> 'NORMAL'"
                : "WHERE COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,''), 'EXPRESS') <> 'NORMAL'")
            : "WHERE (COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) IS NULL OR COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) <> 'NORMAL')";

        $crmSelect = $hasCrmUnitCols
            ? ", COALESCE(NULLIF(u.customer_mobile,''), mo.customer_mobile) AS customer_mobile,
                 COALESCE(NULLIF(u.customer_neighborhood,''), mo.customer_neighborhood) AS customer_neighborhood,
                 u.biker_name, u.biker_mobile,
                 COALESCE(u.delivered_at, mo.delivered_at, u.handed_over_at) AS delivered_at"
            : ", mo.customer_mobile, NULL AS customer_neighborhood, NULL AS biker_name, NULL AS biker_mobile, u.handed_over_at AS delivered_at";

        $sql = "
            SELECT u.id AS unit_id, u.vendor_id, u.order_number, u.order_item_id, u.manual_order_id,
                   u.channel, u.channel_code, u.customer_name, u.purchase_method,
                   u.ordered_sku, u.shipped_sku, u.substitution_type, u.substitution_note, u.state,
                   u.source_location_id, u.label_serial, u.handed_over_at, u.created_at {$crmSelect} {$basketSelect} {$expressMetaSelect} {$oiDeliverySelect} {$ordersSelect},
                   v.vendor_code, v.label AS vendor_label,
                   COALESCE(ch.name, v.label, u.channel_code, u.channel) AS channel_label,
                   mo.external_order_number, mo.header_note,
                   oi.shipping_type AS oi_shipping_type,
                   oi.pop_enabled AS oi_pop_enabled,
                   COALESCE(oi.unit_price, moi.unit_price, 0) AS unit_price,
                   COALESCE(oi.qty, moi.qty, 1) AS item_qty,
                   pv.ItemCode, pv.full_name, pv.size, pv.product_id, pv.color_id,
                   pv_ship.size AS shipped_size, pv_ship.full_name AS shipped_name,
                   m.name AS model_name, b.name AS brand_name, c.name AS color_name, c.hex_code AS color_hex,
                   l_res.code AS reserved_loc_code, l_src.code AS source_location_code,
                   (SELECT COALESCE(sl.actor_username, usr.username)
                    FROM oms_unit_state_logs sl
                    LEFT JOIN users usr ON usr.id = sl.actor_id
                    WHERE sl.unit_id = u.id
                    ORDER BY sl.id DESC LIMIT 1) AS last_actor_username,
                   COALESCE(
                       (SELECT pi.image_url FROM product_images pi WHERE pi.sku = u.ordered_sku ORDER BY pi.sort_order ASC, pi.id ASC LIMIT 1),
                       (SELECT pi2.image_url FROM product_images pi2 INNER JOIN product_variants pv2 ON pv2.sku = pi2.sku
                        WHERE pv2.product_id = pv.product_id AND (pv2.color_id <=> pv.color_id)
                        ORDER BY pi2.sort_order ASC, pi2.id ASC LIMIT 1)
                   ) AS image_url
            FROM oms_units u
            LEFT JOIN oms_vendors v ON v.id = u.vendor_id
            LEFT JOIN oms_sales_channels ch ON ch.code = COALESCE(u.channel_code, u.channel)
            LEFT JOIN oms_manual_orders mo ON mo.id = u.manual_order_id
            LEFT JOIN oms_manual_order_items moi ON moi.unit_id = u.id
            LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
            {$ordersJoin}
            LEFT JOIN product_variants pv ON pv.sku = u.ordered_sku
            LEFT JOIN product_variants pv_ship ON pv_ship.sku = u.shipped_sku
            LEFT JOIN products p ON p.id = pv.product_id
            LEFT JOIN models m ON m.id = p.model_id
            LEFT JOIN brands b ON b.id = p.brand_id
            LEFT JOIN colors c ON c.id = pv.color_id
            LEFT JOIN oms_reservations r ON r.id = u.reservation_id
            LEFT JOIN oms_locations l_res ON l_res.id = r.location_id
            LEFT JOIN oms_locations l_src ON l_src.id = u.source_location_id
            {$normalExcludeFilter}
              AND COALESCE(u.channel_code, '') <> 'POS_BERELIAN'
              AND u.state IN ('RESERVED','PICKED_AND_PACKED','HANDOVER_PENDING_VERIFICATION','WITH_COURIER','DELIVERED')
              {$whereVendor}
            ORDER BY FIELD(u.state, 'RESERVED','PICKED_AND_PACKED','HANDOVER_PENDING_VERIFICATION','WITH_COURIER','DELIVERED'),
                     u.id DESC
            LIMIT 400
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // غنی‌سازی موبایل و محله از CRM در صورت ثبت قبلی
        if (!empty($rows) && $this->tableExists('snapp_customers') && $this->tableExists('crm_orders')) {
            $pairs = [];
            foreach ($rows as $row) {
                if (!empty($row['order_number'])) {
                    $pairs[] = ['order_number' => $row['order_number'], 'tracking_id' => ''];
                }
            }
            if (!empty($pairs)) {
                $this->ensureCrmLoaded();
                $savedMap = crm_get_saved_snapp_map($this->db, $pairs);
                foreach ($rows as &$r) {
                    $on = (string) ($r['order_number'] ?? '');
                    if ($on !== '' && isset($savedMap[$on])) {
                        if (empty($r['customer_mobile']) && !empty($savedMap[$on]['customer_phone'])) {
                            $r['customer_mobile'] = $savedMap[$on]['customer_phone'];
                        }
                        if (empty($r['customer_neighborhood']) && !empty($savedMap[$on]['address_area'])) {
                            $r['customer_neighborhood'] = $savedMap[$on]['address_area'];
                        }
                    }
                }
                unset($r);
            }
        }

        $rows = $this->attachWarehouseStocksToRows($rows, 'ordered_sku');

        // Group units by order_number (so multi-item orders stay unified across all Station 2 subtabs)
        $groups = [];
        foreach ($rows as $r) {
            $locCode = $r['source_location_code'] ?: $r['reserved_loc_code'];
            if (!$locCode && !empty($r['ordered_sku'])) {
                $loc = $this->resolveSourceLocationForSku($r['ordered_sku'], null);
                $locCode = $loc['code'];
            }
            $r['display_source_code'] = $locCode ?: 'W1';
            $r['display_source_label'] = $this->locationLabelPersian($r['display_source_code']);
            $r['unit_barcode'] = 'U-' . $r['unit_id'];

            $orderNum = trim((string) ($r['order_number'] ?? ''));
            $orderKey = $orderNum !== '' ? ($orderNum . '|' . ($r['channel_code'] ?? $r['channel'] ?? '')) : ('UNIT-' . $r['unit_id']);

            $cleanSnappNum = $this->extractCleanSnappOrderNumber(
                $r['unit_snapp_order_number'] ?? ($r['legacy_snapp_order_number'] ?? '')
            );
            $isSnappRow = (
                strtoupper((string) ($r['channel'] ?? '')) === 'SNAPP' ||
                strtoupper((string) ($r['channel_code'] ?? '')) === 'SNAPP' ||
                $cleanSnappNum !== ''
            );
            if ($cleanSnappNum === '' && $isSnappRow && $orderNum !== '') {
                $cleanSnappNum = $orderNum;
            }
            $rowShippingType = strtoupper(trim((string) (
                $r['oi_shipping_type'] ?: ($r['unit_shipping_type'] ?: ($r['legacy_snapp_delivery_type'] ?: ($isSnappRow ? 'EXPRESS' : ($r['channel_code'] ?: ($r['channel'] ?: 'REGULAR')))))
            )));
            if ($r['oi_pop_enabled'] !== null) {
                $rowPopEnabled = (int) $r['oi_pop_enabled'];
            } elseif ($r['unit_pop_enabled'] !== null) {
                $rowPopEnabled = (int) $r['unit_pop_enabled'];
            } else {
                $rowPopEnabled = ($isSnappRow && $rowShippingType === 'EXPRESS') ? 1 : 0;
            }
            $rowRequiresPop = ($rowShippingType === 'EXPRESS' && $rowPopEnabled === 1);
            $rowDeliveryTime = trim((string) ($r['unit_delivery_time'] ?: ($r['oi_delivery_time'] ?: '')));
            $rowDeliveryTimeDisplay = $this->formatDeliveryTimePersian($rowDeliveryTime);
            $rowChannelLabel = $isSnappRow ? 'اسنپ‌شاپ' : (string) ($r['channel_label'] ?: '');
            $rowSnappStatus = trim((string) ($r['snapp_status'] ?? ''));
            $rowSnappApprovedAt = $r['snapp_approved_at'] ?? null;
            $rowNeedsConfirm = ($isSnappRow && $rowShippingType === 'EXPRESS' && empty($rowSnappApprovedAt) && !in_array(strtolower($rowSnappStatus), ['approved', 'confirmed', 'shipped', 'courier_assigned', 'delivered'], true));

            if (!isset($groups[$orderKey])) {
                $groups[$orderKey] = [
                    'order_key' => $orderKey,
                    'order_number' => $orderNum !== '' ? $orderNum : ('UNIT-' . $r['unit_id']),
                    'snapp_order_number' => $cleanSnappNum !== '' ? $cleanSnappNum : null,
                    'customer_name' => $r['customer_name'] ?: '',
                    'customer_mobile' => $r['customer_mobile'] ?: '',
                    'customer_neighborhood' => $r['customer_neighborhood'] ?: '',
                    'biker_name' => $r['biker_name'] ?: '',
                    'biker_mobile' => $r['biker_mobile'] ?: '',
                    'channel' => $isSnappRow ? 'SNAPP' : $r['channel'],
                    'channel_code' => $isSnappRow ? 'SNAPP' : $r['channel_code'],
                    'channel_label' => $rowChannelLabel,
                    'shipping_type' => $rowShippingType,
                    'pop_enabled' => $rowPopEnabled,
                    'requires_pop' => $rowRequiresPop,
                    'is_snapp_express' => ($isSnappRow && $rowShippingType === 'EXPRESS'),
                    'delivery_time' => $rowDeliveryTime,
                    'delivery_time_display' => $rowDeliveryTimeDisplay,
                    'snapp_status' => $rowSnappStatus !== '' ? $rowSnappStatus : null,
                    'snapp_approved_at' => $rowSnappApprovedAt,
                    'needs_snapp_confirm' => $rowNeedsConfirm,
                    'vendor_id' => $r['vendor_id'] !== null ? (int) $r['vendor_id'] : null,
                    'vendor_label' => $r['vendor_label'] ?? null,
                    'vendor_code' => $r['vendor_code'] ?? null,
                    'delivered_at' => $r['delivered_at'] ?? null,
                    'handed_over_at' => $r['handed_over_at'] ?? null,
                    'created_at' => $r['created_at'],
                    'last_actor_username' => $r['last_actor_username'] ?? null,
                    'units' => [],
                ];
            } else {
                if (empty($groups[$orderKey]['customer_name']) && !empty($r['customer_name'])) $groups[$orderKey]['customer_name'] = $r['customer_name'];
                if (empty($groups[$orderKey]['customer_mobile']) && !empty($r['customer_mobile'])) $groups[$orderKey]['customer_mobile'] = $r['customer_mobile'];
                if (empty($groups[$orderKey]['customer_neighborhood']) && !empty($r['customer_neighborhood'])) $groups[$orderKey]['customer_neighborhood'] = $r['customer_neighborhood'];
                if (empty($groups[$orderKey]['biker_name']) && !empty($r['biker_name'])) $groups[$orderKey]['biker_name'] = $r['biker_name'];
                if (empty($groups[$orderKey]['biker_mobile']) && !empty($r['biker_mobile'])) $groups[$orderKey]['biker_mobile'] = $r['biker_mobile'];
                if (empty($groups[$orderKey]['delivery_time']) && $rowDeliveryTime !== '') {
                    $groups[$orderKey]['delivery_time'] = $rowDeliveryTime;
                    $groups[$orderKey]['delivery_time_display'] = $rowDeliveryTimeDisplay;
                }
                if ($rowPopEnabled === 1) {
                    $groups[$orderKey]['pop_enabled'] = 1;
                    $groups[$orderKey]['requires_pop'] = ($groups[$orderKey]['shipping_type'] === 'EXPRESS');
                }
            }
            $r['channel_label'] = $rowChannelLabel;
            $r['shipping_type'] = $rowShippingType;
            $r['pop_enabled'] = $rowPopEnabled;
            $r['requires_pop'] = $rowRequiresPop;
            $r['delivery_time'] = $rowDeliveryTime;
            $r['delivery_time_display'] = $rowDeliveryTimeDisplay;
            $groups[$orderKey]['units'][] = $r;
        }

        $pending = [];
        $awaitingHandover = [];
        $history = [];

        foreach ($groups as $g) {
            usort($g['units'], static fn(array $a, array $b): int => ((int) $a['unit_id']) <=> ((int) $b['unit_id']));
            $totalUnits = count($g['units']);
            $reservedCount = 0;
            $packedCount = 0;
            $handedOverCount = 0;
            $basketCheckedCount = 0;
            $firstReserved = null;
            $firstPacked = null;

            foreach ($g['units'] as $idx => &$u) {
                $u['unit_index'] = $idx + 1;
                $u['total_units'] = $totalUnits;
                if ($u['state'] === 'RESERVED') {
                    $reservedCount++;
                    if ($firstReserved === null) $firstReserved = $u;
                } elseif (in_array($u['state'], ['PICKED_AND_PACKED', 'HANDOVER_PENDING_VERIFICATION'], true)) {
                    $packedCount++;
                    if ($firstPacked === null) $firstPacked = $u;
                } else {
                    $handedOverCount++;
                }
                if (!empty($u['basket_checked_at'])) {
                    $basketCheckedCount++;
                }
            }
            unset($u);

            $rep = $firstReserved ?: ($firstPacked ?: $g['units'][0]);
            $g['unit_id'] = (int) $rep['unit_id'];
            $g['unit_ids'] = array_map(static fn(array $x): int => (int) $x['unit_id'], $g['units']);
            $g['total_units'] = $totalUnits;
            $g['reserved_units'] = $reservedCount;
            $g['packed_units'] = $packedCount + $handedOverCount;
            $g['awaiting_pop_units'] = $packedCount;
            $g['handed_over_units'] = $handedOverCount;
            $g['basket_checked_units'] = $basketCheckedCount;
            $g['is_fully_packed'] = ($reservedCount === 0 && $totalUnits > 0);
            $g['image_url'] = $rep['image_url'] ?? null;
            $g['full_name'] = $rep['full_name'] ?? $rep['ordered_sku'];
            $g['model_name'] = $rep['model_name'] ?? null;
            $g['color_name'] = $rep['color_name'] ?? null;
            $g['size'] = $rep['size'] ?? null;
            $g['ordered_sku'] = $rep['ordered_sku'];
            $g['shipped_sku'] = $rep['shipped_sku'];
            $g['shipped_size'] = $rep['shipped_size'] ?? null;
            $g['substitution_type'] = $rep['substitution_type'] ?? 'NONE';
            $g['display_source_code'] = $rep['display_source_code'];
            $g['display_source_label'] = $rep['display_source_label'];
            $g['warehouse_stocks'] = $rep['warehouse_stocks'] ?? [];

            if ($handedOverCount === $totalUnits) {
                $g['state'] = $rep['state'];
                $history[] = $g;
            } elseif ($reservedCount === 0) {
                $hasPendingVerify = false;
                foreach ($g['units'] as $u) {
                    if ($u['state'] === 'HANDOVER_PENDING_VERIFICATION') {
                        $hasPendingVerify = true;
                        break;
                    }
                }
                $g['state'] = $hasPendingVerify ? 'HANDOVER_PENDING_VERIFICATION' : 'PICKED_AND_PACKED';
                $awaitingHandover[] = $g;
            } else {
                $g['state'] = 'RESERVED';
                $pending[] = $g;
            }
        }

        $historySliced = array_slice($history, 0, 60);

        // Batch-enrich all returned Express groups with cancellation alert info (zero N+1)
        $allOrderNums = [];
        foreach ([$pending, $awaitingHandover, $historySliced] as $grpList) {
            foreach ($grpList as $grp) {
                $on = trim((string) ($grp['order_number'] ?? ''));
                if ($on !== '') {
                    $allOrderNums[$on] = true;
                }
            }
        }
        $cancelMap = [];
        if (!empty($allOrderNums) && $this->tableExists('oms_cancellation_alerts')) {
            $onList = array_keys($allOrderNums);
            $ph = implode(',', array_fill(0, count($onList), '?'));
            $cStmt = $this->db->prepare(
                "SELECT order_number, cancel_stage, canceled_at, followup_status
                 FROM oms_cancellation_alerts
                 WHERE order_number IN ({$ph})
                 ORDER BY id DESC"
            );
            $cStmt->execute($onList);
            foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $cr) {
                $on = (string) $cr['order_number'];
                if (!isset($cancelMap[$on])) {
                    $cancelMap[$on] = [
                        'is_canceled_by_snapp' => true,
                        'cancel_stage' => (string) $cr['cancel_stage'],
                        'canceled_at' => $cr['canceled_at'],
                        'cancel_followup_status' => (string) $cr['followup_status'],
                    ];
                }
            }
        }
        $applyCancelMeta = static function (array &$grpList) use ($cancelMap): void {
            foreach ($grpList as &$grp) {
                $on = trim((string) ($grp['order_number'] ?? ''));
                $meta = $cancelMap[$on] ?? [
                    'is_canceled_by_snapp' => false,
                    'cancel_stage' => null,
                    'canceled_at' => null,
                    'cancel_followup_status' => null,
                ];
                $grp['is_canceled_by_snapp'] = $meta['is_canceled_by_snapp'];
                $grp['cancel_stage'] = $meta['cancel_stage'];
                $grp['canceled_at'] = $meta['canceled_at'];
                $grp['cancel_followup_status'] = $meta['cancel_followup_status'];
                if (!empty($grp['units']) && is_array($grp['units'])) {
                    foreach ($grp['units'] as &$u) {
                        $u['is_canceled_by_snapp'] = $meta['is_canceled_by_snapp'];
                        $u['cancel_stage'] = $meta['cancel_stage'];
                        $u['canceled_at'] = $meta['canceled_at'];
                        $u['cancel_followup_status'] = $meta['cancel_followup_status'];
                    }
                    unset($u);
                }
            }
            unset($grp);
        };
        $applyCancelMeta($pending);
        $applyCancelMeta($awaitingHandover);
        $applyCancelMeta($historySliced);

        return [
            'pending' => $pending,
            'awaiting_handover' => $awaitingHandover,
            'history' => $historySliced,
            'pending_orders' => $pending,
            'awaiting_handover_orders' => $awaitingHandover,
            'history_orders' => $historySliced,
        ];
    }

    public function fetchExpressSnappDetails(int $unitId): array
    {
        if ($unitId <= 0) {
            throw new OmsValidationException('شناسه سفارش الزامی است.');
        }
        $unit = $this->lifecycleService->getUnit($unitId);
        $bikerName = (string) ($unit['biker_name'] ?? '');
        $bikerMobile = (string) ($unit['biker_mobile'] ?? '');
        $trackingId = '';
        $customerName = (string) ($unit['customer_name'] ?? '');
        $totalPrice = 0;
        $deliveryTime = (string) ($unit['delivery_time'] ?? '');
        $snappStatus = (string) ($unit['snapp_status'] ?? '');
        $snappApprovedAt = $unit['snapp_approved_at'] ?? null;
        $pickupTimes = [];

        $cleanSnappOrder = $this->resolveCleanSnappOrderNumber($unit);
        $isSnapp = (
            strtoupper((string) ($unit['channel'] ?? '')) === 'SNAPP' ||
            strtoupper((string) ($unit['channel_code'] ?? '')) === 'SNAPP' ||
            !empty($unit['snapp_order_number'])
        );
        if (!$isSnapp && $this->tableExists('orders') && !empty($unit['order_number'])) {
            $ordChk = $this->db->prepare("SELECT snapp_order_number FROM orders WHERE id = :id LIMIT 1");
            $ordChk->execute([':id' => (string) $unit['order_number']]);
            if (trim((string) $ordChk->fetchColumn()) !== '') {
                $isSnapp = true;
            }
        }

        $resolvedVendorId = !empty($unit['vendor_id']) ? (int) $unit['vendor_id'] : null;
        $resolvedVendorCode = '';
        $resolvedPanelLabel = '';
        $healedVendor = false;

        if ($isSnapp && $cleanSnappOrder !== '') {
            if (OmsDb::isSandbox($this->db)) {
                if ($bikerName === '') {
                    $bikerName = 'علی رضایی (پیک آزمایشی اسنپ)';
                    $bikerMobile = '09120001122';
                }
                if ($deliveryTime === '') {
                    $deliveryTime = 'امروز ۱۴:۰۰ تا ۱۶:۰۰';
                }
                if ($snappStatus === '') {
                    $snappStatus = !empty($snappApprovedAt) ? 'approved' : 'pending';
                }
                $pickupTimes = ['خودکار توسط اسنپ', '۱۴:۰۰ - ۱۶:۰۰', '۱۶:۰۰ - ۱۸:۰۰'];
                $trackingId = 'SIM-TRK-' . $unitId;
                $vRow = $this->resolveVendorByIdOrPrimary($resolvedVendorId);
                if ($vRow) {
                    $resolvedVendorId = (int) $vRow['id'];
                    $resolvedVendorCode = (string) ($vRow['vendor_code'] ?? '');
                    $resolvedPanelLabel = (string) ($vRow['label'] ?? '');
                }
            } else {
                $probe = $this->resolveSnappExpressVendorAndOrder(
                    $cleanSnappOrder,
                    $resolvedVendorId,
                    (string) ($unit['order_number'] ?? '')
                );
                $snappData = $probe['data'];
                $resolvedVendorId = $probe['vendor_id'];
                $resolvedVendorCode = $probe['vendor_code'];
                $resolvedPanelLabel = $probe['panel_label'];
                $healedVendor = !empty($probe['healed_vendor']);

                if (is_array($snappData)) {
                    if (!empty($snappData['shipment']['biker_info']['full_name'])) {
                        $bikerName = trim((string) $snappData['shipment']['biker_info']['full_name']);
                    }
                    if (!empty($snappData['shipment']['biker_info']['mobile'])) {
                        $bikerMobile = $this->normalizeAndValidateMobile((string) $snappData['shipment']['biker_info']['mobile'], false, false);
                    }
                    $trackingId = trim((string) ($snappData['tracking_id'] ?? ''));
                    if (!empty($snappData['customer_name'])) {
                        $customerName = trim((string) $snappData['customer_name']);
                    }
                    $totalPrice = (int) ($snappData['total_price'] ?? $snappData['price'] ?? 0);
                    $apiDt = $probe['delivery_time'] !== '' ? $probe['delivery_time'] : $this->extractSnappDeliveryTimeFromApi($snappData);
                    if ($apiDt !== '') {
                        $deliveryTime = $apiDt;
                    }
                    if ($probe['snapp_status'] !== '') {
                        $snappStatus = $probe['snapp_status'];
                    } elseif (!empty($snappData['status'])) {
                        $snappStatus = strtolower(trim((string) $snappData['status']));
                    }
                    if (!empty($snappData['pickup_times']) && is_array($snappData['pickup_times'])) {
                        $pickupTimes = array_values(array_filter(array_map('strval', $snappData['pickup_times'])));
                    }
                }
            }

            $isApprovedOnSnapp = in_array(strtolower($snappStatus), ['approved', 'confirmed', 'shipped', 'courier_assigned', 'delivered'], true);
            $hasExpressCols = $this->columnExists('oms_units', 'delivery_time') && $this->columnExists('oms_units', 'snapp_approved_at');
            if ($hasExpressCols && ($deliveryTime !== '' || $snappStatus !== '' || $bikerName !== '' || $healedVendor)) {
                $targetOrderNum = (string) ($unit['order_number'] ?? '');
                if ($targetOrderNum !== '') {
                    $this->db->prepare(
                        "UPDATE oms_units
                         SET vendor_id = COALESCE(:vid, vendor_id),
                             delivery_time = IF(:dt <> '', :dt2, delivery_time),
                             snapp_status = IF(:ss <> '', :ss2, snapp_status),
                             snapp_approved_at = IF(:is_app = 1 AND snapp_approved_at IS NULL, NOW(), snapp_approved_at),
                             biker_name = IF(:bn <> '', :bn2, biker_name),
                             biker_mobile = IF(:bm <> '', :bm2, biker_mobile),
                             customer_name = IF(:cn <> '' AND (customer_name IS NULL OR customer_name = ''), :cn2, customer_name)
                         WHERE order_number = :onum"
                    )->execute([
                        ':vid' => $resolvedVendorId,
                        ':dt' => $deliveryTime,
                        ':dt2' => $deliveryTime,
                        ':ss' => $snappStatus,
                        ':ss2' => $snappStatus,
                        ':is_app' => $isApprovedOnSnapp ? 1 : 0,
                        ':bn' => $bikerName,
                        ':bn2' => $bikerName,
                        ':bm' => $bikerMobile,
                        ':bm2' => $bikerMobile,
                        ':cn' => $customerName,
                        ':cn2' => $customerName,
                        ':onum' => $targetOrderNum,
                    ]);
                    $unit = $this->lifecycleService->getUnit($unitId);
                    $snappApprovedAt = $unit['snapp_approved_at'] ?? $snappApprovedAt;
                    if (!empty($unit['vendor_id'])) {
                        $resolvedVendorId = (int) $unit['vendor_id'];
                    }
                }
            } elseif (($bikerName !== '' || $bikerMobile !== '') && $this->columnExists('oms_units', 'biker_name')) {
                $this->db->prepare(
                    "UPDATE oms_units
                     SET biker_name = IF(:bn <> '', :bn2, biker_name),
                         biker_mobile = IF(:bm <> '', :bm2, biker_mobile),
                         customer_name = IF(:cn <> '' AND (customer_name IS NULL OR customer_name = ''), :cn2, customer_name)
                     WHERE id = :uid"
                )->execute([
                    ':bn' => $bikerName,
                    ':bn2' => $bikerName,
                    ':bm' => $bikerMobile,
                    ':bm2' => $bikerMobile,
                    ':cn' => $customerName,
                    ':cn2' => $customerName,
                    ':uid' => $unitId,
                ]);
            }
        }

        return [
            'unit_id' => $unitId,
            'order_number' => $unit['order_number'],
            'snapp_order_number' => $cleanSnappOrder,
            'vendor_id' => $resolvedVendorId,
            'vendor_code' => $resolvedVendorCode,
            'panel_label' => $resolvedPanelLabel,
            'healed_vendor' => $healedVendor,
            'biker_name' => $bikerName,
            'biker_mobile' => $bikerMobile,
            'tracking_id' => $trackingId,
            'customer_name' => $customerName,
            'total_price' => $totalPrice,
            'delivery_time' => $deliveryTime,
            'delivery_time_display' => $this->formatDeliveryTimePersian($deliveryTime),
            'snapp_status' => $snappStatus,
            'snapp_approved_at' => $snappApprovedAt,
            'pickup_times' => $pickupTimes,
            'needs_snapp_confirm' => ($isSnapp && empty($snappApprovedAt) && !in_array(strtolower($snappStatus), ['approved', 'confirmed', 'shipped', 'courier_assigned', 'delivered'], true)),
        ];
    }

    /**
     * Confirm / approve a Snapp Express order before courier arrival
     * (calls POST orders/express/{order_number}/approve without removing it from picking or STG-1).
     */
    public function expressApproveOrder(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        $orderNumberParam = trim((string) ($params['order_number'] ?? ''));
        $pickupTime = trim((string) ($params['pickup_time'] ?? ''));
        $actorInfo = $this->resolveActorInfo(isset($params['actor_id']) ? (int) $params['actor_id'] : null, $params['actor_username'] ?? null);

        if ($unitId <= 0 && $orderNumberParam !== '') {
            $uStmt = $this->db->prepare("SELECT id FROM oms_units WHERE order_number = :onum ORDER BY id ASC LIMIT 1");
            $uStmt->execute([':onum' => $orderNumberParam]);
            $unitId = (int) ($uStmt->fetchColumn() ?: 0);
        }
        if ($unitId <= 0) {
            throw new OmsValidationException('شناسه سفارش یا قلم برای تایید اسنپ الزامی است.');
        }

        $unit = $this->lifecycleService->getUnit($unitId);
        $orderNumber = (string) ($unit['order_number'] ?? $orderNumberParam);
        $cleanSnappOrder = $this->resolveCleanSnappOrderNumber($unit);

        $vendor = $this->resolveVendorByIdOrPrimary(!empty($unit['vendor_id']) ? (int) $unit['vendor_id'] : null);
        $sellerCode = $vendor ? trim((string) ($vendor['vendor_code'] ?? '')) : '';

        if (!OmsDb::isSandbox($this->db)) {
            $probe = $this->resolveSnappExpressVendorAndOrder(
                $cleanSnappOrder,
                !empty($unit['vendor_id']) ? (int) $unit['vendor_id'] : null,
                $orderNumber
            );
            if ($probe['found'] && $probe['vendor_code'] !== '') {
                $sellerCode = $probe['vendor_code'];
                if ($probe['vendor_id']) {
                    $unit['vendor_id'] = $probe['vendor_id'];
                }
            }
            if ($sellerCode === '') {
                throw new OmsDomainException('پنل اسنپ‌شاپ فعال برای این سفارش یافت نشد.', 422, 'SNAPP_VENDOR_NOT_FOUND');
            }
            $res = $this->callSnappApproveExpress($sellerCode, $cleanSnappOrder, $pickupTime);
            if (!$res['approved']) {
                throw new OmsDomainException($res['message'] ?: 'خطا در تایید سفارش اکسپرس در اسنپ‌شاپ.', 502, 'SNAPP_APPROVE_FAILED');
            }
        }

        $now = date('Y-m-d H:i:s');
        $hasApproveCols = $this->columnExists('oms_units', 'snapp_approved_at') && $this->columnExists('oms_units', 'snapp_status');
        if ($hasApproveCols) {
            $whereCol = $orderNumber !== '' ? 'order_number = :onum' : 'id = :uid';
            $execParams = [
                ':dt' => $pickupTime,
                ':dt2' => $pickupTime,
                ':now' => $now,
            ];
            if ($orderNumber !== '') {
                $execParams[':onum'] = $orderNumber;
            } else {
                $execParams[':uid'] = $unitId;
            }
            $this->db->prepare(
                "UPDATE oms_units
                 SET snapp_status = 'approved',
                     snapp_approved_at = COALESCE(snapp_approved_at, :now),
                     delivery_time = IF(:dt <> '', :dt2, delivery_time)
                 WHERE {$whereCol}"
            )->execute($execParams);
        }

        $note = 'تایید سفارش اکسپرس و اعلام آماده‌سازی به اسنپ پیش از تحویل پیک'
            . ($pickupTime !== '' ? " (بازه: {$pickupTime})" : '');
        $this->db->prepare(
            "INSERT INTO oms_unit_state_logs
                (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_user_id, actor_username, actor_source, note)
             VALUES
                (:uid, :fst, :tst, 'SYSTEM', :ref, :aid, :auid, :auname, 'PACHIN', :note)"
        )->execute([
            ':uid' => $unitId,
            ':fst' => $unit['state'],
            ':tst' => $unit['state'],
            ':ref' => 'SNAPP_APPROVE:' . $cleanSnappOrder,
            ':aid' => $actorInfo['id'],
            ':auid' => $actorInfo['id'],
            ':auname' => $actorInfo['username'],
            ':note' => mb_substr($note, 0, 250, 'UTF-8'),
        ]);

        return [
            'status' => 'APPROVED',
            'unit_id' => $unitId,
            'order_number' => $orderNumber,
            'snapp_order_number' => $cleanSnappOrder,
            'snapp_status' => 'approved',
            'snapp_approved_at' => $now,
            'delivery_time' => $pickupTime !== '' ? $pickupTime : ($unit['delivery_time'] ?? ''),
            'delivery_time_display' => $this->formatDeliveryTimePersian($pickupTime !== '' ? $pickupTime : ($unit['delivery_time'] ?? '')),
            'message' => "سفارش #{$orderNumber} در پنل اسنپ‌شاپ تایید و آماده ارسال شد.",
        ];
    }

    public function expressScanBox(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        $barcode = trim((string) ($params['barcode'] ?? ($params['scanned_sku'] ?? '')));
        $allowNoBarcode = !empty($params['allow_no_barcode']);
        $freeSubstitution = !empty($params['free_substitution']);
        $substitutionType = strtoupper(trim((string) ($params['substitution_type'] ?? 'NONE')));
        $customSubNote = isset($params['substitution_note']) ? trim((string) $params['substitution_note']) : null;
        $supervisorOverride = !empty($params['supervisor_override']);
        $supervisorPin = trim((string) ($params['supervisor_pin'] ?? ''));
        $overrideLocId = isset($params['source_location_id']) && $params['source_location_id'] !== '' ? (int) $params['source_location_id'] : null;
        $actorInfo = $this->resolveActorInfo(isset($params['actor_id']) ? (int) $params['actor_id'] : null, $params['actor_username'] ?? null);
        $actorId = $actorInfo['id'];
        $idempotencyKey = trim((string) ($params['idempotency_key'] ?? ('exp_' . $unitId . '_' . bin2hex(random_bytes(4)))));

        if ($unitId <= 0) {
            throw new OmsValidationException('unit_id الزامی است.');
        }

        $unit = $this->lifecycleService->getUnit($unitId);

        // Idempotent guard: second scan of an already-staged unit MUST NOT fail or trigger handover
        if (in_array($unit['state'], ['PICKED_AND_PACKED', 'HANDOVER_PENDING_VERIFICATION'], true)) {
            $effSku = (string) ($unit['shipped_sku'] ?: $unit['ordered_sku']);
            $matchesUnitTag = (bool) preg_match('/^U-(\d+)$/i', $barcode, $mTag) && ((int) $mTag[1] === $unitId);
            if ($barcode !== '' && !$allowNoBarcode && !$matchesUnitTag) {
                $scanCheck = $this->resolveBarcodeToVariant($barcode);
                if ($scanCheck['sku'] !== $effSku && $scanCheck['sku'] !== (string) $unit['ordered_sku']) {
                    throw new OmsDomainException(
                        "این قلم قبلاً با کد {$effSku} اسکن و وارد سبد ارسال (STG-1) شده است. بارکد اسکن‌شده ({$scanCheck['sku']}) با آن مغایرت دارد.",
                        409,
                        'ALREADY_STAGED_SKU_MISMATCH'
                    );
                }
            }
            $oiExisting = null;
            if ($unit['order_item_id'] !== null) {
                $oiStmt = $this->db->prepare("SELECT * FROM oms_snapp_order_items WHERE id = :id");
                $oiStmt->execute([':id' => (int) $unit['order_item_id']]);
                $oiExisting = $oiStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            [$shipTypeEx, $popEx] = $this->resolveUnitShippingAndPop($unit, $oiExisting);
            $ordVarEx = $this->resolveBarcodeToVariant((string) $unit['ordered_sku']);
            $shipVarEx = $this->resolveBarcodeToVariant($effSku);

            $orderTotalUnits = 1;
            $orderPackedUnits = 1;
            if (!empty($unit['order_number'])) {
                $progStmt = $this->db->prepare(
                    "SELECT COUNT(*) AS total_cnt,
                            SUM(CASE WHEN u.state IN ('PICKED_AND_PACKED','HANDOVER_PENDING_VERIFICATION','WITH_COURIER','DELIVERED') THEN 1 ELSE 0 END) AS packed_cnt
                     FROM oms_units u
                     LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
                     WHERE u.order_number = :onum
                       AND (COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) IS NULL OR COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) <> 'NORMAL')
                       AND u.state NOT IN ('CANCELLED_PRE_PICK','CANCELLED_POST_PICK_RESTOCKED_W1')"
                );
                $progStmt->execute([':onum' => $unit['order_number']]);
                $prog = $progStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                $orderTotalUnits = max(1, (int) ($prog['total_cnt'] ?? 1));
                $orderPackedUnits = max(1, (int) ($prog['packed_cnt'] ?? 1));
            }
            $srcLocEx = $this->locationService->getById((int) ($unit['source_location_id'] ?: 1));

            return [
                'already_staged' => true,
                'message' => 'این قلم قبلاً اسکن شده و هم‌اکنون در سبد ارسال (STG-1) منتظر تحویل است.',
                'unit' => $unit,
                'movement' => null,
                'payable' => null,
                'source_location' => $srcLocEx,
                'source_label' => $this->locationLabelPersian($srcLocEx['code']),
                'requires_pop' => ($shipTypeEx === 'EXPRESS' && $popEx === 1),
                'shipping_type' => $shipTypeEx,
                'fbm_print_queue_id' => null,
                'substituted' => ($effSku !== (string) $unit['ordered_sku']),
                'ordered_size' => $ordVarEx['size'],
                'shipped_size' => $shipVarEx['size'],
                'order_total_units' => $orderTotalUnits,
                'order_packed_units' => $orderPackedUnits,
                'order_all_packed' => ($orderPackedUnits >= $orderTotalUnits),
                'initial_print' => null,
            ];
        }

        if ($barcode === '' && $allowNoBarcode) {
            $barcode = (string) $unit['ordered_sku'];
        }
        if ($barcode === '') {
            throw new OmsValidationException('unit_id و بارکد جعبه کفش الزامی است.');
        }

        $orderedVariant = $this->resolveBarcodeToVariant($unit['ordered_sku']);
        $scannedVariant = $this->resolveBarcodeToVariant($barcode);

        $isSameSku = ($scannedVariant['sku'] === $orderedVariant['sku']);
        $matchesPreSwap = (
            !$isSameSku
            && !empty($unit['shipped_sku'])
            && $scannedVariant['sku'] === (string) $unit['shipped_sku']
            && in_array((string) ($unit['substitution_type'] ?? 'NONE'), ['AGREED', 'STOCKOUT', 'MISTAKE', 'POST_RETURN_FIXED'], true)
        );
        $isSameModelColor = (
            (int) $scannedVariant['product_id'] === (int) $orderedVariant['product_id']
            && (int) ($scannedVariant['color_id'] ?? 0) === (int) ($orderedVariant['color_id'] ?? 0)
        );

        $subNote = $customSubNote ?: null;
        if ($matchesPreSwap) {
            // Respect already-approved pre-pick swap so scanning the replacement SKU succeeds seamlessly
            $substitutionType = (string) $unit['substitution_type'];
            $subNote = $subNote ?: ($unit['substitution_note'] ?: 'PRE_PICK_SWAP');
        } elseif (!$isSameSku) {
            if ($isSameModelColor) {
                if (!in_array($substitutionType, ['AGREED', 'STOCKOUT'], true)) {
                    $modelColor = trim(($orderedVariant['model_name'] ?: $orderedVariant['full_name']) . ' ' . ($orderedVariant['color_name'] ?? ''));
                    $ordSize = $orderedVariant['size'] ?: $orderedVariant['sku'];
                    $scanSize = $scannedVariant['size'] ?: $scannedVariant['sku'];
                    throw new OmsDomainException(
                        "مغایرت سایز! سفارش: {$modelColor} {$ordSize} | اسکن‌شده: {$scanSize}",
                        409,
                        'SIZE_MISMATCH_SAME_MODEL',
                        [
                            'unit_id' => $unitId,
                            'ordered_variant' => $orderedVariant,
                            'scanned_variant' => $scannedVariant,
                        ]
                    );
                }
            } else {
                $authorizedFreeSub = $freeSubstitution && in_array($substitutionType, ['AGREED', 'STOCKOUT'], true);
                $authorizedSup = $supervisorOverride && $this->verifySupervisorPin($supervisorPin, $actorId);
                if (!$authorizedFreeSub && !$authorizedSup) {
                    throw new OmsDomainException(
                        "مغایرت مدل یا رنگ! سفارش: {$orderedVariant['full_name']} | اسکن‌شده: {$scannedVariant['full_name']}",
                        409,
                        'MODEL_COLOR_MISMATCH',
                        [
                            'unit_id' => $unitId,
                            'ordered_variant' => $orderedVariant,
                            'scanned_variant' => $scannedVariant,
                        ]
                    );
                }
                if (!in_array($substitutionType, ['AGREED', 'STOCKOUT'], true)) {
                    $substitutionType = 'AGREED';
                }
                if (!$subNote) {
                    $subNote = $authorizedFreeSub ? 'FREE_SUBSTITUTION' : 'SUPERVISOR_OVERRIDE';
                }
            }
        } else {
            $substitutionType = 'NONE';
        }

        $sourceLoc = $this->resolveSourceLocationForSku(
            $scannedVariant['sku'],
            ($isSameSku || $matchesPreSwap) && $unit['reservation_id'] ? (int) $unit['reservation_id'] : null,
            $overrideLocId
        );

        $pickRes = $this->lifecycleService->scanPickUnit([
            'unit_id' => $unitId,
            'scanned_sku' => $scannedVariant['sku'],
            'source_location_id' => $sourceLoc['id'],
            'substitution_type' => $substitutionType,
            'substitution_note' => $subNote,
            'actor_id' => $actorId,
            'actor_source' => 'PACHIN',
            'idempotency_key' => $idempotencyKey,
        ]);
        $this->stampUnitActorAudit($unitId, $actorInfo);
        if (!empty($unit['manual_order_id'])) {
            $this->db->prepare("UPDATE oms_manual_order_items SET shipped_sku = :ss WHERE unit_id = :uid")
                ->execute([':ss' => $scannedVariant['sku'], ':uid' => $unitId]);
        }

        // Check shipping type & pop_enabled (multi-channel manual/WOO orders never require Snapp POP)
        $oi = null;
        if ($unit['order_item_id'] !== null) {
            $oiStmt = $this->db->prepare("SELECT * FROM oms_snapp_order_items WHERE id = :id");
            $oiStmt->execute([':id' => (int) $unit['order_item_id']]);
            $oi = $oiStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        [$shippingType, $popEnabled] = $this->resolveUnitShippingAndPop($unit, $oi);

        $stgFlowType = ($shippingType === 'FBM') ? 'FBM' : (!empty($unit['manual_order_id']) ? 'MANUAL' : 'EXPRESS');
        $this->stagingService->recordStagingIn([
            'unit_id'            => $unitId,
            'sku'                => $scannedVariant['sku'],
            'flow_type'          => $stgFlowType,
            'source_location_id' => (int) $sourceLoc['id'],
            'order_number'       => $unit['order_number'] ?? null,
            'actor_id'           => $actorInfo['id'],
            'actor_username'     => $actorInfo['username'],
            'note'               => $isSameSku ? 'جمع‌آوری و کنارگذاری جهت تحویل' : "کنارگذاری با جایگزینی ({$unit['ordered_sku']} -> {$scannedVariant['sku']})",
            'idempotency_key'    => "stg_in:u{$unitId}:pick:" . ($pickRes['movement']['id'] ?? $idempotencyKey),
        ]);

        // Stay in STG-1 after pick; never auto-handover on scan
        $fbmPrintQueueId = null;
        if ($shippingType === 'FBM' && empty($params['skip_print_queue'])) {
            $vendor = $this->resolveVendorByIdOrPrimary(!empty($unit['vendor_id']) ? (int) $unit['vendor_id'] : null)
                ?: ['vendor_code' => '', 'label' => 'اسنپ‌شاپ'];
            $fbmSerial = $unit['order_number'] ?: ('FBM-' . $unitId);
            $repo = new OrderPrintQueueRepository($this->db);
            $fbmPrintQueueId = $repo->enqueueWarehouseLabels([
                'print_type' => 'WAREHOUSE_LABEL',
                'order_id' => $unit['order_number'] ?: ('UNIT-' . $unitId),
                'snapp_order_number' => $unit['order_number'],
                'buyer_name' => $vendor['label'],
                'product_name' => $scannedVariant['full_name'],
                'sku' => $scannedVariant['sku'],
                'panel_label' => $vendor['label'],
                'pickup_time' => date('Y-m-d'),
                'labels' => [[
                    'barcode' => $fbmSerial,
                    'product_name' => $scannedVariant['full_name'],
                    'sku' => $scannedVariant['sku'],
                    'panel_label' => $vendor['label'],
                    'pickup_time' => date('Y-m-d'),
                ]],
            ]);
        }

        $orderTotalUnits = 1;
        $orderPackedUnits = 1;
        if (!empty($unit['order_number'])) {
            $progStmt = $this->db->prepare(
                "SELECT
                    COUNT(*) AS total_cnt,
                    SUM(CASE WHEN u.state IN ('PICKED_AND_PACKED','HANDOVER_PENDING_VERIFICATION','WITH_COURIER','DELIVERED') THEN 1 ELSE 0 END) AS packed_cnt
                 FROM oms_units u
                 LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
                 WHERE u.order_number = :onum
                   AND (COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) IS NULL OR COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) <> 'NORMAL')
                   AND u.state NOT IN ('CANCELLED_PRE_PICK','CANCELLED_POST_PICK_RESTOCKED_W1')"
            );
            $progStmt->execute([':onum' => $unit['order_number']]);
            $prog = $progStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $orderTotalUnits = max(1, (int) ($prog['total_cnt'] ?? 1));
            $orderPackedUnits = max(1, (int) ($prog['packed_cnt'] ?? 1));
        }
        $orderAllPacked = ($orderPackedUnits >= $orderTotalUnits);

        $initialPrint = null;
        if ($orderAllPacked && !empty($params['auto_print_initial'])) {
            $initialPrint = $this->enqueueStation2InitialLabelsAndReceipt([
                'order_number' => $unit['order_number'],
                'unit_id' => $unitId,
                'skip_print_queue' => !empty($params['skip_print_queue']),
            ]);
        }

        return [
            'unit' => $pickRes['unit'],
            'movement' => $pickRes['movement'] ?? null,
            'payable' => $pickRes['payable'] ?? null,
            'source_location' => $sourceLoc,
            'source_label' => $this->locationLabelPersian($sourceLoc['code']),
            'requires_pop' => ($shippingType === 'EXPRESS' && $popEnabled === 1),
            'shipping_type' => $shippingType,
            'fbm_print_queue_id' => $fbmPrintQueueId,
            'substituted' => !$isSameSku,
            'ordered_size' => $orderedVariant['size'],
            'shipped_size' => $scannedVariant['size'],
            'order_total_units' => $orderTotalUnits,
            'order_packed_units' => $orderPackedUnits,
            'order_all_packed' => $orderAllPacked,
            'initial_print' => $initialPrint,
        ];
    }

    public function expressBasketCheckUnit(array $params): array
    {
        $orderNumber = trim((string) ($params['order_number'] ?? ''));
        $unitIdParam = (int) ($params['unit_id'] ?? 0);
        $barcode = ProductVariantRepository::normalizeDigits(trim((string) ($params['barcode'] ?? '')));
        $actorInfo = $this->resolveActorInfo(isset($params['actor_id']) ? (int) $params['actor_id'] : null, $params['actor_username'] ?? null);

        if ($barcode === '') {
            throw new OmsValidationException('بارکد برچسب واحد (U-...) یا کد کالا را اسکن کنید.');
        }

        if ($orderNumber === '' && $unitIdParam > 0) {
            $u = $this->lifecycleService->getUnit($unitIdParam);
            $orderNumber = (string) ($u['order_number'] ?? '');
        }
        if ($orderNumber === '' && $unitIdParam <= 0) {
            throw new OmsValidationException('شماره سفارش یا شناسه واحد الزامی است.');
        }

        $hasBasketCols = $this->columnExists('oms_units', 'basket_checked_at');
        if (!$hasBasketCols) {
            throw new OmsDomainException('ستون‌های اسکن سبد خروج یافت نشد. مایگریشن ۰۱۷ را اجرا کنید.', 500, 'MIGRATION_REQUIRED');
        }

        return OmsDb::transactional($this->db, function () use ($orderNumber, $unitIdParam, $barcode, $actorInfo): array {
            if ($orderNumber !== '') {
                $stmt = $this->db->prepare(
                    "SELECT u.id, u.order_number, u.ordered_sku, u.shipped_sku, u.state, u.basket_checked_at
                     FROM oms_units u
                     LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
                     WHERE u.order_number = :onum
                       AND (COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) IS NULL OR COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) <> 'NORMAL')
                       AND u.state IN ('PICKED_AND_PACKED','HANDOVER_PENDING_VERIFICATION')
                     ORDER BY u.id ASC
                     FOR UPDATE"
                );
                $stmt->execute([':onum' => $orderNumber]);
            } else {
                $stmt = $this->db->prepare(
                    "SELECT id, order_number, ordered_sku, shipped_sku, state, basket_checked_at
                     FROM oms_units WHERE id = :uid AND state IN ('PICKED_AND_PACKED','HANDOVER_PENDING_VERIFICATION') FOR UPDATE"
                );
                $stmt->execute([':uid' => $unitIdParam]);
            }
            $units = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (empty($units)) {
                throw new OmsNotFoundException('هیچ کالای آماده‌ای برای این سفارش جهت کنترل خروج یافت نشد.');
            }

            $matched = null;
            $alreadyChecked = false;

            if (preg_match('/^U-(\d+)$/i', $barcode, $m)) {
                $targetUid = (int) $m[1];
                foreach ($units as $u) {
                    if ((int) $u['id'] === $targetUid) {
                        $matched = $u;
                        $alreadyChecked = !empty($u['basket_checked_at']);
                        break;
                    }
                }
                if (!$matched) {
                    throw new OmsDomainException(
                        "هشدار: برچسب {$barcode} متعلق به سفارش #{$orderNumber} نیست!",
                        409,
                        'BASKET_UNIT_WRONG_ORDER'
                    );
                }
            } else {
                $variant = $this->resolveBarcodeToVariant($barcode);
                $sku = $variant['sku'];
                foreach ($units as $u) {
                    $effSku = $u['shipped_sku'] ?: $u['ordered_sku'];
                    if ($effSku === $sku && empty($u['basket_checked_at'])) {
                        $matched = $u;
                        break;
                    }
                }
                if (!$matched) {
                    foreach ($units as $u) {
                        $effSku = $u['shipped_sku'] ?: $u['ordered_sku'];
                        if ($effSku === $sku) {
                            $matched = $u;
                            $alreadyChecked = true;
                            break;
                        }
                    }
                }
                if (!$matched) {
                    throw new OmsDomainException(
                        "کالای اسکن‌شده ({$sku}) در اقلام سفارش #{$orderNumber} وجود ندارد!",
                        409,
                        'BASKET_SKU_MISMATCH'
                    );
                }
            }

            if (!$alreadyChecked) {
                $this->db->prepare(
                    "UPDATE oms_units SET basket_checked_at = NOW(), basket_checked_by = :aid WHERE id = :uid"
                )->execute([':aid' => $actorInfo['id'], ':uid' => (int) $matched['id']]);
            }

            $checkedCount = 0;
            foreach ($units as $u) {
                if ((int) $u['id'] === (int) $matched['id'] || !empty($u['basket_checked_at'])) {
                    $checkedCount++;
                }
            }
            $totalCount = count($units);

            return [
                'order_number' => $orderNumber,
                'unit_id' => (int) $matched['id'],
                'unit_barcode' => 'U-' . $matched['id'],
                'already_checked' => $alreadyChecked,
                'checked_count' => $checkedCount,
                'total_count' => $totalCount,
                'all_checked' => ($checkedCount >= $totalCount),
            ];
        });
    }

    public function enqueueStation2InitialLabelsAndReceipt(array $params): array
    {
        $orderNumber = trim((string) ($params['order_number'] ?? ''));
        $unitIdParam = (int) ($params['unit_id'] ?? 0);
        $skipPrintQueue = !empty($params['skip_print_queue']);

        if ($orderNumber === '' && $unitIdParam > 0) {
            $u = $this->lifecycleService->getUnit($unitIdParam);
            $orderNumber = (string) ($u['order_number'] ?? '');
        }

        $sql = $orderNumber !== ''
            ? "SELECT u.*, pv.full_name, pv.size, c.name AS color_name, m.name AS model_name,
                      pv_ship.full_name AS shipped_name, pv_ship.size AS shipped_size, c_ship.name AS shipped_color_name, m_ship.name AS shipped_model_name,
                      COALESCE(ch.name, v.label, u.channel_code, u.channel) AS channel_label,
                      COALESCE(oi.shipping_type, u.channel_code, u.channel, 'EXPRESS') AS shipping_type,
                      COALESCE(NULLIF(u.customer_mobile,''), mo.customer_mobile) AS eff_mobile,
                      COALESCE(NULLIF(u.customer_neighborhood,''), mo.customer_neighborhood) AS eff_neighborhood
               FROM oms_units u
               LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
               LEFT JOIN oms_manual_orders mo ON mo.id = u.manual_order_id
               LEFT JOIN oms_vendors v ON v.id = u.vendor_id
               LEFT JOIN oms_sales_channels ch ON ch.code = COALESCE(u.channel_code, u.channel)
               LEFT JOIN product_variants pv ON pv.sku = u.ordered_sku
               LEFT JOIN products p ON p.id = pv.product_id
               LEFT JOIN models m ON m.id = p.model_id
               LEFT JOIN colors c ON c.id = pv.color_id
               LEFT JOIN product_variants pv_ship ON pv_ship.sku = u.shipped_sku
               LEFT JOIN products p_ship ON p_ship.id = pv_ship.product_id
               LEFT JOIN models m_ship ON m_ship.id = p_ship.model_id
               LEFT JOIN colors c_ship ON c_ship.id = pv_ship.color_id
               WHERE u.order_number = :onum
                 AND u.state NOT IN ('CANCELLED_PRE_PICK','CANCELLED_POST_PICK_RESTOCKED_W1')
               ORDER BY u.id ASC"
            : "SELECT u.*, pv.full_name, pv.size, c.name AS color_name, m.name AS model_name,
                      pv_ship.full_name AS shipped_name, pv_ship.size AS shipped_size, c_ship.name AS shipped_color_name, m_ship.name AS shipped_model_name,
                      COALESCE(ch.name, v.label, u.channel_code, u.channel) AS channel_label,
                      COALESCE(oi.shipping_type, u.channel_code, u.channel, 'EXPRESS') AS shipping_type,
                      COALESCE(NULLIF(u.customer_mobile,''), mo.customer_mobile) AS eff_mobile,
                      COALESCE(NULLIF(u.customer_neighborhood,''), mo.customer_neighborhood) AS eff_neighborhood
               FROM oms_units u
               LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
               LEFT JOIN oms_manual_orders mo ON mo.id = u.manual_order_id
               LEFT JOIN oms_vendors v ON v.id = u.vendor_id
               LEFT JOIN oms_sales_channels ch ON ch.code = COALESCE(u.channel_code, u.channel)
               LEFT JOIN product_variants pv ON pv.sku = u.ordered_sku
               LEFT JOIN products p ON p.id = pv.product_id
               LEFT JOIN models m ON m.id = p.model_id
               LEFT JOIN colors c ON c.id = pv.color_id
               LEFT JOIN product_variants pv_ship ON pv_ship.sku = u.shipped_sku
               LEFT JOIN products p_ship ON p_ship.id = pv_ship.product_id
               LEFT JOIN models m_ship ON m_ship.id = p_ship.model_id
               LEFT JOIN colors c_ship ON c_ship.id = pv_ship.color_id
               WHERE u.id = :uid";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($orderNumber !== '' ? [':onum' => $orderNumber] : [':uid' => $unitIdParam]);
        $units = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($units)) {
            throw new OmsNotFoundException('اقلامی برای چاپ فیش و برچسب یافت نشد.');
        }

        $rep = $units[0];
        $effOrderNum = (string) ($rep['order_number'] ?: ('UNIT-' . $rep['id']));
        $customerName = trim((string) ($rep['customer_name'] ?: 'مشتری'));
        $channelName = (string) ($rep['channel_label'] ?: 'اسنپ‌شاپ');
        $oiRep = null;
        if (!empty($rep['order_item_id'])) {
            $oiRepStmt = $this->db->prepare("SELECT * FROM oms_snapp_order_items WHERE id = :id LIMIT 1");
            $oiRepStmt->execute([':id' => (int) $rep['order_item_id']]);
            $oiRep = $oiRepStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        $repForResolve = $rep;
        if (strtoupper(trim((string) ($repForResolve['shipping_type'] ?? ''))) === 'SNAPP') {
            $repForResolve['shipping_type'] = '';
        }
        [$resolvedShipType] = $this->resolveUnitShippingAndPop($repForResolve, $oiRep);
        $deliveryType = $resolvedShipType !== '' ? $resolvedShipType : 'EXPRESS';

        // Consolidated receipt items grouped by shipped SKU
        $groupedItems = [];
        $unitLabels = [];
        $totalUnits = count($units);
        $faDigits = ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹'];
        $toFa = static fn($n): string => strtr((string) $n, $faDigits);

        foreach ($units as $idx => $u) {
            $sku = (string) ($u['shipped_sku'] ?: $u['ordered_sku']);
            $prodName = (string) ($u['shipped_name'] ?: $u['full_name'] ?: $sku);
            $modelName = (string) ($u['shipped_model_name'] ?: $u['model_name'] ?: $prodName);
            $colorName = (string) ($u['shipped_color_name'] ?: $u['color_name'] ?: '');
            $size = (string) ($u['shipped_size'] ?: $u['size'] ?: '-');

            if (!isset($groupedItems[$sku])) {
                $groupedItems[$sku] = [
                    'sku' => $sku,
                    'product_name' => $prodName,
                    'color_name' => $colorName,
                    'size' => $size,
                    'quantity' => 0,
                ];
            }
            $groupedItems[$sku]['quantity']++;

            $num = $idx + 1;
            $counter = "{$num}/{$totalUnits}";
            $counterFa = $toFa($num) . ' از ' . $toFa($totalUnits);
            $modelColorSize = trim($modelName . ($colorName !== '' ? " | {$colorName}" : '') . " | سایز {$size}");

            $unitLabels[] = [
                'unit_id' => (int) $u['id'],
                'barcode' => 'U-' . $u['id'],
                'unit_index' => $num,
                'unit_total' => $totalUnits,
                'counter_label' => $counter,
                'counter_fa' => $counterFa,
                'customer_name' => $customerName,
                'order_number' => $effOrderNum,
                'sku' => $sku,
                'model_name' => $modelName,
                'color_name' => $colorName,
                'size' => $size,
                'model_color_size' => $modelColorSize,
                'panel_label' => $customerName,
                'product_name' => "{$modelColorSize} ({$counterFa})",
                'pickup_time' => date('Y-m-d'),
            ];
        }

        $receiptPayload = [
            'order_id' => $effOrderNum,
            'snapp_order_number' => $effOrderNum,
            'channel_name' => $channelName,
            'delivery_type' => $deliveryType,
            'is_express' => ($deliveryType === 'EXPRESS'),
            'buyer_name' => $customerName,
            'buyer_phone' => (string) ($rep['eff_mobile'] ?? ''),
            'buyer_neighborhood' => (string) ($rep['eff_neighborhood'] ?? ''),
            'biker_name' => (string) ($rep['biker_name'] ?? ''),
            'order_date' => (string) ($rep['delivered_at'] ?? $rep['created_at'] ?? date('Y-m-d H:i:s')),
            'items' => array_values($groupedItems),
        ];

        $hubSettings = $this->getHubSettings();
        $printMode = $hubSettings['unit_barcode_print_mode'];
        $isManual = array_key_exists('is_manual', $params) ? (!empty($params['is_manual']) ? 1 : 0) : 1;
        $receiptQueueId = null;
        $labelQueueIds = [];

        if (!$skipPrintQueue && !OmsDb::isSandbox($this->db)) {
            $repo = new OrderPrintQueueRepository($this->db);
            $receiptPayload['is_manual'] = $isManual;
            $receiptPayload['unit_barcodes'] = array_map(static function (array $lbl): array {
                return [
                    'unit_id'       => (int) ($lbl['unit_id'] ?? 0),
                    'barcode'       => (string) ($lbl['barcode'] ?? ''),
                    'sku'           => (string) ($lbl['sku'] ?? ''),
                    'product_name'  => (string) ($lbl['model_color_size'] ?? $lbl['product_name'] ?? ''),
                    'size'          => (string) ($lbl['size'] ?? ''),
                    'counter_label' => (string) ($lbl['counter_label'] ?? ''),
                    'order_number'  => (string) ($lbl['order_number'] ?? ''),
                    'customer_name' => (string) ($lbl['customer_name'] ?? ''),
                ];
            }, $unitLabels);

            $receiptQueueId = $repo->enqueueOrderReceipt($receiptPayload);
            if ($receiptQueueId <= 0) {
                $receiptQueueId = null;
            }
        }

        return [
            'print_mode' => $printMode,
            'receipt_print_queue_id' => $receiptQueueId,
            'label_print_queue_ids' => $labelQueueIds,
            'receipt_payload' => $receiptPayload,
            'unit_labels' => $unitLabels,
        ];
    }

    public function expressVerifyPop(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        $orderNumberParam = trim((string) ($params['order_number'] ?? ''));
        $popCode = ProductVariantRepository::normalizeDigits(trim((string) ($params['pop_code'] ?? '')));
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;
        $idempotencyKey = trim((string) ($params['idempotency_key'] ?? ('pop_' . ($orderNumberParam ?: $unitId) . '_' . md5($popCode))));
        $simulateMode = strtoupper(trim((string) ($params['simulate_mode'] ?? '')));
        $hubSettings = $this->getHubSettings();
        $reqMobile = !empty($hubSettings['require_mobile_express_pop']);
        $reqNeighborhood = !empty($hubSettings['require_neighborhood_express_pop']);

        // Smart validation on submitted mobile immediately (even if optional, non-empty must match ^09\d{9}$)
        $submittedMobile = $this->normalizeAndValidateMobile($params['customer_mobile'] ?? '', false);
        $submittedNeighborhood = trim((string) ($params['customer_neighborhood'] ?? ''));
        $bikerName = trim((string) ($params['biker_name'] ?? ''));
        $bikerMobile = trim((string) ($params['biker_mobile'] ?? ''));

        if ($unitId <= 0 && $orderNumberParam === '') {
            throw new OmsValidationException('شناسه سفارش الزامی است.');
        }

        if ($unitId > 0) {
            $unit = $this->lifecycleService->getUnit($unitId);
            if ($orderNumberParam === '' && !empty($unit['order_number'])) {
                $orderNumberParam = (string) $unit['order_number'];
            }
        } else {
            $uFirst = $this->db->prepare(
                "SELECT id FROM oms_units WHERE order_number = :onum AND state NOT IN ('CANCELLED_PRE_PICK','CANCELLED_POST_PICK_RESTOCKED_W1') ORDER BY id ASC LIMIT 1"
            );
            $uFirst->execute([':onum' => $orderNumberParam]);
            $firstId = (int) $uFirst->fetchColumn();
            if ($firstId <= 0) {
                throw new OmsNotFoundException("سفارش #{$orderNumberParam} یافت نشد.");
            }
            $unit = $this->lifecycleService->getUnit($firstId);
            $unitId = $firstId;
        }

        // Load ALL non-cancelled Station 2 units for this order
        if ($orderNumberParam !== '') {
            $allStmt = $this->db->prepare(
                "SELECT u.*, oi.shipping_type, oi.pop_enabled
                 FROM oms_units u
                 LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
                 WHERE u.order_number = :onum
                   AND (COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) IS NULL OR COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) <> 'NORMAL')
                   AND u.state NOT IN ('CANCELLED_PRE_PICK','CANCELLED_POST_PICK_RESTOCKED_W1')
                 ORDER BY u.id ASC"
            );
            $allStmt->execute([':onum' => $orderNumberParam]);
            $orderUnits = $allStmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $orderUnits = [$unit];
        }
        if (empty($orderUnits)) {
            $orderUnits = [$unit];
        }

        // Lock handover until ALL units (N/N) are packed
        $reservedCnt = 0;
        $packedCnt = 0;
        foreach ($orderUnits as $ou) {
            if ($ou['state'] === 'RESERVED') {
                $reservedCnt++;
            } else {
                $packedCnt++;
            }
        }
        $totalCnt = count($orderUnits);
        if ($reservedCnt > 0) {
            throw new OmsDomainException(
                "تمام اقلام سفارش #{$orderNumberParam} هنوز بسته‌بندی نشده‌اند ({$packedCnt} از {$totalCnt} آماده). تا آماده‌سازی کامل، تحویل به پیک قفل است.",
                409,
                'ORDER_NOT_FULLY_PACKED'
            );
        }

        $oi = null;
        if ($unit['order_item_id'] !== null) {
            $oiStmt = $this->db->prepare("SELECT * FROM oms_snapp_order_items WHERE id = :id");
            $oiStmt->execute([':id' => (int) $unit['order_item_id']]);
            $oi = $oiStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        [$shippingType, $popEnabled] = $this->resolveUnitShippingAndPop($unit, $oi);
        $cleanSnappOrderNumber = $this->resolveCleanSnappOrderNumber($unit);

        $effMobile = $submittedMobile !== '' ? $submittedMobile : (string) ($unit['customer_mobile'] ?? '');
        $effNeighborhood = $submittedNeighborhood !== '' ? $submittedNeighborhood : (string) ($unit['customer_neighborhood'] ?? '');

        if ($shippingType === 'EXPRESS' && $popEnabled === 1) {
            $effMobile = $this->normalizeAndValidateMobile($effMobile, $reqMobile);
            if ($reqNeighborhood && $effNeighborhood === '') {
                throw new OmsValidationException('وارد کردن منطقه / محله مشتری هنگام تحویل اکسپرس الزامی است.');
            }
            if ($popCode === '' && $simulateMode === '') {
                throw new OmsValidationException('کد تحویل پیک (POP) الزامی است.');
            }
        } elseif ($effMobile !== '') {
            $effMobile = $this->normalizeAndValidateMobile($effMobile, false);
        }

        $vendor = $this->resolveVendorByIdOrPrimary(!empty($unit['vendor_id']) ? (int) $unit['vendor_id'] : null)
            ?: ['id' => null, 'vendor_code' => '', 'label' => 'اسنپ‌شاپ'];
        $effectiveVendorId = !empty($vendor['id']) ? (int) $vendor['id'] : (!empty($unit['vendor_id']) ? (int) $unit['vendor_id'] : null);
        $effectiveVendorCode = trim((string) ($vendor['vendor_code'] ?? ''));

        $isVerified = false;
        $isTimeout = false;
        $remoteMessage = '';

        if ($shippingType !== 'EXPRESS' || $popEnabled === 0 || $simulateMode === 'OK') {
            $isVerified = true;
            $remoteMessage = ($simulateMode === 'OK') ? 'Verified (simulated)' : 'POP bypassed (non-POP shipping type)';
        } elseif ($simulateMode === 'TIMEOUT') {
            $isTimeout = true;
            $remoteMessage = 'Snapp verify-pop timed out (simulated)';
        } else {
            if (!OmsDb::isSandbox($this->db)) {
                $probe = $this->resolveSnappExpressVendorAndOrder(
                    $cleanSnappOrderNumber,
                    $effectiveVendorId,
                    (string) ($unit['order_number'] ?? '')
                );
                if ($probe['found'] && $probe['vendor_code'] !== '') {
                    $effectiveVendorCode = $probe['vendor_code'];
                    if ($probe['vendor_id']) {
                        $effectiveVendorId = $probe['vendor_id'];
                        $unit['vendor_id'] = $probe['vendor_id'];
                    }
                    $vendor['vendor_code'] = $effectiveVendorCode;
                    $vendor['label'] = $probe['panel_label'] ?: $vendor['label'];
                }
            }
            if ($effectiveVendorCode === '') {
                throw new OmsValidationException('پنل اسنپ‌شاپ فعال برای بررسی کد POP یافت نشد.');
            }
            // Proxy to Snapp Automation API ONCE for the entire order on the verified panel
            $res = $this->callSnappVerifyPop($effectiveVendorCode, $cleanSnappOrderNumber, $popCode);
            if ($res['timeout_or_5xx']) {
                $isTimeout = true;
                $remoteMessage = $res['message'];
            } elseif ($res['verified']) {
                $isVerified = true;
                $remoteMessage = $res['message'];
            } else {
                throw new OmsValidationException($res['message'] ?: 'کد تحویل پیک (POP) نامعتبر است.');
            }
        }

        if ($isTimeout) {
            $timeoutUnits = [];
            foreach ($orderUnits as $ou) {
                $ouId = (int) $ou['id'];
                if (in_array($ou['state'], ['PICKED_AND_PACKED'], true)) {
                    $hr = $this->lifecycleService->handoverUnit([
                        'unit_id' => $ouId,
                        'pop_timeout' => true,
                        'actor_id' => $actorId,
                        'actor_source' => 'PACHIN',
                        'idempotency_key' => $idempotencyKey . '_u' . $ouId,
                        'note' => "verify-pop timeout: {$remoteMessage}",
                    ]);
                    $timeoutUnits[] = $hr['unit'];
                } else {
                    $timeoutUnits[] = $this->lifecycleService->getUnit($ouId);
                }
            }

            $this->outboxService->enqueue(
                'SNAPP',
                'SNAPP_VERIFY_POP_STATUS_CHECK',
                "order:{$unit['vendor_id']}:{$unit['order_number']}",
                [
                    'unit_id' => $unitId,
                    'unit_ids' => array_column($orderUnits, 'id'),
                    'vendor_id' => (int) $unit['vendor_id'],
                    'vendor_code' => $vendor['vendor_code'],
                    'order_number' => $unit['order_number'],
                    'snapp_order_number' => $cleanSnappOrderNumber,
                    'pop_code' => $popCode,
                    'check_endpoint' => "vendors/{$vendor['vendor_code']}/orders/{$cleanSnappOrderNumber}",
                ],
                "pop_check:{$unitId}:{$idempotencyKey}",
                null,
                OutboxService::PRIORITY_HIGH
            );

            return [
                'status' => 'PENDING_VERIFICATION',
                'message' => 'ارتباط با اسنپ با تاخیر مواجه شد؛ سفارش در وضعیت «در انتظار تایید اسنپ» ثبت و بررسی خودکار زمان‌بندی شد.',
                'unit' => $timeoutUnits[0] ?? $this->lifecycleService->getUnit($unitId),
                'units' => $timeoutUnits,
            ];
        }

        $handedUnits = [];
        foreach ($orderUnits as $ou) {
            $ouId = (int) $ou['id'];
            if (in_array($ou['state'], ['PICKED_AND_PACKED', 'HANDOVER_PENDING_VERIFICATION'], true)) {
                if (!empty($ou['staging_location_id'])) {
                    $ouFlowType = (($ou['shipping_type'] ?? '') === 'FBM') ? 'FBM' : (!empty($ou['manual_order_id']) ? 'MANUAL' : 'EXPRESS');
                    $this->stagingService->recordStagingOut([
                        'unit_id'            => $ouId,
                        'movement_type'      => StagingWarehouseService::MOVEMENT_OUT_HANDOVER,
                        'flow_type'          => $ouFlowType,
                        'sku'                => (string) ($ou['shipped_sku'] ?: $ou['ordered_sku']),
                        'source_location_id' => !empty($ou['source_location_id']) ? (int) $ou['source_location_id'] : null,
                        'order_number'       => $ou['order_number'] ?? null,
                        'actor_id'           => $actorId,
                        'actor_username'     => $params['actor_username'] ?? null,
                        'note'               => $popCode !== '' ? "خروج تحویل به پیک (POP {$popCode})" : 'خروج بابت تحویل نهایی سفارش',
                        'idempotency_key'    => "stg_out_pop:u{$ouId}:" . (count($orderUnits) === 1 ? $idempotencyKey : ($idempotencyKey . '_u' . $ouId)),
                    ]);
                }
                $hr = $this->lifecycleService->handoverUnit([
                    'unit_id' => $ouId,
                    'pop_verified' => $isVerified,
                    'actor_id' => $actorId,
                    'actor_source' => 'PACHIN',
                    'idempotency_key' => count($orderUnits) === 1 ? $idempotencyKey : ($idempotencyKey . '_u' . $ouId),
                    'note' => $popCode !== '' ? "POP verified ({$popCode})" : $remoteMessage,
                ]);
                $handedUnits[] = $hr['unit'];
            } else {
                $handedUnits[] = $this->lifecycleService->getUnit($ouId);
            }
        }

        // دریافت و ذخیره اطلاعات پیک (biker_info) و مشتری در CRM و oms_units برای تمام اقلام سفارش
        $deliveredAt = date('Y-m-d H:i:s');
        $existingUnit = $handedUnits[0] ?? $this->lifecycleService->getUnit($unitId);
        if ($bikerName === '' && $bikerMobile === '' && ($existingUnit['channel'] ?? '') === 'SNAPP') {
            try {
                $snappMeta = $this->fetchExpressSnappDetails($unitId);
                $bikerName = $snappMeta['biker_name'] ?? '';
                $bikerMobile = $snappMeta['biker_mobile'] ?? '';
            } catch (Throwable $ignore) {
            }
        }
        if ($bikerName === '') $bikerName = (string) ($existingUnit['biker_name'] ?? '');
        if ($bikerMobile === '') $bikerMobile = (string) ($existingUnit['biker_mobile'] ?? '');

        if ($this->columnExists('oms_units', 'customer_mobile')) {
            $updUnitStmt = $this->db->prepare(
                "UPDATE oms_units
                 SET customer_mobile = IF(:cm <> '', :cm2, customer_mobile),
                     customer_neighborhood = IF(:cn <> '', :cn2, customer_neighborhood),
                     biker_name = IF(:bn <> '', :bn2, biker_name),
                     biker_mobile = IF(:bm <> '', :bm2, biker_mobile),
                     delivered_at = COALESCE(delivered_at, :dat)
                 WHERE id = :uid"
            );
            foreach ($orderUnits as $ou) {
                $updUnitStmt->execute([
                    ':cm' => $effMobile, ':cm2' => $effMobile,
                    ':cn' => $effNeighborhood, ':cn2' => $effNeighborhood,
                    ':bn' => $bikerName, ':bn2' => $bikerName,
                    ':bm' => $bikerMobile, ':bm2' => $bikerMobile,
                    ':dat' => $deliveredAt,
                    ':uid' => (int) $ou['id'],
                ]);
            }
        }

        if ($this->tableExists('crm_customers') && $this->tableExists('crm_orders') && !empty($existingUnit['order_number'])) {
            try {
                $this->ensureCrmLoaded();
                $crmChannel = ($existingUnit['channel'] ?? '') === 'SNAPP'
                    ? 'snapp_shop'
                    : $this->mapOmsChannelToCrm((string) ($existingUnit['channel_code'] ?? $existingUnit['channel'] ?? 'manual'));
                $totalPriceSum = 0;
                $summaryParts = [];
                $vStmt = $this->db->prepare("SELECT full_name, base_selling_price FROM product_variants WHERE sku = :s LIMIT 1");
                foreach ($handedUnits as $hu) {
                    $skuUsed = (string) ($hu['shipped_sku'] ?: $hu['ordered_sku']);
                    $vStmt->execute([':s' => $skuUsed]);
                    $vRow = $vStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                    $totalPriceSum += (int) ($vRow['base_selling_price'] ?? 0);
                    $summaryParts[] = trim(($vRow['full_name'] ?? $skuUsed) . ' (1 عدد)');
                }

                crm_update_order_contact($this->db, $crmChannel, (string) $existingUnit['order_number'], [
                    'customer_phone' => $effMobile,
                    'address_area'   => $effNeighborhood,
                    'customer_name'  => (string) ($existingUnit['customer_name'] ?? ''),
                    'biker_name'     => $bikerName,
                    'biker_phone'    => $bikerMobile,
                    'delivered_at'   => $deliveredAt,
                    'total_price'    => $totalPriceSum,
                    'items_summary'  => implode(' | ', $summaryParts),
                ]);
            } catch (Throwable $ignore) {
            }
        }

        return [
            'status' => 'VERIFIED',
            'message' => count($orderUnits) > 1
                ? "تحویل کامل سفارش (" . count($orderUnits) . " قلم) به پیک تایید و در CRM ذخیره شد."
                : 'تحویل به پیک با موفقیت ثبت و در CRM ذخیره شد.',
            'unit' => $this->lifecycleService->getUnit($unitId),
            'units' => $handedUnits,
            'verified_count' => count($handedUnits),
            'biker_name' => $bikerName,
            'biker_mobile' => $bikerMobile,
            'delivered_at' => $deliveredAt,
        ];
    }

    public function updateOrderCustomerCrm(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        if ($unitId <= 0) {
            throw new OmsValidationException('شناسه سفارش الزامی است.');
        }
        $mobile = $this->normalizeAndValidateMobile($params['customer_mobile'] ?? '', false);
        $neighborhood = trim((string) ($params['customer_neighborhood'] ?? ''));
        $customerName = trim((string) ($params['customer_name'] ?? ''));

        $unit = $this->lifecycleService->getUnit($unitId);

        if ($this->columnExists('oms_units', 'customer_mobile')) {
            $this->db->prepare(
                "UPDATE oms_units
                 SET customer_mobile = :mob,
                     customer_neighborhood = :nb,
                     customer_name = IF(:cn <> '', :cn2, customer_name)
                 WHERE id = :uid"
            )->execute([
                ':mob' => $mobile !== '' ? $mobile : null,
                ':nb' => $neighborhood !== '' ? $neighborhood : null,
                ':cn' => $customerName,
                ':cn2' => $customerName,
                ':uid' => $unitId,
            ]);
        }

        if (!empty($unit['manual_order_id'])) {
            $this->db->prepare(
                "UPDATE oms_manual_orders
                 SET customer_mobile = :mob,
                     customer_neighborhood = :nb,
                     customer_name = IF(:cn <> '', :cn2, customer_name)
                 WHERE id = :mid"
            )->execute([
                ':mob' => $mobile !== '' ? $mobile : null,
                ':nb' => $neighborhood !== '' ? $neighborhood : null,
                ':cn' => $customerName,
                ':cn2' => $customerName,
                ':mid' => (int) $unit['manual_order_id'],
            ]);
        }

        if ($this->tableExists('crm_customers') && $this->tableExists('crm_orders') && !empty($unit['order_number'])) {
            $this->ensureCrmLoaded();
            $crmChannel = ($unit['channel'] ?? '') === 'SNAPP'
                ? 'snapp_shop'
                : $this->mapOmsChannelToCrm((string) ($unit['channel_code'] ?? $unit['channel'] ?? 'manual'));
            crm_update_order_contact($this->db, $crmChannel, (string) $unit['order_number'], [
                'customer_phone' => $mobile,
                'address_area'   => $neighborhood,
                'customer_name'  => $customerName !== '' ? $customerName : (string) ($unit['customer_name'] ?? ''),
                'biker_name'     => (string) ($unit['biker_name'] ?? ''),
                'biker_phone'    => (string) ($unit['biker_mobile'] ?? ''),
                'delivered_at'   => (string) ($unit['delivered_at'] ?? $unit['handed_over_at'] ?? ''),
            ]);
        }

        return [
            'unit' => $this->lifecycleService->getUnit($unitId),
            'customer_mobile' => $mobile,
            'customer_neighborhood' => $neighborhood,
            'message' => 'اطلاعات موبایل و محله مشتری با موفقیت در CRM به‌روزرسانی شد.',
        ];
    }

    public function expressCorrectMistake(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        $actualBarcode = trim((string) (
            $params['actual_shipped_barcode']
            ?? ($params['actual_shipped_sku']
            ?? ($params['actual_barcode']
            ?? ($params['new_sku']
            ?? ($params['sku'] ?? ''))))
        ));
        $rawSubType = strtoupper(trim((string) ($params['substitution_type'] ?? '')));
        $overrideLocId = isset($params['source_location_id']) && $params['source_location_id'] !== '' ? (int) $params['source_location_id'] : null;
        $note = trim((string) ($params['note'] ?? ''));
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;
        $idempotencyKey = trim((string) ($params['idempotency_key'] ?? ('mistake_' . $unitId . '_' . uniqid('', true))));

        if ($unitId <= 0 || $actualBarcode === '') {
            throw new OmsValidationException('شناسه سفارش و بارکد کالای واقعی ارسالی الزامی است.');
        }

        $actualVariant = $this->resolveBarcodeToVariant($actualBarcode);
        $actualSku = $actualVariant['sku'];

        return OmsDb::transactional($this->db, function () use ($unitId, $actualSku, $rawSubType, $overrideLocId, $note, $actorId, $idempotencyKey): array {
            $uStmt = $this->db->prepare("SELECT * FROM oms_units WHERE id = :id FOR UPDATE");
            $uStmt->execute([':id' => $unitId]);
            $unit = $uStmt->fetch(PDO::FETCH_ASSOC);
            if (!$unit) {
                throw new OmsNotFoundException("واحد سفارشی #{$unitId} یافت نشد.");
            }
            $prevShippedSku = $unit['shipped_sku'] ?: $unit['ordered_sku'];
            if ($prevShippedSku === $actualSku) {
                throw new OmsValidationException('کد کالای واقعی اسکن‌شده با کالای ثبت‌شده یکسان است.');
            }
            $state = (string) $unit['state'];
            $isReserved = ($state === 'RESERVED');
            $isStaged = in_array($state, ['PICKED_AND_PACKED', 'HANDOVER_PENDING_VERIFICATION'], true);
            $isPostHandover = in_array($state, ['WITH_COURIER', 'IN_TRANSIT_TO_SNAPP', 'DELIVERED'], true);
            if (!$isReserved && !$isStaged && !$isPostHandover) {
                throw new InvalidStateTransitionException("تعویض یا اصلاح کالا در وضعیت {$state} مجاز نیست.");
            }

            $allowedSubTypes = ['AGREED', 'STOCKOUT', 'MISTAKE', 'POST_RETURN_FIXED'];
            $subType = in_array($rawSubType, $allowedSubTypes, true)
                ? $rawSubType
                : ($isPostHandover ? 'MISTAKE' : 'AGREED');
            if ($note === '') {
                $note = $isPostHandover
                    ? 'اصلاح کالای ارسالی (ثبت اشتباه سهوی)'
                    : 'تعویض / جایگزینی کالا پیش از تحویل';
            }

            $prevLocId = !empty($unit['source_location_id'])
                ? (int) $unit['source_location_id']
                : (int) $this->locationService->getByCode(OmsLocationService::CODE_W1)['id'];

            // Resolve best available source warehouse for the replacement SKU
            $newLocId = $prevLocId;
            if ($overrideLocId !== null && $overrideLocId > 0) {
                $bestLoc = $this->resolveSourceLocationForSku($actualSku, null, $overrideLocId);
                $newLocId = (int) $bestLoc['id'];
            } else {
                $hasStockAtPrev = false;
                if (!$isReserved) {
                    $balStmt = $this->db->prepare("SELECT COALESCE(on_hand, 0) FROM oms_stock_balances WHERE sku = :sku AND location_id = :lid LIMIT 1");
                    $balStmt->execute([':sku' => $actualSku, ':lid' => $prevLocId]);
                    $prevOnHand = $balStmt->fetchColumn();
                    $hasStockAtPrev = ($prevOnHand !== false && (int) $prevOnHand >= 1);
                }
                if (!$hasStockAtPrev) {
                    try {
                        $bestLoc = $this->resolveSourceLocationForSku($actualSku, null, null);
                        $newLocId = (int) $bestLoc['id'];
                    } catch (Throwable $ignore) {
                        $newLocId = $prevLocId;
                    }
                }
            }

            $skus = array_values(array_unique([$prevShippedSku, $actualSku]));
            $locIds = array_values(array_unique([$prevLocId, $newLocId]));
            OmsDb::lockSkusAndBalances($this->db, $skus, $locIds);

            $groupId = ($isReserved ? 'SWAP_RES_' : ($isStaged ? 'SWAP_STG_' : 'MISTAKE_')) . $unitId . '_' . bin2hex(random_bytes(4));
            $movements = [];

            if ($isReserved) {
                // Branch A: RESERVED ("در انتظار") — move ACTIVE reservation from SKU A to SKU B without deducting physical stock twice
                $oldResId = !empty($unit['reservation_id']) ? (int) $unit['reservation_id'] : 0;
                $resChannel = in_array(strtoupper((string) ($unit['channel'] ?? '')), ['SNAPP', 'WOO', 'POS'], true)
                    ? strtoupper((string) $unit['channel'])
                    : 'WOO';
                $resKind = 'CONFIRMED';

                if ($oldResId > 0) {
                    $rStmt = $this->db->prepare("SELECT * FROM oms_reservations WHERE id = :id FOR UPDATE");
                    $rStmt->execute([':id' => $oldResId]);
                    $oldRes = $rStmt->fetch(PDO::FETCH_ASSOC);
                    if ($oldRes && $oldRes['status'] === 'ACTIVE') {
                        $resChannel = (string) ($oldRes['channel'] ?: $resChannel);
                        $resKind = (string) ($oldRes['reservation_kind'] ?: $resKind);
                        if ((int) $oldRes['qty'] <= 1) {
                            $this->db->prepare("UPDATE oms_reservations SET status = 'RELEASED' WHERE id = :id")->execute([':id' => $oldResId]);
                        } else {
                            $this->db->prepare("UPDATE oms_reservations SET qty = qty - 1 WHERE id = :id")->execute([':id' => $oldResId]);
                            $this->db->prepare(
                                "INSERT INTO oms_reservations
                                    (channel, vendor_id, order_number, order_item_id, sku, location_id, qty, reservation_kind, status, request_key, idempotency_key)
                                 VALUES (:ch, :vid, :onum, :oid, :sku, :lid, 1, :kind, 'RELEASED', :rkey, :ikey)"
                            )->execute([
                                ':ch' => $resChannel,
                                ':vid' => $oldRes['vendor_id'],
                                ':onum' => $oldRes['order_number'],
                                ':oid' => $oldRes['order_item_id'],
                                ':sku' => $oldRes['sku'],
                                ':lid' => (int) $oldRes['location_id'],
                                ':kind' => $resKind,
                                ':rkey' => "swap_rel:{$groupId}",
                                ':ikey' => "swap_rel:{$groupId}",
                            ]);
                        }
                    }
                }

                $newResKey = "swap_res:{$groupId}";
                $this->db->prepare(
                    "INSERT INTO oms_reservations
                        (channel, vendor_id, order_number, order_item_id, sku, location_id, qty, reservation_kind, status, request_key, idempotency_key)
                     VALUES (:ch, :vid, :onum, :oid, :sku, :lid, 1, :kind, 'ACTIVE', :rkey, :ikey)"
                )->execute([
                    ':ch' => $resChannel,
                    ':vid' => $unit['vendor_id'],
                    ':onum' => $unit['order_number'] ?: (string) $unitId,
                    ':oid' => $unit['order_item_id'],
                    ':sku' => $actualSku,
                    ':lid' => $newLocId,
                    ':kind' => $resKind,
                    ':rkey' => $newResKey,
                    ':ikey' => $newResKey,
                ]);
                $newResId = (int) $this->db->lastInsertId();

                $this->db->prepare(
                    "UPDATE oms_units
                     SET shipped_sku = :shipped,
                         source_location_id = :lid,
                         current_location_id = :lid2,
                         reservation_id = :rid,
                         substitution_type = :stype,
                         substitution_note = :note
                     WHERE id = :uid"
                )->execute([
                    ':shipped' => $actualSku,
                    ':lid' => $newLocId,
                    ':lid2' => $newLocId,
                    ':rid' => $newResId,
                    ':stype' => $subType,
                    ':note' => mb_substr($note, 0, 250),
                    ':uid' => $unitId,
                ]);
            } else {
                // Branch B (Staged STG-1) & Branch C (Post-handover): +1 prevShippedSku to prevLocId, -1 actualSku from newLocId
                $reasonCode = $isPostHandover ? 'POST_SHIPMENT_MISTAKE' : 'PRE_HANDOVER_SWAP';
                $mPlus = $this->ledgerService->move(
                    $prevShippedSku,
                    null,
                    $prevLocId,
                    1,
                    'SUBSTITUTION_RECONCILE',
                    "mistake_plus:{$idempotencyKey}",
                    $unitId,
                    $groupId,
                    $reasonCode,
                    $unit['order_number'] ?: (string) $unitId,
                    $actorId,
                    "{$note} (+1 {$prevShippedSku})",
                    'PACHIN',
                    false
                );
                $mMinus = $this->ledgerService->move(
                    $actualSku,
                    $newLocId,
                    null,
                    1,
                    'SUBSTITUTION_RECONCILE',
                    "mistake_minus:{$idempotencyKey}",
                    $unitId,
                    $groupId,
                    $reasonCode,
                    $unit['order_number'] ?: (string) $unitId,
                    $actorId,
                    "{$note} (-1 {$actualSku})",
                    'PACHIN',
                    false
                );
                $movements = [$mPlus, $mMinus];

                $this->db->prepare(
                    "UPDATE oms_units
                     SET shipped_sku = :shipped,
                         source_location_id = :lid,
                         substitution_type = :stype,
                         substitution_note = :note
                     WHERE id = :uid"
                )->execute([
                    ':shipped' => $actualSku,
                    ':lid' => $newLocId,
                    ':stype' => $subType,
                    ':note' => mb_substr($note, 0, 250),
                    ':uid' => $unitId,
                ]);

                if ($isStaged && !empty($unit['staging_location_id'])) {
                    $actorInfo = $this->resolveActorInfo($actorId);
                    $stgFlow = !empty($unit['manual_order_id']) ? 'MANUAL' : 'EXPRESS';
                    $prevStgLocId = (int) $unit['staging_location_id'];
                    $prevBerelianBatchId = !empty($unit['berelian_batch_id']) ? (int) $unit['berelian_batch_id'] : null;
                    $this->stagingService->recordStagingOut([
                        'unit_id'                    => $unitId,
                        'movement_type'              => StagingWarehouseService::MOVEMENT_RETURN_SUB,
                        'flow_type'                  => $stgFlow,
                        'sku'                        => $prevShippedSku,
                        'source_location_id'         => $prevLocId,
                        'order_number'               => $unit['order_number'] ?? null,
                        'actor_id'                   => $actorInfo['id'],
                        'actor_username'             => $actorInfo['username'],
                        'note'                       => "برگشت از کنارگذاری بابت تعویض کالا ({$prevShippedSku} -> {$actualSku})",
                        'idempotency_key'            => "stg_sub_out:{$groupId}",
                        'reversed_berelian_batch_id' => $prevBerelianBatchId,
                    ]);
                    if ($prevBerelianBatchId !== null) {
                        $this->db->prepare("UPDATE oms_units SET berelian_batch_id = NULL WHERE id = :uid")->execute([':uid' => $unitId]);
                    }
                    $this->stagingService->recordStagingIn([
                        'unit_id'             => $unitId,
                        'staging_location_id' => $prevStgLocId,
                        'sku'                 => $actualSku,
                        'flow_type'           => $stgFlow,
                        'source_location_id'  => $newLocId,
                        'order_number'        => $unit['order_number'] ?? null,
                        'actor_id'            => $actorInfo['id'],
                        'actor_username'      => $actorInfo['username'],
                        'allow_restage'       => true,
                        'note'                => "ورود کالای جایگزین به کنارگذاری ({$actualSku})",
                        'idempotency_key'     => "stg_sub_in:{$groupId}",
                    ]);
                }
            }

            if (!empty($unit['manual_order_id'])) {
                $this->db->prepare("UPDATE oms_manual_order_items SET shipped_sku = :ss WHERE unit_id = :uid")
                    ->execute([':ss' => $actualSku, ':uid' => $unitId]);
            }

            $logNote = $isReserved
                ? "Pre-pick swap (RESERVED): {$prevShippedSku} -> {$actualSku}"
                : ($isStaged
                    ? "Staged swap (STG-1): {$prevShippedSku} -> {$actualSku}"
                    : "Post-shipment MISTAKE recorded: {$prevShippedSku} -> {$actualSku}");

            $this->db->prepare(
                "INSERT INTO oms_unit_state_logs
                    (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
                 VALUES (:uid, :st, :st, 'MANAGER_ACTION', :ref, :aid, 'PACHIN', :note)"
            )->execute([
                ':uid' => $unitId,
                ':st' => $state,
                ':ref' => ($isPostHandover ? 'MISTAKE_FIX:' : 'ITEM_SWAP:') . $idempotencyKey,
                ':aid' => $actorId,
                ':note' => $logNote,
            ]);

            foreach ($skus as $s) {
                $this->outboxService->syncSkuPushTargets($s, true, OutboxService::PRIORITY_HIGH);
            }

            return [
                'unit' => $this->lifecycleService->getUnit($unitId),
                'previous_sku' => $prevShippedSku,
                'actual_sku' => $actualSku,
                'source_location_id' => $newLocId,
                'transfer_group_id' => $groupId,
                'movements' => $movements,
            ];
        });
    }

    // =========================================================================
    // 4. STATION 3 — PHYSICAL RETURN RECEIVING + SELF-HEALING + CLAIMS
    // =========================================================================

    public function getReturnsQueue(?int $vendorId = null): array
    {
        $whereVendor = ($vendorId && $vendorId > 0) ? " AND u.vendor_id = :vid " : "";
        $params = ($vendorId && $vendorId > 0) ? [':vid' => $vendorId] : [];
        $hasRetCols = $this->columnExists('oms_units', 'return_previous_state');
        $retColsSql = $hasRetCols
            ? ", u.return_previous_state, u.return_tracking_code, u.return_shipping_method, u.return_notes_json, COALESCE(NULLIF(u.customer_mobile,''), mo.customer_mobile) AS customer_mobile"
            : ", NULL AS return_previous_state, NULL AS return_tracking_code, NULL AS return_shipping_method, NULL AS return_notes_json, mo.customer_mobile";

        $sql = "
            SELECT u.id AS unit_id, u.vendor_id, u.order_number, u.channel, u.channel_code, u.customer_name,
                   u.ordered_sku, u.shipped_sku, u.substitution_type, u.state, u.label_serial, u.requires_urgent_fbs_recall,
                   u.source_location_id, u.updated_at {$retColsSql},
                   v.vendor_code, v.label AS vendor_label,
                   COALESCE(ch.name, v.label, u.channel_code, u.channel) AS channel_label,
                   oi.shipping_type,
                   pv_ord.full_name AS ordered_name, pv_ord.size AS ordered_size,
                   pv_ship.full_name AS shipped_name, pv_ship.size AS shipped_size,
                   l_src.code AS source_location_code,
                   p_pay.id AS pezhvak_payable_id, p_pay.status AS pezhvak_payable_status,
                   COALESCE(
                       (SELECT pi.image_url FROM product_images pi WHERE pi.sku = COALESCE(u.shipped_sku, u.ordered_sku) ORDER BY pi.sort_order ASC, pi.id ASC LIMIT 1),
                       (SELECT pi2.image_url FROM product_images pi2 INNER JOIN product_variants pv2 ON pv2.sku = pi2.sku
                        WHERE pv2.product_id = pv_ord.product_id AND (pv2.color_id <=> pv_ord.color_id)
                        ORDER BY pi2.sort_order ASC, pi2.id ASC LIMIT 1)
                   ) AS image_url
            FROM oms_units u
            LEFT JOIN oms_vendors v ON v.id = u.vendor_id
            LEFT JOIN oms_sales_channels ch ON ch.code = COALESCE(u.channel_code, u.channel)
            LEFT JOIN oms_manual_orders mo ON mo.id = u.manual_order_id
            LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
            LEFT JOIN product_variants pv_ord ON pv_ord.sku = u.ordered_sku
            LEFT JOIN product_variants pv_ship ON pv_ship.sku = u.shipped_sku
            LEFT JOIN oms_locations l_src ON l_src.id = u.source_location_id
            LEFT JOIN oms_pezhvak_payables p_pay ON p_pay.unit_id = u.id
            WHERE u.state IN ('RETURN_IN_TRANSIT','RETURN_REQUESTED','RETURNED_TO_SNAPP','SNAPP_UNEXPLAINED')
              {$whereVendor}
            ORDER BY u.requires_urgent_fbs_recall DESC, FIELD(u.state,'RETURN_IN_TRANSIT','RETURNED_TO_SNAPP','RETURN_REQUESTED','SNAPP_UNEXPLAINED'), u.updated_at ASC, u.id ASC
            LIMIT 200
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($items as &$it) {
            $it['return_notes'] = !empty($it['return_notes_json']) ? (json_decode((string) $it['return_notes_json'], true) ?: []) : [];
        }
        return ['items' => $items];
    }

    public function lookupReturnUnit(string $query, ?int $vendorId = null, string $mode = 'auto'): array
    {
        $q = ProductVariantRepository::normalizeDigits(trim($query));
        if ($q === '') {
            throw new OmsValidationException('سریال لیبل اسنپ یا شماره سفارش الزامی است.');
        }

        $hasSalesChannels = $this->tableExists('oms_sales_channels');
        $hasChannelCode = $this->columnExists('oms_units', 'channel_code');
        $channelCols = $hasChannelCode ? ", u.channel, u.channel_code" : ", u.channel, NULL AS channel_code";
        $channelLabelExpr = $hasSalesChannels && $hasChannelCode
            ? "COALESCE(ch.name, v.label, u.channel_code, u.channel) AS channel_label"
            : "COALESCE(v.label, u.channel) AS channel_label";
        $channelJoin = ($hasSalesChannels && $hasChannelCode)
            ? "LEFT JOIN oms_sales_channels ch ON ch.code = COALESCE(u.channel_code, u.channel)"
            : "";

        $whereVendor = ($vendorId && $vendorId > 0) ? " AND u.vendor_id = :vid " : "";
        $params = [':q1' => $q, ':q2' => $q];
        if ($vendorId && $vendorId > 0) {
            $params[':vid'] = $vendorId;
        }

        if ($mode !== 'fallback_sku') {
            $stmt = $this->db->prepare(
                "SELECT u.id AS unit_id, u.vendor_id, u.order_number {$channelCols}, u.customer_name,
                        u.ordered_sku, u.shipped_sku, u.substitution_type, u.state, u.label_serial, u.requires_urgent_fbs_recall,
                        v.label AS vendor_label,
                        {$channelLabelExpr},
                        pv_ord.full_name AS ordered_name, pv_ord.size AS ordered_size, pv_ord.product_id AS ord_product_id, pv_ord.color_id AS ord_color_id,
                        pv_ship.full_name AS shipped_name, pv_ship.size AS shipped_size,
                        COALESCE(
                            (SELECT pi.image_url FROM product_images pi WHERE pi.sku = COALESCE(u.shipped_sku, u.ordered_sku) ORDER BY pi.sort_order ASC, pi.id ASC LIMIT 1),
                            (SELECT pi2.image_url FROM product_images pi2 INNER JOIN product_variants pv2 ON pv2.sku = pi2.sku
                             WHERE pv2.product_id = pv_ord.product_id AND (pv2.color_id <=> pv_ord.color_id)
                             ORDER BY pi2.sort_order ASC, pi2.id ASC LIMIT 1)
                        ) AS image_url
                 FROM oms_units u
                 LEFT JOIN oms_vendors v ON v.id = u.vendor_id
                 {$channelJoin}
                 LEFT JOIN product_variants pv_ord ON pv_ord.sku = u.ordered_sku
                 LEFT JOIN product_variants pv_ship ON pv_ship.sku = u.shipped_sku
                 WHERE (u.label_serial = :q1 OR u.order_number = :q2)
                   AND u.state IN ('RETURN_IN_TRANSIT','RETURNED_TO_SNAPP','RETURN_REQUESTED','SNAPP_UNEXPLAINED','LOST_SUSPECTED','CLAIM_REQUESTED','CLAIM_APPROVED','CLAIM_PAID','AT_FBS','IN_TRANSIT_TO_SNAPP','WITH_COURIER','DELIVERED')
                   AND (
                       u.state NOT IN ('CLAIM_REQUESTED','CLAIM_APPROVED','CLAIM_PAID')
                       OR EXISTS (
                           SELECT 1 FROM oms_claims c
                           WHERE c.unit_id = u.id AND c.claim_reason IN ('LOST_IN_FBS','LOST_IN_TRANSIT')
                       )
                   )
                   {$whereVendor}
                 ORDER BY FIELD(u.state, 'RETURN_IN_TRANSIT','RETURNED_TO_SNAPP','RETURN_REQUESTED','SNAPP_UNEXPLAINED','LOST_SUSPECTED','CLAIM_REQUESTED','CLAIM_APPROVED','CLAIM_PAID','AT_FBS','IN_TRANSIT_TO_SNAPP','WITH_COURIER','DELIVERED'), u.id ASC
                 LIMIT 5"
            );
            $stmt->execute($params);
            $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($matches)) {
                return ['match_mode' => 'EXACT_LABEL_OR_ORDER', 'fifo_suggested_active' => false, 'units' => $matches];
            }
        }

        // Fallback FIFO هوشمند: اول مرجوعی‌های باز (از جمله RETURN_IN_TRANSIT)، سپس قدیمی‌ترین سفارش ارسالی/تحویلی برای آن SKU
        $variant = $this->resolveBarcodeToVariant($q);
        $fParams = [':sku1' => $variant['sku'], ':sku2' => $variant['sku']];
        if ($vendorId && $vendorId > 0) {
            $fParams[':vid'] = $vendorId;
        }
        $fStmt = $this->db->prepare(
            "SELECT u.id AS unit_id, u.vendor_id, u.order_number {$channelCols}, u.customer_name,
                    u.ordered_sku, u.shipped_sku, u.substitution_type, u.state, u.label_serial, u.requires_urgent_fbs_recall,
                    v.label AS vendor_label,
                    {$channelLabelExpr},
                    pv_ord.full_name AS ordered_name, pv_ord.size AS ordered_size, pv_ord.product_id AS ord_product_id, pv_ord.color_id AS ord_color_id,
                    pv_ship.full_name AS shipped_name, pv_ship.size AS shipped_size,
                    COALESCE(
                        (SELECT pi.image_url FROM product_images pi WHERE pi.sku = COALESCE(u.shipped_sku, u.ordered_sku) ORDER BY pi.sort_order ASC, pi.id ASC LIMIT 1),
                        (SELECT pi2.image_url FROM product_images pi2 INNER JOIN product_variants pv2 ON pv2.sku = pi2.sku
                         WHERE pv2.product_id = pv_ord.product_id AND (pv2.color_id <=> pv_ord.color_id)
                         ORDER BY pi2.sort_order ASC, pi2.id ASC LIMIT 1)
                    ) AS image_url
             FROM oms_units u
             LEFT JOIN oms_vendors v ON v.id = u.vendor_id
             {$channelJoin}
             LEFT JOIN product_variants pv_ord ON pv_ord.sku = u.ordered_sku
             LEFT JOIN product_variants pv_ship ON pv_ship.sku = u.shipped_sku
             WHERE (u.ordered_sku = :sku1 OR u.shipped_sku = :sku2)
               AND u.state IN ('RETURN_IN_TRANSIT','RETURNED_TO_SNAPP','SNAPP_UNEXPLAINED','RETURN_REQUESTED','LOST_SUSPECTED','CLAIM_REQUESTED','CLAIM_APPROVED','CLAIM_PAID')
               AND (
                   u.state NOT IN ('CLAIM_REQUESTED','CLAIM_APPROVED','CLAIM_PAID')
                   OR EXISTS (
                       SELECT 1 FROM oms_claims c
                       WHERE c.unit_id = u.id AND c.claim_reason IN ('LOST_IN_FBS','LOST_IN_TRANSIT')
                   )
               )
               {$whereVendor}
             ORDER BY FIELD(u.state, 'RETURN_IN_TRANSIT','RETURNED_TO_SNAPP','RETURN_REQUESTED','SNAPP_UNEXPLAINED','LOST_SUSPECTED','CLAIM_REQUESTED','CLAIM_APPROVED','CLAIM_PAID'), u.id ASC
             LIMIT 5"
        );
        $fStmt->execute($fParams);
        $fallbackMatches = $fStmt->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($fallbackMatches)) {
            return ['match_mode' => 'FALLBACK_SKU_FIFO', 'suggested_from_active' => false, 'fifo_suggested_active' => false, 'units' => $fallbackMatches];
        }

        // اگر مرجوعی بازی وجود نداشت: پیشنهاد قدیمی‌ترین سفارش تحویل‌شده / نزد پیک برای آن SKU
        $activeStmt = $this->db->prepare(
            "SELECT u.id AS unit_id, u.vendor_id, u.order_number {$channelCols}, u.customer_name,
                    u.ordered_sku, u.shipped_sku, u.substitution_type, u.state, u.label_serial, u.requires_urgent_fbs_recall,
                    v.label AS vendor_label,
                    {$channelLabelExpr},
                    pv_ord.full_name AS ordered_name, pv_ord.size AS ordered_size, pv_ord.product_id AS ord_product_id, pv_ord.color_id AS ord_color_id,
                    pv_ship.full_name AS shipped_name, pv_ship.size AS shipped_size,
                    COALESCE(
                        (SELECT pi.image_url FROM product_images pi WHERE pi.sku = COALESCE(u.shipped_sku, u.ordered_sku) ORDER BY pi.sort_order ASC, pi.id ASC LIMIT 1),
                        (SELECT pi2.image_url FROM product_images pi2 INNER JOIN product_variants pv2 ON pv2.sku = pi2.sku
                         WHERE pv2.product_id = pv_ord.product_id AND (pv2.color_id <=> pv_ord.color_id)
                         ORDER BY pi2.sort_order ASC, pi2.id ASC LIMIT 1)
                    ) AS image_url
             FROM oms_units u
             LEFT JOIN oms_vendors v ON v.id = u.vendor_id
             {$channelJoin}
             LEFT JOIN product_variants pv_ord ON pv_ord.sku = u.ordered_sku
             LEFT JOIN product_variants pv_ship ON pv_ship.sku = u.shipped_sku
             WHERE (u.ordered_sku = :sku1 OR u.shipped_sku = :sku2)
               AND u.state IN ('WITH_COURIER','DELIVERED')
               {$whereVendor}
             ORDER BY FIELD(u.state, 'WITH_COURIER','DELIVERED'), COALESCE(u.handed_over_at, u.created_at) ASC, u.id ASC
             LIMIT 5"
        );
        $activeStmt->execute($fParams);
        $activeMatches = $activeStmt->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($activeMatches)) {
            return ['match_mode' => 'FALLBACK_DELIVERED_FIFO', 'suggested_from_active' => true, 'fifo_suggested_active' => true, 'units' => $activeMatches];
        }

        throw new OmsNotFoundException("هیچ مرجوعی باز یا سفارش ارسال‌شده‌ای برای «{$q}» یافت نشد.");
    }

    public function receiveReturnScan(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        $actualBarcode = trim((string) ($params['actual_scanned_barcode'] ?? ($params['actual_scanned_sku'] ?? '')));
        $condition = strtoupper(trim((string) ($params['condition'] ?? 'SALABLE')));
        $wrongItemClaim = !empty($params['wrong_item_claim']);
        $agreedPezhvakReturn = !empty($params['agreed_pezhvak_return']);
        $refundPezhvakFee = !empty($params['refund_pezhvak_fee']);
        $isManager = !empty($params['is_manager']);
        $allowNoBarcode = !empty($params['allow_no_barcode']);
        $destLocationId = isset($params['destination_location_id']) && (int) $params['destination_location_id'] > 0 ? (int) $params['destination_location_id'] : null;
        $destLocationCode = isset($params['destination_location_code']) && trim((string) $params['destination_location_code']) !== '' ? trim((string) $params['destination_location_code']) : null;
        $actorInfo = $this->resolveActorInfo(isset($params['actor_id']) ? (int) $params['actor_id'] : null, $params['actor_username'] ?? null);
        $actorId = $actorInfo['id'];
        $idempotencyKey = trim((string) ($params['idempotency_key'] ?? ('ret_' . $unitId . '_' . uniqid('', true))));
        $note = isset($params['note']) ? trim((string) $params['note']) : null;
        $photoDataUrl = isset($params['photo_data']) ? trim((string) $params['photo_data']) : null;

        if ($unitId <= 0) {
            throw new OmsValidationException('شناسه واحد سفارشی الزامی است.');
        }

        if ($wrongItemClaim) {
            $condition = 'QUARANTINE';
            $unit = $this->lifecycleService->getUnit($unitId);
            // Allow quarantine even if scanned barcode is counterfeit/unrecognized by using ordered_sku for stock quarantine tracking
            if ($actualBarcode !== '') {
                try {
                    $v = $this->resolveBarcodeToVariant($actualBarcode);
                    $actualSku = $v['sku'];
                } catch (OmsNotFoundException $e) {
                    $actualSku = $unit['shipped_sku'] ?: $unit['ordered_sku'];
                    $note = trim(($note ? $note . ' | ' : '') . "Wrong/Counterfeit item barcode: {$actualBarcode}");
                }
            } else {
                $actualSku = $unit['shipped_sku'] ?: $unit['ordered_sku'];
            }
        } else {
            if ($actualBarcode === '' && $allowNoBarcode) {
                $unit = $this->lifecycleService->getUnit($unitId);
                $actualSku = $unit['shipped_sku'] ?: $unit['ordered_sku'];
            } else {
                if ($actualBarcode === '') {
                    throw new OmsValidationException('اسکن بارکد جعبه کفش برگشتی الزامی است.');
                }
                $variant = $this->resolveBarcodeToVariant($actualBarcode);
                $actualSku = $variant['sku'];
            }
        }

        $res = $this->lifecycleService->receivePhysicalReturn([
            'unit_id' => $unitId,
            'actual_scanned_sku' => $actualSku,
            'condition' => $condition,
            'destination_location_id' => $destLocationId,
            'destination_location_code' => $destLocationCode,
            'agreed_pezhvak_return' => $agreedPezhvakReturn,
            'refund_pezhvak_fee' => $refundPezhvakFee,
            'is_manager' => $isManager,
            'actor_id' => $actorId,
            'actor_source' => 'PACHIN',
            'idempotency_key' => $idempotencyKey,
            'note' => $note,
        ]);
        $this->stampUnitActorAudit($unitId, $actorInfo);

        // Safeguard (1b): Auto-resolve any open POST_HANDOVER cancellation alert upon physical return receipt
        if ($this->tableExists('oms_cancellation_alerts')) {
            require_once __DIR__ . '/CancellationTrackingService.php';
            (new CancellationTrackingService($this->db, $this->lifecycleService))
                ->autoResolveAlertsForReceivedUnit($unitId, $res['unit']['order_number'] ?? null, $actorId);
        }

        $claim = null;
        if (empty($res['found_reversed']) && ($condition === 'DAMAGED' || $condition === 'QUARANTINE' || $wrongItemClaim)) {
            $claimReason = $wrongItemClaim ? 'WRONG_ITEM_RETURNED' : ($condition === 'DAMAGED' ? 'DAMAGED_RETURN' : 'WRONG_ITEM_RETURNED');
            $evidenceBundle = $this->fbsReconciliationService->buildEvidenceBundle($unitId, null, [
                'condition' => $condition,
                'wrong_item_claim' => $wrongItemClaim,
                'actual_scanned_barcode' => $actualBarcode,
                'note' => $note,
                'photo_attached' => ($photoDataUrl !== null && $photoDataUrl !== ''),
                'photo_data' => ($photoDataUrl !== null && strlen($photoDataUrl) <= 200000) ? $photoDataUrl : null,
            ]);
            $claim = $this->createClaimDraft(
                !empty($res['unit']['vendor_id']) ? (int) $res['unit']['vendor_id'] : $this->getPrimaryVendorId(),
                $unitId,
                $claimReason,
                (float) ($res['unit']['unit_cost'] ?? 0),
                $evidenceBundle
            );
        }

        $res['claim'] = $claim;
        return $res;
    }

    public function markReturnBatchLost(array $params): array
    {
        $unitIds = isset($params['unit_ids']) && is_array($params['unit_ids']) ? array_map('intval', $params['unit_ids']) : [];
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;
        $note = trim((string) ($params['note'] ?? 'در بستن بچ مرجوعی دریافت نشد (گمشده در مسیر)'));

        if (empty($unitIds)) {
            throw new OmsValidationException('لیست اقلام برای بستن بچ الزامی است.');
        }

        return OmsDb::transactional($this->db, function () use ($unitIds, $actorId, $note): array {
            $results = [];
            foreach ($unitIds as $uid) {
                if ($uid <= 0) {
                    continue;
                }
                $uStmt = $this->db->prepare("SELECT * FROM oms_units WHERE id = :id FOR UPDATE");
                $uStmt->execute([':id' => $uid]);
                $unit = $uStmt->fetch(PDO::FETCH_ASSOC);
                if (!$unit) {
                    continue;
                }
                if (!in_array($unit['state'], ['RETURN_IN_TRANSIT', 'RETURN_REQUESTED', 'RETURNED_TO_SNAPP', 'SNAPP_UNEXPLAINED', 'IN_TRANSIT_TO_SNAPP', 'WITH_COURIER', 'AT_FBS'], true)) {
                    continue;
                }

                $fromState = $unit['state'];
                $this->db->prepare("UPDATE oms_units SET state = 'LOST_SUSPECTED' WHERE id = :uid")->execute([':uid' => $uid]);
                $this->db->prepare(
                    "INSERT INTO oms_unit_state_logs
                        (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
                     VALUES (:uid, :from_st, 'LOST_SUSPECTED', 'BARCODE_SCAN', :ref, :aid, 'PACHIN', :note)"
                )->execute([
                    ':uid' => $uid,
                    ':from_st' => $fromState,
                    ':ref' => 'BATCH_LOST:' . $uid,
                    ':aid' => $actorId,
                    ':note' => $note,
                ]);

                $claim = $this->createClaimDraft(
                    !empty($unit['vendor_id']) ? (int) $unit['vendor_id'] : $this->getPrimaryVendorId(),
                    $uid,
                    'LOST_IN_TRANSIT',
                    (float) ($unit['unit_cost'] ?? 0),
                    $this->fbsReconciliationService->buildEvidenceBundle($uid, null, ['from_state' => $fromState, 'note' => $note])
                );
                $results[] = ['unit_id' => $uid, 'claim_id' => $claim['id']];
            }

            return ['marked_lost_count' => count($results), 'items' => $results];
        });
    }

    public function declareReturnInTransit(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        $trackingCode = ProductVariantRepository::normalizeDigits(trim((string) ($params['return_tracking_code'] ?? '')));
        $shippingMethod = trim((string) ($params['return_shipping_method'] ?? 'پست'));
        $note = trim((string) ($params['note'] ?? 'اعلام مرجوعی دستی (در مسیر برگشت)'));
        $actorInfo = $this->resolveActorInfo(isset($params['actor_id']) ? (int) $params['actor_id'] : null, $params['actor_username'] ?? null);

        if ($unitId <= 0) {
            throw new OmsValidationException('شناسه سفارش الزامی است.');
        }

        $allowedPrevStates = ['PICKED_AND_PACKED', 'HANDOVER_PENDING_VERIFICATION', 'IN_TRANSIT_TO_SNAPP', 'WITH_COURIER', 'DELIVERED', 'FBS_SOLD'];

        return OmsDb::transactional($this->db, function () use ($unitId, $trackingCode, $shippingMethod, $note, $actorInfo, $allowedPrevStates): array {
            $uStmt = $this->db->prepare("SELECT * FROM oms_units WHERE id = :id FOR UPDATE");
            $uStmt->execute([':id' => $unitId]);
            $unit = $uStmt->fetch(PDO::FETCH_ASSOC);
            if (!$unit) {
                throw new OmsNotFoundException('سفارش مورد نظر یافت نشد.');
            }
            if ($unit['state'] === 'RETURN_IN_TRANSIT') {
                return ['idempotent_replay' => true, 'unit' => $this->lifecycleService->getUnit($unitId)];
            }
            if (!in_array($unit['state'], $allowedPrevStates, true)) {
                throw new InvalidStateTransitionException("اعلام مرجوعی در وضعیت «{$unit['state']}» مجاز نیست.");
            }

            $prevState = (string) $unit['state'];
            $notesList = !empty($unit['return_notes_json']) ? (json_decode((string) $unit['return_notes_json'], true) ?: []) : [];
            if ($note !== '') {
                $notesList[] = [
                    'note' => $note,
                    'username' => $actorInfo['username'] ?: 'system',
                    'user_id' => $actorInfo['id'],
                    'created_at' => date('Y-m-d H:i:s'),
                ];
            }

            $this->db->prepare(
                "UPDATE oms_units
                 SET state = 'RETURN_IN_TRANSIT',
                     return_previous_state = :prev,
                     return_tracking_code = :trk,
                     return_shipping_method = :sm,
                     return_notes_json = :njson
                 WHERE id = :uid"
            )->execute([
                ':prev' => $prevState,
                ':trk' => $trackingCode !== '' ? $trackingCode : null,
                ':sm' => $shippingMethod !== '' ? $shippingMethod : null,
                ':njson' => json_encode($notesList, JSON_UNESCAPED_UNICODE),
                ':uid' => $unitId,
            ]);

            $this->db->prepare(
                "INSERT INTO oms_unit_state_logs
                    (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_user_id, actor_username, actor_source, note)
                 VALUES (:uid, :fst, 'RETURN_IN_TRANSIT', 'MANAGER_ACTION', :ref, :aid, :auid, :auname, 'PACHIN', :note)"
            )->execute([
                ':uid' => $unitId,
                ':fst' => $prevState,
                ':ref' => 'RET_IN_TRANSIT:' . $unitId . ':' . uniqid('', true),
                ':aid' => $actorInfo['id'],
                ':auid' => $actorInfo['id'],
                ':auname' => $actorInfo['username'],
                ':note' => mb_substr("اعلام مرجوعی ({$shippingMethod}" . ($trackingCode !== '' ? " | رهگیری: {$trackingCode}" : '') . "): {$note}", 0, 250, 'UTF-8'),
            ]);

            return [
                'idempotent_replay' => false,
                'unit' => $this->lifecycleService->getUnit($unitId),
                'message' => 'سفارش به لیست «اقلام در انتظار مرجوعی فیزیکی» اضافه شد (بدون تغییر در موجودی).',
            ];
        });
    }

    public function updateInTransitReturn(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        $trackingCode = ProductVariantRepository::normalizeDigits(trim((string) ($params['return_tracking_code'] ?? '')));
        $shippingMethod = trim((string) ($params['return_shipping_method'] ?? ''));
        $note = trim((string) ($params['note'] ?? ''));
        $actorInfo = $this->resolveActorInfo(isset($params['actor_id']) ? (int) $params['actor_id'] : null, $params['actor_username'] ?? null);

        if ($unitId <= 0) {
            throw new OmsValidationException('شناسه سفارش الزامی است.');
        }

        return OmsDb::transactional($this->db, function () use ($unitId, $trackingCode, $shippingMethod, $note, $actorInfo): array {
            $uStmt = $this->db->prepare("SELECT * FROM oms_units WHERE id = :id FOR UPDATE");
            $uStmt->execute([':id' => $unitId]);
            $unit = $uStmt->fetch(PDO::FETCH_ASSOC);
            if (!$unit) {
                throw new OmsNotFoundException('سفارش مورد نظر یافت نشد.');
            }

            $notesList = !empty($unit['return_notes_json']) ? (json_decode((string) $unit['return_notes_json'], true) ?: []) : [];
            if ($note !== '') {
                $notesList[] = [
                    'note' => $note,
                    'username' => $actorInfo['username'] ?: 'system',
                    'user_id' => $actorInfo['id'],
                    'created_at' => date('Y-m-d H:i:s'),
                ];
            }

            $this->db->prepare(
                "UPDATE oms_units
                 SET return_tracking_code = :trk,
                     return_shipping_method = :sm,
                     return_notes_json = :njson
                 WHERE id = :uid"
            )->execute([
                ':trk' => $trackingCode !== '' ? $trackingCode : null,
                ':sm' => $shippingMethod !== '' ? $shippingMethod : ($unit['return_shipping_method'] ?? null),
                ':njson' => json_encode($notesList, JSON_UNESCAPED_UNICODE),
                ':uid' => $unitId,
            ]);

            $this->db->prepare(
                "INSERT INTO oms_unit_state_logs
                    (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_user_id, actor_username, actor_source, note)
                 VALUES (:uid, :st, :st, 'MANAGER_ACTION', :ref, :aid, :auid, :auname, 'PACHIN', :note)"
            )->execute([
                ':uid' => $unitId,
                ':st' => $unit['state'],
                ':ref' => 'RET_EDIT:' . $unitId . ':' . uniqid('', true),
                ':aid' => $actorInfo['id'],
                ':auid' => $actorInfo['id'],
                ':auname' => $actorInfo['username'],
                ':note' => mb_substr("ویرایش مرجوعی در مسیر ({$shippingMethod}" . ($trackingCode !== '' ? " | رهگیری: {$trackingCode}" : '') . ")" . ($note !== '' ? ": {$note}" : ''), 0, 250, 'UTF-8'),
            ]);

            return [
                'unit' => $this->lifecycleService->getUnit($unitId),
                'return_notes' => $notesList,
                'message' => 'اطلاعات پیگیری و یادداشت مرجوعی ذخیره شد.',
            ];
        });
    }

    public function cancelInTransitReturn(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        $reason = trim((string) ($params['reason'] ?? 'انصراف مشتری / لغو مرجوعی'));
        $actorInfo = $this->resolveActorInfo(isset($params['actor_id']) ? (int) $params['actor_id'] : null, $params['actor_username'] ?? null);

        if ($unitId <= 0) {
            throw new OmsValidationException('شناسه سفارش الزامی است.');
        }

        return OmsDb::transactional($this->db, function () use ($unitId, $reason, $actorInfo): array {
            $uStmt = $this->db->prepare("SELECT * FROM oms_units WHERE id = :id FOR UPDATE");
            $uStmt->execute([':id' => $unitId]);
            $unit = $uStmt->fetch(PDO::FETCH_ASSOC);
            if (!$unit) {
                throw new OmsNotFoundException('سفارش مورد نظر یافت نشد.');
            }
            if ($unit['state'] !== 'RETURN_IN_TRANSIT') {
                throw new InvalidStateTransitionException('انصراف از مرجوعی فقط برای اقلام در وضعیت «در مسیر برگشت» امکان‌پذیر است.');
            }

            $revertState = trim((string) ($unit['return_previous_state'] ?? ''));
            $allowedRevert = ['DELIVERED', 'WITH_COURIER', 'PICKED_AND_PACKED', 'HANDOVER_PENDING_VERIFICATION', 'IN_TRANSIT_TO_SNAPP', 'FBS_SOLD'];
            if (!in_array($revertState, $allowedRevert, true)) {
                $revertState = 'DELIVERED';
            }

            $notesList = !empty($unit['return_notes_json']) ? (json_decode((string) $unit['return_notes_json'], true) ?: []) : [];
            $notesList[] = [
                'note' => 'انصراف از مرجوعی: ' . ($reason ?: 'لغو توسط اپراتور'),
                'username' => $actorInfo['username'] ?: 'system',
                'user_id' => $actorInfo['id'],
                'created_at' => date('Y-m-d H:i:s'),
            ];

            $this->db->prepare(
                "UPDATE oms_units
                 SET state = :rst,
                     return_previous_state = NULL,
                     return_notes_json = :njson
                 WHERE id = :uid"
            )->execute([
                ':rst' => $revertState,
                ':njson' => json_encode($notesList, JSON_UNESCAPED_UNICODE),
                ':uid' => $unitId,
            ]);

            $this->db->prepare(
                "INSERT INTO oms_unit_state_logs
                    (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_user_id, actor_username, actor_source, note)
                 VALUES (:uid, 'RETURN_IN_TRANSIT', :tst, 'MANAGER_ACTION', :ref, :aid, :auid, :auname, 'PACHIN', :note)"
            )->execute([
                ':uid' => $unitId,
                ':tst' => $revertState,
                ':ref' => 'RET_CANCEL:' . $unitId . ':' . uniqid('', true),
                ':aid' => $actorInfo['id'],
                ':auid' => $actorInfo['id'],
                ':auname' => $actorInfo['username'],
                ':note' => mb_substr("انصراف از مرجوعی و بازگشت به {$revertState}: {$reason}", 0, 250, 'UTF-8'),
            ]);

            return [
                'unit' => $this->lifecycleService->getUnit($unitId),
                'reverted_to' => $revertState,
                'message' => 'سفارش با موفقیت به وضعیت قبلی بازگشت (بدون تغییر موجودی و حسابداری).',
            ];
        });
    }

    // =========================================================================
    // 5. SCREEN 4 — SMART NEGATIVE STOCK WORKBENCH & RECONCILIATION
    // =========================================================================

    public function getNegativeStockWorkbench(array $filters = []): array
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $brandId = !empty($filters['brand_id']) ? (int) $filters['brand_id'] : 0;
        $categoryId = !empty($filters['category_id']) ? (int) $filters['category_id'] : 0;
        $limit = max(1, min(300, (int) ($filters['limit'] ?? 200)));

        $hasOmsBalances = ((int) $this->db->query("SELECT EXISTS(SELECT 1 FROM oms_stock_balances)")->fetchColumn()) === 1;
        $safetyBuffer = AtpCalculator::getConfiguredPezhvakSafetyBuffer();

        $hasStgCol = $this->columnExists('oms_locations', 'is_staging');
        $stgCond = $hasStgCol ? " AND is_staging = 0 AND is_sellable = 1 " : "";
        $sellableLocs = $this->db->query(
            "SELECT id, code, legacy_warehouse_id, location_type, owner_type
             FROM oms_locations
             WHERE is_sellable_online = 1 {$stgCond}
             ORDER BY allocation_priority ASC, id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        if (empty($sellableLocs)) {
            return [
                'source_mode' => $hasOmsBalances ? 'OMS_LEDGER' : 'LEGACY_INVENTORY',
                'safety_buffer' => $safetyBuffer,
                'items' => [],
                'summary' => ['negative_rows' => 0, 'sibling_fixable' => 0],
            ];
        }

        $locById = [];
        $locByWhId = [];
        $locIds = [];
        $whIds = [];
        foreach ($sellableLocs as $sl) {
            $lid = (int) $sl['id'];
            $locById[$lid] = $sl;
            $locIds[] = $lid;
            if ($sl['legacy_warehouse_id'] !== null) {
                $wid = (int) $sl['legacy_warehouse_id'];
                $locByWhId[$wid] = $sl;
                $whIds[] = $wid;
            }
        }

        // Fast index-range query returning negative balances across sellable warehouses (W1/W3/W2)
        $whereParts = ["1=1"];
        $params = [];
        if ($search !== '') {
            $whereParts[] = "(pv.sku LIKE :s1 OR pv.full_name LIKE :s2)";
            $params[':s1'] = "%{$search}%";
            $params[':s2'] = "%{$search}%";
        }
        if ($brandId > 0) {
            $whereParts[] = "p.brand_id = :bid";
            $params[':bid'] = $brandId;
        }
        if ($categoryId > 0) {
            $whereParts[] = "p.category_id = :cid";
            $params[':cid'] = $categoryId;
        }
        $whereSql = implode(' AND ', $whereParts);

        if ($hasOmsBalances) {
            $locIn = implode(',', $locIds);
            $negSql = "
                SELECT b.sku, b.location_id, b.on_hand AS neg_qty,
                       pv.product_id, pv.color_id, pv.size, pv.full_name, pv.ItemCode, pv.base_selling_price,
                       p.brand_id, p.category_id, m.name AS model_name, c.name AS color_name
                FROM oms_stock_balances b
                INNER JOIN product_variants pv ON pv.sku = b.sku
                INNER JOIN products p ON p.id = pv.product_id
                LEFT JOIN models m ON m.id = p.model_id
                LEFT JOIN colors c ON c.id = pv.color_id
                WHERE b.location_id IN ({$locIn})
                  AND b.on_hand < 0
                  AND {$whereSql}
                LIMIT {$limit}
            ";
        } else {
            $whIn = implode(',', $whIds);
            $negSql = "
                SELECT inv.sku, inv.warehouse_id AS legacy_warehouse_id, inv.quantity AS neg_qty,
                       pv.product_id, pv.color_id, pv.size, pv.full_name, pv.ItemCode, pv.base_selling_price,
                       p.brand_id, p.category_id, m.name AS model_name, c.name AS color_name
                FROM inventory inv
                INNER JOIN product_variants pv ON pv.sku = inv.sku
                INNER JOIN products p ON p.id = pv.product_id
                LEFT JOIN models m ON m.id = p.model_id
                LEFT JOIN colors c ON c.id = pv.color_id
                WHERE inv.warehouse_id IN ({$whIn})
                  AND inv.quantity < 0
                  AND {$whereSql}
                LIMIT {$limit}
            ";
        }

        $negStmt = $this->db->prepare($negSql);
        $negStmt->execute($params);
        $negRows = $negStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($negRows as &$nr) {
            $locRow = $hasOmsBalances
                ? ($locById[(int) $nr['location_id']] ?? null)
                : ($locByWhId[(int) $nr['legacy_warehouse_id']] ?? null);
            $nr['location_id'] = $locRow ? (int) $locRow['id'] : 0;
            $nr['location_code'] = $locRow ? $locRow['code'] : 'W1';
            $nr['legacy_warehouse_id'] = $locRow && $locRow['legacy_warehouse_id'] !== null ? (int) $locRow['legacy_warehouse_id'] : null;
        }
        unset($nr);

        usort($negRows, static function ($a, $b): int {
            $cmp = ((int) $a['neg_qty']) <=> ((int) $b['neg_qty']);
            return $cmp !== 0 ? $cmp : strcmp((string) $a['sku'], (string) $b['sku']);
        });

        if (empty($negRows)) {
            return [
                'source_mode' => $hasOmsBalances ? 'OMS_LEDGER' : 'LEGACY_INVENTORY',
                'safety_buffer' => $safetyBuffer,
                'items' => [],
                'summary' => ['negative_rows' => 0, 'sibling_fixable' => 0],
            ];
        }

        // Batch fetch W1/W3/W2 balances + active reservations for all negative SKUs in 2 fast indexed queries
        $negSkus = array_values(array_unique(array_column($negRows, 'sku')));
        $skuPh = implode(',', array_fill(0, count($negSkus), '?'));

        $balMap = [];
        if ($hasOmsBalances) {
            $locIn = implode(',', $locIds);
            $bStmt = $this->db->prepare(
                "SELECT sku, location_id, on_hand
                 FROM oms_stock_balances
                 WHERE sku IN ({$skuPh}) AND location_id IN ({$locIn})"
            );
            $bStmt->execute($negSkus);
            foreach ($bStmt->fetchAll(PDO::FETCH_ASSOC) as $br) {
                $code = $locById[(int) $br['location_id']]['code'] ?? '';
                if ($code !== '') {
                    $balMap[$br['sku']][$code] = (int) $br['on_hand'];
                }
            }
        } else {
            $whIn = implode(',', $whIds);
            $bStmt = $this->db->prepare(
                "SELECT sku, warehouse_id, quantity AS on_hand
                 FROM inventory
                 WHERE sku IN ({$skuPh}) AND warehouse_id IN ({$whIn})"
            );
            $bStmt->execute($negSkus);
            foreach ($bStmt->fetchAll(PDO::FETCH_ASSOC) as $br) {
                $code = $locByWhId[(int) $br['warehouse_id']]['code'] ?? '';
                if ($code !== '') {
                    $balMap[$br['sku']][$code] = (int) $br['on_hand'];
                }
            }
        }

        $resMap = [];
        $rStmt = $this->db->prepare(
            "SELECT sku, location_id, SUM(qty) AS reserved_qty
             FROM oms_reservations
             WHERE sku IN ({$skuPh}) AND status = 'ACTIVE'
             GROUP BY sku, location_id"
        );
        $rStmt->execute($negSkus);
        foreach ($rStmt->fetchAll(PDO::FETCH_ASSOC) as $rr) {
            $code = $locById[(int) $rr['location_id']]['code'] ?? '';
            if ($code !== '') {
                $resMap[$rr['sku']][$code] = (int) $rr['reserved_qty'];
            }
        }

        // Batch Smart Sibling-Size Surplus Detector using product_variants(product_id, color_id) index
        $prodIds = array_values(array_unique(array_map('intval', array_column($negRows, 'product_id'))));
        $pidPh = implode(',', array_fill(0, count($prodIds), '?'));
        if ($hasOmsBalances) {
            $locIn = implode(',', $locIds);
            $sibSql = "
                SELECT pv.product_id, pv.color_id, pv.sku, pv.size, pv.full_name,
                       b.location_id, b.on_hand AS surplus_qty
                FROM product_variants pv
                INNER JOIN oms_stock_balances b ON b.sku = pv.sku AND b.location_id IN ({$locIn}) AND b.on_hand > 0
                WHERE pv.product_id IN ({$pidPh})
            ";
        } else {
            $whIn = implode(',', $whIds);
            $sibSql = "
                SELECT pv.product_id, pv.color_id, pv.sku, pv.size, pv.full_name,
                       inv.warehouse_id AS legacy_warehouse_id, inv.quantity AS surplus_qty
                FROM product_variants pv
                INNER JOIN inventory inv ON inv.sku = pv.sku AND inv.warehouse_id IN ({$whIn}) AND inv.quantity > 0
                WHERE pv.product_id IN ({$pidPh})
            ";
        }
        $sibStmt = $this->db->prepare($sibSql);
        $sibStmt->execute($prodIds);
        $sibMap = [];
        foreach ($sibStmt->fetchAll(PDO::FETCH_ASSOC) as $sr) {
            $locCode = $hasOmsBalances
                ? ($locById[(int) $sr['location_id']]['code'] ?? '')
                : ($locByWhId[(int) $sr['legacy_warehouse_id']]['code'] ?? '');
            if ($locCode === '') continue;
            $key = $sr['product_id'] . ':' . ($sr['color_id'] ?? 'null') . ':' . $locCode;
            $sibMap[$key][] = $sr;
        }

        $items = [];
        $siblingFixableCount = 0;

        foreach ($negRows as $row) {
            $sku = $row['sku'];
            $w1 = $balMap[$sku]['W1'] ?? 0;
            $w3 = $balMap[$sku]['W3'] ?? 0;
            $w2 = $balMap[$sku]['W2'] ?? 0;
            $r1 = $resMap[$sku]['W1'] ?? 0;
            $r3 = $resMap[$sku]['W3'] ?? 0;
            $r2 = $resMap[$sku]['W2'] ?? 0;

            $atpRes = AtpCalculator::calculateForOmsLocations(
                [
                    ['code' => 'W1', 'on_hand' => $w1, 'reserved' => $r1],
                    ['code' => 'W3', 'on_hand' => $w3, 'reserved' => $r3],
                ],
                $w2,
                $r2,
                $safetyBuffer
            );

            $sibKey = $row['product_id'] . ':' . ($row['color_id'] ?? 'null') . ':' . $row['location_code'];
            $candidates = [];
            foreach ($sibMap[$sibKey] ?? [] as $cand) {
                if ($cand['sku'] !== $sku) {
                    $candidates[] = [
                        'sku' => $cand['sku'],
                        'size' => $cand['size'],
                        'full_name' => $cand['full_name'],
                        'surplus_qty' => (int) $cand['surplus_qty'],
                    ];
                }
            }
            if (!empty($candidates)) {
                $siblingFixableCount++;
            }

            $items[] = [
                'sku' => $sku,
                'ItemCode' => $row['ItemCode'],
                'full_name' => $row['full_name'],
                'model_name' => $row['model_name'],
                'color_name' => $row['color_name'],
                'size' => $row['size'],
                'negative_location_code' => $row['location_code'],
                'negative_location_label' => $this->locationLabelPersian($row['location_code']),
                'negative_qty' => (int) $row['neg_qty'],
                'w1_on_hand' => $w1,
                'w3_on_hand' => $w3,
                'w2_on_hand' => $w2,
                'online_atp' => (int) $atpRes['online_atp'],
                'sibling_surpluses' => $candidates,
            ];
        }

        return [
            'source_mode' => $hasOmsBalances ? 'OMS_LEDGER' : 'LEGACY_INVENTORY',
            'safety_buffer' => $safetyBuffer,
            'items' => $items,
            'summary' => [
                'negative_rows' => count($items),
                'sibling_fixable' => $siblingFixableCount,
            ],
        ];
    }

    public function reconcileSiblingMismatch(array $params): array
    {
        $negativeSku = trim((string) ($params['negative_sku'] ?? ''));
        $surplusSku = trim((string) ($params['surplus_sku'] ?? ''));
        $locationCode = strtoupper(trim((string) ($params['location_code'] ?? '')));
        $qty = max(1, (int) ($params['qty'] ?? 1));
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;
        $note = trim((string) ($params['note'] ?? 'اصلاح جایگزینی ثبت‌نشده بین سایزهای هم‌مدل'));
        $idempotencyKey = trim((string) ($params['idempotency_key'] ?? ('sib_' . md5($negativeSku . '|' . $surplusSku . '|' . $locationCode . '|' . uniqid('', true)))));
        $syncLegacyInventory = !empty($params['sync_legacy_inventory']);

        if ($negativeSku === '' || $surplusSku === '' || $locationCode === '') {
            throw new OmsValidationException('کد کالای منفی، کد کالای جایگزین و کد انبار الزامی هستند.');
        }
        if ($negativeSku === $surplusSku) {
            throw new OmsValidationException('کد کالای منفی و کد کالای جایگزین نمی‌توانند یکسان باشند.');
        }

        $negVar = $this->resolveBarcodeToVariant($negativeSku);
        $surVar = $this->resolveBarcodeToVariant($surplusSku);
        if ((int) $negVar['product_id'] !== (int) $surVar['product_id'] || (int) ($negVar['color_id'] ?? 0) !== (int) ($surVar['color_id'] ?? 0)) {
            throw new OmsValidationException('هر دو کد کالا باید مربوط به یک مدل و رنگ یکسان باشند.');
        }

        $loc = $this->locationService->getByCode($locationCode);
        $locId = (int) $loc['id'];
        $legacyWhId = $loc['legacy_warehouse_id'] !== null ? (int) $loc['legacy_warehouse_id'] : null;

        return OmsDb::transactional($this->db, function () use (
            $negativeSku,
            $surplusSku,
            $negVar,
            $surVar,
            $locId,
            $locationCode,
            $legacyWhId,
            $qty,
            $actorId,
            $note,
            $idempotencyKey,
            $syncLegacyInventory
        ): array {
            $locked = OmsDb::lockSkusAndBalances($this->db, [$negativeSku, $surplusSku], [$locId]);

            // If OMS balances have not been seeded yet for these SKUs, seed from legacy inventory before reconciling
            if ($legacyWhId !== null) {
                $this->bootstrapBalanceFromLegacyIfUnseeded($negativeSku, $locId, $legacyWhId, $actorId);
                $this->bootstrapBalanceFromLegacyIfUnseeded($surplusSku, $locId, $legacyWhId, $actorId);
            }

            $negBal = $this->ledgerService->getBalance($negativeSku, $locId)['on_hand'];
            $surBal = $this->ledgerService->getBalance($surplusSku, $locId)['on_hand'];

            if ($negBal >= 0) {
                throw new OmsDomainException("موجودی {$negativeSku} در {$locationCode} منفی نیست ({$negBal}).", 409, 'NOT_NEGATIVE');
            }
            if ($surBal < $qty) {
                throw new OmsDomainException("موجودی سایز مازاد {$surplusSku} در {$locationCode} کافی نیست ({$surBal}).", 409, 'INSUFFICIENT_SURPLUS');
            }

            $groupId = 'SIB_REC_' . bin2hex(random_bytes(6));

            $mOut = $this->ledgerService->move(
                $surplusSku,
                $locId,
                null,
                $qty,
                'SUBSTITUTION_RECONCILE',
                "sib_out:{$idempotencyKey}",
                null,
                $groupId,
                'SIBLING_RECONCILE',
                $negativeSku,
                $actorId,
                "{$note} (کسر {$qty} از {$surVar['size']})",
                'PACHIN',
                false
            );

            $mIn = $this->ledgerService->move(
                $negativeSku,
                null,
                $locId,
                $qty,
                'SUBSTITUTION_RECONCILE',
                "sib_in:{$idempotencyKey}",
                null,
                $groupId,
                'SIBLING_RECONCILE',
                $surplusSku,
                $actorId,
                "{$note} (افزایش {$qty} به {$negVar['size']})",
                'PACHIN',
                false
            );

            if ($syncLegacyInventory && $legacyWhId !== null) {
                $this->applyLegacyInventoryDelta($surplusSku, $legacyWhId, -$qty, 'SUBSTITUTION_RECONCILE', $groupId, $note);
                $this->applyLegacyInventoryDelta($negativeSku, $legacyWhId, +$qty, 'SUBSTITUTION_RECONCILE', $groupId, $note);
            }

            $this->outboxService->syncSkuPushTargets($surplusSku, true, OutboxService::PRIORITY_HIGH);
            $this->outboxService->syncSkuPushTargets($negativeSku, true, OutboxService::PRIORITY_HIGH);

            return [
                'transfer_group_id' => $groupId,
                'location_code' => $locationCode,
                'qty' => $qty,
                'negative_sku' => $negativeSku,
                'surplus_sku' => $surplusSku,
                'new_balances' => [
                    $negativeSku => $this->ledgerService->getBalance($negativeSku, $locId)['on_hand'],
                    $surplusSku => $this->ledgerService->getBalance($surplusSku, $locId)['on_hand'],
                ],
                'movements' => [$mOut, $mIn],
            ];
        });
    }

    public function manualAuditAdjust(array $params): array
    {
        $sku = trim((string) ($params['sku'] ?? ''));
        $locationCode = strtoupper(trim((string) ($params['location_code'] ?? '')));
        $deltaQty = (int) ($params['delta_qty'] ?? 0);
        $reason = trim((string) ($params['reason'] ?? ''));
        $managerPin = trim((string) ($params['manager_pin'] ?? ''));
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;
        $syncLegacyInventory = !empty($params['sync_legacy_inventory']);
        $idempotencyKey = trim((string) ($params['idempotency_key'] ?? ('adj_' . md5($sku . $locationCode . uniqid('', true)))));

        if ($sku === '' || $locationCode === '' || $deltaQty === 0) {
            throw new OmsValidationException('کد کالا، کد انبار و تعداد تعدیل غیرصفر الزامی هستند.');
        }
        if (mb_strlen($reason) < 3) {
            throw new OmsValidationException('ذکر دلیل شفاف برای تعدیل انبارگردانی الزامی است.');
        }
        if (!$this->verifySupervisorPin($managerPin, $actorId)) {
            throw new UnauthorizedManagerActionException('تایید مدیر (پین/رمز مدیر) برای سند تعدیل الزامی است.');
        }

        $loc = $this->locationService->getByCode($locationCode);
        $locId = (int) $loc['id'];
        $legacyWhId = $loc['legacy_warehouse_id'] !== null ? (int) $loc['legacy_warehouse_id'] : null;

        return OmsDb::transactional($this->db, function () use ($sku, $locId, $locationCode, $legacyWhId, $deltaQty, $reason, $actorId, $syncLegacyInventory, $idempotencyKey): array {
            OmsDb::lockSkusAndBalances($this->db, [$sku], [$locId]);
            if ($legacyWhId !== null) {
                $this->bootstrapBalanceFromLegacyIfUnseeded($sku, $locId, $legacyWhId, $actorId);
            }

            $fromLoc = $deltaQty < 0 ? $locId : null;
            $toLoc = $deltaQty > 0 ? $locId : null;
            $movement = $this->ledgerService->move(
                $sku,
                $fromLoc,
                $toLoc,
                abs($deltaQty),
                'MANUAL_AUDIT_ADJUST',
                "audit:{$idempotencyKey}",
                null,
                null,
                'MANUAL_AUDIT_ADJUST',
                $locationCode,
                $actorId,
                $reason,
                'PACHIN',
                true
            );

            if ($syncLegacyInventory && $legacyWhId !== null) {
                $this->applyLegacyInventoryDelta($sku, $legacyWhId, $deltaQty, 'MANUAL_AUDIT_ADJUST', $idempotencyKey, $reason);
            }

            return [
                'sku' => $sku,
                'location_code' => $locationCode,
                'new_on_hand' => $this->ledgerService->getBalance($sku, $locId)['on_hand'],
                'movement' => $movement,
            ];
        });
    }

    // =========================================================================
    // INTERNAL HELPERS
    // =========================================================================

    private function expireStalePrintLocks(): void
    {
        $this->db->exec(
            "UPDATE oms_normal_print_locks SET status = 'EXPIRED' WHERE status = 'LOCKED' AND expires_at < NOW()"
        );
    }

    private function resolveSourceLocationForSku(string $sku, ?int $reservationId, ?int $overrideLocationId = null): array
    {
        if ($overrideLocationId !== null && $overrideLocationId > 0) {
            $ov = $this->locationService->getById($overrideLocationId);
            if ((int) $ov['is_sellable_online'] !== 1 || !empty($ov['is_staging']) || (isset($ov['is_sellable']) && (int) $ov['is_sellable'] !== 1)) {
                throw new OmsValidationException("انبار انتخاب‌شده ({$ov['name']}) برای فروش آنلاین مجاز نیست.");
            }
            if (!empty($ov['is_out_of_orbit'])) {
                throw new OmsValidationException("انبار «{$ov['name']}» موقتاً خارج از مدار است و مجاز به برداشت نیست.");
            }
            return [
                'id' => (int) $ov['id'],
                'code' => $ov['code'],
                'name' => $ov['name'],
                'location_type' => $ov['location_type'],
                'owner_type' => $ov['owner_type'],
            ];
        }

        $hasOrbitCol = $this->columnExists('oms_locations', 'is_out_of_orbit');
        $hasNameCol = $this->columnExists('oms_locations', 'name');
        $orbitSelect = $hasOrbitCol ? ', l.is_out_of_orbit' : ', 0 AS is_out_of_orbit';
        $nameSelect = $hasNameCol ? ', l.name' : ', NULL AS name';

        if ($reservationId !== null) {
            $rStmt = $this->db->prepare(
                "SELECT l.id, l.code, l.location_type, l.owner_type {$orbitSelect} {$nameSelect}
                 FROM oms_reservations r
                 INNER JOIN oms_locations l ON l.id = r.location_id
                 WHERE r.id = :rid AND r.status = 'ACTIVE'
                 LIMIT 1"
            );
            $rStmt->execute([':rid' => $reservationId]);
            $resLoc = $rStmt->fetch(PDO::FETCH_ASSOC);
            if ($resLoc && empty($resLoc['is_out_of_orbit'])) {
                return [
                    'id' => (int) $resLoc['id'],
                    'code' => $resLoc['code'],
                    'name' => !empty($resLoc['name']) ? $resLoc['name'] : $this->locationLabelPersian($resLoc['code']),
                    'location_type' => $resLoc['location_type'],
                    'owner_type' => $resLoc['owner_type'],
                ];
            }
        }

        $orbitFilter = $hasOrbitCol ? ' AND l.is_out_of_orbit = 0 ' : '';
        $stgFilter = $this->columnExists('oms_locations', 'is_staging') ? ' AND l.is_staging = 0 AND l.is_sellable = 1 ' : '';
        $stmt = $this->db->prepare(
            "SELECT l.id, l.code, l.location_type, l.owner_type {$nameSelect},
                    COALESCE(b.on_hand, inv.quantity, 0) AS effective_qty,
                    COALESCE(lk.locked_qty, 0) AS locked_qty
             FROM oms_locations l
             LEFT JOIN oms_stock_balances b ON b.location_id = l.id AND b.sku = :sku1
             LEFT JOIN inventory inv ON inv.warehouse_id = l.legacy_warehouse_id AND inv.sku = :sku2
             LEFT JOIN (
                 SELECT source_location_id, COUNT(*) AS locked_qty
                 FROM oms_normal_print_locks
                 WHERE scanned_sku = :sku3 AND status = 'LOCKED'
                 GROUP BY source_location_id
             ) lk ON lk.source_location_id = l.id
             WHERE l.is_sellable_online = 1 {$orbitFilter} {$stgFilter}
             ORDER BY l.allocation_priority ASC, l.id ASC"
        );
        $stmt->execute([':sku1' => $sku, ':sku2' => $sku, ':sku3' => $sku]);
        $locs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($locs as $l) {
            if (((int) $l['effective_qty'] - (int) $l['locked_qty']) > 0) {
                return [
                    'id' => (int) $l['id'],
                    'code' => $l['code'],
                    'name' => !empty($l['name']) ? $l['name'] : $this->locationLabelPersian($l['code']),
                    'location_type' => $l['location_type'],
                    'owner_type' => $l['owner_type'],
                ];
            }
        }

        if (!empty($locs)) {
            $first = $locs[0];
            return [
                'id' => (int) $first['id'],
                'code' => $first['code'],
                'name' => !empty($first['name']) ? $first['name'] : $this->locationLabelPersian($first['code']),
                'location_type' => $first['location_type'],
                'owner_type' => $first['owner_type'],
            ];
        }

        $top = $this->locationService->getTopPrioritySellableLocation();
        return [
            'id' => (int) $top['id'],
            'code' => $top['code'],
            'name' => $top['name'],
            'location_type' => $top['location_type'],
            'owner_type' => $top['owner_type'],
        ];
    }

    private function attachWarehouseStocksToRows(array $rows, string $skuField = 'ordered_sku'): array
    {
        if (empty($rows)) {
            return $rows;
        }
        $skus = array_values(array_unique(array_filter(array_map(static fn($r) => (string) ($r[$skuField] ?? ''), $rows))));
        if (empty($skus)) {
            return $rows;
        }
        $locs = $this->locationService->getSellableLocationsOrdered(true);
        if (empty($locs)) {
            return $rows;
        }
        $locIds = array_column($locs, 'id');
        $skuPh = implode(',', array_fill(0, count($skus), '?'));
        $locPh = implode(',', array_fill(0, count($locIds), '?'));

        $balMap = [];
        $bStmt = $this->db->prepare(
            "SELECT sku, location_id, on_hand FROM oms_stock_balances WHERE sku IN ({$skuPh}) AND location_id IN ({$locPh})"
        );
        $bStmt->execute(array_merge($skus, $locIds));
        foreach ($bStmt->fetchAll(PDO::FETCH_ASSOC) as $br) {
            $balMap[$br['sku']][(int) $br['location_id']] = (int) $br['on_hand'];
        }

        $invMap = [];
        if ($this->tableExists('inventory')) {
            $whIds = array_values(array_unique(array_filter(array_map(static fn($l) => $l['legacy_warehouse_id'], $locs))));
            if (!empty($whIds)) {
                $whPh = implode(',', array_fill(0, count($whIds), '?'));
                $iStmt = $this->db->prepare("SELECT sku, warehouse_id, quantity FROM inventory WHERE sku IN ({$skuPh}) AND warehouse_id IN ({$whPh})");
                $iStmt->execute(array_merge($skus, $whIds));
                foreach ($iStmt->fetchAll(PDO::FETCH_ASSOC) as $ir) {
                    $invMap[$ir['sku']][(int) $ir['warehouse_id']] = (int) $ir['quantity'];
                }
            }
        }

        foreach ($rows as &$row) {
            $sku = (string) ($row[$skuField] ?? '');
            $stocks = [];
            foreach ($locs as $loc) {
                $lid = (int) $loc['id'];
                $lwid = $loc['legacy_warehouse_id'];
                $qty = $balMap[$sku][$lid] ?? ($lwid !== null ? ($invMap[$sku][(int) $lwid] ?? 0) : 0);
                $stocks[] = [
                    'location_id' => $lid,
                    'code' => $loc['code'],
                    'name' => $loc['name'],
                    'is_out_of_orbit' => (int) ($loc['is_out_of_orbit'] ?? 0),
                    'allocation_priority' => $loc['allocation_priority'],
                    'on_hand' => (int) $qty,
                ];
            }
            $row['warehouse_stocks'] = $stocks;
        }
        unset($row);
        return $rows;
    }

    private function reserveNextSnappSerial(string $vendorCode, int $unitId, string $requestedSerial = ''): string
    {
        if ($requestedSerial !== '') {
            $chk = $this->db->prepare(
                "SELECT 1 FROM oms_units WHERE active_label_serial = :s1
                 UNION ALL
                 SELECT 1 FROM oms_normal_print_locks WHERE snapp_label_serial = :s2 AND status = 'LOCKED'
                 LIMIT 1"
            );
            $chk->execute([':s1' => $requestedSerial, ':s2' => $requestedSerial]);
            if ($chk->fetchColumn()) {
                throw new OmsDomainException("سریال لیبل {$requestedSerial} هم‌اکنون فعال یا رزرو چاپ است.", 409, 'DUPLICATE_SERIAL');
            }
            return $requestedSerial;
        }

        for ($i = 0; $i < 10; $i++) {
            if (OmsDb::isSandbox($this->db)) {
                $candidate = 'SIM-' . strtoupper(bin2hex(random_bytes(3)));
            } else {
                // Short <=10-char horizontal-safe internal code (fits 50x30mm Code128 horizontally, never rotates)
                $candidate = 'P' . $unitId . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
            }
            $chk = $this->db->prepare(
                "SELECT 1 FROM oms_units WHERE active_label_serial = :s1
                 UNION ALL
                 SELECT 1 FROM oms_normal_print_locks WHERE snapp_label_serial = :s2 AND status = 'LOCKED'
                 LIMIT 1"
            );
            $chk->execute([':s1' => $candidate, ':s2' => $candidate]);
            if (!$chk->fetchColumn()) {
                return $candidate;
            }
        }
        throw new OmsDomainException('امکان تخصیص سریال یکتای لیبل اسنپ وجود ندارد.', 409, 'SERIAL_EXHAUSTED');
    }

    private function createAdhocNormalConsignmentUnit(int $vendorId, string $sku, ?int $actorId): array
    {
        $orderNum = 'CONS-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));
        $vpi = 'ADHOC:' . $sku;
        $oi = $this->inboxService->upsertOrderItem([
            'vendor_id' => $vendorId,
            'order_number' => $orderNum,
            'external_item_id' => $orderNum . '-1',
            'vendor_product_info_id' => $vpi,
            'ordered_sku' => $sku,
            'item_origin' => 'VENDOR',
            'shipping_type' => 'NORMAL',
            'normal_kind' => 'CONSIGNMENT',
            'pop_enabled' => 0,
            'qty' => 1,
            'unit_price' => 0,
            'discount_amount' => 0,
        ]);

        $insUnit = $this->db->prepare(
            "INSERT INTO oms_units
                (channel, vendor_id, order_number, order_item_id, ordered_sku, current_location_id, state)
             VALUES
                ('SNAPP', :vid, :onum, :oiid, :sku, :w1, 'RESERVED')"
        );
        $w1 = $this->locationService->getByCode(OmsLocationService::CODE_W1);
        $insUnit->execute([
            ':vid' => $vendorId,
            ':onum' => $orderNum,
            ':oiid' => (int) $oi['id'],
            ':sku' => $sku,
            ':w1' => $w1['id'],
        ]);
        $newUnitId = (int) $this->db->lastInsertId();
        $this->db->prepare(
            "INSERT INTO oms_unit_state_logs (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
             VALUES (:uid, NULL, 'RESERVED', 'BARCODE_SCAN', :ref, :aid, 'PACHIN', 'Ad-hoc NORMAL CONSIGNMENT unit created')"
        )->execute([':uid' => $newUnitId, ':ref' => $orderNum, ':aid' => $actorId]);

        $row = $this->lifecycleService->getUnit($newUnitId);
        $row['shipping_type'] = 'NORMAL';
        $row['normal_kind'] = 'CONSIGNMENT';
        return $row;
    }

    private function createClaimDraft(int $vendorId, int $unitId, string $reason, float $amountClaimed, array $evidence): array
    {
        $ins = $this->db->prepare(
            "INSERT INTO oms_claims
                (vendor_id, unit_id, claim_reason, amount_claimed, status, evidence_json)
             VALUES (:vid, :uid, :reason, :amt, 'REQUESTED', :ev)"
        );
        $ins->execute([
            ':vid' => $vendorId,
            ':uid' => $unitId,
            ':reason' => $reason,
            ':amt' => (string) round(max(0, $amountClaimed), 0),
            ':ev' => json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $id = (int) $this->db->lastInsertId();
        return ['id' => $id, 'claim_reason' => $reason, 'status' => 'REQUESTED'];
    }

    private function verifySupervisorPin(string $pin, ?int $actorId): bool
    {
        if ($pin === '') {
            return false;
        }
        $configuredPin = defined('OMS_SUPERVISOR_PIN') ? (string) OMS_SUPERVISOR_PIN : '1405';
        if (hash_equals($configuredPin, $pin)) {
            return true;
        }
        // Also allow any active admin user's password hash in `users`
        if ($actorId !== null && $actorId > 0) {
            $uStmt = $this->db->prepare("SELECT password_hash, role FROM users WHERE id = :id LIMIT 1");
            $uStmt->execute([':id' => $actorId]);
            $u = $uStmt->fetch(PDO::FETCH_ASSOC);
            if ($u && $u['role'] === 'admin' && password_verify($pin, $u['password_hash'])) {
                return true;
            }
        }
        return false;
    }

    private function callSnappVerifyPop(string $sellerCode, string $orderNumber, string $code): array
    {
        if (OmsDb::isSandbox($this->db)) {
            if (trim($code) === '123456') {
                return [
                    'verified' => true,
                    'timeout_or_5xx' => false,
                    'message' => 'تایید آزمایشی POP (123456) در حالت آموزش انجام شد.',
                ];
            }
            return [
                'verified' => false,
                'timeout_or_5xx' => false,
                'message' => 'در حالت آموزش کد آزمایشی 123456 را وارد کنید',
            ];
        }
        if (!function_exists('curl_init')) {
            return ['verified' => false, 'timeout_or_5xx' => true, 'message' => 'cURL extension missing'];
        }
        $cfg = $this->loadSnappPanelCredentials($sellerCode);
        if (!$cfg || empty($cfg['token'])) {
            return ['verified' => false, 'timeout_or_5xx' => true, 'message' => 'توکن پنل اسنپ‌شاپ یافت نشد؛ صف بررسی فعال شد.'];
        }

        $base = defined('SNAPPSHOP_AUTOMATION_API_BASE') ? rtrim(SNAPPSHOP_AUTOMATION_API_BASE, '/') : 'https://apix.snappshop.ir/automation/v1';
        $url = "{$base}/vendors/{$sellerCode}/orders/express/" . urlencode($orderNumber) . "/verify-pop";
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['code' => $code]),
            CURLOPT_HTTPHEADER => array_filter([
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $cfg['token'],
                !empty($cfg['api_user_agent']) ? 'User-Agent: ' . $cfg['api_user_agent'] : null,
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        curl_close($ch);

        if ($errno !== 0 || $httpCode === 0 || $httpCode >= 500) {
            return ['verified' => false, 'timeout_or_5xx' => true, 'message' => $err ?: "HTTP {$httpCode}"];
        }
        $decoded = json_decode((string) $resp, true);
        if (($httpCode === 200 || $httpCode === 204) && (!is_array($decoded) || !array_key_exists('status', $decoded) || $decoded['status'] !== false)) {
            return ['verified' => true, 'timeout_or_5xx' => false, 'message' => 'OK'];
        }
        return [
            'verified' => false,
            'timeout_or_5xx' => false,
            'message' => $decoded['message'] ?? $decoded['error'] ?? "HTTP {$httpCode}",
        ];
    }

    /**
     * Resolve effective [shipping_type, pop_enabled] across oms_snapp_order_items, oms_units, and orders.
     * Ensures Snapp Express units enforce POP even when order_item_id is NULL (non-SSOT Woo webhook path),
     * while preserving explicit oi.pop_enabled=0 and non-POP channels (WOO/BASALAM/PASAJ/MANUAL).
     */
    private function resolveUnitShippingAndPop(array $unit, ?array $oi): array
    {
        if ($oi !== null) {
            $shipType = strtoupper(trim((string) ($oi['shipping_type'] ?? 'EXPRESS')));
            $popEnabled = (int) ($oi['pop_enabled'] ?? ($shipType === 'EXPRESS' ? 1 : 0));
            return [$shipType, $popEnabled];
        }

        $legacyShip = '';
        $legacySnappNum = '';
        if ($this->tableExists('orders') && !empty($unit['order_number'])) {
            $oStmt = $this->db->prepare("SELECT snapp_order_number, snapp_delivery_type FROM orders WHERE id = :id LIMIT 1");
            $oStmt->execute([':id' => (string) $unit['order_number']]);
            $oRow = $oStmt->fetch(PDO::FETCH_ASSOC);
            if ($oRow) {
                $legacySnappNum = trim((string) ($oRow['snapp_order_number'] ?? ''));
                $legacyShip = strtoupper(trim((string) ($oRow['snapp_delivery_type'] ?? '')));
            }
        }

        $unitSnappNum = trim((string) ($unit['snapp_order_number'] ?? ''));
        $isSnapp = (
            strtoupper((string) ($unit['channel'] ?? '')) === 'SNAPP' ||
            strtoupper((string) ($unit['channel_code'] ?? '')) === 'SNAPP' ||
            $unitSnappNum !== '' ||
            $legacySnappNum !== ''
        );

        $rawShip = strtoupper(trim((string) ($unit['shipping_type'] ?? '')));
        if ($rawShip === '') {
            $rawShip = $legacyShip !== '' ? $legacyShip : ($isSnapp ? 'EXPRESS' : (string) ($unit['channel_code'] ?: ($unit['channel'] ?: 'REGULAR')));
        }
        $shipType = match ($rawShip) {
            'WAREHOUSE' => 'NORMAL',
            default => $rawShip,
        };

        if (isset($unit['pop_enabled']) && $unit['pop_enabled'] !== null) {
            $popEnabled = (int) $unit['pop_enabled'];
        } else {
            $popEnabled = ($isSnapp && $shipType === 'EXPRESS') ? 1 : 0;
        }

        return [$shipType, $popEnabled];
    }

    private function extractCleanSnappOrderNumber(?string $raw): string
    {
        $s = trim((string) $raw);
        if ($s === '') {
            return '';
        }
        return trim(str_replace(['اسنپ: ', 'اسنپ:', 'باسلام: ', 'باسلام:'], '', $s));
    }

    private function resolveCleanSnappOrderNumber(array $unit): string
    {
        $clean = $this->extractCleanSnappOrderNumber($unit['snapp_order_number'] ?? '');
        if ($clean !== '') {
            return $clean;
        }
        if ($this->tableExists('orders') && !empty($unit['order_number'])) {
            $st = $this->db->prepare("SELECT snapp_order_number FROM orders WHERE id = :id LIMIT 1");
            $st->execute([':id' => (string) $unit['order_number']]);
            $cleanLegacy = $this->extractCleanSnappOrderNumber((string) ($st->fetchColumn() ?: ''));
            if ($cleanLegacy !== '') {
                return $cleanLegacy;
            }
        }
        return trim((string) ($unit['order_number'] ?? ''));
    }

    private function extractSnappDeliveryTimeFromApi(array $data): string
    {
        $pickupObj = $data['pickup_time'] ?? ($data['shipment']['pickup_time'] ?? null);
        $pickupStart = is_array($pickupObj) ? trim((string) ($pickupObj['start'] ?? ($pickupObj['from'] ?? ''))) : '';
        $pickupEnd = is_array($pickupObj) ? trim((string) ($pickupObj['end'] ?? ($pickupObj['to'] ?? ''))) : '';

        $start = trim((string) ($data['delivery_start_time'] ?? ($data['shipment']['delivery_start_time'] ?? $pickupStart)));
        $end = trim((string) ($data['delivery_end_time'] ?? ($data['shipment']['delivery_end_time'] ?? $pickupEnd)));
        if ($start !== '' && $end !== '') {
            return mb_substr("{$start} تا {$end}", 0, 115, 'UTF-8');
        }

        $candidates = [
            $start,
            $end,
            is_scalar($pickupObj) ? trim((string) $pickupObj) : '',
            is_scalar($data['delivery_time'] ?? null) ? trim((string) $data['delivery_time']) : '',
            is_scalar($data['delivery_slot'] ?? null) ? trim((string) $data['delivery_slot']) : '',
            is_scalar($data['shipment']['delivery_time'] ?? null) ? trim((string) $data['shipment']['delivery_time']) : '',
        ];
        foreach ($candidates as $c) {
            if ($c !== '') {
                return mb_substr($c, 0, 115, 'UTF-8');
            }
        }

        $createdAt = is_scalar($data['created_at'] ?? null) ? trim((string) $data['created_at']) : '';
        if ($createdAt !== '') {
            return mb_substr('ثبت: ' . $createdAt, 0, 115, 'UTF-8');
        }
        return '';
    }

    private function callSnappApproveExpress(string $sellerCode, string $orderNumber, string $pickupTime = ''): array
    {
        if (!function_exists('curl_init')) {
            return ['approved' => false, 'message' => 'cURL extension missing'];
        }
        $cfg = $this->loadSnappPanelCredentials($sellerCode);
        if (!$cfg || empty($cfg['token'])) {
            return ['approved' => false, 'message' => 'توکن پنل اسنپ‌شاپ در snapp_config.json یافت نشد.'];
        }

        $base = defined('SNAPPSHOP_AUTOMATION_API_BASE') ? rtrim(SNAPPSHOP_AUTOMATION_API_BASE, '/') : 'https://apix.snappshop.ir/automation/v1';
        $url = "{$base}/vendors/{$sellerCode}/orders/express/" . urlencode($orderNumber) . "/approve";
        $payload = $pickupTime !== '' ? json_encode(['pickup_time' => $pickupTime], JSON_UNESCAPED_UNICODE) : '{}';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => array_filter([
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $cfg['token'],
                !empty($cfg['api_user_agent']) ? 'User-Agent: ' . $cfg['api_user_agent'] : null,
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        curl_close($ch);

        if ($errno !== 0 || $httpCode === 0) {
            return ['approved' => false, 'message' => $err ?: 'خطا در اتصال به سرور اسنپ‌شاپ'];
        }
        $decoded = json_decode((string) $resp, true);
        if (($httpCode === 200 || $httpCode === 201 || $httpCode === 204) && (!is_array($decoded) || !array_key_exists('status', $decoded) || $decoded['status'] !== false)) {
            return ['approved' => true, 'message' => 'OK'];
        }
        return [
            'approved' => false,
            'message' => $decoded['message'] ?? $decoded['error'] ?? "HTTP {$httpCode}",
        ];
    }

    private function loadSnappPanelCredentials(string $sellerCode): ?array
    {
        $sellerCode = trim($sellerCode);
        if ($sellerCode === '') {
            return null;
        }
        $cfgFile = __DIR__ . '/../../../pachin_ui/snapp_config.json';
        if (is_file($cfgFile)) {
            $data = json_decode((string) @file_get_contents($cfgFile), true);
            if (is_array($data) && !empty($data['panels'])) {
                foreach ($data['panels'] as $p) {
                    if (is_array($p) && trim((string) ($p['seller_code'] ?? '')) === $sellerCode && !empty($p['token'])) {
                        return $p;
                    }
                }
            }
        }
        return null;
    }

    private function listSnappConfigPanels(): array
    {
        $cfgFile = __DIR__ . '/../../../pachin_ui/snapp_config.json';
        if (!is_file($cfgFile)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($cfgFile), true);
        if (!is_array($data) || empty($data['panels']) || !is_array($data['panels'])) {
            return [];
        }
        $out = [];
        foreach ($data['panels'] as $p) {
            if (!is_array($p)) {
                continue;
            }
            $code = trim((string) ($p['seller_code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $out[] = [
                'id' => trim((string) ($p['id'] ?? '')),
                'seller_code' => $code,
                'panel_label' => trim((string) ($p['panel_label'] ?? '')),
                'has_token' => !empty($p['token']),
            ];
        }
        return $out;
    }

    private function normalizeVendorLabel(string $label): string
    {
        $s = str_replace(['ي', 'ك', "\xE2\x80\x8C", "\xE2\x80\x8F", "\xE2\x80\x8E"], ['ی', 'ک', ' ', '', ''], $label);
        $s = preg_replace('/\s+/u', ' ', trim($s));
        return mb_strtolower($s ?? '', 'UTF-8');
    }

    private bool $vendorsSyncedFromConfig = false;

    /**
     * Lazily and idempotently sync any newly added panel from snapp_config.json into oms_vendors.
     * Uses COALESCE(MAX(id), 0) + 1 because oms_vendors.id has NO AUTO_INCREMENT.
     * Never modifies existing panels or overwrites is_primary.
     */
    public function syncConfiguredPanelsToOmsVendors(?string $configFile = null, bool $force = false): array
    {
        if ($this->vendorsSyncedFromConfig && !$force && $configFile === null) {
            return ['synced' => 0, 'inserted' => [], 'cached' => true];
        }
        $file = $configFile ?? (__DIR__ . '/../../../pachin_ui/snapp_config.json');
        if (!is_file($file)) {
            if ($configFile === null) {
                $this->vendorsSyncedFromConfig = true;
            }
            return ['synced' => 0, 'inserted' => [], 'cached' => false];
        }
        $decoded = json_decode((string) @file_get_contents($file), true);
        $panels = is_array($decoded) && !empty($decoded['panels']) && is_array($decoded['panels']) ? $decoded['panels'] : [];
        $inserted = [];

        if (!empty($panels)) {
            try {
                $existingRows = $this->db->query("SELECT vendor_code FROM oms_vendors")->fetchAll(PDO::FETCH_COLUMN);
                $existing = [];
                foreach ($existingRows as $ec) {
                    $c = trim((string) $ec);
                    if ($c !== '') {
                        $existing[$c] = true;
                    }
                }
                foreach ($panels as $p) {
                    if (!is_array($p)) {
                        continue;
                    }
                    $code = trim((string) ($p['seller_code'] ?? ''));
                    if ($code === '' || isset($existing[$code])) {
                        continue;
                    }
                    $label = trim((string) ($p['panel_label'] ?? ($p['label'] ?? $code)));
                    if ($label === '') {
                        $label = $code;
                    }
                    $nextId = (int) $this->db->query("SELECT COALESCE(MAX(id), 0) + 1 FROM oms_vendors")->fetchColumn();
                    $ins = $this->db->prepare(
                        "INSERT INTO oms_vendors (id, vendor_code, label, is_primary, is_active) VALUES (:id, :vc, :lbl, 0, 1)"
                    );
                    $ins->execute([':id' => $nextId, ':vc' => $code, ':lbl' => $label]);
                    $existing[$code] = true;
                    $inserted[] = ['id' => $nextId, 'vendor_code' => $code, 'label' => $label];
                }
            } catch (Throwable $ignore) {
            }
        }

        if ($configFile === null) {
            $this->vendorsSyncedFromConfig = true;
        }
        return ['synced' => count($inserted), 'inserted' => $inserted, 'cached' => false];
    }

    /**
     * Format raw Snapp delivery_time (stored untouched in DB) into human-friendly
     * Persian relative Jalali text evaluated in Asia/Tehran timezone.
     *
     * Example (on Saturday 28 Azar 1405):
     *   "19-12-2026 12:30:00 تا 19-12-2026 14:48:00"
     *   -> "امروز شنبه ۲۸ آذر ساعت ۱۲:۳۰ تا ۱۴:۴۸"
     */
    public function formatDeliveryTimePersian(?string $raw, ?string $referenceDate = null): string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return '';
        }

        $prefix = '';
        if (str_starts_with($raw, 'ثبت:')) {
            $prefix = 'ثبت: ';
            $raw = trim(mb_substr($raw, mb_strlen('ثبت:', 'UTF-8'), null, 'UTF-8'));
            if ($raw === '') {
                return '';
            }
        }

        $tz = new DateTimeZone('Asia/Tehran');
        $todayDt = $referenceDate !== null
            ? new DateTimeImmutable($referenceDate, $tz)
            : new DateTimeImmutable('now', $tz);
        $todayMidnight = $todayDt->setTime(0, 0, 0);

        $weekdays = ['یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه', 'شنبه'];
        $jMonths = [
            1 => 'فروردین', 2 => 'اردیبهشت', 3 => 'خرداد', 4 => 'تیر',
            5 => 'مرداد', 6 => 'شهریور', 7 => 'مهر', 8 => 'آبان',
            9 => 'آذر', 10 => 'دی', 11 => 'بهمن', 12 => 'اسفند',
        ];

        $fmtDate = function (DateTimeImmutable $dt) use ($todayMidnight, $weekdays, $jMonths): string {
            $dMid = $dt->setTime(0, 0, 0);
            $diffDays = (int) $todayMidnight->diff($dMid)->format('%r%a');
            $rel = match ($diffDays) {
                0 => 'امروز ',
                1 => 'فردا ',
                2 => 'پسفردا ',
                -1 => 'دیروز ',
                default => '',
            };
            $wName = $weekdays[(int) $dt->format('w')] ?? '';
            [, $jm, $jd] = $this->gregorianToJalali((int) $dt->format('Y'), (int) $dt->format('n'), (int) $dt->format('j'));
            $mName = $jMonths[$jm] ?? '';
            return $this->toPersianDigits("{$rel}{$wName} {$jd} {$mName}");
        };

        $parts = preg_split('/\s+(?:تا|to|-)\s+/iu', $raw, 2);
        if (is_array($parts) && count($parts) === 2) {
            $p1 = $this->parseSnappDateTime(trim($parts[0]), $tz);
            $p2 = $this->parseSnappDateTime(trim($parts[1]), $tz);
            if ($p1 !== null && $p2 !== null) {
                $d1Key = $p1['dt']->format('Y-m-d');
                $d2Key = $p2['dt']->format('Y-m-d');
                if ($d1Key === $d2Key) {
                    $dateStr = $fmtDate($p1['dt']);
                    if ($p1['has_time'] && $p2['has_time']) {
                        return $prefix . $this->toPersianDigits("{$dateStr} ساعت {$p1['time_str']} تا {$p2['time_str']}");
                    }
                    return $prefix . $dateStr;
                }
                $s1 = $fmtDate($p1['dt']) . ($p1['has_time'] ? " ساعت {$p1['time_str']}" : '');
                $s2 = $fmtDate($p2['dt']) . ($p2['has_time'] ? " ساعت {$p2['time_str']}" : '');
                return $prefix . $this->toPersianDigits("{$s1} تا {$s2}");
            }
        }

        $single = $this->parseSnappDateTime($raw, $tz);
        if ($single !== null) {
            $dateStr = $fmtDate($single['dt']);
            if ($single['has_time']) {
                return $prefix . $this->toPersianDigits("{$dateStr} ساعت {$single['time_str']}");
            }
            return $prefix . $dateStr;
        }

        return $prefix . $this->toPersianDigits($raw);
    }

    private function parseSnappDateTime(string $str, DateTimeZone $tz): ?array
    {
        $str = trim($str);
        if ($str === '') {
            return null;
        }
        // Convert Persian/Arabic digits to Latin for parsing
        $str = strtr($str, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);

        // DD-MM-YYYY [HH:MM[:SS]] or DD/MM/YYYY
        if (preg_match('/^(\d{1,2})[-\/](\d{1,2})[-\/](\d{4})(?:[ T]+(\d{1,2}):(\d{2})(?::(\d{2}))?)?$/', $str, $m)) {
            $d = (int) $m[1];
            $mo = (int) $m[2];
            $y = (int) $m[3];
            if (!checkdate($mo, $d, $y)) {
                return null;
            }
            $hasTime = isset($m[4]) && $m[4] !== '';
            $h = $hasTime ? (int) $m[4] : 0;
            $mi = $hasTime ? (int) $m[5] : 0;
            $s = isset($m[6]) && $m[6] !== '' ? (int) $m[6] : 0;
            $dt = new DateTimeImmutable(sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $h, $mi, $s), $tz);
            return ['dt' => $dt, 'has_time' => $hasTime, 'time_str' => sprintf('%02d:%02d', $h, $mi)];
        }

        // YYYY-MM-DD [HH:MM[:SS]] or YYYY/MM/DD
        if (preg_match('/^(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})(?:[ T]+(\d{1,2}):(\d{2})(?::(\d{2}))?)?$/', $str, $m)) {
            $y = (int) $m[1];
            $mo = (int) $m[2];
            $d = (int) $m[3];
            if (!checkdate($mo, $d, $y)) {
                return null;
            }
            $hasTime = isset($m[4]) && $m[4] !== '';
            $h = $hasTime ? (int) $m[4] : 0;
            $mi = $hasTime ? (int) $m[5] : 0;
            $s = isset($m[6]) && $m[6] !== '' ? (int) $m[6] : 0;
            $dt = new DateTimeImmutable(sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $h, $mi, $s), $tz);
            return ['dt' => $dt, 'has_time' => $hasTime, 'time_str' => sprintf('%02d:%02d', $h, $mi)];
        }

        // ISO 8601 fallback (e.g. 2026-12-19T09:00:00Z)
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $str)) {
            try {
                $dt = (new DateTimeImmutable($str))->setTimezone($tz);
                return ['dt' => $dt, 'has_time' => true, 'time_str' => $dt->format('H:i')];
            } catch (Throwable $ignore) {
                return null;
            }
        }

        return null;
    }

    private function gregorianToJalali(int $gy, int $gm, int $gd): array
    {
        $gdm = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
        $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
        $days = 355666 + (365 * $gy) + (int)(($gy2 + 3) / 4) - (int)(($gy2 + 99) / 100) + (int)(($gy2 + 399) / 400) + $gd + $gdm[$gm - 1];
        $jy = -1595 + (33 * (int)($days / 12053));
        $days %= 12053;
        $jy += 4 * (int)($days / 1461);
        $days %= 1461;
        if ($days > 365) {
            $jy += (int)(($days - 1) / 365);
            $days = ($days - 1) % 365;
        }
        if ($days < 186) {
            $jm = 1 + (int)($days / 31);
            $jd = 1 + ($days % 31);
        } else {
            $jm = 7 + (int)(($days - 186) / 30);
            $jd = 1 + (($days - 186) % 30);
        }
        return [$jy, $jm, $jd];
    }

    private function toPersianDigits(string $str): string
    {
        return strtr($str, [
            '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
            '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
        ]);
    }

    private function getActiveVendorsOrdered(?int $preferredVendorId = null): array
    {
        $this->syncConfiguredPanelsToOmsVendors();
        $rows = $this->db->query(
            "SELECT id, vendor_code, label, is_primary FROM oms_vendors WHERE is_active = 1 ORDER BY is_primary DESC, id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
        if (!$preferredVendorId || $preferredVendorId <= 0) {
            return $rows;
        }
        $first = [];
        $rest = [];
        foreach ($rows as $r) {
            if ((int) ($r['id'] ?? 0) === $preferredVendorId) {
                $first[] = $r;
            } else {
                $rest[] = $r;
            }
        }
        return array_merge($first, $rest);
    }

    private function resolveVendorByIdOrPrimary(?int $preferredVendorId): ?array
    {
        $rows = $this->getActiveVendorsOrdered($preferredVendorId);
        return $rows[0] ?? null;
    }

    private function getPrimaryVendorId(): int
    {
        $row = $this->resolveVendorByIdOrPrimary(null);
        return $row ? (int) $row['id'] : 0;
    }

    /**
     * Resolve the owning SnappShop Express panel for an order by probing the preferred vendor first,
     * then all remaining active oms_vendors (and configured snapp_config.json panels such as gyomJw),
     * and self-heal oms_units.vendor_id + delivery_time + snapp_status when matched.
     *
     * @param callable|null $fetcher Optional stub fn(string $sellerCode, string $orderNumber): ?array (for tests).
     */
    public function resolveSnappExpressVendorAndOrder(
        string $snappOrderNumber,
        ?int $preferredVendorId = null,
        ?string $orderNumber = null,
        ?callable $fetcher = null
    ): array {
        $cleanOrder = $this->extractCleanSnappOrderNumber($snappOrderNumber);
        $activeVendors = $this->getActiveVendorsOrdered($preferredVendorId);
        $configPanels = $this->listSnappConfigPanels();
        $configHasToken = [];
        foreach ($configPanels as $cp) {
            $configHasToken[$cp['seller_code']] = !empty($cp['has_token']);
        }

        $candidates = [];
        $seenCodes = [];
        foreach ($activeVendors as $vr) {
            $code = trim((string) ($vr['vendor_code'] ?? ''));
            if ($code === '' || isset($seenCodes[$code])) {
                continue;
            }
            if ($fetcher === null && empty($configHasToken[$code])) {
                continue;
            }
            $seenCodes[$code] = true;
            $candidates[] = [
                'vendor_id' => (int) $vr['id'],
                'vendor_code' => $code,
                'panel_label' => trim((string) ($vr['label'] ?? '')),
                'vendor_row' => $vr,
            ];
        }
        // Also probe panels configured in snapp_config.json that may not be inserted into oms_vendors yet
        // (e.g. "صندل ویانزا" / gyomJw) so they are never misattributed to "ویانزا" (DoG2mo).
        foreach ($configPanels as $cp) {
            $code = $cp['seller_code'];
            if ($code === '' || isset($seenCodes[$code])) {
                continue;
            }
            if ($fetcher === null && empty($cp['has_token'])) {
                continue;
            }
            $seenCodes[$code] = true;
            $candidates[] = [
                'vendor_id' => null,
                'vendor_code' => $code,
                'panel_label' => $cp['panel_label'],
                'vendor_row' => null,
            ];
        }

        $probedCodes = [];
        $matched = null;
        $matchedData = null;

        if ($cleanOrder !== '') {
            foreach ($candidates as $cand) {
                $code = $cand['vendor_code'];
                $probedCodes[] = $code;
                $res = $fetcher !== null
                    ? $fetcher($code, $cleanOrder)
                    : $this->fetchSnappExpressOrderRemote($code, $cleanOrder);
                if (is_array($res) && !empty($res)) {
                    $matched = $cand;
                    $matchedData = $res;
                    break;
                }
            }
        }

        if ($matched === null) {
            $fallback = $this->resolveVendorByIdOrPrimary($preferredVendorId);
            return [
                'found' => false,
                'vendor' => $fallback,
                'vendor_id' => $fallback ? (int) $fallback['id'] : null,
                'vendor_code' => $fallback ? trim((string) ($fallback['vendor_code'] ?? '')) : '',
                'panel_label' => $fallback ? trim((string) ($fallback['label'] ?? '')) : '',
                'data' => null,
                'delivery_time' => '',
                'delivery_time_display' => '',
                'snapp_status' => '',
                'probed_codes' => $probedCodes,
                'healed_vendor' => false,
                'unregistered_panel' => false,
            ];
        }

        $deliveryTime = $this->extractSnappDeliveryTimeFromApi($matchedData);
        $snappStatus = !empty($matchedData['status']) ? strtolower(trim((string) $matchedData['status'])) : '';
        $matchedVendorId = $matched['vendor_id'];
        $healedVendor = ($matchedVendorId !== null && $preferredVendorId !== $matchedVendorId);
        $isApproved = in_array($snappStatus, ['approved', 'confirmed', 'shipped', 'courier_assigned', 'delivered'], true);

        $targetOrderNum = trim((string) ($orderNumber ?? ''));
        if ($targetOrderNum !== '' && $this->tableExists('oms_units')) {
            $hasDeliveryCol = $this->columnExists('oms_units', 'delivery_time');
            $hasStatusCol = $this->columnExists('oms_units', 'snapp_status');
            $hasApprovedCol = $this->columnExists('oms_units', 'snapp_approved_at');

            $sets = [];
            $exec = [':onum' => $targetOrderNum];
            if ($matchedVendorId !== null) {
                $sets[] = 'vendor_id = :vid';
                $exec[':vid'] = $matchedVendorId;
            }
            if ($hasDeliveryCol && $deliveryTime !== '') {
                $sets[] = 'delivery_time = :dt';
                $exec[':dt'] = $deliveryTime;
            }
            if ($hasStatusCol && $snappStatus !== '') {
                $sets[] = 'snapp_status = :ss';
                $exec[':ss'] = $snappStatus;
            }
            if ($hasApprovedCol && $isApproved) {
                $sets[] = 'snapp_approved_at = COALESCE(snapp_approved_at, NOW())';
            }
            if (!empty($sets)) {
                $sql = 'UPDATE oms_units SET ' . implode(', ', $sets) . ' WHERE order_number = :onum';
                $this->db->prepare($sql)->execute($exec);
            }
        }

        return [
            'found' => true,
            'vendor' => $matched['vendor_row'],
            'vendor_id' => $matchedVendorId,
            'vendor_code' => $matched['vendor_code'],
            'panel_label' => $matched['panel_label'],
            'data' => $matchedData,
            'delivery_time' => $deliveryTime,
            'delivery_time_display' => $this->formatDeliveryTimePersian($deliveryTime),
            'snapp_status' => $snappStatus,
            'probed_codes' => $probedCodes,
            'healed_vendor' => $healedVendor,
            'unregistered_panel' => ($matchedVendorId === null),
        ];
    }

    private function bootstrapBalanceFromLegacyIfUnseeded(string $sku, int $locId, int $legacyWhId, ?int $actorId): void
    {
        $chk = $this->db->prepare("SELECT COUNT(*) FROM oms_stock_balances WHERE sku = :sku AND location_id = :lid");
        $chk->execute([':sku' => $sku, ':lid' => $locId]);
        if ((int) $chk->fetchColumn() > 0) {
            return;
        }
        $invStmt = $this->db->prepare("SELECT quantity FROM inventory WHERE warehouse_id = :wid AND sku = :sku LIMIT 1");
        $invStmt->execute([':wid' => $legacyWhId, ':sku' => $sku]);
        $legacyQty = $invStmt->fetchColumn();
        if ($legacyQty === false) {
            return;
        }
        $qty = (int) $legacyQty;
        if ($qty === 0) {
            return;
        }
        $this->db->prepare(
            "INSERT INTO oms_stock_balances (sku, location_id, on_hand, stock_version)
             VALUES (:sku, :lid, :qty, 1)
             ON DUPLICATE KEY UPDATE on_hand = on_hand"
        )->execute([':sku' => $sku, ':lid' => $locId, ':qty' => $qty]);

        $this->db->prepare(
            "INSERT IGNORE INTO oms_stock_movements
                (idempotency_key, sku, from_location_id, to_location_id, qty, reason, ref_type, ref_id, actor_id, actor_source, note)
             VALUES (:ikey, :sku, :floc, :tloc, :qty, 'INITIAL_OPENING', 'AUTO_BOOTSTRAP', :ref, :aid, 'SYSTEM', 'Auto-seeded from legacy inventory on reconcile')"
        )->execute([
            ':ikey' => "auto_boot:{$sku}:l{$locId}",
            ':sku' => $sku,
            ':floc' => $qty < 0 ? $locId : null,
            ':tloc' => $qty > 0 ? $locId : null,
            ':qty' => abs($qty),
            ':ref' => "wh:{$legacyWhId}",
            ':aid' => $actorId,
        ]);
    }

    private function applyLegacyInventoryDelta(string $sku, int $warehouseId, int $delta, string $eventType, string $refId, string $reason): void
    {
        $sel = $this->db->prepare("SELECT quantity FROM inventory WHERE warehouse_id = :wid AND sku = :sku FOR UPDATE");
        $sel->execute([':wid' => $warehouseId, ':sku' => $sku]);
        $curr = $sel->fetchColumn();
        $newQty = ($curr !== false ? (int) $curr : 0) + $delta;

        $this->db->prepare(
            "INSERT INTO inventory (warehouse_id, sku, quantity) VALUES (:wid, :sku, :qty)
             ON DUPLICATE KEY UPDATE quantity = :qty2"
        )->execute([':wid' => $warehouseId, ':sku' => $sku, ':qty' => $newQty, ':qty2' => $newQty]);

        $this->db->prepare(
            "INSERT INTO inventory_movements (sku, warehouse_id, quantity_change, quantity_after_change, event_type, reference_id, reason)
             VALUES (:sku, :wid, :chg, :after, :ev, :ref, :reason)"
        )->execute([
            ':sku' => $sku,
            ':wid' => $warehouseId,
            ':chg' => $delta,
            ':after' => $newQty,
            ':ev' => $eventType,
            ':ref' => $refId,
            ':reason' => $reason,
        ]);
    }

    private function locationLabelPersian(string $code): string
    {
        if ($code !== '' && $this->columnExists('oms_locations', 'name')) {
            static $nameCache = [];
            $schema = (string) $this->db->query('SELECT DATABASE()')->fetchColumn();
            $key = $schema . '.' . $code;
            if (!array_key_exists($key, $nameCache)) {
                $st = $this->db->prepare("SELECT name FROM oms_locations WHERE code = :c LIMIT 1");
                $st->execute([':c' => $code]);
                $nameCache[$key] = $st->fetchColumn() ?: '';
            }
            if ($nameCache[$key] !== '') {
                return (string) $nameCache[$key];
            }
        }
        return OmsLocationService::defaultLabelForCode($code);
    }

    // =========================================================================
    // 6. PHASE 6 — 24H NORMAL STAGING, MULTI-CHANNEL OPS, FREE SUBSTITUTION & AUDIT
    // =========================================================================

    public function stageNormalItem(array $params): array
    {
        $vendorId = (int) ($params['vendor_id'] ?? 0);
        $unitId = isset($params['unit_id']) && $params['unit_id'] !== '' ? (int) $params['unit_id'] : null;
        $barcode = trim((string) ($params['barcode'] ?? ($params['scanned_sku'] ?? '')));
        $overrideLocId = isset($params['source_location_id']) && $params['source_location_id'] !== '' ? (int) $params['source_location_id'] : null;
        $actorInfo = $this->resolveActorInfo(isset($params['actor_id']) ? (int) $params['actor_id'] : null, $params['actor_username'] ?? null);
        $actorId = $actorInfo['id'];

        return OmsDb::transactional($this->db, function () use ($vendorId, $unitId, $barcode, $overrideLocId, $actorInfo, $actorId): array {
            if ($unitId !== null && $unitId > 0) {
                $uStmt = $this->db->prepare(
                    "SELECT u.*, COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) AS shipping_type, COALESCE(oi.normal_kind, 'COMMITMENT') AS normal_kind
                     FROM oms_units u
                     LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
                     WHERE u.id = :uid FOR UPDATE"
                );
                $uStmt->execute([':uid' => $unitId]);
                $unit = $uStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                if (!$unit) {
                    throw new OmsNotFoundException("واحد سفارشی #{$unitId} یافت نشد.");
                }
                if ($vendorId > 0 && (int) $unit['vendor_id'] !== $vendorId) {
                    throw new OmsValidationException("واحد #{$unitId} متعلق به این پنل نیست.");
                }
                $scannedSku = $barcode !== '' ? $this->resolveBarcodeToVariant($barcode)['sku'] : (string) $unit['ordered_sku'];
            } else {
                if ($vendorId <= 0 || $barcode === '') {
                    throw new OmsValidationException('unit_id یا (vendor_id و بارکد کالا) الزامی است.');
                }
                $scannedSku = $this->resolveBarcodeToVariant($barcode)['sku'];
                $uStmt = $this->db->prepare(
                    "SELECT u.*, COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) AS shipping_type, COALESCE(oi.normal_kind, 'COMMITMENT') AS normal_kind
                     FROM oms_units u
                     LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
                     WHERE u.vendor_id = :vid
                       AND u.state = 'RESERVED'
                       AND u.normal_staged_at IS NULL
                       AND COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) = 'NORMAL'
                       AND u.ordered_sku = :sku
                     ORDER BY FIELD(COALESCE(oi.normal_kind, 'COMMITMENT'), 'COMMITMENT', 'NONE', 'CONSIGNMENT'), u.id ASC
                     LIMIT 1 FOR UPDATE"
                );
                $uStmt->execute([':vid' => $vendorId, ':sku' => $scannedSku]);
                $unit = $uStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                if (!$unit) {
                    throw new OmsNotFoundException("تعهد Normal باز برای کد {$scannedSku} جهت کنارگذاری یافت نشد.");
                }
            }

            $uid = (int) $unit['id'];
            if ($unit['shipping_type'] !== 'NORMAL') {
                throw new OmsValidationException("واحد #{$uid} از نوع Normal نیست.");
            }
            if ($unit['state'] === 'PICKED_AND_PACKED' && !empty($unit['normal_staged_at'])) {
                return [
                    'idempotent_replay' => true,
                    'unit' => $this->lifecycleService->getUnit($uid),
                    'movement' => null,
                ];
            }
            if ($unit['state'] !== 'RESERVED') {
                throw new InvalidStateTransitionException("کنارگذاری فقط در وضعیت RESERVED مجاز است (وضعیت فعلی: {$unit['state']}).");
            }
            if ($scannedSku !== (string) $unit['ordered_sku']) {
                throw new SubstitutionForbiddenInNormalException(
                    "جایگزینی سایز در ارسال Normal اکیداً ممنوع است! ({$unit['ordered_sku']} ≠ {$scannedSku})"
                );
            }

            $sourceLoc = $this->resolveSourceLocationForSku($scannedSku, $unit['reservation_id'] ? (int) $unit['reservation_id'] : null, $overrideLocId);
            $pickRes = $this->lifecycleService->scanPickUnit([
                'unit_id' => $uid,
                'scanned_sku' => $scannedSku,
                'source_location_id' => $sourceLoc['id'],
                'substitution_type' => 'NONE',
                'label_serial' => null,
                'actor_id' => $actorId,
                'actor_source' => 'PACHIN',
                'idempotency_key' => "norm_stage:{$uid}",
            ]);

            $this->db->prepare(
                "UPDATE oms_units
                 SET normal_staged_at = COALESCE(normal_staged_at, NOW()),
                     normal_staged_by = COALESCE(normal_staged_by, :aid)
                 WHERE id = :uid"
            )->execute([':aid' => $actorId, ':uid' => $uid]);

            $this->stagingService->recordStagingIn([
                'unit_id'            => $uid,
                'sku'                => $scannedSku,
                'flow_type'          => 'NORMAL',
                'source_location_id' => (int) $sourceLoc['id'],
                'order_number'       => $unit['order_number'] ?? null,
                'actor_id'           => $actorInfo['id'],
                'actor_username'     => $actorInfo['username'],
                'note'               => 'کنارگذاری تعهد ارسال به انبار (Normal)',
                'idempotency_key'    => "stg_in:u{$uid}:norm",
            ]);

            $this->stampUnitActorAudit($uid, $actorInfo);

            return [
                'idempotent_replay' => false,
                'unit' => $this->lifecycleService->getUnit($uid),
                'movement' => $pickRes['movement'] ?? null,
                'payable' => $pickRes['payable'] ?? null,
                'source_location' => $sourceLoc,
            ];
        });
    }

    public function printStagedNormal(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        if ($unitId <= 0 && !empty($params['barcode'])) {
            $normB = ProductVariantRepository::normalizeDigits(trim((string) $params['barcode']));
            if (preg_match('/^U[\-\s]?(\d+)$/i', $normB, $um)) {
                $unitId = (int) $um[1];
            }
        }
        $requestedSerial = isset($params['snapp_label_serial']) ? trim((string) $params['snapp_label_serial']) : '';
        $skipPrintQueue = !empty($params['skip_print_queue']);
        $overrideLocId = isset($params['source_location_id']) && $params['source_location_id'] !== '' ? (int) $params['source_location_id'] : null;
        $actorInfo = $this->resolveActorInfo(isset($params['actor_id']) ? (int) $params['actor_id'] : null, $params['actor_username'] ?? null);
        $actorId = $actorInfo['id'];

        if ($unitId <= 0) {
            throw new OmsValidationException('unit_id الزامی است.');
        }

        return OmsDb::transactional($this->db, function () use ($unitId, $requestedSerial, $skipPrintQueue, $actorInfo, $actorId): array {
            $uStmt = $this->db->prepare(
                "SELECT u.*, COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) AS shipping_type, v.vendor_code, v.label AS vendor_label
                 FROM oms_units u
                 LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
                 LEFT JOIN oms_vendors v ON v.id = u.vendor_id
                 WHERE u.id = :uid FOR UPDATE"
            );
            $uStmt->execute([':uid' => $unitId]);
            $unit = $uStmt->fetch(PDO::FETCH_ASSOC);
            if (!$unit) {
                throw new OmsNotFoundException("واحد #{$unitId} یافت نشد.");
            }
            if ($unit['shipping_type'] !== 'NORMAL') {
                throw new OmsValidationException("واحد #{$unitId} از نوع Normal نیست.");
            }
            if ($unit['state'] !== 'PICKED_AND_PACKED') {
                throw new InvalidStateTransitionException("ابتدا باید کالا کنار گذاشته شود (وضعیت فعلی: {$unit['state']}).");
            }
            if (($unit['label_status'] ?? 'NONE') === 'ACTIVE' && !empty($unit['label_serial'])) {
                return [
                    'idempotent_replay' => true,
                    'unit' => $this->lifecycleService->getUnit($unitId),
                    'snapp_label_serial' => $unit['label_serial'],
                    'print_queue_id' => null,
                ];
            }

            $sku = (string) ($unit['shipped_sku'] ?: $unit['ordered_sku']);
            $variant = $this->resolveBarcodeToVariant($sku);
            $snappLblInfo = $this->resolveRealSnappWarehouseBarcode((string) ($unit['vendor_code'] ?: ''), $sku, (string) ($unit['snapp_order_number'] ?? $unit['order_number'] ?? ''));
            $labelSerial = $requestedSerial !== ''
                ? $this->reserveNextSnappSerial((string) ($unit['vendor_code'] ?: 'SN'), $unitId, $requestedSerial)
                : ($snappLblInfo['barcode'] ?? $this->reserveNextSnappSerial((string) ($unit['vendor_code'] ?: 'SN'), $unitId, ''));

            $lblRes = $this->lifecycleService->assignOrReprintLabel(
                $unitId,
                $labelSerial,
                $actorId,
                "norm_staged_print:{$unitId}:{$labelSerial}",
                'PACHIN'
            );
            $this->stampUnitActorAudit($unitId, $actorInfo);

            $printQueueId = null;
            if (!$skipPrintQueue) {
                $repo = new OrderPrintQueueRepository($this->db);
                $printQueueId = $repo->enqueueWarehouseLabels([
                    'print_type' => 'WAREHOUSE_LABEL',
                    'order_id' => $unit['order_number'] ?: ('UNIT-' . $unitId),
                    'snapp_order_number' => $unit['order_number'] ?: ('UNIT-' . $unitId),
                    'inventory_product_id' => $snappLblInfo['inventory_product_id'] ?? '',
                    'buyer_name' => $unit['vendor_label'] ?: 'اسنپ‌شاپ',
                    'product_name' => $variant['full_name'],
                    'snapp_title' => $snappLblInfo['snapp_title'] ?? '',
                    'sku' => $sku,
                    'panel_label' => $unit['vendor_label'] ?: 'اسنپ‌شاپ',
                    'pickup_time' => $snappLblInfo['pickup_time'] ?? date('Y-m-d'),
                    'labels' => [[
                        'barcode' => $labelSerial,
                        'product_name' => $variant['full_name'],
                        'snapp_title' => $snappLblInfo['snapp_title'] ?? '',
                        'sku' => $sku,
                        'panel_label' => $unit['vendor_label'] ?: 'اسنپ‌شاپ',
                        'pickup_time' => $snappLblInfo['pickup_time'] ?? date('Y-m-d'),
                    ]],
                ]);
            }

            return [
                'idempotent_replay' => false,
                'unit' => $lblRes['unit'],
                'snapp_label_serial' => $labelSerial,
                'barcode_source' => !empty($snappLblInfo['barcode']) ? 'SNAPP' : 'INTERNAL_SHORT',
                'print_queue_id' => ($printQueueId && $printQueueId > 0) ? $printQueueId : null,
            ];
        });
    }

    public function getNormalAllPanelsSummary(): array
    {
        $vendors = $this->db->query("SELECT id, vendor_code, label FROM oms_vendors WHERE is_active = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $summary = [];
        $bestVendorId = null;
        $bestScore = -1;
        foreach ($vendors as $v) {
            $vid = (int) $v['id'];
            $q = $this->getNormalQueue($vid);
            $s = $q['summary'];
            $readyCnt = (int) ($s['unassigned_packed_count'] ?? 0);
            $stagedCnt = (int) ($s['staged_count'] ?? 0);
            $dueCnt = count($q['commitment_due'] ?? []) + count($q['consignment_due'] ?? []);
            $activeRtsCnt = count($q['active_rts_shipments'] ?? []);
            $score = ($readyCnt * 1000) + ($activeRtsCnt * 100) + ($stagedCnt * 10) + $dueCnt;
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestVendorId = $vid;
            }
            $summary[] = [
                'vendor_id' => $vid,
                'vendor_code' => $v['vendor_code'],
                'label' => $v['label'],
                'due_count' => $dueCnt,
                'staged_count' => $stagedCnt,
                'ready_count' => $readyCnt,
                'packed_total' => count($q['packed_units'] ?? []),
                'active_rts_count' => $activeRtsCnt,
            ];
        }
        return [
            'panels' => $summary,
            'recommended_vendor_id' => $bestVendorId,
        ];
    }

    public function detachUnitFromRtsShipment(array $params): array
    {
        $shipmentId = (int) ($params['rts_shipment_id'] ?? 0);
        $unitId = (int) ($params['unit_id'] ?? 0);
        $actorInfo = $this->resolveActorInfo(isset($params['actor_id']) ? (int) $params['actor_id'] : null, $params['actor_username'] ?? null);
        if ($shipmentId <= 0 || $unitId <= 0) {
            throw new OmsValidationException('شناسه محموله و واحد الزامی است.');
        }

        return OmsDb::transactional($this->db, function () use ($shipmentId, $unitId, $actorInfo): array {
            $sStmt = $this->db->prepare("SELECT * FROM oms_normal_rts_shipments WHERE id = :id FOR UPDATE");
            $sStmt->execute([':id' => $shipmentId]);
            $shipment = $sStmt->fetch(PDO::FETCH_ASSOC);
            if (!$shipment) {
                throw new OmsNotFoundException("محموله #{$shipmentId} یافت نشد.");
            }
            if (!in_array($shipment['status'], ['CREATED', 'SCANNING'], true)) {
                throw new OmsDomainException('فقط از محموله باز (CREATED/SCANNING) می‌توان کالا خارج کرد.', 409, 'RTS_NOT_EDITABLE');
            }

            $uStmt = $this->db->prepare("SELECT * FROM oms_units WHERE id = :uid FOR UPDATE");
            $uStmt->execute([':uid' => $unitId]);
            $unit = $uStmt->fetch(PDO::FETCH_ASSOC);
            if (!$unit || (int) ($unit['rts_shipment_id'] ?? 0) !== $shipmentId) {
                throw new OmsValidationException("کالای #{$unitId} متعلق به این محموله نیست.");
            }
            if ($unit['state'] !== 'PICKED_AND_PACKED' || !empty($unit['dispatched_at']) || !empty($unit['handed_over_at'])) {
                throw new OmsDomainException('این کالا قبلاً اسکن خروج/تحویل شده و قابل جدا کردن از محموله نیست.', 409, 'RTS_UNIT_ALREADY_DISPATCHED');
            }

            $this->db->prepare("UPDATE oms_units SET rts_shipment_id = NULL WHERE id = :uid")->execute([':uid' => $unitId]);
            $this->db->prepare(
                "INSERT INTO oms_unit_state_logs
                    (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_user_id, actor_username, actor_source, note)
                 VALUES (:uid, 'PICKED_AND_PACKED', 'PICKED_AND_PACKED', 'MANAGER_ACTION', :ref, :aid, :auid, :auname, 'PACHIN', :note)"
            )->execute([
                ':uid' => $unitId,
                ':ref' => "RTS_DETACH:{$shipment['batch_key']}",
                ':aid' => $actorInfo['id'],
                ':auid' => $actorInfo['id'],
                ':auname' => $actorInfo['username'],
                ':note' => "خروج از محموله پیش‌نویس {$shipment['batch_key']} جهت ارسال جداگانه/محموله‌سازی جزئی",
            ]);

            $cntRow = $this->db->query("SELECT COUNT(*) AS tot, SUM(CASE WHEN state='IN_TRANSIT_TO_SNAPP' THEN 1 ELSE 0 END) AS scn FROM oms_units WHERE rts_shipment_id = {$shipmentId}")->fetch(PDO::FETCH_ASSOC);
            $newTot = (int) ($cntRow['tot'] ?? 0);
            $newScn = (int) ($cntRow['scn'] ?? 0);
            $newStatus = $newTot === 0 ? 'CANCELLED' : ($newScn >= $newTot ? 'HANDED_OVER' : $shipment['status']);

            $this->db->prepare("UPDATE oms_normal_rts_shipments SET unit_count = :tot, scanned_count = :scn, status = :st, handed_over_at = IF(:st2 = 'HANDED_OVER', COALESCE(handed_over_at, NOW()), handed_over_at) WHERE id = :id")
                ->execute([':tot' => $newTot, ':scn' => $newScn, ':st' => $newStatus, ':st2' => $newStatus, ':id' => $shipmentId]);

            return [
                'detached_unit_id' => $unitId,
                'rts_shipment_id' => $shipmentId,
                'new_unit_count' => $newTot,
                'new_scanned_count' => $newScn,
                'new_status' => $newStatus,
            ];
        });
    }

    public function cancelDraftRtsShipment(array $params): array
    {
        $shipmentId = (int) ($params['rts_shipment_id'] ?? 0);
        $actorInfo = $this->resolveActorInfo(isset($params['actor_id']) ? (int) $params['actor_id'] : null, $params['actor_username'] ?? null);
        if ($shipmentId <= 0) {
            throw new OmsValidationException('شناسه محموله الزامی است.');
        }

        return OmsDb::transactional($this->db, function () use ($shipmentId, $actorInfo): array {
            $sStmt = $this->db->prepare("SELECT * FROM oms_normal_rts_shipments WHERE id = :id FOR UPDATE");
            $sStmt->execute([':id' => $shipmentId]);
            $shipment = $sStmt->fetch(PDO::FETCH_ASSOC);
            if (!$shipment) {
                throw new OmsNotFoundException("محموله #{$shipmentId} یافت نشد.");
            }
            if (!in_array($shipment['status'], ['CREATED', 'SCANNING'], true)) {
                throw new OmsDomainException('این محموله قابل لغو نیست.', 409, 'RTS_NOT_CANCELLABLE');
            }

            $uStmt = $this->db->prepare("SELECT id, state, dispatched_at, handed_over_at FROM oms_units WHERE rts_shipment_id = :sid FOR UPDATE");
            $uStmt->execute([':sid' => $shipmentId]);
            $detached = 0;
            $alreadyShipped = 0;
            foreach ($uStmt->fetchAll(PDO::FETCH_ASSOC) as $u) {
                if ($u['state'] === 'PICKED_AND_PACKED' && empty($u['dispatched_at']) && empty($u['handed_over_at'])) {
                    $this->db->prepare("UPDATE oms_units SET rts_shipment_id = NULL WHERE id = :uid")->execute([':uid' => (int) $u['id']]);
                    $this->db->prepare(
                        "INSERT INTO oms_unit_state_logs
                            (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_user_id, actor_username, actor_source, note)
                         VALUES (:uid, 'PICKED_AND_PACKED', 'PICKED_AND_PACKED', 'MANAGER_ACTION', :ref, :aid, :auid, :auname, 'PACHIN', :note)"
                    )->execute([
                        ':uid' => (int) $u['id'],
                        ':ref' => "RTS_CANCEL:{$shipment['batch_key']}",
                        ':aid' => $actorInfo['id'],
                        ':auid' => $actorInfo['id'],
                        ':auname' => $actorInfo['username'],
                        ':note' => "لغو/بازنشانی پیش‌نویس محموله {$shipment['batch_key']} و آزادسازی کالا",
                    ]);
                    $detached++;
                } else {
                    $alreadyShipped++;
                }
            }

            $newStatus = $alreadyShipped > 0 ? 'HANDED_OVER' : 'CANCELLED';
            $this->db->prepare("UPDATE oms_normal_rts_shipments SET unit_count = :scn, scanned_count = :scn2, status = :st, handed_over_at = IF(:st2 = 'HANDED_OVER', COALESCE(handed_over_at, NOW()), handed_over_at) WHERE id = :id")
                ->execute([':scn' => $alreadyShipped, ':scn2' => $alreadyShipped, ':st' => $newStatus, ':st2' => $newStatus, ':id' => $shipmentId]);

            return [
                'rts_shipment_id' => $shipmentId,
                'detached_count' => $detached,
                'kept_shipped_count' => $alreadyShipped,
                'new_status' => $newStatus,
            ];
        });
    }

    public function undoPickAndStage(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        $reason = trim((string) ($params['reason'] ?? 'لغو کنارگذاری اشتباهی توسط اپراتور'));
        $actorInfo = $this->resolveActorInfo(isset($params['actor_id']) ? (int) $params['actor_id'] : null, $params['actor_username'] ?? null);
        return $this->lifecycleService->undoPickAndStage(
            $unitId,
            $actorInfo['id'],
            $actorInfo['username'],
            $reason,
            'PACHIN'
        );
    }

    private function buildShortSafeLabelSerial(int $unitId): string
    {
        return 'P' . $unitId . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
    }

    /**
     * Fetch the real 8-character Snapp warehouse barcode + snapp_title + inventory_product_id
     * matching snapp_warehouse_tab.php / snapp_action.php (case get_normal_labels).
     */
    private function resolveRealSnappWarehouseBarcode(string $vendorCode, string $sku, string $orderNumber = ''): ?array
    {
        $vendorCode = trim($vendorCode);
        $sku = trim($sku);
        if ($vendorCode === '' || $sku === '' || OmsDb::isSandbox($this->db)) {
            return null;
        }
        $cfgPath = __DIR__ . '/../../../pachin_ui/snapp_config.json';
        if (!is_file($cfgPath)) {
            return null;
        }
        $fullCfg = json_decode((string) file_get_contents($cfgPath), true);
        if (!is_array($fullCfg['panels'] ?? null)) {
            return null;
        }
        $panel = null;
        foreach ($fullCfg['panels'] as $p) {
            $pc = trim((string) ($p['vendor_id'] ?? $p['seller_code'] ?? ''));
            if (strcasecmp($pc, $vendorCode) === 0) {
                $panel = $p;
                break;
            }
        }
        if (!$panel || empty($panel['token'])) {
            return null;
        }
        $token = trim((string) $panel['token']);
        $ua = trim((string) ($panel['api_user_agent'] ?? 'SnappShop-Automation/2.5'));
        $base = 'https://apix.snappshop.ir/automation/v1';

        $httpGet = static function (string $url) use ($token, $ua): ?array {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $token, 'User-Agent: ' . $ua],
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_TIMEOUT => 8,
            ]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code >= 200 && $code < 300 && is_string($body)) {
                $j = json_decode($body, true);
                return is_array($j) ? $j : null;
            }
            return null;
        };

        $list = $httpGet("{$base}/vendors/{$vendorCode}/orders/normal?query=" . rawurlencode($sku) . "&page=1&per_page=20");
        $rows = is_array($list['data'] ?? null) ? $list['data'] : [];
        foreach ($rows as $row) {
            $inv = is_array($row['vendor_inventory'] ?? null) ? $row['vendor_inventory'] : [];
            $rowSku = trim((string) ($inv['sku'] ?? $row['sku'] ?? ''));
            if (strcasecmp($rowSku, $sku) !== 0) {
                continue;
            }
            $invProdId = trim((string) ($row['inventory_product_id'] ?? $inv['id'] ?? ''));
            if ($invProdId === '') {
                continue;
            }
            $lblRes = $httpGet("{$base}/vendors/{$vendorCode}/orders/normal/" . rawurlencode($invProdId) . "?page=1&per_page=100");
            $labels = is_array($lblRes['data']['labels'] ?? null) ? array_values(array_filter(array_map('trim', $lblRes['data']['labels']))) : [];
            if (empty($labels)) {
                continue;
            }
            // Prefer an unused active label not already assigned in oms_units
            $chosen = null;
            foreach ($labels as $cand) {
                $chk = $this->db->prepare("SELECT 1 FROM oms_units WHERE active_label_serial = :s LIMIT 1");
                $chk->execute([':s' => $cand]);
                if (!$chk->fetchColumn()) {
                    $chosen = $cand;
                    break;
                }
            }
            $chosen = $chosen ?? $labels[0];
            return [
                'barcode' => $chosen,
                'inventory_product_id' => $invProdId,
                'snapp_title' => trim((string) ($inv['title'] ?? '')),
                'pickup_time' => date('Y-m-d'),
            ];
        }
        return null;
    }

    public function listSalesChannels(bool $activeOnly = false): array
    {
        $sql = "SELECT * FROM oms_sales_channels " . ($activeOnly ? "WHERE is_active = 1 " : "") . "ORDER BY sort_order ASC, code ASC";
        return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function saveSalesChannel(array $input, array $actor = []): array
    {
        $code = strtoupper(trim((string) ($input['code'] ?? '')));
        $name = trim((string) ($input['name'] ?? ''));
        $type = strtoupper(trim((string) ($input['channel_type'] ?? 'OTHER')));
        $isActive = array_key_exists('is_active', $input) ? (!empty($input['is_active']) ? 1 : 0) : 1;
        $requiresSnappSync = !empty($input['requires_snapp_sync']) ? 1 : 0;
        $defaultPrintReceipt = array_key_exists('default_print_receipt', $input) ? (!empty($input['default_print_receipt']) ? 1 : 0) : 1;
        $sortOrder = isset($input['sort_order']) ? (int) $input['sort_order'] : 100;

        if (!preg_match('/^[A-Z0-9_]{2,40}$/', $code)) {
            throw new OmsValidationException('کد کانال فروش باید ۲ تا ۴۰ کاراکتر انگلیسی بزرگ، عدد یا _ باشد (مثال: DIGIKALA).');
        }
        if ($name === '') {
            throw new OmsValidationException('نام فارسی کانال فروش الزامی است.');
        }
        if (!in_array($type, ['MARKETPLACE', 'WEBSITE', 'IN_STORE', 'OTHER'], true)) {
            $type = 'OTHER';
        }

        $this->db->prepare(
            "INSERT INTO oms_sales_channels
                (code, name, channel_type, is_active, requires_snapp_sync, default_print_receipt, sort_order)
             VALUES
                (:code, :name, :ctype, :active, :snapp, :print, :sort)
             ON DUPLICATE KEY UPDATE
                name = VALUES(name),
                channel_type = VALUES(channel_type),
                is_active = VALUES(is_active),
                requires_snapp_sync = VALUES(requires_snapp_sync),
                default_print_receipt = VALUES(default_print_receipt),
                sort_order = VALUES(sort_order)"
        )->execute([
            ':code' => $code,
            ':name' => $name,
            ':ctype' => $type,
            ':active' => $isActive,
            ':snapp' => $requiresSnappSync,
            ':print' => $defaultPrintReceipt,
            ':sort' => $sortOrder,
        ]);

        $st = $this->db->prepare("SELECT * FROM oms_sales_channels WHERE code = :c LIMIT 1");
        $st->execute([':c' => $code]);
        return ['channel' => $st->fetch(PDO::FETCH_ASSOC)];
    }

    public function createManualChannelOrder(array $params): array
    {
        $hubSettings = $this->getHubSettings();
        $channelCode = strtoupper(trim((string) ($params['channel_code'] ?? '')));
        $extOrderNum = ProductVariantRepository::normalizeDigits(trim((string) ($params['external_order_number'] ?? ($params['order_number'] ?? ''))));
        $customerName = trim((string) ($params['customer_name'] ?? ''));
        $customerMobile = $this->normalizeAndValidateMobile($params['customer_mobile'] ?? '', !empty($hubSettings['require_mobile_manual_order']));
        $customerNeighborhood = trim((string) ($params['customer_neighborhood'] ?? $params['address_area'] ?? ''));
        if (!empty($hubSettings['require_neighborhood_manual_order']) && $customerNeighborhood === '') {
            throw new OmsValidationException('ثبت منطقه / محله در ثبت سفارش چندکاناله طبق تنظیمات سیستم الزامی است.');
        }
        $purchaseMethod = strtoupper(trim((string) ($params['purchase_method'] ?? 'ONLINE')));
        if (!in_array($purchaseMethod, ['ONLINE', 'IN_STORE'], true)) {
            $purchaseMethod = 'ONLINE';
        }
        $defaultSourceLocationId = isset($params['source_location_id']) && (int) $params['source_location_id'] > 0
            ? (int) $params['source_location_id']
            : null;
        $headerNote = trim((string) ($params['header_note'] ?? ''));
        $items = isset($params['items']) && is_array($params['items']) ? $params['items'] : [];
        $skipPrintQueue = !empty($params['skip_print_queue']) || OmsDb::isSandbox($this->db);
        $actorInfo = $this->resolveActorInfo(isset($params['actor_id']) ? (int) $params['actor_id'] : null, $params['actor_username'] ?? null);

        if ($channelCode === '' || empty($items)) {
            throw new OmsValidationException('کانال فروش و حداقل یک ردیف کالا الزامی است.');
        }

        $chStmt = $this->db->prepare("SELECT * FROM oms_sales_channels WHERE code = :c AND is_active = 1 LIMIT 1");
        $chStmt->execute([':c' => $channelCode]);
        $channel = $chStmt->fetch(PDO::FETCH_ASSOC);
        if (!$channel) {
            throw new OmsValidationException("کانال فروش «{$channelCode}» یافت نشد یا غیرفعال است.");
        }

        $printReceipt = array_key_exists('print_receipt', $params)
            ? (bool) $params['print_receipt']
            : ((int) $channel['default_print_receipt'] === 1);

        if ($extOrderNum === '') {
            $extOrderNum = $channelCode . '-' . date('ymdHis') . '-' . strtoupper(bin2hex(random_bytes(2)));
        }

        $enumChannel = ($channel['channel_type'] === 'WEBSITE') ? 'WOO' : ($channelCode === 'SNAPP' ? 'SNAPP' : 'POS');
        $commPct = (float) ($this->db->query(
            "SELECT setting_value FROM system_settings WHERE setting_key = 'berelian_pezhvak_commission_percent' LIMIT 1"
        )->fetchColumn() ?: 14);
        $feeRate = round($commPct / 100.0, 4);

        $txResult = OmsDb::transactional($this->db, function () use (
            $channel,
            $channelCode,
            $enumChannel,
            $extOrderNum,
            $customerName,
            $customerMobile,
            $customerNeighborhood,
            $purchaseMethod,
            $defaultSourceLocationId,
            $headerNote,
            $items,
            $actorInfo,
            $feeRate
        ): array {
            $dupStmt = $this->db->prepare(
                "SELECT id FROM oms_manual_orders WHERE channel_code = :cc AND order_number = :onum LIMIT 1"
            );
            $dupStmt->execute([':cc' => $channelCode, ':onum' => $extOrderNum]);
            if ($dupStmt->fetchColumn()) {
                throw new OmsDomainException("سفارش #{$extOrderNum} در کانال {$channel['name']} قبلاً ثبت شده است.", 409, 'DUPLICATE_MANUAL_ORDER');
            }

            $deliveredAt = date('Y-m-d H:i:s');
            $hasNeighborhoodCol = $this->columnExists('oms_manual_orders', 'customer_neighborhood');
            if ($hasNeighborhoodCol) {
                $insOrder = $this->db->prepare(
                    "INSERT INTO oms_manual_orders
                        (order_number, channel_code, external_order_number, customer_name, customer_mobile, customer_neighborhood,
                         purchase_method, header_note, delivered_at, status, actor_user_id, actor_username)
                     VALUES
                        (:onum, :cc, :ext, :cname, :mob, :nb, :pm, :hnote, :dat, 'PACKED', :auid, :auname)"
                );
                $insOrder->execute([
                    ':onum' => $extOrderNum,
                    ':cc' => $channelCode,
                    ':ext' => $extOrderNum,
                    ':cname' => $customerName !== '' ? $customerName : null,
                    ':mob' => $customerMobile !== '' ? $customerMobile : null,
                    ':nb' => $customerNeighborhood !== '' ? $customerNeighborhood : null,
                    ':pm' => $purchaseMethod,
                    ':hnote' => $headerNote !== '' ? $headerNote : null,
                    ':dat' => $deliveredAt,
                    ':auid' => $actorInfo['id'],
                    ':auname' => $actorInfo['username'],
                ]);
            } else {
                $insOrder = $this->db->prepare(
                    "INSERT INTO oms_manual_orders
                        (order_number, channel_code, external_order_number, customer_name, customer_mobile,
                         purchase_method, header_note, status, actor_user_id, actor_username)
                     VALUES
                        (:onum, :cc, :ext, :cname, :mob, :pm, :hnote, 'PACKED', :auid, :auname)"
                );
                $insOrder->execute([
                    ':onum' => $extOrderNum,
                    ':cc' => $channelCode,
                    ':ext' => $extOrderNum,
                    ':cname' => $customerName !== '' ? $customerName : null,
                    ':mob' => $customerMobile !== '' ? $customerMobile : null,
                    ':pm' => $purchaseMethod,
                    ':hnote' => $headerNote !== '' ? $headerNote : null,
                    ':auid' => $actorInfo['id'],
                    ':auname' => $actorInfo['username'],
                ]);
            }
            $manualOrderId = (int) $this->db->lastInsertId();

            $createdUnits = [];
            $receiptItems = [];
            $touchedSkus = [];
            $lineIndex = 1;
            $totalOrderPrice = 0;
            $hasUnitCrmCols = $this->columnExists('oms_units', 'customer_mobile');

            foreach ($items as $rawItem) {
                $barcodeOrSku = trim((string) ($rawItem['sku'] ?? ($rawItem['barcode'] ?? '')));
                $qty = max(1, (int) ($rawItem['qty'] ?? ($rawItem['quantity'] ?? 1)));
                $itemNote = isset($rawItem['item_note']) ? mb_substr(trim((string) $rawItem['item_note']), 0, 250, 'UTF-8') : null;
                if ($barcodeOrSku === '') {
                    throw new OmsValidationException('کد یا بارکد کالا در ردیف سفارش خالی است.');
                }
                $variant = $this->resolveBarcodeToVariant($barcodeOrSku);
                $sku = (string) $variant['sku'];
                $purchasePrice = (float) ($variant['purchase_price'] ?? 0);
                $unitPrice = isset($rawItem['unit_price']) && $rawItem['unit_price'] !== ''
                    ? (float) $rawItem['unit_price']
                    : (float) ($variant['base_selling_price'] ?? $purchasePrice);

                $receiptItems[] = [
                    'sku' => $sku,
                    'product_name' => $variant['full_name'],
                    'color_name' => $variant['color_name'] ?? '',
                    'size' => $variant['size'] ?? '',
                    'quantity' => $qty,
                ];
                $totalOrderPrice += (int) round($unitPrice * $qty);

                $lineSourceLocationId = isset($rawItem['source_location_id']) && (int) $rawItem['source_location_id'] > 0
                    ? (int) $rawItem['source_location_id']
                    : $defaultSourceLocationId;
                for ($u = 0; $u < $qty; $u++) {
                    $sourceLoc = $this->resolveSourceLocationForSku($sku, null, $lineSourceLocationId);
                    $locId = (int) $sourceLoc['id'];
                    $legacyWhId = $this->locationService->getById($locId)['legacy_warehouse_id'] ?? 1;

                    $this->bootstrapBalanceFromLegacyIfUnseeded($sku, $locId, (int) $legacyWhId, $actorInfo['id']);
                    OmsDb::lockSkusAndBalances($this->db, [$sku], [$locId]);

                    if ($hasUnitCrmCols) {
                        $insUnit = $this->db->prepare(
                            "INSERT INTO oms_units
                                (channel, channel_code, vendor_id, order_number, manual_order_id, customer_name, customer_mobile, customer_neighborhood,
                                 purchase_method, ordered_sku, shipped_sku, source_location_id, current_location_id, state, condition_status, unit_cost, delivered_at)
                             VALUES
                                (:ch, :cc, NULL, :onum, :moid, :cname, :cmob, :cnb, :pm,
                                 :sku, :sku2, :sloc, :cloc, 'PICKED_AND_PACKED', 'SALABLE', :ucost, :dat)"
                        );
                        $insUnit->execute([
                            ':ch' => $enumChannel,
                            ':cc' => $channelCode,
                            ':onum' => $extOrderNum,
                            ':moid' => $manualOrderId,
                            ':cname' => $customerName !== '' ? $customerName : null,
                            ':cmob' => $customerMobile !== '' ? $customerMobile : null,
                            ':cnb' => $customerNeighborhood !== '' ? $customerNeighborhood : null,
                            ':pm' => $purchaseMethod,
                            ':sku' => $sku,
                            ':sku2' => $sku,
                            ':sloc' => $locId,
                            ':cloc' => $locId,
                            ':ucost' => round($purchasePrice, 0),
                            ':dat' => $deliveredAt,
                        ]);
                    } else {
                        $insUnit = $this->db->prepare(
                            "INSERT INTO oms_units
                                (channel, channel_code, vendor_id, order_number, manual_order_id, customer_name, purchase_method,
                                 ordered_sku, shipped_sku, source_location_id, current_location_id, state, condition_status, unit_cost)
                             VALUES
                                (:ch, :cc, NULL, :onum, :moid, :cname, :pm,
                                 :sku, :sku2, :sloc, :cloc, 'PICKED_AND_PACKED', 'SALABLE', :ucost)"
                        );
                        $insUnit->execute([
                            ':ch' => $enumChannel,
                            ':cc' => $channelCode,
                            ':onum' => $extOrderNum,
                            ':moid' => $manualOrderId,
                            ':cname' => $customerName !== '' ? $customerName : null,
                            ':pm' => $purchaseMethod,
                            ':sku' => $sku,
                            ':sku2' => $sku,
                            ':sloc' => $locId,
                            ':cloc' => $locId,
                            ':ucost' => round($purchasePrice, 0),
                        ]);
                    }
                    $unitId = (int) $this->db->lastInsertId();

                    $mov = $this->ledgerService->move(
                        $sku,
                        $locId,
                        null,
                        1,
                        'SALE_PICK',
                        "manual_ord:{$manualOrderId}:u{$unitId}",
                        $unitId,
                        null,
                        'MANUAL_CHANNEL_ORDER',
                        $extOrderNum,
                        $actorInfo['id'],
                        "سفارش {$channel['name']} #{$extOrderNum}" . ($customerName ? " ({$customerName})" : ''),
                        'PACHIN',
                        false
                    );
                    $this->db->prepare(
                        "UPDATE oms_stock_movements SET actor_user_id = :auid, actor_username = :auname WHERE id = :mid"
                    )->execute([':auid' => $actorInfo['id'], ':auname' => $actorInfo['username'], ':mid' => (int) $mov['id']]);

                    $this->applyLegacyInventoryDelta($sku, (int) $legacyWhId, -1, 'MANUAL_CHANNEL_ORDER', $extOrderNum, "ثبت سفارش {$channel['name']}");
                    $this->createPezhvakPayableIfW2($sourceLoc, $unitId, $sku, $purchasePrice, $feeRate);

                    $this->db->prepare(
                        "INSERT INTO oms_manual_order_items
                            (manual_order_id, unit_id, line_index, ordered_sku, shipped_sku, qty, unit_price, purchase_price, item_note, status)
                         VALUES
                            (:moid, :uid, :lidx, :osku, :ssku, 1, :up, :pp, :note, 'ACTIVE')"
                    )->execute([
                        ':moid' => $manualOrderId,
                        ':uid' => $unitId,
                        ':lidx' => $lineIndex++,
                        ':osku' => $sku,
                        ':ssku' => $sku,
                        ':up' => round($unitPrice, 0),
                        ':pp' => round($purchasePrice, 0),
                        ':note' => $itemNote,
                    ]);

                    $this->db->prepare(
                        "INSERT INTO oms_unit_state_logs
                            (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_user_id, actor_username, actor_source, note)
                         VALUES
                            (:uid, NULL, 'PICKED_AND_PACKED', 'BARCODE_SCAN', :ref, :aid, :auid, :auname, 'PACHIN', :note)"
                    )->execute([
                        ':uid' => $unitId,
                        ':ref' => "MANUAL:{$channelCode}:{$extOrderNum}",
                        ':aid' => $actorInfo['id'],
                        ':auid' => $actorInfo['id'],
                        ':auname' => $actorInfo['username'],
                        ':note' => "ثبت سفارش {$channel['name']} از {$sourceLoc['code']}",
                    ]);

                    if ($purchaseMethod === 'ONLINE') {
                        $this->stagingService->recordStagingIn([
                            'unit_id'            => $unitId,
                            'sku'                => $sku,
                            'flow_type'          => 'MANUAL',
                            'source_location_id' => $locId,
                            'order_number'       => $extOrderNum,
                            'actor_id'           => $actorInfo['id'],
                            'actor_username'     => $actorInfo['username'],
                            'note'               => "کنارگذاری سفارش {$channel['name']} جهت ارسال",
                            'idempotency_key'    => "stg_in:u{$unitId}:manual",
                        ]);
                    }

                    $createdUnits[] = $this->lifecycleService->getUnit($unitId);
                    $touchedSkus[$sku] = true;
                }
            }

            foreach (array_keys($touchedSkus) as $sku) {
                $this->outboxService->syncSkuPushTargets($sku, true, OutboxService::PRIORITY_HIGH);
            }

            if ($this->tableExists('crm_customers') && $this->tableExists('crm_orders')) {
                try {
                    $this->ensureCrmLoaded();
                    $summaryParts = array_map(static fn($ri) => ($ri['product_name'] ?? $ri['sku']) . ' (' . $ri['quantity'] . ' عدد)', $receiptItems);
                    crm_record_order(
                        $this->mapOmsChannelToCrm($channelCode),
                        $extOrderNum,
                        [
                            'phone' => $customerMobile,
                            'full_name' => $customerName !== '' ? $customerName : 'مشتری ' . $channel['name'],
                            'address_area' => $customerNeighborhood,
                        ],
                        [
                            'total_price' => $totalOrderPrice,
                            'shipping_method' => $purchaseMethod === 'IN_STORE' ? 'تحویل حضوری' : $channel['name'],
                            'destination_address' => $customerNeighborhood,
                            'items_summary' => implode(' | ', $summaryParts),
                            'status' => 'completed',
                            'created_at' => $deliveredAt,
                        ],
                        [
                            'delivered_at' => $deliveredAt,
                            'purchase_method' => $purchaseMethod,
                            'manual_order_id' => $manualOrderId,
                            'header_note' => $headerNote,
                        ],
                        $this->db
                    );
                } catch (Throwable $ignore) {
                }
            }

            $ordStmt = $this->db->prepare("SELECT * FROM oms_manual_orders WHERE id = :id LIMIT 1");
            $ordStmt->execute([':id' => $manualOrderId]);
            return [
                'manual_order' => $ordStmt->fetch(PDO::FETCH_ASSOC),
                'units' => $createdUnits,
                'receipt_items' => $receiptItems,
                'delivered_at' => $deliveredAt,
            ];
        });

        $printPayload = null;
        if ($printReceipt && !empty($txResult['units'])) {
            $printPayload = $this->enqueueStation2InitialLabelsAndReceipt([
                'order_number' => $extOrderNum,
                'unit_id' => (int) $txResult['units'][0]['id'],
                'skip_print_queue' => $skipPrintQueue,
                'is_manual' => 1,
            ]);
        }

        return [
            'manual_order' => $txResult['manual_order'],
            'units' => $txResult['units'],
            'print_queue_id' => $printPayload['receipt_print_queue_id'] ?? null,
            'label_print_queue_ids' => $printPayload['label_print_queue_ids'] ?? [],
            'print_mode' => $printPayload['print_mode'] ?? ($hubSettings['unit_barcode_print_mode'] ?? 'WAREHOUSE_LABEL'),
            'unit_labels' => $printPayload['unit_labels'] ?? [],
            'receipt_payload' => $printPayload['receipt_payload'] ?? [
                'order_id' => $extOrderNum,
                'channel_name' => $channel['name'],
                'snapp_order_number' => $extOrderNum,
                'buyer_name' => $customerName !== '' ? $customerName : $channel['name'],
                'delivery_type' => $purchaseMethod === 'IN_STORE' ? 'IN_STORE' : 'REGULAR',
                'is_express' => false,
                'order_date' => $txResult['delivered_at'],
                'items' => $txResult['receipt_items'],
            ],
        ];
    }

    public function listRecentOrdersForReturns(array $filters = []): array
    {
        $q = ProductVariantRepository::normalizeDigits(trim((string) ($filters['q'] ?? '')));
        $channelCode = strtoupper(trim((string) ($filters['channel_code'] ?? '')));
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 40)));

        $where = ["u.state IN ('PICKED_AND_PACKED','HANDOVER_PENDING_VERIFICATION','IN_TRANSIT_TO_SNAPP','WITH_COURIER','AT_FBS','DELIVERED','RETURN_REQUESTED','RETURN_IN_TRANSIT','RETURNED_TO_SNAPP','SNAPP_UNEXPLAINED','RESERVED')"];
        $params = [];
        if ($channelCode !== '') {
            $where[] = "COALESCE(u.channel_code, u.channel) = :cc";
            $params[':cc'] = $channelCode;
        }
        if ($q !== '') {
            $where[] = "(u.order_number LIKE :q1 OR u.customer_name LIKE :q2 OR mo.customer_mobile LIKE :q3 OR u.ordered_sku LIKE :q4 OR u.shipped_sku LIKE :q5 OR u.label_serial LIKE :q6)";
            $like = '%' . $q . '%';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
            $params[':q5'] = $like;
            $params[':q6'] = $like;
        }

        $hasUnitExtCols = $this->columnExists('oms_units', 'customer_mobile');
        $extSelect = $hasUnitExtCols
            ? ", COALESCE(NULLIF(u.customer_mobile,''), mo.customer_mobile) AS customer_mobile,
                 COALESCE(NULLIF(u.customer_neighborhood,''), mo.customer_neighborhood) AS customer_neighborhood,
                 u.return_previous_state, u.return_tracking_code, u.return_shipping_method,
                 COALESCE(u.delivered_at, mo.delivered_at, u.handed_over_at) AS delivered_at"
            : ", mo.customer_mobile, NULL AS customer_neighborhood, NULL AS return_previous_state, NULL AS return_tracking_code, NULL AS return_shipping_method, u.handed_over_at AS delivered_at";

        $whereSql = implode(' AND ', $where);
        $sql = "
            SELECT u.id AS unit_id, u.channel, u.channel_code, u.vendor_id, u.order_number, u.manual_order_id,
                   u.customer_name, u.purchase_method, u.ordered_sku, u.shipped_sku, u.substitution_type,
                   u.state, u.label_serial, u.source_location_id, u.updated_at, u.created_at {$extSelect},
                   COALESCE(ch.name, v.label, u.channel_code, u.channel) AS channel_label,
                   oi.shipping_type,
                   mo.external_order_number, mo.actor_username AS order_actor_username,
                   pv_ord.full_name AS ordered_name, pv_ord.size AS ordered_size,
                   pv_ship.full_name AS shipped_name, pv_ship.size AS shipped_size,
                   l_src.code AS source_location_code,
                   (SELECT COALESCE(sl.actor_username, usr.username)
                    FROM oms_unit_state_logs sl
                    LEFT JOIN users usr ON usr.id = sl.actor_id
                    WHERE sl.unit_id = u.id
                    ORDER BY sl.id DESC LIMIT 1) AS last_actor_username,
                   COALESCE(
                       (SELECT pi.image_url FROM product_images pi WHERE pi.sku = COALESCE(u.shipped_sku, u.ordered_sku) ORDER BY pi.sort_order ASC, pi.id ASC LIMIT 1),
                       (SELECT pi2.image_url FROM product_images pi2 INNER JOIN product_variants pv2 ON pv2.sku = pi2.sku
                        WHERE pv2.product_id = pv_ord.product_id AND (pv2.color_id <=> pv_ord.color_id)
                        ORDER BY pi2.sort_order ASC, pi2.id ASC LIMIT 1)
                   ) AS image_url
            FROM oms_units u
            LEFT JOIN oms_vendors v ON v.id = u.vendor_id
            LEFT JOIN oms_sales_channels ch ON ch.code = COALESCE(u.channel_code, u.channel)
            LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
            LEFT JOIN oms_manual_orders mo ON mo.id = u.manual_order_id
            LEFT JOIN product_variants pv_ord ON pv_ord.sku = u.ordered_sku
            LEFT JOIN product_variants pv_ship ON pv_ship.sku = u.shipped_sku
            LEFT JOIN oms_locations l_src ON l_src.id = u.source_location_id
            WHERE {$whereSql}
            ORDER BY u.id DESC
            LIMIT {$limit}
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return ['items' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
    }

    public function processMultiChannelReturnOrExchange(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        $actionType = strtoupper(trim((string) ($params['action_type'] ?? 'RETURN')));
        $condition = strtoupper(trim((string) ($params['condition'] ?? 'SALABLE')));
        $exchangeBarcode = trim((string) ($params['exchange_barcode'] ?? ($params['exchange_sku'] ?? '')));
        $substitutionType = strtoupper(trim((string) ($params['substitution_type'] ?? 'AGREED')));
        $agreedPezhvakReturn = !empty($params['agreed_pezhvak_return']);
        $refundPezhvakFee = !empty($params['refund_pezhvak_fee']);
        $isManager = !empty($params['is_manager']);
        $note = trim((string) ($params['note'] ?? ''));
        $actorInfo = $this->resolveActorInfo(isset($params['actor_id']) ? (int) $params['actor_id'] : null, $params['actor_username'] ?? null);
        $actorId = $actorInfo['id'];

        if ($unitId <= 0 || !in_array($actionType, ['RETURN', 'EXCHANGE', 'CANCEL'], true)) {
            throw new OmsValidationException('unit_id و action_type معتبر (RETURN / EXCHANGE / CANCEL) الزامی است.');
        }
        if (!in_array($condition, ['SALABLE', 'DAMAGED', 'QUARANTINE'], true)) {
            $condition = 'SALABLE';
        }
        if ($actionType === 'EXCHANGE' && $exchangeBarcode === '') {
            throw new OmsValidationException('برای تعویض کالا، انتخاب یا اسکن SKU جایگزین الزامی است.');
        }

        return OmsDb::transactional($this->db, function () use (
            $unitId,
            $actionType,
            $condition,
            $exchangeBarcode,
            $substitutionType,
            $agreedPezhvakReturn,
            $refundPezhvakFee,
            $isManager,
            $note,
            $actorInfo,
            $actorId
        ): array {
            $uStmt = $this->db->prepare("SELECT * FROM oms_units WHERE id = :id FOR UPDATE");
            $uStmt->execute([':id' => $unitId]);
            $unit = $uStmt->fetch(PDO::FETCH_ASSOC);
            if (!$unit) {
                throw new OmsNotFoundException("واحد سفارشی #{$unitId} یافت نشد.");
            }

            if ($unit['state'] === 'RESERVED' && $actionType === 'CANCEL') {
                $cancelRes = $this->lifecycleService->cancelUnit(
                    $unitId,
                    "mc_cancel:{$unitId}:" . bin2hex(random_bytes(3)),
                    $actorId,
                    $note ?: 'لغو سفارش پیش از بسته‌بندی',
                    'PACHIN'
                );
                $this->stampUnitActorAudit($unitId, $actorInfo);
                if (!empty($unit['manual_order_id'])) {
                    $this->db->prepare("UPDATE oms_manual_order_items SET status = 'CANCELLED' WHERE unit_id = :uid")->execute([':uid' => $unitId]);
                    $this->db->prepare("UPDATE oms_manual_orders SET status = 'CANCELLED' WHERE id = :mid")->execute([':mid' => (int) $unit['manual_order_id']]);
                }
                return ['action' => 'CANCEL', 'unit' => $cancelRes['unit']];
            }

            $oldSku = (string) ($unit['shipped_sku'] ?: $unit['ordered_sku']);
            $destLocationIdParam = isset($params['destination_location_id']) && (int) $params['destination_location_id'] > 0
                ? (int) $params['destination_location_id']
                : null;
            $destLocationCodeParam = isset($params['destination_location_code']) && trim((string) $params['destination_location_code']) !== ''
                ? trim((string) $params['destination_location_code'])
                : null;

            $wasPreHandoverInStaging = !empty($unit['staging_location_id'])
                && empty($unit['handed_over_at'])
                && in_array($unit['state'], ['PICKED_AND_PACKED', 'HANDOVER_PENDING_VERIFICATION'], true);
            if ($condition === 'DAMAGED') {
                $destLoc = $this->locationService->getByCode(OmsLocationService::CODE_W1_DAMAGED);
            } elseif ($condition === 'QUARANTINE') {
                $destLoc = $this->locationService->getByCode(OmsLocationService::CODE_W1_QC);
            } else {
                if ($destLocationIdParam !== null) {
                    $destLoc = $this->locationService->getById($destLocationIdParam);
                } elseif ($destLocationCodeParam !== null) {
                    $destLoc = $this->locationService->getByCode($destLocationCodeParam);
                } elseif ($wasPreHandoverInStaging && !empty($unit['source_location_id'])) {
                    $destLoc = $this->locationService->getById((int) $unit['source_location_id']);
                } else {
                    $destLoc = $this->locationService->getTopPrioritySellableLocation();
                }
                if (!$destLoc || (int) ($destLoc['is_sellable_online'] ?? 0) !== 1 || !empty($destLoc['is_out_of_orbit']) || !empty($destLoc['is_staging']) || (isset($destLoc['is_sellable']) && (int) $destLoc['is_sellable'] !== 1)) {
                    throw new OmsValidationException('انبار مقصد برای کالای سالم نامعتبر یا خارج از مدار است.');
                }
            }
            $destLocId = (int) $destLoc['id'];
            $destLegacyWhId = (int) ($destLoc['legacy_warehouse_id'] ?? 1);

            $touchedSkus = [$oldSku];

            if ($actionType === 'EXCHANGE') {
                $exchangeVariant = $this->resolveBarcodeToVariant($exchangeBarcode);
                $newSku = (string) $exchangeVariant['sku'];
                if ($newSku === $oldSku) {
                    throw new OmsValidationException('کالای جایگزین نمی‌تواند با کالای برگشتی یکسان باشد.');
                }
                $exchangeSourceLocId = isset($params['exchange_source_location_id']) && (int) $params['exchange_source_location_id'] > 0
                    ? (int) $params['exchange_source_location_id']
                    : null;
                $newLoc = $this->resolveSourceLocationForSku($newSku, null, $exchangeSourceLocId);
                $newLocId = (int) $newLoc['id'];
                $newLegacyWhId = $this->locationService->getById($newLocId)['legacy_warehouse_id'] ?? 1;

                $this->bootstrapBalanceFromLegacyIfUnseeded($oldSku, $destLocId, (int) ($destLoc['legacy_warehouse_id'] ?? 1), $actorId);
                $this->bootstrapBalanceFromLegacyIfUnseeded($newSku, $newLocId, (int) $newLegacyWhId, $actorId);
                OmsDb::lockSkusAndBalances($this->db, [$oldSku, $newSku], [$destLocId, $newLocId]);

                $groupId = 'MC_EXCH_' . $unitId . '_' . bin2hex(random_bytes(3));
                $mIn = $this->ledgerService->move(
                    $oldSku,
                    null,
                    $destLocId,
                    1,
                    $condition === 'SALABLE' ? 'RETURN_RECEIVED_W1' : ($condition === 'DAMAGED' ? 'RETURN_RECEIVED_DAMAGED' : 'RETURN_RECEIVED_QC'),
                    "mc_exch_in:{$groupId}",
                    $unitId,
                    $groupId,
                    'MULTI_CHANNEL_EXCHANGE',
                    $unit['order_number'] ?: (string) $unitId,
                    $actorId,
                    $note ?: "تعویض: برگشت {$oldSku}",
                    'PACHIN',
                    false
                );
                $mOut = $this->ledgerService->move(
                    $newSku,
                    $newLocId,
                    null,
                    1,
                    'SUBSTITUTE_PICK',
                    "mc_exch_out:{$groupId}",
                    $unitId,
                    $groupId,
                    'MULTI_CHANNEL_EXCHANGE',
                    $unit['order_number'] ?: (string) $unitId,
                    $actorId,
                    $note ?: "تعویض: ارسال {$newSku}",
                    'PACHIN',
                    false
                );

                foreach ([$mIn, $mOut] as $mv) {
                    $this->db->prepare("UPDATE oms_stock_movements SET actor_user_id = :auid, actor_username = :auname WHERE id = :mid")
                        ->execute([':auid' => $actorInfo['id'], ':auname' => $actorInfo['username'], ':mid' => (int) $mv['id']]);
                }

                if ($condition === 'SALABLE') {
                    $this->applyLegacyInventoryDelta($oldSku, $destLegacyWhId, +1, 'MULTI_CHANNEL_EXCHANGE', (string) ($unit['order_number'] ?: $unitId), "برگشت تعویض");
                }
                $this->applyLegacyInventoryDelta($newSku, (int) $newLegacyWhId, -1, 'MULTI_CHANNEL_EXCHANGE', (string) ($unit['order_number'] ?: $unitId), "ارسال جایگزین تعویض");
                $commPct = (float) ($this->db->query(
                    "SELECT setting_value FROM system_settings WHERE setting_key = 'berelian_pezhvak_commission_percent' LIMIT 1"
                )->fetchColumn() ?: 14);
                $this->createPezhvakPayableIfW2($newLoc, $unitId, $newSku, (float) ($exchangeVariant['purchase_price'] ?? 0), round($commPct / 100.0, 4));

                if (!in_array($substitutionType, ['AGREED', 'STOCKOUT'], true)) {
                    $substitutionType = 'AGREED';
                }
                $subNote = mb_substr($note ?: "تعویض چندکاناله: {$oldSku} -> {$newSku}", 0, 250, 'UTF-8');

                $this->db->prepare(
                    "UPDATE oms_units
                     SET shipped_sku = :ssku,
                         substitution_type = :stype,
                         substitution_note = :snote,
                         source_location_id = :sloc,
                         current_location_id = :cloc
                     WHERE id = :uid"
                )->execute([
                    ':ssku' => $newSku,
                    ':stype' => $substitutionType,
                    ':snote' => $subNote,
                    ':sloc' => $newLocId,
                    ':cloc' => $newLocId,
                    ':uid' => $unitId,
                ]);

                if (!empty($unit['staging_location_id'])) {
                    $prevStgLocId = (int) $unit['staging_location_id'];
                    $stgFlow = !empty($unit['manual_order_id']) ? 'MANUAL' : 'EXPRESS';
                    $prevBerelianBatchId = !empty($unit['berelian_batch_id']) ? (int) $unit['berelian_batch_id'] : null;
                    $this->stagingService->recordStagingOut([
                        'unit_id'                    => $unitId,
                        'movement_type'              => StagingWarehouseService::MOVEMENT_RETURN_SUB,
                        'flow_type'                  => $stgFlow,
                        'sku'                        => $oldSku,
                        'source_location_id'         => $destLocId,
                        'order_number'               => $unit['order_number'] ?? null,
                        'actor_id'                   => $actorInfo['id'],
                        'actor_username'             => $actorInfo['username'],
                        'note'                       => "برگشت از کنارگذاری بابت تعویض ({$oldSku} -> {$newSku})",
                        'idempotency_key'            => "stg_exch_out:{$groupId}",
                        'reversed_berelian_batch_id' => $prevBerelianBatchId,
                    ]);
                    if ($prevBerelianBatchId !== null) {
                        $this->db->prepare("UPDATE oms_units SET berelian_batch_id = NULL WHERE id = :uid")->execute([':uid' => $unitId]);
                    }
                    $this->stagingService->recordStagingIn([
                        'unit_id'             => $unitId,
                        'staging_location_id' => $prevStgLocId,
                        'sku'                 => $newSku,
                        'flow_type'           => $stgFlow,
                        'source_location_id'  => $newLocId,
                        'order_number'        => $unit['order_number'] ?? null,
                        'actor_id'            => $actorInfo['id'],
                        'actor_username'      => $actorInfo['username'],
                        'allow_restage'       => true,
                        'note'                => "ورود کالای جایگزین تعویض به کنارگذاری ({$newSku})",
                        'idempotency_key'     => "stg_exch_in:{$groupId}",
                    ]);
                }

                if (!empty($unit['manual_order_id'])) {
                    $this->db->prepare(
                        "UPDATE oms_manual_order_items SET shipped_sku = :ssku, status = 'EXCHANGED' WHERE unit_id = :uid"
                    )->execute([':ssku' => $newSku, ':uid' => $unitId]);
                }

                $this->db->prepare(
                    "INSERT INTO oms_unit_state_logs
                        (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_user_id, actor_username, actor_source, note)
                     VALUES (:uid, :st, :st, 'MANAGER_ACTION', :ref, :aid, :auid, :auname, 'PACHIN', :note)"
                )->execute([
                    ':uid' => $unitId,
                    ':st' => $unit['state'],
                    ':ref' => $groupId,
                    ':aid' => $actorInfo['id'],
                    ':auid' => $actorInfo['id'],
                    ':auname' => $actorInfo['username'],
                    ':note' => $subNote,
                ]);

                $touchedSkus[] = $newSku;
                foreach (array_unique($touchedSkus) as $s) {
                    $this->outboxService->syncSkuPushTargets($s, true, OutboxService::PRIORITY_HIGH);
                }

                return [
                    'action' => 'EXCHANGE',
                    'unit' => $this->lifecycleService->getUnit($unitId),
                    'returned_sku' => $oldSku,
                    'exchanged_sku' => $newSku,
                    'movements' => [$mIn, $mOut],
                ];
            }

            // RETURN or post-pick CANCEL
            $targetState = match ($condition) {
                'DAMAGED' => 'RECEIVED_DAMAGED',
                'QUARANTINE' => 'RECEIVED_QC',
                default => ($actionType === 'CANCEL' ? 'CANCELLED_POST_PICK_RESTOCKED_W1' : 'RECEIVED_OK_W1'),
            };
            $reason = match ($condition) {
                'DAMAGED' => 'RETURN_RECEIVED_DAMAGED',
                'QUARANTINE' => 'RETURN_RECEIVED_QC',
                default => ($actionType === 'CANCEL' ? 'CANCEL_RESTOCK_W1' : 'RETURN_RECEIVED_W1'),
            };
            $refKey = 'mc_ret_' . $unitId . '_' . bin2hex(random_bytes(3));
            $this->bootstrapBalanceFromLegacyIfUnseeded($oldSku, $destLocId, (int) ($destLoc['legacy_warehouse_id'] ?? 1), $actorId);
            OmsDb::lockSkusAndBalances($this->db, [$oldSku], [$destLocId]);

            $mov = $this->ledgerService->move(
                $oldSku,
                null,
                $destLocId,
                1,
                $reason,
                $refKey,
                $unitId,
                null,
                'MULTI_CHANNEL_RETURN',
                $unit['order_number'] ?: (string) $unitId,
                $actorId,
                $note ?: ($actionType === 'CANCEL' ? 'کنسلی پس از بسته‌بندی' : 'مرجوعی چندکاناله'),
                'PACHIN',
                false
            );
            $this->db->prepare("UPDATE oms_stock_movements SET actor_user_id = :auid, actor_username = :auname WHERE id = :mid")
                ->execute([':auid' => $actorInfo['id'], ':auname' => $actorInfo['username'], ':mid' => (int) $mov['id']]);

            if ($condition === 'SALABLE') {
                $this->applyLegacyInventoryDelta($oldSku, $destLegacyWhId, +1, 'MULTI_CHANNEL_RETURN', (string) ($unit['order_number'] ?: $unitId), "مرجوعی/کنسلی {$destLoc['code']}");
            }

            if (!empty($unit['staging_location_id'])) {
                $stgFlow = !empty($unit['manual_order_id']) ? 'MANUAL' : 'EXPRESS';
                $this->stagingService->recordStagingOut([
                    'unit_id'            => $unitId,
                    'movement_type'      => StagingWarehouseService::MOVEMENT_RETURN_CANCEL,
                    'flow_type'          => $stgFlow,
                    'sku'                => $oldSku,
                    'source_location_id' => $destLocId,
                    'order_number'       => $unit['order_number'] ?? null,
                    'actor_id'           => $actorInfo['id'],
                    'actor_username'     => $actorInfo['username'],
                    'note'               => $note ?: ($actionType === 'CANCEL' ? 'برگشت از کنارگذاری به مبدا بابت کنسلی' : 'برگشت از کنارگذاری بابت مرجوعی'),
                    'idempotency_key'    => "stg_ret:{$refKey}",
                ]);
            }

            $this->db->prepare(
                "UPDATE oms_units
                 SET state = :st,
                     current_location_id = :cloc,
                     condition_status = :cond
                 WHERE id = :uid"
            )->execute([
                ':st' => $targetState,
                ':cloc' => $destLocId,
                ':cond' => $condition,
                ':uid' => $unitId,
            ]);

            if (!empty($unit['manual_order_id'])) {
                $itemSt = ($actionType === 'CANCEL') ? 'CANCELLED' : 'RETURNED';
                $this->db->prepare("UPDATE oms_manual_order_items SET status = :ist WHERE unit_id = :uid")
                    ->execute([':ist' => $itemSt, ':uid' => $unitId]);
                $this->db->prepare("UPDATE oms_manual_orders SET status = :ost WHERE id = :mid")
                    ->execute([':ost' => $itemSt, ':mid' => (int) $unit['manual_order_id']]);
            }

            $shouldVoidPezhvakPreHandover = ($wasPreHandoverInStaging && $actionType === 'CANCEL') || ($agreedPezhvakReturn && $isManager);
            if ($shouldVoidPezhvakPreHandover) {
                $this->db->prepare(
                    "UPDATE oms_pezhvak_payables
                     SET status = 'REVERSED_BY_AGREEMENT',
                         return_fee_refunded = :rff,
                         settled_at = NOW(),
                         settled_by_user_id = :uid,
                         settlement_note = :snote
                     WHERE unit_id = :unit_id AND status = 'OPEN'"
                )->execute([
                    ':rff' => ($wasPreHandoverInStaging && $actionType === 'CANCEL') ? 1 : ($refundPezhvakFee ? 1 : 0),
                    ':uid' => $actorId,
                    ':snote' => $note ?: (($wasPreHandoverInStaging && $actionType === 'CANCEL') ? 'لغو پیش از تحویل (برگشت از انبار کنارگذاری)' : 'عودت توافقی چندکاناله'),
                    ':unit_id' => $unitId,
                ]);
                if (class_exists('PezhvakSettlementService')) {
                    $revPStmt = $this->db->prepare("SELECT id FROM oms_pezhvak_payables WHERE unit_id = :uid AND status = 'REVERSED_BY_AGREEMENT'");
                    $revPStmt->execute([':uid' => $unitId]);
                    while ($revPid = $revPStmt->fetchColumn()) {
                        PezhvakSettlementService::syncPayableRowToLedger($this->db, (int) $revPid);
                    }
                }
            }

            $this->db->prepare(
                "INSERT INTO oms_unit_state_logs
                    (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_user_id, actor_username, actor_source, note)
                 VALUES (:uid, :fst, :tst, 'BARCODE_SCAN', :ref, :aid, :auid, :auname, 'PACHIN', :note)"
            )->execute([
                ':uid' => $unitId,
                ':fst' => $unit['state'],
                ':tst' => $targetState,
                ':ref' => $refKey,
                ':aid' => $actorInfo['id'],
                ':auid' => $actorInfo['id'],
                ':auname' => $actorInfo['username'],
                ':note' => $note ?: ($actionType === 'CANCEL' ? 'کنسلی چندکاناله' : 'مرجوعی چندکاناله'),
            ]);

            $this->outboxService->syncSkuPushTargets($oldSku, true, OutboxService::PRIORITY_HIGH);

            return [
                'action' => $actionType,
                'unit' => $this->lifecycleService->getUnit($unitId),
                'movement' => $mov,
            ];
        });
    }

    public function getUnitActorHistory(int $unitId): array
    {
        if ($unitId <= 0) {
            throw new OmsValidationException('شناسه واحد سفارشی الزامی است.');
        }
        $stmt = $this->db->prepare(
            "SELECT sl.id, sl.unit_id, sl.from_state, sl.to_state, sl.trigger_source, sl.ref_id,
                    COALESCE(sl.actor_user_id, sl.actor_id) AS actor_user_id,
                    COALESCE(sl.actor_username, usr.username, 'system') AS actor_username,
                    sl.external_actor_code, sl.actor_source, sl.note, sl.created_at
             FROM oms_unit_state_logs sl
             LEFT JOIN users usr ON usr.id = COALESCE(sl.actor_user_id, sl.actor_id)
             WHERE sl.unit_id = :uid
             ORDER BY sl.id DESC
             LIMIT 100"
        );
        $stmt->execute([':uid' => $unitId]);
        return ['unit_id' => $unitId, 'history' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
    }

    private function resolveActorInfo(?int $actorId, ?string $actorUsername = null): array
    {
        $id = ($actorId !== null && $actorId > 0) ? $actorId : null;
        $uname = $actorUsername !== null ? trim($actorUsername) : null;
        if ($this->tableExists('users')) {
            if ($id !== null && ($uname === null || $uname === '')) {
                $st = $this->db->prepare("SELECT username FROM users WHERE id = :id LIMIT 1");
                $st->execute([':id' => $id]);
                $uname = $st->fetchColumn() ?: null;
            } elseif ($id === null && $uname !== null && $uname !== '') {
                $st = $this->db->prepare("SELECT id FROM users WHERE username = :u LIMIT 1");
                $st->execute([':u' => $uname]);
                $found = $st->fetchColumn();
                if ($found) {
                    $id = (int) $found;
                }
            }
        }
        return ['id' => $id, 'username' => $uname ?: null];
    }

    private function tableExists(string $table): bool
    {
        static $cache = [];
        $schema = (string) $this->db->query('SELECT DATABASE()')->fetchColumn();
        $key = $schema . '.' . $table;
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

    private function columnExists(string $table, string $column): bool
    {
        static $cache = [];
        $schema = (string) $this->db->query('SELECT DATABASE()')->fetchColumn();
        $key = $schema . '.' . $table . '.' . $column;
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

    private function ensureCrmLoaded(): void
    {
        $crmFile = __DIR__ . '/../../../pachin_ui/crm_service.php';
        if (is_file($crmFile)) {
            require_once $crmFile;
        }
    }

    private function normalizeAndValidateMobile(?string $raw, bool $required = false, bool $throwOnInvalid = true): string
    {
        $normalized = ProductVariantRepository::normalizeDigits(trim((string) $raw));
        $normalized = preg_replace('/[\s\-ـ]+/u', '', $normalized);
        if ($normalized === '') {
            if ($required) {
                throw new OmsValidationException('شماره موبایل مشتری الزامی است.');
            }
            return '';
        }
        if (!preg_match('/^09\d{9}$/', $normalized)) {
            if ($throwOnInvalid) {
                throw new OmsValidationException('شماره موبایل نامعتبر است؛ باید ۱۱ رقم و با 09 شروع شود (مثلاً 09123456789).');
            }
            return $normalized;
        }
        return $normalized;
    }

    private function mapOmsChannelToCrm(string $channelCode): string
    {
        return match (strtoupper(trim($channelCode))) {
            'SNAPP' => 'snapp_shop',
            'BASALAM' => 'basalam',
            'WOO' => 'woocommerce',
            'ONLINE_IN_STORE', 'POS_BERELIAN' => 'in_person',
            default => 'manual',
        };
    }

    private function fetchSnappExpressOrderRemote(string $sellerCode, string $orderNumber): ?array
    {
        if (!function_exists('curl_init') || $sellerCode === '' || $orderNumber === '') {
            return null;
        }
        $cfg = $this->loadSnappPanelCredentials($sellerCode);
        if (!$cfg || empty($cfg['token'])) {
            return null;
        }
        $base = defined('SNAPPSHOP_AUTOMATION_API_BASE') ? rtrim(SNAPPSHOP_AUTOMATION_API_BASE, '/') : 'https://apix.snappshop.ir/automation/v1';
        $url = "{$base}/vendors/{$sellerCode}/orders/express/" . urlencode($orderNumber);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => array_filter([
                'Accept: application/json',
                'Authorization: Bearer ' . $cfg['token'],
                !empty($cfg['api_user_agent']) ? 'User-Agent: ' . $cfg['api_user_agent'] : null,
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($httpCode >= 200 && $httpCode < 300 && $resp) {
            $decoded = json_decode((string) $resp, true);
            if (is_array($decoded) && !empty($decoded['data']) && is_array($decoded['data'])) {
                return $decoded['data'];
            }
        }
        return null;
    }

    private function stampUnitActorAudit(int $unitId, array $actorInfo, ?string $externalCode = null): void
    {
        if ($unitId <= 0) {
            return;
        }
        $this->db->prepare(
            "UPDATE oms_unit_state_logs
             SET actor_user_id = COALESCE(actor_user_id, :auid),
                 actor_username = COALESCE(actor_username, :auname),
                 external_actor_code = COALESCE(external_actor_code, :ext)
             WHERE unit_id = :uid
             ORDER BY id DESC LIMIT 2"
        )->execute([
            ':auid' => $actorInfo['id'],
            ':auname' => $actorInfo['username'],
            ':ext' => $externalCode,
            ':uid' => $unitId,
        ]);

        $this->db->prepare(
            "UPDATE oms_stock_movements
             SET actor_user_id = COALESCE(actor_user_id, :auid),
                 actor_username = COALESCE(actor_username, :auname),
                 external_actor_code = COALESCE(external_actor_code, :ext)
             WHERE unit_id = :uid
             ORDER BY id DESC LIMIT 2"
        )->execute([
            ':auid' => $actorInfo['id'],
            ':auname' => $actorInfo['username'],
            ':ext' => $externalCode,
            ':uid' => $unitId,
        ]);
    }

    private function createPezhvakPayableIfW2(array $sourceLoc, int $unitId, string $sku, float $purchasePrice, float $feeRate): void
    {
        if (($sourceLoc['location_type'] ?? '') !== 'PHYSICAL_CONSIGNMENT_IN' && ($sourceLoc['code'] ?? '') !== OmsLocationService::CODE_W2) {
            return;
        }
        $base = round($purchasePrice, 0);
        $feeAmt = round($base * $feeRate, 0);
        $this->db->prepare(
            "INSERT IGNORE INTO oms_pezhvak_payables
                (vendor_id, unit_id, sku, base_cost, fee_rate, fee_amount, total_payable, pricing_basis, status)
             VALUES (NULL, :uid, :sku, :base, :rate, :fee, :tot, 'CONTRACT_BASE', 'OPEN')"
        )->execute([
            ':uid' => $unitId,
            ':sku' => $sku,
            ':base' => $base,
            ':rate' => $feeRate,
            ':fee' => $feeAmt,
            ':tot' => $base + $feeAmt,
        ]);
        $pid = (int) $this->db->lastInsertId();
        if ($pid > 0) {
            require_once __DIR__ . '/PezhvakSettlementService.php';
            PezhvakSettlementService::syncPayableRowToLedger($this->db, $pid);
        }
    }
}
