<?php
// services/BrandService.php

require_once __DIR__ . '/../repositories/BrandRepository.php';
require_once __DIR__ . '/../repositories/CategoryRepository.php';
require_once __DIR__ . '/../models/Brand.php';

class BrandService {
    public BrandRepository $brandRepository;
    private CategoryRepository $categoryRepository;

    public function __construct($db) {
        $this->brandRepository = new BrandRepository($db);
        $this->categoryRepository = new CategoryRepository($db);
    }

    private function resolveRootCategoryId(int $categoryId): int {
        $current = $this->categoryRepository->findById($categoryId);
        $guard = 0;
        while ($current && $guard < 20) {
            if (empty($current['parent_id'])) {
                return (int)$current['id'];
            }
            $current = $this->categoryRepository->findById((int)$current['parent_id']);
            $guard++;
        }
        return $categoryId;
    }

    /**
     * لیست برندها را برمی‌گرداند. اگر دسته‌بندی مشخص شده باشد، فیلتر می‌کند
     * @param int|null $category_id
     * @return array
     */
    public function getBrands(?int $category_id): array {
        if ($category_id !== null) {
            $rootId = $this->resolveRootCategoryId($category_id);
            return $this->brandRepository->findAllByCategory($rootId);
        }
        return $this->brandRepository->findAll();
    }

    /**
     * یک برند خاص را با شناسه آن برمی‌گرداند
     * @param int $id شناسه برند
     * @return array|null
     */
    public function getBrandById(int $id): ?array {
        // این متد، منطق خاصی ندارد و فقط متد ریپازیتوری را فراخوانی می‌کند
        return $this->brandRepository->findById($id);
    }

    /**
     * بررسی عدم تداخل کد برند با category_code موجود در دسته‌بندی‌ها (مثل BAG و DOL)
     */
    private function validateCodeAgainstCategories(string $code): ?string {
        $normalized = strtoupper(trim($code));
        if ($normalized === '') {
            return "کد برند نمی‌تواند خالی باشد.";
        }
        $allCategories = $this->categoryRepository->findAll(false);
        foreach ($allCategories as $cat) {
            if (empty($cat['sku_format_rule'])) {
                continue;
            }
            $rule = json_decode((string)$cat['sku_format_rule'], true);
            if (is_array($rule) && !empty($rule['category_code'])) {
                $catCode = strtoupper(trim((string)$rule['category_code']));
                if ($catCode === $normalized) {
                    return "کد برند «{$normalized}» با کد دسته‌بندی «{$catCode}» (دسته {$cat['name']}) تداخل دارد.";
                }
            }
        }
        return null;
    }

    /**
     * یک برند جدید ایجاد می‌کند، به شرطی که نام و کد تکراری نباشد و با category_code تداخل نداشته باشد
     * @param Brand $brand
     * @return array|Brand
     */
    public function createBrand(Brand $brand): array|Brand {
        $brand->code = trim($brand->code);
        $catCollision = $this->validateCodeAgainstCategories($brand->code);
        if ($catCollision !== null) {
            return ["error" => $catCollision];
        }
        if ($this->brandRepository->findByName($brand->name)) {
            return ["error" => "برندی با این نام از قبل وجود دارد."];
        }
        if ($this->brandRepository->findByCode($brand->code)) {
            return ["error" => "برندی با این کد از قبل وجود دارد."];
        }
        return $this->brandRepository->create($brand);
    }

    /**
     * یک برند موجود را آپدیت می‌کند
     * @param int $id
     * @param stdClass $data
     * @return bool|array
     */
    public function updateBrand(int $id, stdClass $data): bool|array {
        $existing = $this->brandRepository->findById($id);
        if (!$existing) {
            return ["error" => "برند مورد نظر یافت نشد."];
        }

        $code = trim((string)$data->code);
        $catCollision = $this->validateCodeAgainstCategories($code);
        if ($catCollision !== null) {
            return ["error" => $catCollision];
        }

        $dupByCode = $this->brandRepository->findByCode($code);
        if ($dupByCode && (int)$dupByCode['id'] !== $id) {
            return ["error" => "برند دیگری با این کد از قبل وجود دارد."];
        }

        $brand = new Brand();
        $brand->id = $id;
        $brand->name = trim((string)$data->name);
        $brand->short_name = property_exists($data, 'short_name')
            ? (trim((string)$data->short_name) !== '' ? trim((string)$data->short_name) : null)
            : ($existing['short_name'] ?? null);
        $brand->code = $code;
        $brand->show_in_title = property_exists($data, 'show_in_title')
            ? ((int)$data->show_in_title ? 1 : 0)
            : (isset($existing['show_in_title']) ? (int)$existing['show_in_title'] : 1);
        $brand->category_id = (int)$data->category_id;
        return $this->brandRepository->update($brand);
    }

    /**
     * یک برند را حذف می‌کند
     * @param int $id
     * @return bool
     */
    public function deleteBrand(int $id): bool {
        return $this->brandRepository->delete($id);
    }
}
?>