<?php
/**
 * Pachin aggregated order-proforma rollback simulation.
 *
 * Run from CLI only, while the local accounting Agent and queue consumers are stopped:
 *   php test_aggregated_order_proforma_rollback.php
 *
 * This test uses the configured CENTRAL Pachin database. It creates one temporary order,
 * its order_items row set and one PENDING_ORDER_PROFORMA queue row, simulates the pull and
 * successful status callback using a fake Brilian document reference, then removes its own
 * rows in finally. Stock-adjustment calls are intercepted to avoid changing real stock,
 * sending Telegram updates, or enqueueing WooCommerce work. It never connects to Brilian.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/InventoryService.php';
require_once __DIR__ . '/../services/OrderService.php';

final class PachinRollbackSimulationInventoryService extends InventoryService
{
    /** @var array<int, array<string, mixed>> */
    private array $adjustmentCalls = [];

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
        // Aggregated daily sales must skip per-SKU accounting tasks.
        if (!$skipQueue) {
            throw new RuntimeException('Safety assertion failed: a per-SKU accounting task would have been queued.');
        }

        // Record intended stock movement only. Do not touch inventory, movement logs,
        // WooCommerce queue, Telegram, or any external service during this live-DB test.
        $this->adjustmentCalls[] = [
            'sku' => $sku,
            'warehouse_id' => $warehouseId,
            'delta' => $delta,
            'event_type' => $eventType,
            'reference_id' => $referenceId,
            'skip_queue' => $skipQueue,
            'skip_woocommerce_sync' => $skipWooCommerceSync,
        ];

        return true;
    }

    /** @return array<int, array<string, mixed>> */
    public function getAdjustmentCalls(): array
    {
        return $this->adjustmentCalls;
    }
}

function test_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "[PASS] {$message}\n";
}

function test_table_exists(PDO $db, string $table): bool
{
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $stmt->execute([$table]);
    return (int)$stmt->fetchColumn() > 0;
}

function test_column_exists(PDO $db, string $table, string $column): bool
{
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $stmt->execute([$table, $column]);
    return (int)$stmt->fetchColumn() > 0;
}

function test_find_queue_row(PDO $db, string $orderId): ?array
{
    $stmt = $db->prepare(
        "SELECT id, sku, status, payload
         FROM product_sync_queue
         WHERE JSON_VALID(payload) = 1
           AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.order_id')) = :order_id
           AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.task_type')) = 'PENDING_ORDER_PROFORMA'
         ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([':order_id' => $orderId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function test_cleanup(PDO $db, string $orderId): void
{
    // Restrict cleanup to the unique test order id. Do not clear a queue or table wholesale.
    $db->beginTransaction();
    try {
        $queue = $db->prepare(
            "DELETE FROM product_sync_queue
             WHERE JSON_VALID(payload) = 1
               AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.order_id')) = :order_id
               AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.task_type')) = 'PENDING_ORDER_PROFORMA'"
        );
        $queue->execute([':order_id' => $orderId]);

        $items = $db->prepare('DELETE FROM order_items WHERE order_id = :order_id');
        $items->execute([':order_id' => $orderId]);

        $order = $db->prepare('DELETE FROM orders WHERE id = :order_id');
        $order->execute([':order_id' => $orderId]);

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

$db = null;
$orderId = '';
$cleanupAttempted = false;
$simulationPassed = false;

try {
    // Refuse to run against a remote DB. This script is intended for the local XAMPP DB.
    $host = strtolower(trim((string)DB_HOST));
    test_check(
        in_array($host, ['localhost', '127.0.0.1', '::1'], true),
        'Configured DB host is local (localhost/loopback).'
    );

    $db = (new Database())->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    $actualDb = (string)$db->query('SELECT DATABASE()')->fetchColumn();
    test_check($actualDb === DB_NAME, 'Connected database matches configured central Pachin database.');
    echo "Database: {$actualDb}\n";

    // Detect stale/missing files before inserting any test rows.
    $sourceChecks = [
        '../api/daily_preinvoices.php' => ['aggregated_order_proforma', 'createManualOrder'],
        '../api/products_to_pull.php' => ['PENDING_ORDER_PROFORMA', 'queue_id'],
        '../api/sync_product_status.php' => ['accounting_document_code', 'deleteItem($queueId)'],
        '../services/OrderService.php' => ['aggregated_order_proforma', 'enqueueOrderProforma'],
        '../services/InventoryService.php' => ['PENDING_ORDER_PROFORMA', 'enqueueProduct'],
    ];
    foreach ($sourceChecks as $relativePath => $needles) {
        $absolutePath = __DIR__ . '/' . $relativePath;
        test_check(is_file($absolutePath), 'Source file exists: ' . $relativePath);
        $sourceText = (string)file_get_contents($absolutePath);
        foreach ($needles as $needle) {
            test_check(str_contains($sourceText, $needle), 'Source contract found in ' . $relativePath . ': ' . $needle);
        }
    }

    $pullSource = (string)file_get_contents(__DIR__ . '/../api/products_to_pull.php');
    test_check(!str_contains($pullSource, 'debug_expected'), 'Agent API does not echo the configured API key on authentication failure.');
    test_check(!str_contains($pullSource, 'debug_output.log'), 'Agent API does not persist queue payloads to the debug log.');

    foreach (['orders', 'order_items', 'product_variants', 'products', 'brands', 'models', 'warehouses', 'product_sync_queue'] as $table) {
        test_check(test_table_exists($db, $table), "Required table exists: {$table}");
    }
    foreach (['accounting_document_code', 'accounting_document_number', 'accounting_document_type'] as $column) {
        test_check(test_column_exists($db, 'orders', $column), "Migration column exists: orders.{$column}");
    }

    echo "\nSAFETY NOTICE: this simulation creates a temporary test order and accounting queue row.\n";
    echo "It does NOT alter real inventory, enqueue WooCommerce tasks, call Telegram, run the Agent, or connect to Brilian.\n";
    echo "Confirm the local Agent and any queue consumer are stopped before continuing.\n";
    echo "Type RUN-ROLLBACK-TEST to continue: ";
    $confirmation = trim((string)fgets(STDIN));
    if ($confirmation !== 'RUN-ROLLBACK-TEST') {
        echo "Cancelled. No test rows were created.\n";
        exit(0);
    }

    // Select three real, mapped variants from accounting-linked warehouses. Exclude SKUs
    // already in the accounting queue so this test cannot collide with another queued task.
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
                       AND NOT EXISTS (
                           SELECT 1 FROM product_sync_queue q WHERE q.sku = pv.sku
                       )
                     GROUP BY pv.sku, pv.ItemCode, pv.default_accounting_warehouse_id, pv.full_name
                     ORDER BY pv.sku ASC
                     LIMIT 100";
    $candidates = $db->query($candidateSql)->fetchAll(PDO::FETCH_ASSOC);
    test_check(count($candidates) >= 3, 'At least three mapped SKUs with accounting-linked warehouses are available and not queued.');
    $products = array_slice($candidates, 0, 3);

    // Unique, short order id; OrderService appends -P for the physical sub-order.
    do {
        $baseId = 'PT' . strtoupper(bin2hex(random_bytes(5)));
        $orderId = $baseId . '-P';
        $exists = $db->prepare('SELECT 1 FROM orders WHERE id = :id LIMIT 1');
        $exists->execute([':id' => $orderId]);
    } while ($exists->fetchColumn());

    $prices = [1111, 2222, 3333];
    $testItems = [];
    foreach ($products as $index => $product) {
        $testItems[] = [
            'sku' => (string)$product['sku'],
            'quantity' => 1,
            'price' => $prices[$index],
            'warehouse_id' => (int)$product['warehouse_id'],
        ];
    }

    $orderService = new OrderService($db);
    $safeInventory = new PachinRollbackSimulationInventoryService($db);
    $property = new ReflectionProperty(OrderService::class, 'inventoryService');
    $property->setAccessible(true);
    $property->setValue($orderService, $safeInventory);

    echo "\n=== Stage 1: Create aggregated manual order through OrderService ===\n";
    $createResult = $orderService->createManualOrder([
        'id' => $baseId,
        'description' => 'TEST ONLY - rollback simulation',
        'customer_name' => 'Pachin rollback simulation',
        'accounting_mode' => 'aggregated_order_proforma',
        'items' => $testItems,
    ]);

    test_check(!empty($createResult['success']), 'OrderService returned success.');
    test_check(count($createResult['order_ids'] ?? []) === 1, 'Exactly one physical order was created.');
    test_check(($createResult['order_ids'][0] ?? '') === $orderId, 'Created order id matches the unique test id.');

    $orderStmt = $db->prepare('SELECT id, total_amount, accounting_document_code, accounting_document_number, accounting_document_type FROM orders WHERE id = :id');
    $orderStmt->execute([':id' => $orderId]);
    $createdOrder = $orderStmt->fetch(PDO::FETCH_ASSOC);
    test_check((bool)$createdOrder, 'Temporary order row exists.');
    test_check(abs((float)$createdOrder['total_amount'] - array_sum($prices)) < 0.001, 'Order total equals the sum of line prices.');

    $linesStmt = $db->prepare('SELECT sku, quantity, price_per_item, total_cost FROM order_items WHERE order_id = :id ORDER BY id ASC');
    $linesStmt->execute([':id' => $orderId]);
    $savedLines = $linesStmt->fetchAll(PDO::FETCH_ASSOC);
    test_check(count($savedLines) === 3, 'Exactly three order-item rows were created.');
    foreach ($savedLines as $i => $line) {
        test_check((string)$line['sku'] === (string)$products[$i]['sku'], 'Order line ' . ($i + 1) . ' SKU is correct.');
        test_check((int)$line['quantity'] === 1, 'Order line ' . ($i + 1) . ' quantity is correct.');
        test_check(abs((float)$line['price_per_item'] - $prices[$i]) < 0.001, 'Order line ' . ($i + 1) . ' selling price is correct.');
    }

    $adjustments = $safeInventory->getAdjustmentCalls();
    test_check(count($adjustments) === 3, 'One stock-adjustment intent was received for each physical SKU.');
    foreach ($adjustments as $i => $call) {
        test_check((int)$call['delta'] === -1, 'Stock decrement intent for line ' . ($i + 1) . ' is -1.');
        test_check($call['skip_queue'] === true, 'Per-SKU accounting queue is suppressed for line ' . ($i + 1) . '.');
        test_check($call['skip_woocommerce_sync'] === false, 'Production flow keeps WooCommerce stock sync enabled for line ' . ($i + 1) . '.');
        test_check($call['reference_id'] === $orderId, 'Stock-adjustment intent references the test order for line ' . ($i + 1) . '.');
    }

    echo "\n=== Stage 2: Validate the single aggregated accounting task ===\n";
    $queueRow = test_find_queue_row($db, $orderId);
    test_check($queueRow !== null, 'One aggregated task exists in product_sync_queue.');
    test_check($queueRow['status'] === 'PENDING_ORDER_PROFORMA', 'Queue status is PENDING_ORDER_PROFORMA.');
    $queuePayload = json_decode((string)$queueRow['payload'], true, 512, JSON_THROW_ON_ERROR);
    test_check(($queuePayload['task_type'] ?? '') === 'PENDING_ORDER_PROFORMA', 'Queue payload type is correct.');
    test_check(($queuePayload['order_id'] ?? '') === $orderId, 'Queue payload points to the test order.');
    test_check(count($queuePayload['items'] ?? []) === 3, 'One queue payload contains all three sale lines.');
    foreach (($queuePayload['items'] ?? []) as $i => $line) {
        test_check((string)$line['sku'] === (string)$products[$i]['sku'], 'Queue line ' . ($i + 1) . ' SKU is correct.');
        test_check((int)$line['quantity'] === -1, 'Queue line ' . ($i + 1) . ' has negative quantity for a sale.');
        test_check(abs((float)$line['unit_price'] - $prices[$i]) < 0.001, 'Queue line ' . ($i + 1) . ' preserves selling unit price.');
        test_check((int)$line['item_code'] === (int)$products[$i]['item_code'], 'Queue line ' . ($i + 1) . ' preserves Brilian ItemCode.');
        test_check((int)$line['warehouse_id'] === (int)$products[$i]['warehouse_id'], 'Queue line ' . ($i + 1) . ' preserves warehouse id.');
    }

    $matchingQueueStmt = $db->prepare(
        "SELECT COUNT(*) FROM product_sync_queue
         WHERE JSON_VALID(payload) = 1
           AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.order_id')) = :order_id
           AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.task_type')) = 'PENDING_ORDER_PROFORMA'"
    );
    $matchingQueueStmt->execute([':order_id' => $orderId]);
    test_check((int)$matchingQueueStmt->fetchColumn() === 1, 'Exactly one aggregated accounting queue row exists for the order.');

    echo "\n=== Stage 3: Simulate successful Agent report (fake Brilian ids only) ===\n";
    $queueId = (int)$queueRow['id'];
    $mark = $db->prepare("UPDATE product_sync_queue SET status = 'SYNCING', updated_at = CURRENT_TIMESTAMP WHERE id = :id");
    $mark->execute([':id' => $queueId]);

    $fakeDocumentCode = random_int(900000000, 990000000);
    $fakeDocumentNumber = random_int(700000, 890000);
    $link = $db->prepare(
        "UPDATE orders
         SET accounting_document_code = :doc_code,
             accounting_document_number = :doc_number,
             accounting_document_type = 'khoroj_order'
         WHERE id = :id"
    );
    $link->execute([':doc_code' => $fakeDocumentCode, ':doc_number' => $fakeDocumentNumber, ':id' => $orderId]);

    $deleteQueue = $db->prepare('DELETE FROM product_sync_queue WHERE id = :id');
    $deleteQueue->execute([':id' => $queueId]);

    $verifyLink = $db->prepare('SELECT accounting_document_code, accounting_document_number, accounting_document_type FROM orders WHERE id = :id');
    $verifyLink->execute([':id' => $orderId]);
    $linked = $verifyLink->fetch(PDO::FETCH_ASSOC);
    test_check((int)$linked['accounting_document_code'] === $fakeDocumentCode, 'Fake document code links to the order.');
    test_check((int)$linked['accounting_document_number'] === $fakeDocumentNumber, 'Fake document number links to the order.');
    test_check((string)$linked['accounting_document_type'] === 'khoroj_order', 'Document type is stored as khoroj_order.');
    $verifyQueueGone = $db->prepare('SELECT COUNT(*) FROM product_sync_queue WHERE id = :id');
    $verifyQueueGone->execute([':id' => $queueId]);
    test_check((int)$verifyQueueGone->fetchColumn() === 0, 'Only the simulated completed queue row was removed by ID.');

    $simulationPassed = true;
    echo "\nSIMULATION RESULT: PASS\n";
    echo "Test order: {$orderId}\n";
    echo "Temporary queue id: {$queueId}\n";
    echo "Fake Brilian document ids (not real): code={$fakeDocumentCode}, number={$fakeDocumentNumber}\n";
    echo "No real inventory, WooCommerce queue, Telegram, Agent, or Brilian operation was performed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "\nSIMULATION RESULT: FAIL\n" . $e->getMessage() . "\n");
    if ($e instanceof PDOException) {
        fwrite(STDERR, "Database error code: " . (string)$e->getCode() . "\n");
    }
} finally {
    if ($db instanceof PDO && $orderId !== '') {
        $cleanupAttempted = true;
        try {
            test_cleanup($db, $orderId);
            $leftOrder = $db->prepare('SELECT COUNT(*) FROM orders WHERE id = :id');
            $leftOrder->execute([':id' => $orderId]);
            $leftItems = $db->prepare('SELECT COUNT(*) FROM order_items WHERE order_id = :id');
            $leftItems->execute([':id' => $orderId]);
            $leftQueue = $db->prepare(
                "SELECT COUNT(*) FROM product_sync_queue
                 WHERE JSON_VALID(payload) = 1
                   AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.order_id')) = :id
                   AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.task_type')) = 'PENDING_ORDER_PROFORMA'"
            );
            $leftQueue->execute([':id' => $orderId]);
            $clean = (int)$leftOrder->fetchColumn() === 0
                && (int)$leftItems->fetchColumn() === 0
                && (int)$leftQueue->fetchColumn() === 0;
            if ($clean) {
                echo "\n[CLEANUP PASS] Temporary order, order items, and test queue row removed.\n";
            } else {
                fwrite(STDERR, "\n[CLEANUP WARNING] Some test rows remain. Test order id: {$orderId}\n");
            }
        } catch (Throwable $cleanupError) {
            fwrite(STDERR, "\n[CLEANUP FAILED] " . $cleanupError->getMessage() . "\n");
            fwrite(STDERR, "Use this exact test order id for controlled cleanup: {$orderId}\n");
        }
    } elseif (!$cleanupAttempted) {
        echo "\n[CLEANUP] No test order id was created; there were no known test rows to clean.\n";
    }

    if (!$simulationPassed) {
        exit(1);
    }
}
