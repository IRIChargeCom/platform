<?php
header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/auth_check.php';

// Authenticate our own API client
check_api_key([UI_API_KEY]);

try {
    // --- Construct the WooCommerce API URL (بدون کلید در URL) ---
    $url = rtrim(WOOCOMMERCE_API_URL, '/') . '/wp-json/wc/v3/products/categories?per_page=100&orderby=name&order=asc';

    // --- Basic Auth Header (استاندارد ووکامرس روی HTTPS) ---
    $authHeader = 'Authorization: Basic ' . base64_encode(WOOCOMMERCE_CONSUMER_KEY . ':' . WOOCOMMERCE_CONSUMER_SECRET);

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'GET');
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Accept: application/json',
        $authHeader,
    ]);

    $response_body = curl_exec($ch);
    $httpCode      = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError     = curl_error($ch);
    curl_close($ch);

    if ($curlError) {
        throw new Exception("cURL Error: " . $curlError);
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        $error_details = json_decode($response_body, true);
        $error_message = $error_details['message'] ?? "HTTP {$httpCode}";
        http_response_code(502);
        echo json_encode(["success" => false, "message" => "Failed to fetch categories from WooCommerce: " . $error_message]);
        exit();
    }

    $categories = json_decode($response_body, true);

    http_response_code(200);
    echo json_encode(["success" => true, "data" => $categories]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Internal Server Error: " . $e->getMessage()]);
}
?>