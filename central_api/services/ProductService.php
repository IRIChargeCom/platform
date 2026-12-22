<?php
/**
 * ProductService
 * 
 * این سرویس به عنوان ارکستراتور اصلی برای مدیریت محصولات عمل می‌کند.
 */

require_once __DIR__ . '/../repositories/ProductRepository.php';
require_once __DIR__ . '/../repositories/ProductVariantRepository.php';
require_once __DIR__ . '/../repositories/WarehouseRepository.php';
require_once __DIR__ . '/../repositories/ProductSyncQueueRepository.php';
require_once __DIR__ . '/../repositories/WooCommerceSyncQueueRepository.php';
require_once __DIR__ . '/../repositories/CategoryMappingRepository.php';
require_once __DIR__ . '/../repositories/AttributeMappingRepository.php';
require_once __DIR__ . '/../repositories/CategoryRepository.php';
require_once __DIR__ . '/../services/CategoryTagService.php';
require_once __DIR__ . '/../services/CategoryService.php';
require_once __DIR__ . '/../services/WooCategorySyncLogger.php';
require_once __DIR__ . '/../services/BrandService.php';
require_once __DIR__ . '/../services/ModelService.php';
require_once __DIR__ . '/../services/ColorService.php';
require_once __DIR__ . '/../services/InventoryService.php';
require_once __DIR__ . '/../services/AtpCalculator.php';
require_once __DIR__ . '/../services/SkuGeneratorService.php';
require_once __DIR__ . '/../services/ProductNameService.php';
require_once __DIR__ . '/WooCommerceService.php';
require_once __DIR__ . '/ActivityLogger.php';
require_once __DIR__ . '/TelegramProductService.php';

class ProductService {
    /*
     * WooCommerce Variation-ID lookup diagnostics.
     * Set this to true temporarily when investigating why a missing local
     * Variation ID cannot be found in WooCommerce. Detailed events are appended
     * to central_api/logs/woo_variation_id_lookup.log (one JSON record per line).
     * Set it back to false after diagnosis to prevent log growth.
     * API credentials are never written to this diagnostic file.
     */
    private static bool $wooVariationIdLookupDebug = true;
    private static string $wooVariationIdLookupLogFile = __DIR__ . '/../logs/woo_variation_id_lookup.log';

    private PDO $db;
    private BrandService $brandService;
    private ModelService $modelService;
    private ColorService $colorService;
    private InventoryService $inventoryService;
    private ProductRepository $productRepository;
    private ProductVariantRepository $productVariantRepository;
    private WarehouseRepository $warehouseRepository;
    private SkuGeneratorService $skuGeneratorService;
    private ProductNameService $productNameService;
    private ProductSyncQueueRepository $productSyncQueueRepository;
    private WooCommerceSyncQueueRepository $wooCommerceSyncQueueRepository;
    private CategoryMappingRepository $categoryMappingRepository;
    private AttributeMappingRepository $attributeMappingRepository;
    private CategoryRepository $categoryRepository;
    private CategoryService $categoryService;
    private CategoryTagService $categoryTagService;
    private WooCategorySyncLogger $wooCategoryLogger;
    private TelegramProductService $telegramService;
    private $queueRepository; // Alias
    private $logger;
	private $wooCommerceService;
    private ?array $wooGlobalAttributesCache = null;


    public function __construct($db) {
        $this->db = $db;
        $this->brandService = new BrandService($db);
        $this->modelService = new ModelService($db);
        $this->colorService = new ColorService($db);
        $this->inventoryService = new InventoryService($db);
        $this->productRepository = new ProductRepository($db);
        $this->productVariantRepository = new ProductVariantRepository($db);
        $this->warehouseRepository = new WarehouseRepository($db);
        $this->skuGeneratorService = new SkuGeneratorService($db);
        $this->productNameService = new ProductNameService($db);
        $this->productSyncQueueRepository = new ProductSyncQueueRepository($db);
        $this->wooCommerceSyncQueueRepository = new WooCommerceSyncQueueRepository($db);
        $this->categoryMappingRepository = new CategoryMappingRepository($db);
        $this->attributeMappingRepository = new AttributeMappingRepository($db);
        $this->categoryRepository = new CategoryRepository($db);
        $this->categoryService = new CategoryService($db);
        $this->categoryTagService = new CategoryTagService($db);
        $this->wooCategoryLogger = new WooCategorySyncLogger($db);
        $this->telegramService = new TelegramProductService($db);
        $this->queueRepository = $this->productSyncQueueRepository;
        $this->logger = new ActivityLogger();
		$this->wooCommerceService = new WooCommerceService(
			WOOCOMMERCE_API_URL,
			WOOCOMMERCE_CONSUMER_KEY,
			WOOCOMMERCE_CONSUMER_SECRET
		);

    }

    /**
     * Append a structured diagnostic record when Variation-ID lookup logging is enabled.
     */
    private function logWooVariationIdLookup(string $event, array $context = []): void
    {
        if (!self::$wooVariationIdLookupDebug) {
            return;
        }

        $directory = dirname(self::$wooVariationIdLookupLogFile);
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            return;
        }

        $record = array_merge([
            'timestamp' => date('Y-m-d H:i:s'),
            'event' => $event,
        ], $context);

        $json = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($json)) {
            @file_put_contents(self::$wooVariationIdLookupLogFile, $json . PHP_EOL, FILE_APPEND | LOCK_EX);
        }
    }

    /**
     * محصولات در انتظار همگام‌سازی را برای مامور محلی فراهم می‌کند.
     */
    public function getProductsForSync(int $limit = 100): array {
        $this->db->beginTransaction();
        try {
            $products = $this->productVariantRepository->findPendingSyncProducts($limit);
            $this->db->commit();
            return $products;
        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function updateProductSyncStatus(string $sku, int $itemCode, string $status): bool {
        return $this->productVariantRepository->updateSyncStatusAndItemCode($sku, $itemCode, $status);
    }

    public function cancelQueueItem(int $id): bool {
        $this->db->beginTransaction();
        try {
            $item = $this->productSyncQueueRepository->findById($id);
            if (!$item) {
                throw new Exception("Queue item not found.");
            }

            if ($item['task_type'] === 'PENDING_STOCK_ADJUSTMENT' || $item['task_type'] === 'FAILED') {
                $payload = json_decode($item['payload'], true);
                if (isset($payload['quantity']) && isset($payload['is_delta'])) {
                    $sku = $item['sku'];
                    $warehouseId = (int)($payload['primary_warehouse_id'] ?? 1);
                    $quantity = (float)$payload['quantity'];
                    $isDelta = (bool)$payload['is_delta'];

                    if ($isDelta) {
                        $reverseDelta = -1 * $quantity;
                        $this->inventoryService->adjustStock($sku, $warehouseId, $reverseDelta, "Rollback of Queue Item #{$id}", null, true);
                        error_log("Rolled back stock for Queue Item #{$id}: SKU {$sku}, Delta {$reverseDelta}");
                    }
                }
            }

            $result = $this->productSyncQueueRepository->deleteItem($id);
            $this->db->commit();
            return $result;

        } catch (Exception $e) {
            $this->db->rollBack();
            error_log("Error cancelling queue item #{$id}: " . $e->getMessage());
            return false;
        }
    }

    public function deleteProductFromSyncQueue(string $sku): bool {
        return $this->productSyncQueueRepository->deleteItemBySku($sku);
    }

    public function getProductsForLocalPull(int $limit = 50): array {
        return $this->queueRepository->getAndMarkPendingItems($limit, 'SYNCING', true);
    }

    public function finalizeSuccessfulSync(string $sku, ?int $itemCode, ?string $successMessage = null, ?int $queueId = null): bool {
        $this->db->beginTransaction();
        try {
            if ($itemCode !== null) {
                $this->productVariantRepository->updateSyncStatusAndItemCode($sku, $itemCode, 'SYNCED');
            }
            // ⚠️ یادداشت: updateLatestMovementReference از اینجا حذف شد.
            //   آپدیت reference_id روی آخرین رکورد inventory_movements باعث می‌شد
            //   هر بار که مامور محلی سند جدیدی ثبت می‌کند، شماره سند قدیمی رکوردهای
            //   قبلی نیز تغییر کند (باگ: رکورد سند ۷۴ شماره سند ۷۵ می‌گرفت).
            //   شماره سند توسط مامور محلی خودش در لاگ‌های events_log/product_sync_queue ثبت می‌شود.
            if ($queueId !== null && $queueId > 0) {
                $this->productSyncQueueRepository->deleteItem($queueId);
            } else {
                $this->productSyncQueueRepository->deleteItemBySku($sku);
            }
            $this->db->commit();
            return true;
        } catch (Exception $e) {
            $this->db->rollBack();
            error_log("Error in finalizeSuccessfulSync for SKU {" . $sku . "}: " . $e->getMessage());
            return false;
        }
    }

    public function searchProducts(array $filters, int $limit = 100, int $offset = 0, array $allowed_category_ids = []): array {
        if (!empty($filters['category_id'])) {
            $filters['category_ids'] = $this->categoryService->getCategoryIdsWithDescendants((int)$filters['category_id']);
            unset($filters['category_id']);
        }
        if (!empty($allowed_category_ids)) {
            $allowed_category_ids = $this->categoryService->expandCategoryIdsWithDescendants($allowed_category_ids);
        }
        $rows = $this->productVariantRepository->search($filters, $limit, $offset, $allowed_category_ids);
        foreach ($rows as &$row) {
            $invRows = [];
            if (!empty($row['inventory'])) {
                $decoded = json_decode((string)$row['inventory'], true);
                if (is_array($decoded)) {
                    $invRows = $decoded;
                }
            }
            $atp = AtpCalculator::calculateFromInventoryRows($invRows);
            $row['online_atp'] = $atp['online_atp'];
            $row['wh1_raw'] = $atp['wh1_raw'];
            $row['wh2_raw'] = $atp['wh2_raw'];
            $row['wh1_avail'] = $atp['wh1_avail'];
            $row['wh2_safe'] = $atp['wh2_safe'];
        }
        unset($row);
        return $rows;
    }

    /**
     * Update a Parent Product from the Product Editor.
     * Brand and Model are immutable. Category may only move inside the current root category.
     */
    private function normalizeCustomSpecs(mixed $raw): ?string {
        if ($raw === null) return null;
        $arr = null;
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '') return null;
            $decoded = json_decode($trimmed, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) return null;
            $arr = $decoded;
        } elseif (is_array($raw) || is_object($raw)) {
            $arr = (array)$raw;
        } else {
            return null;
        }
        $clean = [];
        foreach ($arr as $k => $v) {
            $key = trim((string)$k);
            if ($key === '') continue;
            if (is_array($v)) {
                $filtered = array_values(array_unique(array_filter(array_map(fn($x) => trim((string)$x), $v), fn($x) => $x !== '')));
                if (!empty($filtered)) $clean[$key] = $filtered;
            } else {
                $val = trim((string)$v);
                if ($val !== '') $clean[$key] = $val;
            }
        }
        if (empty($clean)) return null;
        $encoded = json_encode($clean, JSON_UNESCAPED_UNICODE);
        return $encoded !== false ? $encoded : null;
    }

    private function normalizeMultiValueField(mixed $raw): ?string {
        if ($raw === null) return null;
        if (is_array($raw)) {
            $items = array_values(array_unique(array_filter(array_map(fn($x) => trim((string)$x), $raw), fn($x) => $x !== '')));
            return !empty($items) ? implode(', ', $items) : null;
        }
        $str = trim((string)$raw);
        if ($str === '') return null;
        $parts = preg_split('/[,،]+/u', $str) ?: [];
        $items = array_values(array_unique(array_filter(array_map('trim', $parts), fn($x) => $x !== '')));
        return !empty($items) ? implode(', ', $items) : null;
    }

    public function updateParentForEditor(array $data): array {
        $productId = (int)($data['parent_product_id'] ?? 0);
        $referenceSku = trim((string)($data['reference_sku'] ?? ''));
        $newCategoryId = (int)($data['category_id'] ?? 0);

        if ($productId <= 0 || $referenceSku === '' || $newCategoryId <= 0) {
            throw new InvalidArgumentException("اطلاعات لازم برای ویرایش والد کامل نیست.");
        }

        $referenceVariant = $this->productVariantRepository->findBySku($referenceSku);
        if (!$referenceVariant) {
            throw new InvalidArgumentException("SKU مرجع برای ویرایش پیدا نشد.");
        }
        if ((int)$referenceVariant['product_id'] !== $productId) {
            throw new InvalidArgumentException("SKU انتخاب‌شده به والد ارسالی تعلق ندارد.");
        }

        $parent = $this->productRepository->findById($productId);
        if (!$parent) {
            throw new InvalidArgumentException("محصول اصلی مورد نظر یافت نشد.");
        }

        if (isset($data['brand_id']) && (int)$data['brand_id'] !== (int)$parent['brand_id']) {
            throw new InvalidArgumentException("برند در حالت ویرایش قابل تغییر نیست.");
        }
        if (isset($data['model_id']) && (int)$data['model_id'] !== (int)$parent['model_id']) {
            throw new InvalidArgumentException("مدل در حالت ویرایش قابل تغییر نیست.");
        }

        $currentCategoryId = (int)$parent['category_id'];
        $currentRootId = $this->resolveRootCategoryId($currentCategoryId);
        $newRootId = $this->resolveRootCategoryId($newCategoryId);

        if ($currentRootId === null || $newRootId === null || $currentRootId !== $newRootId) {
            throw new InvalidArgumentException("دسته‌بندی جدید باید زیرمجموعه همان دسته اصلی فعلی باشد.");
        }

        $description = array_key_exists('description', $data)
            ? (string)$data['description']
            : ($parent['description'] ?? '');

        $hasCustomSpecs = array_key_exists('custom_specs', $data);
        $customSpecs = $hasCustomSpecs ? $this->normalizeCustomSpecs($data['custom_specs']) : null;

        if (!$this->productRepository->updateProductForEditor(
            $productId,
            $newCategoryId,
            $description,
            $customSpecs,
            $hasCustomSpecs
        )) {
            throw new Exception("به‌روزرسانی اطلاعات والد انجام نشد.");
        }

        return [
            'success' => true,
            'scope' => 'parent',
            'product_id' => $productId
        ];
    }

    /**
     * Update only Variant-level fields. SKU identity fields are never changed.
     */
    public function updateVariantForEditor(array $data): array {
        $sku = trim((string)($data['sku'] ?? ''));
        $productId = (int)($data['parent_product_id'] ?? 0);

        if ($sku === '' || $productId <= 0) {
            throw new InvalidArgumentException("اطلاعات لازم برای ویرایش متغیر کامل نیست.");
        }

        $variant = $this->productVariantRepository->findBySku($sku);
        if (!$variant) {
            throw new InvalidArgumentException("SKU متغیر مورد نظر یافت نشد.");
        }

        if ((int)$variant['product_id'] !== $productId) {
            throw new InvalidArgumentException("این متغیر متعلق به والد انتخاب‌شده نیست.");
        }

        $parent = $this->productRepository->findById($productId);
        if (!$parent) {
            throw new InvalidArgumentException("والد متغیر مورد نظر یافت نشد.");
        }

        if (isset($data['brand_id']) && (int)$data['brand_id'] !== (int)$parent['brand_id']) {
            throw new InvalidArgumentException("برند قابل تغییر نیست.");
        }
        if (isset($data['model_id']) && (int)$data['model_id'] !== (int)$parent['model_id']) {
            throw new InvalidArgumentException("مدل قابل تغییر نیست.");
        }
        if (isset($data['color_id']) && (int)$data['color_id'] !== (int)$variant['color_id']) {
            throw new InvalidArgumentException("رنگ متغیر از این مسیر قابل تغییر نیست.");
        }
        if (isset($data['size']) && (string)$data['size'] !== (string)$variant['size']) {
            throw new InvalidArgumentException("سایز متغیر از این مسیر قابل تغییر نیست.");
        }

        $purchasePrice = (float)($data['purchase_price'] ?? $variant['purchase_price'] ?? 0);
        $sellingPrice = (float)($data['base_selling_price'] ?? $variant['base_selling_price'] ?? 0);
        if ($purchasePrice > 0 && $sellingPrice > 0 && $sellingPrice < $purchasePrice) {
            throw new InvalidArgumentException("قیمت فروش نمی‌تواند کمتر از قیمت خرید باشد.");
        }

        $fields = [
            'ItemCode' => !empty($data['ItemCode']) ? (int)$data['ItemCode'] : null,
            'purchase_price' => $purchasePrice,
            'base_selling_price' => $sellingPrice,
            'wholesale_selling_price' => (float)($data['wholesale_selling_price'] ?? $variant['wholesale_selling_price'] ?? 0),
            'sales_type' => $data['sales_type'] ?? ($variant['sales_type'] ?? 'RETAIL'),
            'gender' => array_key_exists('gender', $data) ? $this->normalizeMultiValueField($data['gender']) : ($variant['gender'] ?? null),
            'age_group' => array_key_exists('age_group', $data) ? $this->normalizeMultiValueField($data['age_group']) : ($variant['age_group'] ?? null),
            'pack_size' => max(1, (int)($data['pack_size'] ?? $variant['pack_size'] ?? 1)),
            'default_accounting_warehouse_id' => !empty($data['default_accounting_warehouse_id'])
                ? (int)$data['default_accounting_warehouse_id']
                : null,
            'secondary_accounting_warehouse_id' => !empty($data['secondary_accounting_warehouse_id'])
                ? (int)$data['secondary_accounting_warehouse_id']
                : null,
            'sync_status' => !empty($data['ItemCode']) ? 'SYNCED' : ($variant['sync_status'] ?? 'NOT_APPLICABLE')
        ];

        // Allow manual editing of full_name / accounting_name without altering legacy NULLs when omitted
        if (array_key_exists('full_name', $data) && trim((string)$data['full_name']) !== '') {
            $fields['full_name'] = trim((string)$data['full_name']);
        }
        if (array_key_exists('accounting_name', $data)) {
            $rawAcc = trim((string)$data['accounting_name']);
            if ($rawAcc === '') {
                $fields['accounting_name'] = null;
            } else {
                if (mb_strlen($rawAcc, 'UTF-8') > ProductNameService::MAX_BERELIAN_LENGTH) {
                    throw new InvalidArgumentException("نام برلیان نمی‌تواند بیش از ۵۰ کاراکتر باشد.");
                }
                $fields['accounting_name'] = ProductNameService::sanitizeAccountingName($rawAcc);
            }
        }

        if (!$this->productVariantRepository->updateForEditor($sku, $fields)) {
            throw new Exception("به‌روزرسانی متغیر انجام نشد.");
        }

        return [
            'success' => true,
            'scope' => 'variant',
            'sku' => $sku,
            'product_id' => $productId
        ];
    }

    private function resolveRootCategoryId(int $categoryId): ?int {
        $current = $this->categoryRepository->findById($categoryId);
        $guard = 0;

        while ($current && $guard < 100) {
            $currentId = (int)$current['id'];
            if ($current['parent_id'] === null || (int)$current['parent_id'] === 0) {
                return $currentId;
            }
            $current = $this->categoryRepository->findById((int)$current['parent_id']);
            $guard++;
        }

        return null;
    }

    public function importProductsBatch(array $productsData): array {
        $successCount = 0;
        $failCount = 0;
        $errors = [];
        $createdSkus = [];

        $this->db->beginTransaction();
        try {
            error_log("TRANSACTION_DEBUG: ProductService::importProductsBatch - BEGIN Transaction");
            foreach ($productsData as $productData) {
                try {
                    $productData = (array)$productData;

                    $purchasePrice = (float)($productData['purchase_price'] ?? 0);
                    $sellingPrice = (float)($productData['base_selling_price'] ?? 0);
                    if ($purchasePrice > 0 && $sellingPrice > 0 && $sellingPrice < $purchasePrice) {
                        throw new InvalidArgumentException("قیمت فروش [{$sellingPrice}] نمی‌تواند کمتر از قیمت خرید [{$purchasePrice}] باشد.");
                    }

                    $category_id = (int)($productData['category_id'] ?? 1);

                    if (empty($productData['sku'])) {
                        if (empty($productData['brand_id']) || empty($productData['model_id']) || empty($productData['color_id']) || !isset($productData['size'])) {
                            throw new InvalidArgumentException("برای تولید خودکار SKU، برند، مدل، رنگ و سایز الزامی است.");
                        }
                        $productData['sku'] = $this->skuGeneratorService->generateSku($category_id, (int)$productData['brand_id'], (int)$productData['model_id'], (int)$productData['color_id'], $productData['size']);
                    } else {
                        $codes = $this->parseSku($productData['sku']);
                        $brand = $this->findOrCreateBrandByCode($codes['brand_code'], $productData['brand_name'] ?? 'نامشخص', $category_id);
                        $model = $this->findOrCreateModel($brand->id, (int)$codes['model_code'], $productData['model_name'] ?? 'نامشخص');
                        $color = $this->findOrCreateColorByCode((int)$codes['color_code'], $productData['color_name'] ?? 'نامشخص');
                        $productData['brand_id'] = $brand->id;
                        $productData['model_id'] = $model->id;
                        $productData['color_id'] = $color->id;
                    }

                    $productId = $this->productRepository->findOrCreate(
                        (int)$productData['brand_id'], 
                        (int)$productData['model_id'], 
                        $category_id,
                        $productData['sales_type'] ?? 'RETAIL',
                        (bool)($productData['is_variable'] ?? false),
                        $productData['description'] ?? null,
                        isset($productData['custom_specs']) ? $this->normalizeCustomSpecs($productData['custom_specs']) : null
                    );
                    
                    $syncStatus = 'NOT_APPLICABLE';
                    if (empty($productData['item_code'])) {
                        $syncStatus = 'PENDING_SYNC';
                    } else {
                        $syncStatus = 'SYNCED';
                    }

                    // --- Dual Naming: SEO Full Name (WooCommerce/Pachin) + Berelian Accounting Name (<=50 chars) ---
                    $isLegacyCat = $this->productNameService->isLegacyCategory($category_id);
                    $providedFullName = isset($productData['full_name']) ? trim((string)$productData['full_name']) : '';
                    $providedAccountingName = array_key_exists('accounting_name', $productData) && $productData['accounting_name'] !== null
                        ? trim((string)$productData['accounting_name'])
                        : '';

                    $nameParams = [
                        'category_id' => $category_id,
                        'brand_id' => !empty($productData['brand_id']) ? (int)$productData['brand_id'] : null,
                        'model_id' => !empty($productData['model_id']) ? (int)$productData['model_id'] : null,
                        'color_id' => !empty($productData['color_id']) ? (int)$productData['color_id'] : null,
                        'size' => (string)($productData['size'] ?? ''),
                    ];
                    if (isset($productData['brand_name'])) $nameParams['brand_name'] = $productData['brand_name'];
                    if (isset($productData['brand_short_name'])) $nameParams['brand_short_name'] = $productData['brand_short_name'];
                    if (isset($productData['show_in_title'])) $nameParams['show_in_title'] = (int)$productData['show_in_title'];
                    if (isset($productData['model_name'])) $nameParams['model_name'] = $productData['model_name'];
                    if (isset($productData['color_name'])) $nameParams['color_name'] = $productData['color_name'];
                    if (isset($productData['extra_specs'])) $nameParams['extra_specs'] = $productData['extra_specs'];

                    if ($providedFullName === '') {
                        $seoFullName = $this->productNameService->buildSeoName($nameParams);
                    } else {
                        $seoFullName = $providedFullName;
                    }

                    if ($providedAccountingName !== '') {
                        $accountingName = ProductNameService::sanitizeAccountingName($providedAccountingName);
                    } elseif (!$isLegacyCat) {
                        $accountingName = $this->productNameService->buildBerelianName($nameParams);
                    } else {
                        // خط قرمز: برای محصولات قدیمی در صورت عدم ارسال صریح نام برلیان، NULL بماند تا fallback شود
                        $accountingName = null;
                    }

                    $productData['full_name'] = $seoFullName;
                    $productData['accounting_name'] = $accountingName;

                    $variant = new ProductVariant();
                    $variant->sku = $productData['sku'];
                    $variant->ItemCode = !empty($productData['item_code']) ? (int)$productData['item_code'] : null;
                    $variant->sync_status = $syncStatus;
                    $variant->product_id = $productId;
                    $variant->color_id = (int)$productData['color_id'];
                    $variant->size = $productData['size'];
                    $variant->full_name = $seoFullName;
                    $variant->accounting_name = $accountingName;
                    $variant->purchase_price = $purchasePrice;
                    $variant->base_selling_price = $sellingPrice;
                    $variant->wholesale_selling_price = (float)($productData['wholesale_selling_price'] ?? 0);
                    $variant->sales_type = $productData['sales_type'] ?? 'RETAIL';
                    $variant->gender = $this->normalizeMultiValueField($productData['gender'] ?? null);
                    $variant->age_group = $this->normalizeMultiValueField($productData['age_group'] ?? null);
                    $variant->pack_size = (int)($productData['pack_size'] ?? 1);
                    $variant->initial_stock = (int)($productData['initial_stock'] ?? 0);
                    $variant->default_accounting_warehouse_id = !empty($productData['default_accounting_warehouse_id']) ? (int)$productData['default_accounting_warehouse_id'] : null;
                    $variant->secondary_accounting_warehouse_id = !empty($productData['secondary_accounting_warehouse_id']) ? (int)$productData['secondary_accounting_warehouse_id'] : null;
                    
                    $this->productVariantRepository->createOrUpdate($variant);
                    $createdSkus[] = ['sku' => $variant->sku];

                    // Berelian queue: accounting_name ?: full_name (<=50 chars; legacy NULL falls back to full_name)
                    $berelianPayload = (array)$productData;
                    $berelianPayload['full_name'] = !empty($accountingName) ? $accountingName : $seoFullName;
                    $berelianPayload['accounting_name'] = $accountingName;
                    $berelianPayload['seo_name'] = $seoFullName;

                    if (empty($productData['item_code'])) {
                        $this->productSyncQueueRepository->enqueueOrUpdateProduct($variant->sku, $berelianPayload, 'PENDING_CREATE');
                    } else {
                        $this->productSyncQueueRepository->enqueueOrUpdateProduct($variant->sku, $berelianPayload, 'PENDING_UPDATE');
                    }

                    // WooCommerce queue: always keep full SEO name
                    $wooPayload = (array)$productData;
                    $wooPayload['full_name'] = $seoFullName;
                    $this->wooCommerceSyncQueueRepository->enqueueProduct($variant->sku, $wooPayload);

                    if (isset($productData['initial_stock']) && is_numeric($productData['initial_stock']) && (int)$productData['initial_stock'] > 0) {
                        $initial_quantity = (int)$productData['initial_stock'];
                        $default_warehouse_id = !empty($productData['default_accounting_warehouse_id']) ? (int)$productData['default_accounting_warehouse_id'] : 2;
                        $this->inventoryService->setStock($variant->sku, $default_warehouse_id, $initial_quantity, 'Initial Creation', true);
                    }

                    if (isset($productData['initial_stock_secondary']) && is_numeric($productData['initial_stock_secondary']) && (int)$productData['initial_stock_secondary'] > 0) {
                        $sec_quantity = (int)$productData['initial_stock_secondary'];
                        $sec_warehouse_id = !empty($productData['secondary_accounting_warehouse_id']) ? (int)$productData['secondary_accounting_warehouse_id'] : null;
                        
                        if ($sec_warehouse_id) {
                            $this->inventoryService->setStock($variant->sku, $sec_warehouse_id, $sec_quantity, 'Initial Creation (Secondary)', true);
                        }
                    }

                    $successCount++;

                } catch (Exception $e) {
                    $failCount++;
                    $sku_for_error = $productData['sku'] ?? ($productData['full_name'] ?? 'محصول ناشناس');
                    $errors[] = "محصول: [{$sku_for_error}] | خطا: " . $e->getMessage();
                }
            }

            if ($failCount > 0) {
                $logFile = $this->logErrors($errors, count($productsData));
                throw new Exception("عملیات با خطا مواجه شد. هیچ محصولی ثبت نشد. جزئیات در فایل لاگ ذخیره شد: " . basename($logFile));
            }

            error_log("TRANSACTION_DEBUG: ProductService::importProductsBatch - COMMIT Transaction");
            $this->db->commit();
            
            $this->logger->log('product_import_batch', "وارد کردن دسته‌ای {$successCount} محصول موفق.", null, null);

            error_log("DEBUG: importProductsBatch - Returning: " . print_r(['success' => true, 'total' => count($productsData), 'processed' => $successCount, 'failed' => $failCount, 'errors' => $errors], true));
            return ['success' => true, 'total' => count($productsData), 'processed' => $successCount, 'failed' => $failCount, 'errors' => $errors, 'created_skus' => $createdSkus];

        } catch (Exception $e) {
            error_log("TRANSACTION_DEBUG: ProductService::importProductsBatch - ROLLBACK Transaction");
            $this->db->rollBack();
            return ['success' => false, 'error' => $e->getMessage(), 'details' => $errors];
        }
    }

    private function logErrors(array $errors, int $totalCount): string {
        $logDir = __DIR__ . '/../logs';
        if (!is_dir($logDir)) mkdir($logDir, 0755, true);
        $logFile = $logDir . '/import_error_' . date('Y-m-d_H-i-s') . '.log';
        $logContent = "Product import failed on " . date('Y-m-d H:i:s') . "\n";
        $logContent .= "Total items: {$totalCount}, Failed items: " . count($errors) . "\n";
        $logContent .= "=====================================================\n";
        foreach ($errors as $error) $logContent .= $error . "\n";
        file_put_contents($logFile, $logContent);
        return $logFile;
    }

    private function parseSku(string $sku): array {
        $parts = explode('-', $sku);
        if (count($parts) < 4) {
            throw new InvalidArgumentException("فرمت SKU نامعتبر: " . $sku);
        }
        if (count($parts) >= 5 && !$this->brandService->brandRepository->findByCode($parts[0]) && is_numeric($parts[2]) && is_numeric($parts[3])) {
            return [
                'category_code' => $parts[0],
                'brand_code'    => $parts[1],
                'model_code'    => $parts[2],
                'color_code'    => $parts[3],
                'size'          => implode('-', array_slice($parts, 4))
            ];
        }
        return [
            'category_code' => null,
            'brand_code'    => $parts[0],
            'model_code'    => $parts[1],
            'color_code'    => $parts[2],
            'size'          => implode('-', array_slice($parts, 3))
        ];
    }

    private function findOrCreateBrandByCode(string $code, string $name, int $category_id): Brand {
        $brand = $this->brandService->brandRepository->findByCode($code);
        if ($brand) {
            $brandObj = new Brand();
            $brandObj->id = (int)$brand['id']; $brandObj->name = $brand['name']; $brandObj->code = $brand['code']; $brandObj->category_id = (int)$brand['category_id'];
            return $brandObj;
        }
        $newBrand = new Brand();
        $newBrand->name = $name; $newBrand->code = $code; $newBrand->category_id = $category_id;
        $createdBrand = $this->brandService->createBrand($newBrand);
        if ($createdBrand instanceof Brand) return $createdBrand;
        throw new Exception("امکان ایجاد برند وجود نداشت: " . $name);
    }

    private function findOrCreateModel(int $brand_id, int $code, string $name): Model {
        $model = $this->modelService->findModelByBrandAndCode($brand_id, $code);
        if ($model) return $model;
        $newModel = new Model();
        $newModel->brand_id = $brand_id; $newModel->name = $name; $newModel->code = $code;
        return $this->modelService->createModel($newModel);
    }

    private function findOrCreateColorByCode(int $code, string $name): Color {
        $color = $this->colorService->findColorByCode($code);
        if ($color) return $color;
        $newColor = new Color();
        $newColor->name = $name; $newColor->code = $code;
        $createdColor = $this->colorService->createColor($newColor);
        if ($createdColor instanceof Color) return $createdColor;
        throw new Exception("امکان ایجاد رنگ وجود نداشت: " . $name);
    }

    public function processProductSyncQueue(string $localApiUrl, string $localApiKey, int $limit = 10): array {
        $processedCount = 0;
        $successCount = 0;
        $failedCount = 0;
        $errors = [];

        echo "CRON: processProductSyncQueue: Fetching queued items...\n";
        $queuedItems = $this->productSyncQueueRepository->getAndMarkPendingItems($limit, 'SYNCING');

        if (empty($queuedItems)) {
            echo "CRON: processProductSyncQueue: No pending items found.\n";
            return ['processed' => 0, 'success' => 0, 'failed' => 0, 'errors' => []];
        }

        echo "CRON: processProductSyncQueue: Found " . count($queuedItems) . " items. Processing...\n";
        foreach ($queuedItems as $item) {
            $processedCount++;
            $this->db->beginTransaction();
            try {
                $payload = json_decode($item['payload'], true);
                if ($payload === null) {
                    throw new Exception("Invalid JSON payload in queue item ID: {$item['id']}");
                }

                $endpoint = '';
                $postData = [];
                
                $taskType = $item['original_status']; 
                
                // --- Warehouse Linking Check ---
                // Determine the relevant warehouse ID for this task
                $targetWarehouseId = null;
                if ($taskType === 'PENDING_STOCK_ADJUSTMENT') {
                    $targetWarehouseId = $payload['primary_warehouse_id'] ?? null;
                } else {
                    // For product sync (CREATE/UPDATE), check default accounting warehouse
                    $targetWarehouseId = $payload['default_accounting_warehouse_id'] ?? null;
                }

                // If we have a warehouse ID, check if it is linked to accounting
                if ($targetWarehouseId) {
                    $isLinked = $this->warehouseRepository->isLinkedToAccounting((int)$targetWarehouseId);
                    if (!$isLinked) {
                        echo "CRON: processProductSyncQueue: Warehouse ID {$targetWarehouseId} is NOT linked to accounting. Skipping sync for SKU {$item['sku']}.\n";
                        // Mark as successful (removed from queue) because it shouldn't be sent to accounting
                        $this->productSyncQueueRepository->deleteItem($item['id']);
                        $this->db->commit(); // Commit deletion
                        $processedCount++;
                        $successCount++; // Count as success logic-wise
                        continue; // Skip to next item
                    }
                }
                // -------------------------------

                switch ($taskType) {
                    case 'PENDING_STOCK_ADJUSTMENT':
                        echo "CRON: processProductSyncQueue: Processing stock adjustment for SKU {$item['sku']}.\n";
                        $endpoint = '/api/adjust-stock';
                        
                        // Check for Bulk Entry (items array in payload)
                        if (isset($payload['items']) && is_array($payload['items'])) {
                            // Bulk Mode: Pass the whole structure expected by the updated Agent
                            $postData = [
                                'primary_warehouse_id' => $payload['primary_warehouse_id'] ?? 0,
                                'secondary_warehouse_id' => $payload['secondary_warehouse_id'] ?? null,
                                'allow_secondary_consumption' => $payload['allow_secondary_consumption'] ?? false,
                                'comment' => $payload['comment'] ?? 'Bulk adjustment',
                                'adjustment_type' => $payload['adjustment_type'] ?? 'stock_adjustment',
                                'items' => $payload['items'] // List of {sku, quantity, purchase_price}
                            ];
                        } else {
                            // Single Item Mode (Backward Compatibility)
                            $postData = [
                                'sku' => $item['sku'],
                                'primary_warehouse_id' => $payload['primary_warehouse_id'] ?? 0,
                                'secondary_warehouse_id' => $payload['secondary_warehouse_id'] ?? null,
                                'allow_secondary_consumption' => $payload['allow_secondary_consumption'] ?? false,
                                'quantity' => $payload['quantity'] ?? 0,
                                'reason' => $payload['comment'] ?? 'Manual adjustment from Pachin UI',
                                'adjustment_type' => $payload['adjustment_type'] ?? 'stock_adjustment',
                                'purchase_price' => $payload['purchase_price'] ?? 0
                            ];
                        }
                        break;
                    
                    default: 
                        echo "CRON: processProductSyncQueue: Processing product sync for SKU {$item['sku']}.\n";
                        $endpoint = '/api/sync-product';
                        $postData = $payload;
                        break;
                }

                echo "CRON: processProductSyncQueue: Sending SKU {$item['sku']} to Local API endpoint: {$endpoint}...\n";
                
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $localApiUrl . $endpoint);
                curl_setopt($ch, CURLOPT_POST, 1);
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($postData));
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_HTTPHEADER, [
                    'Content-Type: application/json',
                    'X-API-KEY: ' . $localApiKey
                ]);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);

                $response = curl_exec($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlError = curl_error($ch);
                curl_close($ch);

                echo "CRON: processProductSyncQueue: cURL executed. HTTP Code: {$httpCode}, cURL Error: {$curlError}\n";

                if ($curlError) {
                    throw new Exception("cURL Error: " . $curlError);
                }

                if ($httpCode >= 200 && $httpCode < 300) {
                    echo "CRON: processProductSyncQueue: Local API call successful for SKU {$item['sku']}. Deleting item from queue.\n";
                    $this->productSyncQueueRepository->deleteItem($item['id']);
                    $successCount++;

                } else {
                    $errorResponse = json_decode($response, true);
                    $errorMessage = $errorResponse['message'] ?? "Unknown error from Local API (HTTP Code: {$httpCode})";
                    throw new Exception($errorMessage);
                }
                
                $this->db->commit();

            } catch (Exception $e) {
                $this->db->rollBack();
                echo "CRON: processProductSyncQueue: Exception in loop for SKU {$item['sku']}: " . $e->getMessage() . "\n";
                $this->productSyncQueueRepository->updateItemStatus($item['id'], 'FAILED', $e->getMessage());
                $failedCount++;
                $errors[] = "SKU: {$item['sku']}, Error: {$e->getMessage()}";
            }
        }

        echo "CRON: processProductSyncQueue: Finished processing items.\n";
        return [
            'processed' => $processedCount,
            'success' => $successCount,
            'failed' => $failedCount,
            'errors' => $errors
        ];
    }

    public function processWooCommerceSyncQueue(string $wooApiUrl, string $consumerKey, string $consumerSecret, int $limit = 5): array {
        $processedCount = 0;
        $successCount = 0;
        $failedCount = 0;
        $errors = [];

$wooService = new WooCommerceService($wooApiUrl, $consumerKey, $consumerSecret);

// Check the queue first. Do not call WooCommerce when there is no work.
$queuedItems = $this->wooCommerceSyncQueueRepository->getPendingOrFailedItems($limit);

if (empty($queuedItems)) {
    return ['processed' => 0, 'success' => 0, 'failed' => 0, 'errors' => []];
}

// Remote API checks and mapping reads are needed only when work exists.
$this->_ensureWooGlobalAttributesExist($wooService);

$categoryMappings = $this->categoryMappingRepository->findAll();
$attributeMappings = $this->attributeMappingRepository->findAll();

$categoryMap = array_column($categoryMappings, 'woocommerce_category_id', 'central_category_id');
$attributeMap = array_column($attributeMappings, 'woocommerce_attribute_name', 'central_attribute_name');

        $processedProductIds = [];
        foreach ($queuedItems as $item) {
            $processedCount++;
            $this->db->beginTransaction();
            try {
                // --- CHECK FOR DELETE ACTION ---
                $payload = json_decode($item['payload'], true);
                if (isset($payload['action']) && $payload['action'] === 'DELETE') {
                    $wooId = (int)($payload['woo_id'] ?? 0);
                    if ($wooId > 0) {
                        if ($wooService->deleteProduct($wooId)) {
                            $this->wooCommerceSyncQueueRepository->deleteItem($item['id']);
                            $successCount++;
                        } else {
                            throw new Exception("Failed to delete product ID {$wooId} from WooCommerce.");
                        }
                    } else {
                        // Invalid ID, just remove from queue
                        $this->wooCommerceSyncQueueRepository->deleteItem($item['id']);
                    }
                    $this->db->commit();
                    continue; // Move to next item
                }
                // -------------------------------

                $variant = $this->productVariantRepository->findBySku($item['sku']);
                if (!$variant) {
                    // If variant is gone from DB but queue item is NOT a DELETE action (e.g. pending update),
                    // we should probably just drop it because we can't sync what doesn't exist.
                    // However, to be safe and debug, let's mark as failed. 
                    // OR better: check if we should just auto-delete this queue item.
                    // Assuming standard flow:
                    throw new Exception("Product data for SKU {$item['sku']} not found (and task was not DELETE).");
                }

                if (!isset($variant['product_id'])) {
                    throw new Exception("Product ID missing for variant SKU {$item['sku']}");
                }

                $pid = (int)$variant['product_id'];
                if (in_array($pid, $processedProductIds)) {
                    $this->db->commit();
                    continue;
                }
                $processedProductIds[] = $pid;

                $parentProduct = $this->productRepository->findById($variant['product_id']);
                if (!$parentProduct) throw new Exception("Parent product for SKU {$item['sku']} not found.");

                $allVariants = $this->productVariantRepository->findByProductId($variant['product_id']);
                $isVariable = (bool)($parentProduct['is_variable'] ?? false);
                $skusToClearFromQueue = array_column($allVariants, 'sku');

                $parentName = 'Unknown Product';
                if ($isVariable && isset($parentProduct['brand_name'], $parentProduct['model_name'])) {
                    $parentCategoryId = isset($parentProduct['category_id']) ? (int)$parentProduct['category_id'] : 0;
                    if ($parentCategoryId > 0 && !$this->productNameService->isLegacyCategory($parentCategoryId)) {
                        $parentName = $this->productNameService->buildSeoName([
                            'category_id' => $parentCategoryId,
                            'brand_id' => (int)($parentProduct['brand_id'] ?? 0),
                            'brand_name' => (string)$parentProduct['brand_name'],
                            'model_name' => (string)$parentProduct['model_name'],
                            'include_variant_attrs' => false,
                        ]);
                    } else {
                        $parentName = $parentProduct['model_name'] . ' ' . $parentProduct['brand_name'];
                    }
                } elseif (isset($parentProduct['name'])) {
                    $parentName = $parentProduct['name'];
                }

                $productPayload = [
                    'name' => $isVariable ? $parentName : ($variant['full_name'] ?? 'Unknown'), 
                    'type' => $isVariable ? 'variable' : 'simple',
                    'sku'  => $isVariable ? '' : ($variant['sku'] ?? ''),
                    'description' => $parentProduct['description'] ?? '',
                ];

                $centralCategoryId = (int)$parentProduct['category_id'];
                $resolvedCategory = $this->_resolveWooCategory($centralCategoryId, $categoryMap);
                if ($resolvedCategory['woo_category_id'] !== null) {
                    $productPayload['categories'] = [['id' => (int)$resolvedCategory['woo_category_id']]];
                }

                // Resolve effective category form_schema and parent custom_specs
                $schemaResolved = $centralCategoryId > 0 ? $this->categoryService->resolveEffectiveFormSchema($centralCategoryId) : null;
                $effectiveSchema = (is_array($schemaResolved) && isset($schemaResolved['schema']) && is_array($schemaResolved['schema']))
                    ? $schemaResolved['schema']
                    : [];
                $customSpecs = [];
                if (!empty($parentProduct['custom_specs'])) {
                    $decodedSpecs = is_string($parentProduct['custom_specs'])
                        ? json_decode($parentProduct['custom_specs'], true)
                        : $parentProduct['custom_specs'];
                    if (is_array($decodedSpecs)) {
                        $customSpecs = $decodedSpecs;
                    }
                }

                $variantSkus = array_column($allVariants, 'sku');
                $tagRecords = $this->_getProductTagRecords($variantSkus, (int)$parentProduct['id']);
                $facetGroupsCfg = (isset($effectiveSchema['facet_groups']) && is_array($effectiveSchema['facet_groups']))
                    ? $effectiveSchema['facet_groups']
                    : [];
                $productTags = [];
                $facetAttributes = [];
                foreach ($tagRecords as $rec) {
                    $tagName = trim((string)($rec['name'] ?? ''));
                    if ($tagName === '') continue;
                    $type = trim((string)($rec['tag_type'] ?? ''));
                    $facetCfg = ($type !== '' && isset($facetGroupsCfg[$type])) ? $facetGroupsCfg[$type] : null;
                    $routeAsAttr = ($facetCfg !== null && !empty($facetCfg['enabled']) && ($facetCfg['woo_sync_as'] ?? '') === 'attribute');

                    // Variation protection: never pollute pa_color / pa_size on variable products
                    if ($routeAsAttr && $isVariable && ($type === 'color' || $type === 'size')) {
                        $routeAsAttr = false;
                    }

                    if ($routeAsAttr) {
                        if (!isset($facetAttributes[$type])) {
                            $facetAttributes[$type] = [];
                        }
                        if (!in_array($tagName, $facetAttributes[$type], true)) {
                            $facetAttributes[$type][] = $tagName;
                        }
                    } else {
                        if (!in_array($tagName, $productTags, true)) {
                            $productTags[] = $tagName;
                        }
                    }
                }

                if (!empty($productTags)) {
                    $productPayload['tags'] = array_map(function($tagName) {
                        return ['name' => $tagName];
                    }, $productTags);
                }

                if ($isVariable) {
                    $variationAttributeNames = ['رنگ', 'سایز'];
                    
                    $productPayload['attributes'] = $this->_prepareWooAttributes(
                        $allVariants,
                        $attributeMap,
                        $variationAttributeNames,
                        $wooService,
                        $effectiveSchema,
                        $customSpecs,
                        $facetAttributes
                    );
                    $productPayload['variations_payload'] = $this->_prepareWooVariationsPayload($allVariants, $attributeMap, $variationAttributeNames);

                } else { 
                    $productPayload['regular_price'] = (string)($variant['base_selling_price'] ?? 0);
                    $inventoryData = $this->inventoryService->getStockBySku($variant['sku']);
                    $atp = AtpCalculator::calculateFromInventoryRows(is_array($inventoryData) ? $inventoryData : []);
                    $totalStock = max(0, (int)$atp['online_atp']);
                    $productPayload['manage_stock'] = true;
                    $productPayload['stock_quantity'] = $totalStock;
                    $productPayload['attributes'] = $this->_prepareWooAttributes(
                        [$variant],
                        $attributeMap,
                        [],
                        $wooService,
                        $effectiveSchema,
                        $customSpecs,
                        $facetAttributes
                    );
                    $productPayload['meta_data'] = [
                        [
                            'key'   => '_wholesale_price',
                            'value' => (string)($variant['wholesale_selling_price'] ?? 0)
                        ],
                        [
                            'key'   => '_pachin_wh1_raw',
                            'value' => (string)$atp['wh1_raw']
                        ],
                        [
                            'key'   => '_pachin_wh2_raw',
                            'value' => (string)$atp['wh2_raw']
                        ]
                    ];
                }
                
                $wooProductId = $isVariable 
                    ? ($parentProduct['woocommerce_product_id'] ?? null) 
                    : ($variant['woocommerce_product_id'] ?? null);

                if (!$wooProductId) {
                    $existingWooItem = $wooService->getProductBySku($item['sku']);
                    
                    if ($existingWooItem && isset($existingWooItem['id'])) {
                        if ($isVariable) {
                            if (isset($existingWooItem['parent_id']) && $existingWooItem['parent_id'] > 0) {
                                $wooProductId = $existingWooItem['parent_id'];
                                $this->productRepository->updateWooCommerceProductId($parentProduct['id'], $wooProductId);
                                error_log("Found existing WooCommerce PARENT product via variant SKU {$item['sku']}: Parent ID {$wooProductId}.");
                            } 
                        } else {
                            $wooProductId = $existingWooItem['id'];
                            $this->productVariantRepository->updateWooCommerceProductId($item['sku'], $wooProductId);
                            error_log("Found existing WooCommerce SIMPLE product for SKU {$item['sku']}: ID {$wooProductId}.");
                        }
                    }
                }

                // --- SMART UPDATE STRATEGY ---
                if ($wooProductId) {
                    try {
                        // Fetch current state from WooCommerce to make smart decisions
                        $currentWooProduct = $wooService->getProductById($wooProductId);
                        
                        if ($currentWooProduct) {
                            // 1. Preserve Name & Categories (Always)
                            unset($productPayload['name']);
                            unset($productPayload['categories']);
                            unset($productPayload['short_description']);

                            // 2. Conditional Description Update
                            // Only update if current WC description is empty. Otherwise preserve manual edits.
                            if (!empty(trim(strip_tags($currentWooProduct['description'] ?? '')))) {
                                unset($productPayload['description']);
                            }

                            // 3. Smart Tag Merging
                            // We want to ADD new central tags, but KEEP existing manual tags.
                            // Payload tags are like [['name' => 'A'], ['name' => 'B']]
                            $existingTags = $currentWooProduct['tags'] ?? [];
                            $newTags = $productPayload['tags'] ?? [];
                            
                            // Map existing tags by name/slug to avoid duplicates
                            $mergedTags = [];
                            $seenTagNames = [];

                            // Keep all existing WC tags (safest to use ID if available, else name)
                            foreach ($existingTags as $t) {
                                $name = $t['name'];
                                $seenTagNames[mb_strtolower($name)] = true;
                                $mergedTags[] = ['id' => $t['id'], 'name' => $name]; 
                            }

                            // Add new Central tags only if not already present
                            foreach ($newTags as $t) {
                                $name = $t['name'];
                                if (!isset($seenTagNames[mb_strtolower($name)])) {
                                    $mergedTags[] = ['name' => $name];
                                    $seenTagNames[mb_strtolower($name)] = true;
                                }
                            }
                            
                            $productPayload['tags'] = $mergedTags;

                            // 4. Smart Attribute Merging (preserve manual WordPress attributes)
                            $existingAttrs = $currentWooProduct['attributes'] ?? [];
                            $centralAttrs = $productPayload['attributes'] ?? [];
                            $centralIds = [];
                            $centralNames = [];
                            foreach ($centralAttrs as $ca) {
                                if (!empty($ca['id']) && (int)$ca['id'] > 0) {
                                    $centralIds[(int)$ca['id']] = true;
                                }
                                if (!empty($ca['name'])) {
                                    $centralNames[mb_strtolower(trim((string)$ca['name']))] = true;
                                }
                            }
                            foreach ($existingAttrs as $ea) {
                                $eaId = !empty($ea['id']) ? (int)$ea['id'] : 0;
                                $eaName = mb_strtolower(trim((string)($ea['name'] ?? '')));
                                $isManagedByCentral = ($eaId > 0 && isset($centralIds[$eaId])) || ($eaName !== '' && isset($centralNames[$eaName]));
                                if (!$isManagedByCentral) {
                                    $centralAttrs[] = [
                                        'id' => $eaId,
                                        'name' => $ea['name'] ?? '',
                                        'position' => $ea['position'] ?? count($centralAttrs),
                                        'visible' => $ea['visible'] ?? true,
                                        'variation' => $ea['variation'] ?? false,
                                        'options' => $ea['options'] ?? []
                                    ];
                                }
                            }
                            $productPayload['attributes'] = $centralAttrs;

                        } else {
                            // Rare case: Woo ID exists in DB but not found in API. 
                            // Treat as new creation or log warning? 
                            // Current logic will proceed to update, which might fail or 404.
                            // Let's assume standard update behavior (WooService handles 404 potentially).
                        }
                    } catch (Exception $e) {
                        error_log("Smart Update Failed for SKU {$item['sku']}: " . $e->getMessage());
                        // Fallback: strict preservation
                         unset($productPayload['name']);
                         unset($productPayload['categories']);
                         unset($productPayload['tags']);
                         unset($productPayload['description']);
                    }
                }
                // -----------------------------


                $wooResponse = $wooService->syncProduct($productPayload, $wooProductId);

                // Log the last HTTP code for diagnostics
                $lastHttpCode = $wooService->getLastHttpCode();
                error_log("WooCommerce syncProduct response for SKU {$item['sku']}: HTTP={$lastHttpCode}, hasId=" . (isset($wooResponse['id']) ? 'yes' : 'no'));

                if ($wooResponse && isset($wooResponse['id'])) {
                    if ($isVariable) {
                        $this->productRepository->updateWooCommerceProductId($parentProduct['id'], $wooResponse['id']);
                        if (isset($wooResponse['batch_result']['create'])) {
                            foreach ($wooResponse['batch_result']['create'] as $createdVariation) {
                                if (isset($createdVariation['id']) && isset($createdVariation['sku'])) {
                                    $this->productVariantRepository->updateWooCommerceVariationId($createdVariation['sku'], $createdVariation['id']);
                                } elseif (isset($createdVariation['error'])) {
                                    error_log("Error creating variation for SKU " . ($createdVariation['sku'] ?? 'Unknown') . ": " . json_encode($createdVariation['error']));
                                }
                            }
                        }
                        if (isset($wooResponse['batch_result']['update'])) {
                            foreach ($wooResponse['batch_result']['update'] as $updatedVariation) {
                                if (isset($updatedVariation['error'])) {
                                    error_log("Error updating variation ID " . ($updatedVariation['id'] ?? 'Unknown') . ": " . json_encode($updatedVariation['error']));
                                }
                            }
                        }
                    } else {
                        $this->productVariantRepository->updateWooCommerceProductId($item['sku'], $wooResponse['id']);
                    }
                    
                    $this->wooCommerceSyncQueueRepository->deleteItemsBySku($skusToClearFromQueue);
                    $this->db->commit();
                    $successCount++;

                    // --- ثبت لاگ هوشمند تطبیق دسته‌بندی ووکامرس ---
                    try {
                        $this->wooCategoryLogger->logSync(
                            (int)$parentProduct['id'],
                            $item['sku'],
                            $parentName,
                            (int)$centralCategoryId,
                            $resolvedCategory['central_category_name'] ?? null,
                            $resolvedCategory['woo_category_id'] ?? null,
                            $resolvedCategory['woo_category_name'] ?? null,
                            (bool)($resolvedCategory['is_fallback'] ?? false),
                            $resolvedCategory['fallback_parent_name'] ?? null,
                            !empty($resolvedCategory['is_fallback']) ? 'FALLBACK_PARENT' : 'DIRECT_MAP',
                            $productTags ?? [],
                            'SUCCESS',
                            "همگام‌سازی موفق در ووکامرس (Woo ID: " . ($wooResponse['id'] ?? 'N/A') . ")"
                        );
                    } catch (Exception $logEx) {
                        error_log("Failed to write category sync log: " . $logEx->getMessage());
                    }

                    // --- TELEGRAM NOTIFICATION (Refactored) ---
                    try {
                        require_once __DIR__ . '/MessengerDebugLogger.php';
                        MessengerDebugLogger::log('WOO_SYNC_SUCCESS', $item['sku'], "WooCommerce sync completed successfully for SKU {$item['sku']}. Triggering messenger update.");
                        
                        // Pass merged data for logic check (Parent + Variant info)
                        $mergedData = array_merge($variant, [
                            'category_id' => $centralCategoryId,
                            'tags' => $productTags,
                            'parent_name' => $parentName,
                            'variants_count' => count($allVariants)
                        ]);
                        // Delegate to TelegramProductService to update existing message in-place
                        $this->telegramService->updateProductMessage($item['sku'], $mergedData, $wooResponse);
                    } catch (Exception $tgEx) {
                        error_log("Telegram Update Failed: " . $tgEx->getMessage());
                    }
                    // ------------------------------------------

                } else {
                    $httpCodeStr = $wooService->getLastHttpCode();
                    throw new Exception("API call to WooCommerce failed (HTTP: {$httpCodeStr}). SKU: {$item['sku']}");
                }

            } catch (Exception $e) {
                $this->db->rollBack();
                $this->wooCommerceSyncQueueRepository->updateItemStatus($item['id'], 'FAILED', $e->getMessage());
                $failedCount++;
                $errors[] = "SKU: {$item['sku']}, Error: {$e->getMessage()}";

                // ثبت لاگ خطای تطبیق دسته‌بندی
                try {
                    $this->wooCategoryLogger->logSync(
                        isset($parentProduct['id']) ? (int)$parentProduct['id'] : 0,
                        $item['sku'],
                        $parentName ?? 'Unknown',
                        isset($centralCategoryId) ? (int)$centralCategoryId : 0,
                        $resolvedCategory['central_category_name'] ?? null,
                        $resolvedCategory['woo_category_id'] ?? null,
                        $resolvedCategory['woo_category_name'] ?? null,
                        (bool)($resolvedCategory['is_fallback'] ?? false),
                        $resolvedCategory['fallback_parent_name'] ?? null,
                        'ERROR',
                        $productTags ?? [],
                        'FAILED',
                        "خطا در همگام‌سازی: " . $e->getMessage()
                    );
                } catch (Exception $logEx) {}
            }
        }

        return ['processed' => $processedCount, 'success' => $successCount, 'failed' => $failedCount, 'errors' => $errors];
    }

    private function _parseMultiAttributeValues(string $rawValue, bool $expandSportGender = false): array {
        $parts = preg_split('/[,،]+/u', $rawValue) ?: [];
        $result = [];
        $hasSport = false;
        foreach ($parts as $p) {
            $trimmed = trim($p);
            if ($trimmed === '') continue;
            $result[] = $trimmed;
            if ($expandSportGender) {
                $lower = mb_strtolower($trimmed);
                if ($trimmed === 'اسپورت' || $lower === 'unisex' || $trimmed === 'یونیسکس') {
                    $hasSport = true;
                }
            }
        }
        if ($expandSportGender && $hasSport) {
            $result[] = 'آقایان';
            $result[] = 'بانوان';
            $result[] = 'اسپورت';
        }
        return array_values(array_unique($result));
    }

    private function _mergeWooAttributeEntry(array &$definedAttributes, string $key, array $attrData): void {
        if (isset($definedAttributes[$key])) {
            $mergedOptions = array_values(array_unique(array_merge(
                $definedAttributes[$key]['options'] ?? [],
                $attrData['options'] ?? []
            )));
            $definedAttributes[$key]['options'] = $mergedOptions;
            if (!empty($attrData['variation'])) {
                $definedAttributes[$key]['variation'] = true;
            }
            if (empty($definedAttributes[$key]['id']) && !empty($attrData['id'])) {
                $definedAttributes[$key]['id'] = $attrData['id'];
            }
        } else {
            $definedAttributes[$key] = $attrData;
        }
    }

    private function _prepareWooAttributes(
        array $allVariants,
        array $attributeMap,
        array $variationAttributeNames,
        ?WooCommerceService $wooService = null,
        array $effectiveSchema = [],
        array $customSpecs = [],
        array $facetAttributes = []
    ): array {
        $wooAttributes = [];
        $definedAttributes = [];

        $potentialAttributes = ['brand_name' => 'برند', 'model_name' => 'مدل', 'color_name' => 'رنگ', 'size' => 'سایز', 'gender' => 'جنسیت', 'age_group' => 'رده سنی'];

        foreach ($potentialAttributes as $key => $centralName) {
            $options = [];
            foreach ($allVariants as $variant) {
                if (!empty($variant[$key])) {
                    if ($key === 'size' && empty($variationAttributeNames) && strtoupper(trim((string)$variant[$key])) === 'OS') {
                        continue;
                    }
                    if ($key === 'gender') {
                        $options = array_merge($options, $this->_parseMultiAttributeValues((string)$variant[$key], true));
                    } elseif ($key === 'age_group') {
                        $options = array_merge($options, $this->_parseMultiAttributeValues((string)$variant[$key], false));
                    } else {
                        $options[] = $variant[$key];
                    }
                }
            }

            if (!empty($options)) {
                if ($centralName === 'رنگ') {
                    $wooName = 'pa_color';
                    $attrId  = 1;
                } elseif ($centralName === 'سایز' || $centralName === 'اندازه') {
                    $wooName = 'pa_size';
                    $attrId  = 3;
                } elseif ($centralName === 'برند' || $centralName === 'نام تجاری') {
                    $wooName = 'pa_brand';
                    $attrId  = 2;
                } elseif ($centralName === 'جنسیت') {
                    $wooName = 'pa_gender';
                    $attrId  = 4;
                } elseif ($centralName === 'رده سنی') {
                    $wooName = 'pa_range';
                    $attrId  = 5;
                } elseif ($centralName === 'مدل') {
                    $wooName = 'pa_model';
                    $attrId  = 7;
                } else {
                    $wooName = $attributeMap[$centralName] ?? $centralName;
                    $attrId  = 0;
                }
                
                $isForVariation = in_array($centralName, $variationAttributeNames);
                
                $attrData = [
                    'name'      => $wooName,
                    'options'   => array_values(array_unique($options)),
                    'visible'   => true,
                    'variation' => $isForVariation
                ];
                if ($attrId > 0) {
                    $attrData['id'] = $attrId;
                }
                
                $this->_mergeWooAttributeEntry($definedAttributes, $wooName, $attrData);
            }
        }

        // Dynamic parent custom_specs from category form_schema
        $customFieldDefs = [];
        if (!empty($effectiveSchema['custom_fields']) && is_array($effectiveSchema['custom_fields'])) {
            foreach ($effectiveSchema['custom_fields'] as $cf) {
                if (!empty($cf['key'])) {
                    $customFieldDefs[(string)$cf['key']] = $cf;
                }
            }
        }

        foreach ($customSpecs as $specKey => $specVal) {
            $values = [];
            if (is_array($specVal)) {
                foreach ($specVal as $sv) {
                    $t = trim((string)$sv);
                    if ($t !== '') $values[] = $t;
                }
            } else {
                $t = trim((string)$specVal);
                if ($t !== '') $values[] = $t;
            }
            $values = array_values(array_unique($values));
            if (empty($values)) continue;

            $fieldDef = $customFieldDefs[(string)$specKey] ?? [];
            $label = trim((string)($fieldDef['label'] ?? $specKey));
            $isFilterable = !empty($fieldDef['filterable']);

            if ($isFilterable && $wooService !== null) {
                $resolved = $this->_resolveOrCreateWooGlobalAttribute($wooService, (string)$specKey, $label, $attributeMap);
                if ($resolved !== null) {
                    $this->_mergeWooAttributeEntry($definedAttributes, $resolved['name'], [
                        'id'        => (int)$resolved['id'],
                        'name'      => $resolved['name'],
                        'options'   => $values,
                        'visible'   => true,
                        'variation' => false
                    ]);
                    continue;
                }
            }

            $this->_mergeWooAttributeEntry($definedAttributes, $label, [
                'name'      => $label,
                'options'   => $values,
                'visible'   => true,
                'variation' => false
            ]);
        }

        // Facet group tags routed as attributes
        $facetLabels = [
            'material' => 'جنس',
            'usage'    => 'کاربرد',
            'style'    => 'سبک و مدل',
            'season'   => 'فصل',
            'gender'   => 'جنسیت',
            'size'     => 'اندازه',
            'color'    => 'رنگ',
            'brand'    => 'برند',
            'other'    => 'سایر ویژگی‌ها'
        ];
        foreach ($facetAttributes as $facetType => $facetValues) {
            $cleanValues = array_values(array_unique(array_filter(array_map(fn($v) => trim((string)$v), (array)$facetValues), fn($v) => $v !== '')));
            if (empty($cleanValues)) continue;
            $label = $facetLabels[$facetType] ?? $facetType;
            if ($wooService !== null) {
                $resolved = $this->_resolveOrCreateWooGlobalAttribute($wooService, (string)$facetType, $label, $attributeMap);
                if ($resolved !== null) {
                    $this->_mergeWooAttributeEntry($definedAttributes, $resolved['name'], [
                        'id'        => (int)$resolved['id'],
                        'name'      => $resolved['name'],
                        'options'   => $cleanValues,
                        'visible'   => true,
                        'variation' => false
                    ]);
                    continue;
                }
            }
            $this->_mergeWooAttributeEntry($definedAttributes, $label, [
                'name'      => $label,
                'options'   => $cleanValues,
                'visible'   => true,
                'variation' => false
            ]);
        }

        foreach ($definedAttributes as $attr) {
            $wooAttributes[] = $attr;
        }

        return $wooAttributes;
    }

    private function _prepareWooVariationsPayload(array $allVariants, array $attributeMap, array $variationAttributeNames): array {
        $variationsToCreate = [];
        $variationsToUpdate = [];
        $potentialAttributes = ['color_name' => 'رنگ', 'size' => 'سایز'];

        foreach ($allVariants as $variantData) {
            $variationAttributes = [];
            foreach ($potentialAttributes as $key => $centralName) {
                 if (!empty($variantData[$key])) {
                    if ($centralName === 'رنگ') {
                        $wooName = 'pa_color';
                    } elseif ($centralName === 'سایز' || $centralName === 'اندازه') {
                        $wooName = 'pa_size';
                    } else {
                        $wooName = $attributeMap[$centralName] ?? $centralName;
                    }
                    $variationAttributes[] = [
                        'name'   => $wooName,
                        'option' => $variantData[$key]
                    ];
                }
            }

            $inventoryData = $this->inventoryService->getStockBySku($variantData['sku']);
            $atp = AtpCalculator::calculateFromInventoryRows(is_array($inventoryData) ? $inventoryData : []);
            $totalStock = max(0, (int)$atp['online_atp']);

            $variationData = [
                'sku'            => $variantData['sku'],
                'regular_price'  => (string)$variantData['base_selling_price'],
                'manage_stock'   => true,
                'stock_quantity' => $totalStock,
                'attributes'     => $variationAttributes,
                'meta_data'      => [
                    [
                        'key'   => '_wholesale_price',
                        'value' => (string)($variantData['wholesale_selling_price'] ?? 0)
                    ],
                    [
                        'key'   => '_pachin_wh1_raw',
                        'value' => (string)$atp['wh1_raw']
                    ],
                    [
                        'key'   => '_pachin_wh2_raw',
                        'value' => (string)$atp['wh2_raw']
                    ]
                ]
            ];
            // Diagnostic scope: only log detailed lookup steps when a local Variation ID is missing.
            $lookupWasNeeded = empty($variantData['woocommerce_product_id']);
            $lookupSku = trim((string)($variantData['sku'] ?? ''));
            $lookupOutcome = $lookupWasNeeded ? 'not_attempted' : 'existing_local_id';

            if ($lookupWasNeeded) {
                $localProductId = isset($variantData['product_id']) ? (int)$variantData['product_id'] : null;

                if ($lookupSku === '') {
                    $lookupOutcome = 'skipped_missing_sku';
                    $this->logWooVariationIdLookup('lookup_skipped', [
                        'sku' => null,
                        'local_product_id' => $localProductId,
                        'reason' => 'The local Variation has no SKU, so an exact SKU lookup cannot be performed.',
                    ]);
                } else {
                    $lookupStartedAt = microtime(true);
                    $this->logWooVariationIdLookup('lookup_started', [
                        'sku' => $lookupSku,
                        'local_product_id' => $localProductId,
                        'stored_variation_id' => null,
                        'lookup_method' => 'WooCommerceService::getProductBySku',
                        'lookup_endpoint' => '/wp-json/wc/v3/products?sku={SKU}',
                        'note' => 'This records the current products-endpoint lookup; it does not change the existing Sync behavior.',
                    ]);

                    try {
                        $existingProduct = $this->wooCommerceService->getProductBySku($lookupSku);
                        $apiDiagnostics = $this->wooCommerceService->getLastRequestDiagnostics();
                        $elapsedSeconds = round(microtime(true) - $lookupStartedAt, 3);

                        if (is_array($existingProduct) && !empty($existingProduct['id'])) {
                            $foundWooId = (int)$existingProduct['id'];
                            $variantData['woocommerce_product_id'] = $foundWooId;

                            $mappingUpdated = $this->productVariantRepository->updateWooCommerceVariationId(
                                $lookupSku,
                                $foundWooId
                            );

                            $lookupOutcome = 'matched';
                            $this->logWooVariationIdLookup('lookup_match_found', [
                                'sku' => $lookupSku,
                                'local_product_id' => $localProductId,
                                'woocommerce_id' => $foundWooId,
                                'returned_entity_type' => $existingProduct['type'] ?? null,
                                'returned_parent_id' => isset($existingProduct['parent_id']) ? (int)$existingProduct['parent_id'] : null,
                                'local_mapping_update_succeeded' => (bool)$mappingUpdated,
                                'elapsed_seconds' => $elapsedSeconds,
                                'api' => $apiDiagnostics,
                            ]);

                            error_log("Found existing WooCommerce item for SKU {$lookupSku}: ID {$foundWooId}.");
                        } else {
                            $httpCode = (int)($apiDiagnostics['http_code'] ?? 0);
                            $curlErrno = (int)($apiDiagnostics['curl_errno'] ?? 0);

                            if ($curlErrno !== 0) {
                                $lookupOutcome = 'transport_error';
                            } elseif ($httpCode >= 400) {
                                $lookupOutcome = 'woocommerce_http_error';
                            } elseif ($httpCode >= 200 && $httpCode < 300) {
                                $lookupOutcome = 'sku_not_returned_by_products_endpoint';
                            } else {
                                $lookupOutcome = 'request_failed_without_http_response';
                            }

                            $this->logWooVariationIdLookup('lookup_no_match', [
                                'sku' => $lookupSku,
                                'local_product_id' => $localProductId,
                                'reason' => $lookupOutcome,
                                'returned_data_type' => gettype($existingProduct),
                                'returned_data_empty' => empty($existingProduct),
                                'elapsed_seconds' => $elapsedSeconds,
                                'api' => $apiDiagnostics,
                            ]);
                        }
                    } catch (\Exception $e) {
                        $lookupOutcome = 'exception';
                        $this->logWooVariationIdLookup('lookup_exception', [
                            'sku' => $lookupSku,
                            'local_product_id' => $localProductId,
                            'exception_class' => get_class($e),
                            'exception_message' => $e->getMessage(),
                            'api' => $this->wooCommerceService->getLastRequestDiagnostics(),
                        ]);
                        // Preserve existing behavior: lookup exceptions fall through to the create path.
                        error_log("Failed to search WooCommerce item by SKU {$lookupSku}: " . $e->getMessage());
                    }
                }
            }

            if (!empty($variantData['woocommerce_product_id'])) {
                $variationData['id'] = $variantData['woocommerce_product_id'];
                $variationsToUpdate[] = $variationData;

                if ($lookupWasNeeded) {
                    $this->logWooVariationIdLookup('sync_action_selected', [
                        'sku' => $lookupSku !== '' ? $lookupSku : null,
                        'local_product_id' => isset($variantData['product_id']) ? (int)$variantData['product_id'] : null,
                        'action' => 'update_existing_variation',
                        'woocommerce_variation_id' => (int)$variantData['woocommerce_product_id'],
                        'lookup_outcome' => $lookupOutcome,
                    ]);
                }
            } else {
                $variationsToCreate[] = $variationData;

                if ($lookupWasNeeded) {
                    $this->logWooVariationIdLookup('sync_action_selected', [
                        'sku' => $lookupSku !== '' ? $lookupSku : null,
                        'local_product_id' => isset($variantData['product_id']) ? (int)$variantData['product_id'] : null,
                        'action' => 'create_variation',
                        'lookup_outcome' => $lookupOutcome,
                        'warning' => 'No WooCommerce variation ID was resolved; the existing Sync flow will include this item in the create batch.',
                    ]);
                }
            }
        }
        
        return [
            'create' => $variationsToCreate,
            'update' => $variationsToUpdate
        ];
    }

    /**
     * Checks if target global attributes (pa_color and pa_size) exist in WooCommerce,
     * and automatically creates them via WC API if they do not exist.
     */
    private function _populateWooGlobalAttributesCache(array $existingAttributes): void {
        $bySlug = [];
        $byName = [];
        foreach ($existingAttributes as $attr) {
            if (!is_array($attr) || empty($attr['id'])) continue;
            $slug = mb_strtolower(trim((string)($attr['slug'] ?? '')));
            $normSlug = preg_replace('/^pa_/', '', $slug);
            $name = mb_strtolower(trim((string)($attr['name'] ?? '')));
            $entry = [
                'id' => (int)$attr['id'],
                'name' => $slug !== '' ? $slug : ('pa_' . $normSlug),
                'raw_name' => $attr['name'] ?? ''
            ];
            if ($slug !== '') $bySlug[$slug] = $entry;
            if ($normSlug !== '') $bySlug[$normSlug] = $entry;
            if ($name !== '') $byName[$name] = $entry;
        }
        $this->wooGlobalAttributesCache = ['by_slug' => $bySlug, 'by_name' => $byName];
    }

    private function _resolveOrCreateWooGlobalAttribute(WooCommerceService $wooService, string $rawKey, string $label, array $attributeMap = []): ?array {
        $coreMap = [
            'color'     => ['id' => 1, 'name' => 'pa_color'],
            'brand'     => ['id' => 2, 'name' => 'pa_brand'],
            'size'      => ['id' => 3, 'name' => 'pa_size'],
            'gender'    => ['id' => 4, 'name' => 'pa_gender'],
            'age_group' => ['id' => 5, 'name' => 'pa_range'],
            'range'     => ['id' => 5, 'name' => 'pa_range'],
            'model'     => ['id' => 7, 'name' => 'pa_model']
        ];

        $normSlug = strtolower(trim($rawKey));
        $normSlug = preg_replace('/^pa_/', '', $normSlug);
        $normSlug = preg_replace('/[^a-z0-9_]/', '_', $normSlug);
        $normSlug = trim(preg_replace('/_+/', '_', $normSlug), '_');
        if (strlen($normSlug) > 25) {
            $normSlug = rtrim(substr($normSlug, 0, 25), '_');
        }

        if (isset($coreMap[$normSlug])) {
            return $coreMap[$normSlug];
        }

        if ($this->wooGlobalAttributesCache === null) {
            try {
                $existing = $wooService->makeApiCall('/products/attributes', 'GET');
                $this->_populateWooGlobalAttributesCache(is_array($existing) ? $existing : []);
            } catch (Throwable $e) {
                error_log("Failed loading WooCommerce global attributes cache: " . $e->getMessage());
                $this->wooGlobalAttributesCache = ['by_slug' => [], 'by_name' => []];
            }
        }

        $bySlug = &$this->wooGlobalAttributesCache['by_slug'];
        $byName = &$this->wooGlobalAttributesCache['by_name'];

        if ($normSlug !== '' && isset($bySlug[$normSlug])) {
            return ['id' => $bySlug[$normSlug]['id'], 'name' => $bySlug[$normSlug]['name']];
        }
        if ($normSlug !== '' && isset($bySlug['pa_' . $normSlug])) {
            return ['id' => $bySlug['pa_' . $normSlug]['id'], 'name' => $bySlug['pa_' . $normSlug]['name']];
        }

        $normLabel = mb_strtolower(trim($label));
        if ($normLabel !== '' && isset($byName[$normLabel])) {
            return ['id' => $byName[$normLabel]['id'], 'name' => $byName[$normLabel]['name']];
        }

        if (!empty($attributeMap[$label])) {
            $mappedName = mb_strtolower(trim((string)$attributeMap[$label]));
            if ($mappedName !== '' && isset($byName[$mappedName])) {
                return ['id' => $byName[$mappedName]['id'], 'name' => $byName[$mappedName]['name']];
            }
        }

        if ($normSlug === '') {
            return null;
        }

        try {
            $response = $wooService->makeApiCall('/products/attributes', 'POST', [
                'name' => $label,
                'slug' => $normSlug,
                'type' => 'select',
                'order_by' => 'menu_order',
                'has_archives' => false
            ]);
            if (is_array($response) && !empty($response['id'])) {
                $createdSlug = !empty($response['slug']) ? (string)$response['slug'] : ('pa_' . $normSlug);
                $entry = ['id' => (int)$response['id'], 'name' => $createdSlug, 'raw_name' => $label];
                $bySlug[$normSlug] = $entry;
                $bySlug[mb_strtolower($createdSlug)] = $entry;
                if ($normLabel !== '') $byName[$normLabel] = $entry;
                error_log("Auto-registered WooCommerce global attribute '{$createdSlug}' ({$label}) ID={$entry['id']}.");
                return ['id' => $entry['id'], 'name' => $entry['name']];
            }
            error_log("Failed to auto-register WooCommerce global attribute '{$normSlug}' ({$label}). Falling back to local attribute.");
        } catch (Throwable $e) {
            error_log("Exception auto-registering WooCommerce global attribute '{$normSlug}': " . $e->getMessage());
        }

        return null;
    }

    private function _ensureWooGlobalAttributesExist(WooCommerceService $wooService): void {
        static $checked = false;
        if ($checked) {
            return;
        }

        $targetAttributes = [
            'color' => [
                'name' => 'رنگ',
                'slug' => 'color',
            ],
            'size' => [
                'name' => 'اندازه',
                'slug' => 'size',
            ]
        ];

        try {
            $existingAttributes = $wooService->makeApiCall('/products/attributes', 'GET');
            
            if (is_array($existingAttributes)) {
                $this->_populateWooGlobalAttributesCache($existingAttributes);
                $existingSlugs = array_column($existingAttributes, 'slug');

                foreach ($targetAttributes as $slug => $data) {
                    $exists = in_array($slug, $existingSlugs) || in_array('pa_' . $slug, $existingSlugs);
                    if (!$exists) {
                        $response = $wooService->makeApiCall('/products/attributes', 'POST', [
                            'name' => $data['name'],
                            'slug' => $data['slug'],
                            'type' => 'select',
                            'order_by' => 'menu_order',
                            'has_archives' => false
                        ]);
                        if ($response) {
                            error_log("Successfully registered global WooCommerce attribute 'pa_{$slug}' ({$data['name']}).");
                        } else {
                            error_log("Failed to register global WooCommerce attribute 'pa_{$slug}' ({$data['name']}).");
                        }
                    }
                }
            }
        } catch (Exception $e) {
            error_log("Error ensuring WooCommerce global attributes exist: " . $e->getMessage());
        }

        $checked = true;
    }

    private function _getProductTagRecords(array $skus, int $parentProductId = 0): array {
        $conditions = [];
        $params = [];

        if (!empty($skus)) {
            $placeholders = implode(',', array_fill(0, count($skus), '?'));
            $conditions[] = "(tg.taggable_type = 'variant' AND tg.taggable_id IN ($placeholders))";
            foreach ($skus as $sku) {
                $params[] = (string)$sku;
            }
        }
        if ($parentProductId > 0) {
            $conditions[] = "(tg.taggable_type = 'product' AND tg.taggable_id = ?)";
            $params[] = (string)$parentProductId;
        }
        if (empty($conditions)) {
            return [];
        }

        $query = "SELECT DISTINCT t.name, t.tag_type
                  FROM tags t
                  JOIN taggables tg ON t.id = tg.tag_id
                  WHERE " . implode(' OR ', $conditions);
        $stmt = $this->db->prepare($query);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function _getProductTags(array $skus): array {
        $records = $this->_getProductTagRecords($skus, 0);
        return array_values(array_unique(array_filter(array_column($records, 'name'))));
    }

    /**
     * تطبیق هوشمند دسته‌بندی با ساختار درختی ووکامرس (Smart Hierarchy Fallback)
     * اگر دسته‌بندی جاری نقشه مستقیم به ووکامرس نداشت، والد آن را بررسی می‌کند
     * تا از ارسال محصول بدون دسته‌بندی و بروز خطا جلوگیری شود.
     * 
     * @param int $centralCategoryId شناسه دسته در سیستم مرکزی
     * @param array $categoryMap آرایه نگاشت‌های موجود [central_id => woo_id]
     * @return array شامل woo_category_id, woo_category_name, is_fallback, fallback_parent_name
     */
    private function _resolveWooCategory(int $centralCategoryId, array $categoryMap): array {
        $category = $this->categoryRepository->findById($centralCategoryId);
        $centralCatName = $category['name'] ?? "دسته #{$centralCategoryId}";

        // ۱. بررسی نگاشت مستقیم از جدول category_mappings
        if (isset($categoryMap[$centralCategoryId])) {
            return [
                'woo_category_id' => (int)$categoryMap[$centralCategoryId],
                'woo_category_name' => null,
                'central_category_name' => $centralCatName,
                'is_fallback' => false,
                'fallback_parent_name' => null
            ];
        }

        // ۲. بررسی وجود woo_category_id مستقیم در جدول categories
        if (!empty($category['woo_category_id'])) {
            return [
                'woo_category_id' => (int)$category['woo_category_id'],
                'woo_category_name' => null,
                'central_category_name' => $centralCatName,
                'is_fallback' => false,
                'fallback_parent_name' => null
            ];
        }

        // ۳. بررسی سلسله‌مراتبی والدین (Fallback to Ancestors)
        $ancestors = $this->categoryRepository->getAncestors($centralCategoryId);
        if (!empty($ancestors)) {
            // پیمایش از نزدیک‌ترین والد به دورترین
            $reversedAncestors = array_reverse($ancestors);
            foreach ($reversedAncestors as $ancestor) {
                $ancId = (int)$ancestor['id'];
                if (isset($categoryMap[$ancId])) {
                    return [
                        'woo_category_id' => (int)$categoryMap[$ancId],
                        'woo_category_name' => $ancestor['name'],
                        'central_category_name' => $centralCatName,
                        'is_fallback' => true,
                        'fallback_parent_name' => $ancestor['name']
                    ];
                }
                if (!empty($ancestor['woo_category_id'])) {
                    return [
                        'woo_category_id' => (int)$ancestor['woo_category_id'],
                        'woo_category_name' => $ancestor['name'],
                        'central_category_name' => $centralCatName,
                        'is_fallback' => true,
                        'fallback_parent_name' => $ancestor['name']
                    ];
                }
            }
        }

        // هیچ دسته‌ای در ووکامرس پیدا نشد
        return [
            'woo_category_id' => null,
            'woo_category_name' => null,
            'central_category_name' => $centralCatName,
            'is_fallback' => false,
            'fallback_parent_name' => null
        ];
    }

    public function deleteProduct(string $sku): bool {
        $this->db->beginTransaction();
        try {
            // 1. Find product details before deletion (to know IDs for queue cleanup)
            $variant = $this->productVariantRepository->findBySku($sku);
            if (!$variant) {
                throw new Exception("Product variant not found.");
            }

            // 2. Delete from Local Sync Queue
            $this->productSyncQueueRepository->deleteItemBySku($sku);

            // 3. Enqueue DELETE task for WooCommerce (if linked)
            // Do this BEFORE deleting the record so we still have the ID if needed, 
            // though findBySku gave us the data.
            if (!empty($variant['woocommerce_product_id'])) {
                $this->wooCommerceSyncQueueRepository->enqueueDelete($sku, (int)$variant['woocommerce_product_id']);
            } else {
                // If not linked yet, just ensure any pending creation tasks are removed
                $this->wooCommerceSyncQueueRepository->deleteItemsBySku([$sku]);
            }

            // 4. Cleanup Telegram
            $this->telegramService->deleteProductPosts($sku);

            // 5. Delete from Central DB
            $this->productVariantRepository->deleteBySku($sku);

            // 5. (Optional) Enqueue a "DELETE" task for WooCommerce?
            // Current logic focuses on central db. If user wants to delete from Woo, 
            // they usually do it manually or we implement a specific "Delete Sync" task later.
            // For now, we just remove the record from Central to keep it clean.

            $this->db->commit();
            $this->logger->log('product_delete', "Product variant deleted: {$sku}", null, null);
            return true;

        } catch (Exception $e) {
            $this->db->rollBack();
            error_log("Error deleting product variant {$sku}: " . $e->getMessage());
            return false;
        }
    }
}
?>