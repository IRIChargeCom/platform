# MCP Tool Definitions & Architecture

This document serves as the blueprint for the MCP Server implementation. It translates the identified capabilities into formal MCP Tool definitions, including Schemas, Guardrails, and Composite Logic.

---

## 1️⃣ Phase 1: Read-Only Tools (Safe & Direct)

These tools are idempotent and safe for direct AI execution.

### 📦 Product & Metadata

#### `search_products`
*   **Description:** Search for products using filters. Returns a list of variants.
*   **JSON Schema:**
    ```json
    {
      "name": "search_products",
      "description": "Search for products based on SKU, name, or metadata.",
      "inputSchema": {
        "type": "object",
        "properties": {
          "search": { "type": "string", "description": "General search term (name, sku)" },
          "sku": { "type": "string", "description": "Exact SKU match" },
          "brand_id": { "type": "integer", "description": "Filter by Brand ID" },
          "model_id": { "type": "integer", "description": "Filter by Model ID" },
          "category_id": { "type": "integer", "description": "Filter by Category ID" },
          "limit": { "type": "integer", "default": 10, "maximum": 50 }
        }
      }
    }
    ```

#### `get_stock`
*   **Description:** Get current stock quantity for a product across all warehouses.
*   **JSON Schema:**
    ```json
    {
      "name": "get_stock",
      "description": "Retrieve stock levels for a specific SKU.",
      "inputSchema": {
        "type": "object",
        "properties": {
          "sku": { "type": "string", "description": "Product SKU" }
        },
        "required": ["sku"]
      }
    }
    ```

#### `list_warehouses`
*   **Description:** List all available warehouses.
*   **JSON Schema:**
    ```json
    {
      "name": "list_warehouses",
      "description": "Get a list of all warehouses and their IDs.",
      "inputSchema": {
        "type": "object",
        "properties": {
          "is_linked": { "type": "boolean", "description": "Filter by accounting link status" }
        }
      }
    }
    ```

#### `list_metadata` (Composite of Brands/Models/Colors/Tags)
*   **Description:** List metadata entities like brands, models, or colors.
*   **JSON Schema:**
    ```json
    {
      "name": "list_metadata",
      "description": "Retrieve lists of metadata entities.",
      "inputSchema": {
        "type": "object",
        "properties": {
          "type": { "type": "string", "enum": ["brand", "model", "color", "tag", "category"] },
          "parent_id": { "type": "integer", "description": "Optional parent ID (e.g., brand_id for models)" }
        },
        "required": ["type"]
      }
    }
    ```

### 📄 Sales & Orders

#### `list_orders`
*   **Description:** List orders with status and details.
*   **JSON Schema:**
    ```json
    {
      "name": "list_orders",
      "description": "List recent orders from all channels.",
      "inputSchema": {
        "type": "object",
        "properties": {
          "page": { "type": "integer", "default": 1 },
          "limit": { "type": "integer", "default": 10 },
          "status": { "type": "string", "description": "Filter by order status" }
        }
      }
    }
    ```

#### `list_manual_invoices`
*   **Description:** List manually created invoices (Channel 99).
*   **JSON Schema:**
    ```json
    {
      "name": "list_manual_invoices",
      "description": "List invoices created manually or by AI, focusing on pending approvals.",
      "inputSchema": {
        "type": "object",
        "properties": {
          "page": { "type": "integer", "default": 1 },
          "limit": { "type": "integer", "default": 10 }
        }
      }
    }
    ```

### ⚙️ System & Queue

#### `view_queue`
*   **Description:** Inspect the synchronization queue status.
*   **JSON Schema:**
    ```json
    {
      "name": "view_queue",
      "description": "Check items in the sync queue.",
      "inputSchema": {
        "type": "object",
        "properties": {
          "status": { "type": "string", "enum": ["PENDING", "FAILED", "SYNCING"] },
          "limit": { "type": "integer", "default": 10 }
        }
      }
    }
    ```

#### `get_activity_logs`
*   **Description:** View system activity logs.
*   **JSON Schema:**
    ```json
    {
      "name": "get_activity_logs",
      "description": "Retrieve recent system activity logs.",
      "inputSchema": {
        "type": "object",
        "properties": {
          "search": { "type": "string" },
          "limit": { "type": "integer", "default": 20 }
        }
      }
    }
    ```

---

## 2️⃣ Phase 2: Guardrails for Controlled Write Tools (Design)

For these tools, we will implement a **"Draft & Confirm"** pattern or use MCP's `sampling` capability (if available) to ask for user confirmation.

*   **Strategy:** The tool will NOT execute the final action immediately. Instead, it will return a structured "Plan" or "Draft" and ask the user to invoke a separate `confirm_action` tool or use a specific flag `confirm: true`.

#### `create_invoice` (Safe Mode)
*   **Guardrail:**
    1.  AI calls `create_invoice` with `{ items: [...], draft: true }`.
    2.  Tool calculates totals, checks stock, and returns a **Preview**: "Invoice for 2x Shoes = 3,000,000 T. Stock OK. Ready to create?"
    3.  AI asks user: "Shall I proceed?"
    4.  If user says yes, AI calls `create_invoice` with `{ ..., confirm: true }`.

#### `adjust_stock` (Safe Mode)
*   **Guardrail:** Similar "Draft" mode. Returns "This will reduce stock of SKU-123 by 5. Current: 10 -> New: 5. Reason: Damaged. Confirm?"

---

## 3️⃣ Phase 3: Composite Tools (High-Level Logic)

These tools combine multiple primitive tools to perform complex tasks.

#### `suggest_products_for_customer`
*   **Logic:**
    1.  Call `list_orders` (filter by customer_id if possible, or just recent).
    2.  Analyze bought items.
    3.  Call `search_products` to find similar items (same category/brand).
    4.  Filter by `get_stock` > 0.
    5.  Return list of suggestions.

#### `create_proforma_from_text`
*   **Logic:**
    1.  **Parse:** AI parses natural language: "5 Nike shoes size 42".
    2.  **Search:** Call `search_products` with "Nike" + "42".
    3.  **Disambiguate:** If multiple results, ask user to clarify.
    4.  **Draft:** Call `create_invoice` (Draft mode) with found SKU.
    5.  **Confirm:** Present draft to user.

---

## 4️⃣ Pachin Connection Manager & Authentication Architecture

### Overview
Connection Manager (`api_connections` and `api_connection_sessions`) provides an isolated, audited, and revocable authentication layer for external integrations, AI agents, and MCP servers:

*   **API Key:** Generated securely via cryptographic random bytes (`pch_...`), displayed **strictly once**, and stored solely as a SHA-256 hash.
*   **Connection:** Represents identity and metadata for integrations (MCP, WooCommerce, AI Service, Telegram, Local Agent).
*   **Session:** Tracks live and historical transport sessions (protocol, client IP, user agent, timestamps).

### Backward Compatibility Policy
*   Current existing integrations (WooCommerce webhooks, Local Agent, UI_API_KEY, Atria, Telegram) remain completely unchanged.
*   No existing API keys are revoked or rotated during this phase.

### Future MCP Migration Path
In the next evolutionary phase:
1.  MCP Server will authenticate incoming SSE client requests against `api_connections` via header `X-API-KEY: pch_...` or authorization token.
2.  Each new SSE session established in MCP Server will automatically register a record into `api_connection_sessions`.
3.  Active sessions can be monitored and remotely revoked in real-time from the Pachin UI.
