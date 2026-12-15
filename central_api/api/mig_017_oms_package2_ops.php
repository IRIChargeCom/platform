<?php
/**
 * Migration 017: Package 2 — Dynamic Warehouses & Out-of-Orbit Mode,
 * Inter-Warehouse Transfers, Station 2 Basket Check, Configurable Validation,
 * Pezhvak Current Account Ledger & Hesabix-Ready Hooks.
 *
 * Strictly additive and idempotent. Safe on both live and Sandbox schemas.
 * Executable via CLI (`php api/mig_017_oms_package2_ops.php`) or authenticated HTTP (`X-API-KEY: UI_API_KEY`).
 */

if (PHP_SAPI !== 'cli') {
    header('Content-Type: application/json; charset=utf-8');
    require_once __DIR__ . '/auth_check.php';
    check_api_key([UI_API_KEY]);
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

function runOmsMigration017(PDO $db): array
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

    // 1. oms_locations
    if ($hasTable('oms_locations')) {
        if (!$hasColumn('oms_locations', 'name')) {
            $db->exec("ALTER TABLE oms_locations ADD COLUMN name VARCHAR(100) NULL DEFAULT NULL AFTER code");
            $applied[] = 'oms_locations.name';
        }
        if (!$hasColumn('oms_locations', 'is_out_of_orbit')) {
            $db->exec("ALTER TABLE oms_locations ADD COLUMN is_out_of_orbit TINYINT(1) NOT NULL DEFAULT 0 AFTER is_sellable_online");
            $applied[] = 'oms_locations.is_out_of_orbit';
        }
        if (!$hasIndex('oms_locations', 'idx_sellable_orbit_priority')) {
            $db->exec("ALTER TABLE oms_locations ADD INDEX idx_sellable_orbit_priority (is_sellable_online, is_out_of_orbit, allocation_priority)");
            $applied[] = 'oms_locations.idx_sellable_orbit_priority';
        }
        $defaultNames = [
            'W1' => 'پاندا (انبار ۱)',
            'W3' => 'ویانزا (انبار ۳)',
            'W2' => 'پژواک (امانی)',
            'W1_QC' => 'قرنطینه (QC)',
            'W1_DAMAGED' => 'ضایعات / آسیب‌دیده',
        ];
        $updName = $db->prepare("UPDATE oms_locations SET name = :nm WHERE code = :cd AND (name IS NULL OR name = '')");
        foreach ($defaultNames as $cd => $nm) {
            $updName->execute([':nm' => $nm, ':cd' => $cd]);
        }
    }

    // 2. oms_units basket check columns
    if ($hasTable('oms_units')) {
        if (!$hasColumn('oms_units', 'basket_checked_at')) {
            $db->exec("ALTER TABLE oms_units ADD COLUMN basket_checked_at DATETIME NULL DEFAULT NULL AFTER delivered_at");
            $applied[] = 'oms_units.basket_checked_at';
        }
        if (!$hasColumn('oms_units', 'basket_checked_by')) {
            $db->exec("ALTER TABLE oms_units ADD COLUMN basket_checked_by INT(11) NULL DEFAULT NULL AFTER basket_checked_at");
            $applied[] = 'oms_units.basket_checked_by';
        }
    }

    // 3. Inter-Warehouse Transfers
    if (!$hasTable('oms_warehouse_transfers')) {
        $db->exec("
            CREATE TABLE oms_warehouse_transfers (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                transfer_number VARCHAR(64) NOT NULL,
                transfer_group_id CHAR(36) NOT NULL,
                from_location_id SMALLINT UNSIGNED NOT NULL,
                to_location_id SMALLINT UNSIGNED NOT NULL,
                total_items INT(11) NOT NULL DEFAULT 0,
                total_qty INT(11) NOT NULL DEFAULT 0,
                note VARCHAR(500) NULL DEFAULT NULL,
                actor_user_id INT(11) NULL DEFAULT NULL,
                actor_username VARCHAR(64) NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_transfer_number (transfer_number),
                KEY idx_transfer_group (transfer_group_id),
                KEY idx_from_to_date (from_location_id, to_location_id, created_at),
                KEY idx_created_at (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        $applied[] = 'table:oms_warehouse_transfers';
    }

    if (!$hasTable('oms_warehouse_transfer_items')) {
        $db->exec("
            CREATE TABLE oms_warehouse_transfer_items (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                transfer_id BIGINT(20) UNSIGNED NOT NULL,
                sku VARCHAR(100) NOT NULL,
                qty INT(11) NOT NULL,
                from_on_hand_before INT(11) NOT NULL DEFAULT 0,
                from_on_hand_after INT(11) NOT NULL DEFAULT 0,
                to_on_hand_before INT(11) NOT NULL DEFAULT 0,
                to_on_hand_after INT(11) NOT NULL DEFAULT 0,
                movement_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                item_note VARCHAR(255) NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_transfer_id (transfer_id),
                KEY idx_sku (sku)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        $applied[] = 'table:oms_warehouse_transfer_items';
    }

    // 4. Pezhvak Current Account Ledger + Hesabix hooks
    if (!$hasTable('oms_partner_ledger_entries')) {
        $db->exec("
            CREATE TABLE oms_partner_ledger_entries (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                partner_code VARCHAR(32) NOT NULL DEFAULT 'PEZHVAK',
                vendor_id INT(10) UNSIGNED NULL DEFAULT NULL,
                entry_type ENUM('CONSIGNMENT_SALE','CONSIGNMENT_RETURN','COMMISSION','PAYMENT','MANUAL_CREDIT','MANUAL_DEBIT') NOT NULL,
                direction ENUM('CREDIT','DEBIT') NOT NULL,
                amount DECIMAL(16,0) NOT NULL,
                signed_amount DECIMAL(16,0) NOT NULL,
                entry_date DATE NOT NULL,
                payable_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                unit_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                order_number VARCHAR(64) NULL DEFAULT NULL,
                sku VARCHAR(100) NULL DEFAULT NULL,
                commission_rate DECIMAL(6,4) NULL DEFAULT NULL,
                reference_no VARCHAR(100) NULL DEFAULT NULL,
                description VARCHAR(500) NULL DEFAULT NULL,
                actor_user_id INT(11) NULL DEFAULT NULL,
                actor_username VARCHAR(64) NULL DEFAULT NULL,
                idempotency_key VARCHAR(128) NULL DEFAULT NULL,
                external_accounting_provider VARCHAR(32) NULL DEFAULT NULL,
                external_accounting_id VARCHAR(100) NULL DEFAULT NULL,
                external_synced_at DATETIME NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_ledger_ikey (idempotency_key),
                KEY idx_partner_date (partner_code, entry_date, id),
                KEY idx_entry_type (entry_type, entry_date),
                KEY idx_payable_id (payable_id),
                KEY idx_unit_id (unit_id),
                KEY idx_ext_accounting (external_accounting_provider, external_accounting_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        $applied[] = 'table:oms_partner_ledger_entries';
    }

    if ($hasTable('oms_pezhvak_payables')) {
        $pezhCols = [
            'external_accounting_provider' => 'VARCHAR(32) NULL DEFAULT NULL AFTER settlement_note',
            'external_accounting_id' => 'VARCHAR(100) NULL DEFAULT NULL AFTER external_accounting_provider',
            'external_synced_at' => 'DATETIME NULL DEFAULT NULL AFTER external_accounting_id',
        ];
        foreach ($pezhCols as $col => $def) {
            if (!$hasColumn('oms_pezhvak_payables', $col)) {
                $db->exec("ALTER TABLE oms_pezhvak_payables ADD COLUMN {$col} {$def}");
                $applied[] = "oms_pezhvak_payables.{$col}";
            }
        }
    }

    // 5. Configurable settings defaults
    if ($hasTable('system_settings')) {
        $defaults = [
            ['require_mobile_manual_order', '0', 'اجباری بودن موبایل در ثبت سفارش چندکاناله'],
            ['require_neighborhood_manual_order', '0', 'اجباری بودن منطقه/محله در ثبت سفارش چندکاناله'],
            ['require_mobile_express_pop', '0', 'اجباری بودن موبایل در تحویل اکسپرس (POP)'],
            ['require_neighborhood_express_pop', '0', 'اجباری بودن منطقه/محله در تحویل اکسپرس (POP)'],
            ['unit_barcode_print_mode', 'BIXOLON', 'حالت چاپ برچسب واحدهای ایستگاه ۲ (BIXOLON یا THERMAL_57_SLIP)'],
        ];
        $insSet = $db->prepare(
            "INSERT IGNORE INTO system_settings (setting_key, setting_value, description) VALUES (:k, :v, :d)"
        );
        foreach ($defaults as [$k, $v, $d]) {
            $insSet->execute([':k' => $k, ':v' => $v, ':d' => $d]);
        }
        $applied[] = 'system_settings:package2_defaults';
    }

    return $applied;
}

if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    try {
        $db = (new Database())->getConnection();
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $appliedLive = runOmsMigration017($db);

        $appliedSandbox = [];
        $sbChk = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = 'dafeir_oms_sandbox'")->fetchColumn();
        if ((int) $sbChk > 0) {
            $sbDb = (new Database('dafeir_oms_sandbox'))->getConnection();
            $sbDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $appliedSandbox = runOmsMigration017($sbDb);
        }

        echo json_encode([
            'success' => true,
            'migration' => '017_oms_package2_ops',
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
