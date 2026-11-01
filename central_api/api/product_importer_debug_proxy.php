<?php
// central_api/api/product_importer_debug_proxy.php

ini_set('display_errors', 1);
error_reporting(E_ALL);

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Allow-Headers: Content-Type, X-Api-Key"); // Allow X-Api-Key

// Log directory
$logDir = __DIR__ . '/../logs';
if (!is_dir($logDir)) {
    mkdir($logDir, 0777, true);
}
$logFile = $logDir . '/product_importer_proxy_debug_' . date('Y-m-d') . '.log';

function log_message($message) {
    global $logFile;
    file_put_contents($logFile, date('Y-m-d H:i:s') . " - " . $message . "\n", FILE_APPEND);
}

log_message("Request received by proxy.");

// Read input from client
$input = file_get_contents("php://input");
log_message("Input from client: " . $input);

// Prepare request to actual product_importer.php
$targetUrl = API_BASE_URL_CENTRAL_API . '/product_importer.php'; // Assuming API_BASE_URL_CENTRAL_API is defined in config.php
$headers = getallheaders();

// Filter headers to send to target
$sendHeaders = [];
if (isset($headers['Content-Type'])) $sendHeaders[] = 'Content-Type: ' . $headers['Content-Type'];
if (isset($headers['X-Api-Key'])) $sendHeaders[] = 'X-Api-Key: ' . $headers['X-Api-Key'];
if (isset($headers['x-api-key'])) $sendHeaders[] = 'X-Api-Key: ' . $headers['x-api-key']; // Handle lowercase

log_message("Forwarding request to: " . $targetUrl);
log_message("Forwarding headers: " . implode(', ', $sendHeaders));

$ch = curl_init($targetUrl);
curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "POST");
curl_setopt($ch, CURLOPT_POSTFIELDS, $input);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, $sendHeaders);

$response = curl_exec($ch);
$httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curl_error = curl_error($ch);
curl_close($ch);

log_message("Response from target API (HTTP $httpcode): " . $response);
if ($curl_error) {
    log_message("cURL Error: " . $curl_error);
}

// Forward the response back to the client
http_response_code($httpcode);
echo $response;

log_message("Proxy finished.");
?>
