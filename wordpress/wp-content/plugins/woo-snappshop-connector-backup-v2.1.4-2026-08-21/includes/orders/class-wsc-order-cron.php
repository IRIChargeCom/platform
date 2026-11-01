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

    public function __construct() {
        // ✅ استفاده از init به جای wp برای جلوگیری از اجرا در درخواست فعال‌سازی
        add_action( 'init', array( $this, 'schedule_events_if_needed' ) );
        add_action( 'wsc_fetch_order_events', array( $this, 'run_sync' ) );
        add_filter( 'cron_schedules', array( $this, 'add_cron_interval' ) );
    }

    /**
     * افزودن بازه زمانی ۵ دقیقه‌ای به کرون وردپرس
     *
     * @param array $schedules
     * @return array
     */
    public function add_cron_interval( $schedules ) {
        $schedules['every_five_minutes'] = array(
            'interval' => 300,
            'display'  => __( 'Every 5 minutes', 'woo-snappshop-connector' )
        );
        return $schedules;
    }

    /**
     * زمان‌بندی رویداد کرون فقط در صورت نیاز و در پنل مدیریت یا فرانت‌اند
     * (اجرا نمی‌شود در AJAX، یا درخواست‌های کرون)
     *
     * @return void
     */
    public function schedule_events_if_needed() {
        // از اجرا در محیط AJAX و خود کرون جلوگیری می‌کند (اما در ادمین و فرانت زمان‌بندی را انجام می‌دهد)
        if ( wp_doing_ajax() || wp_doing_cron() ) {
            return;
        }

        if ( ! wp_next_scheduled( 'wsc_fetch_order_events' ) ) {
            wp_schedule_event( time(), 'every_five_minutes', 'wsc_fetch_order_events', array() );
        }
    }

    /**
     * اجرای همگام‌سازی سفارشات (فراخوانی شده توسط کرون)
     *
     * @return void
     */
    public function run_sync() {
        // بررسی می‌کند که ووکامرس وجود داشته باشد
        if ( ! class_exists( 'WooCommerce' ) ) {
            return;
        }

        $order_sync = WSC_Plugin::get_instance()->get_order_sync();
        $result = $order_sync->sync_events();

        // اگر همگام‌سازی رویدادها با خطا مواجه شد یا هیچ رویداد جدیدی یافت نشد، از مکانیسم Fallback استفاده کن
        if ( is_wp_error( $result ) || ( is_array( $result ) && isset( $result['total_processed_events'] ) && $result['total_processed_events'] === 0 ) ) {
            WSC_Logger::info( "Cron: Events sync returned 0 events or failed. Running fallback sync from orders list (last 3 days)." );
            $order_sync->sync_orders_from_list( 3 );
        }
    }
}