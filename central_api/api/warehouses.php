<?php
/**
 * API مدیریت انبارها (Warehouses API)
 */

ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/cors.php'; // Added CORS

header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/auth_check.php';

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/WarehouseService.php';

check_api_key([UI_API_KEY, WORDPRESS_PLUGIN_SECRET, LOCAL_AGENT_API_KEY]);

try {
    $database = new Database();
    $db = $database->getConnection();
    $service = new WarehouseService($db);
    $method = $_SERVER['REQUEST_METHOD'];
    $id = isset($_GET['id']) ? (int)$_GET['id'] : null;

    switch ($method) {
        case 'GET':
            $is_linked_filter = isset($_GET['is_linked_to_accounting']) ? filter_var($_GET['is_linked_to_accounting'], FILTER_VALIDATE_BOOLEAN) : null;

            if ($id) {
                $result = $service->getWarehouseById($id);
            } elseif ($is_linked_filter !== null) {
                $result = $service->getLinkedToAccountingWarehouses();
            } else {
                $result = $service->getAllWarehouses();
            }
            
            if ($id && !$result) {
                http_response_code(404);
                echo json_encode(["message" => "انباری با این شناسه یافت نشد."]);
            } else {
                http_response_code(200);
                echo json_encode($result ?: []); // Return empty array if result is false or null
            }
            break;

        case 'POST':
            $data = json_decode(file_get_contents("php://input"));
            if (!empty($data->name) && isset($data->is_linked_to_accounting)) {
                $newWarehouse = $service->createWarehouse($data->name, (bool)$data->is_linked_to_accounting);
                if ($newWarehouse) {
                    http_response_code(201);
                    echo json_encode($newWarehouse);
                } else {
                    http_response_code(503);
                    echo json_encode(["message" => "امکان ایجاد انبار وجود ندارد."]);
                }
            } else {
                http_response_code(400);
                echo json_encode(["message" => "داده‌های ورودی (name, is_linked_to_accounting) ناقص است."]);
            }
            break;

        case 'PUT':
            if (!$id) { http_response_code(400); echo json_encode(["message" => "شناسه انبار (id) مشخص نشده است."]); break; }
            $data = json_decode(file_get_contents("php://input"));
            if (!empty($data->name) && isset($data->is_linked_to_accounting)) {
                if ($service->updateWarehouse($id, $data->name, (bool)$data->is_linked_to_accounting)) {
                    http_response_code(200);
                    echo json_encode(["message" => "انبار با موفقیت به‌روزرسانی شد."]);
                } else {
                    http_response_code(503);
                    echo json_encode(["message" => "امکان به‌روزرسانی انبار وجود ندارد."]);
                }
            } else {
                http_response_code(400);
                echo json_encode(["message" => "داده‌های ورودی ناقص است."]);
            }
            break;

        case 'DELETE':
            if (!$id) { http_response_code(400); echo json_encode(["message" => "شناسه انبار (id) مشخص نشده است."]); break; }
            if ($service->deleteWarehouse($id)) {
                http_response_code(200);
                echo json_encode(["message" => "انبار با موفقیت حذف شد."]);
            } else {
                http_response_code(503);
                echo json_encode(["message" => "امکان حذف انبار وجود ندارد."]);
            }
            break;
        
        default:
            http_response_code(405);
            echo json_encode(["message" => "متد درخواست نامعتبر است."]);
            break;
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["message" => "خطای داخلی سرور: " . $e->getMessage()]);
}
?>