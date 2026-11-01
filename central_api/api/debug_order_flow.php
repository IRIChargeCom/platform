<?php
// central_api/api/debug_order_flow.php
ini_set('display_errors', 1);
error_reporting(E_ALL);

header("Content-Type: text/plain; charset=utf-8");

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/OrderService.php';
require_once __DIR__ . '/../services/InventoryService.php';
require_once __DIR__ . '/../repositories/ProductVariantRepository.php';
require_once __DIR__ . '/../repositories/ProductSyncQueueRepository.php';

$database = new Database();
$db = $database->getConnection();

echo "=== START DIAGNOSTIC ===\n";

// 1. Check if InventoryService has the Queue Repository injected
echo "[1] Checking InventoryService structure...\n";
$rc = new ReflectionClass('InventoryService');
if ($rc->hasProperty('queueRepository')) {
    echo "PASS: InventoryService has 'queueRepository' property.\n";
} else {
    echo "FAIL: InventoryService is MISSING 'queueRepository'. File not updated on server!\n";
    exit;
}

// 2. Simulate Order Data (like webhook)
echo "\n[2] Simulating Order Webhook Data...\n";
$sku = 'SHM-10-10-47'; // Your test SKU
$orderId = 'TEST-' . rand(1000, 9999);
$dateString = gmdate('Y-m-d\TH:i:s\Z'); // What the plugin sends now

echo "Order ID: $orderId\n";
echo "Date Sent: $dateString\n";
echo "SKU: $sku\n";

$payload = new stdClass();
$payload->id = $orderId;
$payload->channel_id = 1;
$payload->date_created = $dateString;
$payload->total = 1000;
$payload->status = 'processing';
$payload->line_items = [
    (object)[
        'sku' => $sku,
        'quantity' => 1,
        'price' => 1000
    ]
];
$payload->shipping_lines = [];

// 3. Process Order
echo "\n[3] Processing Order via OrderService...\n";
$orderService = new OrderService($db);
try {
    $result = $orderService->createOrderFromWebhook($payload);
    if ($result) {
        echo "PASS: OrderService returned TRUE.\n";
    } else {
        echo "FAIL: OrderService returned FALSE.\n";
    }
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}

// 4. Verify Database (Date)
echo "\n[4] Verifying Order Date in Database...\n";
$stmt = $db->prepare("SELECT order_date FROM orders WHERE id = ?");
$stmt->execute([$orderId]);
$savedDate = $stmt->fetchColumn();
echo "Saved Date: " . $savedDate . "\n";

if ($savedDate && $savedDate !== '0000-00-00 00:00:00') {
    echo "PASS: Date saved correctly.\n";
} else {
    echo "FAIL: Date is INVALID (0000-00-00). Issue in OrderService date parsing.\n";
}

// 5. Verify Sync Queue
echo "\n[5] Verifying Product Sync Queue...\n";
// Check for queue item created in the last 10 seconds for this SKU
$stmt = $db->prepare("SELECT * FROM product_sync_queue WHERE sku = ? ORDER BY id DESC LIMIT 1");
$stmt->execute([$sku]);
$queueItem = $stmt->fetch(PDO::FETCH_ASSOC);

if ($queueItem) {
    echo "Found Queue Item ID: " . $queueItem['id'] . "\n";
    echo "Status: " . $queueItem['status'] . "\n";
    echo "Payload: " . $queueItem['payload'] . "\n";
    
    $payloadData = json_decode($queueItem['payload'], true);
    if (isset($payloadData['reference_id']) && $payloadData['reference_id'] == $orderId) {
        echo "PASS: Queue item linked to this order found.\n";
    } else {
        echo "WARN: Queue item found, but reference_id mismatch (might be old). Check timestamps.\n";
    }
} else {
    echo "FAIL: No queue item found for SKU $sku.\n";
}

// 6. Clean up test data
echo "\n[6] Cleaning up test data...\n";
$db->prepare("DELETE FROM orders WHERE id = ?")->execute([$orderId]);
$db->prepare("DELETE FROM order_items WHERE order_id = ?")->execute([$orderId]);
// Keeping queue item for inspection, or delete? Let's keep it.

echo "\n=== END DIAGNOSTIC ===\n";
?>
