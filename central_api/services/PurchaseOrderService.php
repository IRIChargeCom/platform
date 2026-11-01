<?php
/**
 * PurchaseOrderService.php
 * -------------------------
 * سرویس منطق کسب‌وکار برای ثبت رسید خرید خرده‌فروشی (Retail Purchase Order).
 *
 * مسئولیت‌ها:
 *   ۱. اعتبارسنجی آیتم‌های ورودی
 *   ۲. ثبت سند رسید خرید و آیتم‌های آن در دیتابیس (از طریق PurchaseOrderRepository)
 *   ۳. به‌روزرسانی موجودی فیزیکی انبار (از طریق InventoryRepository)
 *   ۴. ثبت تاریخچه تغییر موجودی (Audit Trail)
 *   ۵. به‌روزرسانی قیمت خرید محصول
 *   ۶. در صورت اتصال انبار به حسابداری: درج در صف همگام‌سازی (events_log)
 *
 * معماری: این کلاس لایه Service است و مستقیماً با SQL کار نمی‌کند.
 */

// اطمینان از لود شدن وابستگی‌ها (با require_once تداخل نخواهد داشت)
require_once __DIR__ . '/../repositories/PurchaseOrderRepository.php';
require_once __DIR__ . '/../repositories/InventoryRepository.php';

class PurchaseOrderService
{
    /** @var PurchaseOrderRepository */
    private $poRepo;

    /** @var InventoryRepository */
    private $inventoryRepo;

    /** @var PDO */
    private $pdo;

    /**
     * سازنده کلاس.
     * @param PDO $pdo اتصال فعال به دیتابیس
     */
    public function __construct(PDO $pdo)
    {
        $this->pdo           = $pdo;
        $this->poRepo        = new PurchaseOrderRepository($pdo);
        $this->inventoryRepo = new InventoryRepository($pdo);
    }

    /**
     * ثبت کامل یک رسید خرید خرده‌فروشی.
     *
     * @param int    $warehouseId        شناسه انبار مقصد
     * @param string $supplierName       نام تأمین‌کننده
     * @param string $supplierInvoiceRef شماره فاکتور تأمین‌کننده (اختیاری)
     * @param string $notes              یادداشت (اختیاری)
     * @param array  $items             آرایه‌ای از آیتم‌ها: [['sku'=>...,'quantity'=>...,'unit_price'=>...], ...]
     * @param bool   $isLinked          آیا انبار به حسابداری متصل است؟
     *
     * @return int   شناسه رسید خرید ایجادشده
     * @throws Exception در صورت بروز خطا
     */
    public function createRetailPurchaseOrder(
        int $warehouseId,
        string $supplierName,
        string $supplierInvoiceRef,
        string $notes,
        array $items,
        bool $isLinked
    ): int {
        // --- اعتبارسنجی اولیه ---
        if (empty($items)) {
            throw new Exception('لیست اقلام رسید خرید نمی‌تواند خالی باشد.');
        }

        // محاسبه مبلغ کل و اعتبارسنجی آیتم‌ها
        $totalAmount = 0.0;
        foreach ($items as $index => $item) {
            if (empty($item['sku'])) {
                throw new Exception("آیتم شماره {$index}: کد SKU الزامی است.");
            }
            if (!isset($item['quantity']) || (int)$item['quantity'] <= 0) {
                throw new Exception("آیتم با SKU «{$item['sku']}»: تعداد باید بزرگتر از صفر باشد.");
            }
            $qty   = (int)$item['quantity'];
            $price = isset($item['unit_price']) ? (float)$item['unit_price'] : 0.0;
            $totalAmount += $qty * $price;
        }

        // وضعیت اولیه رسید بستگی به اتصال انبار دارد
        $status = $isLinked ? 'pending_sync' : 'local_only';

        // --- شروع تراکنش دیتابیس ---
        $this->pdo->beginTransaction();
        try {
            // ۱. ایجاد سرِ سند رسید خرید
            $poId = $this->poRepo->createPurchaseOrder(
                $warehouseId,
                $supplierName,
                $supplierInvoiceRef,
                $totalAmount,
                $status,
                $notes
            );

            // ۲. ثبت آیتم‌ها (بدون تغییر موجودی!)
            //
            // ⚠️ نکته حیاتی: موجودی سرور مرکزی اینجا تغییر نمی‌کند!
            //    دلیل: وقتی کاربر سفارش خرید (TCode=33) را در حسابداری تبدیل به فاکتور خرید
            //    می‌کند، مامور محلی رویداد PURCHASE_INVOICE_UPDATED را شناسایی و ارسال می‌کند.
            //    سرور مرکزی در آن لحظه موجودی را افزایش می‌دهد.
            //
            //    اگر اینجا هم افزایش دهیم → دوبار اضافه می‌شود (Double-Entry Bug).
            //    اگر کاربر سفارش را حذف کند → نیازی به کسر موجودی نیست چون اصلاً اضافه نشده.
            //
            //    مرجع: CoVe Analysis — باگ ۱ (Double-Entry Prevention)
            foreach ($items as $item) {
                $sku       = trim($item['sku']);
                $qty       = (int)$item['quantity'];
                $price     = isset($item['unit_price']) ? (float)$item['unit_price'] : 0.0;
                $itemTotal = $qty * $price;

                // ثبت آیتم در جدول purchase_order_items
                $this->poRepo->createPurchaseOrderItem($poId, $sku, $qty, $price, $itemTotal);

                // به‌روزرسانی قیمت خرید محصول در صورت وجود قیمت
                if ($price > 0) {
                    $this->poRepo->updateProductPurchasePrice($sku, $price);
                }
            }

            // ۳. درج در صف همگام‌سازی با حسابداری (در صورت اتصال)
            // 
            // مهم: تمام آیتم‌های این رسید در یک ردیف واحد در product_sync_queue ذخیره می‌شوند.
            // مامور محلی این ردیف را با task_type = PENDING_RETAIL_PURCHASE دریافت می‌کند
            // و با یک فراخوانی AdjustStockAsync، یک سند حسابداری واحد برای همه آیتم‌ها ثبت می‌کند.
            // (برخلاف stock_adjustment که می‌تواند چند سند داشته باشد، اینجا همیشه یک سند = یک رسید خرید)
            if ($isLinked) {
                $syncPayload = json_encode([
                    'purchase_order_id'    => $poId,
                    'warehouse_id'         => $warehouseId,
                    'supplier_name'        => $supplierName,
                    'supplier_invoice_ref' => $supplierInvoiceRef,
                    'items'                => $items, // تمام آیتم‌های رسید — یک سند حسابداری برای همه
                ], JSON_UNESCAPED_UNICODE);

                // از product_sync_queue استفاده می‌کنیم زیرا مامور محلی از این جدول می‌خواند
                // (نه از events_log)
                //
                // نکته مهم: ستون sku دارای FK به product_variants است.
                // بنابراین از SKU اولین آیتم رسید استفاده می‌کنیم (که حتماً در product_variants هست).
                // شناسه واقعی رسید (purchase_order_id) داخل payload ذخیره شده.
                $firstItemSku = trim($items[0]['sku']);
                
                $stmtSync = $this->pdo->prepare(
                    "INSERT INTO product_sync_queue (sku, payload, status, created_at, updated_at)
                     VALUES (?, ?, 'PENDING_RETAIL_PURCHASE', NOW(), NOW())
                     ON DUPLICATE KEY UPDATE payload = VALUES(payload), status = 'PENDING_RETAIL_PURCHASE', updated_at = NOW()"
                );
                $stmtSync->execute([$firstItemSku, $syncPayload]);
            }

            // --- تأیید تراکنش ---
            $this->pdo->commit();
            return $poId;

        } catch (Exception $e) {
            // --- لغو تراکنش در صورت خطا ---
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            // انتقال خطا به لایه بالاتر (API)
            throw $e;
        }
    }
}
