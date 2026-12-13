# Pachin OMS/WMS Architecture Context

## 1. Environment & Database Conventions
- **Server:** `10.4.32-MariaDB`, PHP `8.2.12`, InnoDB, `utf8mb4` / `utf8mb4_general_ci`.
- **Databases:** `dafeir_server` (`central_api` SSOT), `dafeir_siteasli` (WordPress / `woo-snappshop-connector`).
- **Product Variant Key:** `sku VARCHAR(100) COLLATE utf8mb4_general_ci` (`product_variants.sku` PK; no integer `variant_id`).
- **Actor Key:** `actor_id INT(11) NULL` (signed, matches `users.id`, no strict FK) + `actor_source ENUM('PACHIN','WP','SYSTEM')`.
- **SnappShop HashIDs:** `vendor_product_info_id` and `snapp_inventory_product_id` are `VARCHAR(64)` (6-char alphanumeric HashIDs, never `BIGINT`).
- **Isolation:** Phase 2 `oms_*` tables are strictly additive and isolated from legacy `dafeir_server.inventory` / `inventory_movements`.

## 2. Warehouses & Vendors
- **Locations (`oms_locations`):**
  - `W1` (`legacy_warehouse_id=1`, پاندا): `PHYSICAL_OWN`, `VIANZA`, sellable=1, priority `1` (default destination for healthy returns & post-pick cancels).
  - `W3` (`legacy_warehouse_id=3`, ویانزا): `PHYSICAL_OWN`, `VIANZA`, sellable=1, priority `2`.
  - `W2` (`legacy_warehouse_id=2`, پژواک): `PHYSICAL_CONSIGNMENT_IN`, `PEZH_CONSIGNOR`, sellable=1, priority `3` (14% fee on physical pick only; reverse-released first on pre-pick cancel).
  - `W1_QC` (`QUARANTINE`), `W1_DAMAGED` (`DAMAGED`), plus lazy vendor virtuals via `OmsLocationService::ensureVendorLocations($vendorId)`: `TRANSIT_TO_SNAPP:{id}`, `SNAPP_FBS:{id}`, `RETURN_TRANSIT:{id}`, `SNAPP_UNEXPLAINED:{id}`, `CLAIM:{id}`.
- **Vendors (`oms_vendors`):**
  - `1`: `vendor_code='DoG2mo'`, `label='ویانزا'`, `is_primary=0`, `last_unit_guard_enabled=0`, `store_commission_percent=14.00`
  - `2`: `vendor_code='gRppvW'`, `label='نصر'`, `is_primary=1`, `last_unit_guard_enabled=0`, `store_commission_percent=14.00`

## 3. Core File Paths (Phases 1 & 2)
- **Phase 1:**
  - `central_api/services/AtpCalculator.php` (updated with `calculateForOmsLocations()` & `computeSnappDesiredStock()`)
  - `central_api/config/woo_sync_settings.json` (`pezhvak_safety_buffer`)
  - `wp-content/plugins/woo-snappshop-connector/includes/class-wsc-stock-policy.php`
  - `central_api/tests/test_phase1_atp_and_snapp_policy.php`
- **Phase 2 Migrations & Seeder:**
  - `central_api/migrations/mig_011_oms_core_schema.sql`
  - `central_api/api/mig_011_oms_core_schema.php` (CLI or `UI_API_KEY`)
  - `central_api/scripts/oms_seed_opening_balances.php` (defaults `--dry-run`, `--apply` writes `INITIAL_OPENING`)
- **Phase 2 Domain Services (`central_api/services/oms/`):**
  - `OmsExceptions.php`, `OmsDb.php`, `OmsLocationService.php`, `LedgerService.php`
  - `AllocationService.php`, `UnitLifecycleService.php`, `OutboxService.php`
  - `SnappInboxService.php` *(already exists — Phase 3 extends this, do not duplicate)*
  - `FbsReconciliationService.php` *(already exists — Phase 5 extends this, do not duplicate)*
- **Phase 2 Internal REST API (`central_api/api/oms/`, `X-API-KEY`):**
  - `_bootstrap.php`, `reserve.php`, `cancel_reservation.php`, `pick_unit.php`, `label.php`, `cancel_unit.php`, `handover.php`, `return_event.php`, `receive_return.php`, `fbs_sale.php`, `atp.php`, `ledger_move.php`, `events_ingest.php`, `outbox.php`
- **Phase 2 Tests:**
  - `central_api/tests/test_phase2_oms_core.php`

## 4. 16 `oms_*` Tables & Key Indexes
1. `oms_vendors` — PK `id`, UQ `vendor_code`
2. `oms_locations` — PK `id`, UQ `code`, IDX `legacy_warehouse_id`, IDX `(is_sellable_online, allocation_priority)`
3. `oms_snapp_vpi_map` — PK `id`, UQ `(vendor_id, vendor_product_info_id)`, IDX `(vendor_id, snapp_inventory_product_id)`, IDX `local_sku`
4. `oms_snapp_events_raw` — PK `id`, UQ `(vendor_id, event_id)`, IDX `(status, received_at)`
5. `oms_snapp_order_items` — PK `id`, UQ `(vendor_id, order_number, external_item_id)`, IDX `(vendor_id, order_number)`
6. `oms_reservations` — PK `id`, UQ `idempotency_key`, IDX `request_key`, IDX `(sku, location_id, status)`, IDX `(order_item_id, status)`
7. `oms_units` — PK `id`, UQ `active_label_serial`, IDX `(vendor_id, state)`, IDX `order_item_id`, IDX `label_serial`, IDX `(requires_urgent_fbs_recall, state)`, IDX `(vendor_id, ordered_sku, state, fbs_entered_at, id)`
8. `oms_stock_movements` — PK `id`, UQ `idempotency_key`, IDX `(sku, created_at)`, IDX `unit_id`, IDX `transfer_group_id`
9. `oms_stock_balances` — PK `(sku, location_id)`, IDX `location_id`
10. `oms_unit_state_logs` — PK `id`, IDX `(unit_id, created_at)`, IDX `ref_id`
11. `oms_pezhvak_payables` — PK `id`, UQ `unit_id`, IDX `(status, berelian_batch_id)`, IDX `(vendor_id, created_at)`
12. `oms_fbs_snapshots` — PK `id`, IDX `(vendor_id, vendor_product_info_id, fetched_at)`
13. `oms_fbs_discrepancies` — PK `id`, IDX `(vendor_id, status)`, IDX `(vendor_id, vendor_product_info_id)`
14. `oms_claims` — PK `id`, IDX `(vendor_id, status)`, IDX `unit_id`
15. `oms_channel_stock_push` — PK `(vendor_id, vendor_product_info_id)`, IDX `local_sku`
16. `oms_integration_outbox` — PK `id`, UQ `idempotency_key`, IDX `(target, status, priority, next_retry_at)`, IDX `(target, aggregate_key, stock_version)`

## 5. Phase 3 Additions (Thin Channel Adapter & Bidirectional Sync)
- **Migration 012:** `central_api/migrations/mig_012_oms_phase3_sync.sql`, `central_api/api/mig_012_oms_phase3_sync.php` (`oms_integration_outbox.priority` + `idx_poll`, `oms_snapp_events_raw.occurred_at`).
- **Services:** `central_api/services/oms/SnappEventProcessorService.php` (idempotent event ingestion, VPI resolution, DLQ + replay, Tombstone guard, `TENTATIVE_PENDING_ORIGIN` -> `order-details` promotion/FBS FIFO); extended `OutboxService.php` (LWW `SKIPPED_STALE`, `GET_LOCK` serialization, `HIGH`/`NORMAL` priority), `SnappInboxService.php`, `AllocationService.php`, `UnitLifecycleService.php`, `LedgerService.php`, `FbsReconciliationService.php`.
- **Internal REST Routes (`central_api/api/oms/` + `.htaccess`):**
  - `POST /api/oms/snapp/events` (`events_ingest.php`), `POST /api/oms/snapp/order-details` (`snapp_order_details.php`), `POST /api/oms/snapp/vpi-map/sync` (`vpi_map_sync.php`)
  - `GET /api/oms/dead-letter` & `POST /api/oms/dead-letter/{id}/replay` (`dead_letter.php`)
  - `GET /api/oms/push-queue` & `POST /api/oms/push-queue/ack` (`outbox.php`)
- **WordPress Thin Adapter (`woo-snappshop-connector/includes/`):**
  - `class-wsc-oms-client.php` (`WSC_OMS_Client`), `class-wsc-webhook-controller.php` (`WSC_Webhook_Controller`: `/wp-json/wsc/v1/snapp-webhook`, `/wp-json/wsc/v1/oms/push-wakeup`).
  - Feature flag `wsc_use_central_oms_ssot` in `class-wsc-settings.php` (defaults to `0`/`false` until Phase 4 & 5 Cutover).
- **Phase 3 Tests:** `central_api/tests/test_phase3_snapp_thin_adapter.php` (isolated `pachin_oms_phase3_test` DB).

## 6. Phase 4 Additions (Online Orders Operations Hub & Negative Stock Workbench)
- **Migration 013:** `central_api/migrations/mig_013_oms_phase4_ops.sql`, `central_api/api/mig_013_oms_phase4_ops.php` (`oms_normal_print_locks` table + indexes `oms_stock_balances.idx_oms_sb_loc_on_hand` and `inventory.idx_inventory_wh_qty`).
- **Services:** `central_api/services/oms/Phase4OpsService.php` (Hub summary & Urgent FBS Recall ack, DLQ VPI mapping + replay, Station 1 Normal BIXOLON print-confirmed commit/rollback/reprint & batch handover, Station 2 Express/FBM/SBS scan + rapid substitution + `verify-pop` timeout fallback + post-shipment `MISTAKE` correction, Station 3 Physical return self-healing + claim drafts, Screen 4 Smart Negative Stock Workbench + sibling-size reconciliation + audited manual adjust).
- **Internal REST Routes (`central_api/api/oms/` + `.htaccess`):**
  - `GET /api/oms/hub-summary`, `GET /api/oms/sku-search`, `POST /api/oms/urgent-recall/ack` (`hub_summary.php`)
  - `POST /api/oms/dead-letter/map-and-replay` (`vpi_map_and_replay.php`)
  - `GET /api/oms/normal/queue`, `GET /api/oms/normal/print-status`, `POST /api/oms/normal/scan-lock`, `POST /api/oms/normal/confirm-print`, `POST /api/oms/normal/rollback-print`, `POST /api/oms/normal/reprint-label`, `POST /api/oms/normal/batch-handover` (`normal_ops.php`)
  - `GET /api/oms/express/queue`, `POST /api/oms/express/scan`, `POST /api/oms/express/verify-pop`, `POST /api/oms/express/correct-mistake` (`express_ops.php`)
  - `GET /api/oms/returns/queue`, `GET /api/oms/returns/lookup`, `POST /api/oms/returns/receive`, `POST /api/oms/returns/mark-lost` (`returns_ops.php`)
  - `GET /api/oms/inventory/negative-workbench`, `POST /api/oms/inventory/reconcile-sibling`, `POST /api/oms/inventory/manual-adjust` (`inventory_workbench.php`)
- **Frontend (`pachin_ui/`):**
  - `pachin_ui/online_ops_hub.php`, `pachin_ui/assets/js/online_ops_hub.js` (Zero-mouse barcode Operations Hub: Global Header + Stations 1, 2, 3)
  - `pachin_ui/products.php` (Upgraded "نمایش موجودی منفی" to Smart Negative Stock Workbench)
  - `pachin_ui/includes/header.php` (Sidebar link to `online_ops_hub.php`)
- **Phase 4 Tests:** `central_api/tests/test_phase4_ops_hub.php` (Live DB `EXPLAIN` + `< 50ms` benchmarks + rolled-back transactional scenario suite).
