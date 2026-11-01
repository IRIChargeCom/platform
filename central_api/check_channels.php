<?php
// central_api/check_channels.php
ini_set('display_errors', 1);
error_reporting(E_ALL);
header("Content-Type: text/plain; charset=UTF-8");

require_once 'config/config.php';
require_once 'config/Database.php';

$database = new Database();
$db = $database->getConnection();

$providedKey = $_GET['key'] ?? '';
if ($providedKey !== UI_API_KEY) {
    http_response_code(403);
    echo "Access Denied\n";
    exit;
}

echo "==================================================\n";
echo "MESSENGER QUEUE DIAGNOSTICS & SYSTEM CONFIG\n";
echo "==================================================\n\n";

echo "=== Bot Config ===\n";
echo "Telegram Bot: " . (defined('TELEGRAM_BOT_USERNAME') ? TELEGRAM_BOT_USERNAME : 'Not Defined') . "\n";
echo "Bale Bot: " . (defined('BALE_BOT_USERNAME') ? BALE_BOT_USERNAME : 'Not Defined') . "\n";
echo "Rubika Bot: " . (defined('RUBIKA_BOT_USERNAME') ? RUBIKA_BOT_USERNAME : 'Not Defined') . "\n\n";

echo "=== Telegram Channels in DB ===\n";
try {
    $stmt = $db->query("SELECT id, name, chat_id, is_active, messenger_type, allowed_categories, price_policy FROM telegram_channels");
    $channels = $stmt->fetchAll(PDO::FETCH_ASSOC);
    print_r($channels);
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}

echo "\n=== Last 15 Queue Items (All Messengers) ===\n";
try {
    $stmt = $db->query("
        SELECT q.id, q.sku, q.action, q.status, q.error_message, c.name as channel_name, c.messenger_type, q.created_at
        FROM messenger_queue q 
        LEFT JOIN telegram_channels c ON q.channel_id = c.id 
        ORDER BY q.id DESC 
        LIMIT 15
    ");
    $queue = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($queue as $item) {
        echo sprintf(
            "ID: %d | SKU: %s | Action: %s | Status: %s | Channel: %s (%s) | Created: %s\n",
            $item['id'],
            $item['sku'],
            $item['action'],
            $item['status'],
            $item['channel_name'],
            $item['messenger_type'],
            $item['created_at']
        );
        if (!empty($item['error_message'])) {
            echo "   ⚠️ ERROR: " . $item['error_message'] . "\n";
        }
        echo "--------------------------------------------------\n";
    }
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
?>
