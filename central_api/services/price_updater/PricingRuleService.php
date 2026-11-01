<?php
/**
 * ===================================================================
 * Smart Price Updater - Pricing Rule Service
 * ===================================================================
 * سرویس مدیریت سلسله‌مراتبی قوانین قیمت‌گذاری
 * Category -> Brand in Category -> Model Override
 * 
 * ویژگی‌ها:
 * ۱. ارث‌بری آبشاری قوانین (مدل > برند در دسته‌بندی > دسته‌بندی > پیش‌فرض سیستم)
 * ۲. پشتیبانی از مدل‌های مختلف محاسبه قیمت (درصدی، ثابت، ترکیبی)
 * ۳. تبدیل خودکار واحد ارز (ریال تامین‌کننده به تومان سیستم) و رندسازی
 * ۴. طراحی ماژولار و سازگار با MCP Server
 */

namespace Services\PriceUpdater;

use PDO;
use Exception;

class PricingRuleService {
    private PDO $db;
    private Logger $logger;

    public function __construct(PDO $db, ?Logger $logger = null) {
        $this->db = $db;
        $this->logger = $logger ?? new Logger($db);
    }

    /**
     * واکشی موثرترین قانون برای یک مدل، برند یا دسته‌بندی با رعایت اولویت ارث‌بری
     *
     * @param int|null $categoryId شناسه دسته‌بندی
     * @param int|null $brandId شناسه برند
     * @param int|null $modelId شناسه مدل
     * @return array قانون نهایی با منبع قانون
     */
    public function resolveRule(?int $categoryId, ?int $brandId, ?int $modelId = null): array {
        // ۱. تلاش برای یافتن استثنای سطح مدل
        if ($modelId !== null) {
            $stmt = $this->db->prepare("
                SELECT * FROM category_brand_pricing_rules 
                WHERE model_id = ? 
                LIMIT 1
            ");
            $stmt->execute([$modelId]);
            $rule = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($rule) {
                $rule['source_level'] = 'model_override';
                return $rule;
            }
        }

        // ۲. تلاش برای یافتن قانون برند در این دسته‌بندی
        if ($categoryId !== null && $brandId !== null) {
            $stmt = $this->db->prepare("
                SELECT * FROM category_brand_pricing_rules 
                WHERE category_id = ? AND brand_id = ? AND model_id IS NULL 
                LIMIT 1
            ");
            $stmt->execute([$categoryId, $brandId]);
            $rule = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($rule) {
                $rule['source_level'] = 'category_brand';
                return $rule;
            }
        }

        // ۳. تلاش برای یافتن قانون مستقل برند (اگر در هر دسته‌بندی دیگری بود)
        if ($brandId !== null) {
            $stmt = $this->db->prepare("
                SELECT * FROM category_brand_pricing_rules 
                WHERE brand_id = ? AND model_id IS NULL 
                LIMIT 1
            ");
            $stmt->execute([$brandId]);
            $rule = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($rule) {
                $rule['source_level'] = 'brand_default';
                return $rule;
            }
        }

        // ۴. تلاش برای یافتن قانون پیش‌فرض دسته‌بندی
        if ($categoryId !== null) {
            $stmt = $this->db->prepare("
                SELECT * FROM category_brand_pricing_rules 
                WHERE category_id = ? AND brand_id IS NULL AND model_id IS NULL 
                LIMIT 1
            ");
            $stmt->execute([$categoryId]);
            $rule = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($rule) {
                $rule['source_level'] = 'category_default';
                return $rule;
            }
        }

        // ۵. پیش‌فرض سراسری سیستم در جدول
        $stmt = $this->db->query("
            SELECT * FROM category_brand_pricing_rules 
            WHERE category_id IS NULL AND brand_id IS NULL AND model_id IS NULL 
            LIMIT 1
        ");
        $rule = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
        if ($rule) {
            $rule['source_level'] = 'global_system';
            return $rule;
        }

        // ۶. پیش‌فرض درون‌کد (Fallback نهایی)
        return [
            'id' => 0,
            'category_id' => $categoryId,
            'brand_id' => $brandId,
            'model_id' => $modelId,
            'pricing_model' => 'percentage_markup',
            'default_profit_percent' => 80.00,
            'fixed_markup_amount' => 0.00,
            'rounding_rule' => 'ceil_1000',
            'price_unit' => 'rial',
            'source_level' => 'hardcoded_fallback'
        ];
    }

    /**
     * محاسبه دقیق قیمت خرید (تومان) و قیمت فروش بر اساس قانون
     *
     * @param float $supplierRawPrice قیمت در واحد ارسالی کارخانه
     * @param array $rule قانون قیمت‌گذاری استخراج شده
     * @param float|null $overrideProfitPercent در صورتی که کاربر در فرم درصد خاصی تنظیم کند
     * @return array
     */
    public function calculatePrices(float $supplierRawPrice, array $rule, ?float $overrideProfitPercent = null, ?string $overridePriceUnit = null): array {
        $priceUnit = !empty($overridePriceUnit) ? $overridePriceUnit : ($rule['price_unit'] ?? 'rial');
        $pricingModel = $rule['pricing_model'] ?? 'percentage_markup';
        $profitPercent = $overrideProfitPercent ?? (float)($rule['default_profit_percent'] ?? 80.00);
        $fixedMarkup = (float)($rule['fixed_markup_amount'] ?? 0.00);
        $roundingRule = $rule['rounding_rule'] ?? 'ceil_1000';

        // ۱. تبدیل به تومان سیستم
        $purchasePriceToman = ($priceUnit === 'rial') ? ($supplierRawPrice / 10.0) : $supplierRawPrice;

        // ۲. محاسبه اولیه قیمت فروش
        $sellingPriceRaw = $purchasePriceToman;
        switch ($pricingModel) {
            case 'fixed_markup':
                $sellingPriceRaw = $purchasePriceToman + $fixedMarkup;
                break;
            case 'percentage_plus_fixed':
                $sellingPriceRaw = $purchasePriceToman + ($purchasePriceToman * ($profitPercent / 100.0)) + $fixedMarkup;
                break;
            case 'competitive_floor':
            case 'percentage_markup':
            default:
                $sellingPriceRaw = $purchasePriceToman + ($purchasePriceToman * ($profitPercent / 100.0));
                break;
        }

        // ۳. اعمال قانون رندسازی
        $finalSellingPrice = $sellingPriceRaw;
        switch ($roundingRule) {
            case 'ceil_5000':
                $finalSellingPrice = ceil($sellingPriceRaw / 5000.0) * 5000.0;
                break;
            case 'ceil_10000':
                $finalSellingPrice = ceil($sellingPriceRaw / 10000.0) * 10000.0;
                break;
            case 'none':
                $finalSellingPrice = round($sellingPriceRaw);
                break;
            case 'ceil_1000':
            default:
                $finalSellingPrice = ceil($sellingPriceRaw / 1000.0) * 1000.0;
                break;
        }

        $profitToman = $finalSellingPrice - $purchasePriceToman;
        $effectiveMarginPercent = ($purchasePriceToman > 0) ? round(($profitToman / $purchasePriceToman) * 100, 2) : 0;

        return [
            'raw_supplier_price' => $supplierRawPrice,
            'price_unit' => $priceUnit,
            'purchase_price_toman' => (float)$purchasePriceToman,
            'selling_price_toman' => (float)$finalSellingPrice,
            'profit_toman' => (float)$profitToman,
            'profit_percent' => $effectiveMarginPercent,
            'applied_rule' => $rule
        ];
    }

    /**
     * ذخیره یا بروزرسانی قانون قیمت‌گذاری
     *
     * @param array $data
     * @return int شناسه رکورد ذخیره شده
     */
    public function saveRule(array $data): int {
        $existingId = !empty($data['id']) ? (int)$data['id'] : null;
        $categoryId = !empty($data['category_id']) ? (int)$data['category_id'] : null;
        $brandId = !empty($data['brand_id']) ? (int)$data['brand_id'] : null;
        $modelId = !empty($data['model_id']) ? (int)$data['model_id'] : null;
        $pricingModel = $data['pricing_model'] ?? 'percentage_markup';
        $defaultProfit = (float)($data['default_profit_percent'] ?? 80.00);
        $fixedMarkup = (float)($data['fixed_markup_amount'] ?? 0.00);
        $roundingRule = $data['rounding_rule'] ?? 'ceil_1000';
        $priceUnit = $data['price_unit'] ?? 'rial';
        $notes = $data['notes'] ?? '';

        // اگر شناسه داده نشده بود اما برای این برند قبلاً قانونی ثبت شده بود، همان را آپدیت می‌کنیم
        if (!$existingId && $brandId !== null && $modelId === null) {
            $stmtEx = $this->db->prepare("SELECT id FROM category_brand_pricing_rules WHERE brand_id = ? AND model_id IS NULL LIMIT 1");
            $stmtEx->execute([$brandId]);
            $foundId = $stmtEx->fetchColumn();
            if ($foundId) {
                $existingId = (int)$foundId;
            }
        }

        if ($existingId) {
            $stmtUp = $this->db->prepare("
                UPDATE category_brand_pricing_rules 
                SET category_id = COALESCE(?, category_id),
                    pricing_model = ?,
                    default_profit_percent = ?,
                    fixed_markup_amount = ?,
                    rounding_rule = ?,
                    price_unit = ?,
                    notes = IF(? != '', ?, notes),
                    updated_at = CURRENT_TIMESTAMP
                WHERE id = ?
            ");
            $stmtUp->execute([$categoryId, $pricingModel, $defaultProfit, $fixedMarkup, $roundingRule, $priceUnit, $notes, $notes, $existingId]);
            $this->logger->logInfo("Pricing rule updated successfully", ['rule_id' => $existingId, 'brand_id' => $brandId]);
            return $existingId;
        }

        $sql = "
            INSERT INTO category_brand_pricing_rules 
            (category_id, brand_id, model_id, pricing_model, default_profit_percent, fixed_markup_amount, rounding_rule, price_unit, notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$categoryId, $brandId, $modelId, $pricingModel, $defaultProfit, $fixedMarkup, $roundingRule, $priceUnit, $notes]);

        $id = (int)$this->db->lastInsertId();
        $this->logger->logInfo("Pricing rule saved successfully", ['category_id' => $categoryId, 'brand_id' => $brandId, 'model_id' => $modelId]);
        return $id;
    }

    /**
     * دریافت لیست تمام قوانین ثبت شده با نام دسته‌بندی و برند
     */
    public function getAllRules(): array {
        $sql = "
            SELECT 
                r.*,
                c.name as category_name,
                b.name as brand_name,
                m.name as model_name
            FROM category_brand_pricing_rules r
            LEFT JOIN categories c ON r.category_id = c.id
            LEFT JOIN brands b ON r.brand_id = b.id
            LEFT JOIN models m ON r.model_id = m.id
            ORDER BY 
                (r.category_id IS NOT NULL) DESC,
                (r.brand_id IS NOT NULL) DESC,
                (r.model_id IS NOT NULL) DESC,
                r.id ASC
        ";
        $stmt = $this->db->query($sql);
        return $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }
}
