<?php
/**
 * ===================================================================
 * API لاگ‌ها و وضعیت مانیتورینگ تطبیق دسته‌بندی ووکامرس
 * ===================================================================
 * 
 * این نقطه پایانی برای مشاهده لیست کالاهایی است که در صف ووکامرس
 * پردازش شده‌اند و وضعیت دسته‌بندی آنها (مستقیم یا Fallback به والد) را
 * ثبت کرده است.
 * همچنین امکان روشن/خاموش کردن سیستم لاگینگ را فراهم می‌کند.
 */

ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/cors.php';

header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/auth_check.php';
check_api_key([UI_API_KEY]);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/WooCategorySyncLogger.php';

try {
    $database = new Database();
    $db = $database->getConnection();
    $logger = new WooCategorySyncLogger($db);
    $method = $_SERVER['REQUEST_METHOD'];

    switch ($method) {
        case 'GET':
            $limit = isset($_GET['limit']) ? max(1, min(200, (int)$_GET['limit'])) : 50;
            $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
            $offset = isset($_GET['offset']) ? (int)$_GET['offset'] : ($page - 1) * $limit;
            $search = isset($_GET['search']) ? trim($_GET['search']) : null;
            $onlyFallback = isset($_GET['only_fallback']) && ((int)$_GET['only_fallback'] === 1 || $_GET['only_fallback'] === 'true');

            $result = $logger->getLogs($limit, $offset, $search, $onlyFallback);
            http_response_code(200);
            echo json_encode($result);
            break;

        case 'POST':
            $data = json_decode(file_get_contents("php://input"), true);
            $action = $data['action'] ?? ($_GET['action'] ?? '');

            if ($action === 'toggle_logging') {
                $enabled = isset($data['enabled']) ? (bool)$data['enabled'] : !$logger->isLoggingEnabled();
                $ok = $logger->setLoggingEnabled($enabled);
                http_response_code(200);
                echo json_encode([
                    'success' => $ok,
                    'logging_enabled' => $enabled,
                    'message' => $enabled ? "سیستم لاگینگ تطبیق دسته‌بندی با موفقیت روشن شد." : "سیستم لاگینگ تطبیق دسته‌بندی خاموش شد."
                ]);
                break;
            }

            if ($action === 'cleanup') {
                $days = isset($data['days']) ? (int)$data['days'] : 60;
                $deletedCount = $logger->cleanOldLogs($days);
                http_response_code(200);
                echo json_encode([
                    'success' => true,
                    'deleted_count' => $deletedCount,
                    'message' => "تعداد {$deletedCount} رکورد قدیمی‌تر از {$days} روز پاکسازی شدند."
                ]);
                break;
            }

            http_response_code(400);
            echo json_encode(['message' => 'اکشن درخواستی نامعتبر است.']);
            break;

        default:
            http_response_code(405);
            echo json_encode(['message' => 'متد درخواست نامعتبر است.']);
            break;
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['message' => 'خطای سرور: " . $e->getMessage()']);
}
?>
