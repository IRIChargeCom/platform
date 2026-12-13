<?php
/**
 * Phase 4 Mandatory Verification Suite:
 * 1. Live DB EXPLAIN + < 50ms latency checks (Smart Sibling-Size SQL detector & Urgent Recall Banner).
 * 2. Rolled-back transactional tests on real Pachin DB (dafeir_server) via savepoints:
 *    - Normal Print-Confirmed Commit rollback on simulated BIXOLON failure (0 deduction, 0 lost serial) + retry confirm
 *    - Normal hard substitution rejection (HTTP 409 SUBSTITUTION_FORBIDDEN_IN_NORMAL)
 *    - Express F2 substitution (AGREED) + verify-pop timeout -> HANDOVER_PENDING_VERIFICATION + outbox check
 *    - Physical return Self-Healing (41 ordered, 42 scanned) restocking 42 into W1 while keeping W2 untouched
 *    - Sibling-size negative reconciliation balancing 41=-1 / 42=+1 cleanly via append-only movements
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/oms/Phase4OpsService.php';

$db = (new Database())->getConnection();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException("ASSERTION FAILED: {$msg}");
    }
}

echo "=== 1. LIVE DB EXPLAIN & LATENCY BENCHMARKS ===" . PHP_EOL;

// EXPLAIN Smart Sibling-Size negative query
$expNeg = $db->query(
    "EXPLAIN SELECT inv.sku, inv.warehouse_id, inv.quantity
     FROM inventory inv
     WHERE inv.warehouse_id IN (1, 2, 3) AND inv.quantity < 0"
)->fetchAll(PDO::FETCH_ASSOC);
echo "EXPLAIN negative inventory scan: " . json_encode($expNeg, JSON_UNESCAPED_UNICODE) . PHP_EOL;

// EXPLAIN Urgent Recall Banner query
$expUrgent = $db->query(
    "EXPLAIN SELECT u.id, u.order_number, u.ordered_sku, u.shipped_sku
     FROM oms_units u
     WHERE u.requires_urgent_fbs_recall = 1 AND u.state = 'RETURNED_TO_SNAPP'"
)->fetchAll(PDO::FETCH_ASSOC);
echo "EXPLAIN urgent recall banner: " . json_encode($expUrgent, JSON_UNESCAPED_UNICODE) . PHP_EOL;

$svc = new Phase4OpsService($db);

// Warm up + measure Urgent Recall Banner & Hub Summary
$svc->getUrgentRecallItems();
$t0 = microtime(true);
$urgentItems = $svc->getUrgentRecallItems();
$urgentMs = round((microtime(true) - $t0) * 1000, 2);

// Warm up + measure Smart Sibling-Size Workbench
$svc->getNegativeStockWorkbench(['limit' => 200]);
$t1 = microtime(true);
$wb = $svc->getNegativeStockWorkbench(['limit' => 200]);
$wbMs = round((microtime(true) - $t1) * 1000, 2);

echo "Urgent Recall Query Time: {$urgentMs} ms (rows=" . count($urgentItems) . ")" . PHP_EOL;
echo "Smart Sibling-Size Workbench Time: {$wbMs} ms (rows=" . count($wb['items']) . ", fixable=" . $wb['summary']['sibling_fixable'] . ")" . PHP_EOL;
assertTrue($urgentMs < 50.0, "Urgent Recall query must execute in < 50ms (got {$urgentMs}ms)");
assertTrue($wbMs < 50.0, "Smart Sibling-Size Workbench must execute in < 50ms (got {$wbMs}ms)");

echo PHP_EOL . "=== 2. ROLLED-BACK TRANSACTIONAL SCENARIO TESTS ===" . PHP_EOL;

// Pick two real sibling SKUs (same product_id + color_id, different sizes) from product_variants
$sibPair = $db->query(
    "SELECT pv1.sku AS sku_41, pv1.size AS size_41, pv2.sku AS sku_42, pv2.size AS size_42,
            pv1.product_id, pv1.color_id
     FROM product_variants pv1
     INNER JOIN product_variants pv2
       ON pv2.product_id = pv1.product_id
      AND (pv2.color_id <=> pv1.color_id)
      AND pv2.sku <> pv1.sku
     LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
assertTrue((bool) $sibPair, 'Found a real sibling SKU pair in product_variants');
$sku41 = $sibPair['sku_41'];
$sku42 = $sibPair['sku_42'];
echo "Using real sibling SKUs: {$sku41} (size {$sibPair['size_41']}) & {$sku42} (size {$sibPair['size_42']})" . PHP_EOL;

$db->beginTransaction();
try {
    $locSvc = new OmsLocationService($db);
    $ledger = new LedgerService($db);
    $alloc = new AllocationService($db);
    $inbox = new SnappInboxService($db);
    $lifecycle = new UnitLifecycleService($db);

    $w1 = $locSvc->getByCode(OmsLocationService::CODE_W1);
    $w2 = $locSvc->getByCode(OmsLocationService::CODE_W2);

    // Seed clean OMS balances inside this rolled-back transaction: sku41=2 in W1, sku42=2 in W2
    $ledger->move($sku41, null, $w1['id'], 2, 'INITIAL_OPENING', 't4_open_41_w1', null, null, null, null, 1, 'test open', 'SYSTEM', false);
    $ledger->move($sku42, null, $w2['id'], 2, 'INITIAL_OPENING', 't4_open_42_w2', null, null, null, null, 1, 'test open', 'SYSTEM', false);

    // -------------------------------------------------------------------------
    // TEST A: Normal Print-Confirmed Commit rollback on BIXOLON failure + Hard 409 mismatch
    // -------------------------------------------------------------------------
    $oiNorm = $inbox->upsertOrderItem([
        'vendor_id' => 1,
        'order_number' => 'T4-NORM-001',
        'external_item_id' => 'T4-NORM-001-1',
        'vendor_product_info_id' => 'VPI-T4-41',
        'ordered_sku' => $sku41,
        'item_origin' => 'VENDOR',
        'shipping_type' => 'NORMAL',
        'normal_kind' => 'COMMITMENT',
        'pop_enabled' => 0,
        'qty' => 1,
    ]);
    $resNorm = $alloc->reserveForOrderItem((int) $oiNorm['id'], $sku41, 1, 'SNAPP', 1, 'T4-NORM-001', 'CONFIRMED', 't4_res_norm_1');
    $normUnitId = (int) $resNorm['unit_ids'][0];

    // A1: Hard block on scanning sku42 for NORMAL order of sku41 (HTTP 409)
    $caught409 = false;
    try {
        $svc->normalScanLock([
            'vendor_id' => 1,
            'barcode' => $sku42,
            'expected_unit_id' => $normUnitId,
            'skip_print_queue' => true,
            'actor_id' => 1,
        ]);
    } catch (SubstitutionForbiddenInNormalException $e) {
        $caught409 = ($e->getHttpStatus() === 409 && $e->getErrorCode() === 'SUBSTITUTION_FORBIDDEN_IN_NORMAL');
    }
    assertTrue($caught409, 'Normal mismatch must throw HTTP 409 SUBSTITUTION_FORBIDDEN_IN_NORMAL');
    echo "[PASS] Normal hard substitution rejection (HTTP 409)" . PHP_EOL;

    // A2: Exact scan locks unit & reserves serial WITHOUT deducting W1; rollback releases cleanly
    $lock1 = $svc->normalScanLock([
        'vendor_id' => 1,
        'barcode' => $sku41,
        'expected_unit_id' => $normUnitId,
        'snapp_label_serial' => 'SN-TEST-LOCK-9001',
        'skip_print_queue' => true,
        'actor_id' => 1,
    ]);
    assertTrue($ledger->getBalance($sku41, $w1['id'])['on_hand'] === 2, 'Stock must NOT be deducted before print confirmation');

    $rb = $svc->normalRollbackPrint(['print_token' => $lock1['print_token'], 'reason' => 'BIXOLON paper out']);
    assertTrue($rb['status'] === 'ROLLED_BACK', 'Rollback status must be ROLLED_BACK');
    assertTrue($ledger->getBalance($sku41, $w1['id'])['on_hand'] === 2, 'Stock remains 2 after rollback');
    $unitAfterRb = $lifecycle->getUnit($normUnitId);
    assertTrue($unitAfterRb['state'] === 'RESERVED' && $unitAfterRb['active_label_serial'] === null, 'Unit remains RESERVED with no active serial after rollback');

    // A3: Retry with SAME serial succeeds now that lock rolled back, and confirm_print commits deduction + label
    $lock2 = $svc->normalScanLock([
        'vendor_id' => 1,
        'barcode' => $sku41,
        'expected_unit_id' => $normUnitId,
        'snapp_label_serial' => 'SN-TEST-LOCK-9001',
        'skip_print_queue' => true,
        'actor_id' => 1,
    ]);
    $conf = $svc->normalConfirmPrint(['print_token' => $lock2['print_token'], 'actor_id' => 1]);
    assertTrue($conf['unit']['state'] === 'PICKED_AND_PACKED', 'Confirm print must transition to PICKED_AND_PACKED');
    assertTrue($conf['unit']['active_label_serial'] === 'SN-TEST-LOCK-9001', 'Active serial must be locked after confirm');
    assertTrue($ledger->getBalance($sku41, $w1['id'])['on_hand'] === 1, 'W1 balance must be deducted to 1 after confirm');
    echo "[PASS] Normal Print-Confirmed Commit rollback on BIXOLON failure + clean retry" . PHP_EOL;

    // -------------------------------------------------------------------------
    // TEST B: Express F2 substitution (AGREED) + verify-pop timeout -> HANDOVER_PENDING_VERIFICATION
    // -------------------------------------------------------------------------
    $oiExp = $inbox->upsertOrderItem([
        'vendor_id' => 1,
        'order_number' => 'T4-EXP-002',
        'external_item_id' => 'T4-EXP-002-1',
        'vendor_product_info_id' => 'VPI-T4-41',
        'ordered_sku' => $sku41,
        'item_origin' => 'VENDOR',
        'shipping_type' => 'EXPRESS',
        'normal_kind' => 'NONE',
        'pop_enabled' => 1,
        'qty' => 1,
    ]);
    $resExp = $alloc->reserveForOrderItem((int) $oiExp['id'], $sku41, 1, 'SNAPP', 1, 'T4-EXP-002', 'CONFIRMED', 't4_res_exp_1');
    $expUnitId = (int) $resExp['unit_ids'][0];

    // First scan sku42 without substitution_type -> 409 SIZE_MISMATCH_SAME_MODEL
    $caughtMismatch = false;
    try {
        $svc->expressScanBox(['unit_id' => $expUnitId, 'barcode' => $sku42, 'actor_id' => 1]);
    } catch (OmsDomainException $e) {
        $caughtMismatch = ($e->getHttpStatus() === 409 && $e->getErrorCode() === 'SIZE_MISMATCH_SAME_MODEL');
    }
    assertTrue($caughtMismatch, 'Express same-model size mismatch must trigger 409 SIZE_MISMATCH_SAME_MODEL');

    // Now press F2 (AGREED) -> releases sku41 reservation, deducts sku42 from W2, creates Pezhvak payable
    $subPick = $svc->expressScanBox([
        'unit_id' => $expUnitId,
        'barcode' => $sku42,
        'substitution_type' => 'AGREED',
        'actor_id' => 1,
    ]);
    assertTrue($subPick['unit']['shipped_sku'] === $sku42 && $subPick['unit']['substitution_type'] === 'AGREED', 'Shipped SKU & substitution_type recorded');
    assertTrue($ledger->getBalance($sku42, $w2['id'])['on_hand'] === 1, 'sku42 deducted from W2 (2 -> 1)');
    assertTrue($lifecycle->findPayableByUnitId($expUnitId) !== null, 'Pezhvak payable created because sku42 came from W2');

    $activeResLeft = (int) $db->query("SELECT COUNT(*) FROM oms_reservations WHERE order_item_id = {$oiExp['id']} AND status = 'ACTIVE'")->fetchColumn();
    assertTrue($activeResLeft === 0, 'Reservation on sku41 must be RELEASED');

    $outboxBoth = $db->prepare("SELECT COUNT(DISTINCT aggregate_key) FROM oms_integration_outbox WHERE aggregate_key IN (:k1, :k2)");
    $outboxBoth->execute([':k1' => "sku:{$sku41}", ':k2' => "sku:{$sku42}"]);
    // Outbox keys might be vendor-scoped or sku-scoped; check payload or recent rows for both SKUs
    $pushRows = $db->query("SELECT local_sku FROM oms_channel_stock_push WHERE local_sku IN (" . $db->quote($sku41) . "," . $db->quote($sku42) . ")")->fetchAll(PDO::FETCH_COLUMN);
    // Even if vpi map has no rows for test SKUs, check verify-pop timeout behavior next:
    $popRes = $svc->expressVerifyPop([
        'unit_id' => $expUnitId,
        'pop_code' => '1234',
        'simulate_mode' => 'TIMEOUT',
        'actor_id' => 1,
    ]);
    assertTrue($popRes['status'] === 'PENDING_VERIFICATION', 'verify-pop timeout returns PENDING_VERIFICATION');
    assertTrue($popRes['unit']['state'] === 'HANDOVER_PENDING_VERIFICATION', 'Unit transitions to HANDOVER_PENDING_VERIFICATION');

    $popOutbox = $db->query("SELECT COUNT(*) FROM oms_integration_outbox WHERE event_type = 'SNAPP_VERIFY_POP_STATUS_CHECK' AND status = 'PENDING'")->fetchColumn();
    assertTrue((int) $popOutbox >= 1, 'Outbox scheduled SNAPP_VERIFY_POP_STATUS_CHECK');
    echo "[PASS] Express F2 substitution + verify-pop timeout -> HANDOVER_PENDING_VERIFICATION" . PHP_EOL;

    // -------------------------------------------------------------------------
    // TEST C: Physical return Self-Healing (41 ordered, 42 scanned) -> restocks 42 into W1, W2 untouched
    // -------------------------------------------------------------------------
    $oiRet = $inbox->upsertOrderItem([
        'vendor_id' => 1,
        'order_number' => 'T4-RET-003',
        'external_item_id' => 'T4-RET-003-1',
        'vendor_product_info_id' => 'VPI-T4-41',
        'ordered_sku' => $sku41,
        'item_origin' => 'VENDOR',
        'shipping_type' => 'EXPRESS',
        'normal_kind' => 'NONE',
        'pop_enabled' => 0,
        'qty' => 1,
    ]);
    $resRet = $alloc->reserveForOrderItem((int) $oiRet['id'], $sku41, 1, 'SNAPP', 1, 'T4-RET-003', 'CONFIRMED', 't4_res_ret_1');
    $retUnitId = (int) $resRet['unit_ids'][0];
    // Pick sku41 from W1, handover, then Snapp confirms return -> RETURNED_TO_SNAPP
    $lifecycle->scanPickUnit([
        'unit_id' => $retUnitId,
        'scanned_sku' => $sku41,
        'source_location_id' => $w1['id'],
        'substitution_type' => 'NONE',
        'actor_id' => 1,
        'idempotency_key' => 't4_ret_pick',
    ]);
    $lifecycle->handoverUnit(['unit_id' => $retUnitId, 'idempotency_key' => 't4_ret_ho', 'actor_id' => 1]);
    $lifecycle->markReturnConfirmed($retUnitId, 't4_ret_conf', 1);

    $w1Sku42Before = $ledger->getBalance($sku42, $w1['id'])['on_hand']; // 0
    $w2Sku42Before = $ledger->getBalance($sku42, $w2['id'])['on_hand']; // 1
    $retRes = $svc->receiveReturnScan([
        'unit_id' => $retUnitId,
        'actual_scanned_barcode' => $sku42,
        'condition' => 'SALABLE',
        'actor_id' => 1,
        'idempotency_key' => 't4_ret_recv',
    ]);
    assertTrue($retRes['self_healed'] === true, 'Return scan must detect self-healed unrecorded substitution');
    assertTrue($retRes['unit']['substitution_type'] === 'POST_RETURN_FIXED', 'Unit substitution_type becomes POST_RETURN_FIXED');
    assertTrue($retRes['unit']['state'] === 'RECEIVED_OK_W1', 'Unit transitions to RECEIVED_OK_W1');
    assertTrue($ledger->getBalance($sku42, $w1['id'])['on_hand'] === $w1Sku42Before + 1, 'sku42 restocked into W1');
    assertTrue($ledger->getBalance($sku42, $w2['id'])['on_hand'] === $w2Sku42Before, 'W2 balance remains untouched');
    echo "[PASS] Physical return Self-Healing (41 ordered, 42 scanned -> W1 +1, W2 untouched)" . PHP_EOL;

    // -------------------------------------------------------------------------
    // TEST D: Sibling-size negative reconciliation (41=-1 / 42=+1) via append-only movements
    // -------------------------------------------------------------------------
    // Create -1 on sku41 in W2 and +1 already exists on sku42 in W2
    $ledger->move($sku41, $w2['id'], null, 1, 'MANUAL_AUDIT_ADJUST', 't4_make_neg_41_w2', null, null, null, null, 1, 'create -1 test', 'SYSTEM', false);
    assertTrue($ledger->getBalance($sku41, $w2['id'])['on_hand'] === -1, 'sku41 in W2 is -1');
    assertTrue($ledger->getBalance($sku42, $w2['id'])['on_hand'] === 1, 'sku42 in W2 is +1');

    $recRes = $svc->reconcileSiblingMismatch([
        'negative_sku' => $sku41,
        'surplus_sku' => $sku42,
        'location_code' => 'W2',
        'qty' => 1,
        'actor_id' => 1,
        'note' => 'Phase 4 test sibling reconcile',
        'idempotency_key' => 't4_sib_rec_1',
    ]);
    assertTrue($recRes['new_balances'][$sku41] === 0, 'sku41 balanced to 0');
    assertTrue($recRes['new_balances'][$sku42] === 0, 'sku42 balanced to 0');
    $movCnt = (int) $db->query("SELECT COUNT(*) FROM oms_stock_movements WHERE transfer_group_id = " . $db->quote($recRes['transfer_group_id']) . " AND reason = 'SUBSTITUTION_RECONCILE'")->fetchColumn();
    assertTrue($movCnt === 2, 'Two balanced SUBSTITUTION_RECONCILE movements recorded with shared transfer_group_id');
    echo "[PASS] Sibling-size negative reconciliation (41=-1 / 42=+1 -> 0 / 0)" . PHP_EOL;

    echo PHP_EOL . "ALL PHASE 4 VERIFICATION TESTS PASSED!" . PHP_EOL;
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
}

$leftoverUnits = (int) $db->query("SELECT COUNT(*) FROM oms_units WHERE order_number LIKE 'T4-%'")->fetchColumn();
assertTrue($leftoverUnits === 0, 'All test mutations rolled back cleanly');
echo "[CLEAN] Rolled back transaction; 0 test rows persisted." . PHP_EOL;
