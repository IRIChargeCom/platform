# Detailed AI Tools Specification

This document provides a comprehensive technical breakdown of all available backend tools, categorized by domain.

---

## 1. Inventory Management (مدیریت موجودی)

### Get Stock
*   **What it does:** Retrieves the current stock quantity of a product across all warehouses.
*   **Input parameters:** `sku` (string, required)
*   **Output:** JSON array of stock objects `[{warehouse_name, quantity}, ...]`.
*   **Side effect:** No.
*   **Data source:** Reads from `inventory` and `warehouses` tables.
*   **Sync/Async:** Synchronous.

### Update Stock
*   **What it does:** Updates the absolute stock quantity for a specific SKU in a specific warehouse.
*   **Input parameters:** `sku` (string), `warehouse_id` (int), `quantity` (int).
*   **Output:** Success message.
*   **Side effect:** **Yes**. Updates `inventory` table.
*   **Data source:** Writes to `inventory` table.
*   **Sync/Async:** Synchronous.

### Adjust Stock (Manual)
*   **What it does:** Manually adjusts stock with a reason. Can trigger sync to accounting/WooCommerce.
*   **Input parameters:** `sku` (string), `warehouse_id` (int), `quantity` (int), `reason` (string).
*   **Output:** Success message.
*   **Side effect:** **Yes**. Updates `inventory`, logs movement, enqueues sync tasks.
*   **Data source:** Writes to `inventory`, `inventory_movements`, `product_sync_queue`.
*   **Sync/Async:** Hybrid (Stock update is Sync, Accounting push is Async via queue).

### List Warehouses
*   **What it does:** Lists all defined warehouses.
*   **Input parameters:** `id` (optional), `is_linked_to_accounting` (optional boolean).
*   **Output:** JSON list of warehouses.
*   **Side effect:** No.
*   **Data source:** Reads from `warehouses` table.
*   **Sync/Async:** Synchronous.

### Inventory History
*   **What it does:** Retrieves movement history for a SKU.
*   **Input parameters:** `sku`, `limit`.
*   **Output:** List of movement records.
*   **Side effect:** No.
*   **Data source:** Reads `inventory_movements`.
*   **Sync/Async:** Synchronous.

---

## 2. Sales / Invoice (فروش و فاکتور)

### Create Invoice (Manual Order)
*   **What it does:** Creates a manual invoice. Automatically splits into "Physical" (linked warehouse) and "Virtual" (unlinked) orders.
*   **Input parameters:** JSON object `{ customer_id, items: [{sku, quantity, price, warehouse_id}], description }`.
*   **Output:** JSON with `order_ids` (array) and status details.
*   **Side effect:** **Yes**. Creates records in `orders`, `order_items`. Adjusts stock for physical items.
*   **Data source:** Writes to `orders`, `order_items`, `inventory`.
*   **Sync/Async:** Synchronous (Order creation), Async (Accounting sync for physical items).

### List Manual Invoices
*   **What it does:** Lists manual invoices (Channel 99), useful for finding pending approvals.
*   **Input parameters:** `page` (int), `limit` (int).
*   **Output:** JSON list of orders with status and formatted date.
*   **Side effect:** No.
*   **Data source:** Reads from `orders` table.
*   **Sync/Async:** Synchronous.

### Approve Invoice
*   **What it does:** Approves a "Virtual" invoice (pending approval), deducting stock from unlinked warehouses.
*   **Input parameters:** `order_id` (string).
*   **Output:** Success message.
*   **Side effect:** **Yes**. Updates `orders` status, deducts from `inventory`.
*   **Data source:** Reads/Writes `orders`, `inventory`.
*   **Sync/Async:** Synchronous.

### List Orders (General)
*   **What it does:** Lists all orders from all channels.
*   **Input parameters:** `page`, `limit`, `id`.
*   **Output:** JSON list of orders.
*   **Side effect:** No.
*   **Data source:** Reads from `orders`.
*   **Sync/Async:** Synchronous.

---

## 3. Accounting Bridge (ارتباط با حسابداری)

### Get Pull Items
*   **What it does:** Provides a list of pending tasks (products/stock) for the Local Agent to pull.
*   **Input parameters:** `limit` (int).
*   **Output:** JSON array of tasks.
*   **Side effect:** **Yes**. Marks items as `SYNCING` in the queue.
*   **Data source:** Reads/Updates `product_sync_queue`.
*   **Sync/Async:** Synchronous (Response), but part of Async flow.

### Update Sync Status
*   **What it does:** Receives feedback from Local Agent about sync success/failure.
*   **Input parameters:** `sku`, `TaskType` ('SYNCED'/'FAILED'), `item_code` (optional).
*   **Output:** Success message.
*   **Side effect:** **Yes**. Updates `product_variants` (sync_status, ItemCode) or `product_sync_queue` (error log).
*   **Data source:** Writes to `product_variants`, `product_sync_queue`.
*   **Sync/Async:** Synchronous.

### Receive Events (Push from Accounting)
*   **What it does:** Receives accounting events (invoices, receipts) from Local Agent to update central stock.
*   **Input parameters:** JSON array of Event objects `{ DocumentCode, EventType, Snapshot }`.
*   **Output:** Batch processing result.
*   **Side effect:** **Yes**. Updates `inventory`, logs to `events_log`, saves snapshots.
*   **Data source:** Writes to `inventory`, `events_log`, `accounting_document_snapshots`.
*   **Sync/Async:** Synchronous.

### View Queue
*   **What it does:** Inspects the accounting sync queue.
*   **Input parameters:** `status`, `sku`, `page`, `limit`.
*   **Output:** Queue items.
*   **Side effect:** No.
*   **Data source:** Reads `product_sync_queue`.
*   **Sync/Async:** Synchronous.

### Force Retry Stuck Items
*   **What it does:** Resets items stuck in 'SYNCING' state back to 'PENDING'.
*   **Input parameters:** None.
*   **Output:** Success message and count.
*   **Side effect:** **Yes**. Updates `product_sync_queue`.
*   **Data source:** Writes to `product_sync_queue`.
*   **Sync/Async:** Synchronous.

### Reset Failed Items
*   **What it does:** Resets 'FAILED' items back to 'PENDING'.
*   **Input parameters:** None.
*   **Output:** Success message and count.
*   **Side effect:** **Yes**. Updates `product_sync_queue`.
*   **Data source:** Writes to `product_sync_queue`.
*   **Sync/Async:** Synchronous.

### Products to Sync
*   **What it does:** Lists new products pending creation for Local Agent (Legacy/Push mode).
*   **Input parameters:** `limit`.
*   **Output:** List of products.
*   **Side effect:** No.
*   **Data source:** Reads `product_variants`.
*   **Sync/Async:** Synchronous.

---

## 4. WooCommerce Sync (همگام‌سازی ووکامرس)

### Receive Webhook (New Order)
*   **What it does:** Receives new order data from WooCommerce.
*   **Input parameters:** JSON Order Object (WooCommerce Payload).
*   **Output:** Success message.
*   **Side effect:** **Yes**. Creates `orders`, `order_items`, adjusts `inventory` (reduces stock).
*   **Data source:** Writes to `orders`, `inventory`.
*   **Sync/Async:** Synchronous processing, triggers Async accounting sync.

### Image Webhook
*   **What it does:** Receives product image updates from WooCommerce.
*   **Input parameters:** JSON `{ sku, images: [...] }`.
*   **Output:** Success message.
*   **Side effect:** **Yes**. Updates `product_images` table, triggers Telegram update.
*   **Data source:** Writes to `product_images`.
*   **Sync/Async:** Synchronous.

### View WC Queue
*   **What it does:** Inspects the WooCommerce sync queue.
*   **Input parameters:** `status`, `search`.
*   **Output:** Queue items.
*   **Side effect:** No.
*   **Data source:** Reads `woocommerce_sync_queue`.
*   **Sync/Async:** Synchronous.

---

## 5. Telegram Bot (ربات تلگرام)

### Broadcast Product
*   **What it does:** Sends or updates a product post on Telegram channels based on rules.
*   **Input parameters:** `sku` (string), `force_resend` (bool).
*   **Output:** Success message.
*   **Side effect:** **Yes**. Sends message via Telegram API, saves/updates `telegram_posts` DB record.
*   **Data source:** Reads `product_variants`, `telegram_channels`. Writes `telegram_posts`.
*   **Sync/Async:** Synchronous (API call happens immediately).

### List Channels
*   **What it does:** Lists active Telegram channels and their broadcast rules.
*   **Input parameters:** None.
*   **Output:** JSON list of channels with rules.
*   **Side effect:** No.
*   **Data source:** Reads `telegram_channels`, `telegram_rules`.
*   **Sync/Async:** Synchronous.

---

## 6. Product & Metadata (مدیریت کالا و اطلاعات پایه)

### Search Products / Variants
*   **What it does:** Searches for products/variants with filters.
*   **Input parameters:** `search` (term), `brand_id`, `model_id`, `sku`, etc.
*   **Output:** List of products/variants.
*   **Side effect:** No.
*   **Data source:** Reads `product_variants`, `products`, `brands`, `models`.
*   **Sync/Async:** Synchronous.

### Create Product (Batch/Single)
*   **What it does:** Creates products and variants. Auto-generates SKUs if needed.
*   **Input parameters:** JSON Array of product objects.
*   **Output:** Success/Failure report.
*   **Side effect:** **Yes**. Inserts into `products`, `product_variants`. Enqueues sync tasks.
*   **Data source:** Writes to `products`, `product_variants`, Queues.
*   **Sync/Async:** Synchronous (DB insert), Async (Sync to other systems).

### Update Prices (Bulk)
*   **What it does:** Bulk updates prices based on filters.
*   **Input parameters:** `filters` (object), `action` or `updates` (object), `dry_run` (bool).
*   **Output:** Affected rows or Preview data.
*   **Side effect:** **Yes**. Updates `product_variants`, enqueues sync tasks.
*   **Data source:** Writes to `product_variants`.
*   **Sync/Async:** Synchronous (DB update), Async (Sync).

### Generate Description (AI)
*   **What it does:** Generates SEO-friendly product description using Gemini AI.
*   **Input parameters:** `product_name`, `brand`, `model`, specs.
*   **Output:** HTML string.
*   **Side effect:** No (on DB). Calls external AI API.
*   **Data source:** External AI Service.
*   **Sync/Async:** Synchronous.

### Metadata APIs (Brands, Models, Colors, Tags, Categories)
*   **What it does:** CRUD operations for base data.
*   **Input parameters:** Standard REST inputs (GET/POST/PUT/DELETE).
*   **Output:** JSON objects/lists.
*   **Side effect:** **Yes** (on Create/Update/Delete).
*   **Data source:** Respective tables (`brands`, `models`, etc.).
*   **Sync/Async:** Synchronous.

---

## 7. System & Security (سیستم و امنیت)

### Activity Logs
*   **What it does:** Retrieves system activity logs.
*   **Input parameters:** `limit`, `offset`, `search`.
*   **Output:** List of logs.
*   **Side effect:** No.
*   **Data source:** Reads `activity_logs`.
*   **Sync/Async:** Synchronous.

### Manage Users / Roles
*   **What it does:** CRUD for users and roles.
*   **Input parameters:** Standard REST inputs.
*   **Output:** User/Role data.
*   **Side effect:** **Yes**.
*   **Data source:** `users`, `roles`.
*   **Sync/Async:** Synchronous.

### Dashboard Stats
*   **What it does:** Provides summary statistics (total products, orders, queue status).
*   **Input parameters:** None.
*   **Output:** JSON stats object.
*   **Side effect:** No.
*   **Data source:** Aggregates from multiple tables.
*   **Sync/Async:** Synchronous.

---

## 8. Integrations & Mappings (تنظیمات اتصال)

### Category Mappings (List/Create/Delete)
*   **What it does:** Manages links between Central categories and WooCommerce categories.
*   **Endpoints:** `category_mappings_list.php`, `category_mappings_create.php`, `category_mappings_delete.php`.
*   **Side effect:** **Yes** (Create/Delete).
*   **Data source:** `category_mappings` table.

### Attribute Mappings (List/Create/Delete)
*   **What it does:** Manages links for attributes (Color, Brand, etc.) to WooCommerce attribute names.
*   **Endpoints:** `attribute_mappings_list.php`, `attribute_mappings_create.php`, `attribute_mappings_delete.php`.
*   **Side effect:** **Yes** (Create/Delete).
*   **Data source:** `attribute_mappings` table.

