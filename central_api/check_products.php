<?php
require_once 'config/config.php';
require_once 'config/Database.php';

$database = new Database();
$db = $database->getConnection();

$brand_id = 49;
$model_id = 4;

echo "Checking for Brand ID: $brand_id, Model ID: $model_id\n";

// 1. Check Products table
$stmt = $db->prepare("SELECT count(*) as count, id FROM products WHERE brand_id = ? AND model_id = ? GROUP BY id");
$stmt->execute([$brand_id, $model_id]);
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo "Found " . count($products) . " matching rows in 'products' table.\n";
if (count($products) > 0) {
    echo "Product IDs: " . implode(", ", array_column($products, 'id')) . "\n";
    
    // 2. Check Variants for these products
    $product_ids = array_column($products, 'id');
    $placeholders = implode(',', array_fill(0, count($product_ids), '?'));
    
    $stmt2 = $db->prepare("SELECT count(*) as count FROM product_variants WHERE product_id IN ($placeholders)");
    $stmt2->execute($product_ids);
    $variantCount = $stmt2->fetchColumn();
    
    echo "Found $variantCount matching rows in 'product_variants' table linked to these products.\n";
} else {
    echo "No parent products found. This explains why the search returns empty.\n";
}
?>
