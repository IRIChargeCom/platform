<?php
/**
 * Pachin order API timing benchmark (read-only).
 * Run with: D:\xampp\php\php.exe D:\xampp\htdocs\central_api\tests\pachin_order_api_benchmark.php
 * Performs only GET requests; never prints credentials or order/customer data.
 */
ini_set('display_errors', '0');
error_reporting(E_ALL);
set_time_limit(90);

$scriptStarted = microtime(true);
$centralApiDir = dirname(__DIR__);
$configFile = $centralApiDir . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.php';

function ms(float $seconds): string {
    return number_format($seconds * 1000, 3) . ' ms';
}
function say(string $label, $value): void {
    echo str_pad($label, 57) . $value . PHP_EOL;
}
function benchmarkGet(string $label, string $url, array $resolveMap, string $hostHeader): array {
    echo PHP_EOL . '[' . $label . ']' . PHP_EOL;
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => 'GET',
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 35,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_RESOLVE => $resolveMap,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'User-Agent: Pachin-ReadOnly-Diagnostic/1.0',
            'Host: ' . $hostHeader,
        ],
    ]);

    $started = microtime(true);
    $body = curl_exec($ch);
    $totalWall = microtime(true) - $started;
    $info = curl_getinfo($ch);
    $error = curl_error($ch);
    $errno = curl_errno($ch);
    curl_close($ch);

    $decodeSeconds = 0.0;
    $decoded = null;
    if (is_string($body) && $body !== '') {
        $decodeStart = microtime(true);
        $decoded = json_decode($body, true);
        $decodeSeconds = microtime(true) - $decodeStart;
    }

    $count = is_array($decoded) && array_is_list($decoded) ? count($decoded) : null;
    say('HTTP status', (string)($info['http_code'] ?? 0));
    say('cURL error', $error !== '' ? ($errno . ': ' . $error) : '(none)');
    say('DNS/name lookup', number_format((float)($info['namelookup_time'] ?? 0), 4) . ' sec');
    say('TCP connect', number_format((float)($info['connect_time'] ?? 0), 4) . ' sec');
    say('TLS/app connect', number_format((float)($info['appconnect_time'] ?? 0), 4) . ' sec');
    say('Time to first byte (TTFB)', number_format((float)($info['starttransfer_time'] ?? 0), 4) . ' sec');
    say('cURL total', number_format((float)($info['total_time'] ?? $totalWall), 4) . ' sec');
    say('Wall time', number_format($totalWall, 4) . ' sec');
    say('Response bytes', is_string($body) ? (string)strlen($body) : '0');
    say('JSON decode time', ms($decodeSeconds));
    if ($count !== null) {
        say('Array items returned', (string)$count);
    } elseif (is_array($decoded)) {
        say('JSON response shape', 'object/associative array (not a list)');
    } else {
        say('JSON parse', 'not valid JSON or empty response');
    }

    return [
        'label' => $label,
        'http_code' => (int)($info['http_code'] ?? 0),
        'curl_errno' => $errno,
        'curl_error' => $error,
        'namelookup' => (float)($info['namelookup_time'] ?? 0),
        'connect' => (float)($info['connect_time'] ?? 0),
        'ttfb' => (float)($info['starttransfer_time'] ?? 0),
        'total' => (float)($info['total_time'] ?? $totalWall),
        'bytes' => is_string($body) ? strlen($body) : 0,
        'items' => $count,
    ];
}

function redactSafeError(string $message): string {
    // Never let URL credentials appear in an error string printed by this tool.
    return preg_replace('/(consumer_(?:key|secret)=)[^&\s]+/i', '$1[REDACTED]', $message) ?? '[error redacted]';
}

echo "PACHIN — ORDER REST API TIMING BENCHMARK (READ-ONLY)\n";
echo 'Started: ' . date('Y-m-d H:i:s') . "\n";
echo 'PHP: ' . PHP_VERSION . ' | SAPI: ' . PHP_SAPI . "\n";
echo "Safety: GET only. Does not read/write local orders, process orders, or send notifications. Credentials and response contents are not printed.\n";

try {
    if (!is_file($configFile)) {
        throw new RuntimeException('Config file not found at expected project path: ' . $configFile);
    }
    require_once $configFile;
    foreach (['WOOCOMMERCE_API_URL', 'WOOCOMMERCE_CONSUMER_KEY', 'WOOCOMMERCE_CONSUMER_SECRET'] as $constant) {
        if (!defined($constant) || constant($constant) === '') {
            throw new RuntimeException('Required config constant missing: ' . $constant);
        }
    }

    $wooBase = rtrim(WOOCOMMERCE_API_URL, '/');
    $parts = parse_url($wooBase);
    $host = (string)($parts['host'] ?? '');
    $scheme = strtolower((string)($parts['scheme'] ?? 'http'));
    if ($host === '') {
        throw new RuntimeException('Unable to parse host from WOOCOMMERCE_API_URL.');
    }
    $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    $resolveMap = ["{$host}:{$port}:127.0.0.1"];
    // Mirror the project's loopback fallback where HTTP is used.
    if ($scheme === 'https') {
        $resolveMap[] = "{$host}:80:127.0.0.1";
    }
    $auth = 'consumer_key=' . rawurlencode(WOOCOMMERCE_CONSUMER_KEY)
          . '&consumer_secret=' . rawurlencode(WOOCOMMERCE_CONSUMER_SECRET);
    $apiBase = $wooBase . '/wp-json/wc/v3';

    echo "\n====================================================================================================\n";
    echo "1. Baseline: WordPress REST index (no credentials)\n";
    echo "----------------------------------------------------------------------------------------------------\n";
    $rootUrl = $wooBase . '/wp-json/';
    $r1 = benchmarkGet('GET /wp-json/', $rootUrl, $resolveMap, $host);

    echo "\n====================================================================================================\n";
    echo "2. WooCommerce Orders API: per_page=1\n";
    echo "----------------------------------------------------------------------------------------------------\n";
    $url1 = $apiBase . '/orders?per_page=1&' . $auth;
    $r2 = benchmarkGet('GET /orders?per_page=1', $url1, $resolveMap, $host);

    echo "\n====================================================================================================\n";
    echo "3. WooCommerce Orders API: per_page=15 (same workload as order_rescue)\n";
    echo "----------------------------------------------------------------------------------------------------\n";
    $url15 = $apiBase . '/orders?per_page=15&' . $auth;
    $r3 = benchmarkGet('GET /orders?per_page=15 (run 1)', $url15, $resolveMap, $host);

    echo "\n====================================================================================================\n";
    echo "4. Repeat per_page=15 to check variability / warm request\n";
    echo "----------------------------------------------------------------------------------------------------\n";
    $r4 = benchmarkGet('GET /orders?per_page=15 (run 2)', $url15, $resolveMap, $host);

    echo "\n====================================================================================================\n";
    echo "SUMMARY\n";
    echo "----------------------------------------------------------------------------------------------------\n";
    foreach ([$r1, $r2, $r3, $r4] as $r) {
        say($r['label'], sprintf('HTTP %d | TTFB %.3fs | total %.3fs | bytes %d%s',
            $r['http_code'], $r['ttfb'], $r['total'], $r['bytes'],
            $r['items'] !== null ? ' | items ' . $r['items'] : ''));
    }
    $ratio = $r2['total'] > 0 ? $r3['total'] / $r2['total'] : 0;
    say('per_page=15 / per_page=1 total-time ratio', $ratio > 0 ? number_format($ratio, 2) . 'x' : 'n/a');
    echo "\nInterpretation hints:\n";
    echo "- If /wp-json/ and both orders calls have high TTFB, investigate general WordPress/PHP/plugin bootstrap or local server load.\n";
    echo "- If /wp-json/ is fast but the orders endpoint is slow even at per_page=1, investigate WooCommerce orders REST hooks, order-meta queries, and plugins that filter order responses.\n";
    echo "- If per_page=1 is fast and per_page=15 grows sharply, investigate cost per order / line-item / metadata in the REST response.\n";
    echo "- If the second per_page=15 call is much faster, investigate cold-start/cache variability rather than assuming a constant API cost.\n";
} catch (Throwable $e) {
    echo "\n[ERROR] " . redactSafeError($e->getMessage()) . "\n";
    exit(1);
}

echo "\nFinished: " . date('Y-m-d H:i:s') . "\n";
echo 'Total diagnostic wall time: ' . number_format(microtime(true) - $scriptStarted, 3) . " sec\n";
echo "No write requests were sent.\n";
