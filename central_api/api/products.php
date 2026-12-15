<?php
// api/products.php - نسخه عیب‌یاب

// --- بخش عیب‌یابی: این کدها جزئیات خطا را به جای خطای 500 نمایش می‌دهند ---
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
// --- پایان بخش عیب‌یابی ---

require_once __DIR__ . '/cors.php';
header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/auth_check.php';

// فراخوانی فایل‌های مورد نیاز با مسیردهی امن و بررسی وجود فایل
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/ProductService.php';
require_once __DIR__ . '/../includes/RbacContext.php';

check_api_key([UI_API_KEY, WORDPRESS_PLUGIN_SECRET, LOCAL_AGENT_API_KEY]);

try {
    $database = new Database();
    $db = $database->getConnection();

    if ($db === null) {
        http_response_code(500);
        echo json_encode(["message" => "خطا در اتصال به دیتابیس."]);
        exit();
    }

    $rbac = RbacContext::fromRequest($db, false);
    $productService = new ProductService($db);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        if (!$rbac->isSystemContext()) {
            $rbac->requirePermission('product_search', ['oms_hub', 'oms_station_2', 'product_create', 'product_edit']);
        }
        // Sanitize and build filters from $_GET parameters
        $filters = [];
        if (isset($_GET['sku'])) {
            $filters['sku'] = filter_var($_GET['sku'], FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        }
        if (isset($_GET['name'])) {
            $filters['name'] = filter_var($_GET['name'], FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        }
        if (isset($_GET['brand_id'])) {
            $filters['brand_id'] = filter_var($_GET['brand_id'], FILTER_VALIDATE_INT);
        }
        if (isset($_GET['model_id'])) {
            $filters['model_id'] = filter_var($_GET['model_id'], FILTER_VALIDATE_INT);
        }
        // Add more filters as needed

        $products = $productService->searchProducts($filters);
        if (is_array($products)) {
            $products = $rbac->sanitizeLegacyVariantsOrProducts($products);
        }
        
        http_response_code(200);
        echo json_encode($products);

    } elseif ($method === 'POST') {
        if (!$rbac->isSystemContext()) {
            $rbac->requirePermission('product_create', ['product_edit']);
        }
        $data = json_decode(file_get_contents("php://input"));

        // Basic validation for single product creation
        if (empty($data->brand_id) || empty($data->model_id) || empty($data->color_id) || empty($data->category_id) || !isset($data->size)) {
            http_response_code(400);
            echo json_encode(["message" => "داده‌های ورودی برای ایجاد محصول ناقص است."]);
            exit();
        }

        // Use importProductsBatch for single product creation, wrapping data in an array
        $result = $productService->importProductsBatch([$data]);

        if ($result['success']) {
            http_response_code(201);
            echo json_encode($result);
        } else {
            http_response_code(500);
            echo json_encode(["message" => "Unable to create product.", "error" => $result['error'], "details" => $result['details']]);
        }

    } else {
        http_response_code(405);
        echo json_encode(["message" => "متد درخواست نامعتبر است. فقط GET و POST مجاز هستند."]);
    }

} catch (Exception $e) {
    // این بخش هر خطای پیش‌بینی نشده‌ای را با جزئیات کامل نمایش می‌دهد
    http_response_code(500);
    echo json_encode([
        "message" => "یک خطای استثنایی در سرور رخ داد: " . $e->getMessage(),
        "file" => $e->getFile(),
        "line" => $e->getLine(),
        "trace" => $e->getTraceAsString()
    ]);
}
?>

