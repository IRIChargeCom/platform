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
require_once __DIR__ . '/../../services/AtpCalculator.php';
require_once __DIR__ . '/../../repositories/OrderPrintQueueRepository.php';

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
    }

    // =========================================================================
    // 1. GLOBAL HUB SUMMARY, URGENT RECALLS, BARCODE & DLQ HELPERS
    // =========================================================================

    public function getHubSummary(): array
    {
        $countsSql = "
            SELECT
                SUM(CASE WHEN u.state = 'RESERVED' AND oi.shipping_type = 'NORMAL' THEN 1 ELSE 0 END) AS normal_pending,
                SUM(CASE WHEN u.state = 'RESERVED' AND (oi.shipping_type IS NULL OR oi.shipping_type IN ('EXPRESS','SBS','HEAVY','NEXT_DAY')) THEN 1 ELSE 0 END) AS express_pending,
                SUM(CASE WHEN u.state = 'RESERVED' AND oi.shipping_type = 'FBM' THEN 1 ELSE 0 END) AS fbm_pending,
                SUM(CASE WHEN u.state = 'PICKED_AND_PACKED' AND oi.shipping_type = 'NORMAL' THEN 1 ELSE 0 END) AS ready_handover_normal,
                SUM(CASE WHEN u.state IN ('PICKED_AND_PACKED','HANDOVER_PENDING_VERIFICATION') AND (oi.shipping_type IS NULL OR oi.shipping_type <> 'NORMAL') THEN 1 ELSE 0 END) AS ready_handover_express,
                SUM(CASE WHEN u.state IN ('RETURN_REQUESTED','RETURNED_TO_SNAPP','SNAPP_UNEXPLAINED') THEN 1 ELSE 0 END) AS return_expected
            FROM oms_units u
            LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
            WHERE u.state IN ('RESERVED','PICKED_AND_PACKED','HANDOVER_PENDING_VERIFICATION','RETURN_REQUESTED','RETURNED_TO_SNAPP','SNAPP_UNEXPLAINED')
        ";
        $counts = $this->db->query($countsSql)->fetch(PDO::FETCH_ASSOC) ?: [];

        $recallItems = $this->getUrgentRecallItems();
        $dlqCount = (int) $this->db->query("SELECT COUNT(*) FROM oms_snapp_events_raw WHERE status = 'DEAD_LETTER'")->fetchColumn();
        $vendors = $this->db->query(
            "SELECT id, vendor_code, label, is_primary FROM oms_vendors WHERE is_active = 1 ORDER BY is_primary DESC, id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'counts' => [
                'normal_pending' => (int) ($counts['normal_pending'] ?? 0),
                'express_pending' => (int) ($counts['express_pending'] ?? 0),
                'fbm_pending' => (int) ($counts['fbm_pending'] ?? 0),
                'pack_pending_total' => (int) ($counts['normal_pending'] ?? 0) + (int) ($counts['express_pending'] ?? 0) + (int) ($counts['fbm_pending'] ?? 0),
                'ready_handover_normal' => (int) ($counts['ready_handover_normal'] ?? 0),
                'ready_handover_express' => (int) ($counts['ready_handover_express'] ?? 0),
                'ready_handover_total' => (int) ($counts['ready_handover_normal'] ?? 0) + (int) ($counts['ready_handover_express'] ?? 0),
                'return_expected' => (int) ($counts['return_expected'] ?? 0),
                'urgent_recall_count' => count($recallItems),
                'dlq_count' => $dlqCount,
            ],
            'urgent_recall_items' => $recallItems,
            'vendors' => $vendors,
        ];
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
            throw new OmsValidationException('unit_id is required.');
        }
        return OmsDb::transactional($this->db, function () use ($unitId, $actorId, $note): array {
            $stmt = $this->db->prepare("SELECT * FROM oms_units WHERE id = :id FOR UPDATE");
            $stmt->execute([':id' => $unitId]);
            $unit = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$unit) {
                throw new OmsNotFoundException("OMS unit #{$unitId} not found.");
            }
            if ((int) $unit['requires_urgent_fbs_recall'] === 0) {
                return ['idempotent_replay' => true, 'unit' => $unit];
            }

            $this->db->prepare("UPDATE oms_units SET requires_urgent_fbs_recall = 0 WHERE id = :id")
                ->execute([':id' => $unitId]);

            $this->db->prepare(
                "INSERT INTO oms_unit_state_logs
                    (unit_id, from_state, to_state, trigger_type, ref_id, actor_id, actor_source, note)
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
            throw new OmsValidationException('raw_event_id, vendor_id, vendor_product_info_id, and local_sku are required.');
        }

        $variant = $this->resolveBarcodeToVariant($localSku);
        $mapped = $this->inboxService->upsertVpiMapping(
            $vendorId,
            $vpi,
            $variant['sku'],
            $snappInvId !== '' ? $snappInvId : null,
            $title !== '' ? $title : $variant['full_name']
        );
        $replay = $this->eventProcessor->replayDeadLetter($rawEventId);

        return [
            'vpi_mapping' => $mapped,
            'replay' => $replay,
        ];
    }

    public function searchSkus(string $query, int $limit = 20): array
    {
        $q = trim($query);
        $limit = max(1, min(50, $limit));
        $like = '%' . $q . '%';
        $stmt = $this->db->prepare(
            "SELECT pv.sku, pv.ItemCode, pv.full_name, pv.size, pv.product_id, pv.color_id,
                    c.name AS color_name, m.name AS model_name, b.name AS brand_name
             FROM product_variants pv
             LEFT JOIN products p ON p.id = pv.product_id
             LEFT JOIN models m ON m.id = p.model_id
             LEFT JOIN brands b ON b.id = p.brand_id
             LEFT JOIN colors c ON c.id = pv.color_id
             WHERE (:q = '' OR pv.sku LIKE :like1 OR pv.full_name LIKE :like2 OR CAST(pv.ItemCode AS CHAR) = :exact)
             ORDER BY pv.sku ASC
             LIMIT {$limit}"
        );
        $stmt->execute([
            ':q' => $q,
            ':like1' => $like,
            ':like2' => $like,
            ':exact' => $q,
        ]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function resolveBarcodeToVariant(string $barcode): array
    {
        $code = trim($barcode);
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
            throw new OmsValidationException('vendor_id is required.');
        }
        $this->expireStalePrintLocks();

        $sql = "
            SELECT u.id AS unit_id, u.vendor_id, u.order_number, u.order_item_id, u.ordered_sku,
                   u.shipped_sku, u.state, u.label_serial, u.label_status, u.source_location_id,
                   u.handed_over_at, u.created_at,
                   oi.shipping_type, oi.normal_kind, oi.vendor_product_info_id, oi.qty AS item_qty,
                   pv.ItemCode, pv.full_name, pv.size, pv.product_id, pv.color_id,
                   c.name AS color_name, m.name AS model_name,
                   l_src.code AS source_location_code,
                   npl.print_token AS active_print_token, npl.status AS print_lock_status
            FROM oms_units u
            INNER JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
            LEFT JOIN product_variants pv ON pv.sku = u.ordered_sku
            LEFT JOIN products p ON p.id = pv.product_id
            LEFT JOIN models m ON m.id = p.model_id
            LEFT JOIN colors c ON c.id = pv.color_id
            LEFT JOIN oms_locations l_src ON l_src.id = u.source_location_id
            LEFT JOIN oms_normal_print_locks npl ON npl.unit_id = u.id AND npl.status = 'LOCKED'
            WHERE u.vendor_id = :vid
              AND oi.shipping_type = 'NORMAL'
              AND u.state IN ('RESERVED','PICKED_AND_PACKED')
            ORDER BY FIELD(u.state, 'RESERVED', 'PICKED_AND_PACKED'),
                     FIELD(oi.normal_kind, 'COMMITMENT', 'NONE', 'CONSIGNMENT'),
                     u.id ASC
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':vid' => $vendorId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $commitmentDue = [];
        $consignmentDue = [];
        $packedUnits = [];
        $commTotal = 0;
        $commPacked = 0;
        $consTotal = 0;
        $consPacked = 0;

        foreach ($rows as $r) {
            $kind = ($r['normal_kind'] === 'CONSIGNMENT') ? 'CONSIGNMENT' : 'COMMITMENT';
            if ($kind === 'CONSIGNMENT') {
                $consTotal++;
                if ($r['state'] === 'PICKED_AND_PACKED') {
                    $consPacked++;
                } else {
                    $consignmentDue[] = $r;
                }
            } else {
                $commTotal++;
                if ($r['state'] === 'PICKED_AND_PACKED') {
                    $commPacked++;
                } else {
                    $commitmentDue[] = $r;
                }
            }

            if ($r['state'] === 'PICKED_AND_PACKED') {
                $packedUnits[] = $r;
            }
        }

        return [
            'vendor_id' => $vendorId,
            'commitment_due' => $commitmentDue,
            'consignment_due' => $consignmentDue,
            'packed_units' => $packedUnits,
            'summary' => [
                'commitment_total' => $commTotal,
                'commitment_packed' => $commPacked,
                'consignment_total' => $consTotal,
                'consignment_packed' => $consPacked,
                'total_due' => $commTotal + $consTotal,
                'total_scanned' => $commPacked + $consPacked,
                'packed_ready_count' => count($packedUnits),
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
        $requestedSerial = isset($params['snapp_label_serial']) ? trim((string) $params['snapp_label_serial']) : '';
        $skipPrintQueue = !empty($params['skip_print_queue']);
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;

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
            $actorId
        ): array {
            $this->expireStalePrintLocks();

            $vendorStmt = $this->db->prepare("SELECT * FROM oms_vendors WHERE id = :id LIMIT 1");
            $vendorStmt->execute([':id' => $vendorId]);
            $vendor = $vendorStmt->fetch(PDO::FETCH_ASSOC);
            if (!$vendor) {
                throw new OmsNotFoundException("Vendor #{$vendorId} not found.");
            }

            $unit = null;
            if ($expectedUnitId !== null) {
                $uStmt = $this->db->prepare(
                    "SELECT u.*, oi.shipping_type, oi.normal_kind, pv.product_id AS ord_product_id,
                            pv.color_id AS ord_color_id, pv.size AS ord_size, pv.full_name AS ord_name
                     FROM oms_units u
                     INNER JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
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
                if ($unit['state'] !== 'RESERVED') {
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
                $kindFilter = ($mode === 'CONSIGNMENT') ? " AND oi.normal_kind = 'CONSIGNMENT' " : (($mode === 'COMMITMENT') ? " AND oi.normal_kind IN ('COMMITMENT','NONE') " : "");
                $mStmt = $this->db->prepare(
                    "SELECT u.*, oi.shipping_type, oi.normal_kind
                     FROM oms_units u
                     INNER JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
                     LEFT JOIN oms_normal_print_locks npl ON npl.unit_id = u.id AND npl.status = 'LOCKED'
                     WHERE u.vendor_id = :vid
                       AND u.state = 'RESERVED'
                       AND oi.shipping_type = 'NORMAL'
                       AND u.ordered_sku = :sku
                       AND npl.id IS NULL
                       {$kindFilter}
                     ORDER BY FIELD(oi.normal_kind, 'COMMITMENT', 'NONE', 'CONSIGNMENT'), u.id ASC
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
                         INNER JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
                         INNER JOIN product_variants pv ON pv.sku = u.ordered_sku
                         LEFT JOIN oms_normal_print_locks npl ON npl.unit_id = u.id AND npl.status = 'LOCKED'
                         WHERE u.vendor_id = :vid
                           AND u.state = 'RESERVED'
                           AND oi.shipping_type = 'NORMAL'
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

            // Resolve source warehouse W1 -> W3 -> W2 (with fallback to unit reservation or W1)
            $sourceLoc = $this->resolveSourceLocationForSku($scannedSku, $unit['reservation_id'] ? (int) $unit['reservation_id'] : null);

            // Reserve next free Snapp label serial without colliding with active labels or locks
            $labelSerial = $this->reserveNextSnappSerial($vendor['vendor_code'], $unitId, $requestedSerial);

            $printToken = bin2hex(random_bytes(16));
            $printQueueId = null;
            if (!$skipPrintQueue) {
                $repo = new OrderPrintQueueRepository($this->db);
                $printQueueId = $repo->enqueueWarehouseLabels([
                    'print_type' => 'WAREHOUSE_LABEL',
                    'order_id' => $unit['order_number'] ?: ('UNIT-' . $unitId),
                    'snapp_order_number' => $unit['order_number'] ?: ('UNIT-' . $unitId),
                    'buyer_name' => $vendor['label'] ?: 'اسنپ‌شاپ',
                    'product_name' => $scannedVariant['full_name'],
                    'sku' => $scannedSku,
                    'panel_label' => $vendor['label'],
                    'pickup_time' => date('Y-m-d'),
                    'labels' => [[
                        'barcode' => $labelSerial,
                        'product_name' => $scannedVariant['full_name'],
                        'sku' => $scannedSku,
                        'panel_label' => $vendor['label'],
                        'pickup_time' => date('Y-m-d'),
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
            throw new OmsValidationException('print_token is required.');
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
            throw new OmsNotFoundException('Print lock not found.');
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
            throw new OmsValidationException('print_token is required.');
        }

        return OmsDb::transactional($this->db, function () use ($printToken, $actorId): array {
            $stmt = $this->db->prepare("SELECT * FROM oms_normal_print_locks WHERE print_token = :token FOR UPDATE");
            $stmt->execute([':token' => $printToken]);
            $lock = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$lock) {
                throw new OmsNotFoundException("Print lock {$printToken} not found.");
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
                    "Print lock {$printToken} is {$lock['status']} and cannot be confirmed.",
                    ['print_token' => $printToken, 'status' => $lock['status']]
                );
            }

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
            throw new OmsValidationException('print_token is required.');
        }

        return OmsDb::transactional($this->db, function () use ($printToken, $reason): array {
            $stmt = $this->db->prepare("SELECT * FROM oms_normal_print_locks WHERE print_token = :token FOR UPDATE");
            $stmt->execute([':token' => $printToken]);
            $lock = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$lock) {
                throw new OmsNotFoundException("Print lock {$printToken} not found.");
            }
            if ($lock['status'] === 'CONFIRMED') {
                throw new InvalidStateTransitionException('Print lock is already CONFIRMED and cannot be rolled back.');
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
            throw new OmsValidationException('unit_id is required.');
        }

        return OmsDb::transactional($this->db, function () use ($unitId, $sameSerial, $newSerial, $actorId, $skipPrintQueue): array {
            $unit = $this->lifecycleService->getUnit($unitId);
            $vendorStmt = $this->db->prepare("SELECT * FROM oms_vendors WHERE id = :id");
            $vendorStmt->execute([':id' => (int) $unit['vendor_id']]);
            $vendor = $vendorStmt->fetch(PDO::FETCH_ASSOC) ?: ['vendor_code' => 'DoG2mo', 'label' => 'ویانزا'];

            $targetSerial = $unit['label_serial'] ?: '';
            if ($sameSerial && $targetSerial !== '') {
                // Safe same-serial reprint: log reprint event without violating active_label_serial unique constraint
                $this->db->prepare(
                    "INSERT INTO oms_unit_state_logs
                        (unit_id, from_state, to_state, trigger_type, ref_id, actor_id, actor_source, note)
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
            $printQueueId = null;
            if (!$skipPrintQueue) {
                $repo = new OrderPrintQueueRepository($this->db);
                $printQueueId = $repo->enqueueWarehouseLabels([
                    'print_type' => 'WAREHOUSE_LABEL',
                    'order_id' => $res['unit']['order_number'] ?: ('UNIT-' . $unitId),
                    'snapp_order_number' => $res['unit']['order_number'] ?: ('UNIT-' . $unitId),
                    'buyer_name' => $vendor['label'],
                    'product_name' => $variant['full_name'],
                    'sku' => $sku,
                    'panel_label' => $vendor['label'],
                    'pickup_time' => date('Y-m-d'),
                    'labels' => [[
                        'barcode' => $res['reprinted_serial'],
                        'product_name' => $variant['full_name'],
                        'sku' => $sku,
                        'panel_label' => $vendor['label'],
                        'pickup_time' => date('Y-m-d'),
                    ]],
                ]);
            }
            $res['print_queue_id'] = $printQueueId;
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
            throw new OmsValidationException('vendor_id is required.');
        }

        return OmsDb::transactional($this->db, function () use ($vendorId, $unitIds, $actorId, $batchKey): array {
            $sql = "
                SELECT u.id, u.order_number, u.ordered_sku, u.label_serial
                FROM oms_units u
                INNER JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
                WHERE u.vendor_id = :vid
                  AND u.state = 'PICKED_AND_PACKED'
                  AND oi.shipping_type = 'NORMAL'
            ";
            $execParams = [':vid' => $vendorId];
            if (!empty($unitIds)) {
                $ph = implode(',', array_fill(0, count($unitIds), '?'));
                $stmt = $this->db->prepare(
                    "SELECT u.id, u.order_number, u.ordered_sku, u.label_serial
                     FROM oms_units u
                     INNER JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
                     WHERE u.vendor_id = ?
                       AND u.state = 'PICKED_AND_PACKED'
                       AND oi.shipping_type = 'NORMAL'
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

    // =========================================================================
    // 3. STATION 2 — EXPRESS / FBM / SBS + VERIFY-POP + RAPID SUBSTITUTION
    // =========================================================================

    public function getExpressQueue(?int $vendorId = null): array
    {
        $whereVendor = ($vendorId && $vendorId > 0) ? " AND u.vendor_id = :vid " : "";
        $params = ($vendorId && $vendorId > 0) ? [':vid' => $vendorId] : [];

        $sql = "
            SELECT u.id AS unit_id, u.vendor_id, u.order_number, u.order_item_id, u.ordered_sku,
                   u.shipped_sku, u.substitution_type, u.substitution_note, u.state,
                   u.source_location_id, u.label_serial, u.handed_over_at, u.created_at,
                   v.vendor_code, v.label AS vendor_label,
                   oi.shipping_type, oi.pop_enabled, oi.unit_price, oi.qty AS item_qty,
                   pv.ItemCode, pv.full_name, pv.size, pv.product_id, pv.color_id,
                   pv_ship.size AS shipped_size, pv_ship.full_name AS shipped_name,
                   m.name AS model_name, b.name AS brand_name, c.name AS color_name, c.hex_code AS color_hex,
                   l_res.code AS reserved_loc_code, l_src.code AS source_location_code,
                   COALESCE(
                       (SELECT pi.image_url FROM product_images pi WHERE pi.sku = u.ordered_sku ORDER BY pi.sort_order ASC, pi.id ASC LIMIT 1),
                       (SELECT pi2.image_url FROM product_images pi2 INNER JOIN product_variants pv2 ON pv2.sku = pi2.sku
                        WHERE pv2.product_id = pv.product_id AND (pv2.color_id <=> pv.color_id)
                        ORDER BY pi2.sort_order ASC, pi2.id ASC LIMIT 1)
                   ) AS image_url
            FROM oms_units u
            LEFT JOIN oms_vendors v ON v.id = u.vendor_id
            LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
            LEFT JOIN product_variants pv ON pv.sku = u.ordered_sku
            LEFT JOIN product_variants pv_ship ON pv_ship.sku = u.shipped_sku
            LEFT JOIN products p ON p.id = pv.product_id
            LEFT JOIN models m ON m.id = p.model_id
            LEFT JOIN brands b ON b.id = p.brand_id
            LEFT JOIN colors c ON c.id = pv.color_id
            LEFT JOIN oms_reservations r ON r.id = u.reservation_id
            LEFT JOIN oms_locations l_res ON l_res.id = r.location_id
            LEFT JOIN oms_locations l_src ON l_src.id = u.source_location_id
            WHERE (oi.shipping_type IS NULL OR oi.shipping_type <> 'NORMAL')
              AND u.state IN ('RESERVED','PICKED_AND_PACKED','HANDOVER_PENDING_VERIFICATION','WITH_COURIER','DELIVERED')
              {$whereVendor}
            ORDER BY FIELD(u.state, 'RESERVED','PICKED_AND_PACKED','HANDOVER_PENDING_VERIFICATION','WITH_COURIER','DELIVERED'),
                     u.id ASC
            LIMIT 150
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $pending = [];
        $awaitingHandover = [];
        $history = [];

        foreach ($rows as $r) {
            $locCode = $r['source_location_code'] ?: $r['reserved_loc_code'];
            if (!$locCode && !empty($r['ordered_sku'])) {
                $loc = $this->resolveSourceLocationForSku($r['ordered_sku'], null);
                $locCode = $loc['code'];
            }
            $r['display_source_code'] = $locCode ?: 'W1';
            $r['display_source_label'] = $this->locationLabelPersian($r['display_source_code']);

            if ($r['state'] === 'RESERVED') {
                $pending[] = $r;
            } elseif (in_array($r['state'], ['PICKED_AND_PACKED', 'HANDOVER_PENDING_VERIFICATION'], true)) {
                $awaitingHandover[] = $r;
            } else {
                $history[] = $r;
            }
        }

        return [
            'pending' => $pending,
            'awaiting_handover' => $awaitingHandover,
            'history' => array_slice($history, 0, 40),
        ];
    }

    public function expressScanBox(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        $barcode = trim((string) ($params['barcode'] ?? ($params['scanned_sku'] ?? '')));
        $substitutionType = strtoupper(trim((string) ($params['substitution_type'] ?? 'NONE')));
        $supervisorOverride = !empty($params['supervisor_override']);
        $supervisorPin = trim((string) ($params['supervisor_pin'] ?? ''));
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;
        $idempotencyKey = trim((string) ($params['idempotency_key'] ?? ('exp_' . $unitId . '_' . bin2hex(random_bytes(4)))));

        if ($unitId <= 0 || $barcode === '') {
            throw new OmsValidationException('unit_id و بارکد جعبه کفش الزامی است.');
        }

        $unit = $this->lifecycleService->getUnit($unitId);
        $orderedVariant = $this->resolveBarcodeToVariant($unit['ordered_sku']);
        $scannedVariant = $this->resolveBarcodeToVariant($barcode);

        $isSameSku = ($scannedVariant['sku'] === $orderedVariant['sku']);
        $isSameModelColor = (
            (int) $scannedVariant['product_id'] === (int) $orderedVariant['product_id']
            && (int) ($scannedVariant['color_id'] ?? 0) === (int) ($orderedVariant['color_id'] ?? 0)
        );

        $subNote = null;
        if (!$isSameSku) {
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
                if (!$supervisorOverride || !$this->verifySupervisorPin($supervisorPin, $actorId)) {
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
                $subNote = 'SUPERVISOR_OVERRIDE';
            }
        } else {
            $substitutionType = 'NONE';
        }

        $sourceLoc = $this->resolveSourceLocationForSku(
            $scannedVariant['sku'],
            $isSameSku && $unit['reservation_id'] ? (int) $unit['reservation_id'] : null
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

        // Check shipping type & pop_enabled
        $oi = null;
        if ($unit['order_item_id'] !== null) {
            $oiStmt = $this->db->prepare("SELECT * FROM oms_snapp_order_items WHERE id = :id");
            $oiStmt->execute([':id' => (int) $unit['order_item_id']]);
            $oi = $oiStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        $shippingType = $oi['shipping_type'] ?? 'EXPRESS';
        $popEnabled = (int) ($oi['pop_enabled'] ?? 1);

        // Auto-handover immediately if not EXPRESS with pop_enabled=1 (e.g. SBS/FBM/pop_enabled=0)
        $fbmPrintQueueId = null;
        if ($shippingType === 'FBM' && empty($params['skip_print_queue'])) {
            $vendorStmt = $this->db->prepare("SELECT vendor_code, label FROM oms_vendors WHERE id = :id");
            $vendorStmt->execute([':id' => (int) ($unit['vendor_id'] ?? 1)]);
            $vendor = $vendorStmt->fetch(PDO::FETCH_ASSOC) ?: ['vendor_code' => 'DoG2mo', 'label' => 'ویانزا'];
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
        ];
    }

    public function expressVerifyPop(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        $popCode = trim((string) ($params['pop_code'] ?? ''));
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;
        $idempotencyKey = trim((string) ($params['idempotency_key'] ?? ('pop_' . $unitId . '_' . md5($popCode))));
        $simulateMode = strtoupper(trim((string) ($params['simulate_mode'] ?? '')));

        if ($unitId <= 0) {
            throw new OmsValidationException('unit_id is required.');
        }

        $unit = $this->lifecycleService->getUnit($unitId);
        $oi = null;
        if ($unit['order_item_id'] !== null) {
            $oiStmt = $this->db->prepare("SELECT * FROM oms_snapp_order_items WHERE id = :id");
            $oiStmt->execute([':id' => (int) $unit['order_item_id']]);
            $oi = $oiStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        $shippingType = $oi['shipping_type'] ?? 'EXPRESS';
        $popEnabled = (int) ($oi['pop_enabled'] ?? 1);

        if ($shippingType === 'EXPRESS' && $popEnabled === 1 && $popCode === '' && $simulateMode === '') {
            throw new OmsValidationException('کد تحویل پیک (POP) الزامی است.');
        }

        $vendorStmt = $this->db->prepare("SELECT * FROM oms_vendors WHERE id = :id");
        $vendorStmt->execute([':id' => (int) ($unit['vendor_id'] ?? 1)]);
        $vendor = $vendorStmt->fetch(PDO::FETCH_ASSOC) ?: ['vendor_code' => 'DoG2mo', 'label' => 'ویانزا'];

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
            // Proxy to Snapp Automation API with strict 5s timeout
            $res = $this->callSnappVerifyPop($vendor['vendor_code'], (string) $unit['order_number'], $popCode);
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
            $handoverRes = $this->lifecycleService->handoverUnit([
                'unit_id' => $unitId,
                'pop_timeout' => true,
                'actor_id' => $actorId,
                'actor_source' => 'PACHIN',
                'idempotency_key' => $idempotencyKey,
                'note' => "verify-pop timeout: {$remoteMessage}",
            ]);

            $this->outboxService->enqueue(
                'SNAPP',
                'SNAPP_VERIFY_POP_STATUS_CHECK',
                "order:{$unit['vendor_id']}:{$unit['order_number']}",
                [
                    'unit_id' => $unitId,
                    'vendor_id' => (int) $unit['vendor_id'],
                    'vendor_code' => $vendor['vendor_code'],
                    'order_number' => $unit['order_number'],
                    'pop_code' => $popCode,
                    'check_endpoint' => "vendors/{$vendor['vendor_code']}/orders/{$unit['order_number']}",
                ],
                "pop_check:{$unitId}:{$idempotencyKey}",
                null,
                OutboxService::PRIORITY_HIGH
            );

            return [
                'status' => 'PENDING_VERIFICATION',
                'message' => 'ارتباط با اسنپ با تاخیر مواجه شد؛ بسته در وضعیت «در انتظار تایید اسنپ» ثبت و بررسی خودکار زمان‌بندی شد.',
                'unit' => $handoverRes['unit'],
            ];
        }

        $handoverRes = $this->lifecycleService->handoverUnit([
            'unit_id' => $unitId,
            'pop_verified' => $isVerified,
            'actor_id' => $actorId,
            'actor_source' => 'PACHIN',
            'idempotency_key' => $idempotencyKey,
            'note' => $popCode !== '' ? "POP verified ({$popCode})" : $remoteMessage,
        ]);

        return [
            'status' => 'VERIFIED',
            'message' => 'تحویل به پیک با موفقیت ثبت شد.',
            'unit' => $handoverRes['unit'],
        ];
    }

    public function expressCorrectMistake(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        $actualBarcode = trim((string) ($params['actual_shipped_barcode'] ?? ($params['actual_shipped_sku'] ?? '')));
        $note = trim((string) ($params['note'] ?? 'اصلاح کالای ارسالی (ثبت اشتباه سهوی)'));
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;
        $idempotencyKey = trim((string) ($params['idempotency_key'] ?? ('mistake_' . $unitId . '_' . uniqid('', true))));

        if ($unitId <= 0 || $actualBarcode === '') {
            throw new OmsValidationException('unit_id and actual_shipped_barcode are required.');
        }

        $actualVariant = $this->resolveBarcodeToVariant($actualBarcode);
        $actualSku = $actualVariant['sku'];

        return OmsDb::transactional($this->db, function () use ($unitId, $actualSku, $note, $actorId, $idempotencyKey): array {
            $uStmt = $this->db->prepare("SELECT * FROM oms_units WHERE id = :id FOR UPDATE");
            $uStmt->execute([':id' => $unitId]);
            $unit = $uStmt->fetch(PDO::FETCH_ASSOC);
            if (!$unit) {
                throw new OmsNotFoundException("OMS unit #{$unitId} not found.");
            }
            $prevShippedSku = $unit['shipped_sku'] ?: $unit['ordered_sku'];
            if ($prevShippedSku === $actualSku) {
                throw new OmsValidationException('کد کالای واقعی اسکن‌شده با کالای ثبت‌شده یکسان است.');
            }
            if (!in_array($unit['state'], ['PICKED_AND_PACKED', 'HANDOVER_PENDING_VERIFICATION', 'WITH_COURIER', 'IN_TRANSIT_TO_SNAPP', 'DELIVERED'], true)) {
                throw new InvalidStateTransitionException("اصلاح اشتباه سهوی در وضعیت {$unit['state']} مجاز نیست.");
            }

            $locId = $unit['source_location_id'] ? (int) $unit['source_location_id'] : $this->locationService->getByCode(OmsLocationService::CODE_W1)['id'];
            $skus = array_values(array_unique([$prevShippedSku, $actualSku]));
            OmsDb::lockSkusAndBalances($this->db, $skus, [$locId]);

            $groupId = 'MISTAKE_' . $unitId . '_' . bin2hex(random_bytes(4));
            // +1 back to prevShippedSku (ordered), -1 from actualSku (really shipped)
            $mPlus = $this->ledgerService->move(
                $prevShippedSku,
                null,
                $locId,
                1,
                'SUBSTITUTION_RECONCILE',
                "mistake_plus:{$idempotencyKey}",
                $unitId,
                $groupId,
                'POST_SHIPMENT_MISTAKE',
                $unit['order_number'] ?: (string) $unitId,
                $actorId,
                "{$note} (+1 {$prevShippedSku})",
                'PACHIN',
                false
            );
            $mMinus = $this->ledgerService->move(
                $actualSku,
                $locId,
                null,
                1,
                'SUBSTITUTION_RECONCILE',
                "mistake_minus:{$idempotencyKey}",
                $unitId,
                $groupId,
                'POST_SHIPMENT_MISTAKE',
                $unit['order_number'] ?: (string) $unitId,
                $actorId,
                "{$note} (-1 {$actualSku})",
                'PACHIN',
                false
            );

            $this->db->prepare(
                "UPDATE oms_units
                 SET shipped_sku = :shipped,
                     substitution_type = 'MISTAKE',
                     substitution_note = :note
                 WHERE id = :uid"
            )->execute([
                ':shipped' => $actualSku,
                ':note' => mb_substr($note, 0, 250),
                ':uid' => $unitId,
            ]);

            $this->db->prepare(
                "INSERT INTO oms_unit_state_logs
                    (unit_id, from_state, to_state, trigger_type, ref_id, actor_id, actor_source, note)
                 VALUES (:uid, :st, :st, 'MANAGER_ACTION', :ref, :aid, 'PACHIN', :note)"
            )->execute([
                ':uid' => $unitId,
                ':st' => $unit['state'],
                ':ref' => "MISTAKE_FIX:{$idempotencyKey}",
                ':aid' => $actorId,
                ':note' => "Post-shipment MISTAKE recorded: {$prevShippedSku} -> {$actualSku}",
            ]);

            foreach ($skus as $s) {
                $this->outboxService->syncSkuPushTargets($s, true, OutboxService::PRIORITY_HIGH);
            }

            return [
                'unit' => $this->lifecycleService->getUnit($unitId),
                'transfer_group_id' => $groupId,
                'movements' => [$mPlus, $mMinus],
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

        $sql = "
            SELECT u.id AS unit_id, u.vendor_id, u.order_number, u.ordered_sku, u.shipped_sku,
                   u.substitution_type, u.state, u.label_serial, u.requires_urgent_fbs_recall,
                   u.source_location_id, u.updated_at,
                   v.vendor_code, v.label AS vendor_label,
                   oi.shipping_type,
                   pv_ord.full_name AS ordered_name, pv_ord.size AS ordered_size,
                   pv_ship.full_name AS shipped_name, pv_ship.size AS shipped_size,
                   l_src.code AS source_location_code,
                   p_pay.id AS pezhvak_payable_id, p_pay.status AS pezhvak_payable_status
            FROM oms_units u
            LEFT JOIN oms_vendors v ON v.id = u.vendor_id
            LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
            LEFT JOIN product_variants pv_ord ON pv_ord.sku = u.ordered_sku
            LEFT JOIN product_variants pv_ship ON pv_ship.sku = u.shipped_sku
            LEFT JOIN oms_locations l_src ON l_src.id = u.source_location_id
            LEFT JOIN oms_pezhvak_payables p_pay ON p_pay.unit_id = u.id
            WHERE u.state IN ('RETURN_REQUESTED','RETURNED_TO_SNAPP','SNAPP_UNEXPLAINED')
              {$whereVendor}
            ORDER BY u.requires_urgent_fbs_recall DESC, u.updated_at ASC, u.id ASC
            LIMIT 200
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return ['items' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
    }

    public function lookupReturnUnit(string $query, ?int $vendorId = null, string $mode = 'auto'): array
    {
        $q = trim($query);
        if ($q === '') {
            throw new OmsValidationException('سریال لیبل اسنپ یا شماره سفارش الزامی است.');
        }

        $whereVendor = ($vendorId && $vendorId > 0) ? " AND u.vendor_id = :vid " : "";
        $params = [':q1' => $q, ':q2' => $q];
        if ($vendorId && $vendorId > 0) {
            $params[':vid'] = $vendorId;
        }

        if ($mode !== 'fallback_sku') {
            $stmt = $this->db->prepare(
                "SELECT u.id AS unit_id, u.vendor_id, u.order_number, u.ordered_sku, u.shipped_sku,
                        u.substitution_type, u.state, u.label_serial, u.requires_urgent_fbs_recall,
                        v.label AS vendor_label,
                        pv_ord.full_name AS ordered_name, pv_ord.size AS ordered_size, pv_ord.product_id AS ord_product_id, pv_ord.color_id AS ord_color_id,
                        pv_ship.full_name AS shipped_name, pv_ship.size AS shipped_size
                 FROM oms_units u
                 LEFT JOIN oms_vendors v ON v.id = u.vendor_id
                 LEFT JOIN product_variants pv_ord ON pv_ord.sku = u.ordered_sku
                 LEFT JOIN product_variants pv_ship ON pv_ship.sku = u.shipped_sku
                 WHERE (u.label_serial = :q1 OR u.order_number = :q2)
                   AND u.state IN ('RETURNED_TO_SNAPP','RETURN_REQUESTED','SNAPP_UNEXPLAINED','AT_FBS','IN_TRANSIT_TO_SNAPP','WITH_COURIER','DELIVERED')
                   {$whereVendor}
                 ORDER BY FIELD(u.state, 'RETURNED_TO_SNAPP','RETURN_REQUESTED','SNAPP_UNEXPLAINED','AT_FBS','IN_TRANSIT_TO_SNAPP','WITH_COURIER','DELIVERED'), u.id ASC
                 LIMIT 5"
            );
            $stmt->execute($params);
            $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($matches)) {
                return ['match_mode' => 'EXACT_LABEL_OR_ORDER', 'units' => $matches];
            }
        }

        // Fallback: torn Snapp label -> resolve barcode/SKU and suggest oldest open return unit
        $variant = $this->resolveBarcodeToVariant($q);
        $fParams = [':sku1' => $variant['sku'], ':sku2' => $variant['sku']];
        if ($vendorId && $vendorId > 0) {
            $fParams[':vid'] = $vendorId;
        }
        $fStmt = $this->db->prepare(
            "SELECT u.id AS unit_id, u.vendor_id, u.order_number, u.ordered_sku, u.shipped_sku,
                    u.substitution_type, u.state, u.label_serial, u.requires_urgent_fbs_recall,
                    v.label AS vendor_label,
                    pv_ord.full_name AS ordered_name, pv_ord.size AS ordered_size, pv_ord.product_id AS ord_product_id, pv_ord.color_id AS ord_color_id,
                    pv_ship.full_name AS shipped_name, pv_ship.size AS shipped_size
             FROM oms_units u
             LEFT JOIN oms_vendors v ON v.id = u.vendor_id
             LEFT JOIN product_variants pv_ord ON pv_ord.sku = u.ordered_sku
             LEFT JOIN product_variants pv_ship ON pv_ship.sku = u.shipped_sku
             WHERE (u.ordered_sku = :sku1 OR u.shipped_sku = :sku2)
               AND u.state IN ('RETURNED_TO_SNAPP','SNAPP_UNEXPLAINED','RETURN_REQUESTED')
               {$whereVendor}
             ORDER BY FIELD(u.state, 'RETURNED_TO_SNAPP','SNAPP_UNEXPLAINED','RETURN_REQUESTED'), u.id ASC
             LIMIT 5"
        );
        $fStmt->execute($fParams);
        $fallbackMatches = $fStmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($fallbackMatches)) {
            throw new OmsNotFoundException("هیچ مرجوعی بازی برای «{$q}» یافت نشد.");
        }
        return ['match_mode' => 'FALLBACK_SKU_FIFO', 'units' => $fallbackMatches];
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
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;
        $idempotencyKey = trim((string) ($params['idempotency_key'] ?? ('ret_' . $unitId . '_' . uniqid('', true))));
        $note = isset($params['note']) ? trim((string) $params['note']) : null;
        $photoDataUrl = isset($params['photo_data']) ? trim((string) $params['photo_data']) : null;

        if ($unitId <= 0) {
            throw new OmsValidationException('unit_id is required.');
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
            if ($actualBarcode === '') {
                throw new OmsValidationException('اسکن بارکد جعبه کفش برگشتی الزامی است.');
            }
            $variant = $this->resolveBarcodeToVariant($actualBarcode);
            $actualSku = $variant['sku'];
        }

        $res = $this->lifecycleService->receivePhysicalReturn([
            'unit_id' => $unitId,
            'actual_scanned_sku' => $actualSku,
            'condition' => $condition,
            'agreed_pezhvak_return' => $agreedPezhvakReturn,
            'refund_pezhvak_fee' => $refundPezhvakFee,
            'is_manager' => $isManager,
            'actor_id' => $actorId,
            'actor_source' => 'PACHIN',
            'idempotency_key' => $idempotencyKey,
            'note' => $note,
        ]);

        $claim = null;
        if ($condition === 'DAMAGED' || $condition === 'QUARANTINE' || $wrongItemClaim) {
            $claimReason = $wrongItemClaim ? 'WRONG_ITEM_RETURNED' : ($condition === 'DAMAGED' ? 'DAMAGED_RETURN' : 'WRONG_ITEM_RETURNED');
            $claim = $this->createClaimDraft(
                (int) ($res['unit']['vendor_id'] ?? 1),
                $unitId,
                $claimReason,
                (float) ($res['unit']['unit_cost'] ?? 0),
                [
                    'condition' => $condition,
                    'wrong_item_claim' => $wrongItemClaim,
                    'actual_scanned_barcode' => $actualBarcode,
                    'note' => $note,
                    'photo_attached' => ($photoDataUrl !== null && $photoDataUrl !== ''),
                    'photo_data' => ($photoDataUrl !== null && strlen($photoDataUrl) <= 200000) ? $photoDataUrl : null,
                ]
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
            throw new OmsValidationException('unit_ids array is required.');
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
                if (!in_array($unit['state'], ['RETURN_REQUESTED', 'RETURNED_TO_SNAPP', 'SNAPP_UNEXPLAINED', 'IN_TRANSIT_TO_SNAPP', 'WITH_COURIER', 'AT_FBS'], true)) {
                    continue;
                }

                $fromState = $unit['state'];
                $this->db->prepare("UPDATE oms_units SET state = 'LOST_SUSPECTED' WHERE id = :uid")->execute([':uid' => $uid]);
                $this->db->prepare(
                    "INSERT INTO oms_unit_state_logs
                        (unit_id, from_state, to_state, trigger_type, ref_id, actor_id, actor_source, note)
                     VALUES (:uid, :from_st, 'LOST_SUSPECTED', 'BARCODE_SCAN', :ref, :aid, 'PACHIN', :note)"
                )->execute([
                    ':uid' => $uid,
                    ':from_st' => $fromState,
                    ':ref' => 'BATCH_LOST:' . $uid,
                    ':aid' => $actorId,
                    ':note' => $note,
                ]);

                $claim = $this->createClaimDraft(
                    (int) ($unit['vendor_id'] ?? 1),
                    $uid,
                    'LOST_IN_TRANSIT',
                    (float) ($unit['unit_cost'] ?? 0),
                    ['from_state' => $fromState, 'note' => $note]
                );
                $results[] = ['unit_id' => $uid, 'claim_id' => $claim['id']];
            }

            return ['marked_lost_count' => count($results), 'items' => $results];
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

        $sellableLocs = $this->db->query(
            "SELECT id, code, legacy_warehouse_id, location_type, owner_type
             FROM oms_locations
             WHERE is_sellable_online = 1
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
            throw new OmsValidationException('negative_sku, surplus_sku, and location_code are required.');
        }
        if ($negativeSku === $surplusSku) {
            throw new OmsValidationException('negative_sku and surplus_sku cannot be identical.');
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
            throw new OmsValidationException('sku, location_code, and non-zero delta_qty are required.');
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

    private function resolveSourceLocationForSku(string $sku, ?int $reservationId): array
    {
        if ($reservationId !== null) {
            $rStmt = $this->db->prepare(
                "SELECT l.id, l.code, l.location_type, l.owner_type
                 FROM oms_reservations r
                 INNER JOIN oms_locations l ON l.id = r.location_id
                 WHERE r.id = :rid AND r.status = 'ACTIVE'
                 LIMIT 1"
            );
            $rStmt->execute([':rid' => $reservationId]);
            $resLoc = $rStmt->fetch(PDO::FETCH_ASSOC);
            if ($resLoc) {
                return [
                    'id' => (int) $resLoc['id'],
                    'code' => $resLoc['code'],
                    'location_type' => $resLoc['location_type'],
                    'owner_type' => $resLoc['owner_type'],
                ];
            }
        }

        $stmt = $this->db->prepare(
            "SELECT l.id, l.code, l.location_type, l.owner_type,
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
             WHERE l.is_sellable_online = 1
             ORDER BY l.allocation_priority ASC, l.id ASC"
        );
        $stmt->execute([':sku1' => $sku, ':sku2' => $sku, ':sku3' => $sku]);
        $locs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($locs as $l) {
            if (((int) $l['effective_qty'] - (int) $l['locked_qty']) > 0) {
                return [
                    'id' => (int) $l['id'],
                    'code' => $l['code'],
                    'location_type' => $l['location_type'],
                    'owner_type' => $l['owner_type'],
                ];
            }
        }

        $w1 = $this->locationService->getByCode(OmsLocationService::CODE_W1);
        return [
            'id' => (int) $w1['id'],
            'code' => $w1['code'],
            'location_type' => $w1['location_type'],
            'owner_type' => $w1['owner_type'],
        ];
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
            $candidate = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $vendorCode) ?: 'SN', 0, 6))
                . '-' . date('ymd') . '-' . $unitId . '-' . strtoupper(bin2hex(random_bytes(2)));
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
            "INSERT INTO oms_unit_state_logs (unit_id, from_state, to_state, trigger_type, ref_id, actor_id, actor_source, note)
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

    private function loadSnappPanelCredentials(string $sellerCode): ?array
    {
        $cfgFile = __DIR__ . '/../../../pachin_ui/snapp_config.json';
        if (is_file($cfgFile)) {
            $data = json_decode((string) @file_get_contents($cfgFile), true);
            if (is_array($data) && !empty($data['panels'])) {
                foreach ($data['panels'] as $p) {
                    if (($p['seller_code'] ?? '') === $sellerCode && !empty($p['token'])) {
                        return $p;
                    }
                }
            }
        }
        return null;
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
        return match ($code) {
            'W1' => 'پاندا (انبار ۱)',
            'W3' => 'ویانزا (انبار ۳)',
            'W2' => 'پژواک (امانی)',
            'W1_QC' => 'قرنطینه (QC)',
            'W1_DAMAGED' => 'ضایعات / آسیب‌دیده',
            default => $code,
        };
    }
}
