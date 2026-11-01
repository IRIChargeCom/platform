<?php
/**
 * Atria API Timing Test
 *
 * Purpose:
 * - Measure each stage of an Atria API request.
 * - Does not modify Pachin production code.
 * - Uses the existing Pachin AI configuration.
 */

declare(strict_types=1);

header('Content-Type: text/plain; charset=utf-8');

$testStartedAt = microtime(true);

echo "=== Pachin Atria Timing Test ===\n\n";

/*
 * Load the existing Pachin configuration.
 */
$configPath = dirname(__DIR__) . '/config/config.php';

$stepStartedAt = microtime(true);

if (!file_exists($configPath)) {
    echo "ERROR: Config file not found:\n";
    echo $configPath . "\n";
    exit(1);
}

require_once $configPath;

$configLoadTime = microtime(true) - $stepStartedAt;

echo "[1] Config loaded: " . number_format($configLoadTime, 4) . " sec\n";

/*
 * Read existing Atria configuration.
 */
if (!defined('ATRIA_API_KEY') || !ATRIA_API_KEY) {
    echo "ERROR: ATRIA_API_KEY is not configured.\n";
    exit(1);
}

$apiUrl = defined('ATRIA_API_URL')
    ? ATRIA_API_URL
    : 'https://api.atria-asi.ai/v1/chat/completions';

$model = defined('ATRIA_MODEL')
    ? ATRIA_MODEL
    : 'Atria-Dawn-Preview';

echo "[2] Provider: Atria\n";
echo "[3] Model: " . $model . "\n";
echo "[4] API URL: " . $apiUrl . "\n\n";

/*
 * Test prompt.
 *
 * Keep this intentionally small.
 * We are testing network/API latency, not the full Pachin prompt.
 */
$stepStartedAt = microtime(true);

$payload = [
    'model' => $model,
    'messages' => [
        [
            'role' => 'user',
            'content' => 'پاسخ بده: اتصال Atria موفق است.'
        ]
    ],
    'temperature' => 0.2,
];

$jsonPayload = json_encode(
    $payload,
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
);

if ($jsonPayload === false) {
    echo "ERROR: Could not encode request JSON.\n";
    exit(1);
}

$payloadPrepareTime = microtime(true) - $stepStartedAt;

echo "[5] Payload prepared: " . number_format($payloadPrepareTime, 4) . " sec\n";

/*
 * Prepare cURL.
 */
$stepStartedAt = microtime(true);

$ch = curl_init($apiUrl);

if ($ch === false) {
    echo "ERROR: Could not initialize cURL.\n";
    exit(1);
}

curl_setopt_array($ch, [
    CURLOPT_POST => true,

    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'Authorization: Bearer ' . ATRIA_API_KEY,
        'Accept: application/json',
    ],

    CURLOPT_POSTFIELDS => $jsonPayload,

    /*
     * Connection timeout:
     * Maximum time allowed to establish the connection.
     */
    CURLOPT_CONNECTTIMEOUT => 15,

    /*
     * Total request timeout.
     */
    CURLOPT_TIMEOUT => 120,

    CURLOPT_RETURNTRANSFER => true,

    CURLOPT_HEADER => false,
]);

$curlSetupTime = microtime(true) - $stepStartedAt;

echo "[6] cURL prepared: " . number_format($curlSetupTime, 4) . " sec\n";

/*
 * Start the actual Atria request.
 */
echo "\n--- Sending request to Atria ---\n";

$requestStartedAt = microtime(true);

$response = curl_exec($ch);

$requestFinishedAt = microtime(true);

$requestTime = $requestFinishedAt - $requestStartedAt;

$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$totalCurlTime = curl_getinfo($ch, CURLINFO_TOTAL_TIME);
$namelookupTime = curl_getinfo($ch, CURLINFO_NAMELOOKUP_TIME);
$connectTime = curl_getinfo($ch, CURLINFO_CONNECT_TIME);
$pretransferTime = curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME);
$starttransferTime = curl_getinfo($ch, CURLINFO_STARTTRANSFER_TIME);
$downloadSize = curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD);

$curlErrorNo = curl_errno($ch);
$curlError = curl_error($ch);

curl_close($ch);

echo "\n--- Network Timing ---\n";

echo "DNS lookup:        " . number_format($namelookupTime, 4) . " sec\n";
echo "Connection:        " . number_format($connectTime, 4) . " sec\n";
echo "Pre-transfer:      " . number_format($pretransferTime, 4) . " sec\n";
echo "Time to first byte:" . number_format($starttransferTime, 4) . " sec\n";
echo "Total cURL time:   " . number_format($totalCurlTime, 4) . " sec\n";
echo "Measured request:  " . number_format($requestTime, 4) . " sec\n";
echo "HTTP status:       " . $httpCode . "\n";
echo "Response size:     " . number_format((float)$downloadSize) . " bytes\n";

if ($curlErrorNo !== 0) {
    echo "\n--- cURL ERROR ---\n";
    echo "Error #" . $curlErrorNo . ": " . $curlError . "\n";

    $totalTime = microtime(true) - $testStartedAt;

    echo "\nTotal test time: " . number_format($totalTime, 4) . " sec\n";

    exit(1);
}

if ($response === false) {
    echo "\nERROR: Empty response from Atria.\n";
    exit(1);
}

/*
 * Decode response.
 */
$stepStartedAt = microtime(true);

$decoded = json_decode($response, true);

$jsonDecodeTime = microtime(true) - $stepStartedAt;

echo "\n[7] JSON decode: " . number_format($jsonDecodeTime, 4) . " sec\n";

if (json_last_error() !== JSON_ERROR_NONE) {
    echo "JSON ERROR: " . json_last_error_msg() . "\n";

    echo "\n--- Raw response ---\n";
    echo substr($response, 0, 2000) . "\n";

    exit(1);
}

/*
 * Extract response text.
 */
$stepStartedAt = microtime(true);

$answer = $decoded['choices'][0]['message']['content'] ?? null;

$extractTime = microtime(true) - $stepStartedAt;

echo "[8] Response extraction: " . number_format($extractTime, 4) . " sec\n";

echo "\n--- Atria Result ---\n";

if ($answer !== null) {
    echo $answer . "\n";
} else {
    echo "WARNING: Could not find choices[0].message.content\n";
    echo "\nResponse structure:\n";
    print_r($decoded);
}

/*
 * Final timing.
 */
$totalTime = microtime(true) - $testStartedAt;

echo "\n=== FINAL TIMING ===\n";
echo "Config loading:    " . number_format($configLoadTime, 4) . " sec\n";
echo "Payload prepare:   " . number_format($payloadPrepareTime, 4) . " sec\n";
echo "cURL setup:        " . number_format($curlSetupTime, 4) . " sec\n";
echo "Atria request:     " . number_format($requestTime, 4) . " sec\n";
echo "JSON decode:       " . number_format($jsonDecodeTime, 4) . " sec\n";
echo "Response extract:  " . number_format($extractTime, 4) . " sec\n";
echo "-----------------------------\n";
echo "TOTAL TEST TIME:   " . number_format($totalTime, 4) . " sec\n";

echo "\n=== END ===\n";