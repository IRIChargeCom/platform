<?php
/**
 * ===================================================================
 * API مدیریت تگ‌های فیلتر اختصاصی دسته‌بندی‌ها (Category Tags API)
 * ===================================================================
 * 
 * این نقطه پایانی (Endpoint) مشخص می‌کند چه ویژگی‌ها یا تگ‌هایی
 * به عنوان فیلتر (Faceted Navigation) برای هر دسته‌بندی و زیرمجموعه‌های آن مجاز هستند.
 * 
 * ویژگی کلیدی:
 * زیردسته‌ها به صورت خودکار تگ‌های فیلتر دسته والد خود را به ارث می‌برند
 * به همراه تگ‌های اختصاصی که خودشان دارند.
 * 
 * ----------
 * ۱. مشاهده تگ‌های مجاز یک دسته‌بندی (GET)
 * ----------
 * `GET /api/category_tags.php?category_id=7`
 *    لیست تگ‌های این دسته (شامل تگ‌های مستقیم + تگ‌های ارث‌بری شده از والد)
 * 
 * `GET /api/category_tags.php?category_id=7&inherited=0`
 *    فقط تگ‌های مستقیمی که برای خود این دسته‌بندی تعریف شده‌اند.
 * 
 * `GET /api/category_tags.php?category_id=7&facets=1`
 *    خروجی به صورت گروه‌بندی شده چندبعدی (Faceted Filter) بر اساس نوع تگ
 *    (مثل gender, style, usage, material, brand) برای رندر سریع فیلترهای صفحه دسته‌بندی.
 * 
 * ----------
 * ۲. همگام‌سازی یا افزودن تگ به دسته‌بندی (POST)
 * ----------
 * الف) همگام‌سازی و جایگزینی کل تگ‌های یک دسته:
 * `POST /api/category_tags.php`
 * {
 *   "category_id": 7,
 *   "tag_ids": [1, 2, 5, 8]
 * }
 * 
 * ب) افزودن یا آپدیت ترتیب یک تگ به صورت منفرد:
 * `POST /api/category_tags.php`
 * {
 *   "action": "add",
 *   "category_id": 7,
 *   "tag_id": 12,
 *   "sort_order": 0
 * }
 * 
 * ----------
 * ۳. حذف اتصال یک تگ از دسته‌بندی (DELETE)
 * ----------
 * `DELETE /api/category_tags.php?category_id=7&tag_id=12`
 */

ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/cors.php';

header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/auth_check.php';
check_api_key([UI_API_KEY]);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/CategoryTagService.php';

try {
    $database = new Database();
    $db = $database->getConnection();
    $service = new CategoryTagService($db);
    $method = $_SERVER['REQUEST_METHOD'];

    switch ($method) {
        case 'GET':
            $categoryId = isset($_GET['category_id']) ? (int)$_GET['category_id'] : null;
            if (!$categoryId) {
                http_response_code(400);
                echo json_encode(["message" => "ارسال شناسه دسته‌بندی (category_id) الزامی است."]);
                break;
            }

            $isFacets = isset($_GET['facets']) && (int)$_GET['facets'] === 1;
            $includeInherited = !isset($_GET['inherited']) || (int)$_GET['inherited'] === 1;

            if ($isFacets) {
                $result = $service->getCategoryFacetedFilters($categoryId);
            } else {
                $result = $service->getTagsForCategory($categoryId, $includeInherited);
            }

            http_response_code(200);
            echo json_encode($result);
            break;

        case 'POST':
            $data = json_decode(file_get_contents("php://input"));
            if (!$data || empty($data->category_id)) {
                http_response_code(400);
                echo json_encode(["message" => "پارامتر category_id الزامی است."]);
                break;
            }

            $categoryId = (int)$data->category_id;
            $action = $data->action ?? 'sync';

            if ($action === 'add') {
                if (empty($data->tag_id)) {
                    http_response_code(400);
                    echo json_encode(["message" => "پارامتر tag_id الزامی است."]);
                    break;
                }
                $sortOrder = isset($data->sort_order) ? (int)$data->sort_order : 0;
                $ok = $service->addTagToCategory($categoryId, (int)$data->tag_id, $sortOrder);
                if ($ok) {
                    http_response_code(200);
                    echo json_encode(["message" => "تگ با موفقیت به دسته‌بندی اضافه شد."]);
                } else {
                    http_response_code(500);
                    echo json_encode(["message" => "خطا در افزودن تگ به دسته‌بندی."]);
                }
            } else {
                // حالت پیش‌فرض: همگام‌سازی کامل
                if (!isset($data->tag_ids) || !is_array($data->tag_ids)) {
                    http_response_code(400);
                    echo json_encode(["message" => "ارسال آرایه tag_ids برای همگام‌سازی الزامی است."]);
                    break;
                }

                $ok = $service->syncCategoryTags($categoryId, $data->tag_ids);
                if ($ok) {
                    http_response_code(200);
                    echo json_encode(["message" => "تگ‌های دسته‌بندی با موفقیت همگام‌سازی شدند."]);
                } else {
                    http_response_code(500);
                    echo json_encode(["message" => "خطا در همگام‌سازی تگ‌های دسته‌بندی."]);
                }
            }
            break;

        case 'DELETE':
            $categoryId = isset($_GET['category_id']) ? (int)$_GET['category_id'] : null;
            $tagId = isset($_GET['tag_id']) ? (int)$_GET['tag_id'] : null;

            if (!$categoryId || !$tagId) {
                http_response_code(400);
                echo json_encode(["message" => "پارامترهای category_id و tag_id الزامی هستند."]);
                break;
            }

            if ($service->removeTagFromCategory($categoryId, $tagId)) {
                http_response_code(200);
                echo json_encode(["message" => "اتصال تگ با موفقیت از دسته‌بندی حذف شد."]);
            } else {
                http_response_code(500);
                echo json_encode(["message" => "خطا در حذف تگ از دسته‌بندی."]);
            }
            break;

        default:
            http_response_code(405);
            echo json_encode(["message" => "متد درخواست نامعتبر است."]);
            break;
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["message" => "خطای سرور: " . $e->getMessage()]);
}
?>
