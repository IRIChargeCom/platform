<?php
// update_telegram_users_table.php
require_once 'central_api/config/config.php';
require_once 'central_api/config/Database.php';

try {
    $database = new Database();
    $db = $database->getConnection();

    echo "<h1>Updating Telegram Users Table</h1>";

    // Add 'request_wholesale' column
    try {
        $sql = "ALTER TABLE telegram_users ADD COLUMN request_wholesale TINYINT(1) DEFAULT 0 COMMENT 'درخواست دسترسی عمده'";
        $db->exec($sql);
        echo "<p style='color:green'>✔ Column 'request_wholesale' added.</p>";
    } catch (PDOException $e) {
        echo "<p style='color:orange'>⚠ Column 'request_wholesale' might already exist or error: " . $e->getMessage() . "</p>";
    }

    echo "<h3>Done! You can now delete this file.</h3>";

} catch (PDOException $e) {
    echo "<h3 style='color:red'>Error: " . $e->getMessage() . "</h3>";
}
?>