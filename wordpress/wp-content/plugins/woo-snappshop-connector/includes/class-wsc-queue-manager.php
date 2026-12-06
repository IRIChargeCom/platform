<?php
/**
 * فایل: class-wsc-queue-manager.php
 * مسیر: woo-snappshop-connector/includes/class-wsc-queue-manager.php
 * 
 * مدیریت صف Action Scheduler
 * 
 * @package WooCommerce SnappShop Connector
 * @since 2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_Queue_Manager {

    /**
     * زمان‌بندی همگام‌سازی یک محصول با تأخیر بر حسب ثانیه (برای Retry)
     *
     * @param int $product_id
     * @param int $delay_seconds تأخیر از لحظه حال (ثانیه)
     * @return bool
     */
    public function schedule_single_sync( $product_id, $delay_seconds ) {
        if ( ! function_exists( 'as_schedule_single_action' ) ) {
            WSC_Logger::error( 'Action Scheduler not available for schedule_single_sync' );
            return false;
        }

        // تبدیل ثانیه به timestamp مطلق
        $timestamp = time() + absint( $delay_seconds );
        $hook = 'wsc_run_single_product_sync_job';
        $args = array( 'product_id' => $product_id );

        // جلوگیری از duplicate job برای همان محصول در آینده (اختیاری)
        if ( $this->is_job_scheduled( $hook, $args, 'wsc-realtime-sync' ) ) {
            WSC_Logger::info( "Job for product #{$product_id} already scheduled, skip duplicate." );
            return true;
        }

        try {
            as_schedule_single_action( $timestamp, $hook, $args, 'wsc-realtime-sync' );
            WSC_Logger::info( "Scheduled retry for product #{$product_id} at " . date( 'Y-m-d H:i:s', $timestamp ) );
            return true;
        } catch ( Exception $e ) {
            WSC_Logger::error( "Schedule single sync failed: " . $e->getMessage() );
            return false;
        }
    }

    /**
     * زمان‌بندی همگام‌سازی معمولی (با اولویت realtime/batch)
     */
    public function schedule_product_sync( $product_id, $priority = 'batch' ) {
		$mem = round( memory_get_usage() / 1048576, 1 );

        // ... (بدون تغییر، قبلاً اصلاح شده)
        if ( ! function_exists( 'as_enqueue_async_action' ) ) {
            WSC_Logger::error( 'Action Scheduler is not available.' );
            return false;
        }

        $hook = 'wsc_run_single_product_sync_job';
        $args = array( 'product_id' => $product_id );

        if ( $this->is_job_scheduled_for_product( $product_id ) ) {
		    error_log( "[WSC-DEBUG-QUEUE] DUPLICATE job blocked | product_id={$product_id} | mem={$mem}MB" );
            return true;
        }
            error_log( "[WSC-DEBUG-QUEUE] Job ENQUEUED | product_id={$product_id} | priority={$priority} | mem={$mem}MB" );
        try {
            if ( $priority === 'realtime' ) {
                as_enqueue_async_action( $hook, $args, 'wsc-realtime-sync' );
				        error_log( "[WSC-DEBUG-QUEUE] ENQUEUED async (realtime) | product_id={$product_id} | mem={$mem}MB" );
            } else {
                as_schedule_single_action( time() + 60, $hook, $args, 'wsc-batch-sync' );
				        error_log( "[WSC-DEBUG-QUEUE] ENQUEUED delayed (batch) | product_id={$product_id} | mem={$mem}MB" );

            }
            return true;
        } catch ( Exception $e ) {
            WSC_Logger::error( "Schedule product sync error: " . $e->getMessage() );
            return false;
        }
    }

    /**
     * زمان‌بندی دریافت محصولات از API (برای یک پنل مشخص یا همه پنل‌های فعال)
     */
    public function schedule_id_fetch_job( $page = 1, $vendor_account_id = null ) {
        if ( ! function_exists( 'as_enqueue_async_action' ) ) {
            WSC_Logger::error( 'Action Scheduler is not available.' );
            return false;
        }

        if ( $vendor_account_id === null && (int) $page === 1 && class_exists( 'WSC_Vendor_Repository' ) ) {
            $v_repo  = new WSC_Vendor_Repository();
            $vendors = $v_repo->get_all( true );
            if ( ! empty( $vendors ) ) {
                if ( count( $vendors ) > 1 && class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'multi_vendor' ) ) {
                    $vendors = array( $vendors[0] );
                }
                $ok = true;
                foreach ( $vendors as $v ) {
                    $ok = $this->schedule_id_fetch_job( 1, (int) $v['id'] ) && $ok;
                }
                return $ok;
            }
        }

        $hook = 'wsc_run_id_fetch_job';
        $args = $vendor_account_id !== null
            ? array( 'page' => (int) $page, 'vendor_account_id' => (int) $vendor_account_id )
            : array( 'page' => (int) $page );

        if ( (int) $page === 1 && $this->is_job_scheduled( $hook, $args, 'wsc-api-fetch' ) ) {
            return true;
        }

        try {
            as_enqueue_async_action( $hook, $args, 'wsc-api-fetch' );
            if ( (int) $page === 1 ) {
                $v_id = $vendor_account_id !== null ? max( 1, (int) $vendor_account_id ) : 1;
                self::update_fetch_progress( $v_id, array(
                    'status'          => 'queued',
                    'started_at'      => current_time( 'mysql' ),
                    'updated_at'      => current_time( 'mysql' ),
                    'finished_at'     => '',
                    'current_page'    => 0,
                    'total_pages'     => 0,
                    'total_products'  => 0,
                    'processed_items' => 0,
                    'mapped_items'    => 0,
                    'orphaned_items'  => 0,
                    'percent'         => 0,
                    'error_message'   => '',
                ), true );
            }
            return true;
        } catch ( Exception $e ) {
            WSC_Logger::error( "Schedule id fetch job error: " . $e->getMessage() );
            return false;
        }
    }

    /**
     * دریافت وضعیت پیشرفت جاب دریافت محصولات یک پنل
     */
    public static function get_fetch_progress( $vendor_account_id ) {
        $vid  = max( 1, (int) $vendor_account_id );
        $data = get_option( 'wsc_fetch_progress_' . $vid, array() );
        $def  = array(
            'vendor_account_id' => $vid,
            'status'            => 'idle',
            'started_at'        => '',
            'updated_at'        => '',
            'finished_at'       => '',
            'current_page'      => 0,
            'total_pages'       => 0,
            'total_products'    => 0,
            'processed_items'   => 0,
            'mapped_items'      => 0,
            'orphaned_items'    => 0,
            'percent'           => 0,
            'error_message'     => '',
        );
        return is_array( $data ) ? array_merge( $def, $data ) : $def;
    }

    /**
     * ذخیره/بروزرسانی وضعیت پیشرفت جاب دریافت محصولات یک پنل
     */
    public static function update_fetch_progress( $vendor_account_id, array $patch, $reset = false ) {
        $vid  = max( 1, (int) $vendor_account_id );
        $curr = $reset ? array( 'vendor_account_id' => $vid ) : self::get_fetch_progress( $vid );
        $next = array_merge( $curr, $patch );
        $next['vendor_account_id'] = $vid;
        update_option( 'wsc_fetch_progress_' . $vid, $next, false );
        return $next;
    }

    private function is_job_scheduled( $hook, $args, $group = '' ) {
        if ( function_exists( 'as_has_scheduled_action' ) ) {
            return as_has_scheduled_action( $hook, $args, $group );
        }
        
        $params = array(
            'hook'   => $hook,
            'args'   => $args,
            'status' => array( 'pending', 'in-progress' ),
        );
        if ( ! empty( $group ) ) {
            $params['group'] = $group;
        }
        $jobs = as_get_scheduled_actions( $params );
        return ! empty( $jobs );
    }

    private function is_job_scheduled_for_product( $product_id ) {
        $groups = array( 'wsc-realtime-sync', 'wsc-batch-sync' );
        foreach ( $groups as $group ) {
            if ( function_exists( 'as_has_scheduled_action' ) ) {
                if ( as_has_scheduled_action( 'wsc_run_single_product_sync_job', array( 'product_id' => $product_id ), $group ) ) {
                    return true;
                }
            } else {
                $params = array(
                    'hook'   => 'wsc_run_single_product_sync_job',
                    'args'   => array( 'product_id' => $product_id ),
                    'status' => array( 'pending', 'in-progress' ),
                    'group'  => $group,
                );
                $jobs = as_get_scheduled_actions( $params );
                if ( ! empty( $jobs ) ) {
                    return true;
                }
            }
        }
        return false;
    }
}