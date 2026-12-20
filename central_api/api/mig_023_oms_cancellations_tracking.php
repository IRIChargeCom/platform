<?php
/**
 * Idempotent migration 023: SnappShop Cancellations Tracking, Alerts & Follow-up.
 * Safe to run multiple times on both dafeir_server and dafeir_oms_sandbox.
 */

require_once __DIR__ . '/../config/config.php';

$sqlFile = __DIR__ . '/../migrations/mig_023_oms_cancellations_tracking.sql';
$sqlContent = @file_get_contents($sqlFile);
if ($sqlContent === false || trim($sqlContent) === '') {
    fwrite(STDERR, "Migration SQL file not found or empty: {$sqlFile}\n");
    exit(1);
}

$targetDbs = ['dafeir_server', 'dafeir_oms_sandbox'];
$results = [];

foreach ($targetDbs as $dbName) {
    $dbRes = ['database' => $dbName, 'status' => 'ok', 'tables' => []];
    try {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . $dbName . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        // Strip comment lines then execute each CREATE TABLE statement independently
        $cleanSql = preg_replace('/^\s*--.*$/m', '', $sqlContent);
        $statements = array_filter(array_map('trim', explode(';', (string) $cleanSql)));
        foreach ($statements as $stmt) {
            if ($stmt === '') {
                continue;
            }
            $pdo->exec($stmt);
        }

        $chk = $pdo->query("SHOW TABLES LIKE 'oms_%cancel%'")->fetchAll(PDO::FETCH_COLUMN);
        $chk2 = $pdo->query("SHOW TABLES LIKE 'oms_snapp_poll_cursors'")->fetchAll(PDO::FETCH_COLUMN);
        $dbRes['tables'] = array_values(array_merge($chk, $chk2));
    } catch (Throwable $e) {
        $dbRes['status'] = 'error';
        $dbRes['error'] = $e->getMessage();
    }
    $results[] = $dbRes;
}

if (PHP_SAPI === 'cli') {
    echo json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} else {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => true, 'results' => $results], JSON_UNESCAPED_UNICODE);
}
