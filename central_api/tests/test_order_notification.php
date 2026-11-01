<?php
// E:\proje\my_api\central_api\tests\test_order_notification.php

ini_set('display_errors', 1);
error_reporting(E_ALL);

header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/OrderNotificationService.php';

// Verification Key Check
$providedKey = $_GET['key'] ?? '';
if (empty($providedKey) || $providedKey !== (defined('UI_API_KEY') ? UI_API_KEY : '')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'سند اعتبار نامعتبر است. پارامتر key را در آدرس مشخص کنید.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $database = new Database();
    $db = $database->getConnection();

    // 1. Get or create a mock order
    $stmt = $db->query("SELECT id FROM orders ORDER BY id DESC LIMIT 1");
    $orderId = $stmt->fetchColumn();

    $mockCreated = false;

    if (!$orderId) {
        // Create a temporary mock order in database for testing
        $orderId = 99999;
        $db->exec("INSERT INTO orders (id, channel_id, total_amount, current_status, is_notified, order_date, created_at) 
                   VALUES ($orderId, 1, 480000, 'processing', 0, NOW(), NOW())");
        
        $db->exec("INSERT INTO order_items (order_id, sku, quantity, price_per_item) 
                   VALUES ($orderId, 'TEST-SKU-99', 1, 480000)");
        $mockCreated = true;
    } else {
        // Reset notified status temporarily so we can test sending
        $db->prepare("UPDATE orders SET is_notified = 0 WHERE id = :id")->execute(['id' => $orderId]);
    }

    // 2. Prepare raw webhook-like billing data for formatting details
    $billingRaw = new stdClass();
    $billingRaw->id = $orderId;
    $billingRaw->total = 480000;
    $billingRaw->current_status = 'processing';
    $billingRaw->billing = new stdClass();
    $billingRaw->billing->first_name = "علی";
    $billingRaw->billing->last_name = "کریمی (تست سیستم)";
    $billingRaw->billing->phone = "09123456789";
    $billingRaw->line_items = [
        (object)[
            'sku' => 'TEST-SKU-99',
            'quantity' => 1,
            'price' => 480000
        ]
    ];

    // 3. Trigger Notification Service
    $notifier = new OrderNotificationService($db);
    $result = $notifier->notifyOrder($orderId, $billingRaw);

    // 4. Clean up mock order if we created it
    if ($mockCreated) {
        $db->exec("DELETE FROM order_items WHERE order_id = $orderId");
        $db->exec("DELETE FROM orders WHERE id = $orderId");
    }

    echo json_encode([
        'success' => $result,
        'message' => $result ? 'اعلان سفارش با موفقیت به پیام‌رسان‌های فعال ارسال شد. ✅' : 'ارسال اعلان سفارش با خطا روبرو شد. ❌',
        'tested_order_id' => $orderId,
        'mock_order_used' => $mockCreated
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString()
    ], JSON_UNESCAPED_UNICODE);
}
