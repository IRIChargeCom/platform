<?php
// services/ModelService.php

require_once __DIR__ . '/../repositories/ModelRepository.php';
require_once __DIR__ . '/../models/Model.php';
require_once __DIR__ . '/CategoryService.php';

class ModelService {
    private ModelRepository $modelRepository;
    private CategoryService $categoryService;

    public function __construct($db) {
        $this->modelRepository = new ModelRepository($db);
        $this->categoryService = new CategoryService($db);
    }

    /**
     * یک مدل خاص را با شناسه آن برمی‌گرداند
     * @param int $id
     * @return Model|null
     */
    public function getModelById(int $id): ?Model {
        return $this->modelRepository->findById($id);
    }

    /**
     * تمام مدل‌های مربوط به یک برند خاص را برمی‌گرداند
     * @param int $brand_id
     * @return array
     */
    public function getModelsByBrand(int $brand_id): array {
        return $this->modelRepository->findAllByBrand($brand_id);
    }

    /**
     * یک مدل را با ترکیب برند و کد مدل پیدا می‌کند
     * @param int $brand_id
     * @param int $code
     * @return Model|null
     */
    public function findModelByBrandAndCode(int $brand_id, int $code): ?Model {
        return $this->modelRepository->findByBrandAndCode($brand_id, $code);
    }

    /**
     * یک مدل جدید ایجاد می‌کند. اگر کد ارائه نشود، آن را به صورت خودکار تولید می‌کند.
     * @param Model $model
     * @return Model|null
     */
    public function createModel(Model $model): ?Model {
        // اگر کد مدل در ورودی مشخص نشده بود، آن را خودکار تولید کن
        if (empty($model->code)) {
            $lastCode = $this->modelRepository->findMaxCodeForBrand($model->brand_id);
            $model->code = $lastCode + 1;
        }

        // حالا شیء کامل شده را برای ذخیره به ریپازیتوری ارسال کن
        return $this->modelRepository->create($model);
    }

    /**
     * یک مدل موجود را آپدیت می‌کند
     * @param int $id
     * @param stdClass $data
     * @return bool
     */
    public function updateModel(int $id, stdClass $data): bool {
        // توجه: منطق کسب‌وکار برای جلوگیری از تغییر کد یا برند یک مدل می‌تواند اینجا اضافه شود
        $model = new Model();
        $model->id = $id;
        $model->name = $data->name;
        $model->brand_id = $data->brand_id;
        $model->code = $data->code;
        return $this->modelRepository->update($model);
    }

    /**
     * یک مدل را حذف می‌کند
     * @param int $id
     * @return bool
     */
    public function deleteModel(int $id): bool {
        return $this->modelRepository->delete($id);
    }

    /**
     * تمام مدل‌ها را برمی‌گرداند
     * @return array
     */
    public function getAllModels(): array {
        return $this->modelRepository->findAll();
    }

    /**
     * جدیدترین مدل‌ها را برمی‌گرداند
     * @param int $limit تعداد مدل‌های مورد نظر
     * @return array
     */
    public function getLatestModels(int $limit = 10): array {
        return $this->modelRepository->findLatest($limit);
    }

    /**
     * جستجوی مدل‌ها بر اساس نام
     * @param string $term عبارت جستجو
     * @param int|null $brandId شناسه برند (اختیاری)
     * @param int|null $categoryId شناسه دسته‌بندی (اختیاری)
     * @return array
     */
    public function searchModels(string $term, ?int $brandId = null, ?int $categoryId = null): array {
        $categoryFilter = $categoryId;
        if ($categoryId !== null && $categoryId > 0) {
            $categoryFilter = $this->categoryService->getCategoryIdsWithDescendants($categoryId);
        }
        return $this->modelRepository->search($term, $brandId, $categoryFilter);
    }
}
?>
