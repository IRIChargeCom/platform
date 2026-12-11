<?php
/**
 * InventoryService
 * 
 * این سرویس، لایه منطق کسب‌وکار برای تمام عملیات‌های مربوط به موجودی است.
 * تمام تغییرات در موجودی باید از طریق این سرویس انجام شود تا از ثبت تاریخچه اطمینان حاصل شود.
 */

require_once __DIR__ . '/../repositories/InventoryRepository.php';
require_once __DIR__ . '/../repositories/ProductSyncQueueRepository.php'; // Added
require_once __DIR__ . '/../repositories/WooCommerceSyncQueueRepository.php'; // Added for Real-time WC Sync
require_once __DIR__ . '/../repositories/ProductVariantRepository.php'; // Added for Telegram update
require_once __DIR__ . '/AtpCalculator.php';
require_once __DIR__ . '/ActivityLogger.php'; // Added
require_once __DIR__ . '/TelegramProductService.php'; // Added

class InventoryService {
    private InventoryRepository $inventoryRepository;
    private ProductSyncQueueRepository $queueRepository; // Added
    private WooCommerceSyncQueueRepository $wooCommerceSyncQueueRepository; // Added
    private ProductVariantRepository $productVariantRepository; // Added
    private ActivityLogger $logger; // Added
    private TelegramProductService $telegramService; // Added
    private PDO $db;

    public function __construct($db) {
        $this->db = $db;
        $this->inventoryRepository = new InventoryRepository($db);
        $this->queueRepository = new ProductSyncQueueRepository($db); // Added
        $this->wooCommerceSyncQueueRepository = new WooCommerceSyncQueueRepository($db); // Added
        $this->productVariantRepository = new ProductVariantRepository($db); // Added
        $this->logger = new ActivityLogger(); // Added
        $this->telegramService = new TelegramProductService($db); // Added
    }

    /**
     * Queue one multi-line Brilian proforma for a finalized Pachin manual order.
     * Central inventory movements are performed by the caller, one SKU at a time;
     * this method only queues the accounting document and never changes stock.
     */
    public function enqueueOrderProforma(string $orderId, array $items, string $description = '', ?string $invoiceDate = null): bool {
        $orderId = trim($orderId);
        if ($orderId === '' || empty($items)) {
            throw new InvalidArgumentException('Order ID and at least one item are required for an aggregated proforma.');
        }

        $normalizedItems = [];
        foreach ($items as $item) {
            $sku = trim((string)($item['sku'] ?? ''));
            $quantity = abs((int)($item['quantity'] ?? 0));
            $warehouseId = (int)($item['warehouse_id'] ?? 0);
            $unitPrice = (float)($item['unit_price'] ?? $item['price'] ?? 0);

            if ($sku === '' || $quantity <= 0 || $warehouseId <= 0 || $unitPrice < 0) {
                throw new InvalidArgumentException('Invalid item in aggregated order proforma: ' . $sku);
            }

            $normalizedItems[] = [
                'sku' => $sku,
                'quantity' => -$quantity,
                'unit_price' => $unitPrice,
                // Backward-compatible price field; this is the order's selling price for a proforma.
                'purchase_price' => $unitPrice,
                'item_code' => isset($item['item_code']) ? (int)$item['item_code'] : null,
                'warehouse_id' => $warehouseId
            ];
        }

        if (empty($normalizedItems)) {
            throw new InvalidArgumentException('No valid items for aggregated order proforma.');
        }

        $firstItem = $normalizedItems[0];
        $payload = [
            'task_type' => 'PENDING_ORDER_PROFORMA',
            'order_id' => $orderId,
            'primary_warehouse_id' => (int)$firstItem['warehouse_id'],
            'is_delta' => true,
            'adjustment_type' => 'order_proforma',
            'comment' => trim($description),
            'items' => $normalizedItems
        ];

        if ($invoiceDate) {
            $payload['invoice_date'] = $invoiceDate;
        }

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException('Could not encode aggregated order proforma payload.');
        }

        $queued = $this->queueRepository->enqueueProduct(
            $firstItem['sku'],
            'PENDING_ORDER_PROFORMA',
            $json
        );
        if (!$queued) {
            throw new RuntimeException('Failed to enqueue the aggregated Brilian proforma for order ' . $orderId);
        }
        return true;
    }

    /**
     * موجودی یک کالا را بر اساس یک رویداد (مانند فروش یا خرید) کم یا زیاد می‌کند
     * و تاریخچه آن را ثبت می‌کند.
     *
     * @param string $sku
     * @param int $warehouseId
     * @param int $delta مقدار تغییر (مثبت برای افزایش، منفی برای کاهش)
     * @param string $eventType نوع رویدادی که باعث تغییر شده
     * @param string|null $referenceId شناسه سند مرجع
     * @return bool
     */
    public function adjustStock(string $sku, int $warehouseId, int $delta, string $eventType, ?string $referenceId, bool $skipQueue = false, bool $skipWooCommerceSync = false): bool {
        // ۱. دریافت موجودی فعلی
        $currentQuantity = $this->inventoryRepository->getQuantity($sku, $warehouseId);
        $newQuantity = $currentQuantity + $delta;

        // ۲. آپدیت جدول اصلی موجودی
        $this->inventoryRepository->createOrUpdateInventory($sku, $warehouseId, $newQuantity);

        // ۳. ثبت لاگ در تاریخچه تغییرات
        $logResult = $this->inventoryRepository->logMovement($sku, $warehouseId, $delta, $newQuantity, $eventType, $referenceId, null);

        // ۴. ارسال به صف همگام‌سازی (حسابداری)
        if ($logResult && !$skipQueue) {
            // نوع عملیات: افزایش (vorod) یا کاهش (khoroj)
            // ما فقط مقدار تغییر و نوع را می‌فرستیم، ایجنت محلی تصمیم می‌گیرد چه سندی بزند.
            // payload باید مطابق انتظار local agent باشد.
            $comment = $eventType . ($referenceId ? " (Ref: $referenceId)" : "");
            
            // اگر منبع رویداد یک سفارش است، اطلاعات اسنپ‌شاپ یا باسلام را به توضیحات کالا اضافه کن
            if ($referenceId && in_array($eventType, ['ORDER_REDUCE', 'ORDER_RESTORE'])) {
                try {
                    $stmtSnapp = $this->db->prepare("SELECT snapp_order_number, snapp_buyer_name FROM orders WHERE id = :id LIMIT 1");
                    $stmtSnapp->execute([':id' => $referenceId]);
                    $orderMeta = $stmtSnapp->fetch(PDO::FETCH_ASSOC);
                    if ($orderMeta && !empty($orderMeta['snapp_order_number'])) {
                        $orderNum = $orderMeta['snapp_order_number'];
                        // حذف پیشوندهای کانال جهت کوتاه‌تر شدن کامنت مامور محلی
                        $orderNumClean = trim(str_replace(['اسنپ: ', 'باسلام: ', 'اسنپ:', 'باسلام:'], '', $orderNum));
                        $buyerName = $orderMeta['snapp_buyer_name'] ?? '';
                        $comment = trim($orderNumClean . ' ' . $buyerName);
                    }
                } catch (Exception $e) {
                    error_log("Failed to fetch Snapp metadata for order {$referenceId}: " . $e->getMessage());
                }
            }

            $payload = [
                'primary_warehouse_id' => $warehouseId,
                'quantity' => $delta,
                'is_delta' => true,
                'comment' => $comment,
                'adjustment_type' => 'stock_adjustment'
            ];
            
            $this->queueRepository->enqueueProduct($sku, 'PENDING_STOCK_ADJUSTMENT', json_encode($payload));
        }

        // Trigger WooCommerce Update (Real-time)
        if ($logResult && !$skipWooCommerceSync) {
            $this->wooCommerceSyncQueueRepository->enqueueProduct($sku, ['action' => 'STOCK_CHANGE', 'trigger' => $eventType]);
        }

        // ۵. بروزرسانی تلگرام (فاز ۲)
        if ($logResult) {
            $this->updateTelegram($sku);
        }

        return $logResult;
    }

    /**
     * موجودی یک کالا را به صورت دستی تنظیم می‌کند (برای انبارگردانی)
     * و تاریخچه آن را با دلیل ثبت می‌کند.
     *
     * @param string $sku
     * @param int $warehouseId
     * @param int $newQuantity مقدار جدید موجودی
     * @param string $reason دلیل تغییر دستی
     * @return bool
     */
    public function setStock(string $sku, int $warehouseId, int $newQuantity, string $reason, bool $skipQueue = false, bool $skipWooCommerceSync = false): bool {
        $currentQuantity = $this->inventoryRepository->getQuantity($sku, $warehouseId);
        $delta = $newQuantity - $currentQuantity;

        if ($delta == 0) return true; // تغییری لازم نیست

        $this->inventoryRepository->createOrUpdateInventory($sku, $warehouseId, $newQuantity);
        $logResult = $this->inventoryRepository->logMovement($sku, $warehouseId, $delta, $newQuantity, 'MANUAL_ADJUSTMENT', null, $reason);
        
        // Log User Activity
        $this->logger->log('stock_adjustment', "تغییر دستی موجودی: {$sku} (انبار {$warehouseId}) به {$newQuantity} (دلیل: {$reason})");

        // ارسال به صف همگام‌سازی
        if ($logResult && !$skipQueue) {
            $payload = [
                'primary_warehouse_id' => $warehouseId,
                'quantity' => $newQuantity,
                'is_delta' => false, // This is an absolute set
                'comment' => 'MANUAL: ' . $reason,
                'adjustment_type' => 'stock_adjustment'
            ];
            $this->queueRepository->enqueueProduct($sku, 'PENDING_STOCK_ADJUSTMENT', json_encode($payload));
        }

        // Trigger WooCommerce Update (Real-time)
        if ($logResult && !$skipWooCommerceSync) {
            $this->wooCommerceSyncQueueRepository->enqueueProduct($sku, ['action' => 'STOCK_CHANGE', 'trigger' => 'MANUAL_ADJUSTMENT']);
        }

        // بروزرسانی تلگرام (فاز ۲)
        if ($logResult) {
            $this->updateTelegram($sku);
        }

        return $logResult;
    }

    /**
     * به عنوان جایگزین برای setStock با دلیل پیش‌فرض استفاده می‌شود.
     */
    public function updateStock(string $sku, int $warehouseId, int $quantity): bool {
        return $this->setStock($sku, $warehouseId, $quantity, "Update from API");
    }

    private function updateTelegram(string $sku) {
        try {
            $productData = $this->productVariantRepository->findBySku($sku);
            if ($productData) {
                // Fetch extra details needed for caption (like parent name, etc.)
                // For simplicity, we pass what we have. TelegramService will handle logic.
                // Re-calculating total stock is handled inside buildTelegramCaption.
                $this->telegramService->updateProductMessage($sku, $productData);
            }
        } catch (Exception $e) {
            error_log("Failed to update Telegram message for SKU {$sku}: " . $e->getMessage());
        }
    }

    /**
     * اجرای عملیات انبارگردانی گروهی (Bulk)
     * 
     * @param int $warehouseId
     * @param array $items
     * @param bool $syncAccounting
     * @return array
     */
    public function processBulkStockTake(int $warehouseId, array $items, bool $syncAccounting): array {
        $this->db->beginTransaction();
        
        $accounting_payload_items = [];
        $first_valid_sku = null;
        $updated_count = 0;

        try {
            // Prepare statement to fetch ItemCode
            $stmt_itemcode = $this->db->prepare("SELECT ItemCode FROM product_variants WHERE sku = :sku LIMIT 1");

            foreach ($items as $item) {
                if (empty($item['sku']) || !isset($item['quantity'])) continue;
                
                $sku = $item['sku'];
                $physical_qty = (int)$item['quantity'];
                $purchase_price = isset($item['purchase_price']) ? (float)$item['purchase_price'] : 0;
                
                if (!$first_valid_sku) $first_valid_sku = $sku;

                // Fetch definitive ItemCode
                $stmt_itemcode->execute([':sku' => $sku]);
                $itemCode = $stmt_itemcode->fetchColumn();

                // 1. Update Central DB & Log Event (Skip Queues here)
                $this->setStock(
                    $sku, 
                    $warehouseId, 
                    $physical_qty, 
                    'انبارگردانی', 
                    true, // skipQueue -> We manually enqueue in batch
                    false // Don't skip WooCommerce
                );
                
                $updated_count++;

                // 2. Prepare Accounting Payload item
                if ($syncAccounting) {
                    $accounting_payload_items[] = [
                        'sku' => $sku,
                        'quantity' => $physical_qty, // Absolute target quantity
                        'purchase_price' => $purchase_price,
                        'warehouse_id' => $warehouseId,
                        'item_code' => $itemCode ? (int)$itemCode : null
                    ];
                }
            }

            // 3. Enqueue Batch for Local Agent
            if ($syncAccounting && !empty($accounting_payload_items) && $first_valid_sku) {
                $payload = [
                    'primary_warehouse_id' => $warehouseId,
                    'secondary_warehouse_id' => null,
                    'allow_secondary_consumption' => false,
                    'comment' => 'اصلاح انبارگردانی سیستم مرکزی',
                    'adjustment_type' => 'stock_adjustment',
                    'is_delta' => false, // CRITICAL: ABSOLUTE target
                    'items' => $accounting_payload_items
                ];

                $this->queueRepository->enqueueOrUpdateProduct(
                    $first_valid_sku, 
                    $payload, 
                    'PENDING_STOCK_ADJUSTMENT'
                );
            }

            $this->db->commit();
            
            return [
                'success' => true,
                'updated_count' => $updated_count
            ];

        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * دریافت تاریخچه تغییرات موجودی برای یک SKU خاص
     * @param string $sku
     * @param int $limit
     * @return array
     */
    public function getHistory(string $sku, int $limit = 50): array {
        return $this->inventoryRepository->getHistoryBySku($sku, $limit);
    }

    /**
     * موجودی فعلی یک کالا را در تمام انبارها برمی‌گرداند
     * @param string $sku
     * @return array|null
     */
    public function getStockBySku(string $sku): ?array {
        return $this->inventoryRepository->getInventoryBySku($sku);
    }

    /**
     * Compute clamped per-warehouse ATP breakdown for a SKU without mutating raw signed balances.
     */
    public function getAtpBySku(string $sku, ?int $pezhvakSafetyBuffer = null): array {
        $rows = $this->inventoryRepository->getInventoryBySku($sku);
        return AtpCalculator::calculateFromInventoryRows(is_array($rows) ? $rows : [], $pezhvakSafetyBuffer);
    }

    /**
     * Finds a product's SKU based on its accounting system code.
     * @param int $itemCode The accounting code (kcode).
     * @return string|null The SKU or null if not found.
     */
    public function findSkuByAccountingCode(int $itemCode): ?string {
        return $this->inventoryRepository->findSkuByAccountingCode($itemCode);
    }

    public function ensureVariantExists(string $sku, ?int $itemCode = null): bool {
        return $this->inventoryRepository->ensureVariantExists($sku, $itemCode);
    }
}
?>