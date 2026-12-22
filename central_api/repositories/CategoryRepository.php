<?php
/**
 * CategoryRepository
 * 
 * این کلاس مسئول تمام تعاملات مستقیم با دیتابیس برای جدول `categories` است.
 * با پشتیبانی کامل از:
 * ۱. ساختار درختی و سلسله‌مراتبی (Parent/Child)
 * ۲. متادیتای پیشرفته سئو (Slug, Meta Title/Description, NoIndex, توضیحات غنی)
 * ۳. همگام‌سازی ووکامرس (WooCommerce Category ID)
 * ۴. انتقال کالاها بین دسته‌بندی‌ها (Move Products)
 * ۵. تغییر شاخه والد دسته‌بندی با بررسی اعتبارسنجی حلقوی (Circular Reference Prevention)
 */
class CategoryRepository {
    private PDO $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    /**
     * دریافت لیست تمام دسته‌بندی‌ها با مرتب‌سازی بر اساس sort_order و نام
     */
    public function findAll(bool $onlyActive = false): array {
        $where = $onlyActive ? "WHERE is_active = 1" : "";
        $query = "SELECT * FROM categories {$where} ORDER BY sort_order ASC, name ASC";
        $stmt = $this->conn->prepare($query);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * یافتن دسته‌بندی بر اساس شناسه منحصر به فرد
     */
    public function findById(int $id): ?array {
        $query = "SELECT * FROM categories WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * یافتن دسته‌بندی بر اساس نام
     */
    public function findByName(string $name): ?array {
        $query = "SELECT * FROM categories WHERE name = :name LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':name', $name);
        $stmt->execute();
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * یافتن دسته‌بندی بر اساس Slug (برای مسیرهای URL خوانا و سئو)
     */
    public function findBySlug(string $slug): ?array {
        $query = "SELECT * FROM categories WHERE slug = :slug LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':slug', $slug);
        $stmt->execute();
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * دریافت لیست فرزندان مستقیم یک دسته‌بندی
     */
    public function findChildren(int $parentId, bool $onlyActive = false): array {
        $where = "WHERE parent_id = :parent_id";
        if ($onlyActive) {
            $where .= " AND is_active = 1";
        }
        $query = "SELECT * FROM categories {$where} ORDER BY sort_order ASC, name ASC";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':parent_id', $parentId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * ساخت ساختار درختی کامل دسته‌بندی‌ها (Hierarchy Tree)
     * دسته‌های ریشه (parent_id IS NULL) به همراه فرزندان تودرتو
     */
    public function getCategoryTree(?int $rootParentId = null, bool $onlyActive = false): array {
        $all = $this->findAll($onlyActive);
        return $this->buildTree($all, $rootParentId);
    }

    /**
     * تابع بازگشتی برای تبدیل لیست فلت دسته‌ها به ساختار درختی
     */
    private function buildTree(array &$categories, ?int $parentId = null): array {
        $branch = [];
        foreach ($categories as $cat) {
            $catParent = $cat['parent_id'] !== null ? (int)$cat['parent_id'] : null;
            if ($catParent === $parentId) {
                $children = $this->buildTree($categories, (int)$cat['id']);
                if (!empty($children)) {
                    $cat['children'] = $children;
                } else {
                    $cat['children'] = [];
                }
                $branch[] = $cat;
            }
        }
        return $branch;
    }

    /**
     * دریافت مسیر اجداد یک دسته‌بندی از ریشه تا والد مستقیم (Breadcrumb / Inheritance Path)
     * ترتیب خروجی: از ریشه اصلی تا والد مستقیم (Root -> Child -> Target)
     */
    public function getAncestors(int $categoryId): array {
        $ancestors = [];
        $currentId = $categoryId;

        while ($currentId) {
            $cat = $this->findById($currentId);
            if (!$cat) {
                break;
            }
            if ($currentId !== $categoryId) {
                array_unshift($ancestors, $cat); // افزودن به ابتدای مسیر
            }
            $currentId = $cat['parent_id'] !== null ? (int)$cat['parent_id'] : null;
        }

        return $ancestors;
    }

    /**
     * دریافت شناسه‌های تمام زیرمجموعه‌ها (فرزندان مستقیم و غیرمستقیم)
     * جهت جلوگیری از انتساب والد به نوادگان (Circular Reference)
     */
    public function getDescendantIds(int $categoryId): array {
        $descendants = [];
        $children = $this->findChildren($categoryId);
        foreach ($children as $child) {
            $childId = (int)$child['id'];
            $descendants[] = $childId;
            $descendants = array_merge($descendants, $this->getDescendantIds($childId));
        }
        return $descendants;
    }

    /**
     * ایجاد دسته‌بندی جدید با تمامی فیلدهای متادیتا و سلسله‌مراتبی
     */
    public function create(Category $category): ?Category {
        $query = "INSERT INTO categories (
                    parent_id, name, title_prefix, short_prefix, slug, sort_order, is_active,
                    meta_title, meta_description, category_description,
                    seo_noindex, woo_category_id, woo_synced_at,
                    sku_format_rule, shipping_matrix, form_schema
                  ) VALUES (
                    :parent_id, :name, :title_prefix, :short_prefix, :slug, :sort_order, :is_active,
                    :meta_title, :meta_description, :category_description,
                    :seo_noindex, :woo_category_id, :woo_synced_at,
                    :sku_format_rule, :shipping_matrix, :form_schema
                  )";

        $stmt = $this->conn->prepare($query);

        $stmt->bindValue(':parent_id', $category->parent_id, $category->parent_id !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $stmt->bindValue(':name', $category->name);
        $stmt->bindValue(':title_prefix', $category->title_prefix, $category->title_prefix !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $stmt->bindValue(':short_prefix', $category->short_prefix, $category->short_prefix !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $stmt->bindValue(':slug', $category->slug);
        $stmt->bindValue(':sort_order', $category->sort_order, PDO::PARAM_INT);
        $stmt->bindValue(':is_active', $category->is_active, PDO::PARAM_INT);
        $stmt->bindValue(':meta_title', $category->meta_title);
        $stmt->bindValue(':meta_description', $category->meta_description);
        $stmt->bindValue(':category_description', $category->category_description);
        $stmt->bindValue(':seo_noindex', $category->seo_noindex, PDO::PARAM_INT);
        $stmt->bindValue(':woo_category_id', $category->woo_category_id, $category->woo_category_id !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $stmt->bindValue(':woo_synced_at', $category->woo_synced_at);
        $stmt->bindValue(':sku_format_rule', $category->sku_format_rule);
        $stmt->bindValue(':shipping_matrix', $category->shipping_matrix);
        $stmt->bindValue(':form_schema', $category->form_schema, $category->form_schema !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);

        if ($stmt->execute()) {
            $category->id = (int)$this->conn->lastInsertId();
            return $category;
        }
        return null;
    }

    /**
     * ویرایش دسته‌بندی موجود
     */
    public function update(Category $category): bool {
        $query = "UPDATE categories SET 
                    parent_id = :parent_id,
                    name = :name,
                    title_prefix = :title_prefix,
                    short_prefix = :short_prefix,
                    slug = :slug,
                    sort_order = :sort_order,
                    is_active = :is_active,
                    meta_title = :meta_title,
                    meta_description = :meta_description,
                    category_description = :category_description,
                    seo_noindex = :seo_noindex,
                    woo_category_id = :woo_category_id,
                    woo_synced_at = :woo_synced_at,
                    sku_format_rule = :sku_format_rule,
                    shipping_matrix = :shipping_matrix,
                    form_schema = :form_schema
                  WHERE id = :id";

        $stmt = $this->conn->prepare($query);

        $stmt->bindValue(':id', $category->id, PDO::PARAM_INT);
        $stmt->bindValue(':parent_id', $category->parent_id, $category->parent_id !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $stmt->bindValue(':name', $category->name);
        $stmt->bindValue(':title_prefix', $category->title_prefix, $category->title_prefix !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $stmt->bindValue(':short_prefix', $category->short_prefix, $category->short_prefix !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $stmt->bindValue(':slug', $category->slug);
        $stmt->bindValue(':sort_order', $category->sort_order, PDO::PARAM_INT);
        $stmt->bindValue(':is_active', $category->is_active, PDO::PARAM_INT);
        $stmt->bindValue(':meta_title', $category->meta_title);
        $stmt->bindValue(':meta_description', $category->meta_description);
        $stmt->bindValue(':category_description', $category->category_description);
        $stmt->bindValue(':seo_noindex', $category->seo_noindex, PDO::PARAM_INT);
        $stmt->bindValue(':woo_category_id', $category->woo_category_id, $category->woo_category_id !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $stmt->bindValue(':woo_synced_at', $category->woo_synced_at);
        $stmt->bindValue(':sku_format_rule', $category->sku_format_rule);
        $stmt->bindValue(':shipping_matrix', $category->shipping_matrix);
        $stmt->bindValue(':form_schema', $category->form_schema, $category->form_schema !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);

        return $stmt->execute();
    }

    /**
     * تغییر دسته والد یک دسته‌بندی (انتقال شاخه در درخت دسته‌بندی)
     */
    public function updateParent(int $id, ?int $newParentId): bool {
        $query = "UPDATE categories SET parent_id = :parent_id WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':parent_id', $newParentId, $newParentId !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
        return $stmt->execute();
    }

    /**
     * انتقال تمامی کالاهای یک دسته‌بندی به دسته‌بندی دیگر (Move All Products)
     * @return int تعداد کالاهای منتقل شده
     */
    public function moveAllProducts(int $fromCategoryId, int $toCategoryId): int {
        $query = "UPDATE products SET category_id = :to_category_id WHERE category_id = :from_category_id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':to_category_id', $toCategoryId, PDO::PARAM_INT);
        $stmt->bindParam(':from_category_id', $fromCategoryId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount();
    }

    /**
     * انتقال لیست مشخصی از کالاها به یک دسته‌بندی مقصد (Move Selected Products)
     * @param int[] $productIds آرایه‌ای از شناسه‌های کالاها
     * @param int $toCategoryId شناسه دسته‌بندی مقصد
     * @return int تعداد کالاهای با موفقیت منتقل شده
     */
    public function moveProductsByIds(array $productIds, int $toCategoryId): int {
        if (empty($productIds)) {
            return 0;
        }

        // تبدیل مقادیر به اعداد صحیح معتبر جهت امنیت
        $sanitizedIds = array_filter(array_map('intval', $productIds), fn($id) => $id > 0);
        if (empty($sanitizedIds)) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($sanitizedIds), '?'));
        $query = "UPDATE products SET category_id = ? WHERE id IN ({$placeholders})";
        $stmt = $this->conn->prepare($query);

        $params = array_merge([$toCategoryId], $sanitizedIds);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    /**
     * دریافت تعداد محصولات موجود در یک دسته‌بندی
     */
    public function getProductCount(int $categoryId, bool $includeChildren = false): int {
        if (!$includeChildren) {
            $query = "SELECT COUNT(*) FROM products WHERE category_id = :category_id";
            $stmt = $this->conn->prepare($query);
            $stmt->bindParam(':category_id', $categoryId, PDO::PARAM_INT);
            $stmt->execute();
            return (int)$stmt->fetchColumn();
        }

        // محاسبه کل کالاها به همراه کالاهای زیرشاخه‌ها
        $allCategoryIds = array_merge([$categoryId], $this->getDescendantIds($categoryId));
        $placeholders = implode(',', array_fill(0, count($allCategoryIds), '?'));
        $query = "SELECT COUNT(*) FROM products WHERE category_id IN ({$placeholders})";
        $stmt = $this->conn->prepare($query);
        $stmt->execute($allCategoryIds);
        return (int)$stmt->fetchColumn();
    }

    /**
     * حذف دسته‌بندی
     */
    public function delete(int $id): bool {
        $query = "DELETE FROM categories WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        return $stmt->execute();
    }
}
?>