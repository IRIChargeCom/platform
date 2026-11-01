<?php
// services/BrandService.php

require_once __DIR__ . '/../repositories/BrandRepository.php';
require_once __DIR__ . '/../models/Brand.php';

class BrandService {
    public BrandRepository $brandRepository;

    public function __construct($db) {
        $this->brandRepository = new BrandRepository($db);
    }

    /**
     * لیست برندها را برمی‌گرداند. اگر دسته‌بندی مشخص شده باشد، فیلتر می‌کند
     * @param int|null $category_id
     * @return array
     */
    public function getBrands(?int $category_id): array {
        if ($category_id !== null) {
            return $this->brandRepository->findAllByCategory($category_id);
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
     * یک برند جدید ایجاد می‌کند، به شرطی که نام و کد تکراری نباشد
     * @param Brand $brand
     * @return array|Brand
     */
    public function createBrand(Brand $brand): array|Brand {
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
     * @return bool
     */
    public function updateBrand(int $id, stdClass $data): bool {
        $brand = new Brand();
        $brand->id = $id;
        $brand->name = $data->name;
        $brand->code = $data->code;
        $brand->category_id = $data->category_id;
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