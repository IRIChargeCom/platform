<?php
/**
 * process_wholesale_queue.php — Phase 4: CLI Worker for Wholesale Sync Queue
 *
 * Designed for Cron Job execution. Processes pending wholesale price/inventory
 * updates from sync_queue and sends them to WooCommerce.
 *
 * Cron Example (every 5 minutes):
 *   Run: php /path/to/central_api/process_wholesale_queue.php >> /path/to/logs/wholesale_sync.log 2>&1
 *
 * NOT active by default — use trigger_wholesale_sync.php for manual testing first.
 */

// Ensure CLI execution only
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "This script is for CLI execution only. Use api/trigger_wholesale_sync.php for HTTP.";
    exit(1);
}

// Increase limits for batch processing
set_time_limit(120);
ini_set('memory_limit', '128M');

// Dependencies
require_once __DIR__ . '/config/Database.php';
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/repositories/SyncQueueRepository.php';
require_once __DIR__ . '/services/WooCommerceService.php';
require_once __DIR__ . '/services/SyncQueueWorker.php';

echo "[" . date('Y-m-d H:i:s') . "] Wholesale Sync Queue Worker starting...\n";

try {
    // Setup
    $database   = new Database();
    $db         = $database->getConnection();

    if (!defined('WOOCOMMERCE_API_URL') || !defined('WOOCOMMERCE_CONSUMER_KEY')) {
        throw new Exception("WooCommerce config missing.");
    }

    $repo       = new SyncQueueRepository($db);
    $wooService = new WooCommerceService(WOOCOMMERCE_API_URL, WOOCOMMERCE_CONSUMER_KEY, WOOCOMMERCE_CONSUMER_SECRET);
    $limit      = 20; // Conservative batch size for shared hosting
    $worker     = new SyncQueueWorker($db, $repo, $wooService, $limit);

    // Process
    $startTime = microtime(true);
    $result    = $worker->processBatch();
    $duration  = round(microtime(true) - $startTime, 3);

    // Report
    echo "[" . date('Y-m-d H:i:s') . "] Done in {$duration}s — " .
         "Processed: {$result['processed']}, " .
         "OK: {$result['succeeded']}, " .
         "Failed: {$result['failed']}, " .
         "Skipped: {$result['skipped']}\n";

    // Log details for failures only (keep log file small)
    foreach ($result['details'] as $detail) {
        if (in_array($detail['status'], ['failed', 'permanent_failure'])) {
            echo "  ⚠ Item #{$detail['id']} ({$detail['entity_type']}): {$detail['error']}\n";
        }
    }

} catch (Throwable $e) {
    echo "[" . date('Y-m-d H:i:s') . "] FATAL ERROR: " . $e->getMessage() . "\n";
    error_log("Wholesale Sync CLI Error: " . $e->getMessage());
    exit(1);
}
