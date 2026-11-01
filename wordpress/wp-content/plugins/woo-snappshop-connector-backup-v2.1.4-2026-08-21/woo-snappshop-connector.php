<?php // File: woo-snappshop-connector/woo-snappshop-connector.php
/**
 * Plugin Name:       Snapp!Shop Connector
 * Plugin URI:        https://1dafe.com
 * Description:       افزونه اتصال ووکامرس به اسنپ شاپ برای همگام‌سازی قیمت، موجودی و مدیریت سفارش‌ها.
 * Version:           2.1.4
 * Author:            علی احمدزاده
 * Author URI:        https://1dafe.ir
 * License:           GPL-2.0+
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain:       woo-snappshop-connector
 * Domain Path:       /languages
 *
 * WC requires at least: 5.0
 * WC tested up to: 8.0
 */

// اگر فایل مستقیماً فراخوانی شد، خارج شو
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// تعریف ثابت‌های اصلی افزونه
define( 'WSC_VERSION', '2.1.4' );
define( 'WSC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WSC_PLUGIN_FILE', __FILE__ );
define( 'WSC_PLUGIN_URL', plugin_dir_url( __FILE__ ) ); // ← سمی‌کالن اضافه شد
define( 'WSC_MAPPING_TABLE', 'wsc_snappshop_mapping' ); // جدول نگاشت SKU به Snapp ID
define( 'WSC_SYNC_LOG_TABLE', 'wsc_sync_log' ); // جدول لاگ عملیات همگام‌سازی (جدید)
/**
 * بارگذاری کلاس اصلی افزونه.
 */
function wsc_run_plugin() {
	// ابتدا مطمئن شویم که ووکامرس فعال است
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'wsc_woocommerce_missing_notice' );
		return;
	}

	// بارگذاری فایل‌های اصلی
	require_once WSC_PLUGIN_DIR . 'includes/class-wsc-plugin.php';
	
	// اجرای کلاس اصلی
	WSC_Plugin::get_instance();
}

// اجرای افزونه پس از بارگذاری تمام افزونه‌ها
add_action( 'plugins_loaded', 'wsc_run_plugin' );

/**
 * نمایش اخطار در صورت عدم نصب ووکامرس
 */
function wsc_woocommerce_missing_notice() {
	?>
	<div class="notice notice-error">
		<p><?php _e( 'افزونه اتصال به اسنپ شاپ برای کار کردن نیاز به نصب و فعال‌سازی ووکامرس دارد.', 'woo-snappshop-connector' ); ?></p>
	</div>
	<?php
}

/**
 * ثبت هوک فعال‌سازی (برای ایجاد جدول)
 */
register_activation_hook( __FILE__, array( 'WSC_Activator', 'activate' ) );

/**
 * بارگذاری فایل فعال‌ساز
 * ما نمی‌توانیم این فایل را در `init` بارگذاری کنیم چون هوک فعال‌سازی زودتر اجرا می‌شود.
 */
require_once WSC_PLUGIN_DIR . 'includes/class-wsc-activator.php';