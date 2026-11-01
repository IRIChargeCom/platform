# AI Backend Tools Documentation

This document lists all backend capabilities exposed via the `central_api` that can be utilized as tools by an AI agent.

## 1. Product Management

| Tool Name | Endpoint | Description | Inputs | Output | Side Effects | Risk |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| **Search Products** | `GET /api/products.php` | Search for products with filters. | `sku` (opt), `name` (opt), `brand_id` (opt), `model_id` (opt) | List of products | None | Low |
| **Create Product** | `POST /api/products.php` | Create a single product. | JSON: `{brand_id, model_id, color_id, category_id, size, ...}` | Created product details | **Yes** (Inserts DB record) | Medium |
| **Import Products Batch** | `POST /api/product_importer.php` | Bulk import products from external source. | JSON: Array of product objects | Success/Failure stats | **Yes** (Mass DB inserts) | High |
| **Search Variants** | `GET /api/variants.php` | Search for specific product variants (SKUs). | `search` (term), `brand_id`, `sales_type`, `limit`, `page` | List of variants | None | Low |
| **Delete Variant** | `DELETE /api/variants.php` | Delete a specific product variant by SKU. | JSON: `{sku}` | Success message | **Yes** (Deletes DB record) | High |
| **Update Prices** | `POST /api/bulk_price_updater.php` | Bulk update product prices based on filters. | JSON: `{filters: {...}, action: {field, value}, dry_run: bool}` | Affected rows count | **Yes** (Updates DB prices) | High |
| **Generate Description** | `POST /api/ai_generate_description.php` | Generate AI product description. | JSON: `{product_name, brand, model, ...}` | HTML Description | None | Low |

## 2. Inventory & Stock

| Tool Name | Endpoint | Description | Inputs | Output | Side Effects | Risk |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| **Get Stock** | `GET /api/inventory.php` | Get stock quantity for a SKU. | `sku` | Stock details per warehouse | None | Low |
| **Update Stock** | `POST /api/inventory.php` | Update stock quantity. | JSON: `{sku, warehouse_id, quantity}` | Success message | **Yes** (Updates inventory) | Medium |
| **Adjust Stock** | `POST /api/stock_adjustment.php` | Manual stock adjustment with reason. | JSON: `{sku, warehouse_id, quantity, reason}` | Success message | **Yes** (Updates inventory, Logs) | Medium |
| **List Warehouses** | `GET /api/warehouses.php` | List all warehouses. | `id` (opt), `is_linked_to_accounting` (opt) | List of warehouses | None | Low |
| **Create Warehouse** | `POST /api/warehouses.php` | Create a new warehouse. | JSON: `{name, is_linked_to_accounting}` | Created warehouse | **Yes** (Inserts DB record) | Low |

## 3. Orders

| Tool Name | Endpoint | Description | Inputs | Output | Side Effects | Risk |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| **List Orders** | `GET /api/orders.php` | List orders with pagination. | `page`, `limit`, `id` (opt) | List of orders | None | Low |
| **Get Order Items** | `GET /api/order_items.php` | Get items for a specific order. | `order_id` | List of order items | None | Low |
| **Receive Webhook** | `POST /api/new_order.php` | Receive new order from WooCommerce/Channel. | JSON: Order Object (WooCommerce format) | Success message | **Yes** (Creates Order, Adjusts Stock) | High |
| **Create Invoice** | `POST /api/create_invoice.php` | Manually create an invoice (auto-splits Physical/Virtual). | JSON: `{items: [{sku, qty, price, warehouse_id}], ...}` | Order IDs & Status | **Yes** (Creates Order, Syncs Physical) | High |
| **List Manual Invoices** | `GET /api/manual_invoices_list.php` | List manual invoices (pending/completed). | `page`, `limit` | List of invoices | None | Low |
| **Approve Invoice** | `POST /api/manual_invoice_approve.php` | Approve a pending manual invoice (deducts virtual stock). | JSON: `{order_id}` | Success message | **Yes** (Updates Order & Stock) | High |

## 4. Metadata Management (Brands, Models, Colors, Tags)

| Tool Name | Endpoint | Description | Inputs | Output | Side Effects | Risk |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| **List Brands** | `GET /api/brands.php` | List all brands or filter by category. | `id` (opt), `category_id` (opt) | List of brands | None | Low |
| **Create Brand** | `POST /api/brands.php` | Create new brand(s). | JSON: `{name, code, category_id}` or Array | Created brand(s) | **Yes** | Low |
| **List Models** | `GET /api/models.php` | List models, optionally filtered. | `id` (opt), `brand_id` (opt), `search` (opt) | List of models | None | Low |
| **Create Model** | `POST /api/models.php` | Create new model. | JSON: `{name, brand_id, code(opt)}` | Created model | **Yes** | Low |
| **List Colors** | `GET /api/colors.php` | List all colors. | `id` (opt), `search` (opt) | List of colors | None | Low |
| **Create Color** | `POST /api/colors.php` | Create new color(s). | JSON: `{name, code(opt), hex_code(opt)}` | Created color(s) | **Yes** | Low |
| **List Categories** | `GET /api/categories.php` | List categories (supports `tree=1` for hierarchy). | `id` (opt), `tree` (opt), `active` (opt) | List or Tree of categories | None | Low |
| **Category Details** | `GET /api/categories.php?id={id}&details=1` | Get full details: breadcrumb, children, inherited filter tags, product count. | `id`, `details=1` | Complete category details | None | Low |
| **Create Category** | `POST /api/categories.php` | Create category with parent, slug, SEO tags. | JSON: `{name, parent_id, slug, meta_title, category_description, ...}` | Created category | **Yes** (Inserts DB) | Low |
| **Move Products** | `POST /api/categories.php?action=move_products` | Move all or specific products between categories. | JSON: `{from_category_id, to_category_id, product_ids(opt)}` | Success & count moved | **Yes** (Updates products) | Medium |
| **Change Cat Parent** | `POST /api/categories.php?action=change_parent` | Change category parent (with circular prevention). | JSON: `{category_id, new_parent_id}` | Success message | **Yes** (Updates category) | Low |
| **Category Facets** | `GET /api/category_tags.php?category_id={id}&facets=1` | Get grouped filter facets (gender, style, usage) with inheritance. | `category_id`, `facets=1`, `inherited` (opt) | Grouped faceted filters | None | Low |
| **Sync Category Tags** | `POST /api/category_tags.php` | Assign/replace filter tags for a category. | JSON: `{category_id, tag_ids: [...]}` | Success message | **Yes** (Updates category_tags) | Low |
| **List Tags** | `GET /api/tags.php` | List tags with optional type filter (`tag_type`). | `id` (opt), `tag_type` (opt), `types=1` (opt) | List of tags or distinct types | None | Low |
| **Create Tag** | `POST /api/tags.php` | Create new tag with type, slug, woo_attribute_id. | JSON: `{name, tag_type, slug, sort_order, ...}` | Created tag | **Yes** (Inserts DB) | Low |
| **Get Product Tags** | `GET /api/product_tags.php` | Get tags assigned to a product. | `product_id` | List of tags | None | Low |
| **Sync Product Tags** | `POST /api/product_tags.php` | Assign tags to a product (replace all). | JSON: `{tag_ids: [...]}` | Success message | **Yes** (Updates associations) | Low |

## 5. Synchronization & Queue

| Tool Name | Endpoint | Description | Inputs | Output | Side Effects | Risk |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| **View Queue** | `GET /api/queue.php` | View items in product sync queue. | `status` (opt), `sku` (opt), `page`, `limit` | List of queue items | None | Low |
| **Enqueue Task** | `POST /api/enqueue_task.php` | Add a task to the sync queue. | JSON: `{sku, task_type, payload}` | Success message | **Yes** | Medium |
| **Get Pull Items** | `GET /api/products_to_pull.php` | Get items for Local Agent to pull. | `limit` | List of tasks | **Yes** (Marks as SYNCING) | Low |
| **Update Sync Status**| `POST /api/sync_product_status.php` | Update status after Local Agent sync. | JSON: `{sku, TaskType, item_code(opt)}` | Success message | **Yes** (Updates DB) | Medium |
| **Retry Item** | `POST /api/retry_queue_item.php` | Retry a specific queue item. | JSON: `{id}` | Success message | **Yes** | Low |
| **Delete Queue Item** | `POST /api/delete_queue_item.php` | Delete item from queue (and rollback if needed). | JSON: `{id}` | Success message | **Yes** | Medium |
| **Clear Queue** | `POST /api/clear_queue.php` | Clear entire sync queue. | None | Success message | **Yes** (Data Loss) | High |
| **View WC Queue** | `GET /api/woocommerce_queue.php` | View WooCommerce sync queue. | `status`, `search`, `page`, `limit` | List of items | None | Low |
| **Manage WC Queue** | `POST /api/woocommerce_queue.php` | Actions on WC Queue (retry, delete, clear, manual). | JSON: `{action: "retry"|"delete"|"process_manual", id: ...}` | Result message | **Yes** | Medium |

## 6. Telegram Bot Management

| Tool Name | Endpoint | Description | Inputs | Output | Side Effects | Risk |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| **Broadcast Product** | `POST /api/telegram_broadcast.php` | Send/Update product post to Telegram. | JSON: `{sku, force_resend: bool}` | Success message | **Yes** (Sends message) | Low |
| **List Channels** | `GET /api/telegram_channels.php` | List active Telegram channels & rules. | None | List of channels | None | Low |
| **List Users** | `GET /api/telegram_users.php` | List bot users. | None | List of users | None | Low |

## 7. System & Security

| Tool Name | Endpoint | Description | Inputs | Output | Side Effects | Risk |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| **Activity Logs** | `GET /api/activity_logs.php` | View user/system activity logs. | `limit`, `search`, `offset` | List of logs | None | Low |
| **Clear Logs** | `POST /api/clear_events_log.php` | Truncate events log table. | None | Success message | **Yes** (Data Loss) | Medium |
| **List Users** | `GET /api/users.php` | List system users. | None | List of users | None | Low |
| **User Actions** | `POST /api/users.php` | Create, Delete, or Login user. | JSON: `{action: "login"|"create"|"delete", ...}` | Success/Token | **Yes** | High |
| **List Roles** | `GET /api/roles.php` | List user roles and permissions. | `id` (opt) | List of roles | None | Low |
| **Manage Roles** | `POST/PUT/DELETE /api/roles.php` | Create, update, or delete roles. | JSON data | Success message | **Yes** | High |
| **List Connections** | `GET /api/api_connections.php` | List API connections and their metadata. | `status` (opt), `type` (opt) | List of connections | None | Low |
| **Create Connection** | `POST /api/api_connections.php` | Create new API Connection and generate one-time secret. | JSON: `{name, type, description, expires_at}` | Created conn + one-time secret | **Yes** (Generates secret & hash) | High |
| **Update Connection** | `PUT /api/api_connections.php?id={id}` | Update metadata of a connection (name, type, desc). | JSON: `{name, type, description, expires_at}` | Success message | **Yes** (Updates metadata) | Medium |
| **Rotate Connection Key** | `POST /api/api_connections.php?action=rotate&id={id}` | Revoke old key and generate new key for connection. | None | New one-time secret | **Yes** (Invalidates previous secret) | High |
| **Revoke Connection** | `DELETE /api/api_connections.php?id={id}` | Soft delete/Revoke an API connection. | None | Success message | **Yes** (Revokes connection) | High |
| **List Sessions** | `GET /api/api_connections.php?action=sessions&id={id}` | List active and historical sessions for connection. | `id` | List of sessions | None | Low |
| **Revoke Session** | `POST /api/api_connections.php?action=revoke_session` | Revoke a specific active session. | JSON: `{session_id}` | Success message | **Yes** (Closes/Revokes session) | Medium |

## 8. Integrations & Mappings

| Tool Name | Endpoint | Description | Inputs | Output | Side Effects | Risk |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| **List Category Maps** | `GET /api/category_mappings_list.php` | List mappings between Central and WooCommerce categories. | None | List of mappings | None | Low |
| **Create Category Map** | `POST /api/category_mappings_create.php` | Create a new category mapping. | JSON: `{central_id, woo_id, ...}` | Success message | **Yes** | Medium |
| **Delete Category Map** | `POST /api/category_mappings_delete.php` | Delete a category mapping. | JSON: `{mapping_id}` | Success message | **Yes** | Medium |
| **List Attribute Maps** | `GET /api/attribute_mappings_list.php` | List mappings between Central and WooCommerce attributes. | None | List of mappings | None | Low |
| **Create Attribute Map** | `POST /api/attribute_mappings_create.php` | Create a new attribute mapping. | JSON: `{central_name, woo_name}` | Success message | **Yes** | Medium |
| **Delete Attribute Map** | `POST /api/attribute_mappings_delete.php` | Delete an attribute mapping. | JSON: `{mapping_id}` | Success message | **Yes** | Medium |
| **Image Webhook** | `POST /api/webhook-product-updated.php` | Receive image updates from WooCommerce. | JSON payload (Woo format) | Success message | **Yes** (Updates Images & TG) | Medium |
