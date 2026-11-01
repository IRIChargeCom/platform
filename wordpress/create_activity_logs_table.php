<?php
// create_activity_logs_table.php
require_once 'central_api/config/config.php';
require_once 'central_api/config/Database.php';

try {
    $database = new Database();
    $db = $database->getConnection();

    echo "<h1>Creating Activity Logs Table</h1>";

    $sql = "CREATE TABLE IF NOT EXISTS activity_logs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        action_type VARCHAR(50) NOT NULL COMMENT 'نوع فعالیت مثلا product_update',
        description TEXT NULL,
        user_id INT NULL COMMENT 'کاربر انجام دهنده',
        ip_address VARCHAR(45) NULL,
        details TEXT NULL COMMENT 'JSON جزئیات',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";

    $db->exec($sql);
    echo "<p style='color:green'>✔ Table 'activity_logs' created successfully.</p>";
    echo "<h3>Done! You can now delete this file.</h3>";

} catch (PDOException $e) {
    echo "<h3 style='color:red'>Error: " . $e->getMessage() . "</h3>";
}
?>