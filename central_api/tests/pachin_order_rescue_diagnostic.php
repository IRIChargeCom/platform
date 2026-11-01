<?php
/**
 * Pachin Order Rescue Diagnostic (READ-ONLY)
 *
 * Run from PowerShell:
 *   D:\xampp\php\php.exe D:\xampp\htdocs\central_api\tests\pachin_order_rescue_diagnostic.php
 *
 * This script performs exactly one read-only WooCommerce GET request for the
 * latest 15 orders, then only SELECT/EXPLAIN/information_schema queries locally.
 * It does NOT run cron_master.php, create/update orders, adjust stock, enqueue
 * print jobs, send notifications, or mutate any queue/table.
 * It deliberately never prints API credentials, customer names, addresses,
 * phone numbers, emails, or full order payloads.
 */

ini_set('display_errors', '1');
error_reporting(E_ALL);
set_time_limit(90);

$startedAt = microtime(true);
$centralApiDir = dirname(__DIR__);
$sectionLine = str_repeat('=', 100);

function ms(float $seconds): string {
    return number_format($seconds * 1000, 3) . ' ms';
}
function elapsedSince(float $start): float {
    return microtime(true) - $start;
}
function section(string $title): void {
    global $sectionLine;
    echo "\n{$sectionLine}\n{$title}\n" . str_repeat('-', 100) . "\n";
}
function out(string $label, $value): void {
    if (is_bool($value)) $value = $value ? 'yes' : 'no';
    if ($value === null) $value = 'NULL';
    if (is_array($value) || is_object($value)) $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    echo str_pad($label, 61) . (string)$value . "\n";
}
function runStage(string $label, callable $fn) {
    $start = microtime(true);
    try {
        $result = $fn();
        out('[ OK ] ' . $label, ms(elapsedSince($start)));
        return $result;
    } catch (Throwable $e) {
        out('[FAIL] ' . $label, get_class($e) . ': ' . $e->getMessage() . ' (' . ms(elapsedSince($start)) . ')');
        return null;
    }
}
function ident(string $name): string {
    return '`' . str_replace('`', '``', $name) . '`';
}

$report = [
    'generated_at' => date('Y-m-d H:i:s'),
    'php_version' => PHP_VERSION,
    'checks' => [],
    'woo_get' => [],
    'recent_orders' => [],
    'missing_skus' => [],
];

echo "PACHIN — ORDER_RESCUE DIAGNOSTIC (READ-ONLY)\n";
echo 'Started: ' . date('Y-m-d H:i:s') . "\n";
echo 'PHP: ' . PHP_VERSION . ' | SAPI: ' . PHP_SAPI . "\n";
echo "Safety: one read-only WooCommerce GET + local SELECT/EXPLAIN only. No order processing or notifications.\n";

section('1. Load project config and connect to MariaDB');
runStage('Load config.php', function () use ($centralApiDir) {
    require_once $centralApiDir . '/config/config.php';
    return true;
});
runStage('Load Database.php', function () use ($centralApiDir) {
    require_once $centralApiDir . '/config/Database.php';
    return true;
});
$db = runStage('Open PDO connection using project Database class', function () {
    $database = new Database();
    return $database->getConnection();
});
if (!$db instanceof PDO) {
    echo "\nFATAL: Could not connect to the project database. Remaining tests skipped.\n";
    exit(1);
}
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$dbInfo = runStage('Read server version and schema', function () use ($db) {
    return $db->query('SELECT VERSION() AS server_version, DATABASE() AS schema_name, @@hostname AS server_host')->fetch();
});
if (is_array($dbInfo)) {
    out('MariaDB/MySQL version', $dbInfo['server_version'] ?? 'unknown');
    out('Schema', $dbInfo['schema_name'] ?? 'unknown');
    out('DB host name', $dbInfo['server_host'] ?? 'unknown');
    $report['database'] = $dbInfo;
}

section('2. Load the same services used by order_rescue and time constructors');
$requiredFiles = [
    'WooCommerceService.php' => $centralApiDir . '/services/WooCommerceService.php',
    'OrderService.php' => $centralApiDir . '/services/OrderService.php',
    'OrderNotificationService.php' => $centralApiDir . '/services/OrderNotificationService.php',
];
foreach ($requiredFiles as $name => $path) {
    runStage('Require ' . $name . ' and its dependencies', function () use ($path) {
        if (!is_file($path)) throw new RuntimeException('File not found: ' . $path);
        require_once $path;
        return true;
    });
}

$orderService = runStage('Construct OrderService (constructor only)', function () use ($db) {
    return new OrderService($db);
});
$orderNotifier = runStage('Construct OrderNotificationService (does not notify)', function () use ($db) {
    return new OrderNotificationService($db);
});
$wooService = runStage('Construct WooCommerceService (constructor only)', function () {
    return new WooCommerceService(WOOCOMMERCE_API_URL, WOOCOMMERCE_CONSUMER_KEY, WOOCOMMERCE_CONSUMER_SECRET);
});

section('3. Table sizes, exact row counts, columns, indexes, and foreign keys');
$tables = ['orders', 'order_items', 'product_variants'];
$tableExists = [];
foreach ($tables as $table) {
    $exists = runStage("Check table {$table}", function () use ($db, $table) {
        $stmt = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table');
        $stmt->execute(['table' => $table]);
        return (int)$stmt->fetchColumn() > 0;
    });
    $tableExists[$table] = $exists === true;
    if (!$tableExists[$table]) {
        out("Table {$table}", 'MISSING or not accessible');
        continue;
    }
    $status = runStage("SHOW TABLE STATUS for {$table}", function () use ($db, $table) {
        $stmt = $db->query('SHOW TABLE STATUS LIKE ' . $db->quote($table));
        return $stmt->fetch();
    });
    if (is_array($status)) {
        out("{$table} engine / estimated rows / data / indexes", implode(' | ', [
            $status['Engine'] ?? '?',
            'estimated_rows=' . ($status['Rows'] ?? '?'),
            'data_bytes=' . ($status['Data_length'] ?? '?'),
            'index_bytes=' . ($status['Index_length'] ?? '?'),
        ]));
    }
    $count = runStage("Exact COUNT(*) for {$table}", function () use ($db, $table) {
        return (int)$db->query('SELECT COUNT(*) FROM ' . ident($table))->fetchColumn();
    });
    if ($count !== null) out("{$table} exact rows", $count);

    $columns = runStage("Read column structure for {$table}", function () use ($db, $table) {
        $stmt = $db->prepare("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table ORDER BY ORDINAL_POSITION");
        $stmt->execute(['table' => $table]);
        return $stmt->fetchAll();
    });
    if (is_array($columns)) {
        foreach ($columns as $c) {
            echo '  COL ' . $table . '.' . $c['COLUMN_NAME'] . ' | ' . $c['COLUMN_TYPE'] .
                ' | nullable=' . $c['IS_NULLABLE'] . ' | key=' . ($c['COLUMN_KEY'] ?: '-') .
                ' | extra=' . ($c['EXTRA'] ?: '-') . "\n";
        }
    }

    $indexes = runStage("Read indexes for {$table}", function () use ($db, $table) {
        return $db->query('SHOW INDEX FROM ' . ident($table))->fetchAll();
    });
    if (is_array($indexes)) {
        foreach ($indexes as $ix) {
            echo '  IDX ' . $table . '.' . $ix['Key_name'] .
                ' | seq=' . $ix['Seq_in_index'] .
                ' | col=' . $ix['Column_name'] .
                ' | unique=' . (((int)$ix['Non_unique'] === 0) ? 'yes' : 'no') .
                ' | cardinality=' . ($ix['Cardinality'] ?? '?') . "\n";
        }
    }
}

$foreignKeys = runStage('Read all foreign keys from order_items', function () use ($db) {
    $sql = "SELECT CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY CONSTRAINT_NAME, ORDINAL_POSITION";
    return $db->query($sql)->fetchAll();
});
if (is_array($foreignKeys)) {
    if (!$foreignKeys) out('order_items foreign keys', 'none found');
    foreach ($foreignKeys as $fk) {
        echo '  FK ' . $fk['CONSTRAINT_NAME'] . ': order_items.' . $fk['COLUMN_NAME'] .
            ' -> ' . $fk['REFERENCED_TABLE_NAME'] . '.' . $fk['REFERENCED_COLUMN_NAME'] . "\n";
    }
    $report['foreign_keys'] = $foreignKeys;
}

section('4. EXPLAIN local lookup queries used by order_rescue');
$explainQueries = [
    'order ID existence lookup' => "EXPLAIN SELECT id, is_notified FROM orders WHERE id = 0 LIMIT 1",
    'order item lookup by order_id' => "EXPLAIN SELECT id, sku, quantity FROM order_items WHERE order_id = 0",
    'product variant lookup by sku' => "EXPLAIN SELECT sku FROM product_variants WHERE sku = '__pachin_diagnostic_nonexistent_sku__' LIMIT 1",
];
foreach ($explainQueries as $label => $sql) {
    $res = runStage('EXPLAIN: ' . $label, function () use ($db, $sql) {
        return $db->query($sql)->fetchAll();
    });
    if (is_array($res)) {
        foreach ($res as $row) {
            out('  plan ' . $label, implode(' | ', [
                'table=' . ($row['table'] ?? '?'),
                'type=' . ($row['type'] ?? '?'),
                'possible_keys=' . ($row['possible_keys'] ?? 'NULL'),
                'key=' . ($row['key'] ?? 'NULL'),
                'rows=' . ($row['rows'] ?? '?'),
                'Extra=' . ($row['Extra'] ?? ''),
            ]));
        }
    }
}

section('5. ONE read-only WooCommerce GET: /orders?per_page=15 with cURL timings');
$remoteOrders = false;
$httpStatus = 0;
$curlError = '';
$curlInfo = [];
$responseBytes = 0;
$apiElapsed = null;

if (!defined('WOOCOMMERCE_API_URL') || !defined('WOOCOMMERCE_CONSUMER_KEY') || !defined('WOOCOMMERCE_CONSUMER_SECRET')) {
    out('[SKIP] WooCommerce GET', 'Missing WooCommerce configuration constants');
} elseif (!function_exists('curl_init')) {
    out('[SKIP] WooCommerce GET', 'PHP cURL extension is not available');
} else {
    $wooBase = rtrim(WOOCOMMERCE_API_URL, '/') . '/wp-json/wc/v3';
    $wooHost = (string)(parse_url(WOOCOMMERCE_API_URL, PHP_URL_HOST) ?: '');
    $scheme = (string)(parse_url(WOOCOMMERCE_API_URL, PHP_URL_SCHEME) ?: 'http');
    $wooPort = ($scheme === 'https') ? 443 : 80;
    $endpoint = $wooBase . '/orders';
    $query = 'per_page=15&consumer_key=' . urlencode(WOOCOMMERCE_CONSUMER_KEY) . '&consumer_secret=' . urlencode(WOOCOMMERCE_CONSUMER_SECRET);
    $requestUrl = $endpoint . '?' . $query;

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $requestUrl);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'GET');
    // Matches current WooCommerceService.php transport settings for a fair timing comparison.
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Accept: application/json',
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/124.0.0.0 Safari/537.36',
        'Host: ' . $wooHost,
    ]);
    if ($wooHost !== '' && strtolower($wooHost) !== 'localhost' && !filter_var($wooHost, FILTER_VALIDATE_IP)) {
        curl_setopt($ch, CURLOPT_RESOLVE, [
            "{$wooHost}:{$wooPort}:127.0.0.1",
            "{$wooHost}:80:127.0.0.1",
        ]);
    }
    $apiStart = microtime(true);
    $response = curl_exec($ch);
    $apiElapsed = elapsedSince($apiStart);
    $curlInfo = curl_getinfo($ch);
    $httpStatus = (int)($curlInfo['http_code'] ?? 0);
    $curlError = curl_error($ch);
    $responseBytes = is_string($response) ? strlen($response) : 0;
    curl_close($ch);

    out('[HTTP] GET /orders?per_page=15', ms($apiElapsed));
    out('HTTP status', $httpStatus);
    out('cURL error', $curlError !== '' ? $curlError : '(none)');
    out('Response bytes', $responseBytes);
    out('cURL name lookup', number_format((float)($curlInfo['namelookup_time'] ?? 0), 4) . ' sec');
    out('cURL connect time', number_format((float)($curlInfo['connect_time'] ?? 0), 4) . ' sec');
    out('cURL TLS/app-connect time', number_format((float)($curlInfo['appconnect_time'] ?? 0), 4) . ' sec');
    out('cURL time to first byte', number_format((float)($curlInfo['starttransfer_time'] ?? 0), 4) . ' sec');
    out('cURL total time', number_format((float)($curlInfo['total_time'] ?? $apiElapsed), 4) . ' sec');
    out('Remote IP', $curlInfo['primary_ip'] ?? 'unknown');
    // Never print request URL; credentials are query parameters in the existing project configuration.

    $report['woo_get'] = [
        'elapsed_seconds' => round($apiElapsed, 4),
        'http_status' => $httpStatus,
        'curl_error' => $curlError,
        'response_bytes' => $responseBytes,
        'name_lookup_seconds' => (float)($curlInfo['namelookup_time'] ?? 0),
        'connect_seconds' => (float)($curlInfo['connect_time'] ?? 0),
        'appconnect_seconds' => (float)($curlInfo['appconnect_time'] ?? 0),
        'ttfb_seconds' => (float)($curlInfo['starttransfer_time'] ?? 0),
        'total_seconds' => (float)($curlInfo['total_time'] ?? $apiElapsed),
        'remote_ip' => $curlInfo['primary_ip'] ?? null,
    ];

    if ($response !== false && $httpStatus >= 200 && $httpStatus < 300) {
        $decodeStart = microtime(true);
        $decoded = json_decode($response, true);
        $jsonError = json_last_error_msg();
        out('JSON decode time', ms(elapsedSince($decodeStart)));
        if (is_array($decoded) && (array_is_list($decoded) || $decoded === [])) {
            $remoteOrders = $decoded;
            out('Orders returned by WooCommerce', count($remoteOrders));
        } else {
            out('JSON response shape', 'Unexpected (not an orders list); json_error=' . $jsonError);
        }
    } else {
        out('Orders payload analysis', 'skipped because GET failed or returned non-2xx');
    }
}

section('6. Read-only comparison: returned WooCommerce orders vs local orders table');
$missingLocalOrders = [];
$notifiedPendingOrders = [];
$distinctSkus = [];
$skuOccurrences = [];
$blankSkuOccurrences = [];

if (is_array($remoteOrders)) {
    $localCheckStmt = null;
    if ($tableExists['orders']) {
        $localCheckStmt = $db->prepare('SELECT id, is_notified FROM orders WHERE id = :id LIMIT 1');
    }
    $localCheckTotalStart = microtime(true);
    $localCheckSum = 0.0;
    $comparisonRows = [];

    foreach ($remoteOrders as $rawOrder) {
        if (!is_array($rawOrder) || !isset($rawOrder['id'])) continue;
        $orderId = (string)$rawOrder['id'];
        $local = false;
        $oneCheckStart = microtime(true);
        if ($localCheckStmt) {
            $localCheckStmt->execute(['id' => $orderId]);
            $local = $localCheckStmt->fetch(PDO::FETCH_ASSOC);
        }
        $checkElapsed = elapsedSince($oneCheckStart);
        $localCheckSum += $checkElapsed;
        $lineItems = is_array($rawOrder['line_items'] ?? null) ? $rawOrder['line_items'] : [];
        $lineSkuList = [];
        foreach ($lineItems as $li) {
            if (!is_array($li)) continue;
            $sku = trim((string)($li['sku'] ?? ''));
            if ($sku === '') {
                $blankSkuOccurrences[] = [
                    'order_id' => $orderId,
                    'line_item_id' => $li['id'] ?? null,
                    'product_id' => $li['product_id'] ?? null,
                    'variation_id' => $li['variation_id'] ?? null,
                ];
                continue;
            }
            $distinctSkus[$sku] = true;
            $skuOccurrences[$sku][] = [
                'order_id' => $orderId,
                'line_item_id' => $li['id'] ?? null,
                'product_id' => $li['product_id'] ?? null,
                'variation_id' => $li['variation_id'] ?? null,
            ];
            $lineSkuList[] = $sku;
        }
        $exists = is_array($local);
        $isNotified = $exists ? (int)($local['is_notified'] ?? 0) : null;
        $row = [
            'order_id' => $orderId,
            'status' => $rawOrder['status'] ?? 'unknown',
            'date_created' => $rawOrder['date_created'] ?? null,
            'line_items_count' => count($lineItems),
            'local_exists' => $exists,
            'local_is_notified' => $isNotified,
            'local_check_ms' => round($checkElapsed * 1000, 3),
            'skus' => array_values(array_unique($lineSkuList)),
        ];
        $comparisonRows[] = $row;
        $report['recent_orders'][] = $row;
        if (!$exists) $missingLocalOrders[] = $orderId;
        elseif ($isNotified === 0) $notifiedPendingOrders[] = $orderId;
    }
    out('Orders compared', count($comparisonRows));
    out('Total local SELECT time for order-ID checks', ms($localCheckSum));
    out('Whole comparison loop wall time', ms(elapsedSince($localCheckTotalStart)));
    out('Woo orders missing locally (would enter rescue branch)', count($missingLocalOrders));
    out('Existing local orders with is_notified=0', count($notifiedPendingOrders));
    out('Distinct non-empty SKUs found in Woo order line_items', count($distinctSkus));
    out('Line items with blank/missing SKU', count($blankSkuOccurrences));
    if ($blankSkuOccurrences) {
        echo "BLANK SKU DETAILS (Woo line items with no SKU):\n";
        foreach (array_slice($blankSkuOccurrences, 0, 30) as $blank) {
            echo '  order=' . $blank['order_id'] . ' | line_item_id=' . ($blank['line_item_id'] ?? '?') .
                ' | product_id=' . ($blank['product_id'] ?? '?') . ' | variation_id=' . ($blank['variation_id'] ?? '?') . "\n";
        }
    }

    echo "\nRECENT ORDER SUMMARY (no customer fields):\n";
    foreach ($comparisonRows as $row) {
        echo '  order=' . $row['order_id'] .
            ' | status=' . $row['status'] .
            ' | created=' . ($row['date_created'] ?? '?') .
            ' | line_items=' . $row['line_items_count'] .
            ' | local_exists=' . ($row['local_exists'] ? 'yes' : 'no') .
            ' | is_notified=' . ($row['local_is_notified'] === null ? 'n/a' : $row['local_is_notified']) .
            ' | local_check=' . $row['local_check_ms'] . 'ms' . "\n";
        foreach ($row['skus'] as $sku) {
            echo '    sku=' . $sku . "\n";
        }
    }

    // Match every distinct SKU from the Woo response against product_variants.sku.
    $knownSkus = [];
    $allSkuValues = array_keys($distinctSkus);
    if ($tableExists['product_variants'] && $allSkuValues) {
        $skuLookupStart = microtime(true);
        foreach (array_chunk($allSkuValues, 150) as $skuChunk) {
            $holders = implode(',', array_fill(0, count($skuChunk), '?'));
            $stmt = $db->prepare('SELECT sku FROM product_variants WHERE sku IN (' . $holders . ')');
            $stmt->execute($skuChunk);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $knownSku) $knownSkus[(string)$knownSku] = true;
        }
        out('Batch lookup of Woo order SKUs in product_variants', ms(elapsedSince($skuLookupStart)));
    }
    $missingSkuNames = [];
    foreach ($allSkuValues as $sku) {
        if (!isset($knownSkus[$sku])) $missingSkuNames[] = $sku;
    }
    out('Non-empty Woo line-item SKUs absent from product_variants', count($missingSkuNames));
    if ($missingSkuNames) {
        echo "MISSING SKU DETAILS (these may explain the order_items foreign-key failure):\n";
        foreach (array_slice($missingSkuNames, 0, 50) as $sku) {
            $orderIdsForSku = array_values(array_unique(array_map(
                static fn($occurrence) => (string)$occurrence['order_id'],
                $skuOccurrences[$sku] ?? []
            )));
            echo '  sku=' . $sku . ' | orders=' . implode(',', $orderIdsForSku) . "\n";
            $report['missing_skus'][] = ['sku' => $sku, 'order_ids' => $orderIdsForSku];
        }
        if (count($missingSkuNames) > 50) echo '  ... truncated; ' . (count($missingSkuNames) - 50) . " more missing SKUs\n";
    } else {
        out('Missing SKU detail', 'none among returned non-empty SKUs');
    }
    $report['summary'] = [
        'orders_compared' => count($comparisonRows),
        'missing_local_orders' => count($missingLocalOrders),
        'local_orders_not_notified' => count($notifiedPendingOrders),
        'distinct_order_skus' => count($distinctSkus),
        'blank_sku_occurrences' => count($blankSkuOccurrences),
        'missing_skus_count' => count($missingSkuNames),
        'missing_local_order_ids' => $missingLocalOrders,
        'local_orders_not_notified_ids' => $notifiedPendingOrders,
    ];

    if ($missingLocalOrders) {
        echo "\nMISSING LOCAL ORDER IDS (read-only; no rescue attempted): " . implode(', ', $missingLocalOrders) . "\n";
    }
    if ($notifiedPendingOrders) {
        echo "LOCAL ORDERS WITH is_notified=0 (read-only; no notifications sent): " . implode(', ', $notifiedPendingOrders) . "\n";
    }
} else {
    out('Order comparison', 'skipped because no valid orders array was retrieved');
}

section('7. Small local database health probes');
if ($tableExists['orders']) {
    runStage('Count orders with is_notified=0', function () use ($db) {
        $stmt = $db->query('SELECT COUNT(*) FROM orders WHERE is_notified = 0');
        $count = (int)$stmt->fetchColumn();
        out('orders.is_notified=0 total', $count);
        return $count;
    });
    runStage('Fetch 5 latest local order headers (IDs/status/date only)', function () use ($db) {
        $rows = $db->query('SELECT id, current_status, order_date, is_notified FROM orders ORDER BY order_date DESC LIMIT 5')->fetchAll();
        foreach ($rows as $r) {
            echo '  local_order=' . $r['id'] . ' | status=' . ($r['current_status'] ?? '?') .
                ' | date=' . ($r['order_date'] ?? '?') . ' | is_notified=' . ($r['is_notified'] ?? '?') . "\n";
        }
        return count($rows);
    });
}
if ($tableExists['order_items'] && $tableExists['product_variants']) {
    runStage('Count order_items with empty SKU', function () use ($db) {
        $count = (int)$db->query("SELECT COUNT(*) FROM order_items WHERE sku IS NULL OR sku = ''")->fetchColumn();
        out('order_items with NULL/empty SKU', $count);
        return $count;
    });
    runStage('Count orphan order_items SKU references (read-only LEFT JOIN)', function () use ($db) {
        $sql = "SELECT COUNT(*) FROM order_items oi LEFT JOIN product_variants pv ON pv.sku = oi.sku WHERE pv.sku IS NULL";
        $count = (int)$db->query($sql)->fetchColumn();
        out('Existing order_items whose SKU has no product_variants match', $count);
        return $count;
    });
}

section('DIAGNOSTIC SUMMARY');
out('Total diagnostic runtime', ms(elapsedSince($startedAt)));
out('WooCommerce GET ran', isset($report['woo_get']['http_status']) ? 'yes (read-only)' : 'no');
out('WooCommerce GET duration', isset($report['woo_get']['elapsed_seconds']) ? number_format($report['woo_get']['elapsed_seconds'], 3) . ' sec' : 'n/a');
out('Orders returned', is_array($remoteOrders) ? count($remoteOrders) : 'n/a');
out('Missing product SKUs identified', isset($report['summary']['missing_skus_count']) ? $report['summary']['missing_skus_count'] : 'n/a');
out('Writes/notifications/order processing', 'NONE');

$report['finished_at'] = date('Y-m-d H:i:s');
$report['total_elapsed_seconds'] = round(elapsedSince($startedAt), 4);
echo "\nDIAGNOSTIC COMPLETE. Paste the complete output back.\n";
