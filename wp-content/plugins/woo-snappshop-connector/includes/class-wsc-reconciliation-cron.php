<?php
/**
 * فایل: includes/class-wsc-reconciliation-cron.php
 * کرون‌جاب خودکار جهت بررسی و رفع مغایرت موجودی و قیمت بین ووکامرس و اسنپ‌شاپ
 * 
 * @package WooCommerce SnappShop Connector
 * @since 2.1.5
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_Reconciliation_Cron {

    const HOOK_NAME         = 'wsc_reconcile_mismatched_products';
    const HOOK_FBS_SNAPSHOT = 'wsc_fbs_snapshot_collector';
    const LOCK_TRANSIENT    = 'wsc_reconciliation_running';

    public function __construct() {
        add_action( 'init', array( $this, 'schedule_events_if_needed' ) );
        add_action( self::HOOK_NAME, array( $this, 'run_reconciliation' ) );
        add_action( self::HOOK_FBS_SNAPSHOT, array( $this, 'run_fbs_snapshot_collector' ) );
        add_filter( 'cron_schedules', array( $this, 'add_cron_intervals' ) );
    }

    /**
     * افزودن بازه‌های زمانی اختصاصی به کرون وردپرس
     *
     * @param array $schedules
     * @return array
     */
    public function add_cron_intervals( $schedules ) {
        if ( ! isset( $schedules['every_thirty_minutes'] ) ) {
            $schedules['every_thirty_minutes'] = array(
                'interval' => 1800,
                'display'  => __( 'هر ۳۰ دقیقه', 'woo-snappshop-connector' )
            );
        }
        if ( ! isset( $schedules['every_hour'] ) ) {
            $schedules['every_hour'] = array(
                'interval' => 3600,
                'display'  => __( 'هر یک ساعت', 'woo-snappshop-connector' )
            );
        }
        if ( ! isset( $schedules['every_two_hours'] ) ) {
            $schedules['every_two_hours'] = array(
                'interval' => 7200,
                'display'  => __( 'هر ۲ ساعت', 'woo-snappshop-connector' )
            );
        }
        if ( ! isset( $schedules['every_six_hours'] ) ) {
            $schedules['every_six_hours'] = array(
                'interval' => 21600,
                'display'  => __( 'هر ۶ ساعت', 'woo-snappshop-connector' )
            );
        }
        return $schedules;
    }

    /**
     * زمان‌بندی رویداد کرون در صورت فعال بودن در تنظیمات
     */
    public function schedule_events_if_needed() {
        if ( wp_doing_ajax() || wp_doing_cron() ) {
            return;
        }

        $enabled = (bool) WSC_Settings::get( 'enable_auto_reconciliation', 1 );
        $interval = WSC_Settings::get( 'auto_reconciliation_interval', 'every_hour' );

        $timestamp = wp_next_scheduled( self::HOOK_NAME );

        if ( ! $enabled ) {
            if ( $timestamp ) {
                wp_unschedule_event( $timestamp, self::HOOK_NAME );
            }
            return;
        }

        if ( ! $timestamp ) {
            wp_schedule_event( time() + 300, $interval, self::HOOK_NAME, array() );
        }

        // Phase 5: Schedule 30-60 min FBS warehouse_stock snapshot collector per active vendor
        $snap_ts = wp_next_scheduled( self::HOOK_FBS_SNAPSHOT );
        $oms_on  = class_exists( 'WSC_Settings' ) && WSC_Settings::is_central_oms_enabled();
        if ( ! $oms_on ) {
            if ( $snap_ts ) {
                wp_unschedule_event( $snap_ts, self::HOOK_FBS_SNAPSHOT );
            }
        } elseif ( ! $snap_ts ) {
            $snap_interval = WSC_Settings::get( 'fbs_snapshot_interval', 'every_thirty_minutes' );
            if ( ! in_array( $snap_interval, array( 'every_thirty_minutes', 'every_hour' ), true ) ) {
                $snap_interval = 'every_thirty_minutes';
            }
            wp_schedule_event( time() + 120, $snap_interval, self::HOOK_FBS_SNAPSHOT, array() );
        }
    }

    /**
     * Phase 5: Poll GET /vendors/{vendor_id}/products per active vendor and push snapshots to OMS.
     */
    public function run_fbs_snapshot_collector() {
        if ( ! class_exists( 'WooCommerce' ) || ! class_exists( 'WSC_Settings' ) || ! WSC_Settings::is_central_oms_enabled() ) {
            return;
        }
        if ( class_exists( 'WSC_Queue_Manager' ) ) {
            $queue = new WSC_Queue_Manager();
            $queue->schedule_id_fetch_job( 1, null );
            WSC_Logger::info( 'WSC Phase 5 FBS Snapshot Collector: Scheduled GET /vendors/{vendor_id}/products polling for active vendors.' );
        }
    }

    /**
     * اجرای خودکار مغایرت‌گیری و همگام‌سازی
     */
    public function run_reconciliation() {
        if ( ! class_exists( 'WooCommerce' ) ) {
            return;
        }

        if ( class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'core_sync' ) ) {
            return;
        }

        $enabled = (bool) WSC_Settings::get( 'enable_auto_reconciliation', 1 );
        if ( ! $enabled ) {
            return;
        }

        // جلوگیری از اجرای موازی با transient lock
        if ( get_transient( self::LOCK_TRANSIENT ) ) {
            WSC_Logger::info( 'WSC Reconciliation: Already running. Skipping this cycle.' );
            return;
        }
        set_transient( self::LOCK_TRANSIENT, true, 600 );

        try {
            if ( class_exists( 'WSC_Settings' ) && WSC_Settings::is_central_oms_enabled() && class_exists( 'WSC_OMS_Client' ) ) {
                $oms = new WSC_OMS_Client();
                $oms->dispatch_snapp_push_queue( 100, false );
                $oms->dispatch_woo_push_queue( 100 );
                WSC_Logger::info( 'WSC Reconciliation: Drained central_api outbox push queues (SSOT mode).' );
                delete_transient( self::LOCK_TRANSIENT );
                return;
            }

            $mismatched_ids = $this->get_mismatched_product_ids( 100 );

            if ( empty( $mismatched_ids ) ) {
                WSC_Logger::info( 'WSC Reconciliation: No mismatched products found. Everything is in sync.' );
                delete_transient( self::LOCK_TRANSIENT );
                return;
            }

            WSC_Logger::info( sprintf( 'WSC Reconciliation: Found %d mismatched products. Starting bulk sync...', count( $mismatched_ids ) ) );

            $coordinator = WSC_Plugin::get_instance()->get_sync_coordinator();
            $result = $coordinator->sync_products_bulk( $mismatched_ids );

            if ( is_array( $result ) && isset( $result['stats'] ) ) {
                WSC_Logger::info( sprintf(
                    'WSC Reconciliation completed: Total: %d, Success: %d, Failed: %d',
                    $result['stats']['total'],
                    $result['stats']['success'],
                    $result['stats']['failed']
                ) );
            }
            // بررسی و کشف خودکار محصولات جدید ثبت شده در اسنپ (هر ۱۲ ساعت یک‌بار)
            $last_auto_fetch = (int) get_option( 'wsc_last_auto_id_fetch_time', 0 );
            if ( time() - $last_auto_fetch > 12 * HOUR_IN_SECONDS ) {
                update_option( 'wsc_last_auto_id_fetch_time', time() );
                $queue = WSC_Plugin::get_instance()->get_queue_manager();
                $queue->schedule_id_fetch_job( 1 );
                WSC_Logger::info( 'WSC Reconciliation: Triggered background auto-discovery for newly created products in Snapp.' );
            }
        } catch ( Exception $e ) {
            WSC_Logger::error( 'WSC Reconciliation Exception: ' . $e->getMessage() );
        }

        delete_transient( self::LOCK_TRANSIENT );
    }

    /**
     * استخراج شناسه‌های محصولات دارای مغایرت با اولویت کالاهای ناموجود
     *
     * @param int $limit
     * @return array
     */
    public function get_mismatched_product_ids( $limit = 100 ) {
        global $wpdb;

        $map_table = $wpdb->prefix . WSC_MAPPING_TABLE;
        $default_percent = (float) WSC_Settings::get( 'default_price_percent', 0 );
        $today = current_time( 'Y-m-d' );

        $has_vendors_tbl = class_exists( 'WSC_Vendor_Repository' );
        $vendors_table   = $wpdb->prefix . ( defined( 'WSC_VENDORS_TABLE' ) ? WSC_VENDORS_TABLE : 'wsc_vendors' );
        $pct_expr        = $has_vendors_tbl ? "IFNULL(v.default_price_percent, {$default_percent})" : "{$default_percent}";
        $vendors_join    = $has_vendors_tbl ? "LEFT JOIN {$vendors_table} v ON (v.id = IFNULL(m.vendor_account_id, 1))" : '';
        $vendors_where   = $has_vendors_tbl ? " AND (v.is_active IS NULL OR v.is_active = 1)" : '';

        $base_price_sql = "
            CASE 
                WHEN IFNULL(CAST(pm_manual.meta_value AS DECIMAL(15,2)), 0) > 0 
                    THEN ROUND(CAST(pm_manual.meta_value AS DECIMAL(15,2)), -2)
                WHEN {$pct_expr} > 0 
                    THEN ROUND(CAST(pm_price.meta_value AS DECIMAL(15,2)) * (1 + ({$pct_expr} / 100)), -2)
                ELSE ROUND(CAST(pm_price.meta_value AS DECIMAL(15,2)), -2)
            END
        ";

        $raw_stock_sql     = 'IFNULL(CAST(pm_stock.meta_value AS SIGNED), 0)';
        $norm_wc_stock_sql = "GREATEST(0, {$raw_stock_sql})";
        $desired_stock_sql = $has_vendors_tbl
            ? WSC_Stock_Policy::build_desired_stock_sql( $raw_stock_sql, 'v', 'm' )
            : $norm_wc_stock_sql;

        $expected_snapp_price_sql = "
            CASE
                WHEN m.discount_enabled = 1
                     AND m.special_price > 0
                     AND (m.special_price_end_at IS NULL OR m.special_price_end_at >= %s)
                     AND m.discount_price_markup_percent > 0
                     AND {$norm_wc_stock_sql} > 0
                    THEN ROUND(({$base_price_sql}) * (1 + (m.discount_price_markup_percent / 100)))
                ELSE ({$base_price_sql})
            END
        ";

        $exception_valid_sql = "(m.discount_exception_approved = 1 AND m.discount_base_price > 0 AND m.discount_base_price = ({$base_price_sql}))";

        // کوئری مستقیم SQL با بهینه‌سازی بالا و بدون لود کردن آبجکت‌های سنگین
        // اتصال از طریق p.ID = m.wc_product_id انجام می‌شود تا تداخل Collation رشته‌ای روی SKU رخ ندهد
        $sql = "
            SELECT 
                p.ID,
                {$norm_wc_stock_sql} AS wc_stock,
                ({$desired_stock_sql}) AS desired_stock,
                m.snapp_stock,
                IFNULL(CAST(pm_price.meta_value AS DECIMAL(15,2)), 0) AS wc_price,
                IFNULL(CAST(pm_manual.meta_value AS DECIMAL(15,2)), 0) AS manual_price,
                m.snapp_price,
                CASE 
                    WHEN (({$desired_stock_sql}) <= 0 AND GREATEST(0, m.snapp_stock) > 0) THEN 1
                    WHEN (
                        NOT {$exception_valid_sql}
                        AND m.snapp_price < ({$expected_snapp_price_sql})
                        AND (({$desired_stock_sql}) > 0 OR GREATEST(0, m.snapp_stock) > 0)
                    ) THEN 2
                    WHEN (GREATEST(0, m.snapp_stock) != ({$desired_stock_sql})) THEN 3
                    WHEN (({$desired_stock_sql}) > 0 OR GREATEST(0, m.snapp_stock) > 0) THEN 4
                    ELSE 5
                END AS priority_level
            FROM {$wpdb->posts} p
            INNER JOIN {$map_table} m ON (p.ID = m.wc_product_id AND m.is_ignored = 0)
            {$vendors_join}
            LEFT JOIN {$wpdb->postmeta} pm_stock ON (p.ID = pm_stock.post_id AND pm_stock.meta_key = '_stock')
            LEFT JOIN {$wpdb->postmeta} pm_price ON (p.ID = pm_price.post_id AND pm_price.meta_key = '_price')
            LEFT JOIN {$wpdb->postmeta} pm_manual ON (p.ID = pm_manual.post_id AND pm_manual.meta_key = '_snappshop_manual_price')
            WHERE p.post_type IN ('product', 'product_variation')
              AND p.post_status = 'publish'
              {$vendors_where}
              AND m.snapp_shop_id IS NOT NULL
              AND m.snapp_shop_id != ''
              AND (
                  (GREATEST(0, m.snapp_stock) != ({$desired_stock_sql}))
                  OR (
                      NOT {$exception_valid_sql}
                      AND m.snapp_price != ({$expected_snapp_price_sql})
                  )
              )
            ORDER BY priority_level ASC, p.ID DESC
            LIMIT %d
        ";

        $results = $wpdb->get_results( $wpdb->prepare( $sql, $today, $today, $limit ) );

        if ( empty( $results ) ) {
            return array();
        }

        return array_unique( array_map( 'intval', wp_list_pluck( $results, 'ID' ) ) );
    }
}
