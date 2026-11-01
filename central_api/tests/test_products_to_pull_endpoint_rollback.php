<?php
/**
 * Safe HTTP test for Pachin's authenticated products_to_pull.php endpoint.
 *
 * Run from CLI, with the Pachin Local Agent stopped:
 *   php test_products_to_pull_endpoint_rollback.php
 *
 * Inserts one synthetic PENDING_ORDER_PROFORMA queue row using real, currently-unqueued
 * mapped SKUs, calls only the localhost pull endpoint with limit=1, validates its JSON
 * mapping and queue status transition, and deletes only the exact synthetic row in finally.
 * It does not call the Agent, Brilian, WooCommerce, Telegram, or status callback.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

function ep_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "[PASS] {$message}\n";
}

$db = null;
$queueId = null;
$queueSku = null;
$orderId = null;
$failed = false;
$cleanupFailed = false;

try {
    $host = strtolower(trim((string)DB_HOST));
    ep_check(
        in_array($host, ['localhost', '127.0.0.1', '::1'], true),
        'Configured database host is local.'
    );

    ep_check(defined('LOCAL_AGENT_API_KEY') && trim((string)LOCAL_AGENT_API_KEY) !== '', 'Local Agent API key is configured.');

    $db = (new Database())->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    $actualDb = (string)$db->query('SELECT DATABASE()')->fetchColumn();
    ep_check($actualDb === (string)DB_NAME, 'Connected database matches central Pachin configuration.');
    echo "Database: {$actualDb}\n";

    $sourcePath = __DIR__ . '/../api/products_to_pull.php';
    ep_check(is_file($sourcePath), 'Pull API source file exists.');
    $source = (string)file_get_contents($sourcePath);
    ep_check(!str_contains($source, 'debug_expected'), 'API does not include configured API key in authentication errors.');
    ep_check(!str_contains($source, 'debug_output.log'), 'API source does not persist queue payloads to debug log.');

    // Avoid ambiguity: the new test row must be the only row currently pending under this
    // priority. Never consume an existing aggregated order task during this endpoint test.
    $pendingAggregated = (int)$db->query(
        "SELECT COUNT(*) FROM product_sync_queue WHERE status = 'PENDING_ORDER_PROFORMA'"
    )->fetchColumn();
    ep_check($pendingAggregated === 0, 'No pre-existing PENDING_ORDER_PROFORMA task can be mistaken for this test row.');

    $candidateSql = "SELECT pv.sku,
                            CAST(pv.ItemCode AS UNSIGNED) AS item_code,
                            CAST(pv.default_accounting_warehouse_id AS UNSIGNED) AS warehouse_id
                     FROM product_variants pv
                     INNER JOIN warehouses w
                         ON w.id = pv.default_accounting_warehouse_id
                        AND w.is_linked_to_accounting = 1
                     WHERE TRIM(COALESCE(pv.sku, '')) <> ''
                       AND pv.ItemCode IS NOT NULL
                       AND CAST(pv.ItemCode AS UNSIGNED) > 0
                       AND pv.default_accounting_warehouse_id IS NOT NULL
                       AND pv.default_accounting_warehouse_id > 0
                       AND NOT EXISTS (
                           SELECT 1 FROM product_sync_queue q WHERE q.sku = pv.sku
                       )
                     GROUP BY pv.sku, pv.ItemCode, pv.default_accounting_warehouse_id
                     ORDER BY pv.sku ASC
                     LIMIT 3";
    $products = $db->query($candidateSql)->fetchAll(PDO::FETCH_ASSOC);
    ep_check(count($products) === 3, 'Three real mapped SKUs are available and none currently has a queue row.');

    $orderId = 'TEST-PULL-' . strtoupper(bin2hex(random_bytes(5)));
    $queueSku = (string)$products[0]['sku'];

    $unitPrices = [101.25, 202.50, 303.75];
    $quantities = [-1, -2, -1];
    $items = [];
    foreach ($products as $index => $product) {
        $items[] = [
            'sku' => (string)$product['sku'],
            'quantity' => $quantities[$index],
            'unit_price' => $unitPrices[$index],
            'purchase_price' => $unitPrices[$index],
            'item_code' => (int)$product['item_code'],
            'warehouse_id' => (int)$product['warehouse_id'],
        ];
    }

    $payload = [
        'task_type' => 'PENDING_ORDER_PROFORMA',
        'order_id' => $orderId,
        'primary_warehouse_id' => (int)$products[0]['warehouse_id'],
        'is_delta' => true,
        'adjustment_type' => 'order_proforma',
        'comment' => 'TEST ONLY - endpoint pull and cleanup',
        'items' => $items,
    ];
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    ep_check($json !== false, 'Synthetic queue payload encoded successfully.');

    echo "\nSAFETY NOTICE: this test briefly inserts one synthetic queue row and pulls only that row over localhost.\n";
    echo "It does NOT run the Agent or contact Brilian, WooCommerce, Telegram, or the status callback.\n";
    echo "Confirm the Local Agent is stopped, then type RUN-PULL-ENDPOINT-TEST: ";
    $confirmation = trim((string)fgets(STDIN));
    if ($confirmation !== 'RUN-PULL-ENDPOINT-TEST') {
        echo "Cancelled. No test queue row was created.\n";
        exit(0);
    }

    $insert = $db->prepare(
        "INSERT INTO product_sync_queue (sku, payload, status, created_at, updated_at)
         VALUES (:sku, :payload, 'PENDING_ORDER_PROFORMA', NOW(), NOW())"
    );
    $insert->execute([':sku' => $queueSku, ':payload' => $json]);
    $queueId = (int)$db->lastInsertId();
    ep_check($queueId > 0, 'One synthetic queue row was inserted.');

    $url = 'http://localhost/central_api/api/products_to_pull.php?limit=1';
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => "X-API-KEY: " . LOCAL_AGENT_API_KEY . "\r\nAccept: application/json\r\n",
            'timeout' => 10,
            'ignore_errors' => true,
        ],
    ]);

    $body = @file_get_contents($url, false, $context);
    $headers = $http_response_header ?? [];
    $statusLine = $headers[0] ?? 'NO HTTP STATUS';
    preg_match('/\s(\d{3})\s/', $statusLine, $statusMatch);
    $httpStatus = isset($statusMatch[1]) ? (int)$statusMatch[1] : 0;
    ep_check($body !== false, 'Local pull endpoint returned an HTTP response.');
    ep_check($httpStatus === 200, 'Authenticated pull endpoint returned HTTP 200.');

    $tasks = json_decode((string)$body, true);
    ep_check(is_array($tasks), 'Pull response is valid JSON array data.');
    ep_check(count($tasks) === 1, 'Pull response contains exactly one task.');

    $task = $tasks[0];
    ep_check((int)($task['queue_id'] ?? 0) === $queueId, 'Response queue_id points to the synthetic row.');
    ep_check(($task['TaskType'] ?? '') === 'PENDING_ORDER_PROFORMA', 'Response task type is PENDING_ORDER_PROFORMA.');
    ep_check(($task['sku'] ?? '') === $queueSku, 'Response SKU matches synthetic queue row.');

    $clean = $task['payload'] ?? null;
    ep_check(is_array($clean), 'Response contains normalized task payload.');
    ep_check(($clean['order_id'] ?? '') === $orderId, 'Response preserves the synthetic order id.');
    ep_check(($clean['adjustment_type'] ?? '') === 'order_proforma', 'Response preserves order_proforma adjustment type.');
    ep_check(isset($clean['items']) && is_array($clean['items']) && count($clean['items']) === 3, 'Response preserves all three document lines.');

    foreach ($items as $index => $expected) {
        $actual = $clean['items'][$index] ?? null;
        ep_check(is_array($actual), 'Response line ' . ($index + 1) . ' exists.');
        ep_check(($actual['sku'] ?? '') === $expected['sku'], 'Response line ' . ($index + 1) . ' SKU is correct.');
        ep_check((int)($actual['quantity'] ?? 0) === $expected['quantity'], 'Response line ' . ($index + 1) . ' quantity is correct.');
        ep_check((float)($actual['unit_price'] ?? -1) === (float)$expected['unit_price'], 'Response line ' . ($index + 1) . ' selling price is correct.');
        ep_check((int)($actual['item_code'] ?? 0) === $expected['item_code'], 'Response line ' . ($index + 1) . ' ItemCode is correct.');
        ep_check((int)($actual['warehouse_id'] ?? 0) === $expected['warehouse_id'], 'Response line ' . ($index + 1) . ' warehouse id is correct.');
    }

    $statusQuery = $db->prepare('SELECT status FROM product_sync_queue WHERE id = :id AND sku = :sku');
    $statusQuery->execute([':id' => $queueId, ':sku' => $queueSku]);
    $afterPullStatus = $statusQuery->fetchColumn();
    ep_check($afterPullStatus === 'SYNCING', 'Only the synthetic row transitioned to SYNCING after pull.');

    echo "\nENDPOINT PULL RESULT: PASS\n";
    echo "Synthetic queue id: {$queueId}\n";
    echo "Synthetic order id: {$orderId}\n";
    echo "No Agent/Brilian/WooCommerce/Telegram operation was performed.\n";
} catch (Throwable $e) {
    $failed = true;
    fwrite(STDERR, "\n[FAIL] " . $e->getMessage() . "\n");
} finally {
    if ($db instanceof PDO && $queueId !== null && $queueSku !== null && $orderId !== null) {
        try {
            $delete = $db->prepare(
                "DELETE FROM product_sync_queue
                 WHERE id = :id
                   AND sku = :sku
                   AND JSON_VALID(payload) = 1
                   AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.order_id')) = :order_id
                   AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.task_type')) = 'PENDING_ORDER_PROFORMA'"
            );
            $delete->execute([':id' => $queueId, ':sku' => $queueSku, ':order_id' => $orderId]);
            if ($delete->rowCount() === 1) {
                echo "[CLEANUP PASS] Exact synthetic queue row removed (id {$queueId}).\n";
            } else {
                $cleanupFailed = true;
                fwrite(STDERR, "[CLEANUP FAIL] Exact synthetic row was not found for deletion; inspect queue id {$queueId}.\n");
            }
        } catch (Throwable $cleanupError) {
            $cleanupFailed = true;
            fwrite(STDERR, "[CLEANUP FAIL] " . $cleanupError->getMessage() . "\n");
        }
    } elseif ($queueId === null) {
        echo "[CLEANUP PASS] No synthetic queue row was created; no cleanup was necessary.\n";
    }
}

if ($failed || $cleanupFailed) {
    echo "ENDPOINT PULL RESULT: FAIL\n";
    exit(1);
}

exit(0);
