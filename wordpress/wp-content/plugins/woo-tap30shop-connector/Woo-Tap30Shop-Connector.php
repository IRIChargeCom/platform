<?php // File: woo-tap30shop-connector/woo-tap30shop-connector.php
/**
 * Plugin Name: WooCommerce Tap30 Shop Connector
 * Plugin URI:        https://your-website.com
 * Description:       افزونه اتصال ووکامرس به تپسی ۳۰ برای همگام‌سازی قیمت، موجودی و مدیریت سفارش‌ها.
 * Version:           1.3.0
 * Author:            علی احمدزاده
 * Author URI:        https://your-website.com
 * License:           GPL-2.0+
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain:       woo-tap30shop-connector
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
define( 'WTC_VERSION', '1.0.0' );
define( 'WTC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WTC_PLUGIN_FILE', __FILE__ );
define( 'WTC_MAPPING_TABLE', 'wtc_tap30_mapping' );

/**
 * بارگذاری کلاس اصلی افزونه.
 */
function wtc_run_plugin() {
	// ابتدا مطمئن شویم که ووکامرس فعال است
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'wtc_woocommerce_missing_notice' );
		return;
	}

	// بارگذاری فایل‌های اصلی
	require_once WTC_PLUGIN_DIR . 'includes/class-wtc-plugin.php';
	
	// اجرای کلاس اصلی
	WTC_Plugin::get_instance();
}

// [MODIFIED] - رفع باگ "No Callbacks Registered"
// ما افزونه خود را با اولویت 7 اجرا می‌کنیم (قبل از Action Scheduler که با اولویت 8 اجرا می‌شود)
// این تضمین می‌کند که تمام کلاس‌ها و جاب‌های ما *قبل* از شروع به کار صف، بارگذاری شده‌اند.
add_action( 'plugins_loaded', 'wtc_run_plugin', 7 );

/**
 * نمایش اخطار در صورت عدم نصب ووکامرس
 */
function wtc_woocommerce_missing_notice() {
	?>
	<div class="notice notice-error">
		<p><?php _e( 'افزونه اتصال به تپسی ۳۰ برای کار کردن نیاز به نصب و فعال‌سازی ووکامرس دارد.', 'woo-tap30shop-connector' ); ?></p>
	</div>
	<?php
}

/**
 * ثبت هوک فعال‌سازی (برای ایجاد جدول)
 */
register_activation_hook( __FILE__, array( 'WTC_Activator', 'activate' ) );

/**
 * بارگذاری فایل فعال‌ساز
 */
require_once WTC_PLUGIN_DIR . 'includes/class-wtc-activator.php';


/**
 * [GEMINI 1.1.2] - تابع لاگ مرکزی با قابلیت فعال/غیرفعال شدن
 * 
 * این تابع پیام‌ها را فقط زمانی در دیتابیس ذخیره می‌کند که "حالت اشکال‌زدایی"
 * در تنظیمات افزونه فعال باشد.
 *
 * @param string $message The message to log.
 */
function wtc_log_to_db( $message ) {
	// ابتدا تنظیمات را می‌خوانیم
	$options = get_option( 'wtc_settings' );

	// فقط در صورتی لاگ ثبت کن که حالت اشکال‌زدایی فعال باشد
	if ( empty( $options['debug_mode'] ) || $options['debug_mode'] != 1 ) {
		return;
	}

	$log = get_option( 'wtc_debug_log', array() );
	// Keep the log size manageable, e.g., last 100 entries
	if ( count( $log ) > 100 ) {
		$log = array_slice( $log, -99 );
	}
	$log[] = '[' . current_time( 'mysql' ) . '] ' . $message;
	update_option( 'wtc_debug_log', $log, false ); // Use 'false' for autoload
}