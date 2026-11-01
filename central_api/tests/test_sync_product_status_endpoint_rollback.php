<?php
/**
 * Safe HTTP integration test for Pachin aggregated-order status callback.
 *
 * Run from CLI with the Local Agent and any queue consumers stopped:
 *   php test_sync_product_status_endpoint_rollback.php
 *
 * The test creates one temporary aggregated manual order using OrderService with stock
 * adjustment intercepted, marks its one queue row SYNCING, POSTs a fake successful Agent
 * report to localhost/sync_product_status.php, verifies that only the matching order is
 * linked and only its exact queue row is deleted, then removes the temporary order/items.
 * It uses fake Brilian document identifiers and never connects to Brilian.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/InventoryService.php';
require_once __DIR__ . '/../services/OrderService.php';

final class PachinStatusEndpointTestInventoryService extends InventoryService
{
    private array $calls = [];

    public function __construct(PDO $db)
    {
        parent::__construct($db);
    }

    public function adjustStock(
        string $sku,
        int $warehouseId,
        int $delta,
        string $eventType,
        ?string $referenceId,
        bool $skipQueue = false,
        bool $skipWooCommerceSync = false
    ): bool {
        if (!$skipQueue) {
            throw new RuntimeException('Safety assertion failed: an individual accounting queue task would be produced.');
        }

        // Do not alter real inventory, movement logs, WooCommerce queue, or Telegram.
        $this->calls[] = compact('sku', 'warehouseId', 'delta', 'eventType', 'referenceId', 'skipQueue', 'skipWooCommerceSync');
        return true;
    }

    public function getCalls(): array
    {
        return $this->calls;
    }
}

function cb_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "[PASS] {$message}\n";
}

function cb_table_exists(PDO $db, string $table): bool
{
    $stmt = $db->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $stmt->execute([$table]);
    return (int)$stmt->fetchColumn() > 0;
}

function cb_column_exists(PDO $db, string $table, string $column): bool
{
    $stmt = $db->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $stmt->execute([$table, $column]);
    return (int)$stmt->fetchColumn() > 0;
}

function cb_cleanup(PDO $db, string $orderId, ?int $queueId, ?string $queueSku): void
{
    $db->beginTransaction();
    try {
        if ($queueId !== null && $queueId > 0) {
            $q = $db->prepare(
                "DELETE FROM product_sync_queue
                 WHERE id = :id AND sku = :sku
                   AND JSON_VALID(payload) = 1
                   AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.order_id')) = :order_id
                   AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.task_type')) = 'PENDING_ORDER_PROFORMA'"
            );
            $q->execute([':id' => $queueId, ':sku' => (string)$queueSku, ':order_id' => $orderId]);
        } else {
            $q = $db->prepare(
                "DELETE FROM product_sync_queue
                 WHERE JSON_VALID(payload) = 1
                   AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.order_id')) = :order_id
                   AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.task_type')) = 'PENDING_ORDER_PROFORMA'"
            );
            $q->execute([':order_id' => $orderId]);
        }

        $items = $db->prepare('DELETE FROM order_items WHERE order_id = :id');
        $items->execute([':id' => $orderId]);
        $order = $db->prepare('DELETE FROM orders WHERE id = :id');
        $order->execute([':id' => $orderId]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

$db = null;
$orderId = '';
$queueId = null;
$queueSku = null;
$passed = false;

try {
    $host = strtolower(trim((string)DB_HOST));
    cb_check(in_array($host, ['localhost', '127.0.0.1', '::1'], true), 'Configured database host is local.');
    cb_check(defined('LOCAL_AGENT_API_KEY') && trim((string)LOCAL_AGENT_API_KEY) !== '', 'Local Agent API key is configured.');

    $db = (new Database())->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $actualDb = (string)$db->query('SELECT DATABASE()')->fetchColumn();
    cb_check($actualDb === (string)DB_NAME, 'Connected database matches central Pachin configuration.');
    echo "Database: {$actualDb}\n";

    $callbackPath = __DIR__ . '/../api/sync_product_status.php';
    cb_check(is_file($callbackPath), 'Status callback API file exists.');
    $callbackSource = (string)file_get_contents($callbackPath);
    foreach (['accounting_document_code', 'accounting_document_number', 'deleteItem($queueId)', "'khoroj_order'"] as $needle) {
        cb_check(str_contains($callbackSource, $needle), 'Callback source contains: ' . $needle);
    }

    foreach (['orders', 'order_items', 'product_variants', 'products', 'brands', 'models', 'warehouses', 'product_sync_queue'] as $table) {
        cb_check(cb_table_exists($db, $table), "Required table exists: {$table}");
    }
    foreach (['accounting_document_code', 'accounting_document_number', 'accounting_document_type'] as $column) {
        cb_check(cb_column_exists($db, 'orders', $column), "Migration column exists: orders.{$column}");
    }

    $pendingAgg = (int)$db->query("SELECT COUNT(*) FROM product_sync_queue WHERE status = 'PENDING_ORDER_PROFORMA'")->fetchColumn();
    cb_check($pendingAgg === 0, 'No pre-existing aggregated task could be mistaken for this test.');

    $candidateSql = "SELECT pv.sku,
                            CAST(pv.ItemCode AS UNSIGNED) AS item_code,
                            CAST(pv.default_accounting_warehouse_id AS UNSIGNED) AS warehouse_id,
                            pv.full_name
                     FROM product_variants pv
                     INNER JOIN products p ON p.id = pv.product_id
                     INNER JOIN brands b ON b.id = p.brand_id
                     INNER JOIN models m ON m.id = p.model_id
                     INNER JOIN warehouses w ON w.id = pv.default_accounting_warehouse_id
                                             AND w.is_linked_to_accounting = 1
                     WHERE TRIM(COALESCE(pv.sku, '')) <> ''
                       AND pv.ItemCode IS NOT NULL
                       AND CAST(pv.ItemCode AS UNSIGNED) > 0
                       AND pv.default_accounting_warehouse_id IS NOT NULL
                       AND pv.default_accounting_warehouse_id > 0
                       AND NOT EXISTS (SELECT 1 FROM product_sync_queue q WHERE q.sku = pv.sku)
                     GROUP BY pv.sku, pv.ItemCode, pv.default_accounting_warehouse_id, pv.full_name
                     ORDER BY pv.sku ASC LIMIT 100";
    $candidates = $db->query($candidateSql)->fetchAll(PDO::FETCH_ASSOC);
    cb_check(count($candidates) >= 3, 'Three mapped SKUs with accounting-linked warehouses and no product-sync queue rows are available.');
    $products = array_slice($candidates, 0, 3);

    do {
        $baseId = 'PCB' . strtoupper(bin2hex(random_bytes(5)));
        $orderId = $baseId . '-P';
        $exists = $db->prepare('SELECT 1 FROM orders WHERE id = :id LIMIT 1');
        $exists->execute([':id' => $orderId]);
    } while ($exists->fetchColumn());

    $prices = [1371, 2482, 3593];
    $items = [];
    foreach ($products as $i => $p) {
        $items[] = [
            'sku' => (string)$p['sku'],
            'quantity' => 1,
            'price' => $prices[$i],
            'warehouse_id' => (int)$p['warehouse_id'],
        ];
    }

    echo "\nSAFETY NOTICE: this test creates one temporary order and one aggregated queue row.\n";
    echo "It intercepts stock changes, calls only the localhost status callback with fake Brilian IDs, and removes only its own records.\n";
    echo "Confirm the Local Agent and queue consumers are stopped.\n";
    echo "Type RUN-STATUS-CALLBACK-TEST to continue: ";
    if (trim((string)fgets(STDIN)) !== 'RUN-STATUS-CALLBACK-TEST') {
        echo "Cancelled. No test rows were created.\n";
        exit(0);
    }

    $orderService = new OrderService($db);
    $safeInventory = new PachinStatusEndpointTestInventoryService($db);
    $property = new ReflectionProperty(OrderService::class, 'inventoryService');
    $property->setAccessible(true);
    $property->setValue($orderService, $safeInventory);

    echo "\n=== Stage 1: Create temporary aggregate order and queue row ===\n";
    $create = $orderService->createManualOrder([
        'id' => $baseId,
        'description' => 'TEST ONLY - status callback HTTP test',
        'customer_name' => 'Pachin callback endpoint test',
        'accounting_mode' => 'aggregated_order_proforma',
        'items' => $items,
    ]);
    cb_check(!empty($create['success']), 'OrderService created a temporary test order.');
    cb_check(count($create['order_ids'] ?? []) === 1 && ($create['order_ids'][0] ?? '') === $orderId, 'OrderService created exactly the expected physical order.');
    cb_check(count($safeInventory->getCalls()) === 3, 'Stock adjustment was intercepted for all three lines.');

    $qFind = $db->prepare(
        "SELECT id, sku, payload, status FROM product_sync_queue
         WHERE JSON_VALID(payload) = 1
           AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.order_id')) = :order_id
           AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.task_type')) = 'PENDING_ORDER_PROFORMA'
         ORDER BY id DESC LIMIT 1"
    );
    $qFind->execute([':order_id' => $orderId]);
    $queue = $qFind->fetch(PDO::FETCH_ASSOC);
    cb_check((bool)$queue, 'One aggregated accounting row was queued for the test order.');
    $queueId = (int)$queue['id'];
    $queueSku = (string)$queue['sku'];
    cb_check($queue['status'] === 'PENDING_ORDER_PROFORMA', 'New queue row is in PENDING_ORDER_PROFORMA status.');

    // Emulate the pull endpoint having claimed this row. Agent execution itself is not run.
    $mark = $db->prepare("UPDATE product_sync_queue SET status = 'SYNCING', updated_at = CURRENT_TIMESTAMP WHERE id = :id AND status = 'PENDING_ORDER_PROFORMA'");
    $mark->execute([':id' => $queueId]);
    cb_check($mark->rowCount() === 1, 'Only the synthetic row was marked SYNCING before callback.');

    $fakeCode = random_int(910000000, 989999999);
    $fakeNumber = random_int(710000, 889999);
    $payload = [
        'sku' => $queueSku,
        'queue_id' => $queueId,
        'order_id' => $orderId,
        'document_code' => $fakeCode,
        'document_number' => $fakeNumber,
        'TaskType' => 'SYNCED',
        'error_message' => null,
    ];

    echo "\n=== Stage 2: POST simulated Agent response to actual localhost API ===\n";
    $url = 'http://localhost/central_api/api/sync_product_status.php';
    $httpOptions = [
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nX-API-KEY: " . LOCAL_AGENT_API_KEY . "\r\nAccept: application/json\r\n",
            'content' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'timeout' => 10,
            'ignore_errors' => true,
        ],
    ];
    $context = stream_context_create($httpOptions);
    $http_response_header = [];
    $response = @file_get_contents($url, false, $context);
    $statusLine = $http_response_header[0] ?? 'NO HTTP STATUS';
    cb_check($response !== false, 'Local status callback returned an HTTP response.');
    preg_match('/\s(\d{3})\b/', $statusLine, $matches);
    $httpCode = isset($matches[1]) ? (int)$matches[1] : 0;
    cb_check($httpCode === 200, 'Status callback returned HTTP 200. Got: ' . $statusLine);
    $decoded = json_decode((string)$response, true);
    cb_check(is_array($decoded), 'Status callback returned valid JSON.');
    cb_check(($decoded['success'] ?? false) === true, 'Status callback reported success=true.');

    echo "\n=== Stage 3: Verify exact database effects ===\n";
    $linkedStmt = $db->prepare('SELECT accounting_document_code, accounting_document_number, accounting_document_type FROM orders WHERE id = :id');
    $linkedStmt->execute([':id' => $orderId]);
    $linked = $linkedStmt->fetch(PDO::FETCH_ASSOC);
    cb_check((bool)$linked, 'Temporary order still exists for reference verification.');
    cb_check((int)$linked['accounting_document_code'] === $fakeCode, 'Fake document code was stored on the matching order.');
    cb_check((int)$linked['accounting_document_number'] === $fakeNumber, 'Fake document number was stored on the matching order.');
    cb_check((string)$linked['accounting_document_type'] === 'khoroj_order', 'Document type was stored as khoroj_order.');

    $queueCheck = $db->prepare('SELECT COUNT(*) FROM product_sync_queue WHERE id = :id');
    $queueCheck->execute([':id' => $queueId]);
    cb_check((int)$queueCheck->fetchColumn() === 0, 'The exact test queue row was deleted by the real callback endpoint.');

    $orderCheck = $db->prepare('SELECT COUNT(*) FROM orders WHERE id = :id');
    $orderCheck->execute([':id' => $orderId]);
    cb_check((int)$orderCheck->fetchColumn() === 1, 'Real callback did not delete the order record.');

    $passed = true;
    echo "\nSTATUS CALLBACK RESULT: PASS\n";
    echo "Synthetic order id: {$orderId}\n";
    echo "Synthetic queue id: {$queueId}\n";
    echo "Fake Brilian document IDs (not real): code={$fakeCode}, number={$fakeNumber}\n";
    echo "No Agent, Brilian, WooCommerce, or Telegram operation was performed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "\nSTATUS CALLBACK RESULT: FAIL\n" . $e->getMessage() . "\n");
    if ($e instanceof PDOException) fwrite(STDERR, 'Database error code: ' . (string)$e->getCode() . "\n");
} finally {
    if ($db instanceof PDO && $orderId !== '') {
        try {
            cb_cleanup($db, $orderId, $queueId, $queueSku);
            $o = $db->prepare('SELECT COUNT(*) FROM orders WHERE id = :id');
            $o->execute([':id' => $orderId]);
            $i = $db->prepare('SELECT COUNT(*) FROM order_items WHERE order_id = :id');
            $i->execute([':id' => $orderId]);
            $q = $db->prepare(
                "SELECT COUNT(*) FROM product_sync_queue
                 WHERE JSON_VALID(payload) = 1
                   AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.order_id')) = :id
                   AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.task_type')) = 'PENDING_ORDER_PROFORMA'"
            );
            $q->execute([':id' => $orderId]);
            $clean = (int)$o->fetchColumn() === 0 && (int)$i->fetchColumn() === 0 && (int)$q->fetchColumn() === 0;
            if ($clean) echo "\n[CLEANUP PASS] Temporary order, order items, and matching test queue task removed.\n";
            else fwrite(STDERR, "\n[CLEANUP WARNING] Some rows remain for {$orderId}; inspect before retrying.\n");
        } catch (Throwable $cleanupError) {
            fwrite(STDERR, "\n[CLEANUP FAILED] " . $cleanupError->getMessage() . "\nOrder ID for controlled cleanup: {$orderId}\n");
        }
    } else {
        echo "\n[CLEANUP] No temporary order was created; no test rows are known.\n";
    }
}

if (!$passed) exit(1);
exit(0);
