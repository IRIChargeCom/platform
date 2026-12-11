-- Migration 012: Pachin OMS Phase 3 Bidirectional Sync Additions
-- Strictly additive & idempotent alterations applied via api/mig_012_oms_phase3_sync.php.

ALTER TABLE oms_integration_outbox
    ADD COLUMN priority ENUM('HIGH','NORMAL') NOT NULL DEFAULT 'NORMAL' AFTER stock_version;

ALTER TABLE oms_integration_outbox
    DROP INDEX idx_poll,
    ADD KEY idx_poll (target, status, priority, next_retry_at);

ALTER TABLE oms_snapp_events_raw
    ADD COLUMN occurred_at DATETIME NULL DEFAULT NULL AFTER order_number;
