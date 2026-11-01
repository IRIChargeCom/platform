<?php
class OrderItemRepository {
    private PDO $conn;
    public function __construct($db) { $this->conn = $db; }

    public function createBatch(array $items): bool {
        $query = "INSERT INTO order_items (order_id, sku, quantity, price_per_item, total_cost) VALUES (?, ?, ?, ?, ?)";
        $stmt = $this->conn->prepare($query);
        foreach ($items as $item) {
            $totalCost = $item->quantity * $item->price_per_item;
            $stmt->execute([$item->order_id, $item->sku, $item->quantity, $item->price_per_item, $totalCost]);
        }
        return true;
    }

    /** متد اصلی و اولیه - بدون هیچ تغییری */
    public function findByOrderId(string $orderId): array {
        $query = "SELECT * FROM order_items WHERE order_id = :order_id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':order_id', $orderId);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** متد جدید اختصاصی - همراه با مشخصات نام، رنگ و سایز کالا از جدول product_variants */
    public function findWithProductDetailsByOrderId(string $orderId): array {
        $query = "SELECT oi.id, oi.order_id, oi.sku, oi.quantity, oi.price_per_item,
                         pv.full_name as product_name, pv.size, c.name as color_name
                  FROM order_items oi
                  LEFT JOIN product_variants pv ON oi.sku = pv.sku
                  LEFT JOIN colors c ON pv.color_id = c.id
                  WHERE oi.order_id = :order_id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':order_id', $orderId);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function deleteByOrderId(string $orderId): bool {
        $query = "DELETE FROM order_items WHERE order_id = :order_id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':order_id', $orderId);
        return $stmt->execute();
    }
}
?>