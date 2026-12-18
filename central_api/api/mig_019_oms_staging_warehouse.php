<?php
/**
 * Migration 019: Virtual Staging Warehouse ("انبار مجازی کنارگذاری / سبد ارسال")
 *
 * Strictly additive and idempotent. Safe on both dafeir_server and dafeir_oms_sandbox.
 * Executable via CLI (`php api/mig_019_oms_staging_warehouse.php`) or authenticated HTTP (`X-API-KEY: UI_API_KEY`).
 */

if (PHP_SAPI !== 'cli') {
    header('Content-Type: application/json; charset=utf-8');
    require_once __DIR__ . '/auth_check.php';
    check_api_key([UI_API_KEY]);
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/oms/OmsDb.php';

function runOmsMigration019(PDO $db): array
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

    // 1. Extend oms_locations for staging classification & sellable/active flags
    if ($hasTable('oms_locations')) {
        $ltStmt = $db->prepare(
            "SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'oms_locations' AND COLUMN_NAME = 'location_type'"
        );
        $ltStmt->execute();
        $ltType = (string) $ltStmt->fetchColumn();
        if ($ltType !== '' && stripos($ltType, "'STAGING'") === false) {
            $db->exec(
                "ALTER TABLE oms_locations MODIFY COLUMN location_type
                 ENUM('PHYSICAL_OWN','PHYSICAL_CONSIGNMENT_IN','QUARANTINE','DAMAGED','TRANSIT_OUT','SNAPP_FBS','RETURN_TRANSIT','UNEXPLAINED','CLAIM','STAGING')
                 NOT NULL"
            );
            $applied[] = 'oms_locations.location_type+STAGING';
        }

        if (!$hasColumn('oms_locations', 'is_staging')) {
            $afterCol = $hasColumn('oms_locations', 'is_out_of_orbit') ? 'is_out_of_orbit' : 'is_sellable_online';
            $db->exec("ALTER TABLE oms_locations ADD COLUMN is_staging TINYINT(1) NOT NULL DEFAULT 0 AFTER {$afterCol}");
            $applied[] = 'oms_locations.is_staging';
        }

        $addedSellable = false;
        if (!$hasColumn('oms_locations', 'is_sellable')) {
            $db->exec("ALTER TABLE oms_locations ADD COLUMN is_sellable TINYINT(1) NOT NULL DEFAULT 1 AFTER is_staging");
            $applied[] = 'oms_locations.is_sellable';
            $addedSellable = true;
        }

        if (!$hasColumn('oms_locations', 'is_active')) {
            $db->exec("ALTER TABLE oms_locations ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER is_sellable");
            $applied[] = 'oms_locations.is_active';
        }

        if ($addedSellable) {
            $db->exec(
                "UPDATE oms_locations
                 SET is_sellable = CASE
                     WHEN is_sellable_online = 1 AND is_staging = 0 AND location_type IN ('PHYSICAL_OWN','PHYSICAL_CONSIGNMENT_IN') THEN 1
                     ELSE 0
                 END"
            );
            $applied[] = 'oms_locations.is_sellable_backfill';
        }

        if (!$hasIndex('oms_locations', 'idx_staging_active')) {
            $db->exec("ALTER TABLE oms_locations ADD INDEX idx_staging_active (is_staging, is_active, is_sellable)");
            $applied[] = 'oms_locations.idx_staging_active';
        }

        // Seed default virtual staging warehouse STG-1 if none exists
        $stgChk = (int) $db->query("SELECT COUNT(*) FROM oms_locations WHERE is_staging = 1")->fetchColumn();
        if ($stgChk === 0) {
            $byCode = $db->prepare("SELECT id FROM oms_locations WHERE code = 'STG-1' LIMIT 1");
            $byCode->execute();
            $existingStgId = (int) $byCode->fetchColumn();

            if ($existingStgId > 0) {
                $db->prepare(
                    "UPDATE oms_locations
                     SET location_type = 'STAGING',
                         is_sellable_online = 0,
                         is_out_of_orbit = 0,
                         is_staging = 1,
                         is_sellable = 0,
                         is_active = 1,
                         allocation_priority = NULL
                     WHERE id = :id"
                )->execute([':id' => $existingStgId]);
                $applied[] = 'seed:update_STG-1';
            } else {
                $hasName = $hasColumn('oms_locations', 'name');
                $hasOrbit = $hasColumn('oms_locations', 'is_out_of_orbit');
                if ($hasName && $hasOrbit) {
                    $db->prepare(
                        "INSERT INTO oms_locations
                            (code, name, legacy_warehouse_id, location_type, owner_type, vendor_id,
                             is_sellable_online, is_out_of_orbit, is_staging, is_sellable, is_active, allocation_priority)
                         VALUES
                            ('STG-1', 'انبار کنارگذاری (سبد ارسال)', NULL, 'STAGING', 'VIANZA', NULL,
                             0, 0, 1, 0, 1, NULL)"
                    )->execute();
                } else {
                    $db->prepare(
                        "INSERT INTO oms_locations
                            (code, legacy_warehouse_id, location_type, owner_type, vendor_id,
                             is_sellable_online, is_staging, is_sellable, is_active, allocation_priority)
                         VALUES
                            ('STG-1', NULL, 'STAGING', 'VIANZA', NULL,
                             0, 1, 0, 1, NULL)"
                    )->execute();
                }
                $applied[] = 'seed:STG-1';
            }
        }
    }

    // 2. Legacy warehouses table classification flags (so legacy queries can also strictly exclude non-sellable/staging)
    if ($hasTable('warehouses')) {
        if (!$hasColumn('warehouses', 'is_staging')) {
            $db->exec("ALTER TABLE warehouses ADD COLUMN is_staging TINYINT(1) NOT NULL DEFAULT 0");
            $applied[] = 'warehouses.is_staging';
        }
        if (!$hasColumn('warehouses', 'is_sellable')) {
            $db->exec("ALTER TABLE warehouses ADD COLUMN is_sellable TINYINT(1) NOT NULL DEFAULT 1 AFTER is_staging");
            $applied[] = 'warehouses.is_sellable';
        }
    }

    // 3. Seed staging_routing in system_settings
    if ($hasTable('system_settings') && $hasTable('oms_locations')) {
        $stgId = (int) $db->query("SELECT id FROM oms_locations WHERE is_staging = 1 ORDER BY id ASC LIMIT 1")->fetchColumn();
        if ($stgId > 0) {
            $chkSet = $db->prepare("SELECT COUNT(*) FROM system_settings WHERE setting_key = 'staging_routing'");
            $chkSet->execute();
            if ((int) $chkSet->fetchColumn() === 0) {
                $cfg = [
                    'default_staging_location_id' => $stgId,
                    'express_staging_location_id' => null,
                    'normal_staging_location_id' => null,
                    'stale_warning_hours' => 24,
                ];
                $db->prepare(
                    "INSERT INTO system_settings (setting_key, setting_value, description)
                     VALUES ('staging_routing', :val, :descr)"
                )->execute([
                    ':val' => json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ':descr' => 'تنظیمات مسیریابی انبارهای مجازی کنارگذاری (سبد ارسال)',
                ]);
                $applied[] = 'seed:staging_routing';
            }
        }
    }

    // 4. Extend oms_units with staging_location_id & staged_at
    if ($hasTable('oms_units')) {
        if (!$hasColumn('oms_units', 'staging_location_id')) {
            $db->exec("ALTER TABLE oms_units ADD COLUMN staging_location_id SMALLINT(5) UNSIGNED NULL DEFAULT NULL AFTER current_location_id");
            $applied[] = 'oms_units.staging_location_id';
        }
        if (!$hasColumn('oms_units', 'staged_at')) {
            $db->exec("ALTER TABLE oms_units ADD COLUMN staged_at DATETIME NULL DEFAULT NULL AFTER staging_location_id");
            $applied[] = 'oms_units.staged_at';
        }
        if (!$hasIndex('oms_units', 'idx_oms_units_staging')) {
            $db->exec("ALTER TABLE oms_units ADD INDEX idx_oms_units_staging (staging_location_id, staged_at)");
            $applied[] = 'oms_units.idx_oms_units_staging';
        }
    }

    // 5. Create staging_warehouse_movements ledger table
    if (!$hasTable('staging_warehouse_movements')) {
        $db->exec("
            CREATE TABLE staging_warehouse_movements (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                staging_location_id SMALLINT(5) UNSIGNED NOT NULL,
                source_location_id SMALLINT(5) UNSIGNED NULL DEFAULT NULL,
                unit_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                order_number VARCHAR(64) NULL DEFAULT NULL,
                flow_type ENUM('EXPRESS','NORMAL','FBM','MANUAL') NOT NULL DEFAULT 'EXPRESS',
                sku VARCHAR(100) NOT NULL,
                product_name VARCHAR(255) NULL DEFAULT NULL,
                size VARCHAR(32) NULL DEFAULT NULL,
                quantity INT(11) NOT NULL DEFAULT 1,
                movement_type ENUM('STAGING_IN','STAGING_OUT_HANDOVER','STAGING_RETURN_CANCEL','STAGING_RETURN_SUB','STAGING_MANUAL_OUT') NOT NULL,
                actor_id INT(11) NULL DEFAULT NULL,
                actor_username VARCHAR(64) NULL DEFAULT NULL,
                note VARCHAR(500) NULL DEFAULT NULL,
                idempotency_key VARCHAR(128) NULL DEFAULT NULL,
                reversed_berelian_batch_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_stg_mov_idemp (idempotency_key),
                KEY idx_stg_loc_created (staging_location_id, created_at),
                KEY idx_stg_unit (unit_id, movement_type),
                KEY idx_stg_order (order_number),
                KEY idx_stg_sku (sku),
                KEY idx_stg_type_date (movement_type, created_at),
                KEY idx_stg_rev_berelian (reversed_berelian_batch_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        $applied[] = 'table:staging_warehouse_movements';
    } else {
        if (!$hasColumn('staging_warehouse_movements', 'reversed_berelian_batch_id')) {
            $db->exec("ALTER TABLE staging_warehouse_movements ADD COLUMN reversed_berelian_batch_id BIGINT(20) UNSIGNED NULL DEFAULT NULL AFTER idempotency_key");
            $applied[] = 'staging_warehouse_movements.reversed_berelian_batch_id';
        }
        if (!$hasIndex('staging_warehouse_movements', 'idx_stg_rev_berelian')) {
            $db->exec("ALTER TABLE staging_warehouse_movements ADD INDEX idx_stg_rev_berelian (reversed_berelian_batch_id)");
            $applied[] = 'staging_warehouse_movements.idx_stg_rev_berelian';
        }
    }

    return $applied;
}

if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    try {
        $results = [];
        $mainDb = (new Database())->getConnection();
        $mainDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $results['live'] = [
            'database' => DB_NAME,
            'applied' => runOmsMigration019($mainDb),
        ];

        $chkSb = $mainDb->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = :sn");
        $chkSb->execute([':sn' => OmsDb::SANDBOX_DB_NAME]);
        if ((int) $chkSb->fetchColumn() > 0) {
            $sbDb = (new Database(OmsDb::SANDBOX_DB_NAME))->getConnection();
            $sbDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $results['sandbox'] = [
                'database' => OmsDb::SANDBOX_DB_NAME,
                'applied' => runOmsMigration019($sbDb),
            ];
        }

        echo json_encode([
            'success' => true,
            'migration' => 'mig_019_oms_staging_warehouse',
            'results' => $results,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    } catch (Throwable $e) {
        if (PHP_SAPI !== 'cli') {
            http_response_code(500);
        }
        echo json_encode([
            'success' => false,
            'error' => $e->getMessage(),
        ], JSON_UNESCAPED_UNICODE) . PHP_EOL;
        exit(1);
    }
}
