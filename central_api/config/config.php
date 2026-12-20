<?php
// --- Configuration File for Database Credentials ---
// This file should be included in any script that needs database access.
// IMPORTANT: In a real-world scenario, this file should be placed outside of the public web root for security.

// Database credentials
//for Host
//define('DB_HOST', 'localhost'); // Usually 'localhost' for local development
//define('DB_NAME', 'dafeir_server'); // The name of the database you created
//define('DB_USER', 'dafeir_ali'); // Your MySQL username
//define('DB_PASS', ')*FrSpYP9NDN;1F5'); // Your MySQL password
//for xampp on win
// Database credentials
define('DB_HOST', 'localhost'); // Usually 'localhost' for local development
define('DB_NAME', 'dafeir_server'); // The name of the database you created
define('DB_USER', 'root'); // Your MySQL username
define('DB_PASS', ''); // Your MySQL password
// 2. تنظیمات هوشمند آدرس API (بخش مهم برای حل مشکل WWW)
// ---------------------------------------------------------

// الف) تشخیص پروتکل (http یا https)
$protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? "https" : "http";

// ب) تشخیص نام هاست (مثلاً example.com یا www.example.com)
$host = $_SERVER['HTTP_HOST'] ?? '1dafe.ir';

// Optional untracked/local overrides for secrets and environment-specific settings.
$localConfigFile = __DIR__ . '/config.local.php';
if (file_exists($localConfigFile)) {
    require_once $localConfigFile;
}
// --- AI Provider Configuration ---
/*
 * AI_PROVIDER:
 *   atria  -> direct Atria API call from Pachin backend
 *   gemini -> existing Gemini / Relay path
 *
 * Atria credentials should be supplied through the server environment
 * when possible (ATRIA_API_KEY). Do not put the key in JavaScript/frontend code.
 */
if (!defined('AI_PROVIDER')) {
    define('AI_PROVIDER', getenv('AI_PROVIDER') ?: 'atria');
}
if (!defined('ATRIA_API_KEY')) {
    define('ATRIA_API_KEY', getenv('ATRIA_API_KEY') ?: '');
}
if (!defined('ATRIA_API_URL')) {
    define('ATRIA_API_URL', 'https://api.atria-asi.ai/v1/chat/completions');
}
if (!defined('ATRIA_MODEL')) {
    define('ATRIA_MODEL', getenv('ATRIA_MODEL') ?: 'Atria-Dawn-Preview');
}

// --- WooCommerce API Credentials ---
// IMPORTANT: Please replace these placeholder values with your actual WooCommerce API credentials.
define('WOOCOMMERCE_API_URL', 'http://1dafe.ir'); // e.g., https://example.com
define('WOOCOMMERCE_CONSUMER_KEY', 'ck_2fa9cba4095e7a824022cfe2a69b328cf9a582ee');
define('WOOCOMMERCE_CONSUMER_SECRET', 'cs_03bbb9ded73798e750a76e1040ba420bbcb64931');

define('WOOCOMMERCE_WEBHOOK_SECRET', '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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');
define('LOCAL_AGENT_API_KEY', 'Ag_3@!_K$y_L0c@l_@g3nt_2024'); // API Key for Local Agent
define('GOOGLE_SHEET_IMPORTER_API_KEY', 'GS_Imp0rt3r_@pi_K$y_2024!'); // API Key for Google Sheet Importer
if (!defined('UI_API_KEY')) {
   define('UI_API_KEY', 'P@ch!n_U!_S3cr3t_K$y_2024'); // API Key for Pachin UI
}
define('WORDPRESS_PLUGIN_SECRET', 'AIzaSyB6Kj9gU165WY7myU5BxA7tbr-kVOQa1-AAIzaSyCuZR1q6N7_myI1he6sJw0uNjg3T_mNKnk'); //برای ووکامرس 
//define('GEMINI_API_KEY', 'AIzaSyCuZR1q6N7_myI1he6sJw0uNjg3T_mNKnk'); // Gemini API Key for AI Descriptions pachin
define('GEMINI_API_KEY', 'AIzaSyB6Kj9gU165WY7myU5BxA7tbr-kVOQa1-A'); // Gemini API Key for AI Descriptions iran
// --- Telegram Notification Configuration ---
// آدرس فایل telegram_relay.php که در هاست خارج آپلود کرده‌اید
define('TELEGRAM_RELAY_URL', 'http://gem.1dafe.ir/telegram_relay.php'); 

// رمزی که در فایل telegram_relay.php تعریف می‌کنید (می‌تواند همان رمز جمینای باشد)
define('TELEGRAM_RELAY_SECRET', 'Chang3_Th!s_T0_A_S3cur3_P@ssw0rd');

// توکن ربات تلگرام (از BotFather دریافت کنید)
define('TELEGRAM_BOT_TOKEN', '8287255384:AAGGPZg63vZ_9xIKY2ud7oOXHWtVUpIBIEs');

// شناسه عددی چت یا کانال برای ارسال اعلان‌ها (مثلاً: 123456789 یا @ChannelName)
define('TELEGRAM_CHAT_ID', '80855048');


// --- Gemini Relay Configuration (Recommended for Iran Servers) ---
// آدرس فایل gemini_relay.php که در هاست خارج آپلود کرده‌اید
define('GEMINI_RELAY_URL', 'http://gem.1dafe.ir/gemini_relay.php'); // مثال: https://example.com/gemini_relay.php

// رمزی که در فایل gemini_relay.php خط ۱۱ تعریف کرده‌اید
define('GEMINI_RELAY_SECRET', 'Chang3_Th!s_T0_A_S3cur3_P@ssw0rd');

// --- Proxy Configuration (Alternative Method) ---
// If using a remote proxy (e.g. your phone via DDNS), set it here.
// Format: 'IP:PORT' (e.g., 'myhome.ddns.net:9090') or leave empty if not using proxy.
define('PROXY_ADDRESS', '');

// If your proxy requires authentication, set it here.
// Format: 'username:password' or leave empty.
define('PROXY_AUTH', '');

define('LOCAL_API_URL', 'http://localhost:5000'); // Base URL for the local accounting agent API

// Defines the primary and fallback warehouse IDs for a given category ID.
// Used during order processing to determine which warehouse to deduct stock from.
// Format: [Category ID => [Primary Warehouse ID, Fallback Warehouse ID]]
define('CATEGORY_WAREHOUSE_FALLBACK', [
    1 => [2, 1],
]);
// Defines which warehouse IDs should be included when calculating total stock for WooCommerce.
// Only stock from these warehouses will be summed up and sent to the website.
define('ALLOWED_WOO_WAREHOUSES', [2, 3, 1]);

// Safety buffer subtracted from WH2 (Pezhvak) available stock before computing online_atp.
if (!defined('PEZHVAK_SAFETY_BUFFER')) {
    define('PEZHVAK_SAFETY_BUFFER', 0);
}

// --- تنظیمات پیام‌رسان‌های داخلی (بله، روبیکا، ایتا) ---
define('TELEGRAM_BOT_USERNAME', 'Vianza_bot');
define('BALE_BOT_USERNAME', 'Vianza_bot');
define('RUBIKA_BOT_USERNAME', 'Vianzabot');

define('BALE_BOT_TOKEN', '949556547:BSN1oaiQxzUG2XSwVzaToGsIkXwxmd71zlc');
define('BALE_NOTIFICATION_CHAT_ID', '660856629'); //Ali
//"id":5243480508,"type":"group","title":"کانال توصیه های کاری"}
//id":1292569898,"is_bot":false,"first_name":"بهار"
//'660856629' id:admin Ali
//"id":4743868250,"type":"channel","title":"ویانزا - دمپایی و صندل - تک فروشی"
//https://tapi.bale.ai/bot949556547:BSN1oaiQxzUG2XSwVzaToGsIkXwxmd71zlc/getUpdates

define('EITAA_API_TOKEN', '');
define('EITAA_NOTIFICATION_CHAT_ID', '');

define('RUBIKA_BOT_TOKEN', 'BFIDHH0MSKXWEPERVOJFBGPTVHFHANIZSVGJYYNBOZOTISBFEEMVCJRSVPTXGUFU');
define('RUBIKA_NOTIFICATION_CHAT_ID', 'b0pHAl0h9V06934a3486284c8ccaad7c');

// --- تنظیمات چت پشتیبان (Support) برای ارسال سفارشات بدون قیمت ---
define('TELEGRAM_SUPPORT_CHAT_ID', '');
define('BALE_SUPPORT_CHAT_ID', '6049543748');
define('EITAA_SUPPORT_CHAT_ID', '');
define('RUBIKA_SUPPORT_CHAT_ID', '');

// فعال‌سازی حالت دیباگ و گزارش‌گیری فرآیند پیام‌رسان‌ها (جهت فعال بودن true و برای کارکرد عادی بدون مصرف حجم دیسک false قرار دهید)
define('MESSENGER_DEBUG', true);

// --- External Sync Dry-Run Mode (Berelian & WooCommerce Queue) ---
// در سرور اصلی همیشه false بماند. برای محیط لوکال (XAMPP) می‌توانید در config.local.php مقدار true بگذارید.
if (!defined('EXTERNAL_SYNC_DRY_RUN')) {
    define('EXTERNAL_SYNC_DRY_RUN', false);
}