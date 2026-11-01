<?php
/**
 * ===================================================================
 * Smart Price Updater - Price Matcher Engine
 * ===================================================================
 * هسته تطبیق هوشمند لیست قیمت تامین‌کننده با محصولات پایگاه داده پاچین
 * 
 * ویژگی‌ها:
 * ۱. تطبیق هوشمند نام‌ها با اعمال جدول مپینگ برند (مردانه -> ""، زنانه -> "میانه"...)
 * ۲. شناسایی والدهای ترکیبی (Mixed Parents) و تعیین خودکار بازه سایزهای مجاز
 * ۳. کشف تداخل سایزهای مشترک (مثل ۴۰-۴۱) با قیمت‌های خرید متفاوت
 * ۴. شناسایی مدل‌های حذف‌شده (موجود در دیتابیس ولی غایب در لیست جدید)
 * ۵. محاسبه قیمت‌های جدید فروش و تحلیل آماری تغییرات (بیشترین/کمترین نوسان)
 * ۶. کاملاً مستقل و آماده تبدیل به ابزار MCP
 */

namespace Services\PriceUpdater;

use PDO;
use Exception;

class PriceMatcherEngine {
    private PDO $db;
    private PricingRuleService $ruleService;
    private MappingService $mappingService;
    private Logger $logger;

    public function __construct(
        PDO $db, 
        ?PricingRuleService $ruleService = null, 
        ?MappingService $mappingService = null, 
        ?Logger $logger = null
    ) {
        $this->db = $db;
        $this->logger = $logger ?? new Logger($db);
        $this->ruleService = $ruleService ?? new PricingRuleService($db, $this->logger);
        $this->mappingService = $mappingService ?? new MappingService($db, $this->logger);
    }

    /**
     * اجرای موتور تطبیق و تولید پیش‌نمایش جامع تغییرات
     *
     * @param array $extractedItems ردیف‌های خام استخراج شده از فایل
     * @param int $brandId شناسه برند
     * @param int|null $categoryId شناسه دسته‌بندی
     * @param float|null $overrideProfitPercent درصد سود دستی تنظیمی در UI
     * @return array
     */
    public function matchAndPreview(
        array $extractedItems, 
        int $brandId, 
        ?int $categoryId = null, 
        ?float $overrideProfitPercent = null
    ): array {
        // ۱. واکشی مپینگ‌های این برند
        $mappings = $this->mappingService->getMappingsForBrand($brandId);

        // ۲. واکشی تنظیمات اختصاصی سایزهای ذخیره شده (Overrides)
        $overrides = $this->mappingService->getModelSizeOverrides($brandId);
        $overridesByKey = [];
        foreach ($overrides as $ov) {
            $key = $ov['model_id'] . '_' . trim($ov['supplier_term']);
            $overridesByKey[$key] = $ov;
        }

        // واکشی کدهای اختصاصی متصل شده این تامین‌کننده (مخصوص پاپا)
        $supplierCodes = $this->mappingService->getSupplierCodes($brandId);
        $supplierCodesByCode = [];
        foreach ($supplierCodes as $sc) {
            $codeKey = strtoupper(trim($sc['supplier_code']));
            $supplierCodesByCode[$codeKey] = $sc;
        }

        // ۳. واکشی مدل‌های این برند در دیتابیس
        $stmtModels = $this->db->prepare("SELECT id, name, code FROM models WHERE brand_id = ?");
        $stmtModels->execute([$brandId]);
        $dbModels = $stmtModels->fetchAll(PDO::FETCH_ASSOC);

        // ساخت اندیس برای جستجوی سریع مدل‌ها بر اساس نام نرمال‌شده
        $modelsByNormalizedName = [];
        foreach ($dbModels as $m) {
            $norm = $this->normalizePersianText($m['name']);
            $modelsByNormalizedName[$norm] = $m;
        }

        // ۴. واکشی متغیرهای محصولات این برند به همراه قیمت‌های فعلی
        $stmtVariants = $this->db->prepare("
            SELECT 
                pv.sku,
                pv.full_name,
                pv.size,
                pv.age_group,
                pv.purchase_price,
                pv.base_selling_price,
                p.id as product_id,
                p.model_id,
                m.name as model_name
            FROM product_variants pv
            JOIN products p ON pv.product_id = p.id
            JOIN models m ON p.model_id = m.id
            WHERE p.brand_id = ?
        ");
        $stmtVariants->execute([$brandId]);
        $dbVariants = $stmtVariants->fetchAll(PDO::FETCH_ASSOC);

        // گروه‌بندی متغیرها بر اساس model_id
        $variantsByModelId = [];
        foreach ($dbVariants as $v) {
            $variantsByModelId[$v['model_id']][] = $v;
        }

        // ۵. پردازش ردیف‌به‌ردیف آیتم‌های استخراج‌شده
        $matchedItems = [];
        $unmatchedItems = [];
        $touchedModelIds = [];
        $sizeClaimsByModel = []; // جهت رهگیری تداخل سایزها

        foreach ($extractedItems as $index => $item) {
            $rawName = $item['name'] ?? $item['raw_name'] ?? '';
            $rawPrice = (float)($item['raw_price'] ?? 0);
            $itemSupplierCode = !empty($item['code']) ? strtoupper(trim($item['code'])) : '';

            if ($rawPrice <= 0 || empty($rawName)) {
                continue;
            }

            // الف) تحلیل واژگان تامین‌کننده در نام آیتم
            $termAnalysis = $this->analyzeSupplierTerms($rawName, $mappings);
            $baseName = $termAnalysis['base_name'];
            $detectedTerm = $termAnalysis['detected_term'];
            $targetPachinName = $termAnalysis['target_pachin_name'];
            $targetAgeGroup = $termAnalysis['age_group'];
            $sizeMin = $termAnalysis['size_min'];
            $sizeMax = $termAnalysis['size_max'];

            // ب) جستجوی مدل در دیتابیس
            $matchedModel = null;
            $matchConfidence = 0; // 0 to 100
            $matchedBySupplierCode = false;

            // ۱) تطابق مستقیم با کد اختصاصی تامین‌کننده (پاپا)
            if (!empty($itemSupplierCode) && isset($supplierCodesByCode[$itemSupplierCode])) {
                $scInfo = $supplierCodesByCode[$itemSupplierCode];
                $matchedModel = [
                    'id' => $scInfo['model_id'],
                    'name' => $scInfo['model_name'],
                    'code' => $scInfo['model_code']
                ];
                $matchConfidence = 99;
                $matchedBySupplierCode = true;
            }

            // ۲) تطابق با نام هدف پاچین (اگر با کد وصل نبود)
            if (!$matchedModel) {
                $normTarget = $this->normalizePersianText($targetPachinName);
                if (isset($modelsByNormalizedName[$normTarget])) {
                    $matchedModel = $modelsByNormalizedName[$normTarget];
                    $matchConfidence = 100;
                } 
                // ۳) تطابق دقیق با نام پایه
                elseif (isset($modelsByNormalizedName[$this->normalizePersianText($baseName)])) {
                    $matchedModel = $modelsByNormalizedName[$this->normalizePersianText($baseName)];
                    $matchConfidence = 90;
                } 
                // ۴) جستجوی فازی / زیررشته
                else {
                    foreach ($modelsByNormalizedName as $mNorm => $mObj) {
                        if (strpos($mNorm, $normTarget) !== false || strpos($normTarget, $mNorm) !== false) {
                            $matchedModel = $mObj;
                            $matchConfidence = 75;
                            break;
                        }
                    }
                }
            }

            // اگر مدل پیدا نشد
            if (!$matchedModel) {
                $unmatchedItems[] = [
                    'index' => $index,
                    'extracted_name' => $rawName,
                    'supplier_code' => $itemSupplierCode,
                    'has_unbound_code' => !empty($itemSupplierCode),
                    'raw_price' => $rawPrice,
                    'suggested_base_name' => $baseName,
                    'detected_term' => $detectedTerm,
                    'page' => $item['page'] ?? 1,
                    'status' => 'not_found'
                ];
                continue;
            }

            $modelId = (int)$matchedModel['id'];
            $touchedModelIds[$modelId] = true;

            // ج) واکشی و محاسبه قانون قیمت‌گذاری اختصاصی برای این مدل
            $rule = $this->ruleService->resolveRule($categoryId, $brandId, $modelId);
            $calculatedPrices = $this->ruleService->calculatePrices($rawPrice, $rule, $overrideProfitPercent);

            // د) بررسی ساختار مدل (آیا والد ترکیبی است؟)
            $structure = $this->mappingService->inspectModelStructure($modelId);
            $isMixedParent = $structure['is_mixed'];

            // ه) تعیین متغیرها و سایزهای مشمول این ردیف
            $modelVariants = $variantsByModelId[$modelId] ?? [];
            $applicableVariants = [];
            $applicableSizes = [];

            // ۱. بررسی Override قبلی
            $overrideKey = $modelId . '_' . $detectedTerm;
            $hasOverride = isset($overridesByKey[$overrideKey]);
            $overrideSizes = $hasOverride ? ($overridesByKey[$overrideKey]['size_filter_array'] ?? []) : [];
            $conflictResolution = $hasOverride ? ($overridesByKey[$overrideKey]['conflict_resolution'] ?? 'manual') : 'manual';

            foreach ($modelVariants as $variant) {
                $vSize = (string)($variant['size'] ?? '');
                $includeVariant = false;

                if ($hasOverride && !empty($overrideSizes)) {
                    // اگر تنظیم دستی قبلاً ذخیره شده باشد، اولویت اول دارد
                    $includeVariant = in_array($vSize, $overrideSizes);
                } elseif ($isMixedParent && ($sizeMin !== null || $sizeMax !== null)) {
                    // اگر والد ترکیبی باشد و رنج سایز مشخص باشد
                    $numSize = $this->extractNumericSize($vSize);
                    if ($numSize !== null) {
                        $includeVariant = true;
                        if ($sizeMin !== null && $numSize < $sizeMin) $includeVariant = false;
                        if ($sizeMax !== null && $numSize > $sizeMax) $includeVariant = false;
                    } else {
                        $includeVariant = true;
                    }
                } else {
                    // والد عادی (تمام سایزها)
                    $includeVariant = true;
                }

                if ($includeVariant) {
                    $applicableVariants[] = $variant;
                    $applicableSizes[] = $vSize;

                    // ثبت ادعای سایز جهت کشف تداخل
                    if (!isset($sizeClaimsByModel[$modelId][$vSize])) {
                        $sizeClaimsByModel[$modelId][$vSize] = [];
                    }
                    $sizeClaimsByModel[$modelId][$vSize][] = [
                        'item_index' => $index,
                        'supplier_term' => $detectedTerm,
                        'raw_name' => $rawName,
                        'purchase_price_toman' => $calculatedPrices['purchase_price_toman']
                    ];
                }
            }

            // مقایسه میانگین قیمت فعلی با قیمت جدید
            $currentPurchase = !empty($applicableVariants) ? (float)$applicableVariants[0]['purchase_price'] : 0;
            $currentSelling = !empty($applicableVariants) ? (float)$applicableVariants[0]['base_selling_price'] : 0;
            $changePercent = ($currentPurchase > 0) ? round((($calculatedPrices['purchase_price_toman'] - $currentPurchase) / $currentPurchase) * 100, 1) : 0;

            $matchedItems[] = [
                'index' => $index,
                'extracted_name' => $rawName,
                'supplier_code' => $itemSupplierCode,
                'matched_by_code' => $matchedBySupplierCode,
                'detected_term' => $detectedTerm,
                'model_id' => $modelId,
                'model_name' => $matchedModel['name'],
                'model_code' => $matchedModel['code'],
                'confidence' => $matchConfidence,
                'is_mixed_parent' => $isMixedParent,
                'mixed_reason' => $structure['reason'],
                'all_model_sizes' => $structure['sizes'],
                'selected_sizes' => array_values(array_unique($applicableSizes)),
                'has_saved_override' => $hasOverride,
                'conflict_resolution' => $conflictResolution,
                'current_purchase_price' => $currentPurchase,
                'current_selling_price' => $currentSelling,
                'new_purchase_price' => $calculatedPrices['purchase_price_toman'],
                'new_selling_price' => $calculatedPrices['selling_price_toman'],
                'change_percent' => $changePercent,
                'profit_percent' => $calculatedPrices['profit_percent'],
                'variants_count' => count($applicableVariants),
                'variants' => array_map(function($v) {
                    return [
                        'sku' => $v['sku'],
                        'size' => $v['size'],
                        'full_name' => $v['full_name'],
                        'old_purchase' => (float)$v['purchase_price'],
                        'old_selling' => (float)$v['base_selling_price']
                    ];
                }, $applicableVariants),
                'has_conflict' => false, // در گام بعدی پر می‌شود
                'conflict_details' => null
            ];
        }

        // ۶. بررسی و علامت‌گذاری تداخل سایزها (Conflict Detection)
        $conflictCount = 0;
        foreach ($sizeClaimsByModel as $mId => $sizesMap) {
            foreach ($sizesMap as $sz => $claims) {
                if (count($claims) > 1) {
                    // چند ردیف متفاوت برای یک سایز در این مدل ادعای قیمت کرده‌اند!
                    $prices = array_unique(array_column($claims, 'purchase_price_toman'));
                    if (count($prices) > 1) {
                        $conflictCount++;
                        // علامت‌گذاری در تمام ردیف‌های مربوطه
                        foreach ($claims as $claim) {
                            $itemIdx = $claim['item_index'];
                            foreach ($matchedItems as &$mItem) {
                                if ($mItem['index'] === $itemIdx) {
                                    $mItem['has_conflict'] = true;
                                    $mItem['conflict_details'][] = [
                                        'conflicting_size' => $sz,
                                        'claims' => $claims
                                    ];
                                }
                            }
                        }
                    }
                }
            }
        }

        // ۷. شناسایی مدل‌های حذف‌شده (موجود در دیتابیس ولی در لیست جدید غایب)
        $removedModels = [];
        foreach ($dbModels as $dbM) {
            $mId = (int)$dbM['id'];
            if (!isset($touchedModelIds[$mId])) {
                $mVariants = $variantsByModelId[$mId] ?? [];
                $firstVar = !empty($mVariants) ? $mVariants[0] : null;
                $removedModels[] = [
                    'model_id' => $mId,
                    'name' => $dbM['name'],
                    'code' => $dbM['code'],
                    'variants_count' => count($mVariants),
                    'current_purchase_price' => $firstVar ? (float)$firstVar['purchase_price'] : 0,
                    'current_selling_price' => $firstVar ? (float)$firstVar['base_selling_price'] : 0
                ];
            }
        }

        // ۸. اولویت‌بندی نمایش (ردیف‌های تداخل‌دار، متصل به کد یا دارای وضعیت خاص به ابتدای جدول منتقل می‌شوند)
        usort($matchedItems, function($a, $b) {
            if ($a['has_conflict'] !== $b['has_conflict']) {
                return $b['has_conflict'] <=> $a['has_conflict'];
            }
            if ($a['matched_by_code'] !== $b['matched_by_code']) {
                return $b['matched_by_code'] <=> $a['matched_by_code'];
            }
            if ($a['is_mixed_parent'] !== $b['is_mixed_parent']) {
                return $b['is_mixed_parent'] <=> $a['is_mixed_parent'];
            }
            return 0;
        });

        // ردیف‌های شناسایی‌نشده: مواردی که کد اختصاصی کارخانه دارند ابتدا نمایش داده شوند
        usort($unmatchedItems, function($a, $b) {
            $hasCodeA = !empty($a['supplier_code']) ? 1 : 0;
            $hasCodeB = !empty($b['supplier_code']) ? 1 : 0;
            return $hasCodeB <=> $hasCodeA;
        });

        // ۹. آمار و خلاصه تغییرات
        $increases = array_filter($matchedItems, fn($i) => $i['change_percent'] > 0);
        $decreases = array_filter($matchedItems, fn($i) => $i['change_percent'] < 0);
        $unchanged = array_filter($matchedItems, fn($i) => $i['change_percent'] == 0 && $i['current_purchase_price'] > 0);

        usort($increases, fn($a, $b) => $b['change_percent'] <=> $a['change_percent']);
        usort($decreases, fn($a, $b) => $a['change_percent'] <=> $b['change_percent']);

        return [
            'success' => true,
            'brand_id' => $brandId,
            'category_id' => $categoryId,
            'stats' => [
                'total_extracted' => count($extractedItems),
                'matched_count' => count($matchedItems),
                'unmatched_count' => count($unmatchedItems),
                'removed_models_count' => count($removedModels),
                'conflict_count' => $conflictCount,
                'unchanged_count' => count($unchanged),
                'max_increase' => !empty($increases) ? $increases[0] : null,
                'max_decrease' => !empty($decreases) ? $decreases[0] : null
            ],
            'matched_items' => $matchedItems,
            'unmatched_items' => $unmatchedItems,
            'removed_models' => $removedModels
        ];
    }

    /**
     * تحلیل نام و استخراج واژگان کلیدی تأمین‌کننده
     */
    private function analyzeSupplierTerms(string $rawName, array $mappings): array {
        $detectedTerm = '';
        $targetSuffix = '';
        $ageGroup = null;
        $sizeMin = null;
        $sizeMax = null;

        // مرتب‌سازی مپینگ‌ها بر اساس طول اصطلاح (عبارات بلندتر اولویت دارند)
        usort($mappings, fn($a, $b) => mb_strlen($b['supplier_term']) <=> mb_strlen($a['supplier_term']));

        $cleanName = $rawName;
        foreach ($mappings as $map) {
            $term = trim($map['supplier_term']);
            if (empty($term)) continue;

            // جستجوی واژه در نام کالا
            if (mb_stripos($cleanName, $term) !== false) {
                $detectedTerm = $term;
                $targetSuffix = $map['pachin_suffix'];
                $ageGroup = $map['age_group'];
                $sizeMin = $map['size_min'] ? (int)$map['size_min'] : null;
                $sizeMax = $map['size_max'] ? (int)$map['size_max'] : null;

                // حذف واژه از نام جهت رسیدن به نام پایه مدل
                $cleanName = preg_replace('/\b' . preg_quote($term, '/') . '\b/u', '', $cleanName);
                $cleanName = str_replace($term, '', $cleanName);
                break;
            }
        }

        $baseName = trim(preg_replace('/\s+/', ' ', $cleanName));
        $targetPachinName = $baseName;
        if (!empty($targetSuffix)) {
            $targetPachinName = $baseName . ' ' . $targetSuffix;
        }

        return [
            'base_name' => $baseName,
            'detected_term' => $detectedTerm,
            'target_pachin_name' => $targetPachinName,
            'age_group' => $ageGroup,
            'size_min' => $sizeMin,
            'size_max' => $sizeMax
        ];
    }

    /**
     * نرمال‌سازی حروف و فاصله‌های متن فارسی
     */
    private function normalizePersianText(string $str): string {
        $str = str_replace(['ي', 'ك', 'ة', '‌'], ['ی', 'ک', 'ه', ' '], $str);
        $str = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $str);
        return trim(mb_strtolower($str));
    }

    /**
     * استخراج مقدار عددی قابل مقایسه از رشته سایز (مثلا 4041 -> 40)
     */
    private function extractNumericSize(string $sizeStr): ?int {
        $clean = preg_replace('/[^0-9]/', '', $sizeStr);
        if (empty($clean)) return null;
        $val = (int)$clean;
        if ($val > 1000) {
            // سایز دوتایی مثل 4041 -> بازگرداندن عدد اول
            return (int)substr((string)$val, 0, 2);
        }
        return $val;
    }
}
