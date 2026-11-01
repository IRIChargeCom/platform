<?php
// E:\proje\my_api\central_api\api\mig_005_messenger_expansion.php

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

    // 2. Modify `telegram_channels` table
    $alterChannelQueries = [];

    if (!$columnExists('telegram_channels', 'messenger_type')) {
        $alterChannelQueries[] = "ADD COLUMN `messenger_type` ENUM('telegram', 'bale', 'eitaa', 'rubika') NOT NULL DEFAULT 'telegram' AFTER `is_active`";
    }
    if (!$columnExists('telegram_channels', 'allowed_categories')) {
        $alterChannelQueries[] = "ADD COLUMN `allowed_categories` TEXT DEFAULT NULL AFTER `messenger_type`";
    }
    if (!$columnExists('telegram_channels', 'price_policy')) {
        $alterChannelQueries[] = "ADD COLUMN `price_policy` VARCHAR(50) NOT NULL DEFAULT 'default' AFTER `allowed_categories`";
    }
    if (!$columnExists('telegram_channels', 'price_value')) {
        $alterChannelQueries[] = "ADD COLUMN `price_value` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `price_policy`";
    }
    if (!$columnExists('telegram_channels', 'caption_options')) {
        $alterChannelQueries[] = "ADD COLUMN `caption_options` TEXT DEFAULT NULL AFTER `price_value`";
    }
    if (!$columnExists('telegram_channels', 'link_type')) {
        $alterChannelQueries[] = "ADD COLUMN `link_type` VARCHAR(20) NOT NULL DEFAULT 'short' AFTER `caption_options`";
    }
    if (!$columnExists('telegram_channels', 'use_inline_keyboard')) {
        $alterChannelQueries[] = "ADD COLUMN `use_inline_keyboard` TINYINT NOT NULL DEFAULT 1 AFTER `link_type`";
    }
    if (!$columnExists('telegram_channels', 'use_watermark')) {
        $alterChannelQueries[] = "ADD COLUMN `use_watermark` TINYINT NOT NULL DEFAULT 0 AFTER `use_inline_keyboard`";
    }
    if (!$columnExists('telegram_channels', 'watermark_path')) {
        $alterChannelQueries[] = "ADD COLUMN `watermark_path` VARCHAR(255) DEFAULT NULL AFTER `use_watermark`";
    }

    if (!empty($alterChannelQueries)) {
        $query = "ALTER TABLE `telegram_channels` " . implode(", ", $alterChannelQueries);
        $db->exec($query);
    }

    // 3. Modify `telegram_posts` table
    if (!$columnExists('telegram_posts', 'messenger_type')) {
        $db->exec("ALTER TABLE `telegram_posts` ADD COLUMN `messenger_type` ENUM('telegram', 'bale', 'eitaa', 'rubika') NOT NULL DEFAULT 'telegram' AFTER `message_id`");
    }

    // 4. Modify `orders` table (for order notifications)
    if (!$columnExists('orders', 'is_notified')) {
        $db->exec("ALTER TABLE `orders` ADD COLUMN `is_notified` TINYINT NOT NULL DEFAULT 0 AFTER `current_status`");
    }

    // 5. Create `messenger_queue` table
    $db->exec("CREATE TABLE IF NOT EXISTS `messenger_queue` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `channel_id` INT NOT NULL,
        `sku` VARCHAR(50) NOT NULL,
        `action` VARCHAR(20) NOT NULL,
        `payload` TEXT DEFAULT NULL,
        `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
        `error_message` TEXT DEFAULT NULL,
        `scheduled_at` DATETIME DEFAULT NULL,
        `processed_at` DATETIME DEFAULT NULL,
        `created_at` DATETIME NOT NULL,
        KEY `idx_status_scheduled` (`status`, `scheduled_at`),
        KEY `idx_channel` (`channel_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");

    echo json_encode([
        'success' => true,
        'message' => 'مهاجرت دیتابیس با موفقیت انجام شد. تمام ستون‌ها و جدول‌های مورد نیاز ایجاد شدند.'
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString()
    ], JSON_UNESCAPED_UNICODE);
}
