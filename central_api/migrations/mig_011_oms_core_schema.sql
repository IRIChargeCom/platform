-- ============================================================================
-- Migration 011: Pachin OMS/WMS Core Schema (Phase 2)
-- Target Engine: MariaDB 10.4+ / InnoDB / utf8mb4_general_ci
-- Strictly additive (oms_* prefix only) & idempotent (CREATE TABLE IF NOT EXISTS)
-- ============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_general_ci;

-- 1. oms_vendors (Decoupled SnappShop Vendor Panel Configuration)
CREATE TABLE IF NOT EXISTS `oms_vendors` (
    `id` INT UNSIGNED NOT NULL PRIMARY KEY,
    `vendor_code` VARCHAR(32) NOT NULL,
    `label` VARCHAR(100) NOT NULL,
    `is_primary` TINYINT(1) NOT NULL DEFAULT 0,
    `prefer_fbs_drain` TINYINT(1) NOT NULL DEFAULT 0,
    `last_unit_guard_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `last_unit_threshold` INT NOT NULL DEFAULT 1,
    `store_commission_percent` DECIMAL(5,2) NOT NULL DEFAULT 14.00,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_vendor_code` (`vendor_code`),
    KEY `idx_active_primary` (`is_active`, `is_primary`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `oms_vendors`
    (`id`, `vendor_code`, `label`, `is_primary`, `prefer_fbs_drain`, `last_unit_guard_enabled`, `last_unit_threshold`, `store_commission_percent`, `is_active`)
VALUES
    (1, 'DoG2mo', 'ویانزا', 0, 0, 0, 1, 14.00, 1),
    (2, 'gRppvW', 'نصر', 1, 0, 0, 1, 14.00, 1)
ON DUPLICATE KEY UPDATE
    `vendor_code` = VALUES(`vendor_code`),
    `label` = VALUES(`label`);

-- 2. oms_locations (Physical and Virtual Inventory Locations)
CREATE TABLE IF NOT EXISTS `oms_locations` (
    `id` SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(64) NOT NULL,
    `legacy_warehouse_id` TINYINT UNSIGNED NULL,
    `location_type` ENUM('PHYSICAL_OWN','PHYSICAL_CONSIGNMENT_IN','QUARANTINE','DAMAGED','TRANSIT_OUT','SNAPP_FBS','RETURN_TRANSIT','UNEXPLAINED','CLAIM') NOT NULL,
    `owner_type` ENUM('VIANZA','PEZH_CONSIGNOR','SNAPP_CLAIM') NOT NULL,
    `vendor_id` INT UNSIGNED NULL,
    `is_sellable_online` TINYINT(1) NOT NULL DEFAULT 0,
    `allocation_priority` TINYINT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_code` (`code`),
    KEY `idx_legacy_warehouse` (`legacy_warehouse_id`),
    KEY `idx_sellable_priority` (`is_sellable_online`, `allocation_priority`),
    KEY `idx_vendor` (`vendor_id`),
    CONSTRAINT `fk_oms_locations_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `oms_vendors` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `oms_locations`
    (`code`, `legacy_warehouse_id`, `location_type`, `owner_type`, `vendor_id`, `is_sellable_online`, `allocation_priority`)
VALUES
    ('W1',         1,    'PHYSICAL_OWN',            'VIANZA',         NULL, 1, 1),
    ('W3',         3,    'PHYSICAL_OWN',            'VIANZA',         NULL, 1, 2),
    ('W2',         2,    'PHYSICAL_CONSIGNMENT_IN', 'PEZH_CONSIGNOR', NULL, 1, 3),
    ('W1_QC',      NULL, 'QUARANTINE',              'VIANZA',         NULL, 0, NULL),
    ('W1_DAMAGED', NULL, 'DAMAGED',                 'VIANZA',         NULL, 0, NULL);

-- 3. oms_snapp_vpi_map (HashID-based SnappShop Variant Mapping)
CREATE TABLE IF NOT EXISTS `oms_snapp_vpi_map` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `vendor_id` INT UNSIGNED NOT NULL,
    `vendor_product_info_id` VARCHAR(64) NOT NULL,
    `snapp_inventory_product_id` VARCHAR(64) NULL,
    `local_sku` VARCHAR(100) NOT NULL,
    `last_api_stock` INT NOT NULL DEFAULT 0,
    `last_api_warehouse_stock` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `last_synced_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_vendor_vpi` (`vendor_id`, `vendor_product_info_id`),
    KEY `idx_vendor_inv_prod` (`vendor_id`, `snapp_inventory_product_id`),
    KEY `idx_local_sku` (`local_sku`),
    CONSTRAINT `fk_oms_vpi_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `oms_vendors` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_oms_vpi_sku` FOREIGN KEY (`local_sku`) REFERENCES `product_variants` (`sku`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 4. oms_snapp_events_raw (Idempotent Event Inbox)
CREATE TABLE IF NOT EXISTS `oms_snapp_events_raw` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `vendor_id` INT UNSIGNED NOT NULL,
    `event_id` VARCHAR(128) NOT NULL,
    `event_type` VARCHAR(64) NOT NULL,
    `order_number` VARCHAR(64) NULL,
    `payload` LONGTEXT NOT NULL,
    `status` ENUM('PENDING','PROCESSED','IGNORED_DUPLICATE','DEAD_LETTER') NOT NULL DEFAULT 'PENDING',
    `error_message` TEXT NULL,
    `received_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `processed_at` DATETIME NULL,
    UNIQUE KEY `uq_vendor_event` (`vendor_id`, `event_id`),
    KEY `idx_status_received` (`status`, `received_at`),
    KEY `idx_order_number` (`vendor_id`, `order_number`),
    CONSTRAINT `fk_oms_events_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `oms_vendors` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 5. oms_snapp_order_items (Immutable Commercial SnappShop Order Line Identity)
CREATE TABLE IF NOT EXISTS `oms_snapp_order_items` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `vendor_id` INT UNSIGNED NOT NULL,
    `order_number` VARCHAR(64) NOT NULL,
    `external_item_id` VARCHAR(64) NOT NULL,
    `vendor_product_info_id` VARCHAR(64) NOT NULL,
    `ordered_sku` VARCHAR(100) NOT NULL,
    `item_origin` ENUM('UNKNOWN','VENDOR','WAREHOUSE') NOT NULL DEFAULT 'UNKNOWN',
    `shipping_type` ENUM('NORMAL','EXPRESS','FBM','SBS','HEAVY','NEXT_DAY') NOT NULL,
    `normal_kind` ENUM('NONE','COMMITMENT','CONSIGNMENT') NOT NULL DEFAULT 'NONE',
    `pop_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `qty` INT UNSIGNED NOT NULL,
    `unit_price` DECIMAL(14,0) NOT NULL DEFAULT 0,
    `discount_amount` DECIMAL(14,0) NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_vendor_order_extitem` (`vendor_id`, `order_number`, `external_item_id`),
    KEY `idx_order_number` (`vendor_id`, `order_number`),
    KEY `idx_ordered_sku` (`ordered_sku`),
    CONSTRAINT `chk_oms_soi_qty` CHECK (`qty` > 0),
    CONSTRAINT `fk_oms_soi_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `oms_vendors` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_oms_soi_sku` FOREIGN KEY (`ordered_sku`) REFERENCES `product_variants` (`sku`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 6. oms_reservations (Cross-Channel Atomic Reservations)
-- Note: order_item_id intentionally has NO exclusive FK to oms_snapp_order_items so WOO/POS may reference order_items.id or NULL.
CREATE TABLE IF NOT EXISTS `oms_reservations` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `channel` ENUM('SNAPP','WOO','POS') NOT NULL,
    `vendor_id` INT UNSIGNED NULL,
    `order_number` VARCHAR(64) NOT NULL,
    `order_item_id` BIGINT UNSIGNED NULL,
    `sku` VARCHAR(100) NOT NULL,
    `location_id` SMALLINT UNSIGNED NOT NULL,
    `qty` INT UNSIGNED NOT NULL,
    `reservation_kind` ENUM('TENTATIVE_PENDING_ORIGIN','CONFIRMED') NOT NULL DEFAULT 'CONFIRMED',
    `status` ENUM('ACTIVE','CONSUMED','RELEASED') NOT NULL DEFAULT 'ACTIVE',
    `request_key` VARCHAR(128) NULL,
    `idempotency_key` VARCHAR(128) NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_res_idempotency` (`idempotency_key`),
    KEY `idx_request_key` (`request_key`),
    KEY `idx_sku_loc_status` (`sku`, `location_id`, `status`),
    KEY `idx_order_item` (`order_item_id`, `status`),
    KEY `idx_channel_order` (`channel`, `order_number`),
    CONSTRAINT `chk_oms_res_qty` CHECK (`qty` > 0),
    CONSTRAINT `fk_oms_res_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `oms_vendors` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_oms_res_sku` FOREIGN KEY (`sku`) REFERENCES `product_variants` (`sku`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_oms_res_location` FOREIGN KEY (`location_id`) REFERENCES `oms_locations` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 7. oms_units (1 Row Per Physical Shoe Pair)
-- Note: active_label_serial is maintained by UnitLifecycleService (set to label_serial when ACTIVE, NULL when NONE/VOID).
CREATE TABLE IF NOT EXISTS `oms_units` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `channel` ENUM('SNAPP','WOO','POS','CONSIGNMENT') NOT NULL DEFAULT 'SNAPP',
    `vendor_id` INT UNSIGNED NULL,
    `order_number` VARCHAR(64) NULL,
    `order_item_id` BIGINT UNSIGNED NULL,
    `reservation_id` BIGINT UNSIGNED NULL,
    `ordered_sku` VARCHAR(100) NOT NULL,
    `shipped_sku` VARCHAR(100) NULL,
    `substitution_type` ENUM('NONE','AGREED','STOCKOUT','MISTAKE','POST_RETURN_FIXED') NOT NULL DEFAULT 'NONE',
    `substitution_note` VARCHAR(255) NULL,
    `source_location_id` SMALLINT UNSIGNED NULL,
    `current_location_id` SMALLINT UNSIGNED NOT NULL,
    `label_serial` VARCHAR(100) NULL,
    `label_status` ENUM('NONE','ACTIVE','VOID') NOT NULL DEFAULT 'NONE',
    `active_label_serial` VARCHAR(100) NULL,
    `state` ENUM(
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
    ) NOT NULL,
    `condition_status` ENUM('UNKNOWN','SALABLE','DAMAGED','QUARANTINE') NOT NULL DEFAULT 'UNKNOWN',
    `requires_urgent_fbs_recall` TINYINT(1) NOT NULL DEFAULT 0,
    `unit_cost` DECIMAL(14,0) NULL,
    `handed_over_at` DATETIME NULL,
    `fbs_entered_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_active_label` (`active_label_serial`),
    KEY `idx_vendor_state` (`vendor_id`, `state`),
    KEY `idx_order_item` (`order_item_id`),
    KEY `idx_reservation` (`reservation_id`),
    KEY `idx_label_lookup` (`label_serial`),
    KEY `idx_urgent_recall` (`requires_urgent_fbs_recall`, `state`),
    KEY `idx_fifo_fbs` (`vendor_id`, `ordered_sku`, `state`, `fbs_entered_at`, `id`),
    CONSTRAINT `fk_oms_units_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `oms_vendors` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_oms_units_reservation` FOREIGN KEY (`reservation_id`) REFERENCES `oms_reservations` (`id`) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT `fk_oms_units_ordered_sku` FOREIGN KEY (`ordered_sku`) REFERENCES `product_variants` (`sku`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_oms_units_shipped_sku` FOREIGN KEY (`shipped_sku`) REFERENCES `product_variants` (`sku`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_oms_units_source_loc` FOREIGN KEY (`source_location_id`) REFERENCES `oms_locations` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_oms_units_current_loc` FOREIGN KEY (`current_location_id`) REFERENCES `oms_locations` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 8. oms_stock_movements (STRICT APPEND-ONLY LEDGER — NEVER UPDATE/DELETE)
CREATE TABLE IF NOT EXISTS `oms_stock_movements` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `sku` VARCHAR(100) NOT NULL,
    `unit_id` BIGINT UNSIGNED NULL,
    `from_location_id` SMALLINT UNSIGNED NULL,
    `to_location_id` SMALLINT UNSIGNED NULL,
    `qty` INT UNSIGNED NOT NULL,
    `reason` ENUM(
        'INITIAL_OPENING','PURCHASE','SALE_PICK','SUBSTITUTE_PICK',
        'NORMAL_HANDOVER','FBS_CONFIRMED','FBS_SOLD',
        'CANCEL_RESTOCK_W1','RETURN_RECEIVED_W1','RETURN_RECEIVED_DAMAGED','RETURN_RECEIVED_QC',
        'SUBSTITUTION_RECONCILE','FBS_UNEXPLAINED','LOST_SUSPECTED','FOUND_REVERSAL',
        'PEZH_AGREED_RETURN','INTER_WAREHOUSE_TRANSFER','MANUAL_AUDIT_ADJUST'
    ) NOT NULL,
    `transfer_group_id` CHAR(36) NULL,
    `ref_type` VARCHAR(40) NULL,
    `ref_id` VARCHAR(64) NULL,
    `idempotency_key` VARCHAR(128) NOT NULL,
    `actor_id` INT(11) NULL,
    `actor_source` ENUM('PACHIN','WP','SYSTEM') NOT NULL DEFAULT 'PACHIN',
    `note` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_mov_idempotency` (`idempotency_key`),
    KEY `idx_sku_created` (`sku`, `created_at`),
    KEY `idx_unit` (`unit_id`),
    KEY `idx_transfer_group` (`transfer_group_id`),
    KEY `idx_ref` (`ref_type`, `ref_id`),
    CONSTRAINT `chk_oms_mov_qty` CHECK (`qty` > 0),
    CONSTRAINT `fk_oms_mov_sku` FOREIGN KEY (`sku`) REFERENCES `product_variants` (`sku`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_oms_mov_unit` FOREIGN KEY (`unit_id`) REFERENCES `oms_units` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_oms_mov_from_loc` FOREIGN KEY (`from_location_id`) REFERENCES `oms_locations` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_oms_mov_to_loc` FOREIGN KEY (`to_location_id`) REFERENCES `oms_locations` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 9. oms_stock_balances (Materialized Balance — Updated ONLY inside LedgerService::move())
CREATE TABLE IF NOT EXISTS `oms_stock_balances` (
    `sku` VARCHAR(100) NOT NULL,
    `location_id` SMALLINT UNSIGNED NOT NULL,
    `on_hand` INT NOT NULL DEFAULT 0,
    `stock_version` BIGINT UNSIGNED NOT NULL DEFAULT 1,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`sku`, `location_id`),
    KEY `idx_location` (`location_id`),
    CONSTRAINT `fk_oms_bal_sku` FOREIGN KEY (`sku`) REFERENCES `product_variants` (`sku`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_oms_bal_location` FOREIGN KEY (`location_id`) REFERENCES `oms_locations` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 10. oms_unit_state_logs
CREATE TABLE IF NOT EXISTS `oms_unit_state_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `unit_id` BIGINT UNSIGNED NOT NULL,
    `from_state` VARCHAR(40) NULL,
    `to_state` VARCHAR(40) NOT NULL,
    `trigger_source` ENUM('BARCODE_SCAN','SNAPP_EVENT','SNAPSHOT_RECON','MANAGER_ACTION','SYSTEM') NOT NULL,
    `ref_id` VARCHAR(128) NULL,
    `actor_id` INT(11) NULL,
    `actor_source` ENUM('PACHIN','WP','SYSTEM') NOT NULL DEFAULT 'PACHIN',
    `note` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_unit_created` (`unit_id`, `created_at`),
    KEY `idx_ref_id` (`ref_id`),
    CONSTRAINT `fk_oms_usl_unit` FOREIGN KEY (`unit_id`) REFERENCES `oms_units` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 11. oms_pezhvak_payables (Separate Financial Ledger — Triggered ONLY on Physical Pick from W2)
CREATE TABLE IF NOT EXISTS `oms_pezhvak_payables` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `vendor_id` INT UNSIGNED NULL,
    `unit_id` BIGINT UNSIGNED NOT NULL,
    `sku` VARCHAR(100) NOT NULL,
    `base_cost` DECIMAL(14,0) NOT NULL,
    `fee_rate` DECIMAL(5,4) NOT NULL DEFAULT 0.1400,
    `fee_amount` DECIMAL(14,0) NOT NULL,
    `total_payable` DECIMAL(14,0) NOT NULL,
    `pricing_basis` ENUM('CONTRACT_BASE','EXIT_PRICE_PRE_DISCOUNT','EXIT_PRICE_POST_DISCOUNT') NOT NULL DEFAULT 'CONTRACT_BASE',
    `status` ENUM('OPEN','SETTLED','REVERSED_BY_AGREEMENT') NOT NULL DEFAULT 'OPEN',
    `return_fee_refunded` TINYINT(1) NOT NULL DEFAULT 0,
    `berelian_batch_id` BIGINT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_payable_unit` (`unit_id`),
    KEY `idx_status_batch` (`status`, `berelian_batch_id`),
    KEY `idx_vendor_created` (`vendor_id`, `created_at`),
    KEY `idx_sku` (`sku`),
    CONSTRAINT `fk_oms_pay_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `oms_vendors` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_oms_pay_unit` FOREIGN KEY (`unit_id`) REFERENCES `oms_units` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_oms_pay_sku` FOREIGN KEY (`sku`) REFERENCES `product_variants` (`sku`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 12. oms_fbs_snapshots (Append-Only External Observations)
CREATE TABLE IF NOT EXISTS `oms_fbs_snapshots` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `vendor_id` INT UNSIGNED NOT NULL,
    `vendor_product_info_id` VARCHAR(64) NOT NULL,
    `local_sku` VARCHAR(100) NOT NULL,
    `warehouse_stock` INT NOT NULL,
    `remote_stock` INT NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `fetched_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_vendor_vpi_fetched` (`vendor_id`, `vendor_product_info_id`, `fetched_at`),
    KEY `idx_local_sku_fetched` (`local_sku`, `fetched_at`),
    CONSTRAINT `fk_oms_snap_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `oms_vendors` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_oms_snap_sku` FOREIGN KEY (`local_sku`) REFERENCES `product_variants` (`sku`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 13. oms_fbs_discrepancies
CREATE TABLE IF NOT EXISTS `oms_fbs_discrepancies` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `vendor_id` INT UNSIGNED NOT NULL,
    `vendor_product_info_id` VARCHAR(64) NOT NULL,
    `local_sku` VARCHAR(100) NOT NULL,
    `delta` INT NOT NULL,
    `consecutive_hits` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `status` ENUM('PENDING_STABILIZATION','OPEN','MATCHED_RETURN','MATCHED_INBOUND','LOST_SUSPECTED','CLAIMED','RESOLVED','WRITTEN_OFF') NOT NULL DEFAULT 'PENDING_STABILIZATION',
    `matched_unit_id` BIGINT UNSIGNED NULL,
    `opened_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_vendor_status` (`vendor_id`, `status`),
    KEY `idx_vendor_vpi` (`vendor_id`, `vendor_product_info_id`),
    KEY `idx_local_sku` (`local_sku`),
    CONSTRAINT `fk_oms_disc_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `oms_vendors` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_oms_disc_sku` FOREIGN KEY (`local_sku`) REFERENCES `product_variants` (`sku`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_oms_disc_unit` FOREIGN KEY (`matched_unit_id`) REFERENCES `oms_units` (`id`) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 14. oms_claims
CREATE TABLE IF NOT EXISTS `oms_claims` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `vendor_id` INT UNSIGNED NOT NULL,
    `unit_id` BIGINT UNSIGNED NULL,
    `discrepancy_id` BIGINT UNSIGNED NULL,
    `claim_reason` ENUM('LOST_IN_FBS','DAMAGED_RETURN','WRONG_ITEM_RETURNED','LOST_IN_TRANSIT') NOT NULL,
    `amount_claimed` DECIMAL(14,0) NOT NULL DEFAULT 0,
    `amount_approved` DECIMAL(14,0) NULL,
    `amount_paid` DECIMAL(14,0) NULL,
    `status` ENUM('REQUESTED','APPROVED','PAID','REJECTED','REVERSED_FOUND') NOT NULL DEFAULT 'REQUESTED',
    `evidence_json` LONGTEXT NULL,
    `berelian_batch_id` BIGINT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_vendor_status` (`vendor_id`, `status`),
    KEY `idx_unit` (`unit_id`),
    KEY `idx_discrepancy` (`discrepancy_id`),
    CONSTRAINT `fk_oms_claim_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `oms_vendors` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_oms_claim_unit` FOREIGN KEY (`unit_id`) REFERENCES `oms_units` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_oms_claim_disc` FOREIGN KEY (`discrepancy_id`) REFERENCES `oms_fbs_discrepancies` (`id`) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 15. oms_channel_stock_push
CREATE TABLE IF NOT EXISTS `oms_channel_stock_push` (
    `vendor_id` INT UNSIGNED NOT NULL,
    `vendor_product_info_id` VARCHAR(64) NOT NULL,
    `local_sku` VARCHAR(100) NOT NULL,
    `desired_stock` INT NOT NULL DEFAULT 0,
    `desired_version` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `last_pushed_stock` INT NULL,
    `last_pushed_version` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `last_remote_accepted_stock` INT NULL,
    `last_pushed_at` DATETIME NULL,
    `last_error` TEXT NULL,
    PRIMARY KEY (`vendor_id`, `vendor_product_info_id`),
    KEY `idx_local_sku` (`local_sku`),
    CONSTRAINT `fk_oms_push_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `oms_vendors` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_oms_push_sku` FOREIGN KEY (`local_sku`) REFERENCES `product_variants` (`sku`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 16. oms_integration_outbox
CREATE TABLE IF NOT EXISTS `oms_integration_outbox` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `target` ENUM('SNAPP','WOO','BERELIAN') NOT NULL,
    `event_type` VARCHAR(64) NOT NULL,
    `aggregate_key` VARCHAR(128) NOT NULL,
    `stock_version` BIGINT UNSIGNED NULL,
    `payload` LONGTEXT NOT NULL,
    `idempotency_key` VARCHAR(128) NOT NULL,
    `status` ENUM('PENDING','PROCESSING','SENT','FAILED','SKIPPED_STALE') NOT NULL DEFAULT 'PENDING',
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `next_retry_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_error` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_outbox_idempotency` (`idempotency_key`),
    KEY `idx_poll` (`target`, `status`, `next_retry_at`),
    KEY `idx_aggregate_version` (`target`, `aggregate_key`, `stock_version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
