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

class OrderService {
    private PDO $db;
    private OrderRepository $orderRepository;
    private OrderItemRepository $orderItemRepository;
    private InventoryService $inventoryService;
    private WarehouseRepository $warehouseRepository;
    private ProductVariantRepository $productVariantRepository;
    private InventoryRepository $inventoryRepository;

    // وضعیت‌هایی که در آن‌ها موجودی باید کسر (رزرو) شده باشد
    private const STOCK_REDUCING_STATUSES = [
        'processing', 'completed', 'on-hold', 'pending', 'pending-payment',
        'bslm-wait-vendor', 'bslm-preparation', 'bslm-shipping', 'bslm-completed', // Basalam
        'snapp-pending', 'snapp-shipped', // SnappShop
        'tap30-pending', 'tap30-shipped'  // Tap30Shop
    ];
    
    // وضعیت‌هایی که در آن‌ها موجودی باید آزاد (برگشت) داده شود
    private const STOCK_RESTORING_STATUSES = [
        'cancelled', 'failed', 'refunded', 'trash',
        'bslm-rejected', // Basalam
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
    }

    public function createOrderFromWebhook(stdClass $data): bool {
        $this->db->beginTransaction();
        try {
            // ۱. آماده‌سازی داده‌های سفارش
            $order = new Order();
            $order->id = $data->id;
            $order->channel_id = $data->channel_id ?? 1;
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
                    // ۱. اگر وضعیت قبلی "کاهنده" بود، موجودی آیتم‌های قدیم را برگردان (Restore)
                    if (in_array($existingOrder['current_status'], self::STOCK_REDUCING_STATUSES) && !$isFulfilledBySnappWarehouse) {
                        $this->restoreStockForItems($oldItems, $existingOrder['id']);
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
                $orderItems = [];
                foreach ($data->line_items as $item) {
                    $orderItem = new OrderItem();
                    $orderItem->order_id = $order->id;
                    $orderItem->sku = $item->sku;
                    $orderItem->quantity = $item->quantity;
                    $orderItem->price_per_item = $item->price;
                    $orderItems[] = $orderItem;

                    // ۴. اعمال تغییرات موجودی (فقط برای آیتم‌های جدید/تغییر یافته)
                    if ($stockAction === 'reduce') {
                        $this->adjustItemStock($item->sku, $item->quantity, -1, $order->id, $item);
                    }
                }
                $this->orderItemRepository->createBatch($orderItems);
            } elseif ($existingOrder && $stockAction !== 'none') {
                // اگر آیتم‌ها ثابت مانده‌اند اما وضعیت تغییر کرده (مثلاً لغو شده)
                // باید روی همان آیتم‌های موجود در دیتابیس عملیات انجام دهیم
                $currentItems = $this->orderItemRepository->findByOrderId($order->id);
                foreach ($currentItems as $item) {
                    if ($stockAction === 'reduce') {
                        $this->adjustItemStock($item['sku'], $item['quantity'], -1, $order->id);
                    } elseif ($stockAction === 'restore') {
                        $this->adjustItemStock($item['sku'], $item['quantity'], 1, $order->id);
                    }
                }
            }

            $this->db->commit();
            
            // --- شلیک اعلان سفارش جدید به پیام‌رسان‌ها ---
            try {
                require_once __DIR__ . '/OrderNotificationService.php';
                $notifier = new OrderNotificationService($this->db);
                $notifier->notifyOrder($order->id, $data);
            } catch (Exception $notifEx) {
                error_log("Order notification failed for Order #{$order->id}: " . $notifEx->getMessage());
            }

            // ---------------------------------------------------------------
            // --- درج هوشمند سفارش در صف چاپ فاکتور ۵۷ میلی‌متری (BIXON) ---
            // تاریخ اضافه شدن: 1404/12/08
            // هدف: ارسال خودکار فاکتور آماده‌سازی و تحویل به مامور محلی
            // ---------------------------------------------------------------
            try {
                require_once __DIR__ . '/../repositories/OrderPrintQueueRepository.php';
                $printQueueRepo = new OrderPrintQueueRepository($this->db);
                $printQueueRepo->enqueueFromWebhook($order, $data);
            } catch (Exception $printEx) {
                error_log("Order print enqueue failed for Order #{$order->id}: " . $printEx->getMessage());
            }

            return true;
        } catch (Exception $e) {
            $this->db->rollBack();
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
    private function adjustItemStock($sku, $qty, $sign, $orderId, ?object $lineItem = null) {
        $product = $this->productVariantRepository->findBySku($sku);
        if (!$product) {
            error_log("Warning: SKU {$sku} not found. Skipping stock adjustment.");
            return;
        }
        $warehouseId = $product['default_accounting_warehouse_id'] ?? 2;
        $change = $qty * $sign;
        $type = ($sign > 0) ? 'ORDER_RESTORE' : 'ORDER_REDUCE';
        
        // Pass true as the last argument to skip WooCommerce sync (prevent loop)
        $this->inventoryService->adjustStock($sku, $warehouseId, $change, $type, $orderId, false, true);

        // ── Retail Deduction Engine Hook (Phase 3 Integration) ──
        // وقتی موجودی کسر میشه، تلاش کن از بسته‌های عمده (FIFO) هم کسر بزنی
        if ($sign < 0 && !empty($product['product_id'])) {
            $this->attemptBulkPackDeduction($product, $qty, $orderId, $lineItem);
        }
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