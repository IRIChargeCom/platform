<?php
// pachin_ui/includes/permissions_config.php
// منبع واحد و جامع برای کلیه دسترسی‌های سیستم، نگاشت منوهای هدر و اعتبارسنجی RBAC

/**
 * دریافت ساختار دسته‌بندی‌شده و کامل کلیه دسترسی‌های سیستم
 */
if (!function_exists('get_system_permissions_structure')) {
    function get_system_permissions_structure() {
        return [
            'oms_operations' => [
                'title' => 'مرکز عملیات آنلاین (OMS)، انبارها و تسویه',
                'icon' => 'bi-upc-scan',
                'badge' => 'OMS / عملیات',
                'badge_class' => 'bg-danger',
                'permissions' => [
                    'oms_hub' => [
                        'label' => 'دسترسی به مرکز عملیات سفارشات آنلاین (Hub)',
                        'desc' => 'ورود به صفحه online_ops_hub.php و جستجوی کالاها'
                    ],
                    'oms_station_1' => [
                        'label' => 'ایستگاه ۱: تحویل Normal + چاپ BIXOLON',
                        'desc' => 'مشاهده صف Normal، مرحله آماده‌سازی، چاپ لیبل BIXOLON و تحویل پست/اسنپ'
                    ],
                    'oms_station_2' => [
                        'label' => 'ایستگاه ۲: صف Express / FBM / SBS',
                        'desc' => 'مشاهده صف سفارشات اکسپرس و سبد بسته‌بندی ایستگاه ۲'
                    ],
                    'oms_station_2_manual_order' => [
                        'label' => 'ایستگاه ۲: ثبت سفارش دستی / حضوری / چندکاناله',
                        'desc' => 'ثبت سفارش مشتری حضوری یا تلفنی از داخل ایستگاه ۲'
                    ],
                    'oms_station_2_express_pop' => [
                        'label' => 'ایستگاه ۲: اسکن بسته‌بندی و تحویل پیک (POP)',
                        'desc' => 'اسکن کالا، ثبت تحویل پیک، تایید POP و ویرایش CRM مشتری'
                    ],
                    'oms_station_2_print' => [
                        'label' => 'ایستگاه ۲: چاپ برچسب سبد و فیش ۵۷mm',
                        'desc' => 'ارسال دستور چاپ برچسب تکی و فیش حرارتی در ایستگاه ۲'
                    ],
                    'oms_station_3' => [
                        'label' => 'ایستگاه ۳: دریافت مرجوعی فیزیکی',
                        'desc' => 'اسکن مرجوعی، تعویض، ثبت گم‌شده و رسیدگی به کالاهای برگشتی'
                    ],
                    'oms_station_4' => [
                        'label' => 'ایستگاه ۴: تطبیق FBS و پرونده‌های خسارت',
                        'desc' => 'گزارش مغایرت انبار اسنپ، ثبت و پیگیری خسارت و Cutover'
                    ],
                    'berelian_settlement' => [
                        'label' => 'پل حسابداری برلیان و هشدارهای ویرایش',
                        'desc' => 'ارسال تجمیعی روزانه برلیان، هشدارهای ویرایش، تنظیمات برلیان و کانال‌ها'
                    ],
                    'pezhvak_ledger' => [
                        'label' => 'دفتر معین امانی پژواک و تسویه حساب',
                        'desc' => 'مشاهده حساب جاری امانی پژواک، ثبت پرداخت و تسویه حساب'
                    ],
                    'warehouse_management' => [
                        'label' => 'مدیریت پویا انبارها و اولویت تخصیص',
                        'desc' => 'تنظیم اولویت انبارها، افزودن انبار جدید و تنظیمات فیلدها (warehouses.php)'
                    ],
                    'warehouse_out_of_orbit' => [
                        'label' => 'تغییر وضعیت «خارج از مدار» انبارها',
                        'desc' => 'خارج از مدار یا بازگرداندن موقت انبارها از فروش آنلاین'
                    ],
                    'warehouse_transfers' => [
                        'label' => 'انتقال فیزیکی کالا بین انبارها',
                        'desc' => 'ثبت و مشاهده تاریخچه جابه‌جایی بین انبارها (warehouse_transfers.php)'
                    ],
                    'staging_warehouse' => [
                        'label' => 'انبار مجازی کنارگذاری (سبد ارسال)',
                        'desc' => 'مشاهده موجودی داخل سبد ارسال، کالاهای جامانده و کاردکس ورود و خروج (staging_warehouse.php)'
                    ],
                    'crm' => [
                        'label' => 'باشگاه مشتریان (CRM)',
                        'desc' => 'دسترسی به صفحه مشتریان و بانک موبایل (crm.php)'
                    ],
                    'users_roles' => [
                        'label' => 'مدیریت کاربران و گروه‌های کاربری',
                        'desc' => 'دسترسی به مدیریت کاربران و نقش‌ها (users.php / roles.php)'
                    ],
                ]
            ],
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
        $fallbacks = !empty($item['fallback_permissions']) && is_array($item['fallback_permissions'])
            ? $item['fallback_permissions']
            : [];
        if ($perm) {
            return pachin_has_effective_permission($perm, $fallbacks, $user_permissions, '');
        }
        foreach ($fallbacks as $fb) {
            if (pachin_has_effective_permission($fb, [], $user_permissions, '')) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('get_field_permissions_meta')) {
    function get_field_permissions_meta() {
        return [
            'show_prices' => [
                'label' => 'نمایش قیمت‌ها و مبالغ مالی',
                'desc' => 'مشاهده قیمت خرید، قیمت فروش، جمع فاکتور و کارمزدها (در صورت خاموش بودن، از JSON سرور نیز حذف می‌شود)'
            ],
            'show_sales_source' => [
                'label' => 'نمایش کانال و منبع فروش (اسنپ/سایت/باسلام)',
                'desc' => 'مشاهده نام پلتفرم، کد پنل فروشنده و پیشوند سفارش (در صورت خاموش بودن با «سفارش آنلاین» جایگزین می‌شود)'
            ],
            'show_customer_phone' => [
                'label' => 'نمایش شماره موبایل مشتری',
                'desc' => 'مشاهده شماره تماس مشتری و پیک در صف سفارشات'
            ],
            'allow_manual_warehouse_override' => [
                'label' => 'اجازه تغییر دستی انبار',
                'desc' => 'امکان انتخاب یا تغییر دستی انبار مبدا هنگام بسته‌بندی یا ثبت سفارش'
            ],
            'allow_free_substitution' => [
                'label' => 'اجازه جایگزینی آزاد کالا',
                'desc' => 'امکان جایگزینی مدل، رنگ یا سایز دیگر در ایستگاه ۲'
            ],
            'allow_without_barcode' => [
                'label' => 'اجازه ثبت بدون بارکد',
                'desc' => 'امکان تایید و بسته‌بندی کالا بدون اسکن بارکد فیزیکی'
            ],
        ];
    }
}

if (!function_exists('get_page_permission_map')) {
    function get_page_permission_map() {
        return [
            'index.php' => ['dashboard_view', []],
            'products.php' => ['product_search', ['oms_hub', 'oms_station_2', 'bulk_operations']],
            'variant_form_legacy.php' => ['product_create', ['product_edit']],
            'variant_form.php' => ['product_create', ['product_edit']],
            'quick_add_color.php' => ['quick_add_color', ['product_create']],
            'daily_preinvoices.php' => ['daily_preinvoices', ['orders_manage']],
            'orders.php' => ['orders_manage', []],
            'online_ops_hub.php' => ['oms_hub', ['snapp_orders', 'orders_manage', 'oms_station_1', 'oms_station_2', 'oms_station_3', 'oms_station_4']],
            'operator_desk.php' => ['oms_hub', ['oms_station_1', 'oms_station_2', 'snapp_orders', 'orders_manage']],
            'staging_warehouse.php' => ['staging_warehouse', ['oms_hub', 'oms_station_1', 'oms_station_2', 'warehouse_management', 'warehouse_transfers']],
            'warehouse_transfers.php' => ['warehouse_transfers', ['stock_adjust', 'warehouse_management', 'warehouse_manage']],
            'warehouses.php' => ['warehouse_management', ['warehouse_out_of_orbit', 'warehouse_manage', 'base_info_manage']],
            'warehouse_form.php' => ['warehouse_management', ['warehouse_manage', 'base_info_manage']],
            'snapp.php' => ['snapp_orders', ['snapp_view_prices', 'snapp_view_customers', 'orders_manage']],
            'crm.php' => ['crm', ['crm_manage', 'orders_manage']],
            'print_queue.php' => ['print_queue', ['oms_station_2_print', 'orders_manage']],
            'print_settings.php' => ['print_queue', ['oms_station_2_print', 'settings_manage', 'warehouse_management']],
            'manual_invoices.php' => ['manual_invoices', ['orders_manage']],
            'accounting_documents.php' => ['accounting_documents', ['berelian_settlement', 'orders_manage']],
            'berelian_settlement.php' => ['berelian_settlement', ['pezhvak_ledger', 'accounting_documents']],
            'brands.php' => ['brands_manage', ['base_info_manage']],
            'brand_form.php' => ['brands_manage', ['base_info_manage']],
            'models.php' => ['models_manage', ['base_info_manage']],
            'model_form.php' => ['models_manage', ['base_info_manage']],
            'colors.php' => ['colors_manage', ['base_info_manage']],
            'color_form.php' => ['colors_manage', ['base_info_manage']],
            'tags.php' => ['tags_manage', ['base_info_manage']],
            'tag_form.php' => ['tags_manage', ['base_info_manage']],
            'categories.php' => ['category_manage', ['base_info_manage']],
            'category_form.php' => ['category_manage', ['base_info_manage']],
            'woo_category_sync_logs.php' => ['woo_category_sync_logs', ['category_manage', 'base_info_manage']],
            'bulk_entry.php' => ['bulk_entry', ['bulk_operations']],
            'stock_adjustment_form.php' => ['stock_adjust', ['bulk_operations']],
            'stock_take_wizard.php' => ['stock_take_wizard', ['stock_adjust', 'bulk_operations']],
            'stock_take_wizard_v2.php' => ['stock_take_wizard_v2', ['stock_adjust', 'bulk_operations']],
            'inventory_history.php' => ['inventory_history', ['product_search', 'bulk_operations']],
            'smart_price_updater.php' => ['smart_price_updater', ['price_update', 'bulk_operations']],
            'price_rules_manager.php' => ['price_settings_manage', ['bulk_operations']],
            'price_history.php' => ['price_history', ['price_update', 'bulk_operations']],
            'price_updater.php' => ['price_updater', ['price_update', 'bulk_operations']],
            'warehouse_panel.php' => ['warehouse_panel', ['warehouse_manage', 'warehouse_management', 'bulk_operations']],
            'bulk_products.php' => ['bulk_products', ['bulk_operations']],
            'bulk_product_form.php' => ['bulk_products', ['bulk_operations']],
            'currency_dashboard.php' => ['currency_dashboard', ['bulk_operations']],
            'admin_families.php' => ['admin_families', ['bulk_operations']],
            'inventory_report.php' => ['inventory_report', ['bulk_operations']],
            'wholesale_sync_queue.php' => ['wholesale_sync_queue', ['queue_manage', 'bulk_operations']],
            'bale_payment_dashboard.php' => ['bale_payment_dashboard', ['settings_manage']],
            'telegram_channels.php' => ['telegram_channels', ['settings_manage']],
            'telegram_users.php' => ['telegram_users', ['users_manage', 'settings_manage']],
            'telegram_broadcast.php' => ['telegram_broadcast', ['users_manage', 'settings_manage']],
            'bot_activities.php' => ['bot_activities', ['users_manage', 'settings_manage']],
            'messenger_queue_monitor.php' => ['messenger_queue_monitor', ['queue_manage', 'settings_manage']],
            'category_mapping.php' => ['category_mapping', ['settings_manage']],
            'attribute_mapping.php' => ['attribute_mapping', ['settings_manage']],
            'queue.php' => ['queue_manage', ['settings_manage']],
            'woocommerce_queue.php' => ['woocommerce_queue', ['queue_manage', 'settings_manage']],
            'seo_sync.php' => ['seo_sync', ['settings_manage']],
            'image_sync.php' => ['image_sync', ['settings_manage']],
            'api_connections.php' => ['api_connections', ['settings_manage']],
            'roles.php' => ['roles_manage', ['users_manage', 'users_roles']],
            'role_form.php' => ['roles_manage', ['users_manage', 'users_roles']],
            'users.php' => ['users_manage', ['roles_manage', 'users_roles']],
            'events_log.php' => ['logs_view', []],
            'activity_log.php' => ['logs_view', []],
        ];
    }
}

if (!function_exists('pachin_has_effective_permission')) {
    function pachin_has_effective_permission($perm, $fallbacks, $user_permissions, $effective_role_slug) {
        if ($effective_role_slug === 'admin') {
            return true;
        }
        $perms = is_array($user_permissions) ? $user_permissions : [];
        $aliases = [
            'crm' => ['crm', 'crm_manage'],
            'crm_manage' => ['crm_manage', 'crm'],
            'users_roles' => ['users_roles', 'users_manage', 'roles_manage'],
            'users_manage' => ['users_manage', 'users_roles'],
            'roles_manage' => ['roles_manage', 'users_roles'],
            'warehouse_management' => ['warehouse_management', 'warehouse_manage'],
            'warehouse_manage' => ['warehouse_manage', 'warehouse_management'],
        ];
        $candidates = array_merge($aliases[$perm] ?? [$perm], is_array($fallbacks) ? $fallbacks : []);
        foreach ($candidates as $cand) {
            if (in_array($cand, $perms, true)) {
                return true;
            }
            if (isset($aliases[$cand])) {
                foreach ($aliases[$cand] as $al) {
                    if (in_array($al, $perms, true)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }
}
