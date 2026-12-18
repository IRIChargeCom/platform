<?php
/**
 * API مدیریت و ارتباط صف پرینت فاکتور ۵۷ میلی‌متری (print_queue.php)
 * 
 * اندپوینت ارتباطی بین سرور مرکزی، مامور محلی حسابداری C# و پنل کاربری پاچین
 * متد GET: دریافت لیست سفارشات در انتظار چاپ
 * متد POST: ثبت وضعیت چاپ (PRINTED/FAILED) یا ارسال دستور چاپ مجدد (reprint)
 * 
 * تاریخ ایجاد: 1404/12/08
 */

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With, X-Api-Key, X-Pachin-Secret, X-User-Session-Token, X-Preview-Role-Id");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../repositories/OrderPrintQueueRepository.php';
require_once __DIR__ . '/../repositories/PrintSettingsRepository.php';
require_once __DIR__ . '/../includes/RbacContext.php';

// --- بررسی و احراز هویت (Authentication) ---
if (!function_exists('getallheaders')) {
    function getallheaders() {
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (substr($name, 0, 5) == 'HTTP_') {
                $headers[str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($name, 5)))))] = $value;
            }
        }
        return $headers;
    }
}

$allHeaders = array_change_key_case(getallheaders(), CASE_LOWER);
$apiKey = $allHeaders['x-api-key'] ?? $_SERVER['HTTP_X_API_KEY'] ?? $_GET['api_key'] ?? $_POST['api_key'] ?? null;
$pachinSecret = $allHeaders['x-pachin-secret'] ?? $_SERVER['HTTP_X_PACHIN_SECRET'] ?? null;

$submittedToken = $apiKey ?? $pachinSecret;

$allowedKeys = array_filter([
    defined('LOCAL_AGENT_API_KEY') ? LOCAL_AGENT_API_KEY : null,
    defined('UI_API_KEY') ? UI_API_KEY : null,
    defined('WORDPRESS_PLUGIN_SECRET') ? WORDPRESS_PLUGIN_SECRET : null
]);

$isAuthenticated = false;
if ($submittedToken !== null && in_array(trim($submittedToken), $allowedKeys, true)) {
    $isAuthenticated = true;
}

if (!$isAuthenticated) {
    http_response_code(401);
    echo json_encode(["success" => false, "message" => "دسترسی غیرمجاز. کلید امنیتی نامعتبر است."]);
    exit();
}

try {
    $database = new Database();
    $db = $database->getConnection();
    if ($db === null) {
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "خطا در اتصال به پایگاه داده."]);
        exit();
    }
    $rbac = RbacContext::fromRequest($db, false);
    if (!$rbac->isSystemContext()) {
        $rbac->requirePermission('print_queue', ['oms_station_2_print', 'oms_station_1', 'oms_station_2', 'orders_manage'], 'شما مجوز دسترسی به صف چاپ را ندارید.');
    }

    $repo = new OrderPrintQueueRepository($db);
    $settingsRepo = new PrintSettingsRepository($db);
    $method = $_SERVER['REQUEST_METHOD'];

    // -------------------------------------------------------------
    // ۱. متد GET: واکشی تسک‌های صف پرینت
    // -------------------------------------------------------------
    if ($method === 'GET') {
        $mode = $_GET['mode'] ?? 'pending';

        if ($mode === 'settings') {
            echo json_encode([
                "success" => true,
                "settings" => $repo->getLabelPrintSettings(),
                "print_settings" => $settingsRepo->getPrintSettings(),
            ], JSON_UNESCAPED_UNICODE);
        } elseif ($mode === 'list') {
            // حالت لیست برای پنل وب مدیریت
            $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
            $limit = isset($_GET['limit']) ? min(100, max(1, (int)$_GET['limit'])) : 20;
            $status = $_GET['status'] ?? 'all';
            $offset = ($page - 1) * $limit;

            $jobs = $repo->getAllJobs($limit, $offset, $status);
            $totalCount = $repo->countAllJobs($status);

            echo json_encode([
                "success" => true,
                "data" => $jobs,
                "pagination" => [
                    "current_page" => $page,
                    "per_page" => $limit,
                    "total_records" => $totalCount,
                    "total_pages" => ceil($totalCount / $limit)
                ]
            ], JSON_UNESCAPED_UNICODE);
        } else {
            // حالت پیش‌فرض: ارسال سفارشات و لیبل‌های در انتظار چاپ + تنظیمات چاپ به مامور محلی
            $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 10;
            $pendingJobs = $repo->getPendingJobs($limit);

            echo json_encode([
                "success" => true,
                "tasks" => $pendingJobs,
                "label_settings" => $repo->getLabelPrintSettings(),
                "print_settings" => $settingsRepo->getPrintSettings(),
            ], JSON_UNESCAPED_UNICODE);
        }
        exit();
    }

    // -------------------------------------------------------------
    // ۲. متد POST: ثبت وضعیت، افزودن لیبل به صف، تنظیمات یا دستور چاپ مجدد
    // -------------------------------------------------------------
    if ($method === 'POST') {
        $rawInput = file_get_contents("php://input");
        $payload = json_decode($rawInput, true);

        if (empty($payload)) {
            http_response_code(400);
            echo json_encode(["success" => false, "message" => "داده‌های ارسالی نامعتبر است."]);
            exit();
        }

        $action = $payload['action'] ?? 'update_status';

        // ۰) افزودن تسک چاپ لیبل انبار اسنپ (WAREHOUSE_LABEL) یا فیش ۵۷mm (ORDER_RECEIPT) به صف
        if ($action === 'enqueue') {
            $printType = strtoupper(trim((string)($payload['print_type'] ?? 'WAREHOUSE_LABEL')));
            if (!in_array($printType, ['WAREHOUSE_LABEL', 'ORDER_RECEIPT'], true)) {
                http_response_code(400);
                echo json_encode(["success" => false, "message" => "نوع چاپ پشتیبانی‌شده برای صف چاپ فقط WAREHOUSE_LABEL یا ORDER_RECEIPT است."]);
                exit();
            }

            if ($printType === 'ORDER_RECEIPT') {
                if (!isset($payload['is_manual'])) {
                    $payload['is_manual'] = 1;
                }
                $newId = $repo->enqueueOrderReceipt($payload);
                if ($newId <= 0) {
                    http_response_code(400);
                    echo json_encode(["success" => false, "message" => "شماره سفارش یا لیست اقلام فیش نامعتبر است."]);
                    exit();
                }

                echo json_encode([
                    "success" => true,
                    "id" => $newId,
                    "job_id" => $newId,
                    "print_type" => "ORDER_RECEIPT",
                    "message" => "فیش ۵۷mm با موفقیت در صف پرینتر ثبت شد."
                ], JSON_UNESCAPED_UNICODE);
                exit();
            }

            $newId = $repo->enqueueWarehouseLabels($payload);
            if ($newId <= 0) {
                http_response_code(400);
                echo json_encode(["success" => false, "message" => "لیست بارکد لیبل‌ها خالی یا نامعتبر است."]);
                exit();
            }

            echo json_encode([
                "success" => true,
                "id" => $newId,
                "print_type" => "WAREHOUSE_LABEL",
                "message" => "لیبل‌ها با موفقیت در صف پرینتر حرارتی ثبت شدند."
            ], JSON_UNESCAPED_UNICODE);
            exit();
        }

        // ۰-ب) ذخیره تنظیمات متغیر چاپ لیبل (رول پیوسته یا برچسب تکی/دوتایی)
        if ($action === 'save_settings') {
            $saved = $repo->saveLabelPrintSettings($payload['settings'] ?? $payload);
            echo json_encode([
                "success" => true,
                "settings" => $saved,
                "message" => "تنظیمات چاپ لیبل حرارتی با موفقیت ذخیره شد."
            ], JSON_UNESCAPED_UNICODE);
            exit();
        }

        // الف) چاپ مجدد یک سفارش (Reprint)
        if ($action === 'reprint') {
            $orderId = $payload['order_id'] ?? $payload['id'] ?? null;
            if (!$orderId) {
                http_response_code(400);
                echo json_encode(["success" => false, "message" => "شناسه سفارش الزامی است."]);
                exit();
            }

            $success = $repo->reprintOrder($orderId);
            echo json_encode([
                "success" => $success,
                "message" => $success ? "سفارش برای چاپ مجدد در صف قرار گرفت." : "خطا در بروزرسانی صف."
            ], JSON_UNESCAPED_UNICODE);
            exit();
        }

        // ب) ثبت بازخورد اتمام یا خطای چاپ توسط مامور محلی
        if ($action === 'update_status' || isset($payload['id'])) {
            $id = (int)($payload['id'] ?? 0);
            $status = strtoupper($payload['status'] ?? '');
            $error = $payload['error'] ?? null;

            if ($id <= 0 || !in_array($status, ['PRINTED', 'FAILED', 'PRINTING', 'PENDING', 'SKIPPED'], true)) {
                http_response_code(400);
                echo json_encode(["success" => false, "message" => "پارامترهای وضعیت یا شناسه نامعتبر است."]);
                exit();
            }

            $success = $repo->updateStatus($id, $status, $error);
            echo json_encode([
                "success" => $success,
                "message" => $success ? "وضعیت چاپ با موفقیت بروزرسانی شد." : "خطا در ذخیره وضعیت."
            ], JSON_UNESCAPED_UNICODE);
            exit();
        }

        http_response_code(400);
        echo json_encode(["success" => false, "message" => "عملیات ناشناخته است."]);
        exit();
    }

    http_response_code(405);
    echo json_encode(["success" => false, "message" => "متد درخواست مجاز نیست."]);

} catch (OmsDomainException $e) {
    http_response_code($e->getHttpStatus());
    echo json_encode(["success" => false, "error_code" => $e->getErrorCode(), "message" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    http_response_code(500);
    error_log("print_queue.php API Error: " . $e->getMessage());
    echo json_encode(["success" => false, "message" => "خطای سرور: " . $e->getMessage()]);
}
?>
