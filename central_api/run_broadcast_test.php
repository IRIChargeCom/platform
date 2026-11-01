<?php
// run_broadcast_test.php
$_SERVER['HTTP_HOST'] = '127.0.0.1';
require_once 'config/config.php';

$url = "http://127.0.0.1/central_api/api/telegram_broadcast.php?api_key=" . UI_API_KEY;
$payload = json_encode([
    'sku' => 'ZYT-59-30-2627',
    'force_resend' => true
]);

echo "Triggering manual broadcast for SKU ZYT-59-30-2627...\n";

$ch = curl_init($url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Content-Type: application/json',
    'X-Api-Key: ' . UI_API_KEY
]);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$error = curl_error($ch);
curl_close($ch);

echo "HTTP Code: $httpCode\n";
if ($error) {
    echo "cURL Error: $error\n";
} else {
    echo "Response:\n$response\n";
}
?>
