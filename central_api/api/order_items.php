<?php
/**
 * API دریافت آیتم‌های یک سفارش
 * GET /api/order_items.php?order_id=123
 */

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET");
header("Access-Control-Max-Age: 3600");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");

require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../repositories/OrderItemRepository.php';

$database = new Database();
$db = $database->getConnection();
$orderItemRepository = new OrderItemRepository($db);

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    if (!isset($_GET['order_id'])) {
        http_response_code(400);
        echo json_encode(["message" => "Missing order_id parameter."]);
        exit();
    }

    $orderId = $_GET['order_id'];
    $items = $orderItemRepository->findByOrderId($orderId);
    
    http_response_code(200);
    echo json_encode($items);

} else {
    http_response_code(405);
    echo json_encode(["message" => "Method not allowed."]);
}
?>