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

// --- SnappShop Integration Settings (Automation API v2.5.0) ---
if (!defined('SNAPPSHOP_API_BASE')) {
    define('SNAPPSHOP_API_BASE', 'https://apix.snappshop.ir/automation/v1');
}
if (!defined('SNAPPSHOP_AUTOMATION_API_BASE')) {
    define('SNAPPSHOP_AUTOMATION_API_BASE', 'https://apix.snappshop.ir/automation/v1');
}
if (!defined('SNAPPSHOP_DEFAULT_SELLER_CODE')) {
    define('SNAPPSHOP_DEFAULT_SELLER_CODE', 'DoG2mo');
}

/**
 * استخراج تنظیمات اتصال دیتابیس وردپرس بدون بوت کردن کامل وردپرس
 */
function get_wsc_wp_db_meta() {
    static $meta = null;
    if ($meta !== null) {
        return $meta;
    }

    $meta = [
        'host'   => defined('DB_HOST') ? DB_HOST : 'localhost',
        'name'   => 'dafeir_siteasli',
        'user'   => defined('DB_USER') ? DB_USER : 'root',
        'pass'   => defined('DB_PASS') ? DB_PASS : '',
        'prefix' => 'wp_',
    ];

    $wpConfigFile = dirname(__DIR__) . '/wp-config.php';
    if (file_exists($wpConfigFile)) {
        $src = @file_get_contents($wpConfigFile);
        if ($src) {
            if (preg_match("/define\s*\(\s*['\"]DB_NAME['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)/", $src, $m)) {
                $meta['name'] = $m[1];
            }
            if (preg_match("/define\s*\(\s*['\"]DB_USER['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)/", $src, $m)) {
                $meta['user'] = $m[1];
            }
            if (preg_match("/define\s*\(\s*['\"]DB_PASSWORD['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)/", $src, $m)) {
                $meta['pass'] = $m[1];
            }
            if (preg_match("/define\s*\(\s*['\"]DB_HOST['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)/", $src, $m)) {
                $meta['host'] = $m[1];
            }
            if (preg_match("/\\\$table_prefix\s*=\s*['\"]([^'\"]+)['\"]\s*;/", $src, $m)) {
                $meta['prefix'] = $m[1];
            }
        }
    }

    return $meta;
}

/**
 * دریافت پنل‌های فعال اسنپ‌شاپ از جدول wp_wsc_vendors افزونه ووکامرس
 *
 * @return array آرایه پنل‌ها با کلید 'wsc_{id}'
 */
function get_wsc_automation_panels() {
    static $cachedPanels = null;
    if ($cachedPanels !== null) {
        return $cachedPanels;
    }

    $cachedPanels = [];
    if (defined('WSC_DISABLE_LOCAL_SQL_SYNC') && WSC_DISABLE_LOCAL_SQL_SYNC) {
        return $cachedPanels;
    }

    // اگر wp-config.php در کنار pachin_ui نباشد (مثلاً انتقال ووکامرس به هاست مجزا)، بدون خطا و سریع صرف‌نظر می‌کنیم
    $wpConfigFile = dirname(__DIR__) . '/wp-config.php';
    if (!file_exists($wpConfigFile)) {
        return $cachedPanels;
    }

    try {
        $wpMeta = get_wsc_wp_db_meta();
        $pdo = new PDO(
            "mysql:host={$wpMeta['host']};dbname={$wpMeta['name']};charset=utf8mb4",
            $wpMeta['user'],
            $wpMeta['pass'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 2,
            ]
        );
        $table = preg_replace('/[^a-zA-Z0-9_]/', '', $wpMeta['prefix'] . 'wsc_vendors');
        $rows = $pdo->query("SELECT id, vendor_code, label, is_primary, is_active, api_user_agent, api_token, updated_at FROM `{$table}` WHERE is_active = 1 AND api_token IS NOT NULL AND TRIM(api_token) != '' ORDER BY is_primary DESC, id ASC")->fetchAll();

        foreach ($rows as $row) {
            $pId = 'wsc_' . intval($row['id']);
            $vendorCode = trim($row['vendor_code'] ?? '');
            $label = trim($row['label'] ?? '');
            $cachedPanels[$pId] = [
                'id'               => $pId,
                'wsc_vendor_id'    => intval($row['id']),
                'seller_code'      => $vendorCode ?: (defined('SNAPPSHOP_DEFAULT_SELLER_CODE') ? SNAPPSHOP_DEFAULT_SELLER_CODE : 'DoG2mo'),
                'panel_label'      => $label ?: $vendorCode,
                'is_primary'       => !empty($row['is_primary']),
                'api_user_agent'   => trim($row['api_user_agent'] ?? ''),
                'token'            => trim($row['api_token'] ?? ''),
                'auth_mode'        => 'automation_api',
                'managed_by'       => 'wsc_vendors',
                'token_updated_at' => $row['updated_at'] ?? null,
                'token_expires_at' => null,
            ];
        }
    } catch (Exception $e) {
        error_log('WSC Automation Panels Read Error: ' . $e->getMessage());
    }

    return $cachedPanels;
}

/**
 * خواندن پنل‌های ذخیره‌شده محلی از snapp_config.json (فقط پنل‌های Automation API)
 */
function get_local_snapp_json_data() {
    $configFile = __DIR__ . '/snapp_config.json';
    if (!file_exists($configFile)) {
        return ['active_panel' => '', 'panels' => [], 'raw_panels' => []];
    }

    $saved = json_decode(@file_get_contents($configFile), true);
    if (!is_array($saved)) {
        return ['active_panel' => '', 'panels' => [], 'raw_panels' => []];
    }

    $activePanel = trim((string)($saved['active_panel'] ?? ''));
    $rawPanels = is_array($saved['panels'] ?? null) ? $saved['panels'] : [];
    $apiPanels = [];
    foreach ($rawPanels as $pId => $pCfg) {
        if (is_array($pCfg) && ($pCfg['auth_mode'] ?? '') === 'automation_api') {
            $pCfg['id'] = $pId;
            $apiPanels[$pId] = $pCfg;
        }
    }

    return [
        'active_panel' => $activePanel,
        'panels'       => $apiPanels,
        'raw_panels'   => $rawPanels,
    ];
}

/**
 * ذخیره پنل‌های Automation API و پنل فعال در snapp_config.json (مستقل از دیتابیس وردپرس)
 */
function save_snapp_json_data(array $panels, $activePanel = null) {
    $configFile = __DIR__ . '/snapp_config.json';
    $cleanPanels = [];
    foreach ($panels as $pId => $pCfg) {
        if (!is_array($pCfg)) continue;
        $cleanPanels[$pId] = [
            'id'               => $pId,
            'seller_code'      => trim($pCfg['seller_code'] ?? 'DoG2mo'),
            'panel_label'      => trim($pCfg['panel_label'] ?? 'پنل اسنپ‌شاپ'),
            'api_user_agent'   => trim($pCfg['api_user_agent'] ?? ''),
            'token'            => trim($pCfg['token'] ?? ''),
            'auth_mode'        => 'automation_api',
            'managed_by'       => $pCfg['managed_by'] ?? 'local_json',
            'token_updated_at' => $pCfg['token_updated_at'] ?? date('Y-m-d H:i:s'),
            'token_expires_at' => null,
        ];
    }

    if ($activePanel === null || !isset($cleanPanels[$activePanel])) {
        $activePanel = !empty($cleanPanels) ? array_key_first($cleanPanels) : '';
    }

    return @file_put_contents($configFile, json_encode([
        'active_panel' => $activePanel,
        'panels'       => $cleanPanels,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

/**
 * ساختار کامل و هیبریدی تنظیمات اسنپ‌شاپ:
 * ۱) اگر دیتابیس ووکامرس در دسترس باشد، پنل‌های wp_wsc_vendors خوانده و در snapp_config.json کش می‌شوند.
 * ۲) اگر ووکامرس روی هاست دیگری باشد و دسترسی SQL نباشد، از پنل‌های ذخیره‌شده/دستی در snapp_config.json استفاده می‌کند.
 */
function get_snapp_full_config() {
    $localData = get_local_snapp_json_data();
    $savedActivePanel = $localData['active_panel'];
    $localPanels = $localData['panels'];

    $wscPanels = get_wsc_automation_panels();

    if (!empty($wscPanels)) {
        // ترکیب پنل‌های همگام از SQL ووکامرس + پنل‌های دستی ثبت‌شده در فایل محلی
        $merged = $wscPanels;
        foreach ($localPanels as $pId => $pCfg) {
            if (!isset($merged[$pId]) && strpos((string)$pId, 'wsc_') !== 0) {
                $pCfg['managed_by'] = 'local_json';
                $merged[$pId] = $pCfg;
            }
        }

        $activePanel = isset($merged[$savedActivePanel]) ? $savedActivePanel : array_key_first($merged);

        // همگام‌سازی خودکار کش JSON فقط در صورت تغییر واقعی اطلاعات پنل‌ها یا وجود فایل قدیمی
        $needsSync = ($savedActivePanel !== $activePanel || count($localData['raw_panels']) !== count($merged));
        if (!$needsSync) {
            foreach ($merged as $pId => $pCfg) {
                $loc = $localPanels[$pId] ?? null;
                if (!$loc
                    || ($loc['seller_code'] ?? '') !== ($pCfg['seller_code'] ?? '')
                    || ($loc['panel_label'] ?? '') !== ($pCfg['panel_label'] ?? '')
                    || ($loc['api_user_agent'] ?? '') !== ($pCfg['api_user_agent'] ?? '')
                    || ($loc['token'] ?? '') !== ($pCfg['token'] ?? '')) {
                    $needsSync = true;
                    break;
                }
            }
        }
        if ($needsSync) {
            save_snapp_json_data($merged, $activePanel);
        }

        return [
            'active_panel' => $activePanel,
            'panels'       => $merged,
            'source'       => 'wsc_vendors_cached',
        ];
    }

    // حالت مستقل بدون دسترسی SQL به ووکامرس
    if (!empty($localPanels)) {
        foreach ($localPanels as &$lp) {
            $lp['managed_by'] = 'local_json';
        }
        unset($lp);
        $activePanel = isset($localPanels[$savedActivePanel]) ? $savedActivePanel : array_key_first($localPanels);
        return [
            'active_panel' => $activePanel,
            'panels'       => $localPanels,
            'source'       => 'standalone_json',
        ];
    }

    $defaultPanelId = 'panel_default';
    $defaultSellerCode = defined('SNAPPSHOP_DEFAULT_SELLER_CODE') ? SNAPPSHOP_DEFAULT_SELLER_CODE : 'DoG2mo';
    return [
        'active_panel' => $defaultPanelId,
        'panels' => [
            $defaultPanelId => [
                'id'               => $defaultPanelId,
                'seller_code'      => $defaultSellerCode,
                'panel_label'      => 'پنل اسنپ‌شاپ اصلی',
                'api_user_agent'   => '',
                'token'            => '',
                'auth_mode'        => 'automation_api',
                'managed_by'       => 'local_json',
                'token_updated_at' => null,
                'token_expires_at' => null,
            ]
        ],
        'source' => 'standalone_json',
    ];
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

if (!function_exists('pachin_extract_client_ip')) {
    /**
     * Extract real browser IP safely without trusting arbitrary client headers unless REMOTE_ADDR is trusted.
     */
    function pachin_extract_client_ip() {
        $rbacFile = dirname(__DIR__) . '/central_api/includes/RbacContext.php';
        if (file_exists($rbacFile)) {
            require_once $rbacFile;
            if (class_exists('RbacContext')) {
                return RbacContext::extractRealClientIp();
            }
        }
        return $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    }
}
