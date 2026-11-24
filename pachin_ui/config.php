<?php
// pachin_ui/config.php
// پیکربندی پویای سیستم پاچین UI با پشتیبانی کامل از لوکال، دامین و HTTPS/HTTP

// تشخیص خودکار پروتکل (http یا https) با پشتیبانی از پروکسی و CDN ابرآروان
$is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['SERVER_PORT'] ?? 80) == 443)
    || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
    || (!empty($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower($_SERVER['HTTP_X_FORWARDED_SSL']) === 'on');

$protocol = $is_https ? "https" : "http";

// تشخیص خودکار دامنه/هاست
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';

// تشخیص پورتهای خاص
$port = (($_SERVER['SERVER_PORT'] ?? 80) == 8080) ? ":8080" : "";

// مسیر API برای مرورگر کاربر (JavaScript / fetch)
// از مسیر نسبی استفاده می‌کنیم تا fetch همیشه به همان سروری که صفحه را سرو کرده برود.
// این روش Bulletproof است: کاربر لوکال، اینترنتی، با VPN یا بدون VPN، با DoH یا بدون آن
// همه به سرور درستی متصل می‌شوند چون مرورگر DNS جدید نمی‌زند.
if (!defined('API_BASE_URL')) {
    define('API_BASE_URL', '/central_api/api');
}

// برای درخواست‌های داخلی سرور به سرور (cURL) از لوکال‌بک پورت 80 استفاده می‌کنیم تا بدون وابستگی به CDN یا خطای SSL خودامضا، سریع و مطمئن اجرا شود
if (!defined('INTERNAL_API_BASE')) {
    define('INTERNAL_API_BASE', 'http://127.0.0.1' . $port . '/central_api/api');
}

if (!defined('UI_API_KEY')) {
    define('UI_API_KEY', 'P@ch!n_U!_S3cr3t_K$y_2024');
}

// --- Authentication Users ---
$GLOBALS['users'] = [];

// --- SnappShop Integration Settings ---
if (!defined('SNAPPSHOP_API_BASE')) {
    define('SNAPPSHOP_API_BASE', 'https://apix.snappshop.ir/vendors/v1');
}
if (!defined('SNAPPSHOP_DEFAULT_SELLER_CODE')) {
    define('SNAPPSHOP_DEFAULT_SELLER_CODE', 'DoG2mo');
}

/**
 * ساختار کامل و ارتقایافته تنظیمات اسنپ‌شاپ (پشتیبانی از چندین پنل فروشگاهی)
 */
function get_snapp_full_config() {
    $configFile = __DIR__ . '/snapp_config.json';
    $defaultPanelId = 'panel_default';
    $defaultSellerCode = defined('SNAPPSHOP_DEFAULT_SELLER_CODE') ? SNAPPSHOP_DEFAULT_SELLER_CODE : 'DoG2mo';

    $structure = [
        'active_panel' => $defaultPanelId,
        'panels' => [
            $defaultPanelId => [
                'id' => $defaultPanelId,
                'seller_code' => $defaultSellerCode,
                'panel_label' => 'پنل اسنپ‌شاپ اصلی',
                'token' => '',
                'token_updated_at' => null,
                'token_expires_at' => null
            ]
        ]
    ];

    if (file_exists($configFile)) {
        $content = @file_get_contents($configFile);
        if ($content) {
            $saved = json_decode($content, true);
            if (is_array($saved)) {
                // اگر فایل ساختار قدیمی داشت (بدون کلید panels)، آن را به صورت خودکار به ساختار چندپنلی ارتقا می‌دهیم
                if (!isset($saved['panels'])) {
                    $structure['panels'][$defaultPanelId] = array_merge($structure['panels'][$defaultPanelId], $saved);
                    $structure['panels'][$defaultPanelId]['id'] = $defaultPanelId;
                    if (empty($structure['panels'][$defaultPanelId]['panel_label'])) {
                        $structure['panels'][$defaultPanelId]['panel_label'] = 'پنل اسنپ‌شاپ اصلی';
                    }
                } else {
                    $structure['active_panel'] = $saved['active_panel'] ?? $defaultPanelId;
                    $structure['panels'] = $saved['panels'] ?? [];
                    if (empty($structure['panels'])) {
                        $structure['panels'][$defaultPanelId] = [
                            'id' => $defaultPanelId,
                            'seller_code' => $defaultSellerCode,
                            'panel_label' => 'پنل اسنپ‌شاپ اصلی',
                            'token' => '',
                            'token_updated_at' => null,
                            'token_expires_at' => null
                        ];
                    }
                }
            }
        }
    }

    return $structure;
}

/**
 * دریافت تنظیمات پنل فعال اسنپ‌شاپ (یا پنل با شناسه مشخص)
 */
function get_snapp_config($panelId = null) {
    $full = get_snapp_full_config();
    $targetId = $panelId ?: ($full['active_panel'] ?? array_key_first($full['panels']));

    if (isset($full['panels'][$targetId])) {
        return $full['panels'][$targetId];
    }

    // بازگشت اولین پنل موجود در صورت عدم تطابق
    if (!empty($full['panels'])) {
        return reset($full['panels']);
    }

    return [
        'id' => 'panel_default',
        'seller_code' => defined('SNAPPSHOP_DEFAULT_SELLER_CODE') ? SNAPPSHOP_DEFAULT_SELLER_CODE : 'DoG2mo',
        'panel_label' => 'پنل اسنپ‌شاپ اصلی',
        'token' => '',
        'token_updated_at' => null,
        'token_expires_at' => null
    ];
}

/**
 * ذخیره تنظیمات پنل فعال اسنپ‌شاپ
 */
function save_snapp_config($data, $panelId = null) {
    $configFile = __DIR__ . '/snapp_config.json';
    $full = get_snapp_full_config();
    $targetId = $panelId ?: ($full['active_panel'] ?? array_key_first($full['panels']));

    if (!isset($full['panels'][$targetId])) {
        $full['panels'][$targetId] = [
            'id' => $targetId,
            'seller_code' => $data['seller_code'] ?? 'DoG2mo',
            'panel_label' => $data['panel_label'] ?? 'پنل اسنپ‌شاپ',
            'token' => '',
            'token_updated_at' => null,
            'token_expires_at' => null
        ];
    }

    $full['panels'][$targetId] = array_merge($full['panels'][$targetId], $data);
    $full['panels'][$targetId]['id'] = $targetId;

    return file_put_contents($configFile, json_encode($full, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

/**
 * ذخیره کامل کل پنل‌ها
 */
function save_snapp_full_config($fullData) {
    $configFile = __DIR__ . '/snapp_config.json';
    return file_put_contents($configFile, json_encode($fullData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

/**
 * اتصال پایگاه داده برای بانک اطلاعات مشتریان اسنپ و سامانه CRM پاچین
 */
function get_snapp_db() {
    static $pdo = null;
    if ($pdo === null) {
        $dbHost = defined('DB_HOST') ? DB_HOST : 'localhost';
        $dbName = defined('DB_NAME') ? DB_NAME : 'dafeir_server';
        $dbUser = defined('DB_USER') ? DB_USER : 'root';
        $dbPass = defined('DB_PASS') ? DB_PASS : '';
        
        $pdo = new PDO("mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4", $dbUser, $dbPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]);
    }
    return $pdo;
}