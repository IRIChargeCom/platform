<?php
// E:\proje\my_api\central_api\api\mig_006_crm_and_bot_activities.php
// Migration V0.6 - Bot CRM Fields and Activity Monitoring Logger

ini_set('display_errors', 1);
error_reporting(E_ALL);

header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

try {
    $database = new Database();
    $db = $database->getConnection();

    // 1. Helper function to check if a column exists
    $columnExists = function($table, $column) use ($db) {
        $stmt = $db->prepare("SHOW COLUMNS FROM `$table` LIKE :column");
        $stmt->execute(['column' => $column]);
        return $stmt->rowCount() > 0;
    };

    // 2. Modify `telegram_users` table
    $alterQueries = [];

    if (!$columnExists('telegram_users', 'messenger_type')) {
        $alterQueries[] = "ADD COLUMN `messenger_type` ENUM('telegram', 'bale', 'rubika') NOT NULL DEFAULT 'telegram' AFTER `phone_number`";
    }
    if (!$columnExists('telegram_users', 'gender')) {
        $alterQueries[] = "ADD COLUMN `gender` ENUM('male', 'female', 'unknown') NOT NULL DEFAULT 'unknown' AFTER `user_type`";
    }
    if (!$columnExists('telegram_users', 'region')) {
        $alterQueries[] = "ADD COLUMN `region` VARCHAR(50) DEFAULT NULL AFTER `gender`";
    }
    if (!$columnExists('telegram_users', 'preferred_categories')) {
        $alterQueries[] = "ADD COLUMN `preferred_categories` TEXT DEFAULT NULL AFTER `region`";
    }
    if (!$columnExists('telegram_users', 'preferred_sizes')) {
        $alterQueries[] = "ADD COLUMN `preferred_sizes` TEXT DEFAULT NULL AFTER `preferred_categories`";
    }
    if (!$columnExists('telegram_users', 'onboard_step')) {
        $alterQueries[] = "ADD COLUMN `onboard_step` INT NOT NULL DEFAULT 0 AFTER `current_state`";
    }

    if (!empty($alterQueries)) {
        $query = "ALTER TABLE `telegram_users` " . implode(", ", $alterQueries);
        $db->exec($query);
    }

    // 3. Create `bot_activities` table
    $db->exec("CREATE TABLE IF NOT EXISTS `bot_activities` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `chat_id` BIGINT NOT NULL,
        `messenger_type` ENUM('telegram', 'bale', 'rubika') NOT NULL COMMENT 'پیام‌رسان مبدا',
        `event_type` VARCHAR(50) NOT NULL COMMENT 'start, order_track, stock_check, profile_update, etc.',
        `description` TEXT DEFAULT NULL COMMENT 'توضیحات رویداد',
        `details` TEXT DEFAULT NULL COMMENT 'JSON جزئیات بیشتر',
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY `idx_chat_id` (`chat_id`),
        KEY `idx_event_type` (`event_type`),
        KEY `idx_created_at` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    echo json_encode([
        'success' => true,
        'message' => 'مهاجرت دیتابیس با موفقیت انجام شد. تمام ستون‌ها و جدول‌های مورد نیاز جهت CRM و مانیتورینگ ایجاد شدند. ✅'
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString()
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
}
