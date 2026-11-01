<?php
require_once 'config/config.php';
require_once 'config/Database.php';

$database = new Database();
$db = $database->getConnection();

// تست برای پیدا کردن یک نمونه محصول و واریانت‌هایش
$sql = "SELECT p.id as p_id, p.brand_id, p.model_id, pv.sku, pv.full_name 
        FROM products p 
        JOIN product_variants pv ON p.id = pv.product_id 
        LIMIT 5";

$stmt = $db->query($sql);
$results = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo "--- SAMPLE DATA ---
";
print_r($results);

// چک کردن تعداد کل
$count = $db->query("SELECT count(*) FROM product_variants")->fetchColumn();
echo "\nTotal Variants in DB: $count\n";
?>
