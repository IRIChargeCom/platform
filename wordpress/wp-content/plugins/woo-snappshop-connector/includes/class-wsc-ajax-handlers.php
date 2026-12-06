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

        // Claims & Damages Tracker
        add_action( 'wp_ajax_wsc_save_order_claim', array( $this, 'handle_save_order_claim' ) );
        add_action( 'wp_ajax_wsc_update_claim_status', array( $this, 'handle_update_claim_status' ) );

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

    error_log('[WSC-AJAX] Before sync_products_bulk | product_count=' . count($product_ids) . ' | mem=' . round(memory_get_usage(true)/1048576, 1) . 'MB');
    $result = $this->sync_coordinator->sync_products_bulk( $product_ids );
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

        if ( ! $product_id ) {
            wp_send_json_error( array(
                'message' => __( 'شناسه محصول معتبر نیست.', 'woo-snappshop-connector' )
            ) );
        }

        $result = $this->sync_coordinator->sync_product( $product_id );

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
        $table = $wpdb->prefix . WSC_MAPPING_TABLE;

        $product_ids = $wpdb->get_col( "SELECT DISTINCT wc_product_id FROM {$table} WHERE wc_product_id > 0" );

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
        $table = $wpdb->prefix . WSC_MAPPING_TABLE;

        $stock_subquery = "COALESCE((SELECT CAST(meta_value AS SIGNED) FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = '_stock' LIMIT 1), 0)";
        $price_subquery = "COALESCE((SELECT CAST(meta_value AS DECIMAL(10,2)) FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = '_price' LIMIT 1), 0)";
        $manual_price_subquery = "COALESCE((SELECT CAST(meta_value AS DECIMAL(10,2)) FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = '_snappshop_manual_price' LIMIT 1), 0)";
        
        $default_percent = (float) WSC_Settings::get( 'default_price_percent', 0 );
        $today           = current_time( 'Y-m-d' );
        
        $base_price_formula = "IF({$manual_price_subquery} > 0, ROUND({$manual_price_subquery}, -2), IF({$default_percent} > 0, ROUND({$price_subquery} * (1 + ({$default_percent} / 100)), -2), ROUND({$price_subquery}, -2)))";
        $expected_price_formula = $wpdb->prepare(
            "IF(wsc_map.discount_enabled = 1 AND wsc_map.special_price > 0 AND (wsc_map.special_price_end_at IS NULL OR wsc_map.special_price_end_at >= %s) AND wsc_map.discount_price_markup_percent > 0 AND {$stock_subquery} > 0, ROUND(({$base_price_formula}) * (1 + (wsc_map.discount_price_markup_percent / 100))), {$base_price_formula})",
            $today
        );

        $query = "
            SELECT DISTINCT p.ID 
            FROM {$wpdb->posts} p
            INNER JOIN {$table} wsc_map ON p.ID = wsc_map.wc_product_id
            WHERE p.post_type IN ('product', 'product_variation')
              AND p.post_status = 'publish'
              AND wsc_map.snapp_shop_id IS NOT NULL 
              AND wsc_map.snapp_shop_id != ''
              AND (
                  wsc_map.snapp_stock != {$stock_subquery}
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

        $stats = $this->log_repo->get_stats();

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
        if ( ! $product_id ) {
            wp_send_json_error( array(
                'message' => __( 'شناسه محصول معتبر نیست.', 'woo-snappshop-connector' )
            ) );
        }

        $result = $this->live_check_and_update_products( array( $product_id ) );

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

        if ( empty( $product_ids ) ) {
            wp_send_json_error( array(
                'message' => __( 'هیچ محصولی انتخاب نشده است.', 'woo-snappshop-connector' )
            ) );
        }

        $result = $this->live_check_and_update_products( $product_ids );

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
    private function live_check_and_update_products( $product_ids ) {
        $plugin = WSC_Plugin::get_instance();
        $api_service = $plugin->get_api_service();
        $mapping_repo = new WSC_Mapping_Repository();
        
        $success_count = 0;
        $failed_count = 0;
        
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
            
            // دریافت Snapp IDهای مربوط به این SKU
            $snapp_ids = $mapping_repo->get_snapp_ids_for_sku( $sku );
            if ( empty( $snapp_ids ) ) {
                $failed_count++;
                continue;
            }
            
            $item_success = false;
            $live_stock = 0;
            $live_price = 0;
            
            foreach ( $snapp_ids as $snapp_id ) {
                // دریافت جزئیات محصول از API اسنپ‌شاپ
                $api_res = $api_service->get_product_details( $snapp_id );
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
                $ingested = $mapping_repo->ingest_api_product_item( $data, false );
                if ( $ingested ) {
                    $live_stock   = $ingested['stock'];
                    $live_price   = $ingested['price'];
                    $item_success = true;
                }
            }
            
            if ( $item_success ) {
                // بروزرسانی موجودی و قیمت ووکامرس بر اساس مقادیر لایو اسنپ (منبع حقیقت)
                // توجه: قیمت ووکامرس باید معکوس درصد افزایش سراسری (و در صورت فعال بودن، افزایش قیمت تخفیف) باشد تا قیمت اصلی حفظ شود
                $base_live_price = $live_price;
                $map_row = ! empty( $snapp_ids ) ? $mapping_repo->get_by_snapp_id( $snapp_ids[0] ) : null;
                if ( $map_row && ! empty( $map_row->discount_enabled ) && ! empty( $map_row->discount_price_markup_percent ) && (float) $map_row->discount_price_markup_percent > 0 ) {
                    $base_live_price = round( $base_live_price / ( 1 + ( (float) $map_row->discount_price_markup_percent / 100 ) ) );
                }
                $default_percent = (float) WSC_Settings::get( 'default_price_percent', 0 );
                if ( $default_percent > 0 ) {
                    $woo_price = round( $base_live_price / ( 1 + ( $default_percent / 100 ) ) );
                } else {
                    $woo_price = $base_live_price;
                }
                
                // غیرفعال کردن موقت هوک‌های محصول برای جلوگیری از همگام‌سازی بیهوده در زمان بروزرسانی دستی از اسنپ
                if ( ! defined( 'DOING_WSC_SYNC' ) ) {
                    define( 'DOING_WSC_SYNC', true );
                }
                
                // بروزرسانی موجودی
                $product->set_stock_quantity( $live_stock );
                
                // بروزرسانی قیمت
                if ( $woo_price > 0 ) {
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
        $order_sync = $plugin->get_order_sync();
        $result = $order_sync->sync_events( true );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( array( 'message' => $result->get_error_message() ) );
        }

        $using_fallback = false;
        // اگر هیچ رویدادی از طریق کانال دریافت نشد، به صورت مستقیم از لیست سفارشات ۳ روز اخیر دریافت می‌کنیم
        if ( ! is_wp_error( $result ) && $result['total_processed_events'] == 0 ) {
            WSC_Logger::info( "Events sync returned 0 events. Running fallback sync from orders list (last 3 days)." );
            $list_result = $order_sync->sync_orders_from_list( 3 );
            if ( is_wp_error( $list_result ) ) {
                wp_send_json_error( array( 'message' => $list_result->get_error_message() ) );
            }
            $result['total_processed_events'] = $list_result['total_processed_events'];
            $result['pages_fetched']          = $list_result['pages_fetched'];
            $result['last_cursor']            = $list_result['last_cursor'];
            $result['saved_count']            = $list_result['saved_count'];
            $result['skipped_count']          = $list_result['skipped_count'];
            $result['failed_count']           = $list_result['failed_count'];
            $result['failures']               = $list_result['failures'];
            $using_fallback = true;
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

        $plugin = WSC_Plugin::get_instance();
        $api_service = $plugin->get_api_service();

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
        $rows         = $mapping_repo->search_mappings_by_sku( $sku_query, $filter_mode, 200 );
        $items        = $this->format_discount_rows( $rows );

        wp_send_json_success( array(
            'items'         => $items,
            'total'         => count( $items ),
            'active_count'  => $mapping_repo->count_active_discounts(),
            'expired_count' => $mapping_repo->count_expired_discounts(),
            'filter_mode'   => $filter_mode,
            'today'         => current_time( 'Y-m-d' ),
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

        $plugin       = WSC_Plugin::get_instance();
        $api_service  = $plugin->get_api_service();
        $mapping_repo = new WSC_Mapping_Repository();
        $updated      = 0;
        $failed       = 0;

        foreach ( array_slice( $snapp_ids, 0, 50 ) as $sid ) {
            $api_res = $api_service->get_product_details( $sid );
            if ( is_wp_error( $api_res ) || empty( $api_res['data'] ) ) {
                $failed++;
                continue;
            }
            $data = (array) $api_res['data'];
            if ( empty( $data['id'] ) ) {
                $data['id'] = $sid;
            }
            if ( $mapping_repo->ingest_api_product_item( $data, false ) ) {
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

        $status = isset( $_POST['status'] ) ? sanitize_text_field( wp_unslash( $_POST['status'] ) ) : 'pending';
        if ( ! in_array( $status, array( 'pending', 'approved', 'all' ), true ) ) {
            $status = 'pending';
        }
        $search               = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';
        $include_out_of_stock = ! empty( $_POST['include_out_of_stock'] );
        $threshold            = (float) WSC_Settings::get( 'max_discount_alert_percent', 10 );

        $mapping_repo = new WSC_Mapping_Repository();
        $rows         = $mapping_repo->get_excessive_discounts( $threshold, $status, $search, 200, $include_out_of_stock );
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

        $pending_in_stock = $mapping_repo->count_excessive_discounts( $threshold, 'pending', false );
        $pending_total    = $mapping_repo->count_excessive_discounts( $threshold, 'pending', true );
        $approved_count   = $mapping_repo->count_excessive_discounts( $threshold, 'approved', $include_out_of_stock );

        wp_send_json_success( array(
            'items'                => $items,
            'total'                => count( $items ),
            'threshold_percent'    => $threshold,
            'default_percent'      => (float) WSC_Settings::get( 'default_price_percent', 0 ),
            'pending_count'        => $pending_in_stock,
            'pending_oos_count'    => max( 0, $pending_total - $pending_in_stock ),
            'approved_count'       => $approved_count,
            'active_count'         => $mapping_repo->count_active_discounts(),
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

        $allowed_filters = array( 'losing_profitable', 'losing_unprofitable', 'losing_all', 'tied', 'winners', 'blacklist', 'all' );
        $filter          = isset( $_POST['filter'] ) ? sanitize_text_field( wp_unslash( $_POST['filter'] ) ) : 'losing_profitable';
        if ( ! in_array( $filter, $allowed_filters, true ) ) {
            $filter = 'losing_profitable';
        }

        $search        = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';
        $only_in_stock = isset( $_POST['only_in_stock'] ) ? ! empty( $_POST['only_in_stock'] ) : true;
        $limit         = isset( $_POST['limit'] ) ? min( 500, max( 10, (int) $_POST['limit'] ) ) : 200;

        $mapping_repo = new WSC_Mapping_Repository();
        $data         = $mapping_repo->get_buybox_monitor_data( array(
            'filter'        => $filter,
            'search'        => $search,
            'only_in_stock' => $only_in_stock,
            'limit'         => $limit,
        ) );

        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-buybox-repricer.php';
        $next_cron_ts = wp_next_scheduled( WSC_BuyBox_Repricer::HOOK_NAME );

        wp_send_json_success( array(
            'items'                    => $data['items'],
            'total'                    => $data['total'],
            'stats'                    => $data['stats'],
            'profit_ladder'            => isset( $data['profit_ladder'] ) ? $data['profit_ladder'] : array(),
            'undercut_step'            => (int) WSC_Settings::get( 'buybox_undercut_step', 1000 ),
            'min_net_profit_percent'   => (float) WSC_Settings::get( 'min_net_profit_percent', 0 ),
            'reprice_cooldown_minutes' => (int) WSC_Settings::get( 'reprice_cooldown_minutes', 30 ),
            'policy'                   => WSC_BuyBox_Repricer::get_policy_config(),
            'last_reprice_report'      => get_option( WSC_BuyBox_Repricer::REPORT_OPTION, null ),
            'next_cron_at'             => $next_cron_ts ? wp_date( 'Y-m-d H:i:s', $next_cron_ts ) : '',
            'active_count'             => $mapping_repo->count_active_discounts(),
            'expired_count'            => $mapping_repo->count_expired_discounts(),
        ) );
    }

    /**
     * اسکن صفحه‌به‌صفحه محصولات از API اسنپ شاپ (۵۰ تایی) برای بروزرسانی بای باکس
     */
    public function handle_buybox_scan_page() {
        $this->check_permission_and_nonce();

        $page = isset( $_POST['page'] ) ? max( 1, (int) $_POST['page'] ) : 1;

        $plugin       = WSC_Plugin::get_instance();
        $api_service  = $plugin->get_api_service();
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
            if ( $mapping_repo->ingest_api_product_item( $product_arr, true ) ) {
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
            'current_page' => $current_page,
            'total_pages'  => max( 1, $total_pages ),
            'total_items'  => $total_items,
            'page_count'   => $processed,
            'buybox_count' => $with_buybox,
        ) );
    }

    /**
     * فعال یا غیرفعال‌سازی سریع کاهش قیمت خودکار بای باکس و تغییر حالت شبیه‌سازی/زنده
     */
    public function handle_buybox_toggle_auto_reprice() {
        $this->check_permission_and_nonce();

        $enabled = ! empty( $_POST['enabled'] ) ? 1 : 0;
        $mode    = ( isset( $_POST['mode'] ) && $_POST['mode'] === 'live' ) ? 'live' : 'dry_run';

        WSC_Settings::update_keys( array(
            'enable_auto_reprice' => $enabled,
            'auto_reprice_mode'   => $mode,
        ) );

        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-buybox-repricer.php';
        $repricer = new WSC_BuyBox_Repricer();
        $repricer->sync_cron_schedule();
        $next_ts = wp_next_scheduled( WSC_BuyBox_Repricer::HOOK_NAME );

        $msg = ! $enabled
            ? __( 'کاهش قیمت خودکار بای باکس غیرفعال شد (حالت امن).', 'woo-snappshop-connector' )
            : ( $mode === 'live'
                ? __( 'کاهش قیمت خودکار بای باکس در حالت زنده (Live) فعال شد.', 'woo-snappshop-connector' )
                : __( 'کاهش قیمت خودکار بای باکس در حالت شبیه‌سازی امن (Dry Run) فعال شد.', 'woo-snappshop-connector' ) );

        wp_send_json_success( array(
            'message'      => $msg,
            'policy'       => WSC_BuyBox_Repricer::get_policy_config(),
            'next_cron_at' => $next_ts ? wp_date( 'Y-m-d H:i:s', $next_ts ) : '',
        ) );
    }

    /**
     * اجرای دستی یک دور شبیه‌سازی یا اجرای زنده موتور کاهش قیمت پله‌ای
     */
    public function handle_buybox_run_reprice() {
        $this->check_permission_and_nonce();

        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-buybox-repricer.php';
        $dry_run  = ! isset( $_POST['dry_run'] ) || ! empty( $_POST['dry_run'] );
        $repricer = new WSC_BuyBox_Repricer();
        $report   = $repricer->execute_reprice_cycle( array(
            'dry_run'     => $dry_run,
            'verify_live' => true,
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
            'policy'       => WSC_BuyBox_Repricer::get_policy_config(),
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
     * تنظیم سریع حداقل حاشیه سود خالص مجاز از جدول تحلیل حساسیت در تب بای باکس
     */
    public function handle_buybox_set_min_profit() {
        $this->check_permission_and_nonce();

        if ( ! isset( $_POST['profit_percent'] ) ) {
            wp_send_json_error( array(
                'message' => __( 'درصد حداقل سود ارسال نشده است.', 'woo-snappshop-connector' ),
            ) );
        }

        $pct = round( max( 0.0, min( 200.0, (float) wp_unslash( $_POST['profit_percent'] ) ) ), 1 );
        WSC_Settings::update_keys( array(
            'min_net_profit_percent' => $pct,
        ) );

        wp_send_json_success( array(
            'message'                => sprintf( __( 'حداقل حاشیه سود خالص به %s٪ تغییر یافت و لیست بروزرسانی شد.', 'woo-snappshop-connector' ), $pct ),
            'min_net_profit_percent' => $pct,
        ) );
    }

}
