<?php
// update_telegram_users_blocked.php
require_once 'central_api/config/config.php';
require_once 'central_api/config/Database.php';

try {
    $database = new Database();
    $db = $database->getConnection();

    echo "<h1>Adding 'is_blocked' to Telegram Users</h1>";

    try {
        $sql = "ALTER TABLE telegram_users ADD COLUMN is_blocked TINYINT(1) DEFAULT 0 COMMENT 'کاربر مسدود شده'";
        $db->exec($sql);
        echo "<p style='color:green'>✔ Column 'is_blocked' added.</p>";
    } catch (PDOException $e) {
        echo "<p style='color:orange'>⚠ Column 'is_blocked' might already exist or error: " . $e->getMessage() . "</p>";
    }

    echo "<h3>Done! You can now delete this file.</h3>";

} catch (PDOException $e) {
    echo "<h3 style='color:red'>Error: " . $e->getMessage() . "</h3>";
}
?>