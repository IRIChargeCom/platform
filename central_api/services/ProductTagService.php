<?php
/**
 * ProductTagService
 * 
 * لایه منطق کسب‌وکار برای مدیریت ارتباط بین محصولات و تگ‌ها.
 */
require_once __DIR__ . '/../repositories/ProductTagRepository.php';

class ProductTagService {
    private ProductTagRepository $productTagRepository;

    public function __construct($db) {
        $this->productTagRepository = new ProductTagRepository($db);
    }

    public function getTagsForProduct(int $product_id): array {
        return $this->productTagRepository->findTagsByProductId($product_id);
    }

    public function syncProductTags(int $product_id, array $tag_ids): bool {
        // در اینجا می‌توان منطق اعتبارسنجی (مثلا چک کردن وجود داشتن تگ‌ها) را اضافه کرد
        return $this->productTagRepository->syncTagsForProduct($product_id, $tag_ids);
    }
}
?>