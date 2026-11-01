<?php
// E:\proje\my_api\central_api\tests\test_bale_direct.php
// تست مستقیم اتصال به بله — بدون نیاز به کانال یا تنظیمات دیتابیس

ini_set('display_errors', 1);
error_reporting(E_ALL);
header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/../config/config.php';

// دریافت توکن و چت آیدی از URL یا از config
$token   = $_GET['token']   ?? (defined('BALE_BOT_TOKEN')           ? BALE_BOT_TOKEN           : '');
$chatId  = $_GET['chat_id'] ?? (defined('BALE_NOTIFICATION_CHAT_ID') ? BALE_NOTIFICATION_CHAT_ID : '');
$action  = $_GET['action']  ?? 'send_message'; // send_message | get_updates | get_me

if (empty($token)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error'   => 'توکن بازو مشخص نیست. پارامتر ?token=YOUR_TOKEN را به آدرس اضافه کنید.',
        'example' => '?token=1234567890:ABCDEF&chat_id=987654321&action=send_message'
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

$baseUrl = "https://tapi.bale.ai/bot{$token}";

// ─────────────────────────────────────────────
// اکشن: get_me — اطمینان از صحت توکن
// ─────────────────────────────────────────────
if ($action === 'get_me') {
    $url = "{$baseUrl}/getMe";
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error    = curl_error($ch);
    curl_close($ch);

    $decoded = json_decode($response, true);
    echo json_encode([
        'action'    => 'get_me',
        'http_code' => $httpCode,
        'curl_error'=> $error ?: null,
        'response'  => $decoded,
        'success'   => isset($decoded['ok']) && $decoded['ok'] === true
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

// ─────────────────────────────────────────────
// اکشن: get_updates — پیدا کردن Chat ID
// ─────────────────────────────────────────────
if ($action === 'get_updates') {
    $url = "{$baseUrl}/getUpdates";
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error    = curl_error($ch);
    curl_close($ch);

    $decoded  = json_decode($response, true);
    $chatIds  = [];
    if (isset($decoded['result']) && is_array($decoded['result'])) {
        foreach ($decoded['result'] as $update) {
            $msg = $update['message'] ?? $update['channel_post'] ?? null;
            if ($msg) {
                $chatIds[] = [
                    'chat_id'   => $msg['chat']['id']      ?? '?',
                    'chat_type' => $msg['chat']['type']    ?? '?',
                    'chat_title'=> $msg['chat']['title']   ?? ($msg['chat']['username'] ?? '?'),
                    'from_id'   => $msg['from']['id']      ?? '?',
                    'from_name' => ($msg['from']['first_name'] ?? '') . ' ' . ($msg['from']['last_name'] ?? ''),
                    'text'      => $msg['text']            ?? '(no text)'
                ];
            }
        }
    }

    echo json_encode([
        'action'           => 'get_updates',
        'http_code'        => $httpCode,
        'curl_error'       => $error ?: null,
        'success'          => isset($decoded['ok']) && $decoded['ok'] === true,
        'found_chat_ids'   => $chatIds,
        'tip'              => 'اگر لیست خالی بود، ابتدا به بازو /start بزنید، سپس این آدرس را مجدداً باز کنید.',
        'raw_updates_count'=> count($decoded['result'] ?? [])
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

// ─────────────────────────────────────────────
// اکشن: send_message — ارسال پیام تست
// ─────────────────────────────────────────────
if (empty($chatId)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error'   => 'Chat ID مشخص نیست. پارامتر ?chat_id=YOUR_CHAT_ID را اضافه کنید.',
        'tip'     => "ابتدا با action=get_updates ، Chat ID خود را پیدا کنید: ?token={$token}&action=get_updates"
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

$url = "{$baseUrl}/sendMessage";

$nowDate  = date('Y-m-d H:i:s');
$message  = "✅ <b>تست اتصال موفق!</b>\n\n"
          . "🤖 بازوی سیستم پچین با موفقیت به بله متصل شد.\n"
          . "📅 زمان تست: <code>{$nowDate}</code>\n\n"
          . "🛒 این پیام یعنی اعلان سفارشات و انتشار محصولات در بله به درستی کار می‌کند.";

$payload = [
    'chat_id'    => $chatId,
    'text'       => $message,
    'parse_mode' => 'HTML'
];

$ch = curl_init($url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
curl_setopt($ch, CURLOPT_TIMEOUT, 20);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$error    = curl_error($ch);
curl_close($ch);

$decoded = json_decode($response, true);
$success = isset($decoded['ok']) && $decoded['ok'] === true;

echo json_encode([
    'action'     => 'send_message',
    'success'    => $success,
    'http_code'  => $httpCode,
    'curl_error' => $error ?: null,
    'bale_ok'    => $decoded['ok'] ?? false,
    'message_id' => $decoded['result']['message_id'] ?? null,
    'error_desc' => $decoded['description'] ?? null,
    'sent_to_chat_id' => $chatId,
    'next_step'  => $success 
        ? '✅ اتصال تأیید شد! حالا توکن و chat_id را در config.php روی سرور ثبت کنید.'
        : '❌ خطا در ارسال. جزئیات error_desc را بررسی کنید.',
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
