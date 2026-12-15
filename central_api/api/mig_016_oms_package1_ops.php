<?php
/**
 * Migration 016: Package 1 — Station 1 RTS & Gate Scan, Station 2 CRM & Biker,
 * Station 3 Manual In-Transit Returns (RETURN_IN_TRANSIT).
 *
 * Strictly additive and idempotent. Safe on both live and Sandbox schemas.
 * Executable via CLI (`php api/mig_016_oms_package1_ops.php`) or authenticated HTTP (`X-API-KEY: UI_API_KEY`).
 */

if (PHP_SAPI !== 'cli') {
    header('Content-Type: application/json; charset=utf-8');
    require_once __DIR__ . '/auth_check.php';
    check_api_key([UI_API_KEY]);
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

function runOmsMigration016(PDO $db): array
{
    $applied = [];

    $hasTable = static function (string $table) use ($db): bool {
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl"
        );
        $stmt->execute([':tbl' => $table]);
        return ((int) $stmt->fetchColumn()) > 0;
    };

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

    // 1. oms_normal_rts_shipments
    if (!$hasTable('oms_normal_rts_shipments')) {
        $db->exec("
            CREATE TABLE oms_normal_rts_shipments (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                vendor_id INT(10) UNSIGNED NOT NULL,
                batch_key VARCHAR(80) NOT NULL,
                pickup_date DATE NOT NULL,
                vehicle_type ENUM('motorcycle','pickup_truck') NOT NULL DEFAULT 'motorcycle',
                status ENUM('CREATED','SCANNING','HANDED_OVER','CANCELLED') NOT NULL DEFAULT 'CREATED',
                unit_count INT(11) NOT NULL DEFAULT 0,
                scanned_count INT(11) NOT NULL DEFAULT 0,
                snapp_response_json LONGTEXT NULL,
                created_by_user_id INT(11) NULL DEFAULT NULL,
                created_by_username VARCHAR(64) NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                handed_over_at DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_rts_batch_key (batch_key),
                KEY idx_vendor_date_status (vendor_id, pickup_date, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        $applied[] = 'table:oms_normal_rts_shipments';
    }

    // 2. oms_snapp_order_items.pickup_date
    if ($hasTable('oms_snapp_order_items') && !$hasColumn('oms_snapp_order_items', 'pickup_date')) {
        $db->exec("ALTER TABLE oms_snapp_order_items ADD COLUMN pickup_date DATE NULL DEFAULT NULL AFTER pop_enabled");
        $applied[] = 'oms_snapp_order_items.pickup_date';
    }

    // 3. oms_units.state ENUM + additive columns
    if ($hasTable('oms_units')) {
        $colStmt = $db->prepare(
            "SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'oms_units' AND COLUMN_NAME = 'state'"
        );
        $colStmt->execute();
        $colType = (string) ($colStmt->fetchColumn() ?: '');
        if ($colType !== '' && strpos($colType, "'RETURN_IN_TRANSIT'") === false) {
            $db->exec("
                ALTER TABLE oms_units
                MODIFY COLUMN state ENUM(
                    'RESERVED',
                    'CANCELLED_PRE_PICK',
                    'PICKED_AND_PACKED',
                    'CANCELLED_POST_PICK_RESTOCKED_W1',
                    'HANDOVER_PENDING_VERIFICATION',
                    'IN_TRANSIT_TO_SNAPP',
                    'WITH_COURIER',
                    'AT_FBS',
                    'FBS_SOLD',
                    'DELIVERED',
                    'RETURN_REQUESTED',
                    'RETURN_IN_TRANSIT',
                    'RETURNED_TO_SNAPP',
                    'SNAPP_UNEXPLAINED',
                    'RECEIVED_OK_W1',
                    'RECEIVED_DAMAGED',
                    'RECEIVED_QC',
                    'LOST_SUSPECTED',
                    'CLAIM_REQUESTED',
                    'CLAIM_APPROVED',
                    'CLAIM_PAID',
                    'FOUND_RETURNED_W1'
                ) NOT NULL
            ");
            $applied[] = 'oms_units.state:RETURN_IN_TRANSIT';
        }

        $unitCols = [
            'rts_shipment_id' => 'BIGINT(20) UNSIGNED NULL DEFAULT NULL AFTER normal_staged_by',
            'dispatched_at' => 'DATETIME NULL DEFAULT NULL AFTER handed_over_at',
            'gate_scan_by' => 'INT(11) NULL DEFAULT NULL AFTER rts_shipment_id',
            'gate_scan_username' => 'VARCHAR(64) NULL DEFAULT NULL AFTER gate_scan_by',
            'gate_scan_manual_reason' => 'VARCHAR(255) NULL DEFAULT NULL AFTER gate_scan_username',
            'customer_mobile' => 'VARCHAR(32) NULL DEFAULT NULL AFTER customer_name',
            'customer_neighborhood' => 'VARCHAR(255) NULL DEFAULT NULL AFTER customer_mobile',
            'biker_name' => 'VARCHAR(150) NULL DEFAULT NULL AFTER customer_neighborhood',
            'biker_mobile' => 'VARCHAR(32) NULL DEFAULT NULL AFTER biker_name',
            'delivered_at' => 'DATETIME NULL DEFAULT NULL AFTER dispatched_at',
            'return_previous_state' => 'VARCHAR(40) NULL DEFAULT NULL AFTER delivered_at',
            'return_tracking_code' => 'VARCHAR(100) NULL DEFAULT NULL AFTER return_previous_state',
            'return_shipping_method' => 'VARCHAR(50) NULL DEFAULT NULL AFTER return_tracking_code',
            'return_notes_json' => 'LONGTEXT NULL DEFAULT NULL AFTER return_shipping_method',
        ];
        foreach ($unitCols as $col => $def) {
            if (!$hasColumn('oms_units', $col)) {
                $db->exec("ALTER TABLE oms_units ADD COLUMN {$col} {$def}");
                $applied[] = "oms_units.{$col}";
            }
        }
        if (!$hasIndex('oms_units', 'idx_units_rts_shipment')) {
            $db->exec("ALTER TABLE oms_units ADD INDEX idx_units_rts_shipment (rts_shipment_id)");
            $applied[] = 'oms_units.idx_units_rts_shipment';
        }
        if (!$hasIndex('oms_units', 'idx_units_dispatched_at')) {
            $db->exec("ALTER TABLE oms_units ADD INDEX idx_units_dispatched_at (dispatched_at)");
            $applied[] = 'oms_units.idx_units_dispatched_at';
        }
    }

    // 4. oms_manual_orders
    if ($hasTable('oms_manual_orders')) {
        if (!$hasColumn('oms_manual_orders', 'customer_neighborhood')) {
            $db->exec("ALTER TABLE oms_manual_orders ADD COLUMN customer_neighborhood VARCHAR(255) NULL DEFAULT NULL AFTER customer_mobile");
            $applied[] = 'oms_manual_orders.customer_neighborhood';
        }
        if (!$hasColumn('oms_manual_orders', 'delivered_at')) {
            $db->exec("ALTER TABLE oms_manual_orders ADD COLUMN delivered_at DATETIME NULL DEFAULT NULL AFTER header_note");
            $applied[] = 'oms_manual_orders.delivered_at';
        }
    }

    // 5. snapp_customers (optional delivered_at)
    if ($hasTable('snapp_customers') && !$hasColumn('snapp_customers', 'delivered_at')) {
        $db->exec("ALTER TABLE snapp_customers ADD COLUMN delivered_at DATETIME NULL DEFAULT NULL AFTER created_at");
        $applied[] = 'snapp_customers.delivered_at';
    }

    return $applied;
}

if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    try {
        $db = (new Database())->getConnection();
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $appliedLive = runOmsMigration016($db);

        $appliedSandbox = [];
        $sbChk = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = 'dafeir_oms_sandbox'")->fetchColumn();
        if ((int) $sbChk > 0) {
            $sbDb = (new Database('dafeir_oms_sandbox'))->getConnection();
            $sbDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $appliedSandbox = runOmsMigration016($sbDb);
        }

        echo json_encode([
            'success' => true,
            'migration' => '016_oms_package1_ops',
            'applied_live' => $appliedLive,
            'applied_sandbox' => $appliedSandbox,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    } catch (Throwable $e) {
        if (PHP_SAPI !== 'cli') {
            http_response_code(500);
        }
        echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE) . PHP_EOL;
        exit(1);
    }
}
