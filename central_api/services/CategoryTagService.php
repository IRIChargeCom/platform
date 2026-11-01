<?php
/**
 * CategoryTagService
 * 
 * لایه منطق کسب‌وکار برای مدیریت تگ‌های فیلتر اختصاصی هر دسته‌بندی
 * (Category Filter Facets).
 * 
 * ویژگی‌ها:
 * ۱. ارث‌بری خودکار تگ‌های فیلتر والد برای زیرشاخه‌ها
 * ۲. امکان تفکیک تگ‌ها بر اساس نوع فیلتر (gender, style, usage, material, brand, color, size)
 * ۳. همگام‌سازی و اختصاص سریع تگ‌ها به دسته‌ها
 */
require_once __DIR__ . '/../repositories/CategoryRepository.php';
require_once __DIR__ . '/../repositories/CategoryTagRepository.php';
require_once __DIR__ . '/../repositories/TagRepository.php';

class CategoryTagService {
    private CategoryRepository $categoryRepository;
    private CategoryTagRepository $categoryTagRepository;
    private TagRepository $tagRepository;

    public function __construct($db) {
        $this->categoryRepository = new CategoryRepository($db);
        $this->categoryTagRepository = new CategoryTagRepository($db);
        $this->tagRepository = new TagRepository($db);
    }

    /**
     * دریافت لیست تگ‌های یک دسته‌بندی (با یا بدون ارث‌بری از دسته‌های والد)
     */
    public function getTagsForCategory(int $categoryId, bool $includeInherited = true): array {
        $category = $this->categoryRepository->findById($categoryId);
        if (!$category) {
            return [];
        }

        if (!$includeInherited) {
            return $this->categoryTagRepository->findDirectTags($categoryId);
        }

        // استخراج اجداد جهت ارث‌بری
        $ancestors = $this->categoryRepository->getAncestors($categoryId);
        $ancestorIds = array_map(fn($a) => (int)$a['id'], $ancestors);

        return $this->categoryTagRepository->findTagsWithInheritance($categoryId, $ancestorIds);
    }

    /**
     * دریافت ساختار فیلترهای چندبعدی (Faceted Filters) برای صفحه دسته‌بندی
     * خروجی گروه‌بندی شده و آماده رندر برای فرانت، ووکامرس یا اپلیکیشن
     */
    public function getCategoryFacetedFilters(int $categoryId): array {
        $tags = $this->getTagsForCategory($categoryId, true);
        $facets = [];

        foreach ($tags as $tag) {
            $type = $tag['tag_type'] ?: 'general';
            if (!isset($facets[$type])) {
                $facets[$type] = [
                    'group_key' => $type,
                    'group_label' => $this->getFacetTypeLabel($type),
                    'options' => []
                ];
            }

            $facets[$type]['options'][] = [
                'tag_id' => (int)$tag['tag_id'],
                'name' => $tag['tag_name'],
                'slug' => $tag['tag_slug'],
                'is_inherited' => (bool)$tag['is_inherited'],
                'origin_category_name' => $tag['origin_category_name'] ?? null
            ];
        }

        return array_values($facets);
    }

    /**
     * همگام‌سازی (جایگزینی کامل) تگ‌های مستقیم متصل به یک دسته‌بندی
     */
    public function syncCategoryTags(int $categoryId, array $tagIds): bool {
        $category = $this->categoryRepository->findById($categoryId);
        if (!$category) {
            return false;
        }

        return $this->categoryTagRepository->syncCategoryTags($categoryId, $tagIds);
    }

    /**
     * افزودن یک تگ خاص به یک دسته‌بندی
     */
    public function addTagToCategory(int $categoryId, int $tagId, int $sortOrder = 0): bool {
        $category = $this->categoryRepository->findById($categoryId);
        $tag = $this->tagRepository->findById($tagId);

        if (!$category || !$tag) {
            return false;
        }

        return $this->categoryTagRepository->addTag($categoryId, $tagId, $sortOrder);
    }

    /**
     * حذف یک تگ مستقیم از یک دسته‌بندی
     */
    public function removeTagFromCategory(int $categoryId, int $tagId): bool {
        return $this->categoryTagRepository->removeTag($categoryId, $tagId);
    }

    /**
     * برچسب‌های فارسی استاندارد برای انواع متداول فیلترها (جهت نمایش در UI)
     */
    private function getFacetTypeLabel(string $type): string {
        $labels = [
            'gender' => 'جنسیت',
            'style' => 'سبک و مدل',
            'usage' => 'کاربرد',
            'material' => 'جنس',
            'color' => 'رنگ',
            'size' => 'اندازه',
            'brand' => 'برند',
            'season' => 'فصل',
            'general' => 'سایر ویژگی‌ها'
        ];
        return $labels[$type] ?? ucfirst($type);
    }
}
?>
