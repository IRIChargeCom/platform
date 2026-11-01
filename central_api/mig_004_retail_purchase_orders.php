<?php
/**
 * Migration 004: Retail Purchase Orders
 * Creates separate tables for managing purchase receipts (فاکتور خرید)
 * explicitly for retail items only.
 */

require_once __DIR__ . '/config/config.php';

try {
    $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Database Connection failed: " . $e->getMessage());
}

try {
    // 1. Create Purchase Orders Table (Header)
    $sql_purchase_orders = "CREATE TABLE IF NOT EXISTS `purchase_orders` (
        `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
        `warehouse_id` INT NOT NULL COMMENT 'شناسه انبار مقصد',
        `supplier_name` VARCHAR(255) DEFAULT NULL COMMENT 'نام تامین کننده',
        `supplier_invoice_ref` VARCHAR(100) DEFAULT NULL COMMENT 'شماره فاکتور کاغذی تامین کننده',
        `total_amount` DECIMAL(15, 2) NOT NULL DEFAULT 0.00 COMMENT 'مبلغ کل فاکتور',
        `status` ENUM('local_only', 'pending_sync', 'synced') NOT NULL DEFAULT 'local_only' COMMENT 'وضعیت همگام‌سازی با حسابداری',
        `accounting_ref` VARCHAR(100) DEFAULT NULL COMMENT 'کد سند در نرم‌افزار حسابداری',
        `notes` TEXT DEFAULT NULL COMMENT 'توضیحات و یادداشت‌ها',
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT `fk_po_warehouse` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses`(`id`) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";

    $pdo->exec($sql_purchase_orders);
    echo "✔ Table 'purchase_orders' created or already exists.\n";

    // 2. Create Purchase Order Items Table (Details)
    $sql_purchase_order_items = "CREATE TABLE IF NOT EXISTS `purchase_order_items` (
        `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
        `purchase_order_id` BIGINT NOT NULL,
        `sku` VARCHAR(100) NOT NULL COMMENT 'Retail SKU from product_variants',
        `quantity` INT NOT NULL COMMENT 'تعداد دریافت شده',
        `unit_price` DECIMAL(15, 2) NOT NULL DEFAULT 0.00 COMMENT 'قیمت واحد خرید',
        `total_price` DECIMAL(15, 2) NOT NULL DEFAULT 0.00 COMMENT 'قیمت کل این ردیف (qty * unit_price)',
        CONSTRAINT `fk_poi_purchase_order` FOREIGN KEY (`purchase_order_id`) REFERENCES `purchase_orders`(`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_poi_retail_sku` FOREIGN KEY (`sku`) REFERENCES `product_variants`(`sku`) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";

    $pdo->exec($sql_purchase_order_items);
    echo "✔ Table 'purchase_order_items' created or already exists.\n";

    echo "\n✅ Migration 004 completed successfully!\n";

} catch (PDOException $e) {
    echo "❌ Error during Migration 004:\n";
    echo $e->getMessage() . "\n";
}
