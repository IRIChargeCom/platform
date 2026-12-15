<?php
/**
 * CLI-only Teardown Script for OMS Training Sandbox (dafeir_oms_sandbox).
 * Never touches live dafeir_server.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/oms/OmsDb.php';

$db = (new Database())->getConnection();
$sbName = OmsDb::SANDBOX_DB_NAME;
$db->exec("DROP DATABASE IF EXISTS `{$sbName}`");

echo json_encode([
    'status' => 'ok',
    'dropped' => $sbName,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
