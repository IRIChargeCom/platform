<?php
/**
 * Migration 011: زیرساخت صف ناهمگام، نگاشت شناسه‌ها و لاگینگ حسابداری حسابیکس (Pachin ↔ Hesabix Bridge)
 * 
 * این مایگریشن بر اساس اصول معماری Expand-Contract و تکرارپذیری امن (Idempotent) طراحی شده است:
 * ۱. جدول hesabix_mappings: نگاشت شناسه موجودیت‌های پاچین به حسابیکس (کالا، شخص/فروشنده، فاکتور، پرداخت)
 * ۲. جدول hesabix_sync_queue: صف ناهمگام تراکنش‌ها با قفل‌گذاری (Claim/Lock)، کنترل تکرار (Idempotency Key) و Dead-Letter Queue (DLQ)
 * ۳. جدول hesabix_sync_logs: تاریخچه و ره‌گیری دقیق تبادل پیام‌ها و درخواست/پاسخ‌های API
 */

header('Content-Type: text/plain; charset=utf-8');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

try {
    $database = new Database();
    $db = $database->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    echo "=================================================================\n";
    echo "Migration 011: زیرساخت صف و نگاشت یکپارچه‌سازی پاچین با حسابیکس\n";
    echo "=================================================================\n\n";

    // ۱. جدول نگاشت شناسه‌های پاچین ⟷ حسابیکس
    echo "۱. بررسی و ساخت جدول hesabix_mappings...\n";
    $db->exec("CREATE TABLE IF NOT EXISTS `hesabix_mappings` (
        `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
        `entity_type` ENUM('product', 'customer', 'reseller', 'invoice', 'credit_note', 'payment') NOT NULL COMMENT 'نوع موجودیت',
        `pachin_id` VARCHAR(100) NOT NULL COMMENT 'شناسه در سیستم پاچین',
        `hesabix_id` VARCHAR(100) NOT NULL COMMENT 'شناسه در حسابداری حسابیکس',
        `business_id` VARCHAR(50) NOT NULL DEFAULT '7018' COMMENT 'شناسه کسب‌وکار در حسابیکس',
        `sync_status` ENUM('synced', 'pending', 'error') DEFAULT 'synced',
        `meta_data` JSON NULL COMMENT 'اطلاعات متادیتا و مشخصات اضافی',
        `last_sync_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `idx_hesabix_mapping_unique` (`entity_type`, `pachin_id`, `business_id`),
        INDEX `idx_hesabix_id` (`hesabix_id`),
        INDEX `idx_sync_status` (`sync_status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    echo " ✓ جدول hesabix_mappings با موفقیت آماده شد.\n";

    // ۲. جدول صف ناهمگام (Queue) با قفل‌گذاری و مدیریت خطا (DLQ)
    echo "\n۲. بررسی و ساخت جدول hesabix_sync_queue...\n";
    $db->exec("CREATE TABLE IF NOT EXISTS `hesabix_sync_queue` (
        `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
        `idempotency_key` VARCHAR(120) NOT NULL COMMENT 'کلید یکتا برای پیشگیری از صدور فاکتور یا سند تکراری',
        `entity_type` ENUM('product', 'reseller', 'invoice', 'credit_note', 'payment') NOT NULL,
        `entity_id` VARCHAR(100) NOT NULL COMMENT 'شناسه رکورد مورد نظر در پاچین',
        `action` ENUM('create', 'update', 'delete', 'reverse') NOT NULL DEFAULT 'create',
        `priority` TINYINT UNSIGNED DEFAULT 5 COMMENT 'اولویت از ۱ (کمترین) تا ۱۰ (بیشترین)',
        `payload` JSON NOT NULL COMMENT 'داده‌های آماده برای ارسال به API حسابیکس',
        `status` ENUM('pending', 'processing', 'completed', 'failed', 'dead_letter') DEFAULT 'pending',
        `attempts` TINYINT UNSIGNED DEFAULT 0 COMMENT 'تعداد دفعات تلاش برای ارسال',
        `max_attempts` TINYINT UNSIGNED DEFAULT 3 COMMENT 'حداکثر سقف مجاز تلاش قبل از انتقال به DLQ',
        `locked_at` TIMESTAMP NULL DEFAULT NULL COMMENT 'زمان قفل شدن توسط ورکر برای پردازش',
        `locked_by` VARCHAR(100) NULL DEFAULT NULL COMMENT 'شناسه پروسس یا ورکر مجری قفل',
        `error_message` TEXT NULL COMMENT 'آخرین پیام خطای دریافتی از سرور حسابیکس',
        `scheduled_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP COMMENT 'زمان برنامه‌ریزی برای اجرا',
        `completed_at` TIMESTAMP NULL DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `idx_idempotency` (`idempotency_key`),
        INDEX `idx_worker_poll` (`status`, `scheduled_at`, `priority`),
        INDEX `idx_entity_lookup` (`entity_type`, `entity_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    echo " ✓ جدول hesabix_sync_queue با موفقیت آماده شد.\n";

    // ۳. جدول لاگ‌های تبادل داده با API حسابیکس
    echo "\n۳. بررسی و ساخت جدول hesabix_sync_logs...\n";
    $db->exec("CREATE TABLE IF NOT EXISTS `hesabix_sync_logs` (
        `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
        `queue_id` BIGINT NULL COMMENT 'ارجاع به صف در صورت وجود',
        `entity_type` VARCHAR(50) NOT NULL,
        `entity_id` VARCHAR(100) NOT NULL,
        `action` VARCHAR(50) NOT NULL,
        `http_status` INT NULL,
        `execution_time_ms` INT NULL,
        `request_endpoint` VARCHAR(255) NULL,
        `request_payload` JSON NULL,
        `response_payload` JSON NULL,
        `status` ENUM('SUCCESS', 'FAILED') NOT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_log_entity` (`entity_type`, `entity_id`),
        INDEX `idx_log_created` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    echo " ✓ جدول hesabix_sync_logs با موفقیت آماده شد.\n";

    // ۴. ثبت تنظیمات پایه در system_settings
    echo "\n۴. بررسی تنظیمات در system_settings...\n";
    $configs = [
        'hesabix_sync_enabled' => ['1', 'وضعیت فعال‌بودن صف همگام‌سازی حسابیکس (1=فعال, 0=غیرفعال)'],
        'hesabix_business_id' => ['7018', 'شناسه کسب‌وکار در حسابیکس'],
        'hesabix_base_url' => ['https://hsxn.hesabix.ir', 'آدرس پایه سرور حسابیکس'],
        'hesabix_queue_batch_size' => ['10', 'تعداد تسک قابل پردازش در هر بار اجرای ورکر'],
        'hesabix_retry_delay_seconds' => ['60', 'تاخیر اولیه بین دفعات تلاش مجدد (ثانیه)']
    ];

    foreach ($configs as $key => [$val, $desc]) {
        $check = $db->prepare("SELECT COUNT(*) FROM `system_settings` WHERE `setting_key` = ?");
        $check->execute([$key]);
        if ((int)$check->fetchColumn() === 0) {
            $insert = $db->prepare("INSERT INTO `system_settings` (`setting_key`, `setting_value`, `description`) VALUES (?, ?, ?)");
            $insert->execute([$key, $val, $desc]);
            echo " ✓ تنظیم {$key} اضافه شد.\n";
        } else {
            echo " - تنظیم {$key} از قبل موجود است.\n";
        }
    }

    echo "\n=================================================================\n";
    echo "✅ مایگریشن 011 با موفقیت به پایان رسید.\n";
    echo "=================================================================\n";

} catch (Exception $e) {
    echo "\n❌ خطا در اجرای مایگریشن 011: " . $e->getMessage() . "\n";
    exit(1);
}
