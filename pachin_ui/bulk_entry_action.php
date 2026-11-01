<?php
// pachin_ui/bulk_entry_action.php

session_start();
require_once 'api_client.php';

header('Content-Type: application/json');

// 1. Authentication Check
if (!isset($_SESSION['user_logged_in']) || $_SESSION['user_logged_in'] !== true) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit();
}

// 2. Get JSON Payload
$input = file_get_contents('php://input');
$data = json_decode($input, true);

if (json_last_error() !== JSON_ERROR_NONE) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid JSON']);
    exit();
}

// 3. Validate Input
$warehouse_id = (int)($data['warehouse_id'] ?? 0);
$items = $data['items'] ?? [];
$adjustment_type = $data['adjustment_type'] ?? 'stock_adjustment';

if ($warehouse_id <= 0 || empty($items)) {
    echo json_encode(['success' => false, 'error' => 'اطلاعات انبار یا کالاها ناقص است.']);
    exit();
}

// 4. Process Items & Fetch Prices
$tasks_created = 0;
$errors = [];

// Prepare Bulk Payload
$bulk_items = [];
$first_sku = null;

foreach ($items as $item) {
    $sku = $item['sku'];
    $qty = (int)$item['quantity'];

    if ($qty <= 0) continue;
    if (!$first_sku) $first_sku = $sku;

    try {
        // Fetch product info for price
        $products = api_get('/products.php?sku=' . urlencode($sku));
        $purchase_price = 0;
        
        if (!empty($products)) {
            $product_data = $products[0];
            $purchase_price = (float)($product_data['purchase_price'] ?? 0);
        }

        $bulk_items[] = [
            'sku' => $sku,
            'quantity' => $qty,
            'purchase_price' => $purchase_price,
            'warehouse_id' => $warehouse_id // Added explicitly for row-level warehouse
        ];

    } catch (Exception $e) {
        $errors[] = "خطا در دریافت قیمت برای $sku: " . $e->getMessage();
        // Fallback with 0 price
        $bulk_items[] = [
            'sku' => $sku,
            'quantity' => $qty,
            'purchase_price' => 0,
            'warehouse_id' => $warehouse_id // Added explicitly for row-level warehouse
        ];
    }
}

if (empty($bulk_items)) {
    echo json_encode(['success' => false, 'error' => 'هیچ آیتم معتبری برای ثبت وجود ندارد.']);
    exit();
}

// Construct Bulk Payload
// Note: We use the first SKU as the main identifier for the queue table foreign key
$payload = [
    'primary_warehouse_id' => $warehouse_id,
    'secondary_warehouse_id' => null,
    'allow_secondary_consumption' => false,
    'comment' => 'ورودی گروهی (Bulk Entry) از پنل مدیریت',
    'adjustment_type' => $adjustment_type,
    'is_delta' => true,
    'items' => $bulk_items // List of {sku, quantity, purchase_price, warehouse_id}
];

// Enqueue ONE task
$task_data = [
    'sku' => $first_sku, // Use a REAL SKU to satisfy FK constraint
    'task_type' => 'PENDING_STOCK_ADJUSTMENT', 
    'payload' => $payload
];

try {
    api_post('/enqueue_task.php', $task_data);
    $tasks_created = count($bulk_items);
    
    $msg = "سفارش خرید گروهی با $tasks_created قلم کالا با موفقیت در صف قرار گرفت.";
    if (!empty($errors)) {
        $msg .= " (هشدار: برخی قیمت‌ها دریافت نشد)";
    }
    echo json_encode(['success' => true, 'message' => $msg]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => "خطا در صف‌گذاری: " . $e->getMessage()]);
}
?>