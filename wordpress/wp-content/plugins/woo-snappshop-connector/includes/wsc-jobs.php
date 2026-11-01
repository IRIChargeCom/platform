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
        error_log( "[WSC-DEBUG-JOB] BEFORE sync_product() | product_id={$product_id} | attempt={$attempt} | mem={$mem2}MB" );

        $result = $plugin->get_sync_coordinator()->sync_product( $product_id );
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
 * Job دریافت لیست محصولات از API اسنپ شاپ (بدون Retry در اینجا، چون API Service خودش Retry دارد)
 */
function wsc_run_id_fetch_job( $page ) {
	error_log('[WSC-MEM] ' . __METHOD__ . ' | ' . round(memory_get_usage(true)/1024/1024,2) . ' MB | peak: ' . round(memory_get_peak_usage(true)/1024/1024,2) . ' MB');
    if ( ! class_exists( 'WooCommerce' ) ) {
        return;
    }

    $mem_start = memory_get_usage( true ) / 1024 / 1024;
    $plugin = WSC_Plugin::get_instance();
    $result = $plugin->get_api_service()->get_products_page( $page );
    $mem_api = memory_get_usage( true ) / 1024 / 1024;
    
    if ( is_wp_error( $result ) ) {
        WSC_Logger::error( "خطا در دریافت لیست محصولات (صفحه {$page}): " . $result->get_error_message() );
        return;
    }

    $products = isset( $result['data'] ) ? $result['data'] : array();
    
    if ( empty( $products ) ) {
        WSC_Logger::info( "پایان دریافت محصولات. آخرین صفحه: {$page}" );
        return;
    }

    $mapping_repo = new WSC_Mapping_Repository();
    
    foreach ( $products as $product ) {
        $snapp_id   = isset( $product['id'] )   ? trim( $product['id'] )   : '';
        $sku        = isset( $product['sku'] )   ? trim( $product['sku'] )  : '';
        $snapp_name = isset( $product['name'] ) ? trim( $product['name'] ) : ( isset( $product['title'] ) ? trim( $product['title'] ) : '' );

        if ( empty( $snapp_id ) ) {
            continue;
        }

        $snapp_price = isset( $product['price'] ) ? (int) $product['price'] : 0;
        if ( isset( $product['discount']['special_price'] ) && $product['discount']['special_price'] > 0 ) {
            $today = current_time( 'Y-m-d' );
            $start = isset( $product['discount']['start_at'] ) ? $product['discount']['start_at'] : '';
            $end = isset( $product['discount']['end_at'] ) ? $product['discount']['end_at'] : '';
            $is_active = true;
            if ( ! empty( $start ) && $today < $start ) {
                $is_active = false;
            }
            if ( ! empty( $end ) && $today > $end ) {
                $is_active = false;
            }
            if ( $is_active ) {
                $snapp_price = (int) $product['discount']['special_price'];
            }
        }
        $snapp_stock = isset( $product['stock'] ) ? (int) $product['stock'] : 0;

        // سناریو ۱: بدون SKU → ذخیره به عنوان یتیم
        if ( empty( $sku ) ) {
            $mapping_repo->update_or_replace_mapping( 0, '', $snapp_id, $snapp_name, $snapp_price, $snapp_stock );
            WSC_Logger::warning( "محصول بدون SKU در اسنپ: {$snapp_name} (Snapp ID: {$snapp_id})" );
            continue;
        }

        // سناریو ۲: SKU دارد → جستجو در ووکامرس
        $product_id = wc_get_product_id_by_sku( $sku );

        if ( ! $product_id ) {
            // سناریو ۳: SKU در ووکامرس پیدا نشد → ذخیره به عنوان یتیم
            $mapping_repo->update_or_replace_mapping( 0, $sku, $snapp_id, $snapp_name, $snapp_price, $snapp_stock );
            WSC_Logger::warning( "SKU ناموجود در ووکامرس: {$sku} / {$snapp_name} (Snapp ID: {$snapp_id})" );
            continue;
        }

        // سناریو ۴: تطابق کامل → ذخیره با product_id واقعی
        try {
            $mapping_repo->update_or_replace_mapping( $product_id, $sku, $snapp_id, $snapp_name, $snapp_price, $snapp_stock );
            WSC_Logger::info( "Mapped SKU {$sku} to Snapp ID {$snapp_id} (product ID: {$product_id})" );
        } catch ( Exception $e ) {
            WSC_Logger::error( "Mapping failed for SKU {$sku}: " . $e->getMessage() );
        }
    }

    $meta = isset( $result['meta']['pagination'] ) ? $result['meta']['pagination'] : array();
    if ( isset( $meta['current_page'] ) && isset( $meta['total_pages'] ) && $meta['current_page'] < $meta['total_pages'] ) {
        $next_page = $meta['current_page'] + 1;
        $plugin->get_queue_manager()->schedule_id_fetch_job( $next_page );
        WSC_Logger::info( "Queued next page: {$next_page}" );
    } else {
        WSC_Logger::info( "ID fetch job finished. All pages processed." );
    }
}
add_action( 'wsc_run_id_fetch_job', 'wsc_run_id_fetch_job', 10, 1 );