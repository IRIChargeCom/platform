<?php
/**
 * TagService
 * 
 * لایه منطق کسب‌وکار برای مدیریت تگ‌ها.
 * با پشتیبانی از:
 * ۱. انواع تگ‌ها (tag_type: gender, style, usage, material, color, size, brand و غیره)
 * ۲. آدرس‌های slug یکتا برای فیلترهای URL
 * ۳. اولویت‌بندی و ترتیب نمایش (sort_order)
 * ۴. نگاشت ویژگی‌های ووکامرس (woo_attribute_id)
 */
require_once __DIR__ . '/../repositories/TagRepository.php';
require_once __DIR__ . '/../models/Tag.php';

class TagService {
    private TagRepository $tagRepository;

    public function __construct($db) {
        $this->tagRepository = new TagRepository($db);
    }

    /**
     * دریافت لیست تگ‌ها (با قابلیت فیلتر بر اساس نوع مانند gender یا style)
     */
    public function getAllTags(?string $tagType = null) {
        return $this->tagRepository->findAll($tagType);
    }

    /**
     * دریافت اطلاعات یک تگ با شناسه
     */
    public function getTagById(int $id) {
        return $this->tagRepository->findById($id);
    }

    /**
     * دریافت لیست انواع تگ‌های ثبت‌شده در سیستم
     */
    public function getTagTypes() {
        return $this->tagRepository->getDistinctTagTypes();
    }

    /**
     * ایجاد تگ جدید با بررسی عدم تکراری بودن نام و slug
     */
    public function createTag(stdClass $data) {
        if ($this->tagRepository->findByName($data->name)) {
            return ["error" => "تگ با این نام از قبل وجود دارد."];
        }

        $slug = !empty($data->slug) ? $this->sanitizeSlug($data->slug) : $this->sanitizeSlug($data->name);
        if (!empty($slug) && $this->tagRepository->findBySlug($slug)) {
            return ["error" => "آدرس slug '{$slug}' از قبل برای تگ دیگری وجود دارد."];
        }

        $tag = new Tag();
        $tag->name = trim($data->name);
        $tag->tag_type = !empty($data->tag_type) ? trim($data->tag_type) : null;
        $tag->slug = $slug;
        $tag->sort_order = isset($data->sort_order) ? (int)$data->sort_order : 0;
        $tag->woo_attribute_id = isset($data->woo_attribute_id) ? (int)$data->woo_attribute_id : null;

        return $this->tagRepository->create($tag);
    }

    /**
     * ویرایش تگ موجود
     */
    public function updateTag(int $id, stdClass $data) {
        $existing = $this->tagRepository->findById($id);
        if (!$existing) {
            return ["error" => "تگ مورد نظر یافت نشد."];
        }

        if (!empty($data->name) && $data->name !== $existing['name']) {
            $duplicate = $this->tagRepository->findByName($data->name);
            if ($duplicate && (int)$duplicate['id'] !== $id) {
                return ["error" => "تگ دیگری با این نام از قبل وجود دارد."];
            }
        }

        $slug = isset($data->slug) ? $this->sanitizeSlug($data->slug) : $existing['slug'];
        if (!empty($slug) && $slug !== $existing['slug']) {
            $duplicateSlug = $this->tagRepository->findBySlug($slug);
            if ($duplicateSlug && (int)$duplicateSlug['id'] !== $id) {
                return ["error" => "آدرس slug '{$slug}' قبلاً برای تگ دیگری ثبت شده است."];
            }
        }

        $tag = new Tag();
        $tag->id = $id;
        $tag->name = !empty($data->name) ? trim($data->name) : $existing['name'];
        $tag->tag_type = property_exists($data, 'tag_type') ? (!empty($data->tag_type) ? trim($data->tag_type) : null) : $existing['tag_type'];
        $tag->slug = $slug;
        $tag->sort_order = isset($data->sort_order) ? (int)$data->sort_order : (int)$existing['sort_order'];
        $tag->woo_attribute_id = property_exists($data, 'woo_attribute_id') ? $data->woo_attribute_id : $existing['woo_attribute_id'];

        return $this->tagRepository->update($tag);
    }

    /**
     * حذف تگ
     */
    public function deleteTag(int $id) {
        return $this->tagRepository->delete($id);
    }

    private function sanitizeSlug(string $slug): string {
        $slug = trim($slug);
        $slug = preg_replace('/[^\p{L}\p{Nd}\/_-]+/u', '-', $slug);
        $slug = trim($slug, '-');
        return strtolower($slug);
    }
}
?>