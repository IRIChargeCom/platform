<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/Database.php';

try {
    $database = new Database();
    $db = $database->getConnection();

    echo "--- Products with 'PAP' or color/size details ---\n";
    
    // Let's find variants of the product that has a variant with Cream color and size 41
    $query = "
        SELECT pv.sku, pv.product_id, pv.full_name, pv.size, c.name as color_name
        FROM product_variants pv
        LEFT JOIN colors c ON pv.color_id = c.id
        WHERE c.name LIKE '%کرم%' OR pv.size = '41' OR pv.sku LIKE 'PAP%'
        LIMIT 20
    ";
    $stmt = $db->query($query);
    $variants = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    foreach ($variants as $v) {
        echo "SKU: {$v['sku']}, Parent ID: {$v['product_id']}, Name: {$v['full_name']}, Size: {$v['size']}, Color: {$v['color_name']}\n";
        
        // Fetch inventory
        $invStmt = $db->prepare("SELECT warehouse_id, quantity FROM inventory WHERE sku = :sku");
        $invStmt->execute(['sku' => $v['sku']]);
        $inv = $invStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($inv as $i) {
            echo "  -> Warehouse: {$i['warehouse_id']}, Qty: {$i['quantity']}\n";
        }
    }

} catch (Throwable $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
