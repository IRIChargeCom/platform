<?php
// central_api/api/telegram_handler.php
// Version: 4.0 - Unified Multi-Messenger CRM, Onboarding Wizard & Automated WooCommerce Tracking

// --- CRASH REPORTER ---
register_shutdown_function(function() {
    $error = error_get_last();
    if ($error && ($error['type'] === E_ERROR || $error['type'] === E_PARSE || $error['type'] === E_COMPILE_ERROR)) {
        $token = defined('TELEGRAM_BOT_TOKEN') ? TELEGRAM_BOT_TOKEN : ''; 
        $chatId = defined('TELEGRAM_CHAT_ID') ? TELEGRAM_CHAT_ID : '';
        
        if (!empty($token) && !empty($chatId)) {
            $msg = "🚨 **FATAL ERROR IN WEBHOOK HANDLER**\n\n" . 
                   "Message: " . $error['message'] . "\n" . 
                   "File: " . basename($error['file']) . "\n" . 
                   "Line: " . $error['line'];
                   
            $ch = curl_init("https://api.telegram.org/bot$token/sendMessage");
            curl_setopt($ch, CURLOPT_POSTFIELDS, [
                'chat_id' => $chatId,
                'text' => $msg,
                'parse_mode' => 'Markdown'
            ]);
            @curl_exec($ch);
        }
    }
});
// ----------------------

require_once '../config/config.php';
require_once '../config/Database.php';
require_once '../services/MessengerService.php';
require_once '../services/InventoryService.php';
require_once '../services/WooCommerceService.php';
require_once '../repositories/ProductVariantRepository.php';
require_once '../repositories/ProductImageRepository.php';
require_once '../services/TelegramReferralService.php';

$type = $_GET['type'] ?? 'telegram'; // تشخیص نوع پیام‌رسان مبدا (telegram, bale, rubika)

// بررسی امنیت رله فقط برای تلگرام (چون بله و روبیکا بدون رله و مستقیم وصل می‌شوند)
if ($type === 'telegram') {
    $secret = $_SERVER['HTTP_X_RELAY_SECRET'] ?? '';
    if ($secret !== GEMINI_RELAY_SECRET) {
        http_response_code(403);
        exit('Access Denied');
    }
}

$database = new Database();
$db = $database->getConnection();
$messenger = new MessengerService();
$wooService = new WooCommerceService(WOOCOMMERCE_API_URL, WOOCOMMERCE_CONSUMER_KEY, WOOCOMMERCE_CONSUMER_SECRET);

$inventoryService = new InventoryService($db);
$productImageRepo = new ProductImageRepository($db);
$referralService = new TelegramReferralService($db, $wooService, $messenger);

$rawInput = file_get_contents('php://input');
if (empty($rawInput) && isset($_GET['mock_payload']) && isset($_GET['key']) && $_GET['key'] === UI_API_KEY) {
    $rawInput = $_GET['mock_payload'];
}

// لاگ انداختن از درخواست‌های ورودی به منظور دیباگ و عیب‌یابی وب‌هوک‌ها
if (defined('MESSENGER_DEBUG') && MESSENGER_DEBUG) {
    $logDir = __DIR__ . '/../logs';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0755, true);
    }
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $logMsg = "[" . date('Y-m-d H:i:s') . "] [Type: {$type}] [Headers: " . json_encode($headers) . "] [Payload: {$rawInput}]\n";
    @file_put_contents($logDir . '/messenger_webhook.log', $logMsg, FILE_APPEND);
}

$update = json_decode($rawInput, true);
if (!$update) exit;

// نرمال‌سازی وب‌هوک پیام‌رسان روبیکا به ساختار استاندارد تلگرام
if ($type === 'rubika' && isset($update['update'])) {
    $rubikaUpdate = $update['update'];
    $normalized = [];
    $upType = $rubikaUpdate['type'] ?? '';
    
    if (($upType === 'NewMessage' || $upType === 'StartedBot') && isset($rubikaUpdate['new_message'])) {
        $msg = $rubikaUpdate['new_message'];
        
        $buttonId = $msg['aux_data']['button_id'] ?? '';
        $isPhoneShare = (!empty($buttonId) && str_starts_with($buttonId, 'phone_'));
        // دکمه‌های reply keyboard با پیشوند rbtn_ یا btn_ ساخته می‌شوند (پشتیبانی از هر دو جهت سازگاری)
        // دکمه‌های inline callback_data واقعی دارند (مثل cmd_inventory, main_menu, ...)
        $isReplyKeyboardClick = (!empty($buttonId) && (str_starts_with($buttonId, 'rbtn_') || str_starts_with($buttonId, 'btn_')));

        // اگر button_id وجود داشت و reply keyboard یا phone share نبود، به callback_query تبدیل می‌کنیم
        if (!empty($buttonId) && !$isPhoneShare && !$isReplyKeyboardClick) {
            $normalized['callback_query'] = [
                'id' => $msg['message_id'] ?? 0,
                'from' => [
                    'id' => $rubikaUpdate['chat_id'] ?? ($msg['sender_id'] ?? 0),
                    'first_name' => 'کاربر روبیکا',
                    'username' => ''
                ],
                'message' => [
                    'message_id' => $msg['message_id'] ?? 0,
                    'chat' => [
                        'id' => $rubikaUpdate['chat_id'] ?? 0,
                        'type' => 'private'
                    ]
                ],
                'data' => $buttonId
            ];
        } else {
            // پیام معمولی، رویداد شروع ربات یا اشتراک‌گذاری شماره همراه
            $text = $msg['text'] ?? '';
            // اگر پارامتر شروع (st=) وجود داشته باشد، آن را به عنوان پارامتر start تفکیک می‌کنیم
            if (isset($msg['aux_data']['start_id']) && !empty($msg['aux_data']['start_id'])) {
                $text = '/start ' . $msg['aux_data']['start_id'];
            }
            
            $normalized['message'] = [
                'message_id' => $msg['message_id'] ?? 0,
                'chat' => [
                    'id' => $rubikaUpdate['chat_id'] ?? 0,
                    'type' => 'private'
                ],
                'text' => $text,
                'from' => [
                    'id' => $msg['sender_id'] ?? 0,
                    'first_name' => 'کاربر روبیکا',
                    'username' => ''
                ]
            ];
            
            // اشتراک‌گذاری شماره تماس در روبیکا
            if ($isPhoneShare) {
                $normalized['message']['contact'] = [
                    'phone_number' => $msg['text'] ?? '',
                    'first_name' => 'کاربر روبیکا',
                    'last_name' => ''
                ];
            } else {
                $contactData = $msg['contact'] ?? $msg['contact_message'] ?? null;
                if ($contactData) {
                    $normalized['message']['contact'] = [
                        'phone_number' => $contactData['phone_number'] ?? '',
                        'first_name' => $contactData['first_name'] ?? '',
                        'last_name' => $contactData['last_name'] ?? ''
                    ];
                }
            }
        }
    }
    
    if (!empty($normalized)) {
        $update = $normalized;
    }
}

if ($type === 'rubika' && isset($update['inline_message'])) {
    $inlineMsg = $update['inline_message'];
    $buttonId = $inlineMsg['aux_data']['button_id'] ?? '';
    $normalized = [];
    
    if (!empty($buttonId)) {
        $normalized['callback_query'] = [
            'id' => $inlineMsg['message_id'] ?? 0,
            'from' => [
                'id' => $inlineMsg['sender_id'] ?? 0,
                'first_name' => 'کاربر روبیکا',
                'username' => ''
            ],
            'message' => [
                'message_id' => $inlineMsg['message_id'] ?? 0,
                'chat' => [
                    'id' => $inlineMsg['chat_id'] ?? 0,
                    'type' => 'private'
                ]
            ],
            'data' => $buttonId
        ];
    }
    
    if (!empty($normalized)) {
        $update = $normalized;
    }
}

$chatId = 0;
$messageText = '';
$contact = null;
$callbackData = null;
$messageId = 0;
$firstName = '';
$username = '';
$callbackQueryId = '';

if (isset($update['message'])) {
    $chatId = $update['message']['chat']['id'];
    $messageText = $update['message']['text'] ?? '';
    $contact = $update['message']['contact'] ?? null;
    $messageId = $update['message']['message_id'];
    $firstName = $update['message']['from']['first_name'] ?? '';
    $username = $update['message']['from']['username'] ?? '';
} elseif (isset($update['callback_query'])) {
    $chatId = $update['callback_query']['message']['chat']['id'];
    $callbackData = $update['callback_query']['data'];
    $messageId = $update['callback_query']['message']['message_id'];
    $firstName = $update['callback_query']['from']['first_name'] ?? '';
    $username = $update['callback_query']['from']['username'] ?? '';
    $callbackQueryId = $update['callback_query']['id'] ?? '';
} else {
    exit;
}

// --- PREVENT CHANNEL/GROUP ONBOARDING SPAM ---
$isPrivate = true;
if (isset($update['message'])) {
    $rawId = $update['message']['chat']['id'];
    $chatType = $update['message']['chat']['type'] ?? '';
    if ($chatType === 'channel' || $chatType === 'group' || $chatType === 'supergroup' || 
        (is_numeric($rawId) && (int)$rawId < 0) || 
        (is_string($rawId) && (str_starts_with($rawId, 'c') || str_starts_with($rawId, 'g')))) {
        $isPrivate = false;
    }
} elseif (isset($update['callback_query'])) {
    $rawId = $update['callback_query']['message']['chat']['id'];
    $chatType = $update['callback_query']['message']['chat']['type'] ?? '';
    if ($chatType === 'channel' || $chatType === 'group' || $chatType === 'supergroup' || 
        (is_numeric($rawId) && (int)$rawId < 0) || 
        (is_string($rawId) && (str_starts_with($rawId, 'c') || str_starts_with($rawId, 'g')))) {
        $isPrivate = false;
    }
}

if (!$isPrivate) {
    if (isset($update['callback_query'])) {
        $callbackQueryId = $update['callback_query']['id'] ?? '';
        if ($callbackQueryId) {
            $messenger->answerCallbackQuery($callbackQueryId, '⚠️ برای مشاهده قیمت و موجودی، لطفاً ابتدا روی آیدی ربات بزنید و دکمه Start را کلیک کنید.', true, $type);
        }
    }
    exit;
}
// ----------------------------------------------

$startParam = '';
if (str_starts_with($messageText, '/start ')) {
    $startParam = trim(str_replace('/start ', '', $messageText));
    $messageText = '/start';
}

$user = getUser($chatId);
if (!$user) {
    $user = createUser($chatId, $firstName, $username);
}

if (!empty($user['is_blocked']) && $user['is_blocked'] == 1) {
    exit;
}

// اگر شناسه استعلام محصول پاس داده شده و کاربر هنوز ثبت‌نام نکرده است، آن را به عنوان درخواست معلق ذخیره می‌کنیم
if (!empty($startParam) && str_starts_with($startParam, 'stock_check_')) {
    $productId = (int)str_replace('stock_check_', '', $startParam);
    if ($productId > 0) {
        $stateData = json_decode($user['state_data'] ?? '[]', true) ?: [];
        $stateData['pending_stock_check'] = $productId;
        $db->prepare("UPDATE telegram_users SET state_data = :sd WHERE chat_id = :id")->execute([
            'sd' => json_encode($stateData),
            'id' => $chatId
        ]);
        $user['state_data'] = json_encode($stateData);
    }
}

// بررسی ورود از طریق لینک ارجاع و دعوت دوستان
if (!empty($startParam) && str_starts_with($startParam, 'ref_')) {
    $referralService->handleStartReferral($chatId, $startParam);
    $user = getUser($chatId); // بروزرسانی اطلاعات لوکال کاربر
}

// اگر شماره همراه ندارد یا به تازگی عضو شده و هنوز مراحل ثبت‌نام اولیه را تمام نکرده است
if ((empty($user['phone_number']) || $user['onboard_step'] > 0) && $user['onboard_step'] == 0) {
    $db->prepare("UPDATE telegram_users SET onboard_step = 1 WHERE chat_id = :id")->execute(['id' => $chatId]);
    $user['onboard_step'] = 1;
}

// مدیریت ویزارد ثبت‌نام هوشمند (CRM Onboarding)
if ($user['onboard_step'] > 0) {
    runOnboardingWizard($chatId, $user, $update, $messageText, $callbackData, $contact);
    exit;
}

if ($messageText === '/start' || $messageText === '🏠 منوی اصلی' || $messageText === '💳 پرداخت سفارش' || $messageText === 'پرداخت سفارش' || $messageText === '/pay') {
    resetUserState($chatId);
    
    // اگر کاربر دستور پرداخت همراه با start فرستاده است (مثلاً /start pay_123 یا /pay یا کلیک روی دکمه پرداخت)
    if ($messageText === '💳 پرداخت سفارش' || $messageText === 'پرداخت سفارش' || $messageText === '/pay' || (!empty($startParam) && (str_starts_with($startParam, 'pay_') || $startParam === 'pay'))) {
        $orderId = (!empty($startParam) && str_starts_with($startParam, 'pay_')) ? (int)str_replace('pay_', '', $startParam) : null;
        handlePendingPayments($chatId, $user, $orderId);
        exit;
    }

    // اگر کاربر از طریق لینک خرید مستقیم آمده است (مثلاً /start order_SKU یا /start order_prod_123)
    if (!empty($startParam) && (str_starts_with($startParam, 'order_prod_') || str_starts_with($startParam, 'order_'))) {
        if (str_starts_with($startParam, 'order_prod_')) {
            $pid = (int)str_replace('order_prod_', '', $startParam);
            handleStartOrderForProduct($chatId, $user, $pid);
        } else {
            $sku = trim(str_replace('order_', '', $startParam));
            handleStartOrderForSku($chatId, $user, $sku);
        }
        exit;
    }
    
    // اگر کاربر دستور استعلام همراه با محصول را فرستاده است
    if (!empty($startParam) && str_starts_with($startParam, 'stock_check_')) {
        $productId = (int)str_replace('stock_check_', '', $startParam);
        if ($productId > 0) {
            sendProductStockInfo($chatId, $productId, $user);
            exit;
        }
    }
    
    showMainMenu($chatId, $user['first_name'] ?? $firstName, $user['user_type']);
    exit;
}

$state = $user['current_state'] ?? 'start';

if ($callbackData) {
    try {
        if ($callbackQueryId) {
            $messenger->answerCallbackQuery($callbackQueryId, '', false, $type);
        }

        if ($callbackData === 'main_menu') {
            resetUserState($chatId);
            showMainMenu($chatId, $user['first_name'] ?? $firstName, $user['user_type']);
        } elseif ($callbackData === 'cmd_pay_pending' || str_starts_with($callbackData, 'pay_order_')) {
            $orderId = str_starts_with($callbackData, 'pay_order_') ? (int)str_replace('pay_order_', '', $callbackData) : null;
            handlePendingPayments($chatId, $user, $orderId);
        } elseif (str_starts_with($callbackData, 'order_sku_')) {
            $sku = trim(str_replace('order_sku_', '', $callbackData));
            handleStartOrderForSku($chatId, $user, $sku);
        } elseif (str_starts_with($callbackData, 'order_prod_')) {
            $pid = (int)str_replace('order_prod_', '', $callbackData);
            handleStartOrderForProduct($chatId, $user, $pid);
        } elseif ($callbackData === 'order_confirm_saved_address') {
            finalizeBotOrderAndIssueInvoice($chatId, $user);
        } elseif ($callbackData === 'order_change_address') {
            updateUserState($chatId, 'order_step_name');
            $messenger->sendMessage("👤 لطفاً **نام و نام خانوادگی** تحویل‌گیرنده را ارسال فرمایید:", $chatId, $type, 'HTML');
        } elseif ($callbackData === 'cmd_inventory') {
            updateUserState($chatId, 'inventory_cat_select');
            logBotActivity($chatId, 'stock_check_start', "استعلام موجودی کالاها را شروع کرد.");
            showCategorySelection($chatId, 'inventory');
        } elseif ($callbackData === 'cmd_recommend') {
            updateUserState($chatId, 'recommend_gender_select');
            logBotActivity($chatId, 'recommendation_start', "یافتن مدل‌های پیشنهادی را شروع کرد.");
            showGenderSelection($chatId);
        } elseif ($callbackData === 'cmd_help') {
            $text = "ℹ️ **راهنمای خرید از ویانزا**\n\n" .
                    "اینجا مکانی برای راهنمایی و دسترسی سریع‌تر شما به خدمات سایت ویانزا است.\n\n" .
                    "🔸 **استعلام موجودی:** بررسی لحظه‌ای موجودی و قیمت کالاها.\n" .
                    "🔸 **مدل‌های پیشنهادی:** یافتن کفش مناسب بر اساس سایز و سلیقه شما.\n" .
                    "🔸 **رهگیری سفارش:** پیگیری وضعیت مرسولات پستی.\n\n" .
                    "🌐 آدرس سایت: https://1dafe.ir";
            $messenger->sendMessage($text, $chatId, $type, 'HTML');
            logBotActivity($chatId, 'help_check', "راهنمای خرید ربات را مطالعه کرد.");
        } elseif ($callbackData === 'cmd_wholesale_request') {
            $db->prepare("UPDATE telegram_users SET request_wholesale = 1 WHERE chat_id = :id")->execute(['id' => $chatId]);
            $messenger->sendMessage("✅ درخواست همکاری ثبت شد. با شما تماس می‌گیریم.", $chatId, $type);
            logBotActivity($chatId, 'wholesale_request', "درخواست دسترسی همکار ثبت کرد.");
        } elseif ($callbackData === 'cmd_tracking') {
            handleOrderTracking($chatId, $user);
        } elseif ($callbackData === 'cmd_referral') {
            handleReferralMenu($chatId);
        } elseif ($callbackData === 'cmd_support') {
            showSupportMenu($chatId);
            logBotActivity($chatId, 'support_menu_view', "منوی پشتیبانی را مشاهده کرد.");
        } elseif ($callbackData === 'sup_rubika') {
            $text = "💬 **ارتباط با پشتیبانی در روبیکا**\n\n" .
                    "برای ارسال پیام مستقیم به پشتیبانی روبیکا، روی آیدی زیر کلیک کنید:\n\n" .
                    "@ali_king_thr";
            $messenger->sendMessage($text, $chatId, $type, 'HTML');
            logBotActivity($chatId, 'support_rubika_click', "روی دکمه پشتیبانی روبیکا کلیک کرد.");
        } elseif ($callbackData === 'sup_whatsapp') {
            $text = "📲 **ارتباط با پشتیبانی در واتس‌اپ**\n\n" .
                    "برای شروع گفتگو در واتس‌اپ، روی لینک زیر کلیک کنید:\n\n" .
                    "https://wa.me/+989365806400";
            $messenger->sendMessage($text, $chatId, $type, 'HTML');
            logBotActivity($chatId, 'support_whatsapp_click', "روی دکمه پشتیبانی واتس‌اپ کلیک کرد.");
        } elseif (str_starts_with($callbackData, 'url_')) {
            $url = substr($callbackData, 4);
            if (str_contains($url, 'rubika.ir/') && !str_contains($url, '?')) {
                // استخراج آیدی از لینک روبیکا
                $parts = explode('/', rtrim($url, '/'));
                $username = end($parts);
                if (!empty($username) && $username !== 'rubika.ir') {
                    $text = "💬 **ارتباط با کاربر در روبیکا:**\n\n" .
                            "جهت ارسال پیام مستقیم روی آیدی زیر ضربه بزنید:\n" .
                            "@" . $username;
                } else {
                    $text = "🔗 **برای باز کردن لینک زیر کلیک کنید:**\n\n" . $url;
                }
            } else {
                $text = "🔗 **برای باز کردن لینک زیر کلیک کنید:**\n\n" . $url;
            }
            $messenger->sendMessage($text, $chatId, $type, 'HTML');
            logBotActivity($chatId, 'url_button_click', "روی دکمه لینک کلیک کرد: " . $url);
        } elseif ($callbackData === 'cmd_edit_profile') {
            $db->prepare("UPDATE telegram_users SET onboard_step = 2 WHERE chat_id = :id")->execute(['id' => $chatId]);
            $user['onboard_step'] = 2;
            logBotActivity($chatId, 'profile_update_start', "فرآیند ویرایش مشخصات پروفایل را آغاز کرد.");
            runOnboardingWizard($chatId, $user, $update, $messageText, $callbackData, $contact);
            exit;
        } elseif (str_starts_with($callbackData, 'track_order_')) {
            $orderId = (int)str_replace('track_order_', '', $callbackData);
            $order = fetchWooOrderById($orderId);
            if ($order) {
                showOrderDetails($chatId, $order);
            } else {
                $messenger->sendMessage("❌ سفارش یافت نشد.", $chatId, $type);
            }
        } elseif (str_starts_with($callbackData, 'cancel_order_')) {
            $orderId = (int)str_replace('cancel_order_', '', $callbackData);
            showCancelOrderMenu($chatId, $orderId);
        } elseif (str_starts_with($callbackData, 'cancel_reason_')) {
            $parts = explode('_', str_replace('cancel_reason_', '', $callbackData));
            $orderId = (int)($parts[0] ?? 0);
            $reasonKey = $parts[1] ?? '1';

            if ($reasonKey === 'other') {
                saveStateData($chatId, ['cancel_order_id' => $orderId]);
                updateUserState($chatId, 'order_cancel_custom_reason');
                $messenger->sendMessage("✍️ لطفاً **علت لغو سفارش** خود را بنویسید (حداقل ۳ کلمه):", $chatId, $type, 'HTML');
            } else {
                $reasonMap = [
                    '1' => 'رنگ یا سایز مورد نظرم نبود',
                    '2' => 'ثبت سفارش اشتباهی / منصرف شدم',
                    '3' => 'زمان ارسال محصول طولانی است',
                    '4' => 'پیدا کردن قیمت مناسب‌تر در جای دیگر',
                ];
                $reasonText = $reasonMap[$reasonKey] ?? 'ثبت سفارش اشتباهی / منصرف شدم';
                processOrderCancellation($chatId, $orderId, $reasonText);
            }
        } elseif (str_starts_with($callbackData, 'stock_check_')) {
            $productId = (int)str_replace('stock_check_', '', $callbackData);
            sendProductStockInfo($chatId, $productId, $user);
        }
    } catch (Exception $e) {
        sendErrorToTelegram($e->getMessage(), "Callback Handler: " . $callbackData);
        $messenger->sendMessage("❌ خطایی رخ داد. لطفاً دوباره تلاش کنید.", $chatId, $type);
    }
}

try {
    switch ($state) {
        case 'start': 
            if ($messageText) {
                handleModelSearch($chatId, $messageText, $user['user_type']); 
            }
            break;
        case 'inventory_cat_select': 
            if ($callbackData && str_starts_with($callbackData, 'cat_')) {
                saveStateData($chatId, ['cat_id' => str_replace('cat_', '', $callbackData)]);
                updateUserState($chatId, 'inventory_model_search');
                $messenger->sendMessage("🔎 نام مدل را بنویسید (مثلاً: نایک):", $chatId, $type);
            } 
            break;
        case 'inventory_model_search':
            if ($messageText) {
                handleModelSearch($chatId, $messageText, $user['user_type']);
            } elseif ($callbackData && str_starts_with($callbackData, 'model_')) {
                saveStateData($chatId, ['model_id' => str_replace('model_', '', $callbackData)]);
                updateUserState($chatId, 'inventory_color_select');
                showColorSelection($chatId, str_replace('model_', '', $callbackData));
            } 
            break;
        case 'inventory_color_select':
            if ($callbackData && str_starts_with($callbackData, 'color_')) {
                saveStateData($chatId, ['color_id' => str_replace('color_', '', $callbackData)]);
                if ($user['user_type'] === 'wholesale') {
                    showFinalResult($chatId, $user); 
                } else { 
                    updateUserState($chatId, 'inventory_size_select'); 
                    showSizeSelection($chatId, $user); 
                }
            } 
            break;
        case 'inventory_size_select':
            if ($callbackData && str_starts_with($callbackData, 'size_')) {
                saveStateData($chatId, ['size' => str_replace('size_', '', $callbackData)]);
                showFinalResult($chatId, $user);
            } 
            break;
        case 'recommend_gender_select':
            if ($callbackData && str_starts_with($callbackData, 'gender_')) {
                $genderCode = str_replace('gender_', '', $callbackData);
                $genderMap = ['male' => 'آقایان', 'female' => 'بانوان', 'sport' => 'اسپورت'];
                $genderValue = $genderMap[$genderCode] ?? $genderCode;
                saveStateData($chatId, ['gender' => $genderValue]);
                updateUserState($chatId, 'recommend_age_select');
                showAgeSelection($chatId);
            } 
            break;
        case 'recommend_age_select':
            if ($callbackData && str_starts_with($callbackData, 'age_')) {
                $ageCode = str_replace('age_', '', $callbackData);
                $ageMap = ['adult' => 'بزرگسال', 'teen' => 'نوجوان', 'child' => 'بچه‌گانه', 'infant' => 'نوپا'];
                $ageValue = $ageMap[$ageCode] ?? $ageCode;
                saveStateData($chatId, ['age_group' => $ageValue]);
                if ($user['user_type'] === 'wholesale') {
                    showRecommendations($chatId, $user);
                } else { 
                    updateUserState($chatId, 'recommend_size_select'); 
                    $messenger->sendMessage("📏 سایز را بنویسید (مثلاً 42):", $chatId, $type); 
                }
            } 
            break;
        case 'recommend_size_select':
            if ($messageText) {
                saveStateData($chatId, ['size' => $messageText]);
                showRecommendations($chatId, $user);
            } 
            break;
        case 'tracking_order_code_input':
            if ($messageText) {
                handleOrderTracking($chatId, $user, trim($messageText));
            }
            break;
        case 'order_step_name':
            if ($messageText) {
                saveStateData($chatId, ['recipient_name' => trim($messageText)]);
                updateUserState($chatId, 'order_step_city');
                $messenger->sendMessage("🏙️ لطفاً **استان و شهر** خود را بنویسید (مثلاً: تهران، تهران):", $chatId, $type, 'HTML');
            }
            break;
        case 'order_step_city':
            if ($messageText) {
                saveStateData($chatId, ['recipient_city' => trim($messageText)]);
                updateUserState($chatId, 'order_step_address');
                $messenger->sendMessage("📍 لطفاً **آدرس پستی دقیق** (شامل خیابان، کوچه، پلاک و واحد) را بنویسید:", $chatId, $type, 'HTML');
            }
            break;
        case 'order_step_address':
            if ($messageText) {
                saveStateData($chatId, ['recipient_address' => trim($messageText)]);
                updateUserState($chatId, 'order_step_postcode');
                $messenger->sendMessage("📮 لطفاً **کد پستی ۱۰ رقمی** خود را ارسال فرمایید (یا در صورت عدم اطلاع عدد ۰ را بفرستید):", $chatId, $type, 'HTML');
            }
            break;
        case 'order_step_postcode':
            if ($messageText) {
                $postcode = preg_replace('/[^\d]/', '', $messageText);
                saveStateData($chatId, ['recipient_postcode' => $postcode ?: '1111111111']);
                showOrderConfirmationCard($chatId, $user);
            }
            break;
        case 'order_cancel_custom_reason':
            if ($messageText) {
                $words = preg_split('/\s+/u', trim($messageText));
                if (count($words) < 3) {
                    $messenger->sendMessage("⚠️ لطفاً علت لغو سفارش را با جزئیات بیشتری بنویسید (حداقل ۳ کلمه):", $chatId, $type);
                } else {
                    $d = getStateData($chatId);
                    $orderId = (int)($d['cancel_order_id'] ?? 0);
                    if ($orderId > 0) {
                        processOrderCancellation($chatId, $orderId, trim($messageText));
                    } else {
                        $messenger->sendMessage("❌ شماره سفارش یافت نشد.", $chatId, $type);
                        resetUserState($chatId);
                    }
                }
            }
            break;
    }
} catch (Exception $e) {
    sendErrorToTelegram($e->getMessage(), "State Handler: " . $state);
    $messenger->sendMessage("❌ خطایی رخ داد. لطفاً دوباره تلاش کنید.", $chatId, $type);
}

// ──────────────────────────────────────────────
//  FUNCTIONS
// ──────────────────────────────────────────────

function showMainMenu($chatId, $name, $userType) {
    global $messenger, $type;
    $typeLabel = ($userType === 'wholesale') ? '(همکار)' : '';
    $text = "👋 سلام $name عزیز، به دستیار هوشمند **ویانزا** خوش آمدید. $typeLabel\nچطور می‌توانم کمکتان کنم?";
    
    $replyKeyboard = [
        'keyboard' => [
            [['text' => '🏠 منوی اصلی'], ['text' => '💳 پرداخت سفارش']]
        ],
        'resize_keyboard' => true,
        'is_persistent' => true
    ];
    $messenger->sendMessage("👇 دسترسی سریع", $chatId, $type, 'HTML', $replyKeyboard);

    $buttons = [
        [['text' => '💳 پرداخت سفارش و فاکتورها', 'callback_data' => 'cmd_pay_pending']],
        [['text' => '📦 استعلام موجودی', 'callback_data' => 'cmd_inventory']],
        [['text' => '💡 (مناسب من) مدل‌های پیشنهادی', 'callback_data' => 'cmd_recommend']],
        [['text' => '🚚 رهگیری سفارشات', 'callback_data' => 'cmd_tracking']],
        [
            ['text' => '⚙️ ویرایش پروفایل', 'callback_data' => 'cmd_edit_profile'],
            ['text' => '👥 دعوت و کسب جایزه', 'callback_data' => 'cmd_referral']
        ],
        [
            ['text' => 'ℹ️ راهنمای خرید', 'callback_data' => 'cmd_help'],
            ['text' => '📞 پشتیبانی', 'callback_data' => 'cmd_support']
        ]
    ];
    if ($userType !== 'wholesale') {
        $buttons[] = [['text' => '🤝 درخواست حساب همکار', 'callback_data' => 'cmd_wholesale_request']];
    }

    $messenger->sendMessage($text, $chatId, $type, 'HTML', ['inline_keyboard' => $buttons]);
}

/**
 * نمایش و صدور مجدد فاکتورهای پرداخت در انتظار برای کاربر
 */
function handlePendingPayments($chatId, $user, $specificOrderId = null) {
    global $messenger, $type, $db;
    
    require_once __DIR__ . '/../services/BalePaymentService.php';
    $paymentService = new BalePaymentService($db);

    $pending = $paymentService->getPendingPaymentsForUser((int)$chatId);

    // اگر فاکتور باز برای این chat_id نبود ولی specificOrderId از ووکامرس وجود داشت
    if (empty($pending) && $specificOrderId) {
        $res = $paymentService->initiatePayment((int)$chatId, (int)$specificOrderId, 'woocommerce');
        if ($res['success']) {
            $messenger->sendMessage("💳 **فاکتور پرداخت سفارش #{$specificOrderId} با موفقیت صادر و ارسال شد.**\n👇 جهت پرداخت روی فاکتور پیام زیر کلیک فرمایید:", $chatId, $type, 'HTML');
            logBotActivity($chatId, 'pay_invoice_created', "فاکتور سفارش ووکامرس #{$specificOrderId} در ربات صادر شد.");
            return;
        }
    }

    if (empty($pending)) {
        $msg = "✅ **شما در حال حاضر هیچ فاکتور یا سفارش در انتظار پرداختی ندارید.**\n\n" .
               "🛍️ در صورتی که اخیراً سفارشی در سایت ثبت کرده‌اید، از یکسان بودن شماره همراه اکانت بله با شماره ثبت‌شده در سایت اطمینان حاصل فرمایید.\n\n" .
               "🌐 آدرس فروشگاه: https://1dafe.ir";
        $buttons = [
            [['text' => '🛒 مشاهده و خرید از فروشگاه', 'url' => 'https://1dafe.ir']],
            [['text' => '🏠 بازگشت به منوی اصلی', 'callback_data' => 'main_menu']]
        ];
        $messenger->sendMessage($msg, $chatId, $type, 'HTML', ['inline_keyboard' => $buttons]);
        logBotActivity($chatId, 'pay_pending_check_empty', "کاربر لیست فاکتورهای پرداخت را بررسی کرد (خالی بود).");
        return;
    }

    // ارسال مجدد فاکتورهای معلق
    foreach ($pending as $p) {
        $orderId     = $p['order_id'];
        $amountToman = (int)$p['amount_toman'];
        $partIndex   = (int)$p['installment_index'];
        $totalParts  = (int)$p['total_parts'];
        $created     = $p['created_at'];

        $partText = ($totalParts > 1) ? " (قسط {$partIndex} از {$totalParts})" : "";
        $infoText = "🧾 **فاکتور در انتظار پرداخت سفارش:**\n\n" .
                    "🔹 **شماره سفارش:** #{$orderId}\n" .
                    "💰 **مبلغ:** " . number_format($amountToman) . " تومان" . $partText . "\n" .
                    "🕒 **تاریخ صدور:** {$created}\n\n" .
                    "👇 **فاکتور رسمی پرداخت بله در پیام زیر مجدداً برای شما ارسال شد:**";
        
        $kb = ['inline_keyboard' => [[
            ['text' => "🚫 لغو سفارش #{$orderId}", 'callback_data' => "cancel_order_{$orderId}"]
        ]]];
        $messenger->sendMessage($infoText, $chatId, $type, 'HTML', $kb);

        // ارسال فاکتور با دکمه پرداخت بله
        $paymentService->reSendInvoiceRecord($p);
    }

    logBotActivity($chatId, 'pay_pending_reissued', "فاکتورهای پرداخت معلق مجدداً به کاربر ارسال شد.");
}

function showCategorySelection($chatId, $flow) {
    global $messenger, $type, $db;
    $cats = $db->query("SELECT id, name FROM categories ORDER BY id ASC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
    $rows=[]; $row=[];
    foreach($cats as $c){ $row[]=['text'=>$c['name'],'callback_data'=>'cat_'.$c['id']]; if(count($row)==2){$rows[]=$row;$row=[];} } if($row)$rows[]=$row; $rows[]=[['text'=>'🏠 بازگشت','callback_data'=>'main_menu']];
    $messenger->sendMessage("📂 دسته‌بندی:", $chatId, $type, 'HTML', ['inline_keyboard'=>$rows]);
}

function handleModelSearch($chatId, $q, $ut) {
    global $messenger, $type, $db;
    $sd = getStateData($chatId);
    $cat = !empty($sd['cat_id']) ? "AND m.id IN (SELECT model_id FROM products WHERE category_id = :cid)" : "";
    $p = ['q'=>"%$q%"]; if(!empty($sd['cat_id'])) $p['cid']=$sd['cat_id'];
    $res = $db->prepare("SELECT DISTINCT m.id, m.name, b.name as bn FROM models m JOIN brands b ON m.brand_id=b.id WHERE (m.name LIKE :q OR b.name LIKE :q) $cat LIMIT 8");
    $res->execute($p); $d=$res->fetchAll(PDO::FETCH_ASSOC);
    if(!$d) {
        $messenger->sendMessage("❌ یافت نشد.", $chatId, $type);
    } else { 
        $r=[]; 
        foreach($d as $m) $r[]=[['text'=>$m['name']." (" . $m['bn'] . ")",'callback_data'=>"model_" . $m['id']]]; 
        updateUserState($chatId,'inventory_model_search'); 
        $messenger->sendMessage("🔎 مدل‌ها:", $chatId, $type, 'HTML', ['inline_keyboard'=>$r]); 
    }
    logBotActivity($chatId, 'search_model', "کاربر مدل '{$q}' را جستجو کرد.");
}

function showColorSelection($chatId, $mid) {
    global $messenger, $type, $db;
    $stmt=$db->prepare("SELECT DISTINCT c.id,c.name FROM product_variants pv JOIN products p ON pv.product_id=p.id JOIN colors c ON pv.color_id=c.id WHERE p.model_id=:mid");
    $stmt->execute(['mid'=>$mid]); $cols=$stmt->fetchAll(PDO::FETCH_ASSOC);
    $r=[]; $rw=[]; foreach($cols as $c){ $rw[]=['text'=>$c['name'],'callback_data'=>'color_'.$c['id']]; if(count($rw)==3){$r[]=$rw;$rw=[];} } if($rw)$r[]=$rw;
    $messenger->sendMessage("🎨 رنگ:", $chatId, $type, 'HTML', ['inline_keyboard'=>$r]);
    logBotActivity($chatId, 'stock_check_select_model', "کاربر رنگ‌های مدل ID {$mid} را درخواست داد.");
}

function showSizeSelection($chatId, $user) {
    global $messenger, $type, $db;
    $d=getStateData($chatId);
    $stmt=$db->prepare("SELECT DISTINCT pv.size FROM product_variants pv JOIN products p ON pv.product_id=p.id WHERE p.model_id=:mid AND pv.color_id=:cid ORDER BY pv.size");
    $stmt->execute(['mid'=>$d['model_id'],'cid'=>$d['color_id']]); $sz=$stmt->fetchAll(PDO::FETCH_COLUMN);
    $r=[]; $rw=[]; foreach($sz as $s){ $rw[]=['text'=>$s,'callback_data'=>'size_'.$s]; if(count($rw)==4){$r[]=$rw;$rw=[];} } if($rw)$r[]=$rw;
    $messenger->sendMessage("📏 سایز:", $chatId, $type, 'HTML', ['inline_keyboard'=>$r]);
}

function showFinalResult($chatId, $user) {
    global $messenger, $type, $db, $inventoryService, $productImageRepo;
    $d = getStateData($chatId);
    $sql = "SELECT pv.*, m.name as mn, b.name as bn, c.name as cn FROM product_variants pv JOIN products p ON pv.product_id=p.id JOIN models m ON p.model_id=m.id JOIN brands b ON p.brand_id=b.id JOIN colors c ON pv.color_id=c.id WHERE p.model_id=:mid AND pv.color_id=:cid";
    $p = ['mid'=>$d['model_id'],'cid'=>$d['color_id']];
    if (isset($d['size'])) { $sql.=" AND pv.size=:s"; $p['s']=$d['size']; }
    $stmt=$db->prepare($sql); $stmt->execute($p); $vars=$stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$vars) { 
        $messenger->sendMessage("❌ یافت نشد.", $chatId, $type); 
        return; 
    }

    foreach ($vars as $v) {
        $stk=0; $inv=$inventoryService->getStockBySku($v['sku']); if($inv)$stk=array_sum(array_column($inv,'quantity'));
        $pr=number_format($v['base_selling_price']);
        
        $mn = htmlspecialchars($v['mn']);
        $cn = htmlspecialchars($v['cn']);
        $sz = htmlspecialchars($v['size']);
        
        $txt="✅ <b>نتیجه</b>\n\n🔹 $mn - $cn ($sz)\n💰 $pr ت\n📦 موجود: $stk\n\n@Vianza_bot";
        $lnk="https://1dafe.ir/?s=".$v['sku'];
        
        $baleBotUsername = defined('BALE_BOT_USERNAME') ? BALE_BOT_USERNAME : 'Vianza_bot';
        $siteBtn = ['text' => '🛒 خرید از سایت', 'url' => $lnk];
        if ($type === 'bale') {
            $baleBtn = ['text' => '💙 پرداخت با بله', 'callback_data' => 'order_sku_' . $v['sku']];
        } else {
            $baleBtn = ['text' => '💙 پرداخت با بله', 'url' => "https://ble.ir/{$baleBotUsername}?start=order_" . $v['sku']];
        }
        $kb = ['inline_keyboard' => [[$siteBtn, $baleBtn]]];
        
        $img=null; 
        try{ $img=$productImageRepo->getFirstImage($v['sku']); }catch(Exception $e){}
        
        try {
            if($img && !empty($img)) {
                $res = $messenger->sendPhoto($img, $txt, $chatId, $type, 'HTML', $kb);
                if(!$res['success']) throw new Exception($res['error'] ?? 'Photo failed');
            } else {
                throw new Exception("No image");
            }
        } catch (Exception $e) {
            $messenger->sendMessage($txt, $chatId, $type, 'HTML', $kb);
        }
    }
    resetUserState($chatId);
    $messenger->sendMessage("منوی اصلی", $chatId, $type, 'HTML', ['inline_keyboard'=>[[['text'=>'🏠','callback_data'=>'main_menu']]]]);
    logBotActivity($chatId, 'stock_check_complete', "کاربر نتیجه نهایی استعلام موجودی را دریافت کرد.");
}

function showRecommendations($chatId, $user) {
    global $messenger, $type, $db, $productImageRepo;
    try {
        $d=getStateData($chatId);
        
        $p=['g'=>$d['gender'],'a'=>$d['age_group']];
        $sz=""; if(isset($d['size'])){$sz="AND pv.size=:s";$p['s']=$d['size'];}
        
        $stmt=$db->prepare("SELECT DISTINCT m.id as mid, m.name as mn, b.name as bn, pv.base_selling_price, pv.sku FROM product_variants pv JOIN products p ON pv.product_id=p.id JOIN models m ON p.model_id=m.id JOIN brands b ON p.brand_id=b.id JOIN inventory i ON i.sku=pv.sku WHERE pv.gender=:g AND pv.age_group=:a $sz AND i.quantity>0 ORDER BY pv.sku DESC LIMIT 30");
        $stmt->execute($p); 
        $allProds=$stmt->fetchAll(PDO::FETCH_ASSOC);

        $uniqueModels = [];
        $displayedCount = 0;

        if(!$allProds){ 
            $messenger->sendMessage("❌ پیشنهادی یافت نشد.", $chatId, $type); 
        } else {
            $name = $user['first_name'] ?? 'کاربر گرامی';
            $messenger->sendMessage("💡 ** $name عزیز 5 تا از پیشنهادات ما به شما به شرح زیر است ، برای دیدن رنگ های مدل روی لینک خرید بزنید  (برای دیدن مدل ها و رنگ های بیشتر کافیست به سایت مراجعه و تمام مدل های مناسب خود را مشاهده کنید ):**", $chatId, $type, 'Markdown');
            
            foreach($allProds as $pr){
                if (in_array($pr['mid'], $uniqueModels)) continue;
                $uniqueModels[] = $pr['mid'];
                
                if ($displayedCount >= 5) break;
                $displayedCount++;

                try {
                    $price=number_format($pr['base_selling_price']);
                    $mn = htmlspecialchars($pr['mn']);
                    $bn = htmlspecialchars($pr['bn']);
                    
                    $txt="👟 <b>$mn</b> ($bn)\n💰 $price ت\n✅ موجود\n\n@Vianza_bot";
                    $lnk="https://1dafe.ir/?s=".$pr['sku'];

                    $baleBotUsername = defined('BALE_BOT_USERNAME') ? BALE_BOT_USERNAME : 'Vianza_bot';
                    $siteBtn = ['text' => '🛒 خرید از سایت', 'url' => $lnk];
                    if ($type === 'bale') {
                        $baleBtn = ['text' => '💙 پرداخت با بله', 'callback_data' => 'order_sku_' . $pr['sku']];
                    } else {
                        $baleBtn = ['text' => '💙 پرداخت با بله', 'url' => "https://ble.ir/{$baleBotUsername}?start=order_" . $pr['sku']];
                    }
                    $kb = ['inline_keyboard' => [[$siteBtn, $baleBtn]]];
                    
                    $img=null; 
                    try{ $img=$productImageRepo->getFirstImage($pr['sku']); }catch(Exception $e){}
                    
                    if($img && !empty($img)) {
                        $res = $messenger->sendPhoto($img, $txt, $chatId, $type, 'HTML', $kb);
                        if(!$res['success']) throw new Exception($res['error'] ?? 'Photo failed');
                    } else {
                        throw new Exception("No image");
                    }
                } catch (Exception $e) {
                    $messenger->sendMessage($txt, $chatId, $type, 'HTML', $kb);
                }
            }
        }
        resetUserState($chatId);
        
        $replyKeyboard = ['keyboard' => [[['text' => '🏠 منوی اصلی']]], 'resize_keyboard' => true];
        $messenger->sendMessage("👇", $chatId, $type, 'HTML', $replyKeyboard);
        
        showMainMenu($chatId, $user['first_name']??'', $user['user_type']);
        logBotActivity($chatId, 'recommendation_complete', "کاربر لیست محصولات پیشنهادی خود را دریافت کرد.");
    } catch (Exception $e) {
        sendErrorToTelegram($e->getMessage(), "showRecommendations");
        error_log("Error in showRecommendations: " . $e->getMessage());
        $messenger->sendMessage("❌ خطا در دریافت پیشنهادات. لطفاً دوباره تلاش کنید.", $chatId, $type);
    }
}

// ──────────────────────────────────────────────
//  CRM & ONBOARDING WIZARD
// ──────────────────────────────────────────────

function runOnboardingWizard($chatId, $user, $update, $messageText, $callbackData, $contact) {
    global $db, $messenger, $type, $referralService;
    $step = $user['onboard_step'];
    $callbackQueryId = $update['callback_query']['id'] ?? '';
    
    if ($callbackQueryId) {
        $messenger->answerCallbackQuery($callbackQueryId, '', false, $type);
    }
    
    switch ($step) {
        case 1:
            // مرحله ۱: بیانیه تعهد حریم خصوصی و دریافت شماره همراه
            if ($contact) {
                $phone = $contact['phone_number'];
                $db->prepare("UPDATE telegram_users SET phone_number = :ph, messenger_type = :mt, onboard_step = 2 WHERE chat_id = :id")->execute([
                    'ph' => $phone,
                    'mt' => $type,
                    'id' => $chatId
                ]);
                logBotActivity($chatId, 'join_start', "کاربر ثبت نام را شروع کرد و شماره تلفن را ارسال کرد: {$phone}");
                
                $user['phone_number'] = $phone;
                $user['onboard_step'] = 2;
                
                runOnboardingWizard($chatId, $user, $update, $messageText, $callbackData, $contact);
            } else {
                $disclaimer = "👋 سلام! به دستیار هوشمند **ویانزا** خوش آمدید.\n\n" .
                             "🔒 **تعهد حریم خصوصی:** اطلاعات شما نزد ما کاملاً امن است. ما از مشخصات شما صرفاً جهت اطلاع‌رسانی جشنواره‌های فروش، تخفیف‌های ویژه رده سایز انتخابی شما و ارائه خدمات پشتیبانی و رهگیری سریع سفارشات استفاده می‌کنیم. امنیت داده‌های شما اولویت ماست.\n\n" .
                             "👇 لطفاً برای شروع کار با ربات، روی دکمه زیر کلیک کنید تا شماره همراهتان به اشتراک گذاشته شود:";
                
                $kb = [
                    'keyboard' => [
                        [[
                            'text' => '📱 اشتراک‌گذاری شماره همراه',
                            'request_contact' => true
                        ]]
                    ],
                    'resize_keyboard' => true,
                    'one_time_keyboard' => true
                ];
                $messenger->sendMessage($disclaimer, $chatId, $type, 'HTML', $kb);
            }
            break;
            
        case 2:
            // مرحله ۲: دریافت جنسیت
            $gender = null;
            if ($callbackData && str_starts_with($callbackData, 'onboard_gender_')) {
                $gender = str_replace('onboard_gender_', '', $callbackData);
            } elseif ($messageText) {
                $cleanText = trim(str_replace(['👩', '👨', ' ', '👤', '«', '»'], '', $messageText));
                if (preg_match('/(خانم|انم|female)/ui', $cleanText)) {
                    $gender = 'female';
                } elseif (preg_match('/(آقا|قا|male)/ui', $cleanText)) {
                    $gender = 'male';
                }
            }

            if ($gender) {
                $db->prepare("UPDATE telegram_users SET gender = :gd, onboard_step = 3 WHERE chat_id = :id")->execute([
                    'gd' => $gender,
                    'id' => $chatId
                ]);
                
                $user['gender'] = $gender;
                $user['onboard_step'] = 3;
                
                runOnboardingWizard($chatId, $user, $update, null, null, $contact);
            } else {
                $text = "👩‍💼 **جنسیت خود را انتخاب کنید:**";
                if ($type === 'rubika') {
                    $kb = [
                        'keyboard' => [
                            [['text' => '👩 خانم'], ['text' => '👨 آقا']]
                        ],
                        'resize_keyboard' => true,
                        'one_time_keyboard' => true
                    ];
                    $messenger->sendMessage($text, $chatId, $type, 'HTML', $kb);
                } else {
                    $buttons = [
                        [
                            ['text' => '👩 خانم', 'callback_data' => 'onboard_gender_female'],
                            ['text' => '👨 آقا', 'callback_data' => 'onboard_gender_male']
                        ]
                    ];
                    $messenger->sendMessage($text, $chatId, $type, 'HTML', ['inline_keyboard' => $buttons]);
                }
            }
            break;
            
        case 3:
            // مرحله ۳: نوع فعالیت (تک / عمده)
            $segment = null;
            if ($callbackData && str_starts_with($callbackData, 'onboard_segment_')) {
                $segment = str_replace('onboard_segment_', '', $callbackData);
            } elseif ($messageText) {
                $cleanText = trim(str_replace(['🛍️', '🤝', ' ', '🛒', '«', '»'], '', $messageText));
                if (stripos($cleanText, 'تک') !== false || stripos($cleanText, 'retail') !== false || stripos($cleanText, 'خرده') !== false) {
                    $segment = 'retail';
                } elseif (stripos($cleanText, 'عمده') !== false || stripos($cleanText, 'wholesale') !== false || stripos($cleanText, 'همکار') !== false) {
                    $segment = 'wholesale';
                }
            }

            if ($segment) {
                $db->prepare("UPDATE telegram_users SET user_type = :ut, onboard_step = 4 WHERE chat_id = :id")->execute([
                    'ut' => $segment,
                    'id' => $chatId
                ]);
                
                $user['user_type'] = $segment;
                $user['onboard_step'] = 4;
                
                runOnboardingWizard($chatId, $user, $update, null, null, $contact);
            } else {
                $text = "🛒 **نوع فعالیت خود را مشخص کنید:**\n\n(این گزینه به ما کمک می‌کند تا دسته‌بندی‌ها و قیمت‌های متناسب با فعالیت شما را نشان دهیم)";
                if ($type === 'rubika') {
                    $kb = [
                        'keyboard' => [
                            [['text' => '🛍️ خرید تکی (خرده‌فروشی)'], ['text' => '🤝 خرید عمده (همکاری)']]
                        ],
                        'resize_keyboard' => true,
                        'one_time_keyboard' => true
                    ];
                    $messenger->sendMessage($text, $chatId, $type, 'HTML', $kb);
                } else {
                    $buttons = [
                        [
                            ['text' => '🛍️ خرید تکی (خرده‌فروشی)', 'callback_data' => 'onboard_segment_retail'],
                            ['text' => '🤝 خرید عمده (همکاری)', 'callback_data' => 'onboard_segment_wholesale']
                        ]
                    ];
                    $messenger->sendMessage($text, $chatId, $type, 'HTML', ['inline_keyboard' => $buttons]);
                }
            }
            break;
            
        case 4:
            // مرحله ۴: محل سکونت (تهران / شهرستان)
            $region = null;
            if ($callbackData && str_starts_with($callbackData, 'onboard_region_')) {
                $regionCode = str_replace('onboard_region_', '', $callbackData);
                $region = ($regionCode === 'tehran') ? 'تهران' : 'سایر شهرستان‌ها';
            } elseif ($messageText) {
                $cleanText = trim(str_replace(['🏙️', '🌍', ' ', '«', '»'], '', $messageText));
                if (stripos($cleanText, 'تهران') !== false || stripos($cleanText, 'tehran') !== false) {
                    $region = 'تهران';
                } elseif (stripos($cleanText, 'شهرستان') !== false || stripos($cleanText, 'سایر') !== false || stripos($cleanText, 'other') !== false) {
                    $region = 'سایر شهرستان‌ها';
                }
            }

            if ($region) {
                $db->prepare("UPDATE telegram_users SET region = :rg, onboard_step = 5 WHERE chat_id = :id")->execute([
                    'rg' => $region,
                    'id' => $chatId
                ]);
                
                $user['region'] = $region;
                $user['onboard_step'] = 5;
                
                runOnboardingWizard($chatId, $user, $update, null, null, $contact);
            } else {
                $text = "🏙️ **محل سکونت شما کجاست؟**";
                if ($type === 'rubika') {
                    $kb = [
                        'keyboard' => [
                            [['text' => '🏙️ تهران'], ['text' => '🌍 سایر شهرستان‌ها']]
                        ],
                        'resize_keyboard' => true,
                        'one_time_keyboard' => true
                    ];
                    $messenger->sendMessage($text, $chatId, $type, 'HTML', $kb);
                } else {
                    $buttons = [
                        [
                            ['text' => '🏙️ تهران', 'callback_data' => 'onboard_region_tehran'],
                            ['text' => '🌍 سایر شهرستان‌ها', 'callback_data' => 'onboard_region_other']
                        ]
                    ];
                    $messenger->sendMessage($text, $chatId, $type, 'HTML', ['inline_keyboard' => $buttons]);
                }
            }
            break;
            
        case 5:
            // مرحله ۵: انتخاب علاقه‌مندی‌ها و رده‌های سایز (مولتی سلکت)
            $stateData = json_decode($user['state_data'] ?? '[]', true) ?: [];
            
            $isDone = false;
            if ($callbackData && $callbackData === 'onboard_pref_done') {
                $isDone = true;
            } elseif ($messageText && (stripos($messageText, 'ثبت') !== false || stripos($messageText, 'تایید') !== false || stripos($messageText, 'تأیید') !== false || stripos($messageText, 'done') !== false)) {
                $isDone = true;
            }

            if ($isDone) {
                $selectedCats = [];
                $selectedSizes = [];
                foreach ($stateData as $key => $val) {
                    if ($val === true) {
                        if (str_starts_with($key, 'cat_')) {
                            $selectedCats[] = str_replace('cat_', '', $key);
                        } elseif (str_starts_with($key, 'sz_')) {
                            $selectedSizes[] = str_replace('sz_', '', $key);
                        }
                    }
                }
                
                $catsStr = implode(',', $selectedCats);
                $sizesStr = implode(',', $selectedSizes);
                
                $db->prepare("UPDATE telegram_users SET preferred_categories = :pc, preferred_sizes = :ps, onboard_step = 6, state_data = NULL WHERE chat_id = :id")->execute([
                    'pc' => !empty($catsStr) ? $catsStr : null,
                    'ps' => !empty($sizesStr) ? $sizesStr : null,
                    'id' => $chatId
                ]);
                
                $user['preferred_categories'] = $catsStr;
                $user['preferred_sizes'] = $sizesStr;
                $user['onboard_step'] = 6;
                
                runOnboardingWizard($chatId, $user, $update, null, null, $contact);
            } else {
                $toggleKey = null;
                if ($callbackData && (str_starts_with($callbackData, 'toggle_cat_') || str_starts_with($callbackData, 'toggle_sz_'))) {
                    $toggleKey = str_replace('toggle_', '', $callbackData);
                } elseif ($messageText) {
                    $cleanText = trim(str_replace(['✅', '⬜', ' ', '👇', '👶', '👦', '👧', '👩', '👨', '«', '»'], '', $messageText));
                    
                    $mappings = [
                        'پوشاک' => 'cat_clothing',
                        'لوازمخانگی' => 'cat_home',
                        'نوپا(سایز۱۶تا۲۴)' => 'sz_infant',
                        'بچه‌گانه(سایز۲۵تا۳۰)' => 'sz_kids',
                        'نوجوان(سایز۳۰تا۳۵)' => 'sz_teen',
                        'ردهمیانه(سایز۳۵تا۴۰)' => 'sz_mid',
                        'ردهمردانه(سایز۴۰تا۴۷)' => 'sz_men',
                        // Wholesale:
                        'دمپایی' => 'cat_slippers',
                        'کفشبچه‌گانه' => 'cat_kids_shoes',
                        'کیف' => 'cat_bags'
                    ];

                    foreach ($mappings as $label => $key) {
                        if (stripos($cleanText, $label) !== false || stripos($label, $cleanText) !== false) {
                            $toggleKey = $key;
                            break;
                        }
                    }
                }

                if ($toggleKey) {
                    $stateData[$toggleKey] = !($stateData[$toggleKey] ?? false);
                    
                    $db->prepare("UPDATE telegram_users SET state_data = :sd WHERE chat_id = :id")->execute([
                        'sd' => json_encode($stateData),
                        'id' => $chatId
                    ]);
                    
                    $user['state_data'] = json_encode($stateData);
                    
                    if ($type === 'rubika') {
                        showPreferencesMenu($chatId, $user);
                    } else {
                        showPreferencesMenu($chatId, $user, $messageId);
                    }
                } else {
                    showPreferencesMenu($chatId, $user);
                }
            }
            break;
            
        case 6:
            // مرحله ۶: دریافت نام (اختیاری و قابل رد کردن)
            $isSkip = false;
            if ($callbackData && $callbackData === 'onboard_name_skip') {
                $isSkip = true;
            } elseif ($messageText && (stripos($messageText, 'رد کردن') !== false || stripos($messageText, 'skip') !== false)) {
                $isSkip = true;
            }

            if ($isSkip) {
                $stateData = json_decode($user['state_data'] ?? '[]', true) ?: [];
                $pendingProduct = $stateData['pending_stock_check'] ?? null;
                
                // تایید نهایی دعوت و ثبت معرف
                $referralService->confirmReferralOnOnboarding($chatId);
                
                $db->prepare("UPDATE telegram_users SET onboard_step = 0 WHERE chat_id = :id")->execute(['id' => $chatId]);
                logBotActivity($chatId, 'register_complete', "کاربر ثبت‌نام خود را با موفقیت تکمیل کرد (نام وارد نشد).");
                
                resetUserState($chatId);
                
                if ($pendingProduct) {
                    $user['current_state'] = 'start';
                    $user['state_data'] = null;
                    $user['onboard_step'] = 0;
                    $messenger->sendMessage("🎉 ثبت‌نام شما با موفقیت تکمیل شد! در حال دریافت اطلاعات محصول مورد نظر شما...", $chatId, $type);
                    sendProductStockInfo($chatId, $pendingProduct, $user);
                } else {
                    showMainMenu($chatId, $user['first_name'] ?? 'عزیز', $user['user_type']);
                }
            } elseif ($messageText) {
                $name = trim($messageText);
                $stateData = json_decode($user['state_data'] ?? '[]', true) ?: [];
                $pendingProduct = $stateData['pending_stock_check'] ?? null;
                
                // تایید نهایی دعوت و ثبت معرف
                $referralService->confirmReferralOnOnboarding($chatId);
                
                $db->prepare("UPDATE telegram_users SET first_name = :fn, onboard_step = 0 WHERE chat_id = :id")->execute([
                    'fn' => $name,
                    'id' => $chatId
                ]);
                logBotActivity($chatId, 'register_complete', "کاربر ثبت‌نام خود را با موفقیت تکمیل کرد. نام: {$name}");
                
                resetUserState($chatId);
                
                if ($pendingProduct) {
                    $user['current_state'] = 'start';
                    $user['state_data'] = null;
                    $user['onboard_step'] = 0;
                    $user['first_name'] = $name;
                    $messenger->sendMessage("🎉 ثبت‌نام شما با موفقیت تکمیل شد! در حال دریافت اطلاعات محصول مورد نظر شما...", $chatId, $type);
                    sendProductStockInfo($chatId, $pendingProduct, $user);
                } else {
                    showMainMenu($chatId, $name, $user['user_type']);
                }
            } else {
                $text = "👤 **لطفاً نام یا نام خانوادگی خود را بنویسید:**\n\n(در صورت تمایل می‌توانید با زدن دکمه زیر این مرحله را رد کنید)";
                if ($type === 'rubika') {
                    $kb = [
                        'keyboard' => [
                            [['text' => '➡️ رد کردن این مرحله']]
                        ],
                        'resize_keyboard' => true,
                        'one_time_keyboard' => true
                    ];
                    $messenger->sendMessage($text, $chatId, $type, 'HTML', $kb);
                } else {
                    $buttons = [
                        [['text' => '➡️ رد کردن این مرحله', 'callback_data' => 'onboard_name_skip']]
                    ];
                    $messenger->sendMessage($text, $chatId, $type, 'HTML', ['inline_keyboard' => $buttons]);
                }
            }
            break;
    }
}

function showPreferencesMenu($chatId, $user, $messageIdToEdit = null) {
    global $messenger, $type;
    $stateData = json_decode($user['state_data'] ?? '[]', true) ?: [];
    $userType = $user['user_type'] ?? 'retail';
    
    $text = "⭐ **علاقه‌مندی‌های خود را مشخص کنید:**\n\n(با کلیک روی گزینه‌ها می‌توانید آن‌ها را روشن ✅ یا خاموش ⬜ کنید و در نهایت دکمه ثبت و تایید نهایی را بزنید)";
    $buttons = [];
    
    if ($userType === 'retail') {
        // Retail Preferences
        $categories = [
            'clothing' => 'پوشاک',
            'home' => 'لوازم خانگی'
        ];
        
        $sizes = [
            'infant' => '👶 نوپا (سایز ۱۶ تا ۲۴)',
            'kids' => '👦 بچه‌گانه (سایز ۲۵ تا ۳۰)',
            'teen' => '👧 نوجوان (سایز ۳۰ تا ۳۵)',
            'mid' => '👩 رده میانه (سایز ۳۵ تا ۴۰)',
            'men' => '👨 رده مردانه (سایز ۴۰ تا ۴۷)'
        ];
        
        $buttons[] = [['text' => '👇 دسته‌بندی‌های علاقه‌مندی:', 'callback_data' => 'dummy']];
        foreach ($categories as $key => $label) {
            $checked = ($stateData['cat_' . $key] ?? false) ? '✅' : '⬜';
            $buttons[] = [['text' => "$checked $label", 'callback_data' => "toggle_cat_" . $key]];
        }
        
        $buttons[] = [['text' => '👇 رده‌های سایزی مورد نظر:', 'callback_data' => 'dummy']];
        foreach ($sizes as $key => $label) {
            $checked = ($stateData['sz_' . $key] ?? false) ? '✅' : '⬜';
            $buttons[] = [['text' => "$checked $label", 'callback_data' => "toggle_sz_" . $key]];
        }
    } else {
        // Wholesale Preferences
        $categories = [
            'slippers' => 'دمپایی',
            'kids_shoes' => 'کفش بچه‌گانه',
            'home' => 'لوازم خانگی',
            'bags' => 'کیف'
        ];
        
        $buttons[] = [['text' => '👇 دسته‌بندی‌های همکاری عمده:', 'callback_data' => 'dummy']];
        foreach ($categories as $key => $label) {
            $checked = ($stateData['cat_' . $key] ?? false) ? '✅' : '⬜';
            $buttons[] = [['text' => "$checked $label", 'callback_data' => "toggle_cat_" . $key]];
        }
    }
    
    $buttons[] = [['text' => '💾 ثبت و تایید نهایی', 'callback_data' => 'onboard_pref_done']];
    
    if ($type === 'rubika') {
        $rubikaButtons = [];
        foreach ($buttons as $row) {
            $rubikaRow = [];
            foreach ($row as $btn) {
                if (isset($btn['callback_data']) && $btn['callback_data'] === 'dummy') {
                    continue;
                }
                $rubikaRow[] = ['text' => $btn['text']];
            }
            if (!empty($rubikaRow)) {
                $rubikaButtons[] = $rubikaRow;
            }
        }
        $keyboard = [
            'keyboard' => $rubikaButtons,
            'resize_keyboard' => true,
            'one_time_keyboard' => false
        ];
    } else {
        $keyboard = ['inline_keyboard' => $buttons];
    }
    
    if ($messageIdToEdit && $type !== 'rubika') {
        $messenger->editMessageText($messageIdToEdit, $text, $chatId, $type, $keyboard, 'HTML');
    } else {
        $messenger->sendMessage($text, $chatId, $type, 'HTML', $keyboard);
    }
}


// ──────────────────────────────────────────────
//  WOOCOMMERCE AUTOMATED ORDER TRACKING
// ──────────────────────────────────────────────

function handleOrderTracking($chatId, $user, $orderCode = null) {
    global $messenger, $type;
    
    $phone = $user['phone_number'] ?? '';
    
    // اگر شماره همراه نداشت یا درخواست استعلام دستی داشت
    if (empty($phone) || $orderCode !== null) {
        if ($orderCode === null) {
            updateUserState($chatId, 'tracking_order_code_input');
            logBotActivity($chatId, 'order_track_start', "درخواست رهگیری دستی سفارش را ثبت کرد.");
            
            $text = "🔎 **لطفاً شماره سفارش یا کد پیگیری خرید خود را وارد کنید:**\n\n(مثلاً: 14052)";
            $messenger->sendMessage($text, $chatId, $type, 'HTML');
            return;
        }
        
        // استعلام دستی با کد سفارش
        logBotActivity($chatId, 'order_track_code', "استعلام سفارش با کد دستی: {$orderCode}");
        $order = fetchWooOrderById($orderCode);
        
        if ($order) {
            showOrderDetails($chatId, $order);
            resetUserState($chatId);
        } else {
            $text = "❌ متاسفانه سفارشی با کد <b>{$orderCode}</b> یافت نشد.\n\nلطفاً از صحت کد وارد شده اطمینان حاصل کرده و مجدداً ارسال کنید:";
            $messenger->sendMessage($text, $chatId, $type, 'HTML');
        }
        return;
    }
    
    // استعلام خودکار با شماره همراه
    logBotActivity($chatId, 'order_track_auto', "استعلام خودکار سفارشات با تلفن همراه: {$phone}");
    $orders = fetchWooOrdersByPhone($phone);
    
    if (!empty($orders)) {
        if (count($orders) === 1) {
            showOrderDetails($chatId, $orders[0]);
        } else {
            $text = "📦 **سفارشات یافت شده با شماره همراه شما:**\n\nجهت مشاهده جزئیات هر کدام، روی دکمه مربوطه کلیک کنید 👇";
            $buttons = [];
            foreach ($orders as $o) {
                $status = getFarsiStatus($o['status']);
                $buttons[] = [['text' => "سفارش #" . $o['id'] . " (" . $status . ")", 'callback_data' => 'track_order_' . $o['id']]];
            }
            $buttons[] = [['text' => '🏠 بازگشت به منوی اصلی', 'callback_data' => 'main_menu']];
            $messenger->sendMessage($text, $chatId, $type, 'HTML', ['inline_keyboard' => $buttons]);
        }
    } else {
        updateUserState($chatId, 'tracking_order_code_input');
        $text = "⚠️ متاسفانه هیچ سفارشی با شماره همراه شما (<b>{$phone}</b>) یافت نشد.\n\n" .
                "🔎 اگر سفارش خود را با شماره دیگری ثبت کرده‌اید، لطفاً **شماره سفارش (Order ID)** خود را بنویسید:";
        $messenger->sendMessage($text, $chatId, $type, 'HTML');
    }
}

function fetchWooOrderById($orderId) {
    global $wooService;
    try {
        return $wooService->getOrder((int)$orderId);
    } catch (Exception $e) {
        error_log("Error fetching WooCommerce order by ID: " . $e->getMessage());
        return false;
    }
}

function fetchWooOrdersByPhone($phone) {
    global $wooService;
    try {
        $cleanPhone = preg_replace('/^\+98|^0098/', '0', $phone);
        $orders = $wooService->getOrders(['search' => $cleanPhone]);
        return $orders ?: [];
    } catch (Exception $e) {
        error_log("Error fetching WooCommerce orders by phone: " . $e->getMessage());
        return [];
    }
}

function showOrderDetails($chatId, $order) {
    global $messenger, $type;
    
    $orderId = $order['id'];
    $status = getFarsiStatus($order['status'] ?? 'pending');
    $total = number_format((float)$order['total']) . " تومان";
    $date = date('Y-m-d H:i', strtotime($order['date_created']));
    
    // قالب بندی اقلام سفارش
    $items = [];
    if (!empty($order['line_items'])) {
        foreach ($order['line_items'] as $item) {
            $items[] = "▫️ " . $item['name'] . " (تعداد: " . $item['quantity'] . ")";
        }
    }
    $itemsText = implode("\n", $items);
    
    $text = "📄 **جزئیات سفارش #{$orderId}**\n\n" .
            "📅 **تاریخ ثبت:** {$date}\n" .
            "📊 **وضعیت سفارش:** <b>{$status}</b>\n" .
            "💰 **مبلغ کل:** {$total}\n\n" .
            "🛍️ **اقلام سفارش:**\n{$itemsText}\n\n";
            
    // بررسی وجود کد رهگیری پستی (اداره پست) در متادیتای سفارش
    $trackingCode = '';
    if (!empty($order['meta_data'])) {
        foreach ($order['meta_data'] as $meta) {
            $key = strtolower($meta['key']);
            if ($key === '_post_tracking_code' || $key === 'post_tracking_code' || $key === 'tracking_code' || $key === '_tracking_code') {
                $trackingCode = trim($meta['value']);
                break;
            }
        }
    }
    
    $buttons = [];
    if (!empty($trackingCode)) {
        $text .= "🚚 **کد رهگیری پستی مرسوله:** `{$trackingCode}`\n\n" .
                 "شما می‌توانید با کلیک روی دکمه زیر، وضعیت بسته خود را مستقیماً در سامانه پست مشاهده کنید👇";
                 
        $buttons[] = [
            ['text' => '🚚 سامانه رهگیری اداره پست', 'url' => "https://tracking.post.ir/?id=" . $trackingCode]
        ];
    } else {
        $text .= "ℹ️ هنوز کد رهگیری پستی برای این سفارش ثبت نشده است. به محض ارسال مرسوله توسط فروشگاه، کد رهگیری در این بخش قرار خواهد گرفت.";
    }

    // اگر سفارش در انتظار پرداخت یا بررسی باشد، دکمه پرداخت و لغو نمایش داده شود
    if (in_array($order['status'] ?? '', ['pending', 'on-hold'])) {
        $buttons[] = [
            ['text' => '💳 پرداخت با کیف‌پول بله', 'callback_data' => 'pay_order_' . $orderId],
            ['text' => '🚫 درخواست لغو سفارش', 'callback_data' => 'cancel_order_' . $orderId]
        ];
    }
    
    $buttons[] = [['text' => '🏠 بازگشت به منوی اصلی', 'callback_data' => 'main_menu']];
    
    $messenger->sendMessage($text, $chatId, $type, 'HTML', ['inline_keyboard' => $buttons]);
}

/**
 * نمایش منوی انتخاب دلیل لغو سفارش (دقیقاً مشابه سایت)
 */
function showCancelOrderMenu($chatId, $orderId) {
    global $messenger, $type;

    $text = "🚫 **درخواست لغو سفارش #{$orderId}**\n\n" .
            "لطفاً دلیل لغو سفارش خود را از گزینه‌های زیر انتخاب فرمایید 👇";

    $buttons = [
        [['text' => '1️⃣ رنگ یا سایز مورد نظرم نبود', 'callback_data' => "cancel_reason_{$orderId}_1"]],
        [['text' => '2️⃣ ثبت سفارش اشتباهی / منصرف شدم', 'callback_data' => "cancel_reason_{$orderId}_2"]],
        [['text' => '3️⃣ زمان ارسال محصول طولانی است', 'callback_data' => "cancel_reason_{$orderId}_3"]],
        [['text' => '4️⃣ پیدا کردن قیمت مناسب‌تر در جای دیگر', 'callback_data' => "cancel_reason_{$orderId}_4"]],
        [['text' => '5️⃣ 📝 موارد دیگر (توضیح کوتاه)', 'callback_data' => "cancel_reason_{$orderId}_other"]],
        [['text' => '↩️ انصراف از لغو و بازگشت', 'callback_data' => "track_order_{$orderId}"]],
    ];

    $messenger->sendMessage($text, $chatId, $type, 'HTML', ['inline_keyboard' => $buttons]);
}

/**
 * پردازش نهایی لغو سفارش در ووکامرس، دیتابیس بله و فاکتورها
 */
function processOrderCancellation($chatId, $orderId, $reasonText) {
    global $db, $messenger, $type, $wooService;

    // ۱. بروزرسانی وضعیت در ووکامرس
    try {
        $wooService->updateOrder($orderId, ['status' => 'cancelled']);
        $wooService->addOrderNote($orderId, "🚫 سفارش توسط خریدار در ربات بله لغو شد.\nعلت: " . $reasonText, false);
    } catch (Exception $e) {
        error_log("Error cancelling woo order #{$orderId}: " . $e->getMessage());
    }

    // ۲. بروزرسانی در دیتابیس بله و جدول پرداخت‌ها
    try {
        $db->prepare("UPDATE bale_payments SET status = 'cancelled' WHERE order_id = :oid AND status = 'pending'")->execute(['oid' => $orderId]);
        $db->prepare("UPDATE bot_orders SET order_status = 'cancelled', note = CONCAT(COALESCE(note, ''), '\nعلت لغو: ', :reason) WHERE woo_order_id = :oid OR id = :oid")->execute(['oid' => $orderId, 'reason' => $reasonText]);
    } catch (Exception $e) {
        error_log("Error updating DB for cancelled order: " . $e->getMessage());
    }

    resetUserState($chatId);

    $msg = "✅ **درخواست لغو سفارش با موفقیت انجام شد.**\n\n" .
           "🔹 **شماره سفارش:** #{$orderId}\n" .
           "📊 **وضعیت سفارش:** لغو شده ❌\n" .
           "📝 **علت ثبت‌شده:** {$reasonText}\n\n" .
           "💡 فاکتور پرداخت مربوطه در بله نیز باطل گردید.";

    $buttons = [
        [['text' => '🛒 بازگشت به فروشگاه', 'url' => 'https://1dafe.ir']],
        [['text' => '🏠 منوی اصلی', 'callback_data' => 'main_menu']]
    ];

    $messenger->sendMessage($msg, $chatId, $type, 'HTML', ['inline_keyboard' => $buttons]);
    logBotActivity($chatId, 'bot_order_cancelled', "کاربر سفارش #{$orderId} را به علت '{$reasonText}' لغو کرد.");
}

function getFarsiStatus($status) {
    $statuses = [
        'pending'    => 'در انتظار پرداخت ⏳',
        'processing' => 'در حال پردازش ⚙️',
        'on-hold'    => 'در انتظار بررسی ⏸️',
        'completed'  => 'تکمیل شده (ارسال شده) ✅',
        'cancelled'  => 'لغو شده ❌',
        'refunded'   => 'مسترد شده 🔄',
        'failed'     => 'ناموفق 🚫',
    ];
    return $statuses[$status] ?? $status;
}

/**
 * شروع فرآیند خرید مستقیم در ربات با داشتن SKU
 */
function handleStartOrderForSku($chatId, $user, $sku) {
    global $db, $messenger, $type, $inventoryService;
    
    // دریافت مشخصات تنوع کالا
    $stmt = $db->prepare("
        SELECT pv.*, m.name as model_name, b.name as brand_name, c.name as color_name, p.id as product_id
        FROM product_variants pv
        INNER JOIN products p ON pv.product_id = p.id
        LEFT JOIN models m ON p.model_id = m.id
        LEFT JOIN brands b ON p.brand_id = b.id
        LEFT JOIN colors c ON pv.color_id = c.id
        WHERE pv.sku = :sku
        LIMIT 1
    ");
    $stmt->execute(['sku' => $sku]);
    $var = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$var) {
        $messenger->sendMessage("🚫 محصول مورد نظر یافت نشد.", $chatId, $type);
        return;
    }

    $inv = $inventoryService->getStockBySku($sku);
    $stock = $inv ? array_sum(array_column($inv, 'quantity')) : 0;
    if ($stock <= 0) {
        $messenger->sendMessage("🚫 متاسفانه موجودی این محصول در حال حاضر به پایان رسیده است.", $chatId, $type);
        return;
    }

    $price = ($user['user_type'] === 'wholesale' && !empty($var['wholesale_selling_price'])) 
             ? (int)$var['wholesale_selling_price'] : (int)$var['base_selling_price'];

    $title = $var['model_name'] . ' - ' . $var['color_name'] . ' (سایز ' . $var['size'] . ')';

    // ذخیره در State کاربر
    saveStateData($chatId, [
        'order_sku'        => $sku,
        'order_qty'        => 1,
        'order_price'      => $price,
        'order_product_id' => $var['product_id'],
        'order_title'      => $title,
    ]);

    // اگر کاربر قبلاً آدرس ثبت کرده است
    $savedState = getStateData($chatId);
    if (!empty($savedState['recipient_address']) && !empty($savedState['recipient_name'])) {
        $addrText = "👤 گیرنده: " . $savedState['recipient_name'] . "\n" .
                    "📍 نشانی: " . ($savedState['recipient_city'] ?? '') . "، " . $savedState['recipient_address'] . "\n" .
                    "📮 کد پستی: " . ($savedState['recipient_postcode'] ?? '-');

        $text = "🛍️ **پیش‌فاکتور خرید مستقیم با کیف‌پول بله:**\n\n" .
                "👟 کالا: <b>{$title}</b>\n" .
                "💰 مبلغ: <b>" . number_format($price) . " تومان</b>\n\n" .
                "📦 **اطلاعات ارسال ثبت‌شده قبلی:**\n{$addrText}\n\n" .
                "جهت صدور فاکتور و پرداخت، آدرس بالا را تایید کنید یا آدرس جدید ثبت فرمایید:";

        $buttons = [
            [['text' => '✅ تایید آدرس و صدور فاکتور پرداخت', 'callback_data' => 'order_confirm_saved_address']],
            [['text' => '✏️ ثبت نشانی جدید', 'callback_data' => 'order_change_address']],
            [['text' => '🏠 انصراف و بازگشت', 'callback_data' => 'main_menu']],
        ];
        $messenger->sendMessage($text, $chatId, $type, 'HTML', ['inline_keyboard' => $buttons]);
        return;
    }

    // در غیر این صورت شروع دریافت آدرس
    updateUserState($chatId, 'order_step_name');
    $namePrompt = (!empty($user['first_name'])) ? " (مثلاً: {$user['first_name']})" : "";
    $msg = "🛍️ **ثبت سفارش مستقیم: «{$title}»**\n" .
           "💰 مبلغ قابل پرداخت: <b>" . number_format($price) . " تومان</b>\n\n" .
           "👤 لطفاً **نام و نام خانوادگی** تحویل‌گیرنده را بنویسید{$namePrompt}:";
    $messenger->sendMessage($msg, $chatId, $type, 'HTML');
}

/**
 * شروع فرآیند خرید بر اساس Product ID
 */
function handleStartOrderForProduct($chatId, $user, $productId) {
    global $db, $messenger, $type, $inventoryService;

    $stmt = $db->prepare("
        SELECT pv.sku, pv.size, c.name as color_name, pv.base_selling_price
        FROM product_variants pv
        LEFT JOIN colors c ON pv.color_id = c.id
        WHERE pv.product_id = :pid
    ");
    $stmt->execute(['pid' => $productId]);
    $vars = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($vars)) {
        $messenger->sendMessage("🚫 محصول مورد نظر یافت نشد.", $chatId, $type);
        return;
    }

    if (count($vars) === 1) {
        handleStartOrderForSku($chatId, $user, $vars[0]['sku']);
        return;
    }

    $buttons = [];
    foreach ($vars as $v) {
        $inv = $inventoryService->getStockBySku($v['sku']);
        $stock = $inv ? array_sum(array_column($inv, 'quantity')) : 0;
        if ($stock > 0) {
            $label = $v['color_name'] . ' (سایز ' . $v['size'] . ') - ' . number_format($v['base_selling_price']) . ' ت';
            $buttons[] = [['text' => '👟 ' . $label, 'callback_data' => 'order_sku_' . $v['sku']]];
        }
    }

    if (empty($buttons)) {
        $messenger->sendMessage("🚫 متاسفانه تمامی تنوع‌های این کالا در حال حاضر ناموجود است.", $chatId, $type);
        return;
    }

    $buttons[] = [['text' => '🏠 انصراف', 'callback_data' => 'main_menu']];
    $messenger->sendMessage("🎨 لطفاً **رنگ و سایز** مورد نظر خود را انتخاب فرمایید:", $chatId, $type, 'HTML', ['inline_keyboard' => $buttons]);
}

/**
 * نمایش کارت تایید نهایی سفارش
 */
function showOrderConfirmationCard($chatId, $user) {
    global $messenger, $type;
    $d = getStateData($chatId);

    $title = $d['order_title'] ?? 'محصول انتخابی';
    $price = (int)($d['order_price'] ?? 0);
    $name  = $d['recipient_name'] ?? '';
    $city  = $d['recipient_city'] ?? '';
    $addr  = $d['recipient_address'] ?? '';
    $post  = $d['recipient_postcode'] ?? '-';
    $phone = $user['phone_number'] ?? '';

    $summary = "📋 **پیش‌فاکتور و تایید نهایی سفارش:**\n\n" .
               "👟 کالا: <b>{$title}</b>\n" .
               "💰 مبلغ فاکتور: <b>" . number_format($price) . " تومان</b>\n" .
               "🚚 هزینه ارسال: <b>رایگان (هدیه ویانزا)</b>\n\n" .
               "📦 **مشخصات گیرنده و آدرس ارسال:**\n" .
               "👤 نام گیرنده: {$name}\n" .
               "📱 تلفن همراه: {$phone}\n" .
               "📍 نشانی: {$city}، {$addr}\n" .
               "📮 کد پستی: {$post}\n\n" .
               "👇 جهت نهایی‌سازی و پرداخت، روی دکمه زیر کلیک فرمایید:";

    $buttons = [
        [['text' => '✅ تایید و صدور فاکتور پرداخت بله', 'callback_data' => 'order_confirm_saved_address']],
        [['text' => '✏️ ویرایش آدرس', 'callback_data' => 'order_change_address']],
        [['text' => '🏠 انصراف', 'callback_data' => 'main_menu']],
    ];

    $messenger->sendMessage($summary, $chatId, $type, 'HTML', ['inline_keyboard' => $buttons]);
}

/**
 * نهایی‌سازی سفارش در ووکامرس و صدور فاکتور بله
 */
function finalizeBotOrderAndIssueInvoice($chatId, $user) {
    global $db, $messenger, $type, $wooService;

    require_once __DIR__ . '/../services/BalePaymentService.php';
    $paymentService = new BalePaymentService($db);

    $d = getStateData($chatId);
    $sku   = $d['order_sku'] ?? '';
    $price = (int)($d['order_price'] ?? 0);
    $title = $d['order_title'] ?? 'سفارش مستقیم بله';
    $name  = $d['recipient_name'] ?? ($user['first_name'] ?? 'مشتری بله');
    $city  = $d['recipient_city'] ?? 'تهران';
    $addr  = $d['recipient_address'] ?? 'ثبت‌شده در بله';
    $post  = $d['recipient_postcode'] ?? '1111111111';
    $phone = $user['phone_number'] ?? '';

    if (empty($sku) || $price <= 0) {
        $messenger->sendMessage("❌ اطلاعات سفارش ناقص است. لطفاً مجدداً کالا را انتخاب فرمایید.", $chatId, $type);
        resetUserState($chatId);
        return;
    }

    // ۱. ایجاد یا دریافت مشتری در ووکامرس
    $customerId = 0;
    $autoPassword = 'Vianza_' . rand(1000, 9999);
    $isNewCustomer = false;

    if (!empty($phone)) {
        try {
            $cleanPhone = preg_replace('/^\+98|^0098/', '0', $phone);
            $existing = $wooService->getCustomers(['search' => $cleanPhone]);
            if (!empty($existing) && !empty($existing[0]['id'])) {
                $customerId = (int)$existing[0]['id'];
            } else {
                $newCust = $wooService->createCustomer([
                    'username'   => $cleanPhone,
                    'email'      => $cleanPhone . '@1dafe.ir',
                    'first_name' => $name,
                    'password'   => $autoPassword,
                    'billing'    => [
                        'first_name' => $name,
                        'phone'      => $cleanPhone,
                        'city'       => $city,
                        'address_1'  => $addr,
                        'postcode'   => $post,
                    ],
                    'shipping'   => [
                        'first_name' => $name,
                        'phone'      => $cleanPhone,
                        'city'       => $city,
                        'address_1'  => $addr,
                        'postcode'   => $post,
                    ]
                ]);
                if (!empty($newCust['id'])) {
                    $customerId = (int)$newCust['id'];
                    $isNewCustomer = true;
                }
            }
        } catch (Exception $e) {
            error_log("WooCommerce customer creation notice: " . $e->getMessage());
        }
    }

    // ۲. ایجاد سفارش در ووکامرس
    $orderData = [
        'customer_id'          => $customerId,
        'payment_method'       => 'bale_wallet',
        'payment_method_title' => 'پرداخت از کیف‌پول بله',
        'set_paid'             => false,
        'status'               => 'on-hold',
        'billing' => [
            'first_name' => $name,
            'phone'      => $phone,
            'city'       => $city,
            'address_1'  => $addr,
            'postcode'   => $post,
        ],
        'shipping' => [
            'first_name' => $name,
            'phone'      => $phone,
            'city'       => $city,
            'address_1'  => $addr,
            'postcode'   => $post,
        ],
        'line_items' => [
            [
                'name'     => $title,
                'sku'      => $sku,
                'quantity' => 1,
                'total'    => (string)$price,
            ]
        ],
        'meta_data' => [
            ['key' => '_bale_chat_id', 'value' => (string)$chatId],
            ['key' => '_created_via',   'value' => 'bale_bot'],
        ]
    ];

    $wooOrder = $wooService->createOrder($orderData);
    $orderId = !empty($wooOrder['id']) ? (int)$wooOrder['id'] : rand(10000, 99999);

    // ۳. ذخیره سفارش در جدول bot_orders
    try {
        $db->prepare("
            INSERT INTO bot_orders
            (chat_id, messenger_type, woo_order_id, customer_name, phone_number, address, city, postal_code, items, total_toman, final_total_toman, order_status)
            VALUES
            (:cid, :mt, :woid, :cname, :phone, :addr, :city, :post, :items, :tot, :ftot, 'pending')
        ")->execute([
            'cid'   => $chatId,
            'mt'    => $type,
            'woid'  => $orderId,
            'cname' => $name,
            'phone' => $phone,
            'addr'  => $addr,
            'city'  => $city,
            'post'  => $post,
            'items' => json_encode([['product_name' => $title, 'sku' => $sku, 'qty' => 1, 'price' => $price]]),
            'tot'   => $price,
            'ftot'  => $price,
        ]);
    } catch (Exception $e) {
        error_log("bot_orders insert notice: " . $e->getMessage());
    }

    // ۴. صدور فاکتور پرداخت بله
    $paymentService->initiatePayment($chatId, $orderId, 'woocommerce', $price, [['product_name' => $title, 'qty' => 1]], "پرداخت سفارش #{$orderId}");

    // ۵. ارسال پیام تایید و اطلاعات حساب کاربری خریدار
    $successMsg = "🎉 **سفارش #{$orderId} با موفقیت ثبت شد!**\n\n" .
                  "👇 **فاکتور رسمی بله در پیام زیر صادر گردید؛ جهت نهایی‌سازی خرید دکمه پرداخت را لمس فرمایید.**\n\n";

    if ($isNewCustomer) {
        $successMsg .= "👤 **حساب کاربری شما در سایت ویانزا ایجاد شد:**\n" .
                       "▫️ نام کاربری: `{$phone}`\n" .
                       "▫️ رمز عبور: `{$autoPassword}`\n" .
                       "▫️ ورود به پنل کاربری: https://1dafe.ir/my-account/\n\n";
    }

    $buttons = [
        [['text' => '🌐 مشاهده سفارش در سایت', 'url' => "https://1dafe.ir/my-account/view-order/{$orderId}/"]],
        [['text' => '🚚 رهگیری سفارشات در ربات', 'callback_data' => 'cmd_tracking']],
        [['text' => '🏠 منوی اصلی', 'callback_data' => 'main_menu']]
    ];

    $messenger->sendMessage($successMsg, $chatId, $type, 'HTML', ['inline_keyboard' => $buttons]);
    resetUserState($chatId);
    logBotActivity($chatId, 'bot_order_placed', "کاربر سفارش #{$orderId} را مستقیماً از طریق ربات ثبت کرد.");
}

// ──────────────────────────────────────────────
//  LOGGING & BOT ACTIVITIES
// ──────────────────────────────────────────────

function logBotActivity($chatId, $eventType, $description, $details = null) {
    global $db, $type;
    try {
        $stmt = $db->prepare("INSERT INTO bot_activities (chat_id, messenger_type, event_type, description, details) VALUES (:cid, :mt, :et, :desc, :det)");
        $stmt->execute([
            'cid' => $chatId,
            'mt' => $type,
            'et' => $eventType,
            'desc' => $description,
            'det' => $details ? json_encode($details) : null
        ]);
    } catch (Exception $e) {
        error_log("Error logging bot activity: " . $e->getMessage());
    }
}

// ──────────────────────────────────────────────
//  HELPERS
// ──────────────────────────────────────────────

function getUser($id){global $db;$stmt=$db->prepare("SELECT * FROM telegram_users WHERE chat_id=:id");$stmt->execute(['id'=>$id]);return $stmt->fetch(PDO::FETCH_ASSOC);}
function createUser($id,$fn,$un){global $db;$db->prepare("INSERT INTO telegram_users (chat_id,first_name,username) VALUES (:c,:f,:u)")->execute(['c'=>$id,'f'=>$fn,'u'=>$un]);return getUser($id);}
function updateUserState($id,$st){global $db;$db->prepare("UPDATE telegram_users SET current_state=:s WHERE chat_id=:i")->execute(['s'=>$st,'i'=>$id]);}
function resetUserState($id){global $db;$db->prepare("UPDATE telegram_users SET current_state='start',state_data=NULL WHERE chat_id=:i")->execute(['i'=>$id]);}
function saveStateData($id,$data){global $db;$cur=getStateData($id);$db->prepare("UPDATE telegram_users SET state_data=:d WHERE chat_id=:i")->execute(['d'=>json_encode(array_merge($cur,$data)),'i'=>$id]);}
function getStateData($id){global $db;$u=getUser($id);return json_decode($u['state_data']??'[]',true)??[];}

function showGenderSelection($chatId) {
    global $messenger, $type;
    try {
        $buttons = [
            [['text' => '👨 آقایان', 'callback_data' => 'gender_male']],
            [['text' => '👩 بانوان', 'callback_data' => 'gender_female']],
            [['text' => '🏃 اسپورت (بدون جنسیت)', 'callback_data' => 'gender_sport']],
            [['text' => '🏠 بازگشت', 'callback_data' => 'main_menu']]
        ];
        $messenger->sendMessage("👤 جنسیت را انتخاب کنید:", $chatId, $type, 'HTML', ['inline_keyboard' => $buttons]);
    } catch (Exception $e) {
        sendErrorToTelegram($e->getMessage(), "showGenderSelection");
        error_log("Error in showGenderSelection: " . $e->getMessage());
        $messenger->sendMessage("❌ خطا در نمایش گزینه‌ها. لطفاً دوباره تلاش کنید.", $chatId, $type);
    }
}

function showAgeSelection($chatId) {
    global $messenger, $type;
    try {
        $text = "🎂 رده سنی را انتخاب کنید:\n\n" .
                "🔸 **بزرگسال:** سایز ۳۷ تا ۴۵\n" .
                "🔸 **نوجوان:** سایز ۳۱ تا ۳۶\n" .
                "🔸 **بچه‌گانه:** سایز ۲۶ تا ۳۰\n" .
                "🔸 **نوپا:** سایز ۱۷ تا ۲۵";

        $buttons = [
            [['text' => '👨 بزرگسال', 'callback_data' => 'age_adult']],
            [['text' => '👦 نوجوان', 'callback_data' => 'age_teen']],
            [['text' => '🧒 بچه‌گانه', 'callback_data' => 'age_child']],
            [['text' => '👶 نوپا', 'callback_data' => 'age_infant']],
            [['text' => '🏠 بازگشت', 'callback_data' => 'main_menu']]
        ];
        $messenger->sendMessage($text, $chatId, $type, 'Markdown', ['inline_keyboard' => $buttons]);
    } catch (Exception $e) {
        sendErrorToTelegram($e->getMessage(), "showAgeSelection");
        error_log("Error in showAgeSelection: " . $e->getMessage());
        $messenger->sendMessage("❌ خطا در نمایش گزینه‌ها. لطفاً دوباره تلاش کنید.", $chatId, $type);
    }
}

function sendProductStockInfo($chatId, $productId, $user = null) {
    global $db, $messenger, $type, $inventoryService;
    
    try {
        $productId = (int)$productId;
        
        $stmt = $db->prepare("
            SELECT pv.sku, pv.size, pv.full_name, pv.base_selling_price, pv.wholesale_selling_price, 
                   c.name as color_name, m.name as model_name, b.name as brand_name
            FROM product_variants pv 
            INNER JOIN products p ON pv.product_id = p.id
            LEFT JOIN models m ON p.model_id = m.id
            LEFT JOIN brands b ON p.brand_id = b.id
            LEFT JOIN colors c ON pv.color_id = c.id
            WHERE pv.product_id = :pid
        ");
        $stmt->execute(['pid' => $productId]);
        $variants = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        if (empty($variants)) {
            $messenger->sendMessage("🚫 محصول مورد نظر یافت نشد یا در حال حاضر ناموجود است.", $chatId, $type);
            return;
        }
        
        $productName = htmlspecialchars($variants[0]['full_name'] ?? 'محصول انتخابی');
        $userType = $user['user_type'] ?? 'retail';
        
        $prices = [];
        foreach ($variants as $v) {
            $p = ($userType === 'wholesale') ? ($v['wholesale_selling_price'] ?? $v['base_selling_price']) : $v['base_selling_price'];
            if ($p > 0) $prices[] = (float)$p;
        }
        
        $priceText = '';
        if (!empty($prices)) {
            $minPrice = min($prices);
            $maxPrice = max($prices);
            
            $minPrice = round($minPrice / 1000) * 1000;
            $maxPrice = round($maxPrice / 1000) * 1000;
            
            if ($minPrice < $maxPrice) {
                $priceText = number_format($minPrice) . " تا " . number_format($maxPrice) . " تومان";
            } else {
                $priceText = number_format($minPrice) . " تومان";
            }
        } else {
            $priceText = "نامشخص";
        }

        $stockLines = [];
        foreach ($variants as $v) {
            $inv = $inventoryService->getStockBySku($v['sku']);
            $vStock = $inv ? array_sum(array_column($inv, 'quantity')) : 0;
            
            if ($vStock > 0) {
                $variantDesc = "";
                if (!empty($v['color_name'])) $variantDesc .= $v['color_name'] . ' ';
                if (!empty($v['size'])) $variantDesc .= 'سایز ' . $v['size'];
                
                $stockLines[] = "🔸 " . trim($variantDesc) . ": <b>" . $vStock . " عدد</b>";
            }
        }
        
        $stockText = "👟 <b>" . $productName . "</b>\n\n";
        $stockText .= "💰 قیمت: <b>" . $priceText . "</b>\n\n";
        
        if (!empty($stockLines)) {
            $stockText .= "📊 <b>موجودی انبار:</b>\n" . implode("\n", $stockLines) . "\n\n";
        } else {
            $stockText .= "🚫 متاسفانه تمامی تنوع‌های این محصول در این لحظه <b>ناموجود</b> هستند.\n\n";
        }
        
        // تولید لینک کامل و سئو شده محصول بر اساس نام آن
        $modelName = $variants[0]['model_name'] ?? '';
        $brandName = $variants[0]['brand_name'] ?? '';
        if (!empty($modelName)) {
            $linkName = $modelName;
            if (!empty($brandName)) {
                $linkName .= ' ' . $brandName;
            }
        } else {
            $linkName = $variants[0]['full_name'] ?? 'product';
        }
        $linkName = preg_replace('/[()]/', '', $linkName);
        $slug = urlencode(str_replace([' ', '_'], '-', trim($linkName)));
        $purchaseLink = "https://1dafe.ir/product/{$slug}/";
        
        $botUsername = 'Vianza_bot';
        $domain = 't.me';
        if ($type === 'bale') {
            $botUsername = defined('BALE_BOT_USERNAME') ? BALE_BOT_USERNAME : 'Vianza_bot';
            $domain = 'ble.ir';
        } elseif ($type === 'rubika') {
            $botUsername = defined('RUBIKA_BOT_USERNAME') ? RUBIKA_BOT_USERNAME : 'Vianza_bot';
            $domain = 'rubika.ir';
        } else {
            $botUsername = defined('TELEGRAM_BOT_USERNAME') ? TELEGRAM_BOT_USERNAME : 'Vianza_bot';
            $domain = 't.me';
        }
        if ($type === 'rubika') {
            $refLink = "https://{$domain}/{$botUsername}?st=ref_" . $chatId . "_" . $productId;
        } else {
            $refLink = "https://{$domain}/{$botUsername}?start=ref_" . $chatId . "_" . $productId;
        }

        if ($type === 'bale') {
            $stockText .= "🔗 <b>متن معرفی محصول (برای کپی سریع روی دکمه شیشه‌ای زیر ضربه بزنید):</b>\n" .
                          "کفش شیک و جذاب {$productName} رو در ربات ویانزا ببین! سایزبندی و موجودی لحظه‌ای: 👇\n{$refLink}\n\n";
        } elseif ($type === 'rubika') {
            $stockText .= "🔗 لینک معرفی محصول (برای اشتراک‌گذاری، این پیام را فوروارد کنید یا لینک زیر را کپی کنید):\n" .
                          "کفش شیک و جذاب {$productName} رو در ربات ویانزا ببین! سایزبندی و موجودی لحظه‌ای: 👇\n" .
                          $refLink . "\n\n";
        }

        $buttons = [];
        $siteBtn = ['text' => '🛒 خرید از سایت', 'url' => $purchaseLink];
        if ($type === 'bale') {
            $baleBtn = ['text' => '💙 پرداخت با بله', 'callback_data' => 'order_prod_' . $productId];
        } else {
            $baleBtn = ['text' => '💙 پرداخت با بله', 'url' => "https://ble.ir/{$botUsername}?start=order_prod_{$productId}"];
        }
        $buttons[] = [$siteBtn, $baleBtn];
        
        if ($type === 'telegram') {
            $shareText = "کفش شیک و جذاب {$productName} رو در ربات ویانزا ببین! سایزبندی و موجودی انبار به صورت لحظه‌ای: 👇\n" . $refLink;
            $buttons[] = [['text' => '👥 معرفی به دوستان و کسب امتیاز', 'switch_inline_query' => $shareText]];
        } elseif ($type === 'bale') {
            $shareText = "کفش شیک و جذاب {$productName} رو در ربات ویانزا ببین! سایزبندی و موجودی انبار به صورت لحظه‌ای: 👇\n" . $refLink;
            $buttons[] = [['text' => '📋 کپی متن معرفی محصول', 'copy_text' => ['text' => $shareText]]];
        }
        
        $buttons[] = [['text' => '🏠 بازگشت به منوی اصلی', 'callback_data' => 'main_menu']];
        $kb = ['inline_keyboard' => $buttons];
        
        $messenger->sendMessage($stockText, $chatId, $type, 'HTML', $kb);
        logBotActivity($chatId, 'stock_check_complete', "کاربر نتیجه نهایی استعلام محصول ID {$productId} را با قیمت دریافت کرد.");
    } catch (Exception $e) {
        sendErrorToTelegram($e->getMessage(), "sendProductStockInfo for PID {$productId}");
        $messenger->sendMessage("❌ خطا در استعلام موجودی. لطفاً دوباره تلاش کنید.", $chatId, $type);
    }
}

function handleReferralMenu($chatId) {
    global $referralService, $messenger, $type;
    
    $stats = $referralService->getReferralStats($chatId, $type);
    
    $text = "👥 <b>سیستم معرفی و کسب جایزه ویانزا</b>\n\n" .
            "با دعوت از دوستان خود به ربات ویانزا، کدهای تخفیف شگفت‌انگیز دریافت کنید! 🎉\n\n" .
            "📊 <b>آمار دعوت‌های شما:</b>\n" .
            "▫️ معرفی‌های موفق: <b>{$stats['completed_count']} نفر</b>\n" .
            "▫️ معرفی‌های در انتظار ثبت‌نام: <b>{$stats['pending_count']} نفر</b>\n\n" .
            "🎁 <b>سطوح جوایز بر اساس تعداد معرفی:</b>\n" .
            "۱. <b>۵ معرفی:</b> ۵۰,۰۰۰ تومان تخفیف خرید\n" .
            "۲. <b>۱۰ معرفی:</b> ۱۰۰٪ تخفیف هزینه ارسال (تا سقف ۱۰۰,۰۰۰ تومان)\n" .
            "۳. <b>۲۰ معرفی:</b> ۳۰۰,۰۰۰ تومان تخفیف در ارسال\n" .
            "۴. <b>۴۰ معرفی:</b> ۵۰٪ تخفیف خرید (تا سقف ۴۰۰,۰۰۰ تومان)\n\n";

    if ($type === 'telegram') {
        $text .= "🔗 <b>لینک دعوت اختصاصی شما (برای کپی سریع ضربه بزنید):</b>\n" .
                 "<pre><code>{$stats['referral_link']}</code></pre>\n\n" .
                 "📋 <b>متن دعوت آماده (برای کپی سریع روی کادر زیر ضربه بزنید):</b>\n" .
                 "<pre><code>سلام! با لینک من وارد ربات ویانزا شو، ثبت‌نامت رو کامل کن تا هر دو تخفیف‌های ویژه بگیریم! 😍👇\n{$stats['referral_link']}</code></pre>\n\n";
    } elseif ($type === 'bale') {
        $text .= "🔗 <b>لینک دعوت اختصاصی شما:</b>\n" .
                 "{$stats['referral_link']}\n\n" .
                 "📋 <b>متن دعوت آماده:</b>\n" .
                 "سلام! با لینک من وارد ربات ویانزا شو، ثبت‌نامت رو کامل کن تا هر دو تخفیف‌های ویژه بگیریم! 😍👇\n{$stats['referral_link']}\n\n" .
                 "👇 <b>جهت کپی آسان هر یک از موارد فوق از دکمه‌های زیر استفاده کنید:</b>\n\n";
    } else { // Rubika
        $text .= "🔗 لینک دعوت اختصاصی شما:\n" .
                 $stats['referral_link'] . "\n\n" .
                 "📋 متن دعوت آماده (برای اشتراک‌گذاری، این پیام را فوروارد کنید یا لینک زیر را کپی کنید):\n" .
                 "سلام! با لینک من وارد ربات ویانزا شو، ثبت‌نامت رو کامل کن تا هر دو تخفیف‌های ویژه بگیریم! 😍👇\n" .
                 $stats['referral_link'] . "\n\n";
    }

    if (!empty($stats['rewards'])) {
        $text .= "🎁 <b>کدهای تخفیف صادر شده برای شما:</b>\n";
        foreach ($stats['rewards'] as $reward) {
            $text .= "▫️ سطح {$reward['reward_level']} (<b>{$reward['details']}</b>):\n" .
                     "   کد تخفیف: <code>{$reward['coupon_code']}</code>\n";
        }
        $text .= "\n";
    } else {
        $text .= "ℹ️ شما هنوز کد تخفیف فعالی دریافت نکرده‌اید. همین حالا دعوت دوستان خود را شروع کنید!\n\n";
    }

    $buttons = [];
    if ($type === 'telegram') {
        $shareText = "سلام! با لینک من وارد ربات ویانزا شو، ثبت‌نامت رو کامل کن تا هر دو تخفیف‌های ویژه بگیریم! 😍👇\n" . $stats['referral_link'];
        $buttons[] = [['text' => '🔗 اشتراک‌گذاری لینک دعوت', 'switch_inline_query' => $shareText]];
    } elseif ($type === 'bale') {
        $shareText = "سلام! با لینک من وارد ربات ویانزا شو، ثبت‌نامت رو کامل کن تا هر دو تخفیف‌های ویژه بگیریم! 😍👇\n" . $stats['referral_link'];
        $buttons[] = [
            ['text' => '📋 کپی متن دعوت آماده', 'copy_text' => ['text' => $shareText]],
            ['text' => '🔗 کپی لینک دعوت خالی', 'copy_text' => ['text' => $stats['referral_link']]]
        ];
    }
    $buttons[] = [['text' => '🏠 بازگشت به منوی اصلی', 'callback_data' => 'main_menu']];

    $messenger->sendMessage($text, $chatId, $type, 'HTML', ['inline_keyboard' => $buttons]);
    logBotActivity($chatId, 'referral_menu_view', "منوی سیستم معرفی و ارجاع را مشاهده کرد.");
}

function showSupportMenu($chatId) {
    global $messenger, $type;

    $supportPhone = '09365806400';
    $supportId    = 'ali_king_thr';

    // ساخت لینک و نام پیام‌رسان بر اساس نوع پلتفرم
    if ($type === 'bale') {
        $messengerName = 'بله';
        $messengerLink = "https://ble.ir/{$supportId}";
    } elseif ($type === 'rubika') {
        $messengerName = 'روبیکا';
        $messengerLink = "https://rubika.ir/{$supportId}";
    } else {
        $messengerName = 'تلگرام';
        $messengerLink = "https://t.me/{$supportId}";
    }

    // لینک مستقیم واتس‌اپ
    $whatsappLink = "https://wa.me/+989365806400";

    $text = "📞 <b>پشتیبانی ویانزا</b>\n\n" .
            "برای ارتباط با تیم پشتیبانی یکی از روش‌های زیر را انتخاب کنید:\n\n" .
            "📱 <b>تماس تلفنی:</b> <code>{$supportPhone}</code>\n" .
            "💬 <b>پیام در {$messengerName}:</b> @{$supportId}\n" .
            "📲 <b>واتس‌اپ:</b> {$supportPhone}\n\n" .
            "⏰ ساعت پاسخگویی: شنبه تا پنجشنبه | ۹ تا ۱۸\n\n" .
            "👇 <b>برای دسترسی سریع‌تر از دکمه‌های زیر استفاده کنید:</b>";

    if ($type === 'bale') {
        // بله از tel: در InlineKeyboardButton پشتیبانی نمی‌کند
        // بنابراین از CopyTextButton برای کپی شماره استفاده می‌کنیم
        $buttons = [
            [
                ['text' => '📱 کپی شماره تلفن', 'copy_text' => ['text' => $supportPhone]],
            ],
            [
                ['text' => "💬 پیام در {$messengerName}", 'url' => $messengerLink],
            ],
            [
                ['text' => '📲 واتس‌اپ', 'url' => $whatsappLink],
            ],
            [
                ['text' => '🏠 بازگشت به منوی اصلی', 'callback_data' => 'main_menu'],
            ]
        ];
    } elseif ($type === 'rubika') {
        // برای بهبود تجربه کاربری و باز شدن صحیح لینک‌ها در روبیکا،
        // دکمه‌ها را به صورت callback_data تنظیم می‌کنیم تا در قالب متن پیام مجزا ارسال شوند.
        $buttons = [
            [
                ['text' => "💬 پیام در {$messengerName}", 'callback_data' => 'sup_rubika'],
            ],
            [
                ['text' => '📲 واتس‌اپ', 'callback_data' => 'sup_whatsapp'],
            ],
            [
                ['text' => '🏠 بازگشت به منوی اصلی', 'callback_data' => 'main_menu'],
            ]
        ];
    } else {
        // تلگرام از tel: پشتیبانی می‌کند
        $buttons = [
            [
                ['text' => '📱 تماس تلفنی', 'url' => "tel:{$supportPhone}"],
            ],
            [
                ['text' => "💬 پیام در {$messengerName}", 'url' => $messengerLink],
            ],
            [
                ['text' => '📲 واتس‌اپ', 'url' => $whatsappLink],
            ],
            [
                ['text' => '🏠 بازگشت به منوی اصلی', 'callback_data' => 'main_menu'],
            ]
        ];
    }

    $messenger->sendMessage($text, $chatId, $type, 'HTML', ['inline_keyboard' => $buttons]);
}


function sendErrorToTelegram($error, $context = '') {

    $debugChatId = defined('TELEGRAM_CHAT_ID') ? TELEGRAM_CHAT_ID : '';
    if (empty($debugChatId)) return;
    try {
        global $messenger, $type;
        $msg = "🐛 **Error in Webhook Handler**\n$error\n$context";
        $messenger->sendMessage($msg, $debugChatId, 'telegram');
    } catch (Exception $e) {}
}
?>