<?php
/**
 * Migration 010: جدول سیستم لاگینگ و تنظیمات تطبیق دسته‌بندی‌های ووکامرس
 */
header('Content-Type: text/plain; charset=utf-8');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

try {
    $database = new Database();
    $db = $database->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    echo "=================================================================\n";
    echo "Migration 010: سیستم لاگینگ تطبیق دسته‌بندی‌های ووکامرس\n";
    echo "=================================================================\n\n";

    // ۱. جدول تنظیمات کلی سیستم
    echo "۱. بررسی و ساخت جدول system_settings...\n";
    $db->exec("CREATE TABLE IF NOT EXISTS `system_settings` (
        `setting_key` VARCHAR(100) PRIMARY KEY,
        `setting_value` TEXT NULL,
        `description` VARCHAR(255) NULL,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    // تنظیم پیش‌فرض برای لاگینگ تطبیق دسته‌بندی
    $checkStmt = $db->query("SELECT COUNT(*) FROM `system_settings` WHERE `setting_key` = 'woo_category_sync_logging'");
    if ((int)$checkStmt->fetchColumn() === 0) {
        $db->exec("INSERT INTO `system_settings` (`setting_key`, `setting_value`, `description`) 
                   VALUES ('woo_category_sync_logging', '1', 'وضعیت فعال بودن سیستم لاگ تطبیق دسته‌بندی ووکامرس (1=روشن, 0=خاموش)')");
        echo " ✓ تنظیم woo_category_sync_logging با مقدار 1 (روشن) درج شد.\n";
    } else {
        echo " - تنظیم woo_category_sync_logging از قبل موجود است.\n";
    }

    // ۲. جدول لاگ اختصاصی تطبیق دسته‌بندی ووکامرس
    echo "\n۲. بررسی و ساخت جدول woo_category_sync_logs...\n";
    $db->exec("CREATE TABLE IF NOT EXISTS `woo_category_sync_logs` (
        `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
        `product_id` INT NOT NULL,
        `sku` VARCHAR(100) NOT NULL,
        `product_name` VARCHAR(255) NULL,
        `central_category_id` INT NOT NULL,
        `central_category_name` VARCHAR(255) NULL,
        `woo_category_id` INT NULL,
        `woo_category_name` VARCHAR(255) NULL,
        `is_fallback` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=استفاده از والد جایگزین',
        `fallback_parent_name` VARCHAR(255) NULL COMMENT 'نام والد جایگزین',
        `action_type` VARCHAR(50) NOT NULL DEFAULT 'CATEGORY_SYNC',
        `applied_tags` TEXT NULL COMMENT 'JSON لیست تگ‌های اعمال‌شده',
        `status` ENUM('SUCCESS', 'FAILED') DEFAULT 'SUCCESS',
        `details` TEXT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_wc_sku` (`sku`),
        INDEX `idx_wc_fallback` (`is_fallback`),
        INDEX `idx_wc_created` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    echo " ✓ جدول woo_category_sync_logs با موفقیت ساخته شد.\n";

    echo "\n=================================================================\n";
    echo "✅ Migration 010 با موفقیت پایان یافت.\n";
    echo "=================================================================\n";

} catch (Exception $e) {
    http_response_code(500);
    echo "\n❌ خطا در اجرای Migration: " . $e->getMessage() . "\n";
}
?>
