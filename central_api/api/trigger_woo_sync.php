<?php
// central_api/api/trigger_woo_sync.php

// 1. Security & Config
require_once __DIR__ . '/cors.php';
header('Content-Type: application/json');

// You might want to protect this more securely, but for now we use the existing UI Key or a specific one.
// We'll reuse the auth logic but allow a 'key' GET param for Cron Jobs that might not send headers easily.
$providedKey = $_GET['key'] ?? $_SERVER['HTTP_X_API_KEY'] ?? '';

// Load Config to check keys
require_once __DIR__ . '/../config/config.php';

// Define a valid key for CRON (could be in config, here hardcoded or reused)
if (!defined('CRON_SECRET_KEY')) {
    define('CRON_SECRET_KEY', defined('UI_API_KEY') ? UI_API_KEY : 'Pachin_Cron_Secret_2024');
}

if ($providedKey !== CRON_SECRET_KEY && $providedKey !== (defined('UI_API_KEY') ? UI_API_KEY : '')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/ProductService.php';

// 2. Execution
try {
    $database = new Database();
    $db = $database->getConnection();
    
    // Check WC Credentials again
    if (!defined('WOOCOMMERCE_API_URL') || !defined('WOOCOMMERCE_CONSUMER_KEY')) {
        throw new Exception("WooCommerce Config Missing");
    }

    $productService = new ProductService($db);
    
    // Process up to 50 items (higher limit for Cron)
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 20;
    
    // Log start
    $startTime = microtime(true);
    
    $result = $productService->processWooCommerceSyncQueue(
        WOOCOMMERCE_API_URL,
        WOOCOMMERCE_CONSUMER_KEY,
        WOOCOMMERCE_CONSUMER_SECRET,
        $limit
    );
    
    $duration = round(microtime(true) - $startTime, 3);
    
    $response = [
        'success' => true,
        'message' => "Processed queue in {$duration}s",
        'data' => $result
    ];
    
    // Optional: Auto-refresh if there are more items?
    // Not for a simple cron script, but good to know.
    if ($result['processed'] >= $limit) {
        $response['has_more'] = true;
    }

    echo json_encode($response);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
    // Log it
    error_log("Trigger Sync Error: " . $e->getMessage());
}
?>
