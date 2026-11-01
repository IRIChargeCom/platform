<?php
// E:\proje\my_api\central_api\api\bot_redirect.php
// Redirects user to bot private chat with start parameters to bypass inline button URL limits.

ini_set('display_errors', 0);
error_reporting(0);

require_once __DIR__ . '/../config/config.php';

$productId = isset($_GET['pid']) ? (int)$_GET['pid'] : 0;
$messenger = isset($_GET['type']) ? trim($_GET['type']) : 'bale';

$botUser = 'Vianza_bot';
$targetUrl = '';

if ($messenger === 'bale') {
    $botUser = defined('BALE_BOT_USERNAME') ? BALE_BOT_USERNAME : 'Vianza_bot';
    $targetUrl = "https://ble.ir/{$botUser}?start=stock_check_{$productId}";
} elseif ($messenger === 'rubika') {
    $botUser = defined('RUBIKA_BOT_USERNAME') ? RUBIKA_BOT_USERNAME : 'Vianza_bot';
    $targetUrl = "https://rubika.ir/{$botUser}?st=stock_check_{$productId}";
} else {
    $botUser = defined('TELEGRAM_BOT_USERNAME') ? TELEGRAM_BOT_USERNAME : 'Vianza_bot';
    $targetUrl = "https://t.me/{$botUser}?start=stock_check_{$productId}";
}

header("Location: " . $targetUrl);
exit;
?>
