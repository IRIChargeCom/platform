<?php
/**
 * ===================================================================
 * API محصولات در انتظار همگام‌سازی (Products to Sync API)
 * ===================================================================
 * 
 * این نقطه پایانی توسط مامور محلی (Local Agent) فراخوانی می‌شود تا لیستی از محصولات
 * جدیدی که باید در سیستم حسابداری محلی ایجاد شوند را دریافت کند.
 * 
 * -------------------------------------------------------------------
 * متد GET: دریافت لیست محصولات
 * -------------------------------------------------------------------
 * `GET /api/products_to_sync.php?limit=50`
 * 
 * - **پارامترها:**
 *   - `limit` (اختیاری): حداکثر تعداد محصولاتی که باید بازگردانده شوند. پیش‌فرض: 100.
 * 
 * - **عملکرد:**
 *   1. لیست محصولاتی که `sync_status` آن‌ها `PENDING_SYNC` است را پیدا می‌کند.
 *   2. لیست محصولات را به همراه تمام جزئیات لازم برای ایجاد در سیستم حسابداری (شامل `default_accounting_warehouse_id`)، بازمی‌گرداند.
 * 
 * - **خروجی موفق (کد 200):**
 *   آرایه‌ای از آبجکت‌های محصول، هر کدام شامل SKU، نام کامل، برند، مدل، رنگ، سایز و `default_accounting_warehouse_id`.
 *   مثال:
 *   ```json
 *   [
 *     {
 *       "sku": "SHM-10-10-410",
 *       "full_name": "شیما مدل 10 مشکی 410",
 *       "brand_name": "شیما",
 *       "model_name": "مدل 10",
 *       "color_name": "مشکی",
 *       "size": "410",
 *       "sync_status": "PENDING_SYNC",
 *       "default_accounting_warehouse_id": 1
 *     }
 *   ]
 *   ```
 */

ini_set('display_errors', 1);
error_reporting(E_ALL);

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET");

require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/cors.php';
check_api_key([LOCAL_AGENT_API_KEY, UI_API_KEY]);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../models/ProductVariant.php'; // Model for type hinting
require_once __DIR__ . '/../services/ProductService.php';

try {
    $database = new Database();
    $db = $database->getConnection();

    if ($db === null) {
        http_response_code(500);
        echo json_encode(["message" => "خطا در اتصال به دیتابیس."]);
        exit();
    }
    
    $productService = new ProductService($db);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 100;
        $products = $productService->getProductsForSync($limit);
        
        http_response_code(200);
        echo json_encode($products);

    } else {
        http_response_code(405);
        echo json_encode(["message" => "متد درخواست نامعتبر است. فقط GET پشتیبانی می‌شود."]);
    }

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        "message" => "یک خطای استثنایی در سرور رخ داد.",
        "error" => $e->getMessage()
    ]);
}
?>
