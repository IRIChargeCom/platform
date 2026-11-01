<?php
/**
 * ===================================================================
 * Smart Price Updater - Price Update Executor
 * ===================================================================
 * مجری تراکنشی اعمال تغییرات قیمت در پایگاه داده و همگام‌سازی با صف‌ها
 * 
 * ویژگی‌ها:
 * ۱. اجرای ۱۰۰٪ تراکنشی (Atomic Transaction) جهت جلوگیری از به‌روزرسانی ناقص
 * ۲. ثبت دقیق تاریخچه تغییرات در جدول `price_update_logs`
 * ۳. ارسال همزمان کالاها به صف همگام‌سازی ووکامرس و انبار محلی
 * ۴. ذخیره اختیاری تنظیمات سایز برای والدهای ترکیبی جهت استفاده‌های بعدی
 * ۵. طراحی مستقل و MCP-Ready
 */

namespace Services\PriceUpdater;

use PDO;
use Exception;
use ProductSyncQueueRepository;
use WooCommerceSyncQueueRepository;

require_once __DIR__ . '/../../repositories/ProductSyncQueueRepository.php';
require_once __DIR__ . '/../../repositories/WooCommerceSyncQueueRepository.php';

class PriceUpdateExecutor {
    private PDO $db;
    private Logger $logger;
    private MappingService $mappingService;
    private ProductSyncQueueRepository $localQueue;
    private WooCommerceSyncQueueRepository $wooQueue;

    public function __construct(PDO $db, ?Logger $logger = null, ?MappingService $mappingService = null) {
        $this->db = $db;
        $this->logger = $logger ?? new Logger($db);
        $this->mappingService = $mappingService ?? new MappingService($db, $this->logger);
        $this->localQueue = new ProductSyncQueueRepository($db);
        $this->wooQueue = new WooCommerceSyncQueueRepository($db);
    }

    /**
     * اعمال نهایی لیست تغییرات تایید شده
     *
     * @param array $itemsToApply آیتم‌های نهایی تأیید شده توسط کاربر
     * @param array $metadata اطلاعات کلی بچ (batch_id, brand_id, category_id, applied_by, source_file...)
     * @return array
     */
    public function executeUpdates(array $itemsToApply, array $metadata): array {
        $batchId = $metadata['batch_id'] ?? ('batch_' . date('Ymd_His') . '_' . substr(md5(uniqid()), 0, 6));
        $brandId = (int)($metadata['brand_id'] ?? 0);
        $categoryId = !empty($metadata['category_id']) ? (int)$metadata['category_id'] : null;
        $appliedBy = $metadata['applied_by'] ?? 'سیستم';
        $sourceFile = $metadata['source_file'] ?? null;
        $pricingModel = $metadata['pricing_model_used'] ?? 'percentage_markup';
        $profitPercent = (float)($metadata['profit_percent_used'] ?? 80.00);

        if (empty($itemsToApply)) {
            return [
                'success' => false,
                'affected_products' => 0,
                'error' => 'هیچ محصولی برای اعمال تغییرات انتخاب نشده است.'
            ];
        }

        $totalUpdatedVariants = 0;
        $updatedModelsCount = 0;

        $this->db->beginTransaction();

        try {
            // ۱. ایجاد شناسنامه دسته‌ای در جدول `price_update_batches`
            $stmtBatch = $this->db->prepare("
                INSERT INTO price_update_batches 
                (id, category_id, brand_id, source_file, pricing_model_used, profit_percent_used, total_items, status, applied_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'draft', ?)
            ");
            $stmtBatch->execute([
                $batchId, $categoryId, $brandId, $sourceFile, $pricingModel, $profitPercent, count($itemsToApply), $appliedBy
            ]);

            // آماده‌سازی کوئری‌های پرکاربرد
            $stmtUpdateVariant = $this->db->prepare("
                UPDATE product_variants 
                SET purchase_price = ?, base_selling_price = ?, pack_size = COALESCE(?, pack_size) 
                WHERE sku = ?
            ");

            $stmtInsertLog = $this->db->prepare("
                INSERT INTO price_update_logs 
                (batch_id, category_id, brand_id, model_id, model_name, sku, size, old_purchase_price, new_purchase_price, old_selling_price, new_selling_price, change_percent, source_file, applied_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            // ۲. پیمایش و اعمال تک‌تک آیتم‌های تایید شده
            $enqueuedWooProductIds = []; // نگهداری والدهایی که قبلاً یک متغیر نماینده از آن‌ها به صف ووکامرس ارسال شده
            foreach ($itemsToApply as $item) {
                $modelId = (int)($item['model_id'] ?? 0);
                $modelName = $item['model_name'] ?? '';
                $newPurchase = (float)($item['new_purchase_price'] ?? 0);
                $newSelling = (float)($item['new_selling_price'] ?? 0);
                $selectedSkus = $item['selected_skus'] ?? [];

                // اگر selected_skus ارسال نشده بود ولی variants در دسترس بود
                if (empty($selectedSkus) && !empty($item['variants']) && is_array($item['variants'])) {
                    $targetSizes = !empty($item['selected_sizes']) && is_array($item['selected_sizes']) ? $item['selected_sizes'] : [];
                    foreach ($item['variants'] as $v) {
                        if (!empty($v['sku'])) {
                            if (empty($targetSizes) || in_array(strval($v['size'] ?? ''), array_map('strval', $targetSizes))) {
                                $selectedSkus[] = $v['sku'];
                            }
                        }
                    }
                }

                // راهکار ایمنی نهایی (Safety Fallback): در صورتی که selected_skus هنوز خالی باشد اما model_id معتبر باشد، SKUها مستقیم از دیتابیس استخراج می‌شوند
                if (empty($selectedSkus) && $modelId > 0) {
                    if (!empty($item['selected_sizes']) && is_array($item['selected_sizes'])) {
                        $sizePlaceholders = implode(',', array_fill(0, count($item['selected_sizes']), '?'));
                        $stmtSkus = $this->db->prepare("
                            SELECT pv.sku 
                            FROM product_variants pv 
                            JOIN products p ON pv.product_id = p.id 
                            WHERE p.model_id = ? AND pv.size IN ($sizePlaceholders)
                        ");
                        $params = array_merge([$modelId], $item['selected_sizes']);
                        $stmtSkus->execute($params);
                        $selectedSkus = $stmtSkus->fetchAll(PDO::FETCH_COLUMN);
                    } else {
                        $stmtSkus = $this->db->prepare("
                            SELECT pv.sku 
                            FROM product_variants pv 
                            JOIN products p ON pv.product_id = p.id 
                            WHERE p.model_id = ?
                        ");
                        $stmtSkus->execute([$modelId]);
                        $selectedSkus = $stmtSkus->fetchAll(PDO::FETCH_COLUMN);
                    }
                }

                if (empty($selectedSkus) || $newPurchase <= 0) {
                    continue;
                }

                // ثبت این اتصال در حافظه دائمی سیستم (تا در دفعات بعدی خودکار در تأییدشده‌ها قرار گیرد)
                $extractedName = $item['extracted_name'] ?? ($item['name'] ?? '');
                $supplierCode = $item['supplier_code'] ?? ($item['code'] ?? null);
                if (!empty($extractedName) && $brandId > 0 && $modelId > 0) {
                    $this->mappingService->saveConfirmedMapping(
                        $brandId,
                        $extractedName,
                        $supplierCode,
                        $modelId,
                        $modelName,
                        $item['selected_sizes'] ?? null,
                        true
                    );
                }

                // ذخیره اختیاری Override سایز برای والدهای ترکیبی
                if (!empty($item['save_override']) && !empty($item['supplier_term']) && !empty($item['selected_sizes'])) {
                    $conflictRes = $item['conflict_resolution'] ?? 'manual';
                    $this->mappingService->saveModelSizeOverride(
                        $brandId, 
                        $modelId, 
                        $item['supplier_term'], 
                        $item['selected_sizes'], 
                        $conflictRes
                    );
                }

                // دریافت مشخصات فعلی این SKUها از دیتابیس
                $placeholders = implode(',', array_fill(0, count($selectedSkus), '?'));
                $stmtFetch = $this->db->prepare("
                    SELECT sku, full_name, size, purchase_price, base_selling_price, wholesale_selling_price, age_group, product_id, color_id, pack_size, ItemCode
                    FROM product_variants 
                    WHERE sku IN ($placeholders)
                ");
                $stmtFetch->execute($selectedSkus);
                $currentVariants = $stmtFetch->fetchAll(PDO::FETCH_ASSOC);

                $hasModelChanges = false;
                foreach ($currentVariants as $var) {
                    $sku = $var['sku'];
                    $oldPurchase = (float)$var['purchase_price'];
                    $oldSelling = (float)$var['base_selling_price'];

                    // بررسی تغییر واقعی قیمت (حداقل ۱ تومان تفاوت)
                    $isPurchaseChanged = abs($oldPurchase - $newPurchase) >= 1.0;
                    $isSellingChanged = abs($oldSelling - $newSelling) >= 1.0;

                    if (!$isPurchaseChanged && !$isSellingChanged) {
                        // قیمت خرید و فروش دقیقاً یکسان است؛ نیازی به تغییر در دیتابیس یا ارسال بیهوده به صف ووکامرس نیست
                        continue;
                    }

                    $hasModelChanges = true;
                    $changePercent = ($oldPurchase > 0) ? round((($newPurchase - $oldPurchase) / $oldPurchase) * 100, 2) : 0;
                    $itemPackQty = !empty($item['pack_qty']) ? (int)$item['pack_qty'] : null;

                    // آپدیت در جدول product_variants
                    $stmtUpdateVariant->execute([$newPurchase, $newSelling, $itemPackQty, $sku]);

                    // ثبت در تاریخچه لاگ‌ها
                    $stmtInsertLog->execute([
                        $batchId,
                        $categoryId,
                        $brandId,
                        $modelId,
                        $modelName,
                        $sku,
                        $var['size'],
                        $oldPurchase,
                        $newPurchase,
                        $oldSelling,
                        $newSelling,
                        $changePercent,
                        $sourceFile,
                        $appliedBy
                    ]);

                    // آماده‌سازی رکورد جهت صف‌های همگام‌سازی
                    $syncPayload = $var;
                    $syncPayload['purchase_price'] = $newPurchase;
                    $syncPayload['base_selling_price'] = $newSelling;
                    unset($syncPayload['initial_stock'], $syncPayload['pack_size']);

                    // افزودن به صف محلی برای تک‌تک SKUهای تغییریافته (سیستم حسابداری تغییرات هر متغیر را جداگانه دریافت می‌کند)
                    $this->localQueue->enqueueOrUpdateProduct($sku, $syncPayload, 'PENDING_UPDATE');

                    // افزودن به صف ووکامرس:
                    // از آنجا که پردازش صف ووکامرس (ProductService) با دریافت یک متغیر، تمامی متغیرهای خواهر/برادر آن والد را
                    // واکشی کرده و به صورت یکجا و دسته‌ای (Batch Variations) همگام‌سازی و از صف پاک می‌کند،
                    // بنابراین به ازای هر محصول والد (product_id) تنها ارسال یک متغیر نماینده کفایت می‌کند.
                    $productId = (int)($var['product_id'] ?? 0);
                    if ($productId > 0) {
                        if (!isset($enqueuedWooProductIds[$productId])) {
                            $this->wooQueue->enqueueProduct($sku, ['action' => 'UPDATE', 'sku' => $sku]);
                            $enqueuedWooProductIds[$productId] = true;
                        }
                    } else {
                        // در صورت نبود شناسه والد (مانند محصولات ساده)، خود متغیر ارسال می‌شود
                        $this->wooQueue->enqueueProduct($sku, ['action' => 'UPDATE', 'sku' => $sku]);
                    }

                    $totalUpdatedVariants++;
                }

                if ($hasModelChanges) {
                    $updatedModelsCount++;
                }
            }

            // ۳. تکمیل شناسنامه دسته‌ای
            $stmtUpdateBatch = $this->db->prepare("
                UPDATE price_update_batches 
                SET updated_items = ?, status = 'applied', applied_at = CURRENT_TIMESTAMP 
                WHERE id = ?
            ");
            $stmtUpdateBatch->execute([$totalUpdatedVariants, $batchId]);

            // تایید نهایی تراکنش
            $this->db->commit();

            $wooQueueCount = count($enqueuedWooProductIds);
            $this->logger->logInfo("Batch price update applied successfully", [
                'batch_id' => $batchId,
                'updated_variants' => $totalUpdatedVariants,
                'updated_models' => $updatedModelsCount,
                'woo_enqueued_parents' => $wooQueueCount
            ]);

            $message = ($totalUpdatedVariants > 0)
                ? "تعداد $totalUpdatedVariants متغیر کالا از $updatedModelsCount مدل تغییر قیمت داشتند و در دیتابیس و صف حسابداری ثبت شدند ($wooQueueCount بسته والد جهت همگام‌سازی دسته‌ای به صف ووکامرس ارسال شد)."
                : "تمام قیمت‌های اقلام انتخابی از قبل با دیتابیس یکسان بودند و هیچ متغیری نیازمند تغییر یا ارسال به صف ووکامرس نبود.";

            return [
                'success' => true,
                'batch_id' => $batchId,
                'affected_products' => $totalUpdatedVariants,
                'affected_models' => $updatedModelsCount,
                'woo_enqueued_parents' => $wooQueueCount,
                'message' => $message
            ];

        } catch (Exception $e) {
            $this->db->rollBack();
            $this->logger->logError('database_error', "خطای تراکنش در اعمال قیمت‌ها: " . $e->getMessage(), [
                'batch_id' => $batchId,
                'brand_id' => $brandId,
                'trace' => $e->getTraceAsString()
            ]);

            return [
                'success' => false,
                'batch_id' => $batchId,
                'affected_products' => 0,
                'error' => 'خطای سیستمی در ثبت قیمت‌ها: ' . $e->getMessage()
            ];
        }
    }
}
