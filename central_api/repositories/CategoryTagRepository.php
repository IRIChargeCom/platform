<?php
/**
 * CategoryTagRepository
 * 
 * این کلاس مسئول تعاملات دیتابیس برای جدول `category_tags` است.
 * مدیریت تگ‌های فیلتر اختصاصی متصل به هر دسته‌بندی و همچنین
 * محاسبه و استخراج هوشمند تگ‌های ارث‌بری شده از دسته‌های والد (Inherited Tags).
 */
require_once __DIR__ . '/../models/CategoryTag.php';

class CategoryTagRepository {
    private PDO $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    /**
     * دریافت تگ‌های مستقیم اختصاص‌یافته به یک دسته‌بندی
     */
    public function findDirectTags(int $categoryId): array {
        $query = "SELECT 
                    ct.id,
                    ct.category_id,
                    ct.tag_id,
                    ct.is_inherited,
                    ct.sort_order,
                    ct.created_at,
                    t.name AS tag_name,
                    t.tag_type,
                    t.slug AS tag_slug,
                    t.woo_attribute_id,
                    c.name AS category_name
                  FROM category_tags ct
                  INNER JOIN tags t ON ct.tag_id = t.id
                  INNER JOIN categories c ON ct.category_id = c.id
                  WHERE ct.category_id = :category_id
                  ORDER BY ct.sort_order ASC, t.sort_order ASC, t.name ASC";

        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':category_id', $categoryId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * دریافت تمام تگ‌های مرتبط با دسته‌بندی شامل تگ‌های خود دسته + تگ‌های اجداد والد (با ارث‌بری خودکار)
     * در صورتی که یک تگ هم در والد و هم در فرزند تعریف شده باشد، نسخه مستقیم فرزند اولویت دارد.
     * 
     * @param int $categoryId شناسه دسته‌بندی
     * @param array $ancestorCategoryIds آرایه‌ای از شناسه‌های اجداد به ترتیب از ریشه تا والد
     * @return array لیست تگ‌ها همراه با نشانگر ارث‌بری و دسته مبدا
     */
    public function findTagsWithInheritance(int $categoryId, array $ancestorCategoryIds = []): array {
        // ۱. ابتدا تگ‌های مستقیم خود دسته را دریافت می‌کنیم
        $directTags = $this->findDirectTags($categoryId);
        $resultMap = [];

        // ثبت تگ‌های مستقیم با is_inherited = 0
        foreach ($directTags as $tag) {
            $tagId = (int)$tag['tag_id'];
            $tag['is_inherited'] = 0;
            $tag['origin_category_id'] = $categoryId;
            $tag['origin_category_name'] = $tag['category_name'];
            $resultMap[$tagId] = $tag;
        }

        // ۲. اگر اجدادی وجود دارد، تگ‌های آن‌ها را نیز استخراج می‌کنیم (از نزدیک‌ترین والد به دورترین)
        if (!empty($ancestorCategoryIds)) {
            // معکوس کردن اجداد تا والد نزدیک‌تر اولویت داشته باشد
            $reversedAncestors = array_reverse($ancestorCategoryIds);
            foreach ($reversedAncestors as $ancestorId) {
                $ancestorTags = $this->findDirectTags((int)$ancestorId);
                foreach ($ancestorTags as $aTag) {
                    $tagId = (int)$aTag['tag_id'];
                    // اگر این تگ قبلاً در خود دسته تعریف نشده بود، آن را به عنوان ارث‌بری اضافه می‌کنیم
                    if (!isset($resultMap[$tagId])) {
                        $aTag['is_inherited'] = 1;
                        $aTag['origin_category_id'] = (int)$ancestorId;
                        $aTag['origin_category_name'] = $aTag['category_name'];
                        $resultMap[$tagId] = $aTag;
                    }
                }
            }
        }

        // تبدیل آرایه وابسته به کلید به لیست خروجی مرتب شده
        $finalList = array_values($resultMap);
        usort($finalList, function ($a, $b) {
            // تگ‌های خود دسته بالاتر از تگ‌های ارث‌بری شده قرار می‌گیرند
            if ($a['is_inherited'] !== $b['is_inherited']) {
                return $a['is_inherited'] <=> $b['is_inherited'];
            }
            if ($a['sort_order'] !== $b['sort_order']) {
                return $a['sort_order'] <=> $b['sort_order'];
            }
            return strcmp($a['tag_name'], $b['tag_name']);
        });

        return $finalList;
    }

    /**
     * همگام‌سازی (جایگزینی کامل) تگ‌های مستقیم متصل به یک دسته‌بندی
     * 
     * @param int $categoryId شناسه دسته‌بندی
     * @param int[] $tagIds آرایه شناسه‌های تگ
     * @return bool نتیجه عملیات
     */
    public function syncCategoryTags(int $categoryId, array $tagIds): bool {
        $this->conn->beginTransaction();
        try {
            // حذف اتصالات قبلی این دسته‌بندی
            $deleteQuery = "DELETE FROM category_tags WHERE category_id = :category_id";
            $delStmt = $this->conn->prepare($deleteQuery);
            $delStmt->bindParam(':category_id', $categoryId, PDO::PARAM_INT);
            $delStmt->execute();

            // درج اتصالات جدید
            if (!empty($tagIds)) {
                $insertQuery = "INSERT INTO category_tags (category_id, tag_id, is_inherited, sort_order) 
                                VALUES (:category_id, :tag_id, 0, :sort_order)";
                $insStmt = $this->conn->prepare($insertQuery);

                $order = 0;
                foreach ($tagIds as $tagId) {
                    $tId = (int)$tagId;
                    if ($tId <= 0) continue;

                    $insStmt->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
                    $insStmt->bindValue(':tag_id', $tId, PDO::PARAM_INT);
                    $insStmt->bindValue(':sort_order', $order++, PDO::PARAM_INT);
                    $insStmt->execute();
                }
            }

            $this->conn->commit();
            return true;
        } catch (Exception $e) {
            $this->conn->rollBack();
            error_log("Failed to syncCategoryTags: " . $e->getMessage());
            return false;
        }
    }

    /**
     * افزودن یک تگ خاص به دسته‌بندی
     */
    public function addTag(int $categoryId, int $tagId, int $sortOrder = 0): bool {
        $query = "INSERT INTO category_tags (category_id, tag_id, is_inherited, sort_order) 
                  VALUES (:category_id, :tag_id, 0, :sort_order)
                  ON DUPLICATE KEY UPDATE sort_order = VALUES(sort_order)";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':category_id', $categoryId, PDO::PARAM_INT);
        $stmt->bindParam(':tag_id', $tagId, PDO::PARAM_INT);
        $stmt->bindParam(':sort_order', $sortOrder, PDO::PARAM_INT);
        return $stmt->execute();
    }

    /**
     * حذف یک تگ مستقیم از دسته‌بندی
     */
    public function removeTag(int $categoryId, int $tagId): bool {
        $query = "DELETE FROM category_tags WHERE category_id = :category_id AND tag_id = :tag_id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':category_id', $categoryId, PDO::PARAM_INT);
        $stmt->bindParam(':tag_id', $tagId, PDO::PARAM_INT);
        return $stmt->execute();
    }

    /**
     * دریافت لیست دسته‌بندی‌هایی که از یک تگ مشخص استفاده می‌کنند
     */
    public function getCategoriesByTag(int $tagId): array {
        $query = "SELECT c.* 
                  FROM category_tags ct
                  INNER JOIN categories c ON ct.category_id = c.id
                  WHERE ct.tag_id = :tag_id
                  ORDER BY c.sort_order ASC, c.name ASC";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':tag_id', $tagId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
?>
