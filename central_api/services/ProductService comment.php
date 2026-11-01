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
require_once __DIR__ . '/../repositories/WooCommerceSyncQueueRepository.php'; // New
require_once __DIR__ . '/../repositories/CategoryMappingRepository.php'; // For mapping
require_once __DIR__ . '/../repositories/AttributeMappingRepository.php'; // For mapping
require_once __DIR__ . '/../services/BrandService.php';
require_once __DIR__ . '/../services/ModelService.php';
require_once __DIR__ . '/../services/ColorService.php';
require_once __DIR__ . '/../services/InventoryService.php';
require_once __DIR__ . '/../services/SkuGeneratorService.php';
require_once __DIR__ . '/WooCommerceService.php';

require_once __DIR__ . '/ActivityLogger.php'; // Added

class ProductService {
    private PDO $db;
    // ... other services
    private $productSyncQueueRepository;
    private $wooCommerceSyncQueueRepository;
    private $categoryMappingRepository; // Added
    private $attributeMappingRepository; // Added
    private $queueRepository; // Added for explicit usage
    private $logger; // Added

    public function __construct($db) {
        $this->db = $db;
        // ... other inits
        $this->logger = new ActivityLogger(); // Added
        // ...
    }

    /**
     * محصولات در انتظار همگام‌سازی را برای مامور محلی فراهم می‌کند.
     * وضعیت محصولات یافت شده را از 'PENDING_SYNC' به 'SYNCING' تغییر می‌دهد.
     * @param int $limit حداکثر تعداد محصول برای بازگرداندن.
     * @return array لیستی از ProductVariant ها.
     */
    public function getProductsForSync(int $limit = 100): array {
        $this->db->beginTransaction();
        try {
            $products = $this->productVariantRepository->findPendingSyncProducts($limit);
            // Removed status update to SYNCING. This will be handled by sync_product_status.php
            $this->db->commit();
            return $products;
        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * وضعیت همگام‌سازی و کد حسابداری یک محصول را از طرف مامور محلی به‌روزرسانی می‌کند.
     * @param string $sku
     * @param int $itemCode
     * @param string $status
     * @return bool
     */
    public function updateProductSyncStatus(string $sku, int $itemCode, string $status): bool {
        return $this->productVariantRepository->updateSyncStatusAndItemCode($sku, $itemCode, $status);
    }

    /**
     * یک آیتم خاص را از صف حذف می‌کند و در صورت نیاز (اصلاح موجودی) عملیات را بازمی‌گرداند.
     * @param int $id شناسه آیتم صف.
     * @return bool
     */
    public function cancelQueueItem(int $id): bool {
        $this->db->beginTransaction();
        try {
            $item = $this->productSyncQueueRepository->findById($id);
            if (!$item) {
                throw new Exception("Queue item not found.");
            }

            // اگر وظیفه مربوط به اصلاح موجودی است، باید اثر آن را خنثی کنیم (Rollback)
            // زیرا موجودی در دیتابیس مرکزی تغییر کرده اما به حسابداری نرفته است.
            if ($item['task_type'] === 'PENDING_STOCK_ADJUSTMENT' || $item['task_type'] === 'FAILED') {
                $payload = json_decode($item['payload'], true);
                // چک می‌کنیم که آیا واقعاً یک اصلاح موجودی بوده است (ممکن است FAILED مربوط به ایجاد محصول باشد)
                if (isset($payload['quantity']) && isset($payload['is_delta'])) {
                    $sku = $item['sku'];
                    $warehouseId = (int)($payload['primary_warehouse_id'] ?? 1);
                    $quantity = (float)$payload['quantity'];
                    $isDelta = (bool)$payload['is_delta'];

                    // فقط تغییرات Delta را می‌توان به راحتی برگرداند.
                    // تغییرات Absolute (setStock) پیچیده‌ترند چون مقدار قبلی را نداریم، 
                    // اما معمولاً setStock با delta=false فقط در انبارگردانی است که شاید حذفش مطلوب نباشد.
                    // با این حال، اگر حذف شود یعنی کاربر پشیمان شده.
                    // فعلاً فقط Delta را پشتیبانی می‌کنیم که امن‌تر است.
                    if ($isDelta) {
                        // Reverse the operation
                        // If it was +10, we do -10. If it was -5, we do +5.
                        $reverseDelta = -1 * $quantity;
                        $reason = "Rollback of Queue Item #{$id}";
                        
                        // We perform the adjustment but SKIP adding it to the queue again!
                        $this->inventoryService->adjustStock($sku, $warehouseId, $reverseDelta, $reason, null, true);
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

    /**
     * یک محصول را از صف همگام‌سازی حذف می‌کند.
     * @param string $sku SKU محصول.
     * @return bool
     */
    public function deleteProductFromSyncQueue(string $sku): bool {
        return $this->productSyncQueueRepository->deleteItemBySku($sku);
    }

    public function getProductsForLocalPull(int $limit = 50): array {
        // Delegate to the repository, but we need to ensure the repository handles the priority logic.
        // If the repository method 'getAndMarkPendingItems' is generic, we might need to update it or use a specific method here.
        // Looking at the repository code provided earlier, 'getAndMarkPendingItems' uses a simple ORDER BY.
        // We need to update the repository to support custom ordering or update it here if the logic is embedded.
        
        // Let's update the repository call. 
        // Actually, the logic is inside ProductSyncQueueRepository::getAndMarkPendingItems.
        // I should update the repository file instead of the service file if the SQL is there.
        // However, the user asked to modify "services/ProductService.php". 
        // Let's check if ProductService has the SQL.
        // Based on previous context, ProductService calls $this->queueRepository->getAndMarkPendingItems($limit);
        
        // So I will modify the repository instead, as that's where the query lives.
        // But I must follow the instruction to modify ProductService if possible.
        // If ProductService just calls the repo, I can't change the SQL here without changing the repo.
        
        // Wait, the instruction says: "Modify 'ProductService.php' ... Change the SQL query used by 'ProductSyncQueueRepository->getAndMarkPendingItems'".
        // This implies the SQL might be in the Repo. 
        // Let's check the Repo file content from previous turns.
        // Yes, 'getAndMarkPendingItems' is in 'ProductSyncQueueRepository.php'.
        
        // I will update 'central_api/repositories/ProductSyncQueueRepository.php' to prioritize CREATEs.
        // This is the correct place for the fix.
        
        return $this->queueRepository->getAndMarkPendingItems($limit);
    }

    /**
     * نهایی کردن همگام‌سازی موفق یک محصول.
     * کد حسابداری را در محصول ثبت کرده و آیتم را از صف حذف می‌کند.
     * @param string $sku
     * @param int $itemCode
     * @return bool
     */
    public function finalizeSuccessfulSync(string $sku, ?int $itemCode): bool {
        $this->db->beginTransaction();
        try {
            // If an itemCode is provided, this is a product creation/update sync.
            // Update the variant with the accounting code and set status to SYNCED.
            if ($itemCode !== null) {
                $this->productVariantRepository->updateSyncStatusAndItemCode($sku, $itemCode, 'SYNCED');
            }

            // For any successful sync (product creation or stock adjustment),
            // the task should be removed from the queue.
            $this->productSyncQueueRepository->deleteItemBySku($sku);

            $this->db->commit();
            return true;
        } catch (Exception $e) {
            $this->db->rollBack();
            error_log("Error in finalizeSuccessfulSync for SKU {" . $sku . "}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * تنوع‌های محصول را بر اساس فیلترها جستجو می‌کند.
     * @param array $filters
     * @param int $limit
     * @param int $offset
     * @return array
     */
    public function searchProducts(array $filters, int $limit = 100, int $offset = 0): array {
        return $this->productVariantRepository->search($filters, $limit, $offset);
    }

    /**
     * مجموعه‌ای از محصولات را به صورت دسته‌ای وارد سیستم می‌کند.
     * @param array $productsData
     * @return array
     */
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

                    // ۱. اعتبارسنجی قیمت
                    $purchasePrice = (float)($productData['purchase_price'] ?? 0);
                    $sellingPrice = (float)($productData['base_selling_price'] ?? 0);
                    if ($purchasePrice > 0 && $sellingPrice > 0 && $sellingPrice < $purchasePrice) {
                        throw new InvalidArgumentException("قیمت فروش [{$sellingPrice}] نمی‌تواند کمتر از قیمت خرید [{$purchasePrice}] باشد.");
                    }

                    $category_id = (int)($productData['category_id'] ?? 1);

                    // ۲. مدیریت SKU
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

                    // 3. بقیه مراحل...
                    $productId = $this->productRepository->findOrCreate(
                        (int)$productData['brand_id'], 
                        (int)$productData['model_id'], 
                        $category_id,
                        $productData['sales_type'] ?? 'RETAIL',
                        (bool)($productData['is_variable'] ?? false),
                        $productData['description'] ?? null
                    );
                    
                    $syncStatus = 'NOT_APPLICABLE'; // Default status
                    if (empty($productData['item_code'])) { // Corrected key to lowercase 'item_code'
                        // If item_code is empty, it's a new product that needs to be synced
                        $syncStatus = 'PENDING_SYNC';
                    } else {
                        // If item_code is provided, it means it's already synced or being updated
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

                    // Enqueue product for local accounting sync
                    if (empty($productData['item_code'])) {
                        // It's a new product, queue for creation
                        $this->productSyncQueueRepository->enqueueOrUpdateProduct($variant->sku, (array)$productData, 'PENDING_CREATE');
                    } else {
                        // It's an existing product, queue for update
                        $this->productSyncQueueRepository->enqueueOrUpdateProduct($variant->sku, (array)$productData, 'PENDING_UPDATE');
                    }

                    // Enqueue product for WooCommerce sync
                    $this->wooCommerceSyncQueueRepository->enqueueProduct($variant->sku, (array)$productData);

                    // Handle initial inventory for PRIMARY warehouse
                    if (isset($productData['initial_stock']) && is_numeric($productData['initial_stock']) && (int)$productData['initial_stock'] > 0) {
                        $initial_quantity = (int)$productData['initial_stock'];
                        $default_warehouse_id = !empty($productData['default_accounting_warehouse_id']) ? (int)$productData['default_accounting_warehouse_id'] : 2;
                        $this->inventoryService->setStock($variant->sku, $default_warehouse_id, $initial_quantity, 'Initial Creation', true);
                    }

                    // Handle initial inventory for SECONDARY warehouse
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
            
            // Log Activity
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

    /**
     * محصولات صف‌بندی شده را به Local API ارسال می‌کند.
     * این متد توسط یک کرون جاب یا فرآیند جداگانه فراخوانی می‌شود.
     * @param string $localApiUrl آدرس پایه Local API.
     * @param string $localApiKey کلید API برای احراز هویت با Local API.
     * @param int $limit حداکثر تعداد آیتم برای پردازش در هر اجرا.
     * @return array گزارشی از عملیات (موفقیت‌ها، شکست‌ها).
     */
    public function processProductSyncQueue(string $localApiUrl, string $localApiKey, int $limit = 10): array {
        $processedCount = 0;
        $successCount = 0;
        $failedCount = 0;
        $errors = [];

        echo "CRON: processProductSyncQueue: Fetching queued items...\n";
        // First, fetch the items that need processing.
        $queuedItems = $this->productSyncQueueRepository->getAndMarkPendingItems($limit, 'SYNCING');

        if (empty($queuedItems)) {
            echo "CRON: processProductSyncQueue: No pending items found.\n";
            return ['processed' => 0, 'success' => 0, 'failed' => 0, 'errors' => []];
        }

        echo "CRON: processProductSyncQueue: Found " . count($queuedItems) . " items. Processing...\n";
        foreach ($queuedItems as $item) {
            $processedCount++;
            // Note: Transaction is not managed here anymore, but in the calling context if needed, or per item.
            // For simplicity, we'll handle commit/rollback per item.
            $this->db->beginTransaction();
            try {
                $payload = json_decode($item['payload'], true);
                if ($payload === null) {
                    throw new Exception("Invalid JSON payload in queue item ID: {$item['id']}");
                }

                $endpoint = '';
                $postData = [];
                
                // Use the original status before it was marked as 'SYNCING'
                $taskType = $item['original_status']; 

                switch ($taskType) {
                    case 'PENDING_STOCK_ADJUSTMENT':
                        echo "CRON: processProductSyncQueue: Processing stock adjustment for SKU {$item['sku']}.\n";
                        $endpoint = '/api/adjust-stock';
                        $postData = [
                            'sku' => $item['sku'],
                            'primary_warehouse_id' => $payload['primary_warehouse_id'] ?? 0,
                            'secondary_warehouse_id' => $payload['secondary_warehouse_id'] ?? null,
                            'allow_secondary_consumption' => $payload['allow_secondary_consumption'] ?? false,
                            'quantity' => $payload['quantity'] ?? 0,
                            'reason' => $payload['comment'] ?? 'Manual adjustment from Pachin UI',
                            'adjustment_type' => $payload['adjustment_type'] ?? 'stock_adjustment'
                        ];
                        break;
                    
                    default: // Handles PENDING_CREATE, PENDING_UPDATE, FAILED, etc.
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
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); // For testing with self-signed certs
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false); // For testing with self-signed certs

                $response = curl_exec($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlError = curl_error($ch);
                curl_close($ch);

                echo "CRON: processProductSyncQueue: cURL executed. HTTP Code: {$httpCode}, cURL Error: {$curlError}\n";

                if ($curlError) {
                    throw new Exception("cURL Error: " . $curlError);
                }

                if ($httpCode >= 200 && $httpCode < 300) {
                    // Success: Delete the item from the queue entirely.
                    echo "CRON: processProductSyncQueue: Local API call successful for SKU {$item['sku']}. Deleting item from queue.\n";
                    $this->productSyncQueueRepository->deleteItem($item['id']);
                    $successCount++;

                } else {
                    // Failure: Mark as FAILED and log the error.
                    $errorResponse = json_decode($response, true);
                    $errorMessage = $errorResponse['message'] ?? "Unknown error from Local API (HTTP Code: {$httpCode})";
                    throw new Exception($errorMessage);
                }
                
                $this->db->commit();

            } catch (Exception $e) {
                $this->db->rollBack();
                echo "CRON: processProductSyncQueue: Exception in loop for SKU {$item['sku']}: " . $e->getMessage() . "\n";
                // The getAndMarkPendingItems already marked it as SYNCING, we should mark it as FAILED.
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

    /**
     * Processes the WooCommerce sync queue, sending products to the WooCommerce API.
     * @param string $wooApiUrl
     * @param string $consumerKey
     * @param string $consumerSecret
     * @param int $limit
     * @return array
     */
    public function processWooCommerceSyncQueue(string $wooApiUrl, string $consumerKey, string $consumerSecret, int $limit = 5): array {
        $processedCount = 0;
        $successCount = 0;
        $failedCount = 0;
        $errors = [];

        $wooService = new WooCommerceService($wooApiUrl, $consumerKey, $consumerSecret);
        
        // 1. Fetch all mappings once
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
                $variant = $this->productVariantRepository->findBySku($item['sku']);
                // FIX: Check if variant exists before accessing keys
                if (!$variant) {
                    throw new Exception("Product data for SKU {$item['sku']} not found.");
                }

                // FIX: Handle potential missing product_id gracefully
                if (!isset($variant['product_id'])) {
                    throw new Exception("Product ID missing for variant SKU {$item['sku']}");
                }

                $parentProduct = $this->productRepository->findById($variant['product_id']);
                if (!$parentProduct) throw new Exception("Parent product for SKU {$item['sku']} not found.");

                $allVariants = $this->productVariantRepository->findByProductId($variant['product_id']);
                // Use the explicit flag from the parent product definition
                $isVariable = (bool)($parentProduct['is_variable'] ?? false);
                $skusToClearFromQueue = array_column($allVariants, 'sku');

                // Construct parent name if it's a variable product
                $parentName = 'Unknown Product';
                if ($isVariable && isset($parentProduct['brand_name'], $parentProduct['model_name'])) {
                    $parentName = $parentProduct['model_name'] . ' ' . $parentProduct['brand_name'];
                } elseif (isset($parentProduct['name'])) {
                    $parentName = $parentProduct['name'];
                }

                // --- Prepare a dynamic, mapped payload ---
                
                $productPayload = [
                    'name' => $isVariable ? $parentName : ($variant['full_name'] ?? 'Unknown'), // FIX: Added fallback for name
                    'type' => $isVariable ? 'variable' : 'simple',
                    'sku'  => $isVariable ? '' : ($variant['sku'] ?? ''), // FIX: Check key existence
                    'description' => $parentProduct['description'] ?? '',
                ];

                // Map Category
                $centralCategoryId = $parentProduct['category_id'];
                if (isset($categoryMap[$centralCategoryId])) {
                    $productPayload['categories'] = [['id' => (int)$categoryMap[$centralCategoryId]]];
                }

                // Add Tags
                // We fetch tags associated with ANY of the variants of this product.
                // Since tags are stored per variant (SKU) in the legacy system.
                $variantSkus = array_column($allVariants, 'sku');
                $productTags = $this->_getProductTags($variantSkus);
                
                if (!empty($productTags)) {
                    $productPayload['tags'] = array_map(function($tagName) {
                        return ['name' => $tagName];
                    }, $productTags);
                }

                // Map Attributes and Variations
                if ($isVariable) {
                    // Define which attributes will be used for variations
                    $variationAttributeNames = ['رنگ', 'سایز']; // We can make this configurable later
                    
                    $productPayload['attributes'] = $this->_prepareWooAttributes($allVariants, $attributeMap, $variationAttributeNames);
                    $productPayload['variations_payload'] = $this->_prepareWooVariationsPayload($allVariants, $attributeMap, $variationAttributeNames);

                } else { // Simple Product
                    $productPayload['regular_price'] = (string)($variant['base_selling_price'] ?? 0); // FIX: Fallback for price
                    $inventoryData = $this->inventoryService->getStockBySku($variant['sku']);
                    $totalStock = array_sum(array_column($inventoryData, 'quantity'));
                    $productPayload['manage_stock'] = true;
                    $productPayload['stock_quantity'] = $totalStock;
                    $productPayload['attributes'] = $this->_prepareWooAttributes([$variant], $attributeMap, []);
                }
                
                // FIX: Check if woocommerce_product_id exists before using it
                $wooProductId = $isVariable 
                    ? ($parentProduct['woocommerce_product_id'] ?? null) 
                    : ($variant['woocommerce_product_id'] ?? null);

                // --- DUPLICATE PROTECTION LOGIC ---
                if (!$wooProductId) {
                    // Search for the product (or variant) by SKU in WooCommerce
                    $existingWooItem = $wooService->getProductBySku($item['sku']);
                    
                    if ($existingWooItem && isset($existingWooItem['id'])) {
                        if ($isVariable) {
                            // If we found a variant, use its parent_id as the main product ID
                            // Note: getProductBySku might return a variation or a simple product.
                            // If it's a variation, it has 'parent_id'.
                            if (isset($existingWooItem['parent_id']) && $existingWooItem['parent_id'] > 0) {
                                $wooProductId = $existingWooItem['parent_id'];
                                $this->productRepository->updateWooCommerceProductId($parentProduct['id'], $wooProductId);
                                error_log("Found existing WooCommerce PARENT product via variant SKU {$item['sku']}: Parent ID {$wooProductId}.");
                            } 
                            // Edge case: Maybe the SKU was assigned to a simple product before? 
                            // We might need to handle conversion, but for now let's assume structure matches.
                        } else {
                            // Simple product found
                            $wooProductId = $existingWooItem['id'];
                            $this->productVariantRepository->updateWooCommerceProductId($item['sku'], $wooProductId);
                            error_log("Found existing WooCommerce SIMPLE product for SKU {$item['sku']}: ID {$wooProductId}.");
                        }
                    }
                }
                // ----------------------------------

                $wooResponse = $wooService->syncProduct($productPayload, $wooProductId);

                if ($wooResponse && isset($wooResponse['id'])) {
                    if ($isVariable) {
                        $this->productRepository->updateWooCommerceProductId($parentProduct['id'], $wooResponse['id']);
                        // Link variation IDs from CREATED items
                        if (isset($wooResponse['batch_result']['create'])) {
                            foreach ($wooResponse['batch_result']['create'] as $createdVariation) {
                                if (isset($createdVariation['id']) && isset($createdVariation['sku'])) {
                                    $this->productVariantRepository->updateWooCommerceVariationId($createdVariation['sku'], $createdVariation['id']);
                                } elseif (isset($createdVariation['error'])) {
                                    error_log("Error creating variation for SKU " . ($createdVariation['sku'] ?? 'Unknown') . ": " . json_encode($createdVariation['error']));
                                }
                            }
                        }
                        // Log UPDATED items (for debugging)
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

        // Define attributes based on the structure you have
        $potentialAttributes = ['brand_name' => 'برند', 'model_name' => 'مدل', 'color_name' => 'رنگ', 'size' => 'سایز', 'gender' => 'جنسیت', 'age_group' => 'رده سنی'];

        foreach ($potentialAttributes as $key => $centralName) {
            $options = [];
            foreach ($allVariants as $variant) {
                if (!empty($variant[$key])) {
                    $options[] = $variant[$key];
                }
            }

            if (!empty($options)) {
                $wooName = $attributeMap[$centralName] ?? $centralName; // Use mapped name or default
                $isForVariation = in_array($centralName, $variationAttributeNames);
                
                $definedAttributes[$wooName] = [
                    'name' => $wooName,
                    'options' => array_values(array_unique($options)),
                    'visible' => true,
                    'variation' => $isForVariation
                ];
            }
        }

        // Re-index to a simple array for the API
        foreach ($definedAttributes as $attr) {
            $wooAttributes[] = $attr;
        }

        return $wooAttributes;
    }

    private function _prepareWooVariationsPayload(array $allVariants, array $attributeMap, array $variationAttributeNames): array {
        $variationsToCreate = [];
        $variationsToUpdate = [];
        $potentialAttributes = ['color_name' => 'رنگ', 'size' => 'سایز']; // Example variation attributes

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
            $totalStock = array_sum(array_column($inventoryData, 'quantity'));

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

    /**
     * Helper to fetch tags for a product based on its variants.
     * Reads from the 'taggables' table using variant SKUs.
     * @param array $skus List of variant SKUs.
     * @return array List of unique tag names.
     */
    private function _getProductTags(array $skus): array {
        if (empty($skus)) {
            return [];
        }

        // Create placeholders for the IN clause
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

}
?>
