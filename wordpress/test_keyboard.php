<?php
// test_keyboard.php
require_once 'central_api/config/config.php';
require_once 'central_api/services/TelegramService.php';

echo "<h1>Testing Telegram Keyboard</h1>";

$telegram = new TelegramService();
$chatId = TELEGRAM_CHAT_ID;

if (empty($chatId) || $chatId === 'YOUR_CHAT_ID_HERE') {
    die("<h3 style='color:red'>Chat ID not set in config.php!</h3>");
}

echo "<p>Sending to Chat ID: $chatId</p>";

$keyboard = [
    'inline_keyboard' => [
        [
            ['text' => '✅ دکمه تست ۱', 'callback_data' => 'test_1'],
            ['text' => '❌ دکمه تست ۲', 'callback_data' => 'test_2']
        ],
        [
            ['text' => '🌐 لینک گوگل', 'url' => 'https://google.com']
        ]
    ]
];

$result = $telegram->sendMessageWithKeyboard("این یک پیام تست برای بررسی دکمه‌ها است.", $keyboard, $chatId);

echo "<pre>";
print_r($result);
echo "</pre>";

if ($result['success']) {
    echo "<h3 style='color:green'>Message sent! Check Telegram.</h3>";
} else {
    echo "<h3 style='color:red'>Failed! Error: " . ($result['error'] ?? 'Unknown') . "</h3>";
}
?>