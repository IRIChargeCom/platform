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
        ?float $overrideProfitPercent = null,
        ?string $overridePriceUnit = null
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
        $supplierCodesByCode = [];  // کد => آرایه‌ای از مدل‌ها (برای مدیریت کدهای غیریونیک)
        foreach ($supplierCodes as $sc) {
            $codeKey = strtoupper(trim($sc['supplier_code']));
            $supplierCodesByCode[$codeKey][] = $sc;
        }

        // واکشی نگاشت‌های تأییدشده نهایی قبلی (حافظه دائمی سیستم)
        $confirmedMappings = $this->mappingService->getConfirmedMappings($brandId);
        $confirmedByCode = [];  // کد => آرایه‌ای از نگاشت‌ها (برای مدیریت کدهای غیریونیک)
        $confirmedByName = [];
        foreach ($confirmedMappings as $cm) {
            if (!empty($cm['supplier_code'])) {
                $confirmedByCode[strtoupper(trim($cm['supplier_code']))][] = $cm;
            }
            if (!empty($cm['supplier_name'])) {
                $confirmedByName[$this->normalizePersianText($cm['supplier_name'])] = $cm;
            }
        }

        // ۳. واکشی مدل‌های این برند در دیتابیس
        $stmtModels = $this->db->prepare("SELECT id, name, code FROM models WHERE brand_id = ?");
        $stmtModels->execute([$brandId]);
        $dbModels = $stmtModels->fetchAll(PDO::FETCH_ASSOC);

        // ساخت اندیس برای جستجوی سریع مدل‌ها بر اساس نام نرمال‌شده و حالت بدون فاصله (انطباق کلمات شکسته مانند الگا نت -> الگانت)
        $modelsByNormalizedName = [];
        $modelsByNoSpaceName = [];
        foreach ($dbModels as $m) {
            $norm = $this->normalizePersianText($m['name']);
            $modelsByNormalizedName[$norm] = $m;
            $noSpace = preg_replace('/\s+/', '', $norm);
            if (!empty($noSpace) && !isset($modelsByNoSpaceName[$noSpace])) {
                $modelsByNoSpaceName[$noSpace] = $m;
            }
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

        // نگاشت سایزها و رده سنی هر مدل بر اساس نام یا سایزهای فیزیکی در دیتابیس
        $modelSizesById = [];
        $modelTiersById = [];
        foreach ($dbModels as $m) {
            $mId = (int)$m['id'];
            $vars = $variantsByModelId[$mId] ?? [];
            $sizes = array_unique(array_filter(array_column($vars, 'size')));
            $modelSizesById[$mId] = $sizes;

            $tier = $this->detectCategoryTier($m['name']);
            if ($tier === null && !empty($sizes)) {
                $tier = $this->inferTierFromSizes($sizes);
            }
            $modelTiersById[$mId] = $tier;
        }

        // ۵. پایش خودکار رده‌های سایزبندی در کل لیست بر اساس مقیاس ۵ رده‌ای ثابت پاچین
        $familyTierMap = $this->discoverFamilyTiers($extractedItems, $mappings);

        // ۶. پردازش ردیف‌به‌ردیف آیتم‌های استخراج‌شده
        $matchedItems = [];
        $unmatchedItems = [];
        $duplicateItems = [];
        $seenExactNames = [];
        $touchedModelIds = [];
        $sizeClaimsByModel = []; // جهت رهگیری تداخل سایزها

        foreach ($extractedItems as $index => $item) {
            $rawName = $item['name'] ?? $item['raw_name'] ?? '';
            $rawPrice = (float)($item['raw_price'] ?? 0);
            $itemSupplierCode = !empty($item['code']) ? strtoupper(trim($item['code'])) : '';

            if ($rawPrice <= 0 || empty($rawName)) {
                continue;
            }

            // بررسی تکراری بودن ۱۰۰٪ کلمات نام (Duplicate Detection)
            // با حفظ تمایز پسوندهای رده جنسیتی/سنی مانند زنانه، مردانه، بچگانه، نقلی، میانه و ...
            $strictNorm = preg_replace('/\s+/', ' ', trim($this->normalizePersianText($rawName)));
            $isItemDuplicate = !empty($item['is_duplicate']);
            
            if (!$isItemDuplicate && isset($seenExactNames[$strictNorm])) {
                $isItemDuplicate = true;
                $prevInfo = $seenExactNames[$strictNorm];
                $item['duplicate_of_name'] = $prevInfo['name'];
                $item['duplicate_of_code'] = $prevInfo['code'];
                $item['duplicate_of_row'] = $prevInfo['row'];
            }

            if ($isItemDuplicate) {
                $duplicateItems[] = [
                    'index' => $index,
                    'extracted_name' => $rawName,
                    'supplier_code' => $itemSupplierCode,
                    'raw_price' => $rawPrice,
                    'pack_info' => $item['pack_info'] ?? ($item['pack'] ?? ''),
                    'size_range' => $item['size_range'] ?? '',
                    'duplicate_of_name' => $item['duplicate_of_name'] ?? ($seenExactNames[$strictNorm]['name'] ?? ''),
                    'duplicate_of_code' => $item['duplicate_of_code'] ?? ($seenExactNames[$strictNorm]['code'] ?? ''),
                    'duplicate_of_row' => $item['duplicate_of_row'] ?? ($seenExactNames[$strictNorm]['row'] ?? null),
                    'is_duplicate' => true
                ];
                // کنار گذاشتن از لیست اصلی تطبیق تا کاربر گیج نشود
                continue;
            }

            $seenExactNames[$strictNorm] = [
                'name' => $rawName,
                'code' => $itemSupplierCode,
                'row' => $index + 1
            ];

            // الف) فراخوانی اطلاعات رده و نام هدف حاصل از پایش هوشمند خانواده
            $familyInfo = $familyTierMap[$index] ?? null;
            if ($familyInfo !== null) {
                $baseName = $familyInfo['base_name'];
                $detectedTerm = $familyInfo['detected_term'];
                $targetPachinName = $familyInfo['target_pachin_name'];
                $targetAgeGroup = $familyInfo['age_group'];
                $sizeMin = $familyInfo['size_min'];
                $sizeMax = $familyInfo['size_max'];
                $extractedTier = $familyInfo['tier'];
                $baseStem = $familyInfo['stem'];
            } else {
                $termAnalysis = $this->analyzeSupplierTerms($rawName, $mappings);
                $baseName = $termAnalysis['base_name'];
                $detectedTerm = $termAnalysis['detected_term'];
                $targetPachinName = $termAnalysis['target_pachin_name'];
                $targetAgeGroup = $termAnalysis['age_group'];
                $sizeMin = $termAnalysis['size_min'];
                $sizeMax = $termAnalysis['size_max'];
                $extractedTier = $this->detectCategoryTier($rawName);
                $baseStem = $this->extractBaseStem($baseName, $mappings);
            }

            // ب) جستجوی مدل در دیتابیس
            $matchedModel = null;
            $matchConfidence = 0; // 0 to 100
            $matchedBySupplierCode = false;
            $isConfirmedMemory = false;
            $confirmedSizes = null;
            $normRaw = $this->normalizePersianText($rawName);

            // ۰) بررسی نگاشت‌های تأییدشده نهایی قبلی (حافظه دائمی سیستم)
            // اولویت ۱: جستجو بر اساس نام (یونیک و مطمئن‌تر)
            if (isset($confirmedByName[$normRaw])) {
                $cm = $confirmedByName[$normRaw];
                $matchedModel = [
                    'id' => (int)$cm['model_id'],
                    'name' => $cm['current_model_name'] ?? $cm['model_name'],
                    'code' => $cm['current_model_code'] ?? ''
                ];
                $matchConfidence = 100;
                $isConfirmedMemory = true;
                $confirmedSizes = !empty($cm['selected_sizes']) ? json_decode($cm['selected_sizes'], true) : null;
            }
            // اولویت ۲: جستجو بر اساس کد در حافظه — فقط در صورت سازگاری نام محصول با مدل یا نام قبلی!
            if (!$matchedModel && !empty($itemSupplierCode) && isset($confirmedByCode[$itemSupplierCode])) {
                $codeEntries = $confirmedByCode[$itemSupplierCode];
                $compatibleCm = null;
                foreach ($codeEntries as $entry) {
                    $entryModelName = $entry['current_model_name'] ?? $entry['model_name'];
                    $entrySupplierName = $entry['supplier_name'] ?? '';
                    if ($this->isNameCompatibleForCodeMatch($rawName, $entryModelName, $mappings) ||
                        (!empty($entrySupplierName) && $this->isNameCompatibleForCodeMatch($rawName, $entrySupplierName, $mappings))) {
                        $compatibleCm = $entry;
                        break;
                    }
                }
                if ($compatibleCm) {
                    $matchedModel = [
                        'id' => (int)$compatibleCm['model_id'],
                        'name' => $compatibleCm['current_model_name'] ?? $compatibleCm['model_name'],
                        'code' => $compatibleCm['current_model_code'] ?? ''
                    ];
                    $matchConfidence = 100;
                    $isConfirmedMemory = true;
                    $matchedBySupplierCode = true;
                    $confirmedSizes = !empty($compatibleCm['selected_sizes']) ? json_decode($compatibleCm['selected_sizes'], true) : null;
                }
            }

            // ۱) تطابق با کد اختصاصی تامین‌کننده (پاپا) — با شرط قطعی سازگاری نام!
            if (!$matchedModel && !empty($itemSupplierCode) && isset($supplierCodesByCode[$itemSupplierCode])) {
                $scEntries = $supplierCodesByCode[$itemSupplierCode];
                $compatibleSc = null;
                foreach ($scEntries as $scEntry) {
                    if ($this->isNameCompatibleForCodeMatch($rawName, $scEntry['model_name'], $mappings)) {
                        $compatibleSc = $scEntry;
                        break;
                    }
                }
                if ($compatibleSc) {
                    $matchedModel = [
                        'id' => $compatibleSc['model_id'],
                        'name' => $compatibleSc['model_name'],
                        'code' => $compatibleSc['model_code']
                    ];
                    $matchConfidence = 99;
                    $matchedBySupplierCode = true;
                }
            }

            // ۲) تطابق مستقیم با نام استخراج‌شده (در صورتی که دقیقاً همین نام در پاچین باشد مثل "کوروش زنانه")
            // اما اگر مدل جزو جفت‌های زنانه-میانه کارخانه باشد و این قلم «میانه» باشد، طبق قاعده کارخانه منظور «نوجوان» است و نباید به صورت مستقیم به مدل زنانه/میانه متصل شود
            if (!$matchedModel) {
                $isPairedZananeMiane = !empty($familyInfo['is_paired_zanane_miane']);
                $skipDirectRawMatch = ($isPairedZananeMiane && mb_strpos($rawName, 'میانه') !== false);

                if (!$skipDirectRawMatch) {
                    $normRaw = $this->normalizePersianText($rawName);
                    $candidateRawModel = $modelsByNormalizedName[$normRaw] ?? null;
                    if (!$candidateRawModel) {
                        $noSpaceRaw = preg_replace('/\s+/', '', $normRaw);
                        $candidateRawModel = $modelsByNoSpaceName[$noSpaceRaw] ?? null;
                    }

                    if ($candidateRawModel) {
                        $candidateRawModelId = (int)$candidateRawModel['id'];
                        $rawModelTier = $modelTiersById[$candidateRawModelId] ?? $this->detectCategoryTier($candidateRawModel['name']);
                        $rawModelSizes = $modelSizesById[$candidateRawModelId] ?? [];

                        $tierMatches = ($extractedTier === null || $rawModelTier === null || $rawModelTier === 'mixed' || $extractedTier === $rawModelTier);
                        $sizeMatches = $this->isTierCompatibleWithSizes($extractedTier, $rawModelSizes);

                        if ($tierMatches && $sizeMatches) {
                            $matchedModel = $candidateRawModel;
                            $matchConfidence = 100;
                        }
                    }
                }
            }

            // ۳) تطابق با نام هدف پاچین (ترکیب نام پایه + پسوند استاندارد رده پاچین)
            if (!$matchedModel) {
                $normTarget = $this->normalizePersianText($targetPachinName);
                $candidateTargetModel = $modelsByNormalizedName[$normTarget] ?? null;
                if (!$candidateTargetModel) {
                    $noSpaceTarget = preg_replace('/\s+/', '', $normTarget);
                    $candidateTargetModel = $modelsByNoSpaceName[$noSpaceTarget] ?? null;
                }

                if ($candidateTargetModel) {
                    $candidateTargetModelId = (int)$candidateTargetModel['id'];
                    $targetModelTier = $modelTiersById[$candidateTargetModelId] ?? $this->detectCategoryTier($candidateTargetModel['name']);
                    $targetModelSizes = $modelSizesById[$candidateTargetModelId] ?? [];

                    $tierMatches = ($extractedTier === null || $targetModelTier === null || $targetModelTier === 'mixed' || $extractedTier === $targetModelTier);
                    $sizeMatches = $this->isTierCompatibleWithSizes($extractedTier, $targetModelSizes);

                    if ($tierMatches && $sizeMatches) {
                        $matchedModel = $candidateTargetModel;
                        $matchConfidence = 100;
                    }
                } elseif ($extractedTier === 'miane') {
                    // برای رده میانه، اگر «[مدل] زنانه» یا «[مدل] میانه» در پاچین بود
                    $altTarget = $this->normalizePersianText($baseName . ' زنانه');
                    $candidateAlt = $modelsByNormalizedName[$altTarget] ?? null;
                    if (!$candidateAlt) {
                        $noSpaceAlt = preg_replace('/\s+/', '', $altTarget);
                        $candidateAlt = $modelsByNoSpaceName[$noSpaceAlt] ?? null;
                    }
                    if ($candidateAlt) {
                        $cId = (int)$candidateAlt['id'];
                        if ($this->isTierCompatibleWithSizes($extractedTier, $modelSizesById[$cId] ?? [])) {
                            $matchedModel = $candidateAlt;
                            $matchConfidence = 100;
                        }
                    }
                }
            }

            // ۴) تطابق دقیق با نام پایه (مخصوص والدهای تک‌مدل یا ترکیبی مثل کاسپین، کوروش مردانه)
            if (!$matchedModel) {
                $normBase = $this->normalizePersianText($baseName);
                $targetDbModel = $modelsByNormalizedName[$normBase] ?? null;
                if (!$targetDbModel) {
                    $noSpaceBase = preg_replace('/\s+/', '', $normBase);
                    $targetDbModel = $modelsByNoSpaceName[$noSpaceBase] ?? null;
                }

                if ($targetDbModel) {
                    $targetModelId = (int)$targetDbModel['id'];
                    $dbTier = $modelTiersById[$targetModelId] ?? $this->detectCategoryTier($targetDbModel['name']);
                    if ($extractedTier === null) {
                        $extractedTier = $this->detectCategoryTier($rawName);
                    }
                    $mSizes = $modelSizesById[$targetModelId] ?? [];

                    // مدل فاقد پسوند در ۹۹٪ موارد مردانه است مگر اینکه والد ترکیبی چند رده‌ای باشد
                    $mStruct = $this->mappingService->inspectModelStructure($targetModelId);
                    $isMixed = $mStruct['is_mixed'] || ($dbTier === 'mixed');
                    if ($dbTier === null && !$isMixed) {
                        $dbTier = $this->inferTierFromSizes($mSizes) ?? 'mardane';
                    }

                    // اعتبارسنجی فیزیکی سازگاری سایزهای مدل با رده استخراج‌شده
                    $isSizeCompatible = $this->isTierCompatibleWithSizes($extractedTier, $mSizes);

                    // فقط در صورتی متصل شود که:
                    // ۱. سایزهای مدل با رده قلم سازگار باشند
                    // ۲. و (والد ترکیبی باشد، یا قلم بدون پسوند باشد، یا رده‌ها یکسان باشند)
                    if ($isSizeCompatible && ($isMixed || $extractedTier === null || $dbTier === $extractedTier)) {
                        $matchedModel = $targetDbModel;
                        $matchConfidence = 95;
                    }
                }
            }

            // ۵) جستجوی فازی: فقط و فقط میان مدل‌هایی که ریشه نام و رده سنی یکسان دارند
            // جلوگیری اکید از تداخل اسامی خاص مجزا (آرشین/آرتین/آرمین) و تداخل رده‌های سنی مختلف (میانه با بچه گانه)
            if (!$matchedModel) {
                $extractedStem = $this->extractBaseStem($baseName, $mappings);
                if ($extractedTier === null) {
                    $extractedTier = $this->detectCategoryTier($rawName);
                }

                if (!empty($extractedStem)) {
                    $bestFuzzySim = 0;
                    $bestFuzzyModel = null;
                    $normTarget = $this->normalizePersianText($targetPachinName);
                    $normRaw = $this->normalizePersianText($rawName);

                    foreach ($dbModels as $dbM) {
                        $dbStem = $this->extractBaseStem($dbM['name'], $mappings);
                        
                        // شرط ۱: ریشه نام خاص باید یکسان باشد یا کلمه کامل آن را شامل شود (مانند «سونا» در «سونا استخری»)
                        $isStemExact = ($extractedStem === $dbStem);
                        $isStemWordMatch = false;
                        if (!$isStemExact && !empty($extractedStem) && !empty($dbStem)) {
                            $wordsExtracted = array_filter(explode(' ', $extractedStem));
                            $wordsDb = array_filter(explode(' ', $dbStem));
                            if (count($wordsExtracted) > 0 && count($wordsDb) > 0) {
                                $commonWords = array_intersect($wordsExtracted, $wordsDb);
                                if (count($commonWords) === count($wordsExtracted)) {
                                    $isStemWordMatch = true;
                                }
                            }
                        }

                        if (!$isStemExact && !$isStemWordMatch) {
                            continue;
                        }

                        $mId = (int)$dbM['id'];
                        $dbTier = $modelTiersById[$mId] ?? $this->detectCategoryTier($dbM['name']);
                        $mSizes = $modelSizesById[$mId] ?? [];

                        // شرط ۲: تفکیک ۵ رده سنی (هیچگاه رده‌های مغایر به هم متصل نمی‌شوند)
                        if ($extractedTier !== null && $dbTier !== null && $dbTier !== 'mixed' && $extractedTier !== $dbTier) {
                            continue;
                        }

                        // شرط ۳: اعتبارسنجی فیزیکی سایزهای موجود در دیتابیس با رده قلم
                        if (!$this->isTierCompatibleWithSizes($extractedTier, $mSizes)) {
                            continue;
                        }

                        $mNorm = $this->normalizePersianText($dbM['name']);

                        // جلوگیری از تطبیق اشتباه مدل‌های «پلاس» با مدل‌های معمولی بدون پلاس
                        $mHasPlus = (strpos($mNorm, 'پلاس') !== false);
                        $targetHasPlus = (strpos($normTarget, 'پلاس') !== false || strpos($rawName, 'پلاس') !== false);
                        if ($mHasPlus !== $targetHasPlus) {
                            continue;
                        }

                        $simTarget = $this->calculatePersianSimilarity($normTarget, $mNorm);
                        $simRaw = $this->calculatePersianSimilarity($normRaw, $mNorm);
                        $sim = max($simTarget, $simRaw);

                        if ($sim > $bestFuzzySim) {
                            $bestFuzzySim = $sim;
                            $bestFuzzyModel = [
                                'id' => $dbM['id'],
                                'name' => $dbM['name'],
                                'code' => $dbM['code']
                            ];
                        }
                    }

                    if ($bestFuzzySim >= 70 && $bestFuzzyModel) {
                        $matchedModel = $bestFuzzyModel;
                        $matchConfidence = round($bestFuzzySim);
                    }
                }
            }

            // اگر مدل پیدا نشد
            if (!$matchedModel) {
                // ارزیابی شباهت با مدل‌های برند جهت تفکیک مدل‌های جدید از نیازمند انتساب
                $bestSim = 0;
                $bestCandidate = null;
                $normRaw = $this->normalizePersianText($rawName);
                foreach ($dbModels as $dbM) {
                    $normDb = $this->normalizePersianText($dbM['name']);
                    $simPercent = $this->calculatePersianSimilarity($normRaw, $normDb);
                    if ($simPercent > $bestSim) {
                        $bestSim = $simPercent;
                        $bestCandidate = $dbM;
                    }
                }

                $isNewModel = ($bestSim < 40 && empty($itemSupplierCode));

                $unmatchedItems[] = [
                    'index' => $index,
                    'extracted_name' => $rawName,
                    'supplier_code' => $itemSupplierCode,
                    'has_unbound_code' => !empty($itemSupplierCode),
                    'raw_price' => $rawPrice,
                    'pack_info' => $item['pack_info'] ?? ($item['pack'] ?? ''),
                    'pack_qty' => $item['pack_qty'] ?? null,
                    'pack_unit' => $item['pack_unit'] ?? '',
                    'size_range' => $item['size_range'] ?? '',
                    'sizes' => $item['sizes'] ?? [],
                    'suggested_base_name' => $baseName,
                    'detected_term' => $detectedTerm,
                    'page' => $item['page'] ?? 1,
                    'status' => 'not_found',
                    'is_new_model' => $isNewModel,
                    'similarity_score' => round($bestSim, 1),
                    'candidate_model' => ($bestSim >= 40) ? $bestCandidate : null
                ];
                continue;
            }

            $modelId = (int)$matchedModel['id'];
            $touchedModelIds[$modelId] = true;

            // ج) واکشی و محاسبه قانون قیمت‌گذاری اختصاصی برای این مدل
            $rule = $this->ruleService->resolveRule($categoryId, $brandId, $modelId);
            $calculatedPrices = $this->ruleService->calculatePrices($rawPrice, $rule, $overrideProfitPercent, $overridePriceUnit);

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
            $overrideSizes = $hasOverride ? array_values(array_map('strval', ($overridesByKey[$overrideKey]['size_filter_array'] ?? []))) : [];
            $conflictResolution = $hasOverride ? ($overridesByKey[$overrideKey]['conflict_resolution'] ?? 'manual') : 'manual';

            foreach ($modelVariants as $variant) {
                $vSize = (string)($variant['size'] ?? '');
                $includeVariant = false;

                if ($isConfirmedMemory && !empty($confirmedSizes)) {
                    // اگر سایزهای این اتصال قبلاً به صورت تأییدشده نهایی ذخیره شده باشند
                    $includeVariant = in_array($vSize, array_map('strval', $confirmedSizes), true);
                } elseif ($hasOverride && !empty($overrideSizes)) {
                    // اگر تنظیم دستی قبلاً ذخیره شده باشد، اولویت اول دارد
                    $includeVariant = in_array($vSize, $overrideSizes, true);
                } elseif ($isMixedParent && $sizeMin !== null && $sizeMax !== null) {
                    // پیش‌فرض هوشمند والدهای ترکیبی بر اساس دامنه سایز مپینگ
                    $numSz = (int)preg_replace('/[^0-9]/', '', $vSize);
                    $baseSz = ($numSz > 1000) ? (int)substr((string)$numSz, 0, 2) : $numSz;
                    $includeVariant = ($baseSz >= $sizeMin && $baseSz <= $sizeMax);
                } else {
                    // تمام سایزهای معتبر این مدل (سایزهای دوتایی مثل 4041 و 2526 به صورت واحد مستقل نگهداری می‌شوند)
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

            // مقایسه میانگین قیمت فعلی با قیمت جدید (یافتن اولین قیمت مثبت معتبر میان متغیرها)
            $currentPurchase = 0.0;
            $currentSelling = 0.0;
            foreach ($applicableVariants as $av) {
                if ((float)$av['purchase_price'] > 0) {
                    $currentPurchase = (float)$av['purchase_price'];
                    $currentSelling = (float)$av['base_selling_price'];
                    break;
                }
            }
            if ($currentPurchase <= 0 && !empty($applicableVariants)) {
                $currentPurchase = (float)$applicableVariants[0]['purchase_price'];
                $currentSelling = (float)$applicableVariants[0]['base_selling_price'];
            }
            $changePercent = ($currentPurchase > 0) ? round((($calculatedPrices['purchase_price_toman'] - $currentPurchase) / $currentPurchase) * 100, 1) : 0;

            $matchedItems[] = [
                'index' => $index,
                'extracted_name' => $rawName,
                'raw_price' => $rawPrice,
                'supplier_code' => $itemSupplierCode,
                'matched_by_code' => $matchedBySupplierCode,
                'is_approved' => $isConfirmedMemory,
                'is_remembered' => $isConfirmedMemory,
                'match_type' => $isConfirmedMemory ? 'confirmed_memory' : ($matchedBySupplierCode ? 'supplier_code' : 'algorithmic'),
                'detected_term' => $detectedTerm,
                'model_id' => $modelId,
                'model_name' => $matchedModel['name'],
                'model_code' => $matchedModel['code'],
                'confidence' => $matchConfidence,
                'is_mixed_parent' => $isMixedParent,
                'mixed_reason' => $structure['reason'],
                'all_model_sizes' => array_values(array_map('strval', $structure['sizes'])),
                'selected_sizes' => array_values(array_unique(array_map('strval', $applicableSizes))),
                'has_saved_override' => $hasOverride,
                'conflict_resolution' => $conflictResolution,
                'current_purchase_price' => $currentPurchase,
                'current_selling_price' => $currentSelling,
                'new_purchase_price' => $calculatedPrices['purchase_price_toman'],
                'new_selling_price' => $calculatedPrices['selling_price_toman'],
                'change_percent' => $changePercent,
                'profit_percent' => $calculatedPrices['profit_percent'],
                'pack_info' => $item['pack_info'] ?? ($item['pack'] ?? ''),
                'pack_qty' => $item['pack_qty'] ?? null,
                'pack_unit' => $item['pack_unit'] ?? '',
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
                'duplicate_count' => count($duplicateItems),
                'removed_models_count' => count($removedModels),
                'conflict_count' => $conflictCount,
                'unchanged_count' => count($unchanged),
                'max_increase' => !empty($increases) ? $increases[0] : null,
                'max_decrease' => !empty($decreases) ? $decreases[0] : null
            ],
            'matched_items' => $matchedItems,
            'unmatched_items' => $unmatchedItems,
            'duplicate_items' => $duplicateItems,
            'removed_models' => $removedModels
        ];
    }

    /**
     * پایش خودکار رده‌های سایزبندی در کل لیست تامین‌کننده و انطباق خوشه‌ای با ۵ رده ثابت پاچین:
     * رده ۱: mardane (بدون پسوند / مردانه - سایزهای ۴۰ به بالا)
     * رده ۲: miane (زنانه / میانه - سایزهای ۳۶ تا ۴۱)
     * رده ۳: nojavan (نوجوان / پسرانه / دخترانه - سایزهای ۳۰ تا ۳۷)
     * رده ۴: bacheganeh (بچه‌گانه - سایزهای ۲۴ تا ۳۱)
     * رده ۵: nopa (نوپا / نقلی / بیبی - سایزهای زیر ۲۵)
     *
     * @param array $extractedItems اقلام استخراج‌شده از لیست
     * @param array $mappings مپینگ‌های برند
     * @return array نگاشت ایندکس قلم به اطلاعات رده، نام هدف پاچین و بازه سایز
     */
    public function discoverFamilyTiers(array $extractedItems, array $mappings): array {
        $families = [];

        foreach ($extractedItems as $index => $item) {
            $rawName = $item['name'] ?? $item['raw_name'] ?? '';
            $rawPrice = (float)($item['raw_price'] ?? 0);
            if ($rawPrice <= 0 || empty($rawName)) continue;

            $termAnalysis = $this->analyzeSupplierTerms($rawName, $mappings);
            $baseStem = $this->extractBaseStem($termAnalysis['base_name'], $mappings);
            if (empty($baseStem)) {
                $baseStem = $this->normalizePersianText($termAnalysis['base_name']);
            }

            $families[$baseStem][] = [
                'index' => $index,
                'raw_name' => $rawName,
                'base_name' => $termAnalysis['base_name'],
                'detected_term' => $termAnalysis['detected_term'],
                'raw_price' => $rawPrice
            ];
        }

        $itemTierMap = [];

        foreach ($families as $stem => $members) {
            $hasZanane = false;
            $hasMiane = false;
            $hasMardane = false;

            foreach ($members as $m) {
                $name = $m['raw_name'];
                $term = $m['detected_term'];

                if ($term === 'زنانه' || mb_strpos($name, 'زنانه') !== false) {
                    $hasZanane = true;
                }
                if ($term === 'میانه' || mb_strpos($name, 'میانه') !== false) {
                    $hasMiane = true;
                }
                if ($term === 'مردانه' || mb_strpos($name, 'مردانه') !== false || mb_strpos($name, 'بزرگسال') !== false) {
                    $hasMardane = true;
                }
            }

            $isPairedZananeMiane = ($hasZanane && $hasMiane);

            foreach ($members as $m) {
                $idx = $m['index'];
                $name = $m['raw_name'];
                $baseName = $m['base_name'];
                $term = $m['detected_term'];

                $tier = null;
                $targetSuffix = '';
                $ageGroup = 'بزرگسال';
                $sizeMin = 40;
                $sizeMax = 45;

                // حالت ۱: مدل هم قلم زنانه و هم قلم میانه دارد (قاعده طلایی کارخانجات)
                // زنانه (۳۷-۴۰) | میانه (۳۱-۳۶ نوجوان) | دخترانه/پسرانه (۲۵-۳۰ بچه‌گانه) | نقلی (زیر ۲۵)
                if ($isPairedZananeMiane) {
                    if ($term === 'زنانه' || mb_strpos($name, 'زنانه') !== false) {
                        $tier = 'miane';
                        $targetSuffix = 'زنانه';
                        $ageGroup = 'بزرگسال';
                        $sizeMin = 36;
                        $sizeMax = 41;
                    } elseif ($term === 'میانه' || mb_strpos($name, 'میانه') !== false) {
                        $tier = 'nojavan';
                        $targetSuffix = 'نوجوان';
                        $ageGroup = 'نوجوان';
                        $sizeMin = 30;
                        $sizeMax = 36;
                    } elseif (preg_match('/\b(دخترانه|دخ\s*ترانه|پسرانه|پسر\s*انه|بچه\s*گانه|بچگانه|بچه)\b/u', $name)) {
                        $tier = 'bacheganeh';
                        $targetSuffix = 'بچه گانه';
                        $ageGroup = 'بچه گانه';
                        $sizeMin = 24;
                        $sizeMax = 30;
                    } elseif (preg_match('/\b(نوپا|نقلی|بیبی|بی بی)\b/u', $name)) {
                        $tier = 'nopa';
                        $targetSuffix = 'نوپا';
                        $ageGroup = 'نوپا';
                        $sizeMin = 17;
                        $sizeMax = 24;
                    }
                }
                // حالت ۲: خانواده دارای رده مردانه است
                // مردانه (۴۰-۴۵) | میانه/زنانه (۳۶-۴۰) | نوجوان/پسرانه (۳۰-۳۶) | بچه‌گانه (۲۴-۳۰) | نقلی (زیر ۲۵)
                elseif ($hasMardane) {
                    if ($term === 'مردانه' || mb_strpos($name, 'مردانه') !== false || mb_strpos($name, 'بزرگسال') !== false) {
                        $tier = 'mardane';
                        $targetSuffix = '';
                        $ageGroup = 'بزرگسال';
                        $sizeMin = 40;
                        $sizeMax = 45;
                    } elseif (preg_match('/\b(زنانه|میانه)\b/u', $name)) {
                        $tier = 'miane';
                        $targetSuffix = 'میانه';
                        $ageGroup = 'بزرگسال';
                        $sizeMin = 36;
                        $sizeMax = 40;
                    } elseif (preg_match('/\b(نوجوان|پسرانه|پسر\s*انه|دخترانه|دخ\s*ترانه)\b/u', $name)) {
                        $tier = 'nojavan';
                        $targetSuffix = 'نوجوان';
                        $ageGroup = 'نوجوان';
                        $sizeMin = 30;
                        $sizeMax = 36;
                    } elseif (preg_match('/\b(بچه\s*گانه|بچگانه|بچه)\b/u', $name)) {
                        $tier = 'bacheganeh';
                        $targetSuffix = 'بچه گانه';
                        $ageGroup = 'بچه گانه';
                        $sizeMin = 24;
                        $sizeMax = 30;
                    } elseif (preg_match('/\b(نوپا|نقلی|بیبی|بی بی)\b/u', $name)) {
                        $tier = 'nopa';
                        $targetSuffix = 'نوپا';
                        $ageGroup = 'نوپا';
                        $sizeMin = 17;
                        $sizeMax = 24;
                    }
                }
                // حالت ۳: خانواده فاقد مردانه است
                else {
                    if (preg_match('/\b(نوپا|نقلی|بیبی|بی بی)\b/u', $name)) {
                        $tier = 'nopa';
                        $targetSuffix = 'نوپا';
                        $ageGroup = 'نوپا';
                        $sizeMin = 17;
                        $sizeMax = 24;
                    } elseif (preg_match('/\b(بچه\s*گانه|بچگانه|بچه)\b/u', $name)) {
                        $tier = 'bacheganeh';
                        $targetSuffix = 'بچه گانه';
                        $ageGroup = 'بچه گانه';
                        $sizeMin = 24;
                        $sizeMax = 30;
                    } elseif (preg_match('/\b(نوجوان|پسرانه|پسر\s*انه|دخترانه|دخ\s*ترانه)\b/u', $name)) {
                        $tier = 'nojavan';
                        $targetSuffix = 'نوجوان';
                        $ageGroup = 'نوجوان';
                        $sizeMin = 30;
                        $sizeMax = 36;
                    } elseif (preg_match('/\b(میانه|زنانه)\b/u', $name)) {
                        $tier = 'miane';
                        $targetSuffix = 'میانه';
                        $ageGroup = 'بزرگسال';
                        $sizeMin = 36;
                        $sizeMax = 40;
                    } else {
                        $tier = null;
                        $targetSuffix = '';
                        $ageGroup = null;
                        $sizeMin = null;
                        $sizeMax = null;
                    }
                }

                $targetPachinName = trim($baseName . ' ' . $targetSuffix);

                $itemTierMap[$idx] = [
                    'stem' => $stem,
                    'base_name' => $baseName,
                    'detected_term' => $term,
                    'is_paired_zanane_miane' => $isPairedZananeMiane,
                    'tier' => $tier,
                    'target_pachin_suffix' => $targetSuffix,
                    'target_pachin_name' => $targetPachinName,
                    'age_group' => $ageGroup,
                    'size_min' => $sizeMin,
                    'size_max' => $sizeMax
                ];
            }
        }

        return $itemTierMap;
    }

    /**
     * تحلیل نام و استخراج واژگان کلیدی تأمین‌کننده
     */
    public function analyzeSupplierTerms(string $rawName, array $mappings): array {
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
        // حذف هوشمند پیشوندهای عمومی کالا (مانند دمپایی، صندل، کفش، اسلیپر...)
        $baseWithoutPrefix = preg_replace('/^(صندل|دمپایی|کفش|اسلیپر|چکمه|پوتین|کتونی)\s+/u', '', $baseName);
        if (!empty($baseWithoutPrefix)) {
            $baseName = trim($baseWithoutPrefix);
        }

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
     * محاسبه شباهت واقعی دو متن فارسی بر پایه کاراکترهای چندبایتی UTF-8 و اشتمال واژگان (Token Containment)
     */
    public function calculatePersianSimilarity(string $s1, string $s2): float {
        $s1 = trim($this->normalizePersianText($s1));
        $s2 = trim($this->normalizePersianText($s2));
        if ($s1 === $s2) return 100.0;
        if (empty($s1) || empty($s2)) return 0.0;

        $words1 = array_filter(explode(' ', $s1));
        $words2 = array_filter(explode(' ', $s2));

        // ۱. بررسی اشتمال کامل واژگان (مانند «سونا» در «سونا استخری»)
        $intersect = array_intersect($words1, $words2);
        $commonCount = count($intersect);
        
        if ($commonCount > 0) {
            $minWords = min(count($words1), count($words2));
            $maxWords = max(count($words1), count($words2));
            
            if ($commonCount === $minWords) {
                return round(80.0 + (15.0 * ($minWords / $maxWords)), 1);
            }
        }

        // ۲. محاسبه فاصله لون‌اشتاین بر پایه کاراکترهای یونیکد UTF-8 (نه بایت‌های خام PHP)
        $chars1 = preg_split('//u', $s1, -1, PREG_SPLIT_NO_EMPTY);
        $chars2 = preg_split('//u', $s2, -1, PREG_SPLIT_NO_EMPTY);
        
        $len1 = count($chars1);
        $len2 = count($chars2);
        
        $d = [];
        for ($i = 0; $i <= $len1; $i++) $d[$i][0] = $i;
        for ($j = 0; $j <= $len2; $j++) $d[0][$j] = $j;
        
        for ($i = 1; $i <= $len1; $i++) {
            for ($j = 1; $j <= $len2; $j++) {
                $cost = ($chars1[$i - 1] === $chars2[$j - 1]) ? 0 : 1;
                $d[$i][$j] = min(
                    $d[$i - 1][$j] + 1,
                    $d[$i][$j - 1] + 1,
                    $d[$i - 1][$j - 1] + $cost
                );
            }
        }
        
        $lev = $d[$len1][$len2];
        $maxLen = max($len1, $len2);
        return round(max(0, (1 - ($lev / $maxLen)) * 100), 1);
    }

    /**
     * نرمال‌سازی حروف و فاصله‌های متن فارسی
     */
    public function normalizePersianText(string $str): string {
        $str = str_replace(['ي', 'ك', 'ة', '‌'], ['ی', 'ک', 'ه', ' '], $str);
        // ترمیم عمومی لیگاتور برعکس لام-الف (لا که به اشتباه ال ذخیره شده: میالن -> میلان، سبالن -> سبلان)
        $str = preg_replace('/([بپتثجچحخدذرزژسشصضطظعغفقکگلمنوهی])الن\b/u', '$1لان', $str);
        $str = str_replace(['آیالر', 'کالسیک', 'پالس', 'آنجال'], ['آیلار', 'کلاسیک', 'پلاس', 'آنجلا'], $str);
        $str = str_replace(['پسر انه', 'دختر انه', 'دخ ترانه', 'بی بی'], ['پسرانه', 'دخترانه', 'دخترانه', 'بیبی'], $str);
        $str = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $str);
        return trim(mb_strtolower($str));
    }

    /**
     * استخراج ریشه اصلی نام محصول با حذف کلیه پسوندهای رده سنی، جنسیت و اصطلاحات
     */
    public function extractBaseStem(string $name, array $mappings = []): string {
        $norm = $this->normalizePersianText($name);
        
        $suffixes = [
            'بچه گانه', 'بچگانه', 'نوجوان', 'پسرانه', 'دخترانه', 
            'میانه', 'زنانه', 'مردانه', 'نوپا', 'نقلی', 'بیبی', 'بی بی', 'سایز بزرگ'
        ];
        
        foreach ($mappings as $m) {
            if (!empty($m['supplier_term'])) $suffixes[] = $this->normalizePersianText($m['supplier_term']);
            if (!empty($m['pachin_suffix'])) $suffixes[] = $this->normalizePersianText($m['pachin_suffix']);
        }
        $suffixes = array_unique(array_filter($suffixes));
        usort($suffixes, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        foreach ($suffixes as $sfx) {
            $pattern = '/\b' . preg_quote($sfx, '/') . '\b/u';
            $norm = preg_replace($pattern, ' ', $norm);
        }

        return trim(preg_replace('/\s+/', ' ', $norm));
    }

    /**
     * بررسی سازگاری نام قلم استخراج‌شده با نام مدل پیشنهادی جهت جلوگیری از تطابق اشتباه با کدهای غیریونیک
     * کدهای کارخانه ممکن است بین چند محصول نامربوط تکرار شده باشند (مثل W224 برای شبنم و لبوبو و تک‌شاخ).
     * این متد اعتبارسنجی می‌کند که آیا دو نام ریشه، کلمات مشترک یا شباهت معنادار دارند یا خیر.
     */
    public function isNameCompatibleForCodeMatch(string $extractedName, string $modelName, array $mappings = []): bool {
        $normExtracted = $this->normalizePersianText($extractedName);
        $normModel = $this->normalizePersianText($modelName);
        if ($normExtracted === $normModel) return true;

        $stemExtracted = $this->extractBaseStem($extractedName, $mappings);
        $stemModel = $this->extractBaseStem($modelName, $mappings);

        if (!empty($stemExtracted) && !empty($stemModel)) {
            if ($stemExtracted === $stemModel) return true;
            if (mb_strlen($stemExtracted) >= 3 && mb_strlen($stemModel) >= 3) {
                if (mb_strpos($stemExtracted, $stemModel) !== false || mb_strpos($stemModel, $stemExtracted) !== false) {
                    return true;
                }
            }
        }

        // بررسی اشتراک کلمات کلیدی اصلی (طول >= ۳ حرف)
        $wordsExtracted = array_filter(explode(' ', $stemExtracted), fn($w) => mb_strlen($w) >= 3);
        $wordsModel = array_filter(explode(' ', $stemModel), fn($w) => mb_strlen($w) >= 3);
        $common = array_intersect($wordsExtracted, $wordsModel);
        if (!empty($common)) return true;

        return false;
    }

    /**
     * تشخیص رده سنی و سایزبندی محصول (یکی از ۵ رده استاندارد)
     * در صورتی که مدل جزو جفت‌های همزمان زنانه/میانه کارخانه باشد، «میانه» به عنوان رده «نوجوان» تفسیر می‌شود.
     */
    public function detectCategoryTier(string $name, bool $isPairedZananeMiane = false): ?string {
        $norm = $this->normalizePersianText($name);

        if (preg_match('/\b(نوپا|نقلی|بیبی|بی بی)\b/u', $norm)) {
            return 'nopa';
        }
        if ($isPairedZananeMiane && preg_match('/\b(دخترانه|دخ\s*ترانه|پسرانه|پسر\s*انه)\b/u', $norm)) {
            return 'bacheganeh';
        }
        if (preg_match('/\b(بچه\s*گانه|بچگانه)\b/u', $norm)) {
            return 'bacheganeh';
        }
        if (preg_match('/\b(نوجوان|پسرانه|پسر\s*انه|دخترانه|دخ\s*ترانه)\b/u', $norm)) {
            return 'nojavan';
        }
        if ($isPairedZananeMiane && preg_match('/\bمیانه\b/u', $norm)) {
            return 'nojavan';
        }
        if (preg_match('/\b(میانه|زنانه)\b/u', $norm)) {
            return 'miane';
        }
        if (preg_match('/\b(مردانه|بزرگسال)\b/u', $norm)) {
            return 'mardane';
        }

        return null;
    }

    /**
     * تشخیص رده سایزبندی مدل بر اساس مقادیر عددی سایزهای ثبت شده در دیتابیس
     */
    public function inferTierFromSizes(array $sizes): ?string {
        $cleanSizes = [];
        foreach ($sizes as $sz) {
            $szStr = (string)$sz;
            $numOnly = preg_replace('/[^0-9]/', '', $szStr);
            if (empty($numOnly)) continue;

            if (strlen($numOnly) >= 4) {
                $cleanSizes[] = (int)substr($numOnly, 0, 2);
                $cleanSizes[] = (int)substr($numOnly, 2, 2);
            } else {
                $cleanSizes[] = (int)$numOnly;
            }
        }

        if (empty($cleanSizes)) {
            return null;
        }

        $min = min($cleanSizes);
        $max = max($cleanSizes);

        // اگر بازه سایز بیش از یک رده را پوشش دهد والد ترکیبی است
        if ($min <= 38 && $max >= 42) {
            return 'mixed';
        }
        if ($min <= 28 && $max >= 34) {
            return 'mixed';
        }
        if ($min <= 32 && $max >= 39) {
            return 'mixed';
        }

        // رده مردانه: همه سایزها حداقل ۴۰ باشند (مثل ۴۱، ۴۲، ۴۳، ۴۴، ۴۵)
        if ($min >= 40) {
            return 'mardane';
        }

        // رده میانه / زنانه: سایزهای ۳۶ تا ۴۱ (مثل ۳۷، ۳۸، ۳۹، ۴۰)
        if ($min >= 36 && $max <= 41) {
            return 'miane';
        }

        // رده نوجوان: سایزهای ۳۰ تا ۳۷ (مثل ۳۱ تا ۳۶)
        if ($min >= 30 && $max <= 37) {
            return 'nojavan';
        }

        // رده بچه‌گانه: سایزهای ۲۴ تا ۳۱ (مثل ۲۵ تا ۳۰)
        if ($min >= 24 && $max <= 31) {
            return 'bacheganeh';
        }

        // رده نوپا: حداکثر سایز ۲۴ یا کمتر
        if ($max <= 24) {
            return 'nopa';
        }

        return null;
    }

    /**
     * بررسی اعتبارسنجی فیزیکی سازگاری سایزهای مدل در دیتابیس با رده آیتم استخراج‌شده
     */
    public function isTierCompatibleWithSizes(?string $extractedTier, array $sizes): bool {
        if ($extractedTier === null || empty($sizes)) {
            return true;
        }

        $cleanSizes = [];
        foreach ($sizes as $sz) {
            $szStr = (string)$sz;
            $numOnly = preg_replace('/[^0-9]/', '', $szStr);
            if (empty($numOnly)) continue;

            if (strlen($numOnly) >= 4) {
                $cleanSizes[] = (int)substr($numOnly, 0, 2);
                $cleanSizes[] = (int)substr($numOnly, 2, 2);
            } else {
                $cleanSizes[] = (int)$numOnly;
            }
        }

        if (empty($cleanSizes)) {
            return true;
        }

        $min = min($cleanSizes);
        $max = max($cleanSizes);

        switch ($extractedTier) {
            case 'mardane':
                // مدل باید حداکثر سایزش حداقل ۴۰ باشد و تماماً بچه‌گانه یا نوجوان نباشد
                if ($max < 40) return false;
                return true;

            case 'miane':
                // مدل باید حداقل یک سایز در بازه ۳۶ تا ۴۱ داشته باشد و نباید صرفاً مردانه (حداقل ۴۱) یا نوجوان/کودک (حداکثر ۳۵) باشد
                if ($min >= 41 || $max <= 35) return false;
                foreach ($cleanSizes as $s) {
                    if ($s >= 36 && $s <= 41) return true;
                }
                return false;

            case 'nojavan':
                // مدل باید حداقل یک سایز در بازه ۳۰ تا ۳۷ داشته باشد و نباید صرفاً مردانه (حداقل ۳۸) یا صرفاً نوپا (حداکثر ۲۴) باشد
                if ($min >= 38 || $max <= 29) return false;
                foreach ($cleanSizes as $s) {
                    if ($s >= 30 && $s <= 37) return true;
                }
                return false;

            case 'bacheganeh':
                // مدل باید سایز در بازه ۲۴ تا ۳۱ داشته باشد و نباید صرفاً نوجوان یا بزرگسال (حداقل ۳۲) یا نوپا (حداکثر ۲۳) باشد
                if ($min >= 32 || $max <= 23) return false;
                foreach ($cleanSizes as $s) {
                    if ($s >= 24 && $s <= 31) return true;
                }
                return false;

            case 'nopa':
                // مدل باید سایز ۲۵ یا کمتر داشته باشد و نباید رده بزرگتر (حداقل ۲۶) باشد
                if ($min >= 26) return false;
                return $min <= 25;

            default:
                return true;
        }
    }
}


