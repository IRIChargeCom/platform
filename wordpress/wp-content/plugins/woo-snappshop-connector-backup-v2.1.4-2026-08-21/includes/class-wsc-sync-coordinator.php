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

    /**
     * همگام‌سازی چندین محصول به صورت دسته‌ای (Bulk)
     *
     * @param array $product_ids
     * @return array
     */
    public function sync_products_bulk( $product_ids, $is_chunk_call = false ) {
		error_log('[WSC Memory] sync_products_bulk START: ' . round(memory_get_usage(true)/1024/1024, 2) . ' MB');

        if ( ! defined( 'DOING_WSC_SYNC' ) ) {
            define( 'DOING_WSC_SYNC', true );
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

        // 1. آماده‌سازی داده‌های محصولات
        $products_data = $this->prepare_products_data( $product_ids );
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

        // 2. ساخت payload برای API
        $payload = array();
        foreach ( $products_data as $data ) {
            foreach ( $data['snapp_ids'] as $snapp_id ) {
                $item_payload = array(
                    'id'    => $snapp_id,
                    'price' => $data['price'],
                );
                // فقط اگر کالای امانی (FBS) نباشد، موجودی را ارسال کن
                if ( empty( $data['is_fbs'] ) ) {
                    $item_payload['stock'] = $data['stock'];
                }
                $payload[] = $item_payload;
            }
        }

        if ( empty( $payload ) ) {
            return array(
                'success' => false,
                'message' => __( 'هیچ Snapp ID معتبری برای محصولات وجود ندارد.', 'woo-snappshop-connector' ),
                'details' => array(),
                'stats'   => array( 'total' => 0, 'success' => 0, 'failed' => 0 ),
            );
        }
error_log('[WSC Memory] Before API call: ' . round(memory_get_usage(true)/1024/1024, 2) . ' MB');
        // 3. ارسال به API (تقسیم به بسته‌های ۵۰تایی شناسه اسنپ جهت رعایت محدودیت API)
        $payload_chunks = array_chunk( $payload, 50 );
        $merged_api_data = array();
        $is_overall_success = false;
        $overall_error = null;

        foreach ( $payload_chunks as $p_chunk ) {
            $api_result = $this->api_service->patch_products( $p_chunk );
            
            if ( is_wp_error( $api_result ) ) {
                // اگر بسته چند آیتمی با خطا مواجه شد، اقلام را به صورت تکی امتحان کن تا اقلام سالم همگام شوند
                if ( count( $p_chunk ) > 1 ) {
                    WSC_Logger::warning( sprintf( 'WSC Sync: Batch of %d items failed (%s). Retrying items individually...', count( $p_chunk ), $api_result->get_error_message() ) );
                    foreach ( $p_chunk as $single_item ) {
                        $single_res = $this->api_service->patch_products( array( $single_item ) );
                        if ( ! is_wp_error( $single_res ) && isset( $single_res['data'] ) && is_array( $single_res['data'] ) ) {
                            $merged_api_data = array_merge( $merged_api_data, $single_res['data'] );
                            $is_overall_success = true;
                        } else {
                            $single_err = is_wp_error( $single_res ) ? $single_res->get_error_message() : __( 'خطای اعتبارسنجی آیتم', 'woo-snappshop-connector' );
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
                $merged_api_data = array_merge( $merged_api_data, $api_result['data'] );
                $is_overall_success = true;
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
                'stats'   => array( 'total' => count( $payload ), 'success' => 0, 'failed' => count( $payload ) ),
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
protected function prepare_products_data( $product_ids ) {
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
    $skus = array();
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

    // ۳) دریافت mapping از ریپازیتوری
    $skus      = array_unique( $skus );
    error_log('[WSC] Before get_snapp_ids_for_skus | skus=' . count($skus) . ' | mem=' . round(memory_get_usage(true)/1048576, 1) . 'MB');
    $snapp_map = $this->mapping_repo->get_snapp_ids_for_skus( $skus );
    error_log('[WSC] After get_snapp_ids_for_skus | mapped=' . count($snapp_map) . ' | mem=' . round(memory_get_usage(true)/1048576, 1) . 'MB');

    // ۴) ساخت خروجی نهایی
    $default_percent = (float) WSC_Settings::get( 'default_price_percent', 0 );
    $products_data   = array();

    require_once WSC_PLUGIN_DIR . 'includes/class-wsc-fbs-helper.php';
    $fbs_inventory = WSC_FBS_Helper::get_fbs_inventory();

    foreach ( $valid_rows as $row ) {
        $sku       = trim( $row['sku'] );
        $snapp_ids = $snapp_map[ $sku ] ?? array();

        // پاکسازی و فیلتر کردن مقادیر خالی یا نال از آرایه شناسه‌های اسنپ
        $snapp_ids = array_filter( array_map( 'trim', $snapp_ids ) );

        if ( empty( $snapp_ids ) ) {
            continue;
        }

        $parent_id = (int) $row['parent_id'];
        $raw_price = (float) ( $row['price'] ?? 0 );
        $manual_price = isset( $row['manual_price'] ) ? (float) $row['manual_price'] : 0;
        
        $is_fbs = isset( $fbs_inventory[ $sku ] ) && $fbs_inventory[ $sku ] > 0;
        if ( $is_fbs ) {
            $stock = (int) $fbs_inventory[ $sku ];
        } else {
            $stock = max( 0, (int) ( $row['stock'] ?? 0 ) );
        }

        // محاسبه قیمت نهایی (همان منطق calculate_final_price با گرد کردن)
        if ( $manual_price > 0 ) {
            $price = (int) round( $manual_price, -2 );
        } elseif ( $default_percent > 0 ) {
            $price = (int) round( $raw_price * ( 1 + ( $default_percent / 100 ) ), -2 );
        } else {
            $price = (int) round( $raw_price, -2 );
        }

        // بررسی اینکه قیمت حتماً بزرگتر از صفر باشد (قیمت 0 در اسنپ خطای فرم می‌دهد)
        if ( $price <= 0 ) {
            WSC_Logger::log( "Product ID {$row['product_id']} (SKU: {$sku}) has invalid price: {$price}. Skipping sync.", 'warning' );
            continue;
        }

        $products_data[] = array(
            'product_id' => (int) $row['product_id'],
            'parent_id'  => $parent_id,
            'sku'        => $sku,
            'snapp_ids'  => $snapp_ids,
            'price'      => $price,
            'stock'      => $stock,
            'is_fbs'     => $is_fbs,
        );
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
                        'product_id'    => $data['product_id'],
                        'parent_id'     => $data['parent_id'],
                        'sku'           => $data['sku'],
                        'snapp_id'      => $snapp_id,
                        'price_sent'    => $data['price'],
                        'stock_sent'    => $data['stock'],
                        'status'        => 'failed',
                        'error_message' => __( 'پاسخ API فاقد اطلاعات جزئی است.', 'woo-snappshop-connector' ),
                        'created_at'    => $sync_time,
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
            foreach ( $data['snapp_ids'] as $snapp_id ) {
                $resp = isset( $response_by_id[ $snapp_id ] ) ? $response_by_id[ $snapp_id ] : null;
                $is_success = $resp && isset( $resp['status'] ) && $resp['status'] === true;
                $error_msg = '';
                if ( ! $is_success ) {
                    $error_msg = isset( $resp['messages'] ) ? implode( ', ', $resp['messages'] ) : __( 'خطای نامشخص از API', 'woo-snappshop-connector' );
                }
                if ( $is_success ) {
                    $this->mapping_repo->update_snapp_price_stock( $snapp_id, $data['price'], $data['stock'] );
                }
                $details[] = array(
                    'product_id'    => $data['product_id'],
                    'parent_id'     => $data['parent_id'],
                    'sku'           => $data['sku'],
                    'snapp_id'      => $snapp_id,
                    'price_sent'    => $data['price'],
                    'stock_sent'    => $data['stock'],
                    'status'        => $is_success ? 'success' : 'failed',
                    'error_message' => $error_msg,
                    'created_at'    => $sync_time,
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
                'product_id'    => $item['product_id'],
                'parent_id'     => $item['parent_id'],
                'sku'           => $item['sku'],
                'snapp_id'      => $item['snapp_id'],
                'price_sent'    => $item['price_sent'],
                'stock_sent'    => $item['stock_sent'],
                'status'        => $item['status'],
                'attempt'       => $item['attempt'],
                'error_message' => $item['error_message'],
                'created_at'    => $sync_time,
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
                    'product_id'    => $data['product_id'],
                    'parent_id'     => $data['parent_id'],
                    'sku'           => $data['sku'],
                    'snapp_id'      => $snapp_id,
                    'price_sent'    => $data['price'],
                    'stock_sent'    => $data['stock'],
                    'status'        => 'failed',
                    'attempt'       => 1,
                    'error_message' => $error_message,
                    'created_at'    => $sync_time,
                ) );
            }
        }
    }
}
