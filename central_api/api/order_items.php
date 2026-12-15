<?php
/**
 * API دریافت آیتم‌های یک سفارش
 * GET /api/order_items.php?order_id=123
 */

require_once __DIR__ . '/cors.php';
header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../repositories/OrderItemRepository.php';
require_once __DIR__ . '/../includes/RbacContext.php';

check_api_key([UI_API_KEY, WORDPRESS_PLUGIN_SECRET, LOCAL_AGENT_API_KEY]);

$database = new Database();
$db = $database->getConnection();
$rbac = RbacContext::fromRequest($db, false);
if (!$rbac->isSystemContext()) {
    $rbac->requirePermission('orders_manage', ['oms_hub', 'snapp_orders'], 'شما مجوز مشاهده اقلام سفارشات را ندارید.');
}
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
    if (is_array($items)) {
        $items = $rbac->sanitizeOmsResponse(['items' => $items], $db)['items'];
    }
    
    http_response_code(200);
    echo json_encode($items);

} else {
    http_response_code(405);
    echo json_encode(["message" => "Method not allowed."]);
}
?>