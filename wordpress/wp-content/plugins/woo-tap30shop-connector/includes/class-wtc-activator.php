<?php // File: woo-snappshop-connector/includes/class-wsc-activator.php
// خروج در صورت دسترسی مستقیم
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * کلاس WTC_Activator
 *
 * این کلاس وظیفه اجرای عملیات در زمان فعال‌سازی افزونه را دارد.
 * اصلی‌ترین وظیفه آن، ایجاد و ارتقای جداول سفارشی ما است.
 */
class WTC_Activator {

	/**
	 * متد اصلی فعال‌سازی
	 */
	public static function activate() {
		self::run_creator();
		
		// ذخیره نسخه دیتابیس
		update_option( 'wtc_db_version', '1.2.0' );
	}

	/**
	 * هر دو متد ایجاد جدول را اجرا می‌کند.
	 */
	public static function run_creator() {
		self::create_mapping_table();
		self::create_webhook_log_table();
	}

	/**
	 * [GEMINI 1.1.3] - بازسازی کامل جدول برای ذخیره تمام اطلاعات محصول
	 * این متد ساختار جدول اصلی افزونه را برای تپسی ۳۰ ایجاد یا به‌روزرسانی می‌کند.
	 */
	private static function create_mapping_table() {
		global $wpdb;
		$table_name = $wpdb->prefix . WTC_MAPPING_TABLE;
		$charset_collate = $wpdb->get_charset_collate();

		// ستون‌ها بر اساس پاسخ API تپسی ۳۰
		$sql = "CREATE TABLE $table_name (
			id BIGINT(20) NOT NULL AUTO_INCREMENT,
			
			-- شناسه های کلیدی
			tap30_id VARCHAR(50) NOT NULL,
			wc_sku VARCHAR(100) DEFAULT '' NOT NULL,
			
			-- اطلاعات اصلی محصول
			title TEXT,
			
			-- اطلاعات قیمت و موجودی
			original_price BIGINT(20) DEFAULT 0,
			final_price BIGINT(20) DEFAULT 0,
			stock INT(11) DEFAULT 0,
			
			-- متادیتا
			last_synced DATETIME NOT NULL,
			
			PRIMARY KEY  (id),
			UNIQUE KEY tap30_id (tap30_id),
			KEY wc_sku (wc_sku)
		) $charset_collate;";

		// از dbDelta برای ایجاد یا آپدیت امن جدول استفاده می‌کنیم
		require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
		dbDelta( $sql );
	}

	/**
	 * [GEMINI] - ایجاد جدول برای لاگ درخواست‌های وب‌هوک
	 */
	private static function create_webhook_log_table() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'wtc_webhook_logs';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id BIGINT(20) NOT NULL AUTO_INCREMENT,
			received_at DATETIME NOT NULL,
			request_headers TEXT,
			request_body LONGTEXT,
			status VARCHAR(50) NOT NULL,
			notes TEXT,
			PRIMARY KEY  (id),
			KEY status (status)
		) $charset_collate;";

		require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
		dbDelta( $sql );
	}
}