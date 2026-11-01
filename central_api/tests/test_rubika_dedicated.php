<?php
// E:\proje\my_api\central_api\tests\test_rubika_dedicated.php
// تست مستقیم اختصاصی اتصالات و کارایی پیام‌رسان روبیکا (Rubika Dedicated Diagnostics)

ini_set('display_errors', 1);
error_reporting(E_ALL);
header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../services/MessengerService.php';

// Verification Key Check
$providedKey = $_GET['key'] ?? '';
if (empty($providedKey) || $providedKey !== (defined('UI_API_KEY') ? UI_API_KEY : '')) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'سند اعتبار نامعتبر است. پارامتر key را در آدرس مشخص کنید.',
        'help' => 'مثال: ?key=YOUR_UI_API_KEY'
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

$token = $_GET['token'] ?? (defined('RUBIKA_BOT_TOKEN') ? RUBIKA_BOT_TOKEN : '');
$chatId = $_GET['chat_id'] ?? (defined('RUBIKA_NOTIFICATION_CHAT_ID') ? RUBIKA_NOTIFICATION_CHAT_ID : '');
$action = $_GET['action'] ?? 'all'; // get_me | get_updates | send_text | send_photo_url | send_photo_local | all

if (empty($token)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'توکن ربات روبیکا در config.php تعریف نشده است و به صورت پارامتر URL هم ارسال نشده است.'
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

$baseUrl = "https://botapi.rubika.ir/v3/{$token}";
$results = [
    'timestamp' => date('Y-m-d H:i:s'),
    'token_preview' => substr($token, 0, 8) . '...' . substr($token, -8),
    'chat_id' => $chatId,
    'action_requested' => $action,
    'tests' => []
];

// Helper function to send simple curl request
$runCurl = function($method, $payload = null, $isMultipart = false) use ($baseUrl) {
    $url = "{$baseUrl}/{$method}";
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 25);
    curl_setopt($ch, CURLOPT_POST, true); // Force POST for all Rubika requests
    
    if ($payload) {
        if ($isMultipart) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        } else {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        }
    } else {
        // Send empty JSON body
        curl_setopt($ch, CURLOPT_POSTFIELDS, '{}');
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    }
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    
    return [
        'url' => $url,
        'http_code' => $httpCode,
        'curl_error' => $error ?: null,
        'response' => json_decode($response, true) ?: $response
    ];
};

// ─────────────────────────────────────────────
// ۱. تست GetMe (اعتبارسنجی توکن)
// ─────────────────────────────────────────────
if ($action === 'get_me' || $action === 'all') {
    $res = $runCurl('getMe');
    $success = (isset($res['response']['status']) && $res['response']['status'] === 'OK') || (isset($res['response']['ok']) && $res['response']['ok'] === true);
    $results['tests']['get_me'] = [
        'status' => $success ? 'موفق ✅' : 'ناموفق ❌',
        'details' => $res
    ];
}

// ─────────────────────────────────────────────
// ۲. تست GetUpdates (دریافت پیام‌ها و پیدا کردن شناسه عددی)
// ─────────────────────────────────────────────
if ($action === 'get_updates' || $action === 'all') {
    $res = $runCurl('getUpdates');
    $foundChats = [];
    
    if (isset($res['response']['data']['updates']) && is_array($res['response']['data']['updates'])) {
        foreach ($res['response']['data']['updates'] as $up) {
            $msg = $up['new_message'] ?? null;
            if ($msg) {
                $foundChats[] = [
                    'chat_id_guid' => $up['chat_id'] ?? 'N/A',
                    'sender_id' => $msg['sender_id'] ?? 'N/A',
                    'text' => $msg['text'] ?? '',
                    'time' => date('Y-m-d H:i:s', $up['update_time'] ?? time())
                ];
            }
        }
    }
    
    $success = (isset($res['response']['status']) && $res['response']['status'] === 'OK') || (isset($res['response']['ok']) && $res['response']['ok'] === true);
    $results['tests']['get_updates'] = [
        'status' => $success ? 'موفق ✅' : 'ناموفق ❌',
        'found_chats' => $foundChats,
        'details' => $res
    ];
}

// ─────────────────────────────────────────────
// ۳. تست ارسال پیام متنی (sendMessage)
// ─────────────────────────────────────────────
if ($action === 'send_text' || $action === 'all') {
    if (empty($chatId)) {
        $results['tests']['send_text'] = [
            'status' => 'نادیده گرفته شد ⚠️',
            'error' => 'برای تست ارسال متن، chat_id الزامی است.'
        ];
    } else {
        $payload = [
            'chat_id' => $chatId,
            'text' => "<b>تست مستقیم روبیکا - متن ساده ✅</b>\n\nارتباط سرور با روبیکا برقرار است.\n\n⏱ زمان: <code>" . date('Y-m-d H:i:s') . "</code>",
            'parse_mode' => 'HTML'
        ];
        
        // تست روش ۱: JSON (ارسال پیش‌فرض)
        $resJson = $runCurl('sendMessage', $payload);
        
        // تست روش ۲: Form Urlencoded (بسیار رایج برای پیام‌رسان‌های ایرانی)
        $urlForm = "{$baseUrl}/sendMessage";
        $chForm = curl_init($urlForm);
        curl_setopt($chForm, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($chForm, CURLOPT_TIMEOUT, 25);
        curl_setopt($chForm, CURLOPT_POST, true);
        curl_setopt($chForm, CURLOPT_POSTFIELDS, http_build_query($payload));
        $responseForm = curl_exec($chForm);
        $httpCodeForm = curl_getinfo($chForm, CURLINFO_HTTP_CODE);
        $errorForm = curl_error($chForm);
        curl_close($chForm);
        
        $decodedForm = json_decode($responseForm, true) ?: $responseForm;
        
        $success = (isset($resJson['response']['status']) && $resJson['response']['status'] === 'OK') || 
                   (isset($decodedForm['status']) && $decodedForm['status'] === 'OK') ||
                   (isset($resJson['response']['ok']) && $resJson['response']['ok'] === true) || 
                   (isset($decodedForm['ok']) && $decodedForm['ok'] === true);
        
        $results['tests']['send_text'] = [
            'status' => $success ? 'موفق ✅' : 'ناموفق ❌',
            'tip' => 'توجه کنید که شناسه chat_id در روبیکا نباید با u شروع شود! برای چت شخصی ربات با شما، باید با b شروع شود (مثلاً b0pHAl0h9V06934a3486284c8ccaad7c). اگر با u بفرستید ارور INVALID_INPUT دریافت می‌کنید.',
            'test_json' => [
                'success' => (isset($resJson['response']['status']) && $resJson['response']['status'] === 'OK'),
                'details' => $resJson
            ],
            'test_urlencoded_form' => [
                'success' => (isset($decodedForm['status']) && $decodedForm['status'] === 'OK'),
                'http_code' => $httpCodeForm,
                'curl_error' => $errorForm ?: null,
                'response' => $decodedForm
            ]
        ];
    }
}

// ─────────────────────────────────────────────
// ۴. تست ارسال عکس از طریق لینک عمومی (تصویر از داخل هاست ایران)
// ─────────────────────────────────────────────
if ($action === 'send_photo_url' || $action === 'all') {
    if (empty($chatId)) {
        $results['tests']['send_photo_url'] = [
            'status' => 'نادیده گرفته شد ⚠️',
            'error' => 'برای تست ارسال عکس، chat_id الزامی است.'
        ];
    } else {
        // استفاده از یک تصویر معتبر روی دامین خودتان در هاست ایران که فیلتر نیست!
        $photoUrl = "https://1dafe.ir/wp-content/uploads/2025/12/9A5D9EFC-ABDF-47DC-8A58-CBF399929F79.png";
        $payload = [
            'chat_id' => $chatId,
            'photo' => $photoUrl,
            'caption' => "<b>تست روبیکا - عکس از هاست ایران 🌐</b>\n\nاین عکس مستقیماً از روی سایت 1dafe.ir ارسال شده و فیلتر نیست.",
            'parse_mode' => 'HTML'
        ];
        
        // تست به روش Form Urlencoded
        $urlForm = "{$baseUrl}/sendPhoto";
        $chForm = curl_init($urlForm);
        curl_setopt($chForm, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($chForm, CURLOPT_TIMEOUT, 25);
        curl_setopt($chForm, CURLOPT_POST, true);
        curl_setopt($chForm, CURLOPT_POSTFIELDS, http_build_query($payload));
        $responseForm = curl_exec($chForm);
        $httpCodeForm = curl_getinfo($chForm, CURLINFO_HTTP_CODE);
        $errorForm = curl_error($chForm);
        curl_close($chForm);
        
        $decodedForm = json_decode($responseForm, true) ?: $responseForm;
        
        // تست به روش JSON
        $resJson = $runCurl('sendPhoto', $payload);
        
        $success = (isset($resJson['response']['status']) && $resJson['response']['status'] === 'OK') || 
                   (isset($decodedForm['status']) && $decodedForm['status'] === 'OK') ||
                   (isset($resJson['response']['ok']) && $resJson['response']['ok'] === true) || 
                   (isset($decodedForm['ok']) && $decodedForm['ok'] === true);
                   
        $results['tests']['send_photo_url'] = [
            'status' => $success ? 'موفق ✅' : 'ناموفق ❌',
            'tip' => 'روبیکا ممکن است در متد v3 ارسال عکس با آدرس URL را کلاً پشتیبانی نکند و فقط آپلود فایلی (روش ۵) را قبول کند.',
            'test_json' => $resJson,
            'test_urlencoded_form' => [
                'http_code' => $httpCodeForm,
                'curl_error' => $errorForm ?: null,
                'response' => $decodedForm
            ]
        ];
    }
}

// ─────────────────────────────────────────────
// ۵. تست ارسال عکس به صورت فیزیکی لوکال (CURLFile multipart)
// ─────────────────────────────────────────────
if ($action === 'send_photo_local' || $action === 'all') {
    if (empty($chatId)) {
        $results['tests']['send_photo_local'] = [
            'status' => 'نادیده گرفته شد ⚠️',
            'error' => 'برای تست ارسال عکس لوکال، chat_id الزامی است.'
        ];
    } else {
        // پیدا کردن تصویر لوکال روی سرور (مثلاً تصویر واترمارک)
        $localImagePath = dirname(__DIR__) . '/watermark.png';
        $tempGenerated = false;
        
        if (!file_exists($localImagePath)) {
            // اگر در XAMPP فایل واتر‌مارک موجود نبود، یک عکس موقت درجا تولید می‌کنیم تا تست متوقف نشود
            $localImagePath = __DIR__ . '/temp_diagnostic_image.png';
            $im = @imagecreatetruecolor(150, 150);
            if ($im) {
                $bg = imagecolorallocate($im, 99, 102, 241);
                imagefill($im, 0, 0, $bg);
                $textColor = imagecolorallocate($im, 255, 255, 255);
                imagestring($im, 3, 10, 65, "Pachin Rubika Test", $textColor);
                imagepng($im, $localImagePath);
                imagedestroy($im);
                $tempGenerated = true;
            }
        }
        
        if (!file_exists($localImagePath)) {
            $results['tests']['send_photo_local'] = [
                'status' => 'ناموفق ❌',
                'error' => "فایل فیزیکی در آدرس یافت نشد و ساخت فایل موقت هم با شکست مواجه شد: $localImagePath"
            ];
        } else {
            // ساخت شیء CURLFile برای آپلود چندبخشی
            $cfile = new CURLFile($localImagePath, 'image/png', basename($localImagePath));
            
            $payload = [
                'chat_id' => $chatId,
                'photo' => $cfile,
                'caption' => "<b>تست مستقیم روبیکا - آپلود عکس فیزیکی لوکال (Self-Referenced) 🚀</b>\n\nاین تست فایل فیزیکی را مستقیماً از روی هاست شما آپلود می‌کند و بدون وابستگی به دانلود اینترنتی است.",
                'parse_mode' => 'HTML'
            ];
            
            $res = $runCurl('sendPhoto', $payload, true);
            $success = (isset($res['response']['status']) && $res['response']['status'] === 'OK') || (isset($res['response']['ok']) && $res['response']['ok'] === true);
            
            $results['tests']['send_photo_local'] = [
                'status' => $success ? 'موفق ✅' : 'ناموفق ❌',
                'file_used' => $tempGenerated ? 'تصویر موقت ایجاد شده توسط اسکریپت' : 'فایل اصلی watermark.png',
                'details' => $res
            ];
            
            // پاکسازی فایل موقت در صورت تولید شدن
            if ($tempGenerated && file_exists($localImagePath)) {
                @unlink($localImagePath);
            }
        }
    }
}

echo json_encode($results, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
?>
