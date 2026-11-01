<?php
/**
 * ===================================================================
 * Central API - Smart Price Updater Endpoint
 * ===================================================================
 * نقطه پایانی API برای سرویس هوشمند بروزرسانی قیمت و مدیریت قوانین
 * 
 * اکشن‌های پشتیبانی‌شده:
 * - get_categories_and_brands: دریافت لیست دسته‌بندی‌ها و برندها
 * - get_rules: دریافت سلسله‌مراتب قوانین قیمت‌گذاری
 * - save_rule: ذخیره قانون قیمت‌گذاری
 * - get_mappings: دریافت نگاشت واژگان و اوررایدهای سایز یک برند
 * - save_mapping: ذخیره نگاشت واژه
 * - save_size_override: ذخیره فیلتر سایز والد ترکیبی
 * - parse_file: دریافت فایل PDF/CSV و استخراج ساختاریافته اقلام
 * - preview_matching: تطبیق هوشمند اقلام با دیتابیس و نمایش مغایرت‌ها/تداخل‌ها
 * - apply_updates: اعمال نهایی تغییرات در دیتابیس و ارسال به صف‌ها
 * - get_batches: دریافت تاریخچه بچ‌های اعمال‌شده
 * - get_batch_detail: جزئیات یک بچ خاص همراه با ریز اقلام
 * - get_errors: مشاهده لاگ خطاهای ثبت‌شده
 */

ini_set('display_errors', 0);
error_reporting(E_ALL);

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, X-API-KEY, Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/auth_check.php';
check_api_key([UI_API_KEY, LOCAL_AGENT_API_KEY]);

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/price_updater/Logger.php';
require_once __DIR__ . '/../services/price_updater/PricingRuleService.php';
require_once __DIR__ . '/../services/price_updater/MappingService.php';
require_once __DIR__ . '/../services/price_updater/PdfParserService.php';
require_once __DIR__ . '/../services/price_updater/CsvParserService.php';
require_once __DIR__ . '/../services/price_updater/PriceMatcherEngine.php';
require_once __DIR__ . '/../services/price_updater/PriceUpdateExecutor.php';

use Services\PriceUpdater\Logger;
use Services\PriceUpdater\PricingRuleService;
use Services\PriceUpdater\MappingService;
use Services\PriceUpdater\PdfParserService;
use Services\PriceUpdater\CsvParserService;
use Services\PriceUpdater\PriceMatcherEngine;
use Services\PriceUpdater\PriceUpdateExecutor;

try {
    $database = new Database();
    $db = $database->getConnection();

    if ($db === null) {
        http_response_code(500);
        echo json_encode(["success" => false, "error" => "خطا در برقراری اتصال به پایگاه داده."]);
        exit;
    }

    $logger = new Logger($db);
    $ruleService = new PricingRuleService($db, $logger);
    $mappingService = new MappingService($db, $logger);
    $pdfParser = new PdfParserService($logger);
    $csvParser = new CsvParserService($logger);
    $matcherEngine = new PriceMatcherEngine($db, $ruleService, $mappingService, $logger);
    $executor = new PriceUpdateExecutor($db, $logger, $mappingService);

    // دریافت ورودی‌ها
    $action = $_GET['action'] ?? $_POST['action'] ?? '';
    
    // اگر ورودی JSON بود، دیکود شود
    $rawInput = file_get_contents("php://input");
    $jsonData = json_decode($rawInput, true) ?? [];
    if (!empty($jsonData['action'])) {
        $action = $jsonData['action'];
    }

    switch ($action) {
        // ۱. دریافت دسته‌بندی‌ها و برندها
        case 'get_categories_and_brands':
            $stmtCats = $db->query("SELECT id, name FROM categories ORDER BY id ASC");
            $categories = $stmtCats->fetchAll(PDO::FETCH_ASSOC);

            $stmtBrands = $db->query("SELECT id, name, code FROM brands ORDER BY name ASC");
            $brands = $stmtBrands->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                "success" => true,
                "categories" => $categories,
                "brands" => $brands
            ]);
            break;

        // ۱.۱. دریافت لیست مدل‌های یک برند خاص
        case 'get_brand_models':
            $brandId = (int)($_GET['brand_id'] ?? $jsonData['brand_id'] ?? 0);
            if ($brandId <= 0) {
                echo json_encode(["success" => false, "error" => "شناسه برند الزامی است."]);
                exit;
            }
            $stmtM = $db->prepare("SELECT id, name, code FROM models WHERE brand_id = ? ORDER BY name ASC");
            $stmtM->execute([$brandId]);
            $models = $stmtM->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(["success" => true, "models" => $models]);
            break;

        // ۱.۱.۱. تولید پرامپت مهندسی‌شده با دقت بالا برای هوش مصنوعی (AI Prompt Generator)
        case 'get_ai_prompt':
            $brandId = (int)($_GET['brand_id'] ?? $jsonData['brand_id'] ?? 0);
            if ($brandId <= 0) {
                echo json_encode(["success" => false, "error" => "شناسه برند الزامی است."]);
                exit;
            }

            $filterExisting = isset($_GET['filter_existing']) ? (int)$_GET['filter_existing'] : (isset($jsonData['filter_existing']) ? (int)$jsonData['filter_existing'] : 1);
            $fixSpacing = isset($_GET['fix_spacing']) ? (int)$_GET['fix_spacing'] : (isset($jsonData['fix_spacing']) ? (int)$jsonData['fix_spacing'] : 1);
            $extractPack = isset($_GET['extract_pack']) ? (int)$_GET['extract_pack'] : (isset($jsonData['extract_pack']) ? (int)$jsonData['extract_pack'] : 1);

            // دریافت نام برند
            $stmtB = $db->prepare("SELECT name FROM brands WHERE id = ?");
            $stmtB->execute([$brandId]);
            $brandRow = $stmtB->fetch(PDO::FETCH_ASSOC);
            $brandName = $brandRow ? $brandRow['name'] : 'نامشخص';

            // دریافت مدل‌های تعریف‌شده این برند
            $stmtM = $db->prepare("SELECT name, code FROM models WHERE brand_id = ? ORDER BY name ASC");
            $stmtM->execute([$brandId]);
            $models = $stmtM->fetchAll(PDO::FETCH_ASSOC);

            $modelNames = [];
            foreach ($models as $m) {
                $mName = trim($m['name'] ?? '');
                if (!empty($mName) && !in_array($mName, $modelNames)) {
                    $modelNames[] = $mName;
                }
            }

            $modelListText = implode("\n", array_map(fn($n) => "- " . $n, $modelNames));

            $prompt = "شما یک دستیار هوش مصنوعی فوق‌تخصصی برای استخراج، پاکسازی، تطبیق و استانداردسازی اطلاعات لیست قیمت کارخانجات تولید کفش و صندل هستید.\n"
                    . "من فایل تصویر یا PDF لیست قیمت مربوط به برند «{$brandName}» را برای شما ارسال می‌کنم. وظیفه شما استخراج دقیق، هوشمند و استاندارد اطلاعات با رعایت قوانین قطعی زیر است:\n\n"
                    . "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n"
                    . "قوانین حیاتی که باید با نهایت هوشمندی و بدون استثنا رعایت شوند:\n"
                    . "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n\n";

            if ($filterExisting) {
                $prompt .= "۱. فیلترسازی قطعی اقلام (حذف مدل‌های نامربوط کارخانه):\n"
                        . "ما در سیستم خود تنها مدل‌های خاصی از این برند را موجود داریم و عرضه می‌کنیم. کارخانه ممکن است ده‌ها مدل متفرقه دیگر نیز در لیست خود آورده باشد.\n"
                        . "★ شما باید فقط و فقط اقلامی را استخراج کنید که مدل پایه آن‌ها در «لیست مدل‌های مرجع پاچین» (بند ۴) موجود است.\n"
                        . "★ هر کالایی در فایل کارخانه که با هیچ‌کدام از مدل‌های مرجع ما تطابق ندارد را کاملاً نادیده بگیرید و از لیست خروجی حذف کنید تا خروجی کاملاً تمیز باشد.\n\n";
            }

            if ($fixSpacing) {
                $prompt .= "۲. اصلاح هوشمند شکستگی حروف، فاصله‌های اضافی و خطاهای OCR:\n"
                        . "در فایل‌های PDF یا عکس‌های کارخانجات، به دلیل مشکلات فونت یا OCR، برخی حروف با فاصله اضافی چاپ شده‌اند. این کلمات را اصلاح کرده و دقیقاً به املای رسمی ما در لیست مرجع بنویسید:\n"
                        . "- مثال: اگر در فایل «الگا نت» یا «ال گانت» بود ⬅️ املای صحیح رسمی را بنویسید: «الگانت».\n"
                        . "- مثال: اگر «دخ ترانه» بود ⬅️ «دخترانه»، اگر «مر دانه» بود ⬅️ «مردانه»، اگر «بچه گانه» بود ⬅️ «بچگانه».\n"
                        . "- مثال: اگر «پ الس» یا «پالس» بود ⬅️ «پلاس»، اگر «میالن» بود ⬅️ «میلان»، اگر «کالسیک» بود ⬅️ «کلاسیک».\n"
                        . "- اگر حروف یا کلمات به صورت معکوس چاپ شده بودند (مثلاً «هنانز تناتسی» ⬅️ «ایستات زنانه»)، جهت صحیح را بنویسید.\n\n";
            }

            $prompt .= "۳. مدیریت دقیق پیشوندها و پسوندهای رده سنی/جنسیتی:\n"
                    . "الف) حذف پیشوندهای عمومی: کلماتی نظیر «صندل»، «دمپایی»، «کفش»، «اسلیپر»، «چکمه»، «کتونی» پیشوند عمومی کالا هستند؛ آن‌ها را از ابتدای نام حذف کنید مگر اینکه بخشی از نام رسمی در لیست مرجع ما باشد (مثال: «صندل الگانت زنانه» ⬅️ بنویسید: «الگانت زنانه»).\n"
                    . "ب) حفظ قطعی پسوندهای رده سنی و جنسیتی: پسوندهای زیر نشان‌دهنده محصولات کاملاً مستقل هستند و هرگز نباید حذف یا ادغام شوند:\n"
                    . "«زنانه»، «مردانه»، «میانه»، «دخترانه»، «پسرانه»، «بچگانه»، «نقلی»، «نوپا»، «بیبی».\n"
                    . "همیشه پسوند را در انتهای نام مدل قرار دهید (مثال: «زنانه الگانت» یا «الگانت زنانه» ⬅️ خروجی: «الگانت زنانه»).\n\n"
                    . "۴. لیست مدل‌های مرجع برند «{$brandName}» در سیستم پاچین (مبنای نام‌گذاری رسمی):\n"
                    . "{$modelListText}\n\n"
                    . "۵. قالب خروجی استاندارد (بسیار مهم):\n"
                    . "خروجی شما باید فقط و فقط به صورت خط‌به‌خط بدون هیچ توضیح اضافی، بدون شماره ردیف و بدون بولت (*) باشد:\n";

            if ($extractPack) {
                $prompt .= "اگر تعداد در کارتن در فایل درج شده است:\n"
                        . "نام مدل: قیمت | کارتن: تعداد جفت\n\n"
                        . "اگر تعداد در کارتن وجود نداشت:\n"
                        . "نام مدل: قیمت\n\n";
            } else {
                $prompt .= "نام مدل: قیمت\n\n";
            }

            $prompt .= "نمونه‌های خروجی ایده‌آل:\n"
                    . "الگانت زنانه: 450000 | کارتن: 16 جفت\n"
                    . "کرومی بچگانه: 320000 | کارتن: 24 جفت\n"
                    . "پرفکت مردانه: 416000 | کارتن: 20 جفت\n"
                    . "کاسپین نقلی: 208000 | کارتن: 16 جفت\n"
                    . "میلان مردانه: 580000\n\n"
                    . "اکنون لطفاً فایل پیوست را با دقت کامل پردازش کرده و فقط لیست نهایی خط‌به‌خط را تحویل دهید.";

            echo json_encode([
                "success" => true,
                "brand_id" => $brandId,
                "brand_name" => $brandName,
                "models_count" => count($modelNames),
                "filter_existing" => $filterExisting,
                "fix_spacing" => $fixSpacing,
                "extract_pack" => $extractPack,
                "prompt" => $prompt
            ]);
            break;

        // ۱.۲. استخراج کامل مشخصات، متغیرها، سایزها و محاسبه قیمت مدل برای انتساب و پیش‌نمایش دستی
        case 'get_model_match_preview':
            $modelId = (int)($_GET['model_id'] ?? $jsonData['model_id'] ?? 0);
            $rawPrice = (float)($_GET['raw_price'] ?? $jsonData['raw_price'] ?? 0);
            $brandId = (int)($_GET['brand_id'] ?? $jsonData['brand_id'] ?? 0);
            $categoryId = (int)($_GET['category_id'] ?? $jsonData['category_id'] ?? 0);
            $overrideProfit = isset($_GET['profit_percent']) ? (float)$_GET['profit_percent'] : (isset($jsonData['profit_percent']) ? (float)$jsonData['profit_percent'] : null);
            $overridePriceUnit = !empty($_GET['price_unit']) ? $_GET['price_unit'] : (!empty($jsonData['price_unit']) ? $jsonData['price_unit'] : null);

            if ($modelId <= 0) {
                echo json_encode(["success" => false, "error" => "شناسه مدل نامعتبر است."]);
                exit;
            }

            // واکشی مشخصات مدل از دیتابیس با اتصال به برند جهت استخراج category_id
            $stmtMod = $db->prepare("
                SELECT m.id, m.name, m.code, m.brand_id, b.category_id 
                FROM models m 
                LEFT JOIN brands b ON m.brand_id = b.id 
                WHERE m.id = ?
            ");
            $stmtMod->execute([$modelId]);
            $modelData = $stmtMod->fetch(PDO::FETCH_ASSOC);

            if (!$modelData) {
                echo json_encode(["success" => false, "error" => "مدل مورد نظر در سیستم یافت نشد."]);
                exit;
            }

            if ($brandId <= 0) $brandId = (int)($modelData['brand_id'] ?? 0);
            if ($categoryId <= 0) $categoryId = (int)($modelData['category_id'] ?? 0);

            // واکشی و محاسبه قانون قیمت‌گذاری دقیق برای این مدل
            $rule = $ruleService->resolveRule($categoryId, $brandId, $modelId);
            $calculatedPrices = $ruleService->calculatePrices($rawPrice, $rule, $overrideProfit, $overridePriceUnit);

            // بررسی ساختار مدل (سایزبندی و والد ترکیبی)
            $structure = $mappingService->inspectModelStructure($modelId);
            $isMixedParent = $structure['is_mixed'] ?? false;

            // واکشی کلیه متغیرها (SKUها) و سایزهای موجود این مدل از جدول product_variants با اتصال به products
            $stmtVar = $db->prepare("
                SELECT 
                    pv.sku, 
                    pv.size, 
                    pv.full_name, 
                    pv.purchase_price, 
                    pv.base_selling_price 
                FROM product_variants pv 
                JOIN products p ON pv.product_id = p.id 
                WHERE p.model_id = ? 
                ORDER BY pv.sku ASC
            ");
            $stmtVar->execute([$modelId]);
            $variants = $stmtVar->fetchAll(PDO::FETCH_ASSOC);

            $formattedVariants = [];
            $allSizes = [];

            foreach ($variants as $v) {
                $vSize = (string)($v['size'] ?? '');
                if ($vSize !== '' && !in_array($vSize, $allSizes, true)) {
                    $allSizes[] = $vSize;
                }
                $formattedVariants[] = [
                    'sku' => $v['sku'],
                    'size' => $vSize,
                    'full_name' => $v['full_name'],
                    'old_purchase' => (float)$v['purchase_price'],
                    'old_selling' => (float)$v['base_selling_price']
                ];
            }

            // مرتب‌سازی صعودی و طبیعی سایزها
            usort($allSizes, function($a, $b) {
                $numA = (int)preg_replace('/[^0-9]/', '', $a);
                $numB = (int)preg_replace('/[^0-9]/', '', $b);
                $valA = ($numA > 1000) ? (int)substr((string)$numA, 0, 2) : $numA;
                $valB = ($numB > 1000) ? (int)substr((string)$numB, 0, 2) : $numB;
                if ($valA === $valB) return $numA - $numB;
                return $valA - $valB;
            });

            $currentPurchase = 0.0;
            $currentSelling = 0.0;
            foreach ($formattedVariants as $fv) {
                if ((float)$fv['old_purchase'] > 0) {
                    $currentPurchase = (float)$fv['old_purchase'];
                    $currentSelling = (float)$fv['old_selling'];
                    break;
                }
            }
            if ($currentPurchase <= 0 && !empty($formattedVariants)) {
                $currentPurchase = (float)$formattedVariants[0]['old_purchase'];
                $currentSelling = (float)$formattedVariants[0]['old_selling'];
            }
            $newPurchaseToman = (float)$calculatedPrices['purchase_price_toman'];
            $newSellingToman = (float)$calculatedPrices['selling_price_toman'];
            $profitPercent = (float)$calculatedPrices['profit_percent'];

            $changePercent = ($currentPurchase > 0) 
                ? round((($newPurchaseToman - $currentPurchase) / $currentPurchase) * 100, 1) 
                : 0;

            echo json_encode([
                "success" => true,
                "model" => [
                    "id" => (int)$modelData['id'],
                    "name" => $modelData['name'],
                    "code" => $modelData['code'] ?? ''
                ],
                "all_model_sizes" => array_values(array_map('strval', $allSizes)),
                "selected_sizes" => array_values(array_map('strval', $allSizes)),
                "variants" => $formattedVariants,
                "current_purchase_price" => $currentPurchase,
                "current_selling_price" => $currentSelling,
                "new_purchase_price" => $newPurchaseToman,
                "new_selling_price" => $newSellingToman,
                "profit_percent" => $profitPercent,
                "change_percent" => $changePercent,
                "is_mixed_parent" => $isMixedParent
            ]);
            break;

        // ۲. دریافت قوانین قیمت‌گذاری
        case 'get_rules':
            $rules = $ruleService->getAllRules();
            echo json_encode(["success" => true, "rules" => $rules]);
            break;

        // ۳. ذخیره قانون قیمت‌گذاری
        case 'save_rule':
            $ruleData = !empty($jsonData['rule']) ? $jsonData['rule'] : $_POST;
            $savedId = $ruleService->saveRule($ruleData);
            echo json_encode(["success" => true, "saved_id" => $savedId, "message" => "قانون قیمت‌گذاری با موفقیت ذخیره شد."]);
            break;

        // ۳.۱. دریافت قانون اختصاصی یا موثر یک برند
        case 'get_brand_rule':
            $brandId = (int)($_GET['brand_id'] ?? $jsonData['brand_id'] ?? 0);
            $categoryId = !empty($_GET['category_id']) ? (int)$_GET['category_id'] : null;
            if ($brandId <= 0) {
                echo json_encode(["success" => false, "error" => "شناسه برند الزامی است."]);
                exit;
            }
            $rule = $ruleService->resolveRule($categoryId, $brandId);
            echo json_encode(["success" => true, "rule" => $rule]);
            break;

        // ۴. دریافت نگاشت‌ها و اوررایدهای یک برند
        case 'get_mappings':
            $brandId = (int)($_GET['brand_id'] ?? $jsonData['brand_id'] ?? 0);
            if ($brandId <= 0) {
                echo json_encode(["success" => false, "error" => "شناسه برند الزامی است."]);
                exit;
            }
            $mappings = $mappingService->getMappingsForBrand($brandId);
            $overrides = $mappingService->getModelSizeOverrides($brandId);

            echo json_encode([
                "success" => true,
                "mappings" => $mappings,
                "overrides" => $overrides
            ]);
            break;

        // ۵. ذخیره نگاشت واژه
        case 'save_mapping':
            $mapData = !empty($jsonData['mapping']) ? $jsonData['mapping'] : $_POST;
            $id = !empty($mapData['id']) ? (int)$mapData['id'] : null;
            $brandId = (int)($mapData['brand_id'] ?? 0);
            $supplierTerm = $mapData['supplier_term'] ?? '';
            $pachinSuffix = $mapData['pachin_suffix'] ?? '';
            $ageGroup = !empty($mapData['age_group']) ? $mapData['age_group'] : null;
            $sizeMin = !empty($mapData['size_min']) ? (int)$mapData['size_min'] : null;
            $sizeMax = !empty($mapData['size_max']) ? (int)$mapData['size_max'] : null;

            if ($brandId <= 0 || empty($supplierTerm)) {
                echo json_encode(["success" => false, "error" => "برند و واژه تامین‌کننده الزامی است."]);
                exit;
            }

            $success = $mappingService->saveMapping($brandId, $supplierTerm, $pachinSuffix, $ageGroup, $sizeMin, $sizeMax, $id);
            echo json_encode(["success" => $success, "message" => "نگاشت با موفقیت ذخیره شد."]);
            break;

        case 'delete_mapping':
            $id = !empty($jsonData['id']) ? (int)$jsonData['id'] : (int)($_POST['id'] ?? 0);
            if ($id <= 0) {
                echo json_encode(["success" => false, "error" => "شناسه نگاشت معتبر نیست."]);
                exit;
            }
            $success = $mappingService->deleteMapping($id);
            echo json_encode(["success" => $success, "message" => $success ? "نگاشت با موفقیت حذف شد." : "خطا در حذف نگاشت."]);
            break;

        // ۶. ذخیره اورراید سایز والد ترکیبی
        case 'save_size_override':
            $ovData = !empty($jsonData['override']) ? $jsonData['override'] : $_POST;
            $brandId = (int)($ovData['brand_id'] ?? 0);
            $modelId = (int)($ovData['model_id'] ?? 0);
            $supplierTerm = $ovData['supplier_term'] ?? '';
            $sizeFilter = $ovData['size_filter'] ?? [];
            $conflictRes = $ovData['conflict_resolution'] ?? 'manual';

            if ($brandId <= 0 || $modelId <= 0 || empty($supplierTerm)) {
                echo json_encode(["success" => false, "error" => "برند، مدل و واژه تامین‌کننده الزامی هستند."]);
                exit;
            }

            $success = $mappingService->saveModelSizeOverride($brandId, $modelId, $supplierTerm, $sizeFilter, $conflictRes);
            echo json_encode(["success" => $success, "message" => "تنظیمات سایز با موفقیت ذخیره شد."]);
            break;

        // ۶.۱. دریافت کدهای متصل شده تامین‌کننده (پاپا)
        case 'get_supplier_codes':
            $brandId = (int)($_GET['brand_id'] ?? $jsonData['brand_id'] ?? 0);
            if ($brandId <= 0) {
                echo json_encode(["success" => false, "error" => "شناسه برند الزامی است."]);
                exit;
            }
            $codes = $mappingService->getSupplierCodes($brandId);
            echo json_encode(["success" => true, "codes" => $codes]);
            break;

        // ۶.۲. ذخیره اتصال کد تامین‌کننده به مدل پاچین
        case 'save_supplier_code':
            $codeData = !empty($jsonData['code_data']) ? $jsonData['code_data'] : $_POST;
            $brandId = (int)($codeData['brand_id'] ?? 0);
            $supplierCode = $codeData['supplier_code'] ?? '';
            $modelId = (int)($codeData['model_id'] ?? 0);
            $notes = $codeData['notes'] ?? null;

            if ($brandId <= 0 || empty($supplierCode) || $modelId <= 0) {
                echo json_encode(["success" => false, "error" => "برند، کد تامین‌کننده و مدل الزامی هستند."]);
                exit;
            }

            $success = $mappingService->saveSupplierCode($brandId, $supplierCode, $modelId, $notes);
            echo json_encode(["success" => $success, "message" => "اتصال کد با موفقیت ذخیره شد."]);
            break;

        // ۶.۲.۱. دریافت نگاشت‌های تأییدشده نهایی (حافظه سیستم)
        case 'get_confirmed_mappings':
            $brandId = (int)($_GET['brand_id'] ?? $jsonData['brand_id'] ?? 0);
            if ($brandId <= 0) {
                echo json_encode(["success" => false, "error" => "شناسه برند الزامی است."]);
                exit;
            }
            $confirmed = $mappingService->getConfirmedMappings($brandId);
            echo json_encode(["success" => true, "confirmed_mappings" => $confirmed]);
            break;

        // ۶.۲.۲. ذخیره انفرادی اتصال تأییدشده نهایی (به خاطر سپردن اتصال مدل)
        case 'save_confirmed_mapping':
            $mapData = !empty($jsonData['mapping_data']) ? $jsonData['mapping_data'] : $jsonData;
            $brandId = (int)($mapData['brand_id'] ?? 0);
            $supplierName = trim($mapData['supplier_name'] ?? ($mapData['extracted_name'] ?? ''));
            $supplierCode = $mapData['supplier_code'] ?? ($mapData['code'] ?? null);
            $modelId = (int)($mapData['model_id'] ?? 0);
            $modelName = $mapData['model_name'] ?? null;
            $selectedSizes = $mapData['selected_sizes'] ?? null;
            $isConfirmed = isset($mapData['is_confirmed']) ? (bool)$mapData['is_confirmed'] : true;

            if ($brandId <= 0 || empty($supplierName) || $modelId <= 0) {
                echo json_encode(["success" => false, "error" => "شناسه برند، نام قلم و مدل الزامی هستند."]);
                exit;
            }

            $success = $mappingService->saveConfirmedMapping($brandId, $supplierName, $supplierCode, $modelId, $modelName, $selectedSizes, $isConfirmed);
            echo json_encode(["success" => $success, "message" => "اتصال مدل با موفقیت در حافظه سیستم ثبت شد."]);
            break;

        // ۶.۲.۳. ذخیره دسته‌ای اتصالات تأییدشده نهایی
        case 'batch_save_confirmed_mappings':
            $brandId = (int)($jsonData['brand_id'] ?? 0);
            $items = $jsonData['items'] ?? [];
            if ($brandId <= 0 || empty($items)) {
                echo json_encode(["success" => false, "error" => "شناسه برند و اقلام الزامی هستند."]);
                exit;
            }
            $savedCount = $mappingService->batchSaveConfirmedMappings($brandId, $items);
            echo json_encode(["success" => true, "saved_count" => $savedCount, "message" => "تعداد $savedCount اتصال با موفقیت در حافظه ذخیره شدند."]);
            break;

        // ۶.۲.۴. لغو اتصال تأییدشده نهایی (فراموشی اتصال)
        case 'delete_confirmed_mapping':
            $brandId = (int)($jsonData['brand_id'] ?? 0);
            $supplierName = trim($jsonData['supplier_name'] ?? ($jsonData['extracted_name'] ?? ''));
            $supplierCode = !empty($jsonData['supplier_code']) ? trim($jsonData['supplier_code']) : null;
            if ($brandId <= 0 || (empty($supplierName) && empty($supplierCode))) {
                echo json_encode(["success" => false, "error" => "شناسه برند و نام یا کد قلم الزامی هستند."]);
                exit;
            }
            $success = $mappingService->deleteConfirmedMapping($brandId, $supplierName, $supplierCode);
            echo json_encode(["success" => $success, "message" => "اتصال مدل با موفقیت از حافظه خارج شد."]);
            break;

        // ۶.۳. دریافت واژه‌نامه و قوانین تصحیح کلمات غلط PDF
        case 'get_word_corrections':
            $brandId = isset($_GET['brand_id']) ? (int)$_GET['brand_id'] : (!empty($jsonData['brand_id']) ? (int)$jsonData['brand_id'] : null);
            $corrections = $mappingService->getWordCorrections($brandId);
            echo json_encode(["success" => true, "corrections" => $corrections]);
            break;

        // ۶.۴. ذخیره قاعده تصحیح کلمه
        case 'save_word_correction':
            $cData = !empty($jsonData['correction']) ? $jsonData['correction'] : $_POST;
            $wrongWord = trim($cData['wrong_word'] ?? '');
            $correctWord = trim($cData['correct_word'] ?? '');
            $brandId = !empty($cData['brand_id']) ? (int)$cData['brand_id'] : null;
            $isRegex = !empty($cData['is_regex']) ? (bool)$cData['is_regex'] : false;
            $description = $cData['description'] ?? null;

            if (empty($wrongWord) || empty($correctWord)) {
                echo json_encode(["success" => false, "error" => "کلمه اشتباه و کلمه صحیح الزامی هستند."]);
                exit;
            }

            $id = $mappingService->saveWordCorrection($wrongWord, $correctWord, $brandId, $isRegex, $description);
            echo json_encode(["success" => true, "id" => $id, "message" => "قاعده تصحیح با موفقیت ذخیره شد."]);
            break;

        // ۶.۵. حذف قاعده تصحیح کلمه
        case 'delete_word_correction':
            $id = (int)($_POST['id'] ?? $jsonData['id'] ?? $_GET['id'] ?? 0);
            if ($id <= 0) {
                echo json_encode(["success" => false, "error" => "شناسه قاعده الزامی است."]);
                exit;
            }
            $success = $mappingService->deleteWordCorrection($id);
            echo json_encode(["success" => $success, "message" => "قاعده با موفقیت حذف شد."]);
            break;

        // ۷. پارس و استخراج فایل (PDF یا CSV یا متن خام)
        case 'parse_file':
            $parseBrandId = (int)($_POST['brand_id'] ?? $jsonData['brand_id'] ?? $_GET['brand_id'] ?? 0);
            $wordCorrections = $mappingService->getWordCorrections($parseBrandId > 0 ? $parseBrandId : null);
            $priceUnit = trim($_POST['price_unit'] ?? $jsonData['price_unit'] ?? 'rial');

            // الف) بررسی آپلود فایل فیزیکی
            if (isset($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK) {
                $tmpPath = $_FILES['file']['tmp_name'];
                $fileName = $_FILES['file']['name'];
                $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

                if ($ext === 'pdf') {
                    $res = $pdfParser->parsePdf($tmpPath, ['file' => $fileName], $wordCorrections);
                } elseif (in_array($ext, ['csv', 'txt', 'tsv'])) {
                    $res = $csvParser->parse($tmpPath, true, $wordCorrections, $priceUnit);
                } else {
                    echo json_encode(["success" => false, "error" => "فرمت فایل پشتیبانی نمی‌شود (فقط PDF یا CSV)."]);
                    exit;
                }

                $res['source_file_name'] = $fileName;
                echo json_encode($res);
                exit;
            }

            // ب) بررسی ورود مستقیم مسیر فایل یا متن خام در JSON یا POST
            $filePath = $_POST['file_path'] ?? $jsonData['file_path'] ?? '';
            $rawText = $_POST['raw_text'] ?? $jsonData['raw_text'] ?? '';

            if (!empty($filePath) && file_exists($filePath)) {
                $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
                if ($ext === 'pdf') {
                    $res = $pdfParser->parsePdf($filePath, ['file' => basename($filePath)], $wordCorrections);
                } else {
                    $res = $csvParser->parse($filePath, true, $wordCorrections, $priceUnit);
                }
                $res['source_file_name'] = basename($filePath);
                echo json_encode($res);
                exit;
            } elseif (!empty($rawText)) {
                $res = $csvParser->parse($rawText, false, $wordCorrections, $priceUnit);
                $res['source_file_name'] = 'ورودی متنی دستی';
                echo json_encode($res);
                exit;
            } else {
                echo json_encode(["success" => false, "error" => "هیچ فایل یا متنی برای پردازش ارسال نشده است."]);
                exit;
            }
            break;

        // ۸. پیش‌نمایش تطبیق (Matching Preview)
        case 'preview_matching':
            $items = $jsonData['items'] ?? [];
            $brandId = (int)($jsonData['brand_id'] ?? 0);
            $categoryId = !empty($jsonData['category_id']) ? (int)$jsonData['category_id'] : null;
            $profitPercent = isset($jsonData['profit_percent']) && $jsonData['profit_percent'] !== '' ? (float)$jsonData['profit_percent'] : null;
            $priceUnit = !empty($jsonData['price_unit']) ? trim($jsonData['price_unit']) : null;

            if (empty($items) || $brandId <= 0) {
                echo json_encode(["success" => false, "error" => "اقلام استخراج‌شده و برند الزامی هستند."]);
                exit;
            }

            $preview = $matcherEngine->matchAndPreview($items, $brandId, $categoryId, $profitPercent, $priceUnit);
            echo json_encode($preview);
            break;

        // ۹. اعمال نهایی تغییرات قیمت
        case 'apply_updates':
            $itemsToApply = $jsonData['items_to_apply'] ?? [];
            $metadata = $jsonData['metadata'] ?? [];

            if (empty($itemsToApply)) {
                echo json_encode(["success" => false, "error" => "لیست اقلام برای اعمال تغییرات خالی است."]);
                exit;
            }

            $result = $executor->executeUpdates($itemsToApply, $metadata);
            echo json_encode($result);
            break;

        // ۱۰. دریافت تاریخچه بچ‌ها
        case 'get_batches':
            $limit = min(100, max(1, (int)($_GET['limit'] ?? 30)));
            $brandId = !empty($_GET['brand_id']) ? (int)$_GET['brand_id'] : null;

            $whereClause = "";
            $params = [];
            if ($brandId) {
                $whereClause = "WHERE b.brand_id = ?";
                $params[] = $brandId;
            }

            $sql = "
                SELECT 
                    b.*,
                    br.name as brand_name,
                    c.name as category_name
                FROM price_update_batches b
                JOIN brands br ON b.brand_id = br.id
                LEFT JOIN categories c ON b.category_id = c.id
                $whereClause
                ORDER BY b.created_at DESC 
                LIMIT $limit
            ";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $batches = $stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode(["success" => true, "batches" => $batches]);
            break;

        // ۱۱. مشاهده ریز جزئیات یک بچ
        case 'get_batch_detail':
            $batchId = $_GET['batch_id'] ?? $jsonData['batch_id'] ?? '';
            if (empty($batchId)) {
                echo json_encode(["success" => false, "error" => "شناسه بچ الزامی است."]);
                exit;
            }

            $stmtB = $db->prepare("
                SELECT b.*, br.name as brand_name, c.name as category_name
                FROM price_update_batches b
                JOIN brands br ON b.brand_id = br.id
                LEFT JOIN categories c ON b.category_id = c.id
                WHERE b.id = ?
            ");
            $stmtB->execute([$batchId]);
            $batch = $stmtB->fetch(PDO::FETCH_ASSOC);

            if (!$batch) {
                echo json_encode(["success" => false, "error" => "بچ با این شناسه یافت نشد."]);
                exit;
            }

            $stmtLogs = $db->prepare("
                SELECT * FROM price_update_logs 
                WHERE batch_id = ? 
                ORDER BY model_name, size ASC
            ");
            $stmtLogs->execute([$batchId]);
            $logs = $stmtLogs->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                "success" => true,
                "batch" => $batch,
                "logs" => $logs
            ]);
            break;

        // ۱۲. دریافت خطاهای ثبت‌شده
        case 'get_errors':
            $limit = min(100, max(1, (int)($_GET['limit'] ?? 50)));
            $stmtErr = $db->query("
                SELECT e.*, br.name as brand_name
                FROM price_update_errors e
                LEFT JOIN brands br ON e.brand_id = br.id
                ORDER BY e.occurred_at DESC 
                LIMIT $limit
            ");
            $errors = $stmtErr->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(["success" => true, "errors" => $errors]);
            break;

        // ۱۳. تاریخچه تغییرات قیمت یک مدل برای نمایش نمودار و روند زمانی
        case 'get_model_price_history':
            $modelId = (int)($_GET['model_id'] ?? $jsonData['model_id'] ?? 0);
            if ($modelId <= 0) {
                echo json_encode(["success" => false, "error" => "شناسه مدل الزامی است."]);
                exit;
            }

            // واکشی مشخصات مدل
            $stmtM = $db->prepare("SELECT m.id, m.name, m.code, b.name as brand_name FROM models m LEFT JOIN brands b ON m.brand_id = b.id WHERE m.id = ?");
            $stmtM->execute([$modelId]);
            $modelInfo = $stmtM->fetch(PDO::FETCH_ASSOC);

            if (!$modelInfo) {
                echo json_encode(["success" => false, "error" => "مدل یافت نشد."]);
                exit;
            }

            // واکشی تاریخچه تغییرات قیمت از لاگ‌ها (گروه‌بندی بر اساس تاریخ و بچ)
            $stmtHist = $db->prepare("
                SELECT 
                    batch_id,
                    MIN(old_purchase_price) as old_purchase_price,
                    MIN(new_purchase_price) as new_purchase_price,
                    MIN(old_selling_price) as old_selling_price,
                    MIN(new_selling_price) as new_selling_price,
                    change_percent,
                    source_file,
                    applied_by,
                    applied_at
                FROM price_update_logs 
                WHERE model_id = ?
                GROUP BY batch_id, applied_at, new_purchase_price, new_selling_price
                ORDER BY applied_at ASC
            ");
            $stmtHist->execute([$modelId]);
            $history = $stmtHist->fetchAll(PDO::FETCH_ASSOC);

            // واکشی قیمت‌های زنده فعلی از جدول product_variants
            $stmtCurr = $db->prepare("
                SELECT 
                    MIN(pv.purchase_price) as current_purchase,
                    MIN(pv.base_selling_price) as current_selling,
                    COUNT(*) as variant_count
                FROM product_variants pv
                JOIN products p ON pv.product_id = p.id
                WHERE p.model_id = ?
            ");
            $stmtCurr->execute([$modelId]);
            $currentPrices = $stmtCurr->fetch(PDO::FETCH_ASSOC);

            echo json_encode([
                "success" => true,
                "model" => $modelInfo,
                "current" => $currentPrices,
                "history" => $history
            ]);
            break;

        default:
            echo json_encode(["success" => false, "error" => "دستور نامعتبر است: " . htmlspecialchars($action)]);
            break;
    }

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "error" => "خطای پیش‌بینی‌نشده سرور: " . $e->getMessage()
    ]);
}
