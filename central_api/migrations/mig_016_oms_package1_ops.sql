-- ============================================================================
-- Migration 016: Package 1 — Station 1 RTS & Gate Scan, Station 2 CRM & Biker,
-- Station 3 Manual In-Transit Returns (RETURN_IN_TRANSIT)
-- Server: 10.4.32-MariaDB | Charset: utf8mb4 / utf8mb4_general_ci
-- Strictly additive and idempotent.
-- ============================================================================

CREATE TABLE IF NOT EXISTS oms_normal_rts_shipments (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE oms_snapp_order_items
    ADD COLUMN IF NOT EXISTS pickup_date DATE NULL DEFAULT NULL AFTER pop_enabled;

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
    ) NOT NULL;

ALTER TABLE oms_units
    ADD COLUMN IF NOT EXISTS rts_shipment_id BIGINT(20) UNSIGNED NULL DEFAULT NULL AFTER normal_staged_by,
    ADD COLUMN IF NOT EXISTS dispatched_at DATETIME NULL DEFAULT NULL AFTER handed_over_at,
    ADD COLUMN IF NOT EXISTS gate_scan_by INT(11) NULL DEFAULT NULL AFTER rts_shipment_id,
    ADD COLUMN IF NOT EXISTS gate_scan_username VARCHAR(64) NULL DEFAULT NULL AFTER gate_scan_by,
    ADD COLUMN IF NOT EXISTS gate_scan_manual_reason VARCHAR(255) NULL DEFAULT NULL AFTER gate_scan_username,
    ADD COLUMN IF NOT EXISTS customer_mobile VARCHAR(32) NULL DEFAULT NULL AFTER customer_name,
    ADD COLUMN IF NOT EXISTS customer_neighborhood VARCHAR(255) NULL DEFAULT NULL AFTER customer_mobile,
    ADD COLUMN IF NOT EXISTS biker_name VARCHAR(150) NULL DEFAULT NULL AFTER customer_neighborhood,
    ADD COLUMN IF NOT EXISTS biker_mobile VARCHAR(32) NULL DEFAULT NULL AFTER biker_name,
    ADD COLUMN IF NOT EXISTS delivered_at DATETIME NULL DEFAULT NULL AFTER dispatched_at,
    ADD COLUMN IF NOT EXISTS return_previous_state VARCHAR(40) NULL DEFAULT NULL AFTER delivered_at,
    ADD COLUMN IF NOT EXISTS return_tracking_code VARCHAR(100) NULL DEFAULT NULL AFTER return_previous_state,
    ADD COLUMN IF NOT EXISTS return_shipping_method VARCHAR(50) NULL DEFAULT NULL AFTER return_tracking_code,
    ADD COLUMN IF NOT EXISTS return_notes_json LONGTEXT NULL DEFAULT NULL AFTER return_shipping_method;

ALTER TABLE oms_units
    ADD INDEX IF NOT EXISTS idx_units_rts_shipment (rts_shipment_id),
    ADD INDEX IF NOT EXISTS idx_units_dispatched_at (dispatched_at);

ALTER TABLE oms_manual_orders
    ADD COLUMN IF NOT EXISTS customer_neighborhood VARCHAR(255) NULL DEFAULT NULL AFTER customer_mobile,
    ADD COLUMN IF NOT EXISTS delivered_at DATETIME NULL DEFAULT NULL AFTER header_note;
