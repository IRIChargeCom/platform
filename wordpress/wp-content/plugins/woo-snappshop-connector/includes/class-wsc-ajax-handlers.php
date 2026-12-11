<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_Ajax_Handlers {

    private $sync_coordinator;
    private $log_repo;

    public function __construct() {

        $plugin = WSC_Plugin::get_instance();
        $this->sync_coordinator = $plugin->get_sync_coordinator();
        $this->log_repo         = new WSC_Sync_Log_Repository();

        // Product sync
        add_action( 'wp_ajax_wsc_sync_batch', array( $this, 'handle_sync_batch' ) );
        add_action( 'wp_ajax_wsc_sync_single', array( $this, 'handle_sync_single' ) );
        add_action( 'wp_ajax_wsc_toggle_product_active', array( $this, 'handle_toggle_product_active' ) );

        // Live Check & Pull
        add_action( 'wp_ajax_wsc_live_check_single', array( $this, 'handle_live_check_single' ) );
        add_action( 'wp_ajax_wsc_live_check_batch', array( $this, 'handle_live_check_batch' ) );

        // Logs
        add_action( 'wp_ajax_wsc_delete_logs', array( $this, 'handle_delete_logs' ) );
        add_action( 'wp_ajax_wsc_get_sync_stats', array( $this, 'handle_get_sync_stats' ) );

        // Fetch all mapped products
        add_action( 'wp_ajax_wsc_get_all_mapped_products', array( $this, 'handle_get_all_mapped_products' ) );
        add_action( 'wp_ajax_wsc_get_all_mismatched_products', array( $this, 'handle_get_all_mismatched_products' ) );

        // Migration AJAX endpoints
        add_action( 'wp_ajax_wsc_get_migration_status', array( $this, 'handle_get_migration_status' ) );
        add_action( 'wp_ajax_wsc_run_migration_ajax', array( $this, 'handle_run_migration_ajax' ) );

        // Orphaned products
        add_action( 'wp_ajax_wsc_toggle_orphaned_ignore', array( $this, 'handle_toggle_orphaned_ignore' ) );

        // Orders
        add_action( 'wp_ajax_wsc_fetch_order_events_immediate', array( $this, 'handle_fetch_order_events_immediate' ) );
        add_action( 'wp_ajax_wsc_set_return_date', array( $this, 'handle_set_return_date' ) );
        add_action( 'wp_ajax_wsc_debug_orders_api', array( $this, 'handle_debug_orders_api' ) );
        add_action( 'wp_ajax_wsc_retry_wc_order', array( $this, 'handle_retry_wc_order' ) );

        // Order Operations (Express, FBM, Normal, Ship by Seller, Reasons)
        add_action( 'wp_ajax_wsc_order_op_list', array( $this, 'handle_order_op_list' ) );
        add_action( 'wp_ajax_wsc_order_op_details', array( $this, 'handle_order_op_details' ) );
        add_action( 'wp_ajax_wsc_order_op_reasons', array( $this, 'handle_order_op_reasons' ) );
        add_action( 'wp_ajax_wsc_order_op_action', array( $this, 'handle_order_op_action' ) );

        // Claims & Damages Tracker
        add_action( 'wp_ajax_wsc_save_order_claim', array( $this, 'handle_save_order_claim' ) );
        add_action( 'wp_ajax_wsc_update_claim_status', array( $this, 'handle_update_claim_status' ) );

        // FBS Snapp API Warehouse Stock Scanner
        add_action( 'wp_ajax_wsc_fbs_scan_page', array( $this, 'handle_fbs_scan_page' ) );
        add_action( 'wp_ajax_wsc_probe_single_product', array( $this, 'handle_probe_single_product' ) );

        // Store Settlement & Accounting
        add_action( 'wp_ajax_wsc_toggle_store_settled', array( $this, 'handle_toggle_store_settled' ) );

        // Discounts Management
        add_action( 'wp_ajax_wsc_discount_search_sku', array( $this, 'handle_discount_search_sku' ) );
        add_action( 'wp_ajax_wsc_discount_apply', array( $this, 'handle_discount_apply' ) );
        add_action( 'wp_ajax_wsc_discount_remove', array( $this, 'handle_discount_remove' ) );
        add_action( 'wp_ajax_wsc_discount_live_refresh', array( $this, 'handle_discount_live_refresh' ) );
        add_action( 'wp_ajax_wsc_discount_get_excessive', array( $this, 'handle_discount_get_excessive' ) );
        add_action( 'wp_ajax_wsc_discount_approve_exception', array( $this, 'handle_discount_approve_exception' ) );

        // BuyBox Competitor Monitor & Auto Repricer
        add_action( 'wp_ajax_wsc_buybox_get_monitor', array( $this, 'handle_buybox_get_monitor' ) );
        add_action( 'wp_ajax_wsc_buybox_scan_page', array( $this, 'handle_buybox_scan_page' ) );
        add_action( 'wp_ajax_wsc_buybox_toggle_auto_reprice', array( $this, 'handle_buybox_toggle_auto_reprice' ) );
        add_action( 'wp_ajax_wsc_buybox_run_reprice', array( $this, 'handle_buybox_run_reprice' ) );
        add_action( 'wp_ajax_wsc_buybox_toggle_lock', array( $this, 'handle_buybox_toggle_lock' ) );
        add_action( 'wp_ajax_wsc_buybox_set_min_profit', array( $this, 'handle_buybox_set_min_profit' ) );

        // Multi-Vendor Panels & Manual Fallback
        add_action( 'wp_ajax_wsc_vendor_save', array( $this, 'handle_vendor_save' ) );
        add_action( 'wp_ajax_wsc_vendor_discover', array( $this, 'handle_vendor_discover' ) );
        add_action( 'wp_ajax_wsc_vendor_delete', array( $this, 'handle_vendor_delete' ) );
        add_action( 'wp_ajax_wsc_vendor_set_primary', array( $this, 'handle_vendor_set_primary' ) );
        add_action( 'wp_ajax_wsc_vendor_test', array( $this, 'handle_vendor_test' ) );
        add_action( 'wp_ajax_wsc_vendor_fetch_ids', array( $this, 'handle_vendor_fetch_ids' ) );
        add_action( 'wp_ajax_wsc_vendor_fetch_progress', array( $this, 'handle_vendor_fetch_progress' ) );
        add_action( 'wp_ajax_wsc_run_order_list_fallback_now', array( $this, 'handle_run_order_list_fallback_now' ) );

        // On-demand Cross-Panel SKU Migrator (loaded only when invoked from UI box)
        add_action( 'wp_ajax_wsc_sku_migrate_scan_page', array( $this, 'handle_sku_migrate_scan_page' ) );
        add_action( 'wp_ajax_wsc_sku_migrate_apply', array( $this, 'handle_sku_migrate_apply' ) );
    }

    /**
     * دریافت شناسه پنل ارسالی در درخواست AJAX (یا پنل اصلی)
     */
    private function get_requested_vendor_id() {
        $vid = isset( $_POST['vendor_account_id'] ) ? (int) $_POST['vendor_account_id'] : 0;
        if ( $vid <= 0 && class_exists( 'WSC_Vendor_Repository' ) ) {
            $vid = ( new WSC_Vendor_Repository() )->get_default_vendor_id();
        }
        $vid = max( 1, $vid );
        if ( $vid > 1 && class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'multi_vendor' ) ) {
            return ( new WSC_Vendor_Repository() )->get_default_vendor_id();
        }
        return $vid;
    }

    /**
     * بررسی فعال بودن ماژول در سیستم مجوز
     */
    private function require_feature( $slug ) {
        if ( class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( $slug ) ) {
            $err = WSC_License_Manager::locked_error( $slug );
            wp_send_json_error( array( 'message' => $err->get_error_message() ) );
        }
    }

    /**
     * بررسی nonce و سطح دسترسی
     */
    private function check_permission_and_nonce() {

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array(
                'message' => __( 'شما مجوز انجام این عملیات را ندارید.', 'woo-snappshop-connector' )
            ) );
        }

        if ( ! isset( $_POST['nonce'] ) ||
             ! wp_verify_nonce( $_POST['nonce'], 'wsc_sync_nonce' ) ) {

            wp_send_json_error( array(
                'message' => __( 'خطای امنیتی. لطفاً صفحه را مجدداً بارگذاری کنید.', 'woo-snappshop-connector' )
            ) );
        }
    }

    /**
     * همگام‌سازی گروهی محصولات
     */
    public function handle_sync_batch() {

        $this->check_permission_and_nonce();

        error_log('[WSC-AJAX] handle_sync_batch START | mem=' . round(memory_get_usage(true)/1048576, 1) . 'MB');

        // جلوگیری از کش شدن اطلاعات محصولات در حافظه برای جلوگیری از پر شدن RAM
        wp_suspend_cache_addition( true );
        if ( ! defined( 'DOING_WSC_SYNC' ) ) {
            define( 'DOING_WSC_SYNC', true );
        }

        $product_ids = isset( $_POST['product_ids'] )
            ? array_map( 'intval', (array) $_POST['product_ids'] )
            : array();

        if ( empty( $product_ids ) ) {
        wp_send_json_error( array(
            'message' => __( 'هیچ محصولی انتخاب نشده است.', 'woo-snappshop-connector' )
        ) );
    }

    $vendor_id = isset( $_POST['vendor_account_id'] ) ? (int) $_POST['vendor_account_id'] : 0;
    error_log('[WSC-AJAX] Before sync_products_bulk | product_count=' . count($product_ids) . ' | vendor=' . $vendor_id . ' | mem=' . round(memory_get_usage(true)/1048576, 1) . 'MB');
    $result = $this->sync_coordinator->sync_products_bulk( $product_ids, false, $vendor_id > 0 ? $vendor_id : null );
    error_log('[WSC-AJAX] After sync_products_bulk | mem=' . round(memory_get_usage(true)/1048576, 1) . 'MB');

    if ( ! empty( $result['success'] ) ) {
        wp_send_json_success( array(
            'message' => $result['message'],
            'stats'   => $result['stats'],
            'details' => $result['details'],
        ) );

    } else {
        wp_send_json_error( array(
            'message' => $result['message'],
            'stats'   => isset( $result['stats'] ) ? $result['stats'] : array(),
            'details' => isset( $result['details'] ) ? $result['details'] : array(),
        ) );
    }
}

    /**
     * همگام‌سازی تک محصول
     */
    public function handle_sync_single() {

        $this->check_permission_and_nonce();

        wp_suspend_cache_addition( true );
        if ( ! defined( 'DOING_WSC_SYNC' ) ) {
            define( 'DOING_WSC_SYNC', true );
        }

        $product_id = isset( $_POST['product_id'] ) ? intval( $_POST['product_id'] ) : 0;
        $vendor_id  = isset( $_POST['vendor_account_id'] ) ? (int) $_POST['vendor_account_id'] : 0;

        if ( ! $product_id ) {
            wp_send_json_error( array(
                'message' => __( 'شناسه محصول معتبر نیست.', 'woo-snappshop-connector' )
            ) );
        }

        $result = $this->sync_coordinator->sync_products_bulk( array( $product_id ), false, $vendor_id > 0 ? $vendor_id : null );

        if ( ! empty( $result['success'] ) ) {
            wp_send_json_success( array(
                'message' => $result['message']
            ) );
        } else {
            wp_send_json_error( array(
                'message' => $result['message']
            ) );
        }
    }

    /**
     * دریافت لیست همه محصولات مپ شده
     */
    public function handle_get_all_mapped_products() {
        $this->check_permission_and_nonce();

        global $wpdb;
        $table     = $wpdb->prefix . WSC_MAPPING_TABLE;
        $vendor_id = isset( $_POST['vendor_account_id'] ) ? (int) $_POST['vendor_account_id'] : 0;
        if ( $vendor_id > 0 ) {
            $product_ids = $wpdb->get_col( $wpdb->prepare(
                "SELECT DISTINCT wc_product_id FROM {$table} WHERE wc_product_id > 0 AND vendor_account_id = %d",
                $vendor_id
            ) );
        } else {
            $product_ids = $wpdb->get_col( "SELECT DISTINCT wc_product_id FROM {$table} WHERE wc_product_id > 0" );
        }

        if ( empty( $product_ids ) ) {
            wp_send_json_error( array(
                'message' => __( 'هیچ محصول همگام‌شده‌ای یافت نشد.', 'woo-snappshop-connector' )
            ) );
        }

        wp_send_json_success( array(
            'product_ids' => array_map('intval', $product_ids),
            'total'       => count($product_ids)
        ) );
    }

    /**
     * دریافت لیست شناسه تمام محصولات دارای مغایرت
     */
    public function handle_get_all_mismatched_products() {
        $this->check_permission_and_nonce();

        global $wpdb;
        $table     = $wpdb->prefix . WSC_MAPPING_TABLE;
        $vendor_id = isset( $_POST['vendor_account_id'] ) ? (int) $_POST['vendor_account_id'] : 0;
        $primary_id = class_exists( 'WSC_Vendor_Repository' ) ? (int) ( new WSC_Vendor_Repository() )->get_default_vendor_id() : 1;
        $target_vid = $vendor_id > 0 ? $vendor_id : $primary_id;
        $v_row     = ( $vendor_id > 0 && class_exists( 'WSC_Vendor_Repository' ) ) ? ( new WSC_Vendor_Repository() )->get_by_id( $vendor_id ) : null;
        $manual_key = $target_vid === $primary_id ? '_snappshop_manual_price' : '_snappshop_manual_price_' . $target_vid;

        $stock_subquery = "COALESCE((SELECT CAST(meta_value AS SIGNED) FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = '_stock' LIMIT 1), 0)";
        $price_subquery = "COALESCE((SELECT CAST(meta_value AS DECIMAL(10,2)) FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = '_price' LIMIT 1), 0)";
        $manual_price_subquery = $wpdb->prepare(
            "COALESCE((SELECT CAST(meta_value AS DECIMAL(10,2)) FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = %s LIMIT 1), 0)",
            $manual_key
        );
        
        $default_percent = $v_row ? (float) $v_row['default_price_percent'] : (float) WSC_Settings::get( 'default_price_percent', 0 );
        $today           = current_time( 'Y-m-d' );
        $vendor_filter   = $vendor_id > 0 ? $wpdb->prepare( ' AND wsc_map.vendor_account_id = %d', $vendor_id ) : '';
        
        $has_vendors_tbl   = class_exists( 'WSC_Vendor_Repository' );
        $vendors_table     = $wpdb->prefix . ( defined( 'WSC_VENDORS_TABLE' ) ? WSC_VENDORS_TABLE : 'wsc_vendors' );
        $vendors_join      = $has_vendors_tbl ? "LEFT JOIN {$vendors_table} wsc_v ON wsc_v.id = IFNULL(wsc_map.vendor_account_id, 1)" : '';
        $norm_wc_stock_sql = "GREATEST(0, {$stock_subquery})";
        $desired_stock_sql = $has_vendors_tbl
            ? WSC_Stock_Policy::build_desired_stock_sql( $stock_subquery, 'wsc_v', 'wsc_map' )
            : $norm_wc_stock_sql;

        $base_price_formula = "IF({$manual_price_subquery} > 0, ROUND({$manual_price_subquery}, -2), IF({$default_percent} > 0, ROUND({$price_subquery} * (1 + ({$default_percent} / 100)), -2), ROUND({$price_subquery}, -2)))";
        $expected_price_formula = $wpdb->prepare(
            "IF(wsc_map.discount_enabled = 1 AND wsc_map.special_price > 0 AND (wsc_map.special_price_end_at IS NULL OR wsc_map.special_price_end_at >= %s) AND wsc_map.discount_price_markup_percent > 0 AND {$norm_wc_stock_sql} > 0, ROUND(({$base_price_formula}) * (1 + (wsc_map.discount_price_markup_percent / 100))), {$base_price_formula})",
            $today
        );

        $query = "
            SELECT DISTINCT p.ID 
            FROM {$wpdb->posts} p
            INNER JOIN {$table} wsc_map ON p.ID = wsc_map.wc_product_id
            {$vendors_join}
            WHERE p.post_type IN ('product', 'product_variation')
              AND p.post_status = 'publish'
              AND wsc_map.snapp_shop_id IS NOT NULL 
              AND wsc_map.snapp_shop_id != ''
              {$vendor_filter}
              AND (
                  GREATEST(0, wsc_map.snapp_stock) != ({$desired_stock_sql})
                  OR (
                      NOT (wsc_map.discount_exception_approved = 1 AND wsc_map.discount_base_price > 0 AND wsc_map.discount_base_price = ({$base_price_formula}))
                      AND wsc_map.snapp_price != {$expected_price_formula}
                  )
              )
        ";

        $product_ids = $wpdb->get_col( $query );

        if ( empty( $product_ids ) ) {
            wp_send_json_error( array(
                'message' => __( 'هیچ محصول دارای مغایرتی یافت نشد.', 'woo-snappshop-connector' )
            ) );
        }

        wp_send_json_success( array(
            'product_ids' => array_map('intval', $product_ids),
            'total'       => count($product_ids)
        ) );
    }

    /**
     * حذف گروهی لاگ‌ها
     */
    public function handle_delete_logs() {

        $this->check_permission_and_nonce();

        $log_ids = isset( $_POST['log_ids'] )
            ? array_map( 'intval', (array) $_POST['log_ids'] )
            : array();

        if ( empty( $log_ids ) ) {
            wp_send_json_error( array(
                'message' => __( 'هیچ لاگی انتخاب نشده است.', 'woo-snappshop-connector' )
            ) );
        }

        $deleted = $this->log_repo->delete_logs_by_ids( $log_ids );

        wp_send_json_success( array(
            'message' => sprintf(
                __( '%d لاگ با موفقیت حذف شد.', 'woo-snappshop-connector' ),
                $deleted
            ),
            'deleted' => $deleted
        ) );
    }

    /**
     * دریافت آمار همگام‌سازی
     */
    public function handle_get_sync_stats() {

        $this->check_permission_and_nonce();

        $vendor_id = isset( $_REQUEST['vendor_account_id'] ) ? (int) $_REQUEST['vendor_account_id'] : 0;
        $stats     = $this->log_repo->get_stats( $vendor_id );

        wp_send_json_success( $stats );
    }

    /**
     * وضعیت مهاجرت دیتابیس - AJAX
     */
    public function handle_get_migration_status() {

        $this->check_permission_and_nonce();

        $state = get_option( 'wsc_migration_state', array() );

        if ( empty( $state ) ) {
            wp_send_json_success( array(
                'status'   => 'completed',
                'progress' => 100
            ) );
        }

        global $wpdb;
        $table = $wpdb->prefix . WSC_MAPPING_TABLE;

        $total = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$table} WHERE wc_product_id = 0"
        );

        $mapping = isset( $state['mapping'] )
            ? $state['mapping']
            : array( 'status' => 'pending', 'last_offset' => 0 );

        $offset   = intval( $mapping['last_offset'] );
        $progress = $total > 0 ? round( ( $offset / $total ) * 100 ) : 100;

        wp_send_json_success( array(
            'status'       => $mapping['status'],
            'offset'       => $offset,
            'total'        => $total,
            'progress'     => $progress,
            'version_from' => isset( $state['version_from'] ) ? $state['version_from'] : '',
            'version_to'   => isset( $state['version_to'] ) ? $state['version_to'] : '',
        ) );
    }

    /**
     * اجرای مهاجرت با AJAX
     */
    public function handle_run_migration_ajax() {

        $this->check_permission_and_nonce();

        $old_version = get_option( 'wsc_db_version', '0' );

        as_schedule_single_action(
            time() + 3,
            'wsc_run_background_migration',
            array( $old_version ),
            'wsc-migrations'
        );

        wp_send_json_success( array( 'message' => 'OK' ) );
    }

    /**
     * تغییر وضعیت نادیده‌گرفتن محصول یتیم
     */
    public function handle_toggle_orphaned_ignore() {
        check_ajax_referer( 'wsc_orphaned_nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => __( 'دسترسی غیرمجاز', 'woo-snappshop-connector' ) ) );
        }

        $mapping_id = isset( $_POST['mapping_id'] ) ? (int) $_POST['mapping_id'] : 0;
        $do_action  = isset( $_POST['do_action'] )  ? $_POST['do_action']         : '';

        if ( ! $mapping_id || ! in_array( $do_action, array( 'ignore', 'unignore' ) ) ) {
            wp_send_json_error( array( 'message' => __( 'پارامترهای نامعتبر', 'woo-snappshop-connector' ) ) );
        }

        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-mapping-repository.php';
        $repo = new WSC_Mapping_Repository();
        $result = $repo->set_ignored( $mapping_id, $do_action === 'ignore' );

        if ( $result ) {
            wp_send_json_success( array( 'message' => __( 'عملیات انجام شد.', 'woo-snappshop-connector' ) ) );
        } else {
            wp_send_json_error( array( 'message' => __( 'خطا در بروزرسانی', 'woo-snappshop-connector' ) ) );
        }
    }

    /**
     * بررسی و به‌روزرسانی لایو تک محصول
     */
    public function handle_live_check_single() {
        $this->check_permission_and_nonce();

        $product_id = isset( $_POST['product_id'] ) ? intval( $_POST['product_id'] ) : 0;
        $vendor_id  = isset( $_POST['vendor_account_id'] ) ? (int) $_POST['vendor_account_id'] : 0;
        if ( ! $product_id ) {
            wp_send_json_error( array(
                'message' => __( 'شناسه محصول معتبر نیست.', 'woo-snappshop-connector' )
            ) );
        }

        $result = $this->live_check_and_update_products( array( $product_id ), $vendor_id );

        if ( $result['success'] ) {
            wp_send_json_success( array(
                'message' => $result['message']
            ) );
        } else {
            wp_send_json_error( array(
                'message' => $result['message']
            ) );
        }
    }

    /**
     * بررسی و به‌روزرسانی لایو گروهی محصولات
     */
    public function handle_live_check_batch() {
        $this->check_permission_and_nonce();

        $product_ids = isset( $_POST['product_ids'] )
            ? array_map( 'intval', (array) $_POST['product_ids'] )
            : array();
        $vendor_id = isset( $_POST['vendor_account_id'] ) ? (int) $_POST['vendor_account_id'] : 0;

        if ( empty( $product_ids ) ) {
            wp_send_json_error( array(
                'message' => __( 'هیچ محصولی انتخاب نشده است.', 'woo-snappshop-connector' )
            ) );
        }

        $result = $this->live_check_and_update_products( $product_ids, $vendor_id );

        if ( $result['success'] ) {
            wp_send_json_success( array(
                'message' => $result['message'],
                'stats'   => $result['stats']
            ) );
        } else {
            wp_send_json_error( array(
                'message' => $result['message'],
                'stats'   => $result['stats']
            ) );
        }
    }

    /**
     * انجام بررسی لایو و بروزرسانی محصولات در دیتابیس محلی
     * 
     * @param array $product_ids
     * @return array
     */
    private function live_check_and_update_products( $product_ids, $target_vendor_id = 0 ) {
        $plugin              = WSC_Plugin::get_instance();
        $mapping_repo        = new WSC_Mapping_Repository();
        $v_repo              = class_exists( 'WSC_Vendor_Repository' ) ? new WSC_Vendor_Repository() : null;
        $target_vid          = (int) $target_vendor_id;
        $default_primary_vid = $v_repo ? (int) $v_repo->get_default_vendor_id() : 1;

        $success_count = 0;
        $failed_count  = 0;

        foreach ( $product_ids as $product_id ) {
            $product = wc_get_product( $product_id );
            if ( ! $product ) {
                $failed_count++;
                continue;
            }

            $sku = $product->get_sku();
            if ( empty( $sku ) ) {
                $failed_count++;
                continue;
            }

            // دریافت Snapp IDهای مربوط به این SKU (با فیلتر پنل در صورت انتخاب)
            $by_sku   = $mapping_repo->get_mappings_for_skus( array( $sku ), $target_vid > 0 ? $target_vid : null );
            $mappings = isset( $by_sku[ $sku ] ) ? $by_sku[ $sku ] : array();
            if ( empty( $mappings ) ) {
                $failed_count++;
                continue;
            }

            $item_success    = false;
            $primary_stock   = null;
            $primary_price   = null;
            $primary_map_row = null;
            $primary_vid     = $default_primary_vid;

            foreach ( $mappings as $m ) {
                $snapp_id    = $m['snapp_shop_id'];
                $vpi         = isset( $m['vendor_product_info_id'] ) ? trim( (string) $m['vendor_product_info_id'] ) : '';
                $map_vid     = isset( $m['vendor_account_id'] ) ? max( 1, (int) $m['vendor_account_id'] ) : 1;
                $api_service = $plugin->get_api_service( $map_vid );
                $api_res     = $api_service->get_product_details( $snapp_id, WSC_API_Service::MAX_RETRIES, $vpi );
                if ( is_wp_error( $api_res ) ) {
                    continue;
                }

                $data = isset( $api_res['data'] ) && is_array( $api_res['data'] ) ? $api_res['data'] : null;
                if ( ! $data ) {
                    continue;
                }

                if ( empty( $data['id'] ) ) {
                    $data['id'] = $snapp_id;
                }
                $ingested = $mapping_repo->ingest_api_product_item( $data, false, $map_vid );
                if ( $ingested ) {
                    $item_success = true;
                    if ( $primary_stock === null || ( $target_vid > 0 && $map_vid === $target_vid ) || $map_vid === $default_primary_vid ) {
                        $primary_stock   = $ingested['stock'];
                        $primary_price   = $ingested['price'];
                        $primary_map_row = $mapping_repo->get_by_snapp_id( $snapp_id );
                        $primary_vid     = $map_vid;
                    }
                }
            }

            if ( $item_success && $primary_stock !== null ) {
                // بروزرسانی موجودی و قیمت ووکامرس از پنل اصلی (یا پنل انتخابی)
                $base_live_price = $primary_price;
                if ( $primary_map_row && ! empty( $primary_map_row->discount_enabled ) && ! empty( $primary_map_row->discount_price_markup_percent ) && (float) $primary_map_row->discount_price_markup_percent > 0 ) {
                    $base_live_price = round( $base_live_price / ( 1 + ( (float) $primary_map_row->discount_price_markup_percent / 100 ) ) );
                }
                $v_cfg           = $v_repo ? $v_repo->get_by_id( $primary_vid ) : null;
                $default_percent = $v_cfg ? (float) $v_cfg['default_price_percent'] : (float) WSC_Settings::get( 'default_price_percent', 0 );
                if ( $default_percent > 0 ) {
                    $woo_price = round( $base_live_price / ( 1 + ( $default_percent / 100 ) ) );
                } else {
                    $woo_price = $base_live_price;
                }

                if ( ! defined( 'DOING_WSC_SYNC' ) ) {
                    define( 'DOING_WSC_SYNC', true );
                }

                $product->set_stock_quantity( max( 0, (int) $primary_stock ) );
                if ( $woo_price > 0 && ( $target_vid === 0 || $primary_vid === $default_primary_vid ) ) {
                    $product->set_regular_price( $woo_price );
                    $product->set_price( $woo_price );
                }
                $product->save();
                $success_count++;
            } else {
                $failed_count++;
            }
        }
        
        $total = count( $product_ids );
        $message = sprintf( __( 'بررسی لایو برای %d از %d محصول با موفقیت انجام شد.', 'woo-snappshop-connector' ), $success_count, $total );
        
        return array(
            'success' => $success_count > 0,
            'message' => $message,
            'stats'   => array(
                'total'   => $total,
                'success' => $success_count,
                'failed'  => $failed_count
            )
        );
    }

    /**
     * دریافت فوری رویدادهای سفارشات اسنپ شاپ
     */
    public function handle_fetch_order_events_immediate() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => __( 'شما مجوز انجام این عملیات را ندارید.', 'woo-snappshop-connector' ) ) );
        }
        if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( $_POST['nonce'], 'wsc_order_nonce' ) ) {
            wp_send_json_error( array( 'message' => __( 'خطای امنیتی. لطفاً صفحه را مجدداً بارگذاری کنید.', 'woo-snappshop-connector' ) ) );
        }
        $this->require_feature( 'order_sync' );

        global $wpdb;
        $table_name = $wpdb->prefix . 'wsc_snapp_orders';
        $table_exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table_name ) ) === $table_name;

        if ( ! $table_exists ) {
            require_once WSC_PLUGIN_DIR . 'includes/class-wsc-activator.php';
            WSC_Activator::activate();
            $table_exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table_name ) ) === $table_name;
            if ( ! $table_exists ) {
                wp_send_json_error( array( 'message' => __( 'خطا: جدول سفارشات اسنپ شاپ در دیتابیس وجود ندارد و تلاش برای ایجاد خودکار آن شکست خورد.', 'woo-snappshop-connector' ) ) );
            }
        }

        $order_count = $wpdb->get_var( "SELECT COUNT(*) FROM {$table_name}" );
        if ( $order_count == 0 ) {
            delete_option( 'wsc_last_order_cursor' );
            WSC_Logger::info( "Local order table is empty. Resetting cursor to start fresh." );
        }

        $plugin = WSC_Plugin::get_instance();
        $req_vid = isset( $_POST['vendor_account_id'] ) ? (int) $_POST['vendor_account_id'] : 0;
        $v_repo  = class_exists( 'WSC_Vendor_Repository' ) ? new WSC_Vendor_Repository() : null;
        if ( $req_vid > 0 ) {
            $vendors_to_sync = array( array( 'id' => $req_vid, 'label' => '#' . $req_vid ) );
        } elseif ( $v_repo ) {
            $vendors_to_sync = $v_repo->get_all( true );
            if ( empty( $vendors_to_sync ) ) {
                $vendors_to_sync = array( array( 'id' => null, 'label' => 'پیش‌فرض' ) );
            }
        } else {
            $vendors_to_sync = array( array( 'id' => null, 'label' => 'پیش‌فرض' ) );
        }

        $result = array(
            'total_processed_events' => 0,
            'pages_fetched'          => 0,
            'last_cursor'            => '',
            'saved_count'            => 0,
            'skipped_count'          => 0,
            'failed_count'           => 0,
            'failures'               => array(),
            'sample_events'          => array(),
            'panel_notes'            => array(),
        );
        $using_fallback = false;
        $fallback_days  = max( 1, (int) WSC_Settings::get( 'order_list_fallback_days', 3 ) );

        foreach ( $vendors_to_sync as $vendor ) {
            $vid        = ! empty( $vendor['id'] ) ? (int) $vendor['id'] : null;
            $label      = isset( $vendor['label'] ) ? $vendor['label'] : '#' . (int) $vid;
            $order_sync = $plugin->get_order_sync( $vid );
            $ev_res     = $order_sync->sync_events( true );

            if ( is_wp_error( $ev_res ) ) {
                $result['failures'][] = $label . ': ' . $ev_res->get_error_message();
                continue;
            }

            if ( (int) $ev_res['total_processed_events'] === 0 ) {
                WSC_Logger::info( "Manual events sync returned 0 events for vendor {$label}. Running fallback sync from orders list ({$fallback_days} days)." );
                $list_res = $order_sync->sync_orders_from_list( $fallback_days );
                if ( is_wp_error( $list_res ) ) {
                    $result['failures'][] = $label . ' (fallback): ' . $list_res->get_error_message();
                } else {
                    $ev_res['total_processed_events'] = $list_res['total_processed_events'];
                    $ev_res['pages_fetched']          = $list_res['pages_fetched'];
                    $ev_res['last_cursor']            = $list_res['last_cursor'];
                    $ev_res['saved_count']            = $list_res['saved_count'];
                    $ev_res['skipped_count']          = $list_res['skipped_count'];
                    $ev_res['failed_count']           = $list_res['failed_count'];
                    $ev_res['failures']               = $list_res['failures'];
                    $using_fallback = true;
                }
            }

            $result['total_processed_events'] += (int) ( $ev_res['total_processed_events'] ?? 0 );
            $result['pages_fetched']          += (int) ( $ev_res['pages_fetched'] ?? 0 );
            if ( ! empty( $ev_res['last_cursor'] ) ) {
                $result['last_cursor'] = $ev_res['last_cursor'];
            }
            $result['saved_count']   += (int) ( $ev_res['saved_count'] ?? 0 );
            $result['skipped_count'] += (int) ( $ev_res['skipped_count'] ?? 0 );
            $result['failed_count']  += (int) ( $ev_res['failed_count'] ?? 0 );
            if ( ! empty( $ev_res['failures'] ) ) {
                $result['failures'] = array_merge( $result['failures'], $ev_res['failures'] );
            }
            if ( ! empty( $ev_res['sample_events'] ) ) {
                $result['sample_events'] = array_merge( $result['sample_events'], $ev_res['sample_events'] );
            }
            $result['panel_notes'][] = sprintf( '%s: %d رویداد / %d ذخیره', $label, (int) ( $ev_res['total_processed_events'] ?? 0 ), (int) ( $ev_res['saved_count'] ?? 0 ) );
        }

        if ( ! empty( $result['failures'] ) && $result['total_processed_events'] === 0 && count( $vendors_to_sync ) === 1 ) {
            wp_send_json_error( array( 'message' => implode( ' | ', $result['failures'] ) ) );
        }

        if ( ! empty( $result['panel_notes'] ) ) {
            WSC_Logger::info( 'Manual multi-panel order sync summary: ' . implode( ' ; ', $result['panel_notes'] ) );
        }

        // بررسی و بازگرداندن اطلاعات دقیق آماری جهت دیباگ کاربر
        $message = sprintf(
            __( "سفارشات با موفقیت دریافت و همگام‌سازی شدند.\n\nآمار همگام‌سازی سفارشات%s:\n- تعداد کل سفارشات پردازش‌شده: %d\n- صفحات دریافت شده: %d\n- ذخیره شده جدید/بروزرسانی: %d\n- نادیده گرفته شده (قدیمی/تکراری): %d\n- خطا در ذخیره‌سازی دیتابیس: %d\n- نشانگر (Cursor) بعدی: %s", 'woo-snappshop-connector' ),
            $using_fallback ? ' (از لیست سفارشات اخیر)' : ' (از کانال رویدادها)',
            $result['total_processed_events'],
            $result['pages_fetched'],
            $result['saved_count'],
            $result['skipped_count'],
            $result['failed_count'],
            $result['last_cursor'] ? substr( $result['last_cursor'], 0, 15 ) . '...' : 'ندارد'
        );

        if ( ! empty( $result['failures'] ) ) {
            $message .= "\n\nبرخی خطاهای پایگاه داده:\n- " . implode( "\n- ", $result['failures'] );
        }

        if ( ! empty( $result['sample_events'] ) && ! $using_fallback ) {
            $message .= "\n\nآخرین رویدادهای واکشی شده:";
            foreach ( $result['sample_events'] as $se ) {
                $message .= sprintf( "\n- نوع رویداد: %s (سفارش: %s، تاریخ: %s)", $se['event_type'], $se['order_number'], $se['event_at'] );
            }
        } else {
            if ( $using_fallback ) {
                if ( $result['total_processed_events'] > 0 ) {
                    $message .= "\n\n(سفارشات جدید با موفقیت از لیست سفارشات اخیر استخراج و ثبت شدند)";
                } else {
                    $message .= "\n\n(هیچ سفارشی در ۳ روز گذشته یافت نشد یا تمام سفارشات قبلاً ثبت شده بودند)";
                }
            } else {
                $message .= "\n\n(هیچ رویداد جدیدی یافت نشد یا تمام رویدادها تکراری/قدیمی بودند)";
            }
        }

        wp_send_json_success( array(
            'message' => $message,
            'details' => $result
        ) );
    }

    /**
     * ثبت تاریخ برگشت فیزیکی سفارش
     */
    public function handle_set_return_date() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => __( 'شما مجوز انجام این عملیات را ندارید.', 'woo-snappshop-connector' ) ) );
        }
        if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( $_POST['nonce'], 'wsc_order_nonce' ) ) {
            wp_send_json_error( array( 'message' => __( 'خطای امنیتی. لطفاً صفحه را مجدداً بارگذاری کنید.', 'woo-snappshop-connector' ) ) );
        }

        $order_id = intval( $_POST['order_id'] );
        $date = sanitize_text_field( $_POST['return_date'] );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            wp_send_json_error( array( 'message' => __( 'فرمت تاریخ نامعتبر است.', 'woo-snappshop-connector' ) ) );
        }

        require_once WSC_PLUGIN_DIR . 'includes/orders/class-wsc-order-sync-repository.php';
        $repo = new WSC_Order_Sync_Repository();
        $result = $repo->update_return_received_date( $order_id, $date );
        if ( $result ) {
            wp_send_json_success( array( 'message' => __( 'تاریخ برگشت با موفقیت ثبت شد.', 'woo-snappshop-connector' ) ) );
        } else {
            wp_send_json_error( array( 'message' => __( 'خطا در ذخیره در دیتابیس.', 'woo-snappshop-connector' ) ) );
        }
    }

    /**
     * عیب‌یابی و فراخوانی زنده وب‌سرویس سفارشات اسنپ‌شاپ
     */
    public function handle_debug_orders_api() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => __( 'شما مجوز انجام این عملیات را ندارید.', 'woo-snappshop-connector' ) ) );
        }
        if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( $_POST['nonce'], 'wsc_order_nonce' ) ) {
            wp_send_json_error( array( 'message' => __( 'خطای امنیتی. لطفاً صفحه را مجدداً بارگذاری کنید.', 'woo-snappshop-connector' ) ) );
        }

        $plugin      = WSC_Plugin::get_instance();
        $req_vid     = isset( $_POST['vendor_account_id'] ) ? (int) $_POST['vendor_account_id'] : 0;
        $api_service = $plugin->get_api_service( $req_vid > 0 ? $req_vid : null );

        if ( ! method_exists( $api_service, 'get_orders_list' ) ) {
            wp_send_json_error( array( 'message' => __( 'خطا: متد get_orders_list در کلاس API یافت نشد. لطفاً مطمئن شوید فایل includes/class-wsc-api-service.php را به درستی آپلود کرده‌اید.', 'woo-snappshop-connector' ) ) );
        }

        // 1. بررسی رویدادها با کرسر خالی
        $events_res = $api_service->get_order_events('');
        $events_raw = is_wp_error( $events_res ) ? array('error' => $events_res->get_error_message(), 'code' => $events_res->get_error_code()) : $events_res;

        // 2. واکشی لیست سفارشات خام (بدون کرسر)
        $orders_res = $api_service->get_orders_list( array() );
        $orders_raw = is_wp_error( $orders_res ) ? array('error' => $orders_res->get_error_message(), 'code' => $orders_res->get_error_code()) : $orders_res;

        // 3. واکشی لیست سفارشات بازه زمانی (5 روز گذشته تا فردا جهت پوشش کامل امروز)
        $start_date = date( 'Y-m-d', strtotime( '-5 days' ) );
        $end_date = date( 'Y-m-d', strtotime( '+1 day' ) );
        $orders_date_res = $api_service->get_orders_list( array(
            'start_date' => $start_date,
            'end_date'   => $end_date
        ) );
        $orders_date_raw = is_wp_error( $orders_date_res ) ? array('error' => $orders_date_res->get_error_message(), 'code' => $orders_date_res->get_error_code()) : $orders_date_res;

        wp_send_json_success( array(
            'events_raw'      => $events_raw,
            'orders_raw'      => $orders_raw,
            'orders_date_raw' => $orders_date_raw,
            'dates_used'      => array( 'start' => $start_date, 'end' => $end_date )
        ) );
    }

    /**
     * تلاش مجدد برای ساخت سفارش ووکامرس از سفارش معلق اسنپ
     */
    public function handle_retry_wc_order() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => __( 'شما مجوز انجام این عملیات را ندارید.', 'woo-snappshop-connector' ) ) );
        }
        if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( $_POST['nonce'], 'wsc_order_nonce' ) ) {
            wp_send_json_error( array( 'message' => __( 'خطای امنیتی. لطفاً صفحه را مجدداً بارگذاری کنید.', 'woo-snappshop-connector' ) ) );
        }

        $order_number = isset( $_POST['order_number'] ) ? sanitize_text_field( trim( $_POST['order_number'] ) ) : '';
        if ( empty( $order_number ) ) {
            wp_send_json_error( array( 'message' => __( 'شماره سفارش نامعتبر است.', 'woo-snappshop-connector' ) ) );
        }

        $order_sync = WSC_Plugin::get_instance()->get_order_sync();
        $res = $order_sync->retry_wc_order( $order_number );

        if ( is_wp_error( $res ) ) {
            wp_send_json_error( array( 'message' => $res->get_error_message() ) );
        }

        wp_send_json_success( array(
            'message'     => sprintf( __( 'سفارش ووکامرس #%d با موفقیت برای سفارش اسنپ #%s ثبت شد.', 'woo-snappshop-connector' ), $res['wc_order_id'], $order_number ),
            'wc_order_id' => $res['wc_order_id'],
        ) );
    }

    /**
     * ذخیره یا به‌روزرسانی پرونده خسارت اسنپ
     */
    public function handle_save_order_claim() {
        if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'edit_shop_orders' ) ) {
            wp_send_json_error( array( 'message' => __( 'شما مجوز انجام این عملیات را ندارید.', 'woo-snappshop-connector' ) ) );
        }

        check_ajax_referer( 'wsc_claim_nonce', 'wsc_claim_nonce_field' );

        $order_id = isset( $_POST['order_id'] ) ? intval( $_POST['order_id'] ) : 0;
        if ( ! $order_id ) {
            wp_send_json_error( array( 'message' => __( 'شناسه سفارش نامعتبر است.', 'woo-snappshop-connector' ) ) );
        }

        global $wpdb;
        $table_name = $wpdb->prefix . 'wsc_snapp_orders';

        $ticket_no     = isset( $_POST['claim_ticket_no'] ) ? sanitize_text_field( trim( $_POST['claim_ticket_no'] ) ) : '';
        $damage_reason = isset( $_POST['damage_reason'] ) ? sanitize_text_field( trim( $_POST['damage_reason'] ) ) : '';
        $claim_status  = isset( $_POST['claim_status'] ) ? sanitize_text_field( trim( $_POST['claim_status'] ) ) : 'pending_snapp';
        $claim_amount  = isset( $_POST['claim_amount'] ) ? floatval( $_POST['claim_amount'] ) : 0;
        $claim_notes   = isset( $_POST['claim_notes'] ) ? sanitize_textarea_field( trim( $_POST['claim_notes'] ) ) : '';

        $update_data = array(
            'is_damaged'      => 1,
            'damage_reason'   => $damage_reason,
            'claim_ticket_no' => $ticket_no,
            'claim_status'    => $claim_status,
            'claim_amount'    => $claim_amount,
            'claim_notes'     => $claim_notes,
            'updated_at'      => current_time( 'mysql' ),
        );

        if ( $claim_status === 'settled' ) {
            $update_data['claim_settled_date'] = current_time( 'mysql' );
        }

        $res = $wpdb->update( $table_name, $update_data, array( 'id' => $order_id ) );

        if ( false === $res ) {
            wp_send_json_error( array( 'message' => __( 'خطا در ثبت اطلاعات در پایگاه داده.', 'woo-snappshop-connector' ) ) );
        }

        wp_send_json_success( array( 'message' => __( 'پرونده خسارت با موفقیت ذخیره شد.', 'woo-snappshop-connector' ) ) );
    }

    /**
     * تغییر سریع وضعیت پرونده خسارت
     */
    public function handle_update_claim_status() {
        if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'edit_shop_orders' ) ) {
            wp_send_json_error( array( 'message' => __( 'شما مجوز انجام این عملیات را ندارید.', 'woo-snappshop-connector' ) ) );
        }

        check_ajax_referer( 'wsc_claim_action_nonce' );

        $order_id     = isset( $_POST['order_id'] ) ? intval( $_POST['order_id'] ) : 0;
        $claim_status = isset( $_POST['claim_status'] ) ? sanitize_text_field( trim( $_POST['claim_status'] ) ) : '';

        if ( ! $order_id || empty( $claim_status ) ) {
            wp_send_json_error( array( 'message' => __( 'پارامترهای ارسالی نامعتبر هستند.', 'woo-snappshop-connector' ) ) );
        }

        global $wpdb;
        $table_name = $wpdb->prefix . 'wsc_snapp_orders';

        $update_data = array(
            'claim_status' => $claim_status,
            'updated_at'   => current_time( 'mysql' ),
        );

        if ( $claim_status === 'settled' ) {
            $update_data['claim_settled_date'] = current_time( 'mysql' );
        }

        $res = $wpdb->update( $table_name, $update_data, array( 'id' => $order_id ) );

        if ( false === $res ) {
            WSC_Logger::error( "WSC Claims: Failed to update claim status for Order ID #{$order_id} to {$claim_status}." );
            wp_send_json_error( array( 'message' => __( 'خطا در به‌روزرسانی وضعیت در دیتابیس.', 'woo-snappshop-connector' ) ) );
        }

        WSC_Logger::info( "WSC Claims: Successfully updated claim status for Order ID #{$order_id} to '{$claim_status}'." );
        wp_send_json_success( array( 'message' => __( 'وضعیت با موفقیت به‌روزرسانی شد.', 'woo-snappshop-connector' ) ) );
    }

    /**
     * تغییر وضعیت تسویه حساب سفارش با فروشگاه پژواک
     */
    public function handle_toggle_store_settled() {
        if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'edit_shop_orders' ) ) {
            WSC_Logger::error( "WSC Accounting: Unauthorized attempt to toggle store settlement." );
            wp_send_json_error( array( 'message' => __( 'شما مجوز انجام این عملیات را ندارید.', 'woo-snappshop-connector' ) ) );
        }

        check_ajax_referer( 'wsc_settle_nonce', 'nonce' );

        $order_id   = isset( $_POST['order_id'] ) ? intval( $_POST['order_id'] ) : 0;
        $settle_val = isset( $_POST['settle_val'] ) ? intval( $_POST['settle_val'] ) : 0;

        if ( ! $order_id ) {
            wp_send_json_error( array( 'message' => __( 'شناسه سفارش نامعتبر است.', 'woo-snappshop-connector' ) ) );
        }

        global $wpdb;
        $table_name = $wpdb->prefix . 'wsc_snapp_orders';

        $update_data = array(
            'store_settled'      => $settle_val ? 1 : 0,
            'store_settled_date' => $settle_val ? current_time( 'mysql' ) : null,
            'updated_at'         => current_time( 'mysql' ),
        );

        $res = $wpdb->update( $table_name, $update_data, array( 'id' => $order_id ) );

        if ( false === $res ) {
            WSC_Logger::error( "WSC Accounting: Database error toggling store settlement for Order ID #{$order_id}." );
            wp_send_json_error( array( 'message' => __( 'خطا در ثبت وضعیت تسویه در دیتابیس.', 'woo-snappshop-connector' ) ) );
        }

        $log_msg = $settle_val ? "Order ID #{$order_id} marked as SETTLED with store (Pezhvak)." : "Order ID #{$order_id} store settlement CANCELLED.";
        WSC_Logger::info( "WSC Accounting: {$log_msg}" );

        wp_send_json_success( array( 'message' => __( 'وضعیت تسویه با موفقیت ذخیره شد.', 'woo-snappshop-connector' ) ) );
    }

    // ======================== مدیریت تخفیف‌های اسنپ شاپ ========================

    /**
     * تبدیل ردیف‌های جدول نگاشت به آرایه غنی‌شده برای جدول صفحه تخفیف‌ها
     *
     * @param array $rows
     * @return array
     */
    private function format_discount_rows( $rows ) {
        if ( empty( $rows ) ) {
            return array();
        }

        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-fbs-helper.php';
        $fbs_inventory = WSC_FBS_Helper::get_fbs_inventory();
        $today         = current_time( 'Y-m-d' );
        $items         = array();

        foreach ( $rows as $row ) {
            $resolved  = $this->sync_coordinator->resolve_mapping_price_stock( $row, $fbs_inventory );
            $wc_id     = (int) $row->wc_product_id;
            $wc_title  = '';
            $edit_url  = '';

            if ( $wc_id > 0 && function_exists( 'wc_get_product' ) ) {
                $product = wc_get_product( $wc_id );
                if ( $product ) {
                    $wc_title  = $product->get_name();
                    $parent_id = $product->get_parent_id() ? $product->get_parent_id() : $wc_id;
                    $edit_url  = get_edit_post_link( $parent_id, 'raw' );
                }
            }

            $discount_enabled = ! empty( $row->discount_enabled );
            $special_price    = isset( $row->special_price ) ? (int) $row->special_price : 0;
            $special_stock    = isset( $row->special_price_stock ) ? (int) $row->special_price_stock : 0;
            $markup_percent   = isset( $row->discount_price_markup_percent ) ? (float) $row->discount_price_markup_percent : 0.0;
            $start_at         = ! empty( $row->special_price_start_at ) ? (string) $row->special_price_start_at : '';
            $end_at           = ! empty( $row->special_price_end_at ) ? (string) $row->special_price_end_at : '';

            $discount_status = 'none';
            if ( $discount_enabled && $special_price > 0 ) {
                if ( ! empty( $end_at ) && $end_at < $today ) {
                    $discount_status = 'expired';
                } elseif ( ! empty( $start_at ) && $start_at > $today ) {
                    $discount_status = 'scheduled';
                } else {
                    $discount_status = 'active';
                }
            } elseif ( ! $discount_enabled && $special_price > 0 && ! empty( $end_at ) && $end_at < $today ) {
                $discount_status = 'expired';
            }

            $base_price           = (int) $resolved['price'];
            $effective_base_price = WSC_Sync_Coordinator::apply_markup_to_price( $base_price, $markup_percent );

            $items[] = array(
                'mapping_id'             => (int) $row->id,
                'wc_product_id'          => $wc_id,
                'sku'                    => (string) $row->wc_variation_sku,
                'snapp_id'               => (string) $row->snapp_shop_id,
                'snapp_name'             => (string) $row->snapp_product_name,
                'wc_title'               => $wc_title,
                'edit_url'               => $edit_url ? $edit_url : '',
                'base_price'             => $base_price,
                'markup_percent'         => $markup_percent,
                'effective_base_price'   => $effective_base_price,
                'total_stock'            => (int) $resolved['stock'],
                'snapp_price'            => (int) $row->snapp_price,
                'snapp_stock'            => (int) $row->snapp_stock,
                'is_fbs'                 => ! empty( $resolved['is_fbs'] ),
                'discount_enabled'       => $discount_enabled,
                'discount_status'        => $discount_status,
                'special_price'          => $special_price,
                'special_price_stock'    => $special_stock,
                'special_price_start_at' => $start_at,
                'special_price_end_at'   => $end_at,
            );
        }

        return $items;
    }

    /**
     * جستجوی متغیرهای اسنپ بر اساس SKU مدل یا فیلتر تخفیف‌های فعال / منقضی‌شده
     */
    public function handle_discount_search_sku() {
        $this->check_permission_and_nonce();
        $this->require_feature( 'discounts_manager' );

        $vendor_id       = $this->get_requested_vendor_id();
        $sku_query       = isset( $_POST['sku'] ) ? sanitize_text_field( wp_unslash( $_POST['sku'] ) ) : '';
        $filter_mode     = isset( $_POST['filter_mode'] ) ? sanitize_text_field( wp_unslash( $_POST['filter_mode'] ) ) : '';
        $only_discounted = ! empty( $_POST['only_discounted'] );

        if ( ! in_array( $filter_mode, array( 'all', 'active', 'expired' ), true ) ) {
            $filter_mode = $only_discounted ? 'active' : 'all';
        }

        if ( $sku_query === '' && $filter_mode === 'all' ) {
            wp_send_json_error( array(
                'message' => __( 'لطفاً یک کد SKU نمونه وارد کنید.', 'woo-snappshop-connector' ),
            ) );
        }

        $mapping_repo = new WSC_Mapping_Repository();
        $rows         = $mapping_repo->search_mappings_by_sku( $sku_query, $filter_mode, 200, $vendor_id );
        $items        = $this->format_discount_rows( $rows );

        wp_send_json_success( array(
            'vendor_account_id' => $vendor_id,
            'items'             => $items,
            'total'             => count( $items ),
            'active_count'      => $mapping_repo->count_active_discounts( $vendor_id ),
            'expired_count'     => $mapping_repo->count_expired_discounts( $vendor_id ),
            'filter_mode'       => $filter_mode,
            'today'             => current_time( 'Y-m-d' ),
        ) );
    }

    /**
     * اعمال تخفیف تکی یا گروهی به اسنپ شاپ
     */
    public function handle_discount_apply() {
        $this->check_permission_and_nonce();

        $raw_items = isset( $_POST['items'] ) ? wp_unslash( $_POST['items'] ) : array();
        if ( is_string( $raw_items ) ) {
            $decoded = json_decode( $raw_items, true );
            $raw_items = is_array( $decoded ) ? $decoded : array();
        }

        if ( empty( $raw_items ) || ! is_array( $raw_items ) ) {
            wp_send_json_error( array(
                'message' => __( 'هیچ آیتمی برای اعمال تخفیف ارسال نشد.', 'woo-snappshop-connector' ),
            ) );
        }

        $result       = $this->sync_coordinator->apply_discounts_batch( $raw_items );
        $mapping_repo = new WSC_Mapping_Repository();

        $response_data = array(
            'message'        => $result['message'],
            'results'        => isset( $result['results'] ) ? $result['results'] : array(),
            'stats'          => isset( $result['stats'] ) ? $result['stats'] : array(),
            'payload_sent'   => isset( $result['payload_sent'] ) ? $result['payload_sent'] : array(),
            'active_count'   => $mapping_repo->count_active_discounts(),
            'pending_count'  => $mapping_repo->count_excessive_discounts( null, 'pending' ),
            'approved_count' => $mapping_repo->count_excessive_discounts( null, 'approved' ),
        );

        if ( ! empty( $result['success'] ) ) {
            wp_send_json_success( $response_data );
        } else {
            wp_send_json_error( $response_data );
        }
    }

    /**
     * حذف تخفیف تکی یا گروهی از اسنپ شاپ
     */
    public function handle_discount_remove() {
        $this->check_permission_and_nonce();

        $snapp_ids = isset( $_POST['snapp_ids'] ) ? (array) wp_unslash( $_POST['snapp_ids'] ) : array();
        $snapp_ids = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $snapp_ids ) ) ) );

        if ( empty( $snapp_ids ) ) {
            wp_send_json_error( array(
                'message' => __( 'هیچ محصولی برای حذف تخفیف انتخاب نشده است.', 'woo-snappshop-connector' ),
            ) );
        }

        $result       = $this->sync_coordinator->remove_discounts_batch( $snapp_ids );
        $mapping_repo = new WSC_Mapping_Repository();

        $response_data = array(
            'message'        => $result['message'],
            'results'        => isset( $result['results'] ) ? $result['results'] : array(),
            'stats'          => isset( $result['stats'] ) ? $result['stats'] : array(),
            'payload_sent'   => isset( $result['payload_sent'] ) ? $result['payload_sent'] : array(),
            'active_count'   => $mapping_repo->count_active_discounts(),
            'pending_count'  => $mapping_repo->count_excessive_discounts( null, 'pending' ),
            'approved_count' => $mapping_repo->count_excessive_discounts( null, 'approved' ),
        );

        if ( ! empty( $result['success'] ) ) {
            wp_send_json_success( $response_data );
        } else {
            wp_send_json_error( $response_data );
        }
    }

    /**
     * استعلام وضعیت لایو قیمت، موجودی و تخفیف از API اسنپ شاپ برای آیتم‌های لیست‌شده
     */
    public function handle_discount_live_refresh() {
        $this->check_permission_and_nonce();

        $snapp_ids = isset( $_POST['snapp_ids'] ) ? (array) wp_unslash( $_POST['snapp_ids'] ) : array();
        $snapp_ids = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $snapp_ids ) ) ) );

        if ( empty( $snapp_ids ) ) {
            wp_send_json_error( array(
                'message' => __( 'هیچ شناسه‌ای برای استعلام لایو وجود ندارد.', 'woo-snappshop-connector' ),
            ) );
        }

        $plugin         = WSC_Plugin::get_instance();
        $mapping_repo   = new WSC_Mapping_Repository();
        $existing_map   = $mapping_repo->get_mappings_by_snapp_ids( $snapp_ids );
        $updated        = 0;
        $failed         = 0;

        foreach ( array_slice( $snapp_ids, 0, 50 ) as $sid ) {
            $m_row       = isset( $existing_map[ $sid ] ) ? $existing_map[ $sid ] : null;
            $map_vid     = ( $m_row && ! empty( $m_row->vendor_account_id ) ) ? max( 1, (int) $m_row->vendor_account_id ) : $this->get_requested_vendor_id();
            $vpi         = ( $m_row && ! empty( $m_row->vendor_product_info_id ) ) ? trim( (string) $m_row->vendor_product_info_id ) : '';
            $api_service = $plugin->get_api_service( $map_vid );
            $api_res     = $api_service->get_product_details( $sid, WSC_API_Service::MAX_RETRIES, $vpi );
            if ( is_wp_error( $api_res ) || empty( $api_res['data'] ) ) {
                $failed++;
                continue;
            }
            $data = (array) $api_res['data'];
            if ( empty( $data['id'] ) ) {
                $data['id'] = $sid;
            }
            if ( $mapping_repo->ingest_api_product_item( $data, false, $map_vid ) ) {
                $updated++;
            } else {
                $failed++;
            }
        }

        $mappings_by_id = $mapping_repo->get_mappings_by_snapp_ids( $snapp_ids );
        $ordered_rows   = array();
        foreach ( $snapp_ids as $sid ) {
            if ( isset( $mappings_by_id[ $sid ] ) ) {
                $ordered_rows[] = $mappings_by_id[ $sid ];
            }
        }

        wp_send_json_success( array(
            'message'        => sprintf( __( 'استعلام لایو برای %d مورد انجام شد (%d ناموفق).', 'woo-snappshop-connector' ), $updated, $failed ),
            'items'          => $this->format_discount_rows( $ordered_rows ),
            'active_count'   => $mapping_repo->count_active_discounts(),
            'pending_count'  => $mapping_repo->count_excessive_discounts( null, 'pending' ),
            'approved_count' => $mapping_repo->count_excessive_discounts( null, 'approved' ),
        ) );
    }

    /**
     * دریافت لیست محصولات دارای تخفیف یا افت قیمت بیش از آستانه مجاز
     */
    public function handle_discount_get_excessive() {
        $this->check_permission_and_nonce();
        $this->require_feature( 'discounts_manager' );

        $vendor_id = $this->get_requested_vendor_id();
        $v_cfg     = class_exists( 'WSC_Vendor_Repository' ) ? ( new WSC_Vendor_Repository() )->get_by_id( $vendor_id ) : null;
        $status    = isset( $_POST['status'] ) ? sanitize_text_field( wp_unslash( $_POST['status'] ) ) : 'pending';
        if ( ! in_array( $status, array( 'pending', 'approved', 'all' ), true ) ) {
            $status = 'pending';
        }
        $search               = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';
        $include_out_of_stock = ! empty( $_POST['include_out_of_stock'] );
        $threshold            = $v_cfg ? (float) $v_cfg['max_discount_alert_percent'] : (float) WSC_Settings::get( 'max_discount_alert_percent', 10 );

        $mapping_repo = new WSC_Mapping_Repository();
        $rows         = $mapping_repo->get_excessive_discounts( $threshold, $status, $search, 200, $include_out_of_stock, $vendor_id );
        $today        = current_time( 'Y-m-d' );
        $items        = array();

        foreach ( $rows as $row ) {
            $wc_id     = (int) $row->wc_product_id;
            $parent_id = ! empty( $row->wc_parent_id ) ? (int) $row->wc_parent_id : $wc_id;
            $edit_url  = $parent_id > 0 ? get_edit_post_link( $parent_id, 'raw' ) : '';

            $expected_base     = (int) $row->expected_base_price;
            $snapp_price       = (int) $row->snapp_price;
            $special_price     = (int) $row->special_price;
            $effective_snapp   = (int) $row->effective_snapp_price;
            $end_at            = ! empty( $row->special_price_end_at ) ? (string) $row->special_price_end_at : '';
            $start_at          = ! empty( $row->special_price_start_at ) ? (string) $row->special_price_start_at : '';
            $has_active_disc   = ! empty( $row->discount_enabled ) && $special_price > 0 && ( $end_at === '' || $end_at >= $today );

            $is_base_underpriced = ( $snapp_price > 0 && $snapp_price < $expected_base );
            $wc_price_changed    = ( ! empty( $row->discount_exception_approved ) && (int) $row->discount_base_price !== $expected_base );
            if ( $wc_price_changed ) {
                $alert_reason = 'wc_price_changed';
            } elseif ( $is_base_underpriced ) {
                $alert_reason = $has_active_disc ? 'both_underpriced_and_discount' : 'underpriced_base';
            } else {
                $alert_reason = 'excessive_discount';
            }

            $items[] = array(
                'mapping_id'                  => (int) $row->id,
                'wc_product_id'               => $wc_id,
                'sku'                         => (string) $row->wc_variation_sku,
                'snapp_id'                    => (string) $row->snapp_shop_id,
                'snapp_name'                  => (string) $row->snapp_product_name,
                'wc_title'                    => (string) $row->wc_post_title,
                'edit_url'                    => $edit_url ? $edit_url : '',
                'wc_raw_price'                => (int) round( (float) $row->wc_raw_price ),
                'wc_manual_price'             => (int) round( (float) $row->wc_manual_price ),
                'wc_stock'                    => isset( $row->wc_stock ) ? (int) $row->wc_stock : 0,
                'expected_base_price'         => $expected_base,
                'snapp_price'                 => $snapp_price,
                'snapp_stock'                 => (int) $row->snapp_stock,
                'has_active_discount'         => $has_active_disc,
                'special_price'               => $special_price,
                'special_price_stock'         => (int) $row->special_price_stock,
                'special_price_start_at'      => $start_at,
                'special_price_end_at'        => $end_at,
                'effective_snapp_price'       => $effective_snapp,
                'drop_percent'                => (float) $row->drop_percent,
                'alert_reason'                => $alert_reason,
                'discount_exception_approved' => ! empty( $row->discount_exception_approved ) && (int) $row->approved_effective_price === $effective_snapp && (int) $row->discount_base_price === $expected_base,
                'approved_effective_price'    => (int) $row->approved_effective_price,
                'discount_base_price'         => (int) $row->discount_base_price,
            );
        }

        $pending_in_stock = $mapping_repo->count_excessive_discounts( $threshold, 'pending', false, $vendor_id );
        $pending_total    = $mapping_repo->count_excessive_discounts( $threshold, 'pending', true, $vendor_id );
        $approved_count   = $mapping_repo->count_excessive_discounts( $threshold, 'approved', $include_out_of_stock, $vendor_id );

        wp_send_json_success( array(
            'vendor_account_id'    => $vendor_id,
            'items'                => $items,
            'total'                => count( $items ),
            'threshold_percent'    => $threshold,
            'default_percent'      => $v_cfg ? (float) $v_cfg['default_price_percent'] : (float) WSC_Settings::get( 'default_price_percent', 0 ),
            'pending_count'        => $pending_in_stock,
            'pending_oos_count'    => max( 0, $pending_total - $pending_in_stock ),
            'approved_count'       => $approved_count,
            'active_count'         => $mapping_repo->count_active_discounts( $vendor_id ),
            'expired_count'        => $mapping_repo->count_expired_discounts( $vendor_id ),
            'include_out_of_stock' => $include_out_of_stock,
        ) );
    }

    /**
     * تایید یا لغو تایید استثنا برای تخفیف یا افت قیمت اسنپ
     */
    public function handle_discount_approve_exception() {
        $this->check_permission_and_nonce();

        $snapp_ids = isset( $_POST['snapp_ids'] ) ? (array) wp_unslash( $_POST['snapp_ids'] ) : array();
        $snapp_ids = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $snapp_ids ) ) ) );
        $approve   = ! isset( $_POST['approve'] ) || (int) $_POST['approve'] === 1;

        if ( empty( $snapp_ids ) ) {
            wp_send_json_error( array(
                'message' => __( 'هیچ محصولی انتخاب نشده است.', 'woo-snappshop-connector' ),
            ) );
        }

        $mapping_repo = new WSC_Mapping_Repository();
        $updated      = $mapping_repo->approve_discount_exception( $snapp_ids, $approve );
        $threshold    = (float) WSC_Settings::get( 'max_discount_alert_percent', 10 );

        wp_send_json_success( array(
            'message'        => $approve
                ? sprintf( __( 'استثنا برای %d مورد تایید شد.', 'woo-snappshop-connector' ), $updated )
                : sprintf( __( 'تایید استثنا برای %d مورد لغو شد.', 'woo-snappshop-connector' ), $updated ),
            'updated'        => $updated,
            'pending_count'  => $mapping_repo->count_excessive_discounts( $threshold, 'pending' ),
            'approved_count' => $mapping_repo->count_excessive_discounts( $threshold, 'approved' ),
            'active_count'   => $mapping_repo->count_active_discounts(),
            'expired_count'  => $mapping_repo->count_expired_discounts(),
        ) );
    }

    /**
     * دریافت اطلاعات مانیتورینگ بای باکس و تحلیل کف سود
     */
    public function handle_buybox_get_monitor() {
        $this->check_permission_and_nonce();
        $this->require_feature( 'buybox_monitor' );

        $vendor_id       = $this->get_requested_vendor_id();
        $v_cfg           = class_exists( 'WSC_Vendor_Repository' ) ? ( new WSC_Vendor_Repository() )->get_by_id( $vendor_id ) : null;
        $allowed_filters = array( 'losing_profitable', 'losing_unprofitable', 'losing_all', 'tied', 'winners', 'self_won', 'blacklist', 'all' );
        $filter          = isset( $_POST['filter'] ) ? sanitize_text_field( wp_unslash( $_POST['filter'] ) ) : 'losing_profitable';
        if ( ! in_array( $filter, $allowed_filters, true ) ) {
            $filter = 'losing_profitable';
        }

        $search        = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';
        $only_in_stock = isset( $_POST['only_in_stock'] ) ? ! empty( $_POST['only_in_stock'] ) : true;
        $limit         = isset( $_POST['limit'] ) ? min( 500, max( 10, (int) $_POST['limit'] ) ) : 200;

        $mapping_repo = new WSC_Mapping_Repository();
        $data         = $mapping_repo->get_buybox_monitor_data( array(
            'vendor_account_id' => $vendor_id,
            'filter'            => $filter,
            'search'            => $search,
            'only_in_stock'     => $only_in_stock,
            'limit'             => $limit,
        ) );

        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-buybox-repricer.php';
        $next_cron_ts = wp_next_scheduled( WSC_BuyBox_Repricer::HOOK_NAME );
        $policy       = WSC_BuyBox_Repricer::get_policy_config( $vendor_id );

        wp_send_json_success( array(
            'vendor_account_id'        => $vendor_id,
            'vendor_label'             => $v_cfg ? $v_cfg['label'] : '',
            'items'                    => $data['items'],
            'total'                    => $data['total'],
            'stats'                    => $data['stats'],
            'profit_ladder'            => isset( $data['profit_ladder'] ) ? $data['profit_ladder'] : array(),
            'undercut_step'            => $policy['undercut_step'],
            'min_net_profit_percent'   => $v_cfg ? (float) $v_cfg['min_net_profit_percent'] : (float) WSC_Settings::get( 'min_net_profit_percent', 0 ),
            'reprice_cooldown_minutes' => $policy['cooldown_minutes'],
            'policy'                   => $policy,
            'last_reprice_report'      => $v_cfg && ! empty( $v_cfg['last_reprice_report'] ) ? $v_cfg['last_reprice_report'] : get_option( WSC_BuyBox_Repricer::REPORT_OPTION, null ),
            'next_cron_at'             => $next_cron_ts ? wp_date( 'Y-m-d H:i:s', $next_cron_ts ) : '',
            'active_count'             => $mapping_repo->count_active_discounts( $vendor_id ),
            'expired_count'            => $mapping_repo->count_expired_discounts( $vendor_id ),
        ) );
    }

    /**
     * اسکن صفحه‌به‌صفحه محصولات از API اسنپ شاپ (۵۰ تایی) برای بروزرسانی بای باکس یک پنل
     */
    public function handle_buybox_scan_page() {
        $this->check_permission_and_nonce();
        $this->require_feature( 'buybox_monitor' );

        $vendor_id    = $this->get_requested_vendor_id();
        $page         = isset( $_POST['page'] ) ? max( 1, (int) $_POST['page'] ) : 1;

        $plugin       = WSC_Plugin::get_instance();
        $api_service  = $plugin->get_api_service( $vendor_id );
        $mapping_repo = new WSC_Mapping_Repository();

        $res = $api_service->get_products_page( $page, 1, 50 );
        if ( is_wp_error( $res ) ) {
            wp_send_json_error( array(
                'message' => $res->get_error_message(),
                'page'    => $page,
            ) );
        }

        $products     = isset( $res['data'] ) && is_array( $res['data'] ) ? $res['data'] : array();
        $processed    = 0;
        $with_buybox  = 0;

        foreach ( $products as $product ) {
            $product_arr = (array) $product;
            if ( $mapping_repo->ingest_api_product_item( $product_arr, true, $vendor_id ) ) {
                $processed++;
                if ( isset( $product_arr['buy_box'] ) && $product_arr['buy_box'] !== null && (int) $product_arr['buy_box'] > 0 ) {
                    $with_buybox++;
                }
            }
        }

        $pagination   = isset( $res['meta']['pagination'] ) && is_array( $res['meta']['pagination'] ) ? $res['meta']['pagination'] : array();
        $current_page = isset( $pagination['current_page'] ) ? (int) $pagination['current_page'] : $page;
        $total_pages  = isset( $pagination['total_pages'] ) ? (int) $pagination['total_pages'] : $current_page;
        $total_items  = isset( $pagination['total'] ) ? (int) $pagination['total'] : $processed;

        wp_send_json_success( array(
            'vendor_account_id' => $vendor_id,
            'current_page'      => $current_page,
            'total_pages'       => max( 1, $total_pages ),
            'total_items'       => $total_items,
            'page_count'        => $processed,
            'buybox_count'      => $with_buybox,
        ) );
    }

    /**
     * فعال یا غیرفعال‌سازی سریع کاهش قیمت خودکار بای باکس و تغییر حالت شبیه‌سازی/زنده برای هر پنل
     */
    public function handle_buybox_toggle_auto_reprice() {
        $this->check_permission_and_nonce();
        $this->require_feature( 'auto_reprice' );

        $vendor_id = $this->get_requested_vendor_id();
        $enabled   = ! empty( $_POST['enabled'] ) ? 1 : 0;
        $mode      = ( isset( $_POST['mode'] ) && $_POST['mode'] === 'live' ) ? 'live' : 'dry_run';

        if ( class_exists( 'WSC_Vendor_Repository' ) ) {
            $v_repo = new WSC_Vendor_Repository();
            $v_repo->update_vendor( $vendor_id, array(
                'enable_auto_reprice' => $enabled,
                'auto_reprice_mode'   => $mode,
            ) );
        } else {
            WSC_Settings::update_keys( array(
                'enable_auto_reprice' => $enabled,
                'auto_reprice_mode'   => $mode,
            ) );
        }

        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-buybox-repricer.php';
        $repricer = new WSC_BuyBox_Repricer();
        $repricer->sync_cron_schedule();
        $next_ts = wp_next_scheduled( WSC_BuyBox_Repricer::HOOK_NAME );

        $msg = ! $enabled
            ? __( 'کاهش قیمت خودکار بای باکس برای این پنل غیرفعال شد (حالت امن).', 'woo-snappshop-connector' )
            : ( $mode === 'live'
                ? __( 'کاهش قیمت خودکار بای باکس برای این پنل در حالت زنده (Live) فعال شد.', 'woo-snappshop-connector' )
                : __( 'کاهش قیمت خودکار بای باکس برای این پنل در حالت شبیه‌سازی امن (Dry Run) فعال شد.', 'woo-snappshop-connector' ) );

        wp_send_json_success( array(
            'message'      => $msg,
            'policy'       => WSC_BuyBox_Repricer::get_policy_config( $vendor_id ),
            'next_cron_at' => $next_ts ? wp_date( 'Y-m-d H:i:s', $next_cron_ts = $next_ts ) : '',
        ) );
    }

    /**
     * اجرای دستی یک دور شبیه‌سازی یا اجرای زنده موتور کاهش قیمت پله‌ای
     */
    public function handle_buybox_run_reprice() {
        $this->check_permission_and_nonce();
        $this->require_feature( 'auto_reprice' );

        $vendor_id = $this->get_requested_vendor_id();
        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-buybox-repricer.php';
        $dry_run  = ! isset( $_POST['dry_run'] ) || ! empty( $_POST['dry_run'] );
        $repricer = new WSC_BuyBox_Repricer();
        $report   = $repricer->execute_reprice_cycle( array(
            'vendor_account_id' => $vendor_id,
            'dry_run'           => $dry_run,
            'verify_live'       => true,
        ) );

        if ( is_wp_error( $report ) ) {
            wp_send_json_error( array(
                'message' => $report->get_error_message(),
            ) );
        }

        $msg = $dry_run
            ? sprintf(
                __( 'شبیه‌سازی انجام شد: %d مورد بررسی، %d مورد آماده کاهش قیمت پله‌ای، %d مورد رد/قفل‌شده.', 'woo-snappshop-connector' ),
                $report['evaluated'],
                $report['planned'],
                $report['skipped']
            )
            : sprintf(
                __( 'رپرایس زنده اجرا شد: %d تخفیف با موفقیت اعمال شد، %d ناموفق، %d مورد ردشده.', 'woo-snappshop-connector' ),
                $report['applied'],
                $report['failed'],
                $report['skipped']
            );

        wp_send_json_success( array(
            'message'      => $msg,
            'report'       => $report,
            'policy'       => WSC_BuyBox_Repricer::get_policy_config( $vendor_id ),
            'payload_sent' => ! empty( $report['payload_sent'] ) ? $report['payload_sent'] : null,
        ) );
    }

    /**
     * قفل یا آزادسازی یک متغیر از کاهش قیمت خودکار
     */
    public function handle_buybox_toggle_lock() {
        $this->check_permission_and_nonce();

        $snapp_id = isset( $_POST['snapp_id'] ) ? sanitize_text_field( wp_unslash( $_POST['snapp_id'] ) ) : '';
        $locked   = ! empty( $_POST['locked'] );

        if ( $snapp_id === '' ) {
            wp_send_json_error( array(
                'message' => __( 'شناسه اسنپ معتبر نیست.', 'woo-snappshop-connector' ),
            ) );
        }

        $mapping_repo = new WSC_Mapping_Repository();
        $updated      = $mapping_repo->set_auto_reprice_lock( array( $snapp_id ), $locked );

        wp_send_json_success( array(
            'message' => $locked
                ? __( 'محصول از کاهش قیمت خودکار مستثنی (قفل) شد.', 'woo-snappshop-connector' )
                : __( 'قفل کاهش قیمت خودکار محصول برداشته شد.', 'woo-snappshop-connector' ),
            'locked'  => $locked,
            'updated' => $updated,
        ) );
    }

    /**
     * تنظیم سریع حداقل حاشیه سود خالص مجاز از جدول تحلیل حساسیت برای پنل انتخاب‌شده
     */
    public function handle_buybox_set_min_profit() {
        $this->check_permission_and_nonce();
        $this->require_feature( 'buybox_monitor' );

        if ( ! isset( $_POST['profit_percent'] ) ) {
            wp_send_json_error( array(
                'message' => __( 'درصد حداقل سود ارسال نشده است.', 'woo-snappshop-connector' ),
            ) );
        }

        $vendor_id = $this->get_requested_vendor_id();
        $pct       = round( max( 0.0, min( 200.0, (float) wp_unslash( $_POST['profit_percent'] ) ) ), 1 );

        if ( class_exists( 'WSC_Vendor_Repository' ) ) {
            ( new WSC_Vendor_Repository() )->update_vendor( $vendor_id, array( 'min_net_profit_percent' => $pct ) );
        } else {
            WSC_Settings::update_keys( array( 'min_net_profit_percent' => $pct ) );
        }

        wp_send_json_success( array(
            'message'                => sprintf( __( 'حداقل حاشیه سود خالص به %s٪ تغییر یافت و لیست بروزرسانی شد.', 'woo-snappshop-connector' ), $pct ),
            'min_net_profit_percent' => $pct,
        ) );
    }

    /**
     * افزودن یا ویرایش یک پنل اسنپ‌شاپ (بدون نیاز به ساخت دستی جدول)
     */
    public function handle_vendor_save() {
        $this->check_permission_and_nonce();

        $repo      = new WSC_Vendor_Repository();
        $vendor_id = isset( $_POST['vendor_account_id'] ) ? (int) $_POST['vendor_account_id'] : 0;

        $payload = array(
            'label'                              => isset( $_POST['label'] ) ? wp_unslash( $_POST['label'] ) : '',
            'vendor_code'                        => isset( $_POST['vendor_code'] ) ? wp_unslash( $_POST['vendor_code'] ) : '',
            'api_user_agent'                     => isset( $_POST['api_user_agent'] ) ? wp_unslash( $_POST['api_user_agent'] ) : '',
            'api_token'                          => isset( $_POST['api_token'] ) ? wp_unslash( $_POST['api_token'] ) : '',
            'is_active'                          => ! empty( $_POST['is_active'] ) ? 1 : 0,
            'default_price_percent'              => isset( $_POST['default_price_percent'] ) ? (float) $_POST['default_price_percent'] : 0,
            'min_net_profit_percent'             => isset( $_POST['min_net_profit_percent'] ) ? (float) $_POST['min_net_profit_percent'] : 0,
            'store_commission_percent'           => isset( $_POST['store_commission_percent'] ) ? (float) $_POST['store_commission_percent'] : 14,
            'buybox_undercut_step'               => isset( $_POST['buybox_undercut_step'] ) ? (int) $_POST['buybox_undercut_step'] : 1000,
            'anti_self_compete'                  => isset( $_POST['anti_self_compete'] ) ? ( ! empty( $_POST['anti_self_compete'] ) ? 1 : 0 ) : 1,
            'prefer_fbs_drain'                   => ! empty( $_POST['prefer_fbs_drain'] ) ? 1 : 0,
            'last_unit_guard_enabled'            => isset( $_POST['last_unit_guard_enabled'] ) ? ( ! empty( $_POST['last_unit_guard_enabled'] ) ? 1 : 0 ) : 1,
            'last_unit_threshold'                => isset( $_POST['last_unit_threshold'] ) ? max( 0, (int) $_POST['last_unit_threshold'] ) : 1,
        );

        if ( $vendor_id > 0 ) {
            $res = $repo->update_vendor( $vendor_id, $payload );
            if ( is_wp_error( $res ) ) {
                wp_send_json_error( array( 'message' => $res->get_error_message() ) );
            }
            wp_send_json_success( array(
                'message'           => __( 'مشخصات پنل با موفقیت بروزرسانی شد.', 'woo-snappshop-connector' ),
                'vendor_account_id' => $vendor_id,
                'vendor'            => $repo->get_by_id( $vendor_id ),
            ) );
        }

        $res = $repo->create_vendor( $payload );
        if ( is_wp_error( $res ) ) {
            wp_send_json_error( array( 'message' => $res->get_error_message() ) );
        }

        wp_send_json_success( array(
            'message'           => __( 'پنل جدید با موفقیت اضافه شد. اکنون می‌توانید محصولات آن را دریافت کنید.', 'woo-snappshop-connector' ),
            'vendor_account_id' => (int) $res,
            'vendor'            => $repo->get_by_id( (int) $res ),
        ) );
    }

    /**
     * حذف یک پنل غیراصلی
     */
    public function handle_vendor_delete() {
        $this->check_permission_and_nonce();

        $vendor_id = isset( $_POST['vendor_account_id'] ) ? (int) $_POST['vendor_account_id'] : 0;
        $repo      = new WSC_Vendor_Repository();
        $res       = $repo->delete_vendor( $vendor_id );

        if ( is_wp_error( $res ) ) {
            wp_send_json_error( array( 'message' => $res->get_error_message() ) );
        }

        wp_send_json_success( array(
            'message' => __( 'پنل و نگاشت‌های مرتبط با آن با موفقیت حذف شدند.', 'woo-snappshop-connector' ),
        ) );
    }

    /**
     * تغییر پنل اصلی سیستم به یکی از پنل‌های دیگر
     */
    public function handle_vendor_set_primary() {
        $this->check_permission_and_nonce();

        $vendor_id = isset( $_POST['vendor_account_id'] ) ? (int) $_POST['vendor_account_id'] : 0;
        $repo      = new WSC_Vendor_Repository();
        $res       = $repo->set_primary( $vendor_id );

        if ( is_wp_error( $res ) ) {
            wp_send_json_error( array( 'message' => $res->get_error_message() ) );
        }

        wp_send_json_success( array(
            'message' => __( 'پنل اصلی با موفقیت تغییر کرد و پنل قبلی به پنل فرعی تبدیل شد.', 'woo-snappshop-connector' ),
        ) );
    }

    /**
     * تغییر وضعیت فعال/غیرفعال بودن محصول در اسنپ (Active-only) به‌صورت تکی یا گروهی برای هر پنل
     */
    public function handle_toggle_product_active() {
        $this->check_permission_and_nonce();
        $this->require_feature( 'core_sync' );

        $active    = ! empty( $_POST['active'] ) && (string) $_POST['active'] !== '0';
        $snapp_id  = isset( $_POST['snapp_id'] ) ? sanitize_text_field( wp_unslash( $_POST['snapp_id'] ) ) : '';
        $req_vid   = isset( $_POST['vendor_account_id'] ) ? (int) $_POST['vendor_account_id'] : 0;
        $targets   = array();
        $v_repo    = class_exists( 'WSC_Vendor_Repository' ) ? new WSC_Vendor_Repository() : null;
        $prim_vid  = $v_repo ? (int) $v_repo->get_default_vendor_id() : 1;
        $mv_enable = ! class_exists( 'WSC_License_Manager' ) || WSC_License_Manager::is_feature_enabled( 'multi_vendor' );

        if ( $snapp_id !== '' ) {
            $vid = $req_vid > 0 ? $req_vid : $prim_vid;
            if ( $vid !== $prim_vid && ! $mv_enable ) {
                $this->require_feature( 'multi_vendor' );
            }
            $targets[] = array(
                'snapp_id'          => $snapp_id,
                'vendor_account_id' => $vid,
            );
        } else {
            $product_ids = isset( $_POST['product_ids'] ) ? array_filter( array_map( 'intval', (array) $_POST['product_ids'] ) ) : array();
            if ( empty( $product_ids ) ) {
                wp_send_json_error( array( 'message' => __( 'هیچ محصولی انتخاب نشده است.', 'woo-snappshop-connector' ) ) );
            }
            if ( $req_vid > 0 && $req_vid !== $prim_vid && ! $mv_enable ) {
                $this->require_feature( 'multi_vendor' );
            }

            $mapping_repo = new WSC_Mapping_Repository();
            $skus         = array();
            foreach ( $product_ids as $pid ) {
                $prod = wc_get_product( $pid );
                if ( $prod && $prod->get_sku() ) {
                    $skus[] = trim( (string) $prod->get_sku() );
                }
            }
            $skus = array_values( array_unique( array_filter( $skus ) ) );
            if ( ! empty( $skus ) ) {
                $filter_vid = $req_vid > 0 ? $req_vid : ( $mv_enable ? null : $prim_vid );
                $by_sku     = $mapping_repo->get_mappings_for_skus( $skus, $filter_vid );
                foreach ( $by_sku as $rows ) {
                    foreach ( $rows as $m ) {
                        $m_vid = isset( $m['vendor_account_id'] ) ? max( 1, (int) $m['vendor_account_id'] ) : $prim_vid;
                        if ( ! $mv_enable && $m_vid !== $prim_vid ) {
                            continue;
                        }
                        if ( ! empty( $m['snapp_shop_id'] ) ) {
                            $targets[] = array(
                                'snapp_id'          => (string) $m['snapp_shop_id'],
                                'vendor_account_id' => $m_vid,
                            );
                        }
                    }
                }
            }
        }

        if ( empty( $targets ) ) {
            wp_send_json_error( array( 'message' => __( 'هیچ Snapp ID معتبری برای تغییر وضعیت یافت نشد.', 'woo-snappshop-connector' ) ) );
        }

        $res = $this->sync_coordinator->set_products_active_bulk( $targets, $active );
        if ( ! empty( $res['success'] ) ) {
            wp_send_json_success( $res );
        } else {
            wp_send_json_error( $res );
        }
    }

    /**
     * واکشی خودکار لیست فروشگاه‌های متصل به توکن از GET /vendors هنگام افزودن/ویرایش پنل
     */
    public function handle_vendor_discover() {
        $this->check_permission_and_nonce();

        $vendor_id = isset( $_POST['vendor_account_id'] ) ? (int) $_POST['vendor_account_id'] : 0;
        $ua        = isset( $_POST['api_user_agent'] ) ? sanitize_text_field( trim( (string) wp_unslash( $_POST['api_user_agent'] ) ) ) : '';
        $token     = isset( $_POST['api_token'] ) ? trim( (string) wp_unslash( $_POST['api_token'] ) ) : '';

        $repo = new WSC_Vendor_Repository();
        if ( $vendor_id > 0 && ( $ua === '' || $token === '' ) ) {
            $existing_vendor = $repo->get_by_id( $vendor_id );
            if ( $existing_vendor ) {
                if ( $ua === '' ) {
                    $ua = (string) ( $existing_vendor['api_user_agent'] ?? '' );
                }
                if ( $token === '' ) {
                    $token = (string) ( $existing_vendor['api_token'] ?? '' );
                }
            }
        }

        if ( $ua === '' || $token === '' ) {
            wp_send_json_error( array( 'message' => __( 'لطفاً ابتدا User-Agent و توکن دسترسی (Bearer Token) را وارد کنید.', 'woo-snappshop-connector' ) ) );
        }

        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-api-service.php';
        $api = new WSC_API_Service( array(
            'api_user_agent' => $ua,
            'api_token'      => $token,
        ) );

        $res = $api->get_vendors();
        if ( is_wp_error( $res ) ) {
            wp_send_json_error( array( 'message' => $res->get_error_message() ) );
        }

        $existing_by_code = array();
        foreach ( $repo->get_all( false ) as $ev ) {
            $existing_by_code[ (string) $ev['vendor_code'] ] = (int) $ev['id'];
        }

        $stores = array();
        $raw_list = isset( $res['data'] ) && is_array( $res['data'] ) ? $res['data'] : array();
        foreach ( $raw_list as $row ) {
            $code = isset( $row['id'] ) ? trim( (string) $row['id'] ) : '';
            if ( $code === '' ) {
                continue;
            }
            $stores[] = array(
                'id'              => $code,
                'title'           => isset( $row['title'] ) ? (string) $row['title'] : '',
                'title_en'        => isset( $row['title_en'] ) ? (string) $row['title_en'] : '',
                'status'          => isset( $row['status'] ) ? (string) $row['status'] : '',
                'already_added'   => isset( $existing_by_code[ $code ] ),
                'local_vendor_id' => isset( $existing_by_code[ $code ] ) ? $existing_by_code[ $code ] : 0,
            );
        }

        if ( empty( $stores ) ) {
            wp_send_json_error( array( 'message' => __( 'هیچ فروشگاهی برای این توکن در اسنپ‌شاپ یافت نشد.', 'woo-snappshop-connector' ) ) );
        }

        wp_send_json_success( array(
            'message' => sprintf( __( '%d فروشگاه از اسنپ‌شاپ دریافت شد.', 'woo-snappshop-connector' ), count( $stores ) ),
            'stores'  => $stores,
        ) );
    }

    /**
     * تست اتصال API برای یک پنل مشخص (به همراه دریافت مشخصات فروشگاه از /vendors/{id})
     */
    public function handle_vendor_test() {
        $this->check_permission_and_nonce();

        $vendor_id = isset( $_POST['vendor_account_id'] ) ? (int) $_POST['vendor_account_id'] : 0;
        $api       = WSC_Plugin::get_instance()->get_api_service( $vendor_id );
        $res       = $api->get_products_page( 1, 0, 2 );

        if ( is_wp_error( $res ) ) {
            wp_send_json_error( array( 'message' => $res->get_error_message() ) );
        }

        $store_info = '';
        $v_details  = $api->get_vendor_details( null, 0 );
        if ( ! is_wp_error( $v_details ) && ! empty( $v_details['data'] ) && is_array( $v_details['data'] ) ) {
            $vd         = $v_details['data'];
            $v_title    = ! empty( $vd['title'] ) ? $vd['title'] : '';
            $v_status   = ! empty( $vd['status'] ) ? $vd['status'] : '';
            if ( $v_title !== '' ) {
                $store_info = ' (' . $v_title . ( $v_status !== '' ? ' — ' . $v_status : '' ) . ')';
            }
        }

        $total = isset( $res['meta']['pagination']['total'] ) ? (int) $res['meta']['pagination']['total'] : count( $res['data'] ?? array() );
        wp_send_json_success( array(
            'message' => sprintf( __( '✅ اتصال برقرار است%s! تعداد محصولات در این پنل اسنپ: %s عدد.', 'woo-snappshop-connector' ), $store_info, number_format_i18n( $total ) ),
            'total'   => $total,
        ) );
    }

    /**
     * شروع دریافت ID محصولات در پس‌زمینه برای یک پنل مشخص
     */
    public function handle_vendor_fetch_ids() {
        $this->check_permission_and_nonce();

        $vendor_id = isset( $_POST['vendor_account_id'] ) ? (int) $_POST['vendor_account_id'] : 0;
        if ( $vendor_id <= 0 ) {
            wp_send_json_error( array( 'message' => __( 'شناسه پنل معتبر نیست.', 'woo-snappshop-connector' ) ) );
        }

        $queue = WSC_Plugin::get_instance()->get_queue_manager();
        $ok    = $queue->schedule_id_fetch_job( 1, $vendor_id );

        if ( ! $ok ) {
            wp_send_json_error( array( 'message' => __( 'خطا در ثبت صف دریافت محصولات.', 'woo-snappshop-connector' ) ) );
        }

        wp_send_json_success( array(
            'message'  => __( 'دریافت محصولات این پنل (۵۰تایی) در پس‌زمینه شروع شد.', 'woo-snappshop-connector' ),
            'progress' => WSC_Queue_Manager::get_fetch_progress( $vendor_id ),
        ) );
    }

    /**
     * دریافت وضعیت زنده پیشرفت جاب دریافت محصولات برای تمام پنل‌ها یا یک پنل خاص
     */
    public function handle_vendor_fetch_progress() {
        $this->check_permission_and_nonce();

        $req_vid = isset( $_REQUEST['vendor_account_id'] ) ? (int) $_REQUEST['vendor_account_id'] : 0;
        $v_repo  = class_exists( 'WSC_Vendor_Repository' ) ? new WSC_Vendor_Repository() : null;
        $vendors = $v_repo ? $v_repo->get_all( true ) : array( array( 'id' => 1, 'label' => 'پنل اصلی', 'vendor_code' => '' ) );

        $items      = array();
        $has_active = false;
        foreach ( $vendors as $v ) {
            $vid = (int) $v['id'];
            if ( $req_vid > 0 && $vid !== $req_vid ) {
                continue;
            }
            $prog               = WSC_Queue_Manager::get_fetch_progress( $vid );
            $prog['label']      = (string) ( $v['label'] ?? ( '#' . $vid ) );
            $prog['vendor_code'] = (string) ( $v['vendor_code'] ?? '' );
            if ( in_array( $prog['status'], array( 'queued', 'running' ), true ) ) {
                $has_active = true;
            }
            $items[ $vid ] = $prog;
        }

        wp_send_json_success( array(
            'items'      => $items,
            'has_active' => $has_active,
        ) );
    }

    /**
     * اجرای یک‌باره دستی لیست کامل سفارش‌ها (Fallback) برای همه پنل‌های فعال
     */
    public function handle_run_order_list_fallback_now() {
        $this->check_permission_and_nonce();
        $this->require_feature( 'order_sync' );

        $days = isset( $_POST['days'] ) ? max( 1, min( 30, (int) $_POST['days'] ) ) : max( 1, (int) WSC_Settings::get( 'order_list_fallback_days', 3 ) );

        $v_repo     = new WSC_Vendor_Repository();
        $vendors    = $v_repo->get_all( true );
        $vendor_ids = ! empty( $vendors ) ? wp_list_pluck( $vendors, 'id' ) : array( 1 );
        if ( count( $vendor_ids ) > 1 && class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'multi_vendor' ) ) {
            $vendor_ids = array( $vendor_ids[0] );
        }

        $total_processed = 0;
        $total_saved     = 0;
        $errors          = array();

        foreach ( $vendor_ids as $vid ) {
            $res = WSC_Plugin::get_instance()->get_order_sync( $vid )->sync_orders_from_list( $days );
            if ( is_wp_error( $res ) ) {
                $errors[] = "Panel #{$vid}: " . $res->get_error_message();
            } else {
                $total_processed += (int) ( $res['total_processed_events'] ?? 0 );
                $total_saved     += (int) ( $res['saved_count'] ?? 0 );
            }
        }

        update_option( WSC_Order_Cron::FALLBACK_OPT, time() );

        if ( ! empty( $errors ) && $total_processed === 0 ) {
            wp_send_json_error( array( 'message' => implode( ' | ', $errors ) ) );
        }

        wp_send_json_success( array(
            'message' => sprintf( __( 'بررسی لیست %d روز اخیر انجام شد: %d سفارش بررسی و %d مورد جدید/بروزرسانی ثبت شد.', 'woo-snappshop-connector' ), $days, $total_processed, $total_saved ),
        ) );
    }

    /**
     * اسکن صفحه‌به‌صفحه پنل مقصد برای پیشنهاد تبدیل SKU قدیمی به SKU جدید (فقط با درخواست دستی)
     */
    public function handle_sku_migrate_scan_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => __( 'دسترسی غیرمجاز.', 'woo-snappshop-connector' ) ) );
        }
        check_ajax_referer( 'wsc_orphaned_nonce', '_ajax_nonce' );
        $this->require_feature( 'core_sync' );

        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-sku-migrator.php';
        $target_vid = isset( $_POST['target_vendor_id'] ) ? (int) $_POST['target_vendor_id'] : 0;
        $source_vid = isset( $_POST['source_vendor_id'] ) ? (int) $_POST['source_vendor_id'] : 0;
        $page       = isset( $_POST['page'] ) ? max( 1, (int) $_POST['page'] ) : 1;

        if ( $target_vid <= 0 ) {
            wp_send_json_error( array( 'message' => __( 'پنل مقصد معتبر نیست.', 'woo-snappshop-connector' ) ) );
        }

        $migrator = new WSC_SKU_Migrator();
        $res      = $migrator->scan_page( $target_vid, $source_vid, $page, 50 );
        if ( is_wp_error( $res ) ) {
            wp_send_json_error( array( 'message' => $res->get_error_message() ) );
        }

        wp_send_json_success( $res );
    }

    /**
     * اعمال دسته‌ای تغییر SKU روی اسنپ‌شاپ و بروزرسانی جدول نگاشت محلی
     */
    public function handle_sku_migrate_apply() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => __( 'دسترسی غیرمجاز.', 'woo-snappshop-connector' ) ) );
        }
        check_ajax_referer( 'wsc_orphaned_nonce', '_ajax_nonce' );
        $this->require_feature( 'core_sync' );

        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-sku-migrator.php';
        $target_vid = isset( $_POST['target_vendor_id'] ) ? (int) $_POST['target_vendor_id'] : 0;
        $raw_items  = isset( $_POST['items_json'] ) ? json_decode( wp_unslash( $_POST['items_json'] ), true ) : array();

        if ( $target_vid <= 0 || ! is_array( $raw_items ) || empty( $raw_items ) ) {
            wp_send_json_error( array( 'message' => __( 'داده‌های ارسالی معتبر نیستند.', 'woo-snappshop-connector' ) ) );
        }

        $migrator = new WSC_SKU_Migrator();
        $res      = $migrator->apply_batch( $target_vid, $raw_items );
        if ( is_wp_error( $res ) ) {
            wp_send_json_error( array( 'message' => $res->get_error_message() ) );
        }

        wp_send_json_success( $res );
    }

    // ======================== عملیات مدیریت سفارش‌ها (v2.5.0) ========================

    /**
     * بررسی قفل ماژولار عملیات سفارش‌ها و چندپنلی و برگرداندن vendor_account_id معتبر
     */
    private function guard_order_operations_vendor() {
        $vid = isset( $_POST['vendor_account_id'] ) ? (int) $_POST['vendor_account_id'] : 0;
        if ( $vid <= 0 && class_exists( 'WSC_Vendor_Repository' ) ) {
            $vid = ( new WSC_Vendor_Repository() )->get_default_vendor_id();
        }
        $vid = max( 1, $vid );

        if ( class_exists( 'WSC_License_Manager' ) ) {
            $perm = WSC_License_Manager::can_operate_on_vendor( $vid, 'order_operations', array( 'order_sync' ) );
            if ( is_wp_error( $perm ) ) {
                wp_send_json_error( array(
                    'message' => $perm->get_error_message(),
                    'code'    => $perm->get_error_code(),
                ) );
            }
        }
        return $vid;
    }

    public function handle_order_op_list() {
        $this->check_permission_and_nonce();
        $vid = $this->guard_order_operations_vendor();
        $tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : 'express';

        $params = array(
            'page'     => isset( $_POST['page'] ) ? max( 1, (int) $_POST['page'] ) : 1,
            'per_page' => isset( $_POST['per_page'] ) ? max( 1, min( 100, (int) $_POST['per_page'] ) ) : 20,
        );
        if ( ! empty( $_POST['status'] ) ) {
            $params['status'] = is_array( $_POST['status'] )
                ? array_map( 'sanitize_text_field', wp_unslash( $_POST['status'] ) )
                : array( sanitize_text_field( wp_unslash( $_POST['status'] ) ) );
        }
        foreach ( array( 'pickup_time', 'delivery_date', 'time_slot_start', 'time_slot_end', 'query', 'cursor' ) as $k ) {
            if ( isset( $_POST[ $k ] ) ) {
                $val = sanitize_text_field( trim( (string) wp_unslash( $_POST[ $k ] ) ) );
                if ( $val !== '' ) {
                    $params[ $k ] = $val;
                }
            }
        }

        $api = WSC_Plugin::get_instance()->get_api_service( $vid );
        switch ( $tab ) {
            case 'express':
                $res = $api->get_express_orders( $params );
                break;
            case 'fbm':
                $res = $api->get_fbm_orders( $params );
                break;
            case 'normal':
                $res = $api->get_normal_orders( $params );
                break;
            case 'ship_by_seller':
                $res = $api->get_ship_by_seller_orders( $params );
                break;
            case 'ship_by_seller_heavy':
                $res = $api->get_ship_by_seller_heavy_orders( $params );
                break;
            default:
                wp_send_json_error( array( 'message' => __( 'نوع لیست سفارش نامعتبر است.', 'woo-snappshop-connector' ) ) );
                return;
        }

        if ( is_wp_error( $res ) ) {
            wp_send_json_error( array( 'message' => $res->get_error_message() ) );
        }

        wp_send_json_success( $res );
    }

    public function handle_order_op_details() {
        $this->check_permission_and_nonce();
        $vid  = $this->guard_order_operations_vendor();
        $type = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';
        $api  = WSC_Plugin::get_instance()->get_api_service( $vid );

        if ( $type === 'express' ) {
            $order_number = isset( $_POST['order_number'] ) ? sanitize_text_field( wp_unslash( $_POST['order_number'] ) ) : '';
            $res          = $api->get_express_order_details( $order_number );
        } elseif ( $type === 'fbm_labels' ) {
            $order_number = isset( $_POST['order_number'] ) ? sanitize_text_field( wp_unslash( $_POST['order_number'] ) ) : '';
            $res          = $api->get_fbm_labels( $order_number );
        } elseif ( $type === 'normal_product' ) {
            $inv_id      = isset( $_POST['inventory_product_id'] ) ? sanitize_text_field( wp_unslash( $_POST['inventory_product_id'] ) ) : '';
            $pickup_time = isset( $_POST['pickup_time'] ) ? sanitize_text_field( wp_unslash( $_POST['pickup_time'] ) ) : '';
            $res         = $api->get_normal_product_orders( $inv_id, array( 'pickup_time' => $pickup_time ) );
        } elseif ( $type === 'normal_rts_status' ) {
            $pickup_time = isset( $_POST['pickup_time'] ) ? sanitize_text_field( wp_unslash( $_POST['pickup_time'] ) ) : '';
            $res         = $api->get_normal_rts_status( $pickup_time );
        } else {
            wp_send_json_error( array( 'message' => __( 'نوع درخواست جزئیات نامعتبر است.', 'woo-snappshop-connector' ) ) );
            return;
        }

        if ( is_wp_error( $res ) ) {
            wp_send_json_error( array( 'message' => $res->get_error_message() ) );
        }

        wp_send_json_success( $res );
    }

    public function handle_order_op_reasons() {
        $this->check_permission_and_nonce();
        $vid           = $this->guard_order_operations_vendor();
        $delivery_type = isset( $_POST['delivery_type'] ) ? sanitize_key( wp_unslash( $_POST['delivery_type'] ) ) : '';
        $reason_action = isset( $_POST['reason_action'] ) ? sanitize_key( wp_unslash( $_POST['reason_action'] ) ) : '';

        $cache_key = "wsc_reasons_{$delivery_type}_{$reason_action}";
        $cached    = get_transient( $cache_key );
        if ( is_array( $cached ) ) {
            wp_send_json_success( array( 'reasons' => $cached ) );
        }

        $api = WSC_Plugin::get_instance()->get_api_service( $vid );
        $res = $api->get_order_reasons( $delivery_type, $reason_action );
        if ( is_wp_error( $res ) ) {
            wp_send_json_error( array( 'message' => $res->get_error_message() ) );
        }

        $reasons = isset( $res['data'] ) && is_array( $res['data'] ) ? $res['data'] : array();
        set_transient( $cache_key, $reasons, 600 );

        wp_send_json_success( array( 'reasons' => $reasons ) );
    }

    public function handle_order_op_action() {
        $this->check_permission_and_nonce();
        $vid             = $this->guard_order_operations_vendor();
        $op              = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
        $order_number    = isset( $_POST['order_number'] ) ? sanitize_text_field( trim( (string) wp_unslash( $_POST['order_number'] ) ) ) : '';
        $package_item_id = isset( $_POST['package_item_id'] ) ? sanitize_text_field( trim( (string) wp_unslash( $_POST['package_item_id'] ) ) ) : '';
        $reason_id       = isset( $_POST['reason_id'] ) ? sanitize_text_field( trim( (string) wp_unslash( $_POST['reason_id'] ) ) ) : '';
        $unavail         = isset( $_POST['unavailable_inventory_products'] ) && is_array( $_POST['unavailable_inventory_products'] )
            ? array_map( 'sanitize_text_field', wp_unslash( $_POST['unavailable_inventory_products'] ) )
            : array();

        $api = WSC_Plugin::get_instance()->get_api_service( $vid );
        $msg = __( 'عملیات با موفقیت انجام شد.', 'woo-snappshop-connector' );

        switch ( $op ) {
            case 'express_approve':
                $pickup_time = isset( $_POST['pickup_time'] ) ? sanitize_text_field( wp_unslash( $_POST['pickup_time'] ) ) : '';
                $res         = $api->approve_express_order( $order_number, $pickup_time );
                $msg         = sprintf( __( 'سفارش اکسپرس #%s تأیید شد.', 'woo-snappshop-connector' ), $order_number );
                break;
            case 'express_cancel':
                $res = $api->cancel_express_order( $order_number, $reason_id, $unavail );
                $msg = sprintf( __( 'سفارش اکسپرس #%s لغو شد.', 'woo-snappshop-connector' ), $order_number );
                break;
            case 'express_nfc':
                $res = $api->nfc_express_order( $order_number, $reason_id, $unavail );
                $msg = sprintf( __( 'عدم تأمین (NFC) برای سفارش #%s ثبت شد.', 'woo-snappshop-connector' ), $order_number );
                break;
            case 'express_verify_pop':
                $code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
                $res  = $api->verify_express_pop( $order_number, $code );
                $msg  = sprintf( __( 'کد تحویل POP سفارش #%s با موفقیت تأیید شد.', 'woo-snappshop-connector' ), $order_number );
                break;
            case 'fbm_approve':
                $res = $api->approve_fbm_order( $order_number );
                $msg = sprintf( __( 'سفارش FBM #%s تأیید و لیبل صادر شد.', 'woo-snappshop-connector' ), $order_number );
                break;
            case 'fbm_create_labels':
                $qty = isset( $_POST['quantity'] ) ? max( 1, (int) $_POST['quantity'] ) : 1;
                $res = $api->create_fbm_labels( $order_number, $qty );
                $msg = sprintf( __( '%d لیبل جدید برای سفارش #%s صادر شد.', 'woo-snappshop-connector' ), $qty, $order_number );
                break;
            case 'fbm_cancel':
                $res = $api->cancel_fbm_order( $order_number, $reason_id, $unavail );
                $msg = sprintf( __( 'سفارش FBM #%s لغو شد.', 'woo-snappshop-connector' ), $order_number );
                break;
            case 'normal_ready_to_ship':
                $pickup_time  = isset( $_POST['pickup_time'] ) ? sanitize_text_field( wp_unslash( $_POST['pickup_time'] ) ) : '';
                $vehicle_type = isset( $_POST['vehicle_type'] ) ? sanitize_key( wp_unslash( $_POST['vehicle_type'] ) ) : 'motorcycle';
                $res          = $api->request_normal_ready_to_ship( $pickup_time, $vehicle_type );
                $msg          = __( 'درخواست آماده ارسال (Ready to Ship) با موفقیت ثبت شد.', 'woo-snappshop-connector' );
                break;
            case 'normal_cancel_item':
                $res = $api->cancel_normal_order_item( $package_item_id, $reason_id );
                $msg = __( 'آیتم سفارش عادی با موفقیت لغو شد.', 'woo-snappshop-connector' );
                break;
            case 'sbs_approve':
                $res = $api->approve_ship_by_seller_order( $order_number );
                $msg = sprintf( __( 'سفارش ارسال فروشنده #%s تأیید شد.', 'woo-snappshop-connector' ), $order_number );
                break;
            case 'sbs_cancel':
                $res = $api->cancel_ship_by_seller_order( $order_number, $reason_id, $unavail );
                $msg = sprintf( __( 'سفارش ارسال فروشنده #%s لغو شد.', 'woo-snappshop-connector' ), $order_number );
                break;
            case 'sbs_heavy_approve':
                $res = $api->approve_ship_by_seller_heavy_order( $order_number );
                $msg = sprintf( __( 'سفارش کالای سنگین #%s تأیید شد.', 'woo-snappshop-connector' ), $order_number );
                break;
            case 'sbs_heavy_cancel':
                $res = $api->cancel_ship_by_seller_heavy_order( $order_number, $reason_id, $unavail );
                $msg = sprintf( __( 'عدم تأمین/لغو برای سفارش کالای سنگین #%s ثبت شد.', 'woo-snappshop-connector' ), $order_number );
                break;
            default:
                wp_send_json_error( array( 'message' => __( 'عملیات درخواستی نامعتبر است.', 'woo-snappshop-connector' ) ) );
                return;
        }

        if ( is_wp_error( $res ) ) {
            wp_send_json_error( array( 'message' => $res->get_error_message() ) );
        }

        wp_send_json_success( array(
            'message' => $msg,
            'result'  => isset( $res['data'] ) ? $res['data'] : $res,
        ) );
    }

    /**
     * اسکن صفحه‌به‌صفحه محصولات از API اسنپ‌شاپ برای استعلام موجودی واقعی انبار امانی (warehouse_stock)
     * بدون تغییر موجودی ووکامرس
     */
    public function handle_fbs_scan_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'edit_shop_orders' ) ) {
            wp_send_json_error( array( 'message' => __( 'شما مجوز انجام این عملیات را ندارید.', 'woo-snappshop-connector' ) ) );
        }
        if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( $_POST['nonce'], 'wsc_fbs_nonce' ) ) {
            wp_send_json_error( array( 'message' => __( 'خطای امنیتی. لطفاً صفحه را مجدداً بارگذاری کنید.', 'woo-snappshop-connector' ) ) );
        }
        $this->require_feature( 'reports_accounting' );

        $vendor_id       = $this->get_requested_vendor_id();
        $page            = isset( $_POST['page'] ) ? max( 1, (int) $_POST['page'] ) : 1;
        $scan_started_at = isset( $_POST['scan_started_at'] ) ? sanitize_text_field( wp_unslash( $_POST['scan_started_at'] ) ) : '';
        if ( $scan_started_at === '' ) {
            $scan_started_at = wp_date( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 2 );
        }

        $plugin       = WSC_Plugin::get_instance();
        $api_service  = $plugin->get_api_service( $vendor_id );
        $mapping_repo = new WSC_Mapping_Repository();

        $res = $api_service->get_products_page( $page, 1, 50 );
        if ( is_wp_error( $res ) ) {
            wp_send_json_error( array(
                'message'           => $res->get_error_message(),
                'page'              => $page,
                'vendor_account_id' => $vendor_id,
            ) );
        }

        $products          = isset( $res['data'] ) && is_array( $res['data'] ) ? $res['data'] : array();
        $processed         = 0;
        $fbs_items_on_page = 0;
        $fbs_units_on_page = 0;

        foreach ( $products as $product ) {
            $product_arr = (array) $product;
            $ingested    = $mapping_repo->ingest_api_product_item( $product_arr, true, $vendor_id );
            if ( $ingested ) {
                $processed++;
                if ( ! empty( $ingested['warehouse_stock'] ) && (int) $ingested['warehouse_stock'] > 0 ) {
                    $fbs_items_on_page++;
                    $fbs_units_on_page += (int) $ingested['warehouse_stock'];
                }
            }
        }

        $pagination   = isset( $res['meta']['pagination'] ) && is_array( $res['meta']['pagination'] ) ? $res['meta']['pagination'] : array();
        $current_page = isset( $pagination['current_page'] ) ? (int) $pagination['current_page'] : $page;
        $total_pages  = isset( $pagination['total_pages'] ) ? max( 1, (int) $pagination['total_pages'] ) : $current_page;
        $total_items  = isset( $pagination['total'] ) ? (int) $pagination['total'] : $processed;

        $stale_cleared = 0;
        if ( $current_page >= $total_pages || empty( $products ) ) {
            $stale_cleared = $mapping_repo->reset_stale_warehouse_stock( $vendor_id, $scan_started_at );
        }

        wp_send_json_success( array(
            'vendor_account_id' => $vendor_id,
            'scan_started_at'   => $scan_started_at,
            'current_page'      => $current_page,
            'total_pages'       => $total_pages,
            'total_items'       => $total_items,
            'page_count'        => $processed,
            'fbs_items_count'   => $fbs_items_on_page,
            'fbs_units_count'   => $fbs_units_on_page,
            'stale_cleared'     => $stale_cleared,
        ) );
    }

    /**
     * ابزار تشخیصی امن برای خواندن وضعیت زنده یک محصول (stock, warehouse_stock, active) از API اسنپ‌شاپ.
     */
    public function handle_probe_single_product() {
        $this->check_permission_and_nonce();

        $vendor_id = isset( $_POST['vendor_account_id'] ) ? max( 1, (int) $_POST['vendor_account_id'] ) : 1;
        $vpi       = isset( $_POST['vendor_product_info_id'] ) ? sanitize_text_field( wp_unslash( $_POST['vendor_product_info_id'] ) ) : '';

        if ( $vpi === '' ) {
            wp_send_json_error( array( 'message' => __( 'شناسه vendor_product_info_id را وارد کنید.', 'woo-snappshop-connector' ) ) );
        }

        $res = $this->sync_coordinator->probe_single_product( $vendor_id, $vpi );
        if ( empty( $res['success'] ) ) {
            wp_send_json_error( array( 'message' => $res['message'] ?? __( 'خطا در استعلام محصول', 'woo-snappshop-connector' ) ) );
        }

        wp_send_json_success( $res );
    }

}
