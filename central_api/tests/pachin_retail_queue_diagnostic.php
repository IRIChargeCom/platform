<?php
/**
 * Pachin retail WooCommerce queue diagnostics (read-only)
 *
 * Install as:
 *   D:\xampp\htdocs\central_api\tests\retail_queue_diagnostic.php
 * Run from PowerShell:
 *   D:\xampp\php\php.exe D:\xampp\htdocs\central_api\tests\retail_queue_diagnostic.php
 *
 * This script only reads metadata/data and measures execution times.
 * It does NOT run cron_master.php, process/remove queue items, update rows,
 * or send requests to WooCommerce or messaging platforms.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only. Run this diagnostic from PowerShell/Command Prompt.\n");
}

ini_set('display_errors', '1');
error_reporting(E_ALL);

$centralApiRoot = dirname(__DIR__);
$configPath = $centralApiRoot . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.php';
$databaseClassPath = $centralApiRoot . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'Database.php';

function pachinDiagRun(string $label, callable $callback): array
{
    $start = microtime(true);
    try {
        $value = $callback();
        $elapsedMs = (microtime(true) - $start) * 1000;
        printf("[ OK ] %-58s %10.3f ms\n", $label, $elapsedMs);
        return ['ok' => true, 'value' => $value, 'elapsed_ms' => $elapsedMs];
    } catch (Throwable $e) {
        $elapsedMs = (microtime(true) - $start) * 1000;
        printf("[FAIL] %-58s %10.3f ms | %s\n", $label, $elapsedMs, $e->getMessage());
        return ['ok' => false, 'value' => null, 'elapsed_ms' => $elapsedMs, 'error' => $e->getMessage()];
    }
}

function pachinDiagSection(string $title): void
{
    echo "\n" . str_repeat('=', 100) . "\n" . $title . "\n" . str_repeat('-', 100) . "\n";
}

function pachinDiagRunQueueSelect(PDO $db, string $sql, int $limit, string $label): array
{
    return pachinDiagRun($label, function () use ($db, $sql, $limit) {
        $t0 = microtime(true);
        $stmt = $db->prepare($sql);
        $prepareMs = (microtime(true) - $t0) * 1000;

        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $t1 = microtime(true);
        $stmt->execute();
        $executeMs = (microtime(true) - $t1) * 1000;

        $t2 = microtime(true);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $fetchMs = (microtime(true) - $t2) * 1000;

        $ids = array_map(static fn($row) => (int)$row['id'], $rows);
        $payloadBytes = 0;
        foreach ($rows as $row) {
            if (isset($row['payload'])) {
                $payloadBytes += strlen((string)$row['payload']);
            }
        }

        printf(
            "        components: prepare=%.3f ms | execute=%.3f ms | fetchAll=%.3f ms | rows=%d | ids=%s | payload_bytes_total=%d\n",
            $prepareMs,
            $executeMs,
            $fetchMs,
            count($rows),
            $ids ? implode(',', $ids) : '(none)',
            $payloadBytes
        );

        return [
            'rows' => count($rows),
            'ids' => $ids,
            'payload_bytes_total' => $payloadBytes,
            'prepare_ms' => $prepareMs,
            'execute_ms' => $executeMs,
            'fetch_ms' => $fetchMs,
        ];
    });
}

echo "PACHIN — RETAIL WOOCOMMERCE QUEUE DIAGNOSTIC (READ-ONLY)\n";
echo 'Started: ' . date('Y-m-d H:i:s') . "\n";
echo 'PHP: ' . PHP_VERSION . ' | SAPI: ' . PHP_SAPI . "\n";
echo "Safety: no queue items are processed or changed; no remote API calls are made.\n";

pachinDiagSection('1. Load configuration and connect to database');
$configResult = pachinDiagRun('Load central_api/config/config.php', function () use ($configPath) {
    if (!is_file($configPath)) {
        throw new RuntimeException('Config file not found: ' . $configPath);
    }
    require_once $configPath;
    return true;
});
if (!$configResult['ok']) {
    exit("\nStopped because configuration could not be loaded.\n");
}

$dbClassResult = pachinDiagRun('Load central_api/config/Database.php', function () use ($databaseClassPath) {
    if (!is_file($databaseClassPath)) {
        throw new RuntimeException('Database class file not found: ' . $databaseClassPath);
    }
    require_once $databaseClassPath;
    if (!class_exists('Database')) {
        throw new RuntimeException('Class Database was not defined.');
    }
    return true;
});
if (!$dbClassResult['ok']) {
    exit("\nStopped because the database class could not be loaded.\n");
}

$dbResult = pachinDiagRun('Open PDO connection using project Database class', function () {
    $database = new Database();
    $connection = $database->getConnection();
    if (!$connection instanceof PDO) {
        throw new RuntimeException('Database::getConnection() did not return PDO.');
    }
    $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $connection;
});
if (!$dbResult['ok']) {
    exit("\nStopped because database connection failed.\n");
}
$db = $dbResult['value'];

$serverInfo = pachinDiagRun('Read database/server version and current schema', function () use ($db) {
    $row = $db->query('SELECT VERSION() AS version, DATABASE() AS schema_name, @@hostname AS hostname')->fetch(PDO::FETCH_ASSOC);
    printf("        MariaDB/MySQL=%s | schema=%s | host=%s\n", $row['version'] ?? '?', $row['schema_name'] ?? '?', $row['hostname'] ?? '?');
    return $row;
});

pachinDiagSection('2. Load ProductService and measure constructor cost (does not run sync)');
$productServicePath = $centralApiRoot . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'ProductService.php';
$productServiceLoaded = pachinDiagRun('Require ProductService.php and its dependencies', function () use ($productServicePath) {
    if (!is_file($productServicePath)) {
        throw new RuntimeException('ProductService.php not found: ' . $productServicePath);
    }
    require_once $productServicePath;
    if (!class_exists('ProductService')) {
        throw new RuntimeException('Class ProductService was not defined.');
    }
    return true;
});

$productServiceConstructed = null;
if ($productServiceLoaded['ok']) {
    $productServiceConstructed = pachinDiagRun('Construct ProductService with existing PDO (no queue processing)', function () use ($db) {
        return new ProductService($db);
    });
}

// Constructor probes help pinpoint startup overhead. These only instantiate
// objects; they do not call service methods that change data or contact APIs.
if (class_exists('ActivityLogger')) {
    pachinDiagRun('Probe ActivityLogger constructor (opens its own PDO connection)', function () {
        return new ActivityLogger();
    });
}
if (class_exists('InventoryService')) {
    pachinDiagRun('Probe InventoryService constructor (no stock operation)', function () use ($db) {
        return new InventoryService($db);
    });
}
if (class_exists('TelegramProductService')) {
    pachinDiagRun('Probe TelegramProductService constructor (no broadcast)', function () use ($db) {
        return new TelegramProductService($db);
    });
}
if (class_exists('WooCategorySyncLogger')) {
    pachinDiagRun('Probe WooCategorySyncLogger constructor with existing PDO', function () use ($db) {
        return new WooCategorySyncLogger($db);
    });
}

$wooServiceConstructed = pachinDiagRun('Construct WooCommerceService (constructor only; no HTTP request)', function () use ($centralApiRoot) {
    $servicePath = $centralApiRoot . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'WooCommerceService.php';
    if (!is_file($servicePath)) {
        throw new RuntimeException('WooCommerceService.php not found.');
    }
    require_once $servicePath;
    return new WooCommerceService(WOOCOMMERCE_API_URL, WOOCOMMERCE_CONSUMER_KEY, WOOCOMMERCE_CONSUMER_SECRET);
});

pachinDiagSection('3. Queue size, status distribution, table metadata, and indexes');

$tableStatus = pachinDiagRun('SHOW TABLE STATUS for woocommerce_sync_queue', function () use ($db) {
    $rows = $db->query("SHOW TABLE STATUS WHERE Name = 'woocommerce_sync_queue'")->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) {
        throw new RuntimeException('Table woocommerce_sync_queue was not found in the selected database.');
    }
    $r = $rows[0];
    printf(
        "        engine=%s | estimated_rows=%s | data_length=%s bytes | index_length=%s bytes | update_time=%s\n",
        $r['Engine'] ?? '?',
        $r['Rows'] ?? '?',
        $r['Data_length'] ?? '?',
        $r['Index_length'] ?? '?',
        $r['Update_time'] ?? 'NULL'
    );
    return $r;
});

$indexesResult = pachinDiagRun('SHOW INDEX FROM woocommerce_sync_queue', function () use ($db) {
    $rows = $db->query('SHOW INDEX FROM `woocommerce_sync_queue`')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        printf(
            "        index=%s | seq=%s | column=%s | cardinality=%s | unique=%s | type=%s\n",
            $r['Key_name'] ?? '?',
            $r['Seq_in_index'] ?? '?',
            $r['Column_name'] ?? '?',
            $r['Cardinality'] ?? '?',
            isset($r['Non_unique']) ? ((int)$r['Non_unique'] === 0 ? 'yes' : 'no') : '?',
            $r['Index_type'] ?? '?'
        );
    }
    return $rows;
});

$statusCounts = pachinDiagRun('Count rows grouped by status', function () use ($db) {
    $rows = $db->query('SELECT status, COUNT(*) AS row_count FROM `woocommerce_sync_queue` GROUP BY status ORDER BY status')->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) {
        echo "        (table is empty)\n";
    }
    foreach ($rows as $r) {
        printf("        status=%s | rows=%s\n", (string)$r['status'], (string)$r['row_count']);
    }
    return $rows;
});

$totalCount = pachinDiagRun('COUNT(*) for all queue rows', function () use ($db) {
    $count = (int)$db->query('SELECT COUNT(*) FROM `woocommerce_sync_queue`')->fetchColumn();
    printf("        exact_total_rows=%d\n", $count);
    return $count;
});

pachinDiagSection('4. Explain the exact production queue query');
$productionSql = "SELECT id, sku, payload, attempts FROM woocommerce_sync_queue WHERE status IN ('PENDING', 'FAILED') ORDER BY attempts ASC, created_at ASC LIMIT :limit";
$explainResult = pachinDiagRun('EXPLAIN production query (limit 20)', function () use ($db) {
    $sql = "EXPLAIN SELECT id, sku, payload, attempts FROM woocommerce_sync_queue WHERE status IN ('PENDING', 'FAILED') ORDER BY attempts ASC, created_at ASC LIMIT 20";
    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        printf(
            "        table=%s | type=%s | possible_keys=%s | key=%s | rows=%s | Extra=%s\n",
            $r['table'] ?? '?',
            $r['type'] ?? '?',
            $r['possible_keys'] ?? 'NULL',
            $r['key'] ?? 'NULL',
            $r['rows'] ?? '?',
            $r['Extra'] ?? ''
        );
    }
    return $rows;
});

pachinDiagSection('5. Execute the actual repository method, then compare the SQL with ID-only');
echo "Production method: WooCommerceSyncQueueRepository::getPendingOrFailedItems(20). It is read-only.\n";

$queueRepoResult = pachinDiagRun('Construct WooCommerceSyncQueueRepository', function () use ($db) {
    if (!class_exists('WooCommerceSyncQueueRepository')) {
        require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'repositories' . DIRECTORY_SEPARATOR . 'WooCommerceSyncQueueRepository.php';
    }
    if (!class_exists('WooCommerceSyncQueueRepository')) {
        throw new RuntimeException('WooCommerceSyncQueueRepository class could not be loaded.');
    }
    return new WooCommerceSyncQueueRepository($db);
});
if ($queueRepoResult['ok']) {
    pachinDiagRun('Call actual repository method getPendingOrFailedItems(20)', function () use ($queueRepoResult) {
        $rows = $queueRepoResult['value']->getPendingOrFailedItems(20);
        $ids = array_map(static fn($row) => (int)$row['id'], $rows);
        printf("        rows_returned=%d | ids=%s | payload_content_not_printed\n", count($rows), $ids ? implode(',', $ids) : '(none)');
        return count($rows);
    });
}
echo "\nDetailed component timing for the same production SELECT (repeat 3 times to expose variability):\n";

// Run three times to show cold/warm cache or intermittent variation. Payload content is never printed.
for ($i = 1; $i <= 3; $i++) {
    pachinDiagRunQueueSelect($db, $productionSql, 20, "Production SELECT run {$i}");
}

$idOnlySql = "SELECT id FROM woocommerce_sync_queue WHERE status IN ('PENDING', 'FAILED') ORDER BY attempts ASC, created_at ASC LIMIT :limit";
pachinDiagRunQueueSelect($db, $idOnlySql, 20, 'ID-only comparison query');

pachinDiagSection('6. Optional forced-index test (read-only; only if a status-leading index exists)');
$statusLeadingIndex = null;
if ($indexesResult['ok'] && is_array($indexesResult['value'])) {
    $indexFirstColumns = [];
    foreach ($indexesResult['value'] as $idx) {
        if ((int)($idx['Seq_in_index'] ?? 0) === 1) {
            $indexFirstColumns[$idx['Key_name']] = $idx['Column_name'];
        }
    }
    foreach ($indexFirstColumns as $name => $firstColumn) {
        if ($firstColumn === 'status' && $name !== 'PRIMARY') {
            $statusLeadingIndex = $name;
            break;
        }
    }
}

if ($statusLeadingIndex !== null) {
    $safeIndex = str_replace('`', '``', $statusLeadingIndex);
    $forcedSql = "SELECT id, sku, payload, attempts FROM woocommerce_sync_queue FORCE INDEX (`{$safeIndex}`) WHERE status IN ('PENDING', 'FAILED') ORDER BY attempts ASC, created_at ASC LIMIT :limit";
    pachinDiagRunQueueSelect($db, $forcedSql, 20, "FORCE INDEX comparison ({$statusLeadingIndex})");
} else {
    echo "[SKIP] No non-PRIMARY index whose first column is status was found. No forced-index query was attempted.\n";
}

pachinDiagSection('7. Related mapping reads (diagnostic only; not needed if queue is empty)');
$mappingQueries = [
    'category_mappings' => 'SELECT * FROM category_mappings ORDER BY created_at DESC',
    'attribute_mappings' => 'SELECT * FROM attribute_mappings ORDER BY created_at DESC',
];
foreach ($mappingQueries as $table => $sql) {
    pachinDiagRun("Read {$table} (same query as repository findAll)", function () use ($db, $sql, $table) {
        $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        printf("        rows_returned=%d\n", count($rows));
        return count($rows);
    });
}

echo "\n" . str_repeat('=', 100) . "\n";
echo "DIAGNOSTIC COMPLETE\n";
echo "Finished: " . date('Y-m-d H:i:s') . "\n";
echo "All tests above were read-only. The script did not invoke processWooCommerceSyncQueue(), cron_master.php, or any external API.\n";
echo "Paste the complete PowerShell output back for analysis.\n";
