<?php
echo "<h2>Simple API Test</h2>";
echo "<pre>";

// Test 1: Direct file_get_contents
echo "=== Test 1: file_get_contents ===\n";
$url1 = "http://" . $_SERVER['HTTP_HOST'] . "/central_api/api/brands.php?id=1";
echo "URL: {$url1}\n";

$context = stream_context_create([
    'http' => [
        'header' => "X-Api-Key: P@ch!n_U!_S3cr3t_K\$y_2024\r\n"
    ]
]);

$response1 = @file_get_contents($url1, false, $context);
echo "Response:\n";
var_dump($response1);
echo "\n";

if ($response1) {
    $decoded1 = json_decode($response1, true);
    echo "Decoded:\n";
    print_r($decoded1);
}

echo "\n\n=== Test 2: cURL ===\n";
$url2 = "http://" . $_SERVER['HTTP_HOST'] . "/central_api/api/brands.php?id=1";
echo "URL: {$url2}\n";

$ch = curl_init($url2);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'X-Api-Key: P@ch!n_U!_S3cr3t_K$y_2024'
]);

$response2 = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlError = curl_error($ch);
curl_close($ch);

echo "HTTP Code: {$httpCode}\n";
echo "cURL Error: " . ($curlError ?: 'None') . "\n";
echo "Response:\n";
var_dump($response2);
echo "\n";

if ($response2) {
    $decoded2 = json_decode($response2, true);
    echo "Decoded:\n";
    print_r($decoded2);
}

echo "</pre>";
?>
