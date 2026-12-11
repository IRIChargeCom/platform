<?php
/**
 * Migration 012: Pachin OMS Phase 3 Sync Additions
 *
 * Strictly additive and idempotent:
 * - Adds oms_integration_outbox.priority ENUM('HIGH','NORMAL') + priority-aware idx_poll
 * - Adds oms_snapp_events_raw.occurred_at DATETIME NULL
 *
 * Executable via CLI (`php api/mig_012_oms_phase3_sync.php`) or authenticated HTTP (`X-API-KEY: UI_API_KEY`).
 */

if (PHP_SAPI !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8');
    require_once __DIR__ . '/auth_check.php';
    check_api_key([UI_API_KEY]);
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

function runOmsMigration012(PDO $db): array
{
    $applied = [];

    $hasColumn = static function (string $table, string $column) use ($db): bool {
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND COLUMN_NAME = :col"
        );
        $stmt->execute([':tbl' => $table, ':col' => $column]);
        return ((int) $stmt->fetchColumn()) > 0;
    };

    $getIndexColumns = static function (string $table, string $indexName) use ($db): array {
        $stmt = $db->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND INDEX_NAME = :idx
             ORDER BY SEQ_IN_INDEX ASC"
        );
        $stmt->execute([':tbl' => $table, ':idx' => $indexName]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    };

    if (!$hasColumn('oms_integration_outbox', 'priority')) {
        $db->exec(
            "ALTER TABLE oms_integration_outbox
             ADD COLUMN priority ENUM('HIGH','NORMAL') NOT NULL DEFAULT 'NORMAL' AFTER stock_version"
        );
        $applied[] = 'oms_integration_outbox.priority';
    }

    $pollCols = $getIndexColumns('oms_integration_outbox', 'idx_poll');
    $expectedPollCols = ['target', 'status', 'priority', 'next_retry_at'];
    if ($pollCols !== $expectedPollCols) {
        if (!empty($pollCols)) {
            $db->exec("ALTER TABLE oms_integration_outbox DROP INDEX idx_poll, ADD KEY idx_poll (target, status, priority, next_retry_at)");
        } else {
            $db->exec("ALTER TABLE oms_integration_outbox ADD KEY idx_poll (target, status, priority, next_retry_at)");
        }
        $applied[] = 'oms_integration_outbox.idx_poll';
    }

    if (!$hasColumn('oms_snapp_events_raw', 'occurred_at')) {
        $db->exec(
            "ALTER TABLE oms_snapp_events_raw
             ADD COLUMN occurred_at DATETIME NULL DEFAULT NULL AFTER order_number"
        );
        $applied[] = 'oms_snapp_events_raw.occurred_at';
    }

    return [
        'applied' => $applied,
    ];
}

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    try {
        $database = new Database();
        $db = $database->getConnection();
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $res = runOmsMigration012($db);
        echo "Migration 012 completed. Applied: " . (empty($res['applied']) ? 'none (already up to date)' : implode(', ', $res['applied'])) . "\n";
    } catch (Throwable $e) {
        if (PHP_SAPI !== 'cli') {
            http_response_code(500);
        }
        fwrite(STDERR, "Migration 012 failed: " . $e->getMessage() . "\n");
        exit(1);
    }
}
