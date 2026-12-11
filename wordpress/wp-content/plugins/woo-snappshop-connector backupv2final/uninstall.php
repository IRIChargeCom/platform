php  File woo-snappshop-connectoruninstall.php

  فایل پاک‌سازی افزونه اتصال به اسنپ شاپ
 
  این فایل زمانی اجرا می‌شود که کاربر افزونه را از پنل وردپرس حذف (Delete) می‌کند.
  این فایل نباید مستقیماً فراخوانی شود.
 

 اگر WP_UNINSTALL_PLUGIN تعریف نشده باشد، یعنی فایل مستقیماً فراخوانی شده، خارج شو
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

 1. حذف جدول نگاشت سفارشی
 نام جدول را از فایل اصلی افزونه می‌گیریم تا از هماهنگی مطمئن شویم
 (در یک سناریوی واقعی، این ممکن است نیاز به تعریف در فایل دیگری داشته باشد، اما برای سادگی اینجا می‌آوریم)
$mapping_table = $wpdb-prefix . 'wsc_snappshop_mapping';
$wpdb-query( DROP TABLE IF EXISTS `{$mapping_table}` );

 2. حذف تنظیمات اصلی افزونه از جدول wp_options
delete_option( 'wsc_settings' );

 3. حذف سایر متادیتای افزونه (مثلاً نسخه دیتابیس)
delete_option( 'wsc_db_version' );

 4. (اختیاری) حذف لاگ‌ها یا کارهای زمان‌بندی شده
 در اینجا می‌توانیم کارهای Action Scheduler را پاک‌سازی کنیم