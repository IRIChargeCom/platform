<?php
// E:\proje\my_api\central_api\tests\test_messenger_connections.php

ini_set('display_errors', 1);
error_reporting(E_ALL);

header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/MessengerService.php';

// Verification Key Check
$providedKey = $_GET['key'] ?? '';
if (empty($providedKey) || $providedKey !== (defined('UI_API_KEY') ? UI_API_KEY : '')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'سند اعتبار نامعتبر است. پارامتر key را در آدرس مشخص کنید.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $messenger = new MessengerService();
    $report = [
        'timestamp' => date('Y-m-d H:i:s'),
        'messengers' => []
    ];

    $testMessage = "<b>تست اتصال اتوماسیون پچین ✅</b>\n\nاین یک پیام آزمایشی جهت تایید ارتباط صحیح سرور شما با پیام‌رسان است.\n\n⏱ زمان تست: <code>" . date('Y-m-d H:i:s') . "</code>";
    $testPhoto = "https://images.unsplash.com/photo-1542291026-7eec264c27ff?w=600"; // Beautiful Nike Shoe Image

    // 1. TELEGRAM TEST
    if (defined('TELEGRAM_BOT_TOKEN') && !empty(TELEGRAM_BOT_TOKEN) && defined('TELEGRAM_CHAT_ID') && !empty(TELEGRAM_CHAT_ID)) {
        error_log("Testing Telegram via relay...");
        $res = $messenger->sendMessage($testMessage, TELEGRAM_CHAT_ID, 'telegram');
        $report['messengers']['telegram'] = [
            'status' => $res['success'] ? 'موفق ✅' : 'ناموفق ❌',
            'detail' => $res
        ];
    } else {
        $report['messengers']['telegram'] = [
            'status' => 'پیکربندی نشده ⚠️',
            'detail' => 'توکن یا چت‌آیدی تلگرام در config.php تعریف نشده است.'
        ];
    }

    // 2. BALE TEST
    if (defined('BALE_BOT_TOKEN') && !empty(BALE_BOT_TOKEN) && defined('BALE_NOTIFICATION_CHAT_ID') && !empty(BALE_NOTIFICATION_CHAT_ID)) {
        error_log("Testing Bale directly...");
        // Send photo with inline keyboard to show off Bale capabilities!
        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => '🌐 ورود به سایت', 'url' => 'https://1dafe.ir'],
                    ['text' => '🔄 استعلام تست', 'callback_data' => 'test_callback']
                ]
            ]
        ];
        $res = $messenger->sendPhoto($testPhoto, $testMessage . "\n\n(ارسال به همراه عکس و دکمه شیشه‌ای)", BALE_NOTIFICATION_CHAT_ID, 'bale', 'HTML', $keyboard);
        $report['messengers']['bale'] = [
            'status' => $res['success'] ? 'موفق ✅' : 'ناموفق ❌',
            'detail' => $res
        ];
    } else {
        $report['messengers']['bale'] = [
            'status' => 'پیکربندی نشده ⚠️',
            'detail' => 'توکن یا چت‌آیدی بله در config.php تعریف نشده است.'
        ];
    }

    // 3. EITAA TEST
    if (defined('EITAA_API_TOKEN') && !empty(EITAA_API_TOKEN) && defined('EITAA_NOTIFICATION_CHAT_ID') && !empty(EITAA_NOTIFICATION_CHAT_ID)) {
        error_log("Testing Eitaa via EitaaYar file upload...");
        $res = $messenger->sendPhoto($testPhoto, $testMessage . "\n\n(تست دانلود خودکار عکس و آپلود فایلی در ایتا)", EITAA_NOTIFICATION_CHAT_ID, 'eitaa');
        $report['messengers']['eitaa'] = [
            'status' => $res['success'] ? 'موفق ✅' : 'ناموفق ❌',
            'detail' => $res
        ];
    } else {
        $report['messengers']['eitaa'] = [
            'status' => 'پیکربندی نشده ⚠️',
            'detail' => 'توکن یا کانال‌آیدی ایتا در config.php تعریف نشده است.'
        ];
    }

    // 4. RUBIKA TEST
    if (defined('RUBIKA_BOT_TOKEN') && !empty(RUBIKA_BOT_TOKEN) && defined('RUBIKA_NOTIFICATION_CHAT_ID') && !empty(RUBIKA_NOTIFICATION_CHAT_ID)) {
        error_log("Testing Rubika directly...");
        $keyboard = [
            'inline_keyboard' => [
                [['text' => '🌐 ورود به سایت', 'url' => 'https://1dafe.ir']]
            ]
        ];
        $res = $messenger->sendPhoto($testPhoto, $testMessage . "\n\n(ارسال عکس به همراه دکمه شیشه‌ای در روبیکا)", RUBIKA_NOTIFICATION_CHAT_ID, 'rubika', 'HTML', $keyboard);
        $report['messengers']['rubika'] = [
            'status' => $res['success'] ? 'موفق ✅' : 'ناموفق ❌',
            'detail' => $res
        ];
    } else {
        $report['messengers']['rubika'] = [
            'status' => 'پیکربندی نشده ⚠️',
            'detail' => 'توکن یا چت‌آیدی روبیکا در config.php تعریف نشده است.'
        ];
    }

    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString()
    ], JSON_UNESCAPED_UNICODE);
}
