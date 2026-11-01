<?php
// central_api/process_woocommerce_queue.php

// This script is designed to be run from the command line (CLI) via a CRON job.
// It will not work correctly if accessed via a web browser.
// Only product_variants (retail/variable) are synced to WooCommerce. Bulk products (bulk_products table) are never sent here.
if (php_sapi_name() !== 'cli') {
    die("This script can only be run from the command line.");
}

echo "==================================================\n";
echo "Starting WooCommerce Sync Queue Processor...\n";
echo "Time: " . date('Y-m-d H:i:s') . "\n";
echo "==================================================\n";

// Set a higher memory limit and execution time for CLI processes
ini_set('memory_limit', '256M');
set_time_limit(300); // 5 minutes

// Include required files
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/Database.php';
require_once __DIR__ . '/services/ProductService.php';
require_once __DIR__ . '/services/WooCommerceService.php'; // Dependency for ProductService

try {
    // Check if credentials are still placeholders
    if (WOOCOMMERCE_API_URL === 'https://your-woocommerce-site.com' || WOOCOMMERCE_CONSUMER_KEY === 'ck_XXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX') {
        throw new Exception("WooCommerce API credentials are not configured in central_api/config/config.php. Please update the placeholder values.");
    }

    $database = new Database();
    $db = $database->getConnection();
    $productService = new ProductService($db);

    // Define how many items to process per run
    $limit = 20;

    echo "Processing up to {$limit} items from the queue...\n";

    $result = $productService->processWooCommerceSyncQueue(
        WOOCOMMERCE_API_URL,
        WOOCOMMERCE_CONSUMER_KEY,
        WOOCOMMERCE_CONSUMER_SECRET,
        $limit
    );

    echo "\n--- Run Summary ---\n";
    echo "Items Processed: " . $result['processed'] . "\n";
    echo "Successfully Synced: " . $result['success'] . "\n";
    echo "Failed Items: " . $result['failed'] . "\n";

    if (!empty($result['errors'])) {
        echo "Errors:\n";
        foreach ($result['errors'] as $error) {
            echo "- " . $error . "\n";
        }
    }

    echo "-------------------\n";

} catch (Exception $e) {
    echo "\n!!! A CRITICAL ERROR OCCURRED !!!\n";
    echo "Error: " . $e->getMessage() . "\n";
    // Also log to the main error log
    error_log("CRITICAL ERROR in process_woocommerce_queue.php: " . $e->getMessage());
}

echo "Processor run finished.\n";
echo "==================================================\n";

?>