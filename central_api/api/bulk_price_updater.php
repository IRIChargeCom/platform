<?php
/**
 * ===================================================================
 * API آپدیت دسته‌ای قیمت‌ها (Bulk Price Updater API)
 * ===================================================================
 * 
 * این فایل نقطه پایانی برای اجرای دستورات آپدیت دسته‌ای قیمت است.
 * پشتیبانی از:
 * 1. پیش‌نمایش (Preview / Dry Run)
 * 2. آپدیت نهایی (Apply) با چندین فیلد همزمان
 */

ini_set('display_errors', 1);
error_reporting(E_ALL);

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Allow-Headers: Content-Type");

require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/cors.php';
check_api_key([UI_API_KEY]);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/PriceUpdaterService.php';

try {
    $database = new Database();
    $db = $database->getConnection();

    if ($db === null) {
        http_response_code(500);
        echo json_encode(["message" => "خطا در اتصال به دیتابیس."]);
        exit();
    }
    
    $priceUpdaterService = new PriceUpdaterService($db);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'POST') {
        // Read raw JSON input
        $input = file_get_contents("php://input");
        $command = json_decode($input);

        if (json_last_error() !== JSON_ERROR_NONE) {
            http_response_code(400);
            echo json_encode(["error" => "داده‌های ورودی JSON نامعتبر است."]);
            exit;
        }
        
        $result = $priceUpdaterService->executePriceUpdate($command);

        // بررسی موفقیت عملیات
        if (isset($result['success']) && $result['success']) {
            http_response_code(200);
            
            // اگر حالت پیش‌نمایش باشد، کل داده‌ها (شامل محصولات) را برمی‌گردانیم
            if (isset($result['mode']) && $result['mode'] === 'preview') {
                echo json_encode($result);
            } else {
                // حالت آپدیت موفق
                echo json_encode([
                    "success" => true,
                    "message" => "عملیات با موفقیت انجام شد.",
                    "affected_rows" => $result['affected_rows'] ?? 0
                ]);
            }
        } else {
            http_response_code(200); // 200 OK ولی با پیام خطا در بدنه
            echo json_encode($result); 
        }

    } else {
        http_response_code(405); // Method Not Allowed
        echo json_encode(["message" => "متد درخواست نامعتبر است. فقط POST پشتیبانی می‌شود."]);
    }

} catch (InvalidArgumentException $e) {
    // خطاهای مربوط به ورودی نامعتبر (مثلاً فیلتر خالی)
    http_response_code(400); // Bad Request
    echo json_encode(["error" => $e->getMessage()]); // تغییر کلید به error برای سازگاری با JS
} catch (Exception $e) {
    // سایر خطاهای سرور
    http_response_code(500);
    echo json_encode(["error" => "خطای داخلی سرور: " . $e->getMessage()]);
}
?>