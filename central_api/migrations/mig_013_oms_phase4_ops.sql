-- Migration 013: Phase 4 Online Operations Hub support tables & indexes
-- Safe & idempotent on MariaDB 10.4.32

CREATE TABLE IF NOT EXISTS oms_normal_print_locks (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    print_token VARCHAR(64) NOT NULL,
    unit_id BIGINT UNSIGNED NOT NULL,
    vendor_id INT UNSIGNED NOT NULL,
    scanned_sku VARCHAR(100) COLLATE utf8mb4_general_ci NOT NULL,
    source_location_id SMALLINT UNSIGNED NOT NULL,
    snapp_label_serial VARCHAR(100) COLLATE utf8mb4_general_ci NOT NULL,
    print_queue_id INT NULL,
    status ENUM('LOCKED','CONFIRMED','ROLLED_BACK','EXPIRED') NOT NULL DEFAULT 'LOCKED',
    actor_id INT NULL,
    error_message VARCHAR(255) NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    confirmed_at DATETIME NULL,
    UNIQUE KEY uq_print_token (print_token),
    KEY idx_unit_status (unit_id, status),
    KEY idx_serial_status (snapp_label_serial, status),
    KEY idx_expires (status, expires_at),
    CONSTRAINT fk_oms_npl_unit FOREIGN KEY (unit_id) REFERENCES oms_units(id),
    CONSTRAINT fk_oms_npl_vendor FOREIGN KEY (vendor_id) REFERENCES oms_vendors(id),
    CONSTRAINT fk_oms_npl_loc FOREIGN KEY (source_location_id) REFERENCES oms_locations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
