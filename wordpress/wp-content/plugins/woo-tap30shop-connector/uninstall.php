<?php
/**
 * فایل پاک‌سازی افزونه اتصال به تپسی ۳۰
 *
 * این فایل زمانی اجرا می‌شود که کاربر افزونه را از پنل وردپرس "حذف" (Delete) می‌کند.
 * این فایل نباید مستقیماً فراخوانی شود.
 */

// اگر WP_UNINSTALL_PLUGIN تعریف نشده باشد، یعنی فایل مستقیماً فراخوانی شده، خارج شو
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// 1. حذف جدول نگاشت سفارشی
$mapping_table = $wpdb->prefix . 'wtc_tap30_mapping';
$wpdb->query( "DROP TABLE IF EXISTS `{$mapping_table}`" );

// 2. حذف تنظیمات اصلی افزونه از جدول wp_options
delete_option( 'wtc_settings' );

// 3. حذف سایر متادیتای افزونه (مثلاً نسخه دیتابیس)
delete_option( 'wtc_db_version' );
delete_option( 'wtc_debug_log' );

// 4. پاک کردن وضعیت همگام‌سازی
delete_option( 'wtc_fetch_status' );
delete_option( 'wtc_test_patch_status' );

// 5. پاک‌سازی تمام کارهای (Jobs) زمان‌بندی شده ما از Action Scheduler
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	// گروه 'wtc-api-fetch' (برای دریافت محصولات)
	as_unschedule_all_actions( '', array(), 'wtc-api-fetch' );
	// گروه 'wtc-batch-sync' (برای همگام‌سازی دسته‌ای)
	as_unschedule_all_actions( '', array(), 'wtc-batch-sync' );
	// گروه 'wtc-realtime-sync' (برای همگام‌سازی لحظه‌ای)
	as_unschedule_all_actions( '', array(), 'wtc-realtime-sync' );
}