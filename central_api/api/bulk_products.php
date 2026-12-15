<?php
/**
 * API محصولات عمده (Bulk Products)
 * - GET: لیست با فیلتر product_id, search, sync_status و صفحه‌بندی
 * - POST: ایجاد/ویرایش محصول عمده (وابسته به والد محصول متغیر؛ مثلاً شیما استانبول 40-44)
 * - DELETE: حذف با ?id=
 * این محصولات به وردپرس ارسال نمی‌شوند و بخش عمده در سایت وردپرس جدا است.
 * تگ‌ها: از api/taggables.php با taggable_type=bulk و taggable_id=<شناسه عددی محصول عمده> استفاده کنید.
 */
ini_set('display_errors', 0);
error_reporting(E_ALL);

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, DELETE");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");

require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/cors.php';
check_api_key([UI_API_KEY]);
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/BulkProductService.php';
require_once __DIR__ . '/../models/BulkProduct.php';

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
        if (!empty($_GET['id'])) {
            $one = $service->getById((int)$_GET['id']);
            if ($one) {
                http_response_code(200);
                echo json_encode($one, JSON_UNESCAPED_UNICODE);
            } else {
                http_response_code(404);
                echo json_encode(["message" => "محصول عمده یافت نشد."]);
            }
            exit();
        }
        $filters = [];
        if (!empty($_GET['product_id'])) {
            $filters['product_id'] = (int)$_GET['product_id'];
        }
        if (!empty($_GET['search'])) {
            $filters['search'] = trim($_GET['search']);
        }
        if (!empty($_GET['sync_status'])) {
            $filters['sync_status'] = $_GET['sync_status'];
        }
        if (isset($_GET['allow_single_sale']) && $_GET['allow_single_sale'] !== '') {
            $filters['allow_single_sale'] = $_GET['allow_single_sale'];
        }
        $limit = isset($_GET['limit']) ? min(500, (int)$_GET['limit']) : 100;
        $offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;
        $with_computed_single_price = !empty($_GET['with_computed_single_price']);

        $list = $service->list($filters, $limit, $offset, $with_computed_single_price);
        http_response_code(200);
        echo json_encode($list, JSON_UNESCAPED_UNICODE);

    } elseif ($method === 'POST') {
        $data = json_decode(file_get_contents("php://input"), true);
        if (empty($data) || !is_array($data)) {
            http_response_code(400);
            echo json_encode(["message" => "داده ورودی نامعتبر است."]);
            exit();
        }

        $bulk = new BulkProduct();
        $bulk->id = !empty($data['id']) ? (int)$data['id'] : null;
        $bulk->product_id = isset($data['product_id']) && $data['product_id'] !== '' && $data['product_id'] !== null ? (int)$data['product_id'] : null;
        $bulk->category_id = isset($data['category_id']) && $data['category_id'] !== '' && $data['category_id'] !== null ? (int)$data['category_id'] : null;
        $bulk->brand_id = isset($data['brand_id']) && $data['brand_id'] !== '' && $data['brand_id'] !== null ? (int)$data['brand_id'] : null;
        $bulk->name = trim($data['name'] ?? '');
        $bulk->sku = trim($data['sku'] ?? '');
        $bulk->wholesale_selling_price = isset($data['wholesale_selling_price']) ? (float)$data['wholesale_selling_price'] : null;
        $bulk->purchase_price = isset($data['purchase_price']) ? (float)$data['purchase_price'] : null;
        $bulk->ItemCode = !empty($data['ItemCode']) ? (int)$data['ItemCode'] : null;
        $bulk->default_accounting_warehouse_id = !empty($data['default_accounting_warehouse_id']) ? (int)$data['default_accounting_warehouse_id'] : null;
        $bulk->description = isset($data['description']) ? trim($data['description']) : null;
        $bulk->sync_status = !empty($data['sync_status']) ? $data['sync_status'] : 'PENDING_SYNC';
        $bulk->allow_single_sale = !empty($data['allow_single_sale']);
        $bulk->single_price_type = isset($data['single_price_type']) && in_array($data['single_price_type'], ['percent', 'fixed'], true) ? $data['single_price_type'] : null;
        $bulk->single_price_value = isset($data['single_price_value']) && $data['single_price_value'] !== '' ? (float)$data['single_price_value'] : null;

        $result = $service->createOrUpdate($bulk);
        if (!empty($result['success'])) {
            http_response_code($result['id'] ? 200 : 201);
            echo json_encode($result, JSON_UNESCAPED_UNICODE);
        } else {
            http_response_code(400);
            echo json_encode(["message" => $result['error'] ?? 'خطا در ذخیره.', "success" => false], JSON_UNESCAPED_UNICODE);
        }

    } elseif ($method === 'DELETE') {
        $id = isset($_GET['id']) ? (int)$_GET['id'] : null;
        if (!$id) {
            http_response_code(400);
            echo json_encode(["message" => "پارامتر id الزامی است."]);
            exit();
        }
        if ($service->delete($id)) {
            http_response_code(200);
            echo json_encode(["message" => "محصول عمده حذف شد."]);
        } else {
            http_response_code(404);
            echo json_encode(["message" => "محصول عمده یافت نشد یا خطا در حذف."]);
        }

    } else {
        http_response_code(405);
        echo json_encode(["message" => "متد مجاز نیست."]);
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["message" => "خطای سرور: " . $e->getMessage()]);
}
?>
