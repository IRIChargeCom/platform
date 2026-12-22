<?php
// repositories/ProductRepository.php

class ProductRepository {
    private PDO $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    public function findFeatureById(string $table, int $id): ?array {
        $query = "SELECT * FROM " . htmlspecialchars($table) . " WHERE id = :id LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ?: null;
    }
    
    // --- متد جدید: پیدا کردن یک محصول بر اساس SKU ---
    public function findVariantBySku(string $sku): ?array {
        $query = "SELECT sku FROM product_variants WHERE sku = :sku LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':sku', $sku);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ?: null;
    }

    public function createProduct(Product $product): ?int {
        $query = "INSERT INTO products (brand_id, model_id, category_id, product_type) VALUES (:brand_id, :model_id, :category_id, :product_type)";
        $stmt = $this->conn->prepare($query);

        $stmt->bindParam(':brand_id', $product->brand_id);
        $stmt->bindParam(':model_id', $product->model_id);
        $stmt->bindParam(':category_id', $product->category_id);
        $stmt->bindParam(':product_type', $product->product_type);

        if ($stmt->execute()) {
            return (int)$this->conn->lastInsertId();
        }
        return null;
    }

    public function createProductVariant(ProductVariant $variant): bool {
        $query = "INSERT INTO product_variants (sku, product_id, color_id, size, full_name, purchase_price) VALUES (:sku, :product_id, :color_id, :size, :full_name, :purchase_price)";
        $stmt = $this->conn->prepare($query);

        $stmt->bindParam(':sku', $variant->sku);
        $stmt->bindParam(':product_id', $variant->product_id);
        $stmt->bindParam(':color_id', $variant->color_id);
        $stmt->bindParam(':size', $variant->size);
        $stmt->bindParam(':full_name', $variant->full_name);
        $stmt->bindParam(':purchase_price', $variant->purchase_price);

        return $stmt->execute();
    }

    /**
     * Finds or creates a parent product based on the new grouping key (brand, model, sales_type).
     * It can also "promote" a product group to variable.
     * @param int $brand_id
     * @param int $model_id
     * @param int $category_id
     * @param string $sales_type
     * @param bool $is_variable
     * @param string|null $description
     * @return int The ID of the found or created product.
     */
    public function findOrCreate(int $brand_id, int $model_id, int $category_id, string $sales_type, bool $is_variable, ?string $description = null, ?string $customSpecs = null): int {
        // --- DEBUG LOGGING ---
        $logDir = __DIR__ . '/../../logs';
        if (!is_dir($logDir)) mkdir($logDir, 0755, true);
        $logFile = $logDir . '/product_creation_debug.log';
        $logMsg = date('Y-m-d H:i:s') . " - findOrCreate: Brand={$brand_id}, Model={$model_id}, Cat={$category_id}\n";
        file_put_contents($logFile, $logMsg, FILE_APPEND);
        // ---------------------

        // Find product based on grouping key (Brand + Model + Category)
        $query = "SELECT id, is_variable 
                  FROM products 
                  WHERE brand_id = :brand_id 
                    AND model_id = :model_id 
                    AND category_id = :category_id
                  LIMIT 1";
        
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':brand_id', $brand_id, PDO::PARAM_INT);
        $stmt->bindParam(':model_id', $model_id, PDO::PARAM_INT);
        $stmt->bindParam(':category_id', $category_id, PDO::PARAM_INT);
        $stmt->execute();
        
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            $productId = (int)$row['id'];
            file_put_contents($logFile, "  -> FOUND existing product ID: {$productId}, is_variable: {$row['is_variable']}\n", FILE_APPEND);
            
            // If description is provided, update it
            if (!empty($description)) {
                $updateDescQuery = "UPDATE products SET description = :description WHERE id = :id";
                $updateDescStmt = $this->conn->prepare($updateDescQuery);
                $updateDescStmt->bindParam(':description', $description);
                $updateDescStmt->bindParam(':id', $productId, PDO::PARAM_INT);
                $updateDescStmt->execute();
            }

            // If custom_specs is provided, update it
            if ($customSpecs !== null) {
                $updateSpecsStmt = $this->conn->prepare("UPDATE products SET custom_specs = :custom_specs WHERE id = :id");
                $updateSpecsStmt->bindValue(':custom_specs', $customSpecs, PDO::PARAM_STR);
                $updateSpecsStmt->bindValue(':id', $productId, PDO::PARAM_INT);
                $updateSpecsStmt->execute();
            }

            // If the product group exists but is not marked as variable, and the new flag is true, promote it.
            if ($is_variable && !$row['is_variable']) {
                $updateQuery = "UPDATE products SET is_variable = 1 WHERE id = :id";
                $updateStmt = $this->conn->prepare($updateQuery);
                $updateStmt->bindParam(':id', $productId, PDO::PARAM_INT);
                $updateStmt->execute();
                file_put_contents($logFile, "  -> Promoted to variable\n", FILE_APPEND);
            }
            return $productId;
        }

        // If not found, create it
        file_put_contents($logFile, "  -> NOT FOUND. Creating new product...\n", FILE_APPEND);
        $query_insert = "INSERT INTO products (brand_id, model_id, category_id, is_variable, description, custom_specs) VALUES (:brand_id, :model_id, :category_id, :is_variable, :description, :custom_specs)";
        $stmt_insert = $this->conn->prepare($query_insert);
        $stmt_insert->bindParam(':brand_id', $brand_id, PDO::PARAM_INT);
        $stmt_insert->bindParam(':model_id', $model_id, PDO::PARAM_INT);
        $stmt_insert->bindParam(':category_id', $category_id, PDO::PARAM_INT);
        $stmt_insert->bindParam(':is_variable', $is_variable, PDO::PARAM_BOOL);
        $stmt_insert->bindParam(':description', $description); // Bind null if empty
        $stmt_insert->bindValue(':custom_specs', $customSpecs, $customSpecs !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
        
        if ($stmt_insert->execute()) {
            $newId = (int)$this->conn->lastInsertId();
            file_put_contents($logFile, "  -> Created new product ID: {$newId}\n", FILE_APPEND);
            return $newId;
        }

        throw new Exception("Could not find or create the parent product.");
    }

    /**
     * Finds a product by its primary key, including brand and model names.
     * @param int $id The product ID.
     * @return array|false The product data with 'brand_name' and 'model_name' or false if not found.
     */
    public function findById(int $id): array|false {
        $query = "SELECT p.*, b.name as brand_name, m.name as model_name 
                  FROM products p
                  LEFT JOIN brands b ON p.brand_id = b.id
                  LEFT JOIN models m ON p.model_id = m.id
                  WHERE p.id = :id LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * Finds the category for a given product.
     * Assumes a product belongs to one primary category.
     * @param int $productId The product ID.
     * @return array An array containing the category, or an empty array.
     */
    public function findCategoriesByProductId(int $productId): array {
        $query = "SELECT c.id, c.name 
                  FROM categories c
                  JOIN products p ON c.id = p.category_id
                  WHERE p.id = :product_id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':product_id', $productId, PDO::PARAM_INT);
        $stmt->execute();
        $category = $stmt->fetch(PDO::FETCH_ASSOC);
        return $category ? [$category] : [];
    }

    /**
     * Finds all tags associated with a given product through the pivot table.
     * @param int $productId The product ID.
     * @return array An array of tags.
     */
    public function findTagsByProductId(int $productId): array {
        // This assumes a pivot table named 'product_tags' exists with 'product_id' and 'tag_id'
        $query = "SELECT t.id, t.name 
                  FROM tags t
                  JOIN product_tags pt ON t.id = pt.tag_id
                  WHERE pt.product_id = :product_id";
        try {
            $stmt = $this->conn->prepare($query);
            $stmt->bindParam(':product_id', $productId, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            // If the pivot table doesn't exist, just return an empty array
            if ($e->getCode() === '42S02') { // SQLSTATE[42S02]: Base table or view not found
                return [];
            }
            // Re-throw other errors
            throw $e;
        }
    }

    /**
     * Updates the WooCommerce product ID for a specific parent product.
     * @param int $id The parent product ID.
     * @param int $wooProductId The WooCommerce product ID.
     * @return bool
     */
    /**
     * Update only Parent-level fields from the Product Editor.
     * Brand and Model are intentionally not accepted here because changing either can alter SKU identity.
     */
    public function updateProductForEditor(int $id, int $categoryId, ?string $description, ?string $customSpecs = null, bool $updateCustomSpecs = false): bool {
        if ($updateCustomSpecs) {
            $query = "UPDATE products
                      SET category_id = :category_id,
                          description = :description,
                          custom_specs = :custom_specs
                      WHERE id = :id";
            $stmt = $this->conn->prepare($query);
            $stmt->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
            $stmt->bindValue(':description', $description, $description !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
            $stmt->bindValue(':custom_specs', $customSpecs, $customSpecs !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
            return $stmt->execute();
        }

        $query = "UPDATE products
                  SET category_id = :category_id,
                      description = :description
                  WHERE id = :id";

        $stmt = $this->conn->prepare($query);
        $stmt->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
        $stmt->bindValue(':description', $description, $description !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);

        return $stmt->execute();
    }

    public function updateWooCommerceProductId(int $id, int $wooProductId): bool {
        $query = "UPDATE products SET woocommerce_product_id = :woo_product_id WHERE id = :id";
        try {
            $stmt = $this->conn->prepare($query);
            $stmt->bindParam(':woo_product_id', $wooProductId, PDO::PARAM_INT);
            $stmt->bindParam(':id', $id, PDO::PARAM_INT);
            return $stmt->execute();
        } catch (PDOException $e) {
            // If the column doesn't exist, log it but don't crash
            if ($e->getCode() === '42S22') { // SQLSTATE[42S22]: Column not found
                error_log("Attempted to update non-existent column 'woocommerce_product_id' in 'products' table.");
                return false;
            }
            // Re-throw other errors
            throw $e;
        }
    }
}
?>

