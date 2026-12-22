<?php
/**
 * ProductVariantRepository
 * 
 * این کلاس مسئول تمام تعاملات مستقیم با دیتابیس برای جدول `product_variants` است.
 */
require_once __DIR__ . '/../models/ProductVariant.php'; 

class ProductVariantRepository {
    private PDO $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    /**
     * وضعیت همگام‌سازی یک یا چند محصول را به‌روزرسانی می‌کند.
     */
    public function updateSyncStatus(array $skus, string $newStatus): bool {
        if (empty($skus)) return true;
        $placeholders = implode(',', array_fill(0, count($skus), '?'));
        $query = "UPDATE product_variants SET sync_status = ? WHERE sku IN ($placeholders)";
        $stmt = $this->conn->prepare($query);
        $params = [$newStatus];
        foreach ($skus as $sku) {
            $params[] = $sku;
        }
        return $stmt->execute($params);
    }

    /**
     * پیدا کردن محصولات در انتظار همگام‌سازی
     */
    public function findPendingSyncProducts(int $limit = 100): array {
        $query = "SELECT 
                        pv.sku, pv.ItemCode, pv.full_name, pv.accounting_name, pv.size, 
                        pv.sales_type, pv.pack_size, pv.sync_status, pv.default_accounting_warehouse_id,
                        pv.purchase_price, pv.base_selling_price, pv.wholesale_selling_price,
                        p.id as product_id, 
                        b.id as brand_id, b.name as brand_name, 
                        m.id as model_id, m.name as model_name, 
                        c.id as color_id, c.name as color_name
                     FROM 
                        product_variants pv
                     JOIN products p ON pv.product_id = p.id
                     JOIN brands b ON p.brand_id = b.id
                     JOIN models m ON p.model_id = m.id
                     LEFT JOIN colors c ON pv.color_id = c.id
                     WHERE pv.sync_status = 'PENDING_SYNC'
                     LIMIT :limit";
        
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * ایجاد یا آپدیت محصول
     */
    public function createOrUpdate(ProductVariant $variant): bool {
        $query = "INSERT INTO product_variants 
                    (sku, ItemCode, product_id, color_id, size, full_name, accounting_name, purchase_price, base_selling_price, wholesale_selling_price, sales_type, gender, age_group, pack_size, sync_status, default_accounting_warehouse_id)
                  VALUES 
                    (:sku, :ItemCode, :product_id, :color_id, :size, :full_name, :accounting_name, :purchase_price, :base_selling_price, :wholesale_selling_price, :sales_type, :gender, :age_group, :pack_size, :sync_status, :default_accounting_warehouse_id)
                  ON DUPLICATE KEY UPDATE
                    ItemCode = VALUES(ItemCode),
                    product_id = VALUES(product_id),
                    color_id = VALUES(color_id),
                    size = VALUES(size),
                    full_name = VALUES(full_name),
                    accounting_name = COALESCE(VALUES(accounting_name), accounting_name),
                    purchase_price = VALUES(purchase_price),
                    base_selling_price = VALUES(base_selling_price),
                    wholesale_selling_price = VALUES(wholesale_selling_price),
                    sales_type = VALUES(sales_type),
                    gender = VALUES(gender),
                    age_group = VALUES(age_group),
                    pack_size = VALUES(pack_size),
                    sync_status = VALUES(sync_status),
                    default_accounting_warehouse_id = VALUES(default_accounting_warehouse_id)";

        $stmt = $this->conn->prepare($query);
        $accountingName = ($variant->accounting_name !== null && trim($variant->accounting_name) !== '')
            ? trim($variant->accounting_name)
            : null;
        $stmt->bindParam(':sku', $variant->sku);
        $stmt->bindParam(':ItemCode', $variant->ItemCode, PDO::PARAM_INT);
        $stmt->bindParam(':product_id', $variant->product_id, PDO::PARAM_INT);
        $stmt->bindParam(':color_id', $variant->color_id, PDO::PARAM_INT);
        $stmt->bindParam(':size', $variant->size);
        $stmt->bindParam(':full_name', $variant->full_name);
        $stmt->bindValue(':accounting_name', $accountingName, $accountingName !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $stmt->bindParam(':purchase_price', $variant->purchase_price);
        $stmt->bindParam(':base_selling_price', $variant->base_selling_price);
        $stmt->bindParam(':wholesale_selling_price', $variant->wholesale_selling_price);
        $stmt->bindParam(':sales_type', $variant->sales_type);
        $stmt->bindParam(':gender', $variant->gender);
        $stmt->bindParam(':age_group', $variant->age_group);
        $stmt->bindParam(':pack_size', $variant->pack_size, PDO::PARAM_INT);
        $stmt->bindParam(':sync_status', $variant->sync_status);
        $stmt->bindParam(':default_accounting_warehouse_id', $variant->default_accounting_warehouse_id, PDO::PARAM_INT);

        return $stmt->execute();
    }

    public function findBySku(string $sku): array|false {
        $query = "SELECT 
                        pv.sku, pv.ItemCode, pv.full_name, pv.accounting_name, pv.size, 
                        pv.sales_type, pv.pack_size, pv.sync_status, pv.default_accounting_warehouse_id,
                        pv.purchase_price, pv.base_selling_price, pv.wholesale_selling_price,
                        pv.woocommerce_product_id,
                        pv.gender, pv.age_group,
                        p.id as product_id, 
                        p.description,
                        p.custom_specs,
                        b.id as brand_id, b.name as brand_name, 
                        m.id as model_id, m.name as model_name, 
                        c.id as color_id, c.name as color_name,
                        p.category_id as category_id,
                        cat.name as category_name
                     FROM 
                        product_variants pv
                     JOIN products p ON pv.product_id = p.id
                     JOIN brands b ON p.brand_id = b.id
                     JOIN models m ON p.model_id = m.id
                     LEFT JOIN categories cat ON p.category_id = cat.id
                     LEFT JOIN colors c ON pv.color_id = c.id
                     WHERE pv.sku = :sku
                     LIMIT 1";
        
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':sku', $sku);
        $stmt->execute();
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * Update only Variant-level fields from the Product Editor.
     * Identity fields (sku, product_id, color_id, size, full_name) are intentionally immutable here.
     */
    public function updateForEditor(string $sku, array $fields): bool {
        $extraSet = '';
        if (array_key_exists('full_name', $fields)) {
            $extraSet .= ",\n                    full_name = :full_name";
        }
        if (array_key_exists('accounting_name', $fields)) {
            $extraSet .= ",\n                    accounting_name = :accounting_name";
        }

        $query = "UPDATE product_variants SET
                    ItemCode = :ItemCode,
                    purchase_price = :purchase_price,
                    base_selling_price = :base_selling_price,
                    wholesale_selling_price = :wholesale_selling_price,
                    sales_type = :sales_type,
                    gender = :gender,
                    age_group = :age_group,
                    pack_size = :pack_size,
                    default_accounting_warehouse_id = :default_accounting_warehouse_id,
                    secondary_accounting_warehouse_id = :secondary_accounting_warehouse_id,
                    sync_status = :sync_status{$extraSet}
                  WHERE sku = :sku";

        $stmt = $this->conn->prepare($query);
        $stmt->bindValue(':ItemCode', $fields['ItemCode'], $fields['ItemCode'] !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $stmt->bindValue(':purchase_price', $fields['purchase_price']);
        $stmt->bindValue(':base_selling_price', $fields['base_selling_price']);
        $stmt->bindValue(':wholesale_selling_price', $fields['wholesale_selling_price']);
        $stmt->bindValue(':sales_type', $fields['sales_type']);
        $stmt->bindValue(':gender', $fields['gender']);
        $stmt->bindValue(':age_group', $fields['age_group']);
        $stmt->bindValue(':pack_size', $fields['pack_size'], PDO::PARAM_INT);
        $stmt->bindValue(':default_accounting_warehouse_id', $fields['default_accounting_warehouse_id'], $fields['default_accounting_warehouse_id'] !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $stmt->bindValue(':secondary_accounting_warehouse_id', $fields['secondary_accounting_warehouse_id'], $fields['secondary_accounting_warehouse_id'] !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $stmt->bindValue(':sync_status', $fields['sync_status']);
        if (array_key_exists('full_name', $fields)) {
            $stmt->bindValue(':full_name', $fields['full_name']);
        }
        if (array_key_exists('accounting_name', $fields)) {
            $accName = $fields['accounting_name'];
            $stmt->bindValue(':accounting_name', $accName, $accName !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
        }
        $stmt->bindValue(':sku', $sku);

        return $stmt->execute();
    }

    /**
     * تبدیل خودکار ارقام فارسی و عربی (۰-۹ / ٠-٩) به ارقام انگلیسی (0-9)
     */
    public static function normalizeDigits(string $text): string {
        $persian = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
        $arabic  = ['٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
        $latin   = ['0','1','2','3','4','5','6','7','8','9'];
        return str_replace(array_merge($persian, $arabic), array_merge($latin, $latin), $text);
    }

    /**
     * تولید حالات مختلف نوشتاری یک کلمه (ک/ك، ی/ي و ارقام لاتین/فارسی) برای جستجوی منعطف
     */
    public static function expandWordVariants(string $word): array {
        $kp = 'ک'; $ka = 'ك';
        $yp = 'ی'; $ya = 'ي';

        $normalized = self::normalizeDigits(trim($word));
        $base = str_replace([$ka, $ya], [$kp, $yp], $normalized);

        $combos = [
            $base,
            str_replace([$kp, $yp], [$ka, $ya], $base),
            str_replace($yp, $ya, $base),
            str_replace($kp, $ka, $base),
        ];

        $latinDigits = ['0','1','2','3','4','5','6','7','8','9'];
        $persianDigits = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
        if (preg_match('/[0-9]/', $base)) {
            $withFa = [];
            foreach ($combos as $c) {
                $withFa[] = str_replace($latinDigits, $persianDigits, $c);
            }
            $combos = array_merge($combos, $withFa);
        }

        return array_values(array_unique(array_filter($combos, static fn($v) => $v !== '')));
    }

    /**
     * ساخت شرط SQL جستجوی چندکلمه‌ای (AND بین کلمات + نرمال‌سازی ک/ی و ارقام)
     */
    public static function buildMultiWordSearchSql(
        string $rawSearch,
        array &$params,
        array $textColumns = ['pv.full_name'],
        string $skuColumn = 'pv.sku',
        ?string $itemCodeColumn = null,
        string $paramPrefix = 'w'
    ): string {
        $normalized = self::normalizeDigits(trim($rawSearch));
        if ($normalized === '') {
            return '1=1';
        }

        $searchWords = preg_split('/\s+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $nameClauses = [];

        foreach ($searchWords as $index => $word) {
            $combos = self::expandWordVariants($word);
            if (empty($combos)) {
                continue;
            }
            $wordClauses = [];
            foreach ($combos as $cid => $combo) {
                $pKey = ":{$paramPrefix}{$index}_{$cid}";
                $params[$pKey] = '%' . $combo . '%';
                foreach ($textColumns as $col) {
                    $wordClauses[] = "{$col} LIKE {$pKey}";
                }
            }
            if (!empty($wordClauses)) {
                $nameClauses[] = '(' . implode(' OR ', $wordClauses) . ')';
            }
        }

        $skuParam = ":{$paramPrefix}_sku";
        $params[$skuParam] = '%' . $normalized . '%';
        $directClauses = ["{$skuColumn} LIKE {$skuParam}"];

        if ($itemCodeColumn !== null && $itemCodeColumn !== '' && ctype_digit($normalized)) {
            $icParam = ":{$paramPrefix}_itemcode";
            $params[$icParam] = $normalized;
            $directClauses[] = "CAST({$itemCodeColumn} AS CHAR) = {$icParam}";
        }

        $directSql = implode(' OR ', $directClauses);
        if (!empty($nameClauses)) {
            return "({$directSql} OR (" . implode(' AND ', $nameClauses) . "))";
        }
        return "({$directSql})";
    }

    public function search(array $filters, int $limit = 100, int $offset = 0, array $allowed_category_ids = []): array {
        $baseQuery = "SELECT 
                        pv.sku, pv.ItemCode, pv.full_name, pv.accounting_name, pv.size, 
                        pv.sales_type, pv.pack_size, 
                        pv.purchase_price, pv.base_selling_price, pv.wholesale_selling_price,
                        pv.default_accounting_warehouse_id,
                        pv.secondary_accounting_warehouse_id,
                        pv.gender,
                        pv.age_group,
                        pv.updated_at,
                        p.id as product_id, 
                        p.category_id,
                        p.description,
                        b.id as brand_id, b.name as brand_name, 
                        m.id as model_id, m.name as model_name, 
                        c.id as color_id, c.name as color_name,
                        p.custom_specs,
                        CONCAT('[', GROUP_CONCAT(DISTINCT JSON_OBJECT('warehouse_id', i.warehouse_id, 'warehouse_name', w.name, 'quantity', i.quantity)), ']') as inventory
                     FROM 
                        product_variants pv
                     JOIN products p ON pv.product_id = p.id
                     JOIN brands b ON p.brand_id = b.id
                     JOIN models m ON p.model_id = m.id
                     LEFT JOIN colors c ON pv.color_id = c.id
                     LEFT JOIN inventory i ON pv.sku = i.sku AND EXISTS (SELECT 1 FROM warehouses ws WHERE ws.id = i.warehouse_id AND ws.is_sellable = 1 AND ws.is_staging = 0)
                     LEFT JOIN warehouses w ON i.warehouse_id = w.id";

        $whereClauses = [];
        $params = [];

        // Filter by Allowed Categories (RBAC)
        if (!empty($allowed_category_ids)) {
            $placeholders = [];
            foreach ($allowed_category_ids as $k => $id) {
                $key = ":allowed_cat_$k";
                $placeholders[] = $key;
                $params[$key] = (int)$id;
            }
            $whereClauses[] = "p.category_id IN (" . implode(',', $placeholders) . ")";
        }

        if (!empty($filters['sku'])) {
            $whereClauses[] = "pv.sku = :sku";
            $params[':sku'] = $filters['sku'];
        }

        if (!empty($filters['skus'])) {
            $rawSkus = is_array($filters['skus']) ? $filters['skus'] : explode(',', (string)$filters['skus']);
            $cleanSkus = array_values(array_unique(array_filter(array_map('trim', $rawSkus), fn($s) => $s !== '')));
            if (!empty($cleanSkus)) {
                $skuPlaceholders = [];
                foreach ($cleanSkus as $k => $sVal) {
                    $pKey = ":batch_sku_$k";
                    $skuPlaceholders[] = $pKey;
                    $params[$pKey] = $sVal;
                }
                $whereClauses[] = "pv.sku IN (" . implode(',', $skuPlaceholders) . ")";
            }
        }
        
        if (!empty($filters['search'])) {
            $whereClauses[] = self::buildMultiWordSearchSql(
                (string)$filters['search'],
                $params,
                ['pv.full_name'],
                'pv.sku',
                null,
                'w'
            );
        }
        
        if (!empty($filters['brand_id'])) {
            $whereClauses[] = "p.brand_id = :brand_id";
            $params[':brand_id'] = (int)$filters['brand_id'];
        }
        if (!empty($filters['sales_type'])) {
            $whereClauses[] = "pv.sales_type = :sales_type";
            $params[':sales_type'] = $filters['sales_type'];
        }
        if (!empty($filters['category_ids']) && is_array($filters['category_ids'])) {
            $catIds = array_values(array_unique(array_filter(array_map('intval', $filters['category_ids']), fn($id) => $id > 0)));
            if (!empty($catIds)) {
                $catPlaceholders = [];
                foreach ($catIds as $idx => $cid) {
                    $pKey = ":cat_$idx";
                    $catPlaceholders[] = $pKey;
                    $params[$pKey] = $cid;
                }
                $whereClauses[] = "p.category_id IN (" . implode(',', $catPlaceholders) . ")";
            }
        } elseif (!empty($filters['category_id'])) {
            $whereClauses[] = "p.category_id = :category_id";
            $params[':category_id'] = (int)$filters['category_id'];
        }
        if (!empty($filters['model_id'])) {
            $whereClauses[] = "p.model_id = :model_id";
            $params[':model_id'] = (int)$filters['model_id'];
        }
        if (!empty($filters['product_id'])) {
            $whereClauses[] = "pv.product_id = :product_id";
            $params[':product_id'] = (int)$filters['product_id'];
        }
        // Return only variants with positive stock in at least one warehouse when requested.
        // This is applied in SQL before LIMIT so available products are not hidden by earlier out-of-stock matches.
        if (!empty($filters['in_stock_only'])) {
            $whereClauses[] = "EXISTS (
                SELECT 1
                FROM inventory stock_filter
                INNER JOIN warehouses wf ON wf.id = stock_filter.warehouse_id AND wf.is_sellable = 1 AND wf.is_staging = 0
                WHERE stock_filter.sku = pv.sku
                  AND stock_filter.quantity > 0
            )";
        }

        if (!empty($filters['negative_stock'])) {
            $whereClauses[] = "pv.sku IN (SELECT sku FROM inventory WHERE quantity < 0)";
        }
        if (!empty($filters['updated_since'])) {
            $whereClauses[] = "pv.updated_at >= :updated_since";
            $params[':updated_since'] = $filters['updated_since'];
        }

        if (!empty($whereClauses)) {
            $baseQuery .= " WHERE " . implode(" AND ", $whereClauses);
        }

        $baseQuery .= " GROUP BY pv.sku, pv.ItemCode, pv.full_name, pv.accounting_name, pv.size, pv.sales_type, pv.pack_size, pv.purchase_price, pv.base_selling_price, pv.wholesale_selling_price, pv.default_accounting_warehouse_id, pv.secondary_accounting_warehouse_id, pv.gender, pv.age_group, pv.updated_at, p.id, p.category_id, p.description, p.custom_specs, b.id, m.id, c.id, b.name, m.name, c.name ORDER BY pv.full_name ASC LIMIT :limit OFFSET :offset";

        $stmt = $this->conn->prepare($baseQuery);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);

        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function updateSyncStatusAndItemCode(string $sku, int $itemCode, string $newStatus): bool {
        $query = "UPDATE product_variants SET sync_status = :sync_status, ItemCode = :item_code WHERE sku = :sku";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':sync_status', $newStatus);
        $stmt->bindParam(':item_code', $itemCode, PDO::PARAM_INT);
        $stmt->bindParam(':sku', $sku);
        return $stmt->execute();
    }

    public function updateWooCommerceProductId(string $sku, int $wooProductId): bool {
        $query = "UPDATE product_variants SET woocommerce_product_id = :woo_product_id WHERE sku = :sku";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':woo_product_id', $wooProductId, PDO::PARAM_INT);
        $stmt->bindParam(':sku', $sku);
        return $stmt->execute();
    }

    // --- ADDED MISSING METHOD ---
    public function updateWooCommerceVariationId(string $sku, int $variationId): bool {
        return $this->updateWooCommerceProductId($sku, $variationId);
    }

    public function findByProductId(int $productId): array {
        $query = "SELECT 
                        pv.sku, pv.ItemCode, pv.full_name, pv.accounting_name, pv.size, 
                        pv.sales_type, pv.pack_size, pv.sync_status, pv.default_accounting_warehouse_id,
                        pv.purchase_price, pv.base_selling_price, pv.wholesale_selling_price,
                        pv.woocommerce_product_id,
                        pv.gender, pv.age_group,
                        p.id as product_id, 
                        p.description,
                        p.custom_specs,
                        b.id as brand_id, b.name as brand_name, 
                        m.id as model_id, m.name as model_name, 
                        c.id as color_id, c.name as color_name,
                        p.category_id as category_id,
                        cat.name as category_name
                     FROM 
                        product_variants pv
                     JOIN products p ON pv.product_id = p.id
                     JOIN brands b ON p.brand_id = b.id
                     JOIN models m ON p.model_id = m.id
                     LEFT JOIN categories cat ON p.category_id = cat.id
                     LEFT JOIN colors c ON pv.color_id = c.id
                     WHERE pv.product_id = :product_id";
        
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':product_id', $productId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function deleteBySku(string $sku): bool {
        $query = "DELETE FROM product_variants WHERE sku = :sku";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':sku', $sku);
        return $stmt->execute();
    }
}
?>