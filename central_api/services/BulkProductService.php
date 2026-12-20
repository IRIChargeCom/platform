<?php
/**
 * BulkProductService - منطق کسب‌وکار محصولات عمده.
 * محصولات عمده به صف وردپرس اضافه نمی‌شوند و در سایت وردپرس جدا نگه داشته می‌شوند.
 */
require_once __DIR__ . '/../repositories/BulkProductRepository.php';
require_once __DIR__ . '/../repositories/ProductRepository.php';
require_once __DIR__ . '/../models/BulkProduct.php';
require_once __DIR__ . '/SkuGeneratorService.php';

class BulkProductService {
    private PDO $db;
    private BulkProductRepository $bulkProductRepository;
    private ProductRepository $productRepository;
    private SkuGeneratorService $skuGeneratorService;

    public function __construct($db) {
        $this->db = $db;
        $this->bulkProductRepository = new BulkProductRepository($db);
        $this->productRepository = new ProductRepository($db);
        $this->skuGeneratorService = new SkuGeneratorService($db);
    }

    /**
     * لیست محصولات عمده با فیلتر و صفحه‌بندی.
     * اگر with_computed_single_price=true باشد، برای هر رکورد فیلد computed_single_unit_price اضافه می‌شود (بر اساس percent/fixed).
     */
    public function list(array $filters = [], int $limit = 100, int $offset = 0, bool $with_computed_single_price = false): array {
        $rows = $this->bulkProductRepository->list($filters, $limit, $offset);
        if ($with_computed_single_price) {
            foreach ($rows as &$row) {
                $row['computed_single_unit_price'] = $this->computeSingleUnitPrice(
                    (float)($row['wholesale_selling_price'] ?? 0),
                    $row['single_price_type'] ?? null,
                    isset($row['single_price_value']) ? (float)$row['single_price_value'] : null
                );
            }
            unset($row);
        }
        return $rows;
    }

    /**
     * محاسبه قیمت واحد تک از عمده: percent = درصد روی قیمت عمده؛ fixed = مبلغ ثابت اضافه روی قیمت عمده.
     */
    public function computeSingleUnitPrice(float $wholesalePrice, ?string $type, ?float $value): ?float {
        if ($type === null || $value === null || $wholesalePrice <= 0) {
            return null;
        }
        if ($type === 'percent') {
            return round($wholesalePrice * (1 + $value / 100), 2);
        }
        if ($type === 'fixed') {
            return round($wholesalePrice + $value, 2);
        }
        return null;
    }

    /**
     * محصولات عمده در انتظار همگام‌سازی با حسابداری (بدون ارسال به وردپرس)
     */
    public function getBulkProductsForSync(int $limit = 100): array {
        return $this->bulkProductRepository->findPendingSync($limit);
    }

    public function updateBulkSyncStatus(int $id, ?int $itemCode, string $status): bool {
        return $this->bulkProductRepository->updateSyncStatusAndItemCode($id, $itemCode, $status);
    }

    /**
     * ایجاد یا به‌روزرسانی محصول عمده.
     * product_id اختیاری است: اگر مقدار داشته باشد باید والد در products وجود داشته باشد (محصول مرتبط با تکی)؛ اگر null باشد محصول فقط عمده است.
     */
    public function createOrUpdate(BulkProduct $bulk): array {
        if (empty($bulk->name)) {
            return ['success' => false, 'error' => 'فیلد نام الزامی است.'];
        }

        if (empty($bulk->sku)) {
            $bulk->sku = $this->generateBulkSku($bulk);
        }

        if ($bulk->product_id !== null && $bulk->product_id !== 0) {
            $parent = $this->productRepository->findById($bulk->product_id);
            if (!$parent) {
                return ['success' => false, 'error' => 'محصول والد یافت نشد.'];
            }
        } else {
            $bulk->product_id = null;
        }

        $existing = $this->bulkProductRepository->findBySku($bulk->sku);
        if ($existing && (int)($existing['id']) !== (int)$bulk->id) {
            return ['success' => false, 'error' => 'این sku قبلاً برای محصول عمده دیگری ثبت شده است.'];
        }

        $bulk->sync_status = !empty($bulk->ItemCode) ? 'SYNCED' : 'PENDING_SYNC';

        $ok = $this->bulkProductRepository->createOrUpdate($bulk);
        if (!$ok) {
            return ['success' => false, 'error' => 'خطا در ذخیره محصول عمده.'];
        }
        if (!$bulk->id) {
            $bulk->id = (int)$this->db->lastInsertId();
        }
        return ['success' => true, 'id' => $bulk->id, 'sku' => $bulk->sku];
    }

    public function getById(int $id): ?array {
        return $this->bulkProductRepository->findById($id);
    }

    public function getBySku(string $sku): ?array {
        return $this->bulkProductRepository->findBySku($sku);
    }

    public function delete(int $id): bool {
        return $this->bulkProductRepository->delete($id);
    }

    /**
     * تولید خودکار SKU برای محصول عمده بر اساس فرمول دسته‌بندی
     */
    private function generateBulkSku(BulkProduct $bulk): string {
        $categoryCode = '';
        $brandCode = 'BLK';
        $modelCode = '00';
        $categoryId = (int)($bulk->category_id ?? 0);
        $ruleTemplate = '{brand_code}-{model_code}-{size}';

        try {
            if ($bulk->product_id > 0) {
                // استخراج از محصول والد
                $stmt = $this->db->prepare("
                    SELECT p.category_id, b.code AS brand_code, m.code AS model_code, c.sku_format_rule
                    FROM products p
                    LEFT JOIN brands b ON p.brand_id = b.id
                    LEFT JOIN models m ON p.model_id = m.id
                    LEFT JOIN categories c ON p.category_id = c.id
                    WHERE p.id = :pid LIMIT 1
                ");
                $stmt->execute([':pid' => $bulk->product_id]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!empty($row['category_id'])) {
                    $categoryId = (int)$row['category_id'];
                }
            } elseif ($bulk->category_id > 0) {
                // محصول عمده مستقل
                $stmt = $this->db->prepare("
                    SELECT b.code AS brand_code, NULL AS model_code, c.sku_format_rule
                    FROM categories c
                    LEFT JOIN brands b ON b.id = :bid
                    WHERE c.id = :cid LIMIT 1
                ");
                $stmt->execute([':cid' => $bulk->category_id, ':bid' => $bulk->brand_id ?: 0]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
            }

            if (!empty($row)) {
                if (!empty($row['brand_code'])) $brandCode = strtoupper($row['brand_code']);
                if (!empty($row['model_code'])) $modelCode = strtoupper($row['model_code']);
            }

            // دریافت قانون با پشتیبانی از ارث‌بری از والد از طریق SkuGeneratorService
            $rule = ($categoryId > 0) ? $this->skuGeneratorService->getRuleForCategory($categoryId) : null;
            if (is_array($rule)) {
                if (!empty($rule['category_code'])) {
                    $categoryCode = strtoupper(trim((string)$rule['category_code']));
                }
                if (!empty($rule['template'])) {
                    $ruleTemplate = (string)$rule['template'];
                }
            } elseif (!empty($row['sku_format_rule'])) {
                $decoded = json_decode($row['sku_format_rule'], true);
                if (is_array($decoded)) {
                    if (!empty($decoded['category_code'])) {
                        $categoryCode = strtoupper(trim((string)$decoded['category_code']));
                    }
                    if (!empty($decoded['template'])) {
                        $ruleTemplate = (string)$decoded['template'];
                    }
                } elseif (is_string($row['sku_format_rule'])) {
                    $ruleTemplate = $row['sku_format_rule'];
                }
            }
        } catch (Exception $e) {
            // fallback silently
        }

        // جایگذاری در الگو مطابق SkuGeneratorService
        $sku = str_replace('{category_code}', $categoryCode, $ruleTemplate);
        $sku = str_replace('{brand_code}', $brandCode, $sku);
        $sku = str_replace('{model_code}', $modelCode, $sku);
        $sku = str_replace('{color_code}', 'BLK', $sku);
        $sku = str_replace('{size}', 'BULK', $sku);

        $sku = $this->skuGeneratorService->normalizeAndValidateSku($sku);

        // اطمینان از قرار داشتن پسوند BULK
        if (strpos($sku, 'BULK') === false) {
            $sku .= '-BULK';
        }

        // اطمینان از یکتا بودن کد
        $baseSku = $sku;
        $counter = 1;
        while ($this->bulkProductRepository->findBySku($sku)) {
            $sku = $baseSku . '-' . str_pad((string)$counter, 2, '0', STR_PAD_LEFT);
            $counter++;
        }

        return $sku;
    }
}
?>
