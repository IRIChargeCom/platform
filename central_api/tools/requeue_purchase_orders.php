<?php
/**
 * requeue_purchase_orders.php
 * Re-enqueues specified retail purchase orders into product_sync_queue
 * so the local agent can pull them and register them in accounting.
 */

require_once __DIR__ . '/../config/config.php';

try {
    $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Database Connection failed: " . $e->getMessage() . "\n");
}

$targetPoIds = [311, 316, 317, 319, 324];
if (isset($argv[1])) {
    $targetPoIds = array_map('intval', explode(',', $argv[1]));
}

echo "=== RE-ENQUEUE PURCHASE ORDERS ===\n";
echo "Targets: " . implode(', ', $targetPoIds) . "\n\n";

foreach ($targetPoIds as $poId) {
    // 1. Fetch header
    $stmt = $pdo->prepare("SELECT * FROM purchase_orders WHERE id = ?");
    $stmt->execute([$poId]);
    $po = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$po) {
        echo "[ERROR] PO #$poId not found in purchase_orders table.\n";
        continue;
    }

    // 2. Fetch items
    $stmtItems = $pdo->prepare("SELECT sku, quantity, unit_price FROM purchase_order_items WHERE purchase_order_id = ? ORDER BY id ASC");
    $stmtItems->execute([$poId]);
    $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

    if (empty($items)) {
        echo "[ERROR] PO #$poId has no items in purchase_order_items.\n";
        continue;
    }

    // Format items with correct types
    $cleanItems = [];
    foreach ($items as $it) {
        $cleanItems[] = [
            'sku' => trim($it['sku']),
            'quantity' => (int)$it['quantity'],
            'unit_price' => (float)$it['unit_price']
        ];
    }

    $firstItemSku = $cleanItems[0]['sku'];

    // 3. Check if already queued
    $stmtCheck = $pdo->prepare("SELECT id, status FROM product_sync_queue 
                                WHERE status = 'PENDING_RETAIL_PURCHASE' 
                                  AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.purchase_order_id')) = ?");
    $stmtCheck->execute([(string)$poId]);
    $existing = $stmtCheck->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        echo "[SKIP] PO #$poId is already in queue (Queue ID: {$existing['id']}, Status: {$existing['status']}).\n";
        continue;
    }

    // 4. Build payload matching PurchaseOrderService
    $payloadArray = [
        'purchase_order_id'    => (int)$po['id'],
        'warehouse_id'         => (int)$po['warehouse_id'],
        'supplier_name'        => (string)$po['supplier_name'],
        'supplier_invoice_ref' => (string)$po['supplier_invoice_ref'],
        'items'                => $cleanItems
    ];
    $jsonPayload = json_encode($payloadArray, JSON_UNESCAPED_UNICODE);

    // 5. Insert into product_sync_queue
    $stmtInsert = $pdo->prepare(
        "INSERT INTO product_sync_queue (sku, payload, status, created_at, updated_at)
         VALUES (?, ?, 'PENDING_RETAIL_PURCHASE', NOW(), NOW())"
    );
    $stmtInsert->execute([$firstItemSku, $jsonPayload]);
    $newQueueId = $pdo->lastInsertId();

    // 6. Update PO status to pending_sync if needed
    $stmtUpdatePo = $pdo->prepare("UPDATE purchase_orders SET status = 'pending_sync', updated_at = NOW() WHERE id = ?");
    $stmtUpdatePo->execute([$poId]);

    echo "[SUCCESS] PO #$poId re-enqueued successfully! (Queue ID: $newQueueId, Items: " . count($cleanItems) . ", First SKU: $firstItemSku)\n";
}

echo "\nDone!\n";
