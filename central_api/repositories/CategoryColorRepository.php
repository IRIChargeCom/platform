<?php
/**
 * CategoryColorRepository
 *
 * مسئول تعاملات دیتابیس برای جدول `category_colors` (محدودسازی رنگ‌ها به دسته‌بندی‌ها).
 * رنگ‌هایی که هیچ رکوردی در این جدول ندارند، به صورت عمومی (Global) در تمام دسته‌ها نمایش داده می‌شوند.
 */
class CategoryColorRepository {
    private PDO $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    /**
     * دریافت شناسه‌های دسته‌بندی منتسب به یک رنگ
     * @param int $colorId
     * @return int[]
     */
    public function findCategoryIdsByColorId(int $colorId): array {
        $query = "SELECT category_id FROM category_colors WHERE color_id = :color_id ORDER BY category_id ASC";
        $stmt = $this->conn->prepare($query);
        $stmt->bindValue(':color_id', $colorId, PDO::PARAM_INT);
        $stmt->execute();
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * دریافت دسته‌بندی‌های منتسب به لیستی از رنگ‌ها در یک کوئری (جلوگیری از N+1)
     * خروجی: [color_id => [['id' => ..., 'name' => ...], ...]]
     *
     * @param int[] $colorIds
     * @return array
     */
    public function findCategoriesByColorIds(array $colorIds): array {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $colorIds), fn($id) => $id > 0)));
        if (empty($cleanIds)) {
            return [];
        }

        $placeholders = [];
        foreach ($cleanIds as $idx => $cid) {
            $placeholders[] = ":cid_$idx";
        }

        $query = "SELECT cc.color_id, c.id, c.name
                  FROM category_colors cc
                  INNER JOIN categories c ON cc.category_id = c.id
                  WHERE cc.color_id IN (" . implode(',', $placeholders) . ")
                  ORDER BY c.name ASC";

        $stmt = $this->conn->prepare($query);
        foreach ($cleanIds as $idx => $cid) {
            $stmt->bindValue(":cid_$idx", $cid, PDO::PARAM_INT);
        }
        $stmt->execute();

        $map = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $colId = (int)$row['color_id'];
            if (!isset($map[$colId])) {
                $map[$colId] = [];
            }
            $map[$colId][] = [
                'id' => (int)$row['id'],
                'name' => $row['name']
            ];
        }

        return $map;
    }

    /**
     * همگام‌سازی دسته‌بندی‌های یک رنگ (حذف قبلی‌ها و درج جدیدها به صورت تراکنش‌محور)
     *
     * @param int $colorId
     * @param int[] $categoryIds
     * @return bool
     */
    public function syncColorCategories(int $colorId, array $categoryIds): bool {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $categoryIds), fn($id) => $id > 0)));

        $ownTx = !$this->conn->inTransaction();
        try {
            if ($ownTx) {
                $this->conn->beginTransaction();
            }

            $delStmt = $this->conn->prepare("DELETE FROM category_colors WHERE color_id = :color_id");
            $delStmt->bindValue(':color_id', $colorId, PDO::PARAM_INT);
            $delStmt->execute();

            if (!empty($cleanIds)) {
                $insStmt = $this->conn->prepare(
                    "INSERT INTO category_colors (category_id, color_id) VALUES (:category_id, :color_id)"
                );
                foreach ($cleanIds as $catId) {
                    $insStmt->bindValue(':category_id', $catId, PDO::PARAM_INT);
                    $insStmt->bindValue(':color_id', $colorId, PDO::PARAM_INT);
                    $insStmt->execute();
                }
            }

            if ($ownTx) {
                $this->conn->commit();
            }
            return true;
        } catch (Throwable $e) {
            if ($ownTx && $this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            error_log("CategoryColorRepository::syncColorCategories error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * حذف تمام ارتباطات یک رنگ در جدول category_colors
     */
    public function deleteByColorId(int $colorId): bool {
        $stmt = $this->conn->prepare("DELETE FROM category_colors WHERE color_id = :color_id");
        $stmt->bindValue(':color_id', $colorId, PDO::PARAM_INT);
        return $stmt->execute();
    }
}
?>
