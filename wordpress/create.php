<?php
// create_telegram_referrals_tables.php
// این اسکریپت جداول مورد نیاز برای سیستم ارجاع و جوایز ربات تلگرام را ایجاد می‌کند.

require_once 'central_api/config/config.php';
require_once 'central_api/config/Database.php';

try {
    $database = new Database();
    $db = $database->getConnection();

    echo "<h1>Telegram Referrals & Rewards Tables Installation</h1>";

    // 1. Create telegram_referrals table
    $sqlReferrals = "CREATE TABLE IF NOT EXISTS telegram_referrals (
        id INT AUTO_INCREMENT PRIMARY KEY,
        referrer_chat_id BIGINT NOT NULL COMMENT 'شناسه کاربر معرف',
        referred_chat_id BIGINT NOT NULL UNIQUE COMMENT 'شناسه کاربر دعوت شده (یکتا)',
        product_id INT NULL COMMENT 'شناسه محصول ارجاع شده در صورت وجود',
        status ENUM('pending', 'completed') DEFAULT 'pending' COMMENT 'وضعیت ارجاع',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        completed_at TIMESTAMP NULL ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_referrer (referrer_chat_id),
        INDEX idx_referred (referred_chat_id),
        INDEX idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";

    $db->exec($sqlReferrals);
    echo "<p style='color:green'>✔ Table 'telegram_referrals' created or already exists.</p>";

    // 2. Create telegram_rewards table
    $sqlRewards = "CREATE TABLE IF NOT EXISTS telegram_rewards (
        id INT AUTO_INCREMENT PRIMARY KEY,
        chat_id BIGINT NOT NULL COMMENT 'شناسه کاربر دریافت‌کننده جایزه',
        reward_level INT NOT NULL COMMENT 'سطح جایزه (5، 10، 20، 40 دعوت)',
        coupon_code VARCHAR(50) NOT NULL UNIQUE COMMENT 'کد تخفیف صادر شده در ووکامرس',
        amount VARCHAR(50) NOT NULL COMMENT 'مبلغ یا درصد تخفیف',
        details TEXT NULL COMMENT 'توضیحات بیشتر جایزه',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_reward_chat (chat_id),
        INDEX idx_reward_level (reward_level)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";

    $db->exec($sqlRewards);
    echo "<p style='color:green'>✔ Table 'telegram_rewards' created or already exists.</p>";

    echo "<h3>Done! Tables created successfully. You can now delete this file.</h3>";

} catch (PDOException $e) {
    echo "<h3 style='color:red'>Error: " . $e->getMessage() . "</h3>";
}
?>
