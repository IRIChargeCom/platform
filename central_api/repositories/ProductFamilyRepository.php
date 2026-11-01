<?php
/**
 * ProductFamilyRepository — تعامل با جداول product_families و product_family_members
 */

class ProductFamilyRepository {
    private PDO $conn;

    public function __construct(PDO $db) {
        $this->conn = $db;
    }

    // ==================== FAMILIES ====================

    public function findById(int $id): ?array {
        $stmt = $this->conn->prepare("
            SELECT pf.*, b.name AS brand_name
            FROM product_families pf
            LEFT JOIN brands b ON pf.brand_id = b.id
            WHERE pf.id = :id LIMIT 1
        ");
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findAll(array $filters = [], int $limit = 50, int $offset = 0): array {
        $where = ["1=1"];
        $params = [];

        if (!empty($filters['brand_id'])) {
            $where[] = "pf.brand_id = :bid";
            $params[':bid'] = (int)$filters['brand_id'];
        }
        if (!empty($filters['search'])) {
            $where[] = "(pf.name LIKE :search OR b.name LIKE :search2)";
            $params[':search'] = '%' . $filters['search'] . '%';
            $params[':search2'] = '%' . $filters['search'] . '%';
        }

        $query = "
            SELECT pf.*, b.name AS brand_name,
                   (SELECT COUNT(*) FROM product_family_members WHERE family_id = pf.id) AS member_count
            FROM product_families pf
            LEFT JOIN brands b ON pf.brand_id = b.id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY pf.created_at DESC
            LIMIT :limit OFFSET :offset
        ";

        $stmt = $this->conn->prepare($query);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function countAll(array $filters = []): int {
        $where = ["1=1"];
        $params = [];
        if (!empty($filters['brand_id'])) {
            $where[] = "pf.brand_id = :bid";
            $params[':bid'] = (int)$filters['brand_id'];
        }
        $query = "SELECT COUNT(*) FROM product_families pf WHERE " . implode(' AND ', $where);
        $stmt = $this->conn->prepare($query);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        return (int)$stmt->fetchColumn();
    }

    public function create(string $name, ?int $brandId = null): int {
        $stmt = $this->conn->prepare("
            INSERT INTO product_families (name, brand_id) VALUES (:name, :brand_id)
        ");
        $stmt->execute([':name' => $name, ':brand_id' => $brandId]);
        return (int)$this->conn->lastInsertId();
    }

    public function update(int $id, string $name, ?int $brandId = null): bool {
        $stmt = $this->conn->prepare("
            UPDATE product_families SET name = :name, brand_id = :brand_id WHERE id = :id
        ");
        return $stmt->execute([':id' => $id, ':name' => $name, ':brand_id' => $brandId]);
    }

    public function delete(int $id): bool {
        $stmt = $this->conn->prepare("DELETE FROM product_families WHERE id = :id");
        return $stmt->execute([':id' => $id]);
    }

    // ==================== MEMBERS ====================

    public function getMembers(int $familyId): array {
        $stmt = $this->conn->prepare("
            SELECT pfm.*, 
                   p.brand_id, 
                   (SELECT GROUP_CONCAT(pv.sku SEPARATOR ', ') FROM product_variants pv WHERE pv.product_id = pfm.product_id) AS skus,
                   b.name AS brand_name, m.name AS model_name
            FROM product_family_members pfm
            LEFT JOIN products p ON pfm.product_id = p.id
            LEFT JOIN brands b ON p.brand_id = b.id
            LEFT JOIN models m ON p.model_id = m.id
            WHERE pfm.family_id = :fid
            ORDER BY pfm.model_label ASC
        ");
        $stmt->bindValue(':fid', $familyId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function addMember(int $familyId, ?int $productId, ?int $bulkPackId, ?string $modelLabel, ?string $sizeRange): int {
        $stmt = $this->conn->prepare("
            INSERT INTO product_family_members (family_id, product_id, bulk_pack_id, model_label, size_range)
            VALUES (:fid, :pid, :bpid, :label, :sizes)
        ");
        $stmt->execute([
            ':fid' => $familyId,
            ':pid' => $productId,
            ':bpid' => $bulkPackId,
            ':label' => $modelLabel,
            ':sizes' => $sizeRange,
        ]);
        return (int)$this->conn->lastInsertId();
    }

    public function removeMember(int $memberId): bool {
        $stmt = $this->conn->prepare("DELETE FROM product_family_members WHERE id = :id");
        return $stmt->execute([':id' => $memberId]);
    }
}
?>
