<?php
/**
 * Migration 015: Pachin OMS Phase 6 — Brilian Daily Batch Bridge, Bidirectional Echo Guard,
 * Multi-Channel Ops, Pezhvak 14% Settlement & User Audit Trail.
 *
 * Strictly additive and idempotent.
 * Executable via CLI (`php api/mig_015_oms_phase6_berelian_channels.php`) or authenticated HTTP (`X-API-KEY: UI_API_KEY`).
 */

if (PHP_SAPI !== 'cli') {
    header('Content-Type: application/json; charset=utf-8');
    require_once __DIR__ . '/auth_check.php';
    check_api_key([UI_API_KEY]);
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

function runOmsMigration015(PDO $db): array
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

    // 1. users.berelian_userno
    if ($hasTable('users')) {
        if (!$hasColumn('users', 'berelian_userno')) {
            $db->exec("ALTER TABLE users ADD COLUMN berelian_userno INT(11) NULL DEFAULT NULL AFTER is_local_only");
            $applied[] = 'users.berelian_userno';
        }
        if (!$hasIndex('users', 'idx_users_berelian_userno')) {
            $db->exec("ALTER TABLE users ADD INDEX idx_users_berelian_userno (berelian_userno)");
            $applied[] = 'users.idx_users_berelian_userno';
        }
    }

    // 2. oms_sales_channels
    if (!$hasTable('oms_sales_channels')) {
        $db->exec("
            CREATE TABLE oms_sales_channels (
                code VARCHAR(40) NOT NULL,
                name VARCHAR(100) NOT NULL,
                channel_type ENUM('MARKETPLACE','WEBSITE','IN_STORE','OTHER') NOT NULL DEFAULT 'OTHER',
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                requires_snapp_sync TINYINT(1) NOT NULL DEFAULT 0,
                default_print_receipt TINYINT(1) NOT NULL DEFAULT 1,
                sort_order INT(11) NOT NULL DEFAULT 100,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (code),
                KEY idx_active_sort (is_active, sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        $applied[] = 'table:oms_sales_channels';
    }

    $seedChannels = [
        ['SNAPP', 'اسنپ‌شاپ', 'MARKETPLACE', 1, 1, 0, 10],
        ['WOO', 'سایت ووکامرس', 'WEBSITE', 1, 0, 1, 20],
        ['BASALAM', 'باسلام', 'MARKETPLACE', 1, 0, 1, 30],
        ['PASAZH', 'پاساژ', 'MARKETPLACE', 1, 0, 1, 40],
        ['POS_BERELIAN', 'فروش حضوری برلیان', 'IN_STORE', 1, 0, 0, 50],
        ['ONLINE_IN_STORE', 'مشتری اینترنتی حضوری', 'IN_STORE', 1, 0, 1, 60],
    ];
    $chStmt = $db->prepare(
        "INSERT IGNORE INTO oms_sales_channels
            (code, name, channel_type, is_active, requires_snapp_sync, default_print_receipt, sort_order)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
    );
    foreach ($seedChannels as $ch) {
        $chStmt->execute($ch);
    }

    // 3. oms_berelian_batches & oms_berelian_batch_lines
    if (!$hasTable('oms_berelian_batches')) {
        $db->exec("
            CREATE TABLE oms_berelian_batches (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                batch_key VARCHAR(120) NOT NULL,
                batch_type ENUM('ONLINE_DAILY_SALE','ONLINE_RETURN','STOCK_ADJUSTMENT') NOT NULL,
                batch_date DATE NOT NULL,
                tcode INT(11) NOT NULL,
                maliat_percent DECIMAL(6,2) NOT NULL DEFAULT 0.00,
                status ENUM('DRAFT','QUEUED','SYNCED','FAILED') NOT NULL DEFAULT 'DRAFT',
                queue_id INT(11) NULL DEFAULT NULL,
                brilian_marker VARCHAR(40) NULL DEFAULT NULL,
                document_code INT(11) NULL DEFAULT NULL,
                document_number BIGINT(20) NULL DEFAULT NULL,
                total_amount DECIMAL(16,2) NOT NULL DEFAULT 0.00,
                header_comment VARCHAR(100) NULL DEFAULT NULL,
                baseline_snapshot_json LONGTEXT NULL,
                created_by_user_id INT(11) NULL DEFAULT NULL,
                created_by_username VARCHAR(64) NULL DEFAULT NULL,
                last_error TEXT NULL,
                sent_at DATETIME NULL DEFAULT NULL,
                synced_at DATETIME NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_batch_key (batch_key),
                KEY idx_doc_code (document_code),
                KEY idx_marker (brilian_marker),
                KEY idx_queue_id (queue_id),
                KEY idx_status_date (status, batch_date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        $applied[] = 'table:oms_berelian_batches';
    }

    if (!$hasTable('oms_berelian_batch_lines')) {
        $db->exec("
            CREATE TABLE oms_berelian_batch_lines (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                batch_id BIGINT(20) UNSIGNED NOT NULL,
                s_index INT(11) NOT NULL,
                order_ref VARCHAR(100) NULL DEFAULT NULL,
                unit_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                movement_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                channel_code VARCHAR(40) NULL DEFAULT NULL,
                customer_name VARCHAR(150) NULL DEFAULT NULL,
                ordered_sku VARCHAR(100) NOT NULL,
                shipped_sku VARCHAR(100) NOT NULL,
                item_code INT(11) NULL DEFAULT NULL,
                warehouse_id INT(11) NOT NULL,
                quantity INT(11) NOT NULL,
                purchase_price DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                maliat_percent DECIMAL(6,2) NOT NULL DEFAULT 0.00,
                line_comment VARCHAR(100) NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_batch_idx (batch_id, s_index),
                KEY idx_unit (unit_id),
                KEY idx_movement (movement_id),
                KEY idx_shipped_sku (shipped_sku)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        $applied[] = 'table:oms_berelian_batch_lines';
    }

    // 4. oms_berelian_edit_alerts
    if (!$hasTable('oms_berelian_edit_alerts')) {
        $db->exec("
            CREATE TABLE oms_berelian_edit_alerts (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                batch_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                document_code INT(11) NOT NULL,
                document_number BIGINT(20) NULL DEFAULT NULL,
                event_type VARCHAR(64) NOT NULL,
                source_log_id BIGINT(20) NULL DEFAULT NULL,
                berelian_userno INT(11) NULL DEFAULT NULL,
                resolved_user_id INT(11) NULL DEFAULT NULL,
                resolved_username VARCHAR(64) NULL DEFAULT NULL,
                diff_json LONGTEXT NOT NULL,
                matched_lines_json LONGTEXT NULL,
                incoming_snapshot_json LONGTEXT NULL,
                status ENUM('PENDING','APPLIED_INTENTIONAL','IGNORED_ACCIDENTAL') NOT NULL DEFAULT 'PENDING',
                decision_note VARCHAR(255) NULL DEFAULT NULL,
                decided_by_user_id INT(11) NULL DEFAULT NULL,
                decided_by_username VARCHAR(64) NULL DEFAULT NULL,
                decided_at DATETIME NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_status_created (status, created_at),
                KEY idx_doc_code (document_code),
                KEY idx_source_log (source_log_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        $applied[] = 'table:oms_berelian_edit_alerts';
    }

    // 5. oms_manual_orders & oms_manual_order_items
    if (!$hasTable('oms_manual_orders')) {
        $db->exec("
            CREATE TABLE oms_manual_orders (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                order_number VARCHAR(64) NOT NULL,
                channel_code VARCHAR(40) NOT NULL,
                external_order_number VARCHAR(64) NULL DEFAULT NULL,
                customer_name VARCHAR(150) NULL DEFAULT NULL,
                customer_mobile VARCHAR(32) NULL DEFAULT NULL,
                purchase_method ENUM('ONLINE','IN_STORE') NOT NULL DEFAULT 'ONLINE',
                header_note VARCHAR(255) NULL DEFAULT NULL,
                status ENUM('ACTIVE','PACKED','COMPLETED','PARTIAL_RETURN','RETURNED','CANCELLED') NOT NULL DEFAULT 'ACTIVE',
                berelian_document_code INT(11) NULL DEFAULT NULL,
                berelian_document_number BIGINT(20) NULL DEFAULT NULL,
                berelian_userno INT(11) NULL DEFAULT NULL,
                actor_user_id INT(11) NULL DEFAULT NULL,
                actor_username VARCHAR(64) NULL DEFAULT NULL,
                external_actor_code VARCHAR(64) NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_channel_order (channel_code, order_number),
                KEY idx_ext_order (external_order_number),
                KEY idx_customer (customer_name),
                KEY idx_mobile (customer_mobile),
                KEY idx_status_created (status, created_at),
                KEY idx_berelian_doc (berelian_document_code)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        $applied[] = 'table:oms_manual_orders';
    }

    if (!$hasTable('oms_manual_order_items')) {
        $db->exec("
            CREATE TABLE oms_manual_order_items (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                manual_order_id BIGINT(20) UNSIGNED NOT NULL,
                unit_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                line_index INT(11) NOT NULL DEFAULT 1,
                ordered_sku VARCHAR(100) NOT NULL,
                shipped_sku VARCHAR(100) NULL DEFAULT NULL,
                qty INT(11) NOT NULL DEFAULT 1,
                unit_price DECIMAL(14,0) NOT NULL DEFAULT 0,
                purchase_price DECIMAL(14,0) NOT NULL DEFAULT 0,
                item_note VARCHAR(255) NULL DEFAULT NULL,
                status ENUM('ACTIVE','RETURNED','EXCHANGED','CANCELLED') NOT NULL DEFAULT 'ACTIVE',
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_manual_order (manual_order_id),
                KEY idx_unit (unit_id),
                KEY idx_ordered_sku (ordered_sku)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        $applied[] = 'table:oms_manual_order_items';
    }

    // 6. Additive columns on existing OMS tables
    $unitColumns = [
        'channel_code' => "VARCHAR(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL DEFAULT NULL AFTER channel",
        'manual_order_id' => "BIGINT(20) UNSIGNED NULL DEFAULT NULL AFTER order_item_id",
        'customer_name' => "VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL DEFAULT NULL AFTER order_number",
        'purchase_method' => "VARCHAR(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL DEFAULT NULL AFTER customer_name",
        'normal_staged_at' => "DATETIME NULL DEFAULT NULL AFTER handed_over_at",
        'normal_staged_by' => "INT(11) NULL DEFAULT NULL AFTER normal_staged_at",
        'berelian_batch_id' => "BIGINT(20) UNSIGNED NULL DEFAULT NULL AFTER unit_cost",
        'berelian_return_batch_id' => "BIGINT(20) UNSIGNED NULL DEFAULT NULL AFTER berelian_batch_id",
    ];
    foreach ($unitColumns as $col => $def) {
        if (!$hasColumn('oms_units', $col)) {
            $db->exec("ALTER TABLE oms_units ADD COLUMN {$col} {$def}");
            $applied[] = "oms_units.{$col}";
        }
    }
    $unitIndexes = [
        'idx_units_channel_code' => "(channel_code, state)",
        'idx_units_manual_order' => "(manual_order_id)",
        'idx_units_berelian_batch' => "(berelian_batch_id)",
        'idx_units_normal_staged' => "(normal_staged_at)",
    ];
    foreach ($unitIndexes as $idx => $cols) {
        if (!$hasIndex('oms_units', $idx)) {
            $db->exec("ALTER TABLE oms_units ADD INDEX {$idx} {$cols}");
            $applied[] = "oms_units.{$idx}";
        }
    }

    $actorCols = [
        'actor_user_id' => "INT(11) NULL DEFAULT NULL AFTER actor_id",
        'actor_username' => "VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL DEFAULT NULL AFTER actor_user_id",
        'external_actor_code' => "VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL DEFAULT NULL AFTER actor_username",
    ];
    foreach (['oms_unit_state_logs', 'oms_stock_movements'] as $tbl) {
        foreach ($actorCols as $col => $def) {
            if (!$hasColumn($tbl, $col)) {
                $db->exec("ALTER TABLE {$tbl} ADD COLUMN {$col} {$def}");
                $applied[] = "{$tbl}.{$col}";
            }
        }
    }

    if (!$hasColumn('oms_stock_movements', 'berelian_batch_id')) {
        $db->exec("ALTER TABLE oms_stock_movements ADD COLUMN berelian_batch_id BIGINT(20) UNSIGNED NULL DEFAULT NULL AFTER ref_id");
        $applied[] = 'oms_stock_movements.berelian_batch_id';
    }
    if (!$hasIndex('oms_stock_movements', 'idx_mov_berelian_batch')) {
        $db->exec("ALTER TABLE oms_stock_movements ADD INDEX idx_mov_berelian_batch (berelian_batch_id)");
        $applied[] = 'oms_stock_movements.idx_mov_berelian_batch';
    }

    $pezhCols = [
        'settled_at' => "DATETIME NULL DEFAULT NULL AFTER berelian_batch_id",
        'settled_by_user_id' => "INT(11) NULL DEFAULT NULL AFTER settled_at",
        'settlement_ref' => "VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL DEFAULT NULL AFTER settled_by_user_id",
        'settlement_note' => "VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL DEFAULT NULL AFTER settlement_ref",
    ];
    foreach ($pezhCols as $col => $def) {
        if (!$hasColumn('oms_pezhvak_payables', $col)) {
            $db->exec("ALTER TABLE oms_pezhvak_payables ADD COLUMN {$col} {$def}");
            $applied[] = "oms_pezhvak_payables.{$col}";
        }
    }

    // 7. System Settings Defaults
    if ($hasTable('system_settings')) {
        $defaults = [
            ['berelian_sync_enabled', '0', 'فعال‌سازی ارسال تجمیعی به برلیان (0=غیرفعال/ایمن، 1=فعال)'],
            ['berelian_daily_sync_time', '23:59', 'ساعت برش تجمیع روزانه اسناد فروش آنلاین به برلیان'],
            ['berelian_tcode_online', '13', 'کد طرف‌حساب برلیان برای سفارشات و مرجوعی‌های آنلاین (پیش‌فرض 13 - اینترنتی احمدزاده)'],
            ['berelian_tcode_adjustment', '33', 'کد طرف‌حساب برلیان برای اسناد اصلاح موجودی/انبارگردانی (پیش‌فرض 33 - اصلاحات)'],
            ['berelian_maliat_percent_online', '14', 'درصد کارمزد/مالیات ارسالی در ستون maliat برلیان برای اسناد آنلاین'],
            ['berelian_maliat_percent_adjustment', '0', 'درصد مالیات ارسالی در ستون maliat برلیان برای اسناد اصلاح موجودی'],
            ['berelian_pezhvak_commission_percent', '14', 'درصد کارمزد قرارداد امانی پژواک'],
        ];
        $sStmt = $db->prepare(
            "INSERT IGNORE INTO system_settings (setting_key, setting_value, description) VALUES (?, ?, ?)"
        );
        foreach ($defaults as $row) {
            $sStmt->execute($row);
        }
        $applied[] = 'system_settings:phase6_defaults';
    }

    return $applied;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $db = (new Database())->getConnection();
    $res = runOmsMigration015($db);
    echo json_encode(['status' => 'ok', 'applied' => $res], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
} elseif (PHP_SAPI !== 'cli') {
    try {
        $db = (new Database())->getConnection();
        $res = runOmsMigration015($db);
        echo json_encode(['success' => true, 'applied' => $res], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
}
