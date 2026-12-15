<?php
/**
 * Migration 018: Package 3 — Contextual Gear-Icon RBAC, Data Masking,
 * API Security Hardening, and Real-Time Local/Online Session Enforcement.
 *
 * Strictly additive and idempotent. Safe on both dafeir_server and dafeir_oms_sandbox.
 * Executable via CLI (`php api/mig_018_oms_package3_rbac_security.php`) or authenticated HTTP (`X-API-KEY: UI_API_KEY`).
 */

if (PHP_SAPI !== 'cli') {
    header('Content-Type: application/json; charset=utf-8');
    require_once __DIR__ . '/auth_check.php';
    check_api_key([UI_API_KEY]);
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/oms/OmsDb.php';

function runOmsMigration018(PDO $db): array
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

    // 1. Extend roles table
    if ($hasTable('roles')) {
        $roleCols = [
            'field_permissions' => "ALTER TABLE roles ADD COLUMN field_permissions TEXT NULL DEFAULT NULL AFTER permissions",
            'allowed_location_codes' => "ALTER TABLE roles ADD COLUMN allowed_location_codes TEXT NULL DEFAULT NULL AFTER allowed_categories",
            'access_policy' => "ALTER TABLE roles ADD COLUMN access_policy ENUM('ONLINE','SHOP_NETWORK_ONLY','TRUSTED_DEVICE') NOT NULL DEFAULT 'ONLINE' AFTER allowed_location_codes",
            'allowed_store_code' => "ALTER TABLE roles ADD COLUMN allowed_store_code VARCHAR(32) NULL DEFAULT NULL AFTER access_policy",
            'allowed_static_ips' => "ALTER TABLE roles ADD COLUMN allowed_static_ips TEXT NULL DEFAULT NULL AFTER allowed_store_code",
            'require_trusted_device' => "ALTER TABLE roles ADD COLUMN require_trusted_device TINYINT(1) NOT NULL DEFAULT 0 AFTER allowed_static_ips",
            'work_hours_enabled' => "ALTER TABLE roles ADD COLUMN work_hours_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER require_trusted_device",
            'work_hours_start' => "ALTER TABLE roles ADD COLUMN work_hours_start TIME NULL DEFAULT NULL AFTER work_hours_enabled",
            'work_hours_end' => "ALTER TABLE roles ADD COLUMN work_hours_end TIME NULL DEFAULT NULL AFTER work_hours_start",
        ];
        foreach ($roleCols as $col => $ddl) {
            if (!$hasColumn('roles', $col)) {
                $db->exec($ddl);
                $applied[] = "roles.{$col}";
            }
        }
    }

    // 2. Extend users table
    if ($hasTable('users')) {
        $userCols = [
            'access_policy_override' => "ALTER TABLE users ADD COLUMN access_policy_override ENUM('INHERIT','ONLINE','SHOP_NETWORK_ONLY','TRUSTED_DEVICE') NOT NULL DEFAULT 'INHERIT' AFTER is_local_only",
            'require_trusted_device_override' => "ALTER TABLE users ADD COLUMN require_trusted_device_override TINYINT(1) NULL DEFAULT NULL AFTER access_policy_override",
        ];
        foreach ($userCols as $col => $ddl) {
            if (!$hasColumn('users', $col)) {
                $db->exec($ddl);
                $applied[] = "users.{$col}";
            }
        }
    }

    // 3. store_network_heartbeats
    if (!$hasTable('store_network_heartbeats')) {
        $db->exec("
            CREATE TABLE store_network_heartbeats (
                store_code VARCHAR(32) NOT NULL,
                public_ip VARCHAR(45) NOT NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                agent_label VARCHAR(100) NULL DEFAULT NULL,
                PRIMARY KEY (store_code),
                KEY idx_heartbeat_updated (updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        $applied[] = 'table:store_network_heartbeats';
    }

    // 4. trusted_devices
    if (!$hasTable('trusted_devices')) {
        $db->exec("
            CREATE TABLE trusted_devices (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id INT(11) NULL DEFAULT NULL,
                role_id INT(11) NULL DEFAULT NULL,
                device_label VARCHAR(120) NOT NULL,
                token_hash CHAR(64) NOT NULL,
                approved_by INT(11) NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                last_used_at DATETIME NULL DEFAULT NULL,
                revoked_at DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_td_token_hash (token_hash),
                KEY idx_td_role (role_id, revoked_at),
                KEY idx_td_user (user_id, revoked_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        $applied[] = 'table:trusted_devices';
    }

    // 5. Seed pezhvak_shop role if missing
    if ($hasTable('roles')) {
        $chk = $db->prepare("SELECT id FROM roles WHERE slug = 'pezhvak_shop' LIMIT 1");
        $chk->execute();
        if (!$chk->fetchColumn()) {
            $ins = $db->prepare("
                INSERT INTO roles (
                    name, slug, permissions, field_permissions, description,
                    allowed_categories, allowed_location_codes, access_policy,
                    allowed_store_code, allowed_static_ips, require_trusted_device,
                    work_hours_enabled, work_hours_start, work_hours_end
                ) VALUES (
                    :name, :slug, :perms, :fperms, :descr,
                    NULL, :locs, 'ONLINE',
                    'PEZHVAK', NULL, 0,
                    0, NULL, NULL
                )
            ");
            $ins->execute([
                ':name' => 'فروشگاه پژواک',
                ':slug' => 'pezhvak_shop',
                ':perms' => json_encode([
                    'oms_hub',
                    'oms_station_2',
                    'oms_station_2_manual_order',
                    'oms_station_2_express_pop',
                    'oms_station_2_print',
                    'product_search',
                ], JSON_UNESCAPED_UNICODE),
                ':fperms' => json_encode([
                    'show_prices' => false,
                    'show_sales_source' => false,
                    'show_customer_phone' => false,
                    'allow_manual_warehouse_override' => false,
                    'allow_free_substitution' => true,
                    'allow_without_barcode' => true,
                ], JSON_UNESCAPED_UNICODE),
                ':descr' => 'گروه کاربری پیش‌فرض فروشگاه همکار پژواک (فقط ایستگاه ۲، انبار W2، بدون قیمت و منبع فروش)',
                ':locs' => json_encode(['W2'], JSON_UNESCAPED_UNICODE),
            ]);
            $applied[] = 'seed:role_pezhvak_shop';
        }

        // Preserve existing operator role OMS access if it has legacy snapp_orders/orders_manage and no oms_* keys yet
        $opStmt = $db->query("SELECT id, permissions FROM roles WHERE slug IN ('operator','salesmoderator')");
        $updOp = $db->prepare("UPDATE roles SET permissions = :perms WHERE id = :id");
        foreach ($opStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $perms = json_decode((string) ($r['permissions'] ?? '[]'), true);
            if (!is_array($perms)) {
                continue;
            }
            $hasAnyOms = false;
            foreach ($perms as $p) {
                if (is_string($p) && str_starts_with($p, 'oms_')) {
                    $hasAnyOms = true;
                    break;
                }
            }
            if (!$hasAnyOms && (in_array('snapp_orders', $perms, true) || in_array('orders_manage', $perms, true))) {
                $merged = array_values(array_unique(array_merge($perms, [
                    'oms_hub',
                    'oms_station_1',
                    'oms_station_2',
                    'oms_station_2_manual_order',
                    'oms_station_2_express_pop',
                    'oms_station_2_print',
                    'oms_station_3',
                    'oms_station_4',
                ])));
                $updOp->execute([
                    ':perms' => json_encode($merged, JSON_UNESCAPED_UNICODE),
                    ':id' => (int) $r['id'],
                ]);
                $applied[] = 'backfill_oms_perms:role_' . $r['id'];
            }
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
            'applied' => runOmsMigration018($mainDb),
        ];

        $chkSb = $mainDb->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = :sn");
        $chkSb->execute([':sn' => OmsDb::SANDBOX_DB_NAME]);
        if ((int) $chkSb->fetchColumn() > 0) {
            $sbDb = (new Database(OmsDb::SANDBOX_DB_NAME))->getConnection();
            $sbDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $results['sandbox'] = [
                'database' => OmsDb::SANDBOX_DB_NAME,
                'applied' => runOmsMigration018($sbDb),
            ];
        }

        echo json_encode([
            'success' => true,
            'migration' => 'mig_018_oms_package3_rbac_security',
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
