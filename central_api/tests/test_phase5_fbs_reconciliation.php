<?php
/**
 * Phase 5 Live MariaDB Verification Suite (Isolated Cloned Test DB: pachin_oms_phase5_test)
 *
 * Tests all 7 mandatory Phase 5 specifications without mutating live dafeir_server balances.
 * Run: C:\xampp\php\php.exe tests\test_phase5_fbs_reconciliation.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../api/mig_014_oms_phase5_fbs.php';
require_once __DIR__ . '/../services/oms/OmsDb.php';
require_once __DIR__ . '/../services/oms/OmsExceptions.php';
require_once __DIR__ . '/../services/oms/OmsLocationService.php';
require_once __DIR__ . '/../services/oms/LedgerService.php';
require_once __DIR__ . '/../services/oms/AllocationService.php';
require_once __DIR__ . '/../services/oms/UnitLifecycleService.php';
require_once __DIR__ . '/../services/oms/OutboxService.php';
require_once __DIR__ . '/../services/oms/SnappInboxService.php';
require_once __DIR__ . '/../services/oms/FbsReconciliationService.php';
require_once __DIR__ . '/../services/oms/Phase4OpsService.php';

$testDbName = 'pachin_oms_phase5_test';
$pdoRoot = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

echo "Setting up isolated test database `{$testDbName}`...\n";
$pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDbName}`");
$pdoRoot->exec("CREATE DATABASE `{$testDbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");

$db = new PDO('mysql:host=' . DB_HOST . ";dbname={$testDbName};charset=utf8mb4", DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

// Clone base schema structure from dafeir_server cleanly (FK order)
$cloneTables = [
    'brands', 'models', 'categories', 'warehouses', 'colors', 'products', 'product_variants', 'product_images', 'inventory', 'inventory_movements',
    'system_settings',
    'oms_vendors', 'oms_locations', 'oms_snapp_vpi_map', 'oms_snapp_events_raw', 'oms_snapp_order_items',
    'oms_reservations', 'oms_units', 'oms_stock_movements', 'oms_stock_balances', 'oms_unit_state_logs',
    'oms_pezhvak_payables', 'oms_fbs_snapshots', 'oms_fbs_discrepancies', 'oms_claims',
    'oms_channel_stock_push', 'oms_integration_outbox', 'oms_normal_print_locks',
];

$db->exec("SET FOREIGN_KEY_CHECKS = 0");
foreach ($cloneTables as $tbl) {
    $createRow = $db->query("SHOW CREATE TABLE `dafeir_server`.`{$tbl}`")->fetch(PDO::FETCH_ASSOC);
    $createSql = preg_replace('/AUTO_INCREMENT=\d+\s*/i', '', $createRow['Create Table']);
    $db->exec($createSql);
}
$db->exec("SET FOREIGN_KEY_CHECKS = 1");

// Seed minimal parent catalog rows + vendors + locations + system_settings
$db->exec("SET FOREIGN_KEY_CHECKS = 0");
$db->exec("INSERT INTO `{$testDbName}`.categories SELECT * FROM `dafeir_server`.categories");
$db->exec("INSERT INTO `{$testDbName}`.brands SELECT * FROM `dafeir_server`.brands");
$db->exec("INSERT INTO `{$testDbName}`.models SELECT * FROM `dafeir_server`.models");
$db->exec("INSERT INTO `{$testDbName}`.warehouses SELECT * FROM `dafeir_server`.warehouses");
$db->exec("INSERT INTO `{$testDbName}`.colors SELECT * FROM `dafeir_server`.colors");
$db->exec("INSERT INTO `{$testDbName}`.products SELECT * FROM `dafeir_server`.products LIMIT 30");
$db->exec(
    "INSERT INTO `{$testDbName}`.product_variants
     SELECT pv.* FROM `dafeir_server`.product_variants pv
     INNER JOIN `{$testDbName}`.products p ON p.id = pv.product_id
     LIMIT 30"
);
$db->exec("INSERT INTO `{$testDbName}`.oms_vendors SELECT * FROM `dafeir_server`.oms_vendors");
$db->exec("INSERT INTO `{$testDbName}`.oms_locations SELECT * FROM `dafeir_server`.oms_locations WHERE id <= 5");
$db->exec("INSERT INTO `{$testDbName}`.system_settings SELECT * FROM `dafeir_server`.system_settings");
$db->exec("SET FOREIGN_KEY_CHECKS = 1");

// Ensure Migration 014 is idempotently verified on the isolated DB
$migRes = runOmsMigration014($db);
if (empty($migRes['success'])) {
    throw new RuntimeException('Migration 014 failed on isolated DB.');
}

// Fetch test SKUs from cloned product_variants
$skus = $db->query("SELECT sku, COALESCE(NULLIF(purchase_price, 0), base_selling_price, 500000) AS cost FROM product_variants ORDER BY sku ASC LIMIT 10")->fetchAll();
if (count($skus) < 6) {
    throw new RuntimeException('Need at least 6 product_variants rows in test DB.');
}
$sku1 = (string) $skus[0]['sku']; // Case 1: NORMAL_COMMITMENT
$sku2 = (string) $skus[1]['sku']; // Case 2: NORMAL_CONSIGNMENT + multi-batch
$sku3 = (string) $skus[2]['sku']; // Case 3: Transient 1-snapshot dip
$sku4 = (string) $skus[3]['sku']; // Case 4: Persistent 2-snapshot drop + Shadow/Active + Grace
$sku5 = (string) $skus[4]['sku']; // Case 5: Physical return closes OPEN discrepancy
$sku6 = (string) $skus[5]['sku']; // Case 6: 3-Stage Claims + FOUND_RETURNED_W1 reversal

$vpi1 = 'VPI101';
$vpi2 = 'VPI102';
$vpi3 = 'VPI103';
$vpi4 = 'VPI104';
$vpi5 = 'VPI105';
$vpi6 = 'VPI106';

// Seed VPI mappings for vendor 1 (and sku4 on vendor 2 to verify isolation!)
$insMap = $db->prepare(
    "INSERT INTO oms_snapp_vpi_map (vendor_id, vendor_product_info_id, snapp_inventory_product_id, local_sku, last_api_stock, last_api_warehouse_stock)
     VALUES (:vid, :vpi, :inv, :sku, 5, 0)"
);
foreach ([[1, $vpi1, 'INV1', $sku1], [1, $vpi2, 'INV2', $sku2], [1, $vpi3, 'INV3', $sku3], [1, $vpi4, 'INV4', $sku4], [2, 'VPI204', 'INV204', $sku4], [1, $vpi5, 'INV5', $sku5], [1, $vpi6, 'INV6', $sku6]] as [$vid, $vpi, $inv, $sku]) {
    $insMap->execute([':vid' => $vid, ':vpi' => $vpi, ':inv' => $inv, ':sku' => $sku]);
}

$locSvc = new OmsLocationService($db);
$ledger = new LedgerService($db);
$alloc = new AllocationService($db);
$lifecycle = new UnitLifecycleService($db);
$inbox = new SnappInboxService($db);
$recon = new FbsReconciliationService($db);
$ops = new Phase4OpsService($db);

$w1 = $locSvc->getByCode(OmsLocationService::CODE_W1);
$v1Locs = $locSvc->ensureVendorLocations(1);
$v2Locs = $locSvc->ensureVendorLocations(2);

// Seed W1 physical stock for all test SKUs
foreach ([$sku1, $sku2, $sku3, $sku4, $sku5, $sku6] as $idx => $s) {
    $ledger->move($s, null, $w1['id'], 10, 'INITIAL_OPENING', "test_seed_w1_{$idx}");
}

$passed = 0;
function assertTrue(bool $cond, string $msg): void
{
    global $passed;
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    $passed++;
}
function assertSame($expected, $actual, string $msg): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$msg} | expected=" . var_export($expected, true) . " actual=" . var_export($actual, true) . "\n");
        exit(1);
    }
    global $passed;
    $passed++;
}

/**
 * Helper to create a unit and push it through PICK -> HANDOVER -> IN_TRANSIT_TO_SNAPP (or AT_FBS).
 */
function createNormalHandedOverUnit(
    PDO $db,
    AllocationService $alloc,
    UnitLifecycleService $lifecycle,
    SnappInboxService $inbox,
    int $vendorId,
    string $orderNum,
    string $vpi,
    string $sku,
    string $normalKind,
    string $labelSerial
): int {
    $oi = $inbox->upsertOrderItem([
        'vendor_id' => $vendorId,
        'order_number' => $orderNum,
        'external_item_id' => $orderNum . '-1',
        'vendor_product_info_id' => $vpi,
        'ordered_sku' => $sku,
        'item_origin' => 'VENDOR',
        'shipping_type' => 'NORMAL',
        'normal_kind' => $normalKind,
        'pop_enabled' => 0,
        'qty' => 1,
        'unit_price' => 1200000,
    ]);
    $res = $alloc->reserveForOrderItem((int) $oi['id'], $sku, 1, 'SNAPP', $vendorId, $orderNum, 'CONFIRMED', "res_{$orderNum}");
    $uid = (int) $res['unit_ids'][0];
    $lifecycle->scanPickUnit([
        'unit_id' => $uid,
        'scanned_sku' => $sku,
        'source_location_code' => OmsLocationService::CODE_W1,
        'idempotency_key' => "pick_{$orderNum}",
        'unit_cost' => 650000,
    ]);
    $lifecycle->assignOrReprintLabel($uid, $labelSerial, null, "lbl_{$orderNum}", 'PACHIN');
    $lifecycle->handoverUnit([
        'unit_id' => $uid,
        'idempotency_key' => "ho_{$orderNum}",
        'batch_handover_confirmed' => true,
    ]);
    return $uid;
}

echo "\n--- CASE 1: NORMAL_COMMITMENT handed over -> unchanged warehouse_stock -> ZERO false discrepancies ---\n";
$uComm = createNormalHandedOverUnit($db, $alloc, $lifecycle, $inbox, 1, 'ORD-COMM-1', $vpi1, $sku1, 'COMMITMENT', 'SN-COMM-1');
$uCommRow = $lifecycle->getUnit($uComm);
assertSame('IN_TRANSIT_TO_SNAPP', $uCommRow['state'], 'COMMITMENT unit handed over into IN_TRANSIT_TO_SNAPP');

$s1a = $recon->recordSnapshot(1, $vpi1, $sku1, 0, 5, true, '2026-12-13 10:00:00');
$s1b = $recon->recordSnapshot(1, $vpi1, $sku1, 0, 5, true, '2026-12-13 10:30:00');
assertSame(null, $s1a['discrepancy'], 'COMMITMENT snapshot 1 produces zero discrepancy');
assertSame(null, $s1b['discrepancy'], 'COMMITMENT snapshot 2 produces zero discrepancy');
// Even if warehouse_stock jumps +1 (from some other source), COMMITMENT unit MUST NOT be matched as CONSIGNMENT!
$s1c = $recon->recordSnapshot(1, $vpi1, $sku1, 1, 5, true, '2026-12-13 11:00:00');
assertSame([], $s1c['matched_consignment_unit_ids'], 'COMMITMENT unit NEVER matched into AT_FBS by snapshot');
assertSame('IN_TRANSIT_TO_SNAPP', $lifecycle->getUnit($uComm)['state'], 'COMMITMENT unit stays IN_TRANSIT_TO_SNAPP');
assertSame('OPEN', $s1c['discrepancy']['status'] ?? null, 'Unexplained +1 surplus opens audit discrepancy instead of stealing COMMITMENT or adding to W1');
$w1BalSku1 = $ledger->getBalance($sku1, $w1['id']);
assertSame(9, (int) $w1BalSku1['on_hand'], 'Positive surplus NEVER auto-adds to W1');
echo "PASS Case 1\n";

echo "\n--- CASE 2: NORMAL_CONSIGNMENT handed over (qty=2, 2 batches) -> warehouse_stock +2 -> FIFO AT_FBS + QUANTITY_MATCHED_NON_SERIALIZED ---\n";
$uCons1 = createNormalHandedOverUnit($db, $alloc, $lifecycle, $inbox, 1, 'ORD-CONS-1', $vpi2, $sku2, 'CONSIGNMENT', 'SN-CONS-1');
$uCons2 = createNormalHandedOverUnit($db, $alloc, $lifecycle, $inbox, 1, 'ORD-CONS-2', $vpi2, $sku2, 'CONSIGNMENT', 'SN-CONS-2');
$recon->recordSnapshot(1, $vpi2, $sku2, 0, 4, true, '2026-12-13 10:00:00');
$s2 = $recon->recordSnapshot(1, $vpi2, $sku2, 2, 4, true, '2026-12-13 10:30:00');
assertSame([$uCons1, $uCons2], $s2['matched_consignment_unit_ids'], 'FIFO matched both CONSIGNMENT units');
assertSame(null, $s2['discrepancy'], 'Zero residual discrepancy after matching both consignments');
assertSame('AT_FBS', $lifecycle->getUnit($uCons1)['state'], 'Consignment unit 1 transitioned to AT_FBS');
assertSame('AT_FBS', $lifecycle->getUnit($uCons2)['state'], 'Consignment unit 2 transitioned to AT_FBS');
$logNoteStmt = $db->prepare("SELECT note FROM oms_unit_state_logs WHERE unit_id = ? AND to_state = 'AT_FBS' ORDER BY id DESC LIMIT 1");
$logNoteStmt->execute([$uCons1]);
$consNote = (string) $logNoteStmt->fetchColumn();
assertTrue(strpos($consNote, 'QUANTITY_MATCHED_NON_SERIALIZED') !== false, 'Multi-batch consignment tagged QUANTITY_MATCHED_NON_SERIALIZED');

// Verify append-only snapshots (never overwritten!) & prefer_fbs_drain 0 <-> >0 push
$db->exec("UPDATE oms_vendors SET prefer_fbs_drain = 1 WHERE id = 1");
$s2Drain = $recon->recordSnapshot(1, $vpi2, $sku2, 0, 4, true, '2026-12-13 11:00:00'); // 2 -> 0 triggers HIGH push!
assertTrue($s2Drain['stock_push_triggered'] === true, 'prefer_fbs_drain triggers versioned stock push on 2->0 boundary');
$snapCountSku2 = (int) $db->query("SELECT COUNT(*) FROM oms_fbs_snapshots WHERE vendor_id = 1 AND vendor_product_info_id = '{$vpi2}'")->fetchColumn();
assertSame(3, $snapCountSku2, 'oms_fbs_snapshots is strictly append-only (3 rows kept)');
$db->exec("UPDATE oms_vendors SET prefer_fbs_drain = 0 WHERE id = 1");
echo "PASS Case 2\n";

echo "\n--- CASE 3: Transient 1-snapshot dip -> PENDING_STABILIZATION at T1 -> delayed WAREHOUSE sale before T2 -> RESOLVED quietly ---\n";
$u3a = createNormalHandedOverUnit($db, $alloc, $lifecycle, $inbox, 1, 'ORD-C3-1', $vpi3, $sku3, 'CONSIGNMENT', 'SN-C3-1');
$u3b = createNormalHandedOverUnit($db, $alloc, $lifecycle, $inbox, 1, 'ORD-C3-2', $vpi3, $sku3, 'CONSIGNMENT', 'SN-C3-2');
$lifecycle->confirmFbsArrival($u3a, 'c3_arr_1');
$lifecycle->confirmFbsArrival($u3b, 'c3_arr_2');
$recon->recordSnapshot(1, $vpi3, $sku3, 2, 5, true, '2026-12-13 10:00:00');

// T1: warehouse_stock drops 2 -> 1 before WAREHOUSE sale webhook arrives
$s3T1 = $recon->recordSnapshot(1, $vpi3, $sku3, 1, 5, true, '2026-12-13 10:30:00');
assertSame('PENDING_STABILIZATION', $s3T1['discrepancy']['status'] ?? null, 'T1 dip stays PENDING_STABILIZATION');
assertSame(1, (int) ($s3T1['discrepancy']['consecutive_hits'] ?? 0), 'T1 consecutive_hits = 1');
assertSame('AT_FBS', $lifecycle->getUnit($u3a)['state'], 'Stabilization guard did NOT move unit on 1st dip');

// Delayed WAREHOUSE sale arrives before T2
$lifecycle->processFbsWarehouseSale(1, $sku3, 'WH-SALE-C3', 'wh_sale_c3');
$s3T2 = $recon->recordSnapshot(1, $vpi3, $sku3, 1, 5, true, '2026-12-13 11:00:00');
assertSame(null, $s3T2['discrepancy'], 'T2 resolves cleanly with zero active discrepancy');
assertSame('RESOLVED', $s3T2['resolved_discrepancy']['status'] ?? null, 'T1 discrepancy auto-resolved cleanly at T2');
$openCountC3 = (int) $db->query("SELECT COUNT(*) FROM oms_fbs_discrepancies WHERE vendor_id=1 AND vendor_product_info_id='{$vpi3}' AND status IN ('OPEN','LOST_SUSPECTED')")->fetchColumn();
assertSame(0, $openCountC3, 'Zero false OPEN discrepancies in transient dip case');
echo "PASS Case 3\n";

echo "\n--- CASE 4: Persistent 2-snapshot drop (SHADOW_REPORT_ONLY vs ACTIVE) + Vendor Isolation + 72h Grace -> LOST_SUSPECTED ---\n";
$u4a = createNormalHandedOverUnit($db, $alloc, $lifecycle, $inbox, 1, 'ORD-C4-1', $vpi4, $sku4, 'CONSIGNMENT', 'SN-C4-1');
$u4b = createNormalHandedOverUnit($db, $alloc, $lifecycle, $inbox, 1, 'ORD-C4-2', $vpi4, $sku4, 'CONSIGNMENT', 'SN-C4-2');
$lifecycle->confirmFbsArrival($u4a, 'c4_arr_1');
$lifecycle->confirmFbsArrival($u4b, 'c4_arr_2');
// Also put 1 unit in vendor_id=2 for the SAME SKU4 to verify strict vendor isolation!
$u4Vendor2 = createNormalHandedOverUnit($db, $alloc, $lifecycle, $inbox, 2, 'ORD-C4-V2', 'VPI204', $sku4, 'CONSIGNMENT', 'SN-C4-V2');
$lifecycle->confirmFbsArrival($u4Vendor2, 'c4_arr_v2');

// Shadow mode first
$recon->updateReconcileConfig(['oms_fbs_reconcile_mode' => 'SHADOW_REPORT_ONLY', 'fbs_claim_grace_hours' => 72, 'is_manager' => true]);
$recon->recordSnapshot(1, $vpi4, $sku4, 2, 5, true, '2026-12-13 10:00:00');
$s4ShadowT1 = $recon->recordSnapshot(1, $vpi4, $sku4, 1, 5, true, '2026-12-13 10:30:00');
assertSame('PENDING_STABILIZATION', $s4ShadowT1['discrepancy']['status'] ?? null, 'Shadow T1 PENDING_STABILIZATION');
$s4ShadowT2 = $recon->recordSnapshot(1, $vpi4, $sku4, 1, 5, true, '2026-12-13 11:00:00');
assertSame('OPEN', $s4ShadowT2['discrepancy']['status'] ?? null, 'Shadow T2 promotes discrepancy to OPEN');
assertSame('SHADOW_REPORT_ONLY', $s4ShadowT2['discrepancy']['reconcile_mode'] ?? null, 'Recorded in SHADOW_REPORT_ONLY');
assertSame('AT_FBS', $lifecycle->getUnit($u4a)['state'], 'SHADOW_REPORT_ONLY leaves oms_units untouched in AT_FBS');
$shadowActions = json_decode((string) ($s4ShadowT2['discrepancy']['would_be_actions_json'] ?? '{}'), true);
assertTrue(!empty($shadowActions['candidate_unit_ids']), 'Shadow mode logs would-be unit candidates');

// Switch to ACTIVE and run snapshot T3 -> quarantines u4a into SNAPP_UNEXPLAINED
$recon->updateReconcileConfig(['oms_fbs_reconcile_mode' => 'ACTIVE', 'is_manager' => true]);
$s4ActiveT3 = $recon->recordSnapshot(1, $vpi4, $sku4, 1, 5, true, '2026-12-13 11:30:00');
assertSame('SNAPP_UNEXPLAINED', $lifecycle->getUnit($u4a)['state'], 'ACTIVE mode quarantines missing unit to SNAPP_UNEXPLAINED');
assertSame($v1Locs['SNAPP_UNEXPLAINED']['id'], $lifecycle->getUnit($u4a)['current_location_id'], 'Unit moved to SNAPP_UNEXPLAINED:1');
assertSame('AT_FBS', $lifecycle->getUnit($u4Vendor2)['state'], 'Vendor 2 unit untouched (strict vendor_id isolation)');

// Snapshot T4 where expected_fbs=1 and observed=1 (gap=0 because u4a already quarantined): must stay OPEN!
$s4ActiveT4 = $recon->recordSnapshot(1, $vpi4, $sku4, 1, 5, true, '2026-12-13 12:00:00');
assertSame('OPEN', $s4ActiveT4['discrepancy']['status'] ?? null, 'Already-quarantined discrepancy stays OPEN at T4 instead of falsely resolving');

// Verify zero Berelian events emitted before claim approval
$berBeforeGrace = (int) $db->query("SELECT COUNT(*) FROM oms_integration_outbox WHERE target = 'BERELIAN'")->fetchColumn();
assertSame(0, $berBeforeGrace, 'No Berelian event before grace promotion');

// Simulate +73 hours elapsed -> promote to LOST_SUSPECTED
$graceRes = $recon->promoteExpiredDiscrepanciesToLostSuspected(1, 72, date('Y-m-d H:i:s', strtotime('+73 hours')));
assertSame(1, $graceRes['promoted_count'], 'Grace promoter escalated 1 expired OPEN discrepancy');
assertSame('LOST_SUSPECTED', $lifecycle->getUnit($u4a)['state'], 'Unit transitioned to LOST_SUSPECTED after 72h grace');
assertSame('LOST_SUSPECTED', $graceRes['items'][0]['discrepancy']['status'], 'Discrepancy status is LOST_SUSPECTED');
$dash4 = $recon->getFbsAuditDashboard(1);
$readyIds = array_column($dash4['ready_for_claim'], 'unit_id');
assertTrue(in_array($u4a, array_map('intval', $readyIds), true), 'LOST_SUSPECTED unit appears in Ready for Claim queue');
echo "PASS Case 4\n";

echo "\n--- CASE 5: Physical return scan at Station 3 closes OPEN discrepancy as MATCHED_RETURN ---\n";
$u5 = createNormalHandedOverUnit($db, $alloc, $lifecycle, $inbox, 1, 'ORD-C5-1', $vpi5, $sku5, 'CONSIGNMENT', 'SN-C5-1');
$lifecycle->confirmFbsArrival($u5, 'c5_arr_1');
$recon->recordSnapshot(1, $vpi5, $sku5, 1, 5, true, '2026-12-13 10:00:00');
$recon->recordSnapshot(1, $vpi5, $sku5, 0, 5, true, '2026-12-13 10:30:00');
$s5T2 = $recon->recordSnapshot(1, $vpi5, $sku5, 0, 5, true, '2026-12-13 11:00:00');
$disc5Id = (int) $s5T2['discrepancy']['id'];
assertSame('OPEN', $s5T2['discrepancy']['status'], 'Case 5 discrepancy OPEN in ACTIVE mode');
assertSame('SNAPP_UNEXPLAINED', $lifecycle->getUnit($u5)['state'], 'Case 5 unit in SNAPP_UNEXPLAINED');

$ret5 = $ops->receiveReturnScan([
    'unit_id' => $u5,
    'actual_scanned_barcode' => $sku5,
    'condition' => 'SALABLE',
    'actor_id' => 1,
    'idempotency_key' => 'case5_ret_1',
]);
assertSame('RECEIVED_OK_W1', $ret5['unit']['state'], 'Physical return restocked to RECEIVED_OK_W1');
assertSame('MATCHED_RETURN', $ret5['matched_discrepancy']['status'] ?? null, 'Station 3 scan auto-matched OPEN discrepancy as MATCHED_RETURN');
$d5Row = $db->query("SELECT status, delta, matched_unit_id FROM oms_fbs_discrepancies WHERE id = {$disc5Id}")->fetch();
assertSame('MATCHED_RETURN', $d5Row['status'], 'DB discrepancy status = MATCHED_RETURN');
assertSame(0, (int) $d5Row['delta'], 'DB discrepancy delta = 0');
assertSame($u5, (int) $d5Row['matched_unit_id'], 'DB discrepancy matched_unit_id = u5');
echo "PASS Case 5\n";

echo "\n--- CASE 6: 3-Stage Claim (REQUESTED -> APPROVED -> PAID) + Late Physical Return FOUND_RETURNED_W1 & REVERSED_FOUND ---\n";
$u6 = createNormalHandedOverUnit($db, $alloc, $lifecycle, $inbox, 1, 'ORD-C6-1', $vpi6, $sku6, 'CONSIGNMENT', 'SN-C6-1');
$lifecycle->confirmFbsArrival($u6, 'c6_arr_1');
$recon->recordSnapshot(1, $vpi6, $sku6, 1, 5, true, '2026-12-13 10:00:00');
$recon->recordSnapshot(1, $vpi6, $sku6, 0, 5, true, '2026-12-13 10:30:00');
$s6T2 = $recon->recordSnapshot(1, $vpi6, $sku6, 0, 5, true, '2026-12-13 11:00:00');
$disc6Id = (int) $s6T2['discrepancy']['id'];
$recon->promoteExpiredDiscrepanciesToLostSuspected(1, 72, date('Y-m-d H:i:s', strtotime('+73 hours')));
assertSame('LOST_SUSPECTED', $lifecycle->getUnit($u6)['state'], 'Case 6 unit in LOST_SUSPECTED');

// Still ZERO Berelian events on LOST_SUSPECTED!
assertSame(0, (int) $db->query("SELECT COUNT(*) FROM oms_integration_outbox WHERE target='BERELIAN'")->fetchColumn(), 'Zero Berelian events on LOST_SUSPECTED');

// Stage 1: REQUESTED (with auto-attached evidence bundle)
$claim6 = $recon->requestClaim([
    'unit_id' => $u6,
    'discrepancy_id' => $disc6Id,
    'amount_claimed' => 650000,
    'snapp_ticket_no' => 'TCK-9901',
    'actor_id' => 1,
]);
$claim6Id = (int) $claim6['id'];
assertSame('REQUESTED', $claim6['status'], 'Claim created in REQUESTED');
assertSame('CLAIM_REQUESTED', $lifecycle->getUnit($u6)['state'], 'Unit transitioned to CLAIM_REQUESTED');
$ev6 = json_decode((string) $claim6['evidence_json'], true);
assertSame('SN-C6-1', $ev6['label_serial'] ?? null, 'Evidence auto-attached label_serial');
assertTrue(!empty($ev6['handover_timestamp']), 'Evidence auto-attached handover_timestamp');
assertTrue(count($ev6['snapshots_before_after'] ?? []) >= 2, 'Evidence auto-attached before/after snapshots');
assertSame(0, (int) $db->query("SELECT COUNT(*) FROM oms_integration_outbox WHERE target='BERELIAN'")->fetchColumn(), 'Zero Berelian events on CLAIM_REQUESTED');

// Also test manager gate on rejectClaim on a separate unit/claim
$u6Reject = createNormalHandedOverUnit($db, $alloc, $lifecycle, $inbox, 1, 'ORD-C6-REJ', $vpi6, $sku6, 'CONSIGNMENT', 'SN-C6-REJ');
$db->prepare("UPDATE oms_units SET state = 'LOST_SUSPECTED' WHERE id = ?")->execute([$u6Reject]);
$claimRej = $recon->requestClaim(['unit_id' => $u6Reject, 'amount_claimed' => 500000, 'actor_id' => 1]);
$rejBlocked = false;
try {
    $recon->rejectClaim((int) $claimRej['id'], ['is_manager' => false]);
} catch (UnauthorizedManagerActionException $e) {
    $rejBlocked = true;
}
assertTrue($rejBlocked, 'Non-manager rejectClaim is blocked by manager gate');
$rejRes = $recon->rejectClaim((int) $claimRej['id'], ['is_manager' => true, 'confirm_write_off' => true, 'actor_id' => 1]);
assertSame('REJECTED', $rejRes['claim']['status'], 'Manager-confirmed rejectClaim transitions to REJECTED');

// Stage 2: APPROVED -> queues Berelian CLAIM_APPROVED
$app6 = $recon->approveClaim($claim6Id, 600000, ['actor_id' => 1]);
assertSame('APPROVED', $app6['claim']['status'], 'Claim approved');
assertSame('CLAIM_APPROVED', $lifecycle->getUnit($u6)['state'], 'Unit state CLAIM_APPROVED');
$berApp = $db->query("SELECT * FROM oms_integration_outbox WHERE target='BERELIAN' AND event_type='CLAIM_APPROVED' AND aggregate_key='claim:{$claim6Id}'")->fetch();
assertTrue(!empty($berApp), 'Berelian CLAIM_APPROVED outbox event queued');

// Stage 3: PAID -> queues Berelian CLAIM_PAID
$paid6 = $recon->markClaimPaid($claim6Id, 600000, ['actor_id' => 1]);
assertSame('PAID', $paid6['claim']['status'], 'Claim paid');
assertSame('CLAIM_PAID', $lifecycle->getUnit($u6)['state'], 'Unit state CLAIM_PAID');
$berPaid = $db->query("SELECT * FROM oms_integration_outbox WHERE target='BERELIAN' AND event_type='CLAIM_PAID' AND aggregate_key='claim:{$claim6Id}'")->fetch();
assertTrue(!empty($berPaid), 'Berelian CLAIM_PAID outbox event queued');

// Late physical arrival in Station 3 while CLAIM_PAID -> lookupReturnUnit finds it -> receiveReturnScan reverses!
$lookup6 = $ops->lookupReturnUnit('SN-C6-1', 1);
assertSame($u6, (int) $lookup6['units'][0]['unit_id'], 'Station 3 lookup finds late-arriving CLAIM_PAID unit');
$w1BeforeRev = (int) ($ledger->getBalance($sku6, $w1['id'])['on_hand']);
$rev6 = $ops->receiveReturnScan([
    'unit_id' => $u6,
    'actual_scanned_barcode' => $sku6,
    'condition' => 'SALABLE',
    'actor_id' => 1,
    'idempotency_key' => 'case6_found_rev',
]);
assertSame('FOUND_RETURNED_W1', $rev6['unit']['state'], 'Late arrival transitions unit to FOUND_RETURNED_W1');
assertSame($w1BeforeRev + 1, (int) ($ledger->getBalance($sku6, $w1['id'])['on_hand']), 'FOUND_RETURNED_W1 restocks W1 +1');
$claim6After = $db->query("SELECT status FROM oms_claims WHERE id = {$claim6Id}")->fetchColumn();
assertSame('REVERSED_FOUND', $claim6After, 'Claim marked REVERSED_FOUND');
$berRev = $db->query("SELECT * FROM oms_integration_outbox WHERE target='BERELIAN' AND event_type='CLAIM_REVERSAL' AND aggregate_key='claim:{$claim6Id}'")->fetch();
assertTrue(!empty($berRev), 'Berelian CLAIM_REVERSAL event enqueued on late arrival after PAID');

// Extra Case 6b: Late arrival from REQUESTED (not approved/paid yet) -> REVERSED_FOUND with ZERO Berelian reversal event!
$u6ReqOnly = createNormalHandedOverUnit($db, $alloc, $lifecycle, $inbox, 1, 'ORD-C6-REQ', $vpi6, $sku6, 'CONSIGNMENT', 'SN-C6-REQ');
$db->prepare("UPDATE oms_units SET state = 'LOST_SUSPECTED' WHERE id = ?")->execute([$u6ReqOnly]);
$claim6Req = $recon->requestClaim(['unit_id' => $u6ReqOnly, 'amount_claimed' => 500000, 'actor_id' => 1]);
$claim6ReqId = (int) $claim6Req['id'];
$revReqOnly = $ops->receiveReturnScan([
    'unit_id' => $u6ReqOnly,
    'actual_scanned_barcode' => $sku6,
    'condition' => 'SALABLE',
    'actor_id' => 1,
    'idempotency_key' => 'case6_req_rev',
]);
assertSame('FOUND_RETURNED_W1', $revReqOnly['unit']['state'], 'REQUESTED late return -> FOUND_RETURNED_W1');
assertSame('REVERSED_FOUND', $db->query("SELECT status FROM oms_claims WHERE id = {$claim6ReqId}")->fetchColumn(), 'REQUESTED claim marked REVERSED_FOUND');
assertSame(0, (int) $db->query("SELECT COUNT(*) FROM oms_integration_outbox WHERE target='BERELIAN' AND aggregate_key='claim:{$claim6ReqId}'")->fetchColumn(), 'Zero Berelian reversal emitted when claim was only REQUESTED');

// Extra Case 6c: Damaged return in Station 3 -> RECEIVED_DAMAGED -> CLAIM_REQUESTED -> APPROVED -> PAID
$u6Dmg = createNormalHandedOverUnit($db, $alloc, $lifecycle, $inbox, 1, 'ORD-C6-DMG', $vpi6, $sku6, 'CONSIGNMENT', 'SN-C6-DMG');
$db->prepare("UPDATE oms_units SET state = 'RETURNED_TO_SNAPP' WHERE id = ?")->execute([$u6Dmg]);
$retDmg = $ops->receiveReturnScan([
    'unit_id' => $u6Dmg,
    'actual_scanned_barcode' => $sku6,
    'condition' => 'DAMAGED',
    'photo_data' => 'data:image/png;base64,iVBORw0KGgo=',
    'actor_id' => 1,
    'idempotency_key' => 'case6_dmg_ret',
]);
assertSame('RECEIVED_DAMAGED', $retDmg['unit']['state'], 'Damaged return placed in RECEIVED_DAMAGED');
assertTrue(!empty($retDmg['claim']['id']), 'Damaged return auto-created claim draft');
$dmgClaimId = (int) $retDmg['claim']['id'];
$recon->approveClaim($dmgClaimId, 450000, ['actor_id' => 1]);
$recon->markClaimPaid($dmgClaimId, 450000, ['actor_id' => 1]);
assertSame('CLAIM_PAID', $lifecycle->getUnit($u6Dmg)['state'], 'Damaged claim completed full REQUESTED -> APPROVED -> PAID lifecycle');
echo "PASS Case 6\n";

echo "\n--- CASE 7: Cutover --dry-run (safety check warning + live vs legacy quarantine without DB mutation) + --apply idempotency ---\n";
// Pre-cutover oms_stock_balances already has W1 rows (from Phase 4 workbench/seed) -> safety check warning MUST fire!
$unitsCountBefore = (int) $db->query("SELECT COUNT(*) FROM oms_units")->fetchColumn();
$balSumBefore = (int) $db->query("SELECT COALESCE(SUM(on_hand),0) FROM oms_stock_balances")->fetchColumn();

$dryCutover = $recon->runCutover([
    'dry_run' => true,
    'vendor_id' => 1,
    'live_products' => [
        ['vendor_id' => 1, 'vendor_product_info_id' => $vpi1, 'snapp_inventory_product_id' => 'INV1', 'local_sku' => $sku1, 'warehouse_stock' => 3, 'remote_stock' => 5],
        ['vendor_id' => 1, 'vendor_product_info_id' => $vpi2, 'snapp_inventory_product_id' => 'INV2', 'local_sku' => $sku2, 'warehouse_stock' => 0, 'remote_stock' => 4],
    ],
    'legacy_guesses' => [
        1 => [
            $sku1 => 5, // Live=3, Legacy=5 => excess 2 quarantined into SNAPP_UNEXPLAINED:1
            $sku2 => 4, // Live=0, Legacy=4 => excess 4 quarantined into SNAPP_UNEXPLAINED:1
        ],
    ],
]);

assertTrue($dryCutover['dry_run'] === true && $dryCutover['executed'] === false, 'Cutover defaults/runs as dry_run');
$warnCodes = array_column($dryCutover['warnings'], 'code');
assertTrue(in_array('PRE_CUTOVER_BALANCES_EXIST', $warnCodes, true), 'Cutover emits PRE_CUTOVER_BALANCES_EXIST safety check warning');
assertSame(3, (int) $dryCutover['totals']['opening_live_fbs_count'], 'Dry-run opening live FBS count = 3');
assertSame(6, (int) $dryCutover['totals']['quarantined_legacy_count'], 'Dry-run quarantined legacy excess = 6 (2 + 4)');
assertSame($unitsCountBefore, (int) $db->query("SELECT COUNT(*) FROM oms_units")->fetchColumn(), 'Dry-run does NOT mutate oms_units');
assertSame($balSumBefore, (int) $db->query("SELECT COALESCE(SUM(on_hand),0) FROM oms_stock_balances")->fetchColumn(), 'Dry-run does NOT mutate oms_stock_balances');

// Now execute Cutover (--apply) and verify idempotency on 2nd run
$applyCutover1 = $recon->runCutover([
    'dry_run' => false,
    'vendor_id' => 1,
    'live_products' => [
        ['vendor_id' => 1, 'vendor_product_info_id' => $vpi1, 'snapp_inventory_product_id' => 'INV1', 'local_sku' => $sku1, 'warehouse_stock' => 3, 'remote_stock' => 5],
        ['vendor_id' => 1, 'vendor_product_info_id' => $vpi2, 'snapp_inventory_product_id' => 'INV2', 'local_sku' => $sku2, 'warehouse_stock' => 0, 'remote_stock' => 4],
    ],
    'legacy_guesses' => [
        1 => [$sku1 => 5, $sku2 => 4],
    ],
]);
assertTrue($applyCutover1['executed'] === true, 'Cutover apply executed');
$cutOpenCount = (int) $db->query("SELECT COUNT(*) FROM oms_units WHERE order_number = 'CUTOVER-OPEN-1-{$vpi1}' AND state = 'AT_FBS'")->fetchColumn();
assertSame(3, $cutOpenCount, 'Created exact 3 opening AT_FBS units for sku1');
$cutLegacyCount = (int) $db->query("SELECT COUNT(*) FROM oms_units WHERE order_number LIKE 'LEGACY-AUDIT-1-%' AND state = 'SNAPP_UNEXPLAINED'")->fetchColumn();
assertSame(6, $cutLegacyCount, 'Quarantined exact 6 excess legacy units into SNAPP_UNEXPLAINED:1');
$legacyAuditMovs = (int) $db->query("SELECT COUNT(*) FROM oms_stock_movements WHERE ref_type = 'LEGACY_CUTOVER_AUDIT'")->fetchColumn();
assertSame(2, $legacyAuditMovs, 'Stock movements tagged LEGACY_CUTOVER_AUDIT');
assertSame(9, (int) ($ledger->getBalance($sku1, $w1['id'])['on_hand']), 'Cutover does NOT pollute W1 physical balance');

// 2nd run must be 100% idempotent
$applyCutover2 = $recon->runCutover([
    'dry_run' => false,
    'vendor_id' => 1,
    'live_products' => [
        ['vendor_id' => 1, 'vendor_product_info_id' => $vpi1, 'snapp_inventory_product_id' => 'INV1', 'local_sku' => $sku1, 'warehouse_stock' => 3, 'remote_stock' => 5],
        ['vendor_id' => 1, 'vendor_product_info_id' => $vpi2, 'snapp_inventory_product_id' => 'INV2', 'local_sku' => $sku2, 'warehouse_stock' => 0, 'remote_stock' => 4],
    ],
    'legacy_guesses' => [
        1 => [$sku1 => 5, $sku2 => 4],
    ],
]);
assertSame(0, (int) $applyCutover2['vendors'][0]['opening_live_fbs_created'], '2nd cutover run creates 0 duplicate opening units');
assertSame(0, (int) $applyCutover2['vendors'][0]['quarantined_legacy_created'], '2nd cutover run creates 0 duplicate quarantined units');
echo "PASS Case 7\n";

echo "\n--- CASE 8: WSC_OMS_Client Snapshot Ingest & Cutover Adapter Contract ---\n";
if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/../../');
}
if (!function_exists('is_wp_error')) {
    function is_wp_error($thing): bool
    {
        return false;
    }
}
require_once __DIR__ . '/../../wp-content/plugins/woo-snappshop-connector/includes/class-wsc-oms-client.php';
$capturedCalls = [];
$mockClient = new WSC_OMS_Client(
    'http://localhost/central_api/api/oms',
    'test-key',
    static function (string $method, string $url, array $headers, ?string $body) use (&$capturedCalls): array {
        $capturedCalls[] = ['method' => $method, 'url' => $url, 'body' => $body ? json_decode($body, true) : null];
        return ['code' => 200, 'body' => json_encode(['success' => true, 'ingested_count' => 1, 'stock_push_triggered_count' => 1])];
    }
);
$snapClientRes = $mockClient->ingest_fbs_snapshots([
    ['vendor_id' => 1, 'vendor_product_info_id' => $vpi1, 'local_sku' => $sku1, 'warehouse_stock' => 2, 'remote_stock' => 5],
]);
assertTrue(!empty($snapClientRes['success']) && $capturedCalls[0]['method'] === 'POST', 'WSC_OMS_Client::ingest_fbs_snapshots posts cleanly');
assertTrue(strpos($capturedCalls[0]['url'], '/fbs/snapshots/ingest') !== false, 'Snapshot collector hits /fbs/snapshots/ingest');
$cutClientRes = $mockClient->run_fbs_cutover(true, 1, false);
assertTrue(!empty($cutClientRes['success']) && ($capturedCalls[1]['body']['dry_run'] ?? false) === true, 'WSC_OMS_Client::run_fbs_cutover defaults dry_run=true');
echo "PASS Case 8\n";

// Cleanup isolated test DB so workspace stays tidy
$pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDbName}`");

echo "\nALL PHASE 5 TESTS PASSED! Total assertions passed: {$passed}\n";
