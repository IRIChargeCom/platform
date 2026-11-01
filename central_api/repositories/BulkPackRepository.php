<?php
/**
 * BulkPackRepository — تعامل با جداول bulk_packs و bulk_pack_items
 * 
 * مسئول عملیات CRUD برای بسته‌های عمده (LPN) و آیتم‌های داخل هر بسته.
 */

class BulkPackRepository {
    private PDO $conn;

    public function __construct(PDO $db) {
        $this->conn = $db;
    }

    // ==================== BULK PACKS ====================

    /**
     * یافتن بسته با شناسه
     */
    public function findById(int $id): ?array {
        $stmt = $this->conn->prepare("
            SELECT bp.*, 
                   COALESCE(p.brand_id, bp2.brand_id) AS brand_id, 
                   COALESCE(b.name, b2.name) AS brand_name, 
                   m.name AS model_name, 
                   w.name AS warehouse_name,
                   COALESCE(bp2.name, CONCAT(b.name, ' ', m.name)) AS product_name
            FROM bulk_packs bp
            LEFT JOIN products p ON bp.product_id = p.id
            LEFT JOIN bulk_products bp2 ON bp.bulk_product_id = bp2.id
            LEFT JOIN brands b ON p.brand_id = b.id
            LEFT JOIN brands b2 ON bp2.brand_id = b2.id
            LEFT JOIN models m ON p.model_id = m.id
            LEFT JOIN warehouses w ON bp.warehouse_id = w.id
            WHERE bp.id = :id AND bp.deleted_at IS NULL
            LIMIT 1
        ");
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * یافتن بسته با بارکد/LPN
     */
    public function findByPackUid(string $packUid): ?array {
        $stmt = $this->conn->prepare("
            SELECT bp.*, 
                   COALESCE(p.brand_id, bp2.brand_id) AS brand_id, 
                   COALESCE(b.name, b2.name) AS brand_name, 
                   m.name AS model_name, 
                   w.name AS warehouse_name,
                   COALESCE(bp2.name, CONCAT(b.name, ' ', m.name)) AS product_name
            FROM bulk_packs bp
            LEFT JOIN products p ON bp.product_id = p.id
            LEFT JOIN bulk_products bp2 ON bp.bulk_product_id = bp2.id
            LEFT JOIN brands b ON p.brand_id = b.id
            LEFT JOIN brands b2 ON bp2.brand_id = b2.id
            LEFT JOIN models m ON p.model_id = m.id
            LEFT JOIN warehouses w ON bp.warehouse_id = w.id
            WHERE bp.pack_uid = :uid AND bp.deleted_at IS NULL
            LIMIT 1
        ");
        $stmt->bindParam(':uid', $packUid);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * لیست بسته‌ها با فیلتر
     */
    public function findAll(array $filters = [], int $limit = 50, int $offset = 0): array {
        $where = ["bp.deleted_at IS NULL"];
        $params = [];

        if (!empty($filters['warehouse_id'])) {
            $where[] = "bp.warehouse_id = :wid";
            $params[':wid'] = (int)$filters['warehouse_id'];
        }
        if (!empty($filters['product_id'])) {
            $where[] = "bp.product_id = :pid";
            $params[':pid'] = (int)$filters['product_id'];
        }
        if (!empty($filters['status'])) {
            $where[] = "bp.status = :status";
            $params[':status'] = $filters['status'];
        }
        if (!empty($filters['search'])) {
            $where[] = "(bp.pack_uid LIKE :search OR b.name LIKE :search2 OR m.name LIKE :search3)";
            $params[':search'] = '%' . $filters['search'] . '%';
            $params[':search2'] = '%' . $filters['search'] . '%';
            $params[':search3'] = '%' . $filters['search'] . '%';
        }

        $query = "
            SELECT bp.*, 
                   COALESCE(p.brand_id, bp2.brand_id) AS brand_id, 
                   COALESCE(b.name, b2.name) AS brand_name, 
                   m.name AS model_name, 
                   w.name AS warehouse_name,
                   COALESCE(bp2.name, CONCAT(b.name, ' ', m.name)) AS product_name
            FROM bulk_packs bp
            LEFT JOIN products p ON bp.product_id = p.id
            LEFT JOIN bulk_products bp2 ON bp.bulk_product_id = bp2.id
            LEFT JOIN brands b ON p.brand_id = b.id
            LEFT JOIN brands b2 ON bp2.brand_id = b2.id
            LEFT JOIN models m ON p.model_id = m.id
            LEFT JOIN warehouses w ON bp.warehouse_id = w.id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY bp.created_at DESC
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

    /**
     * تعداد کل بسته‌ها (برای pagination)
     */
    public function countAll(array $filters = []): int {
        $where = ["bp.deleted_at IS NULL"];
        $params = [];

        if (!empty($filters['warehouse_id'])) {
            $where[] = "bp.warehouse_id = :wid";
            $params[':wid'] = (int)$filters['warehouse_id'];
        }
        if (!empty($filters['status'])) {
            $where[] = "bp.status = :status";
            $params[':status'] = $filters['status'];
        }

        $query = "SELECT COUNT(*) FROM bulk_packs bp WHERE " . implode(' AND ', $where);
        $stmt = $this->conn->prepare($query);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        return (int)$stmt->fetchColumn();
    }

    /**
     * ایجاد بسته جدید
     */
    public function create(array $data): int {
        $stmt = $this->conn->prepare("
            INSERT INTO bulk_packs 
                (pack_uid, product_id, bulk_product_id, warehouse_id, initial_quantity, current_quantity, 
                 available_colors, available_sizes, is_retail_allowed, is_hybrid,
                 currency_code, pricing_profile_id, foreign_base_price, calculated_toman_price,
                 woo_variation_id, status, parent_pack_id, shipping_cost_unit)
            VALUES 
                (:pack_uid, :product_id, :bulk_product_id, :warehouse_id, :initial_quantity, :current_quantity,
                 :available_colors, :available_sizes, :is_retail_allowed, :is_hybrid,
                 :currency_code, :pricing_profile_id, :foreign_base_price, :calculated_toman_price,
                 :woo_variation_id, :status, :parent_pack_id, :shipping_cost_unit)
        ");

        $stmt->execute([
            ':pack_uid'              => $data['pack_uid'],
            ':product_id'            => $data['product_id'] ?? null,
            ':bulk_product_id'       => $data['bulk_product_id'] ?? null,
            ':warehouse_id'          => $data['warehouse_id'],
            ':initial_quantity'      => $data['initial_quantity'],
            ':current_quantity'      => $data['current_quantity'] ?? $data['initial_quantity'],
            ':available_colors'      => $data['available_colors'] ?? null,
            ':available_sizes'       => $data['available_sizes'] ?? null,
            ':is_retail_allowed'     => $data['is_retail_allowed'] ?? 0,
            ':is_hybrid'             => $data['is_hybrid'] ?? 0,
            ':currency_code'         => $data['currency_code'] ?? 'USD',
            ':pricing_profile_id'    => $data['pricing_profile_id'] ?? null,
            ':foreign_base_price'    => $data['foreign_base_price'] ?? 0,
            ':calculated_toman_price'=> $data['calculated_toman_price'] ?? 0,
            ':woo_variation_id'      => $data['woo_variation_id'] ?? null,
            ':status'                => $data['status'] ?? 'active',
            ':parent_pack_id'        => $data['parent_pack_id'] ?? null,
            ':shipping_cost_unit'    => $data['shipping_cost_unit'] ?? 0,
        ]);

        return (int)$this->conn->lastInsertId();
    }

    /**
     * آپدیت بسته
     */
    public function update(int $id, array $data): bool {
        $sets = [];
        $params = [':id' => $id];

        $allowedFields = [
            'warehouse_id', 'current_quantity', 'available_colors', 'available_sizes',
            'is_retail_allowed', 'is_hybrid', 'currency_code', 'pricing_profile_id', 
            'foreign_base_price', 'calculated_toman_price', 'woo_variation_id', 'status',
            'parent_pack_id', 'initial_quantity', 'bulk_product_id', 'shipping_cost_unit'
        ];

        foreach ($allowedFields as $field) {
            if (array_key_exists($field, $data)) {
                $sets[] = "{$field} = :{$field}";
                $params[":{$field}"] = $data[$field];
            }
        }

        if (empty($sets)) return false;

        $query = "UPDATE bulk_packs SET " . implode(', ', $sets) . " WHERE id = :id AND deleted_at IS NULL";
        $stmt = $this->conn->prepare($query);
        return $stmt->execute($params);
    }

    /**
     * کسر موجودی بسته (Optimistic Locking)
     */
    public function decrementQuantity(int $id, int $qty, int $expectedVersion): bool {
        $stmt = $this->conn->prepare("
            UPDATE bulk_packs 
            SET current_quantity = current_quantity - :qty,
                version = version + 1
            WHERE id = :id 
              AND current_quantity >= :qty2 
              AND version = :version
              AND deleted_at IS NULL
        ");
        $stmt->bindValue(':qty', $qty, PDO::PARAM_INT);
        $stmt->bindValue(':qty2', $qty, PDO::PARAM_INT);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':version', $expectedVersion, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount() > 0;
    }

    /**
     * حذف نرم (Soft Delete)
     */
    public function softDelete(int $id): bool {
        $stmt = $this->conn->prepare("
            UPDATE bulk_packs SET deleted_at = NOW(), status = 'waste' WHERE id = :id
        ");
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        return $stmt->execute();
    }

    // ==================== BULK PACK ITEMS ====================

    /**
     * آیتم‌های داخل یک بسته
     */
    public function getPackItems(int $packId): array {
        $stmt = $this->conn->prepare("
            SELECT bpi.*, pv.full_name 
            FROM bulk_pack_items bpi
            LEFT JOIN product_variants pv ON bpi.sku = pv.sku
            WHERE bpi.pack_id = :pid
            ORDER BY bpi.size ASC, bpi.color ASC
        ");
        $stmt->bindValue(':pid', $packId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * اضافه کردن آیتم به بسته
     */
    public function addPackItem(int $packId, string $sku, ?string $size, ?string $color, int $quantity = 1): int {
        $stmt = $this->conn->prepare("
            INSERT INTO bulk_pack_items (pack_id, sku, size, color, quantity)
            VALUES (:pack_id, :sku, :size, :color, :quantity)
        ");
        $stmt->execute([
            ':pack_id'  => $packId,
            ':sku'      => $sku,
            ':size'     => $size,
            ':color'    => $color,
            ':quantity' => $quantity,
        ]);
        return (int)$this->conn->lastInsertId();
    }

    /**
     * اضافه کردن چند آیتم دفعه‌ای
     */
    public function addPackItemsBatch(int $packId, array $items): void {
        $stmt = $this->conn->prepare("
            INSERT INTO bulk_pack_items (pack_id, sku, size, color, quantity)
            VALUES (:pack_id, :sku, :size, :color, :quantity)
        ");

        foreach ($items as $item) {
            $stmt->execute([
                ':pack_id'  => $packId,
                ':sku'      => $item['sku'],
                ':size'     => $item['size'] ?? null,
                ':color'    => $item['color'] ?? null,
                ':quantity' => $item['quantity'] ?? 1,
            ]);
        }
    }

    /**
     * حذف تمام آیتم‌های بسته
     */
    public function clearPackItems(int $packId): bool {
        $stmt = $this->conn->prepare("DELETE FROM bulk_pack_items WHERE pack_id = :pid");
        $stmt->bindValue(':pid', $packId, PDO::PARAM_INT);
        return $stmt->execute();
    }

    /**
     * کسر تعداد از یک آیتم خاص بسته (فروش تکی سریع)
     * @return bool true اگر موفق بود
     */
    public function deductPackItemQuantity(int $packId, string $size, string $color, int $qty = 1): bool {
        $stmt = $this->conn->prepare("
            UPDATE bulk_pack_items 
            SET quantity = quantity - :qty
            WHERE pack_id = :pid AND size = :size AND color = :color AND quantity >= :qty2
        ");
        $stmt->execute([
            ':qty'  => $qty,
            ':pid'  => $packId,
            ':size' => $size,
            ':color'=> $color,
            ':qty2' => $qty,
        ]);
        return $stmt->rowCount() > 0;
    }

    /**
     * یافتن بسته‌های فرزند یک بسته والد
     */
    public function getChildPacks(int $parentPackId): array {
        $stmt = $this->conn->prepare("
            SELECT bp.*, w.name AS warehouse_name
            FROM bulk_packs bp
            LEFT JOIN warehouses w ON bp.warehouse_id = w.id
            WHERE bp.parent_pack_id = :pid AND bp.deleted_at IS NULL
            ORDER BY bp.created_at ASC
        ");
        $stmt->bindValue(':pid', $parentPackId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * آمار خلاصه انبار
     */
    public function getWarehouseStats(int $warehouseId): array {
        $stmt = $this->conn->prepare("
            SELECT 
                COUNT(*) as total_packs,
                SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active_packs,
                SUM(CASE WHEN status = 'sold' THEN 1 ELSE 0 END) as sold_packs,
                SUM(CASE WHEN status = 'split' THEN 1 ELSE 0 END) as split_packs,
                SUM(CASE WHEN status = 'active' THEN current_quantity ELSE 0 END) as total_active_units
            FROM bulk_packs
            WHERE warehouse_id = :wid AND deleted_at IS NULL
        ");
        $stmt->bindValue(':wid', $warehouseId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * بازیابی تاریخچه تغییرات یک بسته از inventory_movements_log
     */
    public function getPackAuditMovements(int $packId, int $limit = 50): array {
        $stmt = $this->conn->prepare("
            SELECT iml.*, 
                   DATE_FORMAT(iml.created_at, '%Y-%m-%d %H:%i') AS formatted_date
            FROM inventory_movements_log iml
            WHERE iml.pack_id = :pid
            ORDER BY iml.created_at DESC
            LIMIT :lim
        ");
        $stmt->bindValue(':pid', $packId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * گزارش موجودی بسته‌ای vs تکی — مقایسه موجودی در بسته‌ها و خرده
     * 
     * @param int|null $warehouseId  فیلتر انبار (null = همه)
     * @return array
     */
    public function getInventoryReport(?int $warehouseId = null): array {
        $where = $warehouseId ? "AND bp.warehouse_id = :wid" : "";

        // موجودی در بسته‌ها (فعال)
        $sql = "
            SELECT 
                bp.product_id,
                b.name AS brand_name,
                mo.name AS model_name,
                w.title AS warehouse_name,
                COUNT(bp.id) AS total_packs,
                SUM(CASE WHEN bp.status = 'active' THEN 1 ELSE 0 END) AS active_packs,
                SUM(CASE WHEN bp.status = 'split' THEN 1 ELSE 0 END) AS split_packs,
                SUM(CASE WHEN bp.status = 'sold' THEN 1 ELSE 0 END) AS sold_packs,
                SUM(CASE WHEN bp.status = 'active' THEN bp.current_quantity ELSE 0 END) AS pack_stock,
                SUM(bp.initial_quantity) AS total_initial
            FROM bulk_packs bp
            LEFT JOIN products p ON bp.product_id = p.id
            LEFT JOIN brands b ON p.brand_id = b.id
            LEFT JOIN models mo ON p.model_id = mo.id
            LEFT JOIN warehouses w ON bp.warehouse_id = w.id
            WHERE bp.deleted_at IS NULL {$where}
            GROUP BY bp.product_id, bp.warehouse_id
            ORDER BY b.name, mo.name
        ";
        $stmt = $this->conn->prepare($sql);
        if ($warehouseId) {
            $stmt->bindValue(':wid', $warehouseId, PDO::PARAM_INT);
        }
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
?>
