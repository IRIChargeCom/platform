-- ============================================================================
-- Migration 018: Package 3 — Contextual Gear-Icon RBAC, Field-Level Masking,
-- Warehouse Scoping, Real-Time Local/Online Session Policy, Store IP Heartbeat,
-- and Optional Trusted Device Lock.
-- Server: 10.4.32-MariaDB | Charset: utf8mb4 / utf8mb4_general_ci
-- Strictly additive and idempotent on both dafeir_server and dafeir_oms_sandbox.
-- ============================================================================

-- 1. Extend roles with granular field_permissions, warehouse scope, access policy & work hours
ALTER TABLE roles
    ADD COLUMN IF NOT EXISTS field_permissions TEXT NULL DEFAULT NULL AFTER permissions,
    ADD COLUMN IF NOT EXISTS allowed_location_codes TEXT NULL DEFAULT NULL AFTER allowed_categories,
    ADD COLUMN IF NOT EXISTS access_policy ENUM('ONLINE','SHOP_NETWORK_ONLY','TRUSTED_DEVICE') NOT NULL DEFAULT 'ONLINE' AFTER allowed_location_codes,
    ADD COLUMN IF NOT EXISTS allowed_store_code VARCHAR(32) NULL DEFAULT NULL AFTER access_policy,
    ADD COLUMN IF NOT EXISTS allowed_static_ips TEXT NULL DEFAULT NULL AFTER allowed_store_code,
    ADD COLUMN IF NOT EXISTS require_trusted_device TINYINT(1) NOT NULL DEFAULT 0 AFTER allowed_static_ips,
    ADD COLUMN IF NOT EXISTS work_hours_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER require_trusted_device,
    ADD COLUMN IF NOT EXISTS work_hours_start TIME NULL DEFAULT NULL AFTER work_hours_enabled,
    ADD COLUMN IF NOT EXISTS work_hours_end TIME NULL DEFAULT NULL AFTER work_hours_start;

-- 2. Extend users with optional per-user policy overrides (preserving is_local_only)
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS access_policy_override ENUM('INHERIT','ONLINE','SHOP_NETWORK_ONLY','TRUSTED_DEVICE') NOT NULL DEFAULT 'INHERIT' AFTER is_local_only,
    ADD COLUMN IF NOT EXISTS require_trusted_device_override TINYINT(1) NULL DEFAULT NULL AFTER access_policy_override;

-- 3. Store network heartbeats for dynamic shop IP updates from pachin_agent
CREATE TABLE IF NOT EXISTS store_network_heartbeats (
    store_code VARCHAR(32) NOT NULL,
    public_ip VARCHAR(45) NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    agent_label VARCHAR(100) NULL DEFAULT NULL,
    PRIMARY KEY (store_code),
    KEY idx_heartbeat_updated (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 4. Optional Trusted Device Lock registry
CREATE TABLE IF NOT EXISTS trusted_devices (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 5. Seed default role: فروشگاه پژواک (pezhvak_shop)
INSERT IGNORE INTO roles (
    name,
    slug,
    permissions,
    field_permissions,
    description,
    allowed_categories,
    allowed_location_codes,
    access_policy,
    allowed_store_code,
    allowed_static_ips,
    require_trusted_device,
    work_hours_enabled,
    work_hours_start,
    work_hours_end
) VALUES (
    'فروشگاه پژواک',
    'pezhvak_shop',
    '["oms_hub","oms_station_2","oms_station_2_manual_order","oms_station_2_express_pop","oms_station_2_print","product_search"]',
    '{"show_prices":false,"show_sales_source":false,"show_customer_phone":false,"allow_manual_warehouse_override":false,"allow_free_substitution":true,"allow_without_barcode":true}',
    'گروه کاربری پیش‌فرض فروشگاه همکار پژواک (فقط ایستگاه ۲، انبار W2، بدون قیمت و منبع فروش)',
    NULL,
    '["W2"]',
    'ONLINE',
    'PEZHVAK',
    NULL,
    0,
    0,
    NULL,
    NULL
);
