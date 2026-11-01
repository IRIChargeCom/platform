<?php
// central_api/api/debug_pull_test.php
ini_set('display_errors', 1);
error_reporting(E_ALL);

// Include necessary files manually to isolate the issue
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/ProductService.php';

echo "=== START DEBUG ===\n";

// Mocking getallheaders if it doesn't exist (CLI mode or some servers)
if (!function_exists('getallheaders')) {
    function getallheaders() {
        return ['X-API-KEY' => LOCAL_AGENT_API_KEY];
    }
}

// Directly including the logic of products_to_pull.php to test it
// We wrap it in a try-catch block to catch any parse errors or runtime exceptions
try {
    // Setup database
    $database = new Database();
    $db = $database->getConnection();
    
    if ($db === null) {
        throw new Exception("Database connection failed.");
    }

    $productService = new ProductService($db);
    $limit = 5; 

    // Simulate the logic
    echo "Fetching products...\n";
    $queuedItems = $productService->getProductsForLocalPull($limit);
    echo "Products fetched: " . count($queuedItems) . "\n";

    $tasksToSync = [];
    foreach ($queuedItems as $item) {
        // Replicating the loop logic from products_to_pull.php
        if (!empty($item['payload']) && isset($item['original_status'])) {
            $payload = json_decode($item['payload'], true);
            if (is_array($payload)) {
                $taskType = $item['original_status'];
                $cleanPayload = [];

                // The logic block...
                $isStockAdjustment = (isset($payload['type']) && strpos($payload['type'], 'STOCK') !== false) || 
                                     isset($payload['adjustment_type']);

                if ($isStockAdjustment) {
                    $taskType = 'PENDING_STOCK_ADJUSTMENT';
                    $cleanPayload['sku'] = $payload['sku'] ?? $item['sku'];
                    $cleanPayload['quantity'] = $payload['quantity_change'] ?? $payload['quantity'] ?? 0;
                    $cleanPayload['primary_warehouse_id'] = $payload['warehouse_id'] ?? $payload['primary_warehouse_id'] ?? 1;
                    // ... etc
                    $cleanPayload['comment'] = "Truncated Comment"; 
                } else {
                    if ($taskType === 'SYNCING' || $taskType === 'FAILED') {
                        $taskType = 'PENDING_CREATE';
                    }
                    $cleanPayload['sku'] = $payload['sku'] ?? $item['sku'];
                    // ... etc
                }

                $tasksToSync[] = [
                    'sku' => $item['sku'],
                    'TaskType' => $taskType,
                    'payload' => $cleanPayload 
                ];
            }
        }
    }
    
    echo "JSON Encoding Result:\n";
    echo json_encode($tasksToSync, JSON_PRETTY_PRINT);

} catch (Throwable $e) {
    echo "\n!!! FATAL ERROR !!!\n";
    echo $e->getMessage() . " in " . $e->getFile() . " on line " . $e->getLine();
}

echo "\n=== END DEBUG ===\n";
?>