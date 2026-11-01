<?php
/**
 * PurchaseOrderRepository.php
 * Handles direct database interactions for retail purchase orders.
 */
require_once __DIR__ . '/../config/config.php';

class PurchaseOrderRepository {
    private $pdo;

    public function __construct($pdo) {
        $this->pdo = $pdo;
    }

    public function createPurchaseOrder($warehouseId, $supplierName, $supplierInvoiceRef, $totalAmount, $status, $notes) {
        $stmt = $this->pdo->prepare("INSERT INTO purchase_orders 
            (warehouse_id, supplier_name, supplier_invoice_ref, total_amount, status, notes)
            VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $warehouseId, 
            $supplierName, 
            $supplierInvoiceRef, 
            $totalAmount, 
            $status, 
            $notes
        ]);
        
        return $this->pdo->lastInsertId();
    }

    public function createPurchaseOrderItem($poId, $sku, $quantity, $unitPrice, $totalPrice) {
        $stmt = $this->pdo->prepare("INSERT INTO purchase_order_items 
            (purchase_order_id, sku, quantity, unit_price, total_price)
            VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$poId, $sku, $quantity, $unitPrice, $totalPrice]);
    }

    public function updateProductPurchasePrice($sku, $newPrice) {
        $stmt = $this->pdo->prepare("UPDATE product_variants SET purchase_price = ? WHERE sku = ?");
        $stmt->execute([$newPrice, $sku]);
    }
}
