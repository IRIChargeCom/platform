<?php
/**
 * trigger_wholesale_sync.php — Phase 4: Manual Trigger for Wholesale Sync Queue
 *
 * Browser-testable endpoint that processes pending wholesale price/inventory
 * updates from sync_queue and sends them to WooCommerce.
 *
 * Usage:
 *   GET /api/trigger_wholesale_sync.php?key=YOUR_KEY
 *   GET /api/trigger_wholesale_sync.php?key=YOUR_KEY&limit=5
 *   GET /api/trigger_wholesale_sync.php?key=YOUR_KEY&status=1  (show queue status only)
 */

// 1. Security & Config
require_once __DIR__ . '/cors.php';
header('Content-Type: application/json; charset=utf-8');

$providedKey = $_GET['key'] ?? $_SERVER['HTTP_X_API_KEY'] ?? '';

require_once __DIR__ . '/../config/config.php';

if (!defined('CRON_SECRET_KEY')) {
    define('CRON_SECRET_KEY', defined('UI_API_KEY') ? UI_API_KEY : 'Pachin_Cron_Secret_2024');
}

if ($providedKey !== CRON_SECRET_KEY && $providedKey !== (defined('UI_API_KEY') ? UI_API_KEY : '')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized'], JSON_UNESCAPED_UNICODE);
    exit;
}

// 2. Dependencies
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../repositories/SyncQueueRepository.php';
require_once __DIR__ . '/../services/WooCommerceService.php';
require_once __DIR__ . '/../services/SyncQueueWorker.php';

try {
    // 3. Setup
    $database = new Database();
    $db = $database->getConnection();

    if (!defined('WOOCOMMERCE_API_URL') || !defined('WOOCOMMERCE_CONSUMER_KEY')) {
        throw new Exception("WooCommerce config missing (WOOCOMMERCE_API_URL / CONSUMER_KEY)");
    }

    $repo       = new SyncQueueRepository($db);
    $wooService = new WooCommerceService(WOOCOMMERCE_API_URL, WOOCOMMERCE_CONSUMER_KEY, WOOCOMMERCE_CONSUMER_SECRET);
    $limit      = isset($_GET['limit']) ? max(1, min(50, (int) $_GET['limit'])) : 10;
    $worker     = new SyncQueueWorker($db, $repo, $wooService, $limit);

    // 4. Status-only mode
    if (isset($_GET['status'])) {
        $status = $worker->getStatus();
        echo json_encode([
            'success' => true,
            'mode'    => 'status_only',
            'queue'   => $status,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }

    // 5. Process batch
    $startTime = microtime(true);
    $result    = $worker->processBatch();
    $duration  = round(microtime(true) - $startTime, 3);

    $response = [
        'success'   => true,
        'message'   => "Processed {$result['processed']} items in {$duration}s",
        'duration'  => $duration,
        'summary'   => [
            'processed' => $result['processed'],
            'succeeded' => $result['succeeded'],
            'failed'    => $result['failed'],
            'skipped'   => $result['skipped'],
        ],
        'details'   => $result['details'],
    ];

    // Flag if there might be more items to process
    if ($result['processed'] >= $limit) {
        $response['has_more'] = true;
    }

    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
        'file'    => basename($e->getFile()) . ':' . $e->getLine(),
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    error_log("Wholesale Sync Trigger Error: " . $e->getMessage());
}
