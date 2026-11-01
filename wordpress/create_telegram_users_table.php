<?php
// create_telegram_users_table.php
require_once 'central_api/config/config.php';
require_once 'central_api/config/Database.php';

try {
    $database = new Database();
    $db = $database->getConnection();

    echo "<h1>Telegram Users Table Installation</h1>";

    $sql = "CREATE TABLE IF NOT EXISTS telegram_users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        chat_id BIGINT NOT NULL UNIQUE,
        username VARCHAR(100) NULL,
        first_name VARCHAR(100) NULL,
        last_name VARCHAR(100) NULL,
        phone_number VARCHAR(20) NULL,
        
        user_type ENUM('retail', 'wholesale') DEFAULT 'retail' COMMENT 'نوع مشتری',
        is_verified TINYINT(1) DEFAULT 0 COMMENT 'تایید شده برای دسترسی عمده',
        
        current_state VARCHAR(50) DEFAULT 'start' COMMENT 'وضعیت فعلی کاربر در منو',
        state_data TEXT NULL COMMENT 'داده‌های موقت جیسون برای مراحل ویزارد',
        
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";

    $db->exec($sql);
    echo "<p style='color:green'>✔ Table 'telegram_users' created or already exists.</p>";
    
    // Add index for fast lookup
    try {
        $db->exec("CREATE INDEX idx_tg_chat_id ON telegram_users(chat_id)");
    } catch (Exception $e) { /* Index might exist */ }

    echo "<h3>Done! You can now delete this file.</h3>";

} catch (PDOException $e) {
    echo "<h3 style='color:red'>Error: " . $e->getMessage() . "</h3>";
}
?>