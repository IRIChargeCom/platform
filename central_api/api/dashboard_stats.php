<?php
// central_api/api/dashboard_stats.php

require_once __DIR__ . '/cors.php';
header("Content-Type: application/json");
require_once __DIR__ . '/auth_check.php';
check_api_key([UI_API_KEY]);
require_once __DIR__ . '/../config/Database.php';

try {
    $db = (new Database())->getConnection();
    
    $stats = [];

    // 1. Total Products (Variants)
    $stmt = $db->query("SELECT COUNT(*) FROM product_variants");
    $stats['products'] = (int)$stmt->fetchColumn();

    // 2. Total Brands
    $stmt = $db->query("SELECT COUNT(*) FROM brands");
    $stats['brands'] = (int)$stmt->fetchColumn();

    // 3. Total Models
    $stmt = $db->query("SELECT COUNT(*) FROM models");
    $stats['models'] = (int)$stmt->fetchColumn();

    // 4. Total Colors
    $stmt = $db->query("SELECT COUNT(*) FROM colors");
    $stats['colors'] = (int)$stmt->fetchColumn();

    // 5. Total Warehouses (Sellable Physical)
    $stmt = $db->query("SELECT COUNT(*) FROM warehouses WHERE is_sellable = 1 AND is_staging = 0");
    $stats['warehouses'] = (int)$stmt->fetchColumn();

    // 6. Pending Sync (Accounting)
    // We count items in the queue that are NOT 'COMPLETED'
    // Or specifically 'PENDING_CREATE', 'PENDING_UPDATE', 'PENDING_STOCK_ADJUSTMENT'
    // Using the repository logic: status != 'COMPLETED'
    $stmt = $db->query("SELECT COUNT(*) FROM product_sync_queue WHERE status LIKE 'PENDING%'");
    $stats['sync_pending'] = (int)$stmt->fetchColumn();

    // 7. Failed Items
    $stmt = $db->query("SELECT COUNT(*) FROM product_sync_queue WHERE status = 'FAILED'");
    $stats['sync_failed'] = (int)$stmt->fetchColumn();

    // 8. Total Sellable Inventory Quantity
    $stmt = $db->query("SELECT SUM(i.quantity) FROM inventory i JOIN warehouses w ON w.id = i.warehouse_id WHERE w.is_sellable = 1 AND w.is_staging = 0");
    $stats['total_inventory'] = (int)$stmt->fetchColumn();

    // 9. Sellable Inventory Valuation
    $stmt = $db->query("SELECT SUM(i.quantity * pv.purchase_price) FROM inventory i JOIN warehouses w ON w.id = i.warehouse_id JOIN product_variants pv ON i.sku = pv.sku WHERE w.is_sellable = 1 AND w.is_staging = 0 AND i.quantity > 0");
    $stats['inventory_valuation'] = (float)$stmt->fetchColumn();

    // 10. WooCommerce Pending Sync Items
    $stmt = $db->query("SELECT COUNT(*) FROM woocommerce_sync_queue WHERE status IN ('PENDING', 'FAILED')");
    $stats['woocommerce_pending'] = (int)$stmt->fetchColumn();

    echo json_encode(['success' => true, 'data' => $stats]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>
