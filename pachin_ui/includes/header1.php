<?php
/**
 * header.php - نسخه بازطراحی شده با حفظ کامل سازگاری
 * تاریخ: ۱۴۰۴
 */

session_start();
require_once 'api_client.php'; // حفظ وابستگی اصلی

// بررسی لاگین کاربر (دقیقاً مانند فایل اصلی)
$current_page = basename($_SERVER['PHP_SELF']);
if (!isset($_SESSION['user_logged_in']) && $current_page !== 'login.php') {
    header('Location: login.php');
    exit();
}

// استخراج متغیرهای نشست (دقیقاً مانند فایل اصلی)
$user_permissions = $_SESSION['user_permissions'] ?? [];
$user_role_slug = $_SESSION['user_role'] ?? '';

// -------------------------------------------------------------------
// آرایه منوها (دقیقاً همان ساختار اصلی با کلیه زیرمنوها و دسترسی‌ها)
// -------------------------------------------------------------------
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
            ['href' => 'telegram_users.php', 'title' => 'کاربران ربات', 'permission' => 'users_manage'],
            ['href' => 'category_mapping.php', 'title' => 'اتصال دسته‌بندی‌ها', 'permission' => 'settings_manage'],
            ['href' => 'attribute_mapping.php', 'title' => 'اتصال ویژگی‌ها', 'permission' => 'settings_manage'],
            ['href' => 'queue.php', 'title' => 'صف همگام سازی', 'permission' => 'queue_manage'],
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

// -------------------------------------------------------------------
// تابع رندر منو با امضای کاملاً سازگار با فایل اصلی
// پارامترها: (آیتم‌ها, صفحه جاری, دسترسی‌ها, نقش کاربر)
// -------------------------------------------------------------------
function render_menu($items, $current_page, $user_permissions, $user_role_slug) {
    $is_super_admin = ($user_role_slug === 'admin');
    $output = '';

    foreach ($items as $item) {
        // بررسی دسترسی
        $has_access = $is_super_admin || (isset($item['permission']) && in_array($item['permission'], $user_permissions));
        if (!$has_access) continue;

        // آیتم دارای زیرمنو
        if (isset($item['submenu'])) {
            $submenu_html = '';
            $has_visible_sub = false;
            foreach ($item['submenu'] as $sub) {
                $sub_has_access = $is_super_admin || (isset($sub['permission']) && in_array($sub['permission'], $user_permissions));
                if (!$sub_has_access) continue;
                $has_visible_sub = true;
                $active_class = ($current_page === $sub['href']) ? 'active' : '';
                $submenu_html .= '<li class="submenu-item ' . $active_class . '">
                                    <a href="' . htmlspecialchars($sub['href']) . '" class="submenu-link">
                                        <i class="bi bi-circle small me-2"></i>
                                        <span>' . htmlspecialchars($sub['title']) . '</span>
                                    </a>
                                </li>';
            }
            if ($has_visible_sub) {
                $is_open = false;
                foreach ($item['submenu'] as $sub) {
                    if ($current_page === $sub['href']) {
                        $is_open = true;
                        break;
                    }
                }
                $open_class = $is_open ? 'open' : '';
                $output .= '<li class="menu-item has-submenu ' . $open_class . '">
                                <a href="#" class="menu-link">
                                    <i class="bi ' . $item['icon'] . '"></i>
                                    <span class="menu-text">' . htmlspecialchars($item['title']) . '</span>
                                    <i class="bi bi-chevron-down menu-arrow"></i>
                                </a>
                                <ul class="submenu">' . $submenu_html . '</ul>
                            </li>';
            }
        } else {
            // آیتم ساده
            $active_class = ($current_page === $item['href']) ? 'active' : '';
            $output .= '<li class="menu-item">
                            <a href="' . htmlspecialchars($item['href']) . '" class="menu-link ' . $active_class . '">
                                <i class="bi ' . $item['icon'] . '"></i>
                                <span class="menu-text">' . htmlspecialchars($item['title']) . '</span>
                            </a>
                        </li>';
        }
    }
    return $output;
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=yes">
    <title>پنل مدیریت پاچین</title>

    <!-- Bootstrap 5 RTL + آیکون‌ها -->
    <link href="assets/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/bootstrap-icons.min.css">
    
    <!-- فونت وزیرمتن (اختیاری) -->
    <link href="assets/css/vazir.css" rel="stylesheet" type="text/css" />
	    
    <!-- Animate.css -->
    <link rel="stylesheet" href="assets/css/animate.min.css"/>

    <style>
        :root {
            --sidebar-width: 280px;
            --header-height: 65px;
            --primary: #4f46e5;
            --primary-dark: #4338ca;
            --sidebar-bg: #1e1e2f;
            --sidebar-text: #a0a0c0;
            --sidebar-hover: #2d2d44;
            --active-bg: #4f46e5;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Vazirmatn', 'Segoe UI', system-ui, sans-serif;
            background: #f3f4f6;
            overflow-x: hidden;
        }

        /* هدر اصلی */
        .main-header {
            position: fixed;
            top: 0;
            right: 0;
            left: 0;
            height: var(--header-height);
            background: white;
            box-shadow: 0 1px 10px rgba(0,0,0,0.05);
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 1.5rem;
            z-index: 1030;
        }
        .menu-toggle {
            background: none;
            border: none;
            font-size: 1.6rem;
            cursor: pointer;
            color: #4b5563;
            display: flex;
            align-items: center;
            padding: 0.5rem;
            border-radius: 12px;
            transition: all 0.2s;
        }
        .menu-toggle:hover {
            background: #e5e7eb;
            color: var(--primary);
        }
        .user-badge {
            display: flex;
            align-items: center;
            gap: 0.8rem;
            background: #f9fafb;
            padding: 0.4rem 1rem;
            border-radius: 40px;
            cursor: pointer;
        }
        .user-avatar {
            width: 38px;
            height: 38px;
            background: linear-gradient(135deg, #4f46e5, #8b5cf6);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: bold;
            font-size: 1rem;
        }

        /* سایدبار دسکتاپ */
        .sidebar {
            position: fixed;
            top: var(--header-height);
            right: 0;
            width: var(--sidebar-width);
            height: calc(100vh - var(--header-height));
            background: var(--sidebar-bg);
            overflow-y: auto;
            transition: transform 0.25s ease;
            z-index: 1020;
            box-shadow: -2px 0 15px rgba(0,0,0,0.1);
        }
        .sidebar.collapsed {
            transform: translateX(100%);
        }
        .menu-list {
            list-style: none;
            padding: 1rem 0.75rem;
        }
        .menu-item {
            margin-bottom: 0.25rem;
        }
        .menu-link {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            padding: 0.7rem 1rem;
            color: var(--sidebar-text);
            text-decoration: none;
            border-radius: 14px;
            transition: all 0.2s;
            cursor: pointer;
        }
        .menu-link i {
            font-size: 1.2rem;
            width: 24px;
        }
        .menu-link .menu-text {
            flex: 1;
            font-size: 0.9rem;
        }
        .menu-arrow {
            transition: transform 0.2s;
        }
        .menu-item.has-submenu.open .menu-arrow {
            transform: rotate(-180deg);
        }
        .menu-link:hover {
            background: var(--sidebar-hover);
            color: white;
        }
        .menu-link.active {
            background: var(--active-bg);
            color: white;
        }
        .submenu {
            list-style: none;
            padding-right: 2rem;
            max-height: 0;
            overflow: hidden;
            transition: max-height 0.3s ease;
        }
        .menu-item.has-submenu.open .submenu {
            max-height: 600px;
        }
        .submenu-item {
            margin: 0.2rem 0;
        }
        .submenu-link {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.5rem 1rem;
            color: #b9b9d6;
            text-decoration: none;
            font-size: 0.85rem;
            border-radius: 12px;
            transition: all 0.2s;
        }
        .submenu-link i {
            font-size: 0.6rem;
        }
        .submenu-link:hover, .submenu-link.active {
            background: #2d2d44;
            color: white;
            padding-right: 1.2rem;
        }

        /* محتوای اصلی */
        .main-content {
            margin-top: var(--header-height);
            margin-right: var(--sidebar-width);
            padding: 1.5rem;
            transition: margin-right 0.25s ease;
            min-height: calc(100vh - var(--header-height));
        }
        .sidebar.collapsed ~ .main-content {
            margin-right: 0;
        }

        /* نوار پایین موبایل */
        .mobile-bottom-nav {
            position: fixed;
            bottom: 0;
            left: 0;
            width: 100%;
            background: rgba(255,255,255,0.95);
            backdrop-filter: blur(12px);
            display: none;
            grid-template-columns: repeat(5, 1fr);
            padding: 0.5rem 0 0.8rem;
            box-shadow: 0 -2px 12px rgba(0,0,0,0.05);
            z-index: 1040;
            border-top: 1px solid rgba(0,0,0,0.05);
        }
        .mobile-nav-item {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 0.2rem;
            text-decoration: none;
            color: #6b7280;
            font-size: 0.7rem;
            transition: all 0.2s;
        }
        .mobile-nav-item i {
            font-size: 1.4rem;
        }
        .mobile-nav-item.active {
            color: var(--primary);
            transform: translateY(-3px);
        }
        .mobile-fab {
            width: 52px;
            height: 52px;
            background: linear-gradient(135deg, #f43f5e, #e11d48);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-top: -20px;
            box-shadow: 0 5px 15px rgba(225,29,72,0.4);
        }
        .mobile-fab i {
            font-size: 1.8rem;
            color: white;
        }

        /* آف کانواس برای موبایل */
        .offcanvas-menu {
            background: var(--sidebar-bg) !important;
            color: white;
        }
        .offcanvas-menu .nav-link {
            color: var(--sidebar-text);
        }

        /* واکنشگرایی */
        @media (max-width: 992px) {
            .sidebar {
                transform: translateX(100%);
            }
            .sidebar.mobile-open {
                transform: translateX(0);
            }
            .main-content {
                margin-right: 0 !important;
                padding: 1rem;
                padding-bottom: 75px;
            }
            .mobile-bottom-nav {
                display: grid;
            }
        }
        @media (min-width: 993px) {
            .mobile-bottom-nav {
                display: none !important;
            }
        }

        /* اسکرول بار */
        .sidebar::-webkit-scrollbar {
            width: 5px;
        }
        .sidebar::-webkit-scrollbar-track {
            background: #2d2d44;
        }
        .sidebar::-webkit-scrollbar-thumb {
            background: #4f46e5;
            border-radius: 10px;
        }
    </style>
</head>
<body>

<!-- هدر بالا -->
<header class="main-header">
    <div class="d-flex align-items-center gap-3">
        <button class="menu-toggle d-lg-none" id="mobileMenuToggle">
            <i class="bi bi-list"></i>
        </button>
        <div class="fw-bold fs-5 text-dark">پاچین | مدیریت هوشمند</div>
    </div>
    <div class="user-badge" data-bs-toggle="dropdown" aria-expanded="false">
        <div class="user-avatar">
            <?php echo mb_substr(htmlspecialchars($_SESSION['full_name'] ?? 'کاربر'), 0, 1); ?>
        </div>
        <div class="d-none d-sm-block">
            <div class="fw-semibold small"><?php echo htmlspecialchars($_SESSION['full_name'] ?? 'کاربر'); ?></div>
            <div class="text-muted small"><?php echo htmlspecialchars($user_role_slug); ?></div>
        </div>
        <i class="bi bi-chevron-down small"></i>
    </div>
    <ul class="dropdown-menu dropdown-menu-end">
        <li><a class="dropdown-item" href="logout.php"><i class="bi bi-box-arrow-right"></i> خروج</a></li>
    </ul>
</header>

<!-- سایدبار دسکتاپ -->
<aside class="sidebar" id="sidebarDesktop">
    <ul class="menu-list">
        <?php echo render_menu($menu_items, $current_page, $user_permissions, $user_role_slug); ?>
    </ul>
    <div class="p-3 border-top border-secondary mt-auto">
        <a href="logout.php" class="btn btn-outline-light btn-sm w-100 rounded-pill">خروج از سیستم</a>
    </div>
</aside>

<!-- ناوبری پایین موبایل (FAB + لینک‌های سریع) -->
<nav class="mobile-bottom-nav">
    <a href="index.php" class="mobile-nav-item <?php echo ($current_page=='index.php')?'active':''; ?>">
        <i class="bi bi-grid"></i><span>داشبورد</span>
    </a>
    <a href="products.php" class="mobile-nav-item <?php echo ($current_page=='products.php')?'active':''; ?>">
        <i class="bi bi-box-seam"></i><span>محصولات</span>
    </a>
    <a href="variant_form_legacy.php" class="mobile-nav-item">
        <div class="mobile-fab"><i class="bi bi-plus-lg"></i></div>
    </a>
    <a href="orders.php" class="mobile-nav-item <?php echo ($current_page=='orders.php')?'active':''; ?>">
        <i class="bi bi-cart-check"></i><span>سفارشات</span>
    </a>
    <?php if ($user_role_slug === 'admin' || in_array('users_manage', $user_permissions)): ?>
    <a href="users.php" class="mobile-nav-item <?php echo ($current_page=='users.php')?'active':''; ?>">
        <i class="bi bi-person-gear"></i><span>کاربران</span>
    </a>
    <?php else: ?>
    <a href="stock_adjustment_form.php" class="mobile-nav-item">
        <i class="bi bi-clipboard-plus"></i><span>موجودی</span>
    </a>
    <?php endif; ?>
</nav>

<!-- محتوای اصلی صفحه -->
<main class="main-content" id="mainContent">
    <!-- در اینجا محتوای صفحات مختلف قرار می‌گیرد -->
    <div class="container-fluid px-0">
        <!-- پیام‌های سیستمی (در صورت وجود در session) -->
        <?php if (isset($_SESSION['message'])): ?>
            <div class="alert alert-<?php echo $_SESSION['message_type'] ?? 'info'; ?> alert-dismissible fade show shadow-sm border-0 rounded-4 mb-4">
                <?php echo htmlspecialchars($_SESSION['message']); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php unset($_SESSION['message'], $_SESSION['message_type']); ?>
        <?php endif; ?>
        <!-- ادامه محتوا ... -->
<?php
// پایان هدر - فایل‌های دیگر محتوای خود را بعد از این خط اضافه می‌کنند
?>