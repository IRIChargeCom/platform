<?php
/**
 * Migration 009 — Connection Manager Tables
 *
 * ایجاد جداول مدیریت اتصالات API:
 *   - api_connections  : نگهداری اطلاعات و credential هر Connection
 *   - api_connection_sessions : نگهداری session های فعال هر Connection
 *
 * تاریخ: 1405-07-17
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/Database.php';

try {
    $database = new Database();
    $db = $database->getConnection();

    if (!$db) {
        throw new Exception("خطا در اتصال به پایگاه داده.");
    }

    // ---------------------------------------------------------------
    // Table: api_connections
    // ---------------------------------------------------------------
    $sql_connections = "CREATE TABLE IF NOT EXISTS `api_connections` (
        `id`            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `name`          VARCHAR(100) NOT NULL COMMENT 'نام نمایشی اتصال',
        `type`          ENUM('mcp','ai','internal_api','woocommerce','telegram','local_agent','partner','other')
                        NOT NULL DEFAULT 'other' COMMENT 'نوع اتصال',
        `description`   TEXT NULL COMMENT 'توضیحات اختیاری',
        `status`        ENUM('active','disabled','revoked') NOT NULL DEFAULT 'active'
                        COMMENT 'وضعیت فعلی اتصال',
        `key_prefix`    VARCHAR(20) NULL COMMENT 'پیشوند قابل نمایش کلید (مثلاً pch_xxxx)',
        `key_hash`      VARCHAR(64) NOT NULL COMMENT 'SHA-256 hash کلید مخفی واقعی',
        `expires_at`    DATETIME NULL COMMENT 'تاریخ انقضا — null یعنی بدون انقضا',
        `revoked_at`    DATETIME NULL COMMENT 'تاریخ ابطال',
        `last_used_at`  DATETIME NULL COMMENT 'آخرین استفاده',
        `created_by`    INT UNSIGNED NULL COMMENT 'شناسه کاربر ایجادکننده',
        `metadata_json` JSON NULL COMMENT 'متادیتای اضافی اختیاری',
        `created_at`    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at`    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX `idx_status`     (`status`),
        INDEX `idx_type`       (`type`),
        INDEX `idx_key_prefix` (`key_prefix`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
      COMMENT='مدیریت اتصالات و API Key های سیستم پاچین';";

    $db->exec($sql_connections);
    echo "✅ جدول api_connections با موفقیت ایجاد شد.\n";

    // ---------------------------------------------------------------
    // Table: api_connection_sessions
    // ---------------------------------------------------------------
    $sql_sessions = "CREATE TABLE IF NOT EXISTS `api_connection_sessions` (
        `id`                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `connection_id`      INT UNSIGNED NOT NULL COMMENT 'شناسه اتصال مرتبط',
        `session_identifier` VARCHAR(128) NOT NULL COMMENT 'شناسه یکتای session (مثلاً UUID یا session ID)',
        `protocol`           VARCHAR(50) NULL COMMENT 'پروتکل: sse, http, websocket, ...',
        `client_name`        VARCHAR(100) NULL COMMENT 'نام Client یا Agent',
        `remote_ip`          VARCHAR(45) NULL COMMENT 'آدرس IP کلاینت',
        `user_agent`         VARCHAR(255) NULL COMMENT 'User-Agent کلاینت',
        `connected_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'زمان اتصال',
        `last_seen_at`       DATETIME NULL COMMENT 'آخرین فعالیت',
        `disconnected_at`    DATETIME NULL COMMENT 'زمان قطع اتصال',
        `status`             ENUM('active','closed','revoked') NOT NULL DEFAULT 'active'
                             COMMENT 'وضعیت session',
        `metadata_json`      JSON NULL COMMENT 'متادیتای اضافی',
        `created_at`         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at`         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX `idx_connection_id`      (`connection_id`),
        INDEX `idx_status`             (`status`),
        INDEX `idx_session_identifier` (`session_identifier`),
        CONSTRAINT `fk_acs_connection`
            FOREIGN KEY (`connection_id`) REFERENCES `api_connections` (`id`)
            ON DELETE CASCADE ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
      COMMENT='Session های فعال اتصالات پاچین';";

    $db->exec($sql_sessions);
    echo "✅ جدول api_connection_sessions با موفقیت ایجاد شد.\n";

    echo "\n✅ Migration 009 با موفقیت کامل شد.\n";

} catch (Exception $e) {
    echo "❌ خطا در اجرای migration: " . $e->getMessage() . "\n";
    exit(1);
}
?>
