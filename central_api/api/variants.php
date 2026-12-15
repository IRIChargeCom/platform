<?php
/**
 * ===================================================================
 * API جستجو و فیلتر تنوع محصولات (Product Variants API)
 * ===================================================================
 * 
 * این فایل نقطه پایانی (Endpoint) برای جستجو و فیلتر کردن محصولات نهایی (SKUها) است.
 * این API ستون فقرات جستجوی وب‌سایت و هرگونه نیاز به یافتن محصولات را تشکیل می‌دهد.
 * 
 * ----------
 * نحوه استفاده (GET)
 * ----------
 * تمام پارامترها به صورت Query String در URL ارسال می‌شوند.
 * 
 * `GET /api/variants.php?search=صبا`
 *    تمام محصولاتی که نامشان شامل 'صبا' است را جستجو می‌کند.
 * 
 * `GET /api/variants.php?brand_id=1`
 *    تمام محصولات برند با شناسه 1 را فیلتر می‌کند.
 * 
 * `GET /api/variants.php?sales_type=WHOLESALE`
 *    فقط محصولات عمده را نمایش می‌دهد.
 * 
 * `GET /api/variants.php?brand_id=1&search=چرم`
 *    محصولات برند 1 که نامشان شامل 'چرم' است را جستجو می‌کند.
 *
 */

ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/cors.php';

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Max-Age: 3600");

require_once __DIR__ . '/auth_check.php';

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/ProductService.php'; // Changed to ProductService
require_once __DIR__ . '/../includes/RbacContext.php';

check_api_key([UI_API_KEY, WORDPRESS_PLUGIN_SECRET, LOCAL_AGENT_API_KEY]);

$database = new Database();
$db = $database->getConnection();

try {
$rbac = RbacContext::fromRequest($db, false);
$productService = new ProductService($db); // Changed to ProductService

$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
    case 'GET':
        if (!$rbac->isSystemContext()) {
            $rbac->requirePermission('product_search', ['oms_hub', 'oms_station_2', 'product_create', 'product_edit']);
        }
        $filters = $_GET;
        
        // Pagination logic
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 100;
        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $offset = ($page - 1) * $limit;

        // Remove pagination params from filters to avoid SQL injection or logic errors
        unset($filters['limit'], $filters['page'], $filters['offset']);

        // RBAC: Allowed Categories Filter
        $allowed_cats = [];
        if (isset($_GET['allowed_cats']) && $_GET['allowed_cats'] !== '') {
            $allowed_cats = array_map('intval', explode(',', $_GET['allowed_cats']));
            unset($filters['allowed_cats']); // Remove from generic filters
        }

        $variants = $productService->searchProducts($filters, $limit, $offset, $allowed_cats);
        if (is_array($variants)) {
            $variants = $rbac->sanitizeLegacyVariantsOrProducts($variants);
        }
        http_response_code(200);
        echo json_encode($variants);
        break;

    case 'DELETE':
        if (!$rbac->isSystemContext()) {
            $rbac->requirePermission('product_delete');
        }
        $data = json_decode(file_get_contents("php://input"));
        if (!empty($data->sku)) {
            if ($productService->deleteProduct($data->sku)) {
                http_response_code(200);
                echo json_encode(["message" => "Product variant deleted successfully."]);
            } else {
                http_response_code(503);
                echo json_encode(["message" => "Unable to delete product variant."]);
            }
        } else {
            http_response_code(400);
            echo json_encode(["message" => "SKU is required for deletion."]);
        }
        break;

    default:
        http_response_code(405);
        echo json_encode(["message" => "Method not allowed."]);
        break;
}
} catch (OmsDomainException $e) {
    http_response_code($e->getHttpStatus());
    echo json_encode(['success' => false, 'error_code' => $e->getErrorCode(), 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
?>