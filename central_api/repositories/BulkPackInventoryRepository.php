<?php
/**
 * BulkPackInventoryRepository - موجودی در سطح بسته برای محصولات عمده
 */
require_once __DIR__ . '/../models/BulkPackInventory.php';

class BulkPackInventoryRepository {
    private PDO $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    public function findById(int $id): ?array {
        $query = "SELECT * FROM bulk_pack_inventory WHERE id = :id LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * لیست بسته‌های یک محصول عمده (برای انتخاب بسته در فروش تک یا نمایش موجودی)
     */
    public function listByBulkProductId(int $bulk_product_id, ?int $warehouse_id = null): array {
        $query = "SELECT * FROM bulk_pack_inventory WHERE bulk_product_id = :bid AND current_count > 0";
        $params = [':bid' => $bulk_product_id];
        if ($warehouse_id !== null) {
            $query .= " AND (warehouse_id IS NULL OR warehouse_id = :wid)";
            $params[':wid'] = $warehouse_id;
        }
        $query .= " ORDER BY current_count ASC, id ASC";
        $stmt = $this->conn->prepare($query);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_INT);
        }
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function add(BulkPackInventory $pack): bool {
        $query = "INSERT INTO bulk_pack_inventory (bulk_product_id, pack_size, current_count, warehouse_id)
                  VALUES (:bulk_product_id, :pack_size, :current_count, :warehouse_id)";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':bulk_product_id', $pack->bulk_product_id, PDO::PARAM_INT);
        $stmt->bindParam(':pack_size', $pack->pack_size, PDO::PARAM_INT);
        $stmt->bindParam(':current_count', $pack->current_count, PDO::PARAM_INT);
        $stmt->bindValue(':warehouse_id', $pack->warehouse_id, $pack->warehouse_id === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        return $stmt->execute();
    }

    /**
     * کم کردن از تعداد یک بسته (فروش تک از بسته)
     */
    public function decrementPack(int $pack_id, int $quantity): bool {
        $query = "UPDATE bulk_pack_inventory SET current_count = current_count - :qty WHERE id = :id AND current_count >= :qty2";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':qty', $quantity, PDO::PARAM_INT);
        $stmt->bindParam(':qty2', $quantity, PDO::PARAM_INT);
        $stmt->bindParam(':id', $pack_id, PDO::PARAM_INT);
        return $stmt->execute() && $stmt->rowCount() > 0;
    }

    /**
     * حذف یک بسته یا صفر کردن (فروش بسته کامل)
     */
    public function removePackOrZero(int $pack_id, bool $deleteRow = true): bool {
        if ($deleteRow) {
            $stmt = $this->conn->prepare("DELETE FROM bulk_pack_inventory WHERE id = :id");
            $stmt->bindParam(':id', $pack_id, PDO::PARAM_INT);
            return $stmt->execute();
        }
        $stmt = $this->conn->prepare("UPDATE bulk_pack_inventory SET current_count = 0 WHERE id = :id");
        $stmt->bindParam(':id', $pack_id, PDO::PARAM_INT);
        return $stmt->execute();
    }

    /**
     * مجموع واحدهای باقی‌مانده برای یک محصول عمده
     */
    public function totalUnitsByBulkProductId(int $bulk_product_id, ?int $warehouse_id = null): int {
        $query = "SELECT COALESCE(SUM(current_count), 0) FROM bulk_pack_inventory WHERE bulk_product_id = :bid";
        $params = [':bid' => $bulk_product_id];
        if ($warehouse_id !== null) {
            $query .= " AND (warehouse_id IS NULL OR warehouse_id = :wid)";
            $params[':wid'] = $warehouse_id;
        }
        $stmt = $this->conn->prepare($query);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_INT);
        }
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }
}
?>
