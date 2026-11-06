<?php
// central_api/api/manual_invoice_resend.php

header("Content-Type: application/json; charset=UTF-8");
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/OrderService.php';

check_api_key([UI_API_KEY]);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(json_encode(['success' => false, 'error' => 'Method not allowed']));
}

$input = json_decode(file_get_contents('php://input'), true);
$orderId = $input['order_id'] ?? null;

if (!$orderId) {
    http_response_code(400);
    exit(json_encode(['success' => false, 'error' => 'Order ID is required']));
}

try {
    $database = new Database();
    $db = $database->getConnection();
    $orderService = new OrderService($db);

    $orderService->resendManualOrderToAccounting($orderId);

    echo json_encode(['success' => true, 'message' => 'درخواست ارسال مجدد پیش‌فاکتور به صف حسابداری اضافه شد.']);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>
