<?php
session_start();
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
require_once 'api_client.php';
require_once __DIR__ . '/permissions_config.php';

if (!function_exists('gregorian_to_jalali')) {
    function gregorian_to_jalali($gy, $gm, $gd, $mod = '') {
        $g_d_m = array(0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334);
        if ($gy > 1600) {
            $jy = 979;
            $gy -= 1600;
        } else {
            $jy = 0;
            $gy -= 621;
        }
        $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
        $days = (365 * $gy) + ((int)(($gy2 + 3) / 4)) - ((int)(($gy2 + 99) / 100)) + ((int)(($gy2 + 399) / 400)) - 80 + $gd + $g_d_m[$gm - 1];
        $jy += 33 * ((int)($days / 12053));
        $days %= 12053;
        $jy += 4 * ((int)($days / 1461));
        $days %= 1461;
        if ($days > 365) {
            $jy += (int)(($days - 1) / 365);
            $days = ($days - 1) % 365;
        }
        $jm = ($days < 186) ? 1 + (int)($days / 31) : 7 + (int)(($days - 186) / 30);
        $jd = 1 + (($days < 186) ? ($days % 31) : (($days - 186) % 30));
        return ($mod == '') ? array($jy, $jm, $jd) : $jy . $mod . $jm . $mod . $jd;
    }
}

if (!function_exists('format_jalali_datetime')) {
    function format_jalali_datetime($mysql_datetime) {
        if (empty($mysql_datetime) || $mysql_datetime === '0000-00-00 00:00:00' || $mysql_datetime === '0000-00-00') {
            return 'نامعتبر';
        }
        
        $timestamp = strtotime($mysql_datetime);
        if ($timestamp === false) return 'نامعتبر';

        $g_y = date('Y', $timestamp);
        $g_m = date('n', $timestamp);
        $g_d = date('j', $timestamp);
        $time = date('H:i', $timestamp);

        list($j_y, $j_m, $j_d) = gregorian_to_jalali($g_y, $g_m, $g_d);
        
        // Add leading zeros
        $j_m = str_pad($j_m, 2, '0', STR_PAD_LEFT);
        $j_d = str_pad($j_d, 2, '0', STR_PAD_LEFT);

        return "$j_y/$j_m/$j_d $time";
    }
}

// Check if user is logged in and enforce real-time session + IP/work-hours/trusted-device policy
$current_page = basename($_SERVER['PHP_SELF']);
$pachin_preview_roles = [];
if ($current_page !== 'login.php') {
    if (!isset($_SESSION['user_logged_in']) || empty($_SESSION['api_session_token'])) {
        session_unset();
        session_destroy();
        header('Location: login.php');
        exit();
    }

    try {
        $verifyRes = api_post('/users.php', [
            'action' => 'verify_session',
            'token' => $_SESSION['api_session_token'],
            'preview_role_id' => $_SESSION['preview_role_id'] ?? null,
        ]);
        if (empty($verifyRes['valid']) || empty($verifyRes['user'])) {
            throw new Exception($verifyRes['error'] ?? 'نشست کاربری نامعتبر است.', 401);
        }
        $vUser = $verifyRes['user'];
        $_SESSION['user_id'] = (int) $vUser['id'];
        $_SESSION['username'] = $vUser['username'];
        $_SESSION['full_name'] = $vUser['full_name'];
        $_SESSION['actual_user_role'] = $vUser['actual_role'] ?? $vUser['role'];
        $_SESSION['user_role'] = $vUser['role'];
        $_SESSION['user_role_id'] = $vUser['role_id'] ?? null;
        $_SESSION['effective_role_name'] = $vUser['role_name'] ?? '';
        $_SESSION['is_preview_mode'] = !empty($verifyRes['is_preview_mode']);
        $_SESSION['preview_role_id'] = $verifyRes['preview_role_id'] ?? null;
        $_SESSION['user_permissions'] = is_array($vUser['permissions'] ?? null) ? $vUser['permissions'] : [];
        $_SESSION['user_field_permissions'] = is_array($vUser['field_permissions'] ?? null) ? $vUser['field_permissions'] : [];
        $_SESSION['user_allowed_location_codes'] = is_array($vUser['allowed_location_codes'] ?? null) ? $vUser['allowed_location_codes'] : null;

        $cats = $vUser['allowed_categories'] ?? [];
        if (is_string($cats)) {
            $cats = json_decode($cats, true);
        }
        $_SESSION['user_allowed_categories'] = is_array($cats) ? $cats : [];

        if (($_SESSION['actual_user_role'] ?? '') === 'admin') {
            try {
                $savedPreview = $_SESSION['preview_role_id'] ?? null;
                unset($_SESSION['preview_role_id']);
                $pachin_preview_roles = api_get('/roles.php') ?: [];
                if ($savedPreview) {
                    $_SESSION['preview_role_id'] = $savedPreview;
                }
            } catch (Exception $ignoreRoles) {
                $pachin_preview_roles = [];
            }
        }
    } catch (Exception $e) {
        $code = (int) $e->getCode();
        if (in_array($code, [401, 403], true)) {
            $msg = $e->getMessage();
            session_unset();
            session_destroy();
            header('Location: login.php?policy_msg=' . urlencode($msg));
            exit();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    
    <!-- PWA Settings -->
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#4F46E5" id="pachinThemeColorMeta">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="assets/icon-192.png">
    
    <title>پنل مدیریت پاچین</title>
    
    <!-- Fonts & Icons (Local) -->
    <link href="assets/css/vazir.css" rel="stylesheet" type="text/css" />
    <link href="assets/css/bootstrap-icons.min.css" rel="stylesheet">
    
    <!-- Local Assets -->
    <link href="assets/css/bootstrap.rtl.min.css" rel="stylesheet">
    
    <!-- Animate.css -->
    <link rel="stylesheet" href="assets/css/animate.min.css"/>


    <script>
        (function () {
            try {
                if (localStorage.getItem('darkMode') === 'true') {
                    document.documentElement.setAttribute('data-bs-theme', 'dark');
                } else {
                    document.documentElement.setAttribute('data-bs-theme', 'light');
                }
            } catch (e) {}
        })();
    </script>

    <style>
        /* ---------- CSS Variables for Light/Dark Theme ---------- */
        :root {
            --bg-body: #f0f2f5;
            --bg-surface: rgba(255, 255, 255, 0.95);
            --text-primary: #1e293b;
            --text-secondary: #475569;
            --border-light: rgba(0,0,0,0.05);
            --nav-bg: rgba(255, 255, 255, 0.85);
            --sidebar-bg: #212529;
            --sidebar-text: #ced4da;
            --card-shadow: 0 10px 20px rgba(0,0,0,0.05);
            --gradient-start: #667eea;
            --gradient-end: #764ba2;
            --scrollbar-track: #e2e8f0;
            --scrollbar-thumb: #94a3b8;
            --scrollbar-thumb-hover: #64748b;
        }
        body.dark {
            --bg-body: #121212;
            --bg-surface: rgba(30, 30, 35, 0.95);
            --text-primary: #e2e8f0;
            --text-secondary: #94a3b8;
            --border-light: rgba(255,255,255,0.05);
            --nav-bg: rgba(20, 20, 25, 0.85);
            --sidebar-bg: #1a1c23;
            --sidebar-text: #a0aec0;
            --card-shadow: 0 10px 20px rgba(0,0,0,0.3);
            --scrollbar-track: #2d3748;
            --scrollbar-thumb: #4a5568;
            --scrollbar-thumb-hover: #718096;
        }
        
        /* --- Global Reset & Transitions --- */
        * {
            transition: background-color 0.2s ease, color 0.2s ease, border-color 0.2s ease, box-shadow 0.2s ease;
        }
        
        body {
            background-color: var(--bg-body);
            font-family: 'Vazirmatn', sans-serif;
            padding-top: 70px;
            padding-bottom: 80px;
            overflow-x: hidden;
            color: var(--text-primary);
        }
        
        /* --- Modern Glassmorphism Top Navbar --- */
        .glass-navbar {
            position: fixed;
            top: 0;
            right: 0;
            left: 0;
            z-index: 1030;
            background: var(--nav-bg);
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            border-bottom: 1px solid rgba(255,255,255,0.2);
            box-shadow: 0 4px 20px rgba(0,0,0,0.05);
            padding: 0.5rem 1rem;
        }
        
        .navbar-search {
            background: rgba(255,255,255,0.15);
            border-radius: 40px;
            border: none;
            padding: 0.5rem 1rem;
            color: var(--text-primary);
            width: 240px;
            transition: all 0.3s;
        }
        .navbar-search:focus {
            width: 280px;
            background: rgba(255,255,255,0.25);
            outline: none;
            box-shadow: 0 0 0 3px rgba(102,126,234,0.3);
        }
        .navbar-search::placeholder {
            color: var(--text-secondary);
            opacity: 0.7;
        }
        .dark .navbar-search {
            background: rgba(0,0,0,0.3);
            color: #fff;
        }
        
        .avatar-btn {
            background: linear-gradient(135deg, var(--gradient-start), var(--gradient-end));
            width: 40px;
            height: 40px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: bold;
            cursor: pointer;
            transition: transform 0.2s;
        }
        .avatar-btn:hover {
            transform: scale(1.05);
        }
        
        .notification-badge {
            position: relative;
            display: inline-block;
        }
        .badge-dot {
            position: absolute;
            top: -5px;
            right: -5px;
            background: #ff416c;
            width: 12px;
            height: 12px;
            border-radius: 50%;
            border: 2px solid white;
        }
        
        /* Custom Dropdown (Pure CSS + minimal JS) */
        .custom-dropdown {
            position: relative;
        }
        .dropdown-menu-custom {
            position: absolute;
            top: 110%;
            left: 0;
            background: var(--bg-surface);
            backdrop-filter: blur(12px);
            border-radius: 16px;
            padding: 0.5rem 0;
            min-width: 180px;
            box-shadow: 0 15px 35px rgba(0,0,0,0.2);
            border: 1px solid var(--border-light);
            opacity: 0;
            visibility: hidden;
            transform: translateY(-10px);
            transition: all 0.2s ease;
            z-index: 1050;
            animation: slideDown 0.3s ease;
            transform-origin: top;
        }
        @keyframes slideDown {
            from {
                opacity: 0;
                transform: translateY(-10px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
        .custom-dropdown.show .dropdown-menu-custom {
            opacity: 1;
            visibility: visible;
            transform: translateY(0);
        }
        .dropdown-menu-custom a {
            display: block;
            padding: 0.5rem 1rem;
            color: var(--text-primary);
            text-decoration: none;
            transition: background 0.2s;
        }
        .dropdown-menu-custom a:hover {
            background: rgba(102,126,234,0.1);
        }
        
        /* --- Collapsible Sidebar (Desktop) --- */
        .sidebar-container {
            width: 260px;
            position: fixed;
            top: 70px;
            right: 0;
            padding-left: 4px;
            height: calc(100vh - 70px);
            background: var(--sidebar-bg);
            box-shadow: -5px 0 20px rgba(0,0,0,0.1);
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            z-index: 1020;
            overflow: hidden; /* Fix for outer double scrollbar */
        }
        
        .sidebar-container.collapsed {
            width: 80px;
        }
        .sidebar-container.collapsed .nav-link span:not(.icon-only),
        .sidebar-container.collapsed .sidebar-header-text,
        .sidebar-container.collapsed .nav-link i.bi-chevron-down,
        .sidebar-container.collapsed .nav-link .menu-text {
            display: none;
        }
        .sidebar-container.collapsed .nav-link {
            justify-content: center;
            padding: 0.75rem;
        }
        .sidebar-container.collapsed .nav-link i {
            font-size: 1.5rem;
            margin: 0;
        }
        .sidebar-container.collapsed .collapse {
            display: none !important; /* Hide submenus completely in collapsed mode */
        }
        
        .content-container {
            margin-right: 260px;
            transition: margin-right 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            padding: 20px;
            margin-top: 0;
        }
        .sidebar-container.collapsed ~ .content-container {
            margin-right: 80px;
        }
        
        /* Sidebar Items Styling */
        .sidebar .nav-link {
            border-radius: 12px;
            margin: 3px 10px; /* Reduced vertical margin to save space */
            color: var(--sidebar-text);
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 8px 12px; /* Slightly more compact padding */
            transition: all 0.25s ease;
            position: relative;
            font-size: 0.88rem; /* Sharp, modern font size */
            font-weight: 500;
        }
        .sidebar .nav-link i {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            font-size: 1.1rem;
            transition: transform 0.25s ease;
        }
        .sidebar .nav-link:hover {
            transform: translateX(-4px); /* Sleek translate effect */
            background: rgba(255, 255, 255, 0.05);
            color: #fff;
        }
        .sidebar .nav-link.active {
            background: linear-gradient(135deg, var(--gradient-start), var(--gradient-end));
            border-right: 4px solid var(--gradient-end);
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
            color: #fff;
        }
        .sidebar .nav-link.active i {
            color: #fff;
            -webkit-text-fill-color: initial;
            background: none;
        }
        
        /* Chevron rotate on expand */
        .sidebar .nav-link[data-bs-toggle="collapse"] i.bi-chevron-down {
            transition: transform 0.2s ease;
        }
        .sidebar .nav-link[data-bs-toggle="collapse"]:not(.collapsed) i.bi-chevron-down {
            transform: rotate(180deg);
        }
        
        /* Premium Tree Nested Submenu Styling */
        .sidebar .collapse .nav-link {
            margin: 2px 10px 2px 20px; /* Extra margin on the right/left to indent */
            padding: 6px 12px;
            font-size: 0.82rem;
            color: rgba(255, 255, 255, 0.6);
            background: transparent;
            border-radius: 8px;
            box-shadow: none;
            border: none;
        }
        .sidebar .collapse .nav-link i {
            background: none;
            -webkit-text-fill-color: initial;
            color: rgba(255, 255, 255, 0.4);
            font-size: 0.4rem; /* Tiny visual bullet */
            transition: color 0.2s;
        }
        .sidebar .collapse .nav-link:hover {
            color: #fff;
            background: rgba(255, 255, 255, 0.05);
            transform: translateX(-3px);
        }
        .sidebar .collapse .nav-link:hover i {
            color: #a78bfa;
        }
        .sidebar .collapse .nav-link.active {
            color: #fff;
            background: rgba(102, 126, 234, 0.15);
            font-weight: 600;
        }
        .sidebar .collapse .nav-link.active i {
            color: #a78bfa;
        }
        
        /* --- Cards & Other Existing Enhancements --- */
        .card {
            border: none;
            border-radius: 20px;
            box-shadow: var(--card-shadow);
            transition: transform 0.3s, box-shadow 0.3s;
            background: var(--bg-surface);
            backdrop-filter: blur(10px);
            margin-bottom: 20px;
        }
        .card:hover {
            transform: translateY(-5px);
            box-shadow: 0 20px 35px rgba(0,0,0,0.1);
        }
        
        /* Buttons Modern */
        .btn-primary {
            background: linear-gradient(135deg, var(--gradient-start), var(--gradient-end));
            border: none;
            box-shadow: 0 4px 15px rgba(118, 75, 162, 0.4);
            border-radius: 12px;
        }
        
        /* Dark Mode Toggle Switch */
        .theme-switch {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: rgba(0,0,0,0.1);
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            font-size: 1.3rem;
        }
        
        /* Mobile adjustments */
        @media (max-width: 991.98px) {
            body {
                padding-top: 60px;
            }
            .sidebar-container {
                display: none;
            }
            .content-container {
                margin-right: 0 !important;
                padding: 15px;
                padding-top: 10px;
            }
            .glass-navbar .navbar-search {
                width: 160px;
            }
            .glass-navbar .navbar-search:focus {
                width: 180px;
            }

            /* Transform Tables to Cards on Mobile */
            .table-responsive-card thead { display: none; }
            .table-responsive-card tbody,
            .table-responsive-card tr,
            .table-responsive-card td { display: block; width: 100%; }
            .table-responsive-card tr {
                margin-bottom: 15px;
                background: var(--bg-surface);
                border-radius: 15px;
                box-shadow: var(--card-shadow);
                padding: 10px;
                border: 1px solid var(--border-light);
            }
            .table-responsive-card td {
                text-align: left;
                padding: 8px 10px;
                border-bottom: 1px solid var(--border-light);
                display: flex;
                justify-content: space-between;
                align-items: center;
                gap: 8px;
            }
            .table-responsive-card td:last-child {
                border-bottom: none;
                justify-content: flex-end;
                gap: 5px;
            }
            .table-responsive-card td::before {
                content: attr(data-label);
                font-weight: bold;
                color: var(--text-secondary);
                font-size: 0.85rem;
                flex-shrink: 0;
            }
        }
        
        /* ========== COMPLETE MOBILE BOTTOM NAV STYLES ========== */
        .mobile-bottom-nav {
            position: fixed;
            bottom: 0;
            left: 0;
            right: 0;
            z-index: 1030;
            display: flex;
            align-items: center;
            justify-content: space-around;
            height: 65px;
            background: var(--nav-bg);
            backdrop-filter: blur(15px);
            border-top: 1px solid var(--border-light);
            box-shadow: 0 -4px 20px rgba(0,0,0,0.08);
        }
        .mobile-nav-item {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 3px;
            color: var(--text-secondary);
            text-decoration: none;
            font-size: 0.65rem;
            flex: 1;
            padding: 8px 0;
            transition: color 0.2s;
        }
        .mobile-nav-item i {
            font-size: 1.3rem;
        }
        .mobile-nav-item.active {
            color: var(--gradient-start);
        }
        .mobile-fab {
            width: 50px;
            height: 50px;
            background: linear-gradient(135deg, var(--gradient-start), var(--gradient-end));
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 1.4rem;
            box-shadow: 0 4px 15px rgba(102,126,234,0.5);
            margin-bottom: 10px;
        }
        
        /* Sleek Thin Custom Scrollbar */
        .custom-scrollbar::-webkit-scrollbar {
            width: 6px;
        }
        .custom-scrollbar::-webkit-scrollbar-track {
            background: transparent;
            margin-block: 6px;
        }
        .custom-scrollbar::-webkit-scrollbar-thumb {
            background: rgba(255, 255, 255, 0.12);
            border-radius: 10px;
        }
        .sidebar-container:hover .custom-scrollbar::-webkit-scrollbar-thumb {
            background: rgba(255, 255, 255, 0.25);
        }
        .custom-scrollbar::-webkit-scrollbar-thumb:hover {
            background: rgba(255, 255, 255, 0.4) !important;
        }
        .custom-scrollbar {
            scrollbar-width: thin;
            scrollbar-color: rgba(255, 255, 255, 0.12) transparent;
        }
    </style>
    <link rel="stylesheet" href="assets/css/oms_responsive.css?v=<?= @filemtime(__DIR__ . '/../assets/css/oms_responsive.css') ?: 1; ?>">
</head>
<body class="animate__animated animate__fadeIn">
<script>try{if(localStorage.getItem('darkMode')==='true'){document.body.classList.add('dark');}}catch(e){}</script>
<?php
// نمایش نوار هشدار در صورت فعال بودن EXTERNAL_SYNC_DRY_RUN در central_api
$__isSyncDryRun = defined('EXTERNAL_SYNC_DRY_RUN') && EXTERNAL_SYNC_DRY_RUN === true;
if (!$__isSyncDryRun) {
    $__localCfgPath = __DIR__ . '/../../central_api/config/config.local.php';
    $__mainCfgPath  = __DIR__ . '/../../central_api/config/config.php';
    foreach ([$__localCfgPath, $__mainCfgPath] as $__cfgFile) {
        if (is_file($__cfgFile)) {
            $__cfgContent = @file_get_contents($__cfgFile);
            if ($__cfgContent !== false && preg_match('/define\s*\(\s*[\'"]EXTERNAL_SYNC_DRY_RUN[\'"]\s*,\s*(true|false)\s*\)/i', $__cfgContent, $__m)) {
                $__isSyncDryRun = (strtolower($__m[1]) === 'true');
                break;
            }
        }
    }
}
if ($__isSyncDryRun): ?>
<div id="dryRunWarningBanner" class="w-100 text-center py-1 px-2 fw-bold"
     style="background-color:#fff3cd;color:#664d03;border-bottom:1px solid #ffecb5;font-size:0.85rem;position:sticky;top:0;z-index:1060;">
    <i class="bi bi-exclamation-triangle-fill me-1"></i>
    حالت تست فعال است (ارسال به برلیان و ووکامرس متوقف است)
</div>
<?php endif; ?>

<?php
// --- Menu items array (تنظیم شده با دسترسی‌های دقیق و پشتیبانی از Fallback) ---
$menu_items = [
    [
        'href' => 'index.php', 
        'icon' => 'bi-grid-fill', 
        'title' => 'داشبورد', 
        'permission' => 'dashboard_view'
    ],
    [
        'href' => 'products.php', 
        'icon' => 'bi-receipt', 
        'title' => 'جستجوی سریع', 
        'permission' => 'product_search'
    ],
    [
        'href' => 'variant_form_legacy.php', 
        'icon' => 'bi-plus-circle-dotted', 
        'title' => 'ایجاد محصول', 
        'permission' => 'product_create'
    ],
    [
        'href' => 'quick_add_color.php', 
        'icon' => 'bi-palette-fill', 
        'title' => 'افزودن رنگ جدید', 
        'permission' => 'quick_add_color',
        'fallback_permissions' => ['product_create']
    ],
    [
        'href' => 'daily_preinvoices.php', 
        'icon' => 'bi-receipt-cutoff', 
        'title' => 'پیش‌فاکتور', 
        'permission' => 'daily_preinvoices',
        'fallback_permissions' => ['orders_manage']
    ],
    [
        'title' => 'مدیریت اطلاعات پایه',
        'icon' => 'bi-database-fill',
        'permission' => 'base_info_manage',
        'submenu' => [
            ['href' => 'brands.php', 'title' => 'مدیریت برندها', 'permission' => 'brands_manage', 'fallback_permissions' => ['base_info_manage']],
            ['href' => 'models.php', 'title' => 'مدیریت مدل‌ها', 'permission' => 'models_manage', 'fallback_permissions' => ['base_info_manage']],
            ['href' => 'colors.php', 'title' => 'مدیریت رنگ‌ها', 'permission' => 'colors_manage', 'fallback_permissions' => ['base_info_manage']],
            ['href' => 'tags.php', 'title' => 'مدیریت تگ‌ها', 'permission' => 'tags_manage', 'fallback_permissions' => ['base_info_manage']],
            ['href' => 'categories.php', 'title' => 'مدیریت دسته‌بندی‌ها', 'permission' => 'category_manage', 'fallback_permissions' => ['base_info_manage']],
            ['href' => 'woo_category_sync_logs.php', 'title' => 'لاگ تطبیق ووکامرس', 'permission' => 'woo_category_sync_logs', 'fallback_permissions' => ['category_manage', 'base_info_manage']],
            ['href' => 'warehouses.php', 'title' => 'مدیریت انبارها', 'permission' => 'warehouse_management', 'fallback_permissions' => ['warehouse_out_of_orbit', 'warehouse_manage', 'base_info_manage']],
        ]
    ],
    [
        'title' => 'عملیات گروهی',
        'icon' => 'bi-collection-fill',
        'permission' => 'bulk_operations',
        'submenu' => [
            ['href' => 'bulk_entry.php', 'title' => 'ثبت ورودی گروهی', 'permission' => 'bulk_entry', 'fallback_permissions' => ['bulk_operations']],
            ['href' => 'products.php', 'title' => 'جستجوی محصولات', 'permission' => 'product_search', 'fallback_permissions' => ['bulk_operations']],
            ['href' => 'stock_adjustment_form.php', 'title' => 'اصلاح موجودی', 'permission' => 'stock_adjust', 'fallback_permissions' => ['bulk_operations']],
            ['href' => 'stock_take_wizard.php', 'title' => 'انبارگردانی (موبایل)', 'permission' => 'stock_take_wizard', 'fallback_permissions' => ['stock_adjust', 'bulk_operations']],
            ['href' => 'stock_take_wizard_v2.php', 'title' => 'انبارگردانی ۲ (لمسی)', 'permission' => 'stock_take_wizard_v2', 'fallback_permissions' => ['stock_adjust', 'bulk_operations']],
            ['href' => 'inventory_history.php', 'title' => 'تاریخچه موجودی', 'permission' => 'inventory_history', 'fallback_permissions' => ['product_search', 'bulk_operations']],
            ['href' => 'smart_price_updater.php', 'title' => '⚡ آپدیت هوشمند قیمت (جدید)', 'permission' => 'smart_price_updater', 'fallback_permissions' => ['price_update', 'bulk_operations']],
            ['href' => 'price_rules_manager.php', 'title' => 'قوانین و مپینگ قیمت‌گذاری', 'permission' => 'price_settings_manage', 'fallback_permissions' => ['bulk_operations']],
            ['href' => 'price_history.php', 'title' => 'تاریخچه تغییرات قیمت', 'permission' => 'price_history', 'fallback_permissions' => ['price_update', 'bulk_operations']],
            ['href' => 'price_updater.php', 'title' => 'آپدیت گروهی قیمت (کلاسیک)', 'permission' => 'price_updater', 'fallback_permissions' => ['price_update', 'bulk_operations']],
        ]
    ],
    [
        'title' => 'مدیریت عمده‌فروشی',
        'icon' => 'bi-shop-window',
        'permission' => 'bulk_operations',
        'submenu' => [
            ['href' => 'warehouse_panel.php', 'title' => 'پنل انبار (LPN)', 'permission' => 'warehouse_panel', 'fallback_permissions' => ['warehouse_manage', 'bulk_operations']],
            ['href' => 'bulk_products.php', 'title' => 'محصولات عمده', 'permission' => 'bulk_products', 'fallback_permissions' => ['bulk_operations']],
            ['href' => 'currency_dashboard.php', 'title' => 'داشبورد نرخ ارز', 'permission' => 'currency_dashboard', 'fallback_permissions' => ['bulk_operations']],
            ['href' => 'admin_families.php', 'title' => 'خانواده‌ها و قیمت‌گذاری', 'permission' => 'admin_families', 'fallback_permissions' => ['bulk_operations']],
            ['href' => 'inventory_report.php', 'title' => 'گزارش موجودی بسته‌ها', 'permission' => 'inventory_report', 'fallback_permissions' => ['bulk_operations']],
            ['href' => 'wholesale_sync_queue.php', 'title' => 'صف عمده → ووکامرس', 'permission' => 'wholesale_sync_queue', 'fallback_permissions' => ['queue_manage', 'bulk_operations']],
        ]
    ],
    [
        'title' => 'اتصالات و تنظیمات',
        'icon' => 'bi-gear-fill',
        'permission' => 'settings_manage',
        'submenu' => [
            ['href' => 'bale_payment_dashboard.php', 'title' => 'درگاه کیف‌پول بله', 'permission' => 'bale_payment_dashboard', 'fallback_permissions' => ['settings_manage']],
            ['href' => 'telegram_channels.php', 'title' => 'مدیریت تلگرام', 'permission' => 'telegram_channels', 'fallback_permissions' => ['settings_manage']],
            ['href' => 'telegram_users.php', 'title' => 'کاربران ربات (CRM)', 'permission' => 'telegram_users', 'fallback_permissions' => ['users_manage', 'settings_manage']],
            ['href' => 'telegram_broadcast.php', 'title' => 'ارسال پیام هوشمند', 'permission' => 'telegram_broadcast', 'fallback_permissions' => ['users_manage', 'settings_manage']],
            ['href' => 'bot_activities.php', 'title' => 'فعالیت‌های ربات', 'permission' => 'bot_activities', 'fallback_permissions' => ['users_manage', 'settings_manage']],
            ['href' => 'messenger_queue_monitor.php', 'title' => 'مانیتور پیام‌رسان‌ها', 'permission' => 'messenger_queue_monitor', 'fallback_permissions' => ['queue_manage', 'settings_manage']],
            ['href' => 'category_mapping.php', 'title' => 'اتصال دسته‌بندی‌ها', 'permission' => 'category_mapping', 'fallback_permissions' => ['settings_manage']],
            ['href' => 'attribute_mapping.php', 'title' => 'اتصال ویژگی‌ها', 'permission' => 'attribute_mapping', 'fallback_permissions' => ['settings_manage']],
            ['href' => 'queue.php', 'title' => 'صف همگام سازی', 'permission' => 'queue_manage', 'fallback_permissions' => ['settings_manage']],
            ['href' => 'woocommerce_queue.php', 'title' => 'صف ووکامرس', 'permission' => 'woocommerce_queue', 'fallback_permissions' => ['queue_manage', 'settings_manage']],
            ['href' => 'print_settings.php', 'title' => 'تنظیمات چاپ و پرینترها', 'permission' => 'print_queue', 'fallback_permissions' => ['oms_station_2_print', 'settings_manage', 'warehouse_management']],
            ['href' => 'seo_sync.php', 'title' => 'همگام‌سازی برند و سئو', 'permission' => 'seo_sync', 'fallback_permissions' => ['settings_manage']],
            ['href' => 'image_sync.php', 'title' => 'تایید تصاویر هوش مصنوعی', 'permission' => 'image_sync', 'fallback_permissions' => ['settings_manage']],
            ['href' => 'api_connections.php', 'title' => 'مدیریت اتصالات (API & Sessions)', 'permission' => 'api_connections', 'fallback_permissions' => ['admin_only', 'settings_manage']],
            ['href' => 'roles.php', 'title' => 'مدیریت نقش‌ها', 'permission' => 'roles_manage', 'fallback_permissions' => ['users_manage', 'users_roles']],
            ['href' => 'users.php', 'title' => 'مدیریت کاربران', 'permission' => 'users_manage', 'fallback_permissions' => ['roles_manage', 'users_roles']],
            ['href' => 'events_log.php', 'title' => 'لاگ رویدادها', 'permission' => 'logs_view'],
        ]
    ],
    [
        'href' => 'orders.php', 
        'icon' => 'bi-cart-check-fill', 
        'title' => 'مدیریت سفارشات', 
        'permission' => 'orders_manage'
    ],
    [
        'href' => 'operator_desk.php',
        'icon' => 'bi-lightning-charge-fill',
        'title' => 'میز کار سریع اپراتور',
        'badge_id' => 'omsSidebarPendingBadge',
        'permission' => 'oms_hub',
        'fallback_permissions' => ['snapp_orders', 'orders_manage', 'oms_station_1', 'oms_station_2']
    ],
    [
        'href' => 'staging_warehouse.php',
        'icon' => 'bi-basket2-fill',
        'title' => 'انبار مجازی کنارگذاری',
        'permission' => 'staging_warehouse',
        'fallback_permissions' => ['oms_hub', 'oms_station_1', 'oms_station_2', 'warehouse_management', 'warehouse_transfers']
    ],
    [
        'href' => 'online_ops_hub.php',
        'icon' => 'bi-upc-scan',
        'title' => 'مرکز عملیات (نمای پیشرفته)',
        'permission' => 'oms_hub',
        'fallback_permissions' => ['snapp_orders', 'orders_manage', 'oms_station_1', 'oms_station_2', 'oms_station_3', 'oms_station_4']
    ],
    [
        'href' => 'warehouse_transfers.php',
        'icon' => 'bi-arrow-left-right',
        'title' => 'انتقال کالا بین انبارها',
        'permission' => 'warehouse_transfers',
        'fallback_permissions' => ['stock_adjust', 'warehouse_management', 'warehouse_manage']
    ],
    [
        'href' => 'snapp.php', 
        'icon' => 'bi-bicycle', 
        'title' => 'تحویل سفارشات اسنپ', 
        'permission' => 'snapp_orders',
        'fallback_permissions' => ['snapp_view_prices', 'snapp_view_customers', 'orders_manage']
    ],
    [
        'href' => 'crm.php', 
        'icon' => 'bi-people-fill', 
        'title' => 'باشگاه مشتریان (CRM)', 
        'permission' => 'crm',
        'fallback_permissions' => ['crm_manage', 'orders_manage']
    ],
    [
        'href' => 'print_queue.php', 
        'icon' => 'bi-printer-fill', 
        'title' => 'صف چاپ فاکتورها (۵۷mm)', 
        'permission' => 'print_queue',
        'fallback_permissions' => ['orders_manage']
    ],
    [
        'href' => 'manual_invoices.php', 
        'icon' => 'bi-receipt', 
        'title' => 'فاکتور دستی', 
        'permission' => 'manual_invoices',
        'fallback_permissions' => ['orders_manage']
    ],
    [
        'href' => 'accounting_documents.php', 
        'icon' => 'bi-file-earmark-spreadsheet-fill', 
        'title' => 'اسناد حسابداری (محلی)', 
        'permission' => 'accounting_documents',
        'fallback_permissions' => ['orders_manage']
    ],
    [
        'href' => 'berelian_settlement.php',
        'icon' => 'bi-bank2',
        'title' => 'تسویه برلیان، پژواک و کانال‌ها',
        'permission' => 'berelian_settlement',
        'fallback_permissions' => ['pezhvak_ledger', 'accounting_documents']
    ],
];

$user_permissions = $_SESSION['user_permissions'] ?? [];
$user_role_slug = $_SESSION['user_role'] ?? '';

function render_menu($items, $current_page, $user_permissions, $user_role_slug) {
    $menu_id_counter = 0;
    $is_super_admin = ($user_role_slug === 'admin');
    
    foreach ($items as $item) {
        if (isset($item['submenu'])) {
            $menu_id_counter++;
            $submenu_id = 'submenu-' . $menu_id_counter;
            $is_open = false;
            $child_html = '';
            
            // دسترسی والد در صورتی که کاربر مجوز کلی والد را داشته باشد
            $parent_perm_granted = $is_super_admin || (isset($item['permission']) && in_array($item['permission'], $user_permissions));
            
            foreach ($item['submenu'] as $sub) {
                // اگر کاربر مجوز والد را دارد یا مجوز اختصاصی این زیرمنو، نمایش داده می‌شود
                $sub_has_access = $parent_perm_granted || has_menu_permission($sub, $user_permissions, $is_super_admin);
                if (!$sub_has_access) continue;
                
                $active_class = ($current_page === $sub['href']) ? 'active' : '';
                if ($current_page === $sub['href']) $is_open = true;
                $child_html .= '<a href="' . $sub['href'] . '" class="nav-link ps-4 ' . $active_class . '"><i class="bi bi-circle small me-2" style="font-size:6px"></i><span class="menu-text">' . $sub['title'] . '</span></a>';
            }
            
            // تنها زمانی منوی آکاردئونی والد را نمایش بده که حداقل یک فرزند قابل نمایش داشته باشد
            if (!empty($child_html)) {
                $collapsed = $is_open ? '' : 'collapsed';
                $show = $is_open ? 'show' : '';
                echo '<a class="nav-link d-flex align-items-center justify-content-between ' . $collapsed . '" data-bs-toggle="collapse" href="#' . $submenu_id . '" role="button" aria-expanded="' . ($is_open ? 'true' : 'false') . '">';
                echo '<span><i class="bi ' . $item['icon'] . '"></i> <span class="menu-text">' . $item['title'] . '</span></span><i class="bi bi-chevron-down small"></i></a>';
                echo '<div class="collapse ' . $show . '" id="' . $submenu_id . '"><nav class="nav flex-column">' . $child_html . '</nav></div>';
            }
        } else {
            $has_access = has_menu_permission($item, $user_permissions, $is_super_admin);
            if (!$has_access) continue;
            
            $active_class = ($current_page === $item['href']) ? 'active' : '';
            $badge_html = !empty($item['badge_id']) ? ' <span class="badge bg-danger rounded-pill ms-auto d-none oms-pending-menu-badge" data-oms-pending-badge="1" style="font-size:0.7rem;">0</span>' : '';
            echo '<a href="' . $item['href'] . '" class="nav-link ' . $active_class . '"><i class="bi ' . $item['icon'] . '"></i> <span class="menu-text">' . $item['title'] . '</span>' . $badge_html . '</a>';
        }
    }
}
?>

<!-- ========== GLASSMORPHISM TOP NAVBAR ========== -->
<nav class="glass-navbar">
    <div class="container-fluid d-flex justify-content-between align-items-center gap-3">
        <div class="d-flex align-items-center gap-3">
            <a class="navbar-brand d-flex align-items-center gap-2" href="index.php">
                <div class="oms-brand-badge">پ</div>
                <span class="fw-bold d-none d-sm-inline" style="color: var(--text-primary);">پاچین</span>
            </a>
            <button class="btn btn-link text-decoration-none d-none d-lg-block" id="sidebarCollapseBtn" style="color: var(--text-primary);" aria-label="بستن/باز کردن منوی کناری" aria-pressed="false">
                <i class="bi bi-layout-sidebar-inset fs-5"></i>
            </button>
            <button class="btn btn-link d-lg-none p-0" type="button" data-bs-toggle="offcanvas" data-bs-target="#offcanvasSidebar" style="color: var(--text-primary);" aria-label="منوی اصلی">
                <i class="bi bi-list fs-3"></i>
            </button>
        </div>
        
        <form class="d-none d-md-block" action="products.php" method="GET">
            <div class="position-relative">
                <i class="bi bi-search position-absolute top-50 start-0 translate-middle-y ms-3 text-muted"></i>
                <input type="text" name="search" class="navbar-search ps-5" placeholder="جستجوی محصول، برند، ..." aria-label="جستجو">
            </div>
        </form>
        
        <div class="d-flex align-items-center gap-3">
            <?php if (($_SESSION['actual_user_role'] ?? ($_SESSION['user_role'] ?? '')) === 'admin'): ?>
            <div class="dropdown d-none d-md-block">
                <button class="btn btn-sm <?= !empty($_SESSION['is_preview_mode']) ? 'btn-warning text-dark fw-bold' : 'btn-outline-secondary' ?> dropdown-toggle rounded-pill px-3" type="button" data-bs-toggle="dropdown" aria-expanded="false" title="مشاهده پنل از دید هر گروه کاربری با اعمال واقعی سرور">
                    <i class="bi bi-eye-fill me-1"></i>
                    <?= !empty($_SESSION['is_preview_mode']) ? 'چشم گروه: ' . htmlspecialchars($_SESSION['effective_role_name'] ?? '') : 'مشاهده با چشم گروه…' ?>
                </button>
                <ul class="dropdown-menu dropdown-menu-end shadow-lg border-0" style="min-width: 230px;">
                    <li class="dropdown-header small text-muted">تغییر دید (اعمال واقعی محدودیت‌های سرور)</li>
                    <li>
                        <a class="dropdown-item fw-bold <?= empty($_SESSION['is_preview_mode']) ? 'active' : '' ?>" href="preview_role.php?role_id=0&redirect=<?= urlencode($current_page) ?>">
                            <i class="bi bi-shield-fill-check text-danger me-1"></i> حالت اصلی مدیرکل
                        </a>
                    </li>
                    <li><hr class="dropdown-divider"></li>
                    <?php foreach ($pachin_preview_roles as $pr): if (($pr['slug'] ?? '') === 'admin') continue; ?>
                    <li>
                        <a class="dropdown-item <?= ((int)($_SESSION['preview_role_id'] ?? 0) === (int)$pr['id']) ? 'active' : '' ?>" href="preview_role.php?role_id=<?= (int)$pr['id'] ?>&redirect=<?= urlencode($current_page) ?>">
                            <i class="bi bi-person-badge me-1"></i> <?= htmlspecialchars($pr['name']) ?>
                            <small class="text-muted ms-1">(<?= htmlspecialchars($pr['slug']) ?>)</small>
                        </a>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>
            <a href="operator_desk.php" class="notification-badge text-decoration-none position-relative" id="omsTopBellLink" title="سفارش‌های جدید نیازمند کنارگذاری">
                <i class="bi bi-bell fs-5" style="color: var(--text-primary); cursor: pointer;" aria-label="اعلان سفارش‌های جدید"></i>
                <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger d-none" id="omsTopBellCount" data-oms-pending-badge="1" style="font-size:0.65rem;">0</span>
            </a>
            <div class="theme-switch" id="darkModeToggle" role="button" tabindex="0" title="تغییر تم روشن / تاریک" aria-label="تغییر حالت روشن/تاریک" aria-pressed="false">
                <i class="bi bi-moon-stars"></i>
            </div>
            <div class="custom-dropdown" id="userDropdown">
                <div class="avatar-btn" role="button" tabindex="0" aria-label="منوی کاربر" aria-expanded="false" aria-haspopup="true">
                    <?php echo strtoupper(substr($_SESSION['full_name'] ?? 'U', 0, 1)); ?>
                </div>
                <div class="dropdown-menu-custom">
                    <a href="profile.php"><i class="bi bi-person"></i> پروفایل</a>
                    <a href="settings.php"><i class="bi bi-gear"></i> تنظیمات</a>
                    <hr class="my-1">
                    <a href="logout.php"><i class="bi bi-box-arrow-right"></i> خروج</a>
                </div>
            </div>
        </div>
    </div>
</nav>

<!-- Mobile Offcanvas Sidebar -->
<div class="offcanvas offcanvas-end oms-offcanvas" tabindex="-1" id="offcanvasSidebar">
    <div class="offcanvas-header">
        <div class="d-flex align-items-center gap-2">
            <div class="oms-brand-badge">پ</div>
            <div>
                <h6 class="offcanvas-title mb-0 oms-sidebar-title">پاچین OMS</h6>
                <div class="oms-sidebar-sub">منوی سامانه</div>
            </div>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="بستن"></button>
    </div>
    <div class="offcanvas-body d-flex flex-column">
        <?php if (($_SESSION['actual_user_role'] ?? ($_SESSION['user_role'] ?? '')) === 'admin' && !empty($pachin_preview_roles)): ?>
        <div class="mb-3 p-2 rounded-3 border" style="background: var(--oms-surface-soft);">
            <div class="small fw-bold mb-1" style="color: var(--oms-muted);"><i class="bi bi-eye-fill me-1"></i> مشاهده با چشم گروه:</div>
            <div class="d-flex flex-wrap gap-1">
                <a href="preview_role.php?role_id=0&redirect=<?= urlencode($current_page) ?>" class="btn btn-xs <?= empty($_SESSION['is_preview_mode']) ? 'btn-primary' : 'btn-outline-secondary' ?>">مدیرکل</a>
                <?php foreach ($pachin_preview_roles as $pr): if (($pr['slug'] ?? '') === 'admin') continue; ?>
                <a href="preview_role.php?role_id=<?= (int)$pr['id'] ?>&redirect=<?= urlencode($current_page) ?>" class="btn btn-xs <?= ((int)($_SESSION['preview_role_id'] ?? 0) === (int)$pr['id']) ? 'btn-warning text-dark fw-bold' : 'btn-outline-secondary' ?>"><?= htmlspecialchars($pr['name']) ?></a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
        <nav class="nav flex-column flex-grow-1">
            <?php render_menu($menu_items, $current_page, $user_permissions, $user_role_slug); ?>
        </nav>
        <hr class="my-3">
        <div class="d-flex align-items-center justify-content-between mb-2 small oms-sidebar-user">
            <span><i class="bi bi-person-circle me-1"></i> <?php echo htmlspecialchars($_SESSION['full_name'] ?? 'کاربر'); ?></span>
        </div>
        <a href="logout.php" class="btn oms-sidebar-logout w-100"><i class="bi bi-power me-1"></i> خروج از سامانه</a>
    </div>
</div>

<!-- Main Container -->
<div class="main-container">
    <!-- Desktop Sidebar -->
    <div class="sidebar-container d-none d-lg-block" id="desktopSidebar">
        <div class="sidebar h-100 d-flex flex-column pt-3">
            <div class="px-3 mb-3 pb-3 border-bottom d-flex align-items-center gap-2 sidebar-header-text">
                <div class="oms-brand-badge oms-brand-badge-lg">پ</div>
                <div>
                    <h5 class="mb-0 oms-sidebar-title">پاچین</h5>
                    <small class="oms-sidebar-sub">مدیریت سفارشات و انبار</small>
                </div>
            </div>
            <div class="flex-grow-1 overflow-auto custom-scrollbar">
                <nav class="nav flex-column px-2">
                    <?php render_menu($menu_items, $current_page, $user_permissions, $user_role_slug); ?>
                </nav>
            </div>
            <div class="p-3 mt-auto oms-sidebar-footer">
                <div class="d-flex align-items-center gap-2 mb-2 small oms-sidebar-user" title="<?php echo htmlspecialchars($_SESSION['full_name'] ?? 'کاربر'); ?>">
                    <i class="bi bi-person-circle"></i> <span class="menu-text"><?php echo htmlspecialchars($_SESSION['full_name'] ?? 'کاربر'); ?></span>
                </div>
                <a href="logout.php" class="btn btn-sm w-100 oms-sidebar-logout" title="خروج از سامانه"><i class="bi bi-box-arrow-right me-1"></i> <span class="menu-text">خروج</span></a>
            </div>
        </div>
    </div>

    <!-- Main Content -->
    <div class="content-container" id="main-app-content">
        <div class="container-fluid">
            <?php if (!empty($_SESSION['is_preview_mode']) && ($_SESSION['actual_user_role'] ?? '') === 'admin'): ?>
            <div class="alert alert-warning border-2 border-warning shadow-sm sticky-top mb-3 py-2 px-3 d-flex justify-content-between align-items-center flex-wrap gap-2" style="background: #fef3c7; color: #78350f; z-index: 1025;">
                <div class="fw-bold small d-flex align-items-center gap-2">
                    <i class="bi bi-eye-fill fs-5 text-danger"></i>
                    <span>
                        در حال مشاهده پنل با چشم گروه <strong>«<?= htmlspecialchars($_SESSION['effective_role_name'] ?? $_SESSION['user_role']) ?>»</strong>
                        — تمامی محدودیت‌های انبار، قیمت، منبع فروش و دسترسی‌ها به‌صورت واقعی در سرور اعمال شده‌اند.
                    </span>
                </div>
                <a href="preview_role.php?role_id=0&redirect=<?= urlencode($current_page) ?>" class="btn btn-sm btn-dark fw-bold rounded-pill px-3">
                    <i class="bi bi-arrow-counterclockwise me-1"></i> بازگشت به حالت مدیرکل
                </a>
            </div>
            <?php endif; ?>
            <?php
            if (isset($_SESSION['message'])) {
                echo '<div class="alert alert-' . ($_SESSION['message_type'] ?? 'info') . ' alert-dismissible fade show shadow-sm border-0 rounded-3 animate__animated animate__bounceInRight" role="alert">';
                echo htmlspecialchars($_SESSION['message']);
                echo '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>';
                unset($_SESSION['message']);
                unset($_SESSION['message_type']);
            }
            ?>
            <!-- Page specific content starts here -->

<!-- ========== MOBILE BOTTOM NAVIGATION ========== -->
<nav class="mobile-bottom-nav d-lg-none">
    <a href="index.php" class="mobile-nav-item <?php echo ($current_page == 'index.php') ? 'active' : ''; ?>">
        <i class="bi bi-grid"></i>
        <span>داشبورد</span>
    </a>
    <a href="products.php" class="mobile-nav-item <?php echo ($current_page == 'products.php') ? 'active' : ''; ?>">
        <i class="bi bi-box-seam"></i>
        <span>محصولات</span>
    </a>
    <a href="variant_form_legacy.php" class="mobile-nav-item">
        <div class="mobile-fab">
            <i class="bi bi-plus-lg"></i>
        </div>
    </a>
    <a href="orders.php" class="mobile-nav-item <?php echo ($current_page == 'orders.php') ? 'active' : ''; ?>">
        <i class="bi bi-cart-check"></i>
        <span>سفارشات</span>
    </a>
    <?php if ($user_role_slug === 'admin' || in_array('users_manage', $user_permissions)): ?>
    <a href="users.php" class="mobile-nav-item <?php echo ($current_page == 'users.php') ? 'active' : ''; ?>">
        <i class="bi bi-person-gear"></i>
        <span>کاربران</span>
    </a>
    <?php else: ?>
    <a href="stock_adjustment_form.php" class="mobile-nav-item <?php echo ($current_page == 'stock_adjustment_form.php') ? 'active' : ''; ?>">
        <i class="bi bi-clipboard-plus"></i>
        <span>موجودی</span>
    </a>
    <?php endif; ?>
</nav>

<script src="assets/js/jquery-3.7.1.min.js"></script>
<!-- Bootstrap JS Bundle (local) -->
<script src="assets/js/bootstrap.bundle.min.js"></script>

<!-- ========== MAIN SCRIPT (بعد از بوت‌استرپ) ========== -->
<script>
// Safe localStorage helpers
function safeLocalStorageGet(key, defaultValue = null) {
    try {
        const value = localStorage.getItem(key);
        return value !== null ? value : defaultValue;
    } catch (e) {
        console.warn('localStorage access denied:', e);
        return defaultValue;
    }
}
function safeLocalStorageSet(key, value) {
    try {
        localStorage.setItem(key, value);
        return true;
    } catch (e) {
        console.warn('localStorage write failed:', e);
        return false;
    }
}

// Sidebar collapse
const sidebar = document.getElementById('desktopSidebar');
const collapseBtn = document.getElementById('sidebarCollapseBtn');
if (collapseBtn && sidebar) {
    const sidebarState = safeLocalStorageGet('sidebarCollapsed') === 'true';
    if (sidebarState) {
        sidebar.classList.add('collapsed');
        collapseBtn.setAttribute('aria-pressed', 'true');
    } else {
        collapseBtn.setAttribute('aria-pressed', 'false');
    }
    collapseBtn.addEventListener('click', () => {
        sidebar.classList.toggle('collapsed');
        const isCollapsed = sidebar.classList.contains('collapsed');
        safeLocalStorageSet('sidebarCollapsed', isCollapsed);
        collapseBtn.setAttribute('aria-pressed', isCollapsed ? 'true' : 'false');
        // بستن تمام زیرمنوهای باز در حالت جمع‌شده
        if (isCollapsed) {
            document.querySelectorAll('#desktopSidebar .collapse.show').forEach(collapse => {
                bootstrap.Collapse.getInstance(collapse)?.hide();
            });
        }
        setTimeout(() => toggleTooltips(), 350);
    });

    // اگر در حالت جمع‌شده روی آیکون یک زیرمنو کلیک شد، سایدبار باز شود تا زیرمنوها دیده شوند
    sidebar.querySelectorAll('.nav-link[data-bs-toggle="collapse"]').forEach(link => {
        const txt = link.querySelector('.menu-text')?.textContent?.trim();
        if (txt && !link.getAttribute('title')) {
            link.setAttribute('title', txt);
        }
        link.addEventListener('click', () => {
            if (sidebar.classList.contains('collapsed')) {
                sidebar.classList.remove('collapsed');
                safeLocalStorageSet('sidebarCollapsed', false);
                collapseBtn.setAttribute('aria-pressed', 'false');
                setTimeout(() => toggleTooltips(), 350);
            }
        });
    });
}

// Dark / Light Mode (Global across all pachin_ui pages)
const darkModeToggle = document.getElementById('darkModeToggle');
function applyPachinTheme(darkEnabled) {
    document.body.classList.toggle('dark', darkEnabled);
    document.documentElement.setAttribute('data-bs-theme', darkEnabled ? 'dark' : 'light');
    const metaTheme = document.getElementById('pachinThemeColorMeta');
    if (metaTheme) metaTheme.setAttribute('content', darkEnabled ? '#0B1120' : '#4F46E5');
    if (darkModeToggle) {
        darkModeToggle.innerHTML = darkEnabled ? '<i class="bi bi-sun-fill text-warning"></i>' : '<i class="bi bi-moon-stars"></i>';
        darkModeToggle.setAttribute('aria-pressed', darkEnabled ? 'true' : 'false');
        darkModeToggle.setAttribute('title', darkEnabled ? 'تغییر به تم روشن' : 'تغییر به تم تاریک');
    }
}
if (darkModeToggle) {
    applyPachinTheme(safeLocalStorageGet('darkMode') === 'true');
    const toggleThemeAction = () => {
        const nextDark = !document.body.classList.contains('dark');
        safeLocalStorageSet('darkMode', nextDark);
        applyPachinTheme(nextDark);
    };
    darkModeToggle.addEventListener('click', toggleThemeAction);
    darkModeToggle.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            toggleThemeAction();
        }
    });
}

// User Dropdown
const userDropdown = document.getElementById('userDropdown');
const avatarBtn = document.querySelector('.avatar-btn');
if (avatarBtn && userDropdown) {
    avatarBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        const expanded = avatarBtn.getAttribute('aria-expanded') === 'true';
        userDropdown.classList.toggle('show');
        avatarBtn.setAttribute('aria-expanded', (!expanded).toString());
    });
    document.addEventListener('click', (e) => {
        if (!userDropdown.contains(e.target)) {
            userDropdown.classList.remove('show');
            avatarBtn.setAttribute('aria-expanded', 'false');
        }
    });
}

// ========== TOOLTIP با رعایت عدم تداخل با COLLAPSE ==========
function toggleTooltips() {
    if (!sidebar) return;
    const navLinks = document.querySelectorAll('#desktopSidebar .nav-link');
    
    // ابتدا dispose تمام tooltipهای موجود
    navLinks.forEach(link => {
        const tooltip = bootstrap.Tooltip.getInstance(link);
        if (tooltip) tooltip.dispose();
    });
    
    if (sidebar.classList.contains('collapsed')) {
        // حالت جمع‌شده: به لینک‌هایی که COLLAPSE ندارند، tooltip اضافه کن
        navLinks.forEach(link => {
            // اگر لینک دارای data-bs-toggle="collapse" است، tooltip اضافه نکن
            if (link.getAttribute('data-bs-toggle') === 'collapse') return;
            const menuText = link.querySelector('.menu-text');
            if (menuText && menuText.textContent.trim()) {
                link.setAttribute('data-bs-toggle', 'tooltip');
                link.setAttribute('data-bs-placement', 'left');
                link.setAttribute('title', menuText.textContent.trim());
                new bootstrap.Tooltip(link);
            }
        });
    } else {
        // حالت باز: فقط tooltipهایی که خودمان اضافه کردیم حذف کن (نه collapse)
        navLinks.forEach(link => {
            if (link.getAttribute('data-bs-toggle') === 'tooltip') {
                link.removeAttribute('data-bs-toggle');
            }
            link.removeAttribute('data-bs-placement');
            link.removeAttribute('title');
        });
    }
}

// اجرای اولیه tooltip بعد از لود صفحه
document.addEventListener('DOMContentLoaded', function() {
    toggleTooltips();
});
</script>

<!-- Service Worker -->
<script>
if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('sw.js').catch(err => console.log('SW failed:', err));
    });
}
</script>

<!-- Package 3: Global Auth Context, Session Token Propagation & Real-Time Policy Enforcement -->
<script>
(function () {
    const authCtx = {
        userId: <?php echo json_encode((int) ($_SESSION['user_id'] ?? 0)); ?>,
        username: <?php echo json_encode((string) ($_SESSION['username'] ?? '')); ?>,
        sessionToken: <?php echo json_encode((string) ($_SESSION['api_session_token'] ?? '')); ?>,
        actualRoleSlug: <?php echo json_encode((string) ($_SESSION['actual_user_role'] ?? ($_SESSION['user_role'] ?? ''))); ?>,
        effectiveRoleSlug: <?php echo json_encode((string) ($_SESSION['user_role'] ?? '')); ?>,
        effectiveRoleName: <?php echo json_encode((string) ($_SESSION['effective_role_name'] ?? '')); ?>,
        isTrueSuperAdmin: <?php echo (($_SESSION['actual_user_role'] ?? ($_SESSION['user_role'] ?? '')) === 'admin') ? 'true' : 'false'; ?>,
        isSuperAdmin: <?php echo (($_SESSION['user_role'] ?? '') === 'admin') ? 'true' : 'false'; ?>,
        isPreviewMode: <?php echo !empty($_SESSION['is_preview_mode']) ? 'true' : 'false'; ?>,
        previewRoleId: <?php echo !empty($_SESSION['preview_role_id']) ? (int) $_SESSION['preview_role_id'] : 'null'; ?>,
        permissions: <?php echo json_encode(array_values($_SESSION['user_permissions'] ?? []), JSON_UNESCAPED_UNICODE); ?>,
        fieldPermissions: <?php echo json_encode($_SESSION['user_field_permissions'] ?? [], JSON_UNESCAPED_UNICODE); ?>,
        allowedLocationCodes: <?php echo json_encode($_SESSION['user_allowed_location_codes'] ?? null, JSON_UNESCAPED_UNICODE); ?>,
        apiBaseUrl: <?php echo json_encode(rtrim(API_BASE_URL, '/')); ?>,
        currentPage: <?php echo json_encode($current_page); ?>
    };

    authCtx.hasPermission = function (perm, fallbacks = []) {
        if (authCtx.isSuperAdmin) return true;
        const aliases = {
            crm: ['crm', 'crm_manage'],
            crm_manage: ['crm_manage', 'crm'],
            users_roles: ['users_roles', 'users_manage', 'roles_manage'],
            users_manage: ['users_manage', 'users_roles'],
            roles_manage: ['roles_manage', 'users_roles'],
            warehouse_management: ['warehouse_management', 'warehouse_manage'],
            warehouse_manage: ['warehouse_manage', 'warehouse_management']
        };
        const candidates = [].concat(aliases[perm] || [perm], Array.isArray(fallbacks) ? fallbacks : []);
        return candidates.some((c) => authCtx.permissions.includes(c) || (aliases[c] && aliases[c].some((a) => authCtx.permissions.includes(a))));
    };

    authCtx.getFieldPermission = function (key) {
        if (authCtx.isSuperAdmin) return true;
        if (!authCtx.fieldPermissions || typeof authCtx.fieldPermissions !== 'object') return true;
        return authCtx.fieldPermissions[key] !== false;
    };

    window.PACHIN_AUTH_CONTEXT = authCtx;

    const POLICY_KICK_CODES = new Set([
        'ACCESS_POLICY_VIOLATION',
        'TRUSTED_DEVICE_REQUIRED',
        'OUTSIDE_WORK_HOURS',
        'INVALID_SESSION',
        'SESSION_REQUIRED'
    ]);

    function handlePolicyKick(msg) {
        const target = 'logout.php?policy_msg=' + encodeURIComponent(msg || 'دسترسی نشست شما منقضی یا قطع شد.');
        window.location.href = target;
    }

    const origFetch = window.fetch.bind(window);
    window.fetch = async function (input, init = {}) {
        const urlStr = (typeof input === 'string') ? input : (input && input.url ? input.url : '');
        const isCentralApi = urlStr.indexOf('/central_api/') !== -1 || urlStr.indexOf('central_api/api') !== -1;

        if (isCentralApi && authCtx.sessionToken) {
            const headers = new Headers(init.headers || (typeof input !== 'string' && input.headers ? input.headers : undefined));
            if (!headers.has('X-User-Session-Token')) {
                headers.set('X-User-Session-Token', authCtx.sessionToken);
            }
            if (authCtx.isTrueSuperAdmin && authCtx.previewRoleId && !headers.has('X-Preview-Role-Id')) {
                headers.set('X-Preview-Role-Id', String(authCtx.previewRoleId));
            }
            init = Object.assign({}, init, { headers });
        }

        const resp = await origFetch(input, init);
        if (isCentralApi && (resp.status === 401 || resp.status === 403)) {
            try {
                const clone = resp.clone();
                const data = await clone.json();
                if (data && data.error_code && POLICY_KICK_CODES.has(data.error_code)) {
                    handlePolicyKick(data.message || data.error);
                }
            } catch (e) {}
        }
        return resp;
    };

    if (window.jQuery && window.jQuery.ajaxSetup) {
        window.jQuery.ajaxSetup({
            beforeSend: function (xhr, settings) {
                const u = settings && settings.url ? settings.url : '';
                if ((u.indexOf('/central_api/') !== -1 || u.indexOf('central_api/api') !== -1) && authCtx.sessionToken) {
                    xhr.setRequestHeader('X-User-Session-Token', authCtx.sessionToken);
                    if (authCtx.isTrueSuperAdmin && authCtx.previewRoleId) {
                        xhr.setRequestHeader('X-Preview-Role-Id', String(authCtx.previewRoleId));
                    }
                }
            }
        });
    }

    if (authCtx.sessionToken && authCtx.currentPage !== 'login.php') {
        setInterval(async () => {
            try {
                const res = await origFetch(`${authCtx.apiBaseUrl}/users.php`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action: 'verify_session',
                        token: authCtx.sessionToken,
                        preview_role_id: authCtx.previewRoleId
                    })
                });
                if (res.status === 401 || res.status === 403) {
                    const data = await res.json().catch(() => ({}));
                    handlePolicyKick(data.error || data.message || 'نشست کاربری بر اساس سیاست دسترسی قطع شد.');
                }
            } catch (ignore) {}
        }, 30000);
    }
})();
</script>

<?php
$pagePermMap = get_page_permission_map();
if ($current_page !== 'login.php' && isset($pagePermMap[$current_page])) {
    [$reqPerm, $reqFallbacks] = $pagePermMap[$current_page];
    if (!pachin_has_effective_permission($reqPerm, $reqFallbacks, $user_permissions, $user_role_slug)) {
        http_response_code(403);
        echo '<div class="container my-5"><div class="card border-danger shadow-sm"><div class="card-body p-4 text-center">';
        echo '<i class="bi bi-shield-lock-fill text-danger display-4 d-block mb-3"></i>';
        echo '<h4 class="fw-bold text-danger mb-2">دسترسی غیرمجاز (403)</h4>';
        echo '<p class="text-muted mb-3">شما مجوز دسترسی به صفحه <code>' . htmlspecialchars($current_page) . '</code> را ندارید.</p>';
        echo '<a href="' . (pachin_has_effective_permission('oms_hub', ['snapp_orders'], $user_permissions, $user_role_slug) ? 'online_ops_hub.php' : 'index.php') . '" class="btn btn-primary rounded-pill px-4">بازگشت به بخش مجاز</a>';
        echo '</div></div></div>';
        echo '</body></html>';
        exit();
    }
}
?>

<?php if (pachin_has_effective_permission('oms_hub', ['snapp_orders', 'orders_manage', 'oms_station_1', 'oms_station_2'], $user_permissions, $user_role_slug)): ?>
<script>
(function () {
    function updateOmsPendingBadges(cnt) {
        const n = Math.max(0, parseInt(cnt, 10) || 0);
        document.querySelectorAll('[data-oms-pending-badge="1"]').forEach((el) => {
            el.textContent = n;
            el.classList.toggle('d-none', n === 0);
        });
        const bell = document.getElementById('omsTopBellLink');
        if (bell) {
            bell.title = n > 0 ? `${n} سفارش جدید نیازمند کنارگذاری از انبار` : 'سفارش جدیدی در انتظار کنارگذاری نیست';
        }
    }
    window.addEventListener('pachin:oms-pending-count', (e) => {
        if (e && e.detail) updateOmsPendingBadges(e.detail.count);
    });
    async function pollGlobalOmsCount() {
        try {
            const apiBase = (window.PACHIN_AUTH_CONTEXT && window.PACHIN_AUTH_CONTEXT.apiBaseUrl) || '';
            if (!apiBase) return;
            const headers = { 'X-Api-Key': <?= json_encode(UI_API_KEY) ?> };
            <?php if (!empty($_SESSION['oms_sandbox_mode'])): ?>
            headers['X-OMS-SANDBOX'] = '1';
            <?php endif; ?>
            const res = await fetch(`${apiBase}/oms/hub_summary.php`, { headers });
            if (!res.ok) return;
            const data = await res.json();
            if (data && data.success && data.counts) {
                updateOmsPendingBadges(data.counts.pack_pending_total ?? 0);
            }
        } catch (e) {}
    }
    document.addEventListener('DOMContentLoaded', () => {
        if (window.location.pathname.indexOf('operator_desk.php') === -1) {
            pollGlobalOmsCount();
            setInterval(pollGlobalOmsCount, 30000);
        }
    });
})();
</script>
<?php endif; ?>
</body>
</html>