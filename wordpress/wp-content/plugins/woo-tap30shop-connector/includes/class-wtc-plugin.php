<?php
// خروج در صورت دسترسی مستقیم
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * کلاس اصلی افزونه (الگوی Singleton) برای اتصال به تپسی ۳۰
 */
final class WTC_Plugin {

	private static $instance = null;
	public $settings;
	public $api_service;
	public $product_hooks;
	public $order_manager;
	public $queue_manager;

	public static function get_instance() {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->load_dependencies();

		// مقداردهی اولیه کلاس‌های اصلی
		$this->settings      = new WTC_Settings();
		$options_snapshot    = $this->settings->get_options(); 
		$this->api_service   = new WTC_API_Service( $options_snapshot );
		
		$this->queue_manager = new WTC_Queue_Manager();
		$this->order_manager = new WTC_Order_Manager();
		$this->product_hooks = new WTC_Product_Hooks( $this->queue_manager );
		new WTC_Webhook_Handler(); // [GEMINI] راه‌اندازی کلاس وب‌هوک

		if ( is_admin() ) {
			new WTC_Admin_Menus();
			new WTC_Product_Admin();
			// WTC_Manual_Order_Page has static methods, no need to instantiate
			// WTC_Mapping_List_Page has static methods, no need to instantiate
		}

		add_action( 'init', array( $this, 'init' ) );
	}

	private function load_dependencies() {
		// کلاس‌های اصلی
		require_once WTC_PLUGIN_DIR . 'includes/class-wtc-settings.php';
		require_once WTC_PLUGIN_DIR . 'includes/class-wtc-api-service.php';
		require_once WTC_PLUGIN_DIR . 'includes/class-wtc-product-hooks.php';
		require_once WTC_PLUGIN_DIR . 'includes/class-wtc-product-manager.php';
		require_once WTC_PLUGIN_DIR . 'includes/class-wtc-mapping-repository.php';
		require_once WTC_PLUGIN_DIR . 'includes/class-wtc-webhook-log-repository.php'; // [GEMINI]
		require_once WTC_PLUGIN_DIR . 'includes/class-wtc-order-manager.php';
		require_once WTC_PLUGIN_DIR . 'includes/class-wtc-queue-manager.php';
		require_once WTC_PLUGIN_DIR . 'includes/class-wtc-webhook-handler.php';

		// بخش‌های ادمین
		if ( is_admin() ) {
			require_once WTC_PLUGIN_DIR . 'includes/admin/class-wtc-admin-menus.php';
			require_once WTC_PLUGIN_DIR . 'includes/admin/class-wtc-product-admin.php';
			require_once WTC_PLUGIN_DIR . 'includes/admin/class-wtc-manual-order-page.php';
			require_once WTC_PLUGIN_DIR . 'includes/admin/class-wtc-mapping-list-page.php';
			require_once WTC_PLUGIN_DIR . 'includes/admin/class-wtc-webhook-log-page.php'; // [GEMINI]
			// require_once WTC_PLUGIN_DIR . 'includes/admin/class-wtc-products-page.php';
		}
		
		// فایل جاب‌ها
		require_once WTC_PLUGIN_DIR . 'includes/wtc-jobs.php';
		
        if ( ! class_exists( 'ActionScheduler' ) && defined('WC_ABSPATH') ) {
            $action_scheduler_path = WC_ABSPATH . 'packages/action-scheduler/action-scheduler.php';
            if ( file_exists( $action_scheduler_path ) ) {
                require_once $action_scheduler_path;
            }
        }
	}
	
	public function init() {
		load_plugin_textdomain( 'woo-tap30shop-connector', false, dirname( plugin_basename( WTC_PLUGIN_FILE ) ) . '/languages' );
		$this->order_manager->register_custom_order_statuses();
	}

	public function get_settings_options() {
		return $this->settings->get_options();
	}
}