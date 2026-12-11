<?php
/**
 * Phase 2 Automated Live MariaDB 10.4 Integration Verification Suite.
 *
 * Uses an isolated `pachin_oms_test` database cloned cleanly from `dafeir_server` structure
 * (zero production rows) and drops it on exit, guaranteeing zero pollution of `dafeir_server`.
 *
 * Verifies all 10 mandatory OMS/WMS invariants (including real multi-process concurrency for Test 4)
 * plus opening balance seeding, vendor locations, outbox versioning, and manager return reversals.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../api/mig_011_oms_core_schema.php';
require_once __DIR__ . '/../api/mig_012_oms_phase3_sync.php';
require_once __DIR__ . '/../scripts/oms_seed_opening_balances.php';
require_once __DIR__ . '/../services/AtpCalculator.php';
require_once __DIR__ . '/../services/oms/OmsExceptions.php';
require_once __DIR__ . '/../services/oms/OmsDb.php';
require_once __DIR__ . '/../services/oms/OmsLocationService.php';
require_once __DIR__ . '/../services/oms/LedgerService.php';
require_once __DIR__ . '/../services/oms/OutboxService.php';
require_once __DIR__ . '/../services/oms/AllocationService.php';
require_once __DIR__ . '/../services/oms/UnitLifecycleService.php';
require_once __DIR__ . '/../services/oms/SnappInboxService.php';
require_once __DIR__ . '/../services/oms/FbsReconciliationService.php';

const TEST_DB_NAME = 'pachin_oms_test';

function createTestPdo(string $dbName = TEST_DB_NAME): PDO
{
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . $dbName . ';charset=utf8mb4';
    return new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

// =============================================================================
// Child worker mode for Test 4 (true multi-process MariaDB concurrency race)
// =============================================================================
if (in_array('--race-worker', $argv, true)) {
    $opts = [];
    foreach ($argv as $arg) {
        if (str_contains($arg, '=')) {
            [$k, $v] = explode('=', ltrim($arg, '-'), 2);
            $opts[$k] = $v;
        }
    }

    $barrierFile = $opts['barrier'] ?? '';
    $sku = $opts['sku'] ?? 'TEST-RACE-41';
    $orderNum = $opts['order'] ?? 'RACE-ORD';
    $ikey = $opts['ikey'] ?? 'race-ikey';

    $pdo = createTestPdo(TEST_DB_NAME);
    $alloc = new AllocationService($pdo);

    // Wait until parent signals GO so both processes hit MariaDB simultaneously
    $deadline = microtime(true) + 10.0;
    while (!is_file($barrierFile) && microtime(true) < $deadline) {
        usleep(1000);
    }

    try {
        $res = $alloc->reserveForOrderItem(null, $sku, 1, 'SNAPP', 1, $orderNum, 'CONFIRMED', $ikey);
        echo json_encode(['status' => 'SUCCESS', 'unit_ids' => $res['unit_ids']]);
        exit(0);
    } catch (InsufficientStockException $e) {
        echo json_encode(['status' => 'INSUFFICIENT_STOCK', 'code' => $e->getErrorCode(), 'http' => $e->getHttpStatus()]);
        exit(0);
    } catch (Throwable $e) {
        echo json_encode(['status' => 'ERROR', 'class' => get_class($e), 'msg' => $e->getMessage()]);
        exit(1);
    }
}

// =============================================================================
// Main Test Runner
// =============================================================================
$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

function assertSameVal($expected, $actual, string $label): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label} | expected=" . var_export($expected, true) . ", actual=" . var_export($actual, true) . "\n";
    }
}

function assertThrows(string $expectedClass, callable $fn, string $label): ?Throwable
{
    global $passed, $failed;
    try {
        $fn();
        $failed++;
        echo "[FAIL] {$label} | expected {$expectedClass}, no exception thrown\n";
        return null;
    } catch (Throwable $e) {
        if ($e instanceof $expectedClass) {
            $passed++;
            echo "[PASS] {$label}\n";
            return $e;
        }
        $failed++;
        echo "[FAIL] {$label} | expected {$expectedClass}, got " . get_class($e) . ": {$e->getMessage()}\n";
        return $e;
    }
}

echo "=== Phase 2 OMS/WMS Live MariaDB Integration Suite ===\n\n";

$rootPdo = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$version = (string) $rootPdo->query('SELECT VERSION()')->fetchColumn();
echo "Connected Server: {$version}\n";

// Setup isolated test database
$rootPdo->exec("DROP DATABASE IF EXISTS `" . TEST_DB_NAME . "`");
$rootPdo->exec("CREATE DATABASE `" . TEST_DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");

$testPdo = createTestPdo(TEST_DB_NAME);
$livePdo = createTestPdo(DB_NAME);

try {
    // Clone base Pachin parent structures (schema-only, 0 production rows)
    $testPdo->exec("SET FOREIGN_KEY_CHECKS = 0");
    $baseTables = ['brands', 'models', 'categories', 'colors', 'roles', 'users', 'warehouses', 'products', 'product_variants', 'inventory'];
    foreach ($baseTables as $tbl) {
        $row = $livePdo->query("SHOW CREATE TABLE `{$tbl}`")->fetch(PDO::FETCH_ASSOC);
        $createSql = preg_replace('/AUTO_INCREMENT=\d+\s*/i', '', $row['Create Table']);
        $testPdo->exec($createSql);
    }
    $testPdo->exec("SET FOREIGN_KEY_CHECKS = 1");

    // Run Migration 011 & 012 against isolated test DB
    runOmsMigration011($testPdo);
    runOmsMigration012($testPdo);

    // Seed minimal reference data into isolated test DB
    $testPdo->exec("INSERT INTO categories (id, name) VALUES (1, 'TestCat')");
    $testPdo->exec("INSERT INTO brands (id, name, code, category_id) VALUES (1, 'TestBrand', 'TB', 1)");
    $testPdo->exec("INSERT INTO models (id, brand_id, name, code) VALUES (1, 1, 'TestModel', 100)");
    $testPdo->exec("INSERT INTO colors (id, name, code) VALUES (1, 'Black', 10)");
    $testPdo->exec("INSERT INTO warehouses (id, name, is_linked_to_accounting, allow_partial_sale) VALUES (1, 'پاندا', 1, 0), (2, 'پژواک', 1, 0), (3, 'ویانزا', 0, 0)");
    $testPdo->exec("INSERT INTO products (id, brand_id, model_id, category_id, is_variable) VALUES (1, 1, 1, 1, 1)");

    $testSkus = [
        ['TEST-SHOE-41', '41', 500000.00],
        ['TEST-SHOE-42', '42', 520000.00],
        ['TEST-SHOE-43', '43', 550000.00],
        ['TEST-RACE-41', '41', 400000.00],
        ['TEST-SEED-NEG', '40', 300000.00],
    ];
    $pvIns = $testPdo->prepare(
        "INSERT INTO product_variants (sku, product_id, color_id, size, full_name, purchase_price, base_selling_price)
         VALUES (:sku, 1, 1, :sz, :fname, :pprice, :sprice)"
    );
    foreach ($testSkus as [$sku, $sz, $cost]) {
        $pvIns->execute([
            ':sku' => $sku,
            ':sz' => $sz,
            ':fname' => "Test Shoe {$sku}",
            ':pprice' => $cost,
            ':sprice' => $cost * 2,
        ]);
    }

    $locSvc = new OmsLocationService($testPdo);
    $ledger = new LedgerService($testPdo);
    $alloc = new AllocationService($testPdo);
    $lifecycle = new UnitLifecycleService($testPdo);
    $inbox = new SnappInboxService($testPdo);
    $outbox = new OutboxService($testPdo);
    $fbsRecon = new FbsReconciliationService($testPdo);

    $w1 = $locSvc->getByCode('W1');
    $w3 = $locSvc->getByCode('W3');
    $w2 = $locSvc->getByCode('W2');

    // HashID VPI mappings
    $vpi41 = $inbox->upsertVpiMapping(1, 'WnAb29', 'TEST-SHOE-41', 'ZpL0rN');
    $vpi42 = $inbox->upsertVpiMapping(1, 'Nz3wv4', 'TEST-SHOE-42', 'kQ2mVb');
    $inbox->upsertVpiMapping(2, 'gR99X1', 'TEST-SHOE-41', 'ZpL0r2');
    assertSameVal('WnAb29', $vpi41['vendor_product_info_id'], 'Setup: HashID VPI stored cleanly without integer truncation');

    // =========================================================================
    // TEST 1: Priority allocation (W1=1, W2=2, qty=2 -> 1 W1, 1 W2, 0 payables)
    // =========================================================================
    echo "\n--- Test 1: Priority Allocation (W1 -> W3 -> W2) ---\n";
    $ledger->move('TEST-SHOE-41', null, $w1['id'], 1, 'INITIAL_OPENING', 't1:open:w1');
    $ledger->move('TEST-SHOE-41', null, $w2['id'], 2, 'INITIAL_OPENING', 't1:open:w2');

    $oi1 = $inbox->upsertOrderItem([
        'vendor_id' => 1,
        'order_number' => 'ORD-1001',
        'external_item_id' => 'EXT-1001-1',
        'vendor_product_info_id' => 'WnAb29',
        'ordered_sku' => 'TEST-SHOE-41',
        'item_origin' => 'VENDOR',
        'shipping_type' => 'EXPRESS',
        'qty' => 2,
        'unit_price' => 1000000,
    ]);

    $res1 = $alloc->reserveForOrderItem($oi1['id'], 'TEST-SHOE-41', 2, 'SNAPP', 1, 'ORD-1001', 'CONFIRMED', 't1:res:1');
    assertSameVal(2, count($res1['unit_ids']), 'Test 1a: 2 oms_units created');
    assertSameVal(1, $res1['reservations'][0]['qty'], 'Test 1b: 1 unit allocated from W1 first');
    assertSameVal('W1', $res1['reservations'][0]['location_code'], 'Test 1c: first reservation is W1');
    assertSameVal(1, $res1['reservations'][1]['qty'], 'Test 1d: 1 unit allocated from W2 second');
    assertSameVal('W2', $res1['reservations'][1]['location_code'], 'Test 1e: second reservation is W2');
    $payableCount1 = (int) $testPdo->query("SELECT COUNT(*) FROM oms_pezhvak_payables")->fetchColumn();
    assertSameVal(0, $payableCount1, 'Test 1f: 0 rows in oms_pezhvak_payables during RESERVED');

    // =========================================================================
    // TEST 2: Reverse-priority partial cancel (releases W2 FIRST, keeping W1)
    // =========================================================================
    echo "\n--- Test 2: Reverse-Priority Partial Cancel (W2 -> W3 -> W1) ---\n";
    $rel2 = $alloc->releasePartialReservation($oi1['id'], 1, 't2:rel:1', 'SNAPP');
    assertSameVal(1, $rel2['released_qty'], 'Test 2a: 1 unit released');
    assertSameVal('W2', $rel2['released_breakdown'][0]['location_code'], 'Test 2b: W2 released FIRST');

    $w1Active = (int) $testPdo->query("SELECT COALESCE(SUM(qty),0) FROM oms_reservations WHERE order_item_id={$oi1['id']} AND location_id={$w1['id']} AND status='ACTIVE'")->fetchColumn();
    $w2Active = (int) $testPdo->query("SELECT COALESCE(SUM(qty),0) FROM oms_reservations WHERE order_item_id={$oi1['id']} AND location_id={$w2['id']} AND status='ACTIVE'")->fetchColumn();
    assertSameVal(1, $w1Active, 'Test 2c: W1 reservation remains ACTIVE');
    assertSameVal(0, $w2Active, 'Test 2d: W2 reservation is RELEASED (0 active)');

    // =========================================================================
    // TEST 3: Pezhvak buyout on pick + post-pick cancel restocks W1 & keeps OPEN
    // =========================================================================
    echo "\n--- Test 3: Pezhvak Buyout on Pick + Post-Pick Cancel Restocks W1 ---\n";
    $oi3 = $inbox->upsertOrderItem([
        'vendor_id' => 1,
        'order_number' => 'ORD-1003',
        'external_item_id' => 'EXT-1003-1',
        'vendor_product_info_id' => 'WnAb29',
        'ordered_sku' => 'TEST-SHOE-41',
        'item_origin' => 'VENDOR',
        'shipping_type' => 'EXPRESS',
        'qty' => 1,
        'unit_price' => 1000000,
    ]);
    // Only W2 has free stock now (W1 has 1 on_hand - 1 active = 0 free; W2 has 2 on_hand - 0 active = 2 free)
    $res3 = $alloc->reserveForOrderItem($oi3['id'], 'TEST-SHOE-41', 1, 'SNAPP', 1, 'ORD-1003', 'CONFIRMED', 't3:res:1');
    assertSameVal('W2', $res3['reservations'][0]['location_code'], 'Test 3a: allocated from W2 when W1 is exhausted');
    $w2UnitId = $res3['unit_ids'][0];

    $pick3 = $lifecycle->scanPickUnit([
        'unit_id' => $w2UnitId,
        'scanned_sku' => 'TEST-SHOE-41',
        'source_location_id' => $w2['id'],
        'idempotency_key' => 't3:pick:1',
    ]);
    assertTrue($pick3['payable'] !== null, 'Test 3b: Pezhvak payable created ONLY on physical PICK from W2');
    assertSameVal('500000', (string) $pick3['payable']['base_cost'], 'Test 3c: base_cost = 500000');
    assertSameVal('70000', (string) $pick3['payable']['fee_amount'], 'Test 3d: 14% fee_amount = 70000');
    assertSameVal('570000', (string) $pick3['payable']['total_payable'], 'Test 3e: total_payable = 570000');
    assertSameVal('OPEN', $pick3['payable']['status'], 'Test 3f: payable status = OPEN');
    assertSameVal(1, $ledger->getBalance('TEST-SHOE-41', $w2['id'])['on_hand'], 'Test 3g: W2 on_hand decremented from 2 to 1');

    // Post-pick pre-handover cancel: restocks into W1 (NOT W2!) and keeps payable OPEN
    $cancel3 = $lifecycle->cancelUnit($w2UnitId, 't3:cancel:1');
    assertSameVal('CANCELLED_POST_PICK_RESTOCKED_W1', $cancel3['unit']['state'], 'Test 3h: unit state = CANCELLED_POST_PICK_RESTOCKED_W1');
    assertSameVal($w1['id'], $cancel3['unit']['current_location_id'], 'Test 3i: current_location_id moved to W1');
    assertSameVal(2, $ledger->getBalance('TEST-SHOE-41', $w1['id'])['on_hand'], 'Test 3j: W1 on_hand incremented from 1 to 2');
    assertSameVal(1, $ledger->getBalance('TEST-SHOE-41', $w2['id'])['on_hand'], 'Test 3k: W2 on_hand untouched at 1');
    assertSameVal('OPEN', $cancel3['payable']['status'], 'Test 3l: Pezhvak payable remains OPEN after post-pick cancel');

    // =========================================================================
    // TEST 4: Concurrency / Last-Unit Race (two real simultaneous processes)
    // =========================================================================
    echo "\n--- Test 4: Concurrency / Last-Unit Race (Real Parallel Connections) ---\n";
    $ledger->move('TEST-RACE-41', null, $w1['id'], 1, 'INITIAL_OPENING', 't4:open:w1');
    $barrierPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'oms_race_barrier_' . uniqid('', true) . '.go';
    @unlink($barrierPath);

    $phpBin = PHP_BINARY;
    $scriptPath = __FILE__;
    $cmd1 = escapeshellarg($phpBin) . ' ' . escapeshellarg($scriptPath) . ' --race-worker --barrier=' . escapeshellarg($barrierPath) . ' --sku=TEST-RACE-41 --order=RACE-A --ikey=t4:race:a';
    $cmd2 = escapeshellarg($phpBin) . ' ' . escapeshellarg($scriptPath) . ' --race-worker --barrier=' . escapeshellarg($barrierPath) . ' --sku=TEST-RACE-41 --order=RACE-B --ikey=t4:race:b';

    $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $p1 = proc_open($cmd1, $desc, $pipes1);
    $p2 = proc_open($cmd2, $desc, $pipes2);

    // Give both PHP workers ~150ms to connect and hit the barrier spin loop, then release simultaneously
    usleep(150000);
    file_put_contents($barrierPath, 'GO');

    $out1 = stream_get_contents($pipes1[1]);
    $err1 = stream_get_contents($pipes1[2]);
    fclose($pipes1[0]); fclose($pipes1[1]); fclose($pipes1[2]);
    $rc1 = proc_close($p1);

    $out2 = stream_get_contents($pipes2[1]);
    $err2 = stream_get_contents($pipes2[2]);
    fclose($pipes2[0]); fclose($pipes2[1]); fclose($pipes2[2]);
    $rc2 = proc_close($p2);
    @unlink($barrierPath);

    $r1 = json_decode(trim($out1), true);
    $r2 = json_decode(trim($out2), true);
    assertSameVal(0, $rc1, 'Test 4a: Worker 1 exited cleanly (' . $err1 . ')');
    assertSameVal(0, $rc2, 'Test 4b: Worker 2 exited cleanly (' . $err2 . ')');

    $statuses = [$r1['status'] ?? null, $r2['status'] ?? null];
    sort($statuses);
    assertSameVal(['INSUFFICIENT_STOCK', 'SUCCESS'], $statuses, 'Test 4c: Strictly 1 succeeded and 1 failed cleanly with INSUFFICIENT_STOCK');
    $raceResCount = (int) $testPdo->query("SELECT COALESCE(SUM(qty),0) FROM oms_reservations WHERE sku='TEST-RACE-41' AND status='ACTIVE'")->fetchColumn();
    assertSameVal(1, $raceResCount, 'Test 4d: Strictly 1 ACTIVE reservation exists (zero oversell, zero negative reservation)');

    // =========================================================================
    // TEST 5: Normal substitution block
    // =========================================================================
    echo "\n--- Test 5: Normal Substitution Hard Block ---\n";
    $ledger->move('TEST-SHOE-42', null, $w1['id'], 3, 'INITIAL_OPENING', 't5:open:42');
    $oiNorm = $inbox->upsertOrderItem([
        'vendor_id' => 1,
        'order_number' => 'ORD-NORM-5',
        'external_item_id' => 'EXT-NORM-5',
        'vendor_product_info_id' => 'WnAb29',
        'ordered_sku' => 'TEST-SHOE-41',
        'item_origin' => 'VENDOR',
        'shipping_type' => 'NORMAL',
        'normal_kind' => 'COMMITMENT',
        'qty' => 1,
        'unit_price' => 1000000,
    ]);
    $resNorm = $alloc->reserveForOrderItem($oiNorm['id'], 'TEST-SHOE-41', 1, 'SNAPP', 1, 'ORD-NORM-5', 'CONFIRMED', 't5:res:norm');
    $normUnitId = $resNorm['unit_ids'][0];

    assertThrows(
        SubstitutionForbiddenInNormalException::class,
        fn() => $lifecycle->scanPickUnit([
            'unit_id' => $normUnitId,
            'scanned_sku' => 'TEST-SHOE-42',
            'source_location_id' => $w1['id'],
            'substitution_type' => 'AGREED',
            'idempotency_key' => 't5:pick:norm_sub',
        ]),
        'Test 5a: Normal order substitution throws SubstitutionForbiddenInNormalException'
    );
    assertSameVal('RESERVED', $lifecycle->getUnit($normUnitId)['state'], 'Test 5b: Normal unit remains RESERVED after rejection');
    assertSameVal(3, $ledger->getBalance('TEST-SHOE-42', $w1['id'])['on_hand'], 'Test 5c: Size 42 physical stock untouched');

    // Verify Normal handover requires explicit batch_handover_confirmed
    $lifecycle->scanPickUnit([
        'unit_id' => $normUnitId,
        'scanned_sku' => 'TEST-SHOE-41',
        'source_location_id' => $w1['id'],
        'label_serial' => 'NRM-LBL-1',
        'idempotency_key' => 't5:pick:norm_ok',
    ]);
    assertThrows(
        OmsValidationException::class,
        fn() => $lifecycle->handoverUnit([
            'unit_id' => $normUnitId,
            'batch_handover_confirmed' => false,
            'idempotency_key' => 't5:handover:fail',
        ]),
        'Test 5d: Normal handover rejected without explicit batch handover confirmation'
    );

    // =========================================================================
    // TEST 6: Express substitution + urgent recall alert
    // =========================================================================
    echo "\n--- Test 6: Express Substitution + Urgent FBS Recall Alert ---\n";
    $oiExpSub = $inbox->upsertOrderItem([
        'vendor_id' => 1,
        'order_number' => 'ORD-EXP-6',
        'external_item_id' => 'EXT-EXP-6',
        'vendor_product_info_id' => 'WnAb29',
        'ordered_sku' => 'TEST-SHOE-41',
        'item_origin' => 'VENDOR',
        'shipping_type' => 'EXPRESS',
        'pop_enabled' => 1,
        'qty' => 1,
        'unit_price' => 1000000,
    ]);
    $resExpSub = $alloc->reserveForOrderItem($oiExpSub['id'], 'TEST-SHOE-41', 1, 'SNAPP', 1, 'ORD-EXP-6', 'CONFIRMED', 't6:res:1');
    $expSubUnitId = $resExpSub['unit_ids'][0];
    $expSubResId = $resExpSub['reservations'][0]['id'];
    $total_41_res_before = (int) $testPdo->query("SELECT COALESCE(SUM(qty),0) FROM oms_reservations WHERE sku='TEST-SHOE-41' AND status='ACTIVE'")->fetchColumn();

    $pickExpSub = $lifecycle->scanPickUnit([
        'unit_id' => $expSubUnitId,
        'scanned_sku' => 'TEST-SHOE-42',
        'source_location_id' => $w1['id'],
        'substitution_type' => 'AGREED',
        'substitution_note' => 'Customer approved size 42',
        'idempotency_key' => 't6:pick:1',
    ]);
    assertSameVal('TEST-SHOE-41', $pickExpSub['unit']['ordered_sku'], 'Test 6a: ordered_sku kept untouched as 41');
    assertSameVal('TEST-SHOE-42', $pickExpSub['unit']['shipped_sku'], 'Test 6b: shipped_sku set to 42');
    assertSameVal('AGREED', $pickExpSub['unit']['substitution_type'], 'Test 6c: substitution_type = AGREED');
    assertSameVal(2, $ledger->getBalance('TEST-SHOE-42', $w1['id'])['on_hand'], 'Test 6d: Size 42 physical W1 stock deducted from 3 to 2');
    $total_41_res_after = (int) $testPdo->query("SELECT COALESCE(SUM(qty),0) FROM oms_reservations WHERE sku='TEST-SHOE-41' AND status='ACTIVE'")->fetchColumn();
    $expSubResStatus = (string) $testPdo->query("SELECT status FROM oms_reservations WHERE id={$expSubResId}")->fetchColumn();
    assertSameVal($total_41_res_before - 1, $total_41_res_after, 'Test 6e: Active reservation on ordered SKU 41 released');
    assertSameVal('RELEASED', $expSubResStatus, 'Test 6e2: Substituted unit reservation status set to RELEASED');

    // Handover via Express verify-pop -> WITH_COURIER, then RETURN_CONFIRMED -> requires_urgent_fbs_recall = 1
    $lifecycle->handoverUnit(['unit_id' => $expSubUnitId, 'pop_verified' => true, 'idempotency_key' => 't6:handover:1']);
    $retConf6 = $lifecycle->markReturnConfirmed($expSubUnitId, 't6:retconf:1');
    assertSameVal('RETURNED_TO_SNAPP', $retConf6['unit']['state'], 'Test 6f: state transitioned to RETURNED_TO_SNAPP');
    assertSameVal(1, $retConf6['unit']['requires_urgent_fbs_recall'], 'Test 6g: requires_urgent_fbs_recall set to 1');
    assertTrue($retConf6['urgent_fbs_recall_alert'] === true, 'Test 6h: urgent_fbs_recall_alert emitted');
    $alertCnt = (int) $testPdo->query("SELECT COUNT(*) FROM oms_integration_outbox WHERE event_type='URGENT_FBS_RECALL_ALERT' AND aggregate_key='unit:{$expSubUnitId}'")->fetchColumn();
    assertSameVal(1, $alertCnt, 'Test 6i: Urgent FBS recall alert staged in oms_integration_outbox');

    // =========================================================================
    // TEST 7: Self-healing unrecorded substitution on physical return
    // =========================================================================
    echo "\n--- Test 7: Self-Healing Unrecorded Substitution on Return ---\n";
    $oi7 = $inbox->upsertOrderItem([
        'vendor_id' => 1,
        'order_number' => 'ORD-EXP-7',
        'external_item_id' => 'EXT-EXP-7',
        'vendor_product_info_id' => 'WnAb29',
        'ordered_sku' => 'TEST-SHOE-41',
        'item_origin' => 'VENDOR',
        'shipping_type' => 'EXPRESS',
        'pop_enabled' => 0,
        'qty' => 1,
        'unit_price' => 1000000,
    ]);
    $res7 = $alloc->reserveForOrderItem($oi7['id'], 'TEST-SHOE-41', 1, 'SNAPP', 1, 'ORD-EXP-7', 'CONFIRMED', 't7:res:1');
    $unit7Id = $res7['unit_ids'][0];
    // Picked without recording any substitution (mistake in warehouse)
    $lifecycle->scanPickUnit([
        'unit_id' => $unit7Id,
        'scanned_sku' => 'TEST-SHOE-41',
        'source_location_id' => $w1['id'],
        'idempotency_key' => 't7:pick:1',
    ]);
    // pop_enabled = 0 -> handover succeeds directly without verify-pop!
    $ho7 = $lifecycle->handoverUnit(['unit_id' => $unit7Id, 'idempotency_key' => 't7:ho:1']);
    assertSameVal('WITH_COURIER', $ho7['unit']['state'], 'Test 7a: Express with pop_enabled=0 transitioned directly to WITH_COURIER');
    $lifecycle->markReturnConfirmed($unit7Id, 't7:retconf:1');

    $w1_42_before_ret = $ledger->getBalance('TEST-SHOE-42', $w1['id'])['on_hand'];
    $vendorLocs1 = $locSvc->ensureVendorLocations(1);
    $fbs41_before_ret = $ledger->getBalance('TEST-SHOE-41', $vendorLocs1['SNAPP_FBS']['id'])['on_hand'];

    $ret7 = $lifecycle->receivePhysicalReturn([
        'unit_id' => $unit7Id,
        'actual_scanned_sku' => 'TEST-SHOE-42',
        'condition' => 'SALABLE',
        'idempotency_key' => 't7:physret:1',
    ]);
    assertTrue($ret7['self_healed'] === true, 'Test 7b: self_healed flag = true');
    assertSameVal('POST_RETURN_FIXED', $ret7['unit']['substitution_type'], 'Test 7c: substitution_type = POST_RETURN_FIXED');
    assertSameVal('TEST-SHOE-42', $ret7['unit']['shipped_sku'], 'Test 7d: shipped_sku updated to 42');
    assertSameVal('RECEIVED_OK_W1', $ret7['unit']['state'], 'Test 7e: state = RECEIVED_OK_W1');
    assertSameVal($w1_42_before_ret + 1, $ledger->getBalance('TEST-SHOE-42', $w1['id'])['on_hand'], 'Test 7f: Size 42 restocked into W1');
    assertSameVal($fbs41_before_ret - 1, $ledger->getBalance('TEST-SHOE-41', $vendorLocs1['SNAPP_FBS']['id'])['on_hand'], 'Test 7g: FBS liability on ordered SKU 41 closed cleanly');

    // =========================================================================
    // TEST 8: item_origin = 'WAREHOUSE' -> zero deduction from W1/W3/W2, FIFO AT_FBS
    // =========================================================================
    echo "\n--- Test 8: FBS Sale (item_origin=WAREHOUSE) FIFO AT_FBS ---\n";
    // Create 2 AT_FBS units for (vendor=1, TEST-SHOE-43) with explicit older & newer fbs_entered_at
    $fbsLocId = $vendorLocs1['SNAPP_FBS']['id'];
    $ledger->move('TEST-SHOE-43', null, $w1['id'], 2, 'INITIAL_OPENING', 't8:open:w1');
    $ledger->move('TEST-SHOE-43', null, $fbsLocId, 2, 'FBS_CONFIRMED', 't8:fbs:in');

    $testPdo->prepare(
        "INSERT INTO oms_units (channel, vendor_id, order_number, ordered_sku, shipped_sku, source_location_id, current_location_id, state, condition_status, fbs_entered_at)
         VALUES
         ('SNAPP', 1, 'FBS-OLD', 'TEST-SHOE-43', 'TEST-SHOE-43', :fbs1, :fbs2, 'AT_FBS', 'SALABLE', '2026-11-01 10:00:00'),
         ('SNAPP', 1, 'FBS-NEW', 'TEST-SHOE-43', 'TEST-SHOE-43', :fbs3, :fbs4, 'AT_FBS', 'SALABLE', '2026-12-01 10:00:00')"
    )->execute([':fbs1' => $fbsLocId, ':fbs2' => $fbsLocId, ':fbs3' => $fbsLocId, ':fbs4' => $fbsLocId]);

    $oldestFbsUnitId = (int) $testPdo->query("SELECT id FROM oms_units WHERE order_number='FBS-OLD'")->fetchColumn();
    $newestFbsUnitId = (int) $testPdo->query("SELECT id FROM oms_units WHERE order_number='FBS-NEW'")->fetchColumn();

    $w1_43_before = $ledger->getBalance('TEST-SHOE-43', $w1['id'])['on_hand'];
    $w2_43_before = $ledger->getBalance('TEST-SHOE-43', $w2['id'])['on_hand'];

    $fbsSale = $lifecycle->processFbsWarehouseSale(1, 'TEST-SHOE-43', 'ORD-WH-8', 't8:fbs_sale:1', true);
    assertSameVal($oldestFbsUnitId, $fbsSale['unit']['id'], 'Test 8a: FIFO matched oldest AT_FBS unit');
    assertSameVal('DELIVERED', $fbsSale['unit']['state'], 'Test 8b: matched unit transitioned FBS_SOLD -> DELIVERED');
    assertSameVal('AT_FBS', $lifecycle->getUnit($newestFbsUnitId)['state'], 'Test 8c: newer AT_FBS unit remains AT_FBS');
    assertSameVal($w1_43_before, $ledger->getBalance('TEST-SHOE-43', $w1['id'])['on_hand'], 'Test 8d: W1 stock untouched');
    assertSameVal($w2_43_before, $ledger->getBalance('TEST-SHOE-43', $w2['id'])['on_hand'], 'Test 8e: W2 stock untouched');
    assertSameVal(1, $ledger->getBalance('TEST-SHOE-43', $fbsLocId)['on_hand'], 'Test 8f: SNAPP_FBS balance decremented from 2 to 1');

    // =========================================================================
    // TEST 9: Idempotency Replay across LedgerService, AllocationService, Pick, Inbox
    // =========================================================================
    echo "\n--- Test 9: Strict Idempotency Replay ---\n";
    $movCountBefore = (int) $testPdo->query("SELECT COUNT(*) FROM oms_stock_movements")->fetchColumn();
    $resCountBefore = (int) $testPdo->query("SELECT COUNT(*) FROM oms_reservations")->fetchColumn();
    $unitCountBefore = (int) $testPdo->query("SELECT COUNT(*) FROM oms_units")->fetchColumn();
    $payCountBefore = (int) $testPdo->query("SELECT COUNT(*) FROM oms_pezhvak_payables")->fetchColumn();

    $replayMove = $ledger->move('TEST-SHOE-41', null, $w1['id'], 1, 'INITIAL_OPENING', 't1:open:w1');
    assertTrue($replayMove['idempotent_replay'] === true, 'Test 9a: LedgerService::move replay flagged');

    $replayRes = $alloc->reserveForOrderItem($oi1['id'], 'TEST-SHOE-41', 2, 'SNAPP', 1, 'ORD-1001', 'CONFIRMED', 't1:res:1');
    assertTrue($replayRes['idempotent_replay'] === true, 'Test 9b: AllocationService::reserveForOrderItem replay flagged');

    $replayPick = $lifecycle->scanPickUnit([
        'unit_id' => $w2UnitId,
        'scanned_sku' => 'TEST-SHOE-41',
        'source_location_id' => $w2['id'],
        'idempotency_key' => 't3:pick:1',
    ]);
    assertTrue($replayPick['idempotent_replay'] === true, 'Test 9c: UnitLifecycleService::scanPickUnit replay flagged');

    assertSameVal($movCountBefore, (int) $testPdo->query("SELECT COUNT(*) FROM oms_stock_movements")->fetchColumn(), 'Test 9d: zero duplicate movements');
    assertSameVal($resCountBefore, (int) $testPdo->query("SELECT COUNT(*) FROM oms_reservations")->fetchColumn(), 'Test 9e: zero duplicate reservations');
    assertSameVal($unitCountBefore, (int) $testPdo->query("SELECT COUNT(*) FROM oms_units")->fetchColumn(), 'Test 9f: zero duplicate units');
    assertSameVal($payCountBefore, (int) $testPdo->query("SELECT COUNT(*) FROM oms_pezhvak_payables")->fetchColumn(), 'Test 9g: zero duplicate payables');

    $ev1 = $inbox->ingestRawEvent(1, 'uuid-evt-999', 'NEW_ORDER', 'ORD-1001', ['test' => 1]);
    $ev2 = $inbox->ingestRawEvent(1, 'uuid-evt-999', 'NEW_ORDER', 'ORD-1001', ['test' => 1]);
    assertSameVal('PENDING', $ev1['status'], 'Test 9h: first raw Snapp event accepted as PENDING');
    assertSameVal('IGNORED_DUPLICATE', $ev2['status'], 'Test 9i: duplicate raw Snapp event flagged IGNORED_DUPLICATE');

    // =========================================================================
    // TEST 10: Label Reprint (first label VOID without unique key collision)
    // =========================================================================
    echo "\n--- Test 10: Label Reprint & Active Label Uniqueness ---\n";
    $oi10 = $inbox->upsertOrderItem([
        'vendor_id' => 1,
        'order_number' => 'ORD-FBM-10',
        'external_item_id' => 'EXT-FBM-10',
        'vendor_product_info_id' => 'WnAb29',
        'ordered_sku' => 'TEST-SHOE-43',
        'item_origin' => 'VENDOR',
        'shipping_type' => 'FBM',
        'qty' => 2,
        'unit_price' => 1100000,
    ]);
    $res10 = $alloc->reserveForOrderItem($oi10['id'], 'TEST-SHOE-43', 2, 'SNAPP', 1, 'ORD-FBM-10', 'CONFIRMED', 't10:res:1');
    [$u10a, $u10b] = $res10['unit_ids'];

    $lbl1 = $lifecycle->assignOrReprintLabel($u10a, 'LBL-SERIAL-001', 1, 't10:lbl:1');
    assertSameVal('LBL-SERIAL-001', $lbl1['unit']['active_label_serial'], 'Test 10a: first label ACTIVE');

    $lbl2 = $lifecycle->assignOrReprintLabel($u10a, 'LBL-SERIAL-002', 1, 't10:lbl:2');
    assertSameVal('LBL-SERIAL-001', $lbl2['voided_label'], 'Test 10b: first label voided on reprint');
    assertSameVal('LBL-SERIAL-002', $lbl2['unit']['active_label_serial'], 'Test 10c: second label active without unique key collision');

    $voidLogs = (int) $testPdo->query("SELECT COUNT(*) FROM oms_unit_state_logs WHERE unit_id={$u10a} AND note LIKE 'LABEL_VOID:LBL-SERIAL-001%'")->fetchColumn();
    assertSameVal(1, $voidLogs, 'Test 10d: voided first label recorded in oms_unit_state_logs');

    // Now LBL-SERIAL-001 is free to be used on another unit, whereas LBL-SERIAL-002 collides
    $lblReuse = $lifecycle->assignOrReprintLabel($u10b, 'LBL-SERIAL-001', 1, 't10:lbl:3');
    assertSameVal('LBL-SERIAL-001', $lblReuse['unit']['active_label_serial'], 'Test 10e: voided serial can be reassigned cleanly');

    assertThrows(
        DuplicateLabelException::class,
        fn() => $lifecycle->assignOrReprintLabel($u10b, 'LBL-SERIAL-002', 1, 't10:lbl:dup'),
        'Test 10f: active serial collision rejected with DuplicateLabelException'
    );

    // =========================================================================
    // BONUS CHECKS: W1->W3->W2 priority, Seeder (-negative), Agreed Pezhvak Return, Outbox LWW
    // =========================================================================
    echo "\n--- Extra Checks: W1->W3->W2, Seeder, Manager Reversal, Outbox LWW ---\n";
    // Opening balance seeder with positive, zero, and negative legacy rows
    $testPdo->exec("INSERT INTO inventory (warehouse_id, sku, quantity) VALUES (1, 'TEST-SEED-NEG', -2), (3, 'TEST-SEED-NEG', 3), (2, 'TEST-SEED-NEG', 1)");
    $dryStats = seedOmsOpeningBalances($testPdo, false);
    assertSameVal('DRY_RUN', $dryStats['mode'], 'Extra 1a: seeder defaults to DRY_RUN');
    $applyStats1 = seedOmsOpeningBalances($testPdo, true);
    assertSameVal(3, $applyStats1['seeded_movements'], 'Extra 1b: seeder wrote 3 movements (including negative -2)');
    assertSameVal(-2, $ledger->getBalance('TEST-SEED-NEG', $w1['id'])['on_hand'], 'Extra 1c: signed negative W1=-2 preserved');
    assertSameVal(3, $ledger->getBalance('TEST-SEED-NEG', $w3['id'])['on_hand'], 'Extra 1d: W3=3 seeded');
    assertSameVal(1, $ledger->getBalance('TEST-SEED-NEG', $w2['id'])['on_hand'], 'Extra 1e: W2=1 seeded');
    $applyStats2 = seedOmsOpeningBalances($testPdo, true);
    assertSameVal(0, $applyStats2['seeded_movements'], 'Extra 1f: seeder second run is 100% idempotent');

    // ATP check: W1=-2 (clamped 0), W3=3, W2=1 -> online_atp = 0 + 3 + 1 = 4
    $negAtp = $outbox->calculateSkuAtp('TEST-SEED-NEG', 0);
    assertSameVal(4, $negAtp['online_atp'], 'Extra 2: W1=-2 clamped to 0 + W3=3 + W2=1 yields online_atp=4');

    // W3 before W2 allocation priority + reverse release W2 -> W3 -> W1
    $oiMulti = $inbox->upsertOrderItem([
        'vendor_id' => 1,
        'order_number' => 'ORD-MULTI',
        'external_item_id' => 'EXT-MULTI',
        'vendor_product_info_id' => 'WnAb29',
        'ordered_sku' => 'TEST-SEED-NEG',
        'item_origin' => 'VENDOR',
        'shipping_type' => 'EXPRESS',
        'qty' => 4,
        'unit_price' => 800000,
    ]);
    $resMulti = $alloc->reserveForOrderItem($oiMulti['id'], 'TEST-SEED-NEG', 4, 'SNAPP', 1, 'ORD-MULTI', 'CONFIRMED', 'extra:res:multi');
    assertSameVal('W3', $resMulti['reservations'][0]['location_code'], 'Extra 3a: W3 allocated before W2');
    assertSameVal(3, $resMulti['reservations'][0]['qty'], 'Extra 3b: 3 units taken from W3');
    assertSameVal('W2', $resMulti['reservations'][1]['location_code'], 'Extra 3c: W2 allocated last');
    assertSameVal(1, $resMulti['reservations'][1]['qty'], 'Extra 3d: 1 unit taken from W2');

    $relMulti = $alloc->releasePartialReservation($oiMulti['id'], 2, 'extra:rel:multi');
    assertSameVal('W2', $relMulti['released_breakdown'][0]['location_code'], 'Extra 3e: reverse release cancels W2 first');
    assertSameVal('W3', $relMulti['released_breakdown'][1]['location_code'], 'Extra 3f: reverse release cancels W3 next');

    // Outbox stale suppression check
    $staleCount = (int) $testPdo->query("SELECT COUNT(*) FROM oms_integration_outbox WHERE target='SNAPP' AND status='SKIPPED_STALE'")->fetchColumn();
    assertTrue($staleCount > 0, 'Extra 4: versioned outbox automatically marks superseded pushes SKIPPED_STALE');

    // Manager-gated agreed_pezhvak_return reversal
    $oiPezhRet = $inbox->upsertOrderItem([
        'vendor_id' => 1,
        'order_number' => 'ORD-PEZH-RET',
        'external_item_id' => 'EXT-PEZH-RET',
        'vendor_product_info_id' => 'WnAb29',
        'ordered_sku' => 'TEST-SHOE-43',
        'item_origin' => 'VENDOR',
        'shipping_type' => 'EXPRESS',
        'pop_enabled' => 0,
        'qty' => 1,
        'unit_price' => 1200000,
    ]);
    $ledger->move('TEST-SHOE-43', null, $w2['id'], 1, 'PURCHASE', 'extra:pezh:buy');
    $resPezh = $alloc->reserveForOrderItem($oiPezhRet['id'], 'TEST-SHOE-43', 1, 'SNAPP', 1, 'ORD-PEZH-RET', 'CONFIRMED', 'extra:pezh:res');
    $uPezh = $resPezh['unit_ids'][0];
    $lifecycle->scanPickUnit(['unit_id' => $uPezh, 'scanned_sku' => 'TEST-SHOE-43', 'source_location_id' => $w2['id'], 'idempotency_key' => 'extra:pezh:pick']);
    $lifecycle->handoverUnit(['unit_id' => $uPezh, 'idempotency_key' => 'extra:pezh:ho']);
    $lifecycle->markReturnConfirmed($uPezh, 'extra:pezh:retconf');

    assertThrows(
        UnauthorizedManagerActionException::class,
        fn() => $lifecycle->receivePhysicalReturn([
            'unit_id' => $uPezh,
            'actual_scanned_sku' => 'TEST-SHOE-43',
            'condition' => 'SALABLE',
            'agreed_pezhvak_return' => true,
            'is_manager' => false,
            'idempotency_key' => 'extra:pezh:unauth',
        ]),
        'Extra 5a: non-manager agreed_pezhvak_return rejected with UnauthorizedManagerActionException'
    );

    $mgrRet = $lifecycle->receivePhysicalReturn([
        'unit_id' => $uPezh,
        'actual_scanned_sku' => 'TEST-SHOE-43',
        'condition' => 'SALABLE',
        'agreed_pezhvak_return' => true,
        'refund_pezhvak_fee' => true,
        'is_manager' => true,
        'idempotency_key' => 'extra:pezh:mgr',
    ]);
    assertSameVal($w2['id'], $mgrRet['unit']['current_location_id'], 'Extra 5b: agreed_pezhvak_return restocks into W2');
    assertSameVal('REVERSED_BY_AGREEMENT', $mgrRet['payable']['status'], 'Extra 5c: payable marked REVERSED_BY_AGREEMENT');
    assertSameVal(1, (int) $mgrRet['payable']['return_fee_refunded'], 'Extra 5d: return_fee_refunded=1 recorded');

    // Verify zero pollution in production dafeir_server
    $liveMovCount = (int) $livePdo->query("SELECT COUNT(*) FROM oms_stock_movements")->fetchColumn();
    $liveUnitCount = (int) $livePdo->query("SELECT COUNT(*) FROM oms_units")->fetchColumn();
    assertSameVal(0, $liveMovCount, 'Extra 6a: dafeir_server.oms_stock_movements has 0 polluted rows');
    assertSameVal(0, $liveUnitCount, 'Extra 6b: dafeir_server.oms_units has 0 polluted rows');

} finally {
    $rootPdo->exec("DROP DATABASE IF EXISTS `" . TEST_DB_NAME . "`");
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
