<?php
// central_api/process_product_queue.php

echo "CRON: Script started at " . date('Y-m-d H:i:s') . "\n";

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/Database.php';
require_once __DIR__ . '/services/ProductService.php';

echo "CRON: Required files included.\n";

// تنظیمات Local API
// این مقادیر باید با تنظیمات Local API شما مطابقت داشته باشند
$localApiUrl = 'https://sell.iddns.ir:5001'; // آدرس Local API
$localApiKey = '@649a95K@8F1G9H2J3K4L6P7O8I9U1Y2T3R4E5'; // کلید API که در ProductSyncController.cs تنظیم کردید

try {
    echo "CRON: Attempting to get database connection...\n";
    $database = new Database();
    $db = $database->getConnection();

    if ($db === null) {
        echo "CRON: Database connection failed (db is null).\n";
        error_log("CRON: خطای دیتابیس در process_product_queue.php");
        exit();
    }
    echo "CRON: Database connection successful.\n";

    echo "CRON: Initializing ProductService...\n";
    $productService = new ProductService($db);
    echo "CRON: Calling processProductSyncQueue...\n";
    $report = $productService->processProductSyncQueue($localApiUrl, $localApiKey, 10); // پردازش 10 آیتم در هر اجرا
    echo "CRON: processProductSyncQueue returned.\n";

    // می‌توانید گزارش را لاگ کنید یا به ایمیل ارسال کنید
    error_log("CRON: Product Sync Queue Report: " . json_encode($report));
    echo "CRON: Report logged.\n";

} catch (Exception $e) {
    echo "CRON: Exception caught: " . $e->getMessage() . "\n";
    error_log("CRON: خطای استثنایی در process_product_queue.php: " . $e->getMessage());
} finally {
    echo "CRON: Script finished.\n";
}
?>