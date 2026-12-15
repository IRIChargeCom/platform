<?php
/**
 * اجرای Jobهای همگام‌سازی با Retry هوشمند (Exponential Backoff + Jitter)
 * 
 * @package WooCommerce SnappShop Connector
 * @since 2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * افزایش سرعت و ظرفیت پردازش Action Scheduler (مخصوصاً برای لوکال و دیتاست‌های بزرگ)
 */
add_filter( 'action_scheduler_queue_runner_time_limit', function( $time_limit ) {
    return 90; // افزایش زمان پردازش هر بچ به ۹۰ ثانیه (پیش‌فرض ۳۰)
} );

add_filter( 'action_scheduler_queue_runner_batch_size', function( $batch_size ) {
    return 100; // پردازش ۱۰۰ اکشن در هر درخواست (پیش‌فرض ۲۵)
} );

/**
 * Job همگام‌سازی یک محصول (با Retry خودکار، جیتر و جلوگیری از duplicate)

 *
 * @param int $product_id
 */
function wsc_run_single_product_sync_job( $product_id ) {
    $mem = round( memory_get_usage() / 1048576, 1 );
    $peak = round( memory_get_peak_usage() / 1048576, 1 );
    error_log( "[WSC-DEBUG-JOB] START | product_id={$product_id} | mem={$mem}MB | peak={$peak}MB" );

    $max_attempts = 3;

    // دریافت تعداد تلاش‌های قبلی از متادیتای محصول
    $attempt = (int) get_post_meta( $product_id, '_wsc_sync_attempt', true );

    // اگر حداکثر تلاش رسیده، خطای دائمی ثبت کن و برگرد
    if ( $attempt >= $max_attempts ) {
        error_log( "[WSC-DEBUG-JOB] MAX ATTEMPTS REACHED | product_id={$product_id} | attempts={$attempt}" );
        WSC_Logger::error( "Product #{$product_id} failed after {$max_attempts} attempts. Marking as permanent failure." );
        update_post_meta( $product_id, '_wsc_sync_status', 'failed_permanent' );
        delete_post_meta( $product_id, '_wsc_sync_attempt' );
        return;
    }

    // گرفتن نمونه coordinator و product_hooks
    $plugin = WSC_Plugin::get_instance();

    try {
        $mem2 = round( memory_get_usage() / 1048576, 1 );
        $sync_mode = function_exists( 'get_transient' ) ? get_transient( 'wsc_sync_mode_' . $product_id ) : '';
        if ( function_exists( 'delete_transient' ) ) {
            delete_transient( 'wsc_sync_mode_' . $product_id );
        }
        error_log( "[WSC-DEBUG-JOB] BEFORE sync_product() | product_id={$product_id} | mode={$sync_mode} | attempt={$attempt} | mem={$mem2}MB" );

        if ( $sync_mode === 'stock_only' ) {
            $result = $plugin->get_sync_coordinator()->sync_stock_only_bulk( array( $product_id ) );
        } else {
            $result = $plugin->get_sync_coordinator()->sync_product( $product_id );
        }
        $mem3 = round( memory_get_usage() / 1048576, 1 );
        error_log( "[WSC-DEBUG-JOB] AFTER sync_product() | product_id={$product_id} | mem={$mem3}MB" );

        // بررسی WP_Error یا شکست
        $is_error = is_wp_error( $result ) || ( is_array( $result ) && empty( $result['success'] ) );

        if ( $is_error ) {
            $attempt++;

            // استخراج پیام خطا
            $error_message = is_wp_error( $result )
                ? $result->get_error_message()
                : ( isset( $result['message'] ) ? $result['message'] : 'Unknown error' );

            // جلوگیری از ریتارای‌های بیهوده برای محصولات بدون SKU یا بدون نگاشت
            if ( 
                strpos( $error_message, 'هیچ محصول معتبری' ) !== false || 
                strpos( $error_message, 'هیچ Snapp ID معتبری' ) !== false || 
                strpos( $error_message, 'SKU یا Snapp ID ندارد' ) !== false 
            ) {
                error_log( "[WSC-DEBUG-JOB] Unmapped/invalid product #{$product_id} ({$error_message}). Skipping retries." );
                WSC_Logger::info( "Product #{$product_id} has no SKU or mapping. Skipping retries." );
                update_post_meta( $product_id, '_wsc_sync_status', 'skipped_no_mapping' );
                delete_post_meta( $product_id, '_wsc_sync_attempt' );
                return;
            }

            update_post_meta( $product_id, '_wsc_sync_attempt', $attempt );

            // محاسبه تأخیر پایه با Exponential Backoff: 60s, 120s, 240s
            $base_delay = 60 * pow( 2, $attempt - 1 );

            // اضافه کردن Jitter (10-30%) برای جلوگیری از thundering herd
            $jitter = mt_rand( 10, 30 ) / 100;
            $delay = min( 300, round( $base_delay + ( $base_delay * $jitter ) ) );

            $mem4 = round( memory_get_usage() / 1048576, 1 );
            error_log( "[WSC-DEBUG-JOB] FAILED - rescheduling | product_id={$product_id} | attempt={$attempt}/{$max_attempts} | delay={$delay}s | error={$error_message} | mem={$mem4}MB" );

            WSC_Logger::warning(
                sprintf(
                    'Attempt %d of %d for product #%d failed: %s. Retrying in %d seconds (base %d + jitter).',
                    $attempt,
                    $max_attempts,
                    $product_id,
                    $error_message,
                    $delay,
                    $base_delay
                )
            );

            // زمان‌بندی مجدد
            $queue_manager = new WSC_Queue_Manager();
            $queue_manager->schedule_single_sync( $product_id, $delay );

        } else {
            // موفقیت
            delete_post_meta( $product_id, '_wsc_sync_attempt' );
            update_post_meta( $product_id, '_wsc_sync_status', 'success' );

            $success_message = isset( $result['message'] ) ? $result['message'] : '';
            $mem_ok = round( memory_get_usage() / 1048576, 1 );
            error_log( "[WSC-DEBUG-JOB] SUCCESS | product_id={$product_id} | mem={$mem_ok}MB | msg={$success_message}" );

            WSC_Logger::info( "Product #{$product_id} synced successfully. {$success_message}" );
        }

    } finally {
        // 🔓 پاک کردن قفل wsc_sync_lock_
        if ( isset( $plugin->product_hooks ) ) {
            $plugin->product_hooks->unlock( $product_id );
        }

        $mem5 = round( memory_get_usage() / 1048576, 1 );
        $peak5 = round( memory_get_peak_usage() / 1048576, 1 );
        error_log( "[WSC-DEBUG-JOB] END (finally) | product_id={$product_id} | mem={$mem5}MB | peak={$peak5}MB" );
    }
}
add_action( 'wsc_run_single_product_sync_job', 'wsc_run_single_product_sync_job', 10, 1 );


/**
 * Job دریافت لیست محصولات از API اسنپ شاپ (با پشتیبانی از چند پنل)
 */
function wsc_run_id_fetch_job( $page = 1, $vendor_account_id = null ) {
	error_log('[WSC-MEM] ' . __METHOD__ . ' | ' . round(memory_get_usage(true)/1024/1024,2) . ' MB | peak: ' . round(memory_get_peak_usage(true)/1024/1024,2) . ' MB');
    if ( ! class_exists( 'WooCommerce' ) ) {
        return;
    }

    if ( $vendor_account_id === null && class_exists( 'WSC_Vendor_Repository' ) ) {
        $v_repo            = new WSC_Vendor_Repository();
        $vendor_account_id = $v_repo->get_default_vendor_id();
    }
    $vendor_id = $vendor_account_id ? max( 1, (int) $vendor_account_id ) : 1;

    $plugin = WSC_Plugin::get_instance();
    $result = $plugin->get_api_service( $vendor_id )->get_products_page( $page, WSC_API_Service::MAX_RETRIES, 50 );
    
    if ( is_wp_error( $result ) ) {
        WSC_Logger::error( "خطا در دریافت لیست محصولات [vendor={$vendor_id}] (صفحه {$page}): " . $result->get_error_message() );
        WSC_Queue_Manager::update_fetch_progress( $vendor_id, array(
            'status'        => 'error',
            'updated_at'    => current_time( 'mysql' ),
            'error_message' => $result->get_error_message(),
        ) );
        return;
    }

    $products = isset( $result['data'] ) ? $result['data'] : array();
    
    if ( empty( $products ) ) {
        WSC_Logger::info( "پایان دریافت محصولات [vendor={$vendor_id}]. آخرین صفحه: {$page}" );
        WSC_Queue_Manager::update_fetch_progress( $vendor_id, array(
            'status'      => 'completed',
            'percent'     => 100,
            'updated_at'  => current_time( 'mysql' ),
            'finished_at' => current_time( 'mysql' ),
        ) );
        return;
    }

    $mapping_repo   = new WSC_Mapping_Repository();
    $page_processed = 0;
    $page_mapped    = 0;
    $page_orphaned  = 0;
    $vpi_sync_batch = array();
    $snapshot_batch = array();
    $fetched_at     = current_time( 'mysql' );
    
    foreach ( $products as $product ) {
        try {
            $ingested = $mapping_repo->ingest_api_product_item( (array) $product, true, $vendor_id );
            if ( ! $ingested ) {
                continue;
            }
            $page_processed++;
            $raw_vpi = isset( $product['vendor_product_info_id'] ) ? trim( (string) $product['vendor_product_info_id'] ) : '';
            if ( $raw_vpi !== '' && ! empty( $ingested['sku'] ) && strpos( $ingested['sku'], '__no_sku__' ) !== 0 ) {
                $is_active = ! array_key_exists( 'active', $product ) || ! empty( $product['active'] );
                $vpi_sync_batch[] = array(
                    'vendor_id'                  => $vendor_id,
                    'vendor_product_info_id'     => $raw_vpi,
                    'snapp_inventory_product_id' => $ingested['snapp_id'],
                    'local_sku'                  => $ingested['sku'],
                    'last_api_stock'             => $ingested['stock'],
                    'last_api_warehouse_stock'   => $ingested['warehouse_stock'] ?? 0,
                    'is_active'                  => $is_active,
                );
                $snapshot_batch[] = array(
                    'vendor_id'                  => $vendor_id,
                    'vendor_product_info_id'     => $raw_vpi,
                    'snapp_inventory_product_id' => $ingested['snapp_id'],
                    'local_sku'                  => $ingested['sku'],
                    'warehouse_stock'            => (int) ( $ingested['warehouse_stock'] ?? 0 ),
                    'remote_stock'               => (int) ( $ingested['stock'] ?? 0 ),
                    'is_active'                  => $is_active,
                    'fetched_at'                 => $fetched_at,
                );
            }
            if ( empty( $ingested['sku'] ) ) {
                $page_orphaned++;
                WSC_Logger::warning( "محصول بدون SKU در اسنپ [vendor={$vendor_id}]: {$ingested['snapp_name']} (Snapp ID: {$ingested['snapp_id']})" );
            } elseif ( empty( $ingested['wc_product_id'] ) ) {
                $page_orphaned++;
                WSC_Logger::warning( "SKU ناموجود در ووکامرس [vendor={$vendor_id}]: {$ingested['sku']} / {$ingested['snapp_name']} (Snapp ID: {$ingested['snapp_id']})" );
            } else {
                $page_mapped++;
                WSC_Logger::info( "Mapped SKU {$ingested['sku']} [vendor={$vendor_id}] to Snapp ID {$ingested['snapp_id']} (product ID: {$ingested['wc_product_id']})" );
            }
        } catch ( Exception $e ) {
            $err_sku = isset( $product['sku'] ) ? trim( (string) $product['sku'] ) : '';
            WSC_Logger::error( "Mapping failed for SKU {$err_sku} [vendor={$vendor_id}]: " . $e->getMessage() );
        }
    }

    $meta         = isset( $result['meta']['pagination'] ) ? $result['meta']['pagination'] : array();

    if ( ! empty( $vpi_sync_batch ) && class_exists( 'WSC_Settings' ) && WSC_Settings::is_central_oms_enabled() && class_exists( 'WSC_OMS_Client' ) ) {
        $oms = new WSC_OMS_Client();
        $oms->sync_vpi_map( $vpi_sync_batch );
        $snap_res = $oms->ingest_fbs_snapshots( $snapshot_batch );
        if ( ! is_wp_error( $snap_res ) && ! empty( $snap_res['stock_push_triggered_count'] ) ) {
            $oms->dispatch_snapp_push_queue( 50, true, $vendor_id );
        }
    }
    $cur_page     = isset( $meta['current_page'] ) ? (int) $meta['current_page'] : (int) $page;
    $tot_pages    = isset( $meta['total_pages'] ) ? max( 1, (int) $meta['total_pages'] ) : (int) $page;
    $tot_products = isset( $meta['total'] ) ? (int) $meta['total'] : 0;
    $prev_prog    = WSC_Queue_Manager::get_fetch_progress( $vendor_id );
    $acc_proc     = (int) $prev_prog['processed_items'] + $page_processed;
    $acc_mapped   = (int) $prev_prog['mapped_items'] + $page_mapped;
    $acc_orph     = (int) $prev_prog['orphaned_items'] + $page_orphaned;
    $has_more     = ( isset( $meta['current_page'] ) && isset( $meta['total_pages'] ) && $cur_page < $tot_pages );
    $pct          = $has_more ? min( 99, (int) round( ( $cur_page / $tot_pages ) * 100 ) ) : 100;

    WSC_Queue_Manager::update_fetch_progress( $vendor_id, array(
        'status'          => $has_more ? 'running' : 'completed',
        'updated_at'      => current_time( 'mysql' ),
        'finished_at'     => $has_more ? '' : current_time( 'mysql' ),
        'current_page'    => $cur_page,
        'total_pages'     => $tot_pages,
        'total_products'  => $tot_products,
        'processed_items' => $acc_proc,
        'mapped_items'    => $acc_mapped,
        'orphaned_items'  => $acc_orph,
        'percent'         => $pct,
        'error_message'   => '',
    ) );

    if ( $has_more ) {
        $next_page = $cur_page + 1;
        $plugin->get_queue_manager()->schedule_id_fetch_job( $next_page, $vendor_id );
        WSC_Logger::info( "Queued next page [vendor={$vendor_id}]: {$next_page}" );
    } else {
        WSC_Logger::info( "ID fetch job finished [vendor={$vendor_id}]. All pages processed." );
    }
}
add_action( 'wsc_run_id_fetch_job', 'wsc_run_id_fetch_job', 10, 2 );