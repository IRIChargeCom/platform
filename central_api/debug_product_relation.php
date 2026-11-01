<?php
require_once 'config/config.php';
require_once 'config/Database.php';

$database = new Database();
$db = $database->getConnection();

// SKU مورد نظر برای تست
$sku = 'AMN-11-17-37'; 

echo "Debugging Product Relation for SKU: $sku\n\n";

// 1. Get Variant Data
$stmt = $db->prepare("SELECT * FROM product_variants WHERE sku = ?");
$stmt->execute([$sku]);
$variant = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$variant) {
    die("Variant not found!");
}

echo "Variant Found:\n";
echo "ID: " . ($variant['id'] ?? 'N/A') . "\n";
echo "Product ID: " . $variant['product_id'] . "\n";
echo "Age Group: " . $variant['age_group'] . "\n\n";

// 2. Get Parent Product Data
$stmt2 = $db->prepare("SELECT * FROM products WHERE id = ?");
$stmt2->execute([$variant['product_id']]);
$product = $stmt2->fetch(PDO::FETCH_ASSOC);

if (!$product) {
    die("Parent Product not found!");
}

echo "Parent Product Found:\n";
echo "ID: " . $product['id'] . "\n";
echo "Brand ID: " . $product['brand_id'] . "\n";
echo "Model ID: " . $product['model_id'] . "\n";

// 3. Check what '49' and '4' correspond to in brands/models tables
$checkBrand = $db->query("SELECT * FROM brands WHERE id = 49")->fetch(PDO::FETCH_ASSOC);
$checkModel = $db->query("SELECT * FROM models WHERE id = 4")->fetch(PDO::FETCH_ASSOC);

echo "\n--- Input Values Check ---\n";
echo "Input Brand ID 49 corresponds to: " . ($checkBrand ? $checkBrand['name'] : 'Not Found') . " (Code: " . ($checkBrand['code'] ?? 'N/A') . ")\n";
echo "Input Model ID 4 corresponds to: " . ($checkModel ? $checkModel['name'] : 'Not Found') . " (Code: " . ($checkModel['code'] ?? 'N/A') . ")\n";

?>