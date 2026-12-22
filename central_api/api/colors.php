<?php
/**
 * ===================================================================
 * API مدیریت رنگ‌ها (Colors API)
 * ===================================================================
 * 
 * این فایل نقطه پایانی (Endpoint) برای تمام عملیات مربوط به رنگ‌ها است.
 * 
 * ----------
 * ۱. دریافت لیست رنگ‌ها (GET)
 * ----------
 * `GET /api/colors.php`
 *    لیست تمام رنگ‌ها را برمی‌گرداند.
 * 
 * `GET /api/colors.php?id=10`
 *    اطلاعات رنگ با شناسه 10 را برمی‌گرداند.
 * 
 * -------------------------------------------------------------------
 * ۲. متد POST: ایجاد یک یا چند رنگ جدید
 * -------------------------------------------------------------------
 * `POST /api/colors.php`
 * ورودی: یک آبجکت JSON (برای ایجاد تکی) یا آرایه‌ای از آبجکت‌ها (برای ایجاد دسته‌ای).
 * 
 * ### الف) ایجاد تکی
 * مثال ورودی:
 * ```json
 * {
 *   "name": "سرمه‌ای",
 *   "code": 13
 * }
 * ```
 * 
 * ### ب) ایجاد دسته‌ای
 * مثال ورودی:
 * ```json
 * [
 *   { "name": "سرمه‌ای", "code": 13 },
 *   { "name": "زرشکی", "code": 14 }
 * ]
 * ```
 * 
 * -------------------------------------------------------------------
 * ۳. متد PUT: ویرایش یک رنگ موجود
 * ----------
 * `PUT /api/colors.php?id=10`
 *    رنگ با شناسه (id) مشخص شده در URL را ویرایش می‌کند. بدنه درخواست مشابه حالت POST است.
 * 
 * ----------
 * ۴. حذف یک رنگ (DELETE)
 * ----------
 * `DELETE /api/colors.php?id=10`
 *    رنگ با شناسه (id) مشخص شده در URL را حذف می‌کند.
 *
 */

// api/colors.php

ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/cors.php';

header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/auth_check.php';
check_api_key([UI_API_KEY, WORDPRESS_PLUGIN_SECRET]);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../models/Color.php';
require_once __DIR__ . '/../services/ColorService.php';
require_once __DIR__ . '/../services/ActivityLogger.php'; // Added

try {
    $database = new Database();
    $db = $database->getConnection();
    $logger = new ActivityLogger(); // Added

    if($db === null){
        http_response_code(500);
        echo json_encode(["message" => "خطا در اتصال به دیتابیس."]);
        exit();
    }
    
    $colorService = new ColorService($db);
    $method = $_SERVER['REQUEST_METHOD'];
    $id = isset($_GET['id']) ? (int)$_GET['id'] : null;

    switch ($method) {
        // دریافت لیست رنگ‌ها یا یک رنگ خاص
        case 'GET':
            if ($id) {
                $color = $colorService->getColorById($id);
                if ($color) {
                    http_response_code(200);
                    echo json_encode($color);
                } else {
                    http_response_code(404);
                    echo json_encode(["message" => "رنگ مورد نظر یافت نشد."]);
                }
            } else {
                // منطق جدید برای جستجو و صفحه‌بندی
                $search = $_GET['search'] ?? '';
                $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
                $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 20;
                $offset = ($page - 1) * $limit;

                $categoryId = (isset($_GET['category_id']) && (int)$_GET['category_id'] > 0) ? (int)$_GET['category_id'] : null;
                $result = $colorService->getAllColors($search, $limit, $offset, $categoryId);
                
                $total_pages = ceil($result['total'] / $limit);

                http_response_code(200);
                echo json_encode([
                    'data' => $result['data'],
                    'total_records' => $result['total'],
                    'current_page' => $page,
                    'total_pages' => $total_pages
                ]);
            }
            break;

        // ایجاد یک یا چند رنگ جدید
        case 'POST':
            $data = json_decode(file_get_contents("php://input"));

            $is_batch = is_array($data);
            $colors_to_process = $is_batch ? $data : [$data];

            $results = [];
            $all_successful = true;

            foreach ($colors_to_process as $color_data) {
                // Code is now optional (defaults to 0 for auto-gen)
                if (!empty($color_data->name)) {
                    $colorToCreate = new Color();
                    $colorToCreate->name = $color_data->name;
                    $colorToCreate->code = isset($color_data->code) ? (int)$color_data->code : 0;
                    // Add Hex Code support
                    if (isset($color_data->hex_code)) {
                        $colorToCreate->hex_code = $color_data->hex_code;
                    }

                    $categoryIds = (isset($color_data->category_ids) && is_array($color_data->category_ids)) ? array_values(array_map('intval', $color_data->category_ids)) : [];
                    $result = $colorService->createColor($colorToCreate, $categoryIds);
                    $results[] = $result;

                    if ($result instanceof Color) {
                        $logger->log('color_create', "ایجاد رنگ جدید: {$result->name} (کد: {$result->code})");
                    } else {
                        $all_successful = false;
                    }
                } else {
                    $all_successful = false;
                    $results[] = ["error" => "نام رنگ الزامی است.", "data" => $color_data];
                }
            }

            if ($all_successful) {
                http_response_code(201); // Created
                echo json_encode($is_batch ? $results : $results[0]);
            } else {
                http_response_code(400); // Bad Request
                echo json_encode([
                    "message" => "خطا در پردازش یک یا چند رنگ.",
                    "results" => $results
                ]);
            }
            break;

        // ویرایش یک رنگ موجود
        case 'PUT':
            if (!$id) {
                http_response_code(400);
                echo json_encode(["message" => "شناسه رنگ (id) برای ویرایش مشخص نشده است."]);
                break;
            }
            $data = json_decode(file_get_contents("php://input"));
            if (!empty($data->name) && isset($data->code)) {
                if ($colorService->updateColor($id, $data)) {
                    $logger->log('color_update', "ویرایش رنگ ID {$id}: {$data->name}");
                    http_response_code(200);
                    echo json_encode(["message" => "رنگ با موفقیت به‌روزرسانی شد."]);
                } else {
                    http_response_code(503);
                    echo json_encode(["message" => "امکان به‌روزرسانی رنگ وجود ندارد."]);
                }
            } else {
                http_response_code(400);
                echo json_encode(["message" => "داده‌های ورودی (name و code) ناقص است."]);
            }
            break;

        // حذف یک رنگ
        case 'DELETE':
            if (!$id) {
                http_response_code(400);
                echo json_encode(["message" => "شناسه رنگ (id) برای حذف مشخص نشده است."]);
                break;
            }
            if ($colorService->deleteColor($id)) {
                $logger->log('color_delete', "حذف رنگ ID {$id}");
                http_response_code(200);
                echo json_encode(["message" => "رنگ با موفقیت حذف شد."]);
            } else {
                http_response_code(503);
                echo json_encode(["message" => "امکان حذف رنگ وجود ندارد."]);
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
