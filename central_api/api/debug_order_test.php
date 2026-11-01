<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../models/Order.php';
require_once __DIR__ . '/../services/OrderService.php';

$database = new Database();
$db = $database->getConnection();
$service = new OrderService($db);

// Simulate WooCommerce payload (simplified)
$payload = new stdClass();
$payload->id = rand(10000, 99999); // Random ID
// $payload->channel_id is MISSING
$payload->date_created = date('Y-m-d H:i:s');
$payload->total = 150000;
$payload->customer_id = 123;
$payload->line_items = []; // Empty for now to skip item creation logic if possible, 
// but OrderService loops over items. We need at least one item or it might be fine if loop is empty?
// The loop is: foreach ($data->line_items as $item)
// If empty, it skips items.
// Order creation is step 1. Item creation is step 2.
// If step 1 fails, it catches exception.

// Let's add a dummy item just in case, but we need a valid SKU.
// I'll try with empty items first to test Step 1 (Order Insert).
$payload->line_items = []; 
$payload->shipping_lines = [];

echo "Attempting to create order ID: " . $payload->id . "\n";

if ($service->createOrderFromWebhook($payload)) {
    echo "Success! Order created.\n";
} else {
    echo "Failed! Order not created.\n";
    // We can't see the error log here easily, so I rely on the return value.
    // But I want to see the error.
    // I will temporarily modify OrderService to print exception if this script is run? 
    // No, better to just rely on the fact that it fails.
}

// Now let's try WITH channel_id
$payload2 = clone $payload;
$payload2->id = rand(10000, 99999);
$payload2->channel_id = 1;

echo "Attempting to create order ID (with channel_id): " . $payload2->id . "\n";
if ($service->createOrderFromWebhook($payload2)) {
    echo "Success! Order created.\n";
} else {
    echo "Failed! Order not created.\n";
}
?>
