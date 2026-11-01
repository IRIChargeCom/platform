<?php
// E:\proje\my_api\central_api\tests\diagnose_webhooks.php
// Webhook Diagnostics & Registration Panel for Telegram, Bale, and Rubika

ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

// Auth Check
$providedKey = $_GET['key'] ?? '';
$validKey = defined('UI_API_KEY') ? UI_API_KEY : 'P@ch!n_U!_S3cr3t_K$y_2024';
if (empty($providedKey) || $providedKey !== $validKey) {
    http_response_code(403);
    echo "<h1 style='color: red; text-align: center; margin-top: 50px;'>403 Forbidden</h1><p style='text-align: center;'>سند اعتبار نامعتبر است. پارامتر key را در آدرس مشخص کنید.</p>";
    exit;
}

$siteUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http") . "://" . $_SERVER['HTTP_HOST'];
// Default Webhook URLs
$suggestedTelegramWebhook = "http://gem.1dafe.ir/telegram_webhook.php";
$suggestedBaleWebhook = $siteUrl . "/central_api/api/telegram_handler.php?type=bale";
$suggestedRubikaWebhook = $siteUrl . "/central_api/api/telegram_handler.php?type=rubika";

$ajaxAction = $_GET['action'] ?? '';

if (!empty($ajaxAction)) {
    header('Content-Type: application/json; charset=utf-8');
    
    $messenger = $_GET['messenger'] ?? '';
    
    try {
        if ($ajaxAction === 'get_info') {
            if ($messenger === 'telegram') {
                $res = callTelegramMethod('getWebhookInfo');
                echo json_encode(['success' => true, 'data' => $res]);
            } elseif ($messenger === 'bale') {
                $res = callBaleMethod('getWebhookInfo');
                echo json_encode(['success' => true, 'data' => $res]);
            } elseif ($messenger === 'rubika') {
                // Rubika doesn't have a standard getWebhookInfo. We mock a helpful response or try to getMe
                $res = callRubikaMethod('getMe');
                echo json_encode(['success' => true, 'data' => [
                    'info' => 'روبیکا متد getWebhookInfo ندارد. جهت بررسی کارکرد، وضعیت ربات (getMe) در زیر آورده شده است.',
                    'getMe_response' => $res
                ]]);
            } else {
                echo json_encode(['success' => false, 'error' => 'پیام‌رسان نامعتبر است.']);
            }
            exit;
        }

        if ($ajaxAction === 'set_webhook') {
            $url = $_GET['url'] ?? '';
            if (empty($url)) {
                echo json_encode(['success' => false, 'error' => 'آدرس وب‌هوک مشخص نشده است.']);
                exit;
            }

            if ($messenger === 'telegram') {
                $res = callTelegramMethod('setWebhook', ['url' => $url]);
                echo json_encode(['success' => true, 'data' => $res]);
            } elseif ($messenger === 'bale') {
                $res = callBaleMethod('setWebhook', ['url' => $url]);
                echo json_encode(['success' => true, 'data' => $res]);
            } elseif ($messenger === 'rubika') {
                // Rubika uses updateBotEndpoints (plural) with type parameter.
                // We must register the URL for both ReceiveUpdate and ReceiveInlineMessage.
                $res = callRubikaMethod('updateBotEndpoints', ['url' => $url, 'type' => 'ReceiveUpdate']);
                $resInline = callRubikaMethod('updateBotEndpoints', ['url' => $url, 'type' => 'ReceiveInlineMessage']);
                echo json_encode(['success' => true, 'data' => [
                    'ReceiveUpdate' => $res,
                    'ReceiveInlineMessage' => $resInline
                ]]);
            } else {
                echo json_encode(['success' => false, 'error' => 'پیام‌رسان نامعتبر است.']);
            }
            exit;
        }

        if ($ajaxAction === 'delete_webhook') {
            if ($messenger === 'telegram') {
                $res = callTelegramMethod('deleteWebhook');
                echo json_encode(['success' => true, 'data' => $res]);
            } elseif ($messenger === 'bale') {
                $res = callBaleMethod('deleteWebhook');
                echo json_encode(['success' => true, 'data' => $res]);
            } elseif ($messenger === 'rubika') {
                // To remove endpoint in Rubika, update it with an empty URL
                $res = callRubikaMethod('updateBotEndpoints', ['url' => '', 'type' => 'ReceiveUpdate']);
                $resInline = callRubikaMethod('updateBotEndpoints', ['url' => '', 'type' => 'ReceiveInlineMessage']);
                echo json_encode(['success' => true, 'data' => [
                    'ReceiveUpdate' => $res,
                    'ReceiveInlineMessage' => $resInline
                ]]);
            } else {
                echo json_encode(['success' => false, 'error' => 'پیام‌رسان نامعتبر است.']);
            }
            exit;
        }

        if ($ajaxAction === 'send_test') {
            $targetChat = $_GET['chat_id'] ?? '';
            $text = "🔔 **تست ارتباط وب‌هوک و ارسال پیام**\n\nاین پیام آزمایشی جهت تایید کارکرد بات فرستاده شده است.\n⏱ زمان: " . date('Y-m-d H:i:s');
            
            if ($messenger === 'telegram') {
                $chatId = !empty($targetChat) ? $targetChat : TELEGRAM_CHAT_ID;
                $res = callTelegramMethod('sendMessage', ['chat_id' => $chatId, 'text' => $text, 'parse_mode' => 'Markdown']);
                echo json_encode(['success' => true, 'data' => $res]);
            } elseif ($messenger === 'bale') {
                $chatId = !empty($targetChat) ? $targetChat : BALE_NOTIFICATION_CHAT_ID;
                $res = callBaleMethod('sendMessage', ['chat_id' => $chatId, 'text' => $text, 'parse_mode' => 'Markdown']);
                echo json_encode(['success' => true, 'data' => $res]);
            } elseif ($messenger === 'rubika') {
                $chatId = !empty($targetChat) ? $targetChat : RUBIKA_NOTIFICATION_CHAT_ID;
                // Rubika doesn't support Markdown parser well in default v3, strip tags or send plain
                $res = callRubikaMethod('sendMessage', ['chat_id' => $chatId, 'text' => strip_tags($text)]);
                echo json_encode(['success' => true, 'data' => $res]);
            } else {
                echo json_encode(['success' => false, 'error' => 'پیام‌رسان نامعتبر است.']);
            }
            exit;
        }
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
}

// Helper cURL call functions
function callTelegramMethod($method, $payload = []) {
    $relayUrl = defined('TELEGRAM_RELAY_URL') ? TELEGRAM_RELAY_URL : '';
    $relaySecret = defined('TELEGRAM_RELAY_SECRET') ? TELEGRAM_RELAY_SECRET : '';
    $token = defined('TELEGRAM_BOT_TOKEN') ? TELEGRAM_BOT_TOKEN : '';

    if (empty($relayUrl) || empty($token)) {
        throw new Exception('پیکربندی تلگرام یا آدرس رله در config.php ناقص است.');
    }

    $ch = curl_init($relayUrl);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'X-RELAY-SECRET: ' . $relaySecret,
        'X-Bot-Token: ' . $token,
        'X-Telegram-Method: ' . $method
    ]);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($error) {
        throw new Exception('خطای ارتباط با رله تلگرام: ' . $error);
    }

    return json_decode($response, true) ?: $response;
}

function callBaleMethod($method, $payload = []) {
    $token = defined('BALE_BOT_TOKEN') ? BALE_BOT_TOKEN : '';
    if (empty($token)) {
        throw new Exception('توکن ربات بله (BALE_BOT_TOKEN) در config.php تعریف نشده است.');
    }

    $url = "https://tapi.bale.ai/bot{$token}/{$method}";

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($error) {
        throw new Exception('خطای ارتباط با ای‌پی‌آی بله: ' . $error);
    }

    return json_decode($response, true) ?: $response;
}

function callRubikaMethod($method, $payload = []) {
    $token = defined('RUBIKA_BOT_TOKEN') ? RUBIKA_BOT_TOKEN : '';
    if (empty($token)) {
        throw new Exception('توکن ربات روبیکا (RUBIKA_BOT_TOKEN) در config.php تعریف نشده است.');
    }

    $url = "https://botapi.rubika.ir/v3/{$token}/{$method}";

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    
    $postData = empty($payload) ? '{}' : json_encode($payload);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($error) {
        throw new Exception('خطای ارتباط با ای‌پی‌آی روبیکا: ' . $error);
    }

    return json_decode($response, true) ?: $response;
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>مدیریت و ثبت وب‌هوک ربات‌ها | پچین اتومیشن</title>
    <link href="https://fonts.googleapis.com/css2?family=Vazirmatn:wght@300;400;700;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --bg-color: #0d1117;
            --card-bg: #161b22;
            --primary: #58a6ff;
            --success: #2ea44f;
            --danger: #da3637;
            --warning: #d29922;
            --border: #30363d;
            --text-main: #c9d1d9;
            --text-muted: #8b949e;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            font-family: 'Vazirmatn', sans-serif;
        }

        body {
            background-color: var(--bg-color);
            color: var(--text-main);
            padding: 2rem 1rem;
            min-height: 100vh;
        }

        .container {
            max-width: 1100px;
            margin: 0 auto;
        }

        header {
            text-align: center;
            margin-bottom: 2rem;
            padding-bottom: 1.5rem;
            border-bottom: 1px solid var(--border);
        }

        header h1 {
            font-size: 1.8rem;
            font-weight: 900;
            color: var(--primary);
            margin-bottom: 0.5rem;
        }

        header p {
            color: var(--text-muted);
            font-size: 0.95rem;
        }

        .alert {
            background-color: rgba(210, 153, 34, 0.15);
            border: 1px solid var(--warning);
            color: #ffdf7e;
            padding: 1rem;
            border-radius: 8px;
            margin-bottom: 2rem;
            font-size: 0.9rem;
            line-height: 1.6;
        }

        .alert i {
            margin-left: 0.5rem;
            font-size: 1.1rem;
            vertical-align: middle;
        }

        .grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));
            gap: 1.5rem;
            margin-bottom: 2rem;
        }

        .card {
            background-color: var(--card-bg);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 1.5rem;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
        }

        .card-header {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            margin-bottom: 1rem;
            border-bottom: 1px solid var(--border);
            padding-bottom: 0.75rem;
        }

        .card-header i {
            font-size: 1.5rem;
        }

        .telegram-color { color: #0088cc; }
        .bale-color { color: #3b82f6; }
        .rubika-color { color: #e11d48; }

        .card-header h2 {
            font-size: 1.2rem;
            font-weight: 700;
        }

        .form-group {
            margin-bottom: 1rem;
        }

        .form-group label {
            display: block;
            font-size: 0.8rem;
            color: var(--text-muted);
            margin-bottom: 0.35rem;
        }

        .form-group input {
            width: 100%;
            background-color: #0d1117;
            border: 1px solid var(--border);
            color: var(--text-main);
            padding: 0.5rem;
            border-radius: 6px;
            font-size: 0.85rem;
            direction: ltr;
        }

        .button-group {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem;
            margin-top: 1rem;
        }

        .btn {
            flex: 1;
            min-width: 90px;
            background-color: #21262d;
            color: var(--text-main);
            border: 1px solid var(--border);
            padding: 0.5rem 0.75rem;
            border-radius: 6px;
            cursor: pointer;
            font-size: 0.8rem;
            font-weight: bold;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.35rem;
            transition: background 0.2s;
        }

        .btn:hover {
            background-color: #30363d;
        }

        .btn-primary {
            background-color: var(--primary);
            color: #0d1117;
            border-color: var(--primary);
        }

        .btn-primary:hover {
            background-color: #478cd9;
        }

        .btn-success {
            background-color: var(--success);
            color: white;
            border-color: var(--success);
        }

        .btn-success:hover {
            background-color: #2c974b;
        }

        .btn-danger {
            background-color: var(--danger);
            color: white;
            border-color: var(--danger);
        }

        .btn-danger:hover {
            background-color: #b92e2f;
        }

        .console {
            background-color: #05070a;
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 1rem;
            font-family: monospace;
            font-size: 0.8rem;
            max-height: 250px;
            overflow-y: auto;
            white-space: pre-wrap;
            color: #39ff14;
            margin-top: 1rem;
            direction: ltr;
            text-align: left;
        }

        .help-card {
            background-color: var(--card-bg);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 1.5rem;
            margin-top: 1.5rem;
        }

        .help-card h3 {
            font-size: 1.1rem;
            color: var(--primary);
            margin-bottom: 0.75rem;
        }

        .help-card ul {
            padding-right: 1.25rem;
            font-size: 0.85rem;
            line-height: 1.7;
        }

        .help-card li {
            margin-bottom: 0.5rem;
        }

        .help-card code {
            background-color: #21262d;
            padding: 0.15rem 0.35rem;
            border-radius: 4px;
            font-size: 0.8rem;
            color: #ff7b72;
            word-break: break-all;
        }

        .loader {
            display: inline-block;
            width: 12px;
            height: 12px;
            border: 2px solid rgba(255,255,255,0.3);
            border-radius: 50%;
            border-top-color: #fff;
            animation: spin 1s ease-in-out infinite;
        }

        @keyframes spin {
            to { transform: rotate(360deg); }
        }
    </style>
</head>
<body>

<div class="container">
    <header>
        <h1>عیب‌یابی و تنظیم وب‌هوک پیام‌رسان‌ها</h1>
        <p>بررسی زنده اتصالات و ثبت آدرس وب‌هوک برای دریافت پیام‌های کاربران در ربات‌ها</p>
    </header>

    <div class="alert">
        <p><i class="fa-solid fa-circle-info"></i> <strong>مکانیزم اتصال ربات‌ها:</strong> ربات‌های پیام‌رسان به صورت <strong>وب‌هوک (Webhook)</strong> با سیستم ما در ارتباط هستند. به محض اینکه کاربر پیامی (مانند <code>/start</code> یا دکمه استعلام) در ربات می‌فرستد، سرور پیام‌رسان آن را به آدرس وب‌هوک ثبت‌شده ارسال می‌کند. اگر وب‌هوک ثبت نشده باشد یا آدرس آن اشتباه باشد، هیچ پاسخ و واکنشی رخ نخواهد داد.</p>
    </div>

    <div class="grid">
        <!-- BALE CARD -->
        <div class="card">
            <div>
                <div class="card-header">
                    <i class="fa-solid fa-comments bale-color"></i>
                    <h2>پیام‌رسان بله (Bale Bot)</h2>
                </div>
                <div class="form-group">
                    <label>توکن ربات بله (از دایرکتوری پیکربندی):</label>
                    <input type="text" readonly value="<?= defined('BALE_BOT_TOKEN') ? substr(BALE_BOT_TOKEN, 0, 15) . '...' : 'تنظیم نشده' ?>">
                </div>
                <div class="form-group">
                    <label>آدرس وب‌هوک پیشنهادی (مستقیم سرور ایران):</label>
                    <input type="text" id="bale_url" value="<?= $suggestedBaleWebhook ?>">
                </div>
            </div>
            <div>
                <div class="button-group">
                    <button class="btn btn-primary" onclick="action('bale', 'get_info')">وضعیت وب‌هوک</button>
                    <button class="btn btn-success" onclick="registerWebhook('bale')">ثبت وب‌هوک</button>
                    <button class="btn btn-danger" onclick="action('bale', 'delete_webhook')">حذف وب‌هوک</button>
                </div>
                <div class="button-group">
                    <button class="btn" style="width: 100%;" onclick="sendTestMessage('bale')">
                        <i class="fa-solid fa-paper-plane"></i> ارسال پیام تست خروجی
                    </button>
                </div>
                <div class="console" id="bale_console">برای شروع یک دکمه را بزنید...</div>
            </div>
        </div>

        <!-- TELEGRAM CARD -->
        <div class="card">
            <div>
                <div class="card-header">
                    <i class="fa-brands fa-telegram telegram-color"></i>
                    <h2>تلگرام (Telegram Bot)</h2>
                </div>
                <div class="form-group">
                    <label>آدرس رله تلگرام (جهت دور زدن فیلترینگ):</label>
                    <input type="text" readonly value="<?= defined('TELEGRAM_RELAY_URL') ? TELEGRAM_RELAY_URL : 'تنظیم نشده' ?>">
                </div>
                <div class="form-group">
                    <label>آدرس وب‌هوک پیشنهادی تلگرام (روی سرور خارج):</label>
                    <input type="text" id="telegram_url" value="<?= $suggestedTelegramWebhook ?>">
                </div>
            </div>
            <div>
                <div class="button-group">
                    <button class="btn btn-primary" onclick="action('telegram', 'get_info')">وضعیت وب‌هوک</button>
                    <button class="btn btn-success" onclick="registerWebhook('telegram')">ثبت وب‌هوک</button>
                    <button class="btn btn-danger" onclick="action('telegram', 'delete_webhook')">حذف وب‌هوک</button>
                </div>
                <div class="button-group">
                    <button class="btn" style="width: 100%;" onclick="sendTestMessage('telegram')">
                        <i class="fa-solid fa-paper-plane"></i> ارسال پیام تست خروجی
                    </button>
                </div>
                <div class="console" id="telegram_console">برای شروع یک دکمه را بزنید...</div>
            </div>
        </div>

        <!-- RUBIKA CARD -->
        <div class="card">
            <div>
                <div class="card-header">
                    <i class="fa-solid fa-robot rubika-color"></i>
                    <h2>روبیکا (Rubika Bot)</h2>
                </div>
                <div class="form-group">
                    <label>توکن ربات روبیکا (از دایرکتوری پیکربندی):</label>
                    <input type="text" readonly value="<?= defined('RUBIKA_BOT_TOKEN') ? substr(RUBIKA_BOT_TOKEN, 0, 15) . '...' : 'تنظیم نشده' ?>">
                </div>
                <div class="form-group">
                    <label>آدرس وب‌هوک پیشنهادی (مستقیم سرور ایران):</label>
                    <input type="text" id="rubika_url" value="<?= $suggestedRubikaWebhook ?>">
                </div>
            </div>
            <div>
                <div class="button-group">
                    <button class="btn btn-primary" onclick="action('rubika', 'get_info')">وضعیت وب‌هوک</button>
                    <button class="btn btn-success" onclick="registerWebhook('rubika')">ثبت وب‌هوک</button>
                    <button class="btn btn-danger" onclick="action('rubika', 'delete_webhook')">حذف وب‌هوک</button>
                </div>
                <div class="button-group">
                    <button class="btn" style="width: 100%;" onclick="sendTestMessage('rubika')">
                        <i class="fa-solid fa-paper-plane"></i> ارسال پیام تست خروجی
                    </button>
                </div>
                <div class="console" id="rubika_console">برای شروع یک دکمه را بزنید...</div>
            </div>
        </div>
    </div>

    <!-- HELP CARD -->
    <div class="help-card">
        <h3>راهنمای فنی عیب‌یابی وب‌هوک‌ها</h3>
        <ul>
            <li><strong>وب‌هوک بله و روبیکا:</strong> به صورت مستقیم روی سرور ایران شما یعنی <code>https://1dafe.ir/central_api/api/telegram_handler.php?type=bale</code> ثبت می‌شود. سرورهای بله و روبیکا بدون مشکل فیلترینگ با ایران در ارتباط هستند.</li>
            <li><strong>وب‌هوک تلگرام:</strong> تلگرام به دلیل فیلترینگ نمی‌تواند به صورت مستقیم با سرور ایران ارتباط داشته باشد. به همین دلیل وب‌هوک تلگرام باید به آدرس فایل <code>telegram_webhook.php</code> روی هاست خارج از ایران شما (مثلا <code>http://gem.1dafe.ir/telegram_webhook.php</code>) اشاره کند.</li>
            <li><strong>بررسی فایل رله تلگرام در هاست خارج:</strong> فایل <code>telegram_webhook.php</code> روی هاست خارج شما (<code>gem.1dafe.ir</code>) باید تنظیم شده باشد تا پیام‌ها را به آدرس سرور ایران شما هدایت کند. مطمئن شوید در خط ۱۱ آن فایل، آدرس به فرمت زیر است:
                <br><code>define('CENTRAL_API_URL', 'https://1dafe.ir/central_api/api/telegram_handler.php?type=telegram');</code>
            </li>
            <li><strong>رمزهای عبور:</strong> مقدار هدر <code>X-RELAY-SECRET</code> در ارتباط رله تلگرام استفاده می‌شود که باید با مقدار <code>TELEGRAM_RELAY_SECRET</code> در فایل <code>config.php</code> سرور ایران و مقدار <code>RELAY_SECRET</code> در سرور خارج هماهنگ باشد.</li>
        </ul>
    </div>
</div>

<script>
    const apiKey = '<?= $providedKey ?>';

    function action(messenger, act) {
        const consoleEl = document.getElementById(`${messenger}_console`);
        consoleEl.innerHTML = `<span class="loader"></span> در حال بررسی...`;
        
        fetch(`?key=${apiKey}&action=${act}&messenger=${messenger}`)
            .then(res => res.json())
            .then(data => {
                consoleEl.innerHTML = JSON.stringify(data.data || data, null, 2);
            })
            .catch(err => {
                consoleEl.innerHTML = `خطا: ${err.message}`;
            });
    }

    function registerWebhook(messenger) {
        const url = document.getElementById(`${messenger}_url`).value;
        const consoleEl = document.getElementById(`${messenger}_console`);
        consoleEl.innerHTML = `<span class="loader"></span> در حال ثبت وب‌هوک...`;

        fetch(`?key=${apiKey}&action=set_webhook&messenger=${messenger}&url=${encodeURIComponent(url)}`)
            .then(res => res.json())
            .then(data => {
                consoleEl.innerHTML = JSON.stringify(data.data || data, null, 2);
            })
            .catch(err => {
                consoleEl.innerHTML = `خطا: ${err.message}`;
            });
    }

    function sendTestMessage(messenger) {
        const consoleEl = document.getElementById(`${messenger}_console`);
        const chat_id = prompt('شناسه چت کاربری (Chat ID) را وارد کنید (در صورت خالی گذاشتن، مقدار پیش‌فرض استفاده می‌شود):');
        
        consoleEl.innerHTML = `<span class="loader"></span> در حال ارسال پیام تست...`;

        fetch(`?key=${apiKey}&action=send_test&messenger=${messenger}&chat_id=${encodeURIComponent(chat_id || '')}`)
            .then(res => res.json())
            .then(data => {
                consoleEl.innerHTML = JSON.stringify(data.data || data, null, 2);
            })
            .catch(err => {
                consoleEl.innerHTML = `خطا: ${err.message}`;
            });
    }
</script>
</body>
</html>
