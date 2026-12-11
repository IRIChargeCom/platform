<?php
/**
 * فایل: includes/class-wsc-buybox-repricer.php
 * موتور کاهش قیمت خودکار پله‌ای بای باکس با رعایت کف سود ایمن، قفل ایمنی و زمان‌بندی کرون
 *
 * @package WooCommerce SnappShop Connector
 * @since 2.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_BuyBox_Repricer {

    const HOOK_NAME       = 'wsc_auto_buybox_reprice_cron';
    const LOCK_TRANSIENT  = 'wsc_buybox_repricer_running';
    const REPORT_OPTION   = 'wsc_last_reprice_report';
    const SCAN_PAGE_OPT   = 'wsc_bb_cron_next_page';

    public function __construct() {
        add_action( 'init', array( $this, 'schedule_events_if_needed' ) );
        add_action( self::HOOK_NAME, array( $this, 'run_cron' ) );
        add_filter( 'cron_schedules', array( $this, 'add_cron_intervals' ) );
        add_action( 'update_option_wsc_settings', array( $this, 'sync_cron_schedule' ), 10, 0 );
    }

    /**
     * ثبت بازه‌های زمانی کرون در صورت نبود
     */
    public function add_cron_intervals( $schedules ) {
        $defs = array(
            'every_thirty_minutes' => array( 'interval' => 1800,  'display' => __( 'هر ۳۰ دقیقه', 'woo-snappshop-connector' ) ),
            'every_hour'           => array( 'interval' => 3600,  'display' => __( 'هر ۱ ساعت', 'woo-snappshop-connector' ) ),
            'every_two_hours'      => array( 'interval' => 7200,  'display' => __( 'هر ۲ ساعت', 'woo-snappshop-connector' ) ),
            'every_six_hours'      => array( 'interval' => 21600, 'display' => __( 'هر ۶ ساعت', 'woo-snappshop-connector' ) ),
        );
        foreach ( $defs as $key => $val ) {
            if ( ! isset( $schedules[ $key ] ) ) {
                $schedules[ $key ] = $val;
            }
        }
        return $schedules;
    }

    /**
     * زمان‌بندی یا حذف رویداد کرون بر اساس کلید فعال‌سازی
     */
    public function schedule_events_if_needed() {
        if ( wp_doing_ajax() || wp_doing_cron() ) {
            return;
        }
        $this->sync_cron_schedule();
    }

    /**
     * همگام‌سازی فوری زمان‌بندی کرون پس از تغییر تنظیمات یا تاگل ادمین
     */
    public function sync_cron_schedule() {
        if ( class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'auto_reprice' ) ) {
            wp_clear_scheduled_hook( self::HOOK_NAME );
            return;
        }

        $any_enabled = false;
        $interval    = (string) WSC_Settings::get( 'auto_reprice_interval', 'every_hour' );
        $order_ranks = array( 'every_thirty_minutes' => 1, 'every_hour' => 2, 'every_two_hours' => 3, 'every_six_hours' => 4 );

        if ( class_exists( 'WSC_Vendor_Repository' ) ) {
            $v_repo  = new WSC_Vendor_Repository();
            $vendors = $v_repo->get_all( true );
            if ( ! empty( $vendors ) ) {
                $best_rank = 99;
                foreach ( $vendors as $v ) {
                    if ( ! empty( $v['enable_auto_reprice'] ) ) {
                        $any_enabled = true;
                        $iv = isset( $v['auto_reprice_interval'] ) ? (string) $v['auto_reprice_interval'] : 'every_hour';
                        $rk = isset( $order_ranks[ $iv ] ) ? $order_ranks[ $iv ] : 2;
                        if ( $rk < $best_rank ) {
                            $best_rank = $rk;
                            $interval  = $iv;
                        }
                    }
                }
            } else {
                $any_enabled = (bool) WSC_Settings::get( 'enable_auto_reprice', 0 );
            }
        } else {
            $any_enabled = (bool) WSC_Settings::get( 'enable_auto_reprice', 0 );
        }

        $next = wp_next_scheduled( self::HOOK_NAME );
        if ( ! $any_enabled ) {
            if ( $next ) {
                wp_clear_scheduled_hook( self::HOOK_NAME );
            }
            return;
        }

        if ( $next ) {
            $event = function_exists( 'wp_get_scheduled_event' ) ? wp_get_scheduled_event( self::HOOK_NAME ) : null;
            if ( $event && isset( $event->schedule ) && $event->schedule !== $interval ) {
                wp_clear_scheduled_hook( self::HOOK_NAME );
                $next = false;
            }
        }

        if ( ! $next ) {
            wp_schedule_event( time() + 180, $interval, self::HOOK_NAME );
        }
    }

    /**
     * اجرای خودکار توسط کرون‌جاب وردپرس (برای تمام پنل‌های فعال دارای رپرایس روشن)
     */
    public function run_cron() {
        if ( ! class_exists( 'WooCommerce' ) ) {
            return;
        }
        if ( class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'auto_reprice' ) ) {
            return;
        }

        if ( get_transient( self::LOCK_TRANSIENT ) ) {
            WSC_Logger::info( 'WSC BuyBox Repricer: Previous run still active, skipping cycle.' );
            return;
        }
        set_transient( self::LOCK_TRANSIENT, true, 600 );

        try {
            $vendors = array();
            if ( class_exists( 'WSC_Vendor_Repository' ) ) {
                $v_repo  = new WSC_Vendor_Repository();
                $vendors = $v_repo->get_all( true );
                if ( count( $vendors ) > 1 && class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'multi_vendor' ) ) {
                    $vendors = array( $vendors[0] );
                }
            }

            if ( ! empty( $vendors ) ) {
                foreach ( $vendors as $v ) {
                    if ( empty( $v['enable_auto_reprice'] ) ) {
                        continue;
                    }
                    $vid     = (int) $v['id'];
                    $dry_run = ( ( $v['auto_reprice_mode'] ?? 'dry_run' ) !== 'live' );
                    $this->scan_catalog_chunk( 8, $vid );
                    $this->execute_reprice_cycle( array(
                        'vendor_account_id' => $vid,
                        'dry_run'           => $dry_run,
                        'verify_live'       => true,
                    ) );
                }
            } else {
                $enabled = (bool) WSC_Settings::get( 'enable_auto_reprice', 0 );
                if ( $enabled ) {
                    $this->scan_catalog_chunk( 8 );
                    $mode = WSC_Settings::get( 'auto_reprice_mode', 'dry_run' );
                    $this->execute_reprice_cycle( array(
                        'dry_run'     => ( $mode !== 'live' ),
                        'verify_live' => true,
                    ) );
                }
            }
        } catch ( Exception $e ) {
            WSC_Logger::error( 'WSC BuyBox Repricer Cron Exception: ' . $e->getMessage() );
        }

        delete_transient( self::LOCK_TRANSIENT );
    }

    /**
     * اسکن چرخشی بخشی از کاتالوگ (۵۰تایی) برای تازه نگه داشتن داده‌های بای باکس
     *
     * @param int      $max_pages
     * @param int|null $vendor_account_id
     * @return int تعداد محصولات بروزرسانی‌شده
     */
    public function scan_catalog_chunk( $max_pages = 8, $vendor_account_id = null ) {
        $plugin       = WSC_Plugin::get_instance();
        $v_repo       = class_exists( 'WSC_Vendor_Repository' ) ? new WSC_Vendor_Repository() : null;
        $vid          = $vendor_account_id ? (int) $vendor_account_id : ( $v_repo ? $v_repo->get_default_vendor_id() : 1 );
        $api_service  = $plugin->get_api_service( $vid );
        $mapping_repo = new WSC_Mapping_Repository();
        $v_row        = $v_repo ? $v_repo->get_by_id( $vid ) : null;
        $page         = $v_row ? max( 1, (int) $v_row['bb_cron_next_page'] ) : max( 1, (int) get_option( self::SCAN_PAGE_OPT, 1 ) );
        $updated      = 0;

        for ( $i = 0; $i < $max_pages; $i++ ) {
            $res = $api_service->get_products_page( $page, 1, 50 );
            if ( is_wp_error( $res ) ) {
                WSC_Logger::warning( "WSC Repricer Scan [vendor={$vid}] page {$page} failed: " . $res->get_error_message() );
                break;
            }

            $products = isset( $res['data'] ) && is_array( $res['data'] ) ? $res['data'] : array();
            foreach ( $products as $product ) {
                if ( $mapping_repo->ingest_api_product_item( (array) $product, true, $vid ) ) {
                    $updated++;
                }
            }

            $pagination  = isset( $res['meta']['pagination'] ) && is_array( $res['meta']['pagination'] ) ? $res['meta']['pagination'] : array();
            $total_pages = isset( $pagination['total_pages'] ) ? max( 1, (int) $pagination['total_pages'] ) : $page;
            $page        = ( $page >= $total_pages ) ? 1 : ( $page + 1 );
        }

        if ( $v_repo ) {
            $v_repo->update_runtime_state( $vid, array( 'bb_cron_next_page' => $page ) );
        } else {
            update_option( self::SCAN_PAGE_OPT, $page );
        }
        return $updated;
    }

    /**
     * دریافت پارامترهای سیاستی رپرایس خودکار برای یک پنل یا پیش‌فرض
     *
     * @param int|null $vendor_account_id
     * @return array
     */
    public static function get_policy_config( $vendor_account_id = null ) {
        $v_row = null;
        if ( class_exists( 'WSC_Vendor_Repository' ) ) {
            $v_repo = new WSC_Vendor_Repository();
            $v_row  = $vendor_account_id ? $v_repo->get_by_id( $vendor_account_id ) : $v_repo->get_primary();
        }

        if ( $v_row ) {
            return array(
                'vendor_account_id'          => (int) $v_row['id'],
                'enabled'                    => ! empty( $v_row['enable_auto_reprice'] ),
                'mode'                       => ( $v_row['auto_reprice_mode'] ?? 'dry_run' ) === 'live' ? 'live' : 'dry_run',
                'undercut_step'              => max( 100, (int) $v_row['buybox_undercut_step'] ),
                'cooldown_minutes'           => max( 5, (int) $v_row['reprice_cooldown_minutes'] ),
                'max_step_percent'           => max( 0.0, min( 50.0, (float) $v_row['reprice_max_step_percent'] ) ),
                'max_total_discount_percent' => max( 1.0, min( 80.0, (float) $v_row['reprice_max_total_discount_percent'] ) ),
                'discount_days'              => max( 1, min( 60, (int) $v_row['reprice_discount_days'] ) ),
                'batch_limit'                => max( 1, min( 50, (int) $v_row['reprice_batch_limit'] ) ),
                'anti_self_compete'          => ! empty( $v_row['anti_self_compete'] ),
                'now_ts'                     => (int) current_time( 'timestamp' ),
            );
        }

        return array(
            'vendor_account_id'          => 1,
            'enabled'                    => (bool) WSC_Settings::get( 'enable_auto_reprice', 0 ),
            'mode'                       => WSC_Settings::get( 'auto_reprice_mode', 'dry_run' ) === 'live' ? 'live' : 'dry_run',
            'undercut_step'              => max( 100, (int) WSC_Settings::get( 'buybox_undercut_step', 1000 ) ),
            'cooldown_minutes'           => max( 5, (int) WSC_Settings::get( 'reprice_cooldown_minutes', 30 ) ),
            'max_step_percent'           => max( 0.0, min( 50.0, (float) WSC_Settings::get( 'reprice_max_step_percent', 5 ) ) ),
            'max_total_discount_percent' => max( 1.0, min( 80.0, (float) WSC_Settings::get( 'reprice_max_total_discount_percent', 20 ) ) ),
            'discount_days'              => max( 1, min( 60, (int) WSC_Settings::get( 'reprice_discount_days', 7 ) ) ),
            'batch_limit'                => max( 1, min( 50, (int) WSC_Settings::get( 'reprice_batch_limit', 20 ) ) ),
            'anti_self_compete'          => true,
            'now_ts'                     => (int) current_time( 'timestamp' ),
        );
    }

    /**
     * ارزیابی یک متغیر برای تصمیم‌گیری کاهش قیمت پله‌ای ایمن
     *
     * @param array $item   آیتم فرمت‌شده از get_buybox_monitor_data
     * @param array $policy تنظیمات سیاست رپرایس
     * @return array ['action' => 'reprice'|'skip', 'reason' => string, 'reason_label' => string, ...]
     */
    public static function evaluate_item_decision( array $item, array $policy ) {
        $sid              = (string) ( $item['snapp_id'] ?? '' );
        $sku              = (string) ( $item['sku'] ?? '' );
        $current_eff      = (int) ( $item['effective_snapp_price'] ?? 0 );
        $expected_base    = (int) ( $item['expected_base_price'] ?? 0 );
        $buy_box          = (int) ( $item['buy_box_price'] ?? 0 );
        $min_safe_profit  = (int) ( $item['min_safe_price'] ?? 0 );
        $purchase_price   = (int) ( $item['purchase_price'] ?? 0 );
        $effective_cost   = (int) ( $item['effective_cost'] ?? 0 );
        $bb_status        = (string) ( $item['bb_status'] ?? 'no_buybox' );
        $now_ts           = isset( $policy['now_ts'] ) ? (int) $policy['now_ts'] : time();

        $skip = function( $code, $label ) use ( $sid, $sku, $current_eff, $buy_box, $min_safe_profit ) {
            return array(
                'action'        => 'skip',
                'snapp_id'      => $sid,
                'sku'           => $sku,
                'reason'        => $code,
                'reason_label'  => $label,
                'current_price' => $current_eff,
                'buy_box_price' => $buy_box,
                'min_safe_price'=> $min_safe_profit,
                'stepped_price' => 0,
                'desired_target'=> 0,
                'profit_after'  => null,
            );
        };

        if ( ! empty( $item['auto_reprice_locked'] ) ) {
            return $skip( 'locked_by_user', __( 'قفل‌شده توسط مدیر', 'woo-snappshop-connector' ) );
        }
        if ( isset( $item['snapp_active'] ) && ! $item['snapp_active'] ) {
            return $skip( 'inactive_on_snapp', __( 'غیرفعال در اسنپ', 'woo-snappshop-connector' ) );
        }
        if ( (int) ( $item['wc_stock'] ?? 0 ) <= 0 && (int) ( $item['snapp_stock'] ?? 0 ) <= 0 ) {
            return $skip( 'out_of_stock', __( 'ناموجود', 'woo-snappshop-connector' ) );
        }
        if ( $purchase_price <= 0 || $min_safe_profit <= 0 ) {
            return $skip( 'no_purchase_cost', __( 'بهای خرید در دافیر ثبت نشده (قفل ایمنی)', 'woo-snappshop-connector' ) );
        }
        if ( ! empty( $item['last_reprice_at'] ) ) {
            $last_ts = strtotime( (string) $item['last_reprice_at'] );
            if ( $last_ts && ( $now_ts - $last_ts ) < ( (int) $policy['cooldown_minutes'] * 60 ) ) {
                return $skip( 'cooldown_active', __( 'در زمان انتظار بروزرسانی کش اسنپ', 'woo-snappshop-connector' ) );
            }
        }
        if ( $buy_box <= 0 ) {
            return $skip( 'no_buybox_data', __( 'بدون قیمت بای باکس', 'woo-snappshop-connector' ) );
        }
        if ( $bb_status === 'winner' ) {
            return $skip( 'already_winner', __( 'هم‌اکنون برنده بای باکس است', 'woo-snappshop-connector' ) );
        }
        if ( $bb_status !== 'losing_clear' ) {
            return $skip( 'not_losing', __( 'کاملاً بازنده نیست (هم‌قیمت یا برنده)', 'woo-snappshop-connector' ) );
        }
        if ( $expected_base <= 0 || $current_eff <= 0 ) {
            return $skip( 'invalid_price', __( 'قیمت پایه یا اسنپ نامعتبر است', 'woo-snappshop-connector' ) );
        }

        $undercut_step  = max( 100, (int) $policy['undercut_step'] );
        $desired_target = max( 1000, $buy_box - $undercut_step );

        $max_disc_pct   = max( 1.0, (float) $policy['max_total_discount_percent'] );
        $floor_cap_pct  = (int) ( ceil( ( $expected_base * ( 1.0 - ( $max_disc_pct / 100.0 ) ) ) / 100.0 ) * 100 );
        $hard_floor     = max( $min_safe_profit, $floor_cap_pct );

        if ( $desired_target < $min_safe_profit ) {
            return $skip( 'below_profit_floor', __( 'هدف رقیب زیر کف سود مجاز است', 'woo-snappshop-connector' ) );
        }
        if ( $desired_target < $floor_cap_pct ) {
            return $skip( 'exceeds_max_discount_cap', __( 'هدف رقیب بیش از سقف تخفیف مجاز است', 'woo-snappshop-connector' ) );
        }
        if ( $current_eff <= $desired_target ) {
            return $skip( 'already_below_target', __( 'قیمت فعلی هم‌اکنون پایین‌تر از هدف است', 'woo-snappshop-connector' ) );
        }

        $max_step_pct = max( 0.0, (float) $policy['max_step_percent'] );
        if ( $max_step_pct > 0 ) {
            $max_drop       = (int) ( floor( ( $current_eff * ( $max_step_pct / 100.0 ) ) / 100.0 ) * 100 );
            $step_floor     = max( $hard_floor, $current_eff - max( 1000, $max_drop ) );
            $stepped_price  = max( $desired_target, $step_floor );
        } else {
            $stepped_price = $desired_target;
        }

        $stepped_price = (int) ( floor( $stepped_price / 100 ) * 100 );
        if ( $stepped_price < $hard_floor ) {
            $stepped_price = $hard_floor;
        }

        if ( $stepped_price >= $current_eff ) {
            return $skip( 'no_reduction_possible', __( 'کاهش بیشتر زیر کف مجاز نمی‌شود', 'woo-snappshop-connector' ) );
        }
        if ( $stepped_price >= $expected_base ) {
            return $skip( 'wc_base_already_lower', __( 'قیمت پایه ووکامرس از هدف پایین‌تر است (نیاز به سینک پایه)', 'woo-snappshop-connector' ) );
        }

        $ref_price = (int) ( $item['reference_price'] ?? 0 );
        if ( ! empty( $item['is_blacklist'] ) && $ref_price > 0 && $stepped_price > $ref_price ) {
            return $skip( 'above_reference_ceiling', __( 'قیمت پله همچنان بالاتر از سقف مرجع اسنپ است', 'woo-snappshop-connector' ) );
        }

        $profit_after = $effective_cost > 0
            ? ( WSC_Mapping_Repository::calculate_net_after_snapp( $stepped_price ) - $effective_cost )
            : null;

        $is_stepped = ( $stepped_price > $desired_target );
        return array(
            'action'         => 'reprice',
            'snapp_id'       => $sid,
            'sku'            => $sku,
            'reason'         => $is_stepped ? 'step_reprice' : 'direct_undercut',
            'reason_label'   => $is_stepped ? __( 'کاهش پله‌ای کنترل‌شده', 'woo-snappshop-connector' ) : __( 'کاهش مستقیم زیر بای باکس', 'woo-snappshop-connector' ),
            'current_price'  => $current_eff,
            'buy_box_price'  => $buy_box,
            'min_safe_price' => $min_safe_profit,
            'hard_floor'     => $hard_floor,
            'desired_target' => $desired_target,
            'stepped_price'  => $stepped_price,
            'markup_percent' => (float) ( $item['markup_percent'] ?? 0.0 ),
            'wc_stock'       => (int) ( $item['wc_stock'] ?? 0 ),
            'snapp_stock'    => (int) ( $item['snapp_stock'] ?? 0 ),
            'profit_after'   => $profit_after,
        );
    }

    /**
     * اجرای یک چرخه کامل رپرایس خودکار (حالت شبیه‌سازی یا زنده)
     *
     * @param array $args ['dry_run' => bool, 'verify_live' => bool, 'limit' => int]
     * @return array|WP_Error
     */
    public function execute_reprice_cycle( array $args = array() ) {
        if ( class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'auto_reprice' ) ) {
            return WSC_License_Manager::locked_error( 'auto_reprice' );
        }

        $vendor_id = isset( $args['vendor_account_id'] ) && (int) $args['vendor_account_id'] > 0
            ? (int) $args['vendor_account_id']
            : null;
        $policy  = self::get_policy_config( $vendor_id );
        $vid     = isset( $policy['vendor_account_id'] ) ? (int) $policy['vendor_account_id'] : 1;
        $dry_run = isset( $args['dry_run'] ) ? (bool) $args['dry_run'] : ( $policy['mode'] !== 'live' );

        if ( ! $dry_run && ! $policy['enabled'] ) {
            return new WP_Error(
                'auto_reprice_disabled',
                __( 'عملکرد خودکار کاهش قیمت غیرفعال است. ابتدا آن را فعال کنید.', 'woo-snappshop-connector' )
            );
        }

        $verify_live = isset( $args['verify_live'] ) ? (bool) $args['verify_live'] : true;
        $limit       = isset( $args['limit'] ) ? max( 1, min( 50, (int) $args['limit'] ) ) : $policy['batch_limit'];

        $mapping_repo = new WSC_Mapping_Repository();
        $monitor      = $mapping_repo->get_buybox_monitor_data( array(
            'vendor_account_id' => $vid,
            'filter'            => 'all',
            'only_in_stock'     => true,
            'limit'             => 500,
        ) );

        $evaluated     = 0;
        $skipped       = 0;
        $skip_reasons  = array();
        $pre_selected  = array();

        foreach ( $monitor['items'] as $item ) {
            if ( $item['bb_status'] !== 'losing_clear' ) {
                continue;
            }
            $evaluated++;
            $dec = self::evaluate_item_decision( $item, $policy );
            if ( $dec['action'] === 'reprice' ) {
                if ( count( $pre_selected ) < $limit ) {
                    $pre_selected[ $item['snapp_id'] ] = array( 'item' => $item, 'decision' => $dec );
                }
            } else {
                $skipped++;
                $r_code = $dec['reason'];
                $skip_reasons[ $r_code ] = ( $skip_reasons[ $r_code ] ?? 0 ) + 1;
            }
        }

        $plugin      = WSC_Plugin::get_instance();
        $api_service = $plugin->get_api_service( $vid );
        $final_plan  = array();

        foreach ( $pre_selected as $sid => $entry ) {
            $item     = $entry['item'];
            $decision = $entry['decision'];

            if ( $verify_live ) {
                $vpi      = ! empty( $item['vpi'] ) ? trim( (string) $item['vpi'] ) : '';
                $live_res = $api_service->get_product_details( $sid, WSC_API_Service::MAX_RETRIES, $vpi );
                if ( is_wp_error( $live_res ) || empty( $live_res['data'] ) ) {
                    $skipped++;
                    $skip_reasons['live_fetch_failed'] = ( $skip_reasons['live_fetch_failed'] ?? 0 ) + 1;
                    continue;
                }
                $live_data = (array) $live_res['data'];
                if ( empty( $live_data['id'] ) ) {
                    $live_data['id'] = $sid;
                }
                $mapping_repo->ingest_api_product_item( $live_data, false, $vid );

                // بازسازی اطلاعات لحظه‌ای آیتم پس از واکشی زنده
                $fresh_mon = $mapping_repo->get_buybox_monitor_data( array(
                    'vendor_account_id' => $vid,
                    'filter'            => 'all',
                    'search'            => $item['sku'],
                    'only_in_stock'     => true,
                    'limit'             => 50,
                ) );
                $fresh_item = null;
                foreach ( $fresh_mon['items'] as $cand ) {
                    if ( $cand['snapp_id'] === $sid ) {
                        $fresh_item = $cand;
                        break;
                    }
                }
                if ( ! $fresh_item ) {
                    $skipped++;
                    $skip_reasons['out_of_stock'] = ( $skip_reasons['out_of_stock'] ?? 0 ) + 1;
                    continue;
                }
                $decision = self::evaluate_item_decision( $fresh_item, $policy );
                if ( $decision['action'] !== 'reprice' ) {
                    $skipped++;
                    $r_code = $decision['reason'];
                    $skip_reasons[ $r_code ] = ( $skip_reasons[ $r_code ] ?? 0 ) + 1;
                    continue;
                }
            }

            $final_plan[ $sid ] = $decision;
        }

        $applied      = 0;
        $failed       = 0;
        $today        = current_time( 'Y-m-d' );
        $end_at       = date( 'Y-m-d', strtotime( $today . ' +' . (int) $policy['discount_days'] . ' days' ) );
        $report_items = array();
        $payload_sent = null;

        if ( ! $dry_run && ! empty( $final_plan ) ) {
            $batch_payload = array();
            foreach ( $final_plan as $sid => $dec ) {
                $batch_payload[] = array(
                    'snapp_id'               => $sid,
                    'markup_percent'         => $dec['markup_percent'],
                    'special_price'          => $dec['stepped_price'],
                    'special_price_stock'    => '',
                    'special_price_start_at' => $today,
                    'special_price_end_at'   => $end_at,
                );
            }

            $coordinator  = $plugin->get_sync_coordinator();
            $batch_res    = $coordinator->apply_discounts_batch( $batch_payload );
            $payload_sent = isset( $batch_res['payload_sent'] ) ? $batch_res['payload_sent'] : null;

            $results_by_id = array();
            foreach ( ( $batch_res['results'] ?? array() ) as $r ) {
                if ( ! empty( $r['snapp_id'] ) ) {
                    $results_by_id[ $r['snapp_id'] ] = $r;
                }
            }

            foreach ( $final_plan as $sid => $dec ) {
                $r  = isset( $results_by_id[ $sid ] ) ? $results_by_id[ $sid ] : null;
                $ok = $r && isset( $r['status'] ) && $r['status'] === 'success';
                if ( $ok ) {
                    $applied++;
                    $note = sprintf( '%s: %s -> %s (بای‌باکس: %s)', $dec['reason_label'], number_format( $dec['current_price'] ), number_format( $dec['stepped_price'] ), number_format( $dec['buy_box_price'] ) );
                    $mapping_repo->record_reprice_attempt( $sid, $dec['stepped_price'], $note );
                } else {
                    $failed++;
                }
                $dec['exec_status']  = $ok ? 'applied' : 'failed';
                $dec['exec_message'] = $r && ! empty( $r['message'] ) ? $r['message'] : ( $ok ? 'اعمال شد' : 'خطا' );
                $report_items[]      = $dec;
            }
        } else {
            foreach ( $final_plan as $dec ) {
                $dec['exec_status']  = 'simulated';
                $dec['exec_message'] = __( 'پیش‌نمایش (بدون تغییر در اسنپ)', 'woo-snappshop-connector' );
                $report_items[]      = $dec;
            }
        }

        $report = array(
            'vendor_account_id' => $vid,
            'ran_at'            => current_time( 'mysql' ),
            'mode'              => $dry_run ? 'dry_run' : 'live',
            'evaluated'         => $evaluated,
            'planned'           => count( $final_plan ),
            'applied'           => $applied,
            'failed'            => $failed,
            'skipped'           => $skipped,
            'skip_reasons'      => $skip_reasons,
            'items'             => array_slice( $report_items, 0, 50 ),
            'payload_sent'      => $payload_sent,
        );

        if ( class_exists( 'WSC_Vendor_Repository' ) ) {
            $v_repo = new WSC_Vendor_Repository();
            $v_repo->update_runtime_state( $vid, array( 'last_reprice_report' => $report ) );
        } else {
            update_option( self::REPORT_OPTION, $report );
        }
        WSC_Logger::info( sprintf(
            'WSC BuyBox Repricer [vendor=%d] (%s): evaluated=%d planned=%d applied=%d failed=%d skipped=%d',
            $vid,
            $report['mode'],
            $report['evaluated'],
            $report['planned'],
            $report['applied'],
            $report['failed'],
            $report['skipped']
        ) );

        return $report;
    }
}
