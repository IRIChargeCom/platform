<?php
require_once __DIR__ . '/../models/Order.php';      // Added
require_once __DIR__ . '/../models/OrderItem.php';  // Added
require_once __DIR__ . '/../repositories/OrderRepository.php';
require_once __DIR__ . '/../repositories/OrderItemRepository.php';
require_once __DIR__ . '/../repositories/WarehouseRepository.php';
require_once __DIR__ . '/../repositories/ProductVariantRepository.php';
require_once __DIR__ . '/../repositories/InventoryRepository.php';
require_once __DIR__ . '/InventoryService.php';
require_once __DIR__ . '/RetailDeductionService.php';
require_once __DIR__ . '/oms/OmsDb.php';
require_once __DIR__ . '/oms/OmsLocationService.php';
require_once __DIR__ . '/oms/AllocationService.php';
require_once __DIR__ . '/oms/UnitLifecycleService.php';
require_once __DIR__ . '/oms/OutboxService.php';

class OrderService {
    private PDO $db;
    private OrderRepository $orderRepository;
    private OrderItemRepository $orderItemRepository;
    private InventoryService $inventoryService;
    private WarehouseRepository $warehouseRepository;
    private ProductVariantRepository $productVariantRepository;
    private InventoryRepository $inventoryRepository;
    private OmsLocationService $omsLocationService;
    private AllocationService $allocationService;
    private UnitLifecycleService $unitLifecycleService;
    private OutboxService $outboxService;
    private ?bool $dailyBerelianActiveCache = null;

    // وضعیت‌هایی که در آن‌ها موجودی باید کسر (رزرو) شده باشد
    // (وضعیت‌های پرداخت‌نشده وب‌سایت: pending, pending-payment, on-hold, checkout-draft عمداً حذف شده‌اند)
    private const STOCK_REDUCING_STATUSES = [
        'processing', 'completed',
        'bslm-wait-vendor', 'bslm-preparation', 'bslm-shipping', 'bslm-completed', // Basalam
        'pasaj-pending', 'pasaj-processing', 'pasaj-shipped', 'pasaj-completed', // Pasaj
        'snapp-pending', 'snapp-shipped', // SnappShop
        'tap30-pending', 'tap30-shipped'  // Tap30Shop
    ];

    // وضعیت‌های عملیاتی مجاز برای چاپ فیش حرارتی و ارسال اعلان سفارش جدید
    private const PRINT_AND_NOTIFY_STATUSES = [
        'processing', 'completed',
        'bslm-wait-vendor', 'bslm-preparation', 'bslm-shipping', 'bslm-completed', // Basalam
        'pasaj-pending', 'pasaj-processing', 'pasaj-shipped', 'pasaj-completed', // Pasaj
        'snapp-pending', 'snapp-shipped', // SnappShop
        'tap30-pending', 'tap30-shipped'  // Tap30Shop
    ];
    
    // وضعیت‌هایی که در آن‌ها موجودی باید آزاد (برگشت) داده شود
    private const STOCK_RESTORING_STATUSES = [
        'cancelled', 'failed', 'refunded', 'trash',
        'bslm-rejected', // Basalam
        'pasaj-cancelled', 'pasaj-canceled', 'pasaj-returned', // Pasaj
        'snapp-cancelled', 'snapp-returned', // SnappShop
        'tap30-cancelled', 'tap30-returned'  // Tap30Shop
    ];

    public function __construct($db) {
        $this->db = $db;
        $this->orderRepository = new OrderRepository($db);
        $this->orderItemRepository = new OrderItemRepository($db);
        $this->inventoryService = new InventoryService($db);
        $this->warehouseRepository = new WarehouseRepository($db);
        $this->productVariantRepository = new ProductVariantRepository($db);
        $this->inventoryRepository = new InventoryRepository($db);
        $this->omsLocationService = new OmsLocationService($db);
        $this->allocationService = new AllocationService($db);
        $this->unitLifecycleService = new UnitLifecycleService($db);
        $this->outboxService = new OutboxService($db);
    }

    public function createOrderFromWebhook(stdClass $data): bool {
        $ownsTx = !$this->db->inTransaction();
        if ($ownsTx) {
            $this->db->beginTransaction();
        } else {
            $this->db->exec('SAVEPOINT ord_webhook_sp');
        }
        try {
            // ۱. آماده‌سازی داده‌های سفارش
            $order = new Order();
            $order->id = $data->id;
            $order->customer_id = $data->customer_id ?? null;
            
            // فرمت‌بندی صحیح تاریخ برای MySQL
            // پشتیبانی از Timestamp عددی و رشته متنی
            if (isset($data->date_created) && is_numeric($data->date_created)) {
                $order->order_date = date('Y-m-d H:i:s', (int)$data->date_created);
            } else {
                $timestamp = strtotime($data->date_created ?? 'now');
                $order->order_date = ($timestamp !== false) ? date('Y-m-d H:i:s', $timestamp) : date('Y-m-d H:i:s');
            }
            
            $order->total_amount = $data->total;
            // نرم‌ال‌سازی وضعیت: حذف پیشوند wc- و تبدیل به حروف کوچک
            $rawStatus = $data->current_status ?? $data->status ?? 'processing';
            $order->current_status = str_replace('wc-', '', strtolower($rawStatus));
            $order->channel_id = $this->detectWebhookChannelId($data, $order->current_status);

            // ذخیره اطلاعات اسنپ‌شاپ (شماره سفارش و نام خریدار)
            $order->snapp_order_number = isset($data->snapp_order_number) ? (string)$data->snapp_order_number : null;
            $order->snapp_buyer_name = isset($data->snapp_buyer_name) ? (string)$data->snapp_buyer_name : null;
            $order->snapp_delivery_type = isset($data->snapp_delivery_type) ? (string)$data->snapp_delivery_type : null;

            // ۲. بررسی آیا سفارش از انبار اسنپ (FBS) ارسال شده است؟
            $isFulfilledBySnappWarehouse = false;
            if (!empty($data->meta_data) && is_array($data->meta_data)) {
                foreach ($data->meta_data as $meta) {
                    $mKey = is_object($meta) ? ($meta->key ?? '') : ($meta['key'] ?? '');
                    $mVal = is_object($meta) ? ($meta->value ?? '') : ($meta['value'] ?? '');
                    if ($mKey === '_snapp_fulfilled_by_warehouse' && strtolower(trim((string)$mVal)) === 'yes') {
                        $isFulfilledBySnappWarehouse = true;
                        break;
                    }
                    if ($mKey === '_snapp_item_origin' && strtoupper(trim((string)$mVal)) !== 'VENDOR') {
                        $isFulfilledBySnappWarehouse = true;
                        break;
                    }
                }
            }

            // بررسی وجود سفارش و تعیین نوع عملیات موجودی
            $existingOrder = $this->orderRepository->findById($order->id);
            $stockAction = 'none'; // 'reduce', 'restore', 'none'
            $itemsChanged = false;

            if ($existingOrder) {
                // --- سناریوی آپدیت ---
                
                // الف) بررسی تغییر آیتم‌ها (هش ساده از SKU و تعداد)
                $oldItems = $this->orderItemRepository->findByOrderId($order->id);
                $oldItemsHash = '';
                foreach ($oldItems as $oi) { $oldItemsHash .= $oi['sku'] . ':' . $oi['quantity'] . '|'; }
                
                $newItemsHash = '';
                foreach ($data->line_items as $ni) { $newItemsHash .= ($ni->sku ?? '') . ':' . ($ni->quantity ?? 0) . '|'; }

                if ($oldItemsHash !== $newItemsHash) {
                    $itemsChanged = true;
                    // اگر آیتم‌ها تغییر کرده‌اند، استراتژی "خنثی‌سازی و اعمال مجدد" را پیش می‌گیریم.
                    // ۱. اگر وضعیت قبلی "کاهنده" بود، موجودی و واحدهای OMS آیتم‌های قدیم را برگردان (Restore)
                    if (in_array($existingOrder['current_status'], self::STOCK_REDUCING_STATUSES) && !$isFulfilledBySnappWarehouse) {
                        $this->releaseOrCancelOmsAndLegacyForOrder(
                            (string)$existingOrder['id'],
                            $oldItems,
                            "wc_itemchg:{$existingOrder['id']}:" . md5($oldItemsHash)
                        );
                    }
                    
                    // ۲. آیتم‌های قدیمی را پاک کن
                    $this->orderItemRepository->deleteByOrderId($order->id);
                    
                    // ۳. اگر وضعیت جدید "کاهنده" است، آیتم‌های جدید را کسر کن (Reduce) - در ادامه لوپ انجام می‌شود
                    if (in_array($order->current_status, self::STOCK_REDUCING_STATUSES) && !$isFulfilledBySnappWarehouse) {
                        $stockAction = 'reduce';
                    }
                } else {
                    // ب) اگر آیتم‌ها تغییر نکرده‌اند، طبق منطق تغییر وضعیت عمل کن
                    $oldStatus = $existingOrder['current_status'];
                    $newStatus = $order->current_status;

                    $wasReducing = in_array($oldStatus, self::STOCK_REDUCING_STATUSES);
                    $isReducing = in_array($newStatus, self::STOCK_REDUCING_STATUSES);
                    
                    $wasRestoring = in_array($oldStatus, self::STOCK_RESTORING_STATUSES);
                    $isRestoring = in_array($newStatus, self::STOCK_RESTORING_STATUSES);

                    if ($wasReducing && $isRestoring && !$isFulfilledBySnappWarehouse) {
                        $stockAction = 'restore'; // سفارش لغو شده -> موجودی برگردد
                    } elseif ($wasRestoring && $isReducing && !$isFulfilledBySnappWarehouse) {
                        $stockAction = 'reduce';  // سفارش دوباره فعال شده -> موجودی کسر شود
                    }
                    // نکته: اگر از reducing به reducing رفت (مثلا pending -> processing)، تغییری نده
                }

                // آپدیت هدر سفارش
                $this->orderRepository->update($order);

            } else {
                // --- سناریوی ایجاد جدید ---
                $this->orderRepository->create($order);
                
                // اگر وضعیت اولیه جزو وضعیت‌های کسر کننده است (و کالا از انبار اسنپ نبوده)، موجودی کم شود
                if (in_array($order->current_status, self::STOCK_REDUCING_STATUSES) && !$isFulfilledBySnappWarehouse) {
                    $stockAction = 'reduce';
                }
            }

            // ۳. پردازش آیتم‌ها (فقط در صورتی که سفارش جدید باشد یا آیتم‌ها تغییر کرده باشند)
            // اگر آیتم‌ها تغییر نکرده‌اند و فقط آپدیت وضعیت بوده، نیازی به درج دوباره نیست (چون delete نشده‌اند)
            // مگر اینکه stockAction 'restore' باشد که در آن صورت موجودی برمی‌گردد ولی آیتم‌ها در دیتابیس می‌مانند.
            
            // اگر آیتم‌ها تغییر کرده‌اند (پس قبلی‌ها پاک شده‌اند) یا سفارش جدید است، باید اینسرت شوند.
            if ($itemsChanged || !$existingOrder) {
                if ($stockAction === 'reduce' && !empty($data->line_items)) {
                    $skus = [];
                    foreach ($data->line_items as $li) {
                        if (!empty($li->sku)) {
                            $skus[] = (string)$li->sku;
                        }
                    }
                    $this->bootstrapOmsBalancesForSkusIfUnseeded($skus);
                }

                $alreadyHasOmsUnits = ($stockAction === 'reduce') ? $this->hasActiveOmsUnitsForWebhookOrder($order) : false;
                $resGen = ($stockAction === 'reduce' && !$alreadyHasOmsUnits) ? $this->countReservationsForOrder((string)$order->id) : 0;

                $orderItems = [];
                foreach ($data->line_items as $lineIdx => $item) {
                    $orderItem = new OrderItem();
                    $orderItem->order_id = $order->id;
                    $orderItem->sku = $item->sku;
                    $orderItem->quantity = $item->quantity;
                    $orderItem->price_per_item = $item->price;
                    $orderItems[] = $orderItem;

                    // ۴. اعمال تغییرات موجودی و ایجاد واحدهای OMS (فقط یک بار کسر موجودی قابل فروش)
                    if ($stockAction === 'reduce') {
                        if (!$alreadyHasOmsUnits) {
                            $whSplits = $this->reserveWebhookItemInOms($order, $data, (string)$item->sku, (int)$item->quantity, (int)$lineIdx, $resGen);
                            if (!empty($whSplits)) {
                                foreach ($whSplits as $whId => $takeQty) {
                                    $this->adjustItemStock($item->sku, $takeQty, -1, $order->id, $item, (int)$whId);
                                }
                            } else {
                                $this->adjustItemStock($item->sku, $item->quantity, -1, $order->id, $item);
                            }
                        } else {
                            $this->adjustItemStock($item->sku, $item->quantity, -1, $order->id, $item);
                        }
                    }
                }
                $this->orderItemRepository->createBatch($orderItems);
            } elseif ($existingOrder && $stockAction !== 'none') {
                // اگر آیتم‌ها ثابت مانده‌اند اما وضعیت تغییر کرده (مثلاً لغو یا فعال‌سازی مجدد شده)
                $currentItems = $this->orderItemRepository->findByOrderId($order->id);
                if ($stockAction === 'reduce') {
                    $this->bootstrapOmsBalancesForSkusIfUnseeded(array_column($currentItems, 'sku'));
                    $alreadyHasOmsUnits = $this->hasActiveOmsUnitsForWebhookOrder($order);
                    $resGen = !$alreadyHasOmsUnits ? $this->countReservationsForOrder((string)$order->id) : 0;

                    foreach ($currentItems as $lineIdx => $item) {
                        if (!$alreadyHasOmsUnits) {
                            $whSplits = $this->reserveWebhookItemInOms($order, $data, (string)$item['sku'], (int)$item['quantity'], (int)$lineIdx, $resGen);
                            if (!empty($whSplits)) {
                                foreach ($whSplits as $whId => $takeQty) {
                                    $this->adjustItemStock($item['sku'], $takeQty, -1, $order->id, null, (int)$whId);
                                }
                            } else {
                                $this->adjustItemStock($item['sku'], $item['quantity'], -1, $order->id);
                            }
                        } else {
                            $this->adjustItemStock($item['sku'], $item['quantity'], -1, $order->id);
                        }
                    }
                } elseif ($stockAction === 'restore') {
                    $this->releaseOrCancelOmsAndLegacyForOrder(
                        (string)$order->id,
                        $currentItems,
                        "wc_cancel:{$order->id}:{$order->current_status}"
                    );
                }
            }

            if ($ownsTx) {
                if ($this->db->inTransaction()) {
                    $this->db->commit();
                }
            } elseif ($this->db->inTransaction()) {
                $this->db->exec('RELEASE SAVEPOINT ord_webhook_sp');
            }
            
            // --- لایه ۲ محافظ: چاپ فیش و ارسال اعلان فقط برای وضعیت‌های تاییدشده/پرداخت‌شده یا مارکت‌پلیس ---
            $isOperationalForPrintAndNotify = in_array($order->current_status, self::PRINT_AND_NOTIFY_STATUSES, true);

            // --- شلیک اعلان سفارش جدید به پیام‌رسان‌ها ---
            if ($isOperationalForPrintAndNotify && !OmsDb::isSandbox($this->db)) {
                try {
                    require_once __DIR__ . '/OrderNotificationService.php';
                    $notifier = new OrderNotificationService($this->db);
                    $notifier->notifyOrder($order->id, $data);
                } catch (Exception $notifEx) {
                    error_log("Order notification failed for Order #{$order->id}: " . $notifEx->getMessage());
                }
            }

            // ---------------------------------------------------------------
            // --- درج هوشمند سفارش در صف چاپ فاکتور ۵۷ میلی‌متری (BIXON) ---
            // تاریخ اضافه شدن: 1404/12/08
            // هدف: ارسال خودکار فاکتور آماده‌سازی و تحویل به مامور محلی
            // ---------------------------------------------------------------
            if ($isOperationalForPrintAndNotify) {
                try {
                    require_once __DIR__ . '/../repositories/OrderPrintQueueRepository.php';
                    $printQueueRepo = new OrderPrintQueueRepository($this->db);
                    $printQueueRepo->enqueueFromWebhook($order, $data);
                } catch (Exception $printEx) {
                    error_log("Order print enqueue failed for Order #{$order->id}: " . $printEx->getMessage());
                }
            }

            return true;
        } catch (Exception $e) {
            if ($ownsTx) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
            } elseif ($this->db->inTransaction()) {
                try {
                    $this->db->exec('ROLLBACK TO SAVEPOINT ord_webhook_sp');
                } catch (Throwable $ignore) {
                }
            }
            error_log("Order processing failed: " . $e->getMessage());
            return false;
        }
    }

    // متد کمکی برای بازگرداندن موجودی لیست آیتم‌ها
    private function restoreStockForItems(array $items, string $orderId) {
        foreach ($items as $item) {
            $this->adjustItemStock($item['sku'], $item['quantity'], 1, $orderId);
        }
    }

    // متد کمکی برای تغییر موجودی یک آیتم
    private function adjustItemStock($sku, $qty, $sign, $orderId, ?object $lineItem = null, ?int $explicitWarehouseId = null) {
        $product = $this->productVariantRepository->findBySku($sku);
        if (!$product) {
            error_log("Warning: SKU {$sku} not found. Skipping stock adjustment.");
            return;
        }
        $preferredWhId = !empty($product['default_accounting_warehouse_id'])
            ? (int)$product['default_accounting_warehouse_id']
            : null;
        $warehouseId = ($explicitWarehouseId !== null && $explicitWarehouseId > 0)
            ? $explicitWarehouseId
            : $this->resolveSellableLegacyWarehouseId($preferredWhId);
        $change = $qty * $sign;
        $type = ($sign > 0) ? 'ORDER_RESTORE' : 'ORDER_REDUCE';
        $skipQueue = $this->isDailyBerelianBatchingActive();
        
        // Pass true as the last argument to skip WooCommerce sync (prevent loop)
        $this->inventoryService->adjustStock($sku, $warehouseId, $change, $type, $orderId, $skipQueue, false);

        // ── Retail Deduction Engine Hook (Phase 3 Integration) ──
        // وقتی موجودی کسر میشه، تلاش کن از بسته‌های عمده (FIFO) هم کسر بزنی
        if ($sign < 0 && !empty($product['product_id'])) {
            $this->attemptBulkPackDeduction($product, $qty, $orderId, $lineItem);
        }
    }

    /**
     * When daily Berelian batching (Phase 6) is active or berelian_sync_enabled is 0,
     * webhook stock changes must NOT enqueue legacy PENDING_STOCK_ADJUSTMENT items.
     */
    private function isDailyBerelianBatchingActive(): bool {
        if ($this->dailyBerelianActiveCache !== null) {
            return $this->dailyBerelianActiveCache;
        }
        try {
            $stmt = $this->db->prepare(
                "SELECT setting_value FROM system_settings WHERE setting_key = 'berelian_sync_enabled' LIMIT 1"
            );
            $stmt->execute();
            $val = $stmt->fetchColumn();
            if ($val === false || (string)$val !== '1') {
                $this->dailyBerelianActiveCache = true;
                return true;
            }
            $tblStmt = $this->db->query(
                "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'oms_berelian_batches'"
            );
            $this->dailyBerelianActiveCache = ((int)$tblStmt->fetchColumn() > 0);
            return $this->dailyBerelianActiveCache;
        } catch (Throwable $e) {
            $this->dailyBerelianActiveCache = true;
            return true;
        }
    }

    /**
     * Resolve an active sellable non-staging OMS location & its legacy warehouse_id
     * without falling back to a hardcoded warehouse ID.
     */
    private function resolveSellableLocation(?int $preferredLegacyWhId = null): ?array {
        if ($preferredLegacyWhId !== null && $preferredLegacyWhId > 0) {
            try {
                $loc = $this->omsLocationService->getByLegacyWarehouseId($preferredLegacyWhId);
                if (
                    !empty($loc['is_sellable_online']) &&
                    empty($loc['is_staging']) &&
                    (int)($loc['is_sellable'] ?? 1) === 1 &&
                    empty($loc['is_out_of_orbit']) &&
                    (int)($loc['is_active'] ?? 1) === 1
                ) {
                    return $loc;
                }
            } catch (Throwable $ignore) {
            }
        }
        try {
            $locs = $this->omsLocationService->getSellableLocationsOrdered(false);
            if (!empty($locs)) {
                return $locs[0];
            }
            $allSellable = $this->omsLocationService->getSellableLocationsOrdered(true);
            if (!empty($allSellable)) {
                return $allSellable[0];
            }
        } catch (Throwable $ignore) {
        }
        return null;
    }

    private function resolveSellableLegacyWarehouseId(?int $preferredLegacyWhId = null): int {
        $loc = $this->resolveSellableLocation($preferredLegacyWhId);
        if ($loc && !empty($loc['legacy_warehouse_id'])) {
            return (int)$loc['legacy_warehouse_id'];
        }
        $stmt = $this->db->query(
            "SELECT id FROM warehouses WHERE is_active = 1 AND is_sellable = 1 AND is_staging = 0 ORDER BY id ASC LIMIT 1"
        );
        $wid = $stmt->fetchColumn();
        if ($wid !== false && (int)$wid > 0) {
            return (int)$wid;
        }
        throw new RuntimeException('No active sellable non-staging warehouse found.');
    }

    /**
     * Seed oms_stock_balances from legacy inventory BEFORE deducting legacy inventory
     * so oms_stock_balances + reservation yields the exact same ATP as legacy inventory.
     */
    private function bootstrapOmsBalancesForSkusIfUnseeded(array $skus): void {
        $cleanSkus = array_values(array_unique(array_filter(array_map('trim', $skus), static fn($s) => $s !== '')));
        if (empty($cleanSkus)) {
            return;
        }
        $sellableLocs = $this->omsLocationService->getSellableLocationsOrdered(true);
        if (empty($sellableLocs)) {
            return;
        }

        $chkVariant = $this->db->prepare("SELECT 1 FROM product_variants WHERE sku = :sku LIMIT 1");
        $chkBal = $this->db->prepare("SELECT COUNT(*) FROM oms_stock_balances WHERE sku = :sku AND location_id = :lid");
        $invStmt = $this->db->prepare("SELECT quantity FROM inventory WHERE warehouse_id = :wid AND sku = :sku LIMIT 1");
        $insBal = $this->db->prepare(
            "INSERT INTO oms_stock_balances (sku, location_id, on_hand, stock_version)
             VALUES (:sku, :lid, :qty, 1)
             ON DUPLICATE KEY UPDATE on_hand = on_hand"
        );
        $insMov = $this->db->prepare(
            "INSERT IGNORE INTO oms_stock_movements
                (idempotency_key, sku, from_location_id, to_location_id, qty, reason, ref_type, ref_id, actor_id, actor_source, note)
             VALUES (:ikey, :sku, :floc, :tloc, :qty, 'INITIAL_OPENING', 'AUTO_BOOTSTRAP', :ref, NULL, 'SYSTEM', 'Auto-seeded from legacy inventory before webhook reserve')"
        );

        foreach ($cleanSkus as $sku) {
            $chkVariant->execute([':sku' => $sku]);
            if (!$chkVariant->fetchColumn()) {
                continue;
            }
            foreach ($sellableLocs as $loc) {
                $locId = (int)$loc['id'];
                $legacyWhId = (int)($loc['legacy_warehouse_id'] ?? 0);
                if ($legacyWhId <= 0) {
                    continue;
                }
                $chkBal->execute([':sku' => $sku, ':lid' => $locId]);
                if ((int)$chkBal->fetchColumn() > 0) {
                    continue;
                }
                $invStmt->execute([':wid' => $legacyWhId, ':sku' => $sku]);
                $legacyQty = $invStmt->fetchColumn();
                if ($legacyQty === false || (int)$legacyQty === 0) {
                    continue;
                }
                $qty = (int)$legacyQty;
                $insBal->execute([':sku' => $sku, ':lid' => $locId, ':qty' => $qty]);
                $insMov->execute([
                    ':ikey' => "auto_boot:{$sku}:l{$locId}",
                    ':sku' => $sku,
                    ':floc' => $qty < 0 ? $locId : null,
                    ':tloc' => $qty > 0 ? $locId : null,
                    ':qty' => abs($qty),
                    ':ref' => "wh:{$legacyWhId}",
                ]);
            }
        }
    }

    private function hasActiveOmsUnitsForWebhookOrder(Order $order): bool {
        $candidates = [(string)$order->id];
        if (!empty($order->snapp_order_number)) {
            $cleanSnapp = trim(str_replace(['اسنپ: ', 'اسنپ:', 'باسلام: ', 'باسلام:'], '', (string)$order->snapp_order_number));
            if ($cleanSnapp !== '') {
                $candidates[] = $cleanSnapp;
            }
        }
        $candidates = array_values(array_unique($candidates));
        $placeholders = implode(',', array_fill(0, count($candidates), '?'));
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM oms_units
             WHERE order_number IN ({$placeholders})
               AND state NOT IN ('CANCELLED_PRE_PICK','CANCELLED_POST_PICK_RESTOCKED_W1')"
        );
        $stmt->execute($candidates);
        return ((int)$stmt->fetchColumn() > 0);
    }

    private function countReservationsForOrder(string $orderNumber): int {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM oms_reservations WHERE channel IN ('WOO', 'SNAPP') AND order_number = :onum");
        $stmt->execute([':onum' => $orderNumber]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Reserve SKU quantity in OMS via AllocationService (with sellable fallback on shortage),
     * enrich oms_units with channel_code (SNAPP / BASALAM / PASAJ / WOO) & buyer/Snapp metadata,
     * and return map of [legacy_warehouse_id => qty] for synchronized 1x legacy inventory deduction.
     *
     * @return array<int, int>
     */
    private function reserveWebhookItemInOms(
        Order $order,
        stdClass $data,
        string $sku,
        int $qty,
        int $lineIdx,
        int $resGen
    ): array {
        $sku = trim($sku);
        if ($sku === '' || $qty <= 0) {
            return [];
        }
        $product = $this->productVariantRepository->findBySku($sku);
        if (!$product) {
            return [];
        }

        $snappMeta = $this->extractSnappWebhookMetadata($order, $data);
        $omsChannel = $snappMeta['is_snapp'] ? 'SNAPP' : 'WOO';
        $omsVendorId = $snappMeta['is_snapp'] ? $snappMeta['vendor_id'] : null;

        $orderNumber = (string)$order->id;
        $ikey = "wc_res:{$orderNumber}:g{$resGen}:i{$lineIdx}:{$sku}";
        $unitIds = [];
        $whSplits = [];

        try {
            $res = $this->allocationService->reserveForOrderItem(
                null,
                $sku,
                $qty,
                $omsChannel,
                $omsVendorId,
                $orderNumber,
                'CONFIRMED',
                $ikey,
                false
            );
            foreach ($res['reservations'] ?? [] as $alloc) {
                $locId = (int)$alloc['location_id'];
                $takeQty = (int)$alloc['qty'];
                $loc = $this->omsLocationService->getById($locId);
                $legacyWhId = !empty($loc['legacy_warehouse_id'])
                    ? (int)$loc['legacy_warehouse_id']
                    : $this->resolveSellableLegacyWarehouseId();
                $whSplits[$legacyWhId] = ($whSplits[$legacyWhId] ?? 0) + $takeQty;
                foreach ($alloc['unit_ids'] ?? [] as $uid) {
                    $unitIds[] = (int)$uid;
                }
            }
        } catch (InsufficientStockException $e) {
            // Paid order when ATP is temporarily 0: reserve on top sellable location
            $preferredWhId = !empty($product['default_accounting_warehouse_id'])
                ? (int)$product['default_accounting_warehouse_id']
                : null;
            $fallbackLoc = $this->resolveSellableLocation($preferredWhId);
            if (!$fallbackLoc) {
                return [];
            }
            $locId = (int)$fallbackLoc['id'];
            $locCode = (string)$fallbackLoc['code'];
            $legacyWhId = !empty($fallbackLoc['legacy_warehouse_id'])
                ? (int)$fallbackLoc['legacy_warehouse_id']
                : $this->resolveSellableLegacyWarehouseId();

            $this->db->prepare(
                "INSERT INTO oms_reservations
                    (channel, vendor_id, order_number, order_item_id, sku, location_id, qty, reservation_kind, status, request_key, idempotency_key)
                 VALUES
                    (:ch, :vid, :onum, NULL, :sku, :lid, :qty, 'CONFIRMED', 'ACTIVE', :rkey, :ikey)"
            )->execute([
                ':ch' => $omsChannel,
                ':vid' => $omsVendorId,
                ':onum' => $orderNumber,
                ':sku' => $sku,
                ':lid' => $locId,
                ':qty' => $qty,
                ':rkey' => $ikey,
                ':ikey' => "{$ikey}:loc:{$locCode}:fallback",
            ]);
            $resId = (int)$this->db->lastInsertId();

            $unitIns = $this->db->prepare(
                "INSERT INTO oms_units
                    (channel, vendor_id, order_number, order_item_id, reservation_id, ordered_sku, source_location_id, current_location_id, state, condition_status)
                 VALUES
                    (:ch, :vid, :onum, NULL, :rid, :sku, :sloc, :cloc, 'RESERVED', 'UNKNOWN')"
            );
            $logIns = $this->db->prepare(
                "INSERT INTO oms_unit_state_logs
                    (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
                 VALUES
                    (:uid, NULL, 'RESERVED', 'SYSTEM', :ref, NULL, 'SYSTEM', :note)"
            );
            for ($i = 0; $i < $qty; $i++) {
                $unitIns->execute([
                    ':ch' => $omsChannel,
                    ':vid' => $omsVendorId,
                    ':onum' => $orderNumber,
                    ':rid' => $resId,
                    ':sku' => $sku,
                    ':sloc' => $locId,
                    ':cloc' => $locId,
                ]);
                $uid = (int)$this->db->lastInsertId();
                $unitIds[] = $uid;
                $logIns->execute([
                    ':uid' => $uid,
                    ':ref' => $orderNumber,
                    ':note' => "Reserved from {$locCode} ({$omsChannel} fallback)",
                ]);
            }
            $this->outboxService->syncSkuPushTargets($sku, true, OutboxService::PRIORITY_HIGH);
            $whSplits[$legacyWhId] = $qty;
        }

        if (!empty($unitIds)) {
            $channelCode = $snappMeta['is_snapp'] ? 'SNAPP' : $this->resolveWebhookChannelCode($order);
            $bObj = isset($data->billing) ? (is_object($data->billing) ? (array)$data->billing : (array)$data->billing) : [];
            $sObj = isset($data->shipping) ? (is_object($data->shipping) ? (array)$data->shipping : (array)$data->shipping) : [];
            $buyerName = trim((string)($order->snapp_buyer_name ?? ''));
            if ($buyerName === '') {
                $buyerName = trim((string)(($bObj['first_name'] ?? '') . ' ' . ($bObj['last_name'] ?? '')));
            }
            if ($buyerName === '') {
                $buyerName = trim((string)(($sObj['first_name'] ?? '') . ' ' . ($sObj['last_name'] ?? '')));
            }
            $buyerMobile = trim((string)($bObj['phone'] ?? ($sObj['phone'] ?? ($snappMeta['buyer_phone'] ?? ''))));
            $buyerNeighborhood = trim((string)($sObj['city'] ?? ($sObj['address_1'] ?? ($bObj['city'] ?? ''))));
            $unitCost = isset($product['purchase_price']) && $product['purchase_price'] !== null
                ? round((float)$product['purchase_price'], 0)
                : null;

            $placeholders = implode(',', array_fill(0, count($unitIds), '?'));
            $hasCrmCols = $this->omsUnitsHasColumn('customer_mobile');
            $hasWorkflowCols = $this->omsUnitsHasColumn('shipping_type') && $this->omsUnitsHasColumn('pop_enabled');

            $setClauses = ['channel_code = ?', 'customer_name = ?', 'unit_cost = ?'];
            $baseParams = [
                $channelCode,
                $buyerName !== '' ? mb_substr($buyerName, 0, 145, 'UTF-8') : null,
                $unitCost,
            ];
            if ($hasCrmCols) {
                $setClauses[] = 'customer_mobile = ?';
                $setClauses[] = 'customer_neighborhood = ?';
                $setClauses[] = "purchase_method = 'ONLINE'";
                $baseParams[] = $buyerMobile !== '' ? mb_substr($buyerMobile, 0, 30, 'UTF-8') : null;
                $baseParams[] = $buyerNeighborhood !== '' ? mb_substr($buyerNeighborhood, 0, 250, 'UTF-8') : null;
            }
            if ($hasWorkflowCols) {
                $setClauses[] = 'snapp_order_number = ?';
                $setClauses[] = 'shipping_type = ?';
                $setClauses[] = 'delivery_time = ?';
                $setClauses[] = 'snapp_status = ?';
                $setClauses[] = 'pop_enabled = ?';
                $baseParams[] = $snappMeta['is_snapp'] ? ($snappMeta['snapp_order_number'] ?: null) : null;
                $baseParams[] = $snappMeta['is_snapp'] ? $snappMeta['shipping_type'] : 'REGULAR';
                $baseParams[] = $snappMeta['delivery_time'] ?: null;
                $baseParams[] = $snappMeta['is_snapp'] ? $snappMeta['snapp_status'] : null;
                $baseParams[] = $snappMeta['is_snapp'] ? ($snappMeta['pop_enabled'] ? 1 : 0) : 0;
            }

            $upd = $this->db->prepare("UPDATE oms_units SET " . implode(', ', $setClauses) . " WHERE id IN ({$placeholders})");
            $upd->execute(array_merge($baseParams, $unitIds));
        }

        return $whSplits;
    }

    /**
     * Detect whether a WooCommerce webhook order originated from SnappShop (e.g. wsc plugin)
     * and extract Snapp order number, vendor_id, shipping_type, delivery_time, and POP requirement.
     */
    private function extractSnappWebhookMetadata(Order $order, stdClass $data): array {
        $metaMap = [];
        if (!empty($data->meta_data) && is_array($data->meta_data)) {
            foreach ($data->meta_data as $meta) {
                $mKey = is_object($meta) ? (string)($meta->key ?? '') : (string)($meta['key'] ?? '');
                $mVal = is_object($meta) ? ($meta->value ?? '') : ($meta['value'] ?? '');
                if ($mKey !== '') {
                    $metaMap[$mKey] = $mVal;
                }
            }
        }

        $rawSnappNum = trim((string)($order->snapp_order_number ?? ($metaMap['_snapp_order_number'] ?? '')));
        $cleanSnappNum = trim(str_replace(['اسنپ: ', 'اسنپ:', 'باسلام: ', 'باسلام:'], '', $rawSnappNum));
        $isSnapp = (
            $cleanSnappNum !== '' ||
            strpos($order->current_status, 'snapp-') === 0 ||
            !empty($order->snapp_delivery_type) ||
            strtolower(trim((string)($metaMap['_is_snapp_order'] ?? ''))) === 'yes'
        );

        $rawShip = strtoupper(trim((string)($order->snapp_delivery_type ?? ($metaMap['_snapp_delivery_type'] ?? ''))));
        if ($isSnapp && $rawShip === '') {
            $rawShip = 'EXPRESS';
        }
        $shippingType = match ($rawShip) {
            'NORMAL', 'WAREHOUSE', 'REGULAR' => 'NORMAL',
            'FBM' => 'FBM',
            'SBS', 'SHIP_BY_SELLER' => 'SBS',
            'HEAVY', 'SHIP_BY_SELLER_HEAVY' => 'HEAVY',
            'NEXT_DAY' => 'NEXT_DAY',
            default => $isSnapp ? 'EXPRESS' : 'REGULAR',
        };

        $vendorId = null;
        $vendorMatched = false;
        $vendorCode = $this->extractMetaOrTopLevel($metaMap, $data, ['_wsc_vendor_code', 'wsc_vendor_code', 'vendor_code', 'seller_code']);
        $vendorAccountId = $this->extractMetaOrTopLevel($metaMap, $data, ['_wsc_vendor_account_id', 'wsc_vendor_account_id', 'vendor_account_id']);
        $vendorLabel = $this->extractMetaOrTopLevel($metaMap, $data, ['_wsc_vendor_label', 'wsc_vendor_label', 'vendor_label', 'panel_label']);

        if ($vendorCode === '' && $vendorAccountId !== '') {
            $vendorCode = $this->lookupSellerCodeByAccountId($vendorAccountId);
        }

        try {
            $this->syncConfiguredPanelsToOmsVendors();
            $activeVendors = $this->db->query(
                "SELECT id, vendor_code, label, is_primary FROM oms_vendors WHERE is_active = 1 ORDER BY is_primary DESC, id ASC"
            )->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($activeVendors)) {
                // 1) Strict exact vendor_code match (prevents cross-panel confusion)
                if ($vendorCode !== '') {
                    foreach ($activeVendors as $vr) {
                        if (trim((string)($vr['vendor_code'] ?? '')) === $vendorCode) {
                            $vendorId = (int)$vr['id'];
                            $vendorMatched = true;
                            break;
                        }
                    }
                }
                // 2) Strict exact normalized label match (never substring — "صندل ویانزا" != "ویانزا")
                if (!$vendorMatched && $vendorLabel !== '') {
                    $normTarget = $this->normalizeVendorLabel($vendorLabel);
                    if ($normTarget !== '') {
                        foreach ($activeVendors as $vr) {
                            if ($this->normalizeVendorLabel((string)($vr['label'] ?? '')) === $normTarget) {
                                $vendorId = (int)$vr['id'];
                                $vendorMatched = true;
                                break;
                            }
                        }
                    }
                }
                // 3) Fallback to active primary vendor (never hardcoded vendor_id = 1)
                if ($vendorId === null) {
                    $vendorId = (int)$activeVendors[0]['id'];
                }
            }
        } catch (Throwable $ignore) {
        }

        $deliveryTime = '';
        $startCand = $this->extractMetaOrTopLevel($metaMap, $data, ['_snapp_delivery_start_time', 'delivery_start_time']);
        $endCand = $this->extractMetaOrTopLevel($metaMap, $data, ['_snapp_delivery_end_time', 'delivery_end_time']);
        if ($startCand !== '' && $endCand !== '') {
            $deliveryTime = mb_substr("{$startCand} تا {$endCand}", 0, 115, 'UTF-8');
        }
        if ($deliveryTime === '') {
            foreach (['_snapp_delivery_time', '_snapp_delivery_start_time', '_snapp_pickup_time', 'delivery_time', 'pickup_time', 'delivery_slot'] as $dk) {
                $cand = $metaMap[$dk] ?? ($data->{$dk} ?? null);
                if ($cand !== null && $cand !== '') {
                    if (is_array($cand) || is_object($cand)) {
                        $arr = (array)$cand;
                        $s = trim((string)($arr['start'] ?? ($arr['from'] ?? '')));
                        $e = trim((string)($arr['end'] ?? ($arr['to'] ?? '')));
                        if ($s !== '' && $e !== '') {
                            $deliveryTime = mb_substr("{$s} تا {$e}", 0, 115, 'UTF-8');
                            break;
                        }
                        $cand = $s !== '' ? $s : $e;
                    }
                    $str = trim((string)$cand);
                    if ($str !== '') {
                        $deliveryTime = mb_substr($str, 0, 115, 'UTF-8');
                        break;
                    }
                }
            }
        }

        return [
            'is_snapp' => $isSnapp,
            'snapp_order_number' => $cleanSnappNum,
            'vendor_id' => $vendorId,
            'vendor_code' => $vendorCode,
            'vendor_label' => $vendorLabel,
            'vendor_matched' => $vendorMatched,
            'shipping_type' => $shippingType,
            'delivery_time' => $deliveryTime,
            'pop_enabled' => ($isSnapp && $shippingType === 'EXPRESS'),
            'snapp_status' => ($order->current_status === 'snapp-shipped') ? 'approved' : 'pending',
            'buyer_phone' => trim((string)($metaMap['_snapp_buyer_phone'] ?? '')),
        ];
    }

    private function extractMetaOrTopLevel(array $metaMap, stdClass $data, array $keys): string {
        foreach ($keys as $k) {
            if (array_key_exists($k, $metaMap) && $metaMap[$k] !== null && $metaMap[$k] !== '') {
                $val = is_scalar($metaMap[$k]) ? trim((string)$metaMap[$k]) : '';
                if ($val !== '') {
                    return $val;
                }
            }
            if (property_exists($data, $k) && $data->{$k} !== null && $data->{$k} !== '') {
                $val = is_scalar($data->{$k}) ? trim((string)$data->{$k}) : '';
                if ($val !== '') {
                    return $val;
                }
            }
        }
        return '';
    }

    private function normalizeVendorLabel(string $label): string {
        $s = str_replace(['ي', 'ك', "\xE2\x80\x8C", "\xE2\x80\x8F", "\xE2\x80\x8E"], ['ی', 'ک', ' ', '', ''], $label);
        $s = preg_replace('/\s+/u', ' ', trim($s));
        return mb_strtolower($s ?? '', 'UTF-8');
    }

    private bool $vendorsSyncedFromConfig = false;

    private function syncConfiguredPanelsToOmsVendors(?string $configFile = null): void {
        if ($this->vendorsSyncedFromConfig && $configFile === null) {
            return;
        }
        $file = $configFile ?? (__DIR__ . '/../../pachin_ui/snapp_config.json');
        if (!is_file($file)) {
            if ($configFile === null) {
                $this->vendorsSyncedFromConfig = true;
            }
            return;
        }
        $decoded = json_decode((string)@file_get_contents($file), true);
        $panels = is_array($decoded) && !empty($decoded['panels']) && is_array($decoded['panels']) ? $decoded['panels'] : [];
        if (empty($panels)) {
            if ($configFile === null) {
                $this->vendorsSyncedFromConfig = true;
            }
            return;
        }

        try {
            $existingRows = $this->db->query("SELECT vendor_code FROM oms_vendors")->fetchAll(PDO::FETCH_COLUMN);
            $existing = [];
            foreach ($existingRows as $ec) {
                $c = trim((string)$ec);
                if ($c !== '') {
                    $existing[$c] = true;
                }
            }
            foreach ($panels as $p) {
                if (!is_array($p)) {
                    continue;
                }
                $code = trim((string)($p['seller_code'] ?? ''));
                if ($code === '' || isset($existing[$code])) {
                    continue;
                }
                $label = trim((string)($p['panel_label'] ?? ($p['label'] ?? $code)));
                if ($label === '') {
                    $label = $code;
                }
                $nextId = (int)$this->db->query("SELECT COALESCE(MAX(id), 0) + 1 FROM oms_vendors")->fetchColumn();
                $ins = $this->db->prepare(
                    "INSERT INTO oms_vendors (id, vendor_code, label, is_primary, is_active) VALUES (:id, :vc, :lbl, 0, 1)"
                );
                $ins->execute([':id' => $nextId, ':vc' => $code, ':lbl' => $label]);
                $existing[$code] = true;
            }
        } catch (Throwable $ignore) {
        }

        if ($configFile === null) {
            $this->vendorsSyncedFromConfig = true;
        }
    }

    private function lookupSellerCodeByAccountId(string $accountId): string {
        $accountId = trim($accountId);
        if ($accountId === '') {
            return '';
        }
        $cfgFile = __DIR__ . '/../../pachin_ui/snapp_config.json';
        if (!is_file($cfgFile)) {
            return '';
        }
        $decoded = json_decode((string)@file_get_contents($cfgFile), true);
        if (!is_array($decoded) || empty($decoded['panels']) || !is_array($decoded['panels'])) {
            return '';
        }
        foreach ($decoded['panels'] as $p) {
            if (!is_array($p)) {
                continue;
            }
            if (trim((string)($p['id'] ?? '')) === $accountId) {
                return trim((string)($p['seller_code'] ?? ''));
            }
        }
        return '';
    }

    /**
     * Release pre-pick RESERVED units or cancel staged STG-1 units when webhook cancels or modifies an order,
     * keeping legacy inventory 1:1 synchronized and avoiding double-restore.
     */
    private function releaseOrCancelOmsAndLegacyForOrder(string $orderNumber, array $legacyItems, string $idempotencyPrefix): void {
        $stmt = $this->db->prepare(
            "SELECT id, channel, ordered_sku, shipped_sku, source_location_id, state
             FROM oms_units
             WHERE order_number = :onum
             FOR UPDATE"
        );
        $stmt->execute([':onum' => $orderNumber]);
        $allUnits = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($allUnits)) {
            // Pre-OMS legacy order without oms_units
            $this->restoreStockForItems($legacyItems, $orderNumber);
            return;
        }

        $preHandoverUnits = [];
        foreach ($allUnits as $u) {
            if (in_array($u['state'], ['RESERVED', 'PICKED_AND_PACKED', 'HANDOVER_PENDING_VERIFICATION'], true)) {
                $preHandoverUnits[] = $u;
            }
        }

        if (empty($preHandoverUnits)) {
            // Either already handed over/delivered or already cancelled in OMS -> do not double-restore
            return;
        }

        $reservedChannels = [];
        $restoreBySkuWh = [];

        foreach ($preHandoverUnits as $u) {
            $uid = (int)$u['id'];
            $srcLocId = !empty($u['source_location_id']) ? (int)$u['source_location_id'] : 0;
            $legacyWhId = $this->resolveLegacyWhFromOmsLoc($srcLocId);
            $sku = (string)($u['shipped_sku'] ?: $u['ordered_sku']);

            if ($u['state'] === 'RESERVED') {
                $ch = strtoupper(trim((string)($u['channel'] ?? 'WOO')));
                if (!in_array($ch, ['WOO', 'SNAPP', 'POS'], true)) {
                    $ch = 'WOO';
                }
                $reservedChannels[$ch] = true;
            } elseif (in_array($u['state'], ['PICKED_AND_PACKED', 'HANDOVER_PENDING_VERIFICATION'], true)) {
                // Restocks oms_stock_balances back to source_location_id, logs STAGING_RETURN_CANCEL, and voids W2 payable
                $this->unitLifecycleService->cancelUnit(
                    $uid,
                    "{$idempotencyPrefix}:u{$uid}",
                    null,
                    'لغو یا ویرایش سفارش از وب‌هوک فروشگاه',
                    'WP'
                );
            }

            $key = $sku . '||' . $legacyWhId;
            if (!isset($restoreBySkuWh[$key])) {
                $restoreBySkuWh[$key] = ['sku' => $sku, 'wh_id' => $legacyWhId, 'qty' => 0];
            }
            $restoreBySkuWh[$key]['qty']++;
        }

        if (!empty($reservedChannels)) {
            $alreadyCancelledCount = 0;
            foreach ($allUnits as $u) {
                if (in_array($u['state'], ['CANCELLED_PRE_PICK', 'CANCELLED_POST_PICK_RESTOCKED_W1'], true)) {
                    $alreadyCancelledCount++;
                }
            }
            foreach (array_keys($reservedChannels) as $resCh) {
                $this->allocationService->releaseOrderReservationsByOrderNumber(
                    $resCh,
                    $orderNumber,
                    "{$idempotencyPrefix}:res:{$resCh}:{$alreadyCancelledCount}",
                    null,
                    'WP'
                );
            }
        }

        foreach ($restoreBySkuWh as $row) {
            $this->adjustItemStock($row['sku'], (int)$row['qty'], 1, $orderNumber, null, (int)$row['wh_id']);
        }
    }

    private function resolveLegacyWhFromOmsLoc(int $locId): int {
        if ($locId > 0) {
            try {
                $loc = $this->omsLocationService->getById($locId);
                if (!empty($loc['legacy_warehouse_id'])) {
                    return (int)$loc['legacy_warehouse_id'];
                }
            } catch (Throwable $ignore) {
            }
        }
        return $this->resolveSellableLegacyWarehouseId();
    }

    private function omsUnitsHasColumn(string $col): bool {
        static $cache = [];
        if (array_key_exists($col, $cache)) {
            return $cache[$col];
        }
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'oms_units' AND COLUMN_NAME = :col"
        );
        $stmt->execute([':col' => $col]);
        $cache[$col] = ((int)$stmt->fetchColumn() > 0);
        return $cache[$col];
    }

    /**
     * Detect numeric channel_id from WooCommerce/plugin webhook payload:
     *   1 = WOO (وب‌سایت), 2 = BASALAM (باسلام), 3 = PASAJ (پاساژ)
     */
    private function detectWebhookChannelId(stdClass $data, string $normalizedStatus): int {
        $explicitChannelId = isset($data->channel_id) ? (int)$data->channel_id : 0;
        if ($explicitChannelId > 1) {
            return $explicitChannelId;
        }

        $haystacks = [$normalizedStatus];
        foreach (['created_via', 'payment_method', 'payment_method_title', 'shipping_method', 'shipping_method_title'] as $field) {
            if (isset($data->{$field}) && $data->{$field} !== '') {
                $haystacks[] = is_scalar($data->{$field})
                    ? (string)$data->{$field}
                    : (string)json_encode($data->{$field}, JSON_UNESCAPED_UNICODE);
            }
        }
        if (!empty($data->shipping_lines) && is_array($data->shipping_lines)) {
            foreach ($data->shipping_lines as $sl) {
                $methodId = is_object($sl) ? ($sl->method_id ?? '') : ($sl['method_id'] ?? '');
                $methodTitle = is_object($sl) ? ($sl->method_title ?? '') : ($sl['method_title'] ?? '');
                if ($methodId !== '') $haystacks[] = (string)$methodId;
                if ($methodTitle !== '') $haystacks[] = (string)$methodTitle;
            }
        }
        if (!empty($data->meta_data) && is_array($data->meta_data)) {
            foreach ($data->meta_data as $meta) {
                $mKey = is_object($meta) ? ($meta->key ?? '') : ($meta['key'] ?? '');
                $mVal = is_object($meta) ? ($meta->value ?? '') : ($meta['value'] ?? '');
                if ($mKey !== '') {
                    $haystacks[] = (string)$mKey;
                }
                if ($mVal !== '' && $mVal !== null) {
                    $haystacks[] = is_scalar($mVal)
                        ? (string)$mVal
                        : (string)json_encode($mVal, JSON_UNESCAPED_UNICODE);
                }
            }
        }

        $combined = implode("\n", $haystacks);
        if (preg_match('/pasaj|pasazh|پاساژ/iu', $combined)) {
            return 3;
        }
        if (
            strpos($normalizedStatus, 'bslm-') === 0 ||
            preg_match('/basalam|\bbslm\b|باسلام/iu', $combined)
        ) {
            return 2;
        }

        return $explicitChannelId > 0 ? $explicitChannelId : 1;
    }

    private function resolveWebhookChannelCode(Order $order): string {
        return match ((int)$order->channel_id) {
            2 => 'BASALAM',
            3 => 'PASAJ',
            default => 'WOO',
        };
    }

    /**
     * تلاش برای کسر از بسته‌های عمده (FIFO) — غیر مسدود کننده
     * اگر بسته‌ای واجد شرایط نباشد، فقط لاگ می‌کنه و ادامه می‌ده
     */
    private function attemptBulkPackDeduction(array $product, int $qty, $orderId, ?object $lineItem = null): void {
        try {
            // استخراج size و color از محصول یا meta_data سفارش
            $size = '';
            $color = '';

            // اول از meta_data سفارش (ووکامرس) تلاش کن
            if ($lineItem && !empty($lineItem->meta_data)) {
                foreach ($lineItem->meta_data as $meta) {
                    $key = strtolower($meta->key ?? '');
                    if (in_array($key, ['size', 'pa_size', 'سایز'])) {
                        $size = (string)$meta->value;
                    }
                    if (in_array($key, ['color', 'pa_color', 'رنگ'])) {
                        $color = (string)$meta->value;
                    }
                }
            }

            // اگر از meta پیدا نشد، از خود product_variant بخوان
            if (empty($size) && !empty($product['size'])) {
                $size = (string)$product['size'];
            }
            if (empty($color) && !empty($product['color_name'])) {
                $color = (string)$product['color_name'];
            }

            if (empty($size) || empty($color)) {
                // بدون size/color نمی‌تونیم از بسته کسر بزنیم
                return;
            }

            $retailService = new RetailDeductionService($this->db);
            $result = $retailService->deduct(
                (int)$product['product_id'],
                $size,
                $color,
                $qty,
                (string)$orderId
            );

            error_log("[RetailDeduction] OK: Pack #{$result['pack_id']} deducted {$qty} items " .
                      "(size={$size}, color={$color}) for order #{$orderId}");

        } catch (\InvalidArgumentException $e) {
            // هیچ بسته‌ای واجد شرایط نیست — عادی است
            error_log("[RetailDeduction] No eligible pack for SKU {$product['sku']}: " . $e->getMessage());
        } catch (ConcurrencyException $e) {
            error_log("[RetailDeduction] Concurrency failed for order #{$orderId}: " . $e->getMessage());
        } catch (Exception $e) {
            error_log("[RetailDeduction] Error for order #{$orderId}: " . $e->getMessage());
        }
    }

    /**
     * ایجاد سفارش دستی با قابلیت تفکیک خودکار بر اساس نوع انبار
     */
    public function createManualOrder(array $data): array {
        $this->db->beginTransaction();
        $response = ['success' => true, 'messages' => [], 'order_ids' => []];

        try {
            $physicalItems = [];
            $virtualItems = [];
            
            // ۱. دسته‌بندی آیتم‌ها بر اساس نوع انبار
            foreach ($data['items'] as $item) {
                $sku = $item['sku'];
                $warehouseId = (int)($item['warehouse_id'] ?? 0);

                $product = $this->productVariantRepository->findBySku($sku);
                if (!$product) {
                    throw new Exception("کالای با SKU '{$sku}' در سیستم یافت نشد.");
                }

                if ($warehouseId <= 0) {
                    $warehouseId = $product['default_accounting_warehouse_id'] ?? 0;
                }

                if ($warehouseId <= 0) {
                    throw new Exception("انبار معتبر برای کالای {$sku} مشخص نشده است.");
                }

                $isLinked = $this->warehouseRepository->isLinkedToAccounting($warehouseId);
                
                // اعتبارسنجی ItemCode: برای انبارهای متصل به حسابداری، ItemCode الزامی است
                if ($isLinked && empty($product['ItemCode'])) {
                    throw new Exception(
                        "کالای '{$sku}' فاقد کد حسابداری (ItemCode) است. " .
                        "لطفاً ابتدا این کالا را با سیستم حسابداری همگام‌سازی کنید."
                    );
                }

                // افزودن warehouse_id واقعی به آیتم برای استفاده‌های بعدی
                $item['final_warehouse_id'] = $warehouseId;
                $item['item_code'] = $product['ItemCode'] ?? null;

                if ($isLinked) {
                    $physicalItems[] = $item;
                } else {
                    $virtualItems[] = $item;
                }
            }

            $useAggregatedAccounting = (($data['accounting_mode'] ?? '') === 'aggregated_order_proforma');

            // تابع داخلی برای ایجاد یک سفارش
            $createSubOrder = function($items, $type) use ($data, &$response, $useAggregatedAccounting) {
                if (empty($items)) return;

                $order = new Order();
                // تولید ID منحصر به فرد با پسوند برای تفکیک
                $baseId = $data['id'] ?? ('M-' . time() . rand(100, 999));
                $order->id = $baseId . ($type === 'Physical' ? '-P' : '-V');
                
                $order->channel_id = 99;
                $order->customer_id = $data['customer_id'] ?? null;
                // Manual invoice name is stored in the existing buyer-name field for display.
                $order->snapp_buyer_name = $data['customer_name'] ?? null;
                if (!empty($data['invoice_date'])) {
                    $order->order_date = date('Y-m-d H:i:s', strtotime($data['invoice_date']));
                } else {
                    $order->order_date = date('Y-m-d H:i:s');
                }
                $order->current_status = ($type === 'Physical') ? 'processing' : 'pending_approval';
                
                // افزودن توضیحات درباره نوع فاکتور
                $descSuffix = ($type === 'Physical') ? '(انبار فیزیکی - ارسال به حسابداری)' : '(انبار مجازی - نیازمند تایید)';
                $description = ($data['description'] ?? '') . ' ' . $descSuffix;

                // محاسبه مبلغ کل در حین افزودن آیتم‌ها
                $totalAmount = 0;
                
                // ایجاد هدر (با مبلغ موقت ۰)
                $order->total_amount = 0;
                $this->orderRepository->create($order);

                foreach ($items as $item) {
                    $qty = (int)$item['quantity'];
                    $price = (float)($item['price'] ?? 0);
                    $totalAmount += ($qty * $price);

                    $orderItem = new OrderItem();
                    $orderItem->order_id = $order->id;
                    $orderItem->sku = $item['sku'];
                    $orderItem->quantity = $qty;
                    $orderItem->price_per_item = $price;
                    $orderItem->total_cost = $qty * $price;
                    $this->orderItemRepository->createBatch([$orderItem]);

                    // عملیات موجودی
                    if ($type === 'Physical') {
                        // Central stock is always adjusted now. Accounting is queued per SKU
                        // for legacy flows, or once per finalized order in aggregated mode.
                        $skipPerSkuAccountingQueue = $useAggregatedAccounting && $type === 'Physical';
                        $this->inventoryService->adjustStock(
                            $item['sku'],
                            $item['final_warehouse_id'],
                            -$qty,
                            'MANUAL_INVOICE_PHYSICAL',
                            $order->id,
                            $skipPerSkuAccountingQueue,
                            false
                        );
                    }
                    // برای انبار مجازی (Virtual) فعلاً کسر نمی‌کنیم (تا زمان تایید)
                }

                // For daily pre-invoices, queue one Brilian document for this order
                // after central inventory has been decremented for every line.
                if ($useAggregatedAccounting && $type === 'Physical') {
                    $accountingItems = [];
                    foreach ($items as $accountingItem) {
                        $accountingItems[] = [
                            'sku' => $accountingItem['sku'],
                            'quantity' => (int)$accountingItem['quantity'],
                            'price' => (float)($accountingItem['price'] ?? 0),
                            'warehouse_id' => (int)$accountingItem['final_warehouse_id'],
                            'item_code' => $accountingItem['item_code'] ?? null
                        ];
                    }
                    $invoiceDate = !empty($data['invoice_date']) ? $data['invoice_date'] : null;
                    $this->inventoryService->enqueueOrderProforma(
                        $order->id,
                        $accountingItems,
                        'فروش روزانه پاچین - سفارش ' . $order->id,
                        $invoiceDate
                    );
                }

                // آپدیت مبلغ نهایی
                $order->total_amount = $totalAmount;
                $this->orderRepository->update($order);

                $response['order_ids'][] = $order->id;
                $response['messages'][] = "فاکتور {$type} با شماره {$order->id} ایجاد شد.";
            };

            // ۲. ایجاد سفارش‌ها
            if (!empty($physicalItems)) {
                $createSubOrder($physicalItems, 'Physical');
            }
            
            if (!empty($virtualItems)) {
                $createSubOrder($virtualItems, 'Virtual');
            }

            if (empty($response['order_ids'])) {
                throw new Exception("هیچ کالایی برای ثبت فاکتور یافت نشد.");
            }

            $this->db->commit();
            return $response;

        } catch (Exception $e) {
            $this->db->rollBack();
            error_log("Manual Order Creation Failed: " . $e->getMessage());
            throw $e;
        }
    }
    public function approveManualOrder(string $orderId): bool {
        $this->db->beginTransaction();
        try {
            $order = $this->orderRepository->findById($orderId);
            if (!$order) throw new Exception("سفارش یافت نشد.");

            if ($order['current_status'] !== 'pending_approval') {
                throw new Exception("این سفارش در وضعیت قابل تایید نیست (وضعیت فعلی: " . $order['current_status'] . ").");
            }

            $items = $this->orderItemRepository->findByOrderId($orderId);
            
            foreach ($items as $item) {
                // پیدا کردن انبار کالا
                // توجه: در حال حاضر جدول order_items ستون warehouse_id ندارد. 
                // ما باید یا آن را اضافه کنیم یا از product_variants پیش‌فرض را بخوانیم.
                // طبق منطق createManualOrder، ما انبار را در order_items ذخیره نکرده بودیم (ضعف طراحی قبلی).
                // برای حل سریع: دوباره انبار پیش‌فرض را چک می‌کنیم.
                // *بهترین کار*: فرض می‌کنیم اپراتور می‌داند چه می‌کند. ما موجودی انبار پیش‌فرض (یا انبار مجازی) را کم می‌کنیم.
                
                $product = $this->productVariantRepository->findBySku($item['sku']);
                if (!$product) continue;

                $warehouseId = $product['default_accounting_warehouse_id'] ?? 0;
                
                // اگر انبار متصل بود، قبلاً کسر شده. اگر متصل نیست، الان کسر می‌کنیم.
                $isLinked = $this->warehouseRepository->isLinkedToAccounting($warehouseId);
                
                if (!$isLinked) {
                    $this->inventoryService->adjustStock(
                        $item['sku'], 
                        $warehouseId, 
                        -$item['quantity'], // کاهش موجودی
                        'MANUAL_INVOICE_APPROVED', 
                        $orderId
                    );
                }
            }

            $orderObj = new Order();
            $orderObj->id = $order['id'];
            $orderObj->customer_id = $order['customer_id'];
            $orderObj->order_date = $order['order_date'];
            $orderObj->total_amount = $order['total_amount'];
            $orderObj->current_status = 'completed'; // تایید شد
            $orderObj->channel_id = $order['channel_id'];
            $orderObj->snapp_order_number = $order['snapp_order_number'] ?? null;
            $orderObj->snapp_buyer_name = $order['snapp_buyer_name'] ?? null;
            $orderObj->snapp_delivery_type = $order['snapp_delivery_type'] ?? null;

            $this->orderRepository->update($orderObj);
            
            $this->db->commit();
            return true;

        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function resendManualOrderToAccounting(string $orderId): bool {
        $this->db->beginTransaction();
        try {
            $order = $this->orderRepository->findById($orderId);
            if (!$order) throw new Exception("سفارش یافت نشد.");

            if ($order['channel_id'] != 99) {
                throw new Exception("این سفارش از نوع فاکتور دستی نیست.");
            }

            if ($order['current_status'] !== 'processing' && $order['current_status'] !== 'completed') {
                throw new Exception("تنها فاکتورهای ثبت شده در حسابداری قابل ارسال مجدد هستند.");
            }

            $items = $this->orderItemRepository->findByOrderId($orderId);
            $accountingItems = [];
            
            foreach ($items as $item) {
                $product = $this->productVariantRepository->findBySku($item['sku']);
                if (!$product) continue;
                
                $warehouseId = $product['default_accounting_warehouse_id'] ?? 1;

                $accountingItems[] = [
                    'sku' => $item['sku'],
                    'quantity' => (int)$item['quantity'],
                    'price' => (float)$item['price_per_item'],
                    'warehouse_id' => (int)$warehouseId,
                    'item_code' => $product['ItemCode'] ?? null
                ];
            }

            if (empty($accountingItems)) {
                throw new Exception("آیتم معتبری برای ارسال به حسابداری یافت نشد.");
            }

            $invoiceDate = !empty($order['order_date']) ? $order['order_date'] : null;
            $this->inventoryService->enqueueOrderProforma(
                $orderId,
                $accountingItems,
                'فروش روزانه پاچین - سفارش ' . $orderId,
                $invoiceDate
            );

            // Optional: reset the accounting document link so it waits for a new sync status
            $resetStmt = $this->db->prepare(
                "UPDATE orders 
                 SET accounting_document_code = NULL, 
                     accounting_document_number = NULL 
                 WHERE id = :id"
            );
            $resetStmt->execute([':id' => $orderId]);
            
            $this->db->commit();
            return true;

        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function getManualOrders(int $limit = 20, int $offset = 0): array {
        $channelId = 99; // کانال اختصاصی فاکتورهای دستی
        
        $orders = $this->orderRepository->findByChannel($channelId, $limit, $offset);
        $total = $this->orderRepository->countByChannel($channelId);

        return [
            'data' => $orders,
            'total' => $total
        ];
    }
}