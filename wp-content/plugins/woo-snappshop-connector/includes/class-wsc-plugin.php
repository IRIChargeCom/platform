<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class WSC_Plugin {
    private static $instance = null;
    
    // فیلدهای کلاس (Lazy Loaded)
    private $settings;
    private $sync_coordinator;
    private $order_sync;
    private $queue_manager;
    private $order_manager;
    private $product_hooks;
    public $api_service;
    private $api_services = array();
    public $product_manager;

    public static function get_instance() {
        if ( self::$instance === null ) { self::$instance = new self(); }
        return self::$instance;
    }

    private function __construct() {
        self::$instance = $this;
        $this->load_dependencies();
        
        // اطمینان از مقداردهی کلاس‌های ضروری که باید به هوک‌ها متصل باشند
        $this->get_settings(); 
        $this->get_queue_manager();
        $this->get_order_manager();
        $this->get_product_hooks();
        $this->init_order_cron();
        $this->init_reconciliation_cron();
        $this->init_buybox_repricer_cron();
        $this->init_webhook_controller();
        
        add_action( 'init', array( $this, 'init' ) );
        add_action( 'update_option_wsc_settings', array( $this, 'on_settings_updated' ), 10, 0 );
        $this->load_jobs();
        
        if ( is_admin() || wp_doing_ajax() ) {
            $this->load_admin_classes();
        }
    }

    private function load_dependencies() {
        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-settings.php';
        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-logger.php';
        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-license-manager.php';
        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-stock-policy.php';
        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-vendor-repository.php';
        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-oms-client.php';
    }

    // --- سیستم Lazy Loading ---

    public function get_settings() {
        if ( $this->settings === null ) { 
            $this->settings = new WSC_Settings(); 
        }
        return $this->settings;
    }

    public function get_queue_manager() {
        if ( $this->queue_manager === null ) { 
            require_once WSC_PLUGIN_DIR . 'includes/class-wsc-queue-manager.php';
            $this->queue_manager = new WSC_Queue_Manager(); 
        }
        return $this->queue_manager;
    }

    public function get_order_manager() {
        if ( $this->order_manager === null ) { 
            require_once WSC_PLUGIN_DIR . 'includes/class-wsc-order-manager.php';
            $this->order_manager = new WSC_Order_Manager(); 
        }
        return $this->order_manager;
    }

    public function get_product_hooks() {
        if ( $this->product_hooks === null ) { 
            require_once WSC_PLUGIN_DIR . 'includes/class-wsc-product-hooks.php';
            $this->product_hooks = new WSC_Product_Hooks( $this->get_queue_manager() ); 
        }
        return $this->product_hooks;
    }

    public function get_api_service( $vendor_account_id = null ) {
        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-api-service.php';
        if ( $vendor_account_id !== null ) {
            $vid = (int) $vendor_account_id;
            if ( ! isset( $this->api_services[ $vid ] ) ) {
                $this->api_services[ $vid ] = WSC_API_Service::for_vendor( $vid );
            }
            return $this->api_services[ $vid ];
        }
        if ( $this->api_service === null ) {
            $this->api_service = WSC_API_Service::for_vendor( null );
        }
        return $this->api_service;
    }

    /**
     * همگام‌سازی خودکار تنظیمات ذخیره شده به رکورد پنل اصلی و پاکسازی کش سرویس‌های API
     */
    public function on_settings_updated() {
        $this->api_service  = null;
        $this->api_services = array();
        if ( class_exists( 'WSC_Vendor_Repository' ) ) {
            $repo = new WSC_Vendor_Repository();
            $repo->sync_legacy_settings_to_primary();
        }
    }
    
    public function get_product_manager() {
        if ( $this->product_manager === null ) { 
            require_once WSC_PLUGIN_DIR . 'includes/class-wsc-product-manager.php';
            $this->product_manager = new WSC_Product_Manager(); 
        }
        return $this->product_manager;
    }

    public function get_sync_coordinator() {
        if ( $this->sync_coordinator === null ) {
            require_once WSC_PLUGIN_DIR . 'includes/class-wsc-mapping-repository.php';
            require_once WSC_PLUGIN_DIR . 'includes/class-wsc-sync-log-repository.php';
            require_once WSC_PLUGIN_DIR . 'includes/class-wsc-sync-coordinator.php';
            $this->sync_coordinator = new WSC_Sync_Coordinator();
        }
        return $this->sync_coordinator;
    }

    private $order_syncs = array();

    public function get_order_sync( $vendor_account_id = null ) {
        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-mapping-repository.php';
        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-notification-manager.php';
        require_once WSC_PLUGIN_DIR . 'includes/orders/class-wsc-order-sync-repository.php';
        require_once WSC_PLUGIN_DIR . 'includes/orders/class-wsc-order-sync.php';
        if ( $vendor_account_id !== null ) {
            $vid = (int) $vendor_account_id;
            if ( ! isset( $this->order_syncs[ $vid ] ) ) {
                $this->order_syncs[ $vid ] = WSC_Order_Sync::for_vendor( $vid );
            }
            return $this->order_syncs[ $vid ];
        }
        if ( $this->order_sync === null ) {
            $this->order_sync = WSC_Order_Sync::for_vendor( null );
        }
        return $this->order_sync;
    }

    private function init_order_cron() {
        require_once WSC_PLUGIN_DIR . 'includes/orders/class-wsc-order-cron.php';
        new WSC_Order_Cron();
    }

    private function init_reconciliation_cron() {
        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-reconciliation-cron.php';
        new WSC_Reconciliation_Cron();
    }

    private function init_buybox_repricer_cron() {
        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-mapping-repository.php';
        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-buybox-repricer.php';
        new WSC_BuyBox_Repricer();
    }

    private function init_webhook_controller() {
        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-webhook-controller.php';
        new WSC_Webhook_Controller();
    }

    // --- سایر متدها ---

    private function load_admin_classes() {
        if ( is_admin() ) {
            require_once WSC_PLUGIN_DIR . 'includes/admin/class-wsc-admin-menus.php';
            new WSC_Admin_Menus();
        }
        
        if ( wp_doing_ajax() ) {
            require_once WSC_PLUGIN_DIR . 'includes/class-wsc-mapping-repository.php';
            require_once WSC_PLUGIN_DIR . 'includes/class-wsc-sync-log-repository.php';
            require_once WSC_PLUGIN_DIR . 'includes/class-wsc-ajax-handlers.php';
            new WSC_Ajax_Handlers();
        }
    }

    public function load_jobs() { 
        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-mapping-repository.php';
        require_once WSC_PLUGIN_DIR . 'includes/wsc-jobs.php'; 
    }

    public function init() {
        load_plugin_textdomain( 'woo-snappshop-connector', false, dirname( plugin_basename( WSC_PLUGIN_FILE ) ) . '/languages' );
        $this->get_order_manager()->register_custom_order_statuses();

        // بررسی خودکار برای ایجاد/به‌روزرسانی جداول در صورت انتقال فایل‌ها بدون فعال‌سازی مجدد
        if ( is_admin() ) {
            $db_version = get_option( 'wsc_db_version', '0' );
            require_once WSC_PLUGIN_DIR . 'includes/class-wsc-activator.php';
            if ( version_compare( $db_version, WSC_Activator::DB_SCHEMA_VERSION, '<' ) ) {
                WSC_Activator::activate();
            }
        }
    }
}
