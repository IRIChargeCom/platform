<?php
/**
 * Migration 013 runner: Phase 4 Online Operations Hub support schema.
 * Run via CLI (`php mig_013_oms_phase4_ops.php`) or authenticated API (`X-API-KEY: UI_API_KEY`).
 */

if (php_sapi_name() !== 'cli') {
    require_once __DIR__ . '/cors.php';
    header('Content-Type: application/json; charset=UTF-8');
    require_once __DIR__ . '/auth_check.php';
    require_once __DIR__ . '/../config/config.php';
    check_api_key([UI_API_KEY]);
} else {
    require_once __DIR__ . '/../config/config.php';
}

require_once __DIR__ . '/../config/Database.php';

$database = new Database();
$db = $database->getConnection();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$sqlFile = __DIR__ . '/../migrations/mig_013_oms_phase4_ops.sql';
$sql = file_get_contents($sqlFile);
if ($sql === false) {
    $err = ['success' => false, 'message' => 'Failed to read mig_013_oms_phase4_ops.sql'];
    if (php_sapi_name() === 'cli') {
        fwrite(STDERR, json_encode($err) . PHP_EOL);
        exit(1);
    }
    http_response_code(500);
    echo json_encode($err);
    exit;
}

$statements = array_filter(array_map('trim', explode(';', $sql)), static function ($s) {
    $clean = preg_replace('/^\s*--.*$/m', '', $s);
    return trim((string) $clean) !== '';
});

$executed = 0;
foreach ($statements as $stmtSql) {
    $db->exec($stmtSql);
    $executed++;
}

// Additive performance indexes for < 50ms Smart Negative Stock Workbench queries
$indexChecks = [
    ['oms_stock_balances', 'idx_oms_sb_loc_on_hand', 'ALTER TABLE oms_stock_balances ADD INDEX idx_oms_sb_loc_on_hand (location_id, on_hand)'],
    ['inventory', 'idx_inventory_wh_qty', 'ALTER TABLE inventory ADD INDEX idx_inventory_wh_qty (warehouse_id, quantity)'],
];
foreach ($indexChecks as [$tbl, $idxName, $alterSql]) {
    $chk = $db->prepare("SHOW INDEX FROM `{$tbl}` WHERE Key_name = :k");
    $chk->execute([':k' => $idxName]);
    if (!$chk->fetch()) {
        $db->exec($alterSql);
        $executed++;
    }
}

$res = ['success' => true, 'migration' => 'mig_013_oms_phase4_ops', 'statements_executed' => $executed];
if (php_sapi_name() === 'cli') {
    echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} else {
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
}
