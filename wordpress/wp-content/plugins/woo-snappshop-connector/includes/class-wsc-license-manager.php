<?php
/**
 * فایل: includes/class-wsc-license-manager.php
 * نگهبان مرکزی مجوزها و قفل‌گذاری ماژولار افزونه جهت پشتیبانی از فروش اشتراکی و فعال‌سازی بخش‌ها
 *
 * در حالت پیش‌فرض (زمانی که هنوز حالت محدودیت لایسنس فعال نشده) تمام بخش‌ها برای مالک باز هستند؛
 * در آینده صفحه مدیریت/تولید کد فعال‌سازی مستقیماً به این کلاس و هوک `wsc_license_entitlements` متصل می‌شود.
 *
 * @package WooCommerce SnappShop Connector
 * @since 2.4.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_License_Manager {

    const OPTION_KEY = 'wsc_license_state';

    /**
     * فهرست ماژول‌های قابل قفل و بازشدن مستقل در افزونه
     *
     * @return array
     */
    public static function get_all_features() {
        return array(
            'core_sync' => array(
                'label'       => __( 'همگام‌سازی پایه محصولات و موجودی', 'woo-snappshop-connector' ),
                'description' => __( 'اتصال اصلی به API اسنپ‌شاپ، همگام‌سازی قیمت و موجودی پنل اول.', 'woo-snappshop-connector' ),
            ),
            'order_sync' => array(
                'label'       => __( 'دریافت سفارش‌ها و مدیریت موجودی', 'woo-snappshop-connector' ),
                'description' => __( 'ثبت خودکار سفارش‌های اسنپ در ووکامرس و همگام‌سازی فوری موجودی.', 'woo-snappshop-connector' ),
            ),
            'order_operations' => array(
                'label'       => __( 'عملیات ارسال و مدیریت سفارش‌ها (اکسپرس، FBM، عادی و فروشنده)', 'woo-snappshop-connector' ),
                'description' => __( 'تأیید/لغو/عدم تأمین/کد POP سفارش‌های اکسپرس، صدور لیبل FBM، آماده ارسال Normal و مدیریت Ship by Seller.', 'woo-snappshop-connector' ),
            ),
            'discounts_manager' => array(
                'label'       => __( 'مدیریت تخفیف‌ها و هشدار افت قیمت', 'woo-snappshop-connector' ),
                'description' => __( 'اعمال گروهی تخفیف، تمدید منقضی‌شده‌ها و بررسی تخفیف‌های مشکوک.', 'woo-snappshop-connector' ),
            ),
            'buybox_monitor' => array(
                'label'       => __( 'رصد بای باکس رقبا و کف سود ایمن', 'woo-snappshop-connector' ),
                'description' => __( 'رصد ۵۰تایی رقبا، محاسبه کف سود ضدضرر و جدول حساسیت حداقل سود.', 'woo-snappshop-connector' ),
            ),
            'auto_reprice' => array(
                'label'       => __( 'کاهش قیمت خودکار پله‌ای بای باکس', 'woo-snappshop-connector' ),
                'description' => __( 'موتور هوشمند پله‌ای و کرون‌جاب خودکار رقابت بدون ضرر.', 'woo-snappshop-connector' ),
            ),
            'multi_vendor' => array(
                'label'       => __( 'مدیریت هم‌زمان چند پنل اسنپ‌شاپ', 'woo-snappshop-connector' ),
                'description' => __( 'اتصال بیش از یک پنل اسنپ با درصد سود مجزا و قفل ضد خودرقابتی.', 'woo-snappshop-connector' ),
            ),
            'reports_accounting' => array(
                'label'       => __( 'گزارش‌های FBS، تسویه و خسارت‌ها', 'woo-snappshop-connector' ),
                'description' => __( 'تسویه حساب فروشگاه، ردیابی ادعای خسارت و گزارش‌های مالی.', 'woo-snappshop-connector' ),
            ),
        );
    }

    /**
     * دریافت وضعیت فعلی مجوزها و اشتراک
     *
     * @return array
     */
    public static function get_entitlements() {
        $all_slugs = array_keys( self::get_all_features() );
        $raw       = get_option( self::OPTION_KEY, array() );
        if ( ! is_array( $raw ) ) {
            $raw = array();
        }

        // اگر حالت محدودسازی فعال نشده باشد (نصب مالک / پیش‌فرض)، تمام قابلیت‌ها باز هستند
        $mode = isset( $raw['mode'] ) ? (string) $raw['mode'] : 'unrestricted';
        if ( $mode !== 'enforced' ) {
            $entitlements = array(
                'mode'        => 'unrestricted',
                'is_expired'  => false,
                'expires_at'  => '',
                'max_vendors' => 0, // 0 = نامحدود
                'features'    => array_fill_keys( $all_slugs, true ),
                'plan_name'   => 'owner_full',
            );
            return function_exists( 'apply_filters' )
                ? apply_filters( 'wsc_license_entitlements', $entitlements )
                : $entitlements;
        }

        $expires_at = isset( $raw['expires_at'] ) ? trim( (string) $raw['expires_at'] ) : '';
        $is_expired = false;
        if ( $expires_at !== '' ) {
            $exp_ts = strtotime( $expires_at . ' 23:59:59' );
            $now_ts = function_exists( 'current_time' ) ? (int) current_time( 'timestamp' ) : time();
            if ( $exp_ts && $now_ts > $exp_ts ) {
                $is_expired = true;
            }
        }

        $enabled_map = array();
        $saved_feats = isset( $raw['features'] ) && is_array( $raw['features'] ) ? $raw['features'] : array();
        foreach ( $all_slugs as $slug ) {
            $enabled_map[ $slug ] = ! $is_expired && ! empty( $saved_feats[ $slug ] );
        }

        $entitlements = array(
            'mode'        => 'enforced',
            'is_expired'  => $is_expired,
            'expires_at'  => $expires_at,
            'max_vendors' => isset( $raw['max_vendors'] ) ? max( 1, (int) $raw['max_vendors'] ) : 1,
            'features'    => $enabled_map,
            'plan_name'   => isset( $raw['plan_name'] ) ? (string) $raw['plan_name'] : 'custom',
        );

        return function_exists( 'apply_filters' )
            ? apply_filters( 'wsc_license_entitlements', $entitlements )
            : $entitlements;
    }

    /**
     * بررسی فعال بودن یک ماژول مشخص
     *
     * @param string $feature_slug
     * @return bool
     */
    public static function is_feature_enabled( $feature_slug ) {
        $ent = self::get_entitlements();
        if ( $ent['mode'] !== 'enforced' ) {
            return true;
        }
        return ! empty( $ent['features'][ $feature_slug ] );
    }

    /**
     * حداکثر تعداد پنل مجاز (0 = نامحدود)
     *
     * @return int
     */
    public static function get_max_vendors() {
        $ent = self::get_entitlements();
        if ( $ent['mode'] !== 'enforced' ) {
            return 0;
        }
        if ( empty( $ent['features']['multi_vendor'] ) ) {
            return 1;
        }
        return max( 1, (int) $ent['max_vendors'] );
    }

    /**
     * آیا امکان افزودن پنل جدید با توجه به تعداد فعلی وجود دارد؟
     *
     * @param int $current_count
     * @return true|WP_Error
     */
    public static function can_add_vendor( $current_count ) {
        $current_count = max( 0, (int) $current_count );
        if ( $current_count === 0 ) {
            return true;
        }
        if ( ! self::is_feature_enabled( 'multi_vendor' ) ) {
            return new WP_Error(
                'feature_locked',
                __( 'ماژول چندپنلی (Multi-Vendor) در اشتراک فعلی شما غیرفعال است.', 'woo-snappshop-connector' )
            );
        }
        $max = self::get_max_vendors();
        if ( $max > 0 && $current_count >= $max ) {
            return new WP_Error(
                'vendor_limit_reached',
                sprintf( __( 'سقف مجاز اتصال پنل (%d پنل) در اشتراک فعلی پر شده است.', 'woo-snappshop-connector' ), $max )
            );
        }
        return true;
    }

    /**
     * بررسی مجوز انجام عملیات یک ماژول روی پنل انتخاب‌شده
     *
     * @param int    $vendor_account_id
     * @param string $feature_slug
     * @param array  $required_features ماژول‌های پیش‌نیاز اضافه (مثلاً order_sync)
     * @return true|WP_Error
     */
    public static function can_operate_on_vendor( $vendor_account_id, $feature_slug = 'order_operations', array $required_features = array( 'order_sync' ) ) {
        foreach ( $required_features as $req ) {
            if ( ! self::is_feature_enabled( $req ) ) {
                return self::locked_error( $req );
            }
        }
        if ( $feature_slug !== '' && ! self::is_feature_enabled( $feature_slug ) ) {
            return self::locked_error( $feature_slug );
        }

        $vid         = (int) $vendor_account_id;
        $primary_vid = class_exists( 'WSC_Vendor_Repository' ) ? (int) ( new WSC_Vendor_Repository() )->get_default_vendor_id() : 1;
        if ( $vid > 0 && $vid !== $primary_vid && ! self::is_feature_enabled( 'multi_vendor' ) ) {
            return self::locked_error( 'multi_vendor' );
        }

        return true;
    }

    /**
     * تولید خطای استاندارد WP_Error برای ماژول قفل‌شده
     *
     * @param string $feature_slug
     * @return WP_Error
     */
    public static function locked_error( $feature_slug ) {
        $all   = self::get_all_features();
        $label = isset( $all[ $feature_slug ]['label'] ) ? $all[ $feature_slug ]['label'] : $feature_slug;
        return new WP_Error(
            'wsc_feature_locked',
            sprintf( __( 'دسترسی به بخش «%s» در لایسنس فعلی غیرفعال یا منقضی شده است.', 'woo-snappshop-connector' ), $label )
        );
    }

    /**
     * پیام کوتاه اطلاع‌رسانی قفل بودن یک بخش در پنل ادمین
     *
     * @param string $feature_slug
     * @return string
     */
    public static function get_locked_notice_html( $feature_slug ) {
        $err = self::locked_error( $feature_slug );
        return '<div class="notice notice-warning" style="padding:12px 16px;"><p><strong>🔒 ' . esc_html( $err->get_error_message() ) . '</strong></p></div>';
    }
}
