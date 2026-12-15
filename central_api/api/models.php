<?php
/**
 * ===================================================================
 * API مدیریت مدل‌ها (Models API)
 * ===================================================================
 * 
 * این فایل نقطه پایانی (Endpoint) برای مدیریت مدل‌های محصولات است.
 * منطق کلیدی این API، تولید خودکار کد مدل به ازای هر برند است.
 * 
 * ----------
 * ۱. دریافت لیست مدل‌ها (GET)
 * ----------
 * `GET /api/models.php?brand_id=1`
 *    لیست تمام مدل‌های مربوط به برند با شناسه 1 را برمی‌گرداند.
 * 
 * `GET /api/models.php?id=5`
 *    اطلاعات مدل با شناسه 5 را برمی‌گرداند.
 * 
 * ----------
 * ۲. ایجاد یک مدل جدید با کد خودکار (POST)
 * ----------
 * `POST /api/models.php`
 *    یک مدل جدید برای یک برند مشخص ایجاد می‌کند. سرور به صورت خودکار کد بعدی را تولید می‌کند.
 *    بدنه درخواست باید شامل JSON زیر باشد:
 *    {
 *      "name": "نام مدل جدید",
 *      "brand_id": 1
 *    }
 * 
 * ----------
 * ۳. ویرایش یک مدل موجود (PUT)
 * ----------
 * `PUT /api/models.php?id=5`
 *    مدل با شناسه 5 را ویرایش می‌کند. بدنه درخواست باید شامل تمام فیلدها باشد:
 *    {
 *      "name": "نام جدید مدل",
 *      "brand_id": 1,
 *      "code": 12
 *    }
 * 
 * ----------
 * ۴. حذف یک مدل (DELETE)
 * ----------
 * `DELETE /api/models.php?id=5`
 *    مدل با شناسه 5 را حذف می‌کند.
 *
 */

// api/models.php

ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/cors.php'; // Handle CORS

header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/auth_check.php';
check_api_key([UI_API_KEY, WORDPRESS_PLUGIN_SECRET]);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../models/Model.php';
require_once __DIR__ . '/../services/ModelService.php';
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

    $modelService = new ModelService($db);
    $method = $_SERVER['REQUEST_METHOD'];
    $id = isset($_GET['id']) ? (int)$_GET['id'] : null;
    $brand_id = isset($_GET['brand_id']) ? (int)$_GET['brand_id'] : null;
    $category_id = isset($_GET['category_id']) ? (int)$_GET['category_id'] : null; // Added category_id
    $latest = isset($_GET['latest']) ? filter_var($_GET['latest'], FILTER_VALIDATE_BOOLEAN) : false;
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 10;
    
    // Normalize Search Term (Persian/Arabic Chars)
    $search = '';
    if (isset($_GET['search'])) {
        $raw_search = trim($_GET['search']);
        if ($raw_search !== '') {
            // We now handle normalization in the repository (converting everything to Persian for comparison)
            // So we pass the raw search, or just trim it.
            // Actually, let's ensure we pass a clean string.
            $search = $raw_search; 
        }
    }

    switch ($method) {
        case 'GET':
            if ($id) {
                $result = $modelService->getModelById($id);
            } elseif ($latest) {
                $result = $modelService->getLatestModels($limit);
            } elseif ($search !== '' || $category_id) {
                // Search models, optionally filtered by brand_id and category_id
                // If search is empty, it will be like '%' in SQL (matching all names) filtered by category
                $result = $modelService->searchModels($search, $brand_id, $category_id);
            } elseif ($brand_id) {
                $result = $modelService->getModelsByBrand($brand_id);
            } else {
                $result = $modelService->getAllModels();
            }
            
            if ($result === null && $id) {
                http_response_code(404);
                echo json_encode(["message" => "مدل مورد نظر یافت نشد."]);
            } else {
                http_response_code(200);
                echo json_encode($result);
            }
            break;

        case 'POST':
            $data = json_decode(file_get_contents("php://input"));

            if (!empty($data->name) && !empty($data->brand_id) && is_numeric($data->brand_id)) {
                
                $modelToCreate = new Model();
                $modelToCreate->name = $data->name;
                $modelToCreate->brand_id = (int)$data->brand_id;
                // اگر کد در ورودی وجود داشت، آن را نیز تنظیم کن
                if (isset($data->code) && is_numeric($data->code)) {
                    $modelToCreate->code = (int)$data->code;
                }

                $newModel = $modelService->createModel($modelToCreate);
                
                if ($newModel) {
                    $logger->log('model_create', "ایجاد مدل جدید: {$newModel->name} (برند ID: {$newModel->brand_id})");
                    http_response_code(201); // 201 Created
                    echo json_encode($newModel);
                } else {
                    http_response_code(503); // Service Unavailable
                    echo json_encode(["message" => "امکان ایجاد مدل وجود ندارد. (ممکن است کد تکراری باشد)"]);
                }
            } else {
                http_response_code(400); // Bad Request
                echo json_encode(["message" => "داده‌های ورودی (name و brand_id) ناقص یا نامعتبر است."]);
            }
            break;

        case 'PUT':
            if (!$id) {
                http_response_code(400);
                echo json_encode(["message" => "شناسه مدل (id) برای ویرایش مشخص نشده است."]);
                break;
            }
            $data = json_decode(file_get_contents("php://input"));
            if (!empty($data->name) && isset($data->code) && isset($data->brand_id)) {
                if ($modelService->updateModel($id, $data)) {
                    $logger->log('model_update', "ویرایش مدل ID {$id}: {$data->name}");
                    http_response_code(200);
                    echo json_encode(["message" => "مدل با موفقیت به‌روزرسانی شد."]);
                } else {
                    http_response_code(503);
                    echo json_encode(["message" => "امکان به‌روزرسانی مدل وجود ندارد."]);
                }
            } else {
                http_response_code(400);
                echo json_encode(["message" => "داده‌های ورودی (name, code, brand_id) ناقص است."]);
            }
            break;

        case 'DELETE':
            if (!$id) {
                http_response_code(400);
                echo json_encode(["message" => "شناسه مدل (id) برای حذف مشخص نشده است."]);
                break;
            }
            if ($modelService->deleteModel($id)) {
                $logger->log('model_delete', "حذف مدل ID {$id}");
                http_response_code(200);
                echo json_encode(["message" => "مدل با موفقیت حذف شد."]);
            } else {
                http_response_code(503);
                echo json_encode(["message" => "امکان حذف مدل وجود ندارد."]);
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