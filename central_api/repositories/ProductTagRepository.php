<?php
/**
 * ProductTagRepository
 * 
 * این کلاس مسئول مدیریت جدول واسط `product_tags` است.
 */
class ProductTagRepository {
    private PDO $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    /**
     * تمام تگ‌های یک محصول خاص را برمی‌گرداند
     * @param int $product_id
     * @return array
     */
    public function findTagsByProductId(int $product_id): array {
        $query = "SELECT t.id, t.name 
                  FROM tags t
                  JOIN product_tags pt ON t.id = pt.tag_id
                  WHERE pt.product_id = :product_id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':product_id', $product_id, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * تگ‌های یک محصول را به روز می‌کند. ابتدا تمام تگ‌های فعلی را پاک کرده
     * و سپس لیست جدید را اضافه می‌کند.
     * @param int $product_id
     * @param array $tag_ids آرایه‌ای از شناسه‌های تگ
     * @return bool
     */
    public function syncTagsForProduct(int $product_id, array $tag_ids): bool {
        // ۱. تمام تگ‌های فعلی محصول را حذف کن
        $query_delete = "DELETE FROM product_tags WHERE product_id = :product_id";
        $stmt_delete = $this->conn->prepare($query_delete);
        $stmt_delete->bindParam(':product_id', $product_id, PDO::PARAM_INT);
        $stmt_delete->execute();

        // اگر لیست تگ‌های جدید خالی است، عملیات تمام است
        if (empty($tag_ids)) {
            return true;
        }

        // ۲. تگ‌های جدید را اضافه کن
        $query_insert = "INSERT INTO product_tags (product_id, tag_id) VALUES (:product_id, :tag_id)";
        $stmt_insert = $this->conn->prepare($query_insert);

        foreach ($tag_ids as $tag_id) {
            $stmt_insert->execute([
                ':product_id' => $product_id,
                ':tag_id' => (int)$tag_id
            ]);
        }

        return true;
    }
}
?>