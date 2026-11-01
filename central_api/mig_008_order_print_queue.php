<?php
/**
 * مایگریشن ایجاد جدول صف پرینت سفارشات (order_print_queue)
 * 
 * هدف: نگهداری متمرکز صف فاکتورهای آماده‌سازی و تحویل مرسولات جهت ارسال به مامور محلی و پرینتر حرارتی ۵۷mm
 * تاریخ ایجاد: 1404/12/08
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/Database.php';

try {
    $database = new Database();
    $db = $database->getConnection();

    if (!$db) {
        throw new Exception("خطا در اتصال به پایگاه داده دیتابیس مرکزی.");
    }

    $sql = "CREATE TABLE IF NOT EXISTS `order_print_queue` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `order_id` VARCHAR(50) NOT NULL COMMENT 'شناسه سفارش ووکامرس یا کانال',
        `channel_name` VARCHAR(50) DEFAULT 'ووکامرس' COMMENT 'نام کانال ثبت سفارش',
        `snapp_order_number` VARCHAR(100) NULL COMMENT 'شماره سفارش اسنپ یا پیگیری خارجی',
        `buyer_name` VARCHAR(150) NOT NULL COMMENT 'نام خریدار یا مشتری',
        `delivery_type` VARCHAR(50) DEFAULT 'REGULAR' COMMENT 'نوع ارسال: EXPRESS (پیک) یا WAREHOUSE (انبار)',
        `is_express` TINYINT(1) DEFAULT 0 COMMENT 'پرچم آیا سفارش اکسپرس است یا خیر',
        `order_date` DATETIME NULL COMMENT 'تاریخ و ساعت ثبت سفارش',
        `items_json` LONGTEXT NOT NULL COMMENT 'لیست اقلام سفارش به صورت ساختاریافته JSON',
        `status` ENUM('PENDING', 'PRINTING', 'PRINTED', 'FAILED') DEFAULT 'PENDING' COMMENT 'وضعیت پردازش و چاپ',
        `attempts` INT DEFAULT 0 COMMENT 'تعداد دفعات تلاش برای چاپ',
        `last_error` TEXT NULL COMMENT 'آخرین متن خطای دریافتی از پرینتر یا مامور محلی',
        `printed_at` DATETIME NULL COMMENT 'تاریخ و ساعت دقیق اتمام موفقیت‌آمیز چاپ',
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX `idx_status` (`status`),
        INDEX `idx_order_id` (`order_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";

    $db->exec($sql);
    echo "✅ جدول order_print_queue با موفقیت ایجاد یا بروزرسانی شد.\n";

} catch (Exception $e) {
    echo "❌ خطا در اجرای مایگریشن: " . $e->getMessage() . "\n";
}
?>
