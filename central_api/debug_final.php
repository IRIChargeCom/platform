<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once 'config/config.php';
require_once 'config/Database.php';

$database = new Database();
$db = $database->getConnection();

$brand_id = 67;
$model_id = 339;

echo "<h1>Final Debug</h1>";
echo "Target: Brand ID $brand_id, Model ID $model_id<br><hr>";

// 1. Raw Query (No Params) - تست کوئری بدون پارامتر (مستقیم)
$sqlRaw = "SELECT pv.id, pv.sku, p.brand_id, p.model_id 
           FROM product_variants pv 
           JOIN products p ON pv.product_id = p.id 
           WHERE p.brand_id = $brand_id AND p.model_id = $model_id";

echo "<b>1. Raw SQL Check:</b><br>$sqlRaw<br>";
$stmt = $db->query($sqlRaw);
$res = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "Result Count: " . count($res) . "<br>";
if (count($res) > 0) {
    echo "First Item: " . print_r($res[0], true) . "<br>";
} else {
    echo "NO RESULT (Raw Query)<br>";
}

echo "<hr>";

// 2. Prepared Statement - تست کوئری با پارامتر (همان روش سرویس)
$sqlPrep = "SELECT pv.id, pv.sku, p.brand_id, p.model_id 
            FROM product_variants pv 
            JOIN products p ON pv.product_id = p.id 
            WHERE p.brand_id = :b AND p.model_id = :m";

echo "<b>2. Prepared Statement Check:</b><br>$sqlPrep<br>";
$stmt2 = $db->prepare($sqlPrep);
// Force Integers
$stmt2->bindValue(':b', $brand_id, PDO::PARAM_INT);
$stmt2->bindValue(':m', $model_id, PDO::PARAM_INT);
$stmt2->execute();
$res2 = $stmt2->fetchAll(PDO::FETCH_ASSOC);
echo "Result Count: " . count($res2) . "<br>";

if (count($res2) == 0 && count($res) > 0) {
    echo "<h2 style='color:red'>PROBLEM FOUND! Prepared statement fails while raw query works. This usually means Type Mismatch in PDO binding.</h2>";
} elseif (count($res) == 0) {
    echo "<h2 style='color:red'>PROBLEM FOUND! Even raw query finds nothing. Data must be missing or JOIN is wrong.</h2>";
    
    // Check tables separately
    echo "Checking Products table for brand=$brand_id, model=$model_id... ";
    $c = $db->query("SELECT count(*) FROM products WHERE brand_id=$brand_id AND model_id=$model_id")->fetchColumn();
    echo "Found: $c rows.<br>";
}

?>