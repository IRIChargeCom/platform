-- Migration 014: Pachin OMS Phase 5 (3-Way FBS Reconciliation, Shadow Mode, Claims Lifecycle & Cutover)
-- Target: MariaDB 10.4.32, InnoDB, utf8mb4_general_ci (strictly additive & idempotent)

ALTER TABLE oms_fbs_discrepancies
    ADD COLUMN IF NOT EXISTS reconcile_mode ENUM('SHADOW_REPORT_ONLY','ACTIVE') NOT NULL DEFAULT 'SHADOW_REPORT_ONLY' AFTER status,
    ADD COLUMN IF NOT EXISTS stabilized_at DATETIME NULL AFTER opened_at,
    ADD COLUMN IF NOT EXISTS resolved_at DATETIME NULL AFTER stabilized_at,
    ADD COLUMN IF NOT EXISTS snapshot_before_id BIGINT(20) UNSIGNED NULL AFTER matched_unit_id,
    ADD COLUMN IF NOT EXISTS snapshot_after_id BIGINT(20) UNSIGNED NULL AFTER snapshot_before_id,
    ADD COLUMN IF NOT EXISTS expected_fbs_count INT(11) NOT NULL DEFAULT 0 AFTER snapshot_after_id,
    ADD COLUMN IF NOT EXISTS observed_warehouse_stock INT(11) NOT NULL DEFAULT 0 AFTER expected_fbs_count,
    ADD COLUMN IF NOT EXISTS in_transit_consignment_count INT(11) NOT NULL DEFAULT 0 AFTER observed_warehouse_stock,
    ADD COLUMN IF NOT EXISTS timeline_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL AFTER in_transit_consignment_count,
    ADD COLUMN IF NOT EXISTS would_be_actions_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL AFTER timeline_json,
    ADD COLUMN IF NOT EXISTS resolution_note VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL AFTER would_be_actions_json,
    ADD INDEX IF NOT EXISTS idx_status_stabilized (status, stabilized_at);

ALTER TABLE oms_claims
    ADD COLUMN IF NOT EXISTS snapp_ticket_no VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL AFTER discrepancy_id,
    ADD COLUMN IF NOT EXISTS decision_note VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL AFTER evidence_json,
    ADD COLUMN IF NOT EXISTS requested_by INT(11) NULL AFTER berelian_batch_id,
    ADD COLUMN IF NOT EXISTS approved_by INT(11) NULL AFTER requested_by,
    ADD COLUMN IF NOT EXISTS paid_by INT(11) NULL AFTER approved_by,
    ADD COLUMN IF NOT EXISTS reversed_by INT(11) NULL AFTER paid_by,
    ADD COLUMN IF NOT EXISTS approved_at DATETIME NULL AFTER reversed_by,
    ADD COLUMN IF NOT EXISTS paid_at DATETIME NULL AFTER approved_at,
    ADD COLUMN IF NOT EXISTS rejected_at DATETIME NULL AFTER paid_at,
    ADD COLUMN IF NOT EXISTS reversed_at DATETIME NULL AFTER rejected_at,
    ADD INDEX IF NOT EXISTS idx_status_created (status, created_at);

INSERT IGNORE INTO system_settings (setting_key, setting_value, description) VALUES
    ('oms_fbs_reconcile_mode', 'SHADOW_REPORT_ONLY', 'Phase 5 FBS 3-way reconciliation mode: SHADOW_REPORT_ONLY or ACTIVE'),
    ('fbs_claim_grace_hours', '72', 'Grace period in hours before OPEN negative FBS discrepancy promotes to LOST_SUSPECTED (1-336)'),
    ('fbs_stabilization_snapshots', '2', 'Consecutive snapshots required before PENDING_STABILIZATION discrepancy promotes to OPEN'),
    ('oms_fbs_cutover_completed_at', '', 'Timestamp of executed Day-1 FBS Cutover (empty if not yet applied)');
