<?php
/**
 * ===================================================================
 * cron_master.php — Cron Job واحد برای تمام صف‌های همگام‌سازی
 * ===================================================================
 * 
 * این فایل هر دو صف خرده‌فروشی و عمده‌فروشی را پشت سر هم پردازش می‌کند.
 * فقط یک Cron در cPanel ثبت کنید:
 * 
 *   /5 * * * * php /home/YOUR_USER/public_html/central_api/api/cron_master.php
 * 
 * یا از طریق مرورگر:
 *   GET /api/cron_master.php?key=YOUR_API_KEY
 * 
 * پارامترها:
 *   key    = کلید امنیتی (الزامی)
 *   limit  = تعداد آیتم هر صف (پیش‌فرض: 20)
 *   status = فقط نمایش وضعیت صف‌ها (بدون پردازش)
 * ===================================================================
 */

// ── تنظیمات اولیه ──
ini_set('display_errors', 0);
error_reporting(E_ALL);
ini_set('max_execution_time', 120); // حداکثر ۲ دقیقه

/*
 * Cron timing diagnostics.
 * Set $cronTimingDebug = false to disable the dedicated timing log.
 * The shutdown handler records fatal errors (including max_execution_time)
 * so the last active job and total runtime survive when the final report cannot run.
 */
$cronTimingDebug = true;
$cronRunStartedAt = microtime(true);
$cronRunId = date('Ymd_His') . '_' . getmypid();
$cronActiveJob = 'bootstrap';
$cronActiveStage = 'initialization';
$cronActiveJobStartedAt = $cronRunStartedAt;
$cronActiveStageStartedAt = $cronRunStartedAt;
$cronTimingLogFile = __DIR__ . '/../logs/cron_master_timing.log';

$writeCronTimingLog = static function (string $event, array $context = []) use (
    &$cronTimingDebug,
    &$cronRunId,
    &$cronRunStartedAt,
    &$cronActiveJob,
    &$cronActiveStage,
    &$cronActiveJobStartedAt,
    &$cronActiveStageStartedAt,
    &$cronTimingLogFile
): void {
    if (!$cronTimingDebug) {
        return;
    }

    $logDir = dirname($cronTimingLogFile);
    if (!is_dir($logDir) && !@mkdir($logDir, 0755, true) && !is_dir($logDir)) {
        return;
    }

    $record = array_merge([
        'timestamp' => date('Y-m-d H:i:s'),
        'run_id' => $cronRunId,
        'event' => $event,
        'run_elapsed_seconds' => round(microtime(true) - $cronRunStartedAt, 3),
        'active_job' => $cronActiveJob,
        'active_stage' => $cronActiveStage,
    ], $context);

    $json = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (is_string($json)) {
        @file_put_contents($cronTimingLogFile, $json . PHP_EOL, FILE_APPEND | LOCK_EX);
    }
};

$beginCronStage = static function (string $job, string $stage, array $context = []) use (
    &$cronActiveJob,
    &$cronActiveStage,
    &$cronActiveJobStartedAt,
    &$cronActiveStageStartedAt,
    $writeCronTimingLog
): void {
    $now = microtime(true);
    $cronActiveJob = $job;
    $cronActiveStage = $stage;
    $cronActiveJobStartedAt = $now;
    $cronActiveStageStartedAt = $now;

    $writeCronTimingLog('STAGE_START', [
        'job' => $job,
        'stage' => $stage,
        'context' => $context,
    ]);
};

$finishCronStage = static function (string $job, array $context = []) use (
    &$cronActiveJob,
    &$cronActiveStage,
    &$cronActiveJobStartedAt,
    &$cronActiveStageStartedAt,
    $writeCronTimingLog
): void {
    $now = microtime(true);
    $writeCronTimingLog('STAGE_END', array_merge([
        'job' => $job,
        'stage' => $cronActiveStage,
        'job_duration_seconds' => round($now - $cronActiveJobStartedAt, 3),
        'stage_duration_seconds' => round($now - $cronActiveStageStartedAt, 3),
    ], $context));

    $cronActiveJob = 'bootstrap';
    $cronActiveStage = 'between_stages';
    $cronActiveJobStartedAt = $now;
    $cronActiveStageStartedAt = $now;
};

$writeCronTimingLog('CRON_START', [
    'sapi' => PHP_SAPI,
    'max_execution_time_seconds' => (int)ini_get('max_execution_time'),
]);

register_shutdown_function(static function () use (
    &$cronActiveJob,
    &$cronActiveStage,
    &$cronRunStartedAt,
    &$cronActiveJobStartedAt,
    &$cronActiveStageStartedAt,
    $writeCronTimingLog
): void {
    $lastError = error_get_last();
    if (!$lastError || !in_array($lastError['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
        return;
    }

    $now = microtime(true);
    $writeCronTimingLog('FATAL_SHUTDOWN', [
        'fatal_type' => $lastError['type'],
        'fatal_message' => $lastError['message'] ?? 'Unknown fatal error',
        'fatal_file' => $lastError['file'] ?? null,
        'fatal_line' => $lastError['line'] ?? null,
        'active_job_elapsed_seconds' => round($now - $cronActiveJobStartedAt, 3),
        'active_stage_elapsed_seconds' => round($now - $cronActiveStageStartedAt, 3),
        'run_elapsed_seconds_at_fatal' => round($now - $cronRunStartedAt, 3),
    ]);
});

// تشخیص محیط اجرا (CLI یا Web)
$isCli = (php_sapi_name() === 'cli');

if (!$isCli) {
    require_once __DIR__ . '/cors.php';
    header('Content-Type: application/json; charset=utf-8');
}

// ── بارگذاری تنظیمات ──
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

// ── احراز هویت ──
if (!defined('CRON_SECRET_KEY')) {
    define('CRON_SECRET_KEY', defined('UI_API_KEY') ? UI_API_KEY : 'Pachin_Cron_Secret_2024');
}

if (!$isCli) {
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $headers['Authorization'] ?? $headers['authorization'] ?? '';
    $bearerKey = '';
    if (!empty($authHeader) && preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
        $bearerKey = trim($matches[1]);
    }
    $providedKey = $_GET['key'] 
        ?? $_SERVER['HTTP_X_API_KEY'] 
        ?? $headers['X-API-KEY'] 
        ?? $headers['x-api-key'] 
        ?? $headers['X-Api-Key'] 
        ?? $bearerKey 
        ?? '';

    if ($providedKey !== CRON_SECRET_KEY && $providedKey !== (defined('UI_API_KEY') ? UI_API_KEY : '')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Unauthorized'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

// ── پارامترها ──
$limit = $isCli ? 20 : (isset($_GET['limit']) ? max(1, min(50, (int)$_GET['limit'])) : 20);
$statusOnly = $isCli ? false : isset($_GET['status']);

// ── اتصال دیتابیس ──
$beginCronStage('bootstrap', 'database_connect');
try {
    $database = new Database();
    $db = $database->getConnection();
    if (!$db) {
        throw new Exception("Database connection failed.");
    }
    $finishCronStage('bootstrap', ['status' => 'connected']);
} catch (Throwable $e) {
    $finishCronStage('bootstrap', ['status' => 'error', 'error' => $e->getMessage()]);
    $msg = "❌ DB Error: " . $e->getMessage();
    if ($isCli) { echo $msg . "\n"; exit(1); }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $msg]);
    exit;
}

$startTime = $cronRunStartedAt;
$report = ['timestamp' => date('Y-m-d H:i:s'), 'jobs' => []];

// ═══════════════════════════════════════════════════════════
// Job 1: صف خرده‌فروشی → ووکامرس (ProductService)
// ═══════════════════════════════════════════════════════════
$beginCronStage('retail_woo_sync', 'process_queue', ['limit' => $limit, 'status_only' => $statusOnly]);
try {
    require_once __DIR__ . '/../services/ProductService.php';

    if (!defined('WOOCOMMERCE_API_URL') || !defined('WOOCOMMERCE_CONSUMER_KEY')) {
        throw new Exception("WooCommerce config missing.");
    }

    $productService = new ProductService($db);

    if ($statusOnly) {
        $report['jobs']['retail_woo_sync'] = ['status' => 'skipped (status_only mode)'];
    } else {
        $retailResult = $productService->processWooCommerceSyncQueue(
            WOOCOMMERCE_API_URL,
            WOOCOMMERCE_CONSUMER_KEY,
            WOOCOMMERCE_CONSUMER_SECRET,
            $limit
        );
        $report['jobs']['retail_woo_sync'] = [
            'status'    => 'done',
            'processed' => $retailResult['processed'] ?? 0,
            'has_more'  => ($retailResult['processed'] ?? 0) >= $limit,
        ];
    }
} catch (Throwable $e) {
    $report['jobs']['retail_woo_sync'] = [
        'status' => 'error',
        'error'  => $e->getMessage(),
    ];
    error_log("[CRON] Retail sync error: " . $e->getMessage());
}
$finishCronStage('retail_woo_sync', ['job_result' => $report['jobs']['retail_woo_sync'] ?? null]);

// ═══════════════════════════════════════════════════════════
// Job 2: صف عمده‌فروشی → ووکامرس (SyncQueueWorker)
// ═══════════════════════════════════════════════════════════
$beginCronStage('wholesale_woo_sync', 'process_batch', ['limit' => $limit, 'status_only' => $statusOnly]);
try {
    require_once __DIR__ . '/../repositories/SyncQueueRepository.php';
    require_once __DIR__ . '/../services/WooCommerceService.php';
    require_once __DIR__ . '/../services/SyncQueueWorker.php';

    $repo       = new SyncQueueRepository($db);
    $wooService = new WooCommerceService(WOOCOMMERCE_API_URL, WOOCOMMERCE_CONSUMER_KEY, WOOCOMMERCE_CONSUMER_SECRET);
    $worker     = new SyncQueueWorker($db, $repo, $wooService, $limit);

    if ($statusOnly) {
        $report['jobs']['wholesale_woo_sync'] = [
            'status' => 'status_only',
            'queue'  => $worker->getStatus(),
        ];
    } else {
        $wholesaleResult = $worker->processBatch();
        $report['jobs']['wholesale_woo_sync'] = [
            'status'    => 'done',
            'processed' => $wholesaleResult['processed'] ?? 0,
            'succeeded' => $wholesaleResult['succeeded'] ?? 0,
            'failed'    => $wholesaleResult['failed'] ?? 0,
            'skipped'   => $wholesaleResult['skipped'] ?? 0,
            'has_more'  => ($wholesaleResult['processed'] ?? 0) >= $limit,
        ];
    }
} catch (Throwable $e) {
    $report['jobs']['wholesale_woo_sync'] = [
        'status' => 'error',
        'error'  => $e->getMessage(),
    ];
    error_log("[CRON] Wholesale sync error: " . $e->getMessage());
}
$finishCronStage('wholesale_woo_sync', ['job_result' => $report['jobs']['wholesale_woo_sync'] ?? null]);

// ═══════════════════════════════════════════════════════════
// Job 3: صف پیام‌رسان‌های داخلی (MessengerQueueWorker)
// ═══════════════════════════════════════════════════════════
$beginCronStage('messenger_queue', 'process_queue');
try {
    require_once __DIR__ . '/../services/MessengerQueueWorker.php';
    
    $msgWorker = new MessengerQueueWorker($db);
    
    if ($statusOnly) {
        $report['jobs']['messenger_queue'] = ['status' => 'skipped (status_only mode)'];
    } else {
        $msgResult = $msgWorker->processQueue();
        $report['jobs']['messenger_queue'] = [
            'status' => 'done',
            'result' => $msgResult
        ];
    }
} catch (Throwable $e) {
    $report['jobs']['messenger_queue'] = [
        'status' => 'error',
        'error'  => $e->getMessage(),
    ];
    error_log("[CRON] Messenger queue processing error: " . $e->getMessage());
}
$finishCronStage('messenger_queue', ['job_result' => $report['jobs']['messenger_queue'] ?? null]);

// ═══════════════════════════════════════════════════════════
// Job 4: چتر نجات سفارشات اخیر ووکامرس (Low-traffic rescue)
// ═══════════════════════════════════════════════════════════
$beginCronStage('order_rescue', 'fetch_and_reconcile_recent_orders', ['per_page' => 15, 'status_only' => $statusOnly]);
try {
    require_once __DIR__ . '/../services/WooCommerceService.php';
    require_once __DIR__ . '/../services/OrderService.php';
    require_once __DIR__ . '/../services/OrderNotificationService.php';

    $wooServiceForOrders = new WooCommerceService(WOOCOMMERCE_API_URL, WOOCOMMERCE_CONSUMER_KEY, WOOCOMMERCE_CONSUMER_SECRET);
    $orderService = new OrderService($db);
    $orderNotifier = new OrderNotificationService($db);

    if ($statusOnly) {
        $report['jobs']['order_rescue'] = ['status' => 'skipped (status_only mode)'];
    } else {
        $recentOrders = $wooServiceForOrders->getOrders(['per_page' => 15]);
        $rescuedCount = 0;
        $notifiedCount = 0;

        if ($recentOrders && is_array($recentOrders)) {
            foreach ($recentOrders as $rawOrder) {
                $orderId = (int)$rawOrder['id'];
                
                // Convert array to stdClass for OrderService compatibility
                $orderObj = json_decode(json_encode($rawOrder));
                
                // Check if order exists in local DB
                $checkStmt = $db->prepare("SELECT id, is_notified FROM orders WHERE id = :id LIMIT 1");
                $checkStmt->execute(['id' => $orderId]);
                $localOrder = $checkStmt->fetch(PDO::FETCH_ASSOC);

                if (!$localOrder) {
                    // Rescue: Save order to DB
                    $success = $orderService->createOrderFromWebhook($orderObj);
                    if ($success) {
                        $rescuedCount++;
                        // Notification will be triggered inside createOrderFromWebhook automatically!
                    }
                } else {
                    // If exists but was NOT notified for some reason, notify now!
                    if ((int)$localOrder['is_notified'] === 0) {
                        $notifSuccess = $orderNotifier->notifyOrder($orderId, $orderObj);
                        if ($notifSuccess) {
                            $notifiedCount++;
                        }
                    }
                }
            }
        }

        $report['jobs']['order_rescue'] = [
            'status' => 'done',
            'rescued' => $rescuedCount,
            'notified_belated' => $notifiedCount
        ];
    }
} catch (Throwable $e) {
    $report['jobs']['order_rescue'] = [
        'status' => 'error',
        'error'  => $e->getMessage(),
    ];
    error_log("[CRON] Order rescue task error: " . $e->getMessage());
}
$finishCronStage('order_rescue', ['job_result' => $report['jobs']['order_rescue'] ?? null]);

// ═══════════════════════════════════════════════════════════
// خروجی نهایی
// ═══════════════════════════════════════════════════════════
$report['duration'] = round(microtime(true) - $startTime, 3) . 's';
$report['success'] = true;
$jobsWithErrors = [];
foreach ($report['jobs'] as $jobName => $jobReport) {
    if (($jobReport['status'] ?? '') === 'error') {
        $jobsWithErrors[] = $jobName;
    }
}
$writeCronTimingLog('CRON_FINISH', [
    'run_completed' => true,
    'total_duration_seconds' => round(microtime(true) - $cronRunStartedAt, 3),
    'completed_jobs' => array_keys($report['jobs']),
    'jobs_with_errors' => $jobsWithErrors,
]);

if ($isCli) {
    echo "=== Cron Master Report ===\n";
    foreach ($report['jobs'] as $name => $job) {
        $status = $job['status'] ?? 'unknown';
        $processed = $job['processed'] ?? '-';
        echo "  [{$name}] status={$status} processed={$processed}\n";
        if (!empty($job['error'])) echo "    ⚠ {$job['error']}\n";
    }
    echo "Duration: {$report['duration']}\n";
} else {
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
}
?>
