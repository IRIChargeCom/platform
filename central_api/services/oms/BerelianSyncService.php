<?php
/**
 * Phase 6 Brilian Daily Batch Accounting Bridge & Bidirectional Edit Reconciliation Service.
 *
 * Responsibilities:
 * - Configurable daily cutoff settings (berelian_sync_enabled defaults to '0' for safety)
 * - Preview (dry-run) & idempotent daily batch aggregation for accounting-linked warehouses (W1, W2; excludes W3 & pure FBS)
 * - Online sales proformas (tcode=13, maliat=14%, Pachin purchase_price, M_kol incl. maliat, per-line <=50 char comment)
 * - Online physical returns (tcode=13, configurable maliat%) and stock adjustments (tcode=33, configurable maliat%)
 * - Bidirectional echo-loop guard (0-diff events skipped cleanly) & intentional vs accidental Brilian edit reconciliation
 */

require_once __DIR__ . '/OmsDb.php';
require_once __DIR__ . '/OmsExceptions.php';
require_once __DIR__ . '/OmsLocationService.php';
require_once __DIR__ . '/LedgerService.php';
require_once __DIR__ . '/OutboxService.php';

class BerelianSyncService
{
    public const DEFAULT_SETTINGS = [
        'berelian_sync_enabled' => '0',
        'berelian_daily_sync_time' => '23:59',
        'berelian_tcode_online' => '13',
        'berelian_tcode_adjustment' => '33',
        'berelian_maliat_percent_online' => '14',
        'berelian_maliat_percent_adjustment' => '0',
        'berelian_pezhvak_commission_percent' => '14',
    ];

    private PDO $db;
    private OmsLocationService $locationService;
    private LedgerService $ledgerService;
    private OutboxService $outboxService;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->locationService = new OmsLocationService($db);
        $this->ledgerService = new LedgerService($db);
        $this->outboxService = new OutboxService($db);
    }

    public function getSettings(): array
    {
        $keys = array_keys(self::DEFAULT_SETTINGS);
        $ph = implode(',', array_fill(0, count($keys), '?'));
        $stmt = $this->db->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ({$ph})");
        $stmt->execute($keys);
        $map = self::DEFAULT_SETTINGS;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[$row['setting_key']] = (string) $row['setting_value'];
        }
        return [
            'berelian_sync_enabled' => ($map['berelian_sync_enabled'] === '1'),
            'berelian_daily_sync_time' => $map['berelian_daily_sync_time'] ?: '23:59',
            'berelian_tcode_online' => (int) $map['berelian_tcode_online'],
            'berelian_tcode_adjustment' => (int) $map['berelian_tcode_adjustment'],
            'berelian_maliat_percent_online' => (float) $map['berelian_maliat_percent_online'],
            'berelian_maliat_percent_adjustment' => (float) $map['berelian_maliat_percent_adjustment'],
            'berelian_pezhvak_commission_percent' => (float) $map['berelian_pezhvak_commission_percent'],
        ];
    }

    public function saveSettings(array $input, array $actor = []): array
    {
        $curr = $this->getSettings();

        $enabled = array_key_exists('berelian_sync_enabled', $input)
            ? (!empty($input['berelian_sync_enabled']) && $input['berelian_sync_enabled'] !== '0' ? '1' : '0')
            : ($curr['berelian_sync_enabled'] ? '1' : '0');

        $syncTime = trim((string) ($input['berelian_daily_sync_time'] ?? $curr['berelian_daily_sync_time']));
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $syncTime)) {
            throw new OmsValidationException('فرمت ساعت تجمیع روزانه نامعتبر است (مثال: 23:59).');
        }

        $tcodeOnline = isset($input['berelian_tcode_online']) ? (int) $input['berelian_tcode_online'] : $curr['berelian_tcode_online'];
        $tcodeAdj = isset($input['berelian_tcode_adjustment']) ? (int) $input['berelian_tcode_adjustment'] : $curr['berelian_tcode_adjustment'];
        if ($tcodeOnline <= 0 || $tcodeAdj <= 0) {
            throw new OmsValidationException('کد طرف‌حساب برلیان (tcode) باید عدد صحیح مثبت باشد.');
        }

        $maliatOnline = isset($input['berelian_maliat_percent_online']) ? (float) $input['berelian_maliat_percent_online'] : $curr['berelian_maliat_percent_online'];
        $maliatAdj = isset($input['berelian_maliat_percent_adjustment']) ? (float) $input['berelian_maliat_percent_adjustment'] : $curr['berelian_maliat_percent_adjustment'];
        $pezhComm = isset($input['berelian_pezhvak_commission_percent']) ? (float) $input['berelian_pezhvak_commission_percent'] : $curr['berelian_pezhvak_commission_percent'];

        foreach ([$maliatOnline, $maliatAdj, $pezhComm] as $pct) {
            if ($pct < 0 || $pct > 100) {
                throw new OmsValidationException('درصد کارمزد/مالیات باید بین ۰ تا ۱۰۰ باشد.');
            }
        }

        $updates = [
            'berelian_sync_enabled' => $enabled,
            'berelian_daily_sync_time' => $syncTime,
            'berelian_tcode_online' => (string) $tcodeOnline,
            'berelian_tcode_adjustment' => (string) $tcodeAdj,
            'berelian_maliat_percent_online' => rtrim(rtrim(number_format($maliatOnline, 2, '.', ''), '0'), '.'),
            'berelian_maliat_percent_adjustment' => rtrim(rtrim(number_format($maliatAdj, 2, '.', ''), '0'), '.'),
            'berelian_pezhvak_commission_percent' => rtrim(rtrim(number_format($pezhComm, 2, '.', ''), '0'), '.'),
        ];

        $stmt = $this->db->prepare(
            "INSERT INTO system_settings (setting_key, setting_value, description)
             VALUES (:k, :v, :k)
             ON DUPLICATE KEY UPDATE setting_value = :v2"
        );
        foreach ($updates as $k => $v) {
            $stmt->execute([':k' => $k, ':v' => $v, ':v2' => $v]);
        }

        return [
            'settings' => $this->getSettings(),
            'updated_by' => $actor['username'] ?? ($actor['actor_id'] ?? null),
        ];
    }

    public static function buildOrderDocumentMarker(string $batchKey): string
    {
        return 'PCHORD-' . strtoupper(substr(hash('sha256', trim($batchKey)), 0, 16));
    }

    public static function buildStockMarker(string $prefix, string $batchKey): string
    {
        return $prefix . '-' . strtoupper(substr(hash('sha256', trim($batchKey)), 0, 10));
    }

    public static function formatLineComment(string $prefix, string $orderRef, string $customerName = '', int $maxLen = 50): string
    {
        $cleanOrder = trim($orderRef);
        // Strip operational suffixes or pipe-delimited notes, keeping only the clean order number
        if (str_contains($cleanOrder, '|')) {
            $parts = explode('|', $cleanOrder, 2);
            $cleanOrder = trim($parts[0]);
        }
        $cleanOrder = ltrim($cleanOrder, "# \t\r\n");
        $cleanOrder = preg_replace('/\s+/u', ' ', $cleanOrder);
        if ($cleanOrder === '') {
            $cleanOrder = trim($prefix);
        }
        return mb_substr((string) $cleanOrder, 0, $maxLen, 'UTF-8');
    }

    /**
     * Dry-run preview of all unbilled Brilian batches up to $batchDate.
     * Performs ZERO database writes.
     */
    public function previewDailyBatch(array $options = []): array
    {
        $batchDate = $this->normalizeDate($options['batch_date'] ?? null);
        $settings = $this->getSettings();
        $linkedLocMap = $this->getAccountingLinkedLocationMap();

        $saleLines = $this->collectOnlineDailySaleCandidates($batchDate, $linkedLocMap);
        $returnLines = $this->collectOnlineReturnCandidates($batchDate, $linkedLocMap);
        $adjPairs = $this->collectStockAdjustmentCandidates($batchDate, $linkedLocMap);

        $batches = [];
        if (!empty($saleLines)) {
            $batches[] = $this->buildBatchPreview(
                'ONLINE_DAILY_SALE',
                $batchDate,
                $settings['berelian_tcode_online'],
                $settings['berelian_maliat_percent_online'],
                $saleLines,
                'PENDING_ORDER_PROFORMA'
            );
        }
        if (!empty($returnLines)) {
            $batches[] = $this->buildBatchPreview(
                'ONLINE_RETURN',
                $batchDate,
                $settings['berelian_tcode_online'],
                $settings['berelian_maliat_percent_online'],
                $returnLines,
                'PENDING_STOCK_ADJUSTMENT'
            );
        }
        if (!empty($adjPairs['in'])) {
            $batches[] = $this->buildBatchPreview(
                'STOCK_ADJUSTMENT',
                $batchDate,
                $settings['berelian_tcode_adjustment'],
                $settings['berelian_maliat_percent_adjustment'],
                $adjPairs['in'],
                'PENDING_STOCK_ADJUSTMENT',
                'IN'
            );
        }
        if (!empty($adjPairs['out'])) {
            $batches[] = $this->buildBatchPreview(
                'STOCK_ADJUSTMENT',
                $batchDate,
                $settings['berelian_tcode_adjustment'],
                $settings['berelian_maliat_percent_adjustment'],
                $adjPairs['out'],
                'PENDING_STOCK_ADJUSTMENT',
                'OUT'
            );
        }

        return [
            'dry_run' => true,
            'batch_date' => $batchDate,
            'settings' => $settings,
            'accounting_linked_warehouses' => array_values($linkedLocMap),
            'batches' => $batches,
            'total_batches' => count($batches),
            'total_lines' => array_sum(array_map(static fn(array $b): int => count($b['lines']), $batches)),
        ];
    }

    /**
     * Dispatch daily/manual batches to product_sync_queue for pachin_agent.
     * CRITICAL SAFETY: Defaults to dry_run = true and checks berelian_sync_enabled === true.
     */
    public function dispatchDailyBatch(array $options = []): array
    {
        $dryRun = array_key_exists('dry_run', $options) ? (bool) $options['dry_run'] : true;
        $batchDate = $this->normalizeDate($options['batch_date'] ?? null);
        $allowedTypes = isset($options['batch_types']) && is_array($options['batch_types'])
            ? array_map('strtoupper', $options['batch_types'])
            : null;
        $actor = $this->resolveActor($options['actor_id'] ?? null, $options['actor_username'] ?? null);
        $explicitBatchKey = isset($options['idempotency_key']) ? trim((string) $options['idempotency_key']) : '';

        $preview = $this->previewDailyBatch(['batch_date' => $batchDate]);
        if ($dryRun) {
            $preview['enqueued_batches'] = [];
            return $preview;
        }

        $settings = $preview['settings'];
        if (!$settings['berelian_sync_enabled'] && empty($options['force_bypass_enabled_flag'])) {
            throw new OmsDomainException(
                'ارسال به برلیان در تنظیمات غیرفعال است (berelian_sync_enabled=0). برای ارسال واقعی ابتدا تیک فعال‌سازی را روشن کنید.',
                409,
                'BERELIAN_SYNC_DISABLED'
            );
        }

        if ($explicitBatchKey !== '') {
            $exStmt = $this->db->prepare("SELECT * FROM oms_berelian_batches WHERE batch_key = :bk LIMIT 1");
            $exStmt->execute([':bk' => $explicitBatchKey]);
            $existing = $exStmt->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                return [
                    'dry_run' => false,
                    'idempotent_replay' => true,
                    'batch_date' => $batchDate,
                    'enqueued_batches' => [$this->hydrateBatchRow($existing)],
                ];
            }
        }

        $enqueued = [];
        foreach ($preview['batches'] as $candidate) {
            if ($allowedTypes !== null && !in_array($candidate['batch_type'], $allowedTypes, true)) {
                continue;
            }
            $enqueued[] = OmsDb::transactional($this->db, function () use ($candidate, $batchDate, $actor, $explicitBatchKey): array {
                return $this->persistAndEnqueueBatch($candidate, $batchDate, $actor, $explicitBatchKey);
            });
        }

        return [
            'dry_run' => false,
            'idempotent_replay' => false,
            'batch_date' => $batchDate,
            'settings' => $settings,
            'enqueued_batches' => $enqueued,
        ];
    }

    public function getWorkbenchDashboard(array $filters = []): array
    {
        $batchDate = $this->normalizeDate($filters['batch_date'] ?? null);
        $preview = $this->previewDailyBatch(['batch_date' => $batchDate]);

        $batchesStmt = $this->db->query(
            "SELECT b.*, (SELECT COUNT(*) FROM oms_berelian_batch_lines bl WHERE bl.batch_id = b.id) AS line_count
             FROM oms_berelian_batches b
             ORDER BY b.id DESC
             LIMIT 40"
        );
        $batches = $batchesStmt->fetchAll(PDO::FETCH_ASSOC);

        $alertsStmt = $this->db->query(
            "SELECT a.*, b.batch_key, b.batch_type, b.batch_date, b.header_comment
             FROM oms_berelian_edit_alerts a
             LEFT JOIN oms_berelian_batches b ON b.id = a.batch_id
             ORDER BY FIELD(a.status, 'PENDING', 'APPLIED_INTENTIONAL', 'IGNORED_ACCIDENTAL'), a.id DESC
             LIMIT 60"
        );
        $alerts = [];
        foreach ($alertsStmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $a['diff'] = json_decode((string) $a['diff_json'], true) ?: [];
            $a['matched_lines'] = json_decode((string) ($a['matched_lines_json'] ?? '[]'), true) ?: [];
            unset($a['incoming_snapshot_json']);
            $alerts[] = $a;
        }

        $pendingAlertCount = (int) $this->db->query(
            "SELECT COUNT(*) FROM oms_berelian_edit_alerts WHERE status = 'PENDING'"
        )->fetchColumn();

        return [
            'settings' => $preview['settings'],
            'preview' => $preview,
            'batches' => $batches,
            'alerts' => $alerts,
            'pending_alert_count' => $pendingAlertCount,
        ];
    }

    public function getBatchDetail(int $batchId): array
    {
        $stmt = $this->db->prepare("SELECT * FROM oms_berelian_batches WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $batchId]);
        $batch = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$batch) {
            throw new OmsNotFoundException("بچ برلیان #{$batchId} یافت نشد.");
        }
        return $this->hydrateBatchRow($batch);
    }

    /**
     * Called by sync_product_status.php when pachin_agent confirms PENDING_ORDER_PROFORMA or PENDING_STOCK_ADJUSTMENT.
     */
    public function markBatchSyncedFromAgent(
        ?int $queueId,
        ?string $batchKey,
        ?int $documentCode,
        ?int $documentNumber,
        string $status,
        ?string $errorMessage = null
    ): bool {
        $batch = null;
        if ($batchKey !== null && $batchKey !== '') {
            $st = $this->db->prepare("SELECT * FROM oms_berelian_batches WHERE batch_key = :bk LIMIT 1 FOR UPDATE");
            $st->execute([':bk' => $batchKey]);
            $batch = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$batch && $queueId !== null && $queueId > 0) {
            $st = $this->db->prepare("SELECT * FROM oms_berelian_batches WHERE queue_id = :qid LIMIT 1 FOR UPDATE");
            $st->execute([':qid' => $queueId]);
            $batch = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$batch) {
            return false;
        }

        if ($status === 'FAILED') {
            $this->db->prepare(
                "UPDATE oms_berelian_batches SET status = 'FAILED', last_error = :err WHERE id = :id"
            )->execute([':err' => $errorMessage, ':id' => (int) $batch['id']]);
            return true;
        }

        if ($status !== 'SYNCED') {
            return false;
        }

        $docNum = ($documentNumber && $documentNumber > 0) ? $documentNumber : null;
        if ($docNum === null && $errorMessage && preg_match('/([0-9]+)/', $errorMessage, $m)) {
            $docNum = (int) $m[1];
        }

        $this->db->prepare(
            "UPDATE oms_berelian_batches
             SET status = 'SYNCED',
                 document_code = COALESCE(:dcode, document_code),
                 document_number = COALESCE(:dnum, document_number),
                 last_error = NULL,
                 synced_at = COALESCE(synced_at, NOW())
             WHERE id = :id"
        )->execute([
            ':dcode' => ($documentCode && $documentCode > 0) ? $documentCode : null,
            ':dnum' => $docNum,
            ':id' => (int) $batch['id'],
        ]);

        return true;
    }

    /**
     * Bidirectional Echo-Loop Guard & Edit Detection called by EventService::processEvent.
     * Returns null if $event does NOT belong to a Pachin batch (so caller runs normal Brilian POS flow).
     * Returns ['handled' => true, ...] if $event belongs to a Pachin batch.
     */
    public function handleIncomingBatchEvent(stdClass $event, ?int $berelianUserNo, ?array $resolvedUser): ?array
    {
        $docCode = isset($event->DocumentCode) ? (int) $event->DocumentCode : 0;
        if ($docCode <= 0) {
            return null;
        }

        $batch = null;
        $bStmt = $this->db->prepare("SELECT * FROM oms_berelian_batches WHERE document_code = :dc LIMIT 1");
        $bStmt->execute([':dc' => $docCode]);
        $batch = $bStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        if (!$batch) {
            $headerComment = trim((string) ($event->Snapshot->Header->Comment ?? ''));
            if ($headerComment !== '' && preg_match('/(PCH(?:ORD|RET|ADJ)-[A-Z0-9]+)/i', $headerComment, $m)) {
                $marker = strtoupper($m[1]);
                $mStmt = $this->db->prepare(
                    "SELECT * FROM oms_berelian_batches
                     WHERE brilian_marker = :mk
                       AND (document_code IS NULL OR document_code = :dc)
                     ORDER BY id DESC LIMIT 1"
                );
                $mStmt->execute([':mk' => $marker, ':dc' => $docCode]);
                $batch = $mStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            }
        }

        if (!$batch) {
            return null;
        }

        $batchId = (int) $batch['id'];
        $invoiceNum = isset($event->Snapshot->Header->InvoiceNumber) ? (int) $event->Snapshot->Header->InvoiceNumber : null;
        if (empty($batch['document_code']) || ($invoiceNum && empty($batch['document_number']))) {
            $this->db->prepare(
                "UPDATE oms_berelian_batches
                 SET document_code = COALESCE(document_code, :dc),
                     document_number = COALESCE(document_number, :dn),
                     status = CASE WHEN status IN ('DRAFT','QUEUED') THEN 'SYNCED' ELSE status END,
                     synced_at = COALESCE(synced_at, NOW())
                 WHERE id = :id"
            )->execute([
                ':dc' => $docCode,
                ':dn' => $invoiceNum ?: null,
                ':id' => $batchId,
            ]);
        }

        $baseline = json_decode((string) ($batch['baseline_snapshot_json'] ?? '{}'), true);
        $baselineItems = is_array($baseline['Items'] ?? null) ? $baseline['Items'] : [];
        $isDeletedEvent = str_contains((string) $event->EventType, '_DELETED');

        $incomingItemsRaw = (!$isDeletedEvent && isset($event->Snapshot->Items) && is_array($event->Snapshot->Items))
            ? $event->Snapshot->Items
            : [];
        $incomingItems = $this->normalizeIncomingSnapshotItems($incomingItemsRaw);

        $diff = $this->computeSnapshotDiff($baselineItems, $incomingItems);
        if (!$diff['has_diff']) {
            return [
                'handled' => true,
                'zero_diff' => true,
                'batch_id' => $batchId,
                'batch_key' => $batch['batch_key'],
            ];
        }

        $sourceLogId = isset($event->SourceLogId) ? (int) $event->SourceLogId : null;
        if ($sourceLogId !== null && $sourceLogId > 0) {
            $dupStmt = $this->db->prepare("SELECT id FROM oms_berelian_edit_alerts WHERE source_log_id = :sid LIMIT 1");
            $dupStmt->execute([':sid' => $sourceLogId]);
            $existingAlertId = $dupStmt->fetchColumn();
            if ($existingAlertId) {
                return [
                    'handled' => true,
                    'zero_diff' => false,
                    'batch_id' => $batchId,
                    'alert_id' => (int) $existingAlertId,
                    'idempotent_replay' => true,
                ];
            }
        }

        $linesStmt = $this->db->prepare("SELECT * FROM oms_berelian_batch_lines WHERE batch_id = :bid ORDER BY s_index ASC");
        $linesStmt->execute([':bid' => $batchId]);
        $batchLines = $linesStmt->fetchAll(PDO::FETCH_ASSOC);
        $matchedLines = $this->matchChangedLinesToBatch($batchLines, $baselineItems, $incomingItems, $diff);

        $insAlert = $this->db->prepare(
            "INSERT INTO oms_berelian_edit_alerts
                (batch_id, document_code, document_number, event_type, source_log_id, berelian_userno,
                 resolved_user_id, resolved_username, diff_json, matched_lines_json, incoming_snapshot_json, status)
             VALUES
                (:bid, :dc, :dn, :etype, :sid, :bu, :uid, :uname, :diff, :matched, :snap, 'PENDING')"
        );
        $insAlert->execute([
            ':bid' => $batchId,
            ':dc' => $docCode,
            ':dn' => $invoiceNum ?: ($batch['document_number'] ?: null),
            ':etype' => (string) $event->EventType,
            ':sid' => $sourceLogId,
            ':bu' => $berelianUserNo,
            ':uid' => $resolvedUser['id'] ?? null,
            ':uname' => $resolvedUser['username'] ?? null,
            ':diff' => json_encode($diff, JSON_UNESCAPED_UNICODE),
            ':matched' => json_encode($matchedLines, JSON_UNESCAPED_UNICODE),
            ':snap' => json_encode([
                'Header' => $event->Snapshot->Header ?? null,
                'Items' => $incomingItems,
            ], JSON_UNESCAPED_UNICODE),
        ]);

        return [
            'handled' => true,
            'zero_diff' => false,
            'batch_id' => $batchId,
            'alert_id' => (int) $this->db->lastInsertId(),
            'matched_lines' => $matchedLines,
        ];
    }

    /**
     * Resolve an oms_berelian_edit_alerts row as APPLIED_INTENTIONAL or IGNORED_ACCIDENTAL.
     */
    public function resolveEditAlert(int $alertId, string $decision, array $actor = [], string $note = ''): array
    {
        $decision = strtoupper(trim($decision));
        if (!in_array($decision, ['APPLIED_INTENTIONAL', 'IGNORED_ACCIDENTAL'], true)) {
            throw new OmsValidationException('تصمیم نامعتبر است. فقط APPLIED_INTENTIONAL یا IGNORED_ACCIDENTAL مجاز است.');
        }

        $actorInfo = $this->resolveActor($actor['actor_id'] ?? ($actor['id'] ?? null), $actor['actor_username'] ?? ($actor['username'] ?? null));
        $note = mb_substr(trim($note), 0, 250, 'UTF-8');

        return OmsDb::transactional($this->db, function () use ($alertId, $decision, $actorInfo, $note): array {
            $stmt = $this->db->prepare("SELECT * FROM oms_berelian_edit_alerts WHERE id = :id FOR UPDATE");
            $stmt->execute([':id' => $alertId]);
            $alert = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$alert) {
                throw new OmsNotFoundException("هشدار ویرایش برلیان #{$alertId} یافت نشد.");
            }
            if ($alert['status'] !== 'PENDING') {
                if ($alert['status'] === $decision) {
                    return [
                        'idempotent_replay' => true,
                        'alert' => $alert,
                        'movements' => [],
                    ];
                }
                throw new InvalidStateTransitionException("هشدار #{$alertId} قبلاً در وضعیت {$alert['status']} تعیین تکلیف شده است.");
            }

            $movements = [];
            $touchedSkus = [];

            if ($decision === 'APPLIED_INTENTIONAL') {
                $batchId = $alert['batch_id'] !== null ? (int) $alert['batch_id'] : null;
                $batch = null;
                if ($batchId) {
                    $bStmt = $this->db->prepare("SELECT * FROM oms_berelian_batches WHERE id = :id FOR UPDATE");
                    $bStmt->execute([':id' => $batchId]);
                    $batch = $bStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                }
                $batchType = $batch['batch_type'] ?? 'ONLINE_DAILY_SALE';
                $isIncreaseDoc = ($batchType === 'ONLINE_RETURN'); // vorod increases stock; khoroj decreases stock

                $matchedLines = json_decode((string) ($alert['matched_lines_json'] ?? '[]'), true) ?: [];
                $diff = json_decode((string) ($alert['diff_json'] ?? '{}'), true) ?: [];

                $handledKeys = [];
                foreach ($matchedLines as $ml) {
                    if (($ml['change_type'] ?? '') === 'SKU_SUBSTITUTED' && !empty($ml['old_sku']) && !empty($ml['new_sku'])) {
                        $oldSku = trim((string) $ml['old_sku']);
                        $newSku = trim((string) $ml['new_sku']);
                        $whId = (int) ($ml['warehouse_id'] ?? 1);
                        $qty = max(1, (int) ($ml['qty'] ?? 1));
                        $unitId = !empty($ml['unit_id']) ? (int) $ml['unit_id'] : null;
                        $loc = $this->locationService->getByLegacyWarehouseId($whId);
                        $locId = (int) $loc['id'];

                        $this->bootstrapBalanceFromLegacyIfUnseeded($oldSku, $locId, $whId, $actorInfo['id']);
                        $this->bootstrapBalanceFromLegacyIfUnseeded($newSku, $locId, $whId, $actorInfo['id']);
                        OmsDb::lockSkusAndBalances($this->db, [$oldSku, $newSku], [$locId]);

                        $groupId = "BER_ALERT_{$alertId}_" . bin2hex(random_bytes(3));
                        // For sale batch (khoroj): oldSku returned to stock (+qty), newSku deducted (-qty).
                        // For return batch (vorod): oldSku removed (-qty), newSku added (+qty).
                        $mOld = $this->ledgerService->move(
                            $oldSku,
                            $isIncreaseDoc ? $locId : null,
                            $isIncreaseDoc ? null : $locId,
                            $qty,
                            'SUBSTITUTION_RECONCILE',
                            "ber_alert:{$alertId}:s" . ($ml['s_index'] ?? 'x') . ":old",
                            $unitId,
                            $groupId,
                            'BERELIAN_EDIT_ALERT',
                            (string) $alertId,
                            $actorInfo['id'],
                            $note ?: "اصلاح عمدی برلیان #{$alertId}: برگشت {$oldSku}",
                            'PACHIN',
                            false
                        );
                        $mNew = $this->ledgerService->move(
                            $newSku,
                            $isIncreaseDoc ? null : $locId,
                            $isIncreaseDoc ? $locId : null,
                            $qty,
                            'SUBSTITUTION_RECONCILE',
                            "ber_alert:{$alertId}:s" . ($ml['s_index'] ?? 'x') . ":new",
                            $unitId,
                            $groupId,
                            'BERELIAN_EDIT_ALERT',
                            (string) $alertId,
                            $actorInfo['id'],
                            $note ?: "اصلاح عمدی برلیان #{$alertId}: جایگزینی با {$newSku}",
                            'PACHIN',
                            false
                        );

                        $this->stampMovementAudit((int) $mOld['id'], $batchId, $actorInfo, $alert['berelian_userno']);
                        $this->stampMovementAudit((int) $mNew['id'], $batchId, $actorInfo, $alert['berelian_userno']);
                        $this->applyLegacyInventoryDelta($oldSku, $whId, $isIncreaseDoc ? -$qty : $qty, 'BERELIAN_EDIT_ALERT', (string) $alertId, "تطبیق ویرایش برلیان #{$alertId}");
                        $this->applyLegacyInventoryDelta($newSku, $whId, $isIncreaseDoc ? $qty : -$qty, 'BERELIAN_EDIT_ALERT', (string) $alertId, "تطبیق ویرایش برلیان #{$alertId}");

                        if ($unitId !== null) {
                            $this->applyUnitSubstitution($unitId, $oldSku, $newSku, $actorInfo, $alert, $note);
                        }

                        $movements[] = $mOld;
                        $movements[] = $mNew;
                        $touchedSkus[$oldSku] = true;
                        $touchedSkus[$newSku] = true;
                        $handledKeys["{$oldSku}|{$whId}"] = ($handledKeys["{$oldSku}|{$whId}"] ?? 0) + ($isIncreaseDoc ? -$qty : $qty);
                        $handledKeys["{$newSku}|{$whId}"] = ($handledKeys["{$newSku}|{$whId}"] ?? 0) + ($isIncreaseDoc ? $qty : -$qty);
                    }
                }

                // Handle any remaining net deltas in diff (e.g., line added, deleted, or qty adjusted)
                foreach (($diff['deltas'] ?? []) as $d) {
                    $sku = trim((string) ($d['sku'] ?? ''));
                    $whId = (int) ($d['warehouse_id'] ?? 1);
                    $docQtyDelta = (int) ($d['qty_delta'] ?? 0); // incoming - baseline in doc
                    if ($sku === '' || $docQtyDelta === 0) {
                        continue;
                    }
                    // Convert document qty delta to warehouse stock delta:
                    // khoroj: doc +1 => warehouse -1. vorod: doc +1 => warehouse +1.
                    $stockDelta = $isIncreaseDoc ? $docQtyDelta : -$docQtyDelta;
                    $alreadyApplied = $handledKeys["{$sku}|{$whId}"] ?? 0;
                    $remainingStockDelta = $stockDelta - $alreadyApplied;
                    if ($remainingStockDelta === 0) {
                        continue;
                    }

                    $loc = $this->locationService->getByLegacyWarehouseId($whId);
                    $locId = (int) $loc['id'];
                    $this->bootstrapBalanceFromLegacyIfUnseeded($sku, $locId, $whId, $actorInfo['id']);
                    OmsDb::lockSkusAndBalances($this->db, [$sku], [$locId]);

                    $m = $this->ledgerService->move(
                        $sku,
                        $remainingStockDelta < 0 ? $locId : null,
                        $remainingStockDelta > 0 ? $locId : null,
                        abs($remainingStockDelta),
                        'MANUAL_AUDIT_ADJUST',
                        "ber_alert:{$alertId}:net:{$sku}:w{$whId}",
                        null,
                        null,
                        'BERELIAN_EDIT_ALERT',
                        (string) $alertId,
                        $actorInfo['id'],
                        $note ?: "تعدیل ناشی از ویرایش عمدی برلیان #{$alertId}",
                        'PACHIN',
                        false
                    );
                    $this->stampMovementAudit((int) $m['id'], $batchId, $actorInfo, $alert['berelian_userno']);
                    $this->applyLegacyInventoryDelta($sku, $whId, $remainingStockDelta, 'BERELIAN_EDIT_ALERT', (string) $alertId, "تعدیل ویرایش برلیان #{$alertId}");
                    $movements[] = $m;
                    $touchedSkus[$sku] = true;
                }

                // Update batch baseline snapshot to match incoming so future saves don't re-alert
                if ($batchId && !empty($alert['incoming_snapshot_json'])) {
                    $this->db->prepare(
                        "UPDATE oms_berelian_batches SET baseline_snapshot_json = :snap WHERE id = :id"
                    )->execute([
                        ':snap' => $alert['incoming_snapshot_json'],
                        ':id' => $batchId,
                    ]);
                }

                foreach (array_keys($touchedSkus) as $sku) {
                    $this->outboxService->syncSkuPushTargets($sku, true, OutboxService::PRIORITY_HIGH);
                }
            }

            $this->db->prepare(
                "UPDATE oms_berelian_edit_alerts
                 SET status = :st,
                     decision_note = :note,
                     decided_by_user_id = :uid,
                     decided_by_username = :uname,
                     decided_at = NOW()
                 WHERE id = :id"
            )->execute([
                ':st' => $decision,
                ':note' => $note ?: null,
                ':uid' => $actorInfo['id'],
                ':uname' => $actorInfo['username'],
                ':id' => $alertId,
            ]);

            $stmt->execute([':id' => $alertId]);
            return [
                'idempotent_replay' => false,
                'alert' => $stmt->fetch(PDO::FETCH_ASSOC),
                'movements' => $movements,
                'touched_skus' => array_keys($touchedSkus),
            ];
        });
    }

    // =========================================================================
    // INTERNAL HELPERS
    // =========================================================================

    private function getAccountingLinkedLocationMap(): array
    {
        $sql = "
            SELECT l.id AS location_id, l.code AS location_code, l.legacy_warehouse_id
            FROM oms_locations l
            INNER JOIN warehouses w ON w.id = l.legacy_warehouse_id
            WHERE w.is_linked_to_accounting = 1
              AND l.is_sellable_online = 1
            ORDER BY l.allocation_priority ASC, l.id ASC
        ";
        $map = [];
        foreach ($this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['location_id']] = [
                'location_id' => (int) $row['location_id'],
                'location_code' => $row['location_code'],
                'warehouse_id' => (int) $row['legacy_warehouse_id'],
            ];
        }
        return $map;
    }

    private function collectOnlineDailySaleCandidates(string $batchDate, array $linkedLocMap): array
    {
        if (empty($linkedLocMap)) {
            return [];
        }
        $locIds = array_keys($linkedLocMap);
        $ph = implode(',', array_fill(0, count($locIds), '?'));
        $sql = "
            SELECT u.id AS unit_id, u.order_number, u.channel, u.channel_code, u.customer_name,
                   u.ordered_sku, COALESCE(u.shipped_sku, u.ordered_sku) AS effective_sku,
                   u.source_location_id, u.unit_cost, u.handed_over_at, u.created_at,
                   oi.shipping_type,
                   mo.customer_name AS mo_customer_name, mo.external_order_number,
                   ch.name AS channel_name,
                   pv.ItemCode, pv.purchase_price AS pv_purchase_price, pv.full_name
            FROM oms_units u
            LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
            LEFT JOIN oms_manual_orders mo ON mo.id = u.manual_order_id
            LEFT JOIN oms_sales_channels ch ON ch.code = COALESCE(u.channel_code, u.channel)
            LEFT JOIN product_variants pv ON pv.sku = COALESCE(u.shipped_sku, u.ordered_sku)
            WHERE u.berelian_batch_id IS NULL
              AND u.source_location_id IN ({$ph})
              AND COALESCE(u.channel_code, CASE WHEN u.channel = 'POS' THEN 'POS_BERELIAN' ELSE u.channel END) <> 'POS_BERELIAN'
              AND (oi.shipping_type IS NULL OR oi.shipping_type <> 'FBS')
              AND u.state IN (
                  'PICKED_AND_PACKED','HANDOVER_PENDING_VERIFICATION','IN_TRANSIT_TO_SNAPP',
                  'WITH_COURIER','DELIVERED','RETURN_REQUESTED','RETURNED_TO_SNAPP',
                  'RECEIVED_OK_W1','RECEIVED_DAMAGED','RECEIVED_QC'
              )
              AND DATE(COALESCE(u.handed_over_at, u.updated_at, u.created_at)) <= ?
            ORDER BY u.id ASC
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute(array_merge($locIds, [$batchDate]));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $lines = [];
        foreach ($rows as $r) {
            $locId = (int) $r['source_location_id'];
            $whId = $linkedLocMap[$locId]['warehouse_id'] ?? 1;
            $chCode = $r['channel_code'] ?: $r['channel'];
            $chShort = $this->shortChannelLabel((string) $chCode, $r['channel_name'] ?? null);
            $orderRef = (string) ($r['external_order_number'] ?: $r['order_number'] ?: ('U-' . $r['unit_id']));
            $cust = trim((string) ($r['customer_name'] ?: $r['mo_customer_name'] ?: ''));
            $purchasePrice = (float) ($r['pv_purchase_price'] > 0 ? $r['pv_purchase_price'] : ($r['unit_cost'] ?? 0));

            $lines[] = [
                'unit_id' => (int) $r['unit_id'],
                'movement_id' => null,
                'order_ref' => $orderRef,
                'channel_code' => $chCode,
                'customer_name' => $cust,
                'ordered_sku' => (string) $r['ordered_sku'],
                'shipped_sku' => (string) $r['effective_sku'],
                'item_code' => $r['ItemCode'] !== null ? (int) $r['ItemCode'] : null,
                'product_name' => (string) ($r['full_name'] ?? $r['effective_sku']),
                'warehouse_id' => $whId,
                'quantity' => -1,
                'abs_qty' => 1,
                'purchase_price' => $purchasePrice,
                'line_comment' => self::formatLineComment($chShort, $orderRef, $cust, 50),
            ];
        }
        return $lines;
    }

    private function collectOnlineReturnCandidates(string $batchDate, array $linkedLocMap): array
    {
        $w1WhId = 1;
        $linkedWhIds = [];
        foreach ($linkedLocMap as $loc) {
            $linkedWhIds[(int) $loc['warehouse_id']] = true;
            if ($loc['location_code'] === OmsLocationService::CODE_W1) {
                $w1WhId = (int) $loc['warehouse_id'];
            }
        }
        $sql = "
            SELECT u.id AS unit_id, u.order_number, u.channel, u.channel_code, u.customer_name,
                   u.ordered_sku, COALESCE(u.shipped_sku, u.ordered_sku) AS effective_sku, u.unit_cost,
                   u.source_location_id, u.handed_over_at, u.berelian_batch_id,
                   mo.customer_name AS mo_customer_name, mo.external_order_number,
                   ch.name AS channel_name,
                   pv.ItemCode, pv.purchase_price AS pv_purchase_price, pv.full_name,
                   bl_orig.warehouse_id AS orig_billed_wh_id,
                   bl_orig.shipped_sku AS orig_billed_sku,
                   bl_orig.purchase_price AS orig_billed_price
            FROM oms_units u
            LEFT JOIN oms_manual_orders mo ON mo.id = u.manual_order_id
            LEFT JOIN oms_sales_channels ch ON ch.code = COALESCE(u.channel_code, u.channel)
            LEFT JOIN product_variants pv ON pv.sku = COALESCE(u.shipped_sku, u.ordered_sku)
            LEFT JOIN oms_berelian_batch_lines bl_orig
                   ON bl_orig.batch_id = u.berelian_batch_id AND bl_orig.unit_id = u.id
            WHERE u.berelian_batch_id IS NOT NULL
              AND u.berelian_return_batch_id IS NULL
              AND COALESCE(u.channel_code, CASE WHEN u.channel = 'POS' THEN 'POS_BERELIAN' ELSE u.channel END) <> 'POS_BERELIAN'
              AND u.state IN ('RECEIVED_OK_W1','CANCELLED_POST_PICK_RESTOCKED_W1','FOUND_RETURNED_W1')
              AND DATE(u.updated_at) <= :bdate
            ORDER BY u.id ASC
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':bdate' => $batchDate]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $lines = [];
        foreach ($rows as $r) {
            $chCode = $r['channel_code'] ?: $r['channel'];
            $chShort = $this->shortChannelLabel((string) $chCode, $r['channel_name'] ?? null);
            $orderRef = (string) ($r['external_order_number'] ?: $r['order_number'] ?: ('U-' . $r['unit_id']));
            $cust = trim((string) ($r['customer_name'] ?: $r['mo_customer_name'] ?: ''));
            $isPreHandover = empty($r['handed_over_at']);

            $whId = $w1WhId;
            if ($isPreHandover) {
                $srcLocId = !empty($r['source_location_id']) ? (int) $r['source_location_id'] : 0;
                if ($srcLocId > 0 && isset($linkedLocMap[$srcLocId])) {
                    $whId = (int) $linkedLocMap[$srcLocId]['warehouse_id'];
                } elseif (!empty($r['orig_billed_wh_id']) && isset($linkedWhIds[(int) $r['orig_billed_wh_id']])) {
                    $whId = (int) $r['orig_billed_wh_id'];
                }
            }

            $skuUsed = ($isPreHandover && !empty($r['orig_billed_sku']))
                ? (string) $r['orig_billed_sku']
                : (string) $r['effective_sku'];
            $purchasePrice = (float) ($r['orig_billed_price'] > 0
                ? $r['orig_billed_price']
                : ($r['pv_purchase_price'] > 0 ? $r['pv_purchase_price'] : ($r['unit_cost'] ?? 0)));

            $lines[] = [
                'unit_id' => (int) $r['unit_id'],
                'movement_id' => null,
                'skip_unit_return_mark' => false,
                'is_staging_movement' => false,
                'order_ref' => $orderRef,
                'channel_code' => $chCode,
                'customer_name' => $cust,
                'ordered_sku' => (string) $r['ordered_sku'],
                'shipped_sku' => $skuUsed,
                'item_code' => $r['ItemCode'] !== null ? (int) $r['ItemCode'] : null,
                'product_name' => (string) ($r['full_name'] ?? $skuUsed),
                'warehouse_id' => $whId,
                'quantity' => 1,
                'abs_qty' => 1,
                'purchase_price' => $purchasePrice,
                'line_comment' => self::formatLineComment("مرجوعی {$chShort}", $orderRef, $cust, 50),
            ];
        }

        // Include pre-handover substitutions inside STG-1 whose prior SKU was already dispatched in a Brilian sale batch
        $hasStgTbl = (int) $this->db->query(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staging_warehouse_movements' AND COLUMN_NAME = 'reversed_berelian_batch_id'"
        )->fetchColumn();
        if ($hasStgTbl > 0) {
            $subSql = "
                SELECT sm.id AS stg_mov_id, sm.unit_id, sm.order_number, sm.sku AS returned_sku,
                       sm.source_location_id, sm.reversed_berelian_batch_id,
                       u.channel, u.channel_code, u.customer_name, u.ordered_sku, u.unit_cost,
                       mo.customer_name AS mo_customer_name, mo.external_order_number,
                       ch.name AS channel_name,
                       pv.ItemCode, pv.purchase_price AS pv_purchase_price, pv.full_name,
                       bl_orig.warehouse_id AS orig_billed_wh_id,
                       bl_orig.purchase_price AS orig_billed_price
                FROM staging_warehouse_movements sm
                INNER JOIN oms_units u ON u.id = sm.unit_id
                LEFT JOIN oms_manual_orders mo ON mo.id = u.manual_order_id
                LEFT JOIN oms_sales_channels ch ON ch.code = COALESCE(u.channel_code, u.channel)
                LEFT JOIN product_variants pv ON pv.sku = sm.sku
                LEFT JOIN oms_berelian_batch_lines bl_orig
                       ON bl_orig.batch_id = sm.reversed_berelian_batch_id AND bl_orig.unit_id = sm.unit_id
                WHERE sm.movement_type = 'STAGING_RETURN_SUB'
                  AND sm.reversed_berelian_batch_id IS NOT NULL
                  AND COALESCE(u.channel_code, CASE WHEN u.channel = 'POS' THEN 'POS_BERELIAN' ELSE u.channel END) <> 'POS_BERELIAN'
                  AND DATE(sm.created_at) <= :bdate
                  AND NOT EXISTS (
                      SELECT 1
                      FROM oms_berelian_batch_lines bl_ret
                      INNER JOIN oms_berelian_batches b_ret ON b_ret.id = bl_ret.batch_id
                      WHERE b_ret.batch_type = 'ONLINE_RETURN'
                        AND bl_ret.movement_id = sm.id
                  )
                ORDER BY sm.id ASC
            ";
            $subStmt = $this->db->prepare($subSql);
            $subStmt->execute([':bdate' => $batchDate]);
            foreach ($subStmt->fetchAll(PDO::FETCH_ASSOC) as $sr) {
                $chCode = $sr['channel_code'] ?: $sr['channel'];
                $chShort = $this->shortChannelLabel((string) $chCode, $sr['channel_name'] ?? null);
                $orderRef = (string) ($sr['external_order_number'] ?: $sr['order_number'] ?: ('U-' . $sr['unit_id']));
                $cust = trim((string) ($sr['customer_name'] ?: $sr['mo_customer_name'] ?: ''));

                $srcLocId = !empty($sr['source_location_id']) ? (int) $sr['source_location_id'] : 0;
                $whId = $w1WhId;
                if ($srcLocId > 0 && isset($linkedLocMap[$srcLocId])) {
                    $whId = (int) $linkedLocMap[$srcLocId]['warehouse_id'];
                } elseif (!empty($sr['orig_billed_wh_id']) && isset($linkedWhIds[(int) $sr['orig_billed_wh_id']])) {
                    $whId = (int) $sr['orig_billed_wh_id'];
                }
                if (!isset($linkedWhIds[$whId])) {
                    continue;
                }

                $purchasePrice = (float) ($sr['orig_billed_price'] > 0
                    ? $sr['orig_billed_price']
                    : ($sr['pv_purchase_price'] > 0 ? $sr['pv_purchase_price'] : ($sr['unit_cost'] ?? 0)));

                $lines[] = [
                    'unit_id' => (int) $sr['unit_id'],
                    'movement_id' => (int) $sr['stg_mov_id'],
                    'skip_unit_return_mark' => true,
                    'is_staging_movement' => true,
                    'order_ref' => $orderRef,
                    'channel_code' => $chCode,
                    'customer_name' => $cust,
                    'ordered_sku' => (string) $sr['ordered_sku'],
                    'shipped_sku' => (string) $sr['returned_sku'],
                    'item_code' => $sr['ItemCode'] !== null ? (int) $sr['ItemCode'] : null,
                    'product_name' => (string) ($sr['full_name'] ?? $sr['returned_sku']),
                    'warehouse_id' => $whId,
                    'quantity' => 1,
                    'abs_qty' => 1,
                    'purchase_price' => $purchasePrice,
                    'line_comment' => self::formatLineComment("جایگزینی {$chShort}", $orderRef, $cust, 50),
                ];
            }
        }

        return $lines;
    }

    private function collectStockAdjustmentCandidates(string $batchDate, array $linkedLocMap): array
    {
        if (empty($linkedLocMap)) {
            return ['in' => [], 'out' => []];
        }
        $locIds = array_keys($linkedLocMap);
        $ph1 = implode(',', array_fill(0, count($locIds), '?'));
        $ph2 = implode(',', array_fill(0, count($locIds), '?'));
        $sql = "
            SELECT m.id AS movement_id, m.sku, m.unit_id, m.from_location_id, m.to_location_id,
                   m.qty, m.reason, m.ref_type, m.ref_id, m.actor_username, m.note,
                   pv.ItemCode, pv.purchase_price AS pv_purchase_price, pv.full_name
            FROM oms_stock_movements m
            LEFT JOIN product_variants pv ON pv.sku = m.sku
            WHERE m.berelian_batch_id IS NULL
              AND (
                  m.reason = 'MANUAL_AUDIT_ADJUST'
                  OR (
                      m.reason = 'SUBSTITUTION_RECONCILE'
                      AND (
                          m.unit_id IS NULL
                          OR EXISTS (
                              SELECT 1 FROM oms_units u_sub
                              WHERE u_sub.id = m.unit_id AND u_sub.handed_over_at IS NOT NULL
                          )
                      )
                  )
              )
              AND COALESCE(m.ref_type, '') NOT IN ('BERELIAN_POS','BERELIAN_EDIT_ALERT')
              AND (m.to_location_id IN ({$ph1}) OR m.from_location_id IN ({$ph2}))
              AND DATE(m.created_at) <= ?
            ORDER BY m.id ASC
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute(array_merge($locIds, $locIds, [$batchDate]));

        $inLines = [];
        $outLines = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $toLoc = $m['to_location_id'] !== null ? (int) $m['to_location_id'] : null;
            $fromLoc = $m['from_location_id'] !== null ? (int) $m['from_location_id'] : null;
            $qty = max(1, (int) $m['qty']);
            $purchasePrice = (float) ($m['pv_purchase_price'] ?? 0);
            $ref = (string) ($m['ref_id'] ?: ('M-' . $m['movement_id']));
            $actorLabel = trim((string) ($m['actor_username'] ?? ''));

            if ($toLoc !== null && isset($linkedLocMap[$toLoc])) {
                $inLines[] = [
                    'unit_id' => $m['unit_id'] !== null ? (int) $m['unit_id'] : null,
                    'movement_id' => (int) $m['movement_id'],
                    'order_ref' => $ref,
                    'channel_code' => 'ADJUSTMENT',
                    'customer_name' => $actorLabel,
                    'ordered_sku' => (string) $m['sku'],
                    'shipped_sku' => (string) $m['sku'],
                    'item_code' => $m['ItemCode'] !== null ? (int) $m['ItemCode'] : null,
                    'product_name' => (string) ($m['full_name'] ?? $m['sku']),
                    'warehouse_id' => $linkedLocMap[$toLoc]['warehouse_id'],
                    'quantity' => $qty,
                    'abs_qty' => $qty,
                    'purchase_price' => $purchasePrice,
                    'line_comment' => self::formatLineComment('تعدیل+', $ref, $actorLabel, 50),
                ];
            }
            if ($fromLoc !== null && isset($linkedLocMap[$fromLoc])) {
                $outLines[] = [
                    'unit_id' => $m['unit_id'] !== null ? (int) $m['unit_id'] : null,
                    'movement_id' => (int) $m['movement_id'],
                    'order_ref' => $ref,
                    'channel_code' => 'ADJUSTMENT',
                    'customer_name' => $actorLabel,
                    'ordered_sku' => (string) $m['sku'],
                    'shipped_sku' => (string) $m['sku'],
                    'item_code' => $m['ItemCode'] !== null ? (int) $m['ItemCode'] : null,
                    'product_name' => (string) ($m['full_name'] ?? $m['sku']),
                    'warehouse_id' => $linkedLocMap[$fromLoc]['warehouse_id'],
                    'quantity' => -$qty,
                    'abs_qty' => $qty,
                    'purchase_price' => $purchasePrice,
                    'line_comment' => self::formatLineComment('تعدیل-', $ref, $actorLabel, 50),
                ];
            }
        }

        return ['in' => $inLines, 'out' => $outLines];
    }

    private function buildBatchPreview(
        string $batchType,
        string $batchDate,
        int $tcode,
        float $maliatPercent,
        array $lines,
        string $queueTaskType,
        string $direction = ''
    ): array {
        $totalAmount = 0.0;
        $indexedLines = [];
        $sIndex = 1;
        foreach ($lines as $l) {
            $lineNet = (float) $l['purchase_price'] * (int) $l['abs_qty'];
            $lineTotal = $lineNet * (1.0 + ($maliatPercent / 100.0));
            $totalAmount += $lineTotal;
            $l['s_index'] = $sIndex++;
            $l['maliat_percent'] = $maliatPercent;
            $l['line_total_with_maliat'] = round($lineTotal, 2);
            $indexedLines[] = $l;
        }

        return [
            'batch_type' => $batchType,
            'direction' => $direction,
            'queue_task_type' => $queueTaskType,
            'batch_date' => $batchDate,
            'tcode' => $tcode,
            'maliat_percent' => $maliatPercent,
            'total_amount' => round($totalAmount, 2),
            'lines' => $indexedLines,
        ];
    }

    private function persistAndEnqueueBatch(array $candidate, string $batchDate, array $actor, string $explicitBatchKey): array
    {
        $type = $candidate['batch_type'];
        $dirSuffix = !empty($candidate['direction']) ? ('-' . $candidate['direction']) : '';
        $dateCompact = str_replace('-', '', $batchDate);
        $baseKey = $explicitBatchKey !== ''
            ? $explicitBatchKey
            : "PCHDAY-{$dateCompact}-{$type}{$dirSuffix}";

        $batchKey = $baseKey;
        $seq = 1;
        while (true) {
            $chk = $this->db->prepare("SELECT id FROM oms_berelian_batches WHERE batch_key = :bk LIMIT 1");
            $chk->execute([':bk' => $batchKey]);
            if (!$chk->fetchColumn()) {
                break;
            }
            $seq++;
            $batchKey = "{$baseKey}-{$seq}";
        }

        $queueTaskType = $candidate['queue_task_type'];
        $marker = ($queueTaskType === 'PENDING_ORDER_PROFORMA')
            ? self::buildOrderDocumentMarker($batchKey)
            : self::buildStockMarker($type === 'ONLINE_RETURN' ? 'PCHRET' : 'PCHADJ', $batchKey);

        $baselineItems = [];
        $queueItems = [];
        foreach ($candidate['lines'] as $l) {
            $baselineItems[] = [
                's_index' => (int) $l['s_index'],
                'ItemCode' => $l['item_code'],
                'SKU' => $l['shipped_sku'],
                'Quantity' => (int) $l['abs_qty'],
                'Price' => (float) $l['purchase_price'],
                'MaliatPercent' => (float) $candidate['maliat_percent'],
                'Description' => $l['line_comment'],
                'WarehouseId' => (int) $l['warehouse_id'],
                'order_ref' => $l['order_ref'],
                'unit_id' => $l['unit_id'],
                'movement_id' => $l['movement_id'],
                'customer_name' => $l['customer_name'],
            ];
            $queueItems[] = [
                'sku' => $l['shipped_sku'],
                'quantity' => (int) $l['quantity'],
                'purchase_price' => (float) $l['purchase_price'],
                'unit_price' => (float) $l['purchase_price'],
                'item_code' => $l['item_code'],
                'warehouse_id' => (int) $l['warehouse_id'],
                'comment' => $l['line_comment'],
                'maliat_percent' => (float) $candidate['maliat_percent'],
            ];
        }

        $baselineSnapshot = [
            'Header' => [
                'CustomerCode' => (int) $candidate['tcode'],
                'TotalAmount' => (float) $candidate['total_amount'],
                'Comment' => $marker,
            ],
            'Items' => $baselineItems,
        ];

        $insBatch = $this->db->prepare(
            "INSERT INTO oms_berelian_batches
                (batch_key, batch_type, batch_date, tcode, maliat_percent, status, brilian_marker,
                 total_amount, header_comment, baseline_snapshot_json, created_by_user_id, created_by_username, sent_at)
             VALUES
                (:bkey, :btype, :bdate, :tcode, :maliat, 'QUEUED', :marker,
                 :total, :hcomment, :baseline, :uid, :uname, NOW())"
        );
        $insBatch->execute([
            ':bkey' => $batchKey,
            ':btype' => $type,
            ':bdate' => $batchDate,
            ':tcode' => (int) $candidate['tcode'],
            ':maliat' => (float) $candidate['maliat_percent'],
            ':marker' => $marker,
            ':total' => (float) $candidate['total_amount'],
            ':hcomment' => $marker,
            ':baseline' => json_encode($baselineSnapshot, JSON_UNESCAPED_UNICODE),
            ':uid' => $actor['id'],
            ':uname' => $actor['username'],
        ]);
        $batchId = (int) $this->db->lastInsertId();

        $insLine = $this->db->prepare(
            "INSERT INTO oms_berelian_batch_lines
                (batch_id, s_index, order_ref, unit_id, movement_id, channel_code, customer_name,
                 ordered_sku, shipped_sku, item_code, warehouse_id, quantity, purchase_price, maliat_percent, line_comment)
             VALUES
                (:bid, :sidx, :oref, :uid, :mid, :ch, :cust, :osku, :ssku, :icode, :wh, :qty, :price, :maliat, :comm)"
        );

        $unitIds = [];
        $movementIds = [];
        foreach ($candidate['lines'] as $l) {
            $insLine->execute([
                ':bid' => $batchId,
                ':sidx' => (int) $l['s_index'],
                ':oref' => $l['order_ref'],
                ':uid' => $l['unit_id'],
                ':mid' => $l['movement_id'],
                ':ch' => $l['channel_code'],
                ':cust' => $l['customer_name'] ?: null,
                ':osku' => $l['ordered_sku'],
                ':ssku' => $l['shipped_sku'],
                ':icode' => $l['item_code'],
                ':wh' => (int) $l['warehouse_id'],
                ':qty' => (int) $l['quantity'],
                ':price' => (float) $l['purchase_price'],
                ':maliat' => (float) $candidate['maliat_percent'],
                ':comm' => $l['line_comment'],
            ]);
            if (!empty($l['unit_id']) && empty($l['skip_unit_return_mark'])) {
                $unitIds[] = (int) $l['unit_id'];
            }
            if (!empty($l['movement_id']) && empty($l['is_staging_movement'])) {
                $movementIds[] = (int) $l['movement_id'];
            }
        }

        if ($queueTaskType === 'PENDING_ORDER_PROFORMA') {
            $queuePayload = [
                'task_type' => 'PENDING_ORDER_PROFORMA',
                'order_id' => $batchKey,
                'batch_id' => $batchId,
                'primary_warehouse_id' => (int) $candidate['lines'][0]['warehouse_id'],
                'tcode' => (int) $candidate['tcode'],
                'maliat_percent' => (float) $candidate['maliat_percent'],
                'comment' => $marker,
                'invoice_date' => $batchDate,
                'items' => $queueItems,
            ];
        } else {
            $queuePayload = [
                'sku' => $candidate['lines'][0]['shipped_sku'],
                'batch_id' => $batchId,
                'batch_key' => $batchKey,
                'primary_warehouse_id' => (int) $candidate['lines'][0]['warehouse_id'],
                'tcode' => (int) $candidate['tcode'],
                'maliat_percent' => (float) $candidate['maliat_percent'],
                'adjustment_type' => ($type === 'ONLINE_RETURN') ? 'online_return' : 'stock_adjustment',
                'is_delta' => true,
                'comment' => $marker,
                'reason' => $marker,
                'items' => $queueItems,
            ];
        }

        $qStmt = $this->db->prepare(
            "INSERT INTO product_sync_queue (sku, status, payload, created_at, updated_at)
             VALUES (:sku, :st, :pay, NOW(), NOW())"
        );
        $qStmt->execute([
            ':sku' => $candidate['lines'][0]['shipped_sku'],
            ':st' => $queueTaskType,
            ':pay' => json_encode($queuePayload, JSON_UNESCAPED_UNICODE),
        ]);
        $queueId = (int) $this->db->lastInsertId();

        $this->db->prepare("UPDATE oms_berelian_batches SET queue_id = :qid WHERE id = :bid")
            ->execute([':qid' => $queueId, ':bid' => $batchId]);

        if (!empty($unitIds)) {
            $ph = implode(',', array_fill(0, count($unitIds), '?'));
            $col = ($type === 'ONLINE_RETURN') ? 'berelian_return_batch_id' : 'berelian_batch_id';
            $this->db->prepare("UPDATE oms_units SET {$col} = ? WHERE id IN ({$ph})")
                ->execute(array_merge([$batchId], $unitIds));
        }
        if (!empty($movementIds)) {
            $ph = implode(',', array_fill(0, count($movementIds), '?'));
            $this->db->prepare("UPDATE oms_stock_movements SET berelian_batch_id = ? WHERE id IN ({$ph})")
                ->execute(array_merge([$batchId], $movementIds));
        }

        $bRow = $this->db->prepare("SELECT * FROM oms_berelian_batches WHERE id = :id LIMIT 1");
        $bRow->execute([':id' => $batchId]);
        return $this->hydrateBatchRow($bRow->fetch(PDO::FETCH_ASSOC));
    }

    private function normalizeIncomingSnapshotItems(array $rawItems): array
    {
        $normalized = [];
        $idx = 1;
        foreach ($rawItems as $itm) {
            $itemCode = isset($itm->ItemCode) ? (int) $itm->ItemCode : null;
            $sku = trim((string) ($itm->SKU ?? ''));
            if ($sku === '' && $itemCode) {
                $st = $this->db->prepare("SELECT sku FROM product_variants WHERE ItemCode = :ic LIMIT 1");
                $st->execute([':ic' => $itemCode]);
                $sku = (string) ($st->fetchColumn() ?: $itemCode);
            }
            $normalized[] = [
                's_index' => $idx++,
                'ItemCode' => $itemCode,
                'SKU' => $sku,
                'Quantity' => (int) round((float) ($itm->Quantity ?? 0)),
                'Price' => (float) ($itm->Price ?? 0),
                'Description' => trim((string) ($itm->Description ?? '')),
                'WarehouseId' => isset($itm->WarehouseId) ? (int) $itm->WarehouseId : 1,
            ];
        }
        return $normalized;
    }

    private function computeSnapshotDiff(array $baselineItems, array $incomingItems): array
    {
        $agg = static function (array $items): array {
            $map = [];
            foreach ($items as $it) {
                $sku = trim((string) ($it['SKU'] ?? ''));
                $wh = (int) ($it['WarehouseId'] ?? 1);
                $qty = (int) ($it['Quantity'] ?? 0);
                if ($sku === '') {
                    continue;
                }
                $k = "{$sku}|{$wh}";
                if (!isset($map[$k])) {
                    $map[$k] = ['sku' => $sku, 'warehouse_id' => $wh, 'qty' => 0];
                }
                $map[$k]['qty'] += $qty;
            }
            return $map;
        };

        $baseAgg = $agg($baselineItems);
        $incAgg = $agg($incomingItems);
        $allKeys = array_unique(array_merge(array_keys($baseAgg), array_keys($incAgg)));

        $deltas = [];
        foreach ($allKeys as $k) {
            $baseQty = $baseAgg[$k]['qty'] ?? 0;
            $incQty = $incAgg[$k]['qty'] ?? 0;
            if ($baseQty !== $incQty) {
                $meta = $incAgg[$k] ?? $baseAgg[$k];
                $deltas[] = [
                    'sku' => $meta['sku'],
                    'warehouse_id' => $meta['warehouse_id'],
                    'baseline_qty' => $baseQty,
                    'incoming_qty' => $incQty,
                    'qty_delta' => $incQty - $baseQty,
                ];
            }
        }

        return [
            'has_diff' => !empty($deltas),
            'deltas' => $deltas,
        ];
    }

    private function matchChangedLinesToBatch(array $batchLines, array $baselineItems, array $incomingItems, array $diff): array
    {
        $matched = [];
        $usedIncomingIdx = [];

        // 1. Match lines that kept the same Description or s_index but changed SKU or Qty
        foreach ($batchLines as $bl) {
            $sIdx = (int) $bl['s_index'];
            $comment = trim((string) ($bl['line_comment'] ?? ''));
            $oldSku = (string) $bl['shipped_sku'];
            $whId = (int) $bl['warehouse_id'];
            $oldQty = abs((int) $bl['quantity']);

            $incMatch = null;
            foreach ($incomingItems as $ii => $inc) {
                if (isset($usedIncomingIdx[$ii])) {
                    continue;
                }
                if ($comment !== '' && trim((string) ($inc['Description'] ?? '')) === $comment) {
                    $incMatch = [$ii, $inc];
                    break;
                }
            }
            if (!$incMatch) {
                foreach ($incomingItems as $ii => $inc) {
                    if (isset($usedIncomingIdx[$ii])) {
                        continue;
                    }
                    if ((int) ($inc['s_index'] ?? 0) === $sIdx && (int) ($inc['WarehouseId'] ?? 1) === $whId) {
                        $incMatch = [$ii, $inc];
                        break;
                    }
                }
            }

            if ($incMatch) {
                [$ii, $inc] = $incMatch;
                $usedIncomingIdx[$ii] = true;
                $newSku = (string) ($inc['SKU'] ?? '');
                $newQty = (int) ($inc['Quantity'] ?? 0);
                if ($newSku !== $oldSku) {
                    $matched[] = [
                        'change_type' => 'SKU_SUBSTITUTED',
                        's_index' => $sIdx,
                        'order_ref' => $bl['order_ref'],
                        'unit_id' => $bl['unit_id'] !== null ? (int) $bl['unit_id'] : null,
                        'channel_code' => $bl['channel_code'],
                        'customer_name' => $bl['customer_name'],
                        'warehouse_id' => $whId,
                        'old_sku' => $oldSku,
                        'new_sku' => $newSku,
                        'qty' => min($oldQty, max(1, $newQty)),
                        'line_comment' => $comment,
                    ];
                } elseif ($newQty !== $oldQty) {
                    $matched[] = [
                        'change_type' => 'QTY_CHANGED',
                        's_index' => $sIdx,
                        'order_ref' => $bl['order_ref'],
                        'unit_id' => $bl['unit_id'] !== null ? (int) $bl['unit_id'] : null,
                        'channel_code' => $bl['channel_code'],
                        'customer_name' => $bl['customer_name'],
                        'warehouse_id' => $whId,
                        'old_sku' => $oldSku,
                        'new_sku' => $oldSku,
                        'old_qty' => $oldQty,
                        'new_qty' => $newQty,
                        'line_comment' => $comment,
                    ];
                }
            } else {
                $matched[] = [
                    'change_type' => 'LINE_REMOVED',
                    's_index' => $sIdx,
                    'order_ref' => $bl['order_ref'],
                    'unit_id' => $bl['unit_id'] !== null ? (int) $bl['unit_id'] : null,
                    'channel_code' => $bl['channel_code'],
                    'customer_name' => $bl['customer_name'],
                    'warehouse_id' => $whId,
                    'old_sku' => $oldSku,
                    'new_sku' => null,
                    'qty' => $oldQty,
                    'line_comment' => $comment,
                ];
            }
        }

        // 2. Any extra incoming lines not matched above
        foreach ($incomingItems as $ii => $inc) {
            if (isset($usedIncomingIdx[$ii])) {
                continue;
            }
            $matched[] = [
                'change_type' => 'LINE_ADDED',
                's_index' => (int) ($inc['s_index'] ?? 0),
                'order_ref' => null,
                'unit_id' => null,
                'channel_code' => null,
                'customer_name' => null,
                'warehouse_id' => (int) ($inc['WarehouseId'] ?? 1),
                'old_sku' => null,
                'new_sku' => $inc['SKU'] ?? '',
                'qty' => (int) ($inc['Quantity'] ?? 0),
                'line_comment' => $inc['Description'] ?? '',
            ];
        }

        // Only return lines that actually changed (plus deltas summary fallback)
        return $matched;
    }

    private function applyUnitSubstitution(int $unitId, string $oldSku, string $newSku, array $actorInfo, array $alert, string $note): void
    {
        $uStmt = $this->db->prepare("SELECT * FROM oms_units WHERE id = :id FOR UPDATE");
        $uStmt->execute([':id' => $unitId]);
        $unit = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (!$unit) {
            return;
        }
        $subNote = mb_substr($note ?: "جایگزینی از طریق ویرایش برلیان (سند {$alert['document_code']}): {$oldSku} -> {$newSku}", 0, 250, 'UTF-8');
        $this->db->prepare(
            "UPDATE oms_units
             SET shipped_sku = :ssku,
                 substitution_type = 'AGREED',
                 substitution_note = :snote
             WHERE id = :id"
        )->execute([
            ':ssku' => $newSku,
            ':snote' => $subNote,
            ':id' => $unitId,
        ]);

        if (!empty($unit['manual_order_id'])) {
            $this->db->prepare(
                "UPDATE oms_manual_order_items SET shipped_sku = :ssku WHERE unit_id = :uid"
            )->execute([':ssku' => $newSku, ':uid' => $unitId]);
        }

        $this->db->prepare(
            "INSERT INTO oms_unit_state_logs
                (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_user_id, actor_username, external_actor_code, actor_source, note)
             VALUES (:uid, :st, :st, 'MANAGER_ACTION', :ref, :aid, :auid, :auname, :ext, 'PACHIN', :note)"
        )->execute([
            ':uid' => $unitId,
            ':st' => $unit['state'],
            ':ref' => "BER_ALERT:{$alert['id']}",
            ':aid' => $actorInfo['id'],
            ':auid' => $actorInfo['id'],
            ':auname' => $actorInfo['username'],
            ':ext' => $alert['berelian_userno'] !== null ? (string) $alert['berelian_userno'] : null,
            ':note' => $subNote,
        ]);
    }

    private function stampMovementAudit(int $movementId, ?int $batchId, array $actorInfo, $externalCode = null): void
    {
        $this->db->prepare(
            "UPDATE oms_stock_movements
             SET berelian_batch_id = COALESCE(:bid, berelian_batch_id),
                 actor_user_id = :auid,
                 actor_username = :auname,
                 external_actor_code = :ext
             WHERE id = :mid"
        )->execute([
            ':bid' => $batchId,
            ':auid' => $actorInfo['id'],
            ':auname' => $actorInfo['username'],
            ':ext' => $externalCode !== null ? (string) $externalCode : null,
            ':mid' => $movementId,
        ]);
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
        if ($legacyQty === false || (int) $legacyQty === 0) {
            return;
        }
        $qty = (int) $legacyQty;
        $this->db->prepare(
            "INSERT INTO oms_stock_balances (sku, location_id, on_hand, stock_version)
             VALUES (:sku, :lid, :qty, 1)
             ON DUPLICATE KEY UPDATE on_hand = on_hand"
        )->execute([':sku' => $sku, ':lid' => $locId, ':qty' => $qty]);
    }

    private function applyLegacyInventoryDelta(string $sku, int $warehouseId, int $delta, string $eventType, string $refId, string $reason): void
    {
        if ($delta === 0) {
            return;
        }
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

    private function hydrateBatchRow(array $batch): array
    {
        $lStmt = $this->db->prepare(
            "SELECT bl.*, pv.full_name AS product_name, pv.size
             FROM oms_berelian_batch_lines bl
             LEFT JOIN product_variants pv ON pv.sku = bl.shipped_sku
             WHERE bl.batch_id = :bid
             ORDER BY bl.s_index ASC"
        );
        $lStmt->execute([':bid' => (int) $batch['id']]);
        $batch['lines'] = $lStmt->fetchAll(PDO::FETCH_ASSOC);
        return $batch;
    }

    private function resolveActor($actorId, $actorUsername = null): array
    {
        $id = ($actorId !== null && (int) $actorId > 0) ? (int) $actorId : null;
        $uname = $actorUsername !== null ? trim((string) $actorUsername) : null;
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
        return ['id' => $id, 'username' => $uname ?: null];
    }

    private function shortChannelLabel(string $code, ?string $dbName): string
    {
        return match (strtoupper($code)) {
            'SNAPP' => 'اسنپ',
            'WOO' => 'سایت',
            'BASALAM' => 'باسلام',
            'PASAJ', 'PASAZH' => 'پاساژ',
            'ONLINE_IN_STORE' => 'اینترنتی',
            default => $dbName ?: $code,
        };
    }

    private function normalizeDate(?string $raw): string
    {
        $d = trim((string) $raw);
        if ($d === '') {
            return (string) ($this->db->query("SELECT CURDATE()")->fetchColumn() ?: date('Y-m-d'));
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
            throw new OmsValidationException('فرمت تاریخ باید YYYY-MM-DD باشد.');
        }
        return $d;
    }
}
