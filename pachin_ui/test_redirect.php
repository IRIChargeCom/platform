<?php
echo "<h2>Redirect Test</h2>";
echo "<pre>";

$urls = [
    "http://1dafe.ir/central_api/api/brands.php?id=1",
    "https://1dafe.ir/central_api/api/brands.php?id=1",
    "http://www.1dafe.ir/central_api/api/brands.php?id=1",
    "https://www.1dafe.ir/central_api/api/brands.php?id=1"
];

foreach ($urls as $url) {
    echo "=== Testing: {$url} ===\n";
    
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true); // Follow redirects
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'X-Api-Key: P@ch!n_U!_S3cr3t_K$y_2024'
    ]);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $effectiveUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    $redirectCount = curl_getinfo($ch, CURLINFO_REDIRECT_COUNT);
    
    echo "HTTP Code: {$httpCode}\n";
    echo "Redirects: {$redirectCount}\n";
    echo "Final URL: {$effectiveUrl}\n";
    echo "Response Length: " . strlen($response) . " bytes\n";
    
    if ($response) {
        $decoded = json_decode($response, true);
        if ($decoded) {
            echo "Brand Name: " . ($decoded['name'] ?? 'NOT FOUND') . "\n";
        } else {
            echo "JSON Decode Failed\n";
            echo "First 200 chars: " . substr($response, 0, 200) . "\n";
        }
    }
    
    curl_close($ch);
    echo "\n";
}

echo "</pre>";
?>
