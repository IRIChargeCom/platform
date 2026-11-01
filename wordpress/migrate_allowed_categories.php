<?php
// migrate_allowed_categories.php
require_once 'central_api/config/config.php';
require_once 'central_api/config/Database.php';

header('Content-Type: text/plain; charset=utf-8');

try {
    $database = new Database();
    $db = $database->getConnection();

    echo "شروع افزودن ستون allowed_categories...\n";

    $checkCol = $db->query("SHOW COLUMNS FROM `roles` LIKE 'allowed_categories'");
    if (!$checkCol->fetch()) {
        $db->exec("ALTER TABLE `roles` ADD COLUMN `allowed_categories` text COMMENT 'JSON array of allowed category IDs' DEFAULT NULL");
        echo "- ستون allowed_categories به جدول roles اضافه شد.\n";
    } else {
        echo "- ستون allowed_categories از قبل وجود دارد.\n";
    }

    echo "پایان عملیات.";

} catch (PDOException $e) {
    echo "خطا: " . $e->getMessage();
}
?>
