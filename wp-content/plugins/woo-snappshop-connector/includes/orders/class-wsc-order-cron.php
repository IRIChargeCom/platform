<?php
/**
 * فایل: includes/orders/class-wsc-order-cron.php
 * تنظیم و راه‌اندازی کرون جاب برای دریافت خودکار رویدادهای سفارش
 * 
 * @package WooCommerce SnappShop Connector
 * @since 2.0.0
 * @version 2.0.1 (رفع حلقه بی‌نهایت در هنگام فعال‌سازی)
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_Order_Cron {

    const HOOK_NAME      = 'wsc_fetch_order_events';
    const LOCK_TRANSIENT = 'wsc_order_cron_running';
    const FALLBACK_OPT   = 'wsc_last_order_list_fallback_ts';

    public function __construct() {
        add_action( 'init', array( $this, 'schedule_events_if_needed' ) );
        add_action( self::HOOK_NAME, array( $this, 'run_sync' ) );
        add_filter( 'cron_schedules', array( $this, 'add_cron_interval' ) );
        add_action( 'update_option_wsc_settings', array( $this, 'reschedule_on_settings_change' ), 10, 0 );
    }

    /**
     * افزودن بازه زمانی داینامیک (پیش‌فرض ۱ دقیقه) به کرون وردپرس
     *
     * @param array $schedules
     * @return array
     */
    public function add_cron_interval( $schedules ) {
        $mins = max( 1, (int) WSC_Settings::get( 'order_sync_interval_minutes', 1 ) );
        $schedules['wsc_order_sync_custom'] = array(
            'interval' => $mins * 60,
            'display'  => sprintf( __( 'هر %d دقیقه (اسنپ‌شاپ)', 'woo-snappshop-connector' ), $mins ),
        );
        $schedules['every_five_minutes'] = array(
            'interval' => 300,
            'display'  => __( 'Every 5 minutes', 'woo-snappshop-connector' ),
        );
        return $schedules;
    }

    /**
     * زمان‌بندی یا بروزرسانی رویداد کرون بر اساس بازه انتخابی در تنظیمات
     */
    public function schedule_events_if_needed() {
        if ( wp_doing_ajax() || wp_doing_cron() ) {
            return;
        }
        $this->sync_schedule();
    }

    /**
     * بازتنظیم زمان‌بندی پس از تغییر تنظیمات
     */
    public function reschedule_on_settings_change() {
        $this->sync_schedule( true );
    }

    private function sync_schedule( $force_check = false ) {
        if ( class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'order_sync' ) ) {
            wp_clear_scheduled_hook( self::HOOK_NAME );
            return;
        }

        $next = wp_next_scheduled( self::HOOK_NAME );
        if ( $next ) {
            $event = function_exists( 'wp_get_scheduled_event' ) ? wp_get_scheduled_event( self::HOOK_NAME ) : null;
            if ( $force_check || ( $event && isset( $event->schedule ) && $event->schedule !== 'wsc_order_sync_custom' ) ) {
                wp_clear_scheduled_hook( self::HOOK_NAME );
                $next = false;
            }
        }

        if ( ! $next ) {
            wp_schedule_event( time() + 15, 'wsc_order_sync_custom', self::HOOK_NAME, array() );
        }
    }

    /**
     * اجرای همگام‌سازی سفارشات (فراخوانی شده توسط کرون با پشتیبانی از چند پنل و Fallback قابل تنظیم)
     *
     * @return void
     */
    public function run_sync() {
        if ( ! class_exists( 'WooCommerce' ) ) {
            return;
        }
        if ( class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'order_sync' ) ) {
            return;
        }

        if ( get_transient( self::LOCK_TRANSIENT ) ) {
            return;
        }
        set_transient( self::LOCK_TRANSIENT, true, 120 );

        try {
            $vendors = array();
            if ( class_exists( 'WSC_Vendor_Repository' ) ) {
                $v_repo  = new WSC_Vendor_Repository();
                $vendors = $v_repo->get_all( true );
            }
            $vendor_ids = ! empty( $vendors ) ? wp_list_pluck( $vendors, 'id' ) : array( null );
            if ( count( $vendor_ids ) > 1 && class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'multi_vendor' ) ) {
                $vendor_ids = array( $vendor_ids[0] );
            }

            $any_error = false;
            foreach ( $vendor_ids as $vid ) {
                $order_sync = WSC_Plugin::get_instance()->get_order_sync( $vid );
                $result     = $order_sync->sync_events();
                if ( is_wp_error( $result ) ) {
                    $any_error = true;
                }
            }

            // اجرای لیست کامل سفارش‌ها (Fallback) فقط در صورت خطا یا رسیدن بازه دقیقه‌ای تنظیمات
            $fallback_enabled       = (bool) WSC_Settings::get( 'order_list_fallback_enabled', 1 );
            $fallback_interval_mins = max( 5, (int) WSC_Settings::get( 'order_list_fallback_interval_minutes', 30 ) );
            $fallback_days          = max( 1, min( 30, (int) WSC_Settings::get( 'order_list_fallback_days', 3 ) ) );
            $last_fallback_ts       = (int) get_option( self::FALLBACK_OPT, 0 );

            if ( $any_error || ( $fallback_enabled && ( time() - $last_fallback_ts ) >= ( $fallback_interval_mins * 60 ) ) ) {
                WSC_Logger::info( "Order Cron: Running list fallback sync ({$fallback_days} days, error=" . ( $any_error ? '1' : '0' ) . ")." );
                foreach ( $vendor_ids as $vid ) {
                    WSC_Plugin::get_instance()->get_order_sync( $vid )->sync_orders_from_list( $fallback_days );
                }
                update_option( self::FALLBACK_OPT, time() );
            }

            if ( class_exists( 'WSC_Settings' ) && WSC_Settings::is_central_oms_enabled() && class_exists( 'WSC_OMS_Client' ) ) {
                $oms = new WSC_OMS_Client();
                $oms->dispatch_snapp_push_queue( 100, false );
                $oms->dispatch_woo_push_queue( 100 );
            }
        } catch ( Exception $e ) {
            WSC_Logger::error( 'Order Cron Exception: ' . $e->getMessage() );
        }

        delete_transient( self::LOCK_TRANSIENT );
    }
}