<?php
require_once __DIR__ . '/central_api/config/config.php';
require_once __DIR__ . '/central_api/config/Database.php';
require_once __DIR__ . '/central_api/services/OrderNotificationService.php';
require_once __DIR__ . '/central_api/services/MessengerService.php';

echo "<h1>تست ارسال اعلان سفارش به پشتیبان بله</h1>";

echo "<ul>";
echo "<li>Bale Bot Token: " . (defined('BALE_BOT_TOKEN') ? substr(BALE_BOT_TOKEN, 0, 10) . '...' : 'NOT SET') . "</li>";
echo "<li>Bale Support Chat ID: " . (defined('BALE_SUPPORT_CHAT_ID') ? BALE_SUPPORT_CHAT_ID : 'NOT SET') . "</li>";
echo "</ul>";

if (isset($_GET['send'])) {
    $dbClass = new Database();
    $db = $dbClass->getConnection();
    
    // ایجاد نمونه از کلاس OrderNotificationService
    $notificationService = new OrderNotificationService($db);
    $messengerService = new MessengerService();
    
    // داده‌های فرضی برای تست فاقد قیمت
    $dummyOrderRow = [
        'order_date' => date('Y-m-d H:i:s'),
        'current_status' => 'processing',
        'total_amount' => 1580000 // این نباید در خروجی پشتیبان چاپ شود
    ];
    
    $dummyItems = [
        [
            'sku' => 'VNZ-SL-BLK-40',
            'quantity' => 2,
            'price_per_item' => 450000 // این نباید در خروجی پشتیبان چاپ شود
        ],
        [
            'sku' => 'VNZ-DM-PNK-38',
            'quantity' => 1,
            'price_per_item' => 680000 // این نباید در خروجی پشتیبان چاپ شود
        ]
    ];
    
    $dummyWebhookRaw = new stdClass();
    $dummyWebhookRaw->billing = new stdClass();
    $dummyWebhookRaw->billing->first_name = "علی";
    $dummyWebhookRaw->billing->last_name = "کینگ (تست)";
    
    // استفاده از Reflection برای صدا زدن متد private فرمت‌دهی پشتیبان
    $reflection = new ReflectionClass($notificationService);
    $method = $reflection->getMethod('formatSupportMessage');
    $method->setAccessible(true);
    
    $message = $method->invokeArgs($notificationService, [9999, $dummyOrderRow, $dummyItems, $dummyWebhookRaw]);
    
    echo "<h3>متن پیام تولید شده (بدون قیمت، حاوی SKU):</h3>";
    echo "<pre style='background: #f4f4f4; padding: 10px; border: 1px solid #ccc;'>" . htmlspecialchars($message) . "</pre>";
    
    echo "<p>در حال ارسال به بله...</p>";
    
    $res = $messengerService->sendMessage($message, BALE_SUPPORT_CHAT_ID, 'bale');
    
    echo "<pre>";
    print_r($res);
    echo "</pre>";
    
    if ($res['success']) {
        echo "<h3 style='color:green'>پیام با موفقیت به گروه بله ارسال شد!</h3>";
    } else {
        echo "<h3 style='color:red'>خطا در ارسال پیام. جزئیات خطا در بالا قابل مشاهده است.</h3>";
    }
} else {
    echo '<a href="?send=true"><button style="padding: 10px 20px; font-size: 16px; cursor: pointer;">ارسال پیام تست به پشتیبان بله</button></a>';
}
