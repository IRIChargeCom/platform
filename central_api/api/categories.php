<?php
/**
 * ===================================================================
 * API مدیریت دسته‌بندی‌ها (Categories API) - نسخه ۲.۰ گسترش یافته
 * ===================================================================
 * 
 * این نقطه پایانی (Endpoint) برای تمامی عملیات CRUD دسته‌بندی‌ها،
 * ساختار درختی سلسله‌مراتبی، و انتقال کالاها بین دسته‌ها طراحی شده است.
 * کاملاً ماژولار و سازگار با سیستم‌های هوش مصنوعی (MCP Server).
 * 
 * ----------
 * ۱. دریافت دسته‌بندی‌ها (GET)
 * ----------
 * `GET /api/categories.php`
 *    لیست تمام دسته‌بندی‌ها به صورت فلت.
 * 
 * `GET /api/categories.php?tree=1`
 *    ساختار درختی کامل (سلسله‌مراتبی والد و فرزندان) را بازمی‌گرداند.
 * 
 * `GET /api/categories.php?id=1`
 *    اطلاعات پایه دسته‌بندی با شناسه 1 را برمی‌گرداند.
 * 
 * `GET /api/categories.php?id=1&details=1`
 *    اطلاعات تفصیلی شامل مسیر اجداد (Breadcrumb)، فرزندان،
 *    تگ‌های فیلتر اختصاصی و ارث‌بری شده، و آمار تعداد کالاها.
 * 
 * ----------
 * ۲. ایجاد دسته‌بندی یا عملیات انتقال (POST)
 * ----------
 * الف) ایجاد دسته جدید:
 * `POST /api/categories.php`
 * {
 *   "name": "کیف ورزشی",
 *   "parent_id": 7,
 *   "slug": "bags/sports-bags",
 *   "meta_title": "خرید انواع کیف ورزشی",
 *   "meta_description": "بهترین قیمت کیف ورزشی مردانه و زنانه",
 *   "category_description": "متن غنی ۱۵۰ تا ۳۰۰ کلمه برای سئو...",
 *   "seo_noindex": 0,
 *   "tag_ids": [1, 2, 8] // تگ‌های فیلتر مجاز برای این دسته
 * }
 * 
 * ب) انتقال کالاها بین دسته‌بندی‌ها:
 * `POST /api/categories.php?action=move_products`
 * {
 *   "from_category_id": 7,
 *   "to_category_id": 12,
 *   "product_ids": [101, 102] // اختیاری: در صورت خالی بودن، تمام کالاهای دسته مبدا منتقل می‌شوند
 * }
 * 
 * ج) جابجایی شاخه دسته‌بندی (تغییر والد):
 * `POST /api/categories.php?action=change_parent`
 * {
 *   "category_id": 12,
 *   "new_parent_id": 7 // یا null برای تبدیل به دسته ریشه
 * }
 * 
 * ----------
 * ۳. ویرایش یک دسته‌بندی موجود (PUT)
 * ----------
 * `PUT /api/categories.php?id=1`
 * 
 * ----------
 * ۴. حذف یک دسته‌بندی (DELETE)
 * ----------
 * `DELETE /api/categories.php?id=1`
 *    (در صورت داشتن کالا یا زیردسته، ابتدا پیام خطا برمی‌گرداند تا داده‌ها از دست نروند)
 */

ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/cors.php';

header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/auth_check.php';
check_api_key([UI_API_KEY, WORDPRESS_PLUGIN_SECRET]);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../models/Category.php';
require_once __DIR__ . '/../services/CategoryService.php';

try {
    $database = new Database();
    $db = $database->getConnection();
    $service = new CategoryService($db);
    $method = $_SERVER['REQUEST_METHOD'];
    $id = isset($_GET['id']) ? (int)$_GET['id'] : null;
    $action = isset($_GET['action']) ? trim($_GET['action']) : '';

    switch ($method) {
        case 'GET':
            if ($id) {
                $withSchema = isset($_GET['schema']) && (int)$_GET['schema'] === 1;
                $withDetails = isset($_GET['details']) && (int)$_GET['details'] === 1;
                if ($withSchema) {
                    $result = $service->resolveEffectiveFormSchema($id);
                } else {
                    $result = $withDetails ? $service->getCategoryDetails($id) : $service->getCategoryById($id);
                }
                if ($result) {
                    http_response_code(200);
                    echo json_encode($result);
                } else {
                    http_response_code(404);
                    echo json_encode(["message" => "دسته‌بندی مورد نظر یافت نشد."]);
                }
            } else {
                $isTree = isset($_GET['tree']) && (int)$_GET['tree'] === 1;
                $onlyActive = isset($_GET['active']) && (int)$_GET['active'] === 1;
                $result = $isTree ? $service->getCategoryTree(null, $onlyActive) : $service->getAllCategories($onlyActive);
                http_response_code(200);
                echo json_encode($result);
            }
            break;

        case 'POST':
            $data = json_decode(file_get_contents("php://input"));

            // عملیات ویژه: انتقال کالاها
            if ($action === 'move_products') {
                if (empty($data->from_category_id) || empty($data->to_category_id)) {
                    http_response_code(400);
                    echo json_encode(["message" => "مشخص کردن from_category_id و to_category_id الزامی است."]);
                    break;
                }
                $productIds = !empty($data->product_ids) && is_array($data->product_ids) ? $data->product_ids : null;
                $res = $service->moveProducts((int)$data->from_category_id, (int)$data->to_category_id, $productIds);
                if (isset($res['error'])) {
                    http_response_code(400);
                    echo json_encode($res);
                } else {
                    http_response_code(200);
                    echo json_encode($res);
                }
                break;
            }

            // عملیات ویژه: تغییر والد دسته‌بندی
            if ($action === 'change_parent') {
                if (empty($data->category_id)) {
                    http_response_code(400);
                    echo json_encode(["message" => "مشخص کردن category_id الزامی است."]);
                    break;
                }
                $newParentId = isset($data->new_parent_id) ? (int)$data->new_parent_id : null;
                $res = $service->changeCategoryParent((int)$data->category_id, $newParentId);
                if (isset($res['error'])) {
                    http_response_code(400);
                    echo json_encode($res);
                } else {
                    http_response_code(200);
                    echo json_encode($res);
                }
                break;
            }

            // ایجاد دسته‌بندی جدید
            if (!empty($data->name)) {
                $result = $service->createCategory($data);
                if ($result instanceof Category) {
                    http_response_code(201);
                    echo json_encode($result);
                } else {
                    http_response_code(400);
                    echo json_encode($result);
                }
            } else {
                http_response_code(400);
                echo json_encode(["message" => "داده ورودی (name) ناقص است."]);
            }
            break;

        case 'PUT':
            if (!$id) { 
                http_response_code(400); 
                echo json_encode(["message" => "شناسه (id) مشخص نشده است."]); 
                break; 
            }
            $data = json_decode(file_get_contents("php://input"));
            if ($data) {
                $res = $service->updateCategory($id, $data);
                if ($res === true) {
                    http_response_code(200);
                    echo json_encode(["message" => "دسته‌بندی با موفقیت آپدیت شد."]);
                } else {
                    http_response_code(400);
                    echo json_encode(is_array($res) ? $res : ["message" => "امکان آپدیت وجود ندارد."]);
                }
            } else {
                http_response_code(400);
                echo json_encode(["message" => "داده‌های ارسالی نامعتبر است."]);
            }
            break;

        case 'DELETE':
            if (!$id) { 
                http_response_code(400); 
                echo json_encode(["message" => "شناسه (id) مشخص نشده است."]); 
                break; 
            }
            $deleteResult = $service->deleteCategory($id);
            if ($deleteResult === true) {
                http_response_code(200);
                echo json_encode(["message" => "دسته‌بندی با موفقیت حذف شد."]);
            } else {
                http_response_code(400);
                echo json_encode(is_array($deleteResult) ? $deleteResult : ["message" => "امکان حذف این دسته‌بندی وجود ندارد."]);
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