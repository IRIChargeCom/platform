<?php
/** 
 * ===================================================================
 * API مدیریت اتصالات تگ‌ها (Taggables API)
 * ===================================================================
 * 
 * این فایل دو کار اصلی انجام می‌دهد:
 * ۱. خواندن تگ‌های متصل به یک موجودیت (مثل یک محصول خاص)
 * ۲. همگام‌سازی (افزودن/حذف) تگ‌های یک موجودیت
 *
 * -------------------------------------------------------------------
 * ۱. متد GET: خواندن تگ‌های یک موجودیت
 * -------------------------------------------------------------------
 * `GET /api/taggables.php?taggable_type=variant&taggable_id=SKU-123`
 * خروجی: آرایه‌ای از تگ‌های متصل به محصول با SKU-123
 * مثال خروجی:
 * ```json
 * [
 *   { "id": 1, "name": "حراج" },
 *   { "id": 5, "name": "تابستانه" }
 * ]
 * ```
 * 
 * -------------------------------------------------------------------
 * ۲. متد POST: همگام‌سازی تگ‌های یک موجودیت
 * -------------------------------------------------------------------
 * `POST /api/taggables.php`
 * ورودی: یک آبجکت JSON شامل نوع و شناسه موجودیت و لیست جدید شناسه‌های تگ.
 * این عملیات، تمام تگ‌های قبلی را حذف و لیست جدید را جایگزین می‌کند.
 * مثال ورودی برای یک محصول:
 * ```json
 * {
 *   "taggable_type": "variant",
 *   "taggable_id": "SKU-123",
 *   "tag_ids": [1, 5, 8]
 * }
 * ```
 */

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST"); // Added GET

require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/cors.php';
check_api_key([UI_API_KEY]);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/TaggableService.php';

try {
    $database = new Database();
    $db = $database->getConnection();
    $service = new TaggableService($db);
    $method = $_SERVER['REQUEST_METHOD'];

    switch ($method) {
        case 'GET':
            $taggable_type = $_GET['taggable_type'] ?? null;
            $taggable_id = $_GET['taggable_id'] ?? null;

            if ($taggable_type && $taggable_id) {
                $tags = $service->getTagsForTaggable($taggable_type, $taggable_id);
                http_response_code(200);
                echo json_encode($tags);
            } else {
                http_response_code(400);
                echo json_encode(["message" => "پارامترهای taggable_type و taggable_id الزامی است."]);
            }
            break;

        case 'POST':
            $data = json_decode(file_get_contents("php://input"));
            if (!empty($data->taggable_type) && !empty($data->taggable_id) && isset($data->tag_ids) && is_array($data->tag_ids)) {
                if ($service->syncTags($data->taggable_type, $data->taggable_id, $data->tag_ids)) {
                    http_response_code(200);
                    echo json_encode(["message" => "تگ‌ها با موفقیت همگام‌سازی شدند."]);
                } else {
                    http_response_code(500);
                    echo json_encode(["message" => "خطا در همگام‌سازی تگ‌ها."]);
                }
            } else {
                http_response_code(400);
                echo json_encode(["message" => "داده‌های ورودی ناقص یا نامعتبر است."]);
            }
            break;

        default:
            http_response_code(405);
            echo json_encode(["message" => "متد نامعتبر است."]);
            break;
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["message" => "خطای سرور: " . $e->getMessage()]);
}
?>
