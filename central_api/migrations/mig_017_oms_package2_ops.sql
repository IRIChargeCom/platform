-- ============================================================================
-- Migration 017: Package 2 — Dynamic Warehouses & Out-of-Orbit Mode,
-- Inter-Warehouse Transfers, Station 2 Basket Check, Configurable Validation,
-- Pezhvak Current Account Ledger & Hesabix-Ready Hooks
-- Server: 10.4.32-MariaDB | Charset: utf8mb4 / utf8mb4_general_ci
-- Strictly additive and idempotent.
-- ============================================================================

-- 1. oms_locations: Persian name + explicit is_out_of_orbit toggle
ALTER TABLE oms_locations
    ADD COLUMN IF NOT EXISTS name VARCHAR(100) NULL DEFAULT NULL AFTER code,
    ADD COLUMN IF NOT EXISTS is_out_of_orbit TINYINT(1) NOT NULL DEFAULT 0 AFTER is_sellable_online;

ALTER TABLE oms_locations
    ADD INDEX IF NOT EXISTS idx_sellable_orbit_priority (is_sellable_online, is_out_of_orbit, allocation_priority);

UPDATE oms_locations SET name = 'پاندا (انبار ۱)' WHERE code = 'W1' AND (name IS NULL OR name = '');
UPDATE oms_locations SET name = 'ویانزا (انبار ۳)' WHERE code = 'W3' AND (name IS NULL OR name = '');
UPDATE oms_locations SET name = 'پژواک (امانی)' WHERE code = 'W2' AND (name IS NULL OR name = '');
UPDATE oms_locations SET name = 'قرنطینه (QC)' WHERE code = 'W1_QC' AND (name IS NULL OR name = '');
UPDATE oms_locations SET name = 'ضایعات / آسیب‌دیده' WHERE code = 'W1_DAMAGED' AND (name IS NULL OR name = '');

-- 2. oms_units: exit basket check tracking for multi-item Station 2 orders
ALTER TABLE oms_units
    ADD COLUMN IF NOT EXISTS basket_checked_at DATETIME NULL DEFAULT NULL AFTER delivered_at,
    ADD COLUMN IF NOT EXISTS basket_checked_by INT(11) NULL DEFAULT NULL AFTER basket_checked_at;

-- 3. Inter-Warehouse Transfers tables
CREATE TABLE IF NOT EXISTS oms_warehouse_transfers (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS oms_warehouse_transfer_items (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 4. Pezhvak Current Account Ledger + Hesabix Hooks
CREATE TABLE IF NOT EXISTS oms_partner_ledger_entries (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE oms_pezhvak_payables
    ADD COLUMN IF NOT EXISTS external_accounting_provider VARCHAR(32) NULL DEFAULT NULL AFTER settlement_note,
    ADD COLUMN IF NOT EXISTS external_accounting_id VARCHAR(100) NULL DEFAULT NULL AFTER external_accounting_provider,
    ADD COLUMN IF NOT EXISTS external_synced_at DATETIME NULL DEFAULT NULL AFTER external_accounting_id;

-- 5. Configurable Required Fields & Unit Barcode Print Mode
INSERT IGNORE INTO system_settings (setting_key, setting_value, description) VALUES
    ('require_mobile_manual_order', '0', 'اجباری بودن موبایل در ثبت سفارش چندکاناله'),
    ('require_neighborhood_manual_order', '0', 'اجباری بودن منطقه/محله در ثبت سفارش چندکاناله'),
    ('require_mobile_express_pop', '0', 'اجباری بودن موبایل در تحویل اکسپرس (POP)'),
    ('require_neighborhood_express_pop', '0', 'اجباری بودن منطقه/محله در تحویل اکسپرس (POP)'),
    ('unit_barcode_print_mode', 'BIXOLON', 'حالت چاپ برچسب واحدهای ایستگاه ۲ (BIXOLON یا THERMAL_57_SLIP)');
