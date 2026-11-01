<?php
session_start();
require_once 'api_client.php';

// Check if user is logged in
$current_page = basename($_SERVER['PHP_SELF']);
if (!isset($_SESSION['user_logged_in']) && $current_page !== 'login.php') {
    header('Location: login.php');
    exit();
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    
    <!-- PWA Settings -->
    <!-- <link rel="manifest" href="manifest.json"> -->
    <meta name="theme-color" content="#343a40">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="assets/icon-192.png">
    
    <title>پنل مدیریت پاچین</title>
    
    <!-- Fonts & Icons (Local) -->
    <link href="assets/css/vazir.css" rel="stylesheet" type="text/css" />
    <link href="assets/css/bootstrap-icons.min.css" rel="stylesheet">
    
    <!-- Local Assets -->
    <link href="assets/css/bootstrap.min.css" rel="stylesheet">
    
    <!-- Animate.css -->
    <link rel="stylesheet" href="assets/css/animate.min.css"/>

    <script>
 //       if ('serviceWorker' in navigator) {
 //           window.addEventListener('load', () => {
 //               navigator.serviceWorker.register('sw.js').catch(err => console.log('SW failed:', err));
 //          });
 //       }
    </script>
    <style>
        /* --- Global Typography & Base --- */
        body {
            background-color: #f0f2f5;
            font-family: 'Vazirmatn', sans-serif;
            padding-bottom: 80px; /* Space for bottom nav */
            overflow-x: hidden;
        }
        
        /* --- Modern Cards (Fantasy Style) --- */
        .card {
            border: none;
            border-radius: 20px;
            box-shadow: 0 10px 20px rgba(0,0,0,0.05);
            transition: all 0.3s cubic-bezier(0.25, 0.8, 0.25, 1);
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(10px);
            margin-bottom: 20px;
            overflow: hidden;
        }
        .card:hover {
            transform: translateY(-5px);
            box-shadow: 0 15px 30px rgba(0,0,0,0.1);
        }
        .card-header {
            background: transparent;
            border-bottom: 1px solid rgba(0,0,0,0.05);
            font-weight: bold;
            padding: 15px 20px;
            color: #495057;
        }

        /* --- Gradient Buttons --- */
        .btn-primary {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            border: none;
            box-shadow: 0 4px 15px rgba(118, 75, 162, 0.4);
            border-radius: 12px;
            transition: all 0.2s;
        }
        .btn-primary:hover, .btn-primary:active {
            background: linear-gradient(135deg, #764ba2 0%, #667eea 100%);
            transform: scale(0.98);
            box-shadow: 0 2px 10px rgba(118, 75, 162, 0.3);
        }
        
        .btn-success {
            background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
            border: none;
            box-shadow: 0 4px 15px rgba(56, 239, 125, 0.4);
            border-radius: 12px;
        }

        /* --- Inputs --- */
        .form-control, .form-select {
            border-radius: 12px;
            border: 1px solid #e0e0e0;
            padding: 10px 15px;
            background-color: #f9f9f9;
            transition: all 0.2s;
        }
        .form-control:focus, .form-select:focus {
            background-color: #fff;
            box-shadow: 0 0 0 4px rgba(118, 75, 162, 0.1);
            border-color: #764ba2;
        }

        /* --- Mobile Bottom Navigation (Glassmorphism) --- */
        .mobile-bottom-nav {
            position: fixed;
            bottom: 0;
            left: 0;
            width: 100%;
            height: 70px;
            background: rgba(255, 255, 255, 0.85);
            backdrop-filter: blur(15px);
            -webkit-backdrop-filter: blur(15px);
            border-top: 1px solid rgba(255,255,255,0.3);
            box-shadow: 0 -5px 20px rgba(0,0,0,0.05);
            display: grid;
            grid-template-columns: repeat(5, 1fr);
            align-items: center;
            z-index: 1050;
            padding-bottom: env(safe-area-inset-bottom); /* iOS safe area */
        }
        
        .mobile-nav-item {
            color: #adb5bd;
            text-align: center;
            text-decoration: none;
            font-size: 0.75rem;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            height: 100%;
            transition: all 0.3s;
            position: relative;
        }
        
        .mobile-nav-item i {
            font-size: 1.5rem;
            display: block;
            margin-bottom: 2px;
            transition: all 0.3s cubic-bezier(0.68, -0.55, 0.265, 1.55);
        }
        
        .mobile-nav-item.active {
            color: #764ba2;
            font-weight: bold;
        }
        
        .mobile-nav-item.active i {
            transform: translateY(-5px);
            text-shadow: 0 5px 10px rgba(118, 75, 162, 0.3);
        }

        /* Floating Action Button (FAB) in Bottom Nav */
        .mobile-fab {
            width: 55px;
            height: 55px;
            background: linear-gradient(135deg, #ff416c, #ff4b2b);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            box-shadow: 0 5px 15px rgba(255, 75, 43, 0.4);
            margin: -35px auto 0 auto; /* Pop out effect & Center */
            border: 4px solid #f0f2f5; /* Merge with bg */
        }
        .mobile-fab i { margin: 0; font-size: 1.8rem; color: white; }

        /* --- Desktop Layout --- */
        @media (min-width: 992px) {
            .main-container { display: flex; }
            .sidebar-container {
                width: 260px; height: 100vh; position: fixed; top: 0; right: 0;
                background: #212529; /* Darker */
                box-shadow: -5px 0 20px rgba(0,0,0,0.1);
            }
            .content-container { margin-right: 260px; flex-grow: 1; padding: 30px; }
            .mobile-header, .mobile-bottom-nav { display: none !important; }
            body { padding-bottom: 0; }
        }

        /* --- Mobile Specifics --- */
        @media (max-width: 991.98px) {
            .sidebar-container { display: none; }
            .content-container { padding: 15px; padding-top: 70px; }
            .mobile-header {
                background: rgba(255, 255, 255, 0.95) !important;
                backdrop-filter: blur(10px);
                box-shadow: 0 2px 10px rgba(0,0,0,0.05);
                border-bottom: none;
            }
            .navbar-brand { color: #333 !important; font-weight: bold; }
            .navbar-toggler { border: none; color: #333 !important; }
            .navbar-toggler-icon { background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 30 30'%3e%3cpath stroke='rgba(0, 0, 0, 0.8)' stroke-linecap='round' stroke-miterlimit='10' stroke-width='2' d='M4 7h22M4 15h22M4 23h22'/%3e%3c/svg%3e") !important; }
            
            /* Transform Tables to Cards on Mobile */
            .table-responsive-card thead { display: none; }
            .table-responsive-card tbody, .table-responsive-card tr, .table-responsive-card td { display: block; width: 100%; }
            .table-responsive-card tr {
                margin-bottom: 15px;
                background: #fff;
                border-radius: 15px;
                box-shadow: 0 2px 8px rgba(0,0,0,0.05);
                padding: 10px;
            }
            .table-responsive-card td {
                text-align: left;
                padding: 8px 5px;
                border-bottom: 1px solid #eee;
                display: flex;
                justify-content: space-between;
                align-items: center;
            }
            .table-responsive-card td:last-child { border-bottom: none; justify-content: flex-end; gap: 5px; }
            .table-responsive-card td::before {
                content: attr(data-label);
                font-weight: bold;
                color: #6c757d;
                font-size: 0.9rem;
            }
        }
        
        /* Sidebar Item Styles */
        .sidebar .nav-link {
            border-radius: 10px;
            margin: 0 10px 5px 10px;
            color: #ced4da;
        }
        .sidebar .nav-link:hover, .sidebar .nav-link.active {
            background: rgba(255,255,255,0.1);
            color: #fff;
            transform: translateX(-5px);
        }
    </style>
</head>
<body class="animate__animated animate__fadeIn">

<?php
// --- Sidebar Menu Items with Permission-Based Access Control ---
// Mapping permissions to menu items based on 'role_form.php' definitions
$menu_items = [
    [
        'href' => 'index.php', 
        'icon' => 'bi-grid-fill', 
        'title' => 'داشبورد', 
        'permission' => 'dashboard_view'
    ],
    [
        'href' => 'variant_form_legacy.php', 
        'icon' => 'bi-plus-circle-dotted', 
        'title' => 'ایجاد محصول', 
        'permission' => 'product_create'
    ],
    [
        'title' => 'مدیریت اطلاعات پایه',
        'icon' => 'bi-database-fill',
        'permission' => 'base_info_manage',
        'submenu' => [
            ['href' => 'brands.php', 'title' => 'مدیریت برندها', 'permission' => 'base_info_manage'],
            ['href' => 'models.php', 'title' => 'مدیریت مدل‌ها', 'permission' => 'base_info_manage'],
            ['href' => 'colors.php', 'title' => 'مدیریت رنگ‌ها', 'permission' => 'base_info_manage'],
            ['href' => 'tags.php', 'title' => 'مدیریت تگ‌ها', 'permission' => 'base_info_manage'],
            ['href' => 'categories.php', 'title' => 'مدیریت دسته‌بندی‌ها', 'permission' => 'category_manage'],
            ['href' => 'warehouses.php', 'title' => 'مدیریت انبارها', 'permission' => 'warehouse_manage'],
        ]
    ],
    [
        'title' => 'عملیات گروهی',
        'icon' => 'bi-collection-fill',
        'permission' => 'bulk_operations',
        'submenu' => [
            ['href' => 'bulk_entry.php', 'title' => 'ثبت ورودی گروهی', 'permission' => 'bulk_entry'],
            ['href' => 'products.php', 'title' => 'جستجوی محصولات', 'permission' => 'product_search'],
            ['href' => 'stock_adjustment_form.php', 'title' => 'اصلاح موجودی', 'permission' => 'stock_adjust'],
            ['href' => 'stock_take_wizard.php', 'title' => 'انبارگردانی (موبایل)', 'permission' => 'stock_adjust'],
            ['href' => 'stock_take_wizard_v2.php', 'title' => 'انبارگردانی ۲ (لمسی)', 'permission' => 'stock_adjust'],
            ['href' => 'inventory_history.php', 'title' => 'تاریخچه موجودی', 'permission' => 'product_search'],
            ['href' => 'price_updater.php', 'title' => 'آپدیت گروهی قیمت', 'permission' => 'price_update'],
        ]
    ],
    [
        'title' => 'مدیریت عمده‌فروشی',
        'icon' => 'bi-shop-window',
        'permission' => 'bulk_operations',
        'submenu' => [
            ['href' => 'warehouse_panel.php', 'title' => 'پنل انبار (LPN)', 'permission' => 'warehouse_manage'],
            ['href' => 'bulk_products.php', 'title' => 'محصولات عمده', 'permission' => 'bulk_operations'],
            ['href' => 'currency_dashboard.php', 'title' => 'داشبورد نرخ ارز', 'permission' => 'bulk_operations'],
            ['href' => 'admin_families.php', 'title' => 'خانواده‌ها و قیمت‌گذاری', 'permission' => 'bulk_operations'],
            ['href' => 'inventory_report.php', 'title' => 'گزارش موجودی بسته‌ها', 'permission' => 'bulk_operations'],
            ['href' => 'wholesale_sync_queue.php', 'title' => 'صف عمده → ووکامرس', 'permission' => 'queue_manage'],
        ]
    ],
    [
        'title' => 'اتصالات و تنظیمات',
        'icon' => 'bi-gear-fill',
        'permission' => 'settings_manage',
        'submenu' => [
            ['href' => 'telegram_channels.php', 'title' => 'مدیریت تلگرام', 'permission' => 'settings_manage'], 
            ['href' => 'telegram_users.php', 'title' => 'کاربران ربات', 'permission' => 'users_manage'], // New Link
            ['href' => 'category_mapping.php', 'title' => 'اتصال دسته‌بندی‌ها', 'permission' => 'settings_manage'],
            ['href' => 'attribute_mapping.php', 'title' => 'اتصال ویژگی‌ها', 'permission' => 'settings_manage'],
            ['href' => 'queue.php', 'title' => 'صف همگام سازی', 'permission' => 'queue_manage'], // Assuming queue_manage exists or falls under settings
            ['href' => 'woocommerce_queue.php', 'title' => 'صف ووکامرس', 'permission' => 'queue_manage'],

            ['href' => 'roles.php', 'title' => 'مدیریت نقش‌ها', 'permission' => 'users_manage'],
            ['href' => 'users.php', 'title' => 'مدیریت کاربران', 'permission' => 'users_manage'],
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
        'href' => 'manual_invoices.php', 
        'icon' => 'bi-receipt', 
        'title' => 'فاکتور دستی', 
        'permission' => 'orders_manage'
    ],
];

// Get current user permissions and role
$user_permissions = $_SESSION['user_permissions'] ?? [];
$user_role_slug = $_SESSION['user_role'] ?? '';

// --- Function to render menu ---
function render_menu($items, $current_page, $user_permissions, $user_role_slug) {
    $menu_id_counter = 0;
    $is_super_admin = ($user_role_slug === 'admin');

    foreach ($items as $item) {
        // Check permission (or if user is super admin)
        $has_access = $is_super_admin || (isset($item['permission']) && in_array($item['permission'], $user_permissions));
        
        if (!$has_access) continue;

        if (isset($item['submenu'])) {
            $menu_id_counter++;
            $submenu_id = 'submenu-' . $menu_id_counter;
            $is_open = false;
            $child_html = '';
            
            foreach ($item['submenu'] as $sub) {
                $sub_has_access = $is_super_admin || (isset($sub['permission']) && in_array($sub['permission'], $user_permissions));
                if (!$sub_has_access) continue;

                $active_class = ($current_page === $sub['href']) ? 'active text-white' : '';
                if ($current_page === $sub['href']) $is_open = true;
                $child_html .= '<a href="' . $sub['href'] . '" class="nav-link ps-4 ' . $active_class . '"><i class="bi bi-circle small me-2" style="font-size:6px"></i>' . $sub['title'] . '</a>';
            }

            if (!empty($child_html)) {
                $collapsed = $is_open ? '' : 'collapsed';
                $show = $is_open ? 'show' : '';
                echo '<a class="nav-link d-flex align-items-center justify-content-between ' . $collapsed . '" data-bs-toggle="collapse" href="#' . $submenu_id . '">';
                echo '<span><i class="bi ' . $item['icon'] . '"></i> ' . $item['title'] . '</span><i class="bi bi-chevron-down small"></i></a>';
                echo '<div class="collapse ' . $show . '" id="' . $submenu_id . '"><nav class="nav flex-column">' . $child_html . '</nav></div>';
            }
        } else {
            $active_class = ($current_page === $item['href']) ? 'active' : '';
            echo '<a href="' . $item['href'] . '" class="nav-link ' . $active_class . '"><i class="bi ' . $item['icon'] . '"></i> ' . $item['title'] . '</a>';
        }
    }
}
?>

<!-- Mobile Header (Top Bar) -->
<nav class="navbar fixed-top mobile-header">
    <div class="container-fluid d-flex justify-content-between align-items-center">
        <a class="navbar-brand d-flex align-items-center gap-2" href="index.php">
            <!-- Logo Placeholder -->
            <div style="width: 35px; height: 35px; background: linear-gradient(45deg, #667eea, #764ba2); border-radius: 10px; display:flex; align-items:center; justify-content:center; color:white; font-weight:bold;">P</div>
            <span style="font-size: 1.1rem;">پاچین</span>
        </a>
        <button class="btn btn-link text-dark p-0" type="button" data-bs-toggle="offcanvas" data-bs-target="#offcanvasSidebar">
            <i class="bi bi-list fs-1"></i>
        </button>
    </div>
</nav>

<!-- Mobile Bottom Navigation (The Fantasy Element) -->
<nav class="mobile-bottom-nav d-lg-none">
    <a href="index.php" class="mobile-nav-item <?php echo ($current_page == 'index.php') ? 'active' : ''; ?>">
        <i class="bi bi-grid"></i>
        <span>داشبورد</span>
    </a>
    <a href="products.php" class="mobile-nav-item <?php echo ($current_page == 'products.php') ? 'active' : ''; ?>">
        <i class="bi bi-box-seam"></i>
        <span>محصولات</span>
    </a>
    
    <!-- Floating Main Action Button -->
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

<div class="main-container">
    <!-- Desktop Sidebar -->
    <div class="sidebar-container d-none d-lg-block">
        <div class="sidebar vh-100 d-flex flex-column pt-3">
            <div class="px-3 mb-4 d-flex align-items-center gap-3">
                <div style="width: 45px; height: 45px; background: linear-gradient(45deg, #667eea, #764ba2); border-radius: 12px; display:flex; align-items:center; justify-content:center; color:white; font-weight:bold; font-size:1.2rem;">P</div>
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
            <div class="p-3 mt-auto border-top border-secondary">
                <div class="d-flex align-items-center gap-2 mb-2 text-white-50 small">
                    <i class="bi bi-person-circle"></i> <?php echo htmlspecialchars($_SESSION['full_name'] ?? 'کاربر'); ?>
                </div>
                <a href="logout.php" class="btn btn-outline-light btn-sm w-100 rounded-pill">خروج</a>
            </div>
        </div>
    </div>

    <!-- Mobile Offcanvas Sidebar (Full Menu) -->
    <div class="offcanvas offcanvas-end bg-dark text-white" tabindex="-1" id="offcanvasSidebar">
        <div class="offcanvas-header border-bottom border-secondary">
            <h5 class="offcanvas-title">منوی کامل</h5>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas"></button>
        </div>
        <div class="offcanvas-body">
            <nav class="nav flex-column">
                <?php render_menu($menu_items, $current_page, $user_permissions, $user_role_slug); ?>
            </nav>
            <hr class="text-white-50">
            <a href="logout.php" class="btn btn-danger w-100 rounded-pill"><i class="bi bi-power"></i> خروج</a>
        </div>
    </div>

    <!-- Main Content -->
    <div class="content-container" id="main-app-content">
        <div class="container-fluid">
<?php
// --- Display Session Messages ---
if (isset($_SESSION['message'])) {
    echo '<div class="alert alert-' . ($_SESSION['message_type'] ?? 'info') . ' alert-dismissible fade show shadow-sm border-0 rounded-3 animate__animated animate__bounceInRight" role="alert">';
    echo htmlspecialchars($_SESSION['message']);
    echo '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>';
    unset($_SESSION['message']);
    unset($_SESSION['message_type']);
}
?>