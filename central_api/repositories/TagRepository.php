<?php
/**
 * TagRepository
 * 
 * این کلاس مسئول تمام تعاملات مستقیم با دیتابیس برای جدول `tags` است.
 * با پشتیبانی از:
 * ۱. انواع تگ‌ها (tag_type: gender, style, usage, material, color, size, brand و ...)
 * ۲. آدرس‌های slug یکتا برای فیلترهای URL
 * ۳. اولویت‌بندی و ترتیب نمایش (sort_order)
 * ۴. نگاشت ویژگی‌های ووکامرس (woo_attribute_id)
 */
class TagRepository {
    private PDO $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    /**
     * دریافت لیست تگ‌ها (با قابلیت فیلتر اختیاری بر اساس نوع تگ مانند gender یا style)
     */
    public function findAll(?string $tagType = null): array {
        if ($tagType !== null && trim($tagType) !== '') {
            $query = "SELECT * FROM tags WHERE tag_type = :tag_type ORDER BY sort_order ASC, name ASC";
            $stmt = $this->conn->prepare($query);
            $stmt->bindParam(':tag_type', $tagType);
        } else {
            $query = "SELECT * FROM tags ORDER BY sort_order ASC, name ASC";
            $stmt = $this->conn->prepare($query);
        }
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * یافتن تگ بر اساس شناسه منحصر به فرد
     */
    public function findById(int $id): ?array {
        $query = "SELECT * FROM tags WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * یافتن تگ بر اساس نام دقیق
     */
    public function findByName(string $name): ?array {
        $query = "SELECT id, name, tag_type, slug, sort_order, woo_attribute_id FROM tags WHERE name = :name LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':name', $name);
        $stmt->execute();
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * یافتن تگ بر اساس Slug
     */
    public function findBySlug(string $slug): ?array {
        $query = "SELECT * FROM tags WHERE slug = :slug LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':slug', $slug);
        $stmt->execute();
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * دریافت لیست انواع تگ‌های متمایز موجود در سیستم
     */
    public function getDistinctTagTypes(): array {
        $query = "SELECT DISTINCT tag_type FROM tags WHERE tag_type IS NOT NULL AND tag_type != '' ORDER BY tag_type ASC";
        $stmt = $this->conn->prepare($query);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * ایجاد تگ جدید
     */
    public function create(Tag $tag): ?Tag {
        $query = "INSERT INTO tags (name, tag_type, slug, sort_order, woo_attribute_id) 
                  VALUES (:name, :tag_type, :slug, :sort_order, :woo_attribute_id)";
        $stmt = $this->conn->prepare($query);

        $stmt->bindValue(':name', $tag->name);
        $stmt->bindValue(':tag_type', $tag->tag_type);
        $stmt->bindValue(':slug', $tag->slug);
        $stmt->bindValue(':sort_order', $tag->sort_order, PDO::PARAM_INT);
        $stmt->bindValue(':woo_attribute_id', $tag->woo_attribute_id, $tag->woo_attribute_id !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);

        if ($stmt->execute()) {
            $tag->id = (int)$this->conn->lastInsertId();
            return $tag;
        }
        return null;
    }

    /**
     * ویرایش تگ موجود
     */
    public function update(Tag $tag): bool {
        $query = "UPDATE tags SET 
                    name = :name, 
                    tag_type = :tag_type, 
                    slug = :slug, 
                    sort_order = :sort_order, 
                    woo_attribute_id = :woo_attribute_id 
                  WHERE id = :id";
        $stmt = $this->conn->prepare($query);

        $stmt->bindValue(':id', $tag->id, PDO::PARAM_INT);
        $stmt->bindValue(':name', $tag->name);
        $stmt->bindValue(':tag_type', $tag->tag_type);
        $stmt->bindValue(':slug', $tag->slug);
        $stmt->bindValue(':sort_order', $tag->sort_order, PDO::PARAM_INT);
        $stmt->bindValue(':woo_attribute_id', $tag->woo_attribute_id, $tag->woo_attribute_id !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);

        return $stmt->execute();
    }

    /**
     * حذف تگ بر اساس شناسه
     */
    public function delete(int $id): bool {
        $query = "DELETE FROM tags WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        return $stmt->execute();
    }
}
?>