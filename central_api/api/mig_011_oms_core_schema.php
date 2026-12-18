<?php
/**
 * Migration 011: Pachin OMS/WMS Core Schema (Phase 2)
 *
 * Strictly additive (oms_* tables only) and idempotent.
 * Executable via CLI (`php api/mig_011_oms_core_schema.php`) or authenticated HTTP (`X-API-KEY: UI_API_KEY`).
 */

if (PHP_SAPI !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8');
    require_once __DIR__ . '/auth_check.php';
    check_api_key([UI_API_KEY]);
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

function runOmsMigration011(PDO $db): array
{
    $sqlPath = __DIR__ . '/../migrations/mig_011_oms_core_schema.sql';
    if (!is_file($sqlPath)) {
        throw new RuntimeException("Migration SQL file not found: {$sqlPath}");
    }

    $rawSql = file_get_contents($sqlPath);
    if ($rawSql === false || trim($rawSql) === '') {
        throw new RuntimeException("Could not read migration SQL file: {$sqlPath}");
    }

    // Strip line comments and split into statements cleanly.
    $lines = preg_split('/\R/', $rawSql);
    $cleanLines = [];
    foreach ($lines as $line) {
        $trimmed = ltrim($line);
        if (str_starts_with($trimmed, '--')) {
            continue;
        }
        $cleanLines[] = $line;
    }
    $cleanSql = implode("\n", $cleanLines);

    $statements = array_filter(
        array_map('trim', explode(';', $cleanSql)),
        static fn(string $s): bool => $s !== ''
    );

    $executed = 0;
    foreach ($statements as $stmt) {
        $db->exec($stmt);
        $executed++;
    }

    return [
        'statements_executed' => $executed,
        'sql_file' => $sqlPath,
    ];
}

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    try {
        $database = new Database();
        $db = $database->getConnection();
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $res = runOmsMigration011($db);

        $tables = $db->query("SHOW TABLES LIKE 'oms_%'")->fetchAll(PDO::FETCH_COLUMN);
        $locations = $db->query("SELECT id, code, legacy_warehouse_id, location_type, owner_type, is_sellable_online, allocation_priority FROM oms_locations ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $vendors = $db->query("SELECT id, vendor_code, label, is_primary, last_unit_guard_enabled FROM oms_vendors ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

        echo "Migration 011 completed. Statements executed: {$res['statements_executed']}\n";
        echo "OMS tables present (" . count($tables) . "): " . implode(', ', $tables) . "\n";
        echo "Seeded vendors: " . json_encode($vendors, JSON_UNESCAPED_UNICODE) . "\n";
        echo "Seeded locations: " . json_encode($locations, JSON_UNESCAPED_UNICODE) . "\n";
    } catch (Throwable $e) {
        if (PHP_SAPI !== 'cli') {
            http_response_code(500);
        }
        fwrite(STDERR, "Migration 011 failed: " . $e->getMessage() . "\n");
        exit(1);
    }
}
