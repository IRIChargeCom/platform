<?php
/**
 * فایل: class-wsc-settings.php
 * مسیر: woo-snappshop-connector/includes/class-wsc-settings.php
 * 
 * مدیریت صفحه تنظیمات افزونه با استفاده از WordPress Settings API.
 * شامل: تنظیمات API اسنپ شاپ، درصد افزایش قیمت، و ارسال ایمیل نوتیفیکیشن
 * 
 * @package WooCommerce SnappShop Connector
 * @since 2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_Settings {

    private $options;

    public function __construct() {
        add_action( 'admin_init', array( $this, 'register_settings' ) );
        $this->options = get_option( 'wsc_settings' );
    }

    /**
     * دریافت همه تنظیمات
     *
     * @return array
     */
    public function get_options() {
        return $this->options;
    }

    /**
     * دریافت یک تنظیم خاص (متد استاتیک)
     *
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public static function get( $key, $default = null ) {
        $options = get_option( 'wsc_settings', array() );
        return isset( $options[ $key ] ) ? $options[ $key ] : $default;
    }

    /**
     * بروزرسانی امن چند کلید تنظیمات بدون پاک شدن سایر تنظیمات ذخیره‌شده
     *
     * @param array $updates
     * @return bool
     */
    public static function update_keys( array $updates ) {
        $options = get_option( 'wsc_settings', array() );
        if ( ! is_array( $options ) ) {
            $options = array();
        }
        foreach ( $updates as $k => $v ) {
            $options[ $k ] = $v;
        }
        return update_option( 'wsc_settings', $options );
    }

    /**
     * Feature flag: when true, woo-snappshop-connector acts as a Thin Channel Adapter
     * delegating inventory SSOT, reservations, and versioned pushes to central_api.
     */
    public static function is_central_oms_enabled() {
        if ( defined( 'WSC_USE_CENTRAL_OMS_SSOT' ) ) {
            return (bool) WSC_USE_CENTRAL_OMS_SSOT;
        }
        if ( function_exists( 'get_option' ) ) {
            $standalone = get_option( 'wsc_use_central_oms_ssot', null );
            if ( $standalone !== null && $standalone !== '' ) {
                return filter_var( $standalone, FILTER_VALIDATE_BOOLEAN );
            }
        }
        $val = self::get( 'wsc_use_central_oms_ssot', 0 );
        return filter_var( $val, FILTER_VALIDATE_BOOLEAN );
    }

    public static function get_central_oms_base_url() {
        $url = trim( (string) self::get( 'central_api_base_url', '' ) );
        if ( $url === '' ) {
            if ( defined( 'WSC_CENTRAL_OMS_BASE_URL' ) && WSC_CENTRAL_OMS_BASE_URL !== '' ) {
                $url = (string) WSC_CENTRAL_OMS_BASE_URL;
            } elseif ( function_exists( 'home_url' ) ) {
                $url = home_url( '/central_api/api/oms' );
            } else {
                $url = 'http://localhost/central_api/api/oms';
            }
        }
        return rtrim( $url, '/' );
    }

    public static function get_central_oms_api_key() {
        $key = trim( (string) self::get( 'central_api_key', '' ) );
        if ( $key !== '' ) {
            return $key;
        }
        if ( defined( 'WSC_CENTRAL_OMS_API_KEY' ) && WSC_CENTRAL_OMS_API_KEY !== '' ) {
            return (string) WSC_CENTRAL_OMS_API_KEY;
        }
        if ( defined( 'WORDPRESS_PLUGIN_SECRET' ) && WORDPRESS_PLUGIN_SECRET !== '' ) {
            return (string) WORDPRESS_PLUGIN_SECRET;
        }
        static $cached_local_key = null;
        if ( $cached_local_key === null ) {
            $cached_local_key = '';
            $cfg = dirname( WSC_PLUGIN_DIR, 3 ) . '/central_api/config/config.php';
            if ( is_file( $cfg ) && is_readable( $cfg ) ) {
                $raw = (string) @file_get_contents( $cfg );
                if ( preg_match( "/define\\(\\s*'WORDPRESS_PLUGIN_SECRET'\\s*,\\s*'([^']+)'\\s*\\)/", $raw, $m ) ) {
                    $cached_local_key = $m[1];
                }
            }
        }
        return $cached_local_key;
    }

    public static function get_snapp_webhook_secret() {
        $sec = trim( (string) self::get( 'snapp_webhook_secret', '' ) );
        if ( $sec !== '' ) {
            return $sec;
        }
        if ( defined( 'SNAPPSHOP_WEBHOOK_SECRET' ) && SNAPPSHOP_WEBHOOK_SECRET !== '' ) {
            return (string) SNAPPSHOP_WEBHOOK_SECRET;
        }
        $env = getenv( 'SNAPPSHOP_WEBHOOK_SECRET' );
        return is_string( $env ) ? trim( $env ) : '';
    }

    /**
     * ثبت تنظیمات، بخش‌ها و فیلدها
     */
    public function register_settings() {
        // گروه تنظیمات
        register_setting(
            'wsc_settings_group',
            'wsc_settings',
            array( $this, 'sanitize_settings' )
        );

        // بخش ۱: تنظیمات API
        add_settings_section(
            'wsc_api_section',
            __( 'تنظیمات API اسنپ شاپ', 'woo-snappshop-connector' ),
            array( $this, 'print_api_section_info' ),
            'wsc-settings-page'
        );

        // فیلد User-Agent
        add_settings_field(
            'api_user_agent',
            __( 'کد یکتای شناسایی (User-Agent)', 'woo-snappshop-connector' ),
            array( $this, 'render_text_field' ),
            'wsc-settings-page',
            'wsc_api_section',
            array( 'id' => 'api_user_agent', 'desc' => __( 'این کد برای شناسایی شما در API اسنپ شاپ ضروری است.', 'woo-snappshop-connector' ) )
        );

        // فیلد توکن دسترسی
        add_settings_field(
            'api_token',
            __( 'توکن دسترسی (Bearer Token)', 'woo-snappshop-connector' ),
            array( $this, 'render_password_field' ),
            'wsc-settings-page',
            'wsc_api_section',
            array( 'id' => 'api_token', 'desc' => __( 'توکن دریافتی از پنل فروشندگان اسنپ شاپ.', 'woo-snappshop-connector' ) )
        );

        // فیلد شناسه فروشگاه (Vendor ID)
        add_settings_field(
            'api_vendor_id',
            __( 'شناسه فروشگاه (Vendor ID)', 'woo-snappshop-connector' ),
            array( $this, 'render_text_field' ),
            'wsc-settings-page',
            'wsc_api_section',
            array( 'id' => 'api_vendor_id', 'desc' => __( 'شناسه فروشگاه شما در اسنپ شاپ (مثال: gRppvW).', 'woo-snappshop-connector' ) )
        );

        // بخش ۲: تنظیمات همگام‌سازی
        add_settings_section(
            'wsc_sync_section',
            __( 'تنظیمات همگام‌سازی', 'woo-snappshop-connector' ),
            null,
            'wsc-settings-page'
        );

        // فیلد درصد افزایش قیمت سراسری
        add_settings_field(
            'default_price_percent',
            __( 'درصد افزایش قیمت سراسری', 'woo-snappshop-connector' ),
            array( $this, 'render_number_field' ),
            'wsc-settings-page',
            'wsc_sync_section',
            array( 'id' => 'default_price_percent', 'desc' => __( 'یک درصد برای افزایش خودکار قیمت‌ها نسبت به ووکامرس (مثلاً 5). خالی بگذارید تا اعمال نشود.', 'woo-snappshop-connector' ) )
        );

        // فیلد آستانه هشدار تخفیف یا افت قیمت نسبت به قیمت پایه اسنپ
        add_settings_field(
            'max_discount_alert_percent',
            __( 'حداکثر درصد مجاز تخفیف نسبت به قیمت پایه اسنپ (٪)', 'woo-snappshop-connector' ),
            array( $this, 'render_number_field' ),
            'wsc-settings-page',
            'wsc_sync_section',
            array(
                'id'      => 'max_discount_alert_percent',
                'default' => 10,
                'max'     => 99.9,
                'desc'    => __( 'پیش‌فرض: 10 درصد. اگر قیمت مؤثر محصول در اسنپ (تخفیف یا قیمت پایه) بیش از این درصد پایین‌تر از قیمت پایه مورد انتظار اسنپ باشد، در لیست بررسی تخفیف‌های مشکوک نمایش داده می‌شود.', 'woo-snappshop-connector' ),
            )
        );

        // فیلد ارسال ایمیل نوتیفیکیشن
        add_settings_field(
            'enable_email_notification',
            __( 'ارسال ایمیل نوتیفیکیشن', 'woo-snappshop-connector' ),
            array( $this, 'render_checkbox_field' ),
            'wsc-settings-page',
            'wsc_sync_section',
            array( 'id' => 'enable_email_notification', 'desc' => __( 'ارسال ایمیل به ادمین هنگام دریافت سفارش جدید یا درخواست مرجوعی.', 'woo-snappshop-connector' ) )
        );

        // فیلد همگام‌سازی خودکار مغایرت‌ها
        add_settings_field(
            'enable_auto_reconciliation',
            __( 'همگام‌سازی خودکار مغایرت‌ها (Reconciliation)', 'woo-snappshop-connector' ),
            array( $this, 'render_checkbox_field' ),
            'wsc-settings-page',
            'wsc_sync_section',
            array( 'id' => 'enable_auto_reconciliation', 'desc' => __( 'بررسی دوره‌ای و خودکار دیتابیس و رفع مغایرت‌های موجودی/قیمت با اسنپ‌شاپ (به‌ویژه اولویت کالاهای ناموجود).', 'woo-snappshop-connector' ) )
        );

        // فیلد بازه زمانی همگام‌سازی خودکار مغایرت‌ها
        add_settings_field(
            'auto_reconciliation_interval',
            __( 'بازه زمانی بررسی خودکار مغایرت‌ها', 'woo-snappshop-connector' ),
            array( $this, 'render_select_field' ),
            'wsc-settings-page',
            'wsc_sync_section',
            array(
                'id'      => 'auto_reconciliation_interval',
                'desc'    => __( 'تعیین بازه زمانی اجرای کرون‌جاب بررسی مغایرت‌ها.', 'woo-snappshop-connector' ),
                'options' => array(
                    'every_thirty_minutes' => __( 'هر ۳۰ دقیقه', 'woo-snappshop-connector' ),
                    'every_hour'           => __( 'هر ۱ ساعت (پیش‌فرض)', 'woo-snappshop-connector' ),
                    'every_two_hours'      => __( 'هر ۲ ساعت', 'woo-snappshop-connector' ),
                    'every_six_hours'      => __( 'هر ۶ ساعت', 'woo-snappshop-connector' ),
                )
            )
        );

        add_settings_field(
            'order_sync_interval_minutes',
            __( 'بازه بررسی رویداد سفارش‌های جدید (دقیقه)', 'woo-snappshop-connector' ),
            array( $this, 'render_select_field' ),
            'wsc-settings-page',
            'wsc_sync_section',
            array(
                'id'      => 'order_sync_interval_minutes',
                'default' => '1',
                'desc'    => __( 'بازه اجرای کرون سبک دریافت رویداد سفارش‌ها برای تمام پنل‌ها (پیشنهادی برای چندپنلی با موجودی ۱: هر ۱ دقیقه).', 'woo-snappshop-connector' ),
                'options' => array(
                    '1'  => __( 'هر ۱ دقیقه (پیشنهادی / فوق‌سریع)', 'woo-snappshop-connector' ),
                    '2'  => __( 'هر ۲ دقیقه', 'woo-snappshop-connector' ),
                    '3'  => __( 'هر ۳ دقیقه', 'woo-snappshop-connector' ),
                    '5'  => __( 'هر ۵ دقیقه', 'woo-snappshop-connector' ),
                    '10' => __( 'هر ۱۰ دقیقه', 'woo-snappshop-connector' ),
                    '15' => __( 'هر ۱۵ دقیقه', 'woo-snappshop-connector' ),
                ),
            )
        );

        add_settings_field(
            'order_list_fallback_enabled',
            __( 'فعال‌سازی بررسی دوره‌ای لیست کامل سفارش‌ها (Fallback)', 'woo-snappshop-connector' ),
            array( $this, 'render_checkbox_field' ),
            'wsc-settings-page',
            'wsc_sync_section',
            array(
                'id'      => 'order_list_fallback_enabled',
                'default' => 1,
                'desc'    => __( 'در روزهای خلوت می‌توانید این گزینه را خاموش کنید تا فقط چک سریع رویدادها اجرا شود و در صورت نیاز دستی یا هنگام خطا لیست کامل گرفته شود.', 'woo-snappshop-connector' ),
            )
        );

        add_settings_field(
            'order_list_fallback_interval_minutes',
            __( 'بازه تکرار لیست کامل سفارش‌ها (دقیقه)', 'woo-snappshop-connector' ),
            array( $this, 'render_number_field' ),
            'wsc-settings-page',
            'wsc_sync_section',
            array(
                'id'      => 'order_list_fallback_interval_minutes',
                'default' => 30,
                'step'    => 5,
                'max'     => 1440,
                'desc'    => __( 'در صورت فعال بودن Fallback، هر چند دقیقه یک‌بار لیست کامل سفارش‌ها چک شود (پیش‌فرض: 30 دقیقه).', 'woo-snappshop-connector' ),
            )
        );

        add_settings_field(
            'order_list_fallback_days',
            __( 'تعداد روز بررسی در لیست کامل سفارش‌ها', 'woo-snappshop-connector' ),
            array( $this, 'render_number_field' ),
            'wsc-settings-page',
            'wsc_sync_section',
            array(
                'id'      => 'order_list_fallback_days',
                'default' => 3,
                'step'    => 1,
                'max'     => 30,
                'desc'    => __( 'در بررسی لیست کامل، سفارش‌های چند روز اخیر واکشی شوند (پیش‌فرض: 3 روز).', 'woo-snappshop-connector' ),
            )
        );

        add_settings_field(
            'immediate_cross_panel_stock_sync',
            __( 'همگام‌سازی فوری موجودی بین پنل‌ها پس از سفارش', 'woo-snappshop-connector' ),
            array( $this, 'render_checkbox_field' ),
            'wsc-settings-page',
            'wsc_sync_section',
            array(
                'id'      => 'immediate_cross_panel_stock_sync',
                'default' => 1,
                'desc'    => __( 'به محض ثبت سفارش جدید از هر پنل، موجودی جدید همان لحظه برای سایر پنل‌ها ارسال شود تا موجودی ۱ فوراً صفر گردد.', 'woo-snappshop-connector' ),
            )
        );

        // فیلد تاریخ شروع همگام‌سازی سفارشات (جدید)
        add_settings_field(
            'accounting_sync_start_date',
            __( 'تاریخ شروع همگام‌سازی سفارشات (حسابداری و موجودی)', 'woo-snappshop-connector' ),
            array( $this, 'render_date_field' ),
            'wsc-settings-page',
            'wsc_sync_section',
            array( 'id' => 'accounting_sync_start_date', 'desc' => __( 'سفارشات ثبت شده قبل از این تاریخ همگام‌سازی و وارد فروشگاه نخواهند شد. برای همگام‌سازی همه سفارشات خالی بگذارید.', 'woo-snappshop-connector' ) )
        );

        add_settings_field(
            'wsc_use_central_oms_ssot',
            __( 'اتصال به هسته مرکزی OMS پاچین (SSOT)', 'woo-snappshop-connector' ),
            array( $this, 'render_checkbox_field' ),
            'wsc-settings-page',
            'wsc_sync_section',
            array(
                'id'          => 'wsc_use_central_oms_ssot',
                'default'     => 0,
                'hidden_zero' => true,
                'desc'        => __( 'در حالت فعال، افزونه به‌عنوان Thin Adapter عمل کرده و تمام رزروها، کاردکس FBS و همگام‌سازی نسخه‌دار موجودی از طریق central_api انجام می‌شود.', 'woo-snappshop-connector' ),
            )
        );

        add_settings_field(
            'central_api_base_url',
            __( 'آدرس API هسته مرکزی OMS (central_api)', 'woo-snappshop-connector' ),
            array( $this, 'render_text_field' ),
            'wsc-settings-page',
            'wsc_sync_section',
            array(
                'id'   => 'central_api_base_url',
                'desc' => __( 'پیش‌فرض: /central_api/api/oms روی همین دامنه.', 'woo-snappshop-connector' ),
            )
        );

        add_settings_field(
            'central_api_key',
            __( 'کلید امنیتی هسته مرکزی OMS (X-API-KEY)', 'woo-snappshop-connector' ),
            array( $this, 'render_password_field' ),
            'wsc-settings-page',
            'wsc_sync_section',
            array(
                'id'   => 'central_api_key',
                'desc' => __( 'کلید WORDPRESS_PLUGIN_SECRET یا UI_API_KEY در central_api.', 'woo-snappshop-connector' ),
            )
        );

        add_settings_field(
            'snapp_webhook_secret',
            __( 'کلید امضای وب‌هوک اسنپ‌شاپ (Webhook Secret)', 'woo-snappshop-connector' ),
            array( $this, 'render_password_field' ),
            'wsc-settings-page',
            'wsc_sync_section',
            array(
                'id'   => 'snapp_webhook_secret',
                'desc' => __( 'کلید محرمانه برای اعتبارسنجی هدر X-Webhook-Signature در مسیر /wp-json/wsc/v1/snapp-webhook.', 'woo-snappshop-connector' ),
            )
        );

        // بخش ۳: تنظیمات مالی، کارمزدها و محاسبات تسویه
        add_settings_section(
            'wsc_finance_section',
            __( 'تنظیمات مالی، کارمزدها و محاسبات تسویه و خسارت', 'woo-snappshop-connector' ),
            array( $this, 'print_finance_section_info' ),
            'wsc-settings-page'
        );

        // درصد کارمزد اسنپ‌شاپ
        add_settings_field(
            'snapp_commission_percent',
            __( 'درصد کارمزد اسنپ‌شاپ (٪)', 'woo-snappshop-connector' ),
            array( $this, 'render_number_field' ),
            'wsc-settings-page',
            'wsc_finance_section',
            array( 'id' => 'snapp_commission_percent', 'desc' => __( 'درصد کارمزد پایه اسنپ‌شاپ از قیمت فروش (پیش‌فرض: 15).', 'woo-snappshop-connector' ) )
        );

        // درصد مالیات ارزش افزوده روی کارمزد اسنپ
        add_settings_field(
            'snapp_vat_commission_percent',
            __( 'درصد مالیات بر ارزش افزوده کارمزد اسنپ (٪)', 'woo-snappshop-connector' ),
            array( $this, 'render_number_field' ),
            'wsc-settings-page',
            'wsc_finance_section',
            array( 'id' => 'snapp_vat_commission_percent', 'desc' => __( 'درصد مالیات ارزش افزوده که روی کارمزد اسنپ محاسبه می‌شود (پیش‌فرض: 10).', 'woo-snappshop-connector' ) )
        );

        // درصد هزینه ارسال اسنپ
        add_settings_field(
            'snapp_shipping_percent',
            __( 'درصد هزینه ارسال اسنپ (٪)', 'woo-snappshop-connector' ),
            array( $this, 'render_number_field' ),
            'wsc-settings-page',
            'wsc_finance_section',
            array( 'id' => 'snapp_shipping_percent', 'desc' => __( 'درصد هزینه ارسال سهم اسنپ از قیمت فروش (پیش‌فرض: 7).', 'woo-snappshop-connector' ) )
        );

        // حداقل کف هزینه ارسال اسنپ
        add_settings_field(
            'snapp_shipping_min_floor',
            __( 'حداقل کف هزینه ارسال اسنپ (تومان)', 'woo-snappshop-connector' ),
            array( $this, 'render_number_field' ),
            'wsc-settings-page',
            'wsc_finance_section',
            array( 'id' => 'snapp_shipping_min_floor', 'desc' => __( 'حداقل مبلغ هزینه ارسال اسنپ حتی اگر درصد آن کمتر شود (پیش‌فرض: 70000 تومان).', 'woo-snappshop-connector' ) )
        );

        // درصد هزینه زیرساخت اسنپ
        add_settings_field(
            'snapp_infrastructure_percent',
            __( 'درصد هزینه زیرساخت اسنپ (٪)', 'woo-snappshop-connector' ),
            array( $this, 'render_number_field' ),
            'wsc-settings-page',
            'wsc_finance_section',
            array( 'id' => 'snapp_infrastructure_percent', 'desc' => __( 'درصد سهم خدمات زیرساخت اسنپ (پیش‌فرض: 1).', 'woo-snappshop-connector' ) )
        );

        // درصد کارمزد فروشگاه از قیمت خرید (انبار پژواک)
        add_settings_field(
            'store_commission_percent',
            __( 'درصد کارمزد فروشگاه از بهای خرید (انبار پژواک) (٪)', 'woo-snappshop-connector' ),
            array( $this, 'render_number_field' ),
            'wsc-settings-page',
            'wsc_finance_section',
            array( 'id' => 'store_commission_percent', 'desc' => __( 'درصد کارمزدی که از بهای خرید به فروشگاه (انبار پژواک) تعلق می‌گیرد (پیش‌فرض: 14).', 'woo-snappshop-connector' ) )
        );

        // بخش ۴: تنظیمات استراتژی بای باکس و کف سود ایمن
        add_settings_section(
            'wsc_buybox_section',
            __( 'تنظیمات رصد بای باکس و کف سود ایمن (ضد ضرر)', 'woo-snappshop-connector' ),
            array( $this, 'print_buybox_section_info' ),
            'wsc-settings-page'
        );

        add_settings_field(
            'min_net_profit_percent',
            __( 'حداقل حاشیه سود خالص مجاز روی بهای تمام‌شده (٪)', 'woo-snappshop-connector' ),
            array( $this, 'render_number_field' ),
            'wsc-settings-page',
            'wsc_buybox_section',
            array(
                'id'      => 'min_net_profit_percent',
                'default' => 0,
                'max'     => 200,
                'desc'    => __( '۰ یعنی نقطه سر‌به‌سر بدون ضرر بعد از کسر کارمزد اسنپ، مالیات کارمزد، ارسال و زیرساخت. مثلاً ۵ یعنی حداقل ۵٪ سود خالص روی قیمت خرید (و سهم انبار پژواک) حفظ شود.', 'woo-snappshop-connector' ),
            )
        );

        add_settings_field(
            'buybox_undercut_step',
            __( 'پله کاهش قیمت نسبت به بای باکس رقیب (تومان)', 'woo-snappshop-connector' ),
            array( $this, 'render_number_field' ),
            'wsc-settings-page',
            'wsc_buybox_section',
            array(
                'id'      => 'buybox_undercut_step',
                'default' => 1000,
                'step'    => 100,
                'desc'    => __( 'مبلغی که هنگام پیشنهاد قیمت یا کاهش پله‌ای، از قیمت بای باکس رقیب کمتر در نظر گرفته می‌شود (پیش‌فرض: 1000 تومان).', 'woo-snappshop-connector' ),
            )
        );

        add_settings_field(
            'reprice_cooldown_minutes',
            __( 'فاصله انتظار بین پله‌های کاهش قیمت (دقیقه)', 'woo-snappshop-connector' ),
            array( $this, 'render_number_field' ),
            'wsc-settings-page',
            'wsc_buybox_section',
            array(
                'id'      => 'reprice_cooldown_minutes',
                'default' => 30,
                'step'    => 5,
                'desc'    => __( 'مدت زمان انتظار پس از هر تغییر قیمت تا بروزرسانی کش بای باکس اسنپ برای جلوگیری از رقابت با کش قیمت قبلی خودتان (پیش‌فرض: 30 دقیقه).', 'woo-snappshop-connector' ),
            )
        );

        add_settings_field(
            'enable_auto_reprice',
            __( 'فعال‌سازی کاهش قیمت خودکار بای باکس (Auto Reprice)', 'woo-snappshop-connector' ),
            array( $this, 'render_checkbox_field' ),
            'wsc-settings-page',
            'wsc_buybox_section',
            array(
                'id'   => 'enable_auto_reprice',
                'desc' => __( '⚠️ کلید اصلی سیستم زنده: تنها زمانی که تیک این گزینه زده شود، کرون‌جاب خودکار کاهش قیمت پلکانی فعال می‌شود. پیش‌فرض: غیرفعال.', 'woo-snappshop-connector' ),
            )
        );

        add_settings_field(
            'auto_reprice_mode',
            __( 'حالت اجرای رپرایس خودکار', 'woo-snappshop-connector' ),
            array( $this, 'render_select_field' ),
            'wsc-settings-page',
            'wsc_buybox_section',
            array(
                'id'      => 'auto_reprice_mode',
                'desc'    => __( 'در حالت شبیه‌سازی فقط محاسبه و گزارش ذخیره می‌شود و هیچ تغییری در اسنپ‌شاپ اعمال نمی‌گردد.', 'woo-snappshop-connector' ),
                'options' => array(
                    'dry_run' => __( '🟡 شبیه‌سازی امن (فقط پیش‌نمایش و لاگ - بدون تغییر قیمت)', 'woo-snappshop-connector' ),
                    'live'    => __( '🟢 حالت زنده (ارسال واقعی تخفیف در اسنپ‌شاپ)', 'woo-snappshop-connector' ),
                ),
            )
        );

        add_settings_field(
            'auto_reprice_interval',
            __( 'بازه زمانی اجرای خودکار رپرایس بای باکس', 'woo-snappshop-connector' ),
            array( $this, 'render_select_field' ),
            'wsc-settings-page',
            'wsc_buybox_section',
            array(
                'id'      => 'auto_reprice_interval',
                'desc'    => __( 'بازه زمانی اجرای کرون‌جاب بررسی و کاهش قیمت خودکار.', 'woo-snappshop-connector' ),
                'options' => array(
                    'every_thirty_minutes' => __( 'هر ۳۰ دقیقه', 'woo-snappshop-connector' ),
                    'every_hour'           => __( 'هر ۱ ساعت (پیش‌فرض)', 'woo-snappshop-connector' ),
                    'every_two_hours'      => __( 'هر ۲ ساعت', 'woo-snappshop-connector' ),
                    'every_six_hours'      => __( 'هر ۶ ساعت', 'woo-snappshop-connector' ),
                ),
            )
        );

        add_settings_field(
            'reprice_max_step_percent',
            __( 'حداکثر کاهش قیمت در هر پله/اجرا (٪)', 'woo-snappshop-connector' ),
            array( $this, 'render_number_field' ),
            'wsc-settings-page',
            'wsc_buybox_section',
            array(
                'id'      => 'reprice_max_step_percent',
                'default' => 5,
                'max'     => 50,
                'step'    => 0.5,
                'desc'    => __( 'اگر فاصله تا رقیب بیشتر از این درصد باشد، قیمت به‌جای سقوط یکجا، در هر اجرا حداکثر به اندازه این درصد پایین می‌آید (۰ = بدون محدودیت پله).', 'woo-snappshop-connector' ),
            )
        );

        add_settings_field(
            'reprice_max_total_discount_percent',
            __( 'سقف مجاز تخفیف خودکار نسبت به قیمت پایه ووکامرس (٪)', 'woo-snappshop-connector' ),
            array( $this, 'render_number_field' ),
            'wsc-settings-page',
            'wsc_buybox_section',
            array(
                'id'      => 'reprice_max_total_discount_percent',
                'default' => 20,
                'max'     => 80,
                'step'    => 1,
                'desc'    => __( 'قفل ایمنی مضاعف علاوه بر کف سود: رپرایس خودکار هرگز قیمت را بیش از این درصد پایین‌تر از قیمت پایه ووکامرس نمی‌آورد (پیش‌فرض: 20٪).', 'woo-snappshop-connector' ),
            )
        );

        add_settings_field(
            'reprice_discount_days',
            __( 'مدت اعتبار تخفیف ارسالی رپرایس خودکار (روز)', 'woo-snappshop-connector' ),
            array( $this, 'render_number_field' ),
            'wsc-settings-page',
            'wsc_buybox_section',
            array(
                'id'      => 'reprice_discount_days',
                'default' => 7,
                'max'     => 60,
                'step'    => 1,
                'desc'    => __( 'رپرایس خودکار کاهش قیمت را در قالب تخفیف مدت‌دار ثبت می‌کند تا پس از انقضا، در نبود رقیب قیمت اصلی برگردد (پیش‌فرض: 7 روز).', 'woo-snappshop-connector' ),
            )
        );

        add_settings_field(
            'reprice_batch_limit',
            __( 'حداکثر تعداد تغییر قیمت در هر نوبت اجرا', 'woo-snappshop-connector' ),
            array( $this, 'render_number_field' ),
            'wsc-settings-page',
            'wsc_buybox_section',
            array(
                'id'      => 'reprice_batch_limit',
                'default' => 20,
                'max'     => 50,
                'step'    => 1,
                'desc'    => __( 'برای حفظ محدودیت درخواست API اسنپ و کنترل ریسک، در هر اجرای خودکار حداکثر این تعداد متغیر پردازش می‌شوند (پیش‌فرض: 20).', 'woo-snappshop-connector' ),
            )
        );
    }

    // ========== توابع رندر فیلدها ==========

    public function render_date_field( $args ) {
        $value = isset( $this->options[ $args['id'] ] ) ? $this->options[ $args['id'] ] : '';
        printf(
            '<input type="date" id="%s" name="wsc_settings[%s]" value="%s" class="regular-text ltr" style="width:25em;" /><p class="description">%s</p>',
            esc_attr( $args['id'] ),
            esc_attr( $args['id'] ),
            esc_attr( $value ),
            esc_html( $args['desc'] )
        );
    }

    public function render_text_field( $args ) {
        $value = isset( $this->options[ $args['id'] ] ) ? $this->options[ $args['id'] ] : '';
        printf(
            '<input type="text" id="%s" name="wsc_settings[%s]" value="%s" class="regular-text ltr" /><p class="description">%s</p>',
            esc_attr( $args['id'] ),
            esc_attr( $args['id'] ),
            esc_attr( $value ),
            esc_html( $args['desc'] )
        );
    }

    public function render_password_field( $args ) {
        $value = isset( $this->options[ $args['id'] ] ) ? $this->options[ $args['id'] ] : '';
        printf(
            '<input type="password" id="%s" name="wsc_settings[%s]" value="%s" class="regular-text ltr" /><p class="description">%s</p>',
            esc_attr( $args['id'] ),
            esc_attr( $args['id'] ),
            esc_attr( $value ),
            esc_html( $args['desc'] )
        );
    }

    public function render_number_field( $args ) {
        if ( isset( $this->options[ $args['id'] ] ) && $this->options[ $args['id'] ] !== '' ) {
            $value = $this->options[ $args['id'] ];
        } elseif ( isset( $args['default'] ) ) {
            $value = $args['default'];
        } else {
            $value = '';
        }
        $max_attr  = isset( $args['max'] ) ? ' max="' . esc_attr( $args['max'] ) . '"' : '';
        $step_attr = isset( $args['step'] ) ? esc_attr( $args['step'] ) : '0.1';
        printf(
            '<input type="number" id="%s" name="wsc_settings[%s]" value="%s" class="small-text" step="%s" min="0"%s /><p class="description">%s</p>',
            esc_attr( $args['id'] ),
            esc_attr( $args['id'] ),
            esc_attr( $value ),
            $step_attr,
            $max_attr,
            esc_html( $args['desc'] )
        );
    }

    /**
     * رندر چک‌باکس برای تنظیمات باینری
     */
    public function render_checkbox_field( $args ) {
        $checked = isset( $this->options[ $args['id'] ] )
            ? ( $this->options[ $args['id'] ] == 1 )
            : ! empty( $args['default'] );
        if ( ! empty( $args['hidden_zero'] ) ) {
            printf(
                '<input type="hidden" name="wsc_settings[%s]" value="0" />',
                esc_attr( $args['id'] )
            );
        }
        printf(
            '<input type="checkbox" id="%s" name="wsc_settings[%s]" value="1" %s /> <label for="%s">%s</label>',
            esc_attr( $args['id'] ),
            esc_attr( $args['id'] ),
            checked( $checked, true, false ),
            esc_attr( $args['id'] ),
            esc_html( $args['desc'] )
        );
    }

    /**
     * رندر فیلد کشویی (Select)
     */
    public function render_select_field( $args ) {
        $value   = ( isset( $this->options[ $args['id'] ] ) && $this->options[ $args['id'] ] !== '' )
            ? $this->options[ $args['id'] ]
            : ( isset( $args['default'] ) ? $args['default'] : '' );
        $options = isset( $args['options'] ) ? $args['options'] : array();

        echo '<select id="' . esc_attr( $args['id'] ) . '" name="wsc_settings[' . esc_attr( $args['id'] ) . ']">';
        foreach ( $options as $opt_key => $opt_label ) {
            printf(
                '<option value="%s" %s>%s</option>',
                esc_attr( $opt_key ),
                selected( $value, $opt_key, false ),
                esc_html( $opt_label )
            );
        }
        echo '</select>';
        if ( ! empty( $args['desc'] ) ) {
            echo '<p class="description">' . esc_html( $args['desc'] ) . '</p>';
        }
    }

    public function print_api_section_info() {
        echo '<p>' . __( 'اطلاعات مورد نیاز برای احراز هویت در API اسنپ شاپ را وارد کنید.', 'woo-snappshop-connector' ) . '</p>';
    }

    public function print_finance_section_info() {
        echo '<p>' . __( 'ضرایب، درصدها و پارامترهای مالی جهت محاسبه دقیق کسورات اسنپ‌شاپ، ادعای خسارت و کارمزد تسویه با فروشگاه. در صورت تغییر هر یک از نرخ‌ها توسط اسنپ‌شاپ یا توافقات جدید، می‌توانید مبالغ را از این بخش ویرایش نمایید.', 'woo-snappshop-connector' ) . '</p>';
    }

    public function print_buybox_section_info() {
        echo '<p>' . __( 'تنظیمات کف سود ایمن و پله قیمت‌گذاری برای جلوگیری از فروش با ضرر هنگام رقابت در بای باکس اسنپ‌شاپ.', 'woo-snappshop-connector' ) . '</p>';
    }

    /**
     * اعتبارسنجی و پاکسازی داده‌های ورودی
     */
    public function sanitize_settings( $input ) {
        $sanitized_input = array();

        if ( isset( $input['api_user_agent'] ) ) {
            $sanitized_input['api_user_agent'] = sanitize_text_field( $input['api_user_agent'] );
        }
        if ( isset( $input['api_token'] ) ) {
            $sanitized_input['api_token'] = trim( $input['api_token'] );
        }
        if ( isset( $input['api_vendor_id'] ) ) {
            $sanitized_input['api_vendor_id'] = sanitize_text_field( $input['api_vendor_id'] );
        }
        if ( isset( $input['default_price_percent'] ) ) {
            $sanitized_input['default_price_percent'] = (float) $input['default_price_percent'];
        }
        if ( isset( $input['max_discount_alert_percent'] ) && $input['max_discount_alert_percent'] !== '' ) {
            $sanitized_input['max_discount_alert_percent'] = max( 0.0, min( 99.9, (float) $input['max_discount_alert_percent'] ) );
        } else {
            $sanitized_input['max_discount_alert_percent'] = 10.0;
        }
        if ( isset( $input['enable_email_notification'] ) ) {
            $sanitized_input['enable_email_notification'] = (int) $input['enable_email_notification'];
        } else {
            $sanitized_input['enable_email_notification'] = 0;
        }
        if ( isset( $input['enable_auto_reconciliation'] ) ) {
            $sanitized_input['enable_auto_reconciliation'] = (int) $input['enable_auto_reconciliation'];
        } else {
            $sanitized_input['enable_auto_reconciliation'] = 0;
        }
        if ( isset( $input['auto_reconciliation_interval'] ) ) {
            $sanitized_input['auto_reconciliation_interval'] = sanitize_text_field( $input['auto_reconciliation_interval'] );
        }
        $allowed_order_mins = array( 1, 2, 3, 5, 10, 15 );
        $order_mins = isset( $input['order_sync_interval_minutes'] ) ? (int) $input['order_sync_interval_minutes'] : 1;
        $sanitized_input['order_sync_interval_minutes']          = in_array( $order_mins, $allowed_order_mins, true ) ? (string) $order_mins : '1';
        $sanitized_input['order_list_fallback_enabled']          = ! empty( $input['order_list_fallback_enabled'] ) ? 1 : 0;
        $sanitized_input['order_list_fallback_interval_minutes'] = isset( $input['order_list_fallback_interval_minutes'] ) && $input['order_list_fallback_interval_minutes'] !== ''
            ? max( 5, min( 1440, (int) $input['order_list_fallback_interval_minutes'] ) )
            : 30;
        $sanitized_input['order_list_fallback_days'] = isset( $input['order_list_fallback_days'] ) && $input['order_list_fallback_days'] !== ''
            ? max( 1, min( 30, (int) $input['order_list_fallback_days'] ) )
            : 3;
        $sanitized_input['immediate_cross_panel_stock_sync'] = ! empty( $input['immediate_cross_panel_stock_sync'] ) ? 1 : 0;
        $sanitized_input['wsc_use_central_oms_ssot']         = isset( $input['wsc_use_central_oms_ssot'] ) ? ( ! empty( $input['wsc_use_central_oms_ssot'] ) ? 1 : 0 ) : 0;
        if ( isset( $input['central_api_base_url'] ) ) {
            $sanitized_input['central_api_base_url'] = esc_url_raw( trim( (string) $input['central_api_base_url'] ) );
        }
        if ( isset( $input['central_api_key'] ) ) {
            $sanitized_input['central_api_key'] = trim( (string) $input['central_api_key'] );
        }
        if ( isset( $input['snapp_webhook_secret'] ) ) {
            $sanitized_input['snapp_webhook_secret'] = trim( (string) $input['snapp_webhook_secret'] );
        }
        if ( isset( $input['accounting_sync_start_date'] ) ) {
            $sanitized_input['accounting_sync_start_date'] = sanitize_text_field( trim( $input['accounting_sync_start_date'] ) );
        }

        // فیلدهای مالی
        if ( isset( $input['snapp_commission_percent'] ) ) {
            $sanitized_input['snapp_commission_percent'] = (float) $input['snapp_commission_percent'];
        }
        if ( isset( $input['snapp_vat_commission_percent'] ) ) {
            $sanitized_input['snapp_vat_commission_percent'] = (float) $input['snapp_vat_commission_percent'];
        }
        if ( isset( $input['snapp_shipping_percent'] ) ) {
            $sanitized_input['snapp_shipping_percent'] = (float) $input['snapp_shipping_percent'];
        }
        if ( isset( $input['snapp_shipping_min_floor'] ) ) {
            $sanitized_input['snapp_shipping_min_floor'] = (float) $input['snapp_shipping_min_floor'];
        }
        if ( isset( $input['snapp_infrastructure_percent'] ) ) {
            $sanitized_input['snapp_infrastructure_percent'] = (float) $input['snapp_infrastructure_percent'];
        }
        if ( isset( $input['store_commission_percent'] ) ) {
            $sanitized_input['store_commission_percent'] = (float) $input['store_commission_percent'];
        }
        if ( isset( $input['min_net_profit_percent'] ) && $input['min_net_profit_percent'] !== '' ) {
            $sanitized_input['min_net_profit_percent'] = max( 0.0, min( 200.0, (float) $input['min_net_profit_percent'] ) );
        } else {
            $sanitized_input['min_net_profit_percent'] = 0.0;
        }
        if ( isset( $input['buybox_undercut_step'] ) && $input['buybox_undercut_step'] !== '' ) {
            $sanitized_input['buybox_undercut_step'] = max( 100, (int) $input['buybox_undercut_step'] );
        } else {
            $sanitized_input['buybox_undercut_step'] = 1000;
        }
        if ( isset( $input['reprice_cooldown_minutes'] ) && $input['reprice_cooldown_minutes'] !== '' ) {
            $sanitized_input['reprice_cooldown_minutes'] = max( 5, (int) $input['reprice_cooldown_minutes'] );
        } else {
            $sanitized_input['reprice_cooldown_minutes'] = 30;
        }
        $sanitized_input['enable_auto_reprice'] = ! empty( $input['enable_auto_reprice'] ) ? 1 : 0;
        $sanitized_input['auto_reprice_mode']   = ( isset( $input['auto_reprice_mode'] ) && $input['auto_reprice_mode'] === 'live' ) ? 'live' : 'dry_run';
        $allowed_intervals = array( 'every_thirty_minutes', 'every_hour', 'every_two_hours', 'every_six_hours' );
        $sanitized_input['auto_reprice_interval'] = ( isset( $input['auto_reprice_interval'] ) && in_array( $input['auto_reprice_interval'], $allowed_intervals, true ) )
            ? $input['auto_reprice_interval']
            : 'every_hour';
        if ( isset( $input['reprice_max_step_percent'] ) && $input['reprice_max_step_percent'] !== '' ) {
            $sanitized_input['reprice_max_step_percent'] = max( 0.0, min( 50.0, (float) $input['reprice_max_step_percent'] ) );
        } else {
            $sanitized_input['reprice_max_step_percent'] = 5.0;
        }
        if ( isset( $input['reprice_max_total_discount_percent'] ) && $input['reprice_max_total_discount_percent'] !== '' ) {
            $sanitized_input['reprice_max_total_discount_percent'] = max( 1.0, min( 80.0, (float) $input['reprice_max_total_discount_percent'] ) );
        } else {
            $sanitized_input['reprice_max_total_discount_percent'] = 20.0;
        }
        if ( isset( $input['reprice_discount_days'] ) && $input['reprice_discount_days'] !== '' ) {
            $sanitized_input['reprice_discount_days'] = max( 1, min( 60, (int) $input['reprice_discount_days'] ) );
        } else {
            $sanitized_input['reprice_discount_days'] = 7;
        }
        if ( isset( $input['reprice_batch_limit'] ) && $input['reprice_batch_limit'] !== '' ) {
            $sanitized_input['reprice_batch_limit'] = max( 1, min( 50, (int) $input['reprice_batch_limit'] ) );
        } else {
            $sanitized_input['reprice_batch_limit'] = 20;
        }

        return $sanitized_input;
    }
}
