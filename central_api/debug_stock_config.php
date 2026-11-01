<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/Database.php';

$database = new Database();
$db = $database->getConnection();

echo "<h1>Stock Configuration Debug</h1>";

// 1. Check ALLOWED_WOO_WAREHOUSES
echo "ALLOWED_WOO_WAREHOUSES: " . json_encode(ALLOWED_WOO_WAREHOUSES) . "<br>";

// 2. Check a sample product's default warehouse
$query = "SELECT sku, default_accounting_warehouse_id, secondary_accounting_warehouse_id FROM product_variants LIMIT 5";
$stmt = $db->query($query);
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo "<h2>Sample Products</h2>";
echo "<table border='1'><tr><th>SKU</th><th>Default WH</th><th>Secondary WH</th></tr>";
foreach ($products as $p) {
    echo "<tr><td>{$p['sku']}</td><td>{$p['default_accounting_warehouse_id']}</td><td>{$p['secondary_accounting_warehouse_id']}</td></tr>";
}
echo "</table>";

// 3. Check Inventory for these products
$skus = array_column($products, 'sku');
$placeholders = implode(',', array_fill(0, count($skus), '?'));
$queryInv = "SELECT sku, warehouse_id, quantity FROM inventory WHERE sku IN ($placeholders)";
$stmtInv = $db->prepare($queryInv);
$stmtInv->execute($skus);
$inventory = $stmtInv->fetchAll(PDO::FETCH_ASSOC);

echo "<h2>Inventory</h2>";
echo "<table border='1'><tr><th>SKU</th><th>WH ID</th><th>Quantity</th></tr>";
foreach ($inventory as $i) {
    $highlight = in_array($i['warehouse_id'], ALLOWED_WOO_WAREHOUSES) ? "style='background-color:lightgreen'" : "";
    echo "<tr $highlight><td>{$i['sku']}</td><td>{$i['warehouse_id']}</td><td>{$i['quantity']}</td></tr>";
}
echo "</table>";

// 4. Check Queue Status
$qCount = $db->query("SELECT count(*) FROM woocommerce_sync_queue")->fetchColumn();
echo "<h2>Queue Status</h2>";
echo "Total Items: <b>$qCount</b><br>";

// Detailed Status
$stmtStatus = $db->query("SELECT status, COUNT(*) as count FROM woocommerce_sync_queue GROUP BY status");
$statuses = $stmtStatus->fetchAll(PDO::FETCH_KEY_PAIR);
echo "<h3>Status Breakdown:</h3><ul>";
foreach ($statuses as $status => $count) {
    echo "<li>$status: $count</li>";
}
echo "</ul>";

// Last 5 Errors
$stmtErrors = $db->query("SELECT id, sku, status, attempts, last_error, updated_at FROM woocommerce_sync_queue WHERE status='FAILED' OR status='PENDING' ORDER BY updated_at DESC LIMIT 5");
$errors = $stmtErrors->fetchAll(PDO::FETCH_ASSOC);
echo "<h3>Recent Items in Queue:</h3>";
echo "<table border='1'><tr><th>ID</th><th>SKU</th><th>Status</th><th>Attempts</th><th>Last Error</th><th>Updated At</th></tr>";
foreach ($errors as $e) {
    echo "<tr><td>{$e['id']}</td><td>{$e['sku']}</td><td>{$e['status']}</td><td>{$e['attempts']}</td><td>{$e['last_error']}</td><td>{$e['updated_at']}</td></tr>";
}
echo "</table>";

// 5. Check last 5 log movements
$logs = $db->query("SELECT * FROM inventory_movements ORDER BY created_at DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
echo "<h2>Last 5 Movements</h2>";
echo "<pre>" . print_r($logs, true) . "</pre>";
?>
