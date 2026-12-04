<?php
/**
 * Plugin Name: فروشنده هوشمند ۴ گامه ویانزا (Vianza Smart Salesperson)
 * Description: تجربه خرید سینمایی ۴ گامه متصل به موجودی لحظه‌ای ووکامرس، مدیریت مناسبت‌ها و کاراکترها از پیشخوان وردپرس، ویجت المنتور و حالت کیوسک مغازه (?kiosk=1).
 * Version: 2.0.0
 * Author: Vianza
 * Text Domain: vianza-smart-salesperson
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'VIANZA_STUDIO_VERSION', '2.0.0' );
define( 'VIANZA_STUDIO_FILE', __FILE__ );
define( 'VIANZA_STUDIO_PATH', plugin_dir_path( __FILE__ ) );
define( 'VIANZA_STUDIO_URL', plugin_dir_url( __FILE__ ) );

require_once VIANZA_STUDIO_PATH . 'includes/class-vianza-settings.php';
require_once VIANZA_STUDIO_PATH . 'includes/class-vianza-catalog.php';
require_once VIANZA_STUDIO_PATH . 'includes/class-vianza-rest-ajax.php';
require_once VIANZA_STUDIO_PATH . 'includes/class-vianza-shortcode.php';

/**
 * Bootstrap plugin classes.
 */
final class Vianza_Smart_Salesperson {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return self
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		Vianza_Catalog::init_cache_hooks();
		new Vianza_Settings();
		new Vianza_Rest_Ajax();
		new Vianza_Shortcode();

		add_action( 'elementor/widgets/register', array( $this, 'register_elementor_widget' ) );
		add_action( 'elementor/elements/categories_registered', array( $this, 'register_elementor_category' ) );
	}

	/**
	 * Register custom Elementor category.
	 *
	 * @param \Elementor\Elements_Manager $elements_manager Elementor manager.
	 */
	public function register_elementor_category( $elements_manager ) {
		if ( method_exists( $elements_manager, 'add_category' ) ) {
			$elements_manager->add_category(
				'vianza-studio',
				array(
					'title' => 'ویانزا استودیو',
					'icon'  => 'eicon-store',
				)
			);
		}
	}

	/**
	 * Register Elementor widget when Elementor is active.
	 *
	 * @param \Elementor\Widgets_Manager $widgets_manager Widgets manager.
	 */
	public function register_elementor_widget( $widgets_manager ) {
		require_once VIANZA_STUDIO_PATH . 'includes/class-vianza-elementor-widget.php';
		if ( class_exists( 'Vianza_Elementor_Widget' ) ) {
			$widgets_manager->register( new Vianza_Elementor_Widget() );
		}
	}
}

register_activation_hook(
	VIANZA_STUDIO_FILE,
	function () {
		if ( false === get_option( Vianza_Settings::OPTION_KEY, false ) ) {
			add_option( Vianza_Settings::OPTION_KEY, Vianza_Settings::get_defaults() );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		Vianza_Smart_Salesperson::instance();
	}
);
