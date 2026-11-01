<?php
// central_api/api/telegram_handler.php
// Version: 3.6 - HTML Parse Mode & Robust Error Handling

// --- CRASH REPORTER ---
register_shutdown_function(function() {
    $error = error_get_last();
    if ($error && ($error['type'] === E_ERROR || $error['type'] === E_PARSE || $error['type'] === E_COMPILE_ERROR)) {
        $token = '8287255384:AAGGPZg63vZ_9xIKY2ud7oOXHWtVUpIBIEs'; 
        $chatId = '80855048';
        
        $msg = "🚨 **FATAL ERROR**\n\n" . 
               "Message: " . $error['message'] . "\n" . 
               "File: " . basename($error['file']) . "\n" . 
               "Line: " . $error['line'];
               
        $ch = curl_init("https://api.telegram.org/bot$token/sendMessage");
        curl_setopt($ch, CURLOPT_POSTFIELDS, [
            'chat_id' => $chatId,
            'text' => $msg,
            'parse_mode' => 'Markdown'
        ]);
        curl_exec($ch);
    }
});
// ----------------------

require_once '../config/config.php';
require_once '../config/Database.php';
require_once '../services/TelegramService.php';
require_once '../services/InventoryService.php';
require_once '../repositories/ProductVariantRepository.php';
require_once '../repositories/ProductImageRepository.php';

$secret = $_SERVER['HTTP_X_RELAY_SECRET'] ?? '';
if ($secret !== GEMINI_RELAY_SECRET) {
    http_response_code(403);
    exit('Access Denied');
}

$database = new Database();
$db = $database->getConnection();
$telegram = new TelegramService();
$inventoryService = new InventoryService($db);
$productImageRepo = new ProductImageRepository($db);

$update = json_decode(file_get_contents('php://input'), true);
if (!$update) exit;

$chatId = 0;
$messageText = '';
$contact = null;
$callbackData = null;
$messageId = 0;
$firstName = '';
$username = '';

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
} else {
    exit;
}

$user = getUser($chatId);
if (!$user) {
    $user = createUser($chatId, $firstName, $username);
}

if (!empty($user['is_blocked']) && $user['is_blocked'] == 1) {
    exit;
}

if (empty($user['phone_number'])) {
    if ($contact) {
        $phone = $contact['phone_number'];
        $db->prepare("UPDATE telegram_users SET phone_number = :ph WHERE chat_id = :id")->execute(['ph' => $phone, 'id' => $chatId]);
        $user['phone_number'] = $phone;
        $telegram->sendMessageWithKeyboard("✅ شماره شما ثبت شد.", ['remove_keyboard' => true], $chatId);
        showMainMenu($chatId, $firstName, $user['user_type']);
        exit;
    } else {
        $kb = ['keyboard' => [[['text' => '📱 اشتراک‌گذاری شماره همراه', 'request_contact' => true]]], 'resize_keyboard' => true, 'one_time_keyboard' => true];
        $telegram->sendMessageWithKeyboard("👋 سلام! لطفاً جهت استفاده از ربات، شماره همراه خود را تایید کنید.", $kb, $chatId);
        exit;
    }
}

if ($messageText === '/start' || $messageText === '🏠 منوی اصلی') {
    resetUserState($chatId);
    showMainMenu($chatId, $firstName, $user['user_type']);
    exit;
}

$state = $user['current_state'] ?? 'start';

if ($callbackData) {
    try {
        if ($callbackData === 'main_menu') {
            resetUserState($chatId);
            showMainMenu($chatId, $firstName, $user['user_type']);
        } elseif ($callbackData === 'cmd_inventory') {
            updateUserState($chatId, 'inventory_cat_select');
            showCategorySelection($chatId, 'inventory');
        } elseif ($callbackData === 'cmd_recommend') {
            updateUserState($chatId, 'recommend_gender_select');
            showGenderSelection($chatId);
        } elseif ($callbackData === 'cmd_help') {
            $text = "ℹ️ <b>راهنمای خرید از ویانزا</b>\n\n" .
                    "اینجا مکانی برای راهنمایی و دسترسی سریع‌تر شما به خدمات سایت ویانزا است.\n\n" .
                    "🔸 <b>استعلام موجودی:</b> بررسی لحظه‌ای موجودی و قیمت کالاها.\n" .
                    "🔸 <b>مدل‌های پیشنهادی:</b> یافتن کفش مناسب بر اساس سایز و سلیقه شما.\n" .
                    "🔸 <b>رهگیری سفارش:</b> پیگیری وضعیت مرسولات پستی.\n\n" .
                    "🌐 آدرس سایت: https://1dafe.ir";
            $telegram->sendMessage($text, $chatId, 'HTML');
        } elseif ($callbackData === 'cmd_wholesale_request') {
            $db->prepare("UPDATE telegram_users SET request_wholesale = 1 WHERE chat_id = :id")->execute(['id' => $chatId]);
            $telegram->sendMessage("✅ درخواست همکاری ثبت شد. با شما تماس می‌گیریم.", $chatId);
        }
    } catch (Exception $e) {
        sendErrorToTelegram($e->getMessage(), "Callback Handler: " . $callbackData);
        $telegram->sendMessage("❌ خطایی رخ داد. لطفاً دوباره تلاش کنید.", $chatId);
    }
}

try {
    switch ($state) {
        case 'start': 
            if ($messageText) handleModelSearch($chatId, $messageText, $user['user_type']); 
            break;
        case 'inventory_cat_select': 
            if ($callbackData && str_starts_with($callbackData, 'cat_')) {
                saveStateData($chatId, ['cat_id' => str_replace('cat_', '', $callbackData)]);
                updateUserState($chatId, 'inventory_model_search');
                $telegram->sendMessage("🔎 نام مدل را بنویسید (مثلاً: نایک):", $chatId);
            } 
            break;
        case 'inventory_model_search':
            if ($messageText) handleModelSearch($chatId, $messageText, $user['user_type']);
            elseif ($callbackData && str_starts_with($callbackData, 'model_')) {
                saveStateData($chatId, ['model_id' => str_replace('model_', '', $callbackData)]);
                updateUserState($chatId, 'inventory_color_select');
                showColorSelection($chatId, str_replace('model_', '', $callbackData));
            } 
            break;
        case 'inventory_color_select':
            if ($callbackData && str_starts_with($callbackData, 'color_')) {
                saveStateData($chatId, ['color_id' => str_replace('color_', '', $callbackData)]);
                if ($user['user_type'] === 'wholesale') showFinalResult($chatId, $user); 
                else { 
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
                    $telegram->sendMessage("📏 سایز را بنویسید (مثلاً 42):", $chatId); 
                }
            } 
            break;
        case 'recommend_size_select':
            if ($messageText) {
                saveStateData($chatId, ['size' => $messageText]);
                showRecommendations($chatId, $user);
            } 
            break;
    }
} catch (Exception $e) {
    sendErrorToTelegram($e->getMessage(), "State Handler: " . $state);
    $telegram->sendMessage("❌ خطایی رخ داد. لطفاً دوباره تلاش کنید.", $chatId);
}

// Functions
function showMainMenu($chatId, $name, $userType) {
    global $telegram;
    $typeLabel = ($userType === 'wholesale') ? '(همکار)' : '';
    $text = "👋 سلام $name عزیز، به دستیار هوشمند **ویانزا** خوش آمدید. $typeLabel\nچطور می‌توانم کمکتان کنم?";
    
    $replyKeyboard = ['keyboard' => [[['text' => '🏠 منوی اصلی']]], 'resize_keyboard' => true, 'is_persistent' => true];
    $telegram->sendMessageWithKeyboard("👇 دسترسی سریع", $replyKeyboard, $chatId);

    $supportId = 'ali_king_thr'; 
    $buttons = [
        [['text' => '📦 استعلام موجودی', 'callback_data' => 'cmd_inventory']],
        [['text' => '💡(مناسب من) مدل‌های پیشنهادی', 'callback_data' => 'cmd_recommend']],
        [['text' => '🚚 رهگیری سفارش', 'callback_data' => 'cmd_tracking']],
        [
            ['text' => 'ℹ️ راهنمای خرید', 'callback_data' => 'cmd_help'], 
            ['text' => '📞 پشتیبانی', 'url' => "https://t.me/$supportId"]
        ]
    ];
    if ($userType !== 'wholesale') {
        $buttons[] = [['text' => '🤝 درخواست حساب همکار', 'callback_data' => 'cmd_wholesale_request']];
    }

    $telegram->sendMessageWithKeyboard($text, ['inline_keyboard' => $buttons], $chatId);
}

function showCategorySelection($chatId, $flow) {
    global $telegram, $db;
    $cats = $db->query("SELECT id, name FROM categories ORDER BY id ASC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
    $rows=[]; $row=[];
    foreach($cats as $c){ $row[]=['text'=>$c['name'],'callback_data'=>'cat_'.$c['id']]; if(count($row)==2){$rows[]=$row;$row=[];} } if($row)$rows[]=$row; $rows[]=[['text'=>'🏠 بازگشت','callback_data'=>'main_menu']];
    $telegram->sendMessageWithKeyboard("📂 دسته‌بندی:", ['inline_keyboard'=>$rows], $chatId);
}

function handleModelSearch($chatId, $q, $ut) {
    global $telegram, $db;
    $sd = getStateData($chatId);
    $cat = !empty($sd['cat_id']) ? "AND m.id IN (SELECT model_id FROM products WHERE category_id = :cid)" : "";
    $p = ['q'=>"%$q%"]; if(!empty($sd['cat_id'])) $p['cid']=$sd['cat_id'];
    $res = $db->prepare("SELECT DISTINCT m.id, m.name, b.name as bn FROM models m JOIN brands b ON m.brand_id=b.id WHERE (m.name LIKE :q OR b.name LIKE :q) $cat LIMIT 8");
    $res->execute($p); $d=$res->fetchAll(PDO::FETCH_ASSOC);
    if(!$d) $telegram->sendMessage("❌ یافت نشد.", $chatId);
    else { $r=[]; foreach($d as $m) $r[]=[['text'=>$m['name']." (" . $m['bn'] . ")",'callback_data'=>"model_" . $m['id']]]; updateUserState($chatId,'inventory_model_search'); $telegram->sendMessageWithKeyboard("🔎 مدل‌ها:",['inline_keyboard'=>$r],$chatId); }
}

function showColorSelection($chatId, $mid) {
    global $telegram, $db;
    $stmt=$db->prepare("SELECT DISTINCT c.id,c.name FROM product_variants pv JOIN products p ON pv.product_id=p.id JOIN colors c ON pv.color_id=c.id WHERE p.model_id=:mid");
    $stmt->execute(['mid'=>$mid]); $cols=$stmt->fetchAll(PDO::FETCH_ASSOC);
    $r=[]; $rw=[]; foreach($cols as $c){ $rw[]=['text'=>$c['name'],'callback_data'=>'color_'.$c['id']]; if(count($rw)==3){$r[]=$rw;$rw=[];} } if($rw)$r[]=$rw;
    $telegram->sendMessageWithKeyboard("🎨 رنگ:",['inline_keyboard'=>$r],$chatId);
}

function showSizeSelection($chatId, $user) {
    global $telegram, $db;
    $d=getStateData($chatId);
    $stmt=$db->prepare("SELECT DISTINCT pv.size FROM product_variants pv JOIN products p ON pv.product_id=p.id WHERE p.model_id=:mid AND pv.color_id=:cid ORDER BY pv.size");
    $stmt->execute(['mid'=>$d['model_id'],'cid'=>$d['color_id']]); $sz=$stmt->fetchAll(PDO::FETCH_COLUMN);
    $r=[]; $rw=[]; foreach($sz as $s){ $rw[]=['text'=>$s,'callback_data'=>'size_'.$s]; if(count($rw)==4){$r[]=$rw;$rw=[];} } if($rw)$r[]=$rw;
    $telegram->sendMessageWithKeyboard("📏 سایز:",['inline_keyboard'=>$r],$chatId);
}

function showFinalResult($chatId, $user) {
    global $telegram, $db, $inventoryService, $productImageRepo;
    $d = getStateData($chatId);
    $sql = "SELECT pv.*, m.name as mn, b.name as bn, c.name as cn FROM product_variants pv JOIN products p ON pv.product_id=p.id JOIN models m ON p.model_id=m.id JOIN brands b ON p.brand_id=b.id JOIN colors c ON pv.color_id=c.id WHERE p.model_id=:mid AND pv.color_id=:cid";
    $p = ['mid'=>$d['model_id'],'cid'=>$d['color_id']];
    if (isset($d['size'])) { $sql.=" AND pv.size=:s"; $p['s']=$d['size']; }
    $stmt=$db->prepare($sql); $stmt->execute($p); $vars=$stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$vars) { $telegram->sendMessage("❌ یافت نشد.", $chatId); return; }

    foreach ($vars as $v) {
        $stk=0; $inv=$inventoryService->getStockBySku($v['sku']); if($inv)$stk=array_sum(array_column($inv,'quantity'));
        $pr=number_format($v['base_selling_price']);
        
        $mn = htmlspecialchars($v['mn']);
        $cn = htmlspecialchars($v['cn']);
        $sz = htmlspecialchars($v['size']);
        
        $txt="✅ <b>نتیجه</b>\n\n🔹 $mn - $cn ($sz)\n💰 $pr ت\n📦 موجود: $stk\n\n@Vianza_bot";
        $lnk="https://1dafe.ir/?s=".$v['sku'];
        $kb=['inline_keyboard'=>[[['text'=>'🛒 خرید','url'=>$lnk]]]];
        
        $img=null; 
        try{ $img=$productImageRepo->getFirstImage($v['sku']); }catch(Exception $e){}
        
        try {
            if($img && !empty($img)) {
                $res = $telegram->sendPhoto($img, $txt, $chatId, 'HTML', $kb);
                if(!$res['success']) throw new Exception($res['error'] ?? 'Photo failed');
            } else {
                throw new Exception("No image");
            }
        } catch (Exception $e) {
            $telegram->sendMessageWithKeyboard($txt, $kb, $chatId, 'HTML');
        }
    }
    resetUserState($chatId);
    $telegram->sendMessageWithKeyboard("منوی اصلی", ['inline_keyboard'=>[[['text'=>'🏠','callback_data'=>'main_menu']]]], $chatId);
}

function showRecommendations($chatId, $user) {
    global $telegram, $db, $productImageRepo;
    try {
        $d=getStateData($chatId);
        // ... (validation) ...
        
        $p=['g'=>$d['gender'],'a'=>$d['age_group']];
        $sz=""; if(isset($d['size'])){$sz="AND pv.size=:s";$p['s']=$d['size'];}
        
        // Increased limit to 30 to find unique models
        $stmt=$db->prepare("SELECT DISTINCT m.id as mid, m.name as mn, b.name as bn, pv.base_selling_price, pv.sku FROM product_variants pv JOIN products p ON pv.product_id=p.id JOIN models m ON p.model_id=m.id JOIN brands b ON p.brand_id=b.id JOIN inventory i ON i.sku=pv.sku WHERE pv.gender=:g AND pv.age_group=:a $sz AND i.quantity>0 ORDER BY pv.sku DESC LIMIT 30");
        $stmt->execute($p); 
        $allProds=$stmt->fetchAll(PDO::FETCH_ASSOC);

        $uniqueModels = [];
        $displayedCount = 0;

        if(!$allProds){ 
            $telegram->sendMessage("❌ پیشنهادی یافت نشد.", $chatId); 
        } else {
            $telegram->sendMessage("💡 ** $name عزیز 5 تا از پیشنهادات ما به شما به شرح زیر است ، برای دیدن رنگ های مدل روی لینک خرید بزنید  (برای دیدن مدل ها و رنگ های بیشتر کافیست به سایت مراجعه و تمام مدل های مناسب خود را مشاهده کنید ):**", $chatId, 'Markdown');
            
            foreach($allProds as $pr){
                // Filter Duplicates
                if (in_array($pr['mid'], $uniqueModels)) continue;
                $uniqueModels[] = $pr['mid'];
                
                // Limit to 5
                if ($displayedCount >= 5) break;
                $displayedCount++;

                try {
                    // ... (sending logic) ...
                    $price=number_format($pr['base_selling_price']);
                    $mn = htmlspecialchars($pr['mn']);
                    $bn = htmlspecialchars($pr['bn']);
                    
                    $txt="👟 <b>$mn</b> ($bn)\n💰 $price ت\n✅ موجود\n\n@Vianza_bot";
                    $lnk="https://1dafe.ir/?s=".$pr['sku'];
                    $kb=['inline_keyboard'=>[[['text'=>'🛒 خرید','url'=>$lnk]]]];
                    
                    $img=null; 
                    try{ $img=$productImageRepo->getFirstImage($pr['sku']); }catch(Exception $e){}
                    
                    if($img && !empty($img)) {
                        $res = $telegram->sendPhoto($img, $txt, $chatId, 'HTML', $kb);
                        if(!$res['success']) throw new Exception($res['error'] ?? 'Photo failed');
                    } else {
                        throw new Exception("No image");
                    }
                } catch (Exception $e) {
                    $telegram->sendMessageWithKeyboard($txt, $kb, $chatId, 'HTML');
                }
            }
        }
        resetUserState($chatId);
        
        // Silent Reply Keyboard Refresh
        $replyKeyboard = ['keyboard' => [[['text' => '🏠 منوی اصلی']]], 'resize_keyboard' => true];
        $telegram->sendMessageWithKeyboard("👇", $replyKeyboard, $chatId);
        
        // Show Main Menu as Inline
        showMainMenu($chatId, $user['first_name']??'', $user['user_type']);
        
    } catch (Exception $e) {
        sendErrorToTelegram($e->getMessage(), "showRecommendations");
        error_log("Error in showRecommendations: " . $e->getMessage());
        $telegram->sendMessage("❌ خطا در دریافت پیشنهادات. لطفاً دوباره تلاش کنید.", $chatId);
    }
}

function sendErrorToTelegram($error, $context = '') {
    $debugChatId = defined('TELEGRAM_CHAT_ID') ? TELEGRAM_CHAT_ID : '80855048';
    try {
        global $telegram;
        $msg = "🐛 **Error**\n$error\n$context";
        $telegram->sendMessage($msg, $debugChatId);
    } catch (Exception $e) {}
}

// Helpers
function getUser($id){global $db;$stmt=$db->prepare("SELECT * FROM telegram_users WHERE chat_id=:id");$stmt->execute(['id'=>$id]);return $stmt->fetch(PDO::FETCH_ASSOC);}
function createUser($id,$fn,$un){global $db;$db->prepare("INSERT INTO telegram_users (chat_id,first_name,username) VALUES (:c,:f,:u)")->execute(['c'=>$id,'f'=>$fn,'u'=>$un]);return getUser($id);}
function updateUserState($id,$st){global $db;$db->prepare("UPDATE telegram_users SET current_state=:s WHERE chat_id=:i")->execute(['s'=>$st,'i'=>$id]);}
function resetUserState($id){global $db;$db->prepare("UPDATE telegram_users SET current_state='start',state_data=NULL WHERE chat_id=:i")->execute(['i'=>$id]);}
function saveStateData($id,$data){global $db;$cur=getStateData($id);$db->prepare("UPDATE telegram_users SET state_data=:d WHERE chat_id=:i")->execute(['d'=>json_encode(array_merge($cur,$data)),'i'=>$id]);}
function getStateData($id){global $db;$u=getUser($id);return json_decode($u['state_data']??'[]',true)??[];}

function showGenderSelection($chatId) {
    global $telegram;
    try {
        $buttons = [
            [['text' => '👨 آقایان', 'callback_data' => 'gender_male']],
            [['text' => '👩 بانوان', 'callback_data' => 'gender_female']],
            [['text' => '🏃 اسپورت (بدون جنسیت)', 'callback_data' => 'gender_sport']],
            [['text' => '🏠 بازگشت', 'callback_data' => 'main_menu']]
        ];
        $telegram->sendMessageWithKeyboard("👤 جنسیت را انتخاب کنید:", ['inline_keyboard' => $buttons], $chatId);
    } catch (Exception $e) {
        sendErrorToTelegram($e->getMessage(), "showGenderSelection");
        error_log("Error in showGenderSelection: " . $e->getMessage());
        $telegram->sendMessage("❌ خطا در نمایش گزینه‌ها. لطفاً دوباره تلاش کنید.", $chatId);
    }
}

function showAgeSelection($chatId) {
    global $telegram;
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
        $telegram->sendMessageWithKeyboard($text, ['inline_keyboard' => $buttons], $chatId, 'Markdown');
    } catch (Exception $e) {
        sendErrorToTelegram($e->getMessage(), "showAgeSelection");
        error_log("Error in showAgeSelection: " . $e->getMessage());
        $telegram->sendMessage("❌ خطا در نمایش گزینه‌ها. لطفاً دوباره تلاش کنید.", $chatId);
    }
}
?>