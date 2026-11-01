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

        // Claims & Damages Tracker
        add_action( 'wp_ajax_wsc_save_order_claim', array( $this, 'handle_save_order_claim' ) );
        add_action( 'wp_ajax_wsc_update_claim_status', array( $this, 'handle_update_claim_status' ) );

        // Store Settlement & Accounting
        add_action( 'wp_ajax_wsc_toggle_store_settled', array( $this, 'handle_toggle_store_settled' ) );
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
        
        $expected_price_formula = "IF({$manual_price_subquery} > 0, ROUND({$manual_price_subquery}, -2), IF({$default_percent} > 0, ROUND({$price_subquery} * (1 + ({$default_percent} / 100)), -2), ROUND({$price_subquery}, -2)))";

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
                  OR wsc_map.snapp_price != {$expected_price_formula}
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
                
                $data = isset( $api_res['data'] ) ? $api_res['data'] : null;
                if ( ! $data ) {
                    continue;
                }
                
                $live_stock = isset( $data['stock'] ) ? (int) $data['stock'] : 0;
                $live_price = isset( $data['price'] ) ? (int) $data['price'] : 0;
                
                // بررسی قیمت تخفیف خورده لایو
                if ( isset( $data['discount']['special_price'] ) && $data['discount']['special_price'] > 0 ) {
                    $today = current_time( 'Y-m-d' );
                    $start = isset( $data['discount']['start_at'] ) ? $data['discount']['start_at'] : '';
                    $end = isset( $data['discount']['end_at'] ) ? $data['discount']['end_at'] : '';
                    $is_active = true;
                    if ( ! empty( $start ) && $today < $start ) {
                        $is_active = false;
                    }
                    if ( ! empty( $end ) && $today > $end ) {
                        $is_active = false;
                    }
                    if ( $is_active ) {
                        $live_price = (int) $data['discount']['special_price'];
                    }
                }
                
                // بروزرسانی قیمت و موجودی در جدول نگاشت
                $mapping_repo->update_snapp_price_stock( $snapp_id, $live_price, $live_stock );
                $item_success = true;
            }
            
            if ( $item_success ) {
                // بروزرسانی موجودی و قیمت ووکامرس بر اساس مقادیر لایو اسنپ (منبع حقیقت)
                // توجه: قیمت ووکامرس باید معکوس درصد افزایش سراسری باشد تا قیمت نهایی در اسنپ حفظ شود
                $default_percent = (float) WSC_Settings::get( 'default_price_percent', 0 );
                if ( $default_percent > 0 ) {
                    $woo_price = round( $live_price / ( 1 + ( $default_percent / 100 ) ) );
                } else {
                    $woo_price = $live_price;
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
            if ( ! is_wp_error( $list_result ) ) {
                $result['total_processed_events'] = $list_result['total_processed_events'];
                $result['saved_count']            = $list_result['saved_count'];
                $result['skipped_count']          = $list_result['skipped_count'];
                $result['failed_count']           = $list_result['failed_count'];
                $result['failures']               = $list_result['failures'];
                $using_fallback = true;
            }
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

}
