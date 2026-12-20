<?php
/**
 * ===================================================================
 * API مدیریت برندها (Brands API)
 * ===================================================================
 * 
 * این فایل نقطه پایانی (Endpoint) برای تمام عملیات مربوط به برندها است.
 * 
 * -------------------------------------------------------------------
 * ۱. متد GET: دریافت اطلاعات برندها
 * -------------------------------------------------------------------
 * 
 * ### الف) دریافت لیست تمام برندها
 * `GET /api/brands.php`
 * خروجی: آرایه‌ای از تمام برندها.
 * مثال خروجی:
 * ```json
 * [
 *   { "id": 1, "name": "شیما", "code": "SHM", "category_id": 1 },
 *   { "id": 2, "name": "پاما", "code": "PAM", "category_id": 1 }
 * ]
 * ```
 * 
 * ### ب) دریافت یک برند خاص با شناسه
 * `GET /api/brands.php?id=1`
 * خروجی: آبجکت مربوط به برند با شناسه 1.
 * مثال خروجی:
 * ```json
 * { "id": 1, "name": "شیما", "code": "SHM", "category_id": 1 }
 * ```
 *
 * ### ج) فیلتر کردن برندها بر اساس دسته‌بندی
 * `GET /api/brands.php?category_id=2`
 * خروجی: آرایه‌ای از برندهای متعلق به دسته‌بندی با شناسه 2.
 * 
 * -------------------------------------------------------------------
 * ۲. متد POST: ایجاد یک یا چند برند جدید
 * -------------------------------------------------------------------
 * `POST /api/brands.php`
 * ورودی: یک آبجکت JSON (برای ایجاد تکی) یا آرایه‌ای از آبجکت‌ها (برای ایجاد دسته‌ای).
 * 
 * ### الف) ایجاد تکی
 * مثال ورودی:
 * ```json
 * {
 *   "name": "برند جدید",
 *   "code": "BRN",
 *   "category_id": 1
 * }
 * ```
 * 
 * ### ب) ایجاد دسته‌ای
 * مثال ورودی:
 * ```json
 * [
 *   { "name": "برند اول", "code": "BR1", "category_id": 1 },
 *   { "name": "برند دوم", "code": "BR2", "category_id": 1 }
 * ]
 * ```
 * 
 * -------------------------------------------------------------------
 * ۳. متد PUT: ویرایش یک برند موجود
 * -------------------------------------------------------------------
 * `PUT /api/brands.php?id=1`
 * ورودی: مشابه متد POST.
 * 
 * -------------------------------------------------------------------
 * ۴. متد DELETE: حذف یک برند
 * -------------------------------------------------------------------
 * `DELETE /api/brands.php?id=1`
 * 
 */

// api/brands.php

ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/cors.php';

header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/auth_check.php';
check_api_key([UI_API_KEY, WORDPRESS_PLUGIN_SECRET]);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../models/Brand.php';
require_once __DIR__ . '/../services/BrandService.php';
require_once __DIR__ . '/../services/ActivityLogger.php'; // Added

try {
    $database = new Database();
    $db = $database->getConnection();
    $logger = new ActivityLogger(); // Added

    if ($db === null) {
        http_response_code(500);
        echo json_encode(["message" => "خطا در اتصال به دیتابیس."]);
        exit();
    }
    
    $brandService = new BrandService($db);
    $method = $_SERVER['REQUEST_METHOD'];
    
    // شناسه برند از URL گرفته می‌شود (برای GET, PUT, DELETE)
    $id = isset($_GET['id']) ? (int)$_GET['id'] : null;

    switch ($method) {
        case 'GET':
            // منطق جدید: چک می‌کند که آیا درخواست برای یک برند خاص است یا لیست
            if ($id) {
                // درخواست برای یک برند خاص
                $brand = $brandService->getBrandById($id);
                if ($brand) {
                    http_response_code(200);
                    echo json_encode($brand);
                } else {
                    http_response_code(404);
                    echo json_encode(["message" => "برند با شناسه {$id} یافت نشد."]);
                }
            } else {
                // درخواست برای لیست برندها (با قابلیت فیلتر بر اساس دسته‌بندی)
                $category_id = isset($_GET['category_id']) ? (int)$_GET['category_id'] : null;
                $brands = $brandService->getBrands($category_id);
                http_response_code(200);
                echo json_encode($brands);
            }
            break;

        case 'POST':
            $data = json_decode(file_get_contents("php://input"));

            // تشخیص حالت تکی یا دسته‌ای
            $is_batch = is_array($data);
            $brands_to_process = $is_batch ? $data : [$data];

            $results = [];
            $all_successful = true;

            // تمام آیتم‌ها در یک حلقه پردازش می‌شوند
            foreach ($brands_to_process as $brand_data) {
                if (!empty($brand_data->name) && !empty($brand_data->code) && isset($brand_data->category_id)) {
                    $brandToCreate = new Brand();
                    $brandToCreate->name = trim((string)$brand_data->name);
                    $brandToCreate->short_name = isset($brand_data->short_name) && trim((string)$brand_data->short_name) !== '' ? trim((string)$brand_data->short_name) : null;
                    $brandToCreate->code = trim((string)$brand_data->code);
                    $brandToCreate->show_in_title = isset($brand_data->show_in_title) ? ((int)$brand_data->show_in_title ? 1 : 0) : 1;
                    $brandToCreate->category_id = (int)$brand_data->category_id;

                    $result = $brandService->createBrand($brandToCreate);
                    $results[] = $result;

                    if ($result instanceof Brand) {
                        $logger->log('brand_create', "ایجاد برند جدید: {$result->name} (کد: {$result->code})");
                    } else {
                        $all_successful = false;
                    }
                } else {
                    $all_successful = false;
                    $results[] = ["error" => "داده‌های ورودی برای آیتم ناقص است.", "data" => $brand_data];
                }
            }

            if ($all_successful) {
                http_response_code(201); // Created
                // اگر درخواست تکی بوده، فقط آبجکت را برگردان، در غیر این صورت کل نتایج
                echo json_encode($is_batch ? $results : $results[0]);
            } else {
                http_response_code(400); // Bad Request
                echo json_encode([
                    "message" => "خطا در پردازش یک یا چند برند.",
                    "results" => $results
                ]);
            }
            break;

        case 'PUT':
            if (!$id) {
                http_response_code(400);
                echo json_encode(["message" => "شناسه برند (id) برای ویرایش مشخص نشده است."]);
                break;
            }
            $data = json_decode(file_get_contents("php://input"));
            if (!empty($data->name) && !empty($data->code) && isset($data->category_id)) {
                $updateResult = $brandService->updateBrand($id, $data);
                if ($updateResult === true) {
                    $logger->log('brand_update', "ویرایش برند ID {$id}: {$data->name}");
                    http_response_code(200);
                    echo json_encode(["message" => "برند با موفقیت به‌روزرسانی شد."]);
                } elseif (is_array($updateResult) && isset($updateResult['error'])) {
                    http_response_code(400);
                    echo json_encode(["message" => $updateResult['error'], "error" => $updateResult['error']]);
                } else {
                    http_response_code(503);
                    echo json_encode(["message" => "امکان به‌روزرسانی برند وجود ندارد."]);
                }
            } else {
                http_response_code(400);
                echo json_encode(["message" => "داده‌های ورودی (name, code, category_id) ناقص است."]);
            }
            break;

        case 'DELETE':
            if (!$id) {
                http_response_code(400);
                echo json_encode(["message" => "شناسه برند (id) برای حذف مشخص نشده است."]);
                break;
            }
            if ($brandService->deleteBrand($id)) {
                $logger->log('brand_delete', "حذف برند ID {$id}");
                http_response_code(200);
                echo json_encode(["message" => "برند با موفقیت حذف شد."]);
            } else {
                http_response_code(503);
                echo json_encode(["message" => "امکان حذف برند وجود ندارد."]);
            }
            break;
        
        default:
            http_response_code(405);
            echo json_encode(["message" => "متد درخواست نامعتبر است."]);
            break;
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        "message" => "یک خطای استثنایی در سرور رخ داد.",
        "error" => $e->getMessage()
    ]);
}
?>