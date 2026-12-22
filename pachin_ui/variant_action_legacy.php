<?php
/**
 * ===================================================================
 *  variant_action_legacy.php - پردازشگر فرم ایجاد و ویرایش محصول
 * ===================================================================
 * ...
 */

// Prevent unwanted output
ob_start();
error_reporting(E_ALL);
ini_set('display_errors', 0);

// Register shutdown function to catch fatal errors
register_shutdown_function(function() {
    $error = error_get_last();
    if ($error && ($error['type'] === E_ERROR || $error['type'] === E_PARSE || $error['type'] === E_CORE_ERROR || $error['type'] === E_COMPILE_ERROR)) {
        // Clean buffer
        if (ob_get_length()) ob_clean();
        
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode([
            'success' => false,
            'error' => 'Fatal Error: ' . $error['message'] . ' in ' . $error['file'] . ' on line ' . $error['line']
        ]);
        exit();
    }
});

session_start();
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
require_once 'api_client_legacy.php';

if (!isset($_SESSION['user_logged_in'])) {
    // اگر درخواست AJAX است، پاسخ 401 بده
    if (strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false) {
        if (ob_get_length()) ob_clean();
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'لطفا ابتدا وارد شوید.']);
        exit();
    }
    header('Location: login.php');
    exit();
}

// تشخیص نوع درخواست (JSON یا POST معمولی)
$is_json_request = (strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false);
$data = [];

if ($is_json_request) {
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        if (ob_get_length()) ob_clean();
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid JSON payload']);
        exit();
    }
} else {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Location: products.php');
        exit();
    }
    $data = $_POST;
}

/**
 * تابع کمکی برای استانداردسازی حروف فارسی (ی و ک)
 * این تابع برای جلوگیری از مشکلات جستجو در نرم‌افزار حسابداری اضافه شده است.
 */
function normalize_persian_chars($string) {
    if (empty($string)) return $string;
    $replacements = [
        'ی' => 'ي', // Persian Ye to Arabic Yeh (Fix for Accounting DB)
        'ك' => 'ک', // Arabic Kaf to Persian Kaf (User confirmed Persian Kaf works)
        '٤' => '۴',
        '٥' => '۵',
        '٦' => '۶',
        'ة' => 'ه'
    ];
    return strtr($string, $replacements);
}

/**
 * تابع کمکی برای ارسال پاسخ نهایی
 */
function send_response($is_json, $success, $message, $redirect_url = null) {
    if ($is_json) {
        if (ob_get_length()) ob_clean(); // Clean any previous output/warnings
        header('Content-Type: application/json');
        echo json_encode([
            'success' => $success,
            'message' => $message,
            'error' => $success ? null : $message, // برای سازگاری با فرانت
            'redirect_url' => $redirect_url
        ]);
        exit();
    } else {
        $_SESSION['message'] = $message;
        $_SESSION['message_type'] = $success ? 'success' : 'danger';
        if ($redirect_url) {
            header("Location: $redirect_url");
        } else {
            header("Location: products.php");
        }
        exit();
    }
}

/**
 * تابع کمکی برای ضمیمه کردن تگ‌ها به یک SKU
 */
function sync_tags($taggable_id, $tag_ids, $taggable_type = 'variant') {
    // Parent edits may intentionally clear all tags. Keep legacy Variant/Create behavior unchanged.
    $allowEmpty = ($taggable_type === 'product');
    if (is_array($tag_ids) && !empty($taggable_id) && ($allowEmpty || !empty($tag_ids))) {
        $tag_sync_data = [
            'taggable_type' => $taggable_type,
            'taggable_id'   => (string)$taggable_id,
            'tag_ids'       => array_map('intval', $tag_ids)
        ];
        // استفاده از call_api برای ثبت خطاها در صورت وجود
        try {
            call_api('POST', '/taggables.php', $tag_sync_data);
        } catch (Throwable $e) {
            // خطا در تگ نباید کل فرآیند را متوقف کند، فقط لاگ می‌شود
            error_log("Error syncing tags for {$taggable_type} {$taggable_id}: " . $e->getMessage());
        }
    }
}

// --- استخراج داده‌ها ---
$action = $data['action'] ?? '';
// اصلاح منطق تشخیص حالت متغیر:
// 1. اگر product_mode ارسال شده و برابر variable است.
// 2. یا اگر color_ids ارسال شده (چون در حالت ساده غیرفعال می‌شود و ارسال نمی‌گردد).
$is_variable_mode = ($action !== 'edit') && (
    (isset($data['product_mode']) && $data['product_mode'] === 'variable') ||
    (isset($data['color_ids']) && !empty($data['color_ids']))
);

$secondary_warehouse_id = !empty($data['secondary_accounting_warehouse_id']) ? (int)$data['secondary_accounting_warehouse_id'] : null;
$tag_ids = $data['tag_ids'] ?? [];
$description = $data['description'] ?? '';

// --- شروع منطق ---

try {

    // حالت ویرایش: صریحاً بین Parent و Variant تفکیک می‌شود.
    if ($action === 'edit') {
        $edit_scope = $data['edit_scope'] ?? '';
        $parent_product_id = (int)($data['parent_product_id'] ?? 0);
        $reference_sku = trim((string)($data['reference_sku'] ?? $data['sku'] ?? ''));

        if (!in_array($edit_scope, ['parent', 'variant'], true)) {
            throw new Exception("حالت ویرایش نامعتبر است.");
        }
        if ($parent_product_id <= 0 || $reference_sku === '') {
            throw new Exception("شناسه والد یا SKU مرجع ارسال نشده است.");
        }

        $normalizeMulti = function($val) {
            if (is_array($val)) {
                $clean = array_values(array_unique(array_filter(array_map(fn($x) => trim((string)$x), $val), fn($x) => $x !== '')));
                return !empty($clean) ? implode(', ', $clean) : null;
            }
            $s = trim((string)$val);
            if ($s === '') return null;
            $parts = preg_split('/[,،]+/u', $s) ?: [];
            $clean = array_values(array_unique(array_filter(array_map('trim', $parts), fn($x) => $x !== '')));
            return !empty($clean) ? implode(', ', $clean) : null;
        };
        $normalizeCustomSpecs = function($val) {
            if ($val === null) return null;
            if (is_string($val)) {
                $t = trim($val);
                if ($t === '') return null;
                $dec = json_decode($t, true);
                if (json_last_error() !== JSON_ERROR_NONE || !is_array($dec)) return null;
                $val = $dec;
            }
            if (!is_array($val)) return null;
            $clean = [];
            foreach ($val as $k => $v) {
                $key = trim((string)$k);
                if ($key === '') continue;
                if (is_array($v)) {
                    $items = array_values(array_unique(array_filter(array_map(fn($x) => trim((string)$x), $v), fn($x) => $x !== '')));
                    if (!empty($items)) $clean[$key] = $items;
                } else {
                    $s = trim((string)$v);
                    if ($s !== '') $clean[$key] = $s;
                }
            }
            return !empty($clean) ? $clean : null;
        };
        $custom_specs = array_key_exists('custom_specs', $data) ? $normalizeCustomSpecs($data['custom_specs']) : null;

        $productData = [
            'edit_scope' => $edit_scope,
            'parent_product_id' => $parent_product_id,
            'reference_sku' => $reference_sku,

            // Immutable Parent identity, sent for validation and data completeness.
            'brand_id' => (int)($data['brand_id'] ?? 0),
            'model_id' => (int)($data['model_id'] ?? 0),

            // Parent-level data. Variant scope ignores these on the server.
            'category_id' => !empty($data['category_id']) ? (int)$data['category_id'] : null,
            'description' => (string)($data['description'] ?? ''),
            ...($edit_scope === 'parent' ? ['custom_specs' => $custom_specs] : []),

            // Variant identity, also sent for server-side consistency checks.
            'sku' => trim((string)($data['sku'] ?? $reference_sku)),
            'color_id' => !empty($data['color_id']) ? (int)$data['color_id'] : null,
            'size' => isset($data['size']) ? (string)$data['size'] : null,

            // Variant-level editable names (sent only in variant scope)
            ...($edit_scope === 'variant' ? [
                'full_name' => isset($data['full_name']) ? trim((string)$data['full_name']) : null,
                'accounting_name' => isset($data['accounting_name'])
                    ? (trim((string)$data['accounting_name']) !== '' ? mb_substr(trim((string)$data['accounting_name']), 0, 50, 'UTF-8') : null)
                    : null,
            ] : []),

            // Variant-level data.
            'ItemCode' => !empty($data['ItemCode']) ? (int)$data['ItemCode'] : null,
            'purchase_price' => (float)($data['purchase_price'] ?? 0),
            'base_selling_price' => (float)($data['base_selling_price'] ?? 0),
            'sales_type' => $data['sales_type'] ?? 'RETAIL',
            'gender' => $normalizeMulti($data['gender'] ?? null),
            'age_group' => $normalizeMulti($data['age_group'] ?? null),
            'pack_size' => max(1, (int)($data['pack_size'] ?? 1)),
            'default_accounting_warehouse_id' => !empty($data['default_accounting_warehouse_id'])
                ? (int)$data['default_accounting_warehouse_id'] : null,
            'secondary_accounting_warehouse_id' => !empty($data['secondary_accounting_warehouse_id'])
                ? (int)$data['secondary_accounting_warehouse_id'] : null
        ];

        if ($edit_scope === 'variant') {
            if ($productData['sku'] === '') {
                throw new Exception("SKU متغیر برای ویرایش مشخص نشده است.");
            }
            if ($productData['base_selling_price'] > 0 &&
                $productData['purchase_price'] > 0 &&
                $productData['base_selling_price'] < $productData['purchase_price']) {
                throw new Exception("قیمت فروش نمی‌تواند کمتر از قیمت خرید باشد.");
            }
        }

        $result = call_api('POST', '/product_importer.php', [$productData]);

        if (isset($result['success']) && $result['success'] === true) {
            // Tags are Parent-level in the editor. Only Parent Mode may change them.
            if ($edit_scope === 'parent') {
                sync_tags((string)$parent_product_id, $tag_ids, 'product');
            }

            send_response(
                $is_json_request,
                true,
                $edit_scope === 'parent'
                    ? "اطلاعات محصول اصلی با موفقیت ذخیره شد."
                    : "اطلاعات متغیر با موفقیت ذخیره شد.",
                'products.php'
            );
        }

        throw new Exception($result['error'] ?? $result['message'] ?? 'خطا در ذخیره اطلاعات ویرایش.');
    }

    // حالت ۳: تایید نهایی و ایجاد محصولات متغیر
    if ($action === 'confirm_create') {
        $products_to_create = [];
        if (!empty($data['selected_variants'])) {
            foreach ($data['selected_variants'] as $index => $variant_encoded) {
                // Decode base64 first, then JSON
                $variant_json = base64_decode($variant_encoded);
                $variant_data = json_decode($variant_json, true);
                
                if (!is_array($variant_data)) {
                    error_log("Error decoding variant data index $index: " . json_last_error_msg());
                    continue; 
                }
                
                // موجودی اصلی
                $variant_data['initial_stock'] = (int)($data['initial_stock_values'][$index] ?? 0);
                
                // موجودی پشتیبان (اگر ستونش وجود داشت و ارسال شده بود)
                if (isset($data['initial_stock_secondary_values'][$index])) {
                    $variant_data['initial_stock_secondary'] = (int)$data['initial_stock_secondary_values'][$index];
                }

                // ویرایش دستی نام کامل و نام برلیان توسط اپراتور در صفحه تایید
                if (isset($data['full_names'][$index]) && trim((string)$data['full_names'][$index]) !== '') {
                    $variant_data['full_name'] = trim((string)$data['full_names'][$index]);
                }
                if (isset($data['accounting_names'][$index])) {
                    $rawAcc = trim((string)$data['accounting_names'][$index]);
                    $variant_data['accounting_name'] = $rawAcc !== '' ? mb_substr($rawAcc, 0, 50, 'UTF-8') : null;
                }

                // توضیحات (اگر در داده‌های تایید شده نبود، از ورودی اصلی بگیر - هرچند معمولاً در variant_data هست)
                if (!isset($variant_data['description'])) {
                    $variant_data['description'] = $description;
                }

                $products_to_create[] = $variant_data;
            }
        }

        if (!empty($products_to_create)) {
            $created_variants = call_api('POST', '/product_importer.php', $products_to_create);

            if (!empty($created_variants) && isset($created_variants['created_skus']) && is_array($created_variants['created_skus'])) {
                // ضمیمه کردن تگ‌ها با استفاده از SKUهای برگشتی
                foreach ($created_variants['created_skus'] as $item) {
                    if(isset($item['sku'])) {
                        sync_tags($item['sku'], $tag_ids);
                    }
                }
                send_response($is_json_request, true, "تعداد " . count($created_variants['created_skus']) . " محصول با موفقیت ایجاد شد.", 'products.php');
            } elseif (!empty($created_variants) && isset($created_variants['success']) && $created_variants['success']) {
                 // Success but no SKU list? Should not happen with latest update, but handle gracefully.
                 send_response($is_json_request, true, "محصولات با موفقیت ایجاد شدند.", 'products.php');
            } else {
                send_response($is_json_request, false, "API پاسخی برنگرداند یا خطایی رخ داد.");
            }
        } else {
            send_response($is_json_request, false, "هیچ محصولی برای ایجاد انتخاب نشده است.");
        }

    // حالت ۲: ساخت لیست محصولات متغیر برای تایید کاربر
    } elseif ($is_variable_mode) {
        $color_ids = $data['color_ids']; // باید آرایه باشد
        // نرمال‌سازی سایزها: پشتیبانی از آرایه یا رشته با انواع جداکننده‌ها (*, ., ,, ،, فاصله، اسلش، سمیکالن و ...)
        if (isset($data['sizes']) && is_array($data['sizes'])) {
            $raw_sizes = $data['sizes'];
        } else {
            $sizes_str = (string)($data['sizes'] ?? '');
            // تبدیل ارقام فارسی و عربی به انگلیسی
            $persian_digits = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
            $arabic_digits  = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
            $english_digits = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
            $sizes_str = str_replace($persian_digits, $english_digits, $sizes_str);
            $sizes_str = str_replace($arabic_digits, $english_digits, $sizes_str);

            // جداسازی بر اساس انواع جداکننده‌ها: ستاره *، دات (نقطه) .، کاما انگلیسی ,، کاما فارسی ،، سمیکالن ;، اسلش /، خط جدید و فاصله
            $raw_sizes = preg_split('/[*.,،;\/\s\n\r]+/u', $sizes_str, -1, PREG_SPLIT_NO_EMPTY);
        }

        $sizes = [];
        if (!empty($raw_sizes) && is_array($raw_sizes)) {
            foreach ($raw_sizes as $sz) {
                $trimmed = trim((string)$sz);
                if ($trimmed !== '' && !in_array($trimmed, $sizes, true)) {
                    $sizes[] = $trimmed;
                }
            }
        }

        if (empty($sizes)) {
            $sizes = ['OS'];
        }
        
        $brand_id = (int)$data['brand_id'];
        $model_id = (int)$data['model_id'];
        $category_id = !empty($data['category_id']) ? (int)$data['category_id'] : null;
        $is_truly_variable = isset($data['is_truly_variable']) ? 1 : 0;
        $gender = is_array($data['gender'] ?? null)
            ? implode(', ', array_values(array_unique(array_filter(array_map('trim', $data['gender'])))))
            : (string)($data['gender'] ?? '');
        $age_group_raw = $data['age_group'] ?? '';
        $age_group_norm = is_array($age_group_raw)
            ? implode(', ', array_values(array_unique(array_filter(array_map('trim', $age_group_raw)))))
            : (string)$age_group_raw;
        $var_custom_specs = null;
        if (isset($data['custom_specs'])) {
            $rawCs = $data['custom_specs'];
            if (is_string($rawCs) && trim($rawCs) !== '') {
                $dec = json_decode($rawCs, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($dec) && !empty($dec)) $var_custom_specs = $dec;
            } elseif (is_array($rawCs) && !empty($rawCs)) {
                $var_custom_specs = $rawCs;
            }
        }
        $age_group = $data['age_group'] ?? '';

        // دریافت نام‌ها و متادیتای نام‌گذاری (سئویی + برلیان)
        $brand_result = call_api('GET', '/brands.php?id=' . $brand_id);
        $brand_name = $brand_result['name'] ?? '';
        $brand_short_name = $brand_result['short_name'] ?? '';
        $show_in_title = isset($brand_result['show_in_title']) ? (int)$brand_result['show_in_title'] : 1;

        $model_result = call_api('GET', '/models.php?id=' . $model_id);
        $model_name = $model_result['name'] ?? '';

        // ارث‌بری title_prefix و short_prefix از دسته یا والد
        $cat_title_prefix = '';
        $cat_short_prefix = '';
        $is_legacy_cat = false;
        if ($category_id) {
            $cat_details = call_api('GET', '/categories.php?id=' . $category_id . '&details=1');
            $chain = [];
            if (!empty($cat_details['ancestors']) && is_array($cat_details['ancestors'])) {
                $chain = $cat_details['ancestors'];
            }
            if (!empty($cat_details['category']) && is_array($cat_details['category'])) {
                $chain[] = $cat_details['category'];
            } elseif (is_array($cat_details) && isset($cat_details['id'])) {
                $chain[] = $cat_details;
            }
            if (!empty($chain)) {
                $root_cat_id = (int)($chain[0]['id'] ?? 0);
                $is_legacy_cat = in_array($root_cat_id, [1, 2, 6], true);
                for ($ci = count($chain) - 1; $ci >= 0; $ci--) {
                    if ($cat_title_prefix === '' && !empty($chain[$ci]['title_prefix'])) {
                        $cat_title_prefix = trim((string)$chain[$ci]['title_prefix']);
                    }
                    if ($cat_short_prefix === '' && !empty($chain[$ci]['short_prefix'])) {
                        $cat_short_prefix = trim((string)$chain[$ci]['short_prefix']);
                    }
                }
            }
        }

        $nameServiceFile = __DIR__ . '/../central_api/services/ProductNameService.php';
        if (file_exists($nameServiceFile)) {
            require_once $nameServiceFile;
        }

        $all_colors_result = call_api('GET', '/colors.php', ['limit' => 500]);
        $all_colors = [];
        if (isset($all_colors_result['data'])) {
            foreach ($all_colors_result['data'] as $color) {
                $all_colors[$color['id']] = $color['name'];
            }
        }

        $variants_to_confirm = [];
        foreach ($color_ids as $color_id) {
            foreach ($sizes as $size) {
                if (empty($size)) continue;

                $color_name = $all_colors[(int)$color_id] ?? '';
                if (class_exists('ProductNameService')) {
                    $nameParams = [
                        'title_prefix' => $cat_title_prefix,
                        'short_prefix' => $cat_short_prefix,
                        'brand_name' => $brand_name,
                        'brand_short_name' => $brand_short_name,
                        'show_in_title' => $show_in_title,
                        'model_name' => $model_name,
                        'color_name' => $color_name,
                        'size' => $size,
                        'is_legacy' => $is_legacy_cat,
                    ];
                    $full_name = ProductNameService::formatSeoName($nameParams);
                    $accounting_name = ($is_legacy_cat && $cat_short_prefix === '')
                        ? null
                        : ProductNameService::formatBerelianName($nameParams);
                } else {
                    $full_name = normalize_persian_chars(trim("{$brand_name} {$model_name} {$color_name} {$size}"));
                    $accounting_name = null;
                }

                $variants_to_confirm[] = [
                    'full_name' => $full_name,
                    'accounting_name' => $accounting_name,
                    'brand_id' => $brand_id,
                    'model_id' => $model_id,
                    'category_id' => $category_id,
                    'color_id' => (int)$color_id,
                    'size' => $size,
                    'gender' => $gender,
                    'age_group' => $age_group_norm !== '' ? $age_group_norm : $age_group,
                    'description' => $description, // Added description
                    'custom_specs' => $var_custom_specs,
                    'is_variable' => $is_truly_variable,
                    'item_code' => !empty($data['ItemCode']) ? (int)$data['ItemCode'] : null,
                    'purchase_price' => (float)($data['purchase_price'] ?? 0),
                    'base_selling_price' => (float)($data['base_selling_price'] ?? 0),
                    'sales_type' => 'RETAIL',
                    'pack_size' => 1,
                    'initial_stock' => (int)($data['initial_stock'] ?? 0),
                    'initial_stock_secondary' => (int)($data['initial_stock_2'] ?? 0),
                    'default_accounting_warehouse_id' => !empty($data['default_accounting_warehouse_id']) ? (int)$data['default_accounting_warehouse_id'] : null,
                    'secondary_accounting_warehouse_id' => $secondary_warehouse_id
                ];
            }
        }

        // ذخیره در سشن
        $_SESSION['variants_for_confirmation'] = $variants_to_confirm;
        $_SESSION['tags_for_confirmation'] = $tag_ids;

        // هدایت به صفحه تایید
        send_response($is_json_request, true, "محاسبه انجام شد. در حال انتقال به صفحه تایید...", 'variant_confirmation_legacy.php');

    // حالت ۱: ایجاد یا ویرایش یک محصول ساده
    } else {
        $productData = [
            'full_name' => trim((string)($data['full_name'] ?? '')),
            'accounting_name' => isset($data['accounting_name']) && trim((string)$data['accounting_name']) !== ''
                ? mb_substr(trim((string)$data['accounting_name']), 0, 50, 'UTF-8')
                : null,
            'brand_id' => (int)($data['brand_id'] ?? 0),
            'model_id' => (int)($data['model_id'] ?? 0),
            'category_id' => !empty($data['category_id']) ? (int)$data['category_id'] : null,
            'color_id' => (int)($data['color_id'] ?? 0),
            'size' => trim((string)($data['size'] ?? '')) !== '' ? trim((string)$data['size']) : 'OS',
            'gender' => is_array($data['gender'] ?? null)
                ? implode(', ', array_values(array_unique(array_filter(array_map('trim', $data['gender'])))))
                : ($data['gender'] ?? ''),
            'age_group' => is_array($data['age_group'] ?? null)
                ? implode(', ', array_values(array_unique(array_filter(array_map('trim', $data['age_group'])))))
                : ($data['age_group'] ?? ''),
            'description' => $description, // Added description
            'custom_specs' => (function() use ($data) {
                if (!isset($data['custom_specs'])) return null;
                $rawCs = $data['custom_specs'];
                if (is_string($rawCs) && trim($rawCs) !== '') {
                    $dec = json_decode($rawCs, true);
                    return (json_last_error() === JSON_ERROR_NONE && is_array($dec) && !empty($dec)) ? $dec : null;
                }
                return (is_array($rawCs) && !empty($rawCs)) ? $rawCs : null;
            })(),
            'initial_stock' => (int)($data['initial_stock'] ?? 0),
            'initial_stock_secondary' => (int)($data['initial_stock_2'] ?? 0),
            'item_code' => !empty($data['ItemCode']) ? (int)$data['ItemCode'] : null,
            'purchase_price' => (float)($data['purchase_price'] ?? 0),
            'base_selling_price' => (float)($data['base_selling_price'] ?? 0),
            'wholesale_selling_price' => (float)($data['wholesale_selling_price'] ?? 0),
            'sales_type' => $data['sales_type'] ?? 'RETAIL',
            'pack_size' => (int)($data['pack_size'] ?? 1),
            'default_accounting_warehouse_id' => !empty($data['default_accounting_warehouse_id']) ? (int)$data['default_accounting_warehouse_id'] : null,
            'secondary_accounting_warehouse_id' => $secondary_warehouse_id
        ];

        // اگر در حالت ویرایش هستیم
        if ($action === 'edit' && !empty($data['sku'])) {
            $productData['sku'] = $data['sku'];
        }

        $result = call_api('POST', '/product_importer.php', [$productData]);

        if ((isset($result['success']) && $result['success'] === true) || (!empty($result) && !isset($result['error']))) {
            // Sync tags
            $sku = null;
            // Try to find the SKU of the processed product
            if (!empty($result[0]['sku'])) {
                $sku = $result[0]['sku'];
            } elseif ($action === 'edit' && !empty($data['sku'])) {
                $sku = $data['sku'];
            }

            if ($sku) {
                sync_tags($sku, $tag_ids);
            }

            send_response($is_json_request, true, "محصول با موفقیت ذخیره شد.", 'products.php');

        } else {
            $error_message = $result['error'] ?? 'خطای نامشخصی در API رخ داد.';
            throw new Exception($error_message);
        }
    }

} catch (Throwable $e) {
    if (ob_get_length()) ob_clean(); // Ensure clean output even in catch
    http_response_code(500);
    echo json_encode([
        'success' => false, 
        'error' => "خطا: " . $e->getMessage(),
        'trace' => $e->getTraceAsString() // Optional: remove in production
    ]);
}