<?php
$_SERVER['HTTP_HOST'] = '127.0.0.1';
require_once 'config/config.php';
require_once 'config/Database.php';

$database = new Database();
$db = $database->getConnection();

echo "MESSENGER QUEUE ITEMS:\n";
$q = $db->query("SELECT id, channel_id, sku, action, status, attempts, error_message, created_at FROM messenger_queue ORDER BY id DESC LIMIT 5");
while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
    echo "ID: {$row['id']} | Channel ID: {$row['channel_id']} | SKU: {$row['sku']} | Action: {$row['action']} | Status: {$row['status']} | Attempts: {$row['attempts']} | Error: {$row['error_message']} | Created: {$row['created_at']}\n";
}
?>
