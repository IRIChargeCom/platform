<?php
/**
 * BulkProductRepository - تعامل با جدول bulk_products
 */
require_once __DIR__ . '/../models/BulkProduct.php';

class BulkProductRepository {
    private PDO $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    public function findById(int $id): ?array {
        $query = "SELECT bp.*, p.brand_id, p.model_id, p.category_id, b.name AS brand_name, m.name AS model_name
                  FROM bulk_products bp
                  LEFT JOIN products p ON bp.product_id = p.id
                  LEFT JOIN brands b ON p.brand_id = b.id
                  LEFT JOIN models m ON p.model_id = m.id
                  WHERE bp.id = :id LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findBySku(string $sku): ?array {
        $query = "SELECT bp.*, p.brand_id, p.model_id, p.category_id, b.name AS brand_name, m.name AS model_name
                  FROM bulk_products bp
                  LEFT JOIN products p ON bp.product_id = p.id
                  LEFT JOIN brands b ON p.brand_id = b.id
                  LEFT JOIN models m ON p.model_id = m.id
                  WHERE bp.sku = :sku LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':sku', $sku);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findPendingSync(int $limit = 100): array {
        $query = "SELECT bp.*, p.brand_id, p.model_id, p.category_id, b.name AS brand_name, m.name AS model_name
                  FROM bulk_products bp
                  LEFT JOIN products p ON bp.product_id = p.id
                  LEFT JOIN brands b ON p.brand_id = b.id
                  LEFT JOIN models m ON p.model_id = m.id
                  WHERE bp.sync_status = 'PENDING_SYNC'
                  ORDER BY bp.id ASC
                  LIMIT :limit";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function list(array $filters = [], int $limit = 100, int $offset = 0): array {
        $where = [];
        $params = [];
        $query = "SELECT bp.*, p.brand_id, p.model_id, p.category_id, b.name AS brand_name, m.name AS model_name
                  FROM bulk_products bp
                  LEFT JOIN products p ON bp.product_id = p.id
                  LEFT JOIN brands b ON p.brand_id = b.id
                  LEFT JOIN models m ON p.model_id = m.id";

        if (!empty($filters['product_id'])) {
            $where[] = "bp.product_id = :product_id";
            $params[':product_id'] = (int)$filters['product_id'];
        }
        if (!empty($filters['search'])) {
            $where[] = "(bp.name LIKE :search OR bp.sku LIKE :search_sku)";
            $params[':search'] = '%' . $filters['search'] . '%';
            $params[':search_sku'] = '%' . $filters['search'] . '%';
        }
        if (!empty($filters['sync_status'])) {
            $where[] = "bp.sync_status = :sync_status";
            $params[':sync_status'] = $filters['sync_status'];
        }
        if (isset($filters['allow_single_sale']) && $filters['allow_single_sale'] !== '') {
            $where[] = "bp.allow_single_sale = :allow_single_sale";
            $params[':allow_single_sale'] = (int)(bool)$filters['allow_single_sale'];
        }

        if (!empty($where)) {
            $query .= " WHERE " . implode(' AND ', $where);
        }
        $query .= " ORDER BY bp.name ASC LIMIT :limit OFFSET :offset";
        $params[':limit'] = $limit;
        $params[':offset'] = $offset;

        $stmt = $this->conn->prepare($query);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function createOrUpdate(BulkProduct $bulk): bool {
        if ($bulk->id) {
            $query = "UPDATE bulk_products SET
                        product_id = :product_id, category_id = :category_id, brand_id = :brand_id, 
                        name = :name, sku = :sku,
                        wholesale_selling_price = :wholesale_selling_price, purchase_price = :purchase_price,
                        sync_status = :sync_status, ItemCode = :ItemCode,
                        default_accounting_warehouse_id = :default_accounting_warehouse_id, description = :description,
                        allow_single_sale = :allow_single_sale, single_price_type = :single_price_type, single_price_value = :single_price_value
                      WHERE id = :id";
            $stmt = $this->conn->prepare($query);
            $stmt->bindParam(':id', $bulk->id, PDO::PARAM_INT);
        } else {
            $query = "INSERT INTO bulk_products (product_id, category_id, brand_id, name, sku, wholesale_selling_price, purchase_price, sync_status, ItemCode, default_accounting_warehouse_id, description, allow_single_sale, single_price_type, single_price_value)
                      VALUES (:product_id, :category_id, :brand_id, :name, :sku, :wholesale_selling_price, :purchase_price, :sync_status, :ItemCode, :default_accounting_warehouse_id, :description, :allow_single_sale, :single_price_type, :single_price_value)";
            $stmt = $this->conn->prepare($query);
        }

        $stmt->bindValue(':product_id', $bulk->product_id, $bulk->product_id === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':category_id', $bulk->category_id, $bulk->category_id === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':brand_id', $bulk->brand_id, $bulk->brand_id === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindParam(':name', $bulk->name);
        $stmt->bindParam(':sku', $bulk->sku);
        $stmt->bindValue(':wholesale_selling_price', $bulk->wholesale_selling_price, PDO::PARAM_STR);
        $stmt->bindValue(':purchase_price', $bulk->purchase_price, PDO::PARAM_STR);
        $stmt->bindParam(':sync_status', $bulk->sync_status);
        $stmt->bindValue(':ItemCode', $bulk->ItemCode, PDO::PARAM_INT);
        $stmt->bindValue(':default_accounting_warehouse_id', $bulk->default_accounting_warehouse_id, PDO::PARAM_INT);
        $stmt->bindValue(':description', $bulk->description);
        $stmt->bindValue(':allow_single_sale', $bulk->allow_single_sale ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':single_price_type', $bulk->single_price_type);
        $stmt->bindValue(':single_price_value', $bulk->single_price_value, PDO::PARAM_STR);

        return $stmt->execute();
    }

    public function updateSyncStatusAndItemCode(int $id, ?int $itemCode, string $status): bool {
        $query = "UPDATE bulk_products SET sync_status = :sync_status, ItemCode = :ItemCode WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':sync_status', $status);
        $stmt->bindValue(':ItemCode', $itemCode, PDO::PARAM_INT);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        return $stmt->execute();
    }

    public function delete(int $id): bool {
        $stmt = $this->conn->prepare("DELETE FROM bulk_products WHERE id = :id");
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        return $stmt->execute();
    }
}
?>
