<?php
// my_api/central_api/test_zero_qty_payload.php
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once __DIR__ . '/config/Database.php';
require_once __DIR__ . '/repositories/ProductSyncQueueRepository.php';

try {
    $db = (new Database())->getConnection();
    $repo = new ProductSyncQueueRepository($db);
    
    // Simulate stock_adjustment_action.php EXACT behavior for quantity 0
    $sku = "TEST-0-QTY-" . rand(100,999);
    $qty = (int)"0";
    
    $payload = [
        'sku' => $sku,
        'item_code' => 12345, // Dummy code for test
        'primary_warehouse_id' => 2,
        'secondary_warehouse_id' => null,
        'allow_secondary_consumption' => false,
        'is_delta' => false,
        'quantity' => $qty,
        'comment' => 'Test 0 Qty',
        'purchase_price' => (float)100000,
        'adjustment_type' => 'stock_adjustment'
    ];
    
    $json = json_encode($payload);
    
    // Echo the exact JSON to see if '0' is preserved
    echo "Generated JSON Payload:\n";
    echo $json . "\n\n";
    
    $repo->enqueueOrUpdateProduct($sku, $payload, 'PENDING_STOCK_ADJUSTMENT');
    
    echo "Enqueued! Check the db table 'sync_queue' for sku: $sku\n";

} catch(Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
?>
