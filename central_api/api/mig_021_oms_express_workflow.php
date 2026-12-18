<?php
/**
 * Idempotent migration mig_021:
 * Add Express workflow metadata columns (snapp_order_number, shipping_type, delivery_time,
 * snapp_status, snapp_approved_at, pop_enabled) to oms_units and delivery_time to oms_snapp_order_items.
 */

require_once __DIR__ . '/../config/config.php';

function run_mig_021_on_db(string $dbName): array {
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname={$dbName};charset=utf8mb4",
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );

    $hasTable = static function (string $table) use ($pdo): bool {
        $st = $pdo->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t"
        );
        $st->execute([':t' => $table]);
        return ((int)$st->fetchColumn() > 0);
    };
    $hasCol = static function (string $table, string $col) use ($pdo): bool {
        $st = $pdo->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c"
        );
        $st->execute([':t' => $table, ':c' => $col]);
        return ((int)$st->fetchColumn() > 0);
    };

    $applied = [];

    if ($hasTable('oms_units')) {
        $cols = [
            ['snapp_order_number', "ALTER TABLE oms_units ADD COLUMN snapp_order_number VARCHAR(64) NULL DEFAULT NULL AFTER order_number"],
            ['shipping_type',      "ALTER TABLE oms_units ADD COLUMN shipping_type VARCHAR(32) NULL DEFAULT NULL AFTER purchase_method"],
            ['delivery_time',      "ALTER TABLE oms_units ADD COLUMN delivery_time VARCHAR(120) NULL DEFAULT NULL AFTER delivered_at"],
            ['snapp_status',       "ALTER TABLE oms_units ADD COLUMN snapp_status VARCHAR(40) NULL DEFAULT NULL AFTER delivery_time"],
            ['snapp_approved_at',  "ALTER TABLE oms_units ADD COLUMN snapp_approved_at DATETIME NULL DEFAULT NULL AFTER snapp_status"],
            ['pop_enabled',        "ALTER TABLE oms_units ADD COLUMN pop_enabled TINYINT(1) NULL DEFAULT NULL AFTER snapp_approved_at"],
        ];
        foreach ($cols as [$col, $ddl]) {
            if (!$hasCol('oms_units', $col)) {
                $pdo->exec($ddl);
                $applied[] = "oms_units.{$col}";
            }
        }
    }

    if ($hasTable('oms_snapp_order_items')) {
        if (!$hasCol('oms_snapp_order_items', 'delivery_time')) {
            $pdo->exec("ALTER TABLE oms_snapp_order_items ADD COLUMN delivery_time VARCHAR(120) NULL DEFAULT NULL AFTER pickup_date");
            $applied[] = "oms_snapp_order_items.delivery_time";
        }
    }

    return [
        'db' => $dbName,
        'status' => 'ok',
        'applied' => $applied,
    ];
}

if (php_sapi_name() === 'cli' && realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    $results = [];
    foreach ([DB_NAME, 'dafeir_oms_sandbox'] as $targetDb) {
        $results[] = run_mig_021_on_db($targetDb);
    }
    echo json_encode(['ok' => true, 'results' => $results], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
}
