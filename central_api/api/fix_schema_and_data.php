<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

echo "Starting Database Repair...\n";

$database = new Database();
$db = $database->getConnection();

try {
    // 1. Fix 'products' table schema
    echo "1. Checking 'products' schema...\n";
    $checkQuery = "SHOW COLUMNS FROM products LIKE 'woocommerce_product_id'";
    $stmt = $db->prepare($checkQuery);
    $stmt->execute();
    
    if ($stmt->fetch()) {
        echo "   - Column 'woocommerce_product_id' already exists.\n";
    } else {
        $sql = "ALTER TABLE products ADD COLUMN woocommerce_product_id BIGINT(20) UNSIGNED DEFAULT NULL COMMENT 'WooCommerce Parent Product ID' AFTER description";
        $db->exec($sql);
        echo "   - SUCCESS: Added 'woocommerce_product_id' column.\n";
    }

    // 2. Reset broken WooCommerce links in 'product_variants'
    // We reset them to NULL so the system re-fetches the correct IDs from WooCommerce by SKU.
    echo "2. Resetting potentially broken WooCommerce IDs in 'product_variants'...\n";
    // Only reset if sync_status is NOT_APPLICABLE or PENDING to be safe, or force reset all.
    // Let's force reset for the problematic model (ID 46 based on your dump)
    $productIdToFix = 46; 
    $sqlReset = "UPDATE product_variants SET woocommerce_product_id = NULL WHERE product_id = :pid";
    $stmtReset = $db->prepare($sqlReset);
    $stmtReset->bindParam(':pid', $productIdToFix);
    $stmtReset->execute();
    echo "   - Reset WooCommerce IDs for Product ID $productIdToFix (Rows affected: " . $stmtReset->rowCount() . ")\n";

    // 3. Reset sync queue for these items to force retry
    echo "3. Clearing sync queue failures for these items...\n";
    $sqlQueue = "DELETE FROM woocommerce_sync_queue WHERE status = 'FAILED'"; // Simple cleanup
    $db->exec($sqlQueue);
    echo "   - Cleared failed items from WooCommerce queue.\n";

    echo "\nRepair Complete.\n";

} catch (PDOException $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}
?>