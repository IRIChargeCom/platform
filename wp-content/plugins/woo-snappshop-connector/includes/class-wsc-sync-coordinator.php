<?php
/**
 * فایل: class-wsc-sync-coordinator.php
 * مسیر: woo-snappshop-connector/includes/class-wsc-sync-coordinator.php
 * 
 * هماهنگ‌کننده اصلی عملیات همگام‌سازی محصولات با API اسنپ شاپ
 * 
 * @package WooCommerce SnappShop Connector
 * @since 2.0.0
 * @version 2.1.0 (رفع حلقه بازگشتی با چک transient)
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_Sync_Coordinator {

    private $api_service;
    private $mapping_repo;
    private $product_manager;
    private $log_repo;

    const MAX_BULK_SIZE = 50;

    public function __construct() {
        $plugin = WSC_Plugin::get_instance();
        $this->api_service     = $plugin->get_api_service();
        $this->mapping_repo    = new WSC_Mapping_Repository();
        $this->product_manager = $plugin->get_product_manager();
        $this->log_repo        = new WSC_Sync_Log_Repository();
    }

    /**
     * همگام‌سازی یک محصول (تکی)
     *
     * @param int $product_id
     * @return array
     */
    public function sync_product( $product_id ) {
        $result = $this->sync_products_bulk( array( $product_id ) );
        return array(
            'success'       => $result['success'],
            'message'       => $result['message'],
            'snapp_results' => isset( $result['details'][ $product_id ] ) ? $result['details'][ $product_id ] : array(),
        );
    }

    private function get_api_for_vendor( $vendor_account_id ) {
        $vid = max( 1, (int) $vendor_account_id );
        if ( class_exists( 'WSC_Vendor_Repository' ) && class_exists( 'WSC_Plugin' ) ) {
            return WSC_Plugin::get_instance()->get_api_service( $vid );
        }
        return $this->api_service;
    }

    private function get_active_vendors_map() {
        $default_pct = class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'default_price_percent', 0 ) : 0.0;
        if ( ! class_exists( 'WSC_Vendor_Repository' ) ) {
            return array(
                1 => array(
                    'id'                    => 1,
                    'default_price_percent' => $default_pct,
                    'is_active'             => true,
                ),
            );
        }
        $repo    = new WSC_Vendor_Repository();
        $vendors = $repo->get_all( true );
        if ( empty( $vendors ) ) {
            return array(
                1 => array(
                    'id'                    => 1,
                    'default_price_percent' => $default_pct,
                    'is_active'             => true,
                ),
            );
        }
        if ( count( $vendors ) > 1 && class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'multi_vendor' ) ) {
            $vendors = array( $vendors[0] );
        }
        $map = array();
        foreach ( $vendors as $v ) {
            $map[ (int) $v['id'] ] = $v;
        }
        return $map;
    }

    public function sync_products_bulk( $product_ids, $is_chunk_call = false, $target_vendor_id = null ) {
        // جلوگیری از اجرای همزمان در صورت همگام‌سازی خودکار
        if ( ! defined( 'DOING_WSC_SYNC' ) ) {
            define( 'DOING_WSC_SYNC', true );
        }

        if ( class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'core_sync' ) ) {
            $err = WSC_License_Manager::locked_error( 'core_sync' );
            return array(
                'success' => false,
                'message' => $err->get_error_message(),
                'details' => array(),
                'stats'   => array( 'total' => 0, 'success' => 0, 'failed' => 0 ),
            );
        }

        $sync_time = current_time( 'mysql' );

        // اعتبارسنجی ورودی
        if ( empty( $product_ids ) || ! is_array( $product_ids ) ) {
            return array(
                'success' => false,
                'message' => __( 'لیست محصولات خالی است.', 'woo-snappshop-connector' ),
                'details' => array(),
                'stats'   => array( 'total' => 0, 'success' => 0, 'failed' => 0 ),
            );
        }

        $product_ids = array_unique( array_map( 'intval', $product_ids ) );
        $product_ids = array_filter( $product_ids );

        // اگر تعداد محصولات بیشتر از حد مجاز بود، chunk کن
        if ( ! $is_chunk_call && count( $product_ids ) > self::MAX_BULK_SIZE ) {
            return $this->sync_chunked( $product_ids );
        }

        // 🔒 قفل محصولات قبل از شروع
        $locked_products = array();
        foreach ( $product_ids as $pid ) {
            if ( get_transient( 'wsc_syncing_' . $pid ) ) {
                WSC_Logger::log( "Product {$pid} is already syncing, skipping", 'debug' );
                continue;
            }
            set_transient( 'wsc_syncing_' . $pid, '1', 300 );
            $locked_products[] = $pid;
        }

        // اگر همه محصولات قفل بودند، برگرد
        if ( empty( $locked_products ) ) {
            return array(
                'success' => false,
                'message' => __( 'همه محصولات در حال همگام‌سازی هستند.', 'woo-snappshop-connector' ),
                'details' => array(),
                'stats'   => array( 'total' => 0, 'success' => 0, 'failed' => 0 ),
            );
        }

        // Wrap با try-finally برای اطمینان از پاک شدن قفل‌ها
        try {

        // 1. آماده‌سازی داده‌های محصولات (تفکیک‌شده بر اساس پنل)
        $products_data = $this->prepare_products_data( $product_ids, $target_vendor_id );
		error_log('[WSC Memory] After prepare_products_data: ' . round(memory_get_usage(true)/1024/1024, 2) . ' MB | products count: ' . count($products_data));
        if ( empty( $products_data ) ) {
            return array(
                'success' => false,
                'message' => __( 'هیچ محصول معتبری برای همگام‌سازی یافت نشد (SKU یا Snapp ID ندارد).', 'woo-snappshop-connector' ),
                'details' => array(),
                'stats'   => array( 'total' => 0, 'success' => 0, 'failed' => 0 ),
            );
        }
error_log('[WSC Memory] Before payload build: ' . round(memory_get_usage(true)/1024/1024, 2) . ' MB');

        // 2. ساخت payload برای هر پنل به‌صورت مجزا
        $payload_by_vendor = array();
        $total_payload_cnt = 0;
        foreach ( $products_data as $data ) {
            $vid = isset( $data['vendor_account_id'] ) ? max( 1, (int) $data['vendor_account_id'] ) : 1;
            foreach ( $data['snapp_ids'] as $snapp_id ) {
                $item_price = ! empty( $data['discounts'][ $snapp_id ]['effective_price'] )
                    ? (int) $data['discounts'][ $snapp_id ]['effective_price']
                    : $data['price'];
                $item_stock = isset( $data['stock_by_snapp_id'][ $snapp_id ] )
                    ? (int) $data['stock_by_snapp_id'][ $snapp_id ]
                    : WSC_Stock_Policy::normalize_stock( $data['stock'] );
                $item_payload = array(
                    'id'    => $snapp_id,
                    'price' => $item_price,
                    'stock' => $item_stock,
                );
                if ( ! empty( $data['clear_discounts'][ $snapp_id ] ) ) {
                    if ( ! empty( $data['clear_discounts'][ $snapp_id ]['send_null_special_price'] ) ) {
                        $item_payload['special_price'] = null;
                    }
                } elseif ( ! empty( $data['discounts'][ $snapp_id ] ) ) {
                    $discount = $data['discounts'][ $snapp_id ];
                    $item_payload['special_price']          = (int) $discount['special_price'];
                    $item_payload['special_price_start_at'] = $discount['special_price_start_at'];
                    $item_payload['special_price_end_at']   = $discount['special_price_end_at'];
                    $item_payload['special_price_stock']    = (int) $discount['special_price_stock'];
                }
                $payload_by_vendor[ $vid ][] = $item_payload;
                $total_payload_cnt++;
            }
        }

        if ( $total_payload_cnt === 0 ) {
            return array(
                'success' => false,
                'message' => __( 'هیچ Snapp ID معتبری برای محصولات وجود ندارد.', 'woo-snappshop-connector' ),
                'details' => array(),
                'stats'   => array( 'total' => 0, 'success' => 0, 'failed' => 0 ),
            );
        }
error_log('[WSC Memory] Before API call: ' . round(memory_get_usage(true)/1024/1024, 2) . ' MB');
        // 3. ارسال به API هر پنل در بسته‌های ۵۰تایی
        $merged_api_data    = array();
        $is_overall_success = false;
        $overall_error      = null;

        foreach ( $payload_by_vendor as $vid => $v_payload ) {
            $v_api          = $this->get_api_for_vendor( $vid );
            $payload_chunks = array_chunk( $v_payload, 50 );

            foreach ( $payload_chunks as $p_chunk ) {
                $api_result = $v_api->patch_products( $p_chunk );

                if ( is_wp_error( $api_result ) ) {
                    if ( count( $p_chunk ) > 1 ) {
                        WSC_Logger::warning( sprintf( 'WSC Sync [vendor=%d]: Batch of %d items failed (%s). Retrying items individually...', $vid, count( $p_chunk ), $api_result->get_error_message() ) );
                        foreach ( $p_chunk as $single_item ) {
                            $single_res = $v_api->patch_products( array( $single_item ) );
                            if ( ! is_wp_error( $single_res ) && isset( $single_res['data'] ) && is_array( $single_res['data'] ) ) {
                                $merged_api_data    = array_merge( $merged_api_data, $single_res['data'] );
                                $is_overall_success = true;
                            } else {
                                $single_err        = is_wp_error( $single_res ) ? $single_res->get_error_message() : __( 'خطای اعتبارسنجی آیتم', 'woo-snappshop-connector' );
                                $merged_api_data[] = array(
                                    'id'       => $single_item['id'],
                                    'status'   => false,
                                    'messages' => array( $single_err ),
                                );
                            }
                        }
                    } else {
                        $overall_error = $api_result;
                    }
                    continue;
                }

                if ( isset( $api_result['data'] ) && is_array( $api_result['data'] ) ) {
                    $merged_api_data    = array_merge( $merged_api_data, $api_result['data'] );
                    $is_overall_success = true;
                }
            }
        }

        // اگر هیچ درخواستی موفق نبود و با خطا مواجه شدیم
        if ( ! $is_overall_success && $overall_error ) {
            $this->log_api_error( $products_data, $overall_error->get_error_message(), $sync_time );
            
            $error_data = $overall_error->get_error_data();
            $detailed_msg = $overall_error->get_error_message();
            
            if ( ! empty( $error_data ) && is_array( $error_data ) ) {
                if ( ! empty( $error_data['message'] ) && $error_data['message'] !== $detailed_msg ) {
                    $detailed_msg .= ' | ' . $error_data['message'];
                }
                if ( ! empty( $error_data['errors'] ) ) {
                    $errors_str = is_string( $error_data['errors'] ) 
                        ? $error_data['errors'] 
                        : wp_json_encode( $error_data['errors'], JSON_UNESCAPED_UNICODE );
                    $detailed_msg .= ' | خطاهای فرم: ' . $errors_str;
                }
            }
            
            return array(
                'success' => false,
                'message' => $detailed_msg,
                'details' => array(),
                'stats'   => array( 'total' => $total_payload_cnt, 'success' => 0, 'failed' => $total_payload_cnt ),
            );
        }

        // شبیه‌سازی پاسخ واحد از اسنپ
        $api_response = array(
            'status' => $is_overall_success,
            'data'   => $merged_api_data
        );

        // 4. پردازش پاسخ API (تطابق هر snapp_id با پاسخ)
        $details = $this->process_api_response( $api_response, $products_data, $sync_time );

        // 5. محاسبه شماره تلاش (attempt) برای لاگ
        $details = $this->add_attempt_counts( $details );

        // 6. ثبت لاگ
        $this->log_sync_results( $details, $sync_time );

        // 7. به‌روزرسانی متادیتای محصول (وضعیت نهایی) – با چک کردن قفل transient
        $this->update_product_sync_meta( $details, $sync_time );

        // 8. آمار نهایی
        $total = count( $details );
        $success_count = count( array_filter( $details, function( $item ) {
            return $item['status'] === 'success';
        } ) );
        $failed_count = $total - $success_count;

        $message = sprintf( __( '%d از %d آیتم همگام‌سازی شد.', 'woo-snappshop-connector' ), $success_count, $total );
        if ( $failed_count > 0 ) {
            $message .= sprintf( __( ' (%d آیتم ناموفق)', 'woo-snappshop-connector' ), $failed_count );
        }

        return array(
            'success' => $success_count > 0,
            'message' => $message,
            'details' => $this->group_details_by_product( $details ),
            'stats'   => array(
                'total'   => $total,
                'success' => $success_count,
                'failed'  => $failed_count,
            ),
        );

        } finally {
            // 🔓 پاک کردن قفل‌ها (حتماً اجرا می‌شود)
            foreach ( $locked_products as $pid ) {
                delete_transient( 'wsc_syncing_' . $pid );
            }
        }
    }

    /**
     * تقسیم محصولات به chunk‌های کوچک‌تر و همگام‌سازی هر chunk به صورت جداگانه
     *
     * @param array $product_ids
     * @return array
     */
    private function sync_chunked( $product_ids ) {
		error_log('[WSC Memory] sync_chunked START: ' . round(memory_get_usage(true)/1024/1024, 2) . ' MB | total IDs: ' . count($product_ids));
        $chunks = array_chunk( $product_ids, self::MAX_BULK_SIZE );
        $all_details = array();
        $all_stats = array( 'total' => 0, 'success' => 0, 'failed' => 0 );
        $any_success = false;

        foreach ( $chunks as $index => $chunk ) {
            error_log('[WSC Memory] Before chunk #' . ($index+1) . ': ' . round(memory_get_usage(true)/1024/1024, 2) . ' MB | chunk size: ' . count($chunk));
            error_log( "WSC Sync Chunk: processing chunk " . ($index+1) . " of " . count($chunks) );
            $result = $this->sync_products_bulk( $chunk, true );
            
            if ( $result['success'] ) {
                $any_success = true;
            }
            if ( isset( $result['details'] ) ) {
                // Don't accumulate all details - just count them
                // $all_details = array_merge( $all_details, $result['details'] );
            }

            if ( isset( $result['stats'] ) ) {
                $all_stats['total']   += $result['stats']['total'];
                $all_stats['success'] += $result['stats']['success'];
                $all_stats['failed']  += $result['stats']['failed'];
            }
            
            // Free memory immediately after processing each chunk
            unset($result);
            error_log('[WSC Memory] After chunk #' . ($index+1) . ' freed: ' . round(memory_get_usage(true)/1024/1024, 2) . ' MB');

            if ( count($chunks) > 1 && $index < count($chunks)-1 ) {
                usleep( 500000 ); // 0.5 ثانیه
            }
        }

        return array(
            'success' => $any_success,
            'message' => sprintf( __( 'همگام‌سازی دسته‌ای در %d مرحله انجام شد.', 'woo-snappshop-connector' ), count( $chunks ) ),
            'details' => array(), // Don't return massive details array
            'stats'   => $all_stats,
        );
    }

    /**
     * آماده‌سازی داده‌های محصولات (قیمت، موجودی، SKU، Snapp IDs)
     *
     * @param array $product_ids
     * @return array
     */
protected function prepare_products_data( $product_ids, $target_vendor_id = null ) {
    global $wpdb;

    if ( empty( $product_ids ) ) {
        return array();
    }

    error_log('[WSC] prepare_products_data START | count=' . count($product_ids) . ' | mem=' . round(memory_get_usage(true)/1048576, 1) . 'MB');

    // ۱) کوئری مستقیم به دیتابیس — بدون لود شیء محصول
    $ids_placeholder = implode( ',', array_map( 'intval', $product_ids ) );

    $results = $wpdb->get_results(
        "SELECT p.ID as product_id,
                p.post_parent as parent_id,
                MAX(CASE WHEN pm.meta_key = '_sku' THEN pm.meta_value END) as sku,
                MAX(CASE WHEN pm.meta_key = '_price' THEN pm.meta_value END) as price,
                MAX(CASE WHEN pm.meta_key = '_stock' THEN pm.meta_value END) as stock,
                MAX(CASE WHEN pm.meta_key = '_snappshop_manual_price' THEN pm.meta_value END) as manual_price
         FROM {$wpdb->posts} p
         INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
         WHERE p.ID IN ({$ids_placeholder})
           AND p.post_type IN ('product', 'product_variation')
           AND pm.meta_key IN ('_sku', '_price', '_stock', '_snappshop_manual_price')
         GROUP BY p.ID, p.post_parent",
        ARRAY_A
    );

    error_log('[WSC] After SQL query | rows=' . count($results) . ' | mem=' . round(memory_get_usage(true)/1048576, 1) . 'MB');

    if ( empty( $results ) ) {
        return array();
    }

    // ۲) فیلتر محصولات بدون SKU و جمع‌آوری SKU ها
    $skus       = array();
    $valid_rows = array();

    foreach ( $results as $row ) {
        $sku = trim( $row['sku'] ?? '' );
        if ( empty( $sku ) ) {
            continue;
        }
        $skus[]       = $sku;
        $valid_rows[] = $row;
    }

    if ( empty( $valid_rows ) ) {
        return array();
    }

    // ۳) دریافت mapping و اطلاعات پنل‌ها
    $skus           = array_unique( $skus );
    $snapp_map      = $this->mapping_repo->get_mappings_for_skus( $skus, $target_vendor_id );
    $active_vendors = $this->get_active_vendors_map();
    if ( $target_vendor_id !== null && isset( $active_vendors[ (int) $target_vendor_id ] ) ) {
        $active_vendors = array( (int) $target_vendor_id => $active_vendors[ (int) $target_vendor_id ] );
    }

    // بارگذاری قیمت دستی اختصاصی هر پنل (فقط در صورت داشتن بیش از ۱ پنل)
    $vendor_manual_prices = array();
    if ( count( $active_vendors ) > 1 || $target_vendor_id !== null ) {
        $vm_rows = $wpdb->get_results(
            "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta}
             WHERE post_id IN ({$ids_placeholder})
               AND meta_key LIKE '\\_snappshop\\_manual\\_price\\_%'",
            ARRAY_A
        );
        if ( is_array( $vm_rows ) ) {
            foreach ( $vm_rows as $vm ) {
                $vendor_manual_prices[ (int) $vm['post_id'] ][ (string) $vm['meta_key'] ] = (float) $vm['meta_value'];
            }
        }
    }

    // ۴) ساخت خروجی نهایی به تفکیک هر پنل
    $today         = current_time( 'Y-m-d' );
    $products_data = array();

    foreach ( $valid_rows as $row ) {
        $sku          = trim( $row['sku'] );
        $mapping_rows = $snapp_map[ $sku ] ?? array();
        if ( empty( $mapping_rows ) ) {
            continue;
        }

        // گروه‌بندی نگاشت‌های این SKU بر اساس vendor_account_id
        $rows_by_vendor = array();
        foreach ( $mapping_rows as $m_row ) {
            $vid = isset( $m_row['vendor_account_id'] ) ? max( 1, (int) $m_row['vendor_account_id'] ) : 1;
            if ( ! isset( $active_vendors[ $vid ] ) ) {
                continue;
            }
            $sid = isset( $m_row['snapp_shop_id'] ) ? trim( (string) $m_row['snapp_shop_id'] ) : '';
            if ( $sid === '' ) {
                continue;
            }
            $rows_by_vendor[ $vid ][ $sid ] = $m_row;
        }

        if ( empty( $rows_by_vendor ) ) {
            continue;
        }

        $wc_pid       = (int) $row['product_id'];
        $parent_id    = (int) $row['parent_id'];
        $raw_price    = (float) ( $row['price'] ?? 0 );
        $manual_price = isset( $row['manual_price'] ) ? (float) $row['manual_price'] : 0;
        $online_atp   = WSC_Stock_Policy::normalize_stock( $row['stock'] ?? 0 );
        if ( class_exists( 'WSC_Settings' ) && WSC_Settings::is_central_oms_enabled() && class_exists( 'WSC_OMS_Client' ) ) {
            $atp_res = ( new WSC_OMS_Client() )->get_sku_atp( $sku );
            if ( ! is_wp_error( $atp_res ) && isset( $atp_res['atp']['online_atp'] ) ) {
                $online_atp = WSC_Stock_Policy::normalize_stock( $atp_res['atp']['online_atp'] );
            }
        }

        $primary_vid = class_exists( 'WSC_Vendor_Repository' ) ? (int) ( new WSC_Vendor_Repository() )->get_default_vendor_id() : 1;
        foreach ( $rows_by_vendor as $vid => $mapping_by_id ) {
            $vendor_cfg = isset( $active_vendors[ $vid ] ) ? $active_vendors[ $vid ] : array( 'is_primary' => ( (int) $vid === $primary_vid ) );
            $stock      = WSC_Stock_Policy::compute_desired_stock( $online_atp, 0, $vendor_cfg );
            $v_pct        = isset( $active_vendors[ $vid ]['default_price_percent'] ) ? (float) $active_vendors[ $vid ]['default_price_percent'] : 0.0;
            $v_manual_key = '_snappshop_manual_price_' . $vid;
            $v_manual     = isset( $vendor_manual_prices[ $wc_pid ][ $v_manual_key ] ) ? (float) $vendor_manual_prices[ $wc_pid ][ $v_manual_key ] : 0.0;

            if ( $v_manual > 0 ) {
                $price = (int) round( $v_manual, -2 );
            } elseif ( (int) $vid === $primary_vid && $manual_price > 0 ) {
                $price = (int) round( $manual_price, -2 );
            } elseif ( $v_pct > 0 ) {
                $price = (int) round( $raw_price * ( 1 + ( $v_pct / 100 ) ), -2 );
            } else {
                $price = (int) round( $raw_price, -2 );
            }

            if ( $price <= 0 ) {
                WSC_Logger::log( "Product ID {$wc_pid} (SKU: {$sku}, vendor={$vid}) has invalid price: {$price}. Skipping sync.", 'warning' );
                continue;
            }

            $snapp_ids         = array_keys( $mapping_by_id );
            $discounts         = array();
            $clear_discounts   = array();
            $stock_by_snapp_id = array();
            foreach ( $mapping_by_id as $sid => $m_row ) {
                $api_wh_stock             = isset( $m_row['snapp_warehouse_stock'] ) ? (int) $m_row['snapp_warehouse_stock'] : 0;
                $sid_desired_stock        = WSC_Stock_Policy::compute_desired_stock( $online_atp, $api_wh_stock, $vendor_cfg );
                $stock_by_snapp_id[ $sid ] = $sid_desired_stock;
                $stock                    = $sid_desired_stock;
                $has_discount_record      = ! empty( $m_row['discount_enabled'] );
                $has_exception_record = ! empty( $m_row['discount_exception_approved'] );

                if ( $has_discount_record || $has_exception_record ) {
                    $baseline_base_price = 0;
                    if ( ! empty( $m_row['discount_base_price'] ) && (int) $m_row['discount_base_price'] > 0 ) {
                        $baseline_base_price = (int) $m_row['discount_base_price'];
                    } elseif ( ! empty( $m_row['snapp_price'] ) && (int) $m_row['snapp_price'] > 0 ) {
                        if ( ! empty( $m_row['discount_enabled'] ) && ! empty( $m_row['discount_price_markup_percent'] ) && (float) $m_row['discount_price_markup_percent'] > 0 ) {
                            $baseline_base_price = (int) round( (int) $m_row['snapp_price'] / ( 1 + ( (float) $m_row['discount_price_markup_percent'] / 100 ) ), -2 );
                        } else {
                            $baseline_base_price = (int) $m_row['snapp_price'];
                        }
                    }

                    if ( $baseline_base_price > 0 && $price !== $baseline_base_price ) {
                        WSC_Logger::log( "SKU {$sku} (Snapp ID {$sid}, vendor={$vid}) base price changed ({$baseline_base_price} -> {$price}). Removing Snapp discount & resetting exception approval.", 'info' );
                        $clear_discounts[ $sid ] = array(
                            'send_null_special_price' => $has_discount_record,
                        );
                        continue;
                    }
                }

                if ( empty( $m_row['discount_enabled'] ) ) {
                    continue;
                }
                $sp         = isset( $m_row['special_price'] ) ? (int) $m_row['special_price'] : 0;
                $markup_pct = isset( $m_row['discount_price_markup_percent'] ) ? (float) $m_row['discount_price_markup_percent'] : 0.0;
                $eff_price  = self::apply_markup_to_price( $price, $markup_pct );
                $end_at     = ! empty( $m_row['special_price_end_at'] ) ? trim( (string) $m_row['special_price_end_at'] ) : '';
                $start_at   = ! empty( $m_row['special_price_start_at'] ) ? trim( (string) $m_row['special_price_start_at'] ) : $today;

                if ( $sp <= 0 || $sp >= $eff_price || $stock <= 0 ) {
                    continue;
                }
                if ( ! empty( $end_at ) && $end_at < $today ) {
                    continue;
                }
                if ( empty( $end_at ) ) {
                    $end_at = $today;
                }

                $sp_stock = isset( $m_row['special_price_stock'] ) ? (int) $m_row['special_price_stock'] : 0;
                if ( $sp_stock <= 0 ) {
                    $sp_stock = $sid_desired_stock;
                } else {
                    $sp_stock = min( $sp_stock, $sid_desired_stock );
                }

                $discounts[ $sid ] = array(
                    'effective_price'        => $eff_price,
                    'special_price'          => $sp,
                    'special_price_start_at' => $start_at,
                    'special_price_end_at'   => $end_at,
                    'special_price_stock'    => $sp_stock,
                );
            }

            $products_data[] = array(
                'vendor_account_id' => $vid,
                'product_id'        => $wc_pid,
                'parent_id'         => $parent_id,
                'sku'               => $sku,
                'snapp_ids'         => $snapp_ids,
                'price'             => $price,
                'stock'             => $stock,
                'stock_by_snapp_id' => $stock_by_snapp_id,
                'is_fbs'            => false,
                'discounts'         => $discounts,
                'clear_discounts'   => $clear_discounts,
            );
        }
    }

    error_log('[WSC] prepare_products_data END | output=' . count($products_data) . ' | mem=' . round(memory_get_usage(true)/1048576, 1) . 'MB');

    return $products_data;
}


    /**
     * پردازش پاسخ API و تولید جزئیات
     *
     * @param array  $api_response
     * @param array  $products_data
     * @param string $sync_time
     * @return array
     */
    private function process_api_response( $api_response, $products_data, $sync_time ) {
        $details = array();

        $response_items = isset( $api_response['data'] ) ? $api_response['data'] : array();
        if ( empty( $response_items ) ) {
            foreach ( $products_data as $data ) {
                foreach ( $data['snapp_ids'] as $snapp_id ) {
                    $details[] = array(
                        'vendor_account_id' => isset( $data['vendor_account_id'] ) ? (int) $data['vendor_account_id'] : 1,
                        'product_id'        => $data['product_id'],
                        'parent_id'         => $data['parent_id'],
                        'sku'               => $data['sku'],
                        'snapp_id'          => $snapp_id,
                        'price_sent'        => $data['price'],
                        'stock_sent'        => $data['stock'],
                        'status'            => 'failed',
                        'error_message'     => __( 'پاسخ API فاقد اطلاعات جزئی است.', 'woo-snappshop-connector' ),
                        'created_at'        => $sync_time,
                    );
                }
            }
            return $details;
        }

        $response_by_id = array();
        foreach ( $response_items as $item ) {
            if ( isset( $item['id'] ) ) {
                $response_by_id[ $item['id'] ] = $item;
            }
        }

        foreach ( $products_data as $data ) {
            $vid = isset( $data['vendor_account_id'] ) ? max( 1, (int) $data['vendor_account_id'] ) : 1;
            foreach ( $data['snapp_ids'] as $snapp_id ) {
                $sent_price = ! empty( $data['discounts'][ $snapp_id ]['effective_price'] )
                    ? (int) $data['discounts'][ $snapp_id ]['effective_price']
                    : $data['price'];
                $sent_stock = isset( $data['stock_by_snapp_id'][ $snapp_id ] )
                    ? (int) $data['stock_by_snapp_id'][ $snapp_id ]
                    : WSC_Stock_Policy::normalize_stock( $data['stock'] );
                $resp = isset( $response_by_id[ $snapp_id ] ) ? $response_by_id[ $snapp_id ] : null;
                $is_success = $resp && isset( $resp['status'] ) && $resp['status'] === true;
                $error_msg = '';
                if ( ! $is_success ) {
                    $error_msg = isset( $resp['messages'] ) ? implode( ', ', $resp['messages'] ) : __( 'خطای نامشخص از API', 'woo-snappshop-connector' );
                }
                if ( $is_success ) {
                    if ( ! empty( $data['clear_discounts'][ $snapp_id ] ) ) {
                        $this->mapping_repo->clear_snapp_discount( $snapp_id );
                    }
                    $accepted_stock = WSC_Stock_Policy::resolve_accepted_stock( (array) $resp, $sent_stock );
                    $this->mapping_repo->update_snapp_price_stock( $snapp_id, $sent_price, $sent_stock, $accepted_stock, $vid );
                }
                $details[] = array(
                    'vendor_account_id' => $vid,
                    'product_id'        => $data['product_id'],
                    'parent_id'         => $data['parent_id'],
                    'sku'               => $data['sku'],
                    'snapp_id'          => $snapp_id,
                    'price_sent'        => $sent_price,
                    'stock_sent'        => $sent_stock,
                    'status'            => $is_success ? 'success' : 'failed',
                    'error_message'     => $error_msg,
                    'created_at'        => $sync_time,
                );
            }
        }

        return $details;
    }

    /**
     * افزودن شماره تلاش (attempt) بر اساس آخرین لاگ هر snapp_id
     *
     * @param array $details
     * @return array
     */
    private function add_attempt_counts( $details ) {
        foreach ( $details as &$item ) {
            if ( $item['status'] === 'success' ) {
                $item['attempt'] = 1;
                continue;
            }
            $last_log = $this->log_repo->get_last_log_by_snapp_id( $item['snapp_id'] );
            $last_attempt = $last_log ? intval( $last_log->attempt ) : 0;
            $item['attempt'] = $last_attempt + 1;
        }
        return $details;
    }

    /**
     * ثبت لاگ‌ها در دیتابیس
     *
     * @param array  $details
     * @param string $sync_time
     */
    private function log_sync_results( $details, $sync_time ) {
    error_log('[WSC] log_sync_results START | count=' . count($details) . ' | mem=' . round(memory_get_usage(true)/1048576, 1) . 'MB');

    // Batch insert to reduce overhead
    $batch_size = 100;
    $batches = array_chunk($details, $batch_size);

    foreach ($batches as $batch_num => $batch) {
        foreach ($batch as $item) {
            $this->log_repo->insert_log( array(
                'vendor_account_id' => isset( $item['vendor_account_id'] ) ? (int) $item['vendor_account_id'] : 1,
                'product_id'        => $item['product_id'],
                'parent_id'         => $item['parent_id'],
                'sku'               => $item['sku'],
                'snapp_id'          => $item['snapp_id'],
                'price_sent'        => $item['price_sent'],
                'stock_sent'        => $item['stock_sent'],
                'status'            => $item['status'],
                'attempt'           => $item['attempt'],
                'error_message'     => $item['error_message'],
                'created_at'        => $sync_time,
            ) );
        }

        // Free memory after each batch
        if ($batch_num % 5 === 0) {
            error_log('[WSC] log_sync_results batch ' . $batch_num . ' | mem=' . round(memory_get_usage(true)/1048576, 1) . 'MB');
        }
    }

    error_log('[WSC] log_sync_results END | mem=' . round(memory_get_usage(true)/1048576, 1) . 'MB');
}

    /**
     * به‌روزرسانی متادیتای محصول با چک کردن قفل transient (جلوگیری از حلقه)
     *
     * @param array  $details
     * @param string $sync_time
     */
    private function update_product_sync_meta( $details, $sync_time ) {
        $product_items = array();
        foreach ( $details as $item ) {
            $pid = $item['product_id'];
            if ( ! isset( $product_items[ $pid ] ) ) {
                $product_items[ $pid ] = array();
            }
            $product_items[ $pid ][] = $item['status'];
        }

        foreach ( $product_items as $pid => $statuses ) {
            

            $success_count = count( array_filter( $statuses, function( $s ) { return $s === 'success'; } ) );
            $total = count( $statuses );
            
            if ( $success_count === $total ) {
                $final_status = 'success';
            } elseif ( $success_count === 0 ) {
                $final_status = 'failed';
            } else {
                $final_status = 'partial';
            }
            
            update_post_meta( $pid, '_wsc_last_sync_time', $sync_time );
            update_post_meta( $pid, '_wsc_last_sync_status', $final_status );
        }
    }

    /**
     * گروه‌بندی جزئیات بر اساس product_id برای خروجی نهایی
     *
     * @param array $details
     * @return array
     */
    private function group_details_by_product( $details ) {
        $grouped = array();
        foreach ( $details as $item ) {
            $pid = $item['product_id'];
            if ( ! isset( $grouped[ $pid ] ) ) {
                $grouped[ $pid ] = array();
            }
            $grouped[ $pid ][] = $item;
        }
        return $grouped;
    }

    /**
     * ثبت خطای کلی API
     *
     * @param array  $products_data
     * @param string $error_message
     * @param string $sync_time
     */
    private function log_api_error( $products_data, $error_message, $sync_time ) {
        foreach ( $products_data as $data ) {
            foreach ( $data['snapp_ids'] as $snapp_id ) {
                $this->log_repo->insert_log( array(
                    'vendor_account_id' => isset( $data['vendor_account_id'] ) ? (int) $data['vendor_account_id'] : 1,
                    'product_id'        => $data['product_id'],
                    'parent_id'         => $data['parent_id'],
                    'sku'               => $data['sku'],
                    'snapp_id'          => $snapp_id,
                    'price_sent'        => $data['price'],
                    'stock_sent'        => $data['stock'],
                    'status'            => 'failed',
                    'attempt'           => 1,
                    'error_message'     => $error_message,
                    'created_at'        => $sync_time,
                ) );
            }
        }
    }

    /**
     * محاسبه قیمت پایه و موجودی کل یک رکورد نگاشت اسنپ
     * (هماهنگ با قوانین WSC_Product_Manager و FBS)
     *
     * @param object     $mapping_row
     * @param array|null $fbs_inventory
     * @return array ['price' => int, 'stock' => int, 'is_fbs' => bool, 'parent_id' => int]
     */
    public function resolve_mapping_price_stock( $mapping_row, $fbs_inventory = null ) {
        $sku       = isset( $mapping_row->wc_variation_sku ) ? trim( (string) $mapping_row->wc_variation_sku ) : '';
        $wc_id     = isset( $mapping_row->wc_product_id ) ? (int) $mapping_row->wc_product_id : 0;
        $vid       = isset( $mapping_row->vendor_account_id ) ? max( 1, (int) $mapping_row->vendor_account_id ) : 1;
        $parent_id = 0;

        $api_warehouse_stock = isset( $mapping_row->snapp_warehouse_stock ) ? WSC_Stock_Policy::normalize_stock( $mapping_row->snapp_warehouse_stock ) : 0;
        $is_fbs              = ( $api_warehouse_stock > 0 );
        $price               = 0;
        $online_atp          = 0;
        $wc_stock_resolved   = false;
        $vendors             = $this->get_active_vendors_map();
        $primary_vid         = class_exists( 'WSC_Vendor_Repository' ) ? (int) ( new WSC_Vendor_Repository() )->get_default_vendor_id() : 1;
        $vendor_cfg          = isset( $vendors[ $vid ] ) ? $vendors[ $vid ] : array( 'is_primary' => ( $vid === $primary_vid ) );

        if ( $wc_id > 0 && function_exists( 'wc_get_product' ) ) {
            $product = wc_get_product( $wc_id );
            if ( $product ) {
                $parent_id   = (int) $product->get_parent_id();
                $v_manual    = (float) $product->get_meta( '_snappshop_manual_price_' . $vid );
                $g_manual    = (float) $product->get_meta( '_snappshop_manual_price' );
                if ( $v_manual > 0 ) {
                    $price = (int) round( $v_manual, -2 );
                } elseif ( $vid === $primary_vid && $g_manual > 0 ) {
                    $price = (int) round( $g_manual, -2 );
                } elseif ( isset( $vendors[ $vid ] ) ) {
                    $raw_wc_price = (float) $product->get_price();
                    $v_pct        = (float) $vendors[ $vid ]['default_price_percent'];
                    $price        = $v_pct > 0 ? (int) round( $raw_wc_price * ( 1 + ( $v_pct / 100 ) ), -2 ) : (int) round( $raw_wc_price, -2 );
                } else {
                    $price = (int) $this->product_manager->calculate_final_price( $product );
                }

                if ( class_exists( 'WSC_Settings' ) && WSC_Settings::is_central_oms_enabled() && class_exists( 'WSC_OMS_Client' ) && $sku !== '' ) {
                    $atp_res = ( new WSC_OMS_Client() )->get_sku_atp( $sku );
                    if ( ! is_wp_error( $atp_res ) && isset( $atp_res['atp']['online_atp'] ) ) {
                        $online_atp        = WSC_Stock_Policy::normalize_stock( $atp_res['atp']['online_atp'] );
                        $wc_stock_resolved = true;
                    }
                }
                if ( ! $wc_stock_resolved ) {
                    $wc_stock = $product->get_stock_quantity();
                    if ( $wc_stock !== null ) {
                        $online_atp        = WSC_Stock_Policy::normalize_stock( $wc_stock );
                        $wc_stock_resolved = true;
                    }
                }
            }
        }

        if ( $price <= 0 && isset( $mapping_row->snapp_price ) ) {
            $raw_snapp_price = max( 0, (int) $mapping_row->snapp_price );
            if ( ! empty( $mapping_row->discount_enabled ) && ! empty( $mapping_row->discount_price_markup_percent ) && (float) $mapping_row->discount_price_markup_percent > 0 ) {
                $price = (int) round( $raw_snapp_price / ( 1 + ( (float) $mapping_row->discount_price_markup_percent / 100 ) ) );
            } else {
                $price = $raw_snapp_price;
            }
        }

        if ( ! $wc_stock_resolved && isset( $mapping_row->snapp_stock ) ) {
            $online_atp = WSC_Stock_Policy::normalize_stock( $mapping_row->snapp_stock );
        }

        $stock = WSC_Stock_Policy::compute_desired_stock( $online_atp, $api_warehouse_stock, $vendor_cfg );

        return array(
            'price'               => $price,
            'stock'               => $stock,
            'online_atp'          => $online_atp,
            'api_warehouse_stock' => $api_warehouse_stock,
            'is_fbs'              => $is_fbs,
            'parent_id'           => $parent_id,
        );
    }

    /**
     * ارسال بسته‌های ۵۰تایی به API با تلاش مجدد تکی در صورت خطای دسته
     *
     * @param array $payload
     * @return array ['success' => bool, 'data' => array, 'error' => WP_Error|null]
     */
    private function dispatch_patch_chunks( $payload, $vendor_by_snapp_id = array() ) {
        $payload_by_vendor = array();
        foreach ( $payload as $item ) {
            $sid = isset( $item['id'] ) ? (string) $item['id'] : '';
            $vid = isset( $vendor_by_snapp_id[ $sid ] ) ? max( 1, (int) $vendor_by_snapp_id[ $sid ] ) : 1;
            $payload_by_vendor[ $vid ][] = $item;
        }

        $merged_api_data    = array();
        $is_overall_success = false;
        $overall_error      = null;

        foreach ( $payload_by_vendor as $vid => $v_payload ) {
            $v_api          = $this->get_api_for_vendor( $vid );
            $payload_chunks = array_chunk( $v_payload, self::MAX_BULK_SIZE );

            foreach ( $payload_chunks as $p_chunk ) {
                $api_result = $v_api->patch_products( $p_chunk );

                if ( is_wp_error( $api_result ) ) {
                    if ( count( $p_chunk ) > 1 ) {
                        WSC_Logger::warning( sprintf( 'WSC Discount Sync [vendor=%d]: Batch of %d items failed (%s). Retrying individually...', $vid, count( $p_chunk ), $api_result->get_error_message() ) );
                        foreach ( $p_chunk as $single_item ) {
                            $single_res = $v_api->patch_products( array( $single_item ) );
                            if ( ! is_wp_error( $single_res ) && isset( $single_res['data'] ) && is_array( $single_res['data'] ) ) {
                                $merged_api_data    = array_merge( $merged_api_data, $single_res['data'] );
                                $is_overall_success = true;
                            } else {
                                $single_err        = is_wp_error( $single_res ) ? $single_res->get_error_message() : __( 'خطای اعتبارسنجی آیتم', 'woo-snappshop-connector' );
                                $merged_api_data[] = array(
                                    'id'       => $single_item['id'],
                                    'status'   => false,
                                    'messages' => array( $single_err ),
                                );
                            }
                        }
                    } else {
                        $overall_error = $api_result;
                    }
                    continue;
                }

                if ( isset( $api_result['data'] ) && is_array( $api_result['data'] ) ) {
                    $merged_api_data    = array_merge( $merged_api_data, $api_result['data'] );
                    $is_overall_success = true;
                }
            }
        }

        return array(
            'success' => $is_overall_success,
            'data'    => $merged_api_data,
            'error'   => $overall_error,
        );
    }

    /**
     * محاسبه قیمت پایه مؤثر با احتساب درصد افزایش قیمت پایه در زمان تخفیف
     *
     * @param int   $base_price
     * @param float $markup_percent
     * @return int
     */
    public static function apply_markup_to_price( $base_price, $markup_percent ) {
        $base_price     = (int) $base_price;
        $markup_percent = max( 0.0, (float) $markup_percent );
        if ( $base_price <= 0 || $markup_percent <= 0 ) {
            return $base_price;
        }
        return (int) round( $base_price * ( 1 + ( $markup_percent / 100 ) ) );
    }

    /**
     * اعمال تخفیف دسته‌ای روی محصولات اسنپ و ثبت در جدول نگاشت و لاگ
     *
     * @param array $discount_items هر آیتم شامل: snapp_id, markup_percent, special_price, special_price_stock, special_price_start_at, special_price_end_at
     * @return array
     */
    public function apply_discounts_batch( $discount_items ) {
        if ( empty( $discount_items ) || ! is_array( $discount_items ) ) {
            return array(
                'success' => false,
                'message' => __( 'هیچ آیتمی برای اعمال تخفیف ارسال نشده است.', 'woo-snappshop-connector' ),
                'results' => array(),
                'stats'   => array( 'total' => 0, 'success' => 0, 'failed' => 0 ),
            );
        }

        $snapp_ids = array();
        foreach ( $discount_items as $item ) {
            if ( ! empty( $item['snapp_id'] ) ) {
                $snapp_ids[] = trim( (string) $item['snapp_id'] );
            }
        }

        $mappings_by_id = $this->mapping_repo->get_mappings_by_snapp_ids( $snapp_ids );
        if ( empty( $mappings_by_id ) ) {
            return array(
                'success' => false,
                'message' => __( 'هیچ محصول معتبری در جدول نگاشت اسنپ یافت نشد.', 'woo-snappshop-connector' ),
                'results' => array(),
                'stats'   => array( 'total' => 0, 'success' => 0, 'failed' => 0 ),
            );
        }

        $fbs_inventory = array();
        if ( ! ( class_exists( 'WSC_Settings' ) && WSC_Settings::is_central_oms_enabled() ) ) {
            require_once WSC_PLUGIN_DIR . 'includes/class-wsc-fbs-helper.php';
            $fbs_inventory = WSC_FBS_Helper::get_fbs_inventory();
        }
        $sync_time     = current_time( 'mysql' );
        $today         = current_time( 'Y-m-d' );

        $payload        = array();
        $items_meta     = array();
        $pre_errors     = array();

        foreach ( $discount_items as $raw_item ) {
            $sid = isset( $raw_item['snapp_id'] ) ? trim( (string) $raw_item['snapp_id'] ) : '';
            if ( $sid === '' || ! isset( $mappings_by_id[ $sid ] ) ) {
                continue;
            }

            $m_row    = $mappings_by_id[ $sid ];
            $resolved = $this->resolve_mapping_price_stock( $m_row, $fbs_inventory );

            $base_price      = $resolved['price'];
            $markup_percent  = isset( $raw_item['markup_percent'] ) ? max( 0.0, min( 500.0, round( (float) $raw_item['markup_percent'], 2 ) ) ) : 0.0;
            $effective_price = self::apply_markup_to_price( $base_price, $markup_percent );
            $total_stock     = $resolved['stock'];
            $special_price   = isset( $raw_item['special_price'] ) ? (int) $raw_item['special_price'] : 0;
            $special_stock   = isset( $raw_item['special_price_stock'] ) && $raw_item['special_price_stock'] !== '' ? (int) $raw_item['special_price_stock'] : $total_stock;
            $start_at        = ! empty( $raw_item['special_price_start_at'] ) ? sanitize_text_field( $raw_item['special_price_start_at'] ) : $today;
            $end_at          = ! empty( $raw_item['special_price_end_at'] ) ? sanitize_text_field( $raw_item['special_price_end_at'] ) : '';

            $err = '';
            if ( $effective_price <= 0 ) {
                $err = __( 'قیمت پایه محصول نامعتبر (صفر) است.', 'woo-snappshop-connector' );
            } elseif ( $special_price <= 0 ) {
                $err = __( 'قیمت تخفیف خورده باید بزرگتر از صفر باشد.', 'woo-snappshop-connector' );
            } elseif ( $special_price >= $effective_price ) {
                $err = sprintf( __( 'قیمت تخفیف (%s) باید کمتر از قیمت پایه در تخفیف (%s) باشد.', 'woo-snappshop-connector' ), number_format( $special_price ), number_format( $effective_price ) );
            } elseif ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start_at ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end_at ) ) {
                $err = __( 'فرمت تاریخ شروع یا پایان باید میلادی (YYYY-MM-DD) باشد.', 'woo-snappshop-connector' );
            } elseif ( $end_at < $start_at ) {
                $err = __( 'تاریخ پایان نمی‌تواند قبل از تاریخ شروع باشد.', 'woo-snappshop-connector' );
            } elseif ( $total_stock <= 0 ) {
                $err = __( 'موجودی کل محصول صفر است و امکان ثبت تخفیف وجود ندارد.', 'woo-snappshop-connector' );
            } elseif ( $special_stock <= 0 || $special_stock > $total_stock ) {
                $err = sprintf( __( 'موجودی در تخفیف (%d) باید بین ۱ تا موجودی کل (%d) باشد.', 'woo-snappshop-connector' ), $special_stock, $total_stock );
            }

            if ( $err !== '' ) {
                $pre_errors[ $sid ] = array(
                    'snapp_id' => $sid,
                    'sku'      => $m_row->wc_variation_sku,
                    'status'   => 'failed',
                    'message'  => $err,
                );
                continue;
            }

            $payload[] = array(
                'id'                     => $sid,
                'stock'                  => (int) $total_stock,
                'price'                  => (int) $effective_price,
                'special_price'          => (int) $special_price,
                'special_price_start_at' => $start_at,
                'special_price_end_at'   => $end_at,
                'special_price_stock'    => (int) $special_stock,
            );

            $items_meta[ $sid ] = array(
                'mapping'         => $m_row,
                'resolved'        => $resolved,
                'effective_price' => (int) $effective_price,
                'markup_percent'  => $markup_percent,
                'special_price'   => (int) $special_price,
                'special_stock'   => (int) $special_stock,
                'start_at'        => $start_at,
                'end_at'          => $end_at,
            );
        }

        $results       = array_values( $pre_errors );
        $success_count = 0;
        $failed_count  = count( $pre_errors );

        if ( ! empty( $payload ) ) {
            $vendor_by_sid = array();
            foreach ( $items_meta as $sid => $meta ) {
                $vendor_by_sid[ $sid ] = isset( $meta['mapping']->vendor_account_id ) ? (int) $meta['mapping']->vendor_account_id : 1;
            }
            $dispatch = $this->dispatch_patch_chunks( $payload, $vendor_by_sid );

            if ( ! $dispatch['success'] && $dispatch['error'] ) {
                $err_msg = $dispatch['error']->get_error_message();
                $err_data = $dispatch['error']->get_error_data();
                if ( ! empty( $err_data['errors'] ) ) {
                    $err_msg .= ' | ' . ( is_string( $err_data['errors'] ) ? $err_data['errors'] : wp_json_encode( $err_data['errors'], JSON_UNESCAPED_UNICODE ) );
                }
                foreach ( $items_meta as $sid => $meta ) {
                    $failed_count++;
                    $results[] = array(
                        'snapp_id' => $sid,
                        'sku'      => $meta['mapping']->wc_variation_sku,
                        'status'   => 'failed',
                        'message'  => $err_msg,
                    );
                    $this->log_repo->insert_log( array(
                        'product_id'    => (int) $meta['mapping']->wc_product_id,
                        'parent_id'     => $meta['resolved']['parent_id'],
                        'sku'           => $meta['mapping']->wc_variation_sku,
                        'snapp_id'      => $sid,
                        'price_sent'    => $meta['special_price'],
                        'stock_sent'    => $meta['special_stock'],
                        'status'        => 'failed',
                        'attempt'       => 1,
                        'error_message' => 'Discount API Error: ' . $err_msg,
                        'created_at'    => $sync_time,
                    ) );
                }
            } else {
                $resp_by_id = array();
                foreach ( $dispatch['data'] as $r_item ) {
                    if ( isset( $r_item['id'] ) ) {
                        $resp_by_id[ $r_item['id'] ] = $r_item;
                    }
                }

                foreach ( $items_meta as $sid => $meta ) {
                    $resp       = isset( $resp_by_id[ $sid ] ) ? $resp_by_id[ $sid ] : null;
                    $is_success = $resp && isset( $resp['status'] ) && $resp['status'] === true;
                    $msg        = '';

                    if ( $is_success ) {
                        $success_count++;
                        $this->mapping_repo->update_snapp_discount(
                            $sid,
                            $meta['special_price'],
                            $meta['special_stock'],
                            $meta['start_at'],
                            $meta['end_at'],
                            1,
                            $meta['markup_percent'],
                            true,
                            $meta['resolved']['price']
                        );
                        $this->mapping_repo->update_snapp_price_stock(
                            $sid,
                            $meta['effective_price'],
                            $meta['resolved']['stock']
                        );
                        $msg = __( 'تخفیف با موفقیت اعمال شد.', 'woo-snappshop-connector' );
                    } else {
                        $failed_count++;
                        $msg = ( $resp && ! empty( $resp['messages'] ) )
                            ? implode( ', ', (array) $resp['messages'] )
                            : __( 'خطای نامشخص از API اسنپ شاپ', 'woo-snappshop-connector' );
                    }

                    $this->log_repo->insert_log( array(
                        'product_id'    => (int) $meta['mapping']->wc_product_id,
                        'parent_id'     => $meta['resolved']['parent_id'],
                        'sku'           => $meta['mapping']->wc_variation_sku,
                        'snapp_id'      => $sid,
                        'price_sent'    => $meta['special_price'],
                        'stock_sent'    => $meta['special_stock'],
                        'status'        => $is_success ? 'success' : 'failed',
                        'attempt'       => 1,
                        'error_message' => $is_success ? '' : 'Discount Error: ' . $msg,
                        'created_at'    => $sync_time,
                    ) );

                    $results[] = array(
                        'snapp_id'               => $sid,
                        'sku'                    => $meta['mapping']->wc_variation_sku,
                        'status'                 => $is_success ? 'success' : 'failed',
                        'message'                => $msg,
                        'effective_base_price'   => $meta['effective_price'],
                        'markup_percent'         => $meta['markup_percent'],
                        'special_price'          => $meta['special_price'],
                        'special_price_stock'    => $meta['special_stock'],
                        'special_price_start_at' => $meta['start_at'],
                        'special_price_end_at'   => $meta['end_at'],
                    );
                }
            }
        }

        $total = $success_count + $failed_count;
        return array(
            'success'      => $success_count > 0,
            'message'      => sprintf( __( 'تخفیف برای %d از %d مورد اعمال شد.', 'woo-snappshop-connector' ), $success_count, $total ) . ( $failed_count > 0 ? sprintf( __( ' (%d مورد ناموفق)', 'woo-snappshop-connector' ), $failed_count ) : '' ),
            'results'      => $results,
            'stats'        => array( 'total' => $total, 'success' => $success_count, 'failed' => $failed_count ),
            'payload_sent' => array( 'products' => $payload ),
        );
    }

    /**
     * حذف تخفیف دسته‌ای محصولات از اسنپ شاپ
     *
     * @param array $snapp_ids
     * @return array
     */
    public function remove_discounts_batch( $snapp_ids ) {
        if ( empty( $snapp_ids ) || ! is_array( $snapp_ids ) ) {
            return array(
                'success' => false,
                'message' => __( 'هیچ آیتمی انتخاب نشده است.', 'woo-snappshop-connector' ),
                'results' => array(),
                'stats'   => array( 'total' => 0, 'success' => 0, 'failed' => 0 ),
            );
        }

        $mappings_by_id = $this->mapping_repo->get_mappings_by_snapp_ids( $snapp_ids );
        if ( empty( $mappings_by_id ) ) {
            return array(
                'success' => false,
                'message' => __( 'محصولی یافت نشد.', 'woo-snappshop-connector' ),
                'results' => array(),
                'stats'   => array( 'total' => 0, 'success' => 0, 'failed' => 0 ),
            );
        }

        $fbs_inventory = array();
        if ( ! ( class_exists( 'WSC_Settings' ) && WSC_Settings::is_central_oms_enabled() ) ) {
            require_once WSC_PLUGIN_DIR . 'includes/class-wsc-fbs-helper.php';
            $fbs_inventory = WSC_FBS_Helper::get_fbs_inventory();
        }
        $sync_time     = current_time( 'mysql' );

        $payload    = array();
        $items_meta = array();
        foreach ( $mappings_by_id as $sid => $m_row ) {
            $resolved = $this->resolve_mapping_price_stock( $m_row, $fbs_inventory );
            $payload[] = array(
                'id'            => $sid,
                'stock'         => (int) $resolved['stock'],
                'price'         => (int) $resolved['price'],
                'special_price' => null,
            );
            $items_meta[ $sid ] = array(
                'mapping'  => $m_row,
                'resolved' => $resolved,
            );
        }

        $vendor_by_sid = array();
        foreach ( $items_meta as $sid => $meta ) {
            $vendor_by_sid[ $sid ] = isset( $meta['mapping']->vendor_account_id ) ? (int) $meta['mapping']->vendor_account_id : 1;
        }
        $dispatch      = $this->dispatch_patch_chunks( $payload, $vendor_by_sid );
        $results       = array();
        $success_count = 0;
        $failed_count  = 0;

        if ( ! $dispatch['success'] && $dispatch['error'] ) {
            $err_msg = $dispatch['error']->get_error_message();
            foreach ( $items_meta as $sid => $meta ) {
                $failed_count++;
                $results[] = array(
                    'snapp_id' => $sid,
                    'sku'      => $meta['mapping']->wc_variation_sku,
                    'status'   => 'failed',
                    'message'  => $err_msg,
                );
            }
        } else {
            $resp_by_id = array();
            foreach ( $dispatch['data'] as $r_item ) {
                if ( isset( $r_item['id'] ) ) {
                    $resp_by_id[ $r_item['id'] ] = $r_item;
                }
            }
            foreach ( $items_meta as $sid => $meta ) {
                $resp       = isset( $resp_by_id[ $sid ] ) ? $resp_by_id[ $sid ] : null;
                $is_success = $resp && isset( $resp['status'] ) && $resp['status'] === true;
                if ( $is_success ) {
                    $success_count++;
                    $this->mapping_repo->clear_snapp_discount( $sid );
                    $this->mapping_repo->update_snapp_price_stock(
                        $sid,
                        $meta['resolved']['price'],
                        $meta['resolved']['stock']
                    );
                    $msg = __( 'تخفیف حذف شد.', 'woo-snappshop-connector' );
                } else {
                    $failed_count++;
                    $msg = ( $resp && ! empty( $resp['messages'] ) )
                        ? implode( ', ', (array) $resp['messages'] )
                        : __( 'خطای نامشخص از API اسنپ شاپ', 'woo-snappshop-connector' );
                }

                $this->log_repo->insert_log( array(
                    'product_id'    => (int) $meta['mapping']->wc_product_id,
                    'parent_id'     => $meta['resolved']['parent_id'],
                    'sku'           => $meta['mapping']->wc_variation_sku,
                    'snapp_id'      => $sid,
                    'price_sent'    => $meta['resolved']['price'],
                    'stock_sent'    => $meta['resolved']['stock'],
                    'status'        => $is_success ? 'success' : 'failed',
                    'attempt'       => 1,
                    'error_message' => $is_success ? 'Discount Removed' : 'Remove Discount Error: ' . $msg,
                    'created_at'    => $sync_time,
                ) );

                $results[] = array(
                    'snapp_id' => $sid,
                    'sku'      => $meta['mapping']->wc_variation_sku,
                    'status'   => $is_success ? 'success' : 'failed',
                    'message'  => $msg,
                );
            }
        }

        $total = $success_count + $failed_count;
        return array(
            'success'      => $success_count > 0,
            'message'      => sprintf( __( 'تخفیف %d از %d مورد حذف شد.', 'woo-snappshop-connector' ), $success_count, $total ),
            'results'      => $results,
            'stats'        => array( 'total' => $total, 'success' => $success_count, 'failed' => $failed_count ),
            'payload_sent' => array( 'products' => $payload ),
        );
    }

    /**
     * همگام‌سازی فوری فقط موجودی (Stock-only واقعی طبق v2.5.0)
     * هیچ کلید قیمت/تخفیف ارسال نمی‌شود تا قیمت و تخفیف‌های فعال اسنپ حفظ شوند.
     *
     * @param array    $product_ids
     * @param int|null $target_vendor_id
     * @return array
     */
    public function sync_stock_only_bulk( $product_ids, $target_vendor_id = null ) {
        if ( ! defined( 'DOING_WSC_SYNC' ) ) {
            define( 'DOING_WSC_SYNC', true );
        }

        if ( class_exists( 'WSC_Settings' ) && WSC_Settings::is_central_oms_enabled() && class_exists( 'WSC_OMS_Client' ) ) {
            $oms = new WSC_OMS_Client();
            $res = $oms->dispatch_snapp_push_queue( 100, false, $target_vendor_id !== null ? (int) $target_vendor_id : null );
            if ( is_wp_error( $res ) ) {
                return array(
                    'success' => false,
                    'message' => $res->get_error_message(),
                    'details' => array(),
                    'stats'   => array( 'total' => 0, 'success' => 0, 'failed' => 0 ),
                );
            }
            $st = $res['stats'] ?? array();
            return array(
                'success' => ! empty( $res['success'] ),
                'message' => sprintf( 'OMS SSOT Push: %d sent, %d skipped_stale, %d failed.', (int) ( $st['sent'] ?? 0 ), (int) ( $st['skipped_stale'] ?? 0 ), (int) ( $st['failed'] ?? 0 ) ),
                'details' => array(),
                'stats'   => array(
                    'total'   => (int) ( $st['fetched'] ?? 0 ),
                    'success' => (int) ( $st['sent'] ?? 0 ),
                    'failed'  => (int) ( $st['failed'] ?? 0 ),
                ),
            );
        }

        if ( class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'core_sync' ) ) {
            $err = WSC_License_Manager::locked_error( 'core_sync' );
            return array(
                'success' => false,
                'message' => $err->get_error_message(),
                'details' => array(),
                'stats'   => array( 'total' => 0, 'success' => 0, 'failed' => 0 ),
            );
        }

        $product_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $product_ids ) ) ) );
        if ( empty( $product_ids ) ) {
            return array(
                'success' => false,
                'message' => __( 'لیست محصولات خالی است.', 'woo-snappshop-connector' ),
                'details' => array(),
                'stats'   => array( 'total' => 0, 'success' => 0, 'failed' => 0 ),
            );
        }

        global $wpdb;
        $sync_time       = current_time( 'mysql' );
        $ids_placeholder = implode( ',', $product_ids );
        $rows            = $wpdb->get_results(
            "SELECT p.ID AS product_id,
                    p.post_parent AS parent_id,
                    MAX(CASE WHEN pm.meta_key = '_sku' THEN pm.meta_value END) AS sku,
                    MAX(CASE WHEN pm.meta_key = '_stock' THEN pm.meta_value END) AS stock
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
             WHERE p.ID IN ({$ids_placeholder})
               AND p.post_type IN ('product', 'product_variation')
               AND pm.meta_key IN ('_sku', '_stock')
             GROUP BY p.ID, p.post_parent",
            ARRAY_A
        );

        if ( empty( $rows ) ) {
            return array(
                'success' => false,
                'message' => __( 'هیچ محصول معتبری برای همگام‌سازی موجودی یافت نشد.', 'woo-snappshop-connector' ),
                'details' => array(),
                'stats'   => array( 'total' => 0, 'success' => 0, 'failed' => 0 ),
            );
        }

        $skus = array();
        foreach ( $rows as $r ) {
            $s = trim( (string) ( $r['sku'] ?? '' ) );
            if ( $s !== '' ) {
                $skus[] = $s;
            }
        }
        $skus = array_values( array_unique( $skus ) );
        if ( empty( $skus ) ) {
            return array(
                'success' => false,
                'message' => __( 'محصولات انتخاب‌شده فاقد SKU معتبر هستند.', 'woo-snappshop-connector' ),
                'details' => array(),
                'stats'   => array( 'total' => 0, 'success' => 0, 'failed' => 0 ),
            );
        }

        $snapp_map      = $this->mapping_repo->get_mappings_for_skus( $skus, $target_vendor_id );
        $active_vendors = $this->get_active_vendors_map();
        if ( $target_vendor_id !== null && isset( $active_vendors[ (int) $target_vendor_id ] ) ) {
            $active_vendors = array( (int) $target_vendor_id => $active_vendors[ (int) $target_vendor_id ] );
        }

        $payload_by_vendor = array();
        $meta_by_key       = array();
        $skipped_synced    = 0;

        foreach ( $rows as $r ) {
            $sku = trim( (string) ( $r['sku'] ?? '' ) );
            if ( $sku === '' || empty( $snapp_map[ $sku ] ) ) {
                continue;
            }
            $online_atp = WSC_Stock_Policy::normalize_stock( $r['stock'] ?? 0 );
            $wc_pid     = (int) $r['product_id'];
            $par_id     = (int) $r['parent_id'];

            foreach ( $snapp_map[ $sku ] as $m_row ) {
                $vid = isset( $m_row['vendor_account_id'] ) ? max( 1, (int) $m_row['vendor_account_id'] ) : 1;
                if ( ! isset( $active_vendors[ $vid ] ) ) {
                    continue;
                }
                $sid = trim( (string) ( $m_row['snapp_shop_id'] ?? '' ) );
                if ( $sid === '' ) {
                    continue;
                }
                $key = $vid . ':' . $sid;
                if ( isset( $meta_by_key[ $key ] ) ) {
                    continue;
                }

                $api_wh_stock  = isset( $m_row['snapp_warehouse_stock'] ) ? (int) $m_row['snapp_warehouse_stock'] : 0;
                $desired_stock = WSC_Stock_Policy::compute_desired_stock( $online_atp, $api_wh_stock, $active_vendors[ $vid ] );
                $last_accepted = array_key_exists( 'last_remote_accepted_stock', $m_row ) ? $m_row['last_remote_accepted_stock'] : null;
                $remote_stock  = isset( $m_row['snapp_stock'] ) ? (int) $m_row['snapp_stock'] : null;

                if ( ! WSC_Stock_Policy::should_push_stock( $desired_stock, $last_accepted, $remote_stock ) ) {
                    $skipped_synced++;
                    continue;
                }

                $payload_by_vendor[ $vid ][] = array(
                    'id'    => $sid,
                    'stock' => $desired_stock,
                );
                $meta_by_key[ $key ] = array(
                    'vendor_account_id' => $vid,
                    'product_id'        => $wc_pid,
                    'parent_id'         => $par_id,
                    'sku'               => $sku,
                    'snapp_id'          => $sid,
                    'stock'             => $desired_stock,
                    'snapp_price'       => (int) ( $m_row['snapp_price'] ?? 0 ),
                );
            }
        }

        if ( empty( $meta_by_key ) ) {
            if ( $skipped_synced > 0 ) {
                return array(
                    'success' => true,
                    'message' => sprintf( __( 'تمام %d مورد انتخاب‌شده با موجودی پذیرفته‌شده اسنپ‌شاپ هم‌تراز بودند (بدون نیاز به ارسال PATCH).', 'woo-snappshop-connector' ), $skipped_synced ),
                    'details' => array(),
                    'stats'   => array( 'total' => 0, 'success' => 0, 'failed' => 0, 'skipped_synced' => $skipped_synced ),
                );
            }
            return array(
                'success' => false,
                'message' => __( 'هیچ نگاشت فعالی برای همگام‌سازی موجودی یافت نشد.', 'woo-snappshop-connector' ),
                'details' => array(),
                'stats'   => array( 'total' => 0, 'success' => 0, 'failed' => 0 ),
            );
        }

        $details       = array();
        $success_count = 0;
        $failed_count  = 0;

        foreach ( $payload_by_vendor as $vid => $v_payload ) {
            $v_api  = $this->get_api_for_vendor( $vid );
            $chunks = array_chunk( $v_payload, self::MAX_BULK_SIZE );
            foreach ( $chunks as $chunk ) {
                $api_res      = $v_api->patch_products_stock_only( $chunk );
                $resp_by_id   = array();
                $chunk_err    = '';

                if ( is_wp_error( $api_res ) ) {
                    if ( count( $chunk ) > 1 ) {
                        foreach ( $chunk as $single ) {
                            $s_res = $v_api->patch_products_stock_only( array( $single ) );
                            if ( ! is_wp_error( $s_res ) && ! empty( $s_res['data'][0] ) ) {
                                $resp_by_id[ $single['id'] ] = $s_res['data'][0];
                            } else {
                                $resp_by_id[ $single['id'] ] = array(
                                    'id'       => $single['id'],
                                    'status'   => false,
                                    'messages' => array( is_wp_error( $s_res ) ? $s_res->get_error_message() : __( 'خطا در بروزرسانی موجودی', 'woo-snappshop-connector' ) ),
                                );
                            }
                        }
                    } else {
                        $chunk_err = $api_res->get_error_message();
                    }
                } elseif ( ! empty( $api_res['data'] ) && is_array( $api_res['data'] ) ) {
                    foreach ( $api_res['data'] as $ri ) {
                        if ( isset( $ri['id'] ) ) {
                            $resp_by_id[ $ri['id'] ] = $ri;
                        }
                    }
                }

                foreach ( $chunk as $sent_item ) {
                    $sid        = $sent_item['id'];
                    $meta       = $meta_by_key[ $vid . ':' . $sid ];
                    $resp       = isset( $resp_by_id[ $sid ] ) ? $resp_by_id[ $sid ] : null;
                    $is_success = $resp && isset( $resp['status'] ) && $resp['status'] === true;
                    $err_msg    = '';

                    if ( $is_success ) {
                        $success_count++;
                        $accepted_stock = WSC_Stock_Policy::resolve_accepted_stock( (array) $resp, (int) $meta['stock'] );
                        $this->mapping_repo->update_snapp_stock_only( $sid, $meta['stock'], $vid, $accepted_stock );
                    } else {
                        $failed_count++;
                        $err_msg = $chunk_err !== ''
                            ? $chunk_err
                            : ( ( $resp && ! empty( $resp['messages'] ) ) ? implode( ', ', (array) $resp['messages'] ) : __( 'خطای نامشخص از API', 'woo-snappshop-connector' ) );
                    }

                    $this->log_repo->insert_log( array(
                        'vendor_account_id' => $vid,
                        'product_id'        => $meta['product_id'],
                        'parent_id'         => $meta['parent_id'],
                        'sku'               => $meta['sku'],
                        'snapp_id'          => $sid,
                        'price_sent'        => $meta['snapp_price'],
                        'stock_sent'        => $meta['stock'],
                        'status'            => $is_success ? 'success' : 'failed',
                        'attempt'           => 1,
                        'error_message'     => $is_success ? 'Stock-Only Sync' : 'Stock-Only Error: ' . $err_msg,
                        'created_at'        => $sync_time,
                    ) );

                    $details[] = array(
                        'vendor_account_id' => $vid,
                        'product_id'        => $meta['product_id'],
                        'parent_id'         => $meta['parent_id'],
                        'sku'               => $meta['sku'],
                        'snapp_id'          => $sid,
                        'price_sent'        => $meta['snapp_price'],
                        'stock_sent'        => $meta['stock'],
                        'status'            => $is_success ? 'success' : 'failed',
                        'error_message'     => $err_msg,
                        'created_at'        => $sync_time,
                    );
                }
            }
        }

        $this->update_product_sync_meta( $details, $sync_time );
        $total = $success_count + $failed_count;

        return array(
            'success' => $success_count > 0,
            'message' => sprintf( __( 'همگام‌سازی Stock-only: %d از %d آیتم موفق.', 'woo-snappshop-connector' ), $success_count, $total ),
            'details' => $this->group_details_by_product( $details ),
            'stats'   => array(
                'total'   => $total,
                'success' => $success_count,
                'failed'  => $failed_count,
            ),
        );
    }

    /**
     * فعال یا غیرفعال‌سازی محصول روی اسنپ‌شاپ در حالت Active-only (بخش 2-2-3-2 مستندات v2.5.0)
     *
     * @param array $targets آرایه از ['snapp_id' => string, 'vendor_account_id' => int]
     * @param bool  $active
     * @return array
     */
    public function set_products_active_bulk( array $targets, $active ) {
        if ( class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'core_sync' ) ) {
            $err = WSC_License_Manager::locked_error( 'core_sync' );
            return array(
                'success' => false,
                'message' => $err->get_error_message(),
                'results' => array(),
                'stats'   => array( 'total' => 0, 'success' => 0, 'failed' => 0 ),
            );
        }

        $active_bool = (bool) $active;
        $by_vendor   = array();
        $snapp_ids   = array();
        $mv_allowed  = ! class_exists( 'WSC_License_Manager' ) || WSC_License_Manager::is_feature_enabled( 'multi_vendor' );
        $primary_vid = class_exists( 'WSC_Vendor_Repository' ) ? (int) ( new WSC_Vendor_Repository() )->get_default_vendor_id() : 1;

        foreach ( $targets as $t ) {
            $sid = isset( $t['snapp_id'] ) ? trim( (string) $t['snapp_id'] ) : '';
            $vid = isset( $t['vendor_account_id'] ) ? max( 1, (int) $t['vendor_account_id'] ) : $primary_vid;
            if ( $sid === '' ) {
                continue;
            }
            if ( ! $mv_allowed && $vid !== $primary_vid ) {
                continue;
            }
            $snapp_ids[]               = $sid;
            $by_vendor[ $vid ][ $sid ] = array(
                'id'     => $sid,
                'active' => $active_bool,
            );
        }

        if ( empty( $by_vendor ) ) {
            return array(
                'success' => false,
                'message' => __( 'هیچ محصول معتبری برای تغییر وضعیت فعال بودن انتخاب نشده است.', 'woo-snappshop-connector' ),
                'results' => array(),
                'stats'   => array( 'total' => 0, 'success' => 0, 'failed' => 0 ),
            );
        }

        $mappings_by_id = $this->mapping_repo->get_mappings_by_snapp_ids( array_unique( $snapp_ids ) );
        $sync_time      = current_time( 'mysql' );
        $results        = array();
        $success_count  = 0;
        $failed_count   = 0;

        foreach ( $by_vendor as $vid => $items_map ) {
            $v_api  = $this->get_api_for_vendor( $vid );
            $chunks = array_chunk( array_values( $items_map ), self::MAX_BULK_SIZE );
            foreach ( $chunks as $chunk ) {
                $api_res    = $v_api->patch_products_active_only( $chunk );
                $resp_by_id = array();
                $chunk_err  = '';

                if ( is_wp_error( $api_res ) ) {
                    if ( count( $chunk ) > 1 ) {
                        foreach ( $chunk as $single ) {
                            $s_res = $v_api->patch_products_active_only( array( $single ) );
                            if ( ! is_wp_error( $s_res ) && ! empty( $s_res['data'][0] ) ) {
                                $resp_by_id[ $single['id'] ] = $s_res['data'][0];
                            } else {
                                $resp_by_id[ $single['id'] ] = array(
                                    'id'       => $single['id'],
                                    'status'   => false,
                                    'messages' => array( is_wp_error( $s_res ) ? $s_res->get_error_message() : __( 'خطا در تغییر وضعیت', 'woo-snappshop-connector' ) ),
                                );
                            }
                        }
                    } else {
                        $chunk_err = $api_res->get_error_message();
                    }
                } elseif ( ! empty( $api_res['data'] ) && is_array( $api_res['data'] ) ) {
                    foreach ( $api_res['data'] as $ri ) {
                        if ( isset( $ri['id'] ) ) {
                            $resp_by_id[ $ri['id'] ] = $ri;
                        }
                    }
                }

                foreach ( $chunk as $sent_item ) {
                    $sid        = $sent_item['id'];
                    $m_row      = isset( $mappings_by_id[ $sid ] ) ? $mappings_by_id[ $sid ] : null;
                    $resp       = isset( $resp_by_id[ $sid ] ) ? $resp_by_id[ $sid ] : null;
                    $is_success = $resp && isset( $resp['status'] ) && $resp['status'] === true;
                    $err_msg    = '';

                    if ( $is_success ) {
                        $success_count++;
                        $this->mapping_repo->update_snapp_active( $sid, $active_bool ? 1 : 0, $vid );
                    } else {
                        $failed_count++;
                        $err_msg = $chunk_err !== ''
                            ? $chunk_err
                            : ( ( $resp && ! empty( $resp['messages'] ) ) ? implode( ', ', (array) $resp['messages'] ) : __( 'خطای نامشخص از API اسنپ‌شاپ', 'woo-snappshop-connector' ) );
                    }

                    $this->log_repo->insert_log( array(
                        'vendor_account_id' => $vid,
                        'product_id'        => $m_row ? (int) $m_row->wc_product_id : 0,
                        'parent_id'         => 0,
                        'sku'               => $m_row ? (string) $m_row->wc_variation_sku : '',
                        'snapp_id'          => $sid,
                        'price_sent'        => $m_row ? (int) $m_row->snapp_price : 0,
                        'stock_sent'        => $m_row ? (int) $m_row->snapp_stock : 0,
                        'status'            => $is_success ? 'success' : 'failed',
                        'attempt'           => 1,
                        'error_message'     => $is_success
                            ? ( $active_bool ? 'Active-Only: Activated' : 'Active-Only: Deactivated' )
                            : ( 'Active-Only Error: ' . $err_msg ),
                        'created_at'        => $sync_time,
                    ) );

                    $results[] = array(
                        'vendor_account_id' => $vid,
                        'snapp_id'          => $sid,
                        'sku'               => $m_row ? (string) $m_row->wc_variation_sku : '',
                        'active'            => $active_bool,
                        'status'            => $is_success ? 'success' : 'failed',
                        'message'           => $is_success ? ( $active_bool ? __( 'فعال شد.', 'woo-snappshop-connector' ) : __( 'غیرفعال شد.', 'woo-snappshop-connector' ) ) : $err_msg,
                    );
                }
            }
        }

        $total = $success_count + $failed_count;
        $action_lbl = $active_bool ? __( 'فعال‌سازی', 'woo-snappshop-connector' ) : __( 'غیرفعال‌سازی', 'woo-snappshop-connector' );
        $msg = sprintf( __( '%s در اسنپ‌شاپ: %d از %d آیتم با موفقیت انجام شد.', 'woo-snappshop-connector' ), $action_lbl, $success_count, $total );
        if ( $failed_count > 0 ) {
            $first_err = '';
            foreach ( $results as $r ) {
                if ( $r['status'] === 'failed' && ! empty( $r['message'] ) ) {
                    $first_err = $r['message'];
                    break;
                }
            }
            if ( $first_err !== '' ) {
                $msg .= ' — ' . $first_err;
            }
        }

        return array(
            'success' => $success_count > 0,
            'message' => $msg,
            'results' => $results,
            'stats'   => array(
                'total'   => $total,
                'success' => $success_count,
                'failed'  => $failed_count,
            ),
        );
    }

    /**
     * ابزار تشخیصی امن برای خواندن وضعیت زنده یک محصول از API اسنپ‌شاپ (فقط خواندنی؛ بدون تغییر در اسنپ یا ووکامرس).
     * پیش از فعال‌سازی prefer_fbs_drain=true برای بررسی stock، warehouse_stock و active استفاده می‌شود.
     *
     * @param int    $vendor_account_id      شناسه پنل وندور در جدول wp_wsc_vendors
     * @param string $vendor_product_info_id شناسه VPI (یا snapp_shop_id)
     * @return array
     */
    public function probe_single_product( $vendor_account_id, $vendor_product_info_id ) {
        $vid = max( 1, (int) $vendor_account_id );
        $vpi = trim( (string) $vendor_product_info_id );
        if ( $vpi === '' ) {
            return array(
                'success' => false,
                'message' => __( 'شناسه vendor_product_info_id الزامی است.', 'woo-snappshop-connector' ),
            );
        }

        $api = $this->get_api_for_vendor( $vid );
        $res = $api->get_product_details_by_vpi( $vpi );
        if ( is_wp_error( $res ) ) {
            $res = $api->get_product_details( $vpi, 1, $vpi );
        }

        if ( is_wp_error( $res ) ) {
            WSC_Logger::log( "Live Probe failed [vendor={$vid}, vpi={$vpi}]: " . $res->get_error_message(), 'warning' );
            return array(
                'success' => false,
                'vendor'  => $vid,
                'vpi'     => $vpi,
                'message' => $res->get_error_message(),
            );
        }

        $product = isset( $res['data']['product'] ) && is_array( $res['data']['product'] )
            ? $res['data']['product']
            : ( isset( $res['data'] ) && is_array( $res['data'] ) ? $res['data'] : (array) $res );

        $stock           = isset( $product['stock'] ) ? (int) $product['stock'] : null;
        $warehouse_stock = isset( $product['warehouse_stock'] ) ? (int) $product['warehouse_stock'] : 0;
        $active          = isset( $product['active'] ) ? (bool) $product['active'] : null;

        WSC_Logger::log(
            sprintf(
                'Live Probe OK [vendor=%d, vpi=%s]: stock=%s, warehouse_stock=%d, active=%s',
                $vid,
                $vpi,
                $stock === null ? 'null' : (string) $stock,
                $warehouse_stock,
                $active === null ? 'null' : ( $active ? 'true' : 'false' )
            ),
            'info'
        );

        return array(
            'success'         => true,
            'vendor'          => $vid,
            'vpi'             => $vpi,
            'id'              => isset( $product['id'] ) ? (string) $product['id'] : '',
            'sku'             => isset( $product['sku'] ) ? (string) $product['sku'] : '',
            'title'           => isset( $product['title'] ) ? (string) $product['title'] : '',
            'stock'           => $stock,
            'warehouse_stock' => $warehouse_stock,
            'active'          => $active,
            'price'           => isset( $product['price'] ) ? (int) $product['price'] : 0,
            'special_price'   => isset( $product['special_price'] ) ? $product['special_price'] : null,
            'raw'             => $product,
        );
    }
}
