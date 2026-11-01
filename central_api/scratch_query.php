<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/Database.php';

try {
    $database = new Database();
    $db = $database->getConnection();

    echo "--- Checking inventory for SKU PAP-11-23-40 ---\n";
    $stmt = $db->prepare("SELECT * FROM inventory WHERE sku = :sku");
    $stmt->execute([':sku' => 'PAP-11-23-40']);
    $inventory = $stmt->fetchAll(PDO::FETCH_ASSOC);
    print_r($inventory);

    echo "\n--- Checking recent inventory movements for SKU PAP-11-23-40 ---\n";
    $stmt = $db->prepare("SELECT * FROM inventory_movements WHERE sku = :sku ORDER BY created_at DESC LIMIT 5");
    $stmt->execute([':sku' => 'PAP-11-23-40']);
    $movements = $stmt->fetchAll(PDO::FETCH_ASSOC);
    print_r($movements);

} catch (Throwable $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
