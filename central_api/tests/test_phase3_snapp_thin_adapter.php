<?php
/**
 * Phase 3 Automated Live MariaDB 10.4 Integration Verification Suite.
 *
 * Uses an isolated `pachin_oms_phase3_test` database cloned schema-only from `dafeir_server`
 * and drops it on exit, guaranteeing zero pollution of `dafeir_server` or `dafeir_siteasli`.
 *
 * Verifies all 8 mandatory Phase 3 scenarios end-to-end across central_api OMS services
 * and the woo-snappshop-connector Thin Channel Adapter (WSC_OMS_Client).
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../api/mig_011_oms_core_schema.php';
require_once __DIR__ . '/../api/mig_012_oms_phase3_sync.php';
require_once __DIR__ . '/../services/AtpCalculator.php';
require_once __DIR__ . '/../services/oms/OmsExceptions.php';
require_once __DIR__ . '/../services/oms/OmsDb.php';
require_once __DIR__ . '/../services/oms/OmsLocationService.php';
require_once __DIR__ . '/../services/oms/LedgerService.php';
require_once __DIR__ . '/../services/oms/OutboxService.php';
require_once __DIR__ . '/../services/oms/AllocationService.php';
require_once __DIR__ . '/../services/oms/UnitLifecycleService.php';
require_once __DIR__ . '/../services/oms/SnappInboxService.php';
require_once __DIR__ . '/../services/oms/SnappEventProcessorService.php';

if (!class_exists('WP_Error')) {
    class WP_Error {
        private string $code;
        private string $message;
        private $data;
        public function __construct($code = '', $message = '', $data = '') {
            $this->code = (string) $code;
            $this->message = (string) $message;
            $this->data = $data;
        }
        public function get_error_code() { return $this->code; }
        public function get_error_message() { return $this->message; }
        public function get_error_data() { return $this->data; }
    }
}
if (!function_exists('is_wp_error')) {
    function is_wp_error($thing): bool { return $thing instanceof WP_Error; }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode($data, $options = 0, $depth = 512) {
        return json_encode($data, $options | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, $depth);
    }
}

$wscInc = __DIR__ . '/../../wp-content/plugins/woo-snappshop-connector/includes';
require_once $wscInc . '/class-wsc-stock-policy.php';
require_once $wscInc . '/class-wsc-oms-client.php';
require_once $wscInc . '/class-wsc-webhook-controller.php';

const TEST_DB_NAME_P3 = 'pachin_oms_phase3_test';

function createPhase3Pdo(string $dbName = TEST_DB_NAME_P3): PDO
{
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . $dbName . ';charset=utf8mb4';
    return new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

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

echo "=== Phase 3 Thin Adapter & Bidirectional Sync Live MariaDB Suite ===\n\n";

$rootPdo = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$version = (string) $rootPdo->query('SELECT VERSION()')->fetchColumn();
echo "Connected Server: {$version}\n";

$rootPdo->exec("DROP DATABASE IF EXISTS `" . TEST_DB_NAME_P3 . "`");
$rootPdo->exec("CREATE DATABASE `" . TEST_DB_NAME_P3 . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");

$testPdo = createPhase3Pdo(TEST_DB_NAME_P3);
$lockPdo = createPhase3Pdo(TEST_DB_NAME_P3);
$livePdo = createPhase3Pdo(DB_NAME);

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
        ['P3-SHOE-41', '41', 500000.00],
        ['P3-SHOE-42', '42', 520000.00],
        ['P3-SHOE-43', '43', 550000.00],
        ['P3-LWW-41', '41', 450000.00],
        ['P3-MV-41', '41', 480000.00],
    ];
    $pvIns = $testPdo->prepare(
        "INSERT INTO product_variants (sku, product_id, color_id, size, full_name, purchase_price, base_selling_price)
         VALUES (:sku, 1, 1, :sz, :fname, :pprice, :sprice)"
    );
    foreach ($testSkus as [$sku, $sz, $cost]) {
        $pvIns->execute([
            ':sku' => $sku,
            ':sz' => $sz,
            ':fname' => "Phase3 Shoe {$sku}",
            ':pprice' => $cost,
            ':sprice' => $cost * 2,
        ]);
    }

    $locSvc    = new OmsLocationService($testPdo);
    $ledger    = new LedgerService($testPdo);
    $alloc     = new AllocationService($testPdo);
    $lifecycle = new UnitLifecycleService($testPdo);
    $inbox     = new SnappInboxService($testPdo);
    $outbox    = new OutboxService($testPdo);
    $processor = new SnappEventProcessorService($testPdo);

    $w1 = $locSvc->getByCode('W1');
    $w2 = $locSvc->getByCode('W2');

    // In-process HTTP bridge routing WSC_OMS_Client calls straight to central_api services on $testPdo
    $inProcessTransport = static function (string $method, string $url, array $headers, ?string $rawBody) use ($testPdo, $inbox, $outbox, $processor, $alloc): array {
        $parsed = parse_url($url);
        $path = (string) ($parsed['path'] ?? '');
        parse_str((string) ($parsed['query'] ?? ''), $query);
        $body = ($rawBody !== null && $rawBody !== '') ? (json_decode($rawBody, true) ?: []) : [];

        try {
            $res = [];
            if ($method === 'POST' && str_ends_with($path, '/snapp/events')) {
                $res = isset($body['events']) ? $processor->ingestAndProcessBatch($body['events']) : $processor->ingestAndProcessEvent($body);
            } elseif ($method === 'POST' && str_ends_with($path, '/snapp/order-details')) {
                $res = $processor->processOrderDetails($body);
            } elseif ($method === 'POST' && str_ends_with($path, '/snapp/vpi-map/sync')) {
                $res = $inbox->bulkSyncVpiMap($body['mappings'] ?? $body);
            } elseif ($method === 'GET' && str_ends_with($path, '/dead-letter')) {
                $res = ['items' => $inbox->listDeadLetters(isset($query['vendor_id']) ? (int) $query['vendor_id'] : null, (int) ($query['limit'] ?? 50))];
            } elseif ($method === 'POST' && preg_match('#/dead-letter/(\d+)/replay$#', $path, $m)) {
                $res = $processor->replayDeadLetter((int) $m[1]);
            } elseif ($method === 'GET' && str_ends_with($path, '/push-queue')) {
                $res = [
                    'target' => strtoupper((string) ($query['target'] ?? 'SNAPP')),
                    'items' => $outbox->getDispatchablePushQueue(
                        strtoupper((string) ($query['target'] ?? 'SNAPP')),
                        (int) ($query['limit'] ?? 50),
                        isset($query['vendor_id']) ? (int) $query['vendor_id'] : null
                    ),
                ];
            } elseif ($method === 'POST' && str_ends_with($path, '/push-queue/ack')) {
                $action = strtolower((string) ($body['action'] ?? 'ack'));
                $oid = (int) ($body['outbox_id'] ?? 0);
                if ($action === 'claim') {
                    $res = $outbox->validateOrSkipStale($oid);
                } else {
                    $res = ['item' => $outbox->markResult($oid, strtoupper((string) $body['status']), $body['last_error'] ?? null, isset($body['accepted_stock']) ? (int) $body['accepted_stock'] : null)];
                }
            } elseif ($method === 'POST' && str_ends_with($path, '/reserve.php')) {
                $res = $alloc->reserveForOrderItem(null, (string) $body['sku'], (int) $body['qty'], (string) $body['channel'], null, (string) $body['order_number'], 'CONFIRMED', (string) $body['idempotency_key']);
            } else {
                return ['code' => 404, 'body' => json_encode(['success' => false, 'message' => "Route not mocked: {$method} {$path}"])];
            }
            return ['code' => 200, 'body' => json_encode(array_merge(['success' => true], $res), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
        } catch (OmsDomainException $e) {
            return ['code' => $e->getHttpStatus(), 'body' => json_encode(['success' => false, 'error_code' => $e->getErrorCode(), 'message' => $e->getMessage()])];
        }
    };

    $snappSpyCalls = [];
    $mockApiResolver = static function (int $vendorId) use (&$snappSpyCalls) {
        return new class($vendorId, $snappSpyCalls) {
            private int $vendorId;
            private array $spy;
            public function __construct(int $vendorId, array &$spy) {
                $this->vendorId = $vendorId;
                $this->spy = &$spy;
            }
            public function patch_products_stock_only(array $items): array {
                $respData = [];
                foreach ($items as $it) {
                    $idKey = (string) ($it['id'] ?? ($it['vendor_product_info_id'] ?? ''));
                    $this->spy[] = [
                        'vendor_id' => $this->vendorId,
                        'id' => $idKey,
                        'stock' => (int) $it['stock'],
                    ];
                    $respData[] = [
                        'id' => $idKey,
                        'status' => true,
                        'stock' => (int) $it['stock'],
                        'messages' => [],
                    ];
                }
                return ['status' => true, 'data' => $respData];
            }
        };
    };

    $lockProvider = static function (string $action, string $lockName, int $timeout) use ($lockPdo): bool {
        if ($action === 'acquire') {
            $st = $lockPdo->prepare('SELECT GET_LOCK(:k, :t)');
            $st->execute([':k' => $lockName, ':t' => $timeout]);
            $ok = ((int) $st->fetchColumn()) === 1;
            $st->closeCursor();
            return $ok;
        }
        $st = $lockPdo->prepare('SELECT RELEASE_LOCK(:k)');
        $st->execute([':k' => $lockName]);
        $st->fetchColumn();
        $st->closeCursor();
        return true;
    };

    $wscClient = new WSC_OMS_Client('http://localhost/central_api/api/oms', 'test-key', $inProcessTransport, $mockApiResolver, $lockProvider);

    // Sync initial VPI mappings via WSC_OMS_Client -> /snapp/vpi-map/sync
    $syncMapRes = $wscClient->sync_vpi_map([
        ['vendor_id' => 1, 'vendor_product_info_id' => 'Vpi41A', 'snapp_inventory_product_id' => 'Inv41A', 'local_sku' => 'P3-SHOE-41', 'last_api_stock' => 2, 'last_api_warehouse_stock' => 0, 'is_active' => 1],
        ['vendor_id' => 1, 'vendor_product_info_id' => 'Vpi42A', 'snapp_inventory_product_id' => 'Inv42A', 'local_sku' => 'P3-SHOE-42', 'last_api_stock' => 2, 'last_api_warehouse_stock' => 0, 'is_active' => 1],
        ['vendor_id' => 1, 'vendor_product_info_id' => 'Vpi43A', 'snapp_inventory_product_id' => 'Inv43A', 'local_sku' => 'P3-SHOE-43', 'last_api_stock' => 2, 'last_api_warehouse_stock' => 2, 'is_active' => 1],
        ['vendor_id' => 1, 'vendor_product_info_id' => 'VpiLww1', 'snapp_inventory_product_id' => 'InvLww1', 'local_sku' => 'P3-LWW-41', 'last_api_stock' => 2, 'last_api_warehouse_stock' => 0, 'is_active' => 1],
        ['vendor_id' => 1, 'vendor_product_info_id' => 'VpiMv1', 'snapp_inventory_product_id' => 'InvMv1', 'local_sku' => 'P3-MV-41', 'last_api_stock' => 2, 'last_api_warehouse_stock' => 0, 'is_active' => 1],
        ['vendor_id' => 2, 'vendor_product_info_id' => 'VpiMv2', 'snapp_inventory_product_id' => 'InvMv2', 'local_sku' => 'P3-MV-41', 'last_api_stock' => 2, 'last_api_warehouse_stock' => 0, 'is_active' => 1],
    ]);
    assertSameVal(6, (int) ($syncMapRes['synced_count'] ?? 0), 'Setup: bulk VPI map sync upserted 6 HashID mappings');

    // =========================================================================
    // TEST 1: Duplicate NEW_ORDER with identical (vendor_id, event_id)
    // =========================================================================
    echo "\n--- Test 1: Duplicate NEW_ORDER Idempotency ---\n";
    $ledger->move('P3-SHOE-41', null, $w1['id'], 2, 'INITIAL_OPENING', 'p3:t1:open');
    $dupEvent = [
        'vendor_id' => 1,
        'event_id' => 'evt-dup-1001',
        'event_type' => 'NEW_ORDER',
        'order_number' => 'ORD-P3-1001',
        'occurred_at' => '2026-12-11T10:00:00+03:30',
        'payload' => [
            'item_origin' => 'VENDOR',
            'delivery_type' => 'EXPRESS',
            'items' => [[
                'vendor_product_info_id' => 'Vpi41A',
                'sku' => null,
                'deliverable_quantity' => 1,
                'final_price' => 1200000,
            ]],
        ],
    ];
    $ev1Res = $wscClient->ingest_snapp_events([$dupEvent]);
    $ev2Res = $wscClient->ingest_snapp_events([$dupEvent]);
    assertSameVal('PROCESSED', $ev1Res['status'] ?? null, 'Test 1a: First NEW_ORDER processed cleanly');
    assertSameVal('IGNORED_DUPLICATE', $ev2Res['status'] ?? null, 'Test 1b: Duplicate NEW_ORDER returns IGNORED_DUPLICATE');
    $resCnt1 = (int) $testPdo->query("SELECT COALESCE(SUM(qty),0) FROM oms_reservations WHERE order_number='ORD-P3-1001' AND status='ACTIVE'")->fetchColumn();
    assertSameVal(1, $resCnt1, 'Test 1c: Strictly 1 unit reserved across duplicate deliveries');
    assertSameVal(1, $outbox->calculateSkuAtp('P3-SHOE-41')['online_atp'], 'Test 1d: online_atp decremented strictly once (2 -> 1)');

    // Deterministic event_id hash when Snapp omits event_id
    $noIdEvt = [
        'vendor_id' => 1,
        'event_type' => 'CHANGE_STATUS',
        'order_number' => 'ORD-P3-1001',
        'occurred_at' => '2026-12-11T10:01:00+03:30',
        'payload' => ['new_status' => 'APPROVED'],
    ];
    $det1 = $wscClient->ingest_snapp_events([$noIdEvt]);
    $det2 = $wscClient->ingest_snapp_events([$noIdEvt]);
    assertSameVal('PROCESSED', $det1['status'] ?? null, 'Test 1e: Event without event_id accepted with deterministic hash');
    assertSameVal('IGNORED_DUPLICATE', $det2['status'] ?? null, 'Test 1f: Repeated event without event_id deduplicated cleanly');

    // =========================================================================
    // TEST 2: Out-of-order CANCELLATION before NEW_ORDER (Tombstone Guard)
    // =========================================================================
    echo "\n--- Test 2: Out-of-Order CANCELLATION Tombstone Guard ---\n";
    $atpBeforeT2 = $outbox->calculateSkuAtp('P3-SHOE-41')['online_atp'];
    $oooCancel = $wscClient->ingest_snapp_events([[
        'vendor_id' => 1,
        'event_id' => 'evt-ooo-cancel-2',
        'event_type' => 'CANCELLATION',
        'order_number' => 'ORD-P3-OOO-2',
        'occurred_at' => '2026-12-11T10:05:00+03:30',
        'payload' => [
            'items' => [[
                'external_item_id' => 'EXT-OOO-2',
                'vendor_product_info_id' => 'Vpi41A',
                'sku' => null,
                'canceled_quantity' => 1,
            ]],
        ],
    ]]);
    assertSameVal('PROCESSED', $oooCancel['status'] ?? null, 'Test 2a: Early CANCELLATION processed as Tombstone');
    $tombState = (string) $testPdo->query("SELECT state FROM oms_units WHERE order_number='ORD-P3-OOO-2' LIMIT 1")->fetchColumn();
    assertSameVal('CANCELLED_PRE_PICK', $tombState, 'Test 2b: Tombstone unit persisted directly in CANCELLED_PRE_PICK');

    $delayedNew = $wscClient->ingest_snapp_events([[
        'vendor_id' => 1,
        'event_id' => 'evt-ooo-new-2',
        'event_type' => 'NEW_ORDER',
        'order_number' => 'ORD-P3-OOO-2',
        'occurred_at' => '2026-12-11T10:04:00+03:30',
        'payload' => [
            'item_origin' => 'VENDOR',
            'delivery_type' => 'EXPRESS',
            'items' => [[
                'external_item_id' => 'EXT-OOO-2',
                'vendor_product_info_id' => 'Vpi41A',
                'sku' => null,
                'deliverable_quantity' => 1,
            ]],
        ],
    ]]);
    assertSameVal('PROCESSED', $delayedNew['status'] ?? null, 'Test 2c: Delayed NEW_ORDER processed safely');
    assertTrue(!empty($delayedNew['items'][0]['tombstone_blocked']), 'Test 2d: Delayed NEW_ORDER saw tombstone and blocked reservation');
    $oooResCnt = (int) $testPdo->query("SELECT COUNT(*) FROM oms_reservations WHERE order_number='ORD-P3-OOO-2'")->fetchColumn();
    assertSameVal(0, $oooResCnt, 'Test 2e: Zero oms_reservations created for tombstoned order');
    assertSameVal($atpBeforeT2, $outbox->calculateSkuAtp('P3-SHOE-41')['online_atp'], 'Test 2f: online_atp untouched by delayed NEW_ORDER');

    // =========================================================================
    // TEST 3: sku=null Resolution + Dead-Letter Queue + Replay
    // =========================================================================
    echo "\n--- Test 3: sku=null Resolution, Dead-Letter & Replay ---\n";
    $ledger->move('P3-SHOE-42', null, $w1['id'], 2, 'INITIAL_OPENING', 'p3:t3:open');
    $dlqEvent = $wscClient->ingest_snapp_events([[
        'vendor_id' => 1,
        'event_id' => 'evt-dlq-3001',
        'event_type' => 'NEW_ORDER',
        'order_number' => 'ORD-P3-DLQ-3',
        'occurred_at' => '2026-12-11T10:10:00+03:30',
        'payload' => [
            'item_origin' => 'VENDOR',
            'delivery_type' => 'EXPRESS',
            'items' => [[
                'vendor_product_info_id' => 'VpiUnmapped99',
                'sku' => 'P3-SHOE-41', // Deliberately misleading sku; MUST NOT trust sku alone!
                'deliverable_quantity' => 1,
            ]],
        ],
    ]]);
    assertSameVal('DEAD_LETTER', $dlqEvent['status'] ?? null, 'Test 3a: Unmapped VPI quarantined as DEAD_LETTER (ignores raw sku field)');
    $dlqList = $inbox->listDeadLetters(1, 20);
    assertSameVal(1, count($dlqList), 'Test 3b: Dead-letter queue exposes quarantined event');
    $dlqId = (int) $dlqList[0]['id'];
    $dlqResCnt = (int) $testPdo->query("SELECT COUNT(*) FROM oms_reservations WHERE order_number='ORD-P3-DLQ-3'")->fetchColumn();
    assertSameVal(0, $dlqResCnt, 'Test 3c: Zero reservation created while in DEAD_LETTER');

    // Operator maps VPI -> P3-SHOE-42 and replays
    $wscClient->sync_vpi_map([[
        'vendor_id' => 1,
        'vendor_product_info_id' => 'VpiUnmapped99',
        'snapp_inventory_product_id' => 'InvUnmapped99',
        'local_sku' => 'P3-SHOE-42',
    ]]);
    $replayRes = $processor->replayDeadLetter($dlqId);
    assertSameVal('PROCESSED', $replayRes['status'] ?? null, 'Test 3d: /dead-letter/{id}/replay succeeded cleanly after VPI mapping');
    $dlqListAfter = $inbox->listDeadLetters(1, 20);
    assertSameVal(0, count($dlqListAfter), 'Test 3e: Dead-letter queue drained after replay');
    assertSameVal(1, $outbox->calculateSkuAtp('P3-SHOE-42')['online_atp'], 'Test 3f: Mapped SKU P3-SHOE-42 reserved cleanly (2 -> 1)');

    // =========================================================================
    // TEST 4: item_origin=UNKNOWN -> TENTATIVE_PENDING_ORIGIN -> order-details WAREHOUSE FIFO
    // =========================================================================
    echo "\n--- Test 4: item_origin=UNKNOWN Tentative -> WAREHOUSE FBS FIFO ---\n";
    $ledger->move('P3-SHOE-43', null, $w1['id'], 2, 'INITIAL_OPENING', 'p3:t4:open:w1');
    $vendorLocs1 = $locSvc->ensureVendorLocations(1);
    $fbsLocId = $vendorLocs1['SNAPP_FBS']['id'];
    $ledger->move('P3-SHOE-43', null, $fbsLocId, 2, 'FBS_CONFIRMED', 'p3:t4:open:fbs');
    $testPdo->prepare(
        "INSERT INTO oms_units (channel, vendor_id, order_number, ordered_sku, shipped_sku, source_location_id, current_location_id, state, condition_status, fbs_entered_at)
         VALUES
         ('SNAPP', 1, 'FBS-P3-OLD', 'P3-SHOE-43', 'P3-SHOE-43', :f1, :f2, 'AT_FBS', 'SALABLE', '2026-11-01 09:00:00'),
         ('SNAPP', 1, 'FBS-P3-NEW', 'P3-SHOE-43', 'P3-SHOE-43', :f3, :f4, 'AT_FBS', 'SALABLE', '2026-12-01 09:00:00')"
    )->execute([':f1' => $fbsLocId, ':f2' => $fbsLocId, ':f3' => $fbsLocId, ':f4' => $fbsLocId]);
    $oldFbsId = (int) $testPdo->query("SELECT id FROM oms_units WHERE order_number='FBS-P3-OLD'")->fetchColumn();

    $unkOrder = $wscClient->ingest_snapp_events([[
        'vendor_id' => 1,
        'event_id' => 'evt-unk-4001',
        'event_type' => 'NEW_ORDER',
        'order_number' => 'ORD-P3-UNK-4',
        'occurred_at' => '2026-12-11T10:20:00+03:30',
        'payload' => [
            'item_origin' => 'UNKNOWN',
            'delivery_type' => 'NORMAL',
            'items' => [[
                'external_item_id' => 'EXT-UNK-4',
                'vendor_product_info_id' => 'Vpi43A',
                'sku' => null,
                'deliverable_quantity' => 1,
            ]],
        ],
    ]]);
    assertSameVal('PROCESSED', $unkOrder['status'] ?? null, 'Test 4a: UNKNOWN item_origin NEW_ORDER processed');
    $resKind4 = (string) $testPdo->query("SELECT reservation_kind FROM oms_reservations WHERE order_number='ORD-P3-UNK-4' AND status='ACTIVE' LIMIT 1")->fetchColumn();
    assertSameVal('TENTATIVE_PENDING_ORIGIN', $resKind4, 'Test 4b: Created TENTATIVE_PENDING_ORIGIN reservation');
    assertSameVal(1, $outbox->calculateSkuAtp('P3-SHOE-43')['online_atp'], 'Test 4c: online_atp temporarily reduced (2 -> 1) to prevent oversell');

    $detailsRes = $wscClient->send_order_details([
        'vendor_id' => 1,
        'order_number' => 'ORD-P3-UNK-4',
        'item_origin' => 'WAREHOUSE',
        'delivery_type' => 'NORMAL',
    ]);
    assertSameVal('PROCESSED', $detailsRes['status'] ?? null, 'Test 4d: order-details WAREHOUSE processed');
    $activeAfterDetails = (int) $testPdo->query("SELECT COUNT(*) FROM oms_reservations WHERE order_number='ORD-P3-UNK-4' AND status='ACTIVE'")->fetchColumn();
    assertSameVal(0, $activeAfterDetails, 'Test 4e: Tentative shop reservation released (0 ACTIVE)');
    assertSameVal(2, $outbox->calculateSkuAtp('P3-SHOE-43')['online_atp'], 'Test 4f: W1 online_atp restored to 2 after WAREHOUSE resolution');
    assertSameVal(2, $ledger->getBalance('P3-SHOE-43', $w1['id'])['on_hand'], 'Test 4g: W1 physical stock untouched at 2');
    assertSameVal('DELIVERED', $lifecycle->getUnit($oldFbsId)['state'], 'Test 4h: Oldest AT_FBS unit consumed FIFO (DELIVERED)');
    assertSameVal(1, $ledger->getBalance('P3-SHOE-43', $fbsLocId)['on_hand'], 'Test 4i: SNAPP_FBS balance decremented from 2 to 1');

    // Sibling branch: UNKNOWN -> VENDOR promotion
    $unkVendorOrder = $wscClient->ingest_snapp_events([[
        'vendor_id' => 1,
        'event_id' => 'evt-unk-4002',
        'event_type' => 'NEW_ORDER',
        'order_number' => 'ORD-P3-UNK-4B',
        'payload' => [
            'item_origin' => 'UNKNOWN',
            'items' => [['external_item_id' => 'EXT-UNK-4B', 'vendor_product_info_id' => 'Vpi43A', 'sku' => null, 'deliverable_quantity' => 1]],
        ],
    ]]);
    $wscClient->send_order_details([
        'vendor_id' => 1,
        'order_number' => 'ORD-P3-UNK-4B',
        'item_origin' => 'VENDOR',
        'delivery_type' => 'EXPRESS',
    ]);
    $promotedKind = (string) $testPdo->query("SELECT reservation_kind FROM oms_reservations WHERE order_number='ORD-P3-UNK-4B' AND status='ACTIVE' LIMIT 1")->fetchColumn();
    assertSameVal('CONFIRMED', $promotedKind, 'Test 4j: UNKNOWN -> order-details VENDOR promoted TENTATIVE_PENDING_ORIGIN to CONFIRMED');

    // =========================================================================
    // TEST 5: Versioned Last-Write-Wins (v1=2 vs v2=0) & GET_LOCK Serialization
    // =========================================================================
    echo "\n--- Test 5: Versioned Last-Write-Wins & GET_LOCK Serialization ---\n";
    // Drain earlier outbox noise first so spy tracks Test 5 cleanly
    $testPdo->exec("UPDATE oms_integration_outbox SET status='SENT' WHERE status IN ('PENDING','FAILED')");
    $snappSpyCalls = [];

    $ledger->move('P3-LWW-41', null, $w1['id'], 2, 'INITIAL_OPENING', 'p3:t5:open'); // creates v1 desired_stock=2
    $v1Row = $testPdo->query("SELECT id, stock_version, payload FROM oms_integration_outbox WHERE aggregate_key='v1:VpiLww1' ORDER BY id DESC LIMIT 1")->fetch();
    $v1Id = (int) $v1Row['id'];
    $v1Ver = (int) $v1Row['stock_version'];

    // Reserve all 2 units -> creates v2 desired_stock=0 (automatically marks v1 SKIPPED_STALE)
    $alloc->reserveForOrderItem(null, 'P3-LWW-41', 2, 'SNAPP', 1, 'ORD-LWW-5', 'CONFIRMED', 'p3:t5:res');
    $v2Row = $testPdo->query("SELECT id, stock_version FROM oms_integration_outbox WHERE aggregate_key='v1:VpiLww1' AND status='PENDING' ORDER BY id DESC LIMIT 1")->fetch();
    $v2Id = (int) $v2Row['id'];
    $v2Ver = (int) $v2Row['stock_version'];
    assertTrue($v2Ver > $v1Ver, 'Test 5a: v2 stock_version > v1 stock_version');

    // Simulate a delayed retry worker re-queuing v1 as PENDING/FAILED and attempting dispatch after v2 exists
    $testPdo->prepare("UPDATE oms_integration_outbox SET status='PENDING' WHERE id = :id")->execute([':id' => $v1Id]);

    // Dispatch via WSC_OMS_Client (which calls GET_LOCK + /push-queue/ack claim + PATCH + ack)
    $dispatchLww = $wscClient->dispatch_snapp_push_queue(50, false, 1);
    $v1StatusAfter = (string) $testPdo->query("SELECT status FROM oms_integration_outbox WHERE id = {$v1Id}")->fetchColumn();
    $v2StatusAfter = (string) $testPdo->query("SELECT status FROM oms_integration_outbox WHERE id = {$v2Id}")->fetchColumn();
    $pushRowLww = $testPdo->query("SELECT desired_stock, desired_version, last_pushed_version, last_remote_accepted_stock FROM oms_channel_stock_push WHERE vendor_id=1 AND vendor_product_info_id='VpiLww1'")->fetch();

    assertSameVal('SKIPPED_STALE', $v1StatusAfter, 'Test 5b: Outbox version=1 marked SKIPPED_STALE');
    assertSameVal('SENT', $v2StatusAfter, 'Test 5c: Outbox version=2 dispatched & marked SENT');
    $lwwSentStocks = array_values(array_map(fn($c) => $c['stock'], array_filter($snappSpyCalls, fn($c) => $c['id'] === 'InvLww1')));
    assertSameVal([0], $lwwSentStocks, 'Test 5d: Snapp API spy received ONLY stock=0 (NEVER received stale stock=2)');
    assertSameVal(0, (int) $pushRowLww['last_remote_accepted_stock'], 'Test 5e: last_remote_accepted_stock = 0');
    assertSameVal($v2Ver, (int) $pushRowLww['last_pushed_version'], 'Test 5f: last_pushed_version = v2');

    // Verify GET_LOCK contention on same (vendor_id, vpi) across separate MariaDB connections
    assertTrue($outbox->acquireChannelLock(1, 'VpiLww1', 1), 'Test 5g: Conn 1 acquired sync:1:VpiLww1');
    $stLock2 = $lockPdo->prepare("SELECT GET_LOCK('sync:1:VpiLww1', 0)");
    $stLock2->execute();
    assertSameVal(0, (int) $stLock2->fetchColumn(), 'Test 5h: Conn 2 blocked from concurrent sync:1:VpiLww1 while Conn 1 holds lock');
    $stLock2->closeCursor();
    $outbox->releaseChannelLock(1, 'VpiLww1');
    $stLock2->execute();
    assertSameVal(1, (int) $stLock2->fetchColumn(), 'Test 5i: Conn 2 acquires lock immediately after Conn 1 releases');
    $stLock2->closeCursor();
    $relLock2 = $lockPdo->query("SELECT RELEASE_LOCK('sync:1:VpiLww1')");
    $relLock2->fetchColumn();
    $relLock2->closeCursor();

    // =========================================================================
    // TEST 6: Multi-Vendor Shared Pool Race (vendor_id=1 -> HIGH push to vendor_id=2 + WOO)
    // =========================================================================
    echo "\n--- Test 6: Multi-Vendor Shared Pool HIGH-Priority Fast Push ---\n";
    // Enable last_unit_guard=1 on vendor 1 (non-primary) so online_atp=1 shows policy split: v1=0, v2=1, WOO=1
    $testPdo->exec("UPDATE oms_vendors SET last_unit_guard_enabled=1, last_unit_threshold=1 WHERE id=1");
    $ledger->move('P3-MV-41', null, $w1['id'], 2, 'INITIAL_OPENING', 'p3:t6:open');
    $testPdo->exec("UPDATE oms_integration_outbox SET status='SENT' WHERE status IN ('PENDING','FAILED')");
    $snappSpyCalls = [];

    $mvOrder = $wscClient->ingest_snapp_events([[
        'vendor_id' => 1,
        'event_id' => 'evt-mv-6001',
        'event_type' => 'NEW_ORDER',
        'order_number' => 'ORD-P3-MV-6',
        'occurred_at' => '2026-12-11T10:30:00+03:30',
        'payload' => [
            'item_origin' => 'VENDOR',
            'delivery_type' => 'EXPRESS',
            'items' => [['vendor_product_info_id' => 'VpiMv1', 'sku' => null, 'deliverable_quantity' => 1]],
        ],
    ]]);
    assertSameVal('PROCESSED', $mvOrder['status'] ?? null, 'Test 6a: NEW_ORDER on vendor_id=1 processed');

    $pendingMv = $testPdo->query(
        "SELECT target, priority, aggregate_key, payload
         FROM oms_integration_outbox
         WHERE status='PENDING' AND event_type='STOCK_SYNC'
         ORDER BY id ASC"
    )->fetchAll();
    $targetsFound = [];
    foreach ($pendingMv as $pm) {
        $targetsFound[$pm['aggregate_key']] = ['target' => $pm['target'], 'priority' => $pm['priority'], 'payload' => json_decode($pm['payload'], true)];
    }
    assertSameVal('HIGH', $targetsFound['v1:VpiMv1']['priority'] ?? null, 'Test 6b: vendor_id=1 push queued with priority=HIGH');
    assertSameVal('HIGH', $targetsFound['v2:VpiMv2']['priority'] ?? null, 'Test 6c: vendor_id=2 push queued immediately with priority=HIGH');
    assertSameVal('HIGH', $targetsFound['woo:P3-MV-41']['priority'] ?? null, 'Test 6d: WOO push queued immediately with priority=HIGH');
    assertSameVal(0, (int) ($targetsFound['v1:VpiMv1']['payload']['desired_stock'] ?? -1), 'Test 6e: vendor_id=1 desired_stock=0 (last_unit_guard)');
    assertSameVal(1, (int) ($targetsFound['v2:VpiMv2']['payload']['desired_stock'] ?? -1), 'Test 6f: vendor_id=2 desired_stock=1 (is_primary)');
    assertSameVal(1, (int) ($targetsFound['woo:P3-MV-41']['payload']['online_atp'] ?? -1), 'Test 6g: WOO online_atp=1');

    // Dispatch both SNAPP and WOO queues via WSC_OMS_Client
    $wooApplied = [];
    $wscClient->dispatch_snapp_push_queue(50, true);
    $wscClient->dispatch_woo_push_queue(50, function (string $sku, int $atp) use (&$wooApplied) {
        $wooApplied[$sku] = $atp;
        return true;
    });
    $v2PushSpy = array_values(array_filter($snappSpyCalls, fn($c) => $c['vendor_id'] === 2 && $c['id'] === 'InvMv2'));
    assertSameVal(1, count($v2PushSpy), 'Test 6h: vendor_id=2 PATCH dispatched immediately');
    assertSameVal(1, $v2PushSpy[0]['stock'], 'Test 6i: vendor_id=2 received stock=1');
    assertSameVal(1, $wooApplied['P3-MV-41'] ?? null, 'Test 6j: WooCommerce stock applier updated P3-MV-41 to 1');

    // WooCommerce storefront order reservation + cancellation sharing the exact same pool
    $wooRes = $alloc->reserveForOrderItem(null, 'P3-MV-41', 1, 'WOO', null, 'WC-9001', 'CONFIRMED', 'woo_order:9001:item:1');
    assertSameVal(0, $outbox->calculateSkuAtp('P3-MV-41')['online_atp'], 'Test 6k: Storefront WOO order reduced shared online_atp to 0');
    $wooCancel = $alloc->releaseOrderReservationsByOrderNumber('WOO', 'WC-9001', 'woo_cancel:9001', null, 'WP');
    assertSameVal(1, $wooCancel['released_qty'], 'Test 6l: Storefront WOO order cancellation released 1 unit');
    assertSameVal(1, $outbox->calculateSkuAtp('P3-MV-41')['online_atp'], 'Test 6m: Shared online_atp restored to 1 after WOO cancellation');

    // Official SnappShop Webhook Signature Verification (Test Vector from SnappShopSellerAPI v2.5.0)
    $vecSecret = 'whsec-test-secret';
    $vecTs = '1793169001';
    $vecBody = '{"version":1,"sent_at":"2026-10-28 10:00:01","events":[{"id":"0192f1c2-7a4e-7c3b-9a51-3f0d2b8e1a77","type":"NEW_ORDER","occurred_at":"2026-10-28T09:59:58+03:30","attempt":1,"data":{"order_package_id":42}}]}';
    $vecSig = 'v1=fbc509cc1d1552f873d90b2c1992b04815214e2c201e1dac8bf5a61bdf6c1e04';
    $expectedHmac = 'v1=' . hash_hmac('sha256', $vecTs . '.' . $vecBody, $vecSecret);
    assertSameVal($vecSig, $expectedHmac, 'Test 6n: SnappShop official webhook HMAC-SHA256 vector matches');
    $liveTs = (string) time();
    $liveSig = 'v1=' . hash_hmac('sha256', $liveTs . '.' . $vecBody, $vecSecret);
    assertTrue(WSC_Webhook_Controller::verify_snapp_signature($vecSecret, $liveTs, $liveSig, $vecBody, 300), 'Test 6o: WSC_Webhook_Controller accepts valid live signature');
    assertTrue(!WSC_Webhook_Controller::verify_snapp_signature($vecSecret, $liveTs, 'v1=bad', $vecBody, 300), 'Test 6p: WSC_Webhook_Controller rejects tampered signature');

    // =========================================================================
    // TEST 7: RETURN_CONFIRMED on substituted Express unit -> requires_urgent_fbs_recall=1, W1 untouched
    // =========================================================================
    echo "\n--- Test 7: RETURN_CONFIRMED on Substituted Express Unit ---\n";
    // Pick unit from ORD-P3-1001 (ordered P3-SHOE-41) substituting P3-SHOE-42
    $subUnitId = (int) $testPdo->query("SELECT id FROM oms_units WHERE order_number='ORD-P3-1001' LIMIT 1")->fetchColumn();
    $lifecycle->scanPickUnit([
        'unit_id' => $subUnitId,
        'scanned_sku' => 'P3-SHOE-42',
        'source_location_id' => $w1['id'],
        'substitution_type' => 'AGREED',
        'substitution_note' => 'Customer approved 42 for 41',
        'idempotency_key' => 'p3:t7:pick',
    ]);
    $lifecycle->handoverUnit(['unit_id' => $subUnitId, 'pop_verified' => true, 'idempotency_key' => 'p3:t7:ho']);

    $w1_41_before = $ledger->getBalance('P3-SHOE-41', $w1['id'])['on_hand'];
    $w1_42_before = $ledger->getBalance('P3-SHOE-42', $w1['id'])['on_hand'];

    $retConfEvt = $wscClient->ingest_snapp_events([[
        'vendor_id' => 1,
        'event_id' => 'evt-retconf-7001',
        'event_type' => 'RETURN_CONFIRMED',
        'order_number' => 'ORD-P3-1001',
        'occurred_at' => '2026-12-11T11:00:00+03:30',
        'payload' => [
            'items' => [['vendor_product_info_id' => 'Vpi41A', 'sku' => null, 'quantity' => 1]],
        ],
    ]]);
    assertSameVal('PROCESSED', $retConfEvt['status'] ?? null, 'Test 7a: RETURN_CONFIRMED event processed');
    $uAfterRet = $lifecycle->getUnit($subUnitId);
    assertSameVal('RETURNED_TO_SNAPP', $uAfterRet['state'], 'Test 7b: Unit transitioned to RETURNED_TO_SNAPP');
    assertSameVal(1, $uAfterRet['requires_urgent_fbs_recall'], 'Test 7c: requires_urgent_fbs_recall = 1');
    assertSameVal($w1_41_before, $ledger->getBalance('P3-SHOE-41', $w1['id'])['on_hand'], 'Test 7d: W1 on_hand for ordered SKU 41 NEVER incremented');
    assertSameVal($w1_42_before, $ledger->getBalance('P3-SHOE-42', $w1['id'])['on_hand'], 'Test 7e: W1 on_hand for shipped SKU 42 NEVER incremented');
    $recallAlertCnt = (int) $testPdo->query("SELECT COUNT(*) FROM oms_integration_outbox WHERE event_type='URGENT_FBS_RECALL_ALERT' AND aggregate_key='unit:{$subUnitId}'")->fetchColumn();
    assertSameVal(1, $recallAlertCnt, 'Test 7f: URGENT_FBS_RECALL_ALERT staged in outbox');

    // =========================================================================
    // TEST 8: EXPLAIN Index Usage Verification (No Full Table Scans)
    // =========================================================================
    echo "\n--- Test 8: EXPLAIN Index Usage Verification ---\n";
    // Seed 50 rows into oms_integration_outbox & oms_snapp_events_raw so optimizer evaluates non-trivial row counts
    for ($i = 1; $i <= 50; $i++) {
        $st = ($i % 5 === 0) ? 'PENDING' : (($i % 3 === 0) ? 'FAILED' : 'SENT');
        $pr = ($i % 2 === 0) ? 'HIGH' : 'NORMAL';
        $outbox->enqueue('SNAPP', 'STOCK_SYNC', "v1:Explain{$i}", ['i' => $i], "explain:out:{$i}", $i, $pr);
        if ($st !== 'PENDING') {
            $testPdo->prepare("UPDATE oms_integration_outbox SET status = :st WHERE idempotency_key = :k")->execute([':st' => $st, ':k' => "explain:out:{$i}"]);
        }
        $inbox->ingestRawEvent(1, "explain-evt-{$i}", 'CHANGE_STATUS', "ORD-EX-{$i}", ['new_status' => 'APPROVED']);
    }

    $explainOutbox = $testPdo->query(
        "EXPLAIN SELECT * FROM oms_integration_outbox
         WHERE target = 'SNAPP'
           AND status IN ('PENDING', 'FAILED')
           AND next_retry_at <= NOW()
         ORDER BY priority ASC, id ASC
         LIMIT 50"
    )->fetchAll();
    echo "EXPLAIN oms_integration_outbox polling query:\n";
    foreach ($explainOutbox as $row) {
        echo '  ' . json_encode($row, JSON_UNESCAPED_UNICODE) . "\n";
        assertTrue($row['type'] !== 'ALL' && !empty($row['key']), "Test 8a: Outbox polling uses index '{$row['key']}' (type={$row['type']}, never ALL)");
    }

    $explainRawLookup = $testPdo->query(
        "EXPLAIN SELECT * FROM oms_snapp_events_raw
         WHERE vendor_id = 1 AND event_id = 'explain-evt-10'
         LIMIT 1"
    )->fetchAll();
    echo "EXPLAIN oms_snapp_events_raw unique lookup:\n";
    foreach ($explainRawLookup as $row) {
        echo '  ' . json_encode($row, JSON_UNESCAPED_UNICODE) . "\n";
        assertTrue($row['type'] !== 'ALL' && !empty($row['key']), "Test 8b: Raw event lookup uses index '{$row['key']}' (type={$row['type']}, never ALL)");
    }

    $explainDlq = $testPdo->query(
        "EXPLAIN SELECT * FROM oms_snapp_events_raw
         WHERE status = 'DEAD_LETTER'
         ORDER BY received_at ASC
         LIMIT 50"
    )->fetchAll();
    echo "EXPLAIN oms_snapp_events_raw DLQ query:\n";
    foreach ($explainDlq as $row) {
        echo '  ' . json_encode($row, JSON_UNESCAPED_UNICODE) . "\n";
        assertTrue($row['type'] !== 'ALL' && !empty($row['key']), "Test 8c: DLQ lookup uses index '{$row['key']}' (type={$row['type']}, never ALL)");
    }

    // Verify ZERO pollution of production dafeir_server
    assertSameVal(0, (int) $livePdo->query("SELECT COUNT(*) FROM oms_snapp_events_raw")->fetchColumn(), 'Safety: dafeir_server.oms_snapp_events_raw has 0 polluted rows');
    assertSameVal(0, (int) $livePdo->query("SELECT COUNT(*) FROM oms_integration_outbox")->fetchColumn(), 'Safety: dafeir_server.oms_integration_outbox has 0 polluted rows');
    assertSameVal(0, (int) $livePdo->query("SELECT COUNT(*) FROM oms_reservations")->fetchColumn(), 'Safety: dafeir_server.oms_reservations has 0 polluted rows');

} finally {
    $rootPdo->exec("DROP DATABASE IF EXISTS `" . TEST_DB_NAME_P3 . "`");
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
