<?php
/**
 * API موجودی بسته‌های محصولات عمده (Bulk Pack Inventory)
 * - GET: لیست بسته‌های یک محصول عمده (برای انتخاب در فروش تک یا نمایش موجودی)
 * - POST: افزودن بسته؛ یا ثبت فروش تک از بسته؛ یا ثبت فروش بسته کامل
 * برای Pachin UI: مدیریت کامل بسته‌ها و فروش تک/عمده.
 */
ini_set('display_errors', 0);
error_reporting(E_ALL);

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");

require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/cors.php';
check_api_key([UI_API_KEY]);
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/BulkPackInventoryService.php';

try {
    $database = new Database();
    $db = $database->getConnection();
    if ($db === null) {
        http_response_code(500);
        echo json_encode(["message" => "خطا در اتصال به دیتابیس."]);
        exit();
    }

    $service = new BulkPackInventoryService($db);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $bulk_product_id = isset($_GET['bulk_product_id']) ? (int)$_GET['bulk_product_id'] : null;
        if (!$bulk_product_id) {
            http_response_code(400);
            echo json_encode(["message" => "bulk_product_id الزامی است."]);
            exit();
        }
        $warehouse_id = isset($_GET['warehouse_id']) && $_GET['warehouse_id'] !== '' ? (int)$_GET['warehouse_id'] : null;
        $packs = $service->listPacks($bulk_product_id, $warehouse_id);
        $total = $service->totalUnits($bulk_product_id, $warehouse_id);
        http_response_code(200);
        echo json_encode(['packs' => $packs, 'total_units' => $total], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($method === 'POST') {
        $data = json_decode(file_get_contents("php://input"), true);
        if (empty($data) || !is_array($data)) {
            http_response_code(400);
            echo json_encode(["message" => "داده ورودی نامعتبر است."]);
            exit();
        }

        $action = $data['action'] ?? 'add_packs';

        if ($action === 'add_packs') {
            $bulk_product_id = (int)($data['bulk_product_id'] ?? 0);
            $pack_size = (int)($data['pack_size'] ?? 0);
            $number_of_packs = (int)($data['number_of_packs'] ?? 1);
            $warehouse_id = isset($data['warehouse_id']) && $data['warehouse_id'] !== '' ? (int)$data['warehouse_id'] : null;
            $result = $service->addPacks($bulk_product_id, $pack_size, $number_of_packs, $warehouse_id);
        } elseif ($action === 'sell_single') {
            $pack_id = (int)($data['pack_id'] ?? 0);
            $quantity = (int)($data['quantity'] ?? 1);
            $result = $service->sellSingleFromPack($pack_id, $quantity);
        } elseif ($action === 'sell_full_pack') {
            $pack_id = (int)($data['pack_id'] ?? 0);
            $result = $service->sellFullPack($pack_id);
        } else {
            http_response_code(400);
            echo json_encode(["message" => "action نامعتبر. مجاز: add_packs, sell_single, sell_full_pack"]);
            exit();
        }

        if (!empty($result['success'])) {
            http_response_code(200);
            echo json_encode($result, JSON_UNESCAPED_UNICODE);
        } else {
            http_response_code(400);
            echo json_encode(array_merge($result, ['success' => false]), JSON_UNESCAPED_UNICODE);
        }
        exit();
    }

    http_response_code(405);
    echo json_encode(["message" => "متد مجاز نیست."]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["message" => "خطای سرور: " . $e->getMessage()]);
}
?>
