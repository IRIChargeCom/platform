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
require_once __DIR__ . '/../services/BrandService.php';
require_once __DIR__ . '/../services/ModelService.php';
require_once __DIR__ . '/../services/ColorService.php';
require_once __DIR__ . '/../services/InventoryService.php';
require_once __DIR__ . '/../services/SkuGeneratorService.php';
require_once __DIR__ . '/WooCommerceService.php';
require_once __DIR__ . '/ActivityLogger.php';
require_once __DIR__ . '/TelegramProductService.php';

class ProductService {
    private PDO $db;
    private BrandService $brandService;
    private ModelService $modelService;
    private ColorService $colorService;
    private InventoryService $inventoryService;
    private ProductRepository $productRepository;
    private ProductVariantRepository $productVariantRepository;
    private WarehouseRepository $warehouseRepository;
    private SkuGeneratorService $skuGeneratorService;
    private ProductSyncQueueRepository $productSyncQueueRepository;
    private WooCommerceSyncQueueRepository $wooCommerceSyncQueueRepository;
    private CategoryMappingRepository $categoryMappingRepository;
    private AttributeMappingRepository $attributeMappingRepository;
    private TelegramProductService $telegramService;
    private $queueRepository; // Alias
    private $logger;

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
        $this->productSyncQueueRepository = new ProductSyncQueueRepository($db);
        $this->wooCommerceSyncQueueRepository = new WooCommerceSyncQueueRepository($db);
        $this->categoryMappingRepository = new CategoryMappingRepository($db);
        $this->attributeMappingRepository = new AttributeMappingRepository($db);
        $this->telegramService = new TelegramProductService($db);
        $this->queueRepository = $this->productSyncQueueRepository;
        $this->logger = new ActivityLogger();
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
        return $this->queueRepository->getAndMarkPendingItems($limit);
    }

    public function finalizeSuccessfulSync(string $sku, ?int $itemCode, ?string $successMessage = null): bool {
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
            $this->productSyncQueueRepository->deleteItemBySku($sku);
            $this->db->commit();
            return true;
        } catch (Exception $e) {
            $this->db->rollBack();
            error_log("Error in finalizeSuccessfulSync for SKU {" . $sku . "}: " . $e->getMessage());
            return false;
        }
    }

    public function searchProducts(array $filters, int $limit = 100, int $offset = 0, array $allowed_category_ids = []): array {
        return $this->productVariantRepository->search($filters, $limit, $offset, $allowed_category_ids);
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
                        $productData['description'] ?? null
                    );
                    
                    $syncStatus = 'NOT_APPLICABLE';
                    if (empty($productData['item_code'])) {
                        $syncStatus = 'PENDING_SYNC';
                    } else {
                        $syncStatus = 'SYNCED';
                    }

                    $variant = new ProductVariant();
                    $variant->sku = $productData['sku'];
                    $variant->ItemCode = !empty($productData['item_code']) ? (int)$productData['item_code'] : null;
                    $variant->sync_status = $syncStatus;
                    $variant->product_id = $productId;
                    $variant->color_id = (int)$productData['color_id'];
                    $variant->size = $productData['size'];
                    $variant->full_name = $productData['full_name'];
                    $variant->purchase_price = $purchasePrice;
                    $variant->base_selling_price = $sellingPrice;
                    $variant->wholesale_selling_price = (float)($productData['wholesale_selling_price'] ?? 0);
                    $variant->sales_type = $productData['sales_type'] ?? 'RETAIL';
                    $variant->gender = $productData['gender'] ?? null;
                    $variant->age_group = $productData['age_group'] ?? null;
                    $variant->pack_size = (int)($productData['pack_size'] ?? 1);
                    $variant->initial_stock = (int)($productData['initial_stock'] ?? 0);
                    $variant->default_accounting_warehouse_id = !empty($productData['default_accounting_warehouse_id']) ? (int)$productData['default_accounting_warehouse_id'] : null;
                    $variant->secondary_accounting_warehouse_id = !empty($productData['secondary_accounting_warehouse_id']) ? (int)$productData['secondary_accounting_warehouse_id'] : null;
                    
                    $this->productVariantRepository->createOrUpdate($variant);
                    $createdSkus[] = ['sku' => $variant->sku];

                    if (empty($productData['item_code'])) {
                        $this->productSyncQueueRepository->enqueueOrUpdateProduct($variant->sku, (array)$productData, 'PENDING_CREATE');
                    } else {
                        $this->productSyncQueueRepository->enqueueOrUpdateProduct($variant->sku, (array)$productData, 'PENDING_UPDATE');
                    }

                    $this->wooCommerceSyncQueueRepository->enqueueProduct($variant->sku, (array)$productData);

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
        if (count($parts) < 4) throw new InvalidArgumentException("فرمت SKU نامعتبر: " . $sku);
        return ['brand_code' => $parts[0], 'model_code' => $parts[1], 'color_code' => $parts[2], 'size' => $parts[3]];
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
        
        $categoryMappings = $this->categoryMappingRepository->findAll();
        $attributeMappings = $this->attributeMappingRepository->findAll();
        
        $categoryMap = array_column($categoryMappings, 'woocommerce_category_id', 'central_category_id');
        $attributeMap = array_column($attributeMappings, 'woocommerce_attribute_name', 'central_attribute_name');

        $queuedItems = $this->wooCommerceSyncQueueRepository->getPendingOrFailedItems($limit);

        if (empty($queuedItems)) {
            return ['processed' => 0, 'success' => 0, 'failed' => 0, 'errors' => []];
        }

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

                $parentProduct = $this->productRepository->findById($variant['product_id']);
                if (!$parentProduct) throw new Exception("Parent product for SKU {$item['sku']} not found.");

                $allVariants = $this->productVariantRepository->findByProductId($variant['product_id']);
                $isVariable = (bool)($parentProduct['is_variable'] ?? false);
                $skusToClearFromQueue = array_column($allVariants, 'sku');

                $parentName = 'Unknown Product';
                if ($isVariable && isset($parentProduct['brand_name'], $parentProduct['model_name'])) {
                    $parentName = $parentProduct['model_name'] . ' ' . $parentProduct['brand_name'];
                } elseif (isset($parentProduct['name'])) {
                    $parentName = $parentProduct['name'];
                }

                $productPayload = [
                    'name' => $isVariable ? $parentName : ($variant['full_name'] ?? 'Unknown'), 
                    'type' => $isVariable ? 'variable' : 'simple',
                    'sku'  => $isVariable ? '' : ($variant['sku'] ?? ''),
                    'description' => $parentProduct['description'] ?? '',
                ];

                $centralCategoryId = $parentProduct['category_id'];
                if (isset($categoryMap[$centralCategoryId])) {
                    $productPayload['categories'] = [['id' => (int)$categoryMap[$centralCategoryId]]];
                }

                $variantSkus = array_column($allVariants, 'sku');
                $productTags = $this->_getProductTags($variantSkus);
                
                if (!empty($productTags)) {
                    $productPayload['tags'] = array_map(function($tagName) {
                        return ['name' => $tagName];
                    }, $productTags);
                }

                if ($isVariable) {
                    $variationAttributeNames = ['رنگ', 'سایز'];
                    
                    $productPayload['attributes'] = $this->_prepareWooAttributes($allVariants, $attributeMap, $variationAttributeNames);
                    $productPayload['variations_payload'] = $this->_prepareWooVariationsPayload($allVariants, $attributeMap, $variationAttributeNames);

                } else { 
                    $productPayload['regular_price'] = (string)($variant['base_selling_price'] ?? 0);
                    $inventoryData = $this->inventoryService->getStockBySku($variant['sku']);
                    $totalStock = 0;
                    if (is_array($inventoryData)) {
                        foreach ($inventoryData as $inv) {
                            if (isset($inv['warehouse_id']) && in_array((int)$inv['warehouse_id'], ALLOWED_WOO_WAREHOUSES)) {
                                $totalStock += (int)($inv['quantity'] ?? 0);
                            }
                        }
                    }
                    $productPayload['manage_stock'] = true;
                    $productPayload['stock_quantity'] = $totalStock;
                    $productPayload['attributes'] = $this->_prepareWooAttributes([$variant], $attributeMap, []);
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

                    // --- TELEGRAM NOTIFICATION (Refactored) ---
                    try {
                        // Pass merged data for logic check (Parent + Variant info)
                        $mergedData = array_merge($variant, [
                            'category_id' => $centralCategoryId,
                            'tags' => $productTags,
                            'parent_name' => $parentName,
                            'variants_count' => count($allVariants)
                        ]);
                        // Delegate to TelegramProductService
                        $this->telegramService->broadcastProduct($mergedData, $wooResponse);
                    } catch (Exception $tgEx) {
                        error_log("Telegram Broadcast Failed: " . $tgEx->getMessage());
                    }
                    // ------------------------------------------

                } else {
                    throw new Exception("API call to WooCommerce failed or returned an invalid response.");
                }

            } catch (Exception $e) {
                $this->db->rollBack();
                $this->wooCommerceSyncQueueRepository->updateItemStatus($item['id'], 'FAILED', $e->getMessage());
                $failedCount++;
                $errors[] = "SKU: {$item['sku']}, Error: {$e->getMessage()}";
            }
        }

        return ['processed' => $processedCount, 'success' => $successCount, 'failed' => $failedCount, 'errors' => $errors];
    }

    private function _prepareWooAttributes(array $allVariants, array $attributeMap, array $variationAttributeNames): array {
        $wooAttributes = [];
        $definedAttributes = [];

        $potentialAttributes = ['brand_name' => 'برند', 'model_name' => 'مدل', 'color_name' => 'رنگ', 'size' => 'سایز', 'gender' => 'جنسیت', 'age_group' => 'رده سنی'];

        foreach ($potentialAttributes as $key => $centralName) {
            $options = [];
            foreach ($allVariants as $variant) {
                if (!empty($variant[$key])) {
                    $options[] = $variant[$key];
                }
            }

            if (!empty($options)) {
                $wooName = $attributeMap[$centralName] ?? $centralName;
                $isForVariation = in_array($centralName, $variationAttributeNames);
                
                $definedAttributes[$wooName] = [
                    'name' => $wooName,
                    'options' => array_values(array_unique($options)),
                    'visible' => true,
                    'variation' => $isForVariation
                ];
            }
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
                    $wooName = $attributeMap[$centralName] ?? $centralName;
                    $variationAttributes[] = [
                        'name'   => $wooName,
                        'option' => $variantData[$key]
                    ];
                }
            }

            $inventoryData = $this->inventoryService->getStockBySku($variantData['sku']);
            $totalStock = 0;
            if (is_array($inventoryData)) {
                foreach ($inventoryData as $inv) {
                    if (isset($inv['warehouse_id']) && in_array((int)$inv['warehouse_id'], ALLOWED_WOO_WAREHOUSES)) {
                        $totalStock += (int)($inv['quantity'] ?? 0);
                    }
                }
            }

            $variationData = [
                'sku'            => $variantData['sku'],
                'regular_price'  => (string)$variantData['base_selling_price'],
                'manage_stock'   => true,
                'stock_quantity' => $totalStock,
                'attributes'     => $variationAttributes
            ];

            if (!empty($variantData['woocommerce_product_id'])) {
                $variationData['id'] = $variantData['woocommerce_product_id'];
                $variationsToUpdate[] = $variationData;
            } else {
                $variationsToCreate[] = $variationData;
            }
        }
        
        return [
            'create' => $variationsToCreate,
            'update' => $variationsToUpdate
        ];
    }

    private function _getProductTags(array $skus): array {
        if (empty($skus)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($skus), '?'));
        
        $query = "SELECT DISTINCT t.name 
                  FROM tags t
                  JOIN taggables tg ON t.id = tg.tag_id
                  WHERE tg.taggable_type = 'variant' 
                  AND tg.taggable_id IN ($placeholders)";
        
        $stmt = $this->db->prepare($query);
        $stmt->execute($skus);
        
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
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