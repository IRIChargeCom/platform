<?php
/**
 * Service E: FbsReconciliationService (Phase 5 Extended)
 *
 * Implements the 3-Way FBS Reconciliation Engine, Snapshot Collector,
 * Shadow Mode calibration, Grace-Period promotion to LOST_SUSPECTED,
 * Clean Day-1 Cutover Tool, and 3-Stage Claims Lifecycle + FOUND_RETURNED_W1 Reversal.
 */

require_once __DIR__ . '/OmsDb.php';
require_once __DIR__ . '/OmsExceptions.php';
require_once __DIR__ . '/OmsLocationService.php';
require_once __DIR__ . '/LedgerService.php';
require_once __DIR__ . '/OutboxService.php';
require_once __DIR__ . '/UnitLifecycleService.php';

class FbsReconciliationService
{
    public const MODE_SHADOW = 'SHADOW_REPORT_ONLY';
    public const MODE_ACTIVE = 'ACTIVE';
    public const DEFAULT_GRACE_HOURS = 72;
    public const MAX_GRACE_HOURS = 336;
    public const DEFAULT_STABILIZATION_SNAPSHOTS = 2;
    public const SNAPP_API_BASE = 'https://apix.snappshop.ir/automation/v1';

    private PDO $db;
    private OmsLocationService $locationService;
    private LedgerService $ledgerService;
    private OutboxService $outboxService;
    private UnitLifecycleService $lifecycleService;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->locationService = new OmsLocationService($db);
        $this->ledgerService = new LedgerService($db);
        $this->outboxService = new OutboxService($db);
        $this->lifecycleService = new UnitLifecycleService($db);
    }

    // =========================================================================
    // 1. CONFIGURATION (Shadow Mode & Grace Period)
    // =========================================================================

    public function getReconcileConfig(): array
    {
        $defaults = [
            'oms_fbs_reconcile_mode' => self::MODE_SHADOW,
            'fbs_claim_grace_hours' => self::DEFAULT_GRACE_HOURS,
            'fbs_stabilization_snapshots' => self::DEFAULT_STABILIZATION_SNAPSHOTS,
            'oms_fbs_cutover_completed_at' => '',
        ];

        try {
            $stmt = $this->db->query(
                "SELECT setting_key, setting_value
                 FROM system_settings
                 WHERE setting_key IN (
                     'oms_fbs_reconcile_mode',
                     'fbs_claim_grace_hours',
                     'fbs_stabilization_snapshots',
                     'oms_fbs_cutover_completed_at'
                 )"
            );
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $k = (string) $row['setting_key'];
                $v = (string) ($row['setting_value'] ?? '');
                if ($k === 'oms_fbs_reconcile_mode') {
                    $defaults[$k] = in_array($v, [self::MODE_SHADOW, self::MODE_ACTIVE], true) ? $v : self::MODE_SHADOW;
                } elseif ($k === 'fbs_claim_grace_hours') {
                    $defaults[$k] = max(1, min(self::MAX_GRACE_HOURS, (int) $v ?: self::DEFAULT_GRACE_HOURS));
                } elseif ($k === 'fbs_stabilization_snapshots') {
                    $defaults[$k] = max(1, min(10, (int) $v ?: self::DEFAULT_STABILIZATION_SNAPSHOTS));
                } elseif ($k === 'oms_fbs_cutover_completed_at') {
                    $defaults[$k] = $v;
                }
            }
        } catch (Throwable $e) {
            // Keep safe defaults when system_settings does not exist in minimal schemas
        }

        return $defaults;
    }

    public function updateReconcileConfig(array $params): array
    {
        if (array_key_exists('is_manager', $params) && empty($params['is_manager'])) {
            throw new UnauthorizedManagerActionException('تغییر تنظیمات تطبیق FBS و Shadow Mode نیازمند دسترسی مدیر است.');
        }

        $upsert = $this->db->prepare(
            "INSERT INTO system_settings (setting_key, setting_value, description)
             VALUES (:k, :v, :d)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        );

        if (isset($params['oms_fbs_reconcile_mode'])) {
            $mode = strtoupper(trim((string) $params['oms_fbs_reconcile_mode']));
            if (!in_array($mode, [self::MODE_SHADOW, self::MODE_ACTIVE], true)) {
                throw new OmsValidationException("حالت تطبیق FBS نامعتبر است: {$mode}");
            }
            $upsert->execute([
                ':k' => 'oms_fbs_reconcile_mode',
                ':v' => $mode,
                ':d' => 'Phase 5 FBS 3-way reconciliation mode: SHADOW_REPORT_ONLY or ACTIVE',
            ]);
        }

        if (isset($params['fbs_claim_grace_hours'])) {
            $hours = (int) $params['fbs_claim_grace_hours'];
            if ($hours < 1 || $hours > self::MAX_GRACE_HOURS) {
                throw new OmsValidationException('مهلت تا ثبت خسارت باید بین ۱ تا ' . self::MAX_GRACE_HOURS . ' ساعت باشد.');
            }
            $upsert->execute([
                ':k' => 'fbs_claim_grace_hours',
                ':v' => (string) $hours,
                ':d' => 'Grace period in hours before OPEN negative FBS discrepancy promotes to LOST_SUSPECTED (1-336)',
            ]);
        }

        if (isset($params['fbs_stabilization_snapshots'])) {
            $snaps = (int) $params['fbs_stabilization_snapshots'];
            if ($snaps < 1 || $snaps > 10) {
                throw new OmsValidationException('تعداد اسنپ‌شات تثبیت باید بین ۱ تا ۱۰ باشد.');
            }
            $upsert->execute([
                ':k' => 'fbs_stabilization_snapshots',
                ':v' => (string) $snaps,
                ':d' => 'Consecutive snapshots required before PENDING_STABILIZATION discrepancy promotes to OPEN',
            ]);
        }

        return $this->getReconcileConfig();
    }

    // =========================================================================
    // 2. SNAPSHOT COLLECTOR (Append-Only Evidence + prefer_fbs_drain Push)
    // =========================================================================

    public function ingestSnapshotsBatch(array $items, array $options = []): array
    {
        $ingested = [];
        $skipped = [];
        $matchedConsignmentsTotal = 0;
        $stockPushTriggeredCount = 0;
        $discrepanciesOpened = 0;
        $discrepanciesResolved = 0;
        $touchedVendors = [];

        foreach ($items as $idx => $item) {
            if (!is_array($item)) {
                continue;
            }
            $vendorId = (int) ($item['vendor_id'] ?? 0);
            $vpi = trim((string) ($item['vendor_product_info_id'] ?? ''));
            $localSku = trim((string) ($item['local_sku'] ?? ($item['local_variant_id'] ?? '')));
            $snappInvId = isset($item['snapp_inventory_product_id']) ? trim((string) $item['snapp_inventory_product_id']) : null;
            $whStock = max(0, (int) ($item['warehouse_stock'] ?? 0));
            $remStock = max(0, (int) ($item['remote_stock'] ?? 0));
            $isActive = !array_key_exists('is_active', $item) || !empty($item['is_active']);
            $fetchedAt = isset($item['fetched_at']) && trim((string) $item['fetched_at']) !== ''
                ? trim((string) $item['fetched_at'])
                : null;

            if ($vendorId <= 0 || $vpi === '') {
                $skipped[] = ['index' => $idx, 'reason' => 'MISSING_VENDOR_OR_VPI', 'vpi' => $vpi];
                continue;
            }

            if ($localSku === '') {
                $mapLook = $this->db->prepare(
                    "SELECT local_sku FROM oms_snapp_vpi_map
                     WHERE vendor_id = :vid AND vendor_product_info_id = :vpi
                     LIMIT 1"
                );
                $mapLook->execute([':vid' => $vendorId, ':vpi' => $vpi]);
                $localSku = trim((string) ($mapLook->fetchColumn() ?: ''));
            }

            if ($localSku === '' || !$this->variantExists($localSku)) {
                $skipped[] = ['index' => $idx, 'vendor_id' => $vendorId, 'vpi' => $vpi, 'local_sku' => $localSku, 'reason' => 'UNMAPPED_OR_UNKNOWN_SKU'];
                continue;
            }

            if ($snappInvId !== null && $snappInvId !== '') {
                $this->ensureVpiMapExists($vendorId, $vpi, $snappInvId, $localSku);
            }

            $res = $this->recordSnapshot($vendorId, $vpi, $localSku, $whStock, $remStock, $isActive, $fetchedAt, $options);
            $ingested[] = $res;
            $touchedVendors[$vendorId] = true;
            $matchedConsignmentsTotal += count($res['matched_consignment_unit_ids'] ?? []);
            if (!empty($res['stock_push_triggered'])) {
                $stockPushTriggeredCount++;
            }
            if (!empty($res['discrepancy']) && in_array($res['discrepancy']['status'], ['PENDING_STABILIZATION', 'OPEN'], true)) {
                $discrepanciesOpened++;
            } elseif (!empty($res['resolved_discrepancy'])) {
                $discrepanciesResolved++;
            }
        }

        $gracePromoted = ['promoted_count' => 0, 'items' => []];
        if (empty($options['skip_grace_promotion'])) {
            foreach (array_keys($touchedVendors) as $vid) {
                $gp = $this->promoteExpiredDiscrepanciesToLostSuspected((int) $vid);
                $gracePromoted['promoted_count'] += (int) ($gp['promoted_count'] ?? 0);
                if (!empty($gp['items'])) {
                    $gracePromoted['items'] = array_merge($gracePromoted['items'], $gp['items']);
                }
            }
        }

        return [
            'ingested_count' => count($ingested),
            'skipped_count' => count($skipped),
            'skipped' => $skipped,
            'matched_consignments_count' => $matchedConsignmentsTotal,
            'discrepancies_opened' => $discrepanciesOpened,
            'discrepancies_resolved' => $discrepanciesResolved,
            'stock_push_triggered_count' => $stockPushTriggeredCount,
            'grace_promoted_count' => $gracePromoted['promoted_count'],
            'grace_promoted_items' => $gracePromoted['items'],
            'results' => $ingested,
        ];
    }

    public function recordSnapshot(
        int $vendorId,
        string $vendorProductInfoId,
        string $localSku,
        int $warehouseStock,
        int $remoteStock,
        bool $isActive = true,
        ?string $fetchedAt = null,
        array $options = []
    ): array {
        $vendorProductInfoId = trim($vendorProductInfoId);
        $localSku = trim($localSku);
        if ($vendorId <= 0 || $vendorProductInfoId === '' || $localSku === '') {
            throw new OmsValidationException('vendor_id, vendor_product_info_id, and local_sku are required.');
        }

        return OmsDb::transactional($this->db, function () use (
            $vendorId,
            $vendorProductInfoId,
            $localSku,
            $warehouseStock,
            $remoteStock,
            $isActive,
            $fetchedAt,
            $options
        ): array {
            $vStmt = $this->db->prepare("SELECT id, prefer_fbs_drain FROM oms_vendors WHERE id = :vid LIMIT 1");
            $vStmt->execute([':vid' => $vendorId]);
            $vendorRow = $vStmt->fetch(PDO::FETCH_ASSOC);
            if (!$vendorRow) {
                throw new OmsNotFoundException("OMS vendor not found: {$vendorId}");
            }

            // Lock prior snapshot + VPI map BEFORE appending the new immutable snapshot
            $prevSnapStmt = $this->db->prepare(
                "SELECT * FROM oms_fbs_snapshots
                 WHERE vendor_id = :vid AND vendor_product_info_id = :vpi
                 ORDER BY fetched_at DESC, id DESC
                 LIMIT 1
                 FOR UPDATE"
            );
            $prevSnapStmt->execute([':vid' => $vendorId, ':vpi' => $vendorProductInfoId]);
            $prevSnap = $prevSnapStmt->fetch(PDO::FETCH_ASSOC) ?: null;

            $mapSel = $this->db->prepare(
                "SELECT id, last_api_warehouse_stock, last_api_stock
                 FROM oms_snapp_vpi_map
                 WHERE vendor_id = :vid AND vendor_product_info_id = :vpi
                 LIMIT 1
                 FOR UPDATE"
            );
            $mapSel->execute([':vid' => $vendorId, ':vpi' => $vendorProductInfoId]);
            $mapRow = $mapSel->fetch(PDO::FETCH_ASSOC) ?: null;

            $prevWarehouseStock = $prevSnap !== null
                ? (int) $prevSnap['warehouse_stock']
                : ($mapRow !== null ? (int) $mapRow['last_api_warehouse_stock'] : null);

            $effectiveFetchedAt = ($fetchedAt !== null && trim($fetchedAt) !== '') ? trim($fetchedAt) : date('Y-m-d H:i:s');

            // ALWAYS append a new immutable snapshot row (never overwrite history)
            $ins = $this->db->prepare(
                "INSERT INTO oms_fbs_snapshots
                    (vendor_id, vendor_product_info_id, local_sku, warehouse_stock, remote_stock, is_active, fetched_at)
                 VALUES
                    (:vid, :vpi, :sku, :wh_stock, :rem_stock, :active, :fetched_at)"
            );
            $ins->execute([
                ':vid' => $vendorId,
                ':vpi' => $vendorProductInfoId,
                ':sku' => $localSku,
                ':wh_stock' => $warehouseStock,
                ':rem_stock' => $remoteStock,
                ':active' => $isActive ? 1 : 0,
                ':fetched_at' => $effectiveFetchedAt,
            ]);
            $snapshotId = (int) $this->db->lastInsertId();

            $updMap = $this->db->prepare(
                "UPDATE oms_snapp_vpi_map
                 SET last_api_stock = :rem_stock,
                     last_api_warehouse_stock = :wh_stock,
                     is_active = :active,
                     last_synced_at = NOW()
                 WHERE vendor_id = :vid AND vendor_product_info_id = :vpi"
            );
            $updMap->execute([
                ':rem_stock' => $remoteStock,
                ':wh_stock' => $warehouseStock,
                ':active' => $isActive ? 1 : 0,
                ':vid' => $vendorId,
                ':vpi' => $vendorProductInfoId,
            ]);

            // Trigger versioned stock push when prefer_fbs_drain=1 and warehouse_stock crosses 0 <-> >0
            $crossedZeroBoundary = ($prevWarehouseStock === null && $warehouseStock > 0)
                || ($prevWarehouseStock !== null && (($prevWarehouseStock <= 0 && $warehouseStock > 0) || ($prevWarehouseStock > 0 && $warehouseStock <= 0)));
            $stockPushTriggered = false;
            if (!empty($vendorRow['prefer_fbs_drain']) && $crossedZeroBoundary) {
                $this->outboxService->syncSkuPushTargets($localSku, false, OutboxService::PRIORITY_HIGH);
                $stockPushTriggered = true;
            }

            $cfg = $this->getReconcileConfig();
            $threshold = isset($options['stabilization_threshold'])
                ? max(1, (int) $options['stabilization_threshold'])
                : (int) $cfg['fbs_stabilization_snapshots'];

            $reconContext = [
                'prev_snap' => $prevSnap,
                'curr_snap_id' => $snapshotId,
                'curr_fetched_at' => $effectiveFetchedAt,
                'reconcile_mode' => $options['reconcile_mode'] ?? $cfg['oms_fbs_reconcile_mode'],
            ];
            $reconMeta = [];
            $discrepancy = $this->reconcileDiscrepancy(
                $vendorId,
                $vendorProductInfoId,
                $localSku,
                $warehouseStock,
                $threshold,
                $reconContext,
                $reconMeta
            );

            return [
                'snapshot_id' => $snapshotId,
                'vendor_id' => $vendorId,
                'vendor_product_info_id' => $vendorProductInfoId,
                'local_sku' => $localSku,
                'warehouse_stock' => $warehouseStock,
                'prev_warehouse_stock' => $prevWarehouseStock,
                'stock_push_triggered' => $stockPushTriggered,
                'matched_consignment_unit_ids' => $reconMeta['matched_consignment_unit_ids'] ?? [],
                'recovered_unexplained_count' => $reconMeta['recovered_unexplained_count'] ?? 0,
                'resolved_discrepancy' => $reconMeta['resolved_discrepancy'] ?? null,
                'discrepancy' => $discrepancy,
            ];
        });
    }

    // =========================================================================
    // 3. 3-WAY RECONCILIATION ENGINE (COMMITMENT vs CONSIGNMENT + Stabilization)
    // =========================================================================

    public function reconcileDiscrepancy(
        int $vendorId,
        string $vendorProductInfoId,
        string $localSku,
        int $observedWarehouseStock,
        int $stabilizationThreshold = 2,
        array $context = [],
        array &$metaOut = []
    ): ?array {
        $cfg = $this->getReconcileConfig();
        $reconcileMode = in_array(($context['reconcile_mode'] ?? $cfg['oms_fbs_reconcile_mode']), [self::MODE_SHADOW, self::MODE_ACTIVE], true)
            ? (string) ($context['reconcile_mode'] ?? $cfg['oms_fbs_reconcile_mode'])
            : self::MODE_SHADOW;

        $prevSnap = $context['prev_snap'] ?? $this->fetchPreviousSnapshot($vendorId, $vendorProductInfoId, $context['curr_snap_id'] ?? null);
        $currSnapId = isset($context['curr_snap_id']) ? (int) $context['curr_snap_id'] : $this->fetchLatestSnapshotId($vendorId, $vendorProductInfoId);
        $prevSnapId = $prevSnap ? (int) $prevSnap['id'] : null;
        $deltaApi = $prevSnap ? ($observedWarehouseStock - (int) $prevSnap['warehouse_stock']) : 0;

        // Expected local FBS units (strictly isolated to vendor_id + local_sku)
        $expStmt = $this->db->prepare(
            "SELECT COUNT(*) FROM oms_units
             WHERE vendor_id = :vid
               AND ordered_sku = :sku
               AND state IN ('AT_FBS', 'RETURNED_TO_SNAPP')"
        );
        $expStmt->execute([':vid' => $vendorId, ':sku' => $localSku]);
        $expectedFbsUnits = (int) $expStmt->fetchColumn();

        // In-transit CONSIGNMENT units ONLY (CRITICAL GUARD: COMMITMENT is strictly excluded!)
        $inTransitConsignments = $this->lockInTransitConsignments($vendorId, $localSku);
        $inTransitConsignmentCount = count($inTransitConsignments);

        $openStmt = $this->db->prepare(
            "SELECT * FROM oms_fbs_discrepancies
             WHERE vendor_id = :vid
               AND vendor_product_info_id = :vpi
               AND status IN ('PENDING_STABILIZATION', 'OPEN', 'LOST_SUSPECTED')
             ORDER BY id DESC
             LIMIT 1
             FOR UPDATE"
        );
        $openStmt->execute([':vid' => $vendorId, ':vpi' => $vendorProductInfoId]);
        $existing = $openStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $gap = $observedWarehouseStock - $expectedFbsUnits;
        $metaOut = [
            'delta_api' => $deltaApi,
            'expected_fbs_units' => $expectedFbsUnits,
            'in_transit_consignments' => $inTransitConsignmentCount,
            'initial_gap' => $gap,
            'reconcile_mode' => $reconcileMode,
            'matched_consignment_unit_ids' => [],
            'recovered_unexplained_count' => 0,
            'resolved_discrepancy' => null,
        ];

        // ---------------------------------------------------------------------
        // CASE A: gap > 0 (Snapp reports MORE FBS than local AT_FBS)
        // ---------------------------------------------------------------------
        if ($gap > 0) {
            $matchedIds = $this->matchInTransitConsignments($inTransitConsignments, $gap, $currSnapId);
            $metaOut['matched_consignment_unit_ids'] = $matchedIds;
            $expectedFbsUnits += count($matchedIds);
            $residualGap = $observedWarehouseStock - $expectedFbsUnits;

            // If residual surplus still > 0 and an ACTIVE OPEN negative discrepancy quarantined units, recover them
            if ($residualGap > 0 && $existing && (int) $existing['delta'] < 0 && ($existing['reconcile_mode'] ?? '') === self::MODE_ACTIVE) {
                $existingActions = json_decode((string) ($existing['would_be_actions_json'] ?? '{}'), true) ?: [];
                $quarantinedIds = array_map('intval', $existingActions['quarantined_unit_ids'] ?? []);
                if (empty($quarantinedIds) && !empty($existing['matched_unit_id'])) {
                    $quarantinedIds = [(int) $existing['matched_unit_id']];
                }
                $recovered = $this->recoverUnexplainedUnitsOnRebound($vendorId, $localSku, $residualGap, $quarantinedIds, $currSnapId);
                $metaOut['recovered_unexplained_count'] = $recovered;
                $expectedFbsUnits += $recovered;
                $residualGap = $observedWarehouseStock - $expectedFbsUnits;
            }

            if ($residualGap === 0) {
                if ($existing) {
                    $closedStatus = !empty($matchedIds) ? 'MATCHED_INBOUND' : 'RESOLVED';
                    $metaOut['resolved_discrepancy'] = $this->closeDiscrepancy(
                        $existing,
                        $closedStatus,
                        !empty($matchedIds)
                            ? 'Matched ' . count($matchedIds) . ' in-transit CONSIGNMENT unit(s) into AT_FBS'
                            : 'Reconciled cleanly against live warehouse_stock',
                        $currSnapId,
                        $observedWarehouseStock,
                        $expectedFbsUnits,
                        $inTransitConsignmentCount
                    );
                }
                return null;
            }

            // Positive surplus still remains: NEVER auto-add to W1; record/update OPEN positive discrepancy
            if ($existing && (int) $existing['delta'] < 0) {
                $this->closeDiscrepancy(
                    $existing,
                    'RESOLVED',
                    'Superseded by positive FBS surplus gap=' . $residualGap,
                    $currSnapId,
                    $observedWarehouseStock,
                    $expectedFbsUnits,
                    $inTransitConsignmentCount
                );
                $existing = null;
            }

            if ($existing && (int) $existing['delta'] > 0) {
                return $this->updateDiscrepancyRow($existing, [
                    'delta' => $residualGap,
                    'consecutive_hits' => ((int) $existing['consecutive_hits']) + 1,
                    'status' => 'OPEN',
                    'reconcile_mode' => $reconcileMode,
                    'snapshot_after_id' => $currSnapId,
                    'expected_fbs_count' => $expectedFbsUnits,
                    'observed_warehouse_stock' => $observedWarehouseStock,
                    'in_transit_consignment_count' => $inTransitConsignmentCount,
                    'resolution_note' => 'Positive FBS surplus requiring audit (NEVER auto-added to W1)',
                ], [
                    'at' => date('Y-m-d H:i:s'),
                    'event' => 'POSITIVE_SURPLUS_UPDATED',
                    'gap' => $residualGap,
                    'delta_api' => $deltaApi,
                    'snapshot_id' => $currSnapId,
                ]);
            }

            return $this->insertDiscrepancyRow([
                'vendor_id' => $vendorId,
                'vendor_product_info_id' => $vendorProductInfoId,
                'local_sku' => $localSku,
                'delta' => $residualGap,
                'consecutive_hits' => 1,
                'status' => 'OPEN',
                'reconcile_mode' => $reconcileMode,
                'stabilized_at' => date('Y-m-d H:i:s'),
                'snapshot_before_id' => $prevSnapId,
                'snapshot_after_id' => $currSnapId,
                'expected_fbs_count' => $expectedFbsUnits,
                'observed_warehouse_stock' => $observedWarehouseStock,
                'in_transit_consignment_count' => $inTransitConsignmentCount,
                'would_be_actions' => ['action' => 'AUDIT_POSITIVE_SURPLUS_NEVER_ADD_W1', 'surplus_qty' => $residualGap],
                'resolution_note' => 'Positive FBS surplus requiring audit (NEVER auto-added to W1)',
                'timeline_event' => [
                    'at' => date('Y-m-d H:i:s'),
                    'event' => 'POSITIVE_SURPLUS_OPENED',
                    'gap' => $residualGap,
                    'delta_api' => $deltaApi,
                    'snapshot_id' => $currSnapId,
                ],
            ]);
        }

        // ---------------------------------------------------------------------
        // CASE B: gap === 0
        // ---------------------------------------------------------------------
        if ($gap === 0) {
            if ($existing) {
                // CRITICAL GUARD: In ACTIVE mode, once missing units were already moved from AT_FBS -> SNAPP_UNEXPLAINED,
                // subsequent snapshots see expected_fbs_units == observedWarehouseStock (gap == 0). Do NOT falsely resolve!
                if (
                    ($existing['reconcile_mode'] ?? '') === self::MODE_ACTIVE
                    && in_array($existing['status'], ['OPEN', 'LOST_SUSPECTED'], true)
                    && (int) $existing['delta'] < 0
                    && $this->hasActiveQuarantinedUnitsForDiscrepancy($existing)
                ) {
                    return $this->updateDiscrepancyRow($existing, [
                        'consecutive_hits' => ((int) $existing['consecutive_hits']) + 1,
                        'snapshot_after_id' => $currSnapId,
                        'expected_fbs_count' => $expectedFbsUnits,
                        'observed_warehouse_stock' => $observedWarehouseStock,
                        'in_transit_consignment_count' => $inTransitConsignmentCount,
                    ], [
                        'at' => date('Y-m-d H:i:s'),
                        'event' => 'QUARANTINED_STILL_UNRETURNED',
                        'observed_warehouse_stock' => $observedWarehouseStock,
                        'snapshot_id' => $currSnapId,
                    ]);
                }

                $metaOut['resolved_discrepancy'] = $this->closeDiscrepancy(
                    $existing,
                    'RESOLVED',
                    'Gap resolved to 0 (delayed sale or API stock stabilized)',
                    $currSnapId,
                    $observedWarehouseStock,
                    $expectedFbsUnits,
                    $inTransitConsignmentCount
                );
            }
            return null;
        }

        // ---------------------------------------------------------------------
        // CASE C: gap < 0 (Snapp reports FEWER FBS than local AT_FBS)
        // ---------------------------------------------------------------------
        if ($existing && (int) $existing['delta'] < 0) {
            $hits = ((int) $existing['consecutive_hits']) + 1;
            $alreadyQuarantined = (($existing['reconcile_mode'] ?? '') === self::MODE_ACTIVE && in_array($existing['status'], ['OPEN', 'LOST_SUSPECTED'], true));
            $effectiveDelta = $alreadyQuarantined ? ((int) $existing['delta'] + $gap) : $gap;

            $newStatus = $existing['status'];
            $stabilizedAt = $existing['stabilized_at'] ?? null;
            $wouldBeActions = json_decode((string) ($existing['would_be_actions_json'] ?? '{}'), true) ?: [];
            $matchedUnitId = $existing['matched_unit_id'] !== null ? (int) $existing['matched_unit_id'] : null;
            $appliedMode = $reconcileMode;

            if ($existing['status'] === 'PENDING_STABILIZATION' && $hits >= $stabilizationThreshold) {
                $newStatus = 'OPEN';
                $stabilizedAt = date('Y-m-d H:i:s');
                $qtyToHandle = abs($gap);
                $qRes = $this->quarantineMissingFbsUnits($vendorId, $localSku, $qtyToHandle, $currSnapId, $reconcileMode);
                $wouldBeActions = $qRes['actions'];
                if ($reconcileMode === self::MODE_ACTIVE && !empty($qRes['quarantined_unit_ids'])) {
                    $matchedUnitId = (int) $qRes['quarantined_unit_ids'][0];
                }
            } elseif ($alreadyQuarantined && $reconcileMode === self::MODE_ACTIVE) {
                // Additional drop appeared while already OPEN in ACTIVE mode
                $qRes = $this->quarantineMissingFbsUnits($vendorId, $localSku, abs($gap), $currSnapId, self::MODE_ACTIVE);
                $prevIds = array_map('intval', $wouldBeActions['quarantined_unit_ids'] ?? []);
                $mergedIds = array_values(array_unique(array_merge($prevIds, $qRes['quarantined_unit_ids'] ?? [])));
                $wouldBeActions = $qRes['actions'];
                $wouldBeActions['quarantined_unit_ids'] = $mergedIds;
                if ($matchedUnitId === null && !empty($mergedIds)) {
                    $matchedUnitId = (int) $mergedIds[0];
                }
            } elseif ($existing['status'] === 'OPEN' && $reconcileMode === self::MODE_ACTIVE && ($existing['reconcile_mode'] ?? '') === self::MODE_SHADOW) {
                // Operator switched SHADOW -> ACTIVE while discrepancy was OPEN: apply quarantine now
                $qRes = $this->quarantineMissingFbsUnits($vendorId, $localSku, abs($gap), $currSnapId, self::MODE_ACTIVE);
                $wouldBeActions = $qRes['actions'];
                if (!empty($qRes['quarantined_unit_ids'])) {
                    $matchedUnitId = (int) $qRes['quarantined_unit_ids'][0];
                }
            } elseif ($reconcileMode === self::MODE_SHADOW && $newStatus === 'OPEN') {
                // Refresh shadow report candidates without moving any units
                $qRes = $this->quarantineMissingFbsUnits($vendorId, $localSku, abs($gap), $currSnapId, self::MODE_SHADOW);
                $wouldBeActions = $qRes['actions'];
            }

            return $this->updateDiscrepancyRow($existing, [
                'delta' => $effectiveDelta,
                'consecutive_hits' => $hits,
                'status' => $newStatus,
                'reconcile_mode' => $appliedMode,
                'stabilized_at' => $stabilizedAt,
                'matched_unit_id' => $matchedUnitId,
                'snapshot_after_id' => $currSnapId,
                'expected_fbs_count' => $expectedFbsUnits,
                'observed_warehouse_stock' => $observedWarehouseStock,
                'in_transit_consignment_count' => $inTransitConsignmentCount,
                'would_be_actions_json' => json_encode($wouldBeActions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ], [
                'at' => date('Y-m-d H:i:s'),
                'event' => ($newStatus === 'OPEN' && $existing['status'] === 'PENDING_STABILIZATION')
                    ? ($appliedMode === self::MODE_ACTIVE ? 'PROMOTED_OPEN_QUARANTINED' : 'PROMOTED_OPEN_SHADOW_ONLY')
                    : 'NEGATIVE_GAP_PERSISTED',
                'gap' => $gap,
                'effective_delta' => $effectiveDelta,
                'hits' => $hits,
                'mode' => $appliedMode,
                'snapshot_id' => $currSnapId,
            ]);
        }

        if ($existing && (int) $existing['delta'] > 0) {
            $this->closeDiscrepancy(
                $existing,
                'RESOLVED',
                'Superseded by negative FBS gap=' . $gap,
                $currSnapId,
                $observedWarehouseStock,
                $expectedFbsUnits,
                $inTransitConsignmentCount
            );
        }

        // First detection: start stabilization guard at PENDING_STABILIZATION (hits = 1)
        return $this->insertDiscrepancyRow([
            'vendor_id' => $vendorId,
            'vendor_product_info_id' => $vendorProductInfoId,
            'local_sku' => $localSku,
            'delta' => $gap,
            'consecutive_hits' => 1,
            'status' => 'PENDING_STABILIZATION',
            'reconcile_mode' => $reconcileMode,
            'stabilized_at' => null,
            'snapshot_before_id' => $prevSnapId,
            'snapshot_after_id' => $currSnapId,
            'expected_fbs_count' => $expectedFbsUnits,
            'observed_warehouse_stock' => $observedWarehouseStock,
            'in_transit_consignment_count' => $inTransitConsignmentCount,
            'would_be_actions' => [
                'mode' => $reconcileMode,
                'status' => 'PENDING_STABILIZATION',
                'message' => 'Awaiting 2nd consecutive snapshot before marking OPEN',
            ],
            'resolution_note' => null,
            'timeline_event' => [
                'at' => date('Y-m-d H:i:s'),
                'event' => 'FIRST_NEGATIVE_DETECTION_PENDING_STABILIZATION',
                'gap' => $gap,
                'delta_api' => $deltaApi,
                'snapshot_id' => $currSnapId,
            ],
        ]);
    }

    // =========================================================================
    // 4. GRACE PERIOD PROMOTION (OPEN -> LOST_SUSPECTED)
    // =========================================================================

    public function promoteExpiredDiscrepanciesToLostSuspected(
        ?int $vendorId = null,
        ?int $graceHoursOverride = null,
        ?string $asOfDatetime = null
    ): array {
        $cfg = $this->getReconcileConfig();
        $graceHours = $graceHoursOverride !== null
            ? max(1, min(self::MAX_GRACE_HOURS, $graceHoursOverride))
            : (int) $cfg['fbs_claim_grace_hours'];
        $reconcileMode = (string) $cfg['oms_fbs_reconcile_mode'];
        $asOf = $asOfDatetime !== null && trim($asOfDatetime) !== '' ? trim($asOfDatetime) : date('Y-m-d H:i:s');

        return OmsDb::transactional($this->db, function () use ($vendorId, $graceHours, $reconcileMode, $asOf): array {
            $whereVendor = ($vendorId !== null && $vendorId > 0) ? ' AND vendor_id = :vid ' : '';
            $sql = "SELECT * FROM oms_fbs_discrepancies
                    WHERE status = 'OPEN'
                      AND delta < 0
                      AND COALESCE(stabilized_at, opened_at) <= DATE_SUB(:as_of, INTERVAL :grace HOUR)
                      {$whereVendor}
                    ORDER BY id ASC
                    FOR UPDATE";
            $stmt = $this->db->prepare($sql);
            $params = [':as_of' => $asOf, ':grace' => $graceHours];
            if ($vendorId !== null && $vendorId > 0) {
                $params[':vid'] = $vendorId;
            }
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $promoted = [];
            foreach ($rows as $disc) {
                $discId = (int) $disc['id'];
                $vid = (int) $disc['vendor_id'];
                $sku = (string) $disc['local_sku'];
                $effectiveMode = $reconcileMode;

                // Shadow mode logs the would-be escalation without mutating oms_units
                if ($effectiveMode === self::MODE_SHADOW && ($disc['reconcile_mode'] ?? self::MODE_SHADOW) === self::MODE_SHADOW) {
                    $actions = json_decode((string) ($disc['would_be_actions_json'] ?? '{}'), true) ?: [];
                    if (empty($actions['would_promote_to_lost_suspected'])) {
                        $actions['would_promote_to_lost_suspected'] = true;
                        $actions['grace_hours'] = $graceHours;
                        $actions['would_promote_at'] = $asOf;
                        $this->updateDiscrepancyRow($disc, [
                            'would_be_actions_json' => json_encode($actions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        ], [
                            'at' => $asOf,
                            'event' => 'SHADOW_GRACE_EXPIRED_WOULD_PROMOTE_LOST_SUSPECTED',
                            'grace_hours' => $graceHours,
                        ]);
                    }
                    continue;
                }

                $actions = json_decode((string) ($disc['would_be_actions_json'] ?? '{}'), true) ?: [];
                $candidateIds = array_map('intval', $actions['quarantined_unit_ids'] ?? []);
                if (empty($candidateIds) && !empty($disc['matched_unit_id'])) {
                    $candidateIds = [(int) $disc['matched_unit_id']];
                }

                $unitRows = $this->lockUnexplainedUnitsForGracePromotion($vid, $sku, abs((int) $disc['delta']), $candidateIds);
                $vendorLocs = $this->locationService->ensureVendorLocations($vid);
                $unexpLoc = $vendorLocs['SNAPP_UNEXPLAINED'];
                $claimLoc = $vendorLocs['CLAIM'];
                $promotedUnitIds = [];

                foreach ($unitRows as $u) {
                    $uid = (int) $u['id'];
                    $fromState = (string) $u['state'];
                    $fromLocId = ((int) $u['current_location_id'] === $unexpLoc['id']) ? $unexpLoc['id'] : null;

                    $this->ledgerService->move(
                        $sku,
                        $fromLocId,
                        $claimLoc['id'],
                        1,
                        'LOST_SUSPECTED',
                        "grace_lost:{$discId}:u{$uid}",
                        $uid,
                        null,
                        'FBS_GRACE_EXPIRED',
                        (string) $discId,
                        null,
                        "Unmatched after {$graceHours}h grace period -> LOST_SUSPECTED",
                        'SYSTEM',
                        false
                    );

                    $this->db->prepare(
                        "UPDATE oms_units SET state = 'LOST_SUSPECTED', current_location_id = :loc WHERE id = :uid"
                    )->execute([':loc' => $claimLoc['id'], ':uid' => $uid]);

                    $this->db->prepare(
                        "INSERT INTO oms_unit_state_logs
                            (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
                         VALUES
                            (:uid, :from_st, 'LOST_SUSPECTED', 'SNAPSHOT_RECON', :ref, NULL, 'SYSTEM', :note)"
                    )->execute([
                        ':uid' => $uid,
                        ':from_st' => $fromState,
                        ':ref' => "GRACE_EXPIRED:{$discId}",
                        ':note' => "Promoted to LOST_SUSPECTED after {$graceHours}h grace period",
                    ]);
                    $promotedUnitIds[] = $uid;
                }

                $actions['lost_suspected_unit_ids'] = $promotedUnitIds;
                $updated = $this->updateDiscrepancyRow($disc, [
                    'status' => 'LOST_SUSPECTED',
                    'matched_unit_id' => $disc['matched_unit_id'] ?: ($promotedUnitIds[0] ?? null),
                    'would_be_actions_json' => json_encode($actions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'resolution_note' => "Grace period ({$graceHours}h) expired -> Ready for Claim",
                ], [
                    'at' => $asOf,
                    'event' => 'PROMOTED_TO_LOST_SUSPECTED',
                    'grace_hours' => $graceHours,
                    'unit_ids' => $promotedUnitIds,
                ]);

                $promoted[] = [
                    'discrepancy_id' => $discId,
                    'vendor_id' => $vid,
                    'local_sku' => $sku,
                    'unit_ids' => $promotedUnitIds,
                    'discrepancy' => $updated,
                ];
            }

            return [
                'reconcile_mode' => $reconcileMode,
                'grace_hours' => $graceHours,
                'promoted_count' => count($promoted),
                'items' => $promoted,
            ];
        });
    }

    // =========================================================================
    // 5. 3-STAGE CLAIMS LIFECYCLE + FOUND_RETURNED_W1 REVERSAL
    // =========================================================================

    public function createClaim(
        int $vendorId,
        string $claimReason,
        float $amountClaimed,
        ?int $unitId = null,
        ?int $discrepancyId = null,
        array $evidence = []
    ): array {
        $allowedReasons = ['LOST_IN_FBS', 'DAMAGED_RETURN', 'WRONG_ITEM_RETURNED', 'LOST_IN_TRANSIT'];
        if (!in_array($claimReason, $allowedReasons, true)) {
            throw new OmsValidationException("Invalid claim_reason: {$claimReason}");
        }

        return OmsDb::transactional($this->db, function () use (
            $vendorId,
            $claimReason,
            $amountClaimed,
            $unitId,
            $discrepancyId,
            $evidence
        ): array {
            if ($unitId !== null && empty($evidence['snapshots_before_after'])) {
                $evidence = $this->buildEvidenceBundle($unitId, $discrepancyId, $evidence);
            }

            $ins = $this->db->prepare(
                "INSERT INTO oms_claims
                    (vendor_id, unit_id, discrepancy_id, claim_reason, amount_claimed, status, evidence_json)
                 VALUES
                    (:vid, :uid, :did, :reason, :amt, 'REQUESTED', :ev)"
            );
            $ins->execute([
                ':vid' => $vendorId,
                ':uid' => $unitId,
                ':did' => $discrepancyId,
                ':reason' => $claimReason,
                ':amt' => (string) round(max(0, $amountClaimed), 0),
                ':ev' => !empty($evidence) ? json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            ]);
            $claimId = (int) $this->db->lastInsertId();

            if ($discrepancyId !== null) {
                $this->db->prepare("UPDATE oms_fbs_discrepancies SET status = 'CLAIMED' WHERE id = :id")
                    ->execute([':id' => $discrepancyId]);
            }

            return $this->fetchClaimById($claimId);
        });
    }

    public function requestClaim(array $params): array
    {
        $unitId = isset($params['unit_id']) ? (int) $params['unit_id'] : null;
        $discrepancyId = isset($params['discrepancy_id']) ? (int) $params['discrepancy_id'] : null;
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;
        $ticketNo = isset($params['snapp_ticket_no']) ? trim((string) $params['snapp_ticket_no']) : null;
        $note = isset($params['note']) ? trim((string) $params['note']) : null;
        $extraEvidence = isset($params['evidence']) && is_array($params['evidence']) ? $params['evidence'] : [];

        if (($unitId === null || $unitId <= 0) && ($discrepancyId === null || $discrepancyId <= 0)) {
            throw new OmsValidationException('برای ثبت درخواست خسارت، شناسه واحد یا مغایرت الزامی است.');
        }

        return OmsDb::transactional($this->db, function () use (
            $unitId,
            $discrepancyId,
            $actorId,
            $ticketNo,
            $note,
            $extraEvidence,
            $params
        ): array {
            $unit = null;
            if ($unitId !== null && $unitId > 0) {
                $uStmt = $this->db->prepare("SELECT * FROM oms_units WHERE id = :id FOR UPDATE");
                $uStmt->execute([':id' => $unitId]);
                $unit = $uStmt->fetch(PDO::FETCH_ASSOC);
                if (!$unit) {
                    throw new OmsNotFoundException("واحد OMS با شناسه {$unitId} یافت نشد.");
                }
            }

            $disc = null;
            if ($discrepancyId !== null && $discrepancyId > 0) {
                $dStmt = $this->db->prepare("SELECT * FROM oms_fbs_discrepancies WHERE id = :id FOR UPDATE");
                $dStmt->execute([':id' => $discrepancyId]);
                $disc = $dStmt->fetch(PDO::FETCH_ASSOC);
                if (!$disc) {
                    throw new OmsNotFoundException("ردیف مغایرت #{$discrepancyId} یافت نشد.");
                }
                if ($unit === null && !empty($disc['matched_unit_id'])) {
                    $uStmt = $this->db->prepare("SELECT * FROM oms_units WHERE id = :id FOR UPDATE");
                    $uStmt->execute([':id' => (int) $disc['matched_unit_id']]);
                    $unit = $uStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                    $unitId = $unit ? (int) $unit['id'] : null;
                }
            } elseif ($unit !== null) {
                $dFind = $this->db->prepare(
                    "SELECT * FROM oms_fbs_discrepancies
                     WHERE matched_unit_id = :uid AND status IN ('OPEN', 'LOST_SUSPECTED')
                     ORDER BY id DESC LIMIT 1 FOR UPDATE"
                );
                $dFind->execute([':uid' => $unitId]);
                $disc = $dFind->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($disc) {
                    $discrepancyId = (int) $disc['id'];
                }
            }

            $vendorId = $unit ? (int) ($unit['vendor_id'] ?? 1) : (int) ($disc['vendor_id'] ?? 1);

            $claimReason = isset($params['claim_reason']) ? strtoupper(trim((string) $params['claim_reason'])) : '';
            if ($claimReason === '') {
                if ($unit && $unit['state'] === 'RECEIVED_DAMAGED') {
                    $claimReason = 'DAMAGED_RETURN';
                } elseif ($unit && $unit['state'] === 'RECEIVED_QC') {
                    $claimReason = 'WRONG_ITEM_RETURNED';
                } else {
                    $claimReason = 'LOST_IN_FBS';
                }
            }
            $allowedReasons = ['LOST_IN_FBS', 'DAMAGED_RETURN', 'WRONG_ITEM_RETURNED', 'LOST_IN_TRANSIT'];
            if (!in_array($claimReason, $allowedReasons, true)) {
                throw new OmsValidationException("علت درخواست خسارت نامعتبر است: {$claimReason}");
            }

            $amountClaimed = isset($params['amount_claimed'])
                ? (float) $params['amount_claimed']
                : $this->resolveDefaultClaimAmount($unit, $disc ? (string) $disc['local_sku'] : null);

            $evidence = $unitId
                ? $this->buildEvidenceBundle($unitId, $discrepancyId, $extraEvidence)
                : $this->buildDiscrepancyEvidenceBundle($disc, $extraEvidence);

            // Check if a draft REQUESTED claim already exists for this unit (e.g. created by Station 3)
            $existingClaim = null;
            if ($unitId !== null && $unitId > 0) {
                $cStmt = $this->db->prepare(
                    "SELECT * FROM oms_claims WHERE unit_id = :uid AND status = 'REQUESTED' ORDER BY id DESC LIMIT 1 FOR UPDATE"
                );
                $cStmt->execute([':uid' => $unitId]);
                $existingClaim = $cStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            }

            if ($existingClaim) {
                $claimId = (int) $existingClaim['id'];
                $prevEv = json_decode((string) ($existingClaim['evidence_json'] ?? '{}'), true) ?: [];
                $mergedEv = array_merge($prevEv, $evidence);
                $this->db->prepare(
                    "UPDATE oms_claims
                     SET discrepancy_id = COALESCE(discrepancy_id, :did),
                         claim_reason = :reason,
                         amount_claimed = :amt,
                         snapp_ticket_no = COALESCE(:ticket, snapp_ticket_no),
                         decision_note = COALESCE(:dnote, decision_note),
                         requested_by = COALESCE(requested_by, :req_by),
                         evidence_json = :ev
                     WHERE id = :cid"
                )->execute([
                    ':did' => $discrepancyId,
                    ':reason' => $claimReason,
                    ':amt' => (string) round(max(0, $amountClaimed), 0),
                    ':ticket' => $ticketNo !== '' ? $ticketNo : null,
                    ':dnote' => $note !== '' ? $note : null,
                    ':req_by' => $actorId,
                    ':ev' => json_encode($mergedEv, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ':cid' => $claimId,
                ]);
            } else {
                $ins = $this->db->prepare(
                    "INSERT INTO oms_claims
                        (vendor_id, unit_id, discrepancy_id, snapp_ticket_no, claim_reason, amount_claimed, status, evidence_json, decision_note, requested_by)
                     VALUES
                        (:vid, :uid, :did, :ticket, :reason, :amt, 'REQUESTED', :ev, :dnote, :req_by)"
                );
                $ins->execute([
                    ':vid' => $vendorId,
                    ':uid' => $unitId,
                    ':did' => $discrepancyId,
                    ':ticket' => $ticketNo !== '' ? $ticketNo : null,
                    ':reason' => $claimReason,
                    ':amt' => (string) round(max(0, $amountClaimed), 0),
                    ':ev' => json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ':dnote' => $note !== '' ? $note : null,
                    ':req_by' => $actorId,
                ]);
                $claimId = (int) $this->db->lastInsertId();
            }

            if ($unit !== null) {
                $fromState = (string) $unit['state'];
                if (in_array($fromState, ['LOST_SUSPECTED', 'RECEIVED_DAMAGED', 'RECEIVED_QC'], true)) {
                    $this->assertUnitClaimTransition($fromState, 'CLAIM_REQUESTED');
                    $newLocId = (int) $unit['current_location_id'];
                    $currLoc = $this->locationService->getById($newLocId);
                    // Only move virtual pool units into CLAIM:{vendor_id}; keep physical damaged/QC units in W1_DAMAGED/W1_QC
                    if (in_array($currLoc['location_type'], ['SNAPP_FBS', 'SNAPP_UNEXPLAINED', 'UNEXPLAINED', 'RETURN_TRANSIT', 'TRANSIT_OUT'], true)) {
                        $claimLoc = $this->locationService->ensureVendorLocations($vendorId)['CLAIM'];
                        $this->ledgerService->move(
                            (string) $unit['ordered_sku'],
                            in_array($currLoc['location_type'], ['SNAPP_FBS', 'UNEXPLAINED', 'TRANSIT_OUT'], true) ? $currLoc['id'] : null,
                            $claimLoc['id'],
                            1,
                            'LOST_SUSPECTED',
                            "claim_req:{$claimId}:u{$unitId}",
                            $unitId,
                            null,
                            'CLAIM_REQUESTED',
                            (string) $claimId,
                            $actorId,
                            "Claim #{$claimId} requested ({$claimReason})",
                            'PACHIN',
                            false
                        );
                        $newLocId = $claimLoc['id'];
                    }

                    $this->db->prepare("UPDATE oms_units SET state = 'CLAIM_REQUESTED', current_location_id = :loc WHERE id = :uid")
                        ->execute([':loc' => $newLocId, ':uid' => $unitId]);

                    $this->db->prepare(
                        "INSERT INTO oms_unit_state_logs
                            (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
                         VALUES
                            (:uid, :from_st, 'CLAIM_REQUESTED', 'MANAGER_ACTION', :ref, :aid, 'PACHIN', :note)"
                    )->execute([
                        ':uid' => $unitId,
                        ':from_st' => $fromState,
                        ':ref' => "CLAIM_REQ:{$claimId}",
                        ':aid' => $actorId,
                        ':note' => "Claim #{$claimId} requested ({$claimReason})",
                    ]);
                }
            }

            if ($discrepancyId !== null) {
                $this->db->prepare("UPDATE oms_fbs_discrepancies SET status = 'CLAIMED' WHERE id = :id")
                    ->execute([':id' => $discrepancyId]);
            }

            // NEVER emit Berelian receivable/revenue event on LOST_SUSPECTED or CLAIM_REQUESTED
            return $this->fetchClaimById($claimId);
        });
    }

    public function approveClaim(int $claimId, float $amountApproved, array $params = []): array
    {
        if ($claimId <= 0 || $amountApproved <= 0) {
            throw new OmsValidationException('شناسه پرونده و مبلغ تاییدشده بزرگ‌تر از صفر الزامی است.');
        }

        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;
        $note = isset($params['note']) ? trim((string) $params['note']) : null;
        $ticketNo = isset($params['snapp_ticket_no']) ? trim((string) $params['snapp_ticket_no']) : null;

        return OmsDb::transactional($this->db, function () use ($claimId, $amountApproved, $actorId, $note, $ticketNo): array {
            $claim = $this->lockClaim($claimId);
            if ($claim['status'] === 'APPROVED') {
                return ['idempotent_replay' => true, 'claim' => $claim];
            }
            if ($claim['status'] !== 'REQUESTED') {
                throw new InvalidStateTransitionException("تایید پرونده خسارت #{$claimId} از وضعیت فعلی ({$claim['status']}) مجاز نیست.");
            }

            $roundedAmt = (string) round($amountApproved, 0);
            $this->db->prepare(
                "UPDATE oms_claims
                 SET status = 'APPROVED',
                     amount_approved = :amt,
                     snapp_ticket_no = COALESCE(:ticket, snapp_ticket_no),
                     decision_note = COALESCE(:dnote, decision_note),
                     approved_by = :aid,
                     approved_at = NOW()
                 WHERE id = :cid"
            )->execute([
                ':amt' => $roundedAmt,
                ':ticket' => $ticketNo !== '' ? $ticketNo : null,
                ':dnote' => $note !== '' ? $note : null,
                ':aid' => $actorId,
                ':cid' => $claimId,
            ]);

            if (!empty($claim['unit_id'])) {
                $uid = (int) $claim['unit_id'];
                $uStmt = $this->db->prepare("SELECT * FROM oms_units WHERE id = :id FOR UPDATE");
                $uStmt->execute([':id' => $uid]);
                $unit = $uStmt->fetch(PDO::FETCH_ASSOC);
                if ($unit) {
                    $curState = (string) $unit['state'];
                    if (in_array($curState, ['LOST_SUSPECTED', 'RECEIVED_DAMAGED', 'RECEIVED_QC'], true)) {
                        $this->db->prepare("UPDATE oms_units SET state = 'CLAIM_REQUESTED' WHERE id = :uid")->execute([':uid' => $uid]);
                        $this->db->prepare(
                            "INSERT INTO oms_unit_state_logs (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
                             VALUES (:uid, :fs, 'CLAIM_REQUESTED', 'MANAGER_ACTION', :ref, :aid, 'PACHIN', :note)"
                        )->execute([':uid' => $uid, ':fs' => $curState, ':ref' => "CLAIM_REQ:{$claimId}", ':aid' => $actorId, ':note' => "Auto-advanced on approval of claim #{$claimId}"]);
                        $curState = 'CLAIM_REQUESTED';
                    }
                    $this->assertUnitClaimTransition($curState, 'CLAIM_APPROVED');
                    $this->db->prepare("UPDATE oms_units SET state = 'CLAIM_APPROVED' WHERE id = :uid")->execute([':uid' => $uid]);
                    $this->db->prepare(
                        "INSERT INTO oms_unit_state_logs (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
                         VALUES (:uid, :fs, 'CLAIM_APPROVED', 'MANAGER_ACTION', :ref, :aid, 'PACHIN', :note)"
                    )->execute([
                        ':uid' => $uid,
                        ':fs' => $curState,
                        ':ref' => "CLAIM_APP:{$claimId}",
                        ':aid' => $actorId,
                        ':note' => "Claim #{$claimId} approved for {$roundedAmt}",
                    ]);
                }
            }

            $outboxId = $this->outboxService->enqueue(
                'BERELIAN',
                'CLAIM_APPROVED',
                "claim:{$claimId}",
                [
                    'claim_id' => $claimId,
                    'vendor_id' => (int) $claim['vendor_id'],
                    'unit_id' => $claim['unit_id'] !== null ? (int) $claim['unit_id'] : null,
                    'discrepancy_id' => $claim['discrepancy_id'] !== null ? (int) $claim['discrepancy_id'] : null,
                    'claim_reason' => $claim['claim_reason'],
                    'amount_approved' => (int) $roundedAmt,
                    'snapp_ticket_no' => $ticketNo ?: $claim['snapp_ticket_no'],
                    'approved_at' => date('Y-m-d H:i:s'),
                ],
                "berelian_claim_approved:{$claimId}",
                null,
                OutboxService::PRIORITY_HIGH
            );

            return [
                'idempotent_replay' => false,
                'claim' => $this->fetchClaimById($claimId),
                'berelian_outbox_id' => $outboxId,
            ];
        });
    }

    public function rejectClaim(int $claimId, array $params = []): array
    {
        if (empty($params['is_manager'])) {
            throw new UnauthorizedManagerActionException('رد پرونده خسارت (Write-off) نیازمند تایید مدیر است.');
        }
        if (array_key_exists('confirm_write_off', $params) && empty($params['confirm_write_off'])) {
            throw new OmsValidationException('تایید صریح مدیر برای رد / ثبت زیان قطعی (Write-off) الزامی است.');
        }

        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;
        $note = trim((string) ($params['note'] ?? 'رد شده و ثبت زیان قطعی توسط مدیر'));

        return OmsDb::transactional($this->db, function () use ($claimId, $actorId, $note): array {
            $claim = $this->lockClaim($claimId);
            if ($claim['status'] === 'REJECTED') {
                return ['idempotent_replay' => true, 'claim' => $claim];
            }
            if ($claim['status'] !== 'REQUESTED') {
                throw new InvalidStateTransitionException("رد پرونده خسارت #{$claimId} از وضعیت فعلی ({$claim['status']}) مجاز نیست.");
            }

            $this->db->prepare(
                "UPDATE oms_claims
                 SET status = 'REJECTED',
                     decision_note = :dnote,
                     rejected_at = NOW()
                 WHERE id = :cid"
            )->execute([':dnote' => mb_substr($note, 0, 255, 'UTF-8'), ':cid' => $claimId]);

            if (!empty($claim['discrepancy_id'])) {
                $this->db->prepare(
                    "UPDATE oms_fbs_discrepancies
                     SET status = 'WRITTEN_OFF', resolved_at = NOW(), resolution_note = :rnote
                     WHERE id = :did"
                )->execute([
                    ':rnote' => mb_substr("Claim #{$claimId} rejected/written off: {$note}", 0, 255, 'UTF-8'),
                    ':did' => (int) $claim['discrepancy_id'],
                ]);
            }

            if (!empty($claim['unit_id'])) {
                $uid = (int) $claim['unit_id'];
                $uStmt = $this->db->prepare("SELECT state FROM oms_units WHERE id = :id FOR UPDATE");
                $uStmt->execute([':id' => $uid]);
                $curState = $uStmt->fetchColumn();
                if ($curState !== false) {
                    $this->db->prepare(
                        "INSERT INTO oms_unit_state_logs (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
                         VALUES (:uid, :fs, :ts, 'MANAGER_ACTION', :ref, :aid, 'PACHIN', :note)"
                    )->execute([
                        ':uid' => $uid,
                        ':fs' => (string) $curState,
                        ':ts' => (string) $curState,
                        ':ref' => "CLAIM_REJECT:{$claimId}",
                        ':aid' => $actorId,
                        ':note' => mb_substr("Claim #{$claimId} rejected (write-off): {$note}", 0, 255, 'UTF-8'),
                    ]);
                }
            }

            return [
                'idempotent_replay' => false,
                'claim' => $this->fetchClaimById($claimId),
            ];
        });
    }

    public function markClaimPaid(int $claimId, float $amountPaid, array $params = []): array
    {
        if ($claimId <= 0 || $amountPaid <= 0) {
            throw new OmsValidationException('شناسه پرونده خسارت و مبلغ پرداخت‌شده بزرگ‌تر از صفر الزامی است.');
        }

        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;
        $note = isset($params['note']) ? trim((string) $params['note']) : null;

        return OmsDb::transactional($this->db, function () use ($claimId, $amountPaid, $actorId, $note): array {
            $claim = $this->lockClaim($claimId);
            if ($claim['status'] === 'PAID') {
                return ['idempotent_replay' => true, 'claim' => $claim];
            }
            if ($claim['status'] !== 'APPROVED') {
                throw new InvalidStateTransitionException("ثبت تسویه برای پرونده خسارت #{$claimId} از وضعیت {$claim['status']} مجاز نیست (ابتدا باید تایید شود).");
            }

            $roundedPaid = (string) round($amountPaid, 0);
            $this->db->prepare(
                "UPDATE oms_claims
                 SET status = 'PAID',
                     amount_paid = :amt,
                     decision_note = COALESCE(:dnote, decision_note),
                     paid_by = :aid,
                     paid_at = NOW()
                 WHERE id = :cid"
            )->execute([
                ':amt' => $roundedPaid,
                ':dnote' => $note !== '' ? $note : null,
                ':aid' => $actorId,
                ':cid' => $claimId,
            ]);

            if (!empty($claim['unit_id'])) {
                $uid = (int) $claim['unit_id'];
                $uStmt = $this->db->prepare("SELECT * FROM oms_units WHERE id = :id FOR UPDATE");
                $uStmt->execute([':id' => $uid]);
                $unit = $uStmt->fetch(PDO::FETCH_ASSOC);
                if ($unit) {
                    $this->assertUnitClaimTransition((string) $unit['state'], 'CLAIM_PAID');
                    $this->db->prepare("UPDATE oms_units SET state = 'CLAIM_PAID' WHERE id = :uid")->execute([':uid' => $uid]);
                    $this->db->prepare(
                        "INSERT INTO oms_unit_state_logs (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
                         VALUES (:uid, :fs, 'CLAIM_PAID', 'MANAGER_ACTION', :ref, :aid, 'PACHIN', :note)"
                    )->execute([
                        ':uid' => $uid,
                        ':fs' => (string) $unit['state'],
                        ':ref' => "CLAIM_PAID:{$claimId}",
                        ':aid' => $actorId,
                        ':note' => "Claim #{$claimId} settled/paid ({$roundedPaid})",
                    ]);
                }
            }

            $outboxId = $this->outboxService->enqueue(
                'BERELIAN',
                'CLAIM_PAID',
                "claim:{$claimId}",
                [
                    'claim_id' => $claimId,
                    'vendor_id' => (int) $claim['vendor_id'],
                    'unit_id' => $claim['unit_id'] !== null ? (int) $claim['unit_id'] : null,
                    'claim_reason' => $claim['claim_reason'],
                    'amount_approved' => $claim['amount_approved'] !== null ? (int) $claim['amount_approved'] : null,
                    'amount_paid' => (int) $roundedPaid,
                    'paid_at' => date('Y-m-d H:i:s'),
                ],
                "berelian_claim_paid:{$claimId}",
                null,
                OutboxService::PRIORITY_HIGH
            );

            return [
                'idempotent_replay' => false,
                'claim' => $this->fetchClaimById($claimId),
                'berelian_outbox_id' => $outboxId,
            ];
        });
    }

    public function reverseClaimForFoundReturn(int $unitId, array $params = []): array
    {
        $unit = $this->lifecycleService->getUnit($unitId);
        $actualSku = trim((string) ($params['actual_scanned_sku'] ?? ($unit['shipped_sku'] ?: $unit['ordered_sku'])));
        $condition = strtoupper(trim((string) ($params['condition'] ?? 'SALABLE')));
        $idempotencyKey = trim((string) ($params['idempotency_key'] ?? ("found_rev_{$unitId}_" . uniqid('', true))));

        return $this->lifecycleService->receivePhysicalReturn([
            'unit_id' => $unitId,
            'actual_scanned_sku' => $actualSku,
            'condition' => $condition,
            'agreed_pezhvak_return' => !empty($params['agreed_pezhvak_return']),
            'refund_pezhvak_fee' => !empty($params['refund_pezhvak_fee']),
            'is_manager' => !empty($params['is_manager']),
            'actor_id' => isset($params['actor_id']) ? (int) $params['actor_id'] : null,
            'actor_source' => strtoupper(trim((string) ($params['actor_source'] ?? 'PACHIN'))),
            'idempotency_key' => $idempotencyKey,
            'note' => isset($params['note']) ? trim((string) $params['note']) : 'Lost unit physically found & returned to W1',
        ]);
    }

    // =========================================================================
    // 6. CLEAN DAY-1 CUTOVER TOOL (dry_run=true default!)
    // =========================================================================

    public function previewCutover(array $params = []): array
    {
        $params['dry_run'] = true;
        return $this->runCutover($params);
    }

    public function runCutover(array $params = []): array
    {
        $dryRun = !array_key_exists('dry_run', $params)
            || ($params['dry_run'] !== false && $params['dry_run'] !== 0 && $params['dry_run'] !== '0' && strtolower((string) $params['dry_run']) !== 'false');
        $filterVendorId = isset($params['vendor_id']) && (int) $params['vendor_id'] > 0 ? (int) $params['vendor_id'] : null;
        $allowCachedFallback = !empty($params['allow_cached_fallback']);
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;

        // 1. Pre-cutover safety check on oms_stock_balances vs legacy inventory
        $warnings = $this->buildCutoverSafetyWarnings();

        // 2. Load active vendors
        $vendors = $this->loadVendors($filterVendorId);
        $vendorsById = [];
        foreach ($vendors as $v) {
            $vendorsById[(int) $v['id']] = $v;
        }

        // 3. Load live SnappShop warehouse_stock per (vendor_id, vpi)
        $liveProducts = [];
        if (isset($params['live_products']) && is_array($params['live_products'])) {
            $liveProducts = $this->normalizeProvidedLiveProducts($params['live_products'], $filterVendorId);
        } elseif (isset($params['api_fetcher']) && is_callable($params['api_fetcher'])) {
            foreach ($vendors as $v) {
                $fetched = ($params['api_fetcher'])($v);
                if (is_array($fetched)) {
                    $liveProducts = array_merge($liveProducts, $this->normalizeProvidedLiveProducts($fetched, (int) $v['id']));
                }
            }
        } else {
            $apiPull = $this->pullLiveProductsFromSnappApi($vendors, $allowCachedFallback);
            $liveProducts = $apiPull['products'];
            if (!empty($apiPull['warnings'])) {
                $warnings = array_merge($warnings, $apiPull['warnings']);
            }
        }

        // 4. Load legacy local-guessed FBS items (including return_received_date) from woo-snappshop-connector
        $legacyGuesses = isset($params['legacy_guesses']) && is_array($params['legacy_guesses'])
            ? $params['legacy_guesses']
            : $this->loadLegacyWscFbsGuesses($filterVendorId);

        // Index live warehouse_stock per vendor+sku and per vendor+vpi
        $liveByVendorVpi = [];
        $liveSumByVendorSku = [];
        $unmappedSkus = [];
        $knownSkus = $this->loadProductVariantSkuSet();

        foreach ($liveProducts as $lp) {
            $vid = (int) $lp['vendor_id'];
            $vpi = trim((string) $lp['vendor_product_info_id']);
            $sku = trim((string) ($lp['local_sku'] ?? ''));
            $whQty = max(0, (int) ($lp['warehouse_stock'] ?? 0));
            if ($vid <= 0 || $vpi === '' || $sku === '' || !isset($knownSkus[$sku])) {
                if (($sku !== '' || $vpi !== '') && $whQty > 0) {
                    $unmappedSkus[] = ['vendor_id' => $vid, 'vpi' => $vpi, 'sku' => $sku, 'warehouse_stock' => $whQty];
                }
                continue;
            }
            $k = "{$vid}|{$vpi}";
            $liveByVendorVpi[$k] = [
                'vendor_id' => $vid,
                'vendor_product_info_id' => $vpi,
                'snapp_inventory_product_id' => $lp['snapp_inventory_product_id'] ?? null,
                'local_sku' => $sku,
                'warehouse_stock' => $whQty,
                'remote_stock' => max(0, (int) ($lp['remote_stock'] ?? 0)),
                'is_active' => !array_key_exists('is_active', $lp) || !empty($lp['is_active']),
            ];
            $liveSumByVendorSku[$vid][$sku] = ($liveSumByVendorSku[$vid][$sku] ?? 0) + $whQty;
        }

        // Compute excess legacy guesses above live warehouse_stock per (vendor_id, sku)
        $quarantinePlan = [];
        foreach ($legacyGuesses as $vidRaw => $skuMap) {
            $vid = (int) $vidRaw;
            if (($filterVendorId !== null && $vid !== $filterVendorId) || !is_array($skuMap)) {
                continue;
            }
            foreach ($skuMap as $skuRaw => $legacyQtyRaw) {
                $sku = trim((string) $skuRaw);
                $legacyQty = max(0, (int) $legacyQtyRaw);
                if ($sku === '' || $legacyQty <= 0 || !isset($knownSkus[$sku])) {
                    continue;
                }
                $liveQtyForSku = (int) ($liveSumByVendorSku[$vid][$sku] ?? 0);
                $excess = max(0, $legacyQty - $liveQtyForSku);
                if ($excess > 0) {
                    $quarantinePlan[] = [
                        'vendor_id' => $vid,
                        'local_sku' => $sku,
                        'legacy_guessed_qty' => $legacyQty,
                        'live_warehouse_stock' => $liveQtyForSku,
                        'quarantined_qty' => $excess,
                    ];
                }
            }
        }

        // Load SKU valuations for financial reporting
        $skuCosts = $this->loadSkuUnitCosts(array_unique(array_merge(
            array_column($liveByVendorVpi, 'local_sku'),
            array_column($quarantinePlan, 'local_sku')
        )));

        // Count existing idempotent cutover units so repeated runs preview/apply cleanly
        $existingOpeningCounts = $this->loadExistingCutoverUnitCounts('CUTOVER-OPEN-%');
        $existingLegacyCounts = $this->loadExistingCutoverUnitCounts('LEGACY-AUDIT-%');

        $reportByVendor = [];
        foreach ($vendorsById as $vid => $v) {
            $reportByVendor[$vid] = [
                'vendor_id' => $vid,
                'vendor_code' => $v['vendor_code'],
                'vendor_label' => $v['label'],
                'opening_live_fbs_count' => 0,
                'opening_live_fbs_created' => 0,
                'opening_live_fbs_value' => 0,
                'legacy_guessed_total' => 0,
                'quarantined_legacy_count' => 0,
                'quarantined_legacy_created' => 0,
                'quarantined_legacy_value' => 0,
                'skus_opening_count' => 0,
                'skus_quarantined_count' => 0,
                'opening_items' => [],
                'quarantined_items' => [],
            ];
        }

        foreach ($legacyGuesses as $vidRaw => $skuMap) {
            $vid = (int) $vidRaw;
            if (!isset($reportByVendor[$vid]) || !is_array($skuMap)) {
                continue;
            }
            foreach ($skuMap as $qty) {
                $reportByVendor[$vid]['legacy_guessed_total'] += max(0, (int) $qty);
            }
        }

        if (!$dryRun) {
            OmsDb::transactional($this->db, function () use (
                $liveByVendorVpi,
                $quarantinePlan,
                $skuCosts,
                $existingOpeningCounts,
                $existingLegacyCounts,
                $actorId,
                &$reportByVendor
            ): void {
                foreach ($liveByVendorVpi as $row) {
                    $vid = (int) $row['vendor_id'];
                    $vpi = $row['vendor_product_info_id'];
                    $sku = $row['local_sku'];
                    $whQty = (int) $row['warehouse_stock'];
                    $cost = (int) round($skuCosts[$sku] ?? 0);

                    $this->ensureVpiMapExists($vid, $vpi, $row['snapp_inventory_product_id'], $sku);
                    $this->db->prepare(
                        "UPDATE oms_snapp_vpi_map
                         SET last_api_stock = :rs, last_api_warehouse_stock = :ws, is_active = :act, last_synced_at = NOW()
                         WHERE vendor_id = :vid AND vendor_product_info_id = :vpi"
                    )->execute([
                        ':rs' => $row['remote_stock'],
                        ':ws' => $whQty,
                        ':act' => $row['is_active'] ? 1 : 0,
                        ':vid' => $vid,
                        ':vpi' => $vpi,
                    ]);

                    // Append baseline snapshot (only if none exists yet with same count, or record cutover baseline)
                    $this->db->prepare(
                        "INSERT INTO oms_fbs_snapshots
                            (vendor_id, vendor_product_info_id, local_sku, warehouse_stock, remote_stock, is_active, fetched_at)
                         VALUES (:vid, :vpi, :sku, :ws, :rs, :act, NOW())"
                    )->execute([
                        ':vid' => $vid,
                        ':vpi' => $vpi,
                        ':sku' => $sku,
                        ':ws' => $whQty,
                        ':rs' => $row['remote_stock'],
                        ':act' => $row['is_active'] ? 1 : 0,
                    ]);

                    if ($whQty <= 0) {
                        continue;
                    }

                    $orderNum = "CUTOVER-OPEN-{$vid}-{$vpi}";
                    $already = (int) ($existingOpeningCounts[$orderNum] ?? 0);
                    $toCreate = max(0, $whQty - $already);

                    if ($toCreate > 0) {
                        $vendorLocs = $this->locationService->ensureVendorLocations($vid);
                        $fbsLoc = $vendorLocs['SNAPP_FBS'];
                        $this->ledgerService->move(
                            $sku,
                            null,
                            $fbsLoc['id'],
                            $toCreate,
                            'INITIAL_OPENING',
                            "cutover_open:{$vid}:{$vpi}:from{$already}",
                            null,
                            null,
                            'CUTOVER_OPENING',
                            $orderNum,
                            $actorId,
                            "Day-1 Cutover live warehouse_stock opening balance ({$toCreate} units)",
                            'SYSTEM',
                            false
                        );

                        $insUnit = $this->db->prepare(
                            "INSERT INTO oms_units
                                (channel, vendor_id, order_number, ordered_sku, current_location_id, state, condition_status, unit_cost, fbs_entered_at)
                             VALUES
                                ('SNAPP', :vid, :onum, :sku, :loc, 'AT_FBS', 'SALABLE', :cost, NOW())"
                        );
                        $insLog = $this->db->prepare(
                            "INSERT INTO oms_unit_state_logs
                                (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
                             VALUES
                                (:uid, NULL, 'AT_FBS', 'SYSTEM', :ref, :aid, 'SYSTEM', 'INITIAL_OPENING: Day-1 FBS Cutover')"
                        );

                        for ($i = $already + 1; $i <= $whQty; $i++) {
                            $insUnit->execute([
                                ':vid' => $vid,
                                ':onum' => $orderNum,
                                ':sku' => $sku,
                                ':loc' => $fbsLoc['id'],
                                ':cost' => (string) $cost,
                            ]);
                            $uid = (int) $this->db->lastInsertId();
                            $insLog->execute([
                                ':uid' => $uid,
                                ':ref' => "CUTOVER_OPEN:{$vid}:{$vpi}:{$i}",
                                ':aid' => $actorId,
                            ]);
                        }
                    }

                    $reportByVendor[$vid]['opening_live_fbs_count'] += $whQty;
                    $reportByVendor[$vid]['opening_live_fbs_created'] += $toCreate;
                    $reportByVendor[$vid]['opening_live_fbs_value'] += $whQty * $cost;
                    $reportByVendor[$vid]['skus_opening_count']++;
                    $reportByVendor[$vid]['opening_items'][] = [
                        'vpi' => $vpi,
                        'local_sku' => $sku,
                        'warehouse_stock' => $whQty,
                        'created' => $toCreate,
                        'unit_cost' => $cost,
                        'total_value' => $whQty * $cost,
                    ];
                }

                foreach ($quarantinePlan as $qRow) {
                    $vid = (int) $qRow['vendor_id'];
                    $sku = $qRow['local_sku'];
                    $excess = (int) $qRow['quarantined_qty'];
                    $cost = (int) round($skuCosts[$sku] ?? 0);
                    $orderNum = "LEGACY-AUDIT-{$vid}-{$sku}";
                    $already = (int) ($existingLegacyCounts[$orderNum] ?? 0);
                    $toCreate = max(0, $excess - $already);
                    $firstNewUnitId = null;

                    if ($toCreate > 0) {
                        $vendorLocs = $this->locationService->ensureVendorLocations($vid);
                        $unexpLoc = $vendorLocs['SNAPP_UNEXPLAINED'];

                        $this->ledgerService->move(
                            $sku,
                            null,
                            $unexpLoc['id'],
                            $toCreate,
                            'FBS_UNEXPLAINED',
                            "cutover_legacy:{$vid}:{$sku}:from{$already}",
                            null,
                            null,
                            'LEGACY_CUTOVER_AUDIT',
                            $orderNum,
                            $actorId,
                            "LEGACY_CUTOVER_AUDIT: Excess legacy local guess above live warehouse_stock ({$toCreate} units)",
                            'SYSTEM',
                            false
                        );

                        $insUnit = $this->db->prepare(
                            "INSERT INTO oms_units
                                (channel, vendor_id, order_number, ordered_sku, current_location_id, state, condition_status, unit_cost)
                             VALUES
                                ('SNAPP', :vid, :onum, :sku, :loc, 'SNAPP_UNEXPLAINED', 'UNKNOWN', :cost)"
                        );
                        $insLog = $this->db->prepare(
                            "INSERT INTO oms_unit_state_logs
                                (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
                             VALUES
                                (:uid, NULL, 'SNAPP_UNEXPLAINED', 'SYSTEM', :ref, :aid, 'SYSTEM', 'LEGACY_CUTOVER_AUDIT: Quarantined excess legacy FBS guess')"
                        );

                        for ($i = $already + 1; $i <= $excess; $i++) {
                            $insUnit->execute([
                                ':vid' => $vid,
                                ':onum' => $orderNum,
                                ':sku' => $sku,
                                ':loc' => $unexpLoc['id'],
                                ':cost' => (string) $cost,
                            ]);
                            $uid = (int) $this->db->lastInsertId();
                            if ($firstNewUnitId === null) {
                                $firstNewUnitId = $uid;
                            }
                            $insLog->execute([
                                ':uid' => $uid,
                                ':ref' => "LEGACY_AUDIT:{$vid}:{$sku}:{$i}",
                                ':aid' => $actorId,
                            ]);
                        }

                        $vpiForSku = $this->findFirstVpiForVendorSku($vid, $sku) ?? ('LEGACY:' . $sku);
                        $this->insertDiscrepancyRow([
                            'vendor_id' => $vid,
                            'vendor_product_info_id' => $vpiForSku,
                            'local_sku' => $sku,
                            'delta' => -$toCreate,
                            'consecutive_hits' => 2,
                            'status' => 'OPEN',
                            'reconcile_mode' => self::MODE_ACTIVE,
                            'stabilized_at' => date('Y-m-d H:i:s'),
                            'matched_unit_id' => $firstNewUnitId,
                            'expected_fbs_count' => $qRow['legacy_guessed_qty'],
                            'observed_warehouse_stock' => $qRow['live_warehouse_stock'],
                            'in_transit_consignment_count' => 0,
                            'would_be_actions' => ['tag' => 'LEGACY_CUTOVER_AUDIT', 'quarantined_qty' => $toCreate],
                            'resolution_note' => 'LEGACY_CUTOVER_AUDIT: Quarantined excess legacy plugin FBS guess',
                            'timeline_event' => [
                                'at' => date('Y-m-d H:i:s'),
                                'event' => 'LEGACY_CUTOVER_AUDIT_QUARANTINED',
                                'legacy_guessed' => $qRow['legacy_guessed_qty'],
                                'live_warehouse_stock' => $qRow['live_warehouse_stock'],
                                'quarantined_qty' => $toCreate,
                            ],
                        ]);
                    }

                    $reportByVendor[$vid]['quarantined_legacy_count'] += $excess;
                    $reportByVendor[$vid]['quarantined_legacy_created'] += $toCreate;
                    $reportByVendor[$vid]['quarantined_legacy_value'] += $excess * $cost;
                    $reportByVendor[$vid]['skus_quarantined_count']++;
                    $reportByVendor[$vid]['quarantined_items'][] = [
                        'local_sku' => $sku,
                        'legacy_guessed_qty' => $qRow['legacy_guessed_qty'],
                        'live_warehouse_stock' => $qRow['live_warehouse_stock'],
                        'quarantined_qty' => $excess,
                        'created' => $toCreate,
                        'unit_cost' => $cost,
                        'total_value' => $excess * $cost,
                        'tag' => 'LEGACY_CUTOVER_AUDIT',
                    ];
                }

                $this->db->prepare(
                    "INSERT INTO system_settings (setting_key, setting_value, description)
                     VALUES ('oms_fbs_cutover_completed_at', NOW(), 'Timestamp of executed Day-1 FBS Cutover')
                     ON DUPLICATE KEY UPDATE setting_value = NOW()"
                )->execute();
            });
        } else {
            // Dry-run calculation (zero DB mutations!)
            foreach ($liveByVendorVpi as $row) {
                $vid = (int) $row['vendor_id'];
                $vpi = $row['vendor_product_info_id'];
                $sku = $row['local_sku'];
                $whQty = (int) $row['warehouse_stock'];
                if ($whQty <= 0 || !isset($reportByVendor[$vid])) {
                    continue;
                }
                $cost = (int) round($skuCosts[$sku] ?? 0);
                $orderNum = "CUTOVER-OPEN-{$vid}-{$vpi}";
                $already = (int) ($existingOpeningCounts[$orderNum] ?? 0);
                $toCreate = max(0, $whQty - $already);

                $reportByVendor[$vid]['opening_live_fbs_count'] += $whQty;
                $reportByVendor[$vid]['opening_live_fbs_created'] += $toCreate;
                $reportByVendor[$vid]['opening_live_fbs_value'] += $whQty * $cost;
                $reportByVendor[$vid]['skus_opening_count']++;
                $reportByVendor[$vid]['opening_items'][] = [
                    'vpi' => $vpi,
                    'local_sku' => $sku,
                    'warehouse_stock' => $whQty,
                    'would_create' => $toCreate,
                    'unit_cost' => $cost,
                    'total_value' => $whQty * $cost,
                ];
            }

            foreach ($quarantinePlan as $qRow) {
                $vid = (int) $qRow['vendor_id'];
                $sku = $qRow['local_sku'];
                $excess = (int) $qRow['quarantined_qty'];
                if (!isset($reportByVendor[$vid])) {
                    continue;
                }
                $cost = (int) round($skuCosts[$sku] ?? 0);
                $orderNum = "LEGACY-AUDIT-{$vid}-{$sku}";
                $already = (int) ($existingLegacyCounts[$orderNum] ?? 0);
                $toCreate = max(0, $excess - $already);

                $reportByVendor[$vid]['quarantined_legacy_count'] += $excess;
                $reportByVendor[$vid]['quarantined_legacy_created'] += $toCreate;
                $reportByVendor[$vid]['quarantined_legacy_value'] += $excess * $cost;
                $reportByVendor[$vid]['skus_quarantined_count']++;
                $reportByVendor[$vid]['quarantined_items'][] = [
                    'local_sku' => $sku,
                    'legacy_guessed_qty' => $qRow['legacy_guessed_qty'],
                    'live_warehouse_stock' => $qRow['live_warehouse_stock'],
                    'quarantined_qty' => $excess,
                    'would_create' => $toCreate,
                    'unit_cost' => $cost,
                    'total_value' => $excess * $cost,
                    'tag' => 'LEGACY_CUTOVER_AUDIT',
                ];
            }
        }

        $totals = [
            'opening_live_fbs_count' => array_sum(array_column($reportByVendor, 'opening_live_fbs_count')),
            'opening_live_fbs_value' => array_sum(array_column($reportByVendor, 'opening_live_fbs_value')),
            'quarantined_legacy_count' => array_sum(array_column($reportByVendor, 'quarantined_legacy_count')),
            'quarantined_legacy_value' => array_sum(array_column($reportByVendor, 'quarantined_legacy_value')),
            'legacy_guessed_total' => array_sum(array_column($reportByVendor, 'legacy_guessed_total')),
        ];

        return [
            'dry_run' => $dryRun,
            'executed' => !$dryRun,
            'warnings' => $warnings,
            'totals' => $totals,
            'vendors' => array_values($reportByVendor),
            'unmapped_count' => count($unmappedSkus),
            'unmapped_sample' => array_slice($unmappedSkus, 0, 25),
        ];
    }

    // =========================================================================
    // 7. AUDIT DASHBOARD & EVIDENCE BUNDLER (for pachin_ui Panel)
    // =========================================================================

    public function getFbsAuditDashboard(?int $vendorId = null): array
    {
        $cfg = $this->getReconcileConfig();
        $whereV = ($vendorId !== null && $vendorId > 0) ? ' AND d.vendor_id = :vid ' : '';
        $whereUV = ($vendorId !== null && $vendorId > 0) ? ' AND u.vendor_id = :vid ' : '';
        $whereCV = ($vendorId !== null && $vendorId > 0) ? ' AND c.vendor_id = :vid ' : '';
        $params = ($vendorId !== null && $vendorId > 0) ? [':vid' => $vendorId] : [];

        // Discrepancies (Shadow report + Active discrepancies)
        $dStmt = $this->db->prepare(
            "SELECT d.*, v.vendor_code, v.label AS vendor_label,
                    pv.full_name AS product_name, pv.size, pv.purchase_price
             FROM oms_fbs_discrepancies d
             LEFT JOIN oms_vendors v ON v.id = d.vendor_id
             LEFT JOIN product_variants pv ON pv.sku = d.local_sku
             WHERE 1=1 {$whereV}
             ORDER BY FIELD(d.status, 'LOST_SUSPECTED','OPEN','PENDING_STABILIZATION','CLAIMED','MATCHED_RETURN','MATCHED_INBOUND','RESOLVED','WRITTEN_OFF'), d.updated_at DESC, d.id DESC
             LIMIT 200"
        );
        $dStmt->execute($params);
        $discrepancies = $dStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($discrepancies as &$d) {
            $d['id'] = (int) $d['id'];
            $d['vendor_id'] = (int) $d['vendor_id'];
            $d['delta'] = (int) $d['delta'];
            $d['consecutive_hits'] = (int) $d['consecutive_hits'];
            $d['timeline'] = json_decode((string) ($d['timeline_json'] ?? '[]'), true) ?: [];
            $d['would_be_actions'] = json_decode((string) ($d['would_be_actions_json'] ?? '{}'), true) ?: [];
        }
        unset($d);

        // Ready-for-Claim queue: units in LOST_SUSPECTED / RECEIVED_DAMAGED / RECEIVED_QC without settled/approved/rejected claim
        $rStmt = $this->db->prepare(
            "SELECT u.id AS unit_id, u.vendor_id, u.order_number, u.ordered_sku, u.shipped_sku,
                    u.label_serial, u.state, u.condition_status, u.unit_cost, u.handed_over_at, u.fbs_entered_at, u.updated_at,
                    v.vendor_code, v.label AS vendor_label,
                    pv.full_name AS product_name, pv.size, pv.purchase_price,
                    (SELECT c.id FROM oms_claims c WHERE c.unit_id = u.id ORDER BY c.id DESC LIMIT 1) AS existing_claim_id,
                    (SELECT c.status FROM oms_claims c WHERE c.unit_id = u.id ORDER BY c.id DESC LIMIT 1) AS existing_claim_status
             FROM oms_units u
             LEFT JOIN oms_vendors v ON v.id = u.vendor_id
             LEFT JOIN product_variants pv ON pv.sku = u.ordered_sku
             WHERE u.state IN ('LOST_SUSPECTED', 'RECEIVED_DAMAGED', 'RECEIVED_QC')
               {$whereUV}
               AND NOT EXISTS (
                   SELECT 1 FROM oms_claims c2
                   WHERE c2.unit_id = u.id AND c2.status IN ('APPROVED', 'PAID', 'REJECTED', 'REVERSED_FOUND')
               )
             ORDER BY u.updated_at ASC, u.id ASC
             LIMIT 150"
        );
        $rStmt->execute($params);
        $readyForClaim = $rStmt->fetchAll(PDO::FETCH_ASSOC);

        // Claims list
        $cStmt = $this->db->prepare(
            "SELECT c.*, v.vendor_code, v.label AS vendor_label,
                    u.order_number, u.ordered_sku, u.label_serial, u.state AS unit_state,
                    pv.full_name AS product_name, pv.size
             FROM oms_claims c
             LEFT JOIN oms_vendors v ON v.id = c.vendor_id
             LEFT JOIN oms_units u ON u.id = c.unit_id
             LEFT JOIN product_variants pv ON pv.sku = u.ordered_sku
             WHERE 1=1 {$whereCV}
             ORDER BY FIELD(c.status, 'REQUESTED','APPROVED','PAID','REVERSED_FOUND','REJECTED'), c.updated_at DESC, c.id DESC
             LIMIT 200"
        );
        $cStmt->execute($params);
        $claims = $cStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($claims as &$c) {
            $c['id'] = (int) $c['id'];
            $c['vendor_id'] = (int) $c['vendor_id'];
            $c['unit_id'] = $c['unit_id'] !== null ? (int) $c['unit_id'] : null;
            $c['discrepancy_id'] = $c['discrepancy_id'] !== null ? (int) $c['discrepancy_id'] : null;
            $c['evidence'] = json_decode((string) ($c['evidence_json'] ?? '{}'), true) ?: [];
        }
        unset($c);

        $summary = [
            'pending_stabilization_count' => 0,
            'open_discrepancies_count' => 0,
            'lost_suspected_discrepancies_count' => 0,
            'ready_for_claim_count' => count($readyForClaim),
            'claims_requested_count' => 0,
            'claims_approved_count' => 0,
            'claims_paid_count' => 0,
            'claims_reversed_count' => 0,
            'total_claimed_amount' => 0,
            'total_approved_amount' => 0,
            'total_paid_amount' => 0,
        ];
        foreach ($discrepancies as $d) {
            if ($d['status'] === 'PENDING_STABILIZATION') {
                $summary['pending_stabilization_count']++;
            } elseif ($d['status'] === 'OPEN') {
                $summary['open_discrepancies_count']++;
            } elseif ($d['status'] === 'LOST_SUSPECTED') {
                $summary['lost_suspected_discrepancies_count']++;
            }
        }
        foreach ($claims as $c) {
            if ($c['status'] === 'REQUESTED') {
                $summary['claims_requested_count']++;
            } elseif ($c['status'] === 'APPROVED') {
                $summary['claims_approved_count']++;
            } elseif ($c['status'] === 'PAID') {
                $summary['claims_paid_count']++;
            } elseif ($c['status'] === 'REVERSED_FOUND') {
                $summary['claims_reversed_count']++;
            }
            if ($c['status'] !== 'REJECTED' && $c['status'] !== 'REVERSED_FOUND') {
                $summary['total_claimed_amount'] += (int) ($c['amount_claimed'] ?? 0);
            }
            if ($c['status'] === 'APPROVED' || $c['status'] === 'PAID') {
                $summary['total_approved_amount'] += (int) ($c['amount_approved'] ?? 0);
            }
            if ($c['status'] === 'PAID') {
                $summary['total_paid_amount'] += (int) ($c['amount_paid'] ?? 0);
            }
        }

        return [
            'config' => $cfg,
            'summary' => $summary,
            'ready_for_claim' => $readyForClaim,
            'claims' => $claims,
            'discrepancies' => $discrepancies,
        ];
    }

    public function buildEvidenceBundle(int $unitId, ?int $discrepancyId = null, array $extraEvidence = []): array
    {
        $uStmt = $this->db->prepare("SELECT * FROM oms_units WHERE id = :id LIMIT 1");
        $uStmt->execute([':id' => $unitId]);
        $unit = $uStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $vpi = null;
        if (!empty($unit['order_item_id'])) {
            $oiStmt = $this->db->prepare("SELECT vendor_product_info_id FROM oms_snapp_order_items WHERE id = :id LIMIT 1");
            $oiStmt->execute([':id' => (int) $unit['order_item_id']]);
            $vpi = $oiStmt->fetchColumn() ?: null;
        }
        if (($vpi === null || strpos((string) $vpi, 'ADHOC:') === 0) && !empty($unit['vendor_id']) && !empty($unit['ordered_sku'])) {
            $vpi = $this->findFirstVpiForVendorSku((int) $unit['vendor_id'], (string) $unit['ordered_sku']);
        }

        $logStmt = $this->db->prepare(
            "SELECT from_state, to_state, trigger_source, ref_id, note, created_at
             FROM oms_unit_state_logs
             WHERE unit_id = :uid
             ORDER BY id DESC
             LIMIT 12"
        );
        $logStmt->execute([':uid' => $unitId]);
        $logs = $logStmt->fetchAll(PDO::FETCH_ASSOC);

        $handoverTimestamp = $unit['handed_over_at'] ?? null;
        if ($handoverTimestamp === null) {
            foreach ($logs as $lg) {
                if (in_array($lg['to_state'], ['IN_TRANSIT_TO_SNAPP', 'WITH_COURIER'], true)) {
                    $handoverTimestamp = $lg['created_at'];
                    break;
                }
            }
        }

        $snapshotsBeforeAfter = [];
        if ($discrepancyId !== null && $discrepancyId > 0) {
            $dStmt = $this->db->prepare("SELECT * FROM oms_fbs_discrepancies WHERE id = :id LIMIT 1");
            $dStmt->execute([':id' => $discrepancyId]);
            $disc = $dStmt->fetch(PDO::FETCH_ASSOC);
            if ($disc) {
                $snapIds = array_filter([(int) ($disc['snapshot_before_id'] ?? 0), (int) ($disc['snapshot_after_id'] ?? 0)]);
                if (!empty($snapIds)) {
                    $ph = implode(',', array_fill(0, count($snapIds), '?'));
                    $sStmt = $this->db->prepare("SELECT * FROM oms_fbs_snapshots WHERE id IN ({$ph}) ORDER BY fetched_at ASC, id ASC");
                    $sStmt->execute(array_values($snapIds));
                    $snapshotsBeforeAfter = $sStmt->fetchAll(PDO::FETCH_ASSOC);
                }
                if ($vpi === null) {
                    $vpi = $disc['vendor_product_info_id'];
                }
            }
        }
        if (empty($snapshotsBeforeAfter) && !empty($unit['vendor_id']) && !empty($unit['ordered_sku'])) {
            $sStmt = $this->db->prepare(
                "SELECT id, vendor_id, vendor_product_info_id, local_sku, warehouse_stock, remote_stock, is_active, fetched_at
                 FROM oms_fbs_snapshots
                 WHERE vendor_id = :vid AND local_sku = :sku
                 ORDER BY fetched_at DESC, id DESC
                 LIMIT 6"
            );
            $sStmt->execute([':vid' => (int) $unit['vendor_id'], ':sku' => (string) $unit['ordered_sku']]);
            $snapshotsBeforeAfter = array_reverse($sStmt->fetchAll(PDO::FETCH_ASSOC));
        }

        return array_merge([
            'unit_id' => $unitId,
            'vendor_id' => isset($unit['vendor_id']) ? (int) $unit['vendor_id'] : null,
            'order_number' => $unit['order_number'] ?? null,
            'ordered_sku' => $unit['ordered_sku'] ?? null,
            'shipped_sku' => $unit['shipped_sku'] ?? null,
            'vendor_product_info_id' => $vpi,
            'label_serial' => $unit['label_serial'] ?? null,
            'handover_timestamp' => $handoverTimestamp,
            'fbs_entered_at' => $unit['fbs_entered_at'] ?? null,
            'snapshots_before_after' => $snapshotsBeforeAfter,
            'state_timeline' => array_reverse($logs),
        ], $extraEvidence);
    }

    // =========================================================================
    // 8. INTERNAL HELPERS
    // =========================================================================

    private function lockInTransitConsignments(int $vendorId, string $localSku): array
    {
        $stmt = $this->db->prepare(
            "SELECT u.*, oi.normal_kind, oi.vendor_product_info_id AS item_vpi
             FROM oms_units u
             LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
             WHERE u.vendor_id = :vid
               AND u.ordered_sku = :sku
               AND u.state = 'IN_TRANSIT_TO_SNAPP'
               AND (
                   (oi.id IS NOT NULL AND oi.normal_kind = 'CONSIGNMENT')
                   OR (oi.id IS NULL AND u.channel = 'CONSIGNMENT')
               )
             ORDER BY COALESCE(u.handed_over_at, u.created_at) ASC, u.id ASC
             FOR UPDATE"
        );
        $stmt->execute([':vid' => $vendorId, ':sku' => $localSku]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function matchInTransitConsignments(array $inTransitConsignments, int $gap, ?int $currSnapId): array
    {
        if ($gap <= 0 || empty($inTransitConsignments)) {
            return [];
        }

        $batches = [];
        foreach ($inTransitConsignments as $u) {
            $batches[$u['order_number'] ?: ('unit_' . $u['id'])] = true;
        }
        $multiBatch = count($batches) > 1;
        $note = $multiBatch
            ? "Confirmed AT_FBS via snapshot #" . ($currSnapId ?? 0) . " (QUANTITY_MATCHED_NON_SERIALIZED)"
            : "Confirmed AT_FBS via snapshot #" . ($currSnapId ?? 0);

        $matchedIds = [];
        $limit = min($gap, count($inTransitConsignments));
        for ($i = 0; $i < $limit; $i++) {
            $uid = (int) $inTransitConsignments[$i]['id'];
            $this->lifecycleService->confirmFbsArrival(
                $uid,
                "snap_consign:{$currSnapId}:u{$uid}",
                null,
                'SYSTEM',
                $note
            );
            $matchedIds[] = $uid;
        }

        return $matchedIds;
    }

    private function quarantineMissingFbsUnits(
        int $vendorId,
        string $localSku,
        int $qtyNeeded,
        ?int $currSnapId,
        string $mode,
        array $excludeIds = []
    ): array {
        $stmt = $this->db->prepare(
            "SELECT * FROM oms_units
             WHERE vendor_id = :vid
               AND ordered_sku = :sku
               AND state IN ('AT_FBS', 'RETURNED_TO_SNAPP')
             ORDER BY FIELD(state, 'AT_FBS', 'RETURNED_TO_SNAPP') ASC,
                      COALESCE(fbs_entered_at, created_at) ASC,
                      id ASC
             LIMIT :lim
             FOR UPDATE"
        );
        $stmt->bindValue(':vid', $vendorId, PDO::PARAM_INT);
        $stmt->bindValue(':sku', $localSku, PDO::PARAM_STR);
        $stmt->bindValue(':lim', max(1, $qtyNeeded + count($excludeIds)), PDO::PARAM_INT);
        $stmt->execute();
        $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $selected = [];
        foreach ($candidates as $c) {
            if (in_array((int) $c['id'], $excludeIds, true)) {
                continue;
            }
            $selected[] = $c;
            if (count($selected) >= $qtyNeeded) {
                break;
            }
        }

        $candidateIds = array_map(static fn(array $r): int => (int) $r['id'], $selected);
        if ($mode === self::MODE_SHADOW) {
            return [
                'quarantined_unit_ids' => [],
                'actions' => [
                    'mode' => self::MODE_SHADOW,
                    'would_transition' => 'AT_FBS -> SNAPP_UNEXPLAINED',
                    'would_location' => "SNAPP_UNEXPLAINED:{$vendorId}",
                    'candidate_unit_ids' => $candidateIds,
                    'qty' => $qtyNeeded,
                    'snapshot_id' => $currSnapId,
                ],
            ];
        }

        $vendorLocs = $this->locationService->ensureVendorLocations($vendorId);
        $fbsLoc = $vendorLocs['SNAPP_FBS'];
        $unexpLoc = $vendorLocs['SNAPP_UNEXPLAINED'];
        $quarantinedIds = [];

        foreach ($selected as $u) {
            $uid = (int) $u['id'];
            $fromState = (string) $u['state'];
            $fromLocId = ((int) $u['current_location_id'] === $fbsLoc['id']) ? $fbsLoc['id'] : null;

            $this->ledgerService->move(
                $localSku,
                $fromLocId,
                $unexpLoc['id'],
                1,
                'FBS_UNEXPLAINED',
                "snap_unexp:{$currSnapId}:u{$uid}",
                $uid,
                null,
                'SNAPSHOT_UNEXPLAINED',
                (string) ($currSnapId ?? $uid),
                null,
                "2-snapshot drop quarantined to SNAPP_UNEXPLAINED:{$vendorId}",
                'SYSTEM',
                false
            );

            $this->db->prepare(
                "UPDATE oms_units SET state = 'SNAPP_UNEXPLAINED', current_location_id = :loc WHERE id = :uid"
            )->execute([':loc' => $unexpLoc['id'], ':uid' => $uid]);

            $this->db->prepare(
                "INSERT INTO oms_unit_state_logs
                    (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
                 VALUES
                    (:uid, :fs, 'SNAPP_UNEXPLAINED', 'SNAPSHOT_RECON', :ref, NULL, 'SYSTEM', :note)"
            )->execute([
                ':uid' => $uid,
                ':fs' => $fromState,
                ':ref' => "SNAP_UNEXP:{$currSnapId}:u{$uid}",
                ':note' => "2-consecutive-snapshot drop -> SNAPP_UNEXPLAINED:{$vendorId}",
            ]);
            $quarantinedIds[] = $uid;
        }

        return [
            'quarantined_unit_ids' => $quarantinedIds,
            'actions' => [
                'mode' => self::MODE_ACTIVE,
                'transitioned' => '-> SNAPP_UNEXPLAINED',
                'location' => "SNAPP_UNEXPLAINED:{$vendorId}",
                'quarantined_unit_ids' => $quarantinedIds,
                'qty' => count($quarantinedIds),
                'snapshot_id' => $currSnapId,
            ],
        ];
    }

    private function recoverUnexplainedUnitsOnRebound(
        int $vendorId,
        string $localSku,
        int $qtyAvailable,
        array $preferredUnitIds,
        ?int $currSnapId
    ): int {
        if ($qtyAvailable <= 0) {
            return 0;
        }
        $stmt = $this->db->prepare(
            "SELECT * FROM oms_units
             WHERE vendor_id = :vid AND ordered_sku = :sku AND state = 'SNAPP_UNEXPLAINED'
             ORDER BY id ASC
             FOR UPDATE"
        );
        $stmt->execute([':vid' => $vendorId, ':sku' => $localSku]);
        $units = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($units)) {
            return 0;
        }

        usort($units, static function (array $a, array $b) use ($preferredUnitIds): int {
            $ap = in_array((int) $a['id'], $preferredUnitIds, true) ? 0 : 1;
            $bp = in_array((int) $b['id'], $preferredUnitIds, true) ? 0 : 1;
            return ($ap !== $bp) ? ($ap <=> $bp) : ((int) $a['id'] <=> (int) $b['id']);
        });

        $vendorLocs = $this->locationService->ensureVendorLocations($vendorId);
        $unexpLoc = $vendorLocs['SNAPP_UNEXPLAINED'];
        $fbsLoc = $vendorLocs['SNAPP_FBS'];
        $recovered = 0;

        foreach (array_slice($units, 0, $qtyAvailable) as $u) {
            $uid = (int) $u['id'];
            $fromLocId = ((int) $u['current_location_id'] === $unexpLoc['id']) ? $unexpLoc['id'] : null;
            $this->ledgerService->move(
                $localSku,
                $fromLocId,
                $fbsLoc['id'],
                1,
                'FBS_CONFIRMED',
                "snap_rebound:{$currSnapId}:u{$uid}",
                $uid,
                null,
                'SNAPSHOT_REBOUND',
                (string) ($currSnapId ?? $uid),
                null,
                "Snapp warehouse_stock rebounded; recovered SNAPP_UNEXPLAINED unit #{$uid} to AT_FBS",
                'SYSTEM',
                false
            );

            $this->db->prepare("UPDATE oms_units SET state = 'AT_FBS', current_location_id = :fbs WHERE id = :uid")
                ->execute([':fbs' => $fbsLoc['id'], ':uid' => $uid]);

            $this->db->prepare(
                "INSERT INTO oms_unit_state_logs
                    (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
                 VALUES
                    (:uid, 'SNAPP_UNEXPLAINED', 'AT_FBS', 'SNAPSHOT_RECON', :ref, NULL, 'SYSTEM', 'Recovered to AT_FBS on warehouse_stock rebound')"
            )->execute([':uid' => $uid, ':ref' => "SNAP_REBOUND:{$currSnapId}:u{$uid}"]);

            $recovered++;
        }

        return $recovered;
    }

    private function hasActiveQuarantinedUnitsForDiscrepancy(array $disc): bool
    {
        $actions = json_decode((string) ($disc['would_be_actions_json'] ?? '{}'), true) ?: [];
        $ids = array_map('intval', $actions['quarantined_unit_ids'] ?? []);
        if (empty($ids) && !empty($disc['matched_unit_id'])) {
            $ids = [(int) $disc['matched_unit_id']];
        }
        if (empty($ids)) {
            return false;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM oms_units WHERE id IN ({$ph}) AND state IN ('SNAPP_UNEXPLAINED', 'LOST_SUSPECTED')"
        );
        $stmt->execute(array_values($ids));
        return ((int) $stmt->fetchColumn()) > 0;
    }

    private function lockUnexplainedUnitsForGracePromotion(int $vendorId, string $sku, int $limit, array $preferredIds): array
    {
        $stmt = $this->db->prepare(
            "SELECT * FROM oms_units
             WHERE vendor_id = :vid AND ordered_sku = :sku AND state = 'SNAPP_UNEXPLAINED'
             ORDER BY id ASC
             FOR UPDATE"
        );
        $stmt->execute([':vid' => $vendorId, ':sku' => $sku]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rows)) {
            return [];
        }
        usort($rows, static function (array $a, array $b) use ($preferredIds): int {
            $ap = in_array((int) $a['id'], $preferredIds, true) ? 0 : 1;
            $bp = in_array((int) $b['id'], $preferredIds, true) ? 0 : 1;
            return ($ap !== $bp) ? ($ap <=> $bp) : ((int) $a['id'] <=> (int) $b['id']);
        });
        return array_slice($rows, 0, max(1, $limit));
    }

    private function insertDiscrepancyRow(array $data): array
    {
        $timeline = isset($data['timeline_event']) ? [$data['timeline_event']] : [];
        $stmt = $this->db->prepare(
            "INSERT INTO oms_fbs_discrepancies
                (vendor_id, vendor_product_info_id, local_sku, delta, consecutive_hits, status, reconcile_mode,
                 stabilized_at, matched_unit_id, snapshot_before_id, snapshot_after_id,
                 expected_fbs_count, observed_warehouse_stock, in_transit_consignment_count,
                 timeline_json, would_be_actions_json, resolution_note)
             VALUES
                (:vid, :vpi, :sku, :delta, :hits, :st, :mode,
                 :stab, :muid, :s_bef, :s_aft,
                 :exp_cnt, :obs_wh, :cons_cnt,
                 :tjson, :wjson, :rnote)"
        );
        $stmt->execute([
            ':vid' => (int) $data['vendor_id'],
            ':vpi' => (string) $data['vendor_product_info_id'],
            ':sku' => (string) $data['local_sku'],
            ':delta' => (int) $data['delta'],
            ':hits' => (int) ($data['consecutive_hits'] ?? 1),
            ':st' => (string) ($data['status'] ?? 'PENDING_STABILIZATION'),
            ':mode' => (string) ($data['reconcile_mode'] ?? self::MODE_SHADOW),
            ':stab' => $data['stabilized_at'] ?? null,
            ':muid' => $data['matched_unit_id'] ?? null,
            ':s_bef' => $data['snapshot_before_id'] ?? null,
            ':s_aft' => $data['snapshot_after_id'] ?? null,
            ':exp_cnt' => (int) ($data['expected_fbs_count'] ?? 0),
            ':obs_wh' => (int) ($data['observed_warehouse_stock'] ?? 0),
            ':cons_cnt' => (int) ($data['in_transit_consignment_count'] ?? 0),
            ':tjson' => json_encode($timeline, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':wjson' => isset($data['would_be_actions']) ? json_encode($data['would_be_actions'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            ':rnote' => isset($data['resolution_note']) ? mb_substr((string) $data['resolution_note'], 0, 255, 'UTF-8') : null,
        ]);

        $sel = $this->db->prepare("SELECT * FROM oms_fbs_discrepancies WHERE id = :id");
        $sel->execute([':id' => (int) $this->db->lastInsertId()]);
        return $sel->fetch(PDO::FETCH_ASSOC);
    }

    private function updateDiscrepancyRow(array $existing, array $updates, ?array $timelineEvent = null): array
    {
        $timeline = json_decode((string) ($existing['timeline_json'] ?? '[]'), true);
        if (!is_array($timeline)) {
            $timeline = [];
        }
        if ($timelineEvent !== null) {
            $timeline[] = $timelineEvent;
            if (count($timeline) > 50) {
                $timeline = array_slice($timeline, -50);
            }
            $updates['timeline_json'] = json_encode($timeline, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $allowed = [
            'delta', 'consecutive_hits', 'status', 'reconcile_mode', 'stabilized_at', 'resolved_at',
            'matched_unit_id', 'snapshot_after_id', 'expected_fbs_count', 'observed_warehouse_stock',
            'in_transit_consignment_count', 'timeline_json', 'would_be_actions_json', 'resolution_note',
        ];
        $sets = [];
        $execParams = [':id' => (int) $existing['id']];
        foreach ($updates as $col => $val) {
            if (!in_array($col, $allowed, true)) {
                continue;
            }
            if ($col === 'resolution_note' && $val !== null) {
                $val = mb_substr((string) $val, 0, 255, 'UTF-8');
            }
            $sets[] = "{$col} = :{$col}";
            $execParams[":{$col}"] = $val;
        }
        if (!empty($sets)) {
            $this->db->prepare("UPDATE oms_fbs_discrepancies SET " . implode(', ', $sets) . " WHERE id = :id")
                ->execute($execParams);
        }

        $sel = $this->db->prepare("SELECT * FROM oms_fbs_discrepancies WHERE id = :id");
        $sel->execute([':id' => (int) $existing['id']]);
        return $sel->fetch(PDO::FETCH_ASSOC);
    }

    private function closeDiscrepancy(
        array $existing,
        string $closedStatus,
        string $note,
        ?int $currSnapId,
        int $observedWarehouseStock,
        int $expectedFbsUnits,
        int $inTransitConsignmentCount
    ): array {
        return $this->updateDiscrepancyRow($existing, [
            'status' => $closedStatus,
            'delta' => 0,
            'resolved_at' => date('Y-m-d H:i:s'),
            'snapshot_after_id' => $currSnapId,
            'observed_warehouse_stock' => $observedWarehouseStock,
            'expected_fbs_count' => $expectedFbsUnits,
            'in_transit_consignment_count' => $inTransitConsignmentCount,
            'resolution_note' => $note,
        ], [
            'at' => date('Y-m-d H:i:s'),
            'event' => "CLOSED_{$closedStatus}",
            'note' => $note,
            'snapshot_id' => $currSnapId,
        ]);
    }

    private function fetchPreviousSnapshot(int $vendorId, string $vpi, ?int $excludeSnapId): ?array
    {
        if ($excludeSnapId !== null && $excludeSnapId > 0) {
            $stmt = $this->db->prepare(
                "SELECT * FROM oms_fbs_snapshots
                 WHERE vendor_id = :vid AND vendor_product_info_id = :vpi AND id < :sid
                 ORDER BY fetched_at DESC, id DESC LIMIT 1"
            );
            $stmt->execute([':vid' => $vendorId, ':vpi' => $vpi, ':sid' => $excludeSnapId]);
        } else {
            $stmt = $this->db->prepare(
                "SELECT * FROM oms_fbs_snapshots
                 WHERE vendor_id = :vid AND vendor_product_info_id = :vpi
                 ORDER BY fetched_at DESC, id DESC LIMIT 1 OFFSET 1"
            );
            $stmt->execute([':vid' => $vendorId, ':vpi' => $vpi]);
        }
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function fetchLatestSnapshotId(int $vendorId, string $vpi): ?int
    {
        $stmt = $this->db->prepare(
            "SELECT id FROM oms_fbs_snapshots
             WHERE vendor_id = :vid AND vendor_product_info_id = :vpi
             ORDER BY fetched_at DESC, id DESC LIMIT 1"
        );
        $stmt->execute([':vid' => $vendorId, ':vpi' => $vpi]);
        $val = $stmt->fetchColumn();
        return $val !== false ? (int) $val : null;
    }

    private function lockClaim(int $claimId): array
    {
        $stmt = $this->db->prepare("SELECT * FROM oms_claims WHERE id = :id FOR UPDATE");
        $stmt->execute([':id' => $claimId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new OmsNotFoundException("پرونده خسارت #{$claimId} یافت نشد.");
        }
        return $row;
    }

    private function fetchClaimById(int $claimId): array
    {
        $stmt = $this->db->prepare("SELECT * FROM oms_claims WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $claimId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new OmsNotFoundException("پرونده خسارت #{$claimId} یافت نشد.");
        }
        $row['id'] = (int) $row['id'];
        $row['vendor_id'] = (int) $row['vendor_id'];
        $row['unit_id'] = $row['unit_id'] !== null ? (int) $row['unit_id'] : null;
        $row['discrepancy_id'] = $row['discrepancy_id'] !== null ? (int) $row['discrepancy_id'] : null;
        return $row;
    }

    private function assertUnitClaimTransition(string $fromState, string $toState): void
    {
        $allowed = UnitLifecycleService::ALLOWED_TRANSITIONS[$fromState] ?? [];
        if (!in_array($toState, $allowed, true)) {
            throw new InvalidStateTransitionException(
                "تغییر وضعیت خسارت واحد از {$fromState} به {$toState} مجاز نیست.",
                ['from_state' => $fromState, 'to_state' => $toState]
            );
        }
    }

    private function resolveDefaultClaimAmount(?array $unit, ?string $fallbackSku = null): float
    {
        if ($unit && isset($unit['unit_cost']) && (float) $unit['unit_cost'] > 0) {
            return (float) $unit['unit_cost'];
        }
        $sku = $unit ? (string) $unit['ordered_sku'] : (string) $fallbackSku;
        if ($sku !== '') {
            $stmt = $this->db->prepare("SELECT COALESCE(NULLIF(purchase_price, 0), base_selling_price, 0) FROM product_variants WHERE sku = :sku LIMIT 1");
            $stmt->execute([':sku' => $sku]);
            $p = $stmt->fetchColumn();
            if ($p !== false && (float) $p > 0) {
                return (float) $p;
            }
        }
        return 0.0;
    }

    private function buildDiscrepancyEvidenceBundle(?array $disc, array $extraEvidence = []): array
    {
        if (!$disc) {
            return $extraEvidence;
        }
        $snapIds = array_filter([(int) ($disc['snapshot_before_id'] ?? 0), (int) ($disc['snapshot_after_id'] ?? 0)]);
        $snaps = [];
        if (!empty($snapIds)) {
            $ph = implode(',', array_fill(0, count($snapIds), '?'));
            $sStmt = $this->db->prepare("SELECT * FROM oms_fbs_snapshots WHERE id IN ({$ph}) ORDER BY fetched_at ASC, id ASC");
            $sStmt->execute(array_values($snapIds));
            $snaps = $sStmt->fetchAll(PDO::FETCH_ASSOC);
        }
        return array_merge([
            'discrepancy_id' => (int) $disc['id'],
            'vendor_id' => (int) $disc['vendor_id'],
            'vendor_product_info_id' => $disc['vendor_product_info_id'],
            'local_sku' => $disc['local_sku'],
            'delta' => (int) $disc['delta'],
            'snapshots_before_after' => $snaps,
            'timeline' => json_decode((string) ($disc['timeline_json'] ?? '[]'), true) ?: [],
        ], $extraEvidence);
    }

    private function variantExists(string $sku): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM product_variants WHERE sku = :sku LIMIT 1");
        $stmt->execute([':sku' => $sku]);
        return (bool) $stmt->fetchColumn();
    }

    private function loadProductVariantSkuSet(): array
    {
        $skus = $this->db->query("SELECT sku FROM product_variants")->fetchAll(PDO::FETCH_COLUMN);
        $set = [];
        foreach ($skus as $s) {
            $set[(string) $s] = true;
        }
        return $set;
    }

    private function ensureVpiMapExists(int $vendorId, string $vpi, ?string $snappInvId, string $localSku): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO oms_snapp_vpi_map (vendor_id, vendor_product_info_id, snapp_inventory_product_id, local_sku)
             VALUES (:vid, :vpi, :inv, :sku)
             ON DUPLICATE KEY UPDATE
                snapp_inventory_product_id = COALESCE(NULLIF(:inv2, ''), snapp_inventory_product_id),
                local_sku = VALUES(local_sku)"
        );
        $stmt->execute([
            ':vid' => $vendorId,
            ':vpi' => $vpi,
            ':inv' => $snappInvId,
            ':sku' => $localSku,
            ':inv2' => (string) ($snappInvId ?? ''),
        ]);
    }

    private function findFirstVpiForVendorSku(int $vendorId, string $sku): ?string
    {
        $stmt = $this->db->prepare(
            "SELECT vendor_product_info_id FROM oms_snapp_vpi_map
             WHERE vendor_id = :vid AND local_sku = :sku AND is_active = 1
             ORDER BY id ASC LIMIT 1"
        );
        $stmt->execute([':vid' => $vendorId, ':sku' => $sku]);
        $val = $stmt->fetchColumn();
        return $val !== false ? (string) $val : null;
    }

    // =========================================================================
    // 9. CUTOVER HELPERS (Safety Check, Snapp API Pull, Legacy WSC FBS Reader)
    // =========================================================================

    private function buildCutoverSafetyWarnings(): array
    {
        $warnings = [];
        $balStats = $this->db->query(
            "SELECT COUNT(*) AS row_count,
                    COALESCE(SUM(on_hand), 0) AS total_on_hand,
                    SUM(CASE WHEN l.code IN ('W1','W3','W2') THEN 1 ELSE 0 END) AS physical_rows
             FROM oms_stock_balances sb
             INNER JOIN oms_locations l ON l.id = sb.location_id
             WHERE sb.on_hand <> 0 OR sb.stock_version > 1"
        )->fetch(PDO::FETCH_ASSOC) ?: ['row_count' => 0, 'total_on_hand' => 0, 'physical_rows' => 0];

        $hasLegacyInv = (int) $this->db->query(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inventory'"
        )->fetchColumn() > 0;
        $legacyInvCount = $hasLegacyInv
            ? (int) $this->db->query("SELECT COUNT(*) FROM inventory WHERE warehouse_id IN (1,2,3) AND quantity <> 0")->fetchColumn()
            : 0;
        $initialMovCount = (int) $this->db->query(
            "SELECT COUNT(*) FROM oms_stock_movements WHERE reason = 'INITIAL_OPENING'"
        )->fetchColumn();

        if ((int) ($balStats['row_count'] ?? 0) > 0) {
            $warnings[] = [
                'code' => 'PRE_CUTOVER_BALANCES_EXIST',
                'severity' => 'WARNING',
                'message' => sprintf(
                    'هشدار ایمنی Cutover: جدول oms_stock_balances هم‌اکنون دارای %d ردیف فعال (از جمله %d ردیف در انبارهای فیزیکی W1/W3/W2، مجموع موجودی %d) پیش از اجرای Cutover است (مثلاً از عملیات فاز ۴ / Workbench). پیش از انتقال موجودی اولیه از جدول inventory، از عدم تداخل یا شمارش مجدد اطمینان حاصل کنید.',
                    (int) $balStats['row_count'],
                    (int) $balStats['physical_rows'],
                    (int) $balStats['total_on_hand']
                ),
                'details' => [
                    'oms_stock_balances_rows' => (int) $balStats['row_count'],
                    'oms_stock_balances_physical_rows' => (int) $balStats['physical_rows'],
                    'oms_stock_balances_total_on_hand' => (int) $balStats['total_on_hand'],
                    'existing_initial_opening_movements' => $initialMovCount,
                    'legacy_inventory_nonzero_rows' => $legacyInvCount,
                ],
            ];
        }

        if ($initialMovCount > 0) {
            $warnings[] = [
                'code' => 'INITIAL_OPENING_ALREADY_RECORDED',
                'severity' => 'INFO',
                'message' => "تعداد {$initialMovCount} حرکت INITIAL_OPENING قبلاً در دفترکل ثبت شده است (اجرای مجدد Cutover فقط اقلام جدید/باقی‌مانده را به‌صورت idempotent اضافه می‌کند).",
            ];
        }

        return $warnings;
    }

    private function loadVendors(?int $filterVendorId): array
    {
        $sql = "SELECT id, vendor_code, label, is_primary FROM oms_vendors WHERE is_active = 1";
        $params = [];
        if ($filterVendorId !== null) {
            $sql .= " AND id = :vid";
            $params[':vid'] = $filterVendorId;
        }
        $sql .= " ORDER BY id ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function normalizeProvidedLiveProducts(array $rawItems, ?int $defaultVendorId = null): array
    {
        $out = [];
        foreach ($rawItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $vid = (int) ($item['vendor_id'] ?? $defaultVendorId ?? 0);
            $vpi = trim((string) ($item['vendor_product_info_id'] ?? ''));
            $sku = trim((string) ($item['local_sku'] ?? ($item['sku'] ?? '')));
            $invId = isset($item['snapp_inventory_product_id'])
                ? trim((string) $item['snapp_inventory_product_id'])
                : (isset($item['id']) ? trim((string) $item['id']) : null);
            $out[] = [
                'vendor_id' => $vid,
                'vendor_product_info_id' => $vpi,
                'snapp_inventory_product_id' => $invId,
                'local_sku' => $sku,
                'warehouse_stock' => max(0, (int) ($item['warehouse_stock'] ?? 0)),
                'remote_stock' => max(0, (int) ($item['remote_stock'] ?? ($item['stock'] ?? 0))),
                'is_active' => !array_key_exists('is_active', $item)
                    ? (!array_key_exists('active', $item) || !empty($item['active']))
                    : !empty($item['is_active']),
            ];
        }
        return $out;
    }

    private function pullLiveProductsFromSnappApi(array $vendors, bool $allowCachedFallback): array
    {
        $products = [];
        $warnings = [];
        $credsByVendor = $this->loadSnappVendorCredentials();
        $hasWpMapping = $this->tableExists('dafeir_siteasli', 'wp_wsc_snappshop_mapping');

        foreach ($vendors as $v) {
            $vid = (int) $v['id'];
            $cred = $credsByVendor[$vid] ?? $credsByVendor[$v['vendor_code']] ?? null;
            $pulledForVendor = false;

            if (!OmsDb::isSandbox($this->db) && $cred && !empty($cred['api_token']) && !empty($cred['vendor_code']) && function_exists('curl_init')) {
                $page = 1;
                $totalPages = 1;
                $apiOk = true;
                $vendorProducts = [];

                do {
                    $url = self::SNAPP_API_BASE . '/vendors/' . rawurlencode((string) $cred['vendor_code']) . '/products?page=' . $page . '&per_page=50';
                    $ch = curl_init($url);
                    curl_setopt_array($ch, [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_TIMEOUT => 20,
                        CURLOPT_CONNECTTIMEOUT => 8,
                        CURLOPT_HTTPHEADER => [
                            'Authorization: Bearer ' . $cred['api_token'],
                            'User-Agent: ' . ($cred['api_user_agent'] ?: 'SnappShopWooCommercePlugin/2.5.0'),
                            'Accept: application/json',
                        ],
                    ]);
                    $raw = curl_exec($ch);
                    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $err = curl_error($ch);
                    curl_close($ch);

                    $decoded = is_string($raw) ? json_decode($raw, true) : null;
                    if ($httpCode < 200 || $httpCode >= 300 || !is_array($decoded) || !isset($decoded['data']) || !is_array($decoded['data'])) {
                        $apiOk = false;
                        $warnings[] = [
                            'code' => 'SNAPP_API_PULL_FAILED',
                            'vendor_id' => $vid,
                            'message' => "خطا در دریافت زنده محصولات پنل {$v['vendor_code']} از اسنپ (HTTP {$httpCode}" . ($err ? ": {$err}" : '') . ")",
                        ];
                        break;
                    }

                    foreach ($decoded['data'] as $p) {
                        $vpi = trim((string) ($p['vendor_product_info_id'] ?? ''));
                        $sku = trim((string) ($p['sku'] ?? ''));
                        if ($vpi === '' || $sku === '') {
                            continue;
                        }
                        $vendorProducts[] = [
                            'vendor_id' => $vid,
                            'vendor_product_info_id' => $vpi,
                            'snapp_inventory_product_id' => isset($p['id']) ? (string) $p['id'] : null,
                            'local_sku' => $sku,
                            'warehouse_stock' => max(0, (int) ($p['warehouse_stock'] ?? 0)),
                            'remote_stock' => max(0, (int) ($p['stock'] ?? 0)),
                            'is_active' => !array_key_exists('active', $p) || !empty($p['active']),
                        ];
                    }

                    $totalPages = isset($decoded['meta']['pagination']['total_pages'])
                        ? max(1, (int) $decoded['meta']['pagination']['total_pages'])
                        : $page;
                    $page++;
                } while ($page <= $totalPages);

                if ($apiOk) {
                    $products = array_merge($products, $vendorProducts);
                    $pulledForVendor = true;
                }
            } else {
                $warnings[] = [
                    'code' => 'SNAPP_API_CREDENTIALS_MISSING',
                    'vendor_id' => $vid,
                    'message' => "توکن API اسنپ برای پنل {$v['vendor_code']} یافت نشد.",
                ];
            }

            if (!$pulledForVendor && $allowCachedFallback && $hasWpMapping) {
                $stmt = $this->db->prepare(
                    "SELECT IFNULL(vendor_account_id, 1) AS vendor_id,
                            vendor_product_info_id,
                            snapp_shop_id AS snapp_inventory_product_id,
                            wc_variation_sku AS local_sku,
                            COALESCE(snapp_warehouse_stock, 0) AS warehouse_stock,
                            COALESCE(snapp_stock, 0) AS remote_stock,
                            COALESCE(snapp_active, 1) AS is_active
                     FROM dafeir_siteasli.wp_wsc_snappshop_mapping
                     WHERE IFNULL(vendor_account_id, 1) = :vid
                       AND vendor_product_info_id IS NOT NULL AND vendor_product_info_id != ''
                       AND wc_variation_sku != '' AND wc_variation_sku NOT LIKE '\\_\\_no\\_sku\\_\\_%'"
                );
                $stmt->execute([':vid' => $vid]);
                $products = array_merge($products, $stmt->fetchAll(PDO::FETCH_ASSOC));
                $warnings[] = [
                    'code' => 'USED_CACHED_WP_MAPPING_FALLBACK',
                    'vendor_id' => $vid,
                    'message' => "به‌علت عدم دسترسی به API زنده، برای پنل {$v['vendor_code']} از آخرین کش wp_wsc_snappshop_mapping استفاده شد.",
                ];
            }
        }

        return ['products' => $products, 'warnings' => $warnings];
    }

    private function loadSnappVendorCredentials(): array
    {
        $creds = [];
        if ($this->tableExists('dafeir_siteasli', 'wp_wsc_vendors')) {
            $stmt = $this->db->query("SELECT id, vendor_code, api_user_agent, api_token FROM dafeir_siteasli.wp_wsc_vendors WHERE is_active = 1");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $creds[(int) $r['id']] = $r;
                $creds[(string) $r['vendor_code']] = $r;
            }
        }
        $cfgFile = __DIR__ . '/../../../pachin_ui/snapp_config.json';
        if (is_file($cfgFile)) {
            $data = json_decode((string) @file_get_contents($cfgFile), true);
            if (is_array($data) && !empty($data['panels'])) {
                foreach ($data['panels'] as $p) {
                    $sc = (string) ($p['seller_code'] ?? '');
                    if ($sc !== '' && empty($creds[$sc]['api_token']) && !empty($p['token'])) {
                        $creds[$sc] = [
                            'vendor_code' => $sc,
                            'api_token' => $p['token'],
                            'api_user_agent' => $p['user_agent'] ?? 'SnappShopWooCommercePlugin/2.5.0',
                        ];
                    }
                }
            }
        }
        return $creds;
    }

    /**
     * Exact equivalent of WSC_FBS_Helper::get_fbs_inventory() across dafeir_siteasli tables:
     * Cancelled/returned Snapp orders without return_received_date minus WC orders with _snapp_fulfilled_by_warehouse='yes'.
     */
    private function loadLegacyWscFbsGuesses(?int $filterVendorId): array
    {
        if (!$this->tableExists('dafeir_siteasli', 'wp_wsc_snapp_orders')) {
            return [];
        }

        $inventory = [];
        $hasMap = $this->tableExists('dafeir_siteasli', 'wp_wsc_snappshop_mapping');

        $vSql = ($filterVendorId !== null) ? ' AND IFNULL(vendor_account_id, 1) = :vid ' : '';
        $ordStmt = $this->db->prepare(
            "SELECT IFNULL(vendor_account_id, 1) AS vid, items_json, local_status, return_received_date
             FROM dafeir_siteasli.wp_wsc_snapp_orders
             WHERE local_status IN ('cancelled', 'returned')
               AND wc_order_created = 1
               {$vSql}"
        );
        $ordStmt->execute($filterVendorId !== null ? [':vid' => $filterVendorId] : []);

        $mapLookup = $hasMap
            ? $this->db->prepare(
                "SELECT wc_variation_sku FROM dafeir_siteasli.wp_wsc_snappshop_mapping
                 WHERE (snapp_shop_id = :id1 OR vendor_product_info_id = :id2) LIMIT 1"
            )
            : null;

        foreach ($ordStmt->fetchAll(PDO::FETCH_ASSOC) as $ord) {
            if (!empty($ord['return_received_date'])) {
                continue; // Already manually marked as returned to store in legacy WSC
            }
            $vid = (int) $ord['vid'];
            $items = json_decode((string) $ord['items_json'], true);
            if (!is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                $sku = trim((string) ($item['sku'] ?? ''));
                if ($sku === '' && $mapLookup && !empty($item['vendor_product_info_id'])) {
                    $vpi = trim((string) $item['vendor_product_info_id']);
                    $mapLookup->execute([':id1' => $vpi, ':id2' => $vpi]);
                    $sku = trim((string) ($mapLookup->fetchColumn() ?: ''));
                }
                if ($sku === '') {
                    continue;
                }
                $qty = max(1, (int) ($item['quantity'] ?? ($item['canceled_quantity'] ?? 1)));
                $inventory[$vid][$sku] = ($inventory[$vid][$sku] ?? 0) + $qty;
            }
        }

        // Subtract WooCommerce orders fulfilled by Snapp warehouse (_snapp_fulfilled_by_warehouse = 'yes')
        if ($this->tableExists('dafeir_siteasli', 'wp_posts') && $this->tableExists('dafeir_siteasli', 'wp_postmeta') && $this->tableExists('dafeir_siteasli', 'wp_woocommerce_order_items')) {
            $salesStmt = $this->db->query(
                "SELECT COALESCE(NULLIF(pm_vid.meta_value, ''), '1') AS vid,
                        COALESCE(pm_sku_var.meta_value, pm_sku_prod.meta_value) AS sku,
                        SUM(CAST(COALESCE(oim_qty.meta_value, '1') AS SIGNED)) AS qty
                 FROM dafeir_siteasli.wp_posts p
                 INNER JOIN dafeir_siteasli.wp_postmeta pm_wh
                     ON pm_wh.post_id = p.ID AND pm_wh.meta_key = '_snapp_fulfilled_by_warehouse' AND pm_wh.meta_value = 'yes'
                 LEFT JOIN dafeir_siteasli.wp_postmeta pm_vid
                     ON pm_vid.post_id = p.ID AND pm_vid.meta_key = '_wsc_vendor_account_id'
                 INNER JOIN dafeir_siteasli.wp_woocommerce_order_items oi
                     ON oi.order_id = p.ID AND oi.order_item_type = 'line_item'
                 LEFT JOIN dafeir_siteasli.wp_woocommerce_order_itemmeta oim_qty
                     ON oim_qty.order_item_id = oi.order_item_id AND oim_qty.meta_key = '_qty'
                 LEFT JOIN dafeir_siteasli.wp_woocommerce_order_itemmeta oim_var
                     ON oim_var.order_item_id = oi.order_item_id AND oim_var.meta_key = '_variation_id'
                 LEFT JOIN dafeir_siteasli.wp_woocommerce_order_itemmeta oim_prod
                     ON oim_prod.order_item_id = oi.order_item_id AND oim_prod.meta_key = '_product_id'
                 LEFT JOIN dafeir_siteasli.wp_postmeta pm_sku_var
                     ON pm_sku_var.post_id = CAST(NULLIF(oim_var.meta_value, '0') AS UNSIGNED) AND pm_sku_var.meta_key = '_sku'
                 LEFT JOIN dafeir_siteasli.wp_postmeta pm_sku_prod
                     ON pm_sku_prod.post_id = CAST(oim_prod.meta_value AS UNSIGNED) AND pm_sku_prod.meta_key = '_sku'
                 WHERE p.post_type = 'shop_order'
                   AND p.post_status IN ('wc-processing','wc-completed','wc-on-hold','wc-pending','wc-snapp-pending','wc-snapp-shipped')
                 GROUP BY vid, sku"
            );
            foreach ($salesStmt->fetchAll(PDO::FETCH_ASSOC) as $sRow) {
                $vid = max(1, (int) $sRow['vid']);
                $sku = trim((string) ($sRow['sku'] ?? ''));
                if ($sku === '' || ($filterVendorId !== null && $vid !== $filterVendorId)) {
                    continue;
                }
                $inventory[$vid][$sku] = ($inventory[$vid][$sku] ?? 0) - (int) $sRow['qty'];
            }
        }

        foreach ($inventory as $vid => $skuMap) {
            $inventory[$vid] = array_filter($skuMap, static fn(int $q): bool => $q > 0);
            if (empty($inventory[$vid])) {
                unset($inventory[$vid]);
            }
        }

        return $inventory;
    }

    private function loadSkuUnitCosts(array $skus): array
    {
        $skus = array_values(array_unique(array_filter(array_map('trim', $skus), 'strlen')));
        if (empty($skus)) {
            return [];
        }
        $out = [];
        foreach (array_chunk($skus, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->prepare(
                "SELECT sku, COALESCE(NULLIF(purchase_price, 0), base_selling_price, 0) AS unit_cost
                 FROM product_variants WHERE sku IN ({$ph})"
            );
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(string) $r['sku']] = (float) $r['unit_cost'];
            }
        }
        return $out;
    }

    private function loadExistingCutoverUnitCounts(string $likePattern): array
    {
        $stmt = $this->db->prepare(
            "SELECT order_number, COUNT(*) AS cnt
             FROM oms_units
             WHERE order_number LIKE :pat
             GROUP BY order_number"
        );
        $stmt->execute([':pat' => $likePattern]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['order_number']] = (int) $r['cnt'];
        }
        return $out;
    }

    private function tableExists(string $schema, string $table): bool
    {
        static $cache = [];
        $k = "{$schema}.{$table}";
        if (isset($cache[$k])) {
            return $cache[$k];
        }
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = :sch AND TABLE_NAME = :tbl"
        );
        $stmt->execute([':sch' => $schema, ':tbl' => $table]);
        return $cache[$k] = ((int) $stmt->fetchColumn()) > 0;
    }
}
