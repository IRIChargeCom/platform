<?php
/**
 * Migration 014: Pachin OMS Phase 5 (3-Way FBS Reconciliation, Shadow Mode, Claims & Cutover)
 *
 * Strictly additive and idempotent.
 * Executable via CLI (`php api/mig_014_oms_phase5_fbs.php`) or authenticated HTTP (`X-API-KEY: UI_API_KEY`).
 */

if (PHP_SAPI !== 'cli') {
    header('Content-Type: application/json; charset=utf-8');
    require_once __DIR__ . '/auth_check.php';
    check_api_key([UI_API_KEY]);
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

function runOmsMigration014(PDO $db): array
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

    $hasIndex = static function (string $table, string $indexName) use ($db): bool {
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND INDEX_NAME = :idx"
        );
        $stmt->execute([':tbl' => $table, ':idx' => $indexName]);
        return ((int) $stmt->fetchColumn()) > 0;
    };

    $discColumns = [
        'reconcile_mode' => "ENUM('SHADOW_REPORT_ONLY','ACTIVE') NOT NULL DEFAULT 'SHADOW_REPORT_ONLY' AFTER status",
        'stabilized_at' => "DATETIME NULL AFTER opened_at",
        'resolved_at' => "DATETIME NULL AFTER stabilized_at",
        'snapshot_before_id' => "BIGINT(20) UNSIGNED NULL AFTER matched_unit_id",
        'snapshot_after_id' => "BIGINT(20) UNSIGNED NULL AFTER snapshot_before_id",
        'expected_fbs_count' => "INT(11) NOT NULL DEFAULT 0 AFTER snapshot_after_id",
        'observed_warehouse_stock' => "INT(11) NOT NULL DEFAULT 0 AFTER expected_fbs_count",
        'in_transit_consignment_count' => "INT(11) NOT NULL DEFAULT 0 AFTER observed_warehouse_stock",
        'timeline_json' => "LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL AFTER in_transit_consignment_count",
        'would_be_actions_json' => "LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL AFTER timeline_json",
        'resolution_note' => "VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL AFTER would_be_actions_json",
    ];
    foreach ($discColumns as $col => $def) {
        if (!$hasColumn('oms_fbs_discrepancies', $col)) {
            $db->exec("ALTER TABLE oms_fbs_discrepancies ADD COLUMN {$col} {$def}");
            $applied[] = "oms_fbs_discrepancies.{$col}";
        }
    }
    if (!$hasIndex('oms_fbs_discrepancies', 'idx_status_stabilized')) {
        $db->exec("ALTER TABLE oms_fbs_discrepancies ADD INDEX idx_status_stabilized (status, stabilized_at)");
        $applied[] = 'oms_fbs_discrepancies.idx_status_stabilized';
    }

    $claimColumns = [
        'snapp_ticket_no' => "VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL AFTER discrepancy_id",
        'decision_note' => "VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL AFTER evidence_json",
        'requested_by' => "INT(11) NULL AFTER berelian_batch_id",
        'approved_by' => "INT(11) NULL AFTER requested_by",
        'paid_by' => "INT(11) NULL AFTER approved_by",
        'reversed_by' => "INT(11) NULL AFTER paid_by",
        'approved_at' => "DATETIME NULL AFTER reversed_by",
        'paid_at' => "DATETIME NULL AFTER approved_at",
        'rejected_at' => "DATETIME NULL AFTER paid_at",
        'reversed_at' => "DATETIME NULL AFTER rejected_at",
    ];
    foreach ($claimColumns as $col => $def) {
        if (!$hasColumn('oms_claims', $col)) {
            $db->exec("ALTER TABLE oms_claims ADD COLUMN {$col} {$def}");
            $applied[] = "oms_claims.{$col}";
        }
    }
    if (!$hasIndex('oms_claims', 'idx_status_created')) {
        $db->exec("ALTER TABLE oms_claims ADD INDEX idx_status_created (status, created_at)");
        $applied[] = 'oms_claims.idx_status_created';
    }

    $hasSettingsTable = (int) $db->query(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'system_settings'"
    )->fetchColumn() > 0;
    if (!$hasSettingsTable) {
        $db->exec(
            "CREATE TABLE IF NOT EXISTS system_settings (
                setting_key VARCHAR(100) NOT NULL,
                setting_value TEXT DEFAULT NULL,
                description VARCHAR(255) DEFAULT NULL,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (setting_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $applied[] = 'system_settings';
    }

    $settings = [
        ['oms_fbs_reconcile_mode', 'SHADOW_REPORT_ONLY', 'Phase 5 FBS 3-way reconciliation mode: SHADOW_REPORT_ONLY or ACTIVE'],
        ['fbs_claim_grace_hours', '72', 'Grace period in hours before OPEN negative FBS discrepancy promotes to LOST_SUSPECTED (1-336)'],
        ['fbs_stabilization_snapshots', '2', 'Consecutive snapshots required before PENDING_STABILIZATION discrepancy promotes to OPEN'],
        ['oms_fbs_cutover_completed_at', '', 'Timestamp of executed Day-1 FBS Cutover (empty if not yet applied)'],
    ];
    $insSet = $db->prepare(
        "INSERT IGNORE INTO system_settings (setting_key, setting_value, description) VALUES (:k, :v, :d)"
    );
    foreach ($settings as [$k, $v, $d]) {
        $insSet->execute([':k' => $k, ':v' => $v, ':d' => $d]);
        if ($insSet->rowCount() > 0) {
            $applied[] = "system_settings:{$k}";
        }
    }

    return [
        'success' => true,
        'migration' => '014_oms_phase5_fbs',
        'applied' => $applied,
    ];
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $db = (new Database())->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $res = runOmsMigration014($db);
    echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} elseif (PHP_SAPI !== 'cli') {
    $db = (new Database())->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    echo json_encode(runOmsMigration014($db), JSON_UNESCAPED_UNICODE);
}
