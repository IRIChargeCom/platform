<?php
require_once __DIR__ . '/../config/Database.php';

echo "Updating database schema...\n";

$database = new Database();
$db = $database->getConnection();

try {
    // Check if column exists
    $checkQuery = "SHOW COLUMNS FROM products LIKE 'woocommerce_product_id'";
    $stmt = $db->prepare($checkQuery);
    $stmt->execute();
    
    if ($stmt->fetch()) {
        echo "Column 'woocommerce_product_id' already exists in 'products' table.\n";
    } else {
        // Add the column
        $sql = "ALTER TABLE products ADD COLUMN woocommerce_product_id BIGINT(20) UNSIGNED DEFAULT NULL COMMENT 'WooCommerce Parent Product ID' AFTER description";
        $db->exec($sql);
        echo "SUCCESS: Added column 'woocommerce_product_id' to 'products' table.\n";
    }

} catch (PDOException $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}
?>
