<?php
// create_telegram_tables.php
// این اسکریپت جداول مورد نیاز برای سیستم تلگرام را در دیتابیس ایجاد می‌کند.

require_once 'central_api/config/config.php';
require_once 'central_api/config/Database.php';

try {
    $database = new Database();
    $db = $database->getConnection();

    echo "<h1>Telegram Tables Installation</h1>";

    // 1. Create telegram_channels table
    $sqlChannels = "CREATE TABLE IF NOT EXISTS telegram_channels (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL COMMENT 'نام داخلی کانال برای نمایش در پنل',
        chat_id VARCHAR(50) NOT NULL COMMENT 'شناسه چت یا نام کاربری کانال (مثلا @MyChannel)',
        is_active TINYINT(1) DEFAULT 1,
        description TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";

    $db->exec($sqlChannels);
    echo "<p style='color:green'>✔ Table 'telegram_channels' created or already exists.</p>";

    // 2. Create telegram_rules table
    // قوانین نگاشت: اگر محصولی ویژگی‌های خاصی داشت (مثلاً دسته X)، به کانال Y ارسال شود.
    $sqlRules = "CREATE TABLE IF NOT EXISTS telegram_rules (
        id INT AUTO_INCREMENT PRIMARY KEY,
        channel_id INT NOT NULL,
        rule_type ENUM('CATEGORY', 'SALES_TYPE', 'TAG', 'BRAND') NOT NULL COMMENT 'نوع شرط',
        rule_value VARCHAR(255) NOT NULL COMMENT 'مقدار شرط (مثلا ID دسته‌بندی یا نام تگ)',
        priority INT DEFAULT 0 COMMENT 'اولویت اجرا (بالاتر = مهم‌تر)',
        is_active TINYINT(1) DEFAULT 1,
        FOREIGN KEY (channel_id) REFERENCES telegram_channels(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";

    $db->exec($sqlRules);
    echo "<p style='color:green'>✔ Table 'telegram_rules' created or already exists.</p>";

    // 3. Add telegram_message_id column to products table (if not exists)
    // برای ذخیره شناسه پیام جهت ویرایش‌های بعدی
    // از آنجایی که ممکن است یک محصول در چند کانال ارسال شود، بهتر است یک جدول واسط داشته باشیم.
    // اما برای سادگی در فاز ۱، یک جدول لاگ ارسال می‌سازیم.

    $sqlLogs = "CREATE TABLE IF NOT EXISTS telegram_posts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        product_sku VARCHAR(50) NOT NULL,
        channel_id INT NOT NULL,
        message_id INT NOT NULL COMMENT 'شناسه پیام در تلگرام برای ویرایش',
        sent_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        last_updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (channel_id) REFERENCES telegram_channels(id) ON DELETE CASCADE,
        INDEX (product_sku)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";

    $db->exec($sqlLogs);
    echo "<p style='color:green'>✔ Table 'telegram_posts' created or already exists.</p>";

    echo "<h3>Done! You can now delete this file.</h3>";

} catch (PDOException $e) {
    echo "<h3 style='color:red'>Error: " . $e->getMessage() . "</h3>";
}
?>
