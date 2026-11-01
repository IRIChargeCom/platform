<?php
// pachin_ui/api_stock_take_action.php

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
$sync_accounting = !empty($data['sync_with_accounting']);
$items = $data['items'] ?? [];

if ($warehouse_id <= 0 || empty($items)) {
    echo json_encode(['success' => false, 'error' => 'اطلاعات انبار یا کالاها ناقص است.']);
    exit();
}

// 4. Send to Central API Bulk Adjust
// We will create a fresh endpoint `central_api/api/bulk_stock_take.php` to handle this efficiently
$payload = [
    'warehouse_id' => $warehouse_id,
    'sync_with_accounting' => $sync_accounting,
    'items' => $items // Array of {sku, quantity, purchase_price}
];

try {
    $response = api_post('/bulk_stock_take.php', $payload);
    
    if (isset($response['success']) && $response['success']) {
        echo json_encode(['success' => true, 'message' => $response['message'] ?? 'انبارگردانی با موفقیت ثبت شد.']);
    } else {
        echo json_encode(['success' => false, 'error' => $response['error'] ?? $response['message'] ?? 'خطای نامشخص از سرور مرکزی']);
    }

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => "خطا در ارتباط با سرور: " . $e->getMessage()]);
}
?>
