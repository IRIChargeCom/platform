<?php
/**
 * CancellationTrackingService
 *
 * Tracks, classifies, enriches (CRM), and manages operator follow-up for
 * SnappShop cancellations (NORMAL + EXPRESS, including partial item cancellations).
 *
 * STRICT INVARIANTS:
 * - Post-handover cancellations NEVER auto-increment sellable stock (W1) and
 *   NEVER alter Berelian / Pezhvak accounting entries.
 * - Pre-handover restocking is handled exclusively by UnitLifecycleService::cancelUnit();
 *   ack_pre_handover ONLY marks the alert RESOLVED (no double-restock).
 * - All CRM reads/writes operate strictly on the injected $db connection so Sandbox Mode
 *   (dafeir_oms_sandbox) is 100% isolated from live CRM tables.
 * - Never includes pachin_ui/config.php to avoid config conflicts.
 */

require_once __DIR__ . '/OmsDb.php';
require_once __DIR__ . '/OmsExceptions.php';
require_once __DIR__ . '/UnitLifecycleService.php';
require_once __DIR__ . '/SnappInboxService.php';

class CancellationTrackingService
{
    public const BACKFILL_CUTOFF_DAYS = 14;
    public const MANUAL_SYNC_COOLDOWN_SECONDS = 20;
    public const DEFAULT_MAX_PAGES_PER_SYNC = 6;
    public const SNAPPSHOP_API_BASE = 'https://apix.snappshop.ir/automation/v1';

    public const VALID_STAGES = [
        'EXPRESS_POST_HANDOVER',
        'NORMAL_POST_HANDOVER',
        'PRE_HANDOVER',
    ];

    public const VALID_FOLLOWUP_STATUSES = [
        'NEW',
        'CALLED_WAITING_RETURN',
        'MOVED_TO_RETURNS',
        'ESCALATED_TO_CLAIM',
        'RESOLVED',
    ];

    public const VALID_REASON_CODES = [
        'COURIER_NO_SHOW',
        'CUSTOMER_CHANGED_MIND',
        'WRONG_ADDRESS_PHONE',
        'DELAY',
        'SNAPP_SYSTEM_CANCEL',
        'OTHER',
    ];

    public const PRE_HANDOVER_STATES = [
        'RESERVED',
        'PICKED_AND_PACKED',
        'CANCELLED_PRE_PICK',
        'CANCELLED_POST_PICK_RESTOCKED_W1',
    ];

    public const POST_HANDOVER_STATES = [
        'WITH_COURIER',
        'IN_TRANSIT_TO_SNAPP',
        'AT_FBS',
        'FBS_SOLD',
        'DELIVERED',
        'RETURN_REQUESTED',
        'RETURN_IN_TRANSIT',
        'RETURNED_TO_SNAPP',
        'SNAPP_UNEXPLAINED',
        'LOST_SUSPECTED',
    ];

    private PDO $db;
    private UnitLifecycleService $lifecycle;

    public function __construct(PDO $db, ?UnitLifecycleService $lifecycle = null)
    {
        $this->db = $db;
        $this->lifecycle = $lifecycle ?? new UnitLifecycleService($db);
    }

    /**
     * Classify a unit / order into one of the 3 cancellation stages.
     */
    public static function classifyStage(string $deliveryType, ?string $unitState, ?string $handedOverAt = null, ?int $stagingLocationId = null): string
    {
        $dt = strtoupper(trim($deliveryType));
        $isNormal = ($dt === 'NORMAL');
        $state = strtoupper(trim((string) $unitState));

        $hasHandover = !empty($handedOverAt);
        $isPostHandover = false;

        if ($hasHandover) {
            $isPostHandover = true;
        } elseif (in_array($state, self::POST_HANDOVER_STATES, true)) {
            $isPostHandover = true;
        } elseif ($state === 'HANDOVER_PENDING_VERIFICATION' && $stagingLocationId === null) {
            $isPostHandover = true;
        }

        if (!$isPostHandover) {
            return 'PRE_HANDOVER';
        }

        return $isNormal ? 'NORMAL_POST_HANDOVER' : 'EXPRESS_POST_HANDOVER';
    }

    /**
     * Idempotently create (or preserve) a cancellation alert row and sync CRM status.
     * Applies 14-day recency cutoff so old backfill events never trigger NEW urgent banners.
     */
    public function recordAlert(array $data): array
    {
        $vendorId = (int) ($data['vendor_id'] ?? 0);
        $orderNumber = trim((string) ($data['order_number'] ?? ''));
        $eventUuid = trim((string) ($data['snapp_event_uuid'] ?? ''));
        if ($vendorId <= 0 || $orderNumber === '' || $eventUuid === '') {
            throw new OmsValidationException('vendor_id, order_number, and snapp_event_uuid are required for cancellation alert.');
        }

        $sellerCode = trim((string) ($data['seller_code'] ?? ''));
        if ($sellerCode === '') {
            $sellerCode = $this->resolveSellerCodeByVendorId($vendorId);
        }

        $deliveryType = strtoupper(trim((string) ($data['delivery_type'] ?? 'EXPRESS'))) === 'NORMAL' ? 'NORMAL' : 'EXPRESS';
        $cancelStage = strtoupper(trim((string) ($data['cancel_stage'] ?? 'PRE_HANDOVER')));
        if (!in_array($cancelStage, self::VALID_STAGES, true)) {
            $cancelStage = 'PRE_HANDOVER';
        }

        $eventSource = strtoupper(trim((string) ($data['event_source'] ?? 'EVENT_POLL')));
        if (!in_array($eventSource, ['EVENT_POLL', 'WEBHOOK', 'EXPRESS_SAFETY_NET', 'MANUAL_SYNC', 'SANDBOX'], true)) {
            $eventSource = 'EVENT_POLL';
        }

        $orderItemId = isset($data['order_item_id']) && (int) $data['order_item_id'] > 0 ? (int) $data['order_item_id'] : null;
        $sku = isset($data['sku']) && trim((string) $data['sku']) !== '' ? trim((string) $data['sku']) : null;
        $dedupItemKey = trim((string) ($data['dedup_item_key'] ?? ''));
        if ($dedupItemKey === '') {
            $dedupItemKey = $orderItemId !== null ? ('oi:' . $orderItemId) : ($sku !== null ? ('sku:' . $sku) : 'ORDER');
        }
        $dedupItemKey = substr($dedupItemKey, 0, 100);

        $canceledQty = max(1, (int) ($data['canceled_qty'] ?? 1));
        $unitIds = is_array($data['unit_ids'] ?? null) ? array_values(array_unique(array_map('intval', $data['unit_ids']))) : [];
        $unitIdsJson = !empty($unitIds) ? json_encode($unitIds) : null;
        $labelSerial = isset($data['label_serial']) && trim((string) $data['label_serial']) !== '' ? trim((string) $data['label_serial']) : null;
        $unitStateAtCancel = isset($data['unit_state_at_cancel']) && trim((string) $data['unit_state_at_cancel']) !== '' ? trim((string) $data['unit_state_at_cancel']) : null;
        $handedOverAt = SnappInboxService::normalizeTimestamp($data['handed_over_at'] ?? null);
        $canceledAt = SnappInboxService::normalizeTimestamp($data['canceled_at'] ?? null) ?? date('Y-m-d H:i:s');

        $isBackfill = !empty($data['is_backfill']);
        $cutoffTs = time() - (self::BACKFILL_CUTOFF_DAYS * 86400);
        $canceledTs = strtotime($canceledAt) ?: time();
        if ($eventSource !== 'SANDBOX' && ($isBackfill || $canceledTs < $cutoffTs)) {
            $isBackfill = true;
        }

        $followupStatus = $isBackfill ? 'RESOLVED' : 'NEW';
        $followupNote = $isBackfill ? 'backfill (رویداد قدیمی‌تر از ۱۴ روز)' : null;
        $resolvedAt = $isBackfill ? date('Y-m-d H:i:s') : null;

        // If an explicit override was requested (e.g. sandbox tests), respect it
        if (!empty($data['followup_status']) && in_array($data['followup_status'], self::VALID_FOLLOWUP_STATUSES, true)) {
            $followupStatus = $data['followup_status'];
        }


        // Deduplicate across CHANGE_STATUS, CANCELLATION, Express Safety-Net, and History (different UUIDs for same order/SKU)
        $existing = $this->findExistingAlertByOrderAndSku($vendorId, $orderNumber, $sku);
        if ($existing) {
            $exStage = (string) ($existing['cancel_stage'] ?? 'PRE_HANDOVER');
            $isExistingPost = in_array($exStage, ['NORMAL_POST_HANDOVER', 'EXPRESS_POST_HANDOVER'], true);
            $isIncomingPost = in_array($cancelStage, ['NORMAL_POST_HANDOVER', 'EXPRESS_POST_HANDOVER'], true);
            // NEVER downgrade an existing POST_HANDOVER alert back to PRE_HANDOVER
            $finalStage = ($isExistingPost && !$isIncomingPost) ? $exStage : ($isIncomingPost ? $cancelStage : $exStage);
            $finalState = ($isExistingPost && !$isIncomingPost) ? (string) ($existing['unit_state_at_cancel'] ?? '') : ($unitStateAtCancel ?? (string) ($existing['unit_state_at_cancel'] ?? ''));

            $this->db->prepare(
                "UPDATE oms_cancellation_alerts
                 SET sku = COALESCE(NULLIF(sku, ''), NULLIF(:sku, '')),
                     order_item_id = COALESCE(order_item_id, :oiid),
                     canceled_qty = GREATEST(canceled_qty, :cqty),
                     unit_ids_json = COALESCE(unit_ids_json, :uids),
                     label_serial = COALESCE(NULLIF(label_serial, ''), :lbl),
                     handed_over_at = COALESCE(handed_over_at, :hdt),
                     cancel_stage = :stage,
                     unit_state_at_cancel = COALESCE(NULLIF(:ust, ''), unit_state_at_cancel)
                 WHERE id = :id"
            )->execute([
                ':sku' => (string) ($sku ?? ''),
                ':oiid' => $orderItemId,
                ':cqty' => $canceledQty,
                ':uids' => $unitIdsJson,
                ':lbl' => $labelSerial,
                ':hdt' => $handedOverAt,
                ':stage' => $finalStage,
                ':ust' => $finalState,
                ':id' => (int) $existing['id'],
            ]);

            return [
                'inserted' => false,
                'duplicate' => true,
                'id' => (int) $existing['id'],
                'cancel_stage' => $finalStage,
                'followup_status' => (string) $existing['followup_status'],
                'is_backfill' => $isBackfill,
            ];
        }

        $stmt = $this->db->prepare(
            "INSERT INTO oms_cancellation_alerts
                (vendor_id, seller_code, order_number, delivery_type, cancel_stage, snapp_event_uuid, dedup_item_key,
                 event_source, sku, order_item_id, canceled_qty, unit_ids_json, label_serial, unit_state_at_cancel,
                 handed_over_at, canceled_at, followup_status, followup_note, resolved_at)
             VALUES
                (:vid, :scode, :onum, :dtype, :stage, :euuid, :dkey,
                 :esrc, :sku, :oiid, :cqty, :uids, :lbl, :ust,
                 :hdt, :cdt, :fst, :fnote, :rdt)
             ON DUPLICATE KEY UPDATE
                id = LAST_INSERT_ID(id)"
        );
        $stmt->execute([
            ':vid' => $vendorId,
            ':scode' => $sellerCode !== '' ? $sellerCode : null,
            ':onum' => $orderNumber,
            ':dtype' => $deliveryType,
            ':stage' => $cancelStage,
            ':euuid' => substr($eventUuid, 0, 128),
            ':dkey' => $dedupItemKey,
            ':esrc' => $eventSource,
            ':sku' => $sku,
            ':oiid' => $orderItemId,
            ':cqty' => $canceledQty,
            ':uids' => $unitIdsJson,
            ':lbl' => $labelSerial,
            ':ust' => $unitStateAtCancel,
            ':hdt' => $handedOverAt,
            ':cdt' => $canceledAt,
            ':fst' => $followupStatus,
            ':fnote' => $followupNote,
            ':rdt' => $resolvedAt,
        ]);

        $inserted = ($stmt->rowCount() === 1);
        $alertId = (int) $this->db->lastInsertId();

        // Sync CRM order status = 'canceled' strictly on $this->db (sandbox-safe)
        if ($inserted && !$isBackfill) {
            $this->syncCrmOrderCanceled($orderNumber, $canceledAt, $cancelStage);
        }

        // Auto-enrich missing SKU / product info from Snapp order details (never inside fast webhook or sandbox)
        if (
            $sku === null
            && !$isBackfill
            && !OmsDb::isSandbox($this->db)
            && !in_array($eventSource, ['WEBHOOK', 'SANDBOX'], true)
        ) {
            $this->enrichAlertFromSnappOrderDetails($alertId);
        }

        return [
            'inserted' => $inserted,
            'duplicate' => !$inserted,
            'id' => $alertId,
            'cancel_stage' => $cancelStage,
            'followup_status' => $followupStatus,
            'is_backfill' => $isBackfill,
        ];
    }

    /**
     * Counts for header KPI pill, urgent banner, and Operator Desk topbar badge.
     */
    public function getSummaryCounts(): array
    {
        if (!$this->tableExists('oms_cancellation_alerts')) {
            return [
                'open_post_handover_total' => 0,
                'express_open' => 0,
                'normal_open' => 0,
                'express_new_urgent' => 0,
                'pre_handover_open' => 0,
                'last_sync_at' => null,
            ];
        }

        $sql = "
            SELECT
                SUM(CASE WHEN cancel_stage = 'EXPRESS_POST_HANDOVER' AND followup_status <> 'RESOLVED' THEN 1 ELSE 0 END) AS express_open,
                SUM(CASE WHEN cancel_stage = 'EXPRESS_POST_HANDOVER' AND followup_status = 'NEW' THEN 1 ELSE 0 END) AS express_new_urgent,
                SUM(CASE WHEN cancel_stage = 'NORMAL_POST_HANDOVER' AND followup_status <> 'RESOLVED' THEN 1 ELSE 0 END) AS normal_open,
                SUM(CASE WHEN cancel_stage = 'PRE_HANDOVER' AND followup_status <> 'RESOLVED' THEN 1 ELSE 0 END) AS pre_handover_open
            FROM oms_cancellation_alerts
        ";
        $row = $this->db->query($sql)->fetch(PDO::FETCH_ASSOC) ?: [];
        $expressOpen = (int) ($row['express_open'] ?? 0);
        $normalOpen = (int) ($row['normal_open'] ?? 0);

        $lastSyncAt = null;
        if ($this->tableExists('oms_snapp_poll_cursors')) {
            $lastSyncAt = $this->db->query(
                "SELECT GREATEST(COALESCE(MAX(last_events_poll_at), '1970-01-01'), COALESCE(MAX(last_express_sync_at), '1970-01-01')) FROM oms_snapp_poll_cursors"
            )->fetchColumn() ?: null;
            if ($lastSyncAt === '1970-01-01 00:00:00' || $lastSyncAt === '1970-01-01') {
                $lastSyncAt = null;
            }
        }

        return [
            'open_post_handover_total' => $expressOpen + $normalOpen,
            'express_open' => $expressOpen,
            'normal_open' => $normalOpen,
            'express_new_urgent' => (int) ($row['express_new_urgent'] ?? 0),
            'pre_handover_open' => (int) ($row['pre_handover_open'] ?? 0),
            'last_sync_at' => $lastSyncAt,
        ];
    }

    /**
     * List cancellation alerts enriched with product info and CRM customer/courier data.
     */
    public function listAlerts(array $filters = [], bool $includePhone = true): array
    {
        if (!$this->tableExists('oms_cancellation_alerts')) {
            return ['items' => [], 'total' => 0, 'counts' => $this->getSummaryCounts()];
        }

        $where = ['1=1'];
        $params = [];

        $stage = strtoupper(trim((string) ($filters['cancel_stage'] ?? '')));
        if ($stage !== '' && in_array($stage, self::VALID_STAGES, true)) {
            $where[] = 'a.cancel_stage = :stage';
            $params[':stage'] = $stage;
        }

        $vendorId = isset($filters['vendor_id']) ? (int) $filters['vendor_id'] : 0;
        if ($vendorId > 0) {
            $where[] = 'a.vendor_id = :vid';
            $params[':vid'] = $vendorId;
        }

        $followupStatus = strtoupper(trim((string) ($filters['followup_status'] ?? '')));
        if ($followupStatus === 'OPEN') {
            $where[] = "a.followup_status <> 'RESOLVED'";
        } elseif ($followupStatus !== '' && in_array($followupStatus, self::VALID_FOLLOWUP_STATUSES, true)) {
            $where[] = 'a.followup_status = :fst';
            $params[':fst'] = $followupStatus;
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = '(a.order_number LIKE :q OR a.sku LIKE :q OR a.label_serial LIKE :q OR a.order_number IN (SELECT o.order_number FROM crm_orders o LEFT JOIN crm_customers c ON c.id = o.customer_id WHERE c.phone LIKE :q2 OR c.full_name LIKE :q2))';
            $params[':q'] = "%{$search}%";
            $params[':q2'] = "%{$search}%";
        }

        $limit = max(1, min(300, (int) ($filters['limit'] ?? 100)));
        $whereSql = implode(' AND ', $where);

        $sql = "
            SELECT
                a.*,
                v.vendor_code,
                v.label AS vendor_label,
                pv.size AS variant_size,
                CONCAT_WS(' - ', b.name, m.name, col.name) AS product_title
            FROM oms_cancellation_alerts a
            LEFT JOIN oms_vendors v ON v.id = a.vendor_id
            LEFT JOIN product_variants pv ON pv.sku = a.sku
            LEFT JOIN products p ON p.id = pv.product_id
            LEFT JOIN models m ON m.id = p.model_id
            LEFT JOIN brands b ON b.id = m.brand_id
            LEFT JOIN colors col ON col.id = pv.color_id
            WHERE {$whereSql}
            ORDER BY
                FIELD(a.followup_status, 'NEW', 'CALLED_WAITING_RETURN', 'MOVED_TO_RETURNS', 'ESCALATED_TO_CLAIM', 'RESOLVED') ASC,
                a.canceled_at DESC,
                a.id DESC
            LIMIT {$limit}
        ";


        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Batch-enrich with CRM data strictly from $this->db (sandbox-safe)
        $orderNumbers = array_values(array_unique(array_filter(array_column($rows, 'order_number'))));
        $crmMap = $this->getSavedCrmMap($orderNumbers);

        $nowTs = time();
        $items = [];
        foreach ($rows as $r) {
            $on = (string) $r['order_number'];
            $crm = $crmMap[$on] ?? [];
            $refTime = $r['handed_over_at'] ?: $r['canceled_at'];
            $daysElapsed = $refTime ? max(0, (int) floor(($nowTs - (strtotime((string) $refTime) ?: $nowTs)) / 86400)) : 0;

            $phone = (string) ($crm['customer_phone'] ?? '');
            if (!$includePhone && $phone !== '') {
                $phone = '***';
            }

            $items[] = [
                'id' => (int) $r['id'],
                'vendor_id' => (int) $r['vendor_id'],
                'vendor_code' => (string) ($r['vendor_code'] ?? $r['seller_code'] ?? ''),
                'vendor_label' => (string) ($r['vendor_label'] ?? $r['seller_code'] ?? ''),
                'order_number' => $on,
                'delivery_type' => (string) $r['delivery_type'],
                'cancel_stage' => (string) $r['cancel_stage'],
                'event_source' => (string) $r['event_source'],
                'sku' => (string) ($r['sku'] ?? ''),
                'product_title' => trim((string) ($r['product_title'] ?? '')),
                'variant_size' => (string) ($r['variant_size'] ?? ''),
                'canceled_qty' => (int) $r['canceled_qty'],
                'unit_ids' => $r['unit_ids_json'] ? (json_decode((string) $r['unit_ids_json'], true) ?: []) : [],
                'label_serial' => (string) ($r['label_serial'] ?? ''),
                'unit_state_at_cancel' => (string) ($r['unit_state_at_cancel'] ?? ''),
                'handed_over_at' => $r['handed_over_at'] ?: ($crm['delivered_at'] ?? null),
                'canceled_at' => $r['canceled_at'],
                'days_elapsed' => $daysElapsed,
                'followup_status' => (string) $r['followup_status'],
                'customer_reason_code' => $r['customer_reason_code'],
                'followup_note' => $r['followup_note'],
                'followup_by_username' => $r['followup_by_username'],
                'followup_at' => $r['followup_at'],
                'resolved_at' => $r['resolved_at'],
                'customer_name' => (string) ($crm['customer_name'] ?? ''),
                'customer_mobile' => $phone,
                'customer_mobile_missing' => empty($crm['customer_phone']),
                'address_area' => (string) ($crm['address_area'] ?? ''),
                'biker_name' => (string) ($crm['biker_name'] ?? ''),
                'biker_phone' => $includePhone ? (string) ($crm['biker_phone'] ?? '') : '',
                'crm_notes' => (string) ($crm['notes'] ?? ''),
            ];
        }

        return [
            'items' => $items,
            'total' => count($items),
            'counts' => $this->getSummaryCounts(),
        ];
    }

    public function logFollowup(int $alertId, string $reasonCode, string $note, string $status, ?int $actorId, ?string $actorUsername): array
    {
        $reasonCode = strtoupper(trim($reasonCode));
        if (!in_array($reasonCode, self::VALID_REASON_CODES, true)) {
            throw new OmsValidationException('کد علت کنسلی معتبر نیست.');
        }
        $status = strtoupper(trim($status ?: 'CALLED_WAITING_RETURN'));
        if (!in_array($status, ['CALLED_WAITING_RETURN', 'RESOLVED'], true)) {
            $status = 'CALLED_WAITING_RETURN';
        }
        $note = trim($note);
        if ($status === 'RESOLVED' && $note === '') {
            throw new OmsValidationException('برای مختومه کردن هشدار، ثبت یادداشت الزامی است.');
        }

        $alert = $this->getAlertOrFail($alertId);

        $stmt = $this->db->prepare(
            "UPDATE oms_cancellation_alerts
             SET customer_reason_code = :reason,
                 followup_note = :note,
                 followup_status = :st,
                 followup_by_user_id = :uid,
                 followup_by_username = :uname,
                 followup_at = NOW(),
                 resolved_at = IF(:st_chk = 'RESOLVED', NOW(), resolved_at)
             WHERE id = :id"
        );
        $stmt->execute([
            ':reason' => $reasonCode,
            ':note' => $note !== '' ? $note : null,
            ':st' => $status,
            ':st_chk' => $status,
            ':uid' => $actorId,
            ':uname' => $actorUsername,
            ':id' => $alertId,
        ]);

        return ['success' => true, 'alert_id' => $alertId, 'followup_status' => $status, 'order_number' => $alert['order_number']];
    }

    /**
     * Move post-handover unit(s) into Station 3 expected returns queue (RETURNED_TO_SNAPP).
     * NEVER increments W1 stock and NEVER alters Berelian/Pezhvak accounting.
     */
    public function moveToReturns(int $alertId, ?int $actorId, ?string $actorUsername, ?string $note = null): array
    {
        return OmsDb::transactional($this->db, function () use ($alertId, $actorId, $actorUsername, $note): array {
            $alert = $this->getAlertOrFail($alertId, true);
            $unitIds = $this->extractUnitIds($alert);
            $movedIds = [];

            foreach ($unitIds as $uid) {
                $u = $this->lifecycle->getUnit($uid);
                if ($u['state'] === 'RETURNED_TO_SNAPP') {
                    $movedIds[] = $uid;
                    continue;
                }
                if (in_array($u['state'], ['WITH_COURIER', 'IN_TRANSIT_TO_SNAPP', 'HANDOVER_PENDING_VERIFICATION', 'AT_FBS', 'FBS_SOLD', 'DELIVERED', 'RETURN_REQUESTED'], true)) {
                    $this->lifecycle->markReturnConfirmed(
                        $uid,
                        "cancel_alert_to_ret:{$alertId}:u{$uid}",
                        $actorId,
                        $note ?: "انتقال از تب کنسلی‌ها (alert #{$alertId}) به انتظار مرجوعی ایستگاه ۳",
                        'PACHIN'
                    );
                    $movedIds[] = $uid;
                }
            }

            $this->db->prepare(
                "UPDATE oms_cancellation_alerts
                 SET followup_status = 'MOVED_TO_RETURNS',
                     followup_note = COALESCE(NULLIF(:note, ''), followup_note),
                     followup_by_user_id = :uid,
                     followup_by_username = :uname,
                     followup_at = NOW()
                 WHERE id = :id"
            )->execute([
                ':note' => trim((string) $note),
                ':uid' => $actorId,
                ':uname' => $actorUsername,
                ':id' => $alertId,
            ]);

            return [
                'success' => true,
                'alert_id' => $alertId,
                'moved_unit_ids' => $movedIds,
                'followup_status' => 'MOVED_TO_RETURNS',
            ];
        });
    }

    /**
     * Escalate overdue post-handover unit(s) to Station 4 (LOST_SUSPECTED -> Snapp claim).
     * NEVER increments W1 stock.
     */
    public function escalateToClaim(int $alertId, ?int $actorId, ?string $actorUsername, ?string $note = null): array
    {
        return OmsDb::transactional($this->db, function () use ($alertId, $actorId, $actorUsername, $note): array {
            $alert = $this->getAlertOrFail($alertId, true);
            $unitIds = $this->extractUnitIds($alert);
            $escalatedIds = [];

            foreach ($unitIds as $uid) {
                $u = $this->lifecycle->getUnit($uid);
                $from = $u['state'];
                if ($from === 'LOST_SUSPECTED') {
                    $escalatedIds[] = $uid;
                    continue;
                }
                if (in_array($from, ['IN_TRANSIT_TO_SNAPP', 'AT_FBS', 'RETURNED_TO_SNAPP', 'RETURN_REQUESTED', 'WITH_COURIER', 'DELIVERED'], true)) {
                    $this->db->prepare("UPDATE oms_units SET state = 'LOST_SUSPECTED' WHERE id = :id")->execute([':id' => $uid]);
                    $this->db->prepare(
                        "INSERT INTO oms_unit_state_logs
                            (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_username, actor_source, note)
                         VALUES
                            (:uid, :fst, 'LOST_SUSPECTED', 'MANAGER_ACTION', :ref, :aid, :auname, 'PACHIN', :note)"
                    )->execute([
                        ':uid' => $uid,
                        ':fst' => $from,
                        ':ref' => "CANCEL_CLAIM_ESC:{$alertId}:u{$uid}",
                        ':aid' => $actorId,
                        ':auname' => $actorUsername,
                        ':note' => trim((string) $note) ?: "ارجاع از تب کنسلی‌ها (alert #{$alertId}) به خسارت اسنپ",
                    ]);
                    $escalatedIds[] = $uid;
                }
            }

            $this->db->prepare(
                "UPDATE oms_cancellation_alerts
                 SET followup_status = 'ESCALATED_TO_CLAIM',
                     followup_note = COALESCE(NULLIF(:note, ''), followup_note),
                     followup_by_user_id = :uid,
                     followup_by_username = :uname,
                     followup_at = NOW()
                 WHERE id = :id"
            )->execute([
                ':note' => trim((string) $note),
                ':uid' => $actorId,
                ':uname' => $actorUsername,
                ':id' => $alertId,
            ]);

            return [
                'success' => true,
                'alert_id' => $alertId,
                'escalated_unit_ids' => $escalatedIds,
                'followup_status' => 'ESCALATED_TO_CLAIM',
            ];
        });
    }

    /**
     * Resolve an alert (requires non-empty note).
     */
    public function resolveAlert(int $alertId, string $note, ?int $actorId, ?string $actorUsername): array
    {
        $note = trim($note);
        if ($note === '') {
            throw new OmsValidationException('برای مختومه کردن هشدار، ثبت یادداشت الزامی است.');
        }
        $this->getAlertOrFail($alertId);
        $this->db->prepare(
            "UPDATE oms_cancellation_alerts
             SET followup_status = 'RESOLVED',
                 followup_note = :note,
                 followup_by_user_id = :uid,
                 followup_by_username = :uname,
                 followup_at = NOW(),
                 resolved_at = NOW()
             WHERE id = :id"
        )->execute([
            ':note' => $note,
            ':uid' => $actorId,
            ':uname' => $actorUsername,
            ':id' => $alertId,
        ]);

        return ['success' => true, 'alert_id' => $alertId, 'followup_status' => 'RESOLVED'];
    }

    /**
     * Pre-handover acknowledgement ONLY.
     * STRICT RULE: UnitLifecycleService::cancelUnit() already handled any W1/shelf restock.
     * This method MUST NOT modify stock or accounting again.
     */
    public function acknowledgePreHandover(int $alertId, ?int $actorId, ?string $actorUsername): array
    {
        $alert = $this->getAlertOrFail($alertId);
        if ($alert['cancel_stage'] !== 'PRE_HANDOVER') {
            throw new OmsValidationException('این عملیات فقط برای کنسلی‌های پیش از تحویل مجاز است.');
        }
        $this->db->prepare(
            "UPDATE oms_cancellation_alerts
             SET followup_status = 'RESOLVED',
                 followup_note = COALESCE(followup_note, 'تایید بازگشت کالا به قفسه توسط اپراتور'),
                 followup_by_user_id = :uid,
                 followup_by_username = :uname,
                 followup_at = NOW(),
                 resolved_at = NOW()
             WHERE id = :id"
        )->execute([
            ':uid' => $actorId,
            ':uname' => $actorUsername,
            ':id' => $alertId,
        ]);

        return ['success' => true, 'alert_id' => $alertId, 'followup_status' => 'RESOLVED'];
    }

    /**
     * Auto-resolve open cancellation alerts linked to a physically received unit in Station 3.
     */
    public function autoResolveAlertsForReceivedUnit(int $unitId, ?string $orderNumber, ?int $actorId = null): int
    {
        if (!$this->tableExists('oms_cancellation_alerts')) {
            return 0;
        }
        $sql = "
            SELECT id, unit_ids_json
            FROM oms_cancellation_alerts
            WHERE followup_status <> 'RESOLVED'
              AND cancel_stage IN ('EXPRESS_POST_HANDOVER', 'NORMAL_POST_HANDOVER')
              AND (order_number = :onum OR unit_ids_json LIKE :uid_like)
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':onum' => (string) $orderNumber,
            ':uid_like' => '%' . $unitId . '%',
        ]);
        $resolved = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $uids = $row['unit_ids_json'] ? (json_decode((string) $row['unit_ids_json'], true) ?: []) : [];
            if (in_array($unitId, array_map('intval', $uids), true) || empty($uids)) {
                $this->db->prepare(
                    "UPDATE oms_cancellation_alerts
                     SET followup_status = 'RESOLVED',
                         followup_note = CONCAT(COALESCE(CONCAT(followup_note, ' | '), ''), 'دریافت فیزیکی در ایستگاه ۳ (واحد #', :uid, ')'),
                         followup_by_user_id = COALESCE(:aid, followup_by_user_id),
                         resolved_at = NOW()
                     WHERE id = :id"
                )->execute([':uid' => $unitId, ':aid' => $actorId, ':id' => (int) $row['id']]);
                $resolved++;
            }
        }
        return $resolved;
    }

    /**
     * Save or update customer mobile for an Express canceled order strictly on $this->db (sandbox-safe).
     */
    public function saveCustomerMobile(string $orderNumber, int $vendorId, string $mobile): array
    {
        $orderNumber = trim($orderNumber);
        $normalized = self::normalizeIranianMobile($mobile);
        if ($orderNumber === '' || !preg_match('/^09\d{9}$/', $normalized)) {
            throw new OmsValidationException('شماره موبایل معتبر نیست (باید با 09 شروع شود و ۱۱ رقم باشد).');
        }

        $sellerCode = $this->resolveSellerCodeByVendorId($vendorId);

        OmsDb::transactional($this->db, function () use ($orderNumber, $normalized, $sellerCode): void {
            if ($this->tableExists('snapp_customers')) {
                $chk = $this->db->prepare("SELECT id FROM snapp_customers WHERE order_number = :onum ORDER BY id DESC LIMIT 1");
                $chk->execute([':onum' => $orderNumber]);
                $sid = $chk->fetchColumn();
                if ($sid) {
                    $this->db->prepare("UPDATE snapp_customers SET customer_phone = :ph WHERE id = :id")
                        ->execute([':ph' => $normalized, ':id' => (int) $sid]);
                } else {
                    $this->db->prepare(
                        "INSERT INTO snapp_customers (order_number, customer_phone, customer_name)
                         VALUES (:onum, :ph, :cname)"
                    )->execute([
                        ':onum' => $orderNumber,
                        ':ph' => $normalized,
                        ':cname' => 'مشتری اسنپ',
                    ]);
                }
            }

            if ($this->tableExists('crm_customers') && $this->tableExists('crm_orders')) {
                $cStmt = $this->db->prepare("SELECT id FROM crm_customers WHERE phone = :ph LIMIT 1");
                $cStmt->execute([':ph' => $normalized]);
                $custId = $cStmt->fetchColumn();
                if (!$custId) {
                    $this->db->prepare(
                        "INSERT INTO crm_customers (phone, full_name, city, province, channels_used, created_at, updated_at)
                         VALUES (:ph, 'مشتری اسنپ', 'تهران', 'تهران', 'snapp_shop', NOW(), NOW())"
                    )->execute([':ph' => $normalized]);
                    $custId = (int) $this->db->lastInsertId();
                } else {
                    $custId = (int) $custId;
                }

                $oStmt = $this->db->prepare("SELECT id, customer_id FROM crm_orders WHERE channel = 'snapp_shop' AND order_number = :onum LIMIT 1");
                $oStmt->execute([':onum' => $orderNumber]);
                $ord = $oStmt->fetch(PDO::FETCH_ASSOC);
                if ($ord) {
                    $oldCustId = (int) ($ord['customer_id'] ?? 0);
                    $this->db->prepare("UPDATE crm_orders SET customer_id = :cid WHERE id = :id")
                        ->execute([':cid' => $custId, ':id' => (int) $ord['id']]);
                    if ($oldCustId > 0 && $oldCustId !== $custId) {
                        $this->recalcCrmCustomerTotals($oldCustId);
                    }
                } else {
                    $meta = json_encode(['seller_code' => $sellerCode, 'source_note' => 'cancellation_quick_mobile'], JSON_UNESCAPED_UNICODE);
                    $this->db->prepare(
                        "INSERT INTO crm_orders (customer_id, channel, order_number, status, meta_data, created_at)
                         VALUES (:cid, 'snapp_shop', :onum, 'canceled', :meta, NOW())"
                    )->execute([':cid' => $custId, ':onum' => $orderNumber, ':meta' => $meta]);
                }
                $this->recalcCrmCustomerTotals($custId);
            }
        });

        return ['success' => true, 'order_number' => $orderNumber, 'customer_mobile' => $normalized];
    }

    /**
     * Poll SnappShop /orders/events (cursor-paginated, rate-limit aware, page-capped)
     * plus secondary Express canceled/nfc/auto_nfc safety net.
     */
    public function syncVendorCancellations(
        int $vendorId,
        bool $isManual = false,
        int $maxPages = self::DEFAULT_MAX_PAGES_PER_SYNC,
        bool $includeExpressSafetyNet = true
    ): array {
        if (OmsDb::isSandbox($this->db)) {
            return [
                'vendor_id' => $vendorId,
                'sandbox' => true,
                'message' => 'در محیط آموزش (Sandbox) استعلام زنده از اسنپ انجام نمی‌شود؛ از دکمه‌های شبیه‌سازی کنسلی استفاده کنید.',
                'events_processed' => 0,
                'alerts_created' => 0,
                'has_more' => false,
            ];
        }

        $panelCfg = $this->loadSnappPanelConfigByVendorId($vendorId);
        if (!$panelCfg || empty($panelCfg['token']) || empty($panelCfg['seller_code'])) {
            throw new OmsValidationException("تنظیمات توکن اسنپ برای پنل #{$vendorId} در snapp_config.json یافت نشد.");
        }

        $sellerCode = (string) $panelCfg['seller_code'];
        $token = (string) $panelCfg['token'];
        $userAgent = (string) ($panelCfg['api_user_agent'] ?: 'SnappShop-Automation/2.5');

        $cursorRow = $this->getOrCreateCursorRow($vendorId);
        if ($isManual && !empty($cursorRow['last_manual_sync_at']) && $cursorRow['manual_elapsed_sec'] !== null) {
            $elapsed = (int) $cursorRow['manual_elapsed_sec'];
            if ($elapsed >= 0 && $elapsed < self::MANUAL_SYNC_COOLDOWN_SECONDS) {
                $wait = self::MANUAL_SYNC_COOLDOWN_SECONDS - $elapsed;
                return [
                    'vendor_id' => $vendorId,
                    'seller_code' => $sellerCode,
                    'cooldown' => true,
                    'retry_after_seconds' => $wait,
                    'message' => "لطفاً {$wait} ثانیه تا استعلام بعدی صبر کنید.",
                    'events_processed' => 0,
                    'alerts_created' => 0,
                    'has_more' => false,
                ];
            }
        }

        if ($isManual) {
            $this->db->prepare("UPDATE oms_snapp_poll_cursors SET last_manual_sync_at = NOW() WHERE vendor_id = :vid")
                ->execute([':vid' => $vendorId]);
        }

        require_once __DIR__ . '/SnappEventProcessorService.php';
        $processor = new SnappEventProcessorService($this->db);

        $cursor = $cursorRow['events_cursor'] ?: null;
        $pagesFetched = 0;
        $eventsProcessed = 0;
        $alertsCreated = 0;
        $hasMore = false;
        $rateLimited = false;
        $maxPages = max(1, min(15, $maxPages));

        // 1. Primary Source: GET /vendors/{vendor_id}/orders/events
        while ($pagesFetched < $maxPages) {
            $query = ['limit' => 50];
            if ($cursor !== null && $cursor !== '') {
                $query['cursor'] = $cursor;
            }
            $url = self::SNAPPSHOP_API_BASE . "/vendors/{$sellerCode}/orders/events?" . http_build_query($query);
            $resp = $this->snappGetJson($url, $token, $userAgent);
            $pagesFetched++;

            if ($resp['http_code'] === 429) {
                $rateLimited = true;
                $retryAfter = (string) ($resp['retry_after'] ?? '60');
                $this->db->prepare(
                    "UPDATE oms_snapp_poll_cursors SET last_sync_status = 'RATE_LIMITED', last_error = :err WHERE vendor_id = :vid"
                )->execute([':err' => "HTTP 429 Retry-After: {$retryAfter}", ':vid' => $vendorId]);
                break;
            }

            if ($resp['http_code'] < 200 || $resp['http_code'] >= 300 || !is_array($resp['data'])) {
                $err = substr((string) ($resp['error'] ?: "HTTP {$resp['http_code']}"), 0, 240);
                $this->db->prepare(
                    "UPDATE oms_snapp_poll_cursors SET last_sync_status = 'ERROR', last_error = :err WHERE vendor_id = :vid"
                )->execute([':err' => $err, ':vid' => $vendorId]);
                throw new OmsDomainException("خطا در دریافت رویدادهای اسنپ ({$sellerCode}): {$err}", 502, 'SNAPP_API_ERROR');
            }

            $body = $resp['data'];
            $events = (isset($body['data']) && is_array($body['data']))
                ? (array_is_list($body['data']) ? $body['data'] : ($body['data']['events'] ?? []))
                : ($body['events'] ?? []);
            if (!is_array($events)) {
                $events = [];
            }

            foreach ($events as $ev) {
                if (!is_array($ev)) {
                    continue;
                }
                $evType = strtoupper(trim((string) ($ev['event_type'] ?? $ev['type'] ?? '')));
                $newStatus = strtoupper(trim((string) ($ev['new_status'] ?? $ev['status'] ?? $ev['data']['new_status'] ?? '')));
                $isCancelEvent = ($evType === 'CANCELLATION')
                    || ($evType === 'CHANGE_STATUS' && in_array($newStatus, ['CANCELED', 'CANCELLED'], true));

                if (!$isCancelEvent) {
                    continue;
                }

                $ev['vendor_id'] = $vendorId;
                $ev['event_source'] = $isManual ? 'MANUAL_SYNC' : 'EVENT_POLL';
                $res = $processor->ingestAndProcessEvent($ev);
                $eventsProcessed++;
                if (!empty($res['cancellation_alerts_created'])) {
                    $alertsCreated += (int) $res['cancellation_alerts_created'];
                }
            }

            $pagination = is_array($body['meta']['pagination'] ?? null) ? $body['meta']['pagination'] : [];
            $nextCursor = (string) ($pagination['next_cursor'] ?? $body['meta']['next_cursor'] ?? $body['data']['next_cursor'] ?? $body['next_cursor'] ?? '');
            if ($nextCursor === '') {
                $nextLink = (string) ($pagination['links']['next'] ?? $body['links']['next'] ?? '');
                if ($nextLink !== '') {
                    $qStr = (string) (parse_url($nextLink, PHP_URL_QUERY) ?? '');
                    if ($qStr !== '') {
                        parse_str($qStr, $qArr);
                        if (!empty($qArr['cursor'])) {
                            $nextCursor = (string) $qArr['cursor'];
                        }
                    }
                }
            }
            $hasMore = !empty($pagination['has_more'] ?? $body['meta']['has_more'] ?? $body['data']['has_more'] ?? $body['has_more'] ?? ($nextCursor !== ''));

            if ($nextCursor !== '') {
                $cursor = $nextCursor;
                $this->db->prepare(
                    "UPDATE oms_snapp_poll_cursors SET events_cursor = :cur, last_events_poll_at = NOW(), last_sync_status = 'OK', last_error = NULL WHERE vendor_id = :vid"
                )->execute([':cur' => $cursor, ':vid' => $vendorId]);
            } else {
                $this->db->prepare(
                    "UPDATE oms_snapp_poll_cursors SET last_events_poll_at = NOW(), last_sync_status = 'OK', last_error = NULL WHERE vendor_id = :vid"
                )->execute([':vid' => $vendorId]);
            }

            if (!$hasMore || $nextCursor === '') {
                break;
            }
        }

        // 2. Secondary Safety Net: GET /vendors/{vendor_id}/orders/express?status[]=canceled&status[]=nfc&status[]=auto_nfc
        $safetyAlerts = 0;
        if ($includeExpressSafetyNet && !$rateLimited) {
            $sUrl = self::SNAPPSHOP_API_BASE . "/vendors/{$sellerCode}/orders/express?status[]=canceled&status[]=nfc&status[]=auto_nfc&page=1&per_page=100";
            $sResp = $this->snappGetJson($sUrl, $token, $userAgent);
            if ($sResp['http_code'] >= 200 && $sResp['http_code'] < 300 && is_array($sResp['data'])) {
                $orders = $sResp['data']['data']['orders'] ?? $sResp['data']['orders'] ?? $sResp['data']['data'] ?? [];
                if (is_array($orders)) {
                    foreach ($orders as $ord) {
                        if (!is_array($ord) || empty($ord['order_number'])) {
                            continue;
                        }
                        $oNum = trim((string) $ord['order_number']);
                        $oStatus = strtolower(trim((string) ($ord['status'] ?? 'canceled')));
                        $evUuid = "safety:express:{$oNum}:{$oStatus}";
                        $canceledAt = SnappInboxService::normalizeTimestamp($ord['updated_at'] ?? $ord['delivery_start_time'] ?? null) ?? date('Y-m-d H:i:s');

                        $uRows = $this->db->prepare("SELECT id, state, ordered_sku, label_serial, handed_over_at, staging_location_id FROM oms_units WHERE vendor_id = :vid AND order_number = :onum");
                        $uRows->execute([':vid' => $vendorId, ':onum' => $oNum]);
                        $units = $uRows->fetchAll(PDO::FETCH_ASSOC);

                        $firstUnit = $units[0] ?? null;
                        $stage = $firstUnit
                            ? self::classifyStage('EXPRESS', $firstUnit['state'], $firstUnit['handed_over_at'], isset($firstUnit['staging_location_id']) ? (int) $firstUnit['staging_location_id'] : null)
                            : 'PRE_HANDOVER';

                        // Skip creating noisy PRE_HANDOVER safety-net rows for old orders not even in OMS
                        if (!$firstUnit && (time() - (strtotime($canceledAt) ?: time())) > self::BACKFILL_CUTOFF_DAYS * 86400) {
                            continue;
                        }

                        $rec = $this->recordAlert([
                            'vendor_id' => $vendorId,
                            'seller_code' => $sellerCode,
                            'order_number' => $oNum,
                            'delivery_type' => 'EXPRESS',
                            'cancel_stage' => $stage,
                            'snapp_event_uuid' => $evUuid,
                            'dedup_item_key' => 'ORDER',
                            'event_source' => 'EXPRESS_SAFETY_NET',
                            'sku' => $firstUnit['ordered_sku'] ?? null,
                            'canceled_qty' => max(1, count($units)),
                            'unit_ids' => array_column($units, 'id'),
                            'label_serial' => $firstUnit['label_serial'] ?? null,
                            'unit_state_at_cancel' => $firstUnit['state'] ?? null,
                            'handed_over_at' => $firstUnit['handed_over_at'] ?? null,
                            'canceled_at' => $canceledAt,
                        ]);
                        if (!empty($rec['inserted']) && empty($rec['is_backfill'])) {
                            $safetyAlerts++;
                        }
                    }
                }
                $this->db->prepare("UPDATE oms_snapp_poll_cursors SET last_express_sync_at = NOW() WHERE vendor_id = :vid")
                    ->execute([':vid' => $vendorId]);
            }
        }

        // 2.5 Normal Order Detail Verification (NEVER treats empty GET /orders/normal as canceled!)
        $normalDetailAlerts = 0;
        if (!$rateLimited) {
            $nStmt = $this->db->prepare(
                "SELECT u.id, u.order_number, u.snapp_order_number, u.ordered_sku, u.state, u.label_serial, u.handed_over_at, u.staging_location_id
                 FROM oms_units u
                 LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
                 WHERE u.vendor_id = :vid
                   AND COALESCE(NULLIF(oi.shipping_type,''), NULLIF(u.shipping_type,'')) = 'NORMAL'
                   AND u.state IN ('RESERVED','PICKED_AND_PACKED')
                   AND u.handed_over_at IS NULL
                   AND COALESCE(u.snapp_status, '') NOT IN ('canceled','cancelled','nfc','auto_nfc')
                   AND COALESCE(u.snapp_order_number, '') <> ''
                 LIMIT 25"
            );
            $nStmt->execute([':vid' => $vendorId]);
            $checkedNormOrders = [];
            foreach ($nStmt->fetchAll(PDO::FETCH_ASSOC) as $nu) {
                $snappOrdNum = preg_replace('/\D+/', '', (string) ($nu['snapp_order_number'] ?? ''));
                if ($snappOrdNum === '' || isset($checkedNormOrders[$snappOrdNum])) {
                    continue;
                }
                $checkedNormOrders[$snappOrdNum] = true;
                $dUrl = self::SNAPPSHOP_API_BASE . "/vendors/{$sellerCode}/orders/" . rawurlencode($snappOrdNum);
                $dResp = $this->snappGetJson($dUrl, $token, $userAgent);
                if ($dResp['http_code'] === 429) {
                    $rateLimited = true;
                    break;
                }
                if ($dResp['http_code'] < 200 || $dResp['http_code'] >= 300 || !is_array($dResp['data']['data'] ?? null)) {
                    continue;
                }
                $od = $dResp['data']['data'];
                $oStatus = strtoupper(trim((string) ($od['order_status'] ?? '')));
                $dItems = is_array($od['items'] ?? null) ? $od['items'] : [];
                $skuCanceled = false;
                foreach ($dItems as $di) {
                    $diSku = trim((string) ($di['sku'] ?? ''));
                    $diStatus = strtoupper(trim((string) ($di['item_status'] ?? '')));
                    $diQty = (int) ($di['quantity'] ?? 1);
                    $diCQty = (int) ($di['canceled_quantity'] ?? 0);
                    if ($diSku !== '' && strcasecmp($diSku, (string) $nu['ordered_sku']) === 0) {
                        if (in_array($diStatus, ['CANCELED', 'CANCELLED'], true) || ($diQty > 0 && $diCQty >= $diQty)) {
                            $skuCanceled = true;
                        }
                    }
                }
                if (in_array($oStatus, ['CANCELED', 'CANCELLED'], true) || $skuCanceled) {
                    $this->db->prepare("UPDATE oms_units SET snapp_status = 'canceled' WHERE id = :id AND handed_over_at IS NULL")
                        ->execute([':id' => (int) $nu['id']]);
                    $recN = $this->recordAlert([
                        'vendor_id' => $vendorId,
                        'seller_code' => $sellerCode,
                        'order_number' => $snappOrdNum,
                        'delivery_type' => 'NORMAL',
                        'cancel_stage' => 'PRE_HANDOVER',
                        'snapp_event_uuid' => "safety:normal:{$snappOrdNum}:sku:" . $nu['ordered_sku'],
                        'dedup_item_key' => 'sku:' . $nu['ordered_sku'],
                        'event_source' => 'EVENT_POLL',
                        'sku' => $nu['ordered_sku'],
                        'canceled_qty' => 1,
                        'unit_ids' => [(int) $nu['id']],
                        'label_serial' => $nu['label_serial'] ?? null,
                        'unit_state_at_cancel' => $nu['state'] ?? null,
                        'canceled_at' => date('Y-m-d H:i:s'),
                    ]);
                    if (!empty($recN['inserted']) && empty($recN['is_backfill'])) {
                        $normalDetailAlerts++;
                    }
                }
            }
            $alertsCreated += $normalDetailAlerts;
        }

        // 3. Order History Safety-Net (NORMAL + EXPRESS) — catches canceled orders missed by /orders/events
        $historyAlerts = 0;
        $historyPages = 0;
        if (!$rateLimited) {
            $histRes = $this->syncOrdersHistorySafetyNet($vendorId, 30, 12);
            $historyAlerts = (int) ($histRes['alerts_created'] ?? 0);
            $historyPages = (int) ($histRes['pages_fetched'] ?? 0);
            if (!empty($histRes['has_more'])) {
                $hasMore = true;
            }
            if (!empty($histRes['rate_limited'])) {
                $rateLimited = true;
            }
        }

        // 4. Backfill any raw cancellation events from oms_snapp_events_raw (last 30 days) missing in oms_cancellation_alerts
        $rawBackfillAlerts = $this->backfillAlertsFromRawEvents($vendorId, 30);

        // 5. Backfill existing open alerts for this vendor that are still missing SKU or need TOMBSTONE re-classification
        $enrichedCount = 0;
        if (!$rateLimited) {
            $enrichedCount = $this->enrichMissingSkuAlerts($vendorId, 15);
        }

        return [
            'vendor_id' => $vendorId,
            'seller_code' => $sellerCode,
            'pages_fetched' => $pagesFetched,
            'history_pages' => $historyPages,
            'events_processed' => $eventsProcessed,
            'alerts_created' => $alertsCreated + $safetyAlerts + $historyAlerts + $rawBackfillAlerts,
            'safety_net_alerts' => $safetyAlerts,
            'history_safety_net_alerts' => $historyAlerts,
            'raw_backfill_alerts' => $rawBackfillAlerts,
            'enriched_count' => $enrichedCount,
            'sku_enriched_count' => $enrichedCount,
            'has_more' => $hasMore,
            'rate_limited' => $rateLimited,
        ];
    }

    /**
     * Order History Safety-Net for BOTH NORMAL and EXPRESS:
     * GET /vendors/{vendor_id}/orders/?start_date=YYYY-MM-DD (cursor-paginated, 20/page).
     * Deduplicates per (vendor_id, order_number, sku/item) so it never duplicates /orders/events alerts.
     */
    public function syncOrdersHistorySafetyNet(int $vendorId, int $lookbackDays = 21, int $maxPages = 10): array
    {
        if (OmsDb::isSandbox($this->db) || !$this->tableExists('oms_cancellation_alerts')) {
            return ['alerts_created' => 0, 'pages_fetched' => 0, 'rate_limited' => false];
        }
        $panelCfg = $this->loadSnappPanelConfigByVendorId($vendorId);
        if (!$panelCfg || empty($panelCfg['token']) || empty($panelCfg['seller_code'])) {
            return ['alerts_created' => 0, 'pages_fetched' => 0, 'rate_limited' => false];
        }

        $sellerCode = (string) $panelCfg['seller_code'];
        $token = (string) $panelCfg['token'];
        $userAgent = (string) ($panelCfg['api_user_agent'] ?: 'SnappShop-Automation/2.5');
        $startDate = date('Y-m-d', time() - (max(1, $lookbackDays) * 86400));

        $cursor = null;
        $pagesFetched = 0;
        $alertsCreated = 0;
        $rateLimited = false;
        $maxPages = max(1, min(15, $maxPages));

        while ($pagesFetched < $maxPages) {
            $query = ['start_date' => $startDate];
            if ($cursor !== null && $cursor !== '') {
                $query['cursor'] = $cursor;
            }
            $url = self::SNAPPSHOP_API_BASE . "/vendors/{$sellerCode}/orders?" . http_build_query($query);
            $resp = $this->snappGetJson($url, $token, $userAgent);
            $pagesFetched++;

            if ($resp['http_code'] === 429) {
                $rateLimited = true;
                break;
            }
            if ($resp['http_code'] < 200 || $resp['http_code'] >= 300 || !is_array($resp['data'])) {
                break;
            }

            $body = $resp['data'];
            $orders = (isset($body['data']) && is_array($body['data']))
                ? (array_is_list($body['data']) ? $body['data'] : ($body['data']['orders'] ?? []))
                : ($body['orders'] ?? []);
            if (!is_array($orders)) {
                $orders = [];
            }

            foreach ($orders as $order) {
                if (!is_array($order) || empty($order['order_number'])) {
                    continue;
                }
                $oNum = trim((string) $order['order_number']);
                $oStatus = strtoupper(trim((string) ($order['order_status'] ?? $order['status'] ?? '')));
                $items = is_array($order['items'] ?? null) ? $order['items'] : [];

                $canceledItems = [];
                foreach ($items as $it) {
                    if (!is_array($it)) continue;
                    $itStatus = strtoupper(trim((string) ($it['item_status'] ?? '')));
                    $cQty = (int) ($it['canceled_quantity'] ?? $it['cancel_quantity'] ?? 0);
                    if ($oStatus === 'CANCELED' || $oStatus === 'CANCELLED' || $itStatus === 'CANCELED' || $cQty > 0) {
                        $canceledItems[] = $it;
                    }
                }

                if (!in_array($oStatus, ['CANCELED', 'CANCELLED'], true) && empty($canceledItems)) {
                    continue;
                }

                $dtRaw = strtoupper(trim((string) ($order['delivery_type'] ?? '')));
                $deliveryType = ($dtRaw === 'NORMAL') ? 'NORMAL' : 'EXPRESS';
                $canceledAt = SnappInboxService::normalizeTimestamp($order['updated_at'] ?? $order['canceled_at'] ?? $order['created_at'] ?? null) ?? date('Y-m-d H:i:s');
                $pickupEnd = SnappInboxService::normalizeTimestamp($order['pickup_time']['end'] ?? null);

                // Customer name sync (lightweight)
                $fullName = trim(trim((string) ($order['customer']['first_name'] ?? $order['first_name'] ?? '')) . ' ' . trim((string) ($order['customer']['last_name'] ?? $order['last_name'] ?? '')));
                if ($fullName !== '') {
                    $this->upsertSnappCustomerName($oNum, $fullName);
                }

                // Look up OMS units for this order
                $uStmt = $this->db->prepare("SELECT id, state, ordered_sku, shipped_sku, label_serial, handed_over_at, staging_location_id FROM oms_units WHERE vendor_id = :vid AND order_number = :onum");
                $uStmt->execute([':vid' => $vendorId, ':onum' => $oNum]);
                $units = $uStmt->fetchAll(PDO::FETCH_ASSOC);
                $firstUnit = $units[0] ?? null;

                if ($firstUnit) {
                    $stage = self::classifyStage($deliveryType, $firstUnit['state'], $firstUnit['handed_over_at'], isset($firstUnit['staging_location_id']) ? (int) $firstUnit['staging_location_id'] : null);
                    $unitStateAtCancel = (string) $firstUnit['state'];
                    $handedOverAt = $firstUnit['handed_over_at'];
                } else {
                    [$stage, $unitStateAtCancel, $handedOverAt] = self::classifyLegacyOrderWithoutUnits($deliveryType, $pickupEnd, $canceledAt);
                }

                $targets = !empty($canceledItems) ? $canceledItems : [[]];
                foreach ($targets as $tItem) {
                    $resolvedSku = $this->resolveItemLocalSku($vendorId, $tItem) ?? ($firstUnit['ordered_sku'] ?? null);
                    $cQty = max(1, (int) ($tItem['canceled_quantity'] ?? $tItem['cancel_quantity'] ?? $tItem['quantity'] ?? count($units) ?: 1));
                    $dedupKey = $resolvedSku ? ('sku:' . $resolvedSku) : 'ORDER';

                    // Deduplicate per (vendor_id, order_number, sku/item) against ANY source (/orders/events, express safety-net, etc.)
                    $existing = $this->findExistingAlertByOrderAndSku($vendorId, $oNum, $resolvedSku);
                    if ($existing) {
                        // Enrich missing SKU or upgrade legacy TOMBSTONE -> NORMAL_POST_HANDOVER if applicable
                        $this->upgradeExistingAlert($existing, $resolvedSku, $deliveryType, $cQty, $stage, $unitStateAtCancel, $handedOverAt);
                        continue;
                    }

                    $rec = $this->recordAlert([
                        'vendor_id' => $vendorId,
                        'seller_code' => $sellerCode,
                        'order_number' => $oNum,
                        'delivery_type' => $deliveryType,
                        'cancel_stage' => $stage,
                        'snapp_event_uuid' => "history:{$vendorId}:{$oNum}:{$dedupKey}",
                        'dedup_item_key' => $dedupKey,
                        'event_source' => 'EVENT_POLL',
                        'sku' => $resolvedSku,
                        'canceled_qty' => $cQty,
                        'unit_ids' => array_column($units, 'id'),
                        'label_serial' => $firstUnit['label_serial'] ?? null,
                        'unit_state_at_cancel' => $unitStateAtCancel,
                        'handed_over_at' => $handedOverAt,
                        'canceled_at' => $canceledAt,
                    ]);
                    if (!empty($rec['inserted']) && empty($rec['is_backfill'])) {
                        $alertsCreated++;
                    }
                }
            }

            $pagination = is_array($body['meta']['pagination'] ?? null) ? $body['meta']['pagination'] : [];
            $nextCursor = (string) ($pagination['next_cursor'] ?? $body['meta']['next_cursor'] ?? $body['data']['next_cursor'] ?? $body['next_cursor'] ?? '');
            if ($nextCursor === '') {
                $nextLink = (string) ($pagination['links']['next'] ?? $body['links']['next'] ?? '');
                if ($nextLink !== '') {
                    $qStr = (string) (parse_url($nextLink, PHP_URL_QUERY) ?? '');
                    if ($qStr !== '') {
                        parse_str($qStr, $qArr);
                        if (!empty($qArr['cursor'])) {
                            $nextCursor = (string) $qArr['cursor'];
                        }
                    }
                }
            }
            $hasMore = !empty($pagination['has_more'] ?? $body['meta']['has_more'] ?? $body['data']['has_more'] ?? $body['has_more'] ?? ($nextCursor !== ''));
            if (!$hasMore || $nextCursor === '') {
                break;
            }
            $cursor = $nextCursor;
        }

        return ['alerts_created' => $alertsCreated, 'pages_fetched' => $pagesFetched, 'has_more' => $hasMore, 'rate_limited' => $rateLimited];
    }

    /**
     * Ensure raw cancellation events already in oms_snapp_events_raw (last N days) have an oms_cancellation_alerts row.
     */
    private function backfillAlertsFromRawEvents(int $vendorId, int $lookbackDays = 21): int
    {
        if (!$this->tableExists('oms_snapp_events_raw') || !$this->tableExists('oms_cancellation_alerts')) {
            return 0;
        }
        $cutoff = date('Y-m-d H:i:s', time() - (max(1, $lookbackDays) * 86400));

        $stmt = $this->db->prepare(
            "SELECT event_id, event_type, order_number, occurred_at, received_at, payload
             FROM oms_snapp_events_raw
             WHERE vendor_id = :vid
               AND order_number IS NOT NULL AND order_number <> ''
               AND COALESCE(occurred_at, received_at) >= :cutoff
               AND event_type IN ('CANCELLATION', 'CHANGE_STATUS')
             ORDER BY id DESC
             LIMIT 100"
        );
        $stmt->execute([':vid' => $vendorId, ':cutoff' => $cutoff]);
        $created = 0;

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $ev) {
            $payload = json_decode((string) $ev['payload'], true) ?: [];
            if ($ev['event_type'] === 'CHANGE_STATUS') {
                $ns = strtoupper(trim((string) ($payload['new_status'] ?? $payload['status'] ?? $payload['order_status'] ?? '')));
                if (!in_array($ns, ['CANCELED', 'CANCELLED'], true)) {
                    continue;
                }
            }
            $oNum = trim((string) $ev['order_number']);
            if ($this->findExistingAlertByOrderAndSku($vendorId, $oNum, null)) {
                continue;
            }
            $dtRaw = strtoupper(trim((string) ($payload['delivery_type'] ?? $payload['order']['delivery_type'] ?? 'EXPRESS')));
            $deliveryType = ($dtRaw === 'NORMAL') ? 'NORMAL' : 'EXPRESS';
            $canceledAt = SnappInboxService::normalizeTimestamp($ev['occurred_at'] ?? $ev['received_at'] ?? null) ?? date('Y-m-d H:i:s');
            $rec = $this->recordAlert([
                'vendor_id' => $vendorId,
                'order_number' => $oNum,
                'delivery_type' => $deliveryType,
                'cancel_stage' => 'PRE_HANDOVER',
                'snapp_event_uuid' => (string) $ev['event_id'],
                'dedup_item_key' => 'ORDER:raw_backfill',
                'event_source' => 'EVENT_POLL',
                'unit_state_at_cancel' => 'TOMBSTONE',
                'canceled_at' => $canceledAt,
            ]);
            if (!empty($rec['inserted']) && empty($rec['is_backfill'])) {
                $created++;
            }
        }
        return $created;
    }

    /**
     * Classify a legacy canceled order (no rows in oms_units):
     * If NORMAL and pickup_time.end is earlier than canceled_at (or NOW()), classify as NORMAL_POST_HANDOVER / LEGACY_PAST_PICKUP.
     */
    public static function classifyLegacyOrderWithoutUnits(string $deliveryType, ?string $pickupEnd, ?string $canceledAt): array
    {
        $isNormal = (strtoupper(trim($deliveryType)) === 'NORMAL');
        if ($isNormal && !empty($pickupEnd)) {
            $pickupTs = strtotime($pickupEnd) ?: 0;
            $cancelTs = $canceledAt ? (strtotime($canceledAt) ?: time()) : time();
            if ($pickupTs > 0 && $pickupTs < $cancelTs) {
                return ['NORMAL_POST_HANDOVER', 'LEGACY_PAST_PICKUP', $pickupEnd];
            }
        }
        return ['PRE_HANDOVER', 'TOMBSTONE', null];
    }

    /**
     * Backfill open alerts with missing SKU or legacy TOMBSTONE rows using SnappShop order details API (rate-limit safe).
     */
    public function enrichMissingSkuAlerts(int $vendorId, int $limit = 15): int
    {
        if (OmsDb::isSandbox($this->db) || !$this->tableExists('oms_cancellation_alerts')) {
            return 0;
        }
        $safeLim = max(1, min(25, $limit));

        $stmt = $this->db->prepare(
            "SELECT id FROM oms_cancellation_alerts
             WHERE vendor_id = :vid
               AND followup_status <> 'RESOLVED'
               AND (sku IS NULL OR sku = '' OR unit_state_at_cancel = 'TOMBSTONE')
             ORDER BY canceled_at DESC, id DESC
             LIMIT {$safeLim}"
        );
        $stmt->execute([':vid' => $vendorId]);
        $enriched = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $aid) {
            $res = $this->enrichAlertFromSnappOrderDetails((int) $aid);
            if (!empty($res['rate_limited'])) {
                break;
            }
            if (!empty($res['updated'])) {
                $enriched++;
            }
        }
        return $enriched;
    }

    /**
     * Call GET /vendors/{vendor_id}/orders/{order_number} to enrich missing SKU,
     * delivery_type, canceled_qty, customer name, and re-classify legacy past-pickup orders.
     */
    public function enrichAlertFromSnappOrderDetails(int $alertId): array
    {
        if (OmsDb::isSandbox($this->db) || $alertId <= 0) {
            return ['updated' => false];
        }

        $stmt = $this->db->prepare("SELECT * FROM oms_cancellation_alerts WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $alertId]);
        $alert = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$alert) {
            return ['updated' => false];
        }
        $vendorId = (int) $alert['vendor_id'];
        $orderNumber = trim((string) $alert['order_number']);
        $panelCfg = $this->loadSnappPanelConfigByVendorId($vendorId);
        if (!$panelCfg || empty($panelCfg['token']) || empty($panelCfg['seller_code']) || $orderNumber === '') {
            return ['updated' => false];
        }

        $url = self::SNAPPSHOP_API_BASE . "/vendors/{$panelCfg['seller_code']}/orders/" . urlencode($orderNumber);
        $resp = $this->snappGetJson($url, (string) $panelCfg['token'], (string) ($panelCfg['api_user_agent'] ?: 'SnappShop-Automation/2.5'));
        if ($resp['http_code'] === 429) {
            return ['updated' => false, 'rate_limited' => true];
        }
        if ($resp['http_code'] < 200 || $resp['http_code'] >= 300 || !is_array($resp['data'])) {
            return ['updated' => false];
        }

        $order = $resp['data']['data']['order'] ?? $resp['data']['data'] ?? $resp['data']['order'] ?? $resp['data'];
        if (!is_array($order)) {
            return ['updated' => false];
        }

        $dtRaw = strtoupper(trim((string) ($order['delivery_type'] ?? '')));
        $deliveryType = in_array($dtRaw, ['NORMAL', 'EXPRESS'], true) ? $dtRaw : (string) $alert['delivery_type'];
        $pickupEnd = SnappInboxService::normalizeTimestamp($order['pickup_time']['end'] ?? null);

        $items = is_array($order['items'] ?? null) ? $order['items'] : [];
        $pickedSku = null;
        $canceledQty = (int) ($alert['canceled_qty'] ?? 1);
        if (!empty($items)) {
            $chosen = $items[0];
            foreach ($items as $it) {
                if (!is_array($it)) continue;
                $cQty = (int) ($it['canceled_quantity'] ?? $it['cancel_quantity'] ?? 0);
                if ($cQty > 0 || strtoupper((string) ($it['item_status'] ?? '')) === 'CANCELED') {
                    $chosen = $it;
                    if ($cQty > 0) $canceledQty = $cQty;
                    break;
                }
            }
            if (is_array($chosen)) {
                $pickedSku = $this->resolveItemLocalSku($vendorId, $chosen);
            }
        }

        $fullName = trim(trim((string) ($order['customer']['first_name'] ?? $order['first_name'] ?? '')) . ' ' . trim((string) ($order['customer']['last_name'] ?? $order['last_name'] ?? '')));
        if ($fullName !== '') {
            $this->upsertSnappCustomerName($orderNumber, $fullName);
        }

        $newStage = (string) $alert['cancel_stage'];
        $newUnitState = (string) ($alert['unit_state_at_cancel'] ?? '');
        $newHandedOverAt = $alert['handed_over_at'] ?? null;
        if ($newUnitState === 'TOMBSTONE') {
            [$newStage, $newUnitState, $legPickup] = self::classifyLegacyOrderWithoutUnits($deliveryType, $pickupEnd, $alert['canceled_at'] ?? null);
            if ($legPickup !== null && empty($newHandedOverAt)) {
                $newHandedOverAt = $legPickup;
            }
        }

        $changed = ($pickedSku !== null && $pickedSku !== (string) ($alert['sku'] ?? ''))
            || $deliveryType !== (string) $alert['delivery_type']
            || $newStage !== (string) $alert['cancel_stage']
            || $newUnitState !== (string) ($alert['unit_state_at_cancel'] ?? '');
        if (!$changed) {
            return ['updated' => false];
        }

        $this->db->prepare(
            "UPDATE oms_cancellation_alerts
             SET sku = COALESCE(NULLIF(:sku, ''), sku),
                 delivery_type = :dtype,
                 canceled_qty = :cqty,
                 cancel_stage = :stage,
                 unit_state_at_cancel = :ust,
                 handed_over_at = COALESCE(:hdt, handed_over_at)
             WHERE id = :id"
        )->execute([
            ':sku' => (string) ($pickedSku ?? ''),
            ':dtype' => $deliveryType,
            ':cqty' => max(1, $canceledQty),
            ':stage' => $newStage,
            ':ust' => $newUnitState !== '' ? $newUnitState : null,
            ':hdt' => $newHandedOverAt,
            ':id' => $alertId,
        ]);

        return [
            'updated' => true,
            'sku' => $pickedSku,
            'delivery_type' => $deliveryType,
            'cancel_stage' => $newStage,
            'unit_state_at_cancel' => $newUnitState,
            'customer_name' => $fullName,
        ];
    }

    private function resolveItemLocalSku(int $vendorId, array $item): ?string
    {
        $candSku = trim((string) ($item['sku'] ?? ''));
        $candProdNum = trim((string) ($item['product_number'] ?? ''));
        $candVpi = trim((string) ($item['vendor_product_info_id'] ?? ''));

        if ($candVpi !== '' && $this->tableExists('oms_snapp_vpi_map')) {
            $vs = $this->db->prepare("SELECT local_sku FROM oms_snapp_vpi_map WHERE vendor_id = :vid AND vendor_product_info_id = :vpi LIMIT 1");
            $vs->execute([':vid' => $vendorId, ':vpi' => $candVpi]);
            $mapped = trim((string) ($vs->fetchColumn() ?: ''));
            if ($mapped !== '') {
                return $mapped;
            }
        }
        if ($candSku !== '') {
            return $candSku;
        }
        if ($candProdNum !== '') {
            return $candProdNum;
        }
        return null;
    }

    private function findExistingAlertByOrderAndSku(int $vendorId, string $orderNumber, ?string $sku): ?array
    {
        if ($sku !== null && $sku !== '') {
    
        $stmt = $this->db->prepare(
                "SELECT * FROM oms_cancellation_alerts
                 WHERE vendor_id = :vid AND order_number = :onum AND (sku = :sku OR sku IS NULL OR sku = '')
                 ORDER BY (sku = :sku2) DESC, id DESC LIMIT 1"
            );
            $stmt->execute([':vid' => $vendorId, ':onum' => $orderNumber, ':sku' => $sku, ':sku2' => $sku]);
        } else {
    
        $stmt = $this->db->prepare(
                "SELECT * FROM oms_cancellation_alerts
                 WHERE vendor_id = :vid AND order_number = :onum
                 ORDER BY id DESC LIMIT 1"
            );
            $stmt->execute([':vid' => $vendorId, ':onum' => $orderNumber]);
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function upgradeExistingAlert(array $existing, ?string $sku, string $deliveryType, int $canceledQty, string $stage, string $unitStateAtCancel, ?string $handedOverAt): void
    {
        $needsSku = empty($existing['sku']) && !empty($sku);
        $needsStageUpgrade = (($existing['unit_state_at_cancel'] ?? '') === 'TOMBSTONE' && $unitStateAtCancel === 'LEGACY_PAST_PICKUP');
        if (!$needsSku && !$needsStageUpgrade) {
            return;
        }
        $this->db->prepare(
            "UPDATE oms_cancellation_alerts
             SET sku = COALESCE(NULLIF(:sku, ''), sku),
                 delivery_type = :dtype,
                 canceled_qty = GREATEST(canceled_qty, :cqty),
                 cancel_stage = IF(:upg = 1, :stage, cancel_stage),
                 unit_state_at_cancel = IF(:upg2 = 1, :ust, unit_state_at_cancel),
                 handed_over_at = COALESCE(handed_over_at, :hdt)
             WHERE id = :id"
        )->execute([
            ':sku' => (string) ($sku ?? ''),
            ':dtype' => $deliveryType,
            ':cqty' => max(1, $canceledQty),
            ':upg' => $needsStageUpgrade ? 1 : 0,
            ':stage' => $stage,
            ':upg2' => $needsStageUpgrade ? 1 : 0,
            ':ust' => $unitStateAtCancel,
            ':hdt' => $handedOverAt,
            ':id' => (int) $existing['id'],
        ]);
    }

    private function upsertSnappCustomerName(string $orderNumber, string $fullName): void
    {
        if ($fullName === '' || !$this->tableExists('snapp_customers')) {
            return;
        }
        $chk = $this->db->prepare("SELECT id, customer_name FROM snapp_customers WHERE order_number = :onum ORDER BY id DESC LIMIT 1");
        $chk->execute([':onum' => $orderNumber]);
        $sc = $chk->fetch(PDO::FETCH_ASSOC);
        if ($sc) {
            if (trim((string) ($sc['customer_name'] ?? '')) === '' || $sc['customer_name'] === 'مشتری اسنپ') {
                $this->db->prepare("UPDATE snapp_customers SET customer_name = :cn WHERE id = :id")
                    ->execute([':cn' => $fullName, ':id' => (int) $sc['id']]);
            }
        } else {
            $this->db->prepare("INSERT INTO snapp_customers (order_number, customer_name) VALUES (:onum, :cn)")
                ->execute([':onum' => $orderNumber, ':cn' => $fullName]);
        }
    }

    /**
     * Lookup delivery_type from SnappShop order details API when missing locally.
     */
    public function fetchOrderDeliveryType(int $vendorId, string $orderNumber): ?string
    {
        if (OmsDb::isSandbox($this->db)) {
            return null;
        }
        $panelCfg = $this->loadSnappPanelConfigByVendorId($vendorId);
        if (!$panelCfg || empty($panelCfg['token']) || empty($panelCfg['seller_code'])) {
            return null;
        }
        $url = self::SNAPPSHOP_API_BASE . "/vendors/{$panelCfg['seller_code']}/orders/" . urlencode($orderNumber);
        $resp = $this->snappGetJson($url, (string) $panelCfg['token'], (string) ($panelCfg['api_user_agent'] ?: 'SnappShop-Automation/2.5'));
        if ($resp['http_code'] >= 200 && $resp['http_code'] < 300 && is_array($resp['data'])) {
            $dt = strtoupper(trim((string) ($resp['data']['data']['delivery_type'] ?? $resp['data']['delivery_type'] ?? '')));
            if (in_array($dt, ['NORMAL', 'EXPRESS'], true)) {
                return $dt;
            }
        }
        return null;
    }

    /**
     * Check if an order has any open cancellation alert (used to block Express POP / handover).
     */
    public function getOpenCancelInfoForOrder(string $orderNumber): ?array
    {
        if ($orderNumber === '' || !$this->tableExists('oms_cancellation_alerts')) {
            return null;
        }

        $stmt = $this->db->prepare(
            "SELECT id, cancel_stage, followup_status, canceled_at
             FROM oms_cancellation_alerts
             WHERE order_number = :onum AND followup_status <> 'RESOLVED'
             ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([':onum' => $orderNumber]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    // =========================================================================
    // INTERNAL HELPERS (Strictly $this->db — zero pachin_ui config imports)
    // =========================================================================

    private function getSavedCrmMap(array $orderNumbers): array
    {
        if (empty($orderNumbers)) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($orderNumbers), '?'));
        $map = [];

        if ($this->tableExists('snapp_customers')) {
    
        $stmt = $this->db->prepare(
                "SELECT order_number, customer_name, customer_phone, address_area, biker_name, biker_phone, notes
                 FROM snapp_customers
                 WHERE order_number IN ({$ph})
                 ORDER BY id DESC"
            );
            $stmt->execute($orderNumbers);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $sr) {
                $on = (string) $sr['order_number'];
                if (!isset($map[$on])) {
                    $map[$on] = [
                        'customer_name' => trim((string) ($sr['customer_name'] ?? '')),
                        'customer_phone' => trim((string) ($sr['customer_phone'] ?? '')),
                        'address_area' => trim((string) ($sr['address_area'] ?? '')),
                        'biker_name' => trim((string) ($sr['biker_name'] ?? '')),
                        'biker_phone' => trim((string) ($sr['biker_phone'] ?? '')),
                        'notes' => trim((string) ($sr['notes'] ?? '')),
                        'delivered_at' => null,
                    ];
                }
            }
        }

        if ($this->tableExists('crm_orders') && $this->tableExists('crm_customers')) {
    
        $stmt = $this->db->prepare(
                "SELECT o.order_number, o.destination_address, o.meta_data, o.created_at,
                        c.full_name AS customer_name, c.phone AS customer_phone, c.address_area
                 FROM crm_orders o
                 LEFT JOIN crm_customers c ON c.id = o.customer_id
                 WHERE o.order_number IN ({$ph})
                 ORDER BY (o.channel = 'snapp_shop') DESC, o.id DESC"
            );
            $stmt->execute($orderNumbers);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $cr) {
                $on = (string) $cr['order_number'];
                $meta = !empty($cr['meta_data']) ? (json_decode((string) $cr['meta_data'], true) ?: []) : [];
                if (!isset($map[$on])) {
                    $map[$on] = [
                        'customer_name' => '',
                        'customer_phone' => '',
                        'address_area' => '',
                        'biker_name' => '',
                        'biker_phone' => '',
                        'notes' => '',
                        'delivered_at' => null,
                    ];
                }
                if ($map[$on]['customer_name'] === '' && !empty($cr['customer_name'])) {
                    $map[$on]['customer_name'] = trim((string) $cr['customer_name']);
                }
                if ($map[$on]['customer_phone'] === '' && !empty($cr['customer_phone'])) {
                    $map[$on]['customer_phone'] = trim((string) $cr['customer_phone']);
                }
                if ($map[$on]['address_area'] === '') {
                    $map[$on]['address_area'] = trim((string) ($cr['address_area'] ?? '')) ?: trim((string) ($cr['destination_address'] ?? ''));
                }
                if ($map[$on]['biker_name'] === '' && !empty($meta['biker_name'])) {
                    $map[$on]['biker_name'] = trim((string) $meta['biker_name']);
                }
                if ($map[$on]['biker_phone'] === '' && !empty($meta['biker_phone'])) {
                    $map[$on]['biker_phone'] = trim((string) $meta['biker_phone']);
                }
                if ($map[$on]['delivered_at'] === null && !empty($meta['delivered_at'])) {
                    $map[$on]['delivered_at'] = (string) $meta['delivered_at'];
                }
            }
        }

        return $map;
    }

    private function syncCrmOrderCanceled(string $orderNumber, string $canceledAt, string $cancelStage): void
    {
        if (!$this->tableExists('crm_orders')) {
            return;
        }

        $stmt = $this->db->prepare("SELECT id, customer_id, meta_data FROM crm_orders WHERE channel = 'snapp_shop' AND order_number = :onum");
        $stmt->execute([':onum' => $orderNumber]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $ord) {
            $meta = !empty($ord['meta_data']) ? (json_decode((string) $ord['meta_data'], true) ?: []) : [];
            $meta['canceled_at'] = $canceledAt;
            $meta['cancel_stage'] = $cancelStage;
            $this->db->prepare("UPDATE crm_orders SET status = 'canceled', meta_data = :meta WHERE id = :id")
                ->execute([':meta' => json_encode($meta, JSON_UNESCAPED_UNICODE), ':id' => (int) $ord['id']]);
            if (!empty($ord['customer_id'])) {
                $this->recalcCrmCustomerTotals((int) $ord['customer_id']);
            }
        }
    }

    private function recalcCrmCustomerTotals(int $customerId): void
    {
        if ($customerId <= 0 || !$this->tableExists('crm_orders') || !$this->tableExists('crm_customers')) {
            return;
        }
        $agg = $this->db->prepare(
            "SELECT COUNT(*) AS cnt, COALESCE(SUM(total_price), 0) AS sum_price, MAX(created_at) AS last_dt
             FROM crm_orders
             WHERE customer_id = :cid AND COALESCE(status, '') <> 'canceled'"
        );
        $agg->execute([':cid' => $customerId]);
        $row = $agg->fetch(PDO::FETCH_ASSOC) ?: [];
        $this->db->prepare(
            "UPDATE crm_customers
             SET total_orders_count = :cnt,
                 total_spent = :sum_p,
                 last_order_date = COALESCE(:last_dt, last_order_date),
                 updated_at = NOW()
             WHERE id = :cid"
        )->execute([
            ':cnt' => (int) ($row['cnt'] ?? 0),
            ':sum_p' => (int) ($row['sum_price'] ?? 0),
            ':last_dt' => $row['last_dt'] ?: null,
            ':cid' => $customerId,
        ]);
    }

    private function getAlertOrFail(int $alertId, bool $forUpdate = false): array
    {
        $sql = "SELECT * FROM oms_cancellation_alerts WHERE id = :id LIMIT 1" . ($forUpdate ? ' FOR UPDATE' : '');

        $stmt = $this->db->prepare($sql);
        $stmt->execute([':id' => $alertId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new OmsValidationException("هشدار کنسلی #{$alertId} یافت نشد.");
        }
        return $row;
    }

    private function extractUnitIds(array $alert): array
    {
        $ids = [];
        if (!empty($alert['unit_ids_json'])) {
            $decoded = json_decode((string) $alert['unit_ids_json'], true);
            if (is_array($decoded)) {
                $ids = array_values(array_unique(array_filter(array_map('intval', $decoded))));
            }
        }
        if (empty($ids) && !empty($alert['order_number'])) {
    
        $stmt = $this->db->prepare("SELECT id FROM oms_units WHERE vendor_id = :vid AND order_number = :onum");
            $stmt->execute([':vid' => (int) $alert['vendor_id'], ':onum' => (string) $alert['order_number']]);
            $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        }
        return $ids;
    }

    private function getOrCreateCursorRow(int $vendorId): array
    {
        $this->db->prepare("INSERT IGNORE INTO oms_snapp_poll_cursors (vendor_id) VALUES (:vid)")->execute([':vid' => $vendorId]);

        $stmt = $this->db->prepare(
            "SELECT *,
                    TIMESTAMPDIFF(SECOND, last_manual_sync_at, NOW()) AS manual_elapsed_sec,
                    TIMESTAMPDIFF(SECOND, last_events_poll_at, NOW()) AS poll_elapsed_sec
             FROM oms_snapp_poll_cursors
             WHERE vendor_id = :vid
             LIMIT 1"
        );
        $stmt->execute([':vid' => $vendorId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: ['vendor_id' => $vendorId, 'events_cursor' => null];
    }

    private function resolveSellerCodeByVendorId(int $vendorId): string
    {

        $stmt = $this->db->prepare("SELECT vendor_code FROM oms_vendors WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $vendorId]);
        return trim((string) ($stmt->fetchColumn() ?: ''));
    }

    private function loadSnappPanelConfigByVendorId(int $vendorId): ?array
    {
        $sellerCode = $this->resolveSellerCodeByVendorId($vendorId);
        if ($sellerCode === '') {
            return null;
        }
        $cfgFile = __DIR__ . '/../../../pachin_ui/snapp_config.json';
        if (!is_file($cfgFile)) {
            return null;
        }
        $cfg = json_decode((string) file_get_contents($cfgFile), true);
        if (!is_array($cfg['panels'] ?? null)) {
            return null;
        }
        foreach ($cfg['panels'] as $panel) {
            if (is_array($panel) && strcasecmp(trim((string) ($panel['seller_code'] ?? '')), $sellerCode) === 0) {
                return $panel;
            }
        }
        return null;
    }

    private function snappGetJson(string $url, string $token, string $userAgent): array
    {
        $retryAfter = null;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $token,
                'User-Agent: ' . $userAgent,
                'Accept: application/json',
            ],
            CURLOPT_HEADERFUNCTION => function ($ch, $headerLine) use (&$retryAfter) {
                if (stripos($headerLine, 'Retry-After:') === 0) {
                    $retryAfter = trim(substr($headerLine, 12));
                }
                return strlen($headerLine);
            },
        ]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [
            'http_code' => $code,
            'data' => is_string($raw) ? json_decode($raw, true) : null,
            'error' => $err,
            'retry_after' => $retryAfter,
        ];
    }

    private static function normalizeIranianMobile(string $raw): string
    {
        $persian = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
        $arabic  = ['٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
        $latin   = ['0','1','2','3','4','5','6','7','8','9'];
        $str = str_replace(array_merge($persian, $arabic), array_merge($latin, $latin), trim($raw));
        return preg_replace('/[\s\-ـ]+/u', '', $str);
    }

    private function tableExists(string $tableName): bool
    {
        try {
    
        $stmt = $this->db->prepare("SHOW TABLES LIKE :t");
            $stmt->execute([':t' => $tableName]);
            return (bool) $stmt->fetchColumn();
        } catch (Throwable $ignore) {
            return false;
        }
    }
}
