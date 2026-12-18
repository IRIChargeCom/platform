<?php
class OrderRepository {
    private PDO $conn;
    public function __construct($db) { $this->conn = $db; }

    public function create(Order $order): bool {
        $query = "INSERT INTO orders (id, channel_id, customer_id, order_date, total_amount, current_status, snapp_order_number, snapp_buyer_name, snapp_delivery_type) VALUES (:id, :channel_id, :customer_id, :order_date, :total_amount, :current_status, :snapp_order_number, :snapp_buyer_name, :snapp_delivery_type)";
        $stmt = $this->conn->prepare($query);
        return $stmt->execute([
            ':id' => $order->id,
            ':channel_id' => $order->channel_id,
            ':customer_id' => $order->customer_id,
            ':order_date' => $order->order_date,
            ':total_amount' => $order->total_amount,
            ':current_status' => $order->current_status,
            ':snapp_order_number' => $order->snapp_order_number,
            ':snapp_buyer_name' => $order->snapp_buyer_name,
            ':snapp_delivery_type' => $order->snapp_delivery_type
        ]);
    }

    public function update(Order $order): bool {
        $query = "UPDATE orders SET channel_id = :channel_id, customer_id = :customer_id, order_date = :order_date, total_amount = :total_amount, current_status = :current_status, snapp_order_number = :snapp_order_number, snapp_buyer_name = :snapp_buyer_name, snapp_delivery_type = :snapp_delivery_type WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        return $stmt->execute([
            ':id' => $order->id,
            ':channel_id' => $order->channel_id,
            ':customer_id' => $order->customer_id,
            ':order_date' => $order->order_date,
            ':total_amount' => $order->total_amount,
            ':current_status' => $order->current_status,
            ':snapp_order_number' => $order->snapp_order_number,
            ':snapp_buyer_name' => $order->snapp_buyer_name,
            ':snapp_delivery_type' => $order->snapp_delivery_type
        ]);
    }

    public function findAll(int $limit = 20, int $offset = 0): array {
        $query = "SELECT * FROM orders ORDER BY order_date DESC LIMIT :limit OFFSET :offset";
        $stmt = $this->conn->prepare($query);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function countAll(): int {
        $query = "SELECT COUNT(*) FROM orders";
        $stmt = $this->conn->prepare($query);
        $stmt->execute();
        return (int)$stmt->fetchColumn();
    }

    public function findById(string $id): array|false {
        $query = "SELECT * FROM orders WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id);
        $stmt->execute();
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * Delta sync: Find orders newer than given ID
     * Supports numeric IDs as well as timestamp ordering fallback
     */
    public function findSinceId(string $sinceId, int $limit = 50): array {
        if (is_numeric($sinceId)) {
            $query = "SELECT * FROM orders WHERE CAST(id AS UNSIGNED) > :since_id ORDER BY CAST(id AS UNSIGNED) DESC LIMIT :limit";
            $stmt = $this->conn->prepare($query);
            $stmt->bindValue(':since_id', (int)$sinceId, PDO::PARAM_INT);
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $query = "SELECT * FROM orders WHERE id > :since_id ORDER BY order_date DESC LIMIT :limit";
            $stmt = $this->conn->prepare($query);
            $stmt->bindValue(':since_id', $sinceId);
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    public function findByChannel(int $channelId, int $limit = 20, int $offset = 0): array {
        $query = "SELECT o.*, 
                  (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) as items_count 
                  FROM orders o 
                  WHERE o.channel_id = :channel_id 
                  ORDER BY o.order_date DESC 
                  LIMIT :limit OFFSET :offset";
        
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':channel_id', $channelId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function countByChannel(int $channelId): int {
        $query = "SELECT COUNT(*) FROM orders WHERE channel_id = :channel_id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':channel_id', $channelId, PDO::PARAM_INT);
        $stmt->execute();
        return (int)$stmt->fetchColumn();
    }
}
?>