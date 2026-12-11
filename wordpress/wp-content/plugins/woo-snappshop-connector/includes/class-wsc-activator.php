<?php
/**
 * فایل: class-wsc-activator.php (نسخه جدید و بهینه‌شده)
 * هدف: جلوگیری از Memory Exhausted / Timeout در فعال‌سازی
 * روش: ایجاد سریع جداول و اجرای Migration به صورت Background با Action Scheduler
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_Activator {

    const DB_SCHEMA_VERSION = '4.0.0';

    /**
     * فعال‌سازی افزونه — سریع و امن
     */
    public static function activate() {
		error_log( "[WSC-DEBUG-ACTIVATE] activate() called | old_version={$old_version} | mem=" . round(memory_get_usage()/1048576,1) . "MB | backtrace=" . wp_debug_backtrace_summary() );

error_log('[WSC Memory] Activator::activate() START: ' . round(memory_get_usage(true)/1024/1024, 2) . ' MB | peak: ' . round(memory_get_peak_usage(true)/1024/1024, 2) . ' MB');
error_log('[WSC Memory] Activator called from: ' . wp_debug_backtrace_summary());


        // نسخه قبلی دیتابیس
        $old_version = get_option( 'wsc_db_version', '0' );

        // ایجاد جداول (فقط dbDelta سریع، بدون هیچ Migration)
        self::create_tables_only();

        // ذخیره نسخه جدید
        update_option( 'wsc_db_version', self::DB_SCHEMA_VERSION );

        // اگر لازم است ارتقا انجام شود، Job پس‌زمینه ثبت کن
        if ( version_compare( $old_version, self::DB_SCHEMA_VERSION, '<' ) ) {
            self::schedule_background_migrations( $old_version );
        }

        error_log( "WSC Activator: Fast activation completed. Old version: {$old_version}" );
    }


    /**
     * فقط ایجاد جداول — بدون Migration
     */
    private static function create_tables_only() {

        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();

        // ---- جدول پنل‌های اسنپ‌شاپ (Multi-Vendor)
        $vendors_table = $wpdb->prefix . ( defined( 'WSC_VENDORS_TABLE' ) ? WSC_VENDORS_TABLE : 'wsc_vendors' );
        $sql_vendors = "CREATE TABLE $vendors_table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            vendor_code varchar(64) NOT NULL,
            label varchar(120) NOT NULL DEFAULT '',
            is_primary tinyint(1) DEFAULT 0,
            is_active tinyint(1) DEFAULT 1,
            api_user_agent varchar(255) DEFAULT '',
            api_token text,
            default_price_percent decimal(6,2) DEFAULT 0,
            max_discount_alert_percent decimal(5,2) DEFAULT 5,
            store_commission_percent decimal(5,2) DEFAULT 14,
            min_net_profit_percent decimal(6,2) DEFAULT 0,
            buybox_undercut_step int(11) DEFAULT 1000,
            reprice_cooldown_minutes int(11) DEFAULT 30,
            enable_auto_reprice tinyint(1) DEFAULT 0,
            auto_reprice_mode varchar(20) DEFAULT 'dry_run',
            auto_reprice_interval varchar(40) DEFAULT 'every_hour',
            reprice_max_step_percent decimal(5,2) DEFAULT 5,
            reprice_max_total_discount_percent decimal(5,2) DEFAULT 20,
            reprice_discount_days int(11) DEFAULT 7,
            reprice_batch_limit int(11) DEFAULT 20,
            anti_self_compete tinyint(1) DEFAULT 1,
            prefer_fbs_drain tinyint(1) DEFAULT 0,
            last_unit_guard_enabled tinyint(1) DEFAULT 1,
            last_unit_threshold int(11) DEFAULT 1,
            last_order_cursor varchar(100) DEFAULT '',
            bb_cron_next_page int(11) DEFAULT 1,
            last_reprice_report longtext,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_vendor_code (vendor_code),
            KEY idx_active (is_active)
        ) $charset;";
        dbDelta( $sql_vendors );

        // ---- جدول mapping
        $table = $wpdb->prefix . WSC_MAPPING_TABLE;

        $sql = "CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            vendor_account_id bigint(20) unsigned NOT NULL DEFAULT 1,
            wc_product_id bigint(20) unsigned NOT NULL DEFAULT 0,
            wc_variation_sku varchar(100) NOT NULL,
            snapp_shop_id varchar(100) NOT NULL,
            snapp_product_name varchar(255) DEFAULT '',
            is_ignored tinyint(1) DEFAULT 0,
            snapp_price bigint(20) unsigned DEFAULT 0,
            snapp_stock int(11) DEFAULT 0,
            snapp_warehouse_stock int(11) DEFAULT 0,
            discount_enabled tinyint(1) DEFAULT 0,
            special_price bigint(20) unsigned DEFAULT 0,
            special_price_stock int(11) DEFAULT 0,
            special_price_start_at date DEFAULT NULL,
            special_price_end_at date DEFAULT NULL,
            discount_price_markup_percent decimal(5,2) DEFAULT 0,
            discount_exception_approved tinyint(1) DEFAULT 0,
            approved_effective_price bigint(20) unsigned DEFAULT 0,
            discount_base_price bigint(20) unsigned DEFAULT 0,
            vendor_product_info_id varchar(100) DEFAULT '',
            parent_product_number varchar(50) DEFAULT '',
            product_number varchar(50) DEFAULT '',
            buy_box_price bigint(20) unsigned DEFAULT NULL,
            is_buy_box tinyint(1) DEFAULT 0,
            is_blacklist tinyint(1) DEFAULT 0,
            reference_price bigint(20) unsigned DEFAULT 0,
            snapp_active tinyint(1) DEFAULT 1,
            buy_box_updated_at datetime DEFAULT NULL,
            warehouse_stock_updated_at datetime DEFAULT NULL,
            last_pushed_stock int(11) DEFAULT NULL,
            last_remote_accepted_stock int(11) DEFAULT NULL,
            last_pushed_at datetime DEFAULT NULL,
            auto_reprice_locked tinyint(1) DEFAULT 0,
            last_reprice_at datetime DEFAULT NULL,
            last_reprice_price bigint(20) unsigned DEFAULT 0,
            last_reprice_note varchar(255) DEFAULT '',
            last_synced timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY unique_vendor_snapp (vendor_account_id, snapp_shop_id),
            KEY idx_vendor_wc (vendor_account_id, wc_product_id),
            KEY idx_wc_product (wc_product_id),
            KEY idx_wc_sku (wc_variation_sku),
            KEY idx_parent_prod (parent_product_number),
            KEY idx_last_synced (last_synced)
        ) $charset;";
        dbDelta( $sql );

        // ---- جدول sync log
        $log_table = $wpdb->prefix . WSC_SYNC_LOG_TABLE;
        $sql2 = "CREATE TABLE $log_table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            vendor_account_id bigint(20) unsigned NOT NULL DEFAULT 1,
            product_id bigint(20) unsigned NOT NULL,
            parent_id bigint(20) unsigned DEFAULT 0,
            sku varchar(100) NOT NULL,
            snapp_id varchar(100) NOT NULL,
            price_sent bigint(20) unsigned NOT NULL,
            stock_sent int(11) NOT NULL,
            status varchar(20) NOT NULL,
            attempt tinyint(1) DEFAULT 1,
            error_message text,
            created_at datetime NOT NULL,
            PRIMARY KEY (id),
            KEY idx_product (product_id),
            KEY idx_parent (parent_id),
            KEY idx_sku (sku),
            KEY idx_snapp (snapp_id),
            KEY idx_status (status),
            KEY idx_created (created_at)
        ) $charset;";
        dbDelta( $sql2 );

        // ---- جدول سفارشات
        $orders = $wpdb->prefix . 'wsc_snapp_orders';
        $sql3 = "CREATE TABLE $orders (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            vendor_account_id bigint(20) unsigned NOT NULL DEFAULT 1,
            order_number varchar(100) NOT NULL,
            snapp_order_id varchar(100) DEFAULT NULL,
            wc_order_id bigint(20) unsigned DEFAULT NULL,
            wc_order_created tinyint(1) DEFAULT 0,
            snapp_status varchar(50) NOT NULL,
            local_status varchar(50) NOT NULL DEFAULT 'pending',
            item_origin varchar(50) DEFAULT NULL,
            order_date datetime NOT NULL,
            cancel_date datetime DEFAULT NULL,
            return_request_date datetime DEFAULT NULL,
            return_confirmed_date datetime DEFAULT NULL,
            return_received_date date DEFAULT NULL,
            items_json longtext NOT NULL,
            total_amount bigint(20) unsigned DEFAULT 0,
            notes text DEFAULT NULL,
            sync_errors text DEFAULT NULL,
            stock_manually_adjusted tinyint(1) DEFAULT 0,
            is_damaged tinyint(1) DEFAULT 0,
            damage_reason varchar(255) DEFAULT NULL,
            claim_ticket_no varchar(100) DEFAULT NULL,
            claim_status varchar(50) DEFAULT 'none',
            claim_amount bigint(20) unsigned DEFAULT 0,
            claim_settled_date date DEFAULT NULL,
            claim_notes text DEFAULT NULL,
            store_settled tinyint(1) DEFAULT 0,
            store_settled_date date DEFAULT NULL,
            store_settlement_notes text DEFAULT NULL,
            last_event_uuid varchar(64) DEFAULT '',
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY order_number (order_number)
        ) $charset;";
        dbDelta( $sql3 );

        // ---- جدول رویدادهای پردازش‌شده سفارش (حذف تکراری بر اساس uuid)
        $events_table = $wpdb->prefix . 'wsc_order_events';
        $sql_events = "CREATE TABLE $events_table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            vendor_account_id bigint(20) unsigned NOT NULL DEFAULT 1,
            event_uuid varchar(64) NOT NULL,
            event_type varchar(50) NOT NULL DEFAULT '',
            order_number varchar(100) NOT NULL DEFAULT '',
            source varchar(30) NOT NULL DEFAULT 'polling',
            event_at datetime DEFAULT NULL,
            processed_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_event_uuid (event_uuid),
            KEY idx_vendor_order (vendor_account_id, order_number),
            KEY idx_processed_at (processed_at)
        ) $charset;";
        dbDelta( $sql_events );

        // ---- جدول اعلان‌ها
        $notifications = $wpdb->prefix . 'wsc_notifications';
        $sql4 = "CREATE TABLE $notifications (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            type varchar(50) NOT NULL,
            title varchar(255) NOT NULL,
            message text NOT NULL,
            order_id bigint(20) unsigned DEFAULT NULL,
            is_read tinyint(1) DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_type (type),
            KEY idx_is_read (is_read),
            KEY idx_created (created_at)
        ) $charset;";
        dbDelta( $sql4 );
    }


    /**
     * ثبت Job برای انجام Migration در پس‌زمینه
     */
    private static function schedule_background_migrations( $old_version ) {

        if ( ! function_exists( 'as_schedule_single_action' ) ) {
            // اگر action scheduler نیست، مهاجرت را به کرون منتقل کن
            wp_schedule_single_event( time() + 10, 'wsc_run_background_migration', array( $old_version ) );
            return;
        }

        // WooCommerce Action Scheduler (بهترین حالت)
        as_schedule_single_action(
            time() + 5,
            'wsc_run_background_migration',
            array( $old_version ),
            'wsc-migrations'
        );
    }
}


/**
 * اجرای Background Migration (خارج از Activation)
 * این تابع سبک است و می‌تواند بزرگ باشد چون در background است.
 */
add_action( 'wsc_run_background_migration', function( $old_version ) {

    require_once WSC_PLUGIN_DIR . 'includes/class-wsc-migration-runner.php';

    $runner = new WSC_Migration_Runner( $old_version );
    $runner->run_all();

}, 10, 1 );
