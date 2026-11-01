<?php
/**
 * AttributeMappingRepository
 * 
 * This class is responsible for all direct database interactions 
 * for the `attribute_mappings` table.
 */
class AttributeMappingRepository {
    private PDO $conn;
    private string $tableName = 'attribute_mappings';

    public function __construct($db) {
        $this->conn = $db;
    }

    /**
     * Returns all existing attribute mappings.
     */
    public function findAll(): array {
        $query = "SELECT * FROM {$this->tableName} ORDER BY created_at DESC";
        $stmt = $this->conn->prepare($query);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Creates a new attribute mapping in the database.
     */
    public function create(array $data): bool {
        // Check for existing mapping for the central attribute name
        $query_check = "SELECT id FROM {$this->tableName} WHERE central_attribute_name = :central_attribute_name";
        $stmt_check = $this->conn->prepare($query_check);
        $stmt_check->bindParam(':central_attribute_name', $data['central_attribute_name']);
        $stmt_check->execute();
        if ($stmt_check->fetch()) {
            throw new Exception('یک نقشه برای این نام ویژگی از قبل وجود دارد.');
        }

        $query = "INSERT INTO {$this->tableName} (central_attribute_name, woocommerce_attribute_name) 
                  VALUES (:central_attribute_name, :woocommerce_attribute_name)";
        
        $stmt = $this->conn->prepare($query);

        // Bind parameters
        $stmt->bindParam(':central_attribute_name', $data['central_attribute_name']);
        $stmt->bindParam(':woocommerce_attribute_name', $data['woocommerce_attribute_name']);

        return $stmt->execute();
    }

    /**
     * Deletes a mapping by its ID.
     */
    public function delete(int $mappingId): bool {
        $query = "DELETE FROM {$this->tableName} WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $mappingId, PDO::PARAM_INT);
        return $stmt->execute();
    }
}
?>