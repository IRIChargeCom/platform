<?php
/**
 * Phase 6 Automated Verification Suite (Isolated MariaDB Database: pachin_oms_phase6_test).
 * Verifies:
 *  - Migration 015 idempotency & safe defaults (berelian_sync_enabled=0)
 *  - Daily batch preview (dry-run default), live enqueue guard, W1/W2-only scope (W3/FBS excluded),
 *    Pachin purchase_price, M_kol incl. 14% maliat, <=50 char per-line comments, tcode=13 vs tcode=33
 *  - Bidirectional echo-loop guard (0-diff skipped), Brilian edit alert -> APPLIED_INTENTIONAL vs IGNORED_ACCIDENTAL
 *  - Brilian POS (POS_BERELIAN) customer extraction, verbatim line Description, BerelianUserNo mapping, duplicate-line delta
 *  - Dynamic channels (BASALAM/PASAZH/custom), Station 1 24h Normal staging, free substitution, multi-channel exchange,
 *    actor audit trail, and Pezhvak 14% settlement & REVERSED_BY_AGREEMENT.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../api/mig_015_oms_phase6_berelian_channels.php';
require_once __DIR__ . '/../services/EventService.php';
require_once __DIR__ . '/../services/oms/BerelianSyncService.php';
require_once __DIR__ . '/../services/oms/PezhvakSettlementService.php';
require_once __DIR__ . '/../services/oms/Phase4OpsService.php';
require_once __DIR__ . '/../services/oms/AllocationService.php';
require_once __DIR__ . '/../services/oms/UnitLifecycleService.php';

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

function assertEquals($expected, $actual, string $label): void
{
    global $passed, $failed;
    if ($expected == $actual) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label} (expected: " . var_export($expected, true) . ", got: " . var_export($actual, true) . ")\n";
    }
}

$host = DB_HOST;
$user = DB_USER;
$pass = DB_PASS;
$testDbName = 'pachin_oms_phase6_test';

$rootPdo = new PDO("mysql:host={$host};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

// Snapshot live counts on dafeir_server BEFORE test to verify zero live pollution
$liveBefore = [
    'batches' => (int) $rootPdo->query("SELECT COUNT(*) FROM dafeir_server.oms_berelian_batches")->fetchColumn(),
    'alerts' => (int) $rootPdo->query("SELECT COUNT(*) FROM dafeir_server.oms_berelian_edit_alerts")->fetchColumn(),
    'manual_orders' => (int) $rootPdo->query("SELECT COUNT(*) FROM dafeir_server.oms_manual_orders")->fetchColumn(),
];

echo "Setting up isolated database {$testDbName}...\n";
$rootPdo->exec("DROP DATABASE IF EXISTS `{$testDbName}`");
$rootPdo->exec("CREATE DATABASE `{$testDbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");

$tables = $rootPdo->query("SHOW FULL TABLES FROM dafeir_server WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN, 0);
foreach ($tables as $tbl) {
    $rootPdo->exec("CREATE TABLE `{$testDbName}`.`{$tbl}` LIKE `dafeir_server`.`{$tbl}`");
}

// Copy minimal structural seed rows
foreach (['warehouses', 'oms_locations', 'oms_vendors', 'oms_sales_channels', 'roles'] as $seedTbl) {
    $rootPdo->exec("INSERT INTO `{$testDbName}`.`{$seedTbl}` SELECT * FROM `dafeir_server`.`{$seedTbl}`");
}

$db = new PDO("mysql:host={$host};dbname={$testDbName};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

// 1. Test Migration 015 Idempotency & Defaults
$m1 = runOmsMigration015($db);
$m2 = runOmsMigration015($db);
assertTrue(is_array($m1) && is_array($m2), 'Migration 015 runs idempotently twice');

$berSync = new BerelianSyncService($db);
$pezhSvc = new PezhvakSettlementService($db);
$opsSvc = new Phase4OpsService($db);
$allocSvc = new AllocationService($db);
$eventSvc = new EventService($db);

$settings = $berSync->getSettings();
assertEquals(false, $settings['berelian_sync_enabled'], 'berelian_sync_enabled defaults to 0 (disabled)');
assertEquals('23:59', $settings['berelian_daily_sync_time'], 'berelian_daily_sync_time defaults to 23:59');
assertEquals(13, $settings['berelian_tcode_online'], 'berelian_tcode_online defaults to 13');
assertEquals(33, $settings['berelian_tcode_adjustment'], 'berelian_tcode_adjustment defaults to 33');
assertEquals(14.0, $settings['berelian_maliat_percent_online'], 'berelian_maliat_percent_online defaults to 14');
assertEquals(0.0, $settings['berelian_maliat_percent_adjustment'], 'berelian_maliat_percent_adjustment defaults to 0');

// Seed Users (with berelian_userno = 7), Catalog, Balances, VPI Map
$db->exec("INSERT INTO users (id, username, password_hash, role, role_id, full_name, is_local_only, berelian_userno) VALUES
    (1, 'admin', 'x', 'admin', 1, 'مدیر', 0, 1),
    (7, 'ali_op', 'x', 'operator', 1, 'علی اپراتور', 0, 7)");

$db->exec("INSERT INTO categories (id, name, slug) VALUES (1, 'کتانی', 'sneakers')");
$db->exec("INSERT INTO brands (id, name, code, category_id) VALUES (1, 'پاچین', 'PCH', 1)");
$db->exec("INSERT INTO models (id, brand_id, name, code) VALUES (1, 1, 'کتانی آلفا', 101), (2, 1, 'کتانی بتا', 102)");
$db->exec("INSERT INTO colors (id, name, code, hex_code) VALUES (1, 'مشکی', 10, '#000000'), (2, 'سفید', 20, '#ffffff')");
$db->exec("INSERT INTO products (id, brand_id, model_id, category_id, is_variable) VALUES
    (10, 1, 1, 1, 1),
    (20, 1, 2, 1, 1)");
$db->exec("INSERT INTO product_variants (sku, ItemCode, sync_status, default_accounting_warehouse_id, product_id, color_id, size, full_name, purchase_price, base_selling_price) VALUES
    ('SKU-A-41', 1001, 'SYNCED', 1, 10, 1, '41', 'کتانی آلفا مشکی 41', 500000, 950000),
    ('SKU-A-42', 1002, 'SYNCED', 1, 10, 1, '42', 'کتانی آلفا مشکی 42', 500000, 950000),
    ('SKU-MODB-42', 2002, 'SYNCED', 1, 20, 2, '42', 'کتانی بتا سفید 42', 600000, 1100000),
    ('SKU-W3-ONLY', 3001, 'SYNCED', 3, 20, 2, '43', 'کتانی ویانزا ۴۳', 400000, 800000),
    ('SKU-W2-PEZH', 4001, 'SYNCED', 2, 20, 1, '40', 'کتانی پژواک ۴۰', 700000, 1200000)");
$db->exec("INSERT INTO product_images (sku, image_url, sort_order) VALUES
    ('SKU-A-41', 'https://example.test/alpha-black.webp', 0),
    ('SKU-MODB-42', 'https://example.test/beta-white.webp', 0)");

// Stock: W1(loc=1), W3(loc=2), W2(loc=3)
$db->exec("INSERT INTO inventory (warehouse_id, sku, quantity) VALUES
    (1, 'SKU-A-41', 10), (1, 'SKU-A-42', 5), (1, 'SKU-MODB-42', 8), (3, 'SKU-W3-ONLY', 6), (2, 'SKU-W2-PEZH', 5)");
$db->exec("INSERT INTO oms_stock_balances (sku, location_id, on_hand, stock_version) VALUES
    ('SKU-A-41', 1, 10, 1), ('SKU-A-42', 1, 5, 1), ('SKU-MODB-42', 1, 8, 1), ('SKU-W3-ONLY', 2, 6, 1), ('SKU-W2-PEZH', 3, 5, 1)");
$db->exec("INSERT INTO oms_snapp_vpi_map (vendor_id, vendor_product_info_id, snapp_inventory_product_id, local_sku, is_active) VALUES
    (1, 'VPI001', 'INV001', 'SKU-A-41', 1),
    (1, 'VPI002', 'INV002', 'SKU-MODB-42', 1),
    (1, 'VPI003', 'INV003', 'SKU-W2-PEZH', 1)");

// 2. Test Dynamic Channels + Multi-Channel Orders + W3 Exclusion + Daily Batch Safety
$chRes = $opsSvc->saveSalesChannel(['code' => 'DIGIKALA', 'name' => 'دیجی‌کالا', 'channel_type' => 'MARKETPLACE', 'is_active' => 1]);
assertEquals('DIGIKALA', $chRes['channel']['code'], 'Dynamic sales channel created');

// Create Snapp order #1254 (آقای حسینی) in W1 + W3 order + FBS order + Basalam order #912
$db->exec("INSERT INTO oms_snapp_order_items (id, vendor_id, order_number, external_item_id, vendor_product_info_id, ordered_sku, item_origin, shipping_type, normal_kind, pop_enabled, qty, unit_price)
    VALUES
    (101, 1, '1254', '1254-1', 'VPI001', 'SKU-A-41', 'WAREHOUSE', 'EXPRESS', 'NONE', 0, 1, 950000),
    (102, 1, '1255', '1255-1', 'VPI001', 'SKU-W3-ONLY', 'WAREHOUSE', 'EXPRESS', 'NONE', 0, 1, 800000),
    (103, 1, '1256', '1256-1', 'VPI001', 'SKU-A-42', 'VENDOR', 'FBS', 'NONE', 0, 1, 950000),
    (104, 1, '1257', '1257-1', 'VPI001', 'SKU-A-41', 'WAREHOUSE', 'NORMAL', 'COMMITMENT', 0, 1, 950000)");
$db->exec("INSERT INTO oms_units (id, channel, channel_code, vendor_id, order_number, customer_name, order_item_id, ordered_sku, shipped_sku, source_location_id, current_location_id, state, unit_cost)
    VALUES
    (1001, 'SNAPP', 'SNAPP', 1, '1254', 'آقای حسینی', 101, 'SKU-A-41', 'SKU-A-41', 1, 1, 'DELIVERED', 500000),
    (1002, 'SNAPP', 'SNAPP', 1, '1255', 'مشتری W3', 102, 'SKU-W3-ONLY', 'SKU-W3-ONLY', 2, 2, 'DELIVERED', 400000),
    (1003, 'SNAPP', 'SNAPP', 1, '1256', 'مشتری FBS', 103, 'SKU-A-42', 'SKU-A-42', NULL, 1, 'FBS_SOLD', 500000),
    (1004, 'SNAPP', 'SNAPP', 1, '1257', 'مشتری نرمال', 104, 'SKU-A-41', NULL, NULL, 1, 'RESERVED', 500000)");

$mcOrder = $opsSvc->createManualChannelOrder([
    'channel_code' => 'BASALAM',
    'external_order_number' => '912',
    'customer_name' => 'خانم رضایی',
    'purchase_method' => 'ONLINE',
    'items' => [['sku' => 'SKU-MODB-42', 'qty' => 1, 'unit_price' => 1100000]],
    'actor_id' => 7,
]);
assertEquals('BASALAM', $mcOrder['manual_order']['channel_code'], 'Basalam order created');
assertTrue(!empty($mcOrder['print_queue_id']), '57mm receipt enqueued for Basalam order');
assertEquals(7, (int) $db->query("SELECT on_hand FROM oms_stock_balances WHERE sku='SKU-MODB-42' AND location_id=1")->fetchColumn(), 'Basalam order deducted W1 stock immediately');

$todayDb = (string) $db->query("SELECT CURDATE()")->fetchColumn();

// Verify Dry-Run Default & Disabled Guard
$dryRes = $berSync->dispatchDailyBatch(['batch_date' => $todayDb]);
assertEquals(true, $dryRes['dry_run'], 'dispatchDailyBatch defaults to dry_run=true');
assertEquals(0, (int) $db->query("SELECT COUNT(*) FROM oms_berelian_batches")->fetchColumn(), 'Dry-run created 0 batches');

$blockedDisabled = false;
try {
    $berSync->dispatchDailyBatch(['batch_date' => $todayDb, 'dry_run' => false]);
} catch (OmsDomainException $e) {
    $blockedDisabled = ($e->getErrorCode() === 'BERELIAN_SYNC_DISABLED');
}
assertTrue($blockedDisabled, 'berelian_sync_enabled=0 strictly blocks live Brilian batch dispatch');

// Enable sync & dispatch ONLINE_DAILY_SALE
$berSync->saveSettings(['berelian_sync_enabled' => 1], ['username' => 'admin']);
$liveRes = $berSync->dispatchDailyBatch([
    'batch_date' => $todayDb,
    'dry_run' => false,
    'idempotency_key' => 'PCHDAY-TEST-SALE-1',
    'actor_id' => 7,
]);
assertEquals(1, count($liveRes['enqueued_batches']), 'Dispatched 1 ONLINE_DAILY_SALE batch');
$saleBatch = $liveRes['enqueued_batches'][0];
assertEquals(13, (int) $saleBatch['tcode'], 'Online daily sale uses tcode=13');
assertEquals(14.0, (float) $saleBatch['maliat_percent'], 'Online daily sale uses maliat=14%');
assertEquals(2, count($saleBatch['lines']), 'W3 and FBS units excluded; only 2 W1 online units included');
// Total = (500000 + 600000) * 1.14 = 1254000
assertEquals(1254000.0, (float) $saleBatch['total_amount'], 'M_kol includes 14% maliat on Pachin purchase prices');
assertTrue(mb_strlen($saleBatch['lines'][0]['line_comment'], 'UTF-8') <= 50, 'Per-line comment <= 50 chars');
assertTrue(str_contains($saleBatch['lines'][0]['line_comment'], '1254'), 'Line 1 comment contains order 1254');

// Verify Idempotent Replay
$replayRes = $berSync->dispatchDailyBatch([
    'batch_date' => $todayDb,
    'dry_run' => false,
    'idempotency_key' => 'PCHDAY-TEST-SALE-1',
]);
assertTrue(!empty($replayRes['idempotent_replay']), 'Duplicate batch_key triggers idempotent replay');

// Simulate agent callback linking DocumentCode=5001, DocumentNumber=7001
$linked = $berSync->markBatchSyncedFromAgent((int) $saleBatch['queue_id'], $saleBatch['batch_key'], 5001, 7001, 'SYNCED', null);
assertTrue($linked, 'markBatchSyncedFromAgent linked DocumentCode=5001 to batch');

// 3. Test Bidirectional Echo-Loop Guard (0-diff event = 0 stock mutations)
$balBeforeEcho = (int) $db->query("SELECT on_hand FROM oms_stock_balances WHERE sku='SKU-A-41' AND location_id=1")->fetchColumn();
$zeroDiffEvent = (object) [
    'SourceLogId' => 9001,
    'EventType' => 'SALE_INVOICE_UPDATED',
    'DocumentCode' => 5001,
    'BerelianUserNo' => 7,
    'Snapshot' => (object) [
        'Header' => (object) ['Code' => 5001, 'CustomerCode' => 13, 'InvoiceNumber' => 7001, 'Comment' => $saleBatch['brilian_marker']],
        'Items' => [
            (object) ['ItemCode' => 1001, 'SKU' => 'SKU-A-41', 'Quantity' => 1, 'Price' => 500000, 'Description' => $saleBatch['lines'][0]['line_comment'], 'WarehouseId' => 1],
            (object) ['ItemCode' => 2002, 'SKU' => 'SKU-MODB-42', 'Quantity' => 1, 'Price' => 600000, 'Description' => $saleBatch['lines'][1]['line_comment'], 'WarehouseId' => 1],
        ],
    ],
];
$eventSvc->processEvent($zeroDiffEvent);
$balAfterEcho = (int) $db->query("SELECT on_hand FROM oms_stock_balances WHERE sku='SKU-A-41' AND location_id=1")->fetchColumn();
assertEquals($balBeforeEcho, $balAfterEcho, 'Zero-diff Brilian finalization caused 0 stock mutations (echo loop blocked)');
assertEquals(0, (int) $db->query("SELECT COUNT(*) FROM oms_berelian_edit_alerts")->fetchColumn(), 'Zero-diff created 0 edit alerts');

// 4. Test Brilian Edit Detection -> PENDING Alert -> APPLIED_INTENTIONAL & IGNORED_ACCIDENTAL
$editedEvent = (object) [
    'SourceLogId' => 9002,
    'EventType' => 'SALE_INVOICE_UPDATED',
    'DocumentCode' => 5001,
    'BerelianUserNo' => 7,
    'Snapshot' => (object) [
        'Header' => (object) ['Code' => 5001, 'CustomerCode' => 13, 'InvoiceNumber' => 7001, 'Comment' => $saleBatch['brilian_marker']],
        'Items' => [
            (object) ['ItemCode' => 2002, 'SKU' => 'SKU-MODB-42', 'Quantity' => 1, 'Price' => 600000, 'Description' => $saleBatch['lines'][0]['line_comment'], 'WarehouseId' => 1],
            (object) ['ItemCode' => 2002, 'SKU' => 'SKU-MODB-42', 'Quantity' => 1, 'Price' => 600000, 'Description' => $saleBatch['lines'][1]['line_comment'], 'WarehouseId' => 1],
        ],
    ],
];
$eventSvc->processEvent($editedEvent);
assertEquals($balBeforeEcho, (int) $db->query("SELECT on_hand FROM oms_stock_balances WHERE sku='SKU-A-41' AND location_id=1")->fetchColumn(), 'Edited Brilian event did NOT auto-mutate stock');

$alertRow = $db->query("SELECT * FROM oms_berelian_edit_alerts ORDER BY id DESC LIMIT 1")->fetch();
assertTrue($alertRow && $alertRow['status'] === 'PENDING', 'Brilian edit alert queued as PENDING');
assertEquals('ali_op', $alertRow['resolved_username'], 'BerelianUserNo=7 mapped to ali_op');
$matched = json_decode($alertRow['matched_lines_json'], true);
assertEquals('SKU_SUBSTITUTED', $matched[0]['change_type'], 'Changed line matched as SKU_SUBSTITUTED');
assertEquals('1254', $matched[0]['order_ref'], 'Matched changed line back to Order #1254');
assertEquals('آقای حسینی', $matched[0]['customer_name'], 'Matched changed line back to customer آقای حسینی');

$applyRes = $berSync->resolveEditAlert((int) $alertRow['id'], 'APPLIED_INTENTIONAL', ['id' => 1, 'username' => 'admin'], 'تایید تغییر عمدی');
assertEquals('APPLIED_INTENTIONAL', $applyRes['alert']['status'], 'Edit alert marked APPLIED_INTENTIONAL');
assertEquals(11, (int) $db->query("SELECT on_hand FROM oms_stock_balances WHERE sku='SKU-A-41' AND location_id=1")->fetchColumn(), 'SKU-A-41 restored (+1)');
assertEquals(6, (int) $db->query("SELECT on_hand FROM oms_stock_balances WHERE sku='SKU-MODB-42' AND location_id=1")->fetchColumn(), 'SKU-MODB-42 deducted (-1)');
assertEquals('SKU-MODB-42', $db->query("SELECT shipped_sku FROM oms_units WHERE id=1001")->fetchColumn(), 'Unit #1001 shipped_sku updated to SKU-MODB-42');
assertTrue((int) $db->query("SELECT COUNT(*) FROM oms_integration_outbox WHERE priority='HIGH' AND aggregate_key LIKE '%VPI001%'")->fetchColumn() > 0, 'HIGH priority ATP outbox queued on alert reconciliation');

// Verify baseline updated (replaying $editedEvent now = 0 diff)
$editedEvent2 = clone $editedEvent;
$editedEvent2->SourceLogId = 9003;
$eventSvc->processEvent($editedEvent2);
assertEquals(1, (int) $db->query("SELECT COUNT(*) FROM oms_berelian_edit_alerts")->fetchColumn(), 'Updated baseline prevents repeat alert');

// Test IGNORED_ACCIDENTAL leaves stock untouched
$db->exec("INSERT INTO oms_berelian_edit_alerts (batch_id, document_code, event_type, berelian_userno, diff_json, matched_lines_json, status)
    VALUES ({$saleBatch['id']}, 5001, 'SALE_INVOICE_UPDATED', 7, '{\"has_diff\":true,\"deltas\":[]}', '[]', 'PENDING')");
$ignId = (int) $db->lastInsertId();
$balBeforeIgn = (int) $db->query("SELECT on_hand FROM oms_stock_balances WHERE sku='SKU-A-41' AND location_id=1")->fetchColumn();
$berSync->resolveEditAlert($ignId, 'IGNORED_ACCIDENTAL', ['id' => 1, 'username' => 'admin'], 'سهوی');
assertEquals($balBeforeIgn, (int) $db->query("SELECT on_hand FROM oms_stock_balances WHERE sku='SKU-A-41' AND location_id=1")->fetchColumn(), 'IGNORED_ACCIDENTAL leaves stock untouched');

// 5. Test ONLINE_RETURN (tcode=13) & STOCK_ADJUSTMENT (tcode=33)
$opsSvc->processMultiChannelReturnOrExchange([
    'unit_id' => 1001,
    'action_type' => 'RETURN',
    'condition' => 'SALABLE',
    'actor_id' => 7,
    'note' => 'مرجوعی سالم تست',
]);
$supPin = defined('OMS_SUPERVISOR_PIN') ? (string) OMS_SUPERVISOR_PIN : '1405';
$opsSvc->manualAuditAdjust(['sku' => 'SKU-A-42', 'location_code' => 'W1', 'delta_qty' => -1, 'reason' => 'کسر اصلاحی انبارگردانی', 'manager_pin' => $supPin, 'actor_id' => 1]);

$retAdjRes = $berSync->dispatchDailyBatch(['batch_date' => $todayDb, 'dry_run' => false]);
$typesByCode = [];
foreach ($retAdjRes['enqueued_batches'] as $eb) {
    $typesByCode[$eb['batch_type']] = $eb;
}
assertTrue(isset($typesByCode['ONLINE_RETURN']) && (int) $typesByCode['ONLINE_RETURN']['tcode'] === 13 && (float) $typesByCode['ONLINE_RETURN']['maliat_percent'] === 14.0, 'ONLINE_RETURN enqueued with tcode=13 & maliat=14%');
assertTrue(isset($typesByCode['STOCK_ADJUSTMENT']) && (int) $typesByCode['STOCK_ADJUSTMENT']['tcode'] === 33 && (float) $typesByCode['STOCK_ADJUSTMENT']['maliat_percent'] === 0.0, 'STOCK_ADJUSTMENT enqueued with tcode=33 & maliat=0%');

// 6. Test Brilian POS In-Store Sale (POS_BERELIAN) + Duplicate Lines + Verbatim Description
$posEvent = (object) [
    'SourceLogId' => 9501,
    'EventType' => 'SALE_INVOICE_UPDATED',
    'DocumentCode' => 8801,
    'BerelianUserNo' => 7,
    'Snapshot' => (object) [
        'Header' => (object) ['Code' => 8801, 'CustomerCode' => 1, 'InvoiceNumber' => 8801, 'Comment' => 'مشتری حضوری رضوی'],
        'Items' => [
            (object) ['ItemCode' => 1001, 'SKU' => 'SKU-A-41', 'Quantity' => 1, 'Price' => 950000, 'Description' => 'بند اول خاص حضوری', 'WarehouseId' => 1],
            (object) ['ItemCode' => 1001, 'SKU' => 'SKU-A-41', 'Quantity' => 1, 'Price' => 950000, 'Description' => 'بند دوم با توضیح جدا', 'WarehouseId' => 1],
        ],
    ],
];
$balPrePos = (int) $db->query("SELECT on_hand FROM oms_stock_balances WHERE sku='SKU-A-41' AND location_id=1")->fetchColumn();
$eventSvc->processEvent($posEvent);
$balPostPos = (int) $db->query("SELECT on_hand FROM oms_stock_balances WHERE sku='SKU-A-41' AND location_id=1")->fetchColumn();
assertEquals($balPrePos - 2, $balPostPos, 'Brilian POS duplicate lines deducted 2 units in oms_stock_balances');

$posOrder = $db->query("SELECT * FROM oms_manual_orders WHERE channel_code='POS_BERELIAN' AND berelian_document_code=8801 LIMIT 1")->fetch();
assertTrue($posOrder && $posOrder['customer_name'] === 'مشتری حضوری رضوی', 'POS_BERELIAN extracted customer name from Header.Comment');
assertEquals('ali_op', $posOrder['actor_username'], 'POS_BERELIAN mapped BerelianUserNo=7 to ali_op');
$posLines = $db->query("SELECT item_note FROM oms_manual_order_items WHERE manual_order_id={$posOrder['id']} ORDER BY line_index ASC")->fetchAll(PDO::FETCH_COLUMN);
assertEquals(['بند اول خاص حضوری', 'بند دوم با توضیح جدا'], $posLines, 'POS_BERELIAN preserved verbatim ir.sh descriptions across duplicate-SKU lines');

// Edit POS invoice removing 1 duplicate line -> +1 restored cleanly
$posEditEvent = (object) [
    'SourceLogId' => 9502,
    'EventType' => 'SALE_INVOICE_UPDATED',
    'DocumentCode' => 8801,
    'BerelianUserNo' => 7,
    'Snapshot' => (object) [
        'Header' => (object) ['Code' => 8801, 'CustomerCode' => 1, 'InvoiceNumber' => 8801, 'Comment' => 'مشتری حضوری رضوی'],
        'Items' => [
            (object) ['ItemCode' => 1001, 'SKU' => 'SKU-A-41', 'Quantity' => 1, 'Price' => 950000, 'Description' => 'بند اول خاص حضوری', 'WarehouseId' => 1],
        ],
    ],
];
$eventSvc->processEvent($posEditEvent);
assertEquals($balPrePos - 1, (int) $db->query("SELECT on_hand FROM oms_stock_balances WHERE sku='SKU-A-41' AND location_id=1")->fetchColumn(), 'POS invoice edit delta restored +1 cleanly');

// 7. Test Station 1 24h Normal Staging + No Double Deduction on Print + Free Substitution + Multi-Channel Exchange + Actor Trail
$balBeforeStage = (int) $db->query("SELECT on_hand FROM oms_stock_balances WHERE sku='SKU-A-41' AND location_id=1")->fetchColumn();
$stageRes = $opsSvc->stageNormalItem(['vendor_id' => 1, 'unit_id' => 1004, 'actor_id' => 7]);
assertEquals('PICKED_AND_PACKED', $stageRes['unit']['state'], 'Station 1 stage_normal_item moved unit to PICKED_AND_PACKED');
assertEquals('NONE', $stageRes['unit']['label_status'], 'Staged unit has label_status=NONE awaiting Snapp barcode');
assertEquals($balBeforeStage - 1, (int) $db->query("SELECT on_hand FROM oms_stock_balances WHERE sku='SKU-A-41' AND location_id=1")->fetchColumn(), 'Staging deducted stock immediately');

$printStagedRes = $opsSvc->printStagedNormal(['unit_id' => 1004, 'actor_id' => 7]);
assertEquals('ACTIVE', $printStagedRes['unit']['label_status'], 'printStagedNormal assigned ACTIVE Snapp label');
assertEquals($balBeforeStage - 1, (int) $db->query("SELECT on_hand FROM oms_stock_balances WHERE sku='SKU-A-41' AND location_id=1")->fetchColumn(), 'printStagedNormal did NOT double-deduct stock');

// Free Substitution (Express unit -> different model/color without supervisor PIN block)
$db->exec("INSERT INTO oms_snapp_order_items (id, vendor_id, order_number, external_item_id, vendor_product_info_id, ordered_sku, item_origin, shipping_type, normal_kind, pop_enabled, qty, unit_price)
    VALUES (105, 1, '1258', '1258-1', 'VPI001', 'SKU-A-41', 'WAREHOUSE', 'EXPRESS', 'NONE', 0, 1, 950000)");
$db->exec("INSERT INTO oms_units (channel, channel_code, vendor_id, order_number, order_item_id, ordered_sku, current_location_id, state)
    VALUES ('SNAPP', 'SNAPP', 1, '1258', 105, 'SKU-A-41', 1, 'RESERVED')");
$freeSubUnitId = (int) $db->lastInsertId();
$freeSubRes = $opsSvc->expressScanBox([
    'unit_id' => $freeSubUnitId,
    'barcode' => 'SKU-MODB-42',
    'free_substitution' => true,
    'substitution_type' => 'AGREED',
    'actor_id' => 7,
    'skip_print_queue' => true,
]);
assertEquals('SKU-MODB-42', $freeSubRes['unit']['shipped_sku'], 'Free substitution allowed different model/color in Station 2');
$hist = $opsSvc->getUnitActorHistory($freeSubUnitId);
assertEquals('ali_op', $hist['history'][0]['actor_username'], 'Actor audit trail captured ali_op on unit history');

// Multi-channel exchange (Basalam unit -> exchange to SKU-A-42)
$basalamUnitId = (int) $mcOrder['units'][0]['id'];
$exchRes = $opsSvc->processMultiChannelReturnOrExchange([
    'unit_id' => $basalamUnitId,
    'action_type' => 'EXCHANGE',
    'condition' => 'SALABLE',
    'exchange_sku' => 'SKU-A-42',
    'actor_id' => 7,
]);
assertEquals('SKU-A-42', $exchRes['unit']['shipped_sku'], 'Basalam order exchanged to SKU-A-42');

// 8. Test Pezhvak 14% Settlement & Reversal
$db->exec("INSERT INTO oms_snapp_order_items (id, vendor_id, order_number, external_item_id, vendor_product_info_id, ordered_sku, item_origin, shipping_type, normal_kind, pop_enabled, qty, unit_price)
    VALUES (106, 1, '1259', '1259-1', 'VPI003', 'SKU-W2-PEZH', 'WAREHOUSE', 'EXPRESS', 'NONE', 0, 1, 1200000),
           (107, 1, '1260', '1260-1', 'VPI003', 'SKU-W2-PEZH', 'WAREHOUSE', 'EXPRESS', 'NONE', 0, 1, 1200000)");
$db->exec("INSERT INTO oms_units (channel, channel_code, vendor_id, order_number, order_item_id, ordered_sku, current_location_id, state)
    VALUES ('SNAPP', 'SNAPP', 1, '1259', 106, 'SKU-W2-PEZH', 3, 'RESERVED')");
$pezhUnit1 = (int) $db->lastInsertId();
$db->exec("INSERT INTO oms_units (channel, channel_code, vendor_id, order_number, order_item_id, ordered_sku, current_location_id, state)
    VALUES ('SNAPP', 'SNAPP', 1, '1260', 107, 'SKU-W2-PEZH', 3, 'RESERVED')");
$pezhUnit2 = (int) $db->lastInsertId();

$opsSvc->expressScanBox(['unit_id' => $pezhUnit1, 'allow_no_barcode' => true, 'actor_id' => 7]);
$opsSvc->expressScanBox(['unit_id' => $pezhUnit2, 'allow_no_barcode' => true, 'actor_id' => 7]);

$pezhDash = $pezhSvc->getDashboard(['status' => 'OPEN']);
assertEquals(2, $pezhDash['summary']['open_count'], '2 W2 consignment picks created 2 OPEN Pezhvak payables');
$openIds = array_column($pezhDash['items'], 'id');

$settleRes = $pezhSvc->settlePayables([(int) $openIds[0]], ['actor_id' => 1], ['settlement_ref' => 'PEZH-TEST-1']);
assertEquals(1, $settleRes['settled_count'], 'Settled 1 Pezhvak payable');

$revRes = $pezhSvc->reversePayableByAgreement((int) $openIds[1], ['actor_id' => 1], ['is_manager' => true, 'refund_fee' => true]);
assertEquals('REVERSED_BY_AGREEMENT', $revRes['payable']['status'], 'Reversed 2nd Pezhvak payable by agreement');
assertEquals(1, (int) $revRes['payable']['return_fee_refunded'], 'Return fee refunded marked 1');

// 9. Verify ZERO test pollution in live dafeir_server
$liveAfter = [
    'batches' => (int) $rootPdo->query("SELECT COUNT(*) FROM dafeir_server.oms_berelian_batches")->fetchColumn(),
    'alerts' => (int) $rootPdo->query("SELECT COUNT(*) FROM dafeir_server.oms_berelian_edit_alerts")->fetchColumn(),
    'manual_orders' => (int) $rootPdo->query("SELECT COUNT(*) FROM dafeir_server.oms_manual_orders")->fetchColumn(),
];
assertEquals($liveBefore, $liveAfter, 'Zero rows polluted in live dafeir_server');

$rootPdo->exec("DROP DATABASE IF EXISTS `{$testDbName}`");

echo "\nSUMMARY: Passed={$passed}, Failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
