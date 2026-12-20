-- Migration 023: SnappShop Cancellations Tracking, Alerts & Follow-up (Normal + Express)
-- Idempotent DDL compatible with both dafeir_server and dafeir_oms_sandbox (MariaDB 10.4+ InnoDB)

CREATE TABLE IF NOT EXISTS `oms_cancellation_alerts` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `vendor_id` INT UNSIGNED NOT NULL,
    `seller_code` VARCHAR(64) NULL,
    `order_number` VARCHAR(64) NOT NULL,
    `delivery_type` ENUM('NORMAL','EXPRESS') NOT NULL,
    `cancel_stage` ENUM('EXPRESS_POST_HANDOVER','NORMAL_POST_HANDOVER','PRE_HANDOVER') NOT NULL,
    `snapp_event_uuid` VARCHAR(128) NOT NULL,
    `dedup_item_key` VARCHAR(100) NOT NULL DEFAULT '',
    `event_source` ENUM('EVENT_POLL','WEBHOOK','EXPRESS_SAFETY_NET','MANUAL_SYNC','SANDBOX') NOT NULL DEFAULT 'EVENT_POLL',
    `sku` VARCHAR(100) NULL,
    `order_item_id` BIGINT UNSIGNED NULL,
    `canceled_qty` INT UNSIGNED NOT NULL DEFAULT 1,
    `unit_ids_json` LONGTEXT NULL,
    `label_serial` VARCHAR(100) NULL,
    `unit_state_at_cancel` VARCHAR(40) NULL,
    `handed_over_at` DATETIME NULL,
    `canceled_at` DATETIME NOT NULL,
    `followup_status` ENUM('NEW','CALLED_WAITING_RETURN','MOVED_TO_RETURNS','ESCALATED_TO_CLAIM','RESOLVED') NOT NULL DEFAULT 'NEW',
    `customer_reason_code` ENUM('COURIER_NO_SHOW','CUSTOMER_CHANGED_MIND','WRONG_ADDRESS_PHONE','DELAY','SNAPP_SYSTEM_CANCEL','OTHER') NULL,
    `followup_note` TEXT NULL,
    `followup_by_user_id` INT UNSIGNED NULL,
    `followup_by_username` VARCHAR(100) NULL,
    `followup_at` DATETIME NULL,
    `resolved_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_cancel_dedup` (`vendor_id`, `snapp_event_uuid`, `dedup_item_key`),
    KEY `idx_stage_status` (`cancel_stage`, `followup_status`, `canceled_at`),
    KEY `idx_vendor_order` (`vendor_id`, `order_number`),
    KEY `idx_sku` (`sku`),
    KEY `idx_followup_status` (`followup_status`),
    CONSTRAINT `fk_oms_cancel_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `oms_vendors` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `oms_snapp_poll_cursors` (
    `vendor_id` INT UNSIGNED NOT NULL PRIMARY KEY,
    `events_cursor` VARCHAR(255) NULL,
    `last_events_poll_at` DATETIME NULL,
    `last_express_sync_at` DATETIME NULL,
    `last_manual_sync_at` DATETIME NULL,
    `last_sync_status` ENUM('OK','RATE_LIMITED','ERROR') NOT NULL DEFAULT 'OK',
    `last_error` VARCHAR(255) NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_oms_cursor_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `oms_vendors` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
