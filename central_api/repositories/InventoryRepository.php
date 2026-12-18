<?php
// repositories/InventoryRepository.php

class InventoryRepository {
    private PDO $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    public function findAllWarehouses(): array {
        $query = "SELECT id, name FROM warehouses ORDER BY id ASC";
        $stmt = $this->conn->prepare($query);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function createOrUpdateInventory(string $sku, int $warehouse_id, int $quantity): bool {
        // --- Integrity Check: Ensure SKU and Warehouse exist to prevent FK errors ---
        if (!$this->skuExists($sku)) {
            error_log("Inventory Error: Cannot update inventory for non-existent SKU: $sku");
            return false;
        }
        if (!$this->warehouseExists($warehouse_id)) {
            error_log("Inventory Error: Cannot update inventory for non-existent Warehouse ID: $warehouse_id");
            return false;
        }
        // -------------------------------------------------------------------------

        $query = "INSERT INTO inventory (sku, warehouse_id, quantity) 
                  VALUES (:sku, :warehouse_id, :quantity)
                  ON DUPLICATE KEY UPDATE quantity = VALUES(quantity)";
        
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':sku', $sku);
        $stmt->bindParam(':warehouse_id', $warehouse_id);
        $stmt->bindParam(':quantity', $quantity, PDO::PARAM_INT);

        return $stmt->execute();
    }

    public function ensureVariantExists(string $sku, ?int $itemCode = null): bool {
        if ($this->skuExists($sku)) {
            return true;
        }

        if ($itemCode) {
            $stmt = $this->conn->prepare("SELECT sku FROM product_variants WHERE ItemCode = :code LIMIT 1");
            $stmt->execute([':code' => $itemCode]);
            $existingSku = $stmt->fetchColumn();
            if ($existingSku) {
                return true;
            }
        }

        try {
            $pStmt = $this->conn->prepare("SELECT MIN(id) FROM products");
            $pStmt->execute();
            $productId = $pStmt->fetchColumn() ?: 1;

            $insertSql = "INSERT INTO product_variants 
                (sku, ItemCode, product_id, sync_status, default_accounting_warehouse_id, full_name, purchase_price, base_selling_price, initial_stock, sales_type)
                VALUES (:sku, :item_code, :product_id, 'PENDING_SYNC', 2, :full_name, 0.00, 0.00, 0, 'RETAIL')
                ON DUPLICATE KEY UPDATE sku = VALUES(sku)";
            
            $stmt = $this->conn->prepare($insertSql);
            $stmt->execute([
                ':sku' => $sku,
                ':item_code' => $itemCode,
                ':product_id' => $productId,
                ':full_name' => 'کالای ایجادی برلیان (کد ' . ($itemCode ?? $sku) . ')'
            ]);

            return true;
        } catch (Exception $e) {
            error_log("Failed to auto-create variant stub for SKU {$sku}: " . $e->getMessage());
            return false;
        }
    }

    private function skuExists(string $sku): bool {
        $stmt = $this->conn->prepare("SELECT 1 FROM product_variants WHERE sku = :sku LIMIT 1");
        $stmt->execute([':sku' => $sku]);
        return (bool)$stmt->fetchColumn();
    }

    private function warehouseExists(int $id): bool {
        $stmt = $this->conn->prepare("SELECT 1 FROM warehouses WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        return (bool)$stmt->fetchColumn();
    }

    public function getInventoryBySku(string $sku): array {
        $query = "SELECT i.warehouse_id, w.name as warehouse_name, i.quantity 
                  FROM inventory i
                  JOIN warehouses w ON i.warehouse_id = w.id
                  WHERE i.sku = :sku
                    AND w.is_sellable = 1
                    AND w.is_staging = 0";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':sku', $sku);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findSkuByAccountingCode(int $ItemCode): ?string {
        // The column name is ItemCode, not accounting_code.
        $query = "SELECT sku FROM product_variants WHERE ItemCode = :ItemCode LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':ItemCode', $ItemCode, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $row['sku'] : null;
    }

    public function updateStockDelta(string $sku, int $warehouseId, int $delta): bool {
        // --- Integrity Check ---
        if (!$this->skuExists($sku) || !$this->warehouseExists($warehouseId)) {
            error_log("Inventory Error: Cannot update delta for non-existent SKU ($sku) or Warehouse ($warehouseId)");
            return false;
        }
        // -----------------------

        $query = "INSERT INTO inventory (sku, warehouse_id, quantity)
                  VALUES (:sku, :warehouse_id, :delta)
                  ON DUPLICATE KEY UPDATE quantity = quantity + :delta";

        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':sku', $sku);
        $stmt->bindParam(':warehouse_id', $warehouseId, PDO::PARAM_INT);
        $stmt->bindParam(':delta', $delta, PDO::PARAM_INT);

        return $stmt->execute();
    }

    /**
     * موجودی فعلی یک کالا در یک انبار خاص را برمی‌گرداند
     * @param string $sku
     * @param int $warehouseId
     * @return int
     */
    public function getQuantity(string $sku, int $warehouseId): int {
        $query = "SELECT quantity FROM inventory WHERE sku = :sku AND warehouse_id = :warehouseId";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':sku', $sku);
        $stmt->bindParam(':warehouseId', $warehouseId, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetchColumn();
        return $result !== false ? (int)$result : 0;
    }

    /**
     * یک ردیف در جدول تاریخچه تغییرات موجودی ثبت می‌کند
     * @return bool
     */
    public function logMovement(string $sku, int $warehouse_id, int $quantity_change, int $quantity_after_change, string $event_type, ?string $reference_id, ?string $reason): bool {
        // --- Integrity Check ---
        if (!$this->skuExists($sku) || !$this->warehouseExists($warehouse_id)) {
            error_log("Inventory Error: Cannot log movement for non-existent SKU ($sku) or Warehouse ($warehouse_id)");
            return false;
        }
        // -----------------------

        $query = "INSERT INTO inventory_movements (sku, warehouse_id, quantity_change, quantity_after_change, event_type, reference_id, reason)
                  VALUES (:sku, :warehouse_id, :quantity_change, :quantity_after_change, :event_type, :reference_id, :reason)";
        
        $stmt = $this->conn->prepare($query);

        $stmt->bindParam(':sku', $sku);
        $stmt->bindParam(':warehouse_id', $warehouse_id, PDO::PARAM_INT);
        $stmt->bindParam(':quantity_change', $quantity_change, PDO::PARAM_INT);
        $stmt->bindParam(':quantity_after_change', $quantity_after_change, PDO::PARAM_INT);
        $stmt->bindParam(':event_type', $event_type);
        $stmt->bindParam(':reference_id', $reference_id);
        $stmt->bindParam(':reason', $reason);

        return $stmt->execute();
    }

    /**
     * Updates the reference_id (Document Number) of the latest movement log for a specific SKU.
     */
    public function updateLatestMovementReference(string $sku, string $reference_id): bool {
        $query = "UPDATE inventory_movements 
                  SET reference_id = :reference_id 
                  WHERE sku = :sku 
                  ORDER BY created_at DESC LIMIT 1";
        
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':sku', $sku);
        $stmt->bindParam(':reference_id', $reference_id);
        return $stmt->execute();
    }

    /**
     * تاریخچه کامل تغییرات موجودی یک کالا را برمی‌گرداند.
     * 
     * این متد برای ردیابی علت مغایرت‌ها و کالبدشکافی تراکنش‌ها استفاده می‌شود.
     *
     * @param string $sku شناسه کالا
     * @param int $limit تعداد رکوردها (پیش‌فرض ۵۰)
     * @return array لیست تغییرات به همراه نام انبار
     */
    public function getHistoryBySku(string $sku, int $limit = 50): array {
        $query = "SELECT m.*, w.name as warehouse_name 
                  FROM inventory_movements m
                  LEFT JOIN warehouses w ON m.warehouse_id = w.id
                  WHERE m.sku = :sku
                  ORDER BY m.created_at DESC
                  LIMIT :limit";
        
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':sku', $sku);
        $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

}
?>