<?php
session_start();
require_once 'api_client.php';

// Check login status
$current_page = basename($_SERVER['PHP_SELF']);
if (!isset($_SESSION['user_logged_in']) && $current_page !== 'login.php') {
    header('Location: login.php');
    exit();
}

// --- Permission helper with fallback mapping ---
function user_has_permission($required_perm, $user_permissions, $user_role_slug) {
    // Super admin has all permissions
    if ($user_role_slug === 'admin') {
        return true;
    }
    
    // Direct match
    if (in_array($required_perm, $user_permissions)) {
        return true;
    }
    
    // Fallback mapping for backward compatibility
    $fallback_map = [
        'base_info_manage' => ['category_manage', 'warehouse_manage'],
        'bulk_operations'  => ['product_manage', 'stock_adjust'],
        'dashboard_view'   => ['product_manage', 'order_manage'], // fallback for older roles
    ];
    
    if (isset($fallback_map[$required_perm])) {
        foreach ($fallback_map[$required_perm] as $fallback_perm) {
            if (in_array($fallback_perm, $user_permissions)) {
                return true;
            }
        }
    }
    
    return false;
}

// --- Retrieve user permissions and role from session (compatible with existing code) ---
$user_permissions = $_SESSION['user_permissions'] ?? [];
$user_role_slug   = $_SESSION['user_role'] ?? '';   // Expects string like 'admin', 'manager', etc.

// --- Define menu items (supports nested submenus) ---
$menu_items = [
    [
        'href'       => 'index.php',
        'icon'       => 'bi-grid-fill',
        'title'      => 'داشبورد',
        'permission' => 'dashboard_view'
    ],
    [
        'href'       => 'products.php',
        'icon'       => 'bi-receipt',
        'title'      => 'جستجوی سریع',
        'permission' => 'product_search'
    ],
    [
        'href'       => 'variant_form_legacy.php',
        'icon'       => 'bi-plus-circle-dotted',
        'title'      => 'ایجاد محصول',
        'permission' => 'product_create'
    ],
    [
        'title'      => 'مدیریت اطلاعات پایه',
        'icon'       => 'bi-database-fill',
        'permission' => 'base_info_manage',
        'submenu'    => [
            ['href' => 'brands.php',     'title' => 'مدیریت برندها',        'permission' => 'base_info_manage'],
            ['href' => 'models.php',     'title' => 'مدیریت مدل‌ها',        'permission' => 'base_info_manage'],
            ['href' => 'colors.php',     'title' => 'مدیریت رنگ‌ها',        'permission' => 'base_info_manage'],
            ['href' => 'tags.php',       'title' => 'مدیریت تگ‌ها',          'permission' => 'base_info_manage'],
            ['href' => 'categories.php', 'title' => 'مدیریت دسته‌بندی‌ها',   'permission' => 'category_manage'],
            ['href' => 'warehouses.php', 'title' => 'مدیریت انبارها',        'permission' => 'warehouse_manage'],
        ]
    ],
    [
        'title'      => 'عملیات گروهی',
        'icon'       => 'bi-collection-fill',
        'permission' => 'bulk_operations',
        'submenu'    => [
            ['href' => 'bulk_entry.php',            'title' => 'ثبت ورودی گروهی',          'permission' => 'bulk_entry'],
            ['href' => 'products.php',              'title' => 'جستجوی محصولات',          'permission' => 'product_search'],
            ['href' => 'stock_adjustment_form.php', 'title' => 'اصلاح موجودی',            'permission' => 'stock_adjust'],
            ['href' => 'stock_take_wizard.php',     'title' => 'انبارگردانی (موبایل)',    'permission' => 'stock_adjust'],
            ['href' => 'stock_take_wizard_v2.php',  'title' => 'انبارگردانی ۲ (لمسی)',     'permission' => 'stock_adjust'],
            ['href' => 'inventory_history.php',     'title' => 'تاریخچه موجودی',          'permission' => 'product_search'],
            ['href' => 'price_updater.php',         'title' => 'آپدیت گروهی قیمت',        'permission' => 'price_update'],
        ]
    ],
    [
        'title'      => 'مدیریت عمده‌فروشی',
        'icon'       => 'bi-shop-window',
        'permission' => 'bulk_operations',
        'submenu'    => [
            ['href' => 'warehouse_panel.php',       'title' => 'پنل انبار (LPN)',          'permission' => 'warehouse_manage'],
            ['href' => 'bulk_products.php',         'title' => 'محصولات عمده',             'permission' => 'bulk_operations'],
            ['href' => 'currency_dashboard.php',    'title' => 'داشبورد نرخ ارز',          'permission' => 'bulk_operations'],
            ['href' => 'admin_families.php',        'title' => 'خانواده‌ها و قیمت‌گذاری',   'permission' => 'bulk_operations'],
            ['href' => 'inventory_report.php',      'title' => 'گزارش موجودی بسته‌ها',     'permission' => 'bulk_operations'],
            ['href' => 'wholesale_sync_queue.php',  'title' => 'صف عمده → ووکامرس',        'permission' => 'queue_manage'],
        ]
    ],
    [
        'title'      => 'اتصالات و تنظیمات',
        'icon'       => 'bi-gear-fill',
        'permission' => 'settings_manage',
        'submenu'    => [
            ['href' => 'telegram_channels.php',     'title' => 'مدیریت تلگرام',            'permission' => 'settings_manage'],
            ['href' => 'telegram_users.php',        'title' => 'کاربران ربات',              'permission' => 'users_manage'],
            ['href' => 'category_mapping.php',      'title' => 'اتصال دسته‌بندی‌ها',        'permission' => 'settings_manage'],
            ['href' => 'attribute_mapping.php',     'title' => 'اتصال ویژگی‌ها',            'permission' => 'settings_manage'],
            ['href' => 'queue.php',                 'title' => 'صف همگام سازی',             'permission' => 'queue_manage'],
            ['href' => 'woocommerce_queue.php',     'title' => 'صف ووکامرس',                'permission' => 'queue_manage'],
            ['href' => 'roles.php',                 'title' => 'مدیریت نقش‌ها',             'permission' => 'users_manage'],
            ['href' => 'users.php',                 'title' => 'مدیریت کاربران',            'permission' => 'users_manage'],
            ['href' => 'events_log.php',            'title' => 'لاگ رویدادها',              'permission' => 'logs_view'],
        ]
    ],
    [
        'href'       => 'orders.php',
        'icon'       => 'bi-cart-check-fill',
        'title'      => 'مدیریت سفارشات',
        'permission' => 'orders_manage'
    ],
    [
        'href'       => 'manual_invoices.php',
        'icon'       => 'bi-receipt',
        'title'      => 'فاکتور دستی',
        'permission' => 'orders_manage'
    ],
];

/**
 * Renders navigation menu (flat or nested) respecting user permissions.
 * Signature MUST remain unchanged for backward compatibility.
 *
 * @param array  $items            Menu items (flat or with 'submenu' key)
 * @param string $current_page     Current script name (basename)
 * @param array  $user_permissions List of user permission slugs
 * @param string $user_role_slug   User role slug (e.g., 'admin')
 */
function render_menu($items, $current_page, $user_permissions, $user_role_slug) {
    $submenu_counter = 0;
    
    foreach ($items as $item) {
        // Check permission using fallback-aware helper
        $has_access = user_has_permission($item['permission'] ?? '', $user_permissions, $user_role_slug);
        if (!$has_access) continue;
        
        // --- Nested menu (with submenu) ---
        if (isset($item['submenu']) && is_array($item['submenu'])) {
            $submenu_counter++;
            $submenu_id   = 'submenu-' . $submenu_counter;
            $is_open      = false;
            $child_html   = '';
            
            foreach ($item['submenu'] as $sub) {
                $sub_has_access = user_has_permission($sub['permission'] ?? '', $user_permissions, $user_role_slug);
                if (!$sub_has_access) continue;
                
                $active_class = ($current_page === $sub['href']) ? 'active text-white' : '';
                if ($current_page === $sub['href']) $is_open = true;
                
                $child_html .= '<a href="' . htmlspecialchars($sub['href']) . '" class="nav-link ps-4 ' . $active_class . '">';
                $child_html .= '<i class="bi bi-circle small me-2" style="font-size:6px"></i>' . htmlspecialchars($sub['title']) . '</a>';
            }
            
            if (!empty($child_html)) {
                $collapsed = $is_open ? '' : 'collapsed';
                $show      = $is_open ? 'show' : '';
                echo '<a class="nav-link d-flex align-items-center justify-content-between ' . $collapsed . '" data-bs-toggle="collapse" href="#' . $submenu_id . '">';
                echo '<span><i class="bi ' . $item['icon'] . '"></i> ' . htmlspecialchars($item['title']) . '</span>';
                echo '<i class="bi bi-chevron-down small"></i></a>';
                echo '<div class="collapse ' . $show . '" id="' . $submenu_id . '"><nav class="nav flex-column">' . $child_html . '</nav></div>';
            }
        } 
        // --- Flat menu item ---
        else {
            $active_class = ($current_page === $item['href']) ? 'active' : '';
            echo '<a href="' . htmlspecialchars($item['href']) . '" class="nav-link ' . $active_class . '">';
            echo '<i class="bi ' . $item['icon'] . '"></i> ' . htmlspecialchars($item['title']) . '</a>';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    
    <!-- PWA & Theme -->
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#1E2A5E">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="assets/icon-192.png">
    
    <title>پنل مدیریت پاچین</title>
    
    <!-- Fonts & Icons (Local) -->
    <link href="assets/css/vazir.css" rel="stylesheet" type="text/css" />
    <link href="assets/css/bootstrap-icons.min.css" rel="stylesheet">
    <link href="assets/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/animate.min.css"/>
    
    <script>
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', () => {
                navigator.serviceWorker.register('sw.js').catch(err => console.log('SW failed:', err));
            });
        }
    </script>
    
    <style>
        /* ---------- Global ---------- */
        body {
            background: linear-gradient(145deg, #f4f7fc 0%, #eef2f5 100%);
            font-family: 'Vazirmatn', 'Vazir', sans-serif;
            padding-bottom: 80px;
            overflow-x: hidden;
        }
        
        /* ---------- Modern Glassmorphic Cards ---------- */
        .card {
            border: none;
            border-radius: 28px;
            background: rgba(255, 255, 255, 0.92);
            backdrop-filter: blur(12px);
            box-shadow: 0 15px 35px rgba(0, 0, 0, 0.05);
            transition: all 0.35s cubic-bezier(0.2, 0.9, 0.4, 1.1);
            overflow: hidden;
        }
        .card:hover {
            transform: translateY(-6px);
            box-shadow: 0 25px 40px rgba(0, 0, 0, 0.1);
        }
        .card-header {
            background: rgba(0, 0, 0, 0.02);
            border-bottom: 1px solid rgba(0, 0, 0, 0.05);
            font-weight: 700;
            padding: 1rem 1.5rem;
        }
        
        /* ---------- Gradient Buttons ---------- */
        .btn-primary {
            background: linear-gradient(105deg, #2A3F6E 0%, #4A6FA5 100%);
            border: none;
            border-radius: 40px;
            box-shadow: 0 8px 18px rgba(42, 63, 110, 0.2);
            transition: 0.2s;
        }
        .btn-primary:hover {
            transform: scale(0.97);
            background: linear-gradient(105deg, #1F2F52 0%, #3A5A8A 100%);
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
        }
        .btn-success {
            background: linear-gradient(105deg, #0F5C5C 0%, #1F8A6E 100%);
            border: none;
            border-radius: 40px;
        }
        
        /* ---------- Form Elements ---------- */
        .form-control, .form-select {
            border-radius: 20px;
            border: 1px solid #e2e8f0;
            padding: 0.7rem 1rem;
            background-color: #ffffff;
            transition: all 0.2s;
        }
        .form-control:focus, .form-select:focus {
            border-color: #2A3F6E;
            box-shadow: 0 0 0 4px rgba(42, 63, 110, 0.15);
        }
        
        /* ---------- Mobile Bottom Navigation (Glass) ---------- */
        .mobile-bottom-nav {
            position: fixed;
            bottom: 0;
            left: 0;
            width: 100%;
            height: 75px;
            background: rgba(255, 255, 255, 0.88);
            backdrop-filter: blur(20px);
            border-top: 1px solid rgba(255,255,240,0.4);
            box-shadow: 0 -8px 25px rgba(0, 0, 0, 0.05);
            display: grid;
            grid-template-columns: repeat(5, 1fr);
            align-items: center;
            z-index: 1060;
            padding-bottom: env(safe-area-inset-bottom);
        }
        .mobile-nav-item {
            color: #6c7a8e;
            text-align: center;
            text-decoration: none;
            font-size: 0.7rem;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            transition: all 0.2s;
        }
        .mobile-nav-item i {
            font-size: 1.6rem;
            margin-bottom: 3px;
            transition: transform 0.25s cubic-bezier(0.34, 1.2, 0.64, 1);
        }
        .mobile-nav-item.active {
            color: #2A3F6E;
            font-weight: 600;
        }
        .mobile-nav-item.active i {
            transform: translateY(-5px);
            text-shadow: 0 6px 12px rgba(42, 63, 110, 0.25);
        }
        
        /* Floating Action Button (FAB) */
        .mobile-fab {
            width: 58px;
            height: 58px;
            background: radial-gradient(circle at 30% 20%, #FF6B6B, #C92A2A);
            border-radius: 30px;
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 10px 25px rgba(201, 42, 42, 0.4);
            margin: -32px auto 0 auto;
            border: 3px solid #fef9f0;
            transition: 0.2s;
        }
        .mobile-fab i {
            font-size: 2rem;
            color: white;
            margin: 0;
        }
        .mobile-fab:active { transform: scale(0.94); }
        
        /* ---------- Desktop Sidebar (Premium Dark) ---------- */
        @media (min-width: 992px) {
            .main-container { display: flex; }
            .sidebar-container {
                width: 280px;
                height: 100vh;
                position: fixed;
                top: 0;
                right: 0;
                background: linear-gradient(145deg, #1E2A47 0%, #0F172A 100%);
                box-shadow: -6px 0 25px rgba(0, 0, 0, 0.12);
                z-index: 1020;
            }
            .content-container {
                margin-right: 280px;
                flex: 1;
                padding: 30px 35px;
            }
            .mobile-header, .mobile-bottom-nav { display: none !important; }
            body { padding-bottom: 0; }
        }
        
        /* ---------- Mobile Header & Offcanvas ---------- */
        @media (max-width: 991.98px) {
            .sidebar-container { display: none; }
            .content-container { padding: 20px 16px; padding-top: 85px; }
            .mobile-header {
                background: rgba(255, 255, 245, 0.96);
                backdrop-filter: blur(12px);
                border-bottom: 1px solid rgba(0,0,0,0.05);
            }
            .navbar-brand {
                font-weight: 800;
                color: #1E2A47 !important;
            }
            .offcanvas {
                background: #1E2A47;
                color: white;
            }
            .offcanvas .nav-link {
                color: #CFD9F0;
                border-radius: 14px;
                margin: 4px 0;
            }
            .offcanvas .nav-link.active {
                background: #2D3B5F;
                color: white;
            }
        }
        
        /* Sidebar links styling */
        .sidebar .nav-link {
            border-radius: 16px;
            margin: 5px 12px;
            color: #B9C7E0;
            padding: 10px 16px;
            transition: all 0.2s;
        }
        .sidebar .nav-link:hover,
        .sidebar .nav-link.active {
            background: rgba(255, 255, 255, 0.08);
            color: white;
            transform: translateX(-4px);
        }
        
        /* Scrollbar */
        .custom-scrollbar::-webkit-scrollbar {
            width: 5px;
        }
        .custom-scrollbar::-webkit-scrollbar-track {
            background: #2D3A5E;
        }
        .custom-scrollbar::-webkit-scrollbar-thumb {
            background: #6A7FA0;
            border-radius: 10px;
        }
    </style>
</head>
<body class="animate__animated animate__fadeIn">

<!-- Mobile Header (Sticky) -->
<nav class="navbar fixed-top mobile-header d-lg-none">
    <div class="container-fluid d-flex justify-content-between align-items-center">
        <a class="navbar-brand d-flex align-items-center gap-2" href="index.php">
            <div style="width: 38px; height: 38px; background: linear-gradient(135deg, #2A3F6E, #5B7FB0); border-radius: 14px; display:flex; align-items:center; justify-content:center; color:white; font-weight:800;">P</div>
            <span style="font-size: 1.2rem;">پاچین</span>
        </a>
        <button class="btn btn-link text-dark p-0" type="button" data-bs-toggle="offcanvas" data-bs-target="#offcanvasSidebar">
            <i class="bi bi-list fs-1"></i>
        </button>
    </div>
</nav>

<!-- Mobile Bottom Navigation (with FAB) -->
<nav class="mobile-bottom-nav d-lg-none">
    <a href="index.php" class="mobile-nav-item <?php echo ($current_page == 'index.php') ? 'active' : ''; ?>">
        <i class="bi bi-grid-fill"></i>
        <span>داشبورد</span>
    </a>
    <a href="products.php" class="mobile-nav-item <?php echo ($current_page == 'products.php') ? 'active' : ''; ?>">
        <i class="bi bi-box-seam"></i>
        <span>محصولات</span>
    </a>
    
    <!-- Main FAB Action -->
    <a href="variant_form_legacy.php" class="mobile-nav-item">
        <div class="mobile-fab">
            <i class="bi bi-plus-lg"></i>
        </div>
    </a>
    
    <a href="orders.php" class="mobile-nav-item <?php echo ($current_page == 'orders.php') ? 'active' : ''; ?>">
        <i class="bi bi-cart-check-fill"></i>
        <span>سفارشات</span>
    </a>
    
    <?php if ($user_role_slug === 'admin' || in_array('users_manage', $user_permissions)): ?>
    <a href="users.php" class="mobile-nav-item <?php echo ($current_page == 'users.php') ? 'active' : ''; ?>">
        <i class="bi bi-person-badge"></i>
        <span>کاربران</span>
    </a>
    <?php else: ?>
    <a href="stock_adjustment_form.php" class="mobile-nav-item <?php echo ($current_page == 'stock_adjustment_form.php') ? 'active' : ''; ?>">
        <i class="bi bi-clipboard-data"></i>
        <span>موجودی</span>
    </a>
    <?php endif; ?>
</nav>

<!-- Main Layout: Desktop Sidebar + Content -->
<div class="main-container">
    <!-- Desktop Sidebar (always visible on lg+) -->
    <div class="sidebar-container d-none d-lg-block">
        <div class="sidebar vh-100 d-flex flex-column pt-4">
            <div class="px-3 mb-5 d-flex align-items-center gap-3">
                <div style="width: 48px; height: 48px; background: linear-gradient(145deg, #5B7FB0, #2A3F6E); border-radius: 16px; display:flex; align-items:center; justify-content:center; color:white; font-weight:bold; font-size:1.3rem;">P</div>
                <div>
                    <h5 class="text-white mb-0 fw-bold">پاچین</h5>
                    <small class="text-white-50" style="font-size: 0.7rem;">مدیریت هوشمند</small>
                </div>
            </div>
            <div class="flex-grow-1 overflow-auto custom-scrollbar">
                <nav class="nav flex-column px-2">
                    <?php render_menu($menu_items, $current_page, $user_permissions, $user_role_slug); ?>
                </nav>
            </div>
            <div class="p-3 mt-auto border-top border-light">
                <div class="d-flex align-items-center gap-2 mb-3 text-white-50 small">
                    <i class="bi bi-person-circle"></i> <?php echo htmlspecialchars($_SESSION['full_name'] ?? 'کاربر'); ?>
                </div>
                <a href="logout.php" class="btn btn-outline-light btn-sm w-100 rounded-pill">خروج</a>
            </div>
        </div>
    </div>

    <!-- Mobile Offcanvas (Full Menu) -->
    <div class="offcanvas offcanvas-end" tabindex="-1" id="offcanvasSidebar">
        <div class="offcanvas-header border-bottom">
            <h5 class="offcanvas-title text-white">منوی اصلی</h5>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas"></button>
        </div>
        <div class="offcanvas-body">
            <nav class="nav flex-column">
                <?php render_menu($menu_items, $current_page, $user_permissions, $user_role_slug); ?>
            </nav>
            <hr class="bg-white-50">
            <a href="logout.php" class="btn btn-danger w-100 rounded-pill mt-3"><i class="bi bi-box-arrow-left"></i> خروج</a>
        </div>
    </div>

    <!-- Dynamic Content Wrapper -->
    <div class="content-container" id="main-app-content">
        <div class="container-fluid px-0 px-lg-2">
            <?php
            // Display session flash messages
            if (isset($_SESSION['message'])) {
                echo '<div class="alert alert-' . ($_SESSION['message_type'] ?? 'info') . ' alert-dismissible fade show shadow-sm border-0 rounded-4 animate__animated animate__fadeInDown" role="alert">';
                echo htmlspecialchars($_SESSION['message']);
                echo '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>';
                unset($_SESSION['message']);
                unset($_SESSION['message_type']);
            }
            ?>