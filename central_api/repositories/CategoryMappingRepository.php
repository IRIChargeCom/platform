<?php
/**
 * CategoryMappingRepository
 * 
 * این کلاس مسئول تمام تعاملات مستقیم با دیتابیس برای جدول `category_mappings` است.
 */
class CategoryMappingRepository {
    private PDO $conn;
    private string $tableName = 'category_mappings';

    public function __construct($db) {
        $this->conn = $db;
    }

    /**
     * تمام نقشه‌های دسته‌بندی موجود را برمی‌گرداند.
     */
    public function findAll(): array {
        $query = "SELECT * FROM {$this->tableName} ORDER BY created_at DESC";
        $stmt = $this->conn->prepare($query);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * یک نقشه دسته‌بندی جدید در دیتابیس ایجاد می‌کند.
     */
    public function create(array $data): bool {
        // Check for existing mapping for the central category ID
        $query_check = "SELECT id FROM {$this->tableName} WHERE central_category_id = :central_category_id";
        $stmt_check = $this->conn->prepare($query_check);
        $stmt_check->bindParam(':central_category_id', $data['central_category_id'], PDO::PARAM_INT);
        $stmt_check->execute();
        if ($stmt_check->fetch()) {
            throw new Exception('یک نقشه برای این دسته‌بندی مرکزی از قبل وجود دارد.');
        }

        $query = "INSERT INTO {$this->tableName} (central_category_id, central_category_name, woocommerce_category_id, woocommerce_category_name) 
                  VALUES (:central_category_id, :central_category_name, :woocommerce_category_id, :woocommerce_category_name)";
        
        $stmt = $this->conn->prepare($query);

        // Bind parameters
        $stmt->bindParam(':central_category_id', $data['central_category_id'], PDO::PARAM_INT);
        $stmt->bindParam(':central_category_name', $data['central_category_name']);
        $stmt->bindParam(':woocommerce_category_id', $data['woocommerce_category_id'], PDO::PARAM_INT);
        $stmt->bindParam(':woocommerce_category_name', $data['woocommerce_category_name']);

        return $stmt->execute();
    }

    /**
     * یک نقشه را بر اساس شناسه آن حذف می‌کند.
     */
    public function delete(int $mappingId): bool {
        $query = "DELETE FROM {$this->tableName} WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $mappingId, PDO::PARAM_INT);
        return $stmt->execute();
    }

    /**
     * شناسه دسته‌بندی ووکامرس را برای یک دسته‌بندی مرکزی مشخص شده برمی‌گرداند.
     */
    public function getWooCommerceCategoryId(int $centralCategoryId): ?int {
        $query = "SELECT woocommerce_category_id FROM {$this->tableName} WHERE central_category_id = :central_category_id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':central_category_id', $centralCategoryId, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ? (int)$result['woocommerce_category_id'] : null;
    }
}
?>