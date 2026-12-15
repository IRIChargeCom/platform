<?php
/**
 * ===================================================================
 * API مدیریت تگ‌های یک محصول (Product Tags API)
 * ===================================================================
 * 
 * این فایل نقطه پایانی (Endpoint) برای مدیریت ارتباط بین محصولات و تگ‌ها است.
 * 
 * ----------
 * ۱. مشاهده تگ‌های یک محصول (GET)
 * ----------
 * `GET /api/product_tags.php?product_id=100`
 *    لیست تمام تگ‌های متصل به محصول با شناسه 100 را برمی‌گرداند.
 * 
 * ----------
 * ۲. همگام‌سازی تگ‌های یک محصول (POST)
 * ----------
 * `POST /api/product_tags.php?product_id=100`
 *    این متد لیست تگ‌های یک محصول را با لیست جدیدی که شما ارسال می‌کنید، جایگزین می‌کند.
 *    این یک عملیات واحد برای افزودن، ویرایش و حذف است.
 * 
 *    - برای تنظیم/ویرایش تگ‌ها، لیست کامل شناسه‌های تگ مورد نظر را ارسال کنید:
 *    {
 *      "tag_ids": [1, 5, 12] // محصول فقط این سه تگ را خواهد داشت
 *    }
 * 
 *    - برای حذف تمام تگ‌های یک محصول، یک آرایه خالی ارسال کنید:
 *    {
 *      "tag_ids": []
 *    }
 */

// API مدیریت تگ‌های یک محصول

ini_set('display_errors', 1);
error_reporting(E_ALL);

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST");
header("Access-Control-Allow-Headers: Content-Type");

require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/cors.php';
check_api_key([UI_API_KEY]);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/ProductTagService.php';

try {
    $database = new Database();
    $db = $database->getConnection();
    $service = new ProductTagService($db);
    $method = $_SERVER['REQUEST_METHOD'];

    // این API همیشه به یک شناسه محصول نیاز دارد
    $product_id = isset($_GET['product_id']) ? (int)$_GET['product_id'] : null;

    if (!$product_id) {
        http_response_code(400);
        echo json_encode(["message" => "شناسه محصول (product_id) مشخص نشده است."]);
        exit();
    }

    switch ($method) {
        // دریافت تگ‌های یک محصول
        case 'GET':
            $tags = $service->getTagsForProduct($product_id);
            http_response_code(200);
            echo json_encode($tags);
            break;

        // تنظیم یا جایگزینی تمام تگ‌های یک محصول
        case 'POST':
            $data = json_decode(file_get_contents("php://input"));
            // ورودی باید یک آرایه از شناسه‌های تگ باشد
            if (isset($data->tag_ids) && is_array($data->tag_ids)) {
                if ($service->syncProductTags($product_id, $data->tag_ids)) {
                    http_response_code(200);
                    echo json_encode(["message" => "تگ‌های محصول با موفقیت به‌روزرسانی شدند."]);
                } else {
                    http_response_code(500);
                    echo json_encode(["message" => "خطا در به‌روزرسانی تگ‌ها."]);
                }
            } else {
                http_response_code(400);
                echo json_encode(["message" => "داده ورودی نامعتبر است. یک آرایه از tag_ids ارسال شود."]);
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