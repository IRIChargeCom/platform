<?php
require_once __DIR__ . '/config/Database.php';

try {
    $database = new Database();
    $db = $database->getConnection();
    
    // Check and add 'attempts' column if missing
    $checkAttempts = $db->query("SHOW COLUMNS FROM `messenger_queue` LIKE 'attempts'");
    if ($checkAttempts->rowCount() == 0) {
        $db->exec("ALTER TABLE `messenger_queue` ADD `attempts` INT(11) NOT NULL DEFAULT '0' AFTER `error_message`");
        echo "✅ Column 'attempts' added successfully.<br>";
    } else {
        echo "ℹ️ Column 'attempts' already exists.<br>";
    }

    // Check and add 'updated_at' column if missing
    $checkUpdated = $db->query("SHOW COLUMNS FROM `messenger_queue` LIKE 'updated_at'");
    if ($checkUpdated->rowCount() == 0) {
        $db->exec("ALTER TABLE `messenger_queue` ADD `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`");
        echo "✅ Column 'updated_at' added successfully.<br>";
    } else {
        echo "ℹ️ Column 'updated_at' already exists.<br>";
    }

    echo "<br><b style='color:green;'>✔️ بروزرسانی دیتابیس با موفقیت انجام شد!</b>";

} catch (Exception $e) {
    echo "<b style='color:red;'>❌ خطا در بروزرسانی دیتابیس: </b>" . $e->getMessage();
}
