<?php
require_once 'central_api/config/config.php';
require_once 'central_api/services/TelegramService.php';

echo "<h1>Telegram Relay Test</h1>";

// Check Config
echo "<ul>";
echo "<li>Relay URL: " . (defined('TELEGRAM_RELAY_URL') ? TELEGRAM_RELAY_URL : 'NOT SET') . "</li>";
echo "<li>Bot Token: " . (defined('TELEGRAM_BOT_TOKEN') ? substr(TELEGRAM_BOT_TOKEN, 0, 5) . '...' : 'NOT SET') . "</li>";
echo "<li>Chat ID: " . (defined('TELEGRAM_CHAT_ID') ? TELEGRAM_CHAT_ID : 'NOT SET') . "</li>";
echo "</ul>";

if (isset($_GET['send'])) {
    $telegram = new TelegramService();
    $message = "Test Message from Pachin Server at " . date("Y-m-d H:i:s") . " 🚀";
    
    echo "<p>Sending message: <strong>$message</strong></p>";
    
    $result = $telegram->sendMessage($message);
    
    echo "<pre>";
    print_r($result);
    echo "</pre>";
    
    if ($result['success']) {
        echo "<h3 style='color:green'>Success! Check your Telegram.</h3>";
    } else {
        echo "<h3 style='color:red'>Failed! Check error details above.</h3>";
    }
} else {
    echo '<a href="?send=true"><button style="padding: 10px 20px; font-size: 16px;">Send Test Message</button></a>';
}
?>