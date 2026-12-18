<?php
/**
 * WarehouseRepository
 * 
 * این کلاس مسئول تمام تعاملات مستقیم با دیتابیس برای جدول `warehouses` است.
 */
class WarehouseRepository {
    private PDO $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    /**
     * تمام انبارهای متصل به سیستم حسابداری را پیدا می‌کند.
     * @return array لیستی از انبارها.
     */
    public function findAllLinkedToAccounting(): array {
        $query = "SELECT id, name FROM warehouses WHERE is_linked_to_accounting = TRUE AND is_staging = 0 ORDER BY name ASC";
        $stmt = $this->conn->prepare($query);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findAll(): array {
        $query = "SELECT * FROM warehouses ORDER BY id ASC";
        $stmt = $this->conn->prepare($query);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findById(int $id): ?array {
        $query = "SELECT * FROM warehouses WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function create(string $name, bool $is_linked): ?array {
        $query = "INSERT INTO warehouses (name, is_linked_to_accounting) VALUES (:name, :is_linked)";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':name', $name);
        $stmt->bindParam(':is_linked', $is_linked, PDO::PARAM_BOOL);

        if ($stmt->execute()) {
            $id = $this->conn->lastInsertId();
            return ['id' => $id, 'name' => $name, 'is_linked_to_accounting' => $is_linked];
        }
        return null;
    }

    public function update(int $id, string $name, bool $is_linked): bool {
        $query = "UPDATE warehouses SET name = :name, is_linked_to_accounting = :is_linked WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        $stmt->bindParam(':name', $name);
        $stmt->bindParam(':is_linked', $is_linked, PDO::PARAM_BOOL);
        return $stmt->execute();
    }

    public function delete(int $id): bool {
        $query = "DELETE FROM warehouses WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        return $stmt->execute();
    }

    /**
     * چک می‌کند که آیا یک انبار به سیستم حسابداری متصل است یا خیر
     * @param int $warehouse_id شناسه انبار
     * @return bool
     */
    public function isLinkedToAccounting(int $warehouse_id): bool {
        $query = "SELECT is_linked_to_accounting FROM warehouses WHERE id = :id LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $warehouse_id, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetchColumn();
        return (bool)$result;
    }
}
?>