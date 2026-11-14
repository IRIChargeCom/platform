<?php
// pachin_ui/includes/permissions_config.php
// منبع واحد و جامع برای کلیه دسترسی‌های سیستم، نگاشت منوهای هدر و اعتبارسنجی RBAC

/**
 * دریافت ساختار دسته‌بندی‌شده و کامل کلیه دسترسی‌های سیستم
 */
if (!function_exists('get_system_permissions_structure')) {
    function get_system_permissions_structure() {
        return [
            'general' => [
                'title' => 'داشبورد و کالاها',
                'icon' => 'bi-speedometer2',
                'badge' => 'عمومی',
                'badge_class' => 'bg-primary',
                'permissions' => [
                    'dashboard_view' => [
                        'label' => 'مشاهده داشبورد',
                        'desc' => 'صفحه اصلی پنل و آمار سیستم (index.php)'
                    ],
                    'product_search' => [
                        'label' => 'جستجوی سریع محصولات',
                        'desc' => 'فهرست و جستجوی کالاها (products.php)'
                    ],
                    'product_create' => [
                        'label' => 'ایجاد محصول جدید',
                        'desc' => 'ثبت کالا و تنوع جدید (variant_form_legacy.php)'
                    ],
                    'product_edit' => [
                        'label' => 'ویرایش مشخصات محصول',
                        'desc' => 'تغییر ویژگی‌ها، بارکد و اطلاعات کالا'
                    ],
                    'product_delete' => [
                        'label' => 'حذف محصول',
                        'desc' => 'امکان حذف کالاهای موجود در سیستم'
                    ],
                    'quick_add_color' => [
                        'label' => 'افزودن رنگ جدید',
                        'desc' => 'فرم افزودن سریع رنگ به سیستم (quick_add_color.php)'
                    ],
                    'view_purchase_price' => [
                        'label' => 'مشاهده قیمت خرید',
                        'desc' => 'نمایش قیمت خرید در جداول و کارت‌های کالا'
                    ],
                ]
            ],
            'orders_sales' => [
                'title' => 'سفارشات، تحویل اسنپ و اسناد مالی',
                'icon' => 'bi-cart-check-fill',
                'badge' => 'سفارشات و مالی',
                'badge_class' => 'bg-success',
                'permissions' => [
                    'orders_manage' => [
                        'label' => 'مدیریت سفارشات',
                        'desc' => 'فهرست کلی سفارشات سیستم (orders.php)'
                    ],
                    'daily_preinvoices' => [
                        'label' => 'پیش‌فاکتورهای روزانه',
                        'desc' => 'مدیریت و صدور پیش‌فاکتور (daily_preinvoices.php)'
                    ],
                    'snapp_orders' => [
                        'label' => 'تحویل سفارشات اکسپرس اسنپ',
                        'desc' => 'صفحه تحویل سفارشات اکسپرس اسنپ‌شاپ (snapp.php)'
                    ],
                    'snapp_view_prices' => [
                        'label' => 'تحویل اسنپ: مشاهده قیمت‌ها و مبالغ',
                        'desc' => 'نمایش قیمت فروش و ارقام مالی در صفحه اسنپ'
                    ],
                    'snapp_view_customers' => [
                        'label' => 'تحویل اسنپ: بانک مشتریان و خروجی اکسل',
                        'desc' => 'مشاهده مشتریان اسنپ و دانلود فایل اکسل'
                    ],
                    'crm_manage' => [
                        'label' => 'باشگاه مشتریان (CRM)',
                        'desc' => 'مدیریت پروفایل و امتیاز مشتریان (crm.php)'
                    ],
                    'print_queue' => [
                        'label' => 'صف چاپ فاکتورها (۵۷mm)',
                        'desc' => 'صف پرینتر حرارتی ۵۷ میلی‌متری (print_queue.php)'
                    ],
                    'manual_invoices' => [
                        'label' => 'فاکتور دستی',
                        'desc' => 'صدور فاکتور دستی فروشگاهی (manual_invoices.php)'
                    ],
                    'accounting_documents' => [
                        'label' => 'اسناد حسابداری (محلی)',
                        'desc' => 'مشاهده و مدیریت اسناد مالی محلی (accounting_documents.php)'
                    ],
                ]
            ],
            'base_info' => [
                'title' => 'مدیریت اطلاعات پایه',
                'icon' => 'bi-database-fill',
                'badge' => 'پایه',
                'badge_class' => 'bg-info text-dark',
                'permissions' => [
                    'base_info_manage' => [
                        'label' => 'دسترسی کلی منوی اطلاعات پایه',
                        'desc' => 'مجوز کلی مشاهده و باز شدن منوی اطلاعات پایه'
                    ],
                    'brands_manage' => [
                        'label' => 'مدیریت برندها',
                        'desc' => 'تعریف و ویرایش برندها (brands.php)'
                    ],
                    'models_manage' => [
                        'label' => 'مدیریت مدل‌ها',
                        'desc' => 'تعریف و ویرایش مدل‌ها (models.php)'
                    ],
                    'colors_manage' => [
                        'label' => 'مدیریت رنگ‌ها',
                        'desc' => 'تعریف و مدیریت رنگ‌ها (colors.php)'
                    ],
                    'tags_manage' => [
                        'label' => 'مدیریت تگ‌ها',
                        'desc' => 'تعریف و انتساب تگ‌ها (tags.php)'
                    ],
                    'category_manage' => [
                        'label' => 'مدیریت دسته‌بندی‌ها',
                        'desc' => 'ساختار و مدیریت دسته‌ها (categories.php)'
                    ],
                    'woo_category_sync_logs' => [
                        'label' => 'لاگ تطبیق دسته‌بندی ووکامرس',
                        'desc' => 'مشاهده لاگ مپینگ ووکامرس (woo_category_sync_logs.php)'
                    ],
                    'warehouse_manage' => [
                        'label' => 'مدیریت انبارها',
                        'desc' => 'تعریف و تنظیم انبارهای فیزیکی (warehouses.php)'
                    ],
                ]
            ],
            'bulk_operations' => [
                'title' => 'عملیات گروهی، انبارگردانی و قیمت‌گذاری',
                'icon' => 'bi-collection-fill',
                'badge' => 'انبار و قیمت',
                'badge_class' => 'bg-warning text-dark',
                'permissions' => [
                    'bulk_operations' => [
                        'label' => 'دسترسی کلی منوی عملیات گروهی',
                        'desc' => 'مجوز کلی منوی عملیات گروهی'
                    ],
                    'bulk_entry' => [
                        'label' => 'ثبت ورودی گروهی (ماتریسی)',
                        'desc' => 'ورود سریع دسته‌ای کالاها (bulk_entry.php)'
                    ],
                    'stock_adjust' => [
                        'label' => 'اصلاح موجودی',
                        'desc' => 'تعدیل دستی موجودی کالا در انبار (stock_adjustment_form.php)'
                    ],
                    'stock_take_wizard' => [
                        'label' => 'انبارگردانی (موبایل)',
                        'desc' => 'ویزارد انبارگردانی نسخه موبایل (stock_take_wizard.php)'
                    ],
                    'stock_take_wizard_v2' => [
                        'label' => 'انبارگردانی ۲ (لمسی)',
                        'desc' => 'انبارگردانی پیشرفته لمسی (stock_take_wizard_v2.php)'
                    ],
                    'inventory_history' => [
                        'label' => 'تاریخچه موجودی',
                        'desc' => 'لاگ تغییرات موجودی کالاها (inventory_history.php)'
                    ],
                    'smart_price_updater' => [
                        'label' => '⚡ آپدیت هوشمند قیمت (جدید)',
                        'desc' => 'بروزرسانی هوشمند قیمت‌ها (smart_price_updater.php)'
                    ],
                    'price_settings_manage' => [
                        'label' => 'قوانین و مپینگ قیمت‌گذاری',
                        'desc' => 'فرمول‌های قیمت‌گذاری برند و دسته (price_rules_manager.php)'
                    ],
                    'price_mapping_manage' => [
                        'label' => 'مدیریت مپینگ نام‌ها و تطبیق سایز',
                        'desc' => 'نگاشت نام‌ها و تطبیق سایزهای ترکیبی'
                    ],
                    'price_history' => [
                        'label' => 'تاریخچه تغییرات قیمت',
                        'desc' => 'لاگ نوسانات قیمت کالاها (price_history.php)'
                    ],
                    'price_updater' => [
                        'label' => 'آپدیت گروهی قیمت (کلاسیک)',
                        'desc' => 'فرم قدیمی تغییر گروهی قیمت (price_updater.php)'
                    ],
                ]
            ],
            'wholesale' => [
                'title' => 'مدیریت عمده‌فروشی',
                'icon' => 'bi-shop-window',
                'badge' => 'عمده‌فروشی',
                'badge_class' => 'bg-secondary',
                'permissions' => [
                    'warehouse_panel' => [
                        'label' => 'پنل انبار (LPN)',
                        'desc' => 'انبارداری عمده و بارکد LPN (warehouse_panel.php)'
                    ],
                    'bulk_products' => [
                        'label' => 'محصولات عمده',
                        'desc' => 'فهرست و مدیریت محصولات عمده (bulk_products.php)'
                    ],
                    'currency_dashboard' => [
                        'label' => 'داشبورد نرخ ارز',
                        'desc' => 'تنظیم نرخ برابری ارز (currency_dashboard.php)'
                    ],
                    'admin_families' => [
                        'label' => 'خانواده‌ها و قیمت‌گذاری',
                        'desc' => 'تعریف خانواده‌ها و قیمت عمده (admin_families.php)'
                    ],
                    'inventory_report' => [
                        'label' => 'گزارش موجودی بسته‌ها',
                        'desc' => 'گزارش موجودی بسته‌های عمده (inventory_report.php)'
                    ],
                    'wholesale_sync_queue' => [
                        'label' => 'صف عمده → ووکامرس',
                        'desc' => 'صف ارسال محصولات عمده به سایت (wholesale_sync_queue.php)'
                    ],
                ]
            ],
            'settings_integrations' => [
                'title' => 'اتصالات، تنظیمات و ابزارها',
                'icon' => 'bi-gear-fill',
                'badge' => 'تنظیمات و اتصالات',
                'badge_class' => 'bg-dark',
                'permissions' => [
                    'settings_manage' => [
                        'label' => 'دسترسی کلی منوی اتصالات و تنظیمات',
                        'desc' => 'مجوز کلی باز شدن منوی اتصالات و تنظیمات'
                    ],
                    'bale_payment_dashboard' => [
                        'label' => 'درگاه کیف‌پول بله',
                        'desc' => 'گزارشات و درگاه بله (bale_payment_dashboard.php)'
                    ],
                    'telegram_channels' => [
                        'label' => 'مدیریت تلگرام',
                        'desc' => 'کانال‌های تلگرام و تنظیمات بات (telegram_channels.php)'
                    ],
                    'telegram_users' => [
                        'label' => 'کاربران ربات (CRM)',
                        'desc' => 'کاربران ربات تلگرام (telegram_users.php)'
                    ],
                    'telegram_broadcast' => [
                        'label' => 'ارسال پیام هوشمند',
                        'desc' => 'ارسال پیام گروهی تلگرام (telegram_broadcast.php)'
                    ],
                    'bot_activities' => [
                        'label' => 'فعالیت‌های ربات',
                        'desc' => 'لاگ فعالیت‌های ربات (bot_activities.php)'
                    ],
                    'messenger_queue_monitor' => [
                        'label' => 'مانیتور پیام‌رسان‌ها',
                        'desc' => 'صف ارسال پیام رسان‌ها (messenger_queue_monitor.php)'
                    ],
                    'category_mapping' => [
                        'label' => 'اتصال دسته‌بندی‌ها',
                        'desc' => 'مپینگ دسته‌بندی به ووکامرس (category_mapping.php)'
                    ],
                    'attribute_mapping' => [
                        'label' => 'اتصال ویژگی‌ها',
                        'desc' => 'مپینگ مشخصات به ووکامرس (attribute_mapping.php)'
                    ],
                    'queue_manage' => [
                        'label' => 'مدیریت صف‌های همگام‌سازی',
                        'desc' => 'صف همگام‌سازی و پاکسازی (queue.php)'
                    ],
                    'woocommerce_queue' => [
                        'label' => 'صف ووکامرس',
                        'desc' => 'مانیتور صف سایت ووکامرس (woocommerce_queue.php)'
                    ],
                    'seo_sync' => [
                        'label' => 'همگام‌سازی برند و سئو',
                        'desc' => 'همگام‌سازی برند و سئو (seo_sync.php)'
                    ],
                    'image_sync' => [
                        'label' => 'تایید تصاویر هوش مصنوعی',
                        'desc' => 'بررسی تصاویر هوش مصنوعی (image_sync.php)'
                    ],
                    'api_connections' => [
                        'label' => 'مدیریت اتصالات (API & Sessions)',
                        'desc' => 'مدیریت وب‌سرویس‌ها و نشست‌ها (api_connections.php)'
                    ],
                    'roles_manage' => [
                        'label' => 'مدیریت نقش‌ها و دسترسی‌ها',
                        'desc' => 'تعریف نقش‌ها و تنظیم مجوزها (roles.php)'
                    ],
                    'users_manage' => [
                        'label' => 'مدیریت کاربران',
                        'desc' => 'مدیریت حساب‌های کاربری سیستم (users.php)'
                    ],
                    'logs_view' => [
                        'label' => 'لاگ رویدادها',
                        'desc' => 'مشاهده لاگ وقایع و خطاهای سیستم (events_log.php)'
                    ],
                ]
            ]
        ];
    }
}

/**
 * دریافت آرایه فلت کلیه کلیدها و عنوان‌های دسترسی
 */
if (!function_exists('get_flat_system_permissions')) {
    function get_flat_system_permissions() {
        $structure = get_system_permissions_structure();
        $flat = [];
        foreach ($structure as $groupKey => $group) {
            foreach ($group['permissions'] as $permKey => $permInfo) {
                $flat[$permKey] = $permInfo['label'];
            }
        }
        return $flat;
    }
}

/**
 * بررسی دسترسی به یک آیتم منو با پشتیبانی از مجوزهای جایگزین (Fallback)
 */
if (!function_exists('has_menu_permission')) {
    function has_menu_permission($item, $user_permissions, $is_super_admin) {
        if ($is_super_admin) {
            return true;
        }

        $perm = $item['permission'] ?? null;
        if ($perm && in_array($perm, $user_permissions)) {
            return true;
        }

        if (!empty($item['fallback_permissions']) && is_array($item['fallback_permissions'])) {
            foreach ($item['fallback_permissions'] as $fallback) {
                if (in_array($fallback, $user_permissions)) {
                    return true;
                }
            }
        }

        return false;
    }
}
