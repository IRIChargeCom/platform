<?php
// central_api/api/test_connection.php
ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/config.php';

echo "<h2>Telegram Relay Connection Test</h2>";

if (!defined('TELEGRAM_RELAY_URL')) {
    die("TELEGRAM_RELAY_URL is not defined.");
}

echo "Relay URL: " . TELEGRAM_RELAY_URL . "<br>";

$ch = curl_init(TELEGRAM_RELAY_URL);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 10); // 10 seconds timeout for test
// Send a dummy request (getMe)
$payload = json_encode(['method' => 'getMe']);

curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Content-Type: application/json',
    'X-RELAY-SECRET: ' . (defined('TELEGRAM_RELAY_SECRET') ? TELEGRAM_RELAY_SECRET : ''),
    'X-Bot-Token: ' . (defined('TELEGRAM_BOT_TOKEN') ? TELEGRAM_BOT_TOKEN : '')
]);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$error = curl_error($ch);
curl_close($ch);

if ($error) {
    echo "<h3 style='color:red'>Connection Failed!</h3>";
    echo "cURL Error: " . $error;
} else {
    echo "<h3>HTTP Status: $httpCode</h3>";
    echo "Response:<br>";
    echo "<pre>";
    print_r(json_decode($response, true));
    echo "</pre>";
    
    if ($httpCode == 200) {
        echo "<h3 style='color:green'>Connection Successful!</h3>";
    } else {
        echo "<h3 style='color:orange'>Connected but returned error status.</h3>";
    }
}
?>