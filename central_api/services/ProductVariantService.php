<?php
/**
 * ProductVariantService
 * 
 * این سرویس به عنوان لایه منطق کسب‌وکار برای جستجوی تنوع محصولات عمل می‌کند.
 * در آینده می‌توان منطق‌های پیچیده‌تری مانند اعتبارسنجی فیلترها را به آن اضافه کرد.
 */

require_once __DIR__ . '/../repositories/ProductVariantRepository.php';

class ProductVariantService {
    private ProductVariantRepository $productVariantRepository;

    public function __construct($db) {
        $this->productVariantRepository = new ProductVariantRepository($db);
    }

    /**
     * متد اصلی برای جستجوی تنوع محصولات
     * @param array $filters پارامترهای دریافت شده از URL
     * @return array
     */
    public function searchVariants(array $filters): array {
        // در اینجا می‌توان فیلترها را قبل از ارسال به ریپازیتوری اعتبارسنجی یا پاک‌سازی کرد
        return $this->productVariantRepository->search($filters);
    }
}
?>