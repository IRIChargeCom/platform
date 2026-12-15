<?php
/**
 * ===================================================================
 * API مدیریت تگ‌ها (Tags API) - نسخه ۲.۰ گسترش یافته
 * ===================================================================
 * 
 * این نقطه پایانی (Endpoint) برای مدیریت تگ‌ها و فیلترها در سراسر سیستم است.
 * پشتیبانی از:
 * ۱. انواع تگ‌ها (tag_type مانند gender, style, usage, material, brand, color, size و غیره)
 * ۲. آدرس Slug برای فیلترهای URL
 * ۳. اولویت‌بندی مرتب‌سازی (sort_order)
 * ۴. نگاشت به ویژگی‌های ووکامرس (woo_attribute_id)
 * 
 * ----------
 * ۱. دریافت تگ‌ها (GET)
 * ----------
 * `GET /api/tags.php`
 *    لیست تمام تگ‌ها.
 * 
 * `GET /api/tags.php?tag_type=gender`
 *    فقط تگ‌های مربوط به یک نوع خاص (مثلاً جنسیت، مدل، جنس).
 * 
 * `GET /api/tags.php?types=1`
 *    لیست تمام انواع تگ‌های ثبت‌شده و موجود در سیستم.
 * 
 * `GET /api/tags.php?id=1`
 *    اطلاعات تگ با شناسه 1.
 * 
 * ----------
 * ۲. ایجاد تگ جدید (POST)
 * ----------
 * `POST /api/tags.php`
 * {
 *   "name": "کراس‌بادی",
 *   "tag_type": "style",
 *   "slug": "crossbody",
 *   "sort_order": 1,
 *   "woo_attribute_id": null
 * }
 * 
 * ----------
 * ۳. ویرایش تگ (PUT)
 * ----------
 * `PUT /api/tags.php?id=1`
 * 
 * ----------
 * ۴. حذف تگ (DELETE)
 * ----------
 * `DELETE /api/tags.php?id=1`
 */

ini_set('display_errors', 1);
error_reporting(E_ALL);

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE");
header("Access-Control-Allow-Headers: Content-Type");

require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/cors.php';
check_api_key([UI_API_KEY]);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../models/Tag.php';
require_once __DIR__ . '/../services/TagService.php';

try {
    $database = new Database();
    $db = $database->getConnection();
    $service = new TagService($db);
    $method = $_SERVER['REQUEST_METHOD'];
    $id = isset($_GET['id']) ? (int)$_GET['id'] : null;

    switch ($method) {
        case 'GET':
            if ($id) {
                $result = $service->getTagById($id);
                if ($result) {
                    http_response_code(200);
                    echo json_encode($result);
                } else {
                    http_response_code(404);
                    echo json_encode(["message" => "تگ مورد نظر یافت نشد."]);
                }
            } elseif (isset($_GET['types']) && (int)$_GET['types'] === 1) {
                // لیست انواع تگ‌های متمایز موجود در سیستم
                $types = $service->getTagTypes();
                http_response_code(200);
                echo json_encode($types);
            } else {
                $tagType = isset($_GET['tag_type']) ? trim($_GET['tag_type']) : null;
                $result = $service->getAllTags($tagType);
                http_response_code(200);
                echo json_encode($result);
            }
            break;

        case 'POST':
            $data = json_decode(file_get_contents("php://input"));
            if (!empty($data->name)) {
                $result = $service->createTag($data);
                if ($result instanceof Tag) {
                    http_response_code(201);
                    echo json_encode($result);
                } else {
                    http_response_code(409);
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
            if (!empty($data->name)) {
                $res = $service->updateTag($id, $data);
                if ($res === true) {
                    http_response_code(200);
                    echo json_encode(["message" => "تگ با موفقیت آپدیت شد."]);
                } else {
                    http_response_code(400);
                    echo json_encode(is_array($res) ? $res : ["message" => "امکان آپدیت وجود ندارد."]);
                }
            } else {
                http_response_code(400);
                echo json_encode(["message" => "داده ورودی (name) ناقص است."]);
            }
            break;

        case 'DELETE':
            if (!$id) { 
                http_response_code(400); 
                echo json_encode(["message" => "شناسه (id) مشخص نشده است."]); 
                break; 
            }
            if ($service->deleteTag($id)) {
                http_response_code(200);
                echo json_encode(["message" => "تگ با موفقیت حذف شد."]);
            } else {
                http_response_code(503);
                echo json_encode(["message" => "امکان حذف وجود ندارد."]);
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