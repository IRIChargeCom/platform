<?php
/**
 * API محصولات عمده در انتظار همگام‌سازی با حسابداری
 * فقط برای مامور/سیستم حسابداری محلی استفاده می‌شود.
 * این محصولات به وردپرس ارسال نمی‌شوند و بخش عمده در سایت وردپرس کاملاً جدا است.
 */
ini_set('display_errors', 0);
error_reporting(E_ALL);

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET");

require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/cors.php';
check_api_key([LOCAL_AGENT_API_KEY, UI_API_KEY]);
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/BulkProductService.php';

try {
    $database = new Database();
    $db = $database->getConnection();
    if ($db === null) {
        http_response_code(500);
        echo json_encode(["message" => "خطا در اتصال به دیتابیس."]);
        exit();
    }

    $service = new BulkProductService($db);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $limit = isset($_GET['limit']) ? min(500, (int)$_GET['limit']) : 100;
        $products = $service->getBulkProductsForSync($limit);
        http_response_code(200);
        echo json_encode($products, JSON_UNESCAPED_UNICODE);
    } else {
        http_response_code(405);
        echo json_encode(["message" => "فقط GET مجاز است."]);
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["message" => "خطای سرور: " . $e->getMessage()]);
}
?>
