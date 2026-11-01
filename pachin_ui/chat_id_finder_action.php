<?php
// pachin_ui/chat_id_finder_action.php
session_start();

header('Content-Type: application/json');

if (!isset($_SESSION['user_logged_in'])) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

// لود کردن کانفیگ مرکزی برای خواندن توکن‌ها
$configPath = __DIR__ . '/../central_api/config/config.php';
if (!file_exists($configPath)) {
    echo json_encode(['success' => false, 'error' => 'فایل تنظیمات مرکزی یافت نشد.']);
    exit;
}
require_once $configPath;

$inputRaw = file_get_contents('php://input');
$input = json_decode($inputRaw, true);

if (!$input) {
    echo json_encode(['success' => false, 'error' => 'ورودی نامعتبر است.']);
    exit;
}

$messenger = $input['messenger'] ?? 'bale';
$searchQuery = trim($input['search'] ?? '');

$token = '';
$apiUrl = '';
$isTelegram = false;

if ($messenger === 'bale') {
    $token = defined('BALE_BOT_TOKEN') ? BALE_BOT_TOKEN : '';
    $apiUrl = "https://tapi.bale.ai/bot{$token}/getUpdates?offset=-50";
} elseif ($messenger === 'rubika') {
    $token = defined('RUBIKA_BOT_TOKEN') ? RUBIKA_BOT_TOKEN : '';
    $apiUrl = "https://botapi.rubika.ir/v3/{$token}/getUpdates";
} elseif ($messenger === 'telegram') {
    $token = defined('TELEGRAM_BOT_TOKEN') ? TELEGRAM_BOT_TOKEN : '';
    $isTelegram = true;
    if (defined('TELEGRAM_RELAY_URL') && !empty(TELEGRAM_RELAY_URL)) {
        $apiUrl = TELEGRAM_RELAY_URL;
    } else {
        $apiUrl = "https://api.telegram.org/bot{$token}/getUpdates?offset=-50";
    }
} else {
    echo json_encode(['success' => false, 'error' => 'پیام‌رسان انتخاب شده پشتیبانی نمی‌شود.']);
    exit;
}

if (empty($token)) {
    echo json_encode(['success' => false, 'error' => "توکن مربوط به پیام‌رسان {$messenger} در فایل کانفیگ تنظیم نشده است."]);
    exit;
}

// ارسال درخواست cURL
$ch = curl_init();
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 15);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

if ($isTelegram && defined('TELEGRAM_RELAY_URL') && !empty(TELEGRAM_RELAY_URL)) {
    // از ری‌لی تلگرام استفاده می‌کنیم
    $payload = json_encode(['offset' => -50]);
    curl_setopt($ch, CURLOPT_URL, TELEGRAM_RELAY_URL);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'X-RELAY-SECRET: ' . (defined('TELEGRAM_RELAY_SECRET') ? TELEGRAM_RELAY_SECRET : ''),
        'X-Bot-Token: ' . $token,
        'X-Telegram-Method: getUpdates'
    ]);
} elseif ($messenger === 'rubika') {
    // روبیکا نیاز به درخواست POST با بدنه JSON دارد
    curl_setopt($ch, CURLOPT_URL, $apiUrl);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['start_id' => null]));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
} else {
    // اتصال مستقیم به بله یا تلگرام (بدون ری‌لی)
    curl_setopt($ch, CURLOPT_URL, $apiUrl);
}

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$error = curl_error($ch);
curl_close($ch);

if ($error) {
    echo json_encode(['success' => false, 'error' => 'خطا در ارتباط با سرور پیام‌رسان: ' . $error]);
    exit;
}

$decoded = json_decode($response, true);

// مدیریت خطای احتمالی وب‌هوک
if (isset($decoded['description']) && strpos($decoded['description'], 'webhook') !== false) {
    echo json_encode([
        'success' => false, 
        'error' => 'خطای تداخل وب‌هوک! ربات شما در حال حاضر وب‌هوک فعال دارد. برای استفاده از این بخش باید ابتدا وب‌هوک ربات خود را حذف کنید.',
        'webhook_conflict' => true,
        'delete_url' => $messenger === 'bale' ? "https://tapi.bale.ai/bot{$token}/deleteWebhook" : null
    ]);
    exit;
}

// بررسی موفقیت‌آمیز بودن پاسخ متناسب با ساختار هر پیام‌رسان
$isOk = false;
if ($messenger === 'rubika') {
    $isOk = (isset($decoded['status']) && strtoupper($decoded['status']) === 'OK');
} else {
    $isOk = (isset($decoded['ok']) && $decoded['ok'] === true);
}

if (!$decoded || !$isOk) {
    $errMsg = $decoded['description'] ?? $decoded['message'] ?? 'پاسخ نامشخص از API پیام‌رسان';
    echo json_encode(['success' => false, 'error' => $errMsg]);
    exit;
}

$results = [];

if ($messenger === 'rubika') {
    $updates = $decoded['data']['updates'] ?? [];
    foreach ($updates as $up) {
        $chatId = $up['chat_id'] ?? '';
        $msg = $up['new_message'] ?? null;
        if (!$msg) continue;

        $text = $msg['text'] ?? $msg['caption'] ?? '';
        $senderId = $msg['sender_id'] ?? 'نامشخص';
        
        // تشخیص حدودی نوع چت روبیکا از روی آیدی
        $chatType = 'private';
        if (strpos($chatId, 'g') === 0) {
            $chatType = 'group';
        } elseif (strpos($chatId, 'c') === 0) {
            $chatType = 'channel';
        }

        $chatTitle = ($chatType === 'group') ? 'گروه روبیکا' : (($chatType === 'channel') ? 'کانال روبیکا' : 'چت خصوصی روبیکا');
        
        // فیلتر متن جستجو
        if (!empty($searchQuery)) {
            if (mb_stripos($text, $searchQuery) === false && 
                mb_stripos($chatTitle, $searchQuery) === false && 
                mb_strpos((string)$chatId, $searchQuery) === false) {
                continue;
            }
        }

        $results[] = [
            'update_id' => $up['update_time'] ?? time(),
            'chat_id' => $chatId,
            'chat_title' => $chatTitle,
            'chat_type' => $chatType,
            'sender_name' => "فرستنده: " . $senderId,
            'sender_username' => '',
            'text' => $text,
            'date' => isset($msg['time']) ? date('Y-m-d H:i:s', $msg['time']) : 'نامشخص'
        ];
    }
} else {
    $updates = $decoded['result'] ?? [];
    foreach ($updates as $up) {
        $msg = $up['message'] ?? $up['edited_message'] ?? $up['callback_query']['message'] ?? null;
        if (!$msg) continue;

        $chat = $msg['chat'] ?? null;
        if (!$chat) continue;

        $chatId = $chat['id'];
        $chatTitle = $chat['title'] ?? 'چت خصوصی';
        $chatType = $chat['type'] ?? 'private';
        $text = $msg['text'] ?? $msg['caption'] ?? '';
        $from = $msg['from'] ?? null;
        $senderName = $from ? trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? '')) : 'نامشخص';
        $senderUsername = $from['username'] ?? '';

        if (!empty($searchQuery)) {
            if (mb_stripos($text, $searchQuery) === false && 
                mb_stripos($chatTitle, $searchQuery) === false && 
                mb_strpos((string)$chatId, $searchQuery) === false) {
                continue;
            }
        }

        $results[] = [
            'update_id' => $up['update_id'],
            'chat_id' => $chatId,
            'chat_title' => $chatTitle,
            'chat_type' => $chatType,
            'sender_name' => $senderName,
            'sender_username' => $senderUsername,
            'text' => $text,
            'date' => isset($msg['date']) ? date('Y-m-d H:i:s', $msg['date']) : 'نامشخص'
        ];
    }
}

// مرتب‌سازی نتایج بر اساس جدیدترین آپدیت به بالا
usort($results, function($a, $b) {
    return $b['update_id'] <=> $a['update_id'];
});

// حذف رکوردهای تکراری
$uniqueResults = [];
$seenKeys = [];
foreach ($results as $item) {
    $key = $item['chat_id'] . '_' . mb_strtolower($item['text']);
    if (!in_array($key, $seenKeys)) {
        $seenKeys[] = $key;
        $uniqueResults[] = $item;
    }
}

echo json_encode(['success' => true, 'data' => $uniqueResults]);
