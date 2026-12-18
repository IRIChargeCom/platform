<?php
/**
 * Idempotent migration mig_020: Ensure PASAJ sales channel is registered in oms_sales_channels.
 */

require_once __DIR__ . '/../config/config.php';

function run_mig_020_on_db(string $dbName): array {
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname={$dbName};charset=utf8mb4",
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );

    $tblExists = (int)$pdo->query(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'oms_sales_channels'"
    )->fetchColumn() > 0;

    if (!$tblExists) {
        return ['db' => $dbName, 'status' => 'skipped_no_table'];
    }

    $stmt = $pdo->prepare(
        "INSERT IGNORE INTO oms_sales_channels
            (code, name, channel_type, is_active, requires_snapp_sync, default_print_receipt, sort_order)
         VALUES
            ('PASAJ', 'پاساژ', 'MARKETPLACE', 1, 0, 1, 40)"
    );
    $stmt->execute();

    return [
        'db' => $dbName,
        'status' => 'ok',
        'inserted_rows' => $stmt->rowCount(),
    ];
}

if (php_sapi_name() === 'cli' && realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    $results = [];
    foreach ([DB_NAME, 'dafeir_oms_sandbox'] as $targetDb) {
        $results[] = run_mig_020_on_db($targetDb);
    }
    echo json_encode(['ok' => true, 'results' => $results], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
}
