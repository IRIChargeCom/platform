<?php
/**
 * Debug Script for AI Service
 * این اسکریپت را مستقیماً در مرورگر اجرا کنید تا ببینیم مشکل از کجاست.
 * آدرس اجرا: https://1dafe.ir/central_api/api/debug_ai.php
 */

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

header("Content-Type: text/html; charset=UTF-8");

echo "<h1>AI Service Debugger</h1>";

// 1. Check Config
echo "<h2>1. Checking Configuration</h2>";
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../services/AIService.php';

// This diagnostic endpoint can trigger billable AI requests, so require the existing UI API key.
$debugSubmittedKey = $_SERVER['HTTP_X_API_KEY'] ?? $_GET['api_key'] ?? $_POST['api_key'] ?? '';
if (!defined('UI_API_KEY') || !is_string($debugSubmittedKey) || !hash_equals(UI_API_KEY, $debugSubmittedKey)) {
    http_response_code(401);
    echo json_encode(["message" => "Unauthorized: Invalid or missing API Key."]);
    exit();
}

$activeProvider = defined('AI_PROVIDER') ? strtolower(trim(AI_PROVIDER)) : 'gemini';

echo "<ul>";
echo "<li><strong>Active AI Provider:</strong> " . htmlspecialchars($activeProvider) . "</li>";
echo "<li><strong>Atria API Key:</strong> " . (defined('ATRIA_API_KEY') && !empty(ATRIA_API_KEY) ? "Configured" : "<span style='color:red'>MISSING</span>") . "</li>";
echo "<li><strong>Atria API URL:</strong> " . (defined('ATRIA_API_URL') ? htmlspecialchars(ATRIA_API_URL) : "Not Set") . "</li>";
echo "<li><strong>Atria Model:</strong> " . (defined('ATRIA_MODEL') ? htmlspecialchars(ATRIA_MODEL) : "Not Set") . "</li>";
echo "<li><strong>Gemini API Key:</strong> " . (defined('GEMINI_API_KEY') && !empty(GEMINI_API_KEY) ? "Configured" : "<span style='color:orange'>MISSING (only required when AI_PROVIDER=gemini)</span>") . "</li>";
echo "<li><strong>Relay URL:</strong> " . (defined('GEMINI_RELAY_URL') ? htmlspecialchars(GEMINI_RELAY_URL) : "Not Set") . "</li>";
echo "<li><strong>Relay Secret:</strong> " . (defined('GEMINI_RELAY_SECRET') ? "Set" : "Not Set") . "</li>";
echo "<li><strong>Proxy Address:</strong> " . (defined('PROXY_ADDRESS') ? htmlspecialchars(PROXY_ADDRESS) : "Not Set") . "</li>";
echo "</ul>";

// 2. Test Relay Connection (Simple Ping)
echo "<h2>2. Testing AI Transport</h2>";
if ($activeProvider === 'atria') {
    if (defined('ATRIA_API_URL') && !empty(ATRIA_API_URL)) {
        $ch = curl_init(ATRIA_API_URL);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_NOBODY, true); // HEAD request
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        // HEAD may be rejected by an API endpoint even when the host is reachable.
        if (($httpCode >= 200 && $httpCode < 500) || $httpCode === 0 && $curlError === '') {
            echo "<p style='color:green'>✅ Atria endpoint is reachable (HTTP $httpCode).</p>";
        } else {
            echo "<p style='color:red'>❌ Atria endpoint is unreachable. HTTP: $httpCode. Error: " . htmlspecialchars($curlError) . "</p>";
        }
    } else {
        echo "<p style='color:red'>❌ Atria API URL is missing.</p>";
    }
} elseif (defined('GEMINI_RELAY_URL') && !empty(GEMINI_RELAY_URL)) {
    $ch = curl_init(GEMINI_RELAY_URL);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_NOBODY, true); // HEAD request
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($httpCode >= 200 && $httpCode < 500) {
        echo "<p style='color:green'>✅ Relay Server is reachable (HTTP $httpCode).</p>";
    } else {
        echo "<p style='color:red'>❌ Relay Server Unreachable. HTTP: $httpCode. Error: $curlError</p>";
        echo "<p>Check if the URL is correct and the server is up.</p>";
    }
} else {
    echo "<p>Skipping Gemini Relay test (Direct Gemini mode).</p>";
}

// 3. Test AI Generation
echo "<h2>3. Testing AI Generation</h2>";
echo "<p>Attempting to generate description for: <strong>Kafsh Melli - Model 123</strong></p>";

try {
    $aiService = new AIService();
    $description = $aiService->generateProductDescription("Kafsh Melli", "Melli", "123");
    
    echo "<div style='background:#eef; padding:10px; border:1px solid #ccf; border-radius:5px;'>";
    echo "<h3>Result (Success):</h3>";
    echo htmlspecialchars($description);
    echo "</div>";

} catch (Exception $e) {
    echo "<div style='background:#fee; padding:10px; border:1px solid #fcc; border-radius:5px;'>";
    echo "<h3>Error Occurred:</h3>";
    echo "<strong>Message:</strong> " . $e->getMessage() . "<br>";
    echo "<strong>Trace:</strong><pre>" . $e->getTraceAsString() . "</pre>";
    echo "</div>";
}
?>