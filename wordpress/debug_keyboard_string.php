<?php
// debug_keyboard_string.php
require_once 'central_api/config/config.php';

$relayUrl = defined('TELEGRAM_RELAY_URL') ? TELEGRAM_RELAY_URL : '';
$relaySecret = defined('TELEGRAM_RELAY_SECRET') ? TELEGRAM_RELAY_SECRET : '';
$botToken = defined('TELEGRAM_BOT_TOKEN') ? TELEGRAM_BOT_TOKEN : '';
$chatId = defined('TELEGRAM_CHAT_ID') ? TELEGRAM_CHAT_ID : '';

echo "<h3>Sending Direct Request (String Markup)...</h3>";

$keyboardArray = [
    'inline_keyboard' => [
        [
            ['text' => '✅ دکمه رشته‌ای', 'callback_data' => 'test_string']
        ]
    ]
];

$payload = [
    'token' => $botToken,
    'method' => 'sendMessage',
    'chat_id' => $chatId,
    'text' => 'تست دکمه رشته‌ای',
    'parse_mode' => 'HTML',
    'reply_markup' => json_encode($keyboardArray) // ENCODED AS STRING
];

$ch = curl_init($relayUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Content-Type: application/json',
    'X-RELAY-SECRET: ' . $relaySecret
]);

$response = curl_exec($ch);
curl_close($ch);

echo "<h4>Payload Sent:</h4><pre>" . json_encode($payload, JSON_PRETTY_PRINT) . "</pre>";
echo "<h4>Response:</h4><pre>" . htmlspecialchars($response) . "</pre>";
?>