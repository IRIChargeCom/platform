<?php
header('Content-Type: text/plain; charset=utf-8');

// Include config and Database connection
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

try {
    $database = new Database();
    $db = $database->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    echo "Starting Central ERP Schema Migration (Final Corrected Version)...\n";

    // --- 1. Warehouses (Accounting Independence) ---
    echo "Updating warehouses table...\n";
    $sql = "SHOW COLUMNS FROM warehouses LIKE 'is_linked_to_accounting'";
    $stmt = $db->query($sql);
    if ($stmt->rowCount() == 0) {
        $db->exec("ALTER TABLE warehouses ADD COLUMN is_linked_to_accounting TINYINT(1) DEFAULT 0 COMMENT '0=Standalone, 1=Sync with Accounting Software'");
        echo " - Added is_linked_to_accounting column.\n";
    }

    $sql = "SHOW COLUMNS FROM warehouses LIKE 'allow_partial_sale'";
    $stmt = $db->query($sql);
    if ($stmt->rowCount() == 0) {
        $db->exec("ALTER TABLE warehouses ADD COLUMN allow_partial_sale TINYINT(1) DEFAULT 0 COMMENT 'Can single items be sold from packs in this warehouse?'");
        echo " - Added allow_partial_sale column.\n";
    }


    // --- 2. Currencies & Pricing Profiles ---
    echo "Creating pricing helper tables...\n";
    $db->exec("CREATE TABLE IF NOT EXISTS currencies (
        code VARCHAR(3) PRIMARY KEY,
        exchange_rate DECIMAL(15, 2) NOT NULL COMMENT 'Rate to Toman',
        last_updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");
    
    // Seed default currencies
    $stmt = $db->query("SELECT COUNT(*) FROM currencies");
    if ($stmt->fetchColumn() == 0) {
        $db->exec("INSERT INTO currencies (code, exchange_rate) VALUES ('USD', 60000), ('AED', 16000), ('IRR', 1)");
        echo " - Seeded default currencies.\n";
    }

    $db->exec("CREATE TABLE IF NOT EXISTS pricing_profiles (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        markup_percent DECIMAL(5, 2) DEFAULT 0.00 COMMENT 'Profit margin percentage',
        fixed_cost DECIMAL(15, 2) DEFAULT 0.00 COMMENT 'Fixed overhead cost',
        discount_percent DECIMAL(5, 2) DEFAULT 0.00 COMMENT 'Discount percentage',
        discount_fixed DECIMAL(15, 2) DEFAULT 0.00 COMMENT 'Fixed discount amount',
        currency_code VARCHAR(3) DEFAULT 'USD',
        is_active TINYINT(1) DEFAULT 1,
        FOREIGN KEY (currency_code) REFERENCES currencies(code)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");


    // --- 3. Bulk Packs (Core Entity with Lazy JSONs) ---
    echo "Creating bulk_packs table...\n";
    $db->exec("CREATE TABLE IF NOT EXISTS bulk_packs (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        pack_uid VARCHAR(64) NOT NULL UNIQUE COMMENT 'LPN / Barcode',
        product_id INT NOT NULL COMMENT 'Refers to products table',
        warehouse_id INT NOT NULL,
        initial_quantity INT NOT NULL COMMENT 'Original pack size (e.g. 20)',
        current_quantity INT NOT NULL COMMENT 'Current available qty (e.g. 19)',
        
        -- Lazy Decomposition (Strictly Required)
        available_colors LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(available_colors)),
        available_sizes LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(available_sizes)),
        
        -- Retail Logic
        is_retail_allowed TINYINT(1) DEFAULT 0 COMMENT 'Can we sell single items? If 1, bulk_pack_items MUST be filled',
        
        -- Per-Pack Pricing (Direct)
        currency_code VARCHAR(3) DEFAULT 'USD',
        pricing_profile_id INT DEFAULT NULL,
        foreign_base_price DECIMAL(15, 2) DEFAULT 0.00 COMMENT 'Cost in foreign currency',
        calculated_toman_price DECIMAL(15, 0) NOT NULL COMMENT 'Cached Final Price',
        
        -- Woo Strategy
        woo_variation_id BIGINT DEFAULT NULL COMMENT 'Mapped WooCommerce Variation ID',
        
        -- Lifecycle
        status ENUM('active', 'reserved', 'sold', 'waste') DEFAULT 'active',
        version INT DEFAULT 1 COMMENT 'Optimistic Locking',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        deleted_at TIMESTAMP NULL DEFAULT NULL COMMENT 'Soft Delete',
        
        KEY idx_warehouse (warehouse_id),
        KEY idx_product (product_id),
        KEY idx_status (status),
        KEY idx_created (created_at),
        KEY idx_woo_var (woo_variation_id),
        FOREIGN KEY (currency_code) REFERENCES currencies(code),
        FOREIGN KEY (pricing_profile_id) REFERENCES pricing_profiles(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");


    // --- 4. Bulk Pack Items (Mandatory if is_retail_allowed=1) ---
    echo "Creating bulk_pack_items table...\n";
    $db->exec("CREATE TABLE IF NOT EXISTS bulk_pack_items (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        pack_id BIGINT NOT NULL,
        sku VARCHAR(100) NOT NULL COMMENT 'Retail SKU (Exact)',
        size VARCHAR(20) DEFAULT NULL,
        color VARCHAR(50) DEFAULT NULL,
        quantity INT NOT NULL DEFAULT 1 COMMENT 'Quantity INSIDE this specific pack',
        
        FOREIGN KEY (pack_id) REFERENCES bulk_packs(id) ON DELETE CASCADE,
        KEY idx_sku (sku)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");


    // --- 5. Unified Sync Queue ---
    echo "Creating unified sync_queue table...\n";
    $db->exec("CREATE TABLE IF NOT EXISTS sync_queue (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        entity_type ENUM('product', 'order', 'inventory', 'price') NOT NULL,
        entity_id VARCHAR(100) NOT NULL,
        target_system ENUM('woocommerce', 'accounting', 'telegram') NOT NULL,
        operation ENUM('create', 'update', 'delete') NOT NULL,
        payload LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(payload)),
        status ENUM('pending', 'processing', 'completed', 'failed') DEFAULT 'pending',
        attempts INT DEFAULT 0,
        last_error TEXT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        processed_at TIMESTAMP NULL DEFAULT NULL,
        KEY idx_status (status),
        KEY idx_target (target_system)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");


    // --- 6. Inventory Log (Audit Trail) ---
    echo "Creating inventory_movements_log table...\n";
    $db->exec("CREATE TABLE IF NOT EXISTS inventory_movements_log (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        pack_id BIGINT DEFAULT NULL,
        sku VARCHAR(100) DEFAULT NULL,
        warehouse_id INT NOT NULL,
        quantity_change INT NOT NULL,
        source_type VARCHAR(50) NOT NULL COMMENT 'order, import, manual, waste',
        source_id VARCHAR(100) DEFAULT NULL,
        previous_qty INT DEFAULT NULL,
        new_qty INT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        user_id INT DEFAULT NULL,
        KEY idx_pack (pack_id),
        KEY idx_source (source_type, source_id),
        KEY idx_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");
    
    // --- 7. Warehouse Category Config (Priority Logic) ---
    echo "Creating warehouse_category_config table...\n";
    $db->exec("CREATE TABLE IF NOT EXISTS warehouse_category_config (
        id INT AUTO_INCREMENT PRIMARY KEY,
        warehouse_id INT NOT NULL,
        category_id INT NULL COMMENT 'NULL means all categories',
        show_on_woo TINYINT(1) DEFAULT 1,
        deduction_priority INT DEFAULT 0 COMMENT 'Lower number = Higher priority',
        send_invoice_to_accounting TINYINT(1) DEFAULT 1,
        UNIQUE KEY uq_wh_cat (warehouse_id, category_id),
        FOREIGN KEY (warehouse_id) REFERENCES warehouses(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");

    // --- 8. Product Families ---
    echo "Creating product_families tables...\n";
    $db->exec("CREATE TABLE IF NOT EXISTS product_families (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(255) NOT NULL,
        brand_id INT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");

    $db->exec("CREATE TABLE IF NOT EXISTS product_family_members (
        id INT AUTO_INCREMENT PRIMARY KEY,
        family_id INT NOT NULL,
        product_id INT DEFAULT NULL COMMENT 'Retail Product ID',
        bulk_pack_id BIGINT DEFAULT NULL COMMENT 'Wholesale Pack ID (optional link)',
        model_label VARCHAR(100) DEFAULT NULL COMMENT 'e.g. Men, Women',
        size_range VARCHAR(50) DEFAULT NULL,
        FOREIGN KEY (family_id) REFERENCES product_families(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");


    echo "Migration completed successfully! (Strict Schema with Re-added Corrected Fields)\n";

} catch(PDOException $e) {
    echo "Migration Failed: " . $e->getMessage() . "\n";
    http_response_code(500);
}
