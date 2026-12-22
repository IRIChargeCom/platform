<?php
// services/ColorService.php

require_once __DIR__ . '/../repositories/ColorRepository.php';
require_once __DIR__ . '/../repositories/CategoryColorRepository.php';
require_once __DIR__ . '/CategoryService.php';
require_once __DIR__ . '/../models/Color.php';

class ColorService {
    private ColorRepository $colorRepository;
    private CategoryColorRepository $categoryColorRepository;
    private CategoryService $categoryService;

    public function __construct($db) {
        $this->colorRepository = new ColorRepository($db);
        $this->categoryColorRepository = new CategoryColorRepository($db);
        $this->categoryService = new CategoryService($db);
    }

    /**
     * تمام رنگ‌ها را برمی‌گرداند (با فیلتر اختیاری دسته‌بندی شامل ارث‌بری اجداد)
     * @return array
     */
    public function getAllColors(string $search = '', int $limit = 10, int $offset = 0, ?int $categoryId = null): array {
        $effectiveCategoryIds = null;
        if ($categoryId !== null && $categoryId > 0) {
            $ancestors = $this->categoryService->getAncestorIds($categoryId);
            $effectiveCategoryIds = array_values(array_unique(array_merge([$categoryId], $ancestors)));
        }

        $data = $this->colorRepository->findAll($search, $limit, $offset, $effectiveCategoryIds);
        $total = $this->colorRepository->countAll($search, $effectiveCategoryIds);

        // Attach categories & category_ids in one query
        $colorIds = array_map(fn($row) => (int)$row['id'], $data);
        $categoryMap = $this->categoryColorRepository->findCategoriesByColorIds($colorIds);
        foreach ($data as &$row) {
            $cid = (int)$row['id'];
            $cats = $categoryMap[$cid] ?? [];
            $row['categories'] = $cats;
            $row['category_ids'] = array_map(fn($c) => (int)$c['id'], $cats);
        }
        unset($row);

        return [
            'data' => $data,
            'total' => $total
        ];
    }

    /**
     * یک رنگ خاص را با شناسه آن برمی‌گرداند
     * @param int $id
     * @return Color|null
     */
    public function getColorById(int $id): ?Color {
        $color = $this->colorRepository->findById($id);
        if ($color) {
            $color->category_ids = $this->categoryColorRepository->findCategoryIdsByColorId($id);
        }
        return $color;
    }

    /**
     * یک رنگ را با کد آن پیدا می‌کند
     * @param int $code
     * @return Color|null
     */
    public function findColorByCode(int $code): ?Color {
        return $this->colorRepository->findByCode($code);
    }

    /**
     * یک رنگ جدید ایجاد می‌کند، به شرطی که نام و کد تکراری نباشد
     * @param Color $color
     * @param int[] $categoryIds
     * @return array|Color
     */
    public function createColor(Color $color, array $categoryIds = []): array|Color {
        if ($this->colorRepository->findByName($color->name)) {
            return ["error" => "رنگی با این نام از قبل وجود دارد."];
        }
        
        // اگر کد صفر یا منفی بود، خودکار تولید کن
        if ($color->code <= 0) {
            $color->code = $this->colorRepository->getMaxCode() + 1;
        } else {
            // اگر کد دستی وارد شده، چک کن تکراری نباشد
            if ($this->colorRepository->findByCode($color->code)) {
                return ["error" => "رنگی با این کد از قبل وجود دارد."];
            }
        }
        
        $created = $this->colorRepository->create($color);
        if ($created instanceof Color) {
            if (!empty($categoryIds)) {
                $this->categoryColorRepository->syncColorCategories($created->id, $categoryIds);
                $created->category_ids = array_values(array_unique(array_filter(array_map('intval', $categoryIds), fn($id) => $id > 0)));
            } else {
                $created->category_ids = [];
            }
        }
        return $created;
    }

    /**
     * یک رنگ موجود را به‌روزرسانی می‌کند
     * @param int $id
     * @param stdClass $data
     * @return bool
     */
    public function updateColor(int $id, stdClass $data): bool {
        $color = new Color();
        $color->id = $id;
        $color->name = $data->name;
        $color->code = $data->code;
        $color->hex_code = $data->hex_code ?? null;
        $updated = $this->colorRepository->update($color);

        if ($updated && property_exists($data, 'category_ids') && is_array($data->category_ids)) {
            $this->categoryColorRepository->syncColorCategories($id, $data->category_ids);
        }

        return $updated;
    }

    /**
     * یک رنگ را با شناسه آن حذف می‌کند
     * @param int $id
     * @return bool
     */
    public function deleteColor(int $id): bool {
        $this->categoryColorRepository->deleteByColorId($id);
        return $this->colorRepository->delete($id);
    }
}
?>