<?php
/**
 * BulkPackService — منطق کسب‌وکار بسته‌های عمده (LPN)
 * 
 * وظایف:
 * - ثبت بسته جدید با بارکد/LPN
 * - اسکن و جستجوی بسته
 * - باز کردن بسته (Decompose) → تبدیل به آیتم‌های تکی
 * - فروش تک از بسته
 * - محاسبه قیمت بسته
 */

require_once __DIR__ . '/../repositories/BulkPackRepository.php';
require_once __DIR__ . '/../repositories/InventoryRepository.php';
require_once __DIR__ . '/../repositories/WarehouseRepository.php';
require_once __DIR__ . '/../repositories/ProductRepository.php';
require_once __DIR__ . '/PackPricingService.php';

class BulkPackService {
    private PDO $db;
    private BulkPackRepository $packRepo;
    private InventoryRepository $inventoryRepo;
    private WarehouseRepository $warehouseRepo;

    public function __construct(PDO $db) {
        $this->db = $db;
        $this->packRepo = new BulkPackRepository($db);
        $this->inventoryRepo = new InventoryRepository($db);
        $this->warehouseRepo = new WarehouseRepository($db);
    }

    /**
     * بررسی هوشمند انبار: آیا به حسابداری متصل است؟
     * اگر بله، آیا ItemCode محصول موجود است؟
     * 
     * ── منطق سه‌حالته ──
     * 1. انبار مستقل (is_linked=0): بدون هیچ بررسی حسابداری → فقط لوکال
     * 2. انبار متصل + ItemCode دارد: sync کامل → ایجنت C# فاکتور حسابداری صادر می‌کند
     * 3. انبار متصل + ItemCode ندارد: عملیات لوکال انجام میشه ولی sync حسابداری skip
     *    [آینده]: در این حالت باید رکورد با وضعیت 'PENDING_ACCOUNTING_CREATION'
     *    ثبت شود تا ایجنت C# اول کالا را در حسابداری تعریف کند (ItemCode بگیرد)
     *    و سپس فاکتور فروش را ثبت کند.
     * 
     * @param int $warehouseId شناسه انبار بسته
     * @param int|null $productId شناسه محصول (برای خواندن ItemCode)
     * @return array ['is_linked' => bool, 'has_item_code' => bool, 'item_code' => int|null]
     */
    private function getWarehouseAccountingInfo(int $warehouseId, ?int $productId = null): array {
        $isLinked = $this->warehouseRepo->isLinkedToAccounting($warehouseId);
        $itemCode = null;
        $hasItemCode = false;

        if ($isLinked && $productId) {
            // خواندن ItemCode از bulk_products (محصول عمده)
            $stmt = $this->db->prepare("
                SELECT ItemCode FROM bulk_products WHERE id = :pid LIMIT 1
            ");
            $stmt->execute([':pid' => $productId]);
            $itemCode = $stmt->fetchColumn();
            if (!$itemCode) {
                // fallback: خواندن از products (محصول والد خرده‌فروشی)
                $stmt = $this->db->prepare("
                    SELECT bp.product_id FROM bulk_products bp WHERE bp.id = :pid LIMIT 1
                ");
                $stmt->execute([':pid' => $productId]);
                $parentId = $stmt->fetchColumn();
                if ($parentId) {
                    $stmt = $this->db->prepare("SELECT item_code FROM products WHERE id = :id LIMIT 1");
                    $stmt->execute([':id' => $parentId]);
                    $itemCode = $stmt->fetchColumn();
                }
            }
            $hasItemCode = !empty($itemCode);
        }

        return [
            'is_linked'     => $isLinked,
            'has_item_code' => $hasItemCode,
            'item_code'     => $itemCode ?: null,
        ];
    }

    /**
     * اسکن بارکد/LPN → اطلاعات کامل بسته + آیتم‌ها
     */
    public function scanPack(string $packUid): ?array {
        $pack = $this->packRepo->findByPackUid($packUid);
        if (!$pack) return null;

        $pack['items'] = $this->packRepo->getPackItems($pack['id']);
        $pack['total_items_in_pack'] = array_sum(array_column($pack['items'], 'quantity'));
        
        return $pack;
    }

    /**
     * ثبت بسته جدید
     * 
     * @param array $data ['pack_uid', 'product_id', 'warehouse_id', 'initial_quantity', ...]
     * @param array $items [['sku' => '...', 'size' => '40', 'color' => 'black', 'quantity' => 2], ...]
     * @return array بسته ایجاد شده
     */
    public function registerPack(array $data, array $items = []): array {
        $this->db->beginTransaction();
        try {
            // بررسی یکتا بودن LPN
            $existing = $this->packRepo->findByPackUid($data['pack_uid']);
            if ($existing) {
                throw new Exception("بارکد '{$data['pack_uid']}' قبلاً ثبت شده است.");
            }

            // بررسی وجود انبار
            $warehouse = $this->warehouseRepo->findById($data['warehouse_id']);
            if (!$warehouse) {
                throw new Exception("انبار با شناسه {$data['warehouse_id']} یافت نشد.");
            }

            // محاسبه هزینه ارسال واحد پردازش شده دستی از روی دسته بندی (ماتریس ارسال)
            $shippingCostUnit = 0;
            if (!empty($data['product_id'])) {
                $categoryStmt = $this->db->prepare("
                    SELECT c.shipping_matrix 
                    FROM products p 
                    JOIN categories c ON p.category_id = c.id 
                    WHERE p.id = :pid LIMIT 1
                ");
                $categoryStmt->execute([':pid' => $data['product_id']]);
            } elseif (!empty($data['bulk_product_id'])) {
                $categoryStmt = $this->db->prepare("
                    SELECT c.shipping_matrix 
                    FROM bulk_products bp 
                    JOIN categories c ON bp.category_id = c.id 
                    WHERE bp.id = :bpid LIMIT 1
                ");
                $categoryStmt->execute([':bpid' => $data['bulk_product_id']]);
            }

            if (isset($categoryStmt)) {
                $catRow = $categoryStmt->fetch(PDO::FETCH_ASSOC);
                if (!empty($catRow['shipping_matrix'])) {
                    $matrix = json_decode($catRow['shipping_matrix'], true);
                    $initialQty = (int)($data['initial_quantity'] ?? 0);
                    // Match the quantity exactly, or find closest fit depending on business rule
                    if (is_array($matrix) && isset($matrix[$initialQty]) && $initialQty > 0) {
                        $cartonCost = (float)$matrix[$initialQty];
                        $shippingCostUnit = $cartonCost / $initialQty;
                    }
                }
            }
            
            // ذخیره مبلغ بدست آمده به عنوان اسنپ‌شات (Snapshot) برای این کارتن خاص
            $data['shipping_cost_unit'] = $shippingCostUnit;

            // ایجاد بسته
            $packId = $this->packRepo->create($data);

            // اضافه کردن آیتم‌ها (اگر فروش تکی مجاز باشد)
            if (!empty($items)) {
                $this->packRepo->addPackItemsBatch($packId, $items);
            }

            $this->db->commit();

            // ── Pricing Engine Hook ──
            // اگر پروفایل قیمت‌گذاری و قیمت پایه ارزی مشخص شده، قیمت تومانی محاسبه شود
            if (!empty($data['pricing_profile_id']) && !empty($data['foreign_base_price'])) {
                try {
                    $pricingService = new PackPricingService($this->db);
                    $calculatedPrice = $pricingService->recalculateSinglePack($packId);
                    error_log("[PricingEngine] Pack #{$packId} price auto-calculated: {$calculatedPrice} Toman");
                } catch (Exception $e) {
                    // قیمت‌گذاری اختیاری: خطایش نباید ثبت بسته را خراب کند
                    error_log("[PricingEngine] Warning: Auto-pricing failed for pack #{$packId}: " . $e->getMessage());
                }
            }

            // بازگشت بسته کامل
            $pack = $this->packRepo->findById($packId);
            $pack['items'] = $this->packRepo->getPackItems($packId);
            return $pack;

        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * باز کردن بسته (Decompose) — تبدیل آیتم‌های بسته به موجودی تکی
     * 
     * وقتی یک بسته باز میشه، آیتم‌های داخلش به جدول inventory منتقل میشن
     * و بسته به وضعیت 'sold' تغییر می‌کنه.
     * 
     * Smart Guard: اگر انبار به حسابداری متصل باشه ولی ItemCode نداشته باشه،
     * عملیات لوکال انجام میشه ولی sync حسابداری skip میشه (با warning log).
     */
    public function decomposePack(int $packId): array {
        $this->db->beginTransaction();
        try {
            $pack = $this->packRepo->findById($packId);
            if (!$pack) {
                throw new Exception("بسته یافت نشد.");
            }
            if ($pack['status'] !== 'active') {
                throw new Exception("فقط بسته‌های فعال قابل باز شدن هستند. وضعیت فعلی: {$pack['status']}");
            }
            if (!$pack['is_retail_allowed']) {
                throw new Exception("این بسته برای فروش تکی مجاز نیست. ابتدا آیتم‌ها را ثبت کنید.");
            }

            $items = $this->packRepo->getPackItems($packId);
            if (empty($items)) {
                throw new Exception("هیچ آیتمی در این بسته ثبت نشده. ابتدا آیتم‌ها را اضافه کنید.");
            }

            // ── Smart Warehouse Guard ──
            $acctInfo = $this->getWarehouseAccountingInfo(
                (int)$pack['warehouse_id'],
                (int)($pack['bulk_product_id'] ?? $pack['product_id'] ?? 0)
            );
            $accountingWarning = null;
            if ($acctInfo['is_linked'] && !$acctInfo['has_item_code']) {
                $accountingWarning = 'انبار متصل به حسابداری است ولی ItemCode ندارد. sync حسابداری skip شد.';
                error_log("[DECOMPOSE WARNING] Pack #{$packId}: {$accountingWarning}");
            }

            // اضافه کردن موجودی هر آیتم به جدول inventory
            $results = [];
            foreach ($items as $item) {
                $this->inventoryRepo->adjustQuantity(
                    $pack['warehouse_id'],
                    $item['sku'],
                    $item['quantity']
                );
                $results[] = [
                    'sku' => $item['sku'],
                    'quantity_added' => $item['quantity'],
                    'size' => $item['size'],
                    'color' => $item['color'],
                ];
            }

            // ── Auto-Status: بسته → sold ──
            $this->packRepo->update($packId, [
                'status' => 'sold',
                'current_quantity' => 0,
            ]);

            // ── Audit Trail ──
            $stmt = $this->db->prepare("
                INSERT INTO inventory_movements_log 
                    (pack_id, sku, warehouse_id, quantity_change, 
                     source_type, source_id, previous_qty, new_qty, created_at)
                VALUES 
                    (:packId, :sku, :whId, :change,
                     'pack_decompose', :sourceId, :prevQty, 0, NOW())
            ");
            $stmt->execute([
                ':packId'   => $packId,
                ':sku'      => $pack['pack_uid'],
                ':whId'     => (int)$pack['warehouse_id'],
                ':change'   => -$pack['current_quantity'],
                ':sourceId' => 'DECOMPOSE-' . $packId,
                ':prevQty'  => $pack['current_quantity'],
            ]);

            $this->db->commit();

            $response = [
                'pack_uid' => $pack['pack_uid'],
                'warehouse' => $pack['warehouse_name'],
                'items_decomposed' => count($results),
                'details' => $results,
            ];
            if ($accountingWarning) {
                $response['accounting_warning'] = $accountingWarning;
            }
            return $response;

        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * فروش کامل بسته عمده (با ایجاد فاکتور و ثبت سوابق)
     * 
     * Smart Guard:
     * - اگر انبار به حسابداری متصل نباشد → فقط عملیات لوکال
     * - اگر متصل باشد ولی ItemCode نداشته باشد → عملیات لوکال + warning (بدون crash)
     * - اگر متصل باشد و ItemCode داشته باشد → عملیات کامل + sync حسابداری
     * 
     * Auto-Sold: وضعیت بسته خودکار به 'sold' تغییر می‌کند.
     * 
     * @param int    $packId          شناسه بسته
     * @param int    $expectedVersion نسخه مورد انتظار (Optimistic Lock)
     * @param string $customerName    نام مشتری (اختیاری)
     * @param string $description     توضیحات فاکتور (اختیاری)
     * @return array  جزئیات فروش شامل order_id
     */
    public function sellWholePack(
        int $packId, 
        int $expectedVersion, 
        string $customerName = '', 
        string $description = ''
    ): array {
        $this->db->beginTransaction();
        try {
            // ── Step 1: Validate Pack ──
            $pack = $this->packRepo->findById($packId);
            if (!$pack || $pack['status'] !== 'active') {
                throw new Exception("بسته فعال یافت نشد.");
            }

            // ── Step 2: Smart Warehouse & ItemCode Guard ──
            $acctInfo = $this->getWarehouseAccountingInfo(
                (int)$pack['warehouse_id'],
                (int)($pack['bulk_product_id'] ?? $pack['product_id'] ?? 0)
            );
            $accountingWarning = null;
            $shouldSyncAccounting = false;

            if (!$acctInfo['is_linked']) {
                // انبار مستقل — بدون نیاز به حسابداری
                $shouldSyncAccounting = false;
            } elseif (!$acctInfo['has_item_code']) {
                // ─── انبار متصل ولی بدون ItemCode ───
                // رفتار فعلی: فروش لوکال انجام میشه + warning log (بدون crash)
                //
                // [TODO - فاز آینده: اتصال ایجنت C# به عمده‌فروشی]
                // در آینده باید اینجا یک رکورد در جدول sync_queue ثبت شود:
                //   وضعیت: 'PENDING_ACCOUNTING_CREATION'
                //   مفهوم: «ایجنت C#، اول برو این کالا را در حسابداری تعریف کن
                //           (ItemCode بگیر)، بعد فاکتور فروشش را بزن!»
                // فعلاً چون ایجنت C# به بخش عمده متصل نیست، skip می‌کنیم.
                $shouldSyncAccounting = false;
                $accountingWarning = 'انبار متصل به حسابداری است ولی ItemCode ندارد. فاکتور حسابداری ثبت نشد (Pending Accounting Creation).';
                error_log("[SELL WARNING] Pack #{$packId}: {$accountingWarning}");
            } else {
                // انبار متصل + ItemCode دارد → sync کامل
                $shouldSyncAccounting = true;
            }

            // ── Step 3: Optimistic Lock & Sell ──
            $success = $this->packRepo->decrementQuantity($packId, $pack['current_quantity'], $expectedVersion);
            if (!$success) {
                throw new Exception("خطای همزمانی (Optimistic Lock): بسته توسط کاربر دیگری تغییر کرده.");
            }
            // ── Auto-Status: بسته → sold ──
            $this->packRepo->update($packId, ['status' => 'sold']);

            // ── Step 4: Create Order Record (فاکتور خروجی عمده) ──
            $orderId = 'WS-' . date('ymd') . '-' . $packId;
            $price = (float)($pack['calculated_toman_price'] ?? 0);

            $stmt = $this->db->prepare("
                INSERT INTO orders 
                    (id, channel_id, customer_name, order_date, total_amount, current_status, source)
                VALUES 
                    (:id, 3, :customer, NOW(), :total, 'completed', 'wholesale_panel')
                ON DUPLICATE KEY UPDATE current_status = 'completed'
            ");
            $stmt->execute([
                ':id'       => $orderId,
                ':customer' => $customerName ?: 'فروش عمده',
                ':total'    => $price,
            ]);

            // ایجاد آیتم سفارش
            $stmt = $this->db->prepare("
                INSERT INTO order_items 
                    (order_id, sku, quantity, price_per_item)
                VALUES 
                    (:order_id, :sku, :qty, :price)
            ");
            $packSku = $pack['pack_uid'];
            $stmt->execute([
                ':order_id' => $orderId,
                ':sku'      => $packSku,
                ':qty'      => $pack['current_quantity'],
                ':price'    => $price,
            ]);

            // ── Step 5: Audit Trail (inventory_movements_log) ──
            $stmt = $this->db->prepare("
                INSERT INTO inventory_movements_log 
                    (pack_id, sku, warehouse_id, quantity_change, 
                     source_type, source_id, previous_qty, new_qty, created_at)
                VALUES 
                    (:packId, :sku, :whId, :change,
                     'wholesale_pack_sale', :sourceId, :prevQty, 0, NOW())
            ");
            $stmt->execute([
                ':packId'   => $packId,
                ':sku'      => $packSku,
                ':whId'     => (int)$pack['warehouse_id'],
                ':change'   => -$pack['current_quantity'],
                ':sourceId' => $orderId,
                ':prevQty'  => $pack['current_quantity'],
            ]);

            // ── Step 6: WooCommerce Sync Queue (فقط اگر variation دارد) ──
            if (!empty($pack['woo_variation_id'])) {
                $stmt = $this->db->prepare("
                    INSERT INTO sync_queue 
                        (entity_type, entity_id, action, payload, status, created_at)
                    VALUES 
                        ('variation', :entityId, 'update_stock', :payload, 'pending', NOW())
                ");
                $stmt->execute([
                    ':entityId' => $pack['woo_variation_id'],
                    ':payload'  => json_encode([
                        'woo_variation_id' => $pack['woo_variation_id'],
                        'stock_quantity'   => 0,
                        'source'           => 'wholesale_pack_sale',
                        'pack_id'          => $packId,
                    ]),
                ]);
            }

            // ── Step 7: Accounting Sync (فقط اگر انبار متصل و ItemCode دارد) ──
            // این بخش در آینده توسط ایجنت C# خوانده خواهد شد
            if ($shouldSyncAccounting) {
                error_log("[SELL SYNC] Pack #{$packId}: آماده برای sync حسابداری (ItemCode: {$acctInfo['item_code']})");
            }

            $this->db->commit();

            $response = [
                'success'        => true,
                'order_id'       => $orderId,
                'pack_uid'       => $pack['pack_uid'],
                'quantity_sold'  => $pack['current_quantity'],
                'sale_price'     => $price,
                'warehouse'      => $pack['warehouse_name'] ?? $pack['warehouse_id'],
                'customer'       => $customerName ?: 'فروش عمده',
                'description'    => $description,
            ];
            if ($accountingWarning) {
                $response['accounting_warning'] = $accountingWarning;
            }
            return $response;

        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * شکستن بسته مادر به چند بسته فرزند (Action 3 — Split)
     *
     * @param int   $parentPackId  شناسه بسته والد
     * @param array $childPacks    آرایه‌ای از بسته‌های فرزند [['quantity' => 20, 'pack_uid' => '...'], ...]
     * @return array نتیجه عملیات شامل بسته‌های فرزند ایجاد شده
     */
    public function splitPack(int $parentPackId, array $childPacks): array {
        $this->db->beginTransaction();
        try {
            $parent = $this->packRepo->findById($parentPackId);
            if (!$parent || $parent['status'] !== 'active') {
                throw new Exception("بسته فعال یافت نشد.");
            }

            // اعتبارسنجی: مجموع فرزندان <= موجودی والد
            $totalChildQty = array_sum(array_column($childPacks, 'quantity'));
            if ($totalChildQty > (int)$parent['current_quantity']) {
                throw new Exception("مجموع تعداد فرزندان ({$totalChildQty}) بیشتر از موجودی والد ({$parent['current_quantity']}) است.");
            }

            $createdChildren = [];
            foreach ($childPacks as $child) {
                $childUid = $child['pack_uid'] ?? $this->generatePackUid('', (int)$parent['product_id']);
                $childData = [
                    'pack_uid'              => $childUid,
                    'product_id'            => $parent['product_id'],
                    'warehouse_id'          => $parent['warehouse_id'],
                    'initial_quantity'      => $child['quantity'],
                    'current_quantity'      => $child['quantity'],
                    'available_colors'      => $parent['available_colors'],
                    'available_sizes'       => $parent['available_sizes'],
                    'is_retail_allowed'     => $parent['is_retail_allowed'],
                    'is_hybrid'             => 0,
                    'currency_code'         => $parent['currency_code'],
                    'pricing_profile_id'    => $parent['pricing_profile_id'],
                    'foreign_base_price'    => $parent['foreign_base_price'],
                    'calculated_toman_price'=> $parent['calculated_toman_price'],
                    'parent_pack_id'        => $parentPackId,
                    'status'                => 'active',
                ];
                $childId = $this->packRepo->create($childData);

                // کپی آیتم‌ها (اگر وجود دارد)
                if (!empty($child['items'])) {
                    $this->packRepo->addPackItemsBatch($childId, $child['items']);
                }

                $createdChildren[] = $this->packRepo->findById($childId);
            }

            // آرشیو والد — وضعیت 'split' و موجودی صفر
            $this->packRepo->update($parentPackId, [
                'status'           => 'split',
                'current_quantity' => 0,
            ]);

            // ثبت در لاگ
            $stmt = $this->db->prepare("
                INSERT INTO inventory_movements_log 
                    (pack_id, sku, warehouse_id, quantity_change, 
                     source_type, source_id, previous_qty, new_qty, created_at)
                VALUES 
                    (:packId, :sku, :whId, :change,
                     'pack_split', :sourceId, :prevQty, 0, NOW())
            ");
            $stmt->execute([
                ':packId'   => $parentPackId,
                ':sku'      => $parent['pack_uid'],
                ':whId'     => (int)$parent['warehouse_id'],
                ':change'   => -$parent['current_quantity'],
                ':sourceId' => 'SPLIT-' . $parentPackId,
                ':prevQty'  => $parent['current_quantity'],
            ]);

            $this->db->commit();

            return [
                'parent_pack_uid'   => $parent['pack_uid'],
                'parent_new_status' => 'split',
                'children_created'  => count($createdChildren),
                'children'          => $createdChildren,
            ];

        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * فروش تکی سریع از بسته (Action 1 — Quick Single Sale)
     * یک جفت خاص (سایز/رنگ) را بدون باز کردن کامل بسته کسر می‌کند.
     *
     * Smart Guard: بررسی انبار و ItemCode مانند sellWholePack
     * Auto-Sold: اگر current_quantity به صفر برسد، وضعیت → sold
     *
     * @param int    $packId  شناسه بسته
     * @param string $size    سایز مورد نظر
     * @param string $color   رنگ مورد نظر
     * @param int    $qty     تعداد (پیش‌فرض: ۱)
     * @return array نتیجه عملیات
     */
    public function deductSingleItem(int $packId, string $size, string $color, int $qty = 1): array {
        $this->db->beginTransaction();
        try {
            $pack = $this->packRepo->findById($packId);
            if (!$pack || $pack['status'] !== 'active') {
                throw new Exception("بسته فعال یافت نشد.");
            }
            if ($pack['current_quantity'] < $qty) {
                throw new Exception("موجودی بسته کافی نیست.");
            }

            // ── Smart Warehouse Guard ──
            $acctInfo = $this->getWarehouseAccountingInfo(
                (int)$pack['warehouse_id'],
                (int)($pack['bulk_product_id'] ?? $pack['product_id'] ?? 0)
            );
            $accountingWarning = null;
            if ($acctInfo['is_linked'] && !$acctInfo['has_item_code']) {
                $accountingWarning = 'انبار متصل به حسابداری ولی ItemCode ندارد. sync حسابداری skip شد.';
                error_log("[DEDUCT WARNING] Pack #{$packId}: {$accountingWarning}");
            }

            // کسر از bulk_pack_items (اگر وجود دارد)
            $items = $this->packRepo->getPackItems($packId);
            if (!empty($items)) {
                $deducted = $this->packRepo->deductPackItemQuantity($packId, $size, $color, $qty);
                if (!$deducted) {
                    throw new Exception("آیتم سایز {$size} رنگ {$color} با تعداد کافی در بسته یافت نشد.");
                }
            }

            // کسر از current_quantity بسته
            $success = $this->packRepo->decrementQuantity($packId, $qty, (int)$pack['version']);
            if (!$success) {
                throw new Exception("خطای همزمانی. لطفاً دوباره تلاش کنید.");
            }

            $newQty = $pack['current_quantity'] - $qty;

            // ── Auto-Status: اگر موجودی به صفر رسید → sold ──
            $updateData = [];
            if (!$pack['is_hybrid'] && !empty($items)) {
                $updateData['is_hybrid'] = 1;
            }
            if ($newQty <= 0) {
                $updateData['status'] = 'sold';
                error_log("[AUTO-SOLD] Pack #{$packId} (UID: {$pack['pack_uid']}): موجودی به صفر رسید → وضعیت sold.");
            }
            if (!empty($updateData)) {
                $this->packRepo->update($packId, $updateData);
            }

            // ثبت لاگ
            $stmt = $this->db->prepare("
                INSERT INTO inventory_movements_log 
                    (pack_id, sku, warehouse_id, quantity_change, 
                     source_type, source_id, previous_qty, new_qty, created_at)
                VALUES 
                    (:packId, :sku, :whId, :change,
                     'single_sale_from_pack', :sourceId, :prevQty, :newQty, NOW())
            ");
            $stmt->execute([
                ':packId'   => $packId,
                ':sku'      => $pack['pack_uid'],
                ':whId'     => (int)$pack['warehouse_id'],
                ':change'   => -$qty,
                ':sourceId' => "SINGLE-{$size}-{$color}",
                ':prevQty'  => $pack['current_quantity'],
                ':newQty'   => $newQty,
            ]);

            $this->db->commit();

            $response = [
                'pack_uid'       => $pack['pack_uid'],
                'deducted'       => "{$qty}x سایز {$size} رنگ {$color}",
                'new_quantity'   => $newQty,
                'auto_sold'      => ($newQty <= 0),
            ];
            if ($accountingWarning) {
                $response['accounting_warning'] = $accountingWarning;
            }
            return $response;

        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * لیست بسته‌ها با فیلتر
     */
    public function listPacks(array $filters = [], int $page = 1, int $perPage = 20): array {
        $offset = ($page - 1) * $perPage;
        $packs = $this->packRepo->findAll($filters, $perPage, $offset);
        $total = $this->packRepo->countAll($filters);

        return [
            'data' => $packs,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total_records' => $total,
                'total_pages' => ceil($total / $perPage),
            ],
        ];
    }

    /**
     * آمار انبار
     */
    public function getWarehouseStats(int $warehouseId): array {
        return $this->packRepo->getWarehouseStats($warehouseId);
    }

    /**
     * تولید بارکد/LPN هوشمند
     * فرمت: BRD-MOD-YYYYMMDD-RND (مثلاً SHIMA-IST-20260221-A3F)
     * 
     * @param string $prefix  پیشوند دستی (اختیاری)
     * @param int    $productId شناسه محصول (برای خواندن برند/مدل)
     * @return string
     */
    public function generatePackUid(string $prefix = '', ?int $productId = null, ?int $bulkProductId = null): string {
        $categoryCode = '';
        $categoryId = 0;
        $brandCode = '';
        $modelCode = '';
        $rule = '';

        try {
            if ($productId > 0) {
                $stmt = $this->db->prepare("
                    SELECT p.category_id, b.code AS brand_code, b.name AS brand_name, 
                           m.code AS model_code, m.name AS model_name,
                           c.sku_format_rule
                    FROM products p
                    LEFT JOIN brands b ON p.brand_id = b.id
                    LEFT JOIN models m ON p.model_id = m.id
                    LEFT JOIN categories c ON p.category_id = c.id
                    WHERE p.id = :pid LIMIT 1
                ");
                $stmt->execute([':pid' => $productId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
            } elseif ($bulkProductId > 0) {
                $stmt = $this->db->prepare("
                    SELECT bp.category_id, b.code AS brand_code, b.name AS brand_name, 
                           NULL AS model_code, NULL AS model_name,
                           c.sku_format_rule
                    FROM bulk_products bp
                    LEFT JOIN brands b ON bp.brand_id = b.id
                    LEFT JOIN categories c ON bp.category_id = c.id
                    WHERE bp.id = :bpid LIMIT 1
                ");
                $stmt->execute([':bpid' => $bulkProductId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
            }

            if (!empty($row)) {
                $categoryId = !empty($row['category_id']) ? (int)$row['category_id'] : 0;
                $brandCode = !empty($row['brand_code']) 
                    ? strtoupper($row['brand_code']) 
                    : strtoupper(substr($row['brand_name'] ?? 'BLK', 0, 3));
                
                $modelCode = !empty($row['model_code']) 
                    ? strtoupper($row['model_code']) 
                    : strtoupper(substr($row['model_name'] ?? '', 0, 3));

                $rule = $row['sku_format_rule'] ?? '{brand_code}-{model_code}-{size}';
            }
        } catch (Exception $e) {
            // fallback silently
        }

        if (!empty($prefix)) {
            $brandCode = strtoupper($prefix);
        }

        $datePart = date('Ymd');
        $random = strtoupper(substr(bin2hex(random_bytes(2)), 0, 3));

        // Parse JSON rule (با پشتیبانی از ارث‌بری از والد و کلید template)
        $decodedRule = null;
        if ($categoryId > 0) {
            require_once __DIR__ . '/SkuGeneratorService.php';
            $skuGen = new SkuGeneratorService($this->db);
            $decodedRule = $skuGen->getRuleForCategory($categoryId);
        }
        if (!is_array($decodedRule)) {
            $decodedRule = json_decode($rule, true);
        }
        if (is_array($decodedRule)) {
            $categoryCode = !empty($decodedRule['category_code']) ? strtoupper(trim((string)$decodedRule['category_code'])) : '';
            $ruleStr = $decodedRule['template'] ?? '{brand_code}-{model_code}-{size}';
        } else {
            $ruleStr = $rule;
        }

        // ساخت LPN با پشتیبانی از category_code (در صورت وجود در قانون دسته)
        $parts = [];
        if ($categoryCode !== '' && strpos($ruleStr, '{category_code}') !== false) {
            $parts[] = $categoryCode;
        }
        if (!empty($brandCode) && $brandCode !== 'BLK') $parts[] = $brandCode;
        if (!empty($modelCode)) $parts[] = $modelCode;
        
        if (empty($parts)) {
            $parts[] = 'BLK';
        } else {
            $parts[] = 'BOX';
        }

        $parts[] = $datePart;
        $parts[] = $random;

        return implode('-', $parts);
    }

    /**
     * ممیزی بسته — تمام تغییرات و فروش‌های تکی
     * 
     * @param int $packId شناسه بسته
     * @return array اطلاعات بسته + لیست کسرها
     */
    public function getPackAudit(int $packId): array {
        $pack = $this->packRepo->findById($packId);
        if (!$pack) {
            throw new Exception('بسته یافت نشد.');
        }

        $movements = $this->packRepo->getPackAuditMovements($packId);

        // پارس فروش‌های تکی
        $singleSales = array_filter($movements, fn($m) => $m['source_type'] === 'single_sale_from_pack');
        $deductedItems = [];
        foreach ($singleSales as $sale) {
            $parts = explode('-', $sale['source_id'] ?? '', 3);
            $deductedItems[] = [
                'size'     => $parts[1] ?? '?',
                'color'    => $parts[2] ?? '?',
                'quantity' => abs($sale['quantity_change']),
                'date'     => $sale['formatted_date'],
            ];
        }

        return [
            'pack_uid'         => $pack['pack_uid'],
            'brand'            => $pack['brand_name'] ?? null,
            'model'            => $pack['model_name'] ?? null,
            'initial_quantity' => $pack['initial_quantity'],
            'current_quantity' => $pack['current_quantity'],
            'is_hybrid'        => $pack['is_hybrid'],
            'total_deducted'   => count($deductedItems),
            'deducted_items'   => $deductedItems,
            'all_movements'    => $movements,
        ];
    }

    /**
     * گزارش موجودی بسته‌ای vs تکی
     * @param int|null $warehouseId فیلتر انبار
     * @return array
     */
    public function getInventoryReport(?int $warehouseId = null): array {
        return $this->packRepo->getInventoryReport($warehouseId);
    }
}
?>
