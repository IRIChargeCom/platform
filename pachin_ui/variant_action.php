<?php
/**
 * ===================================================================
 *  variant_action.php - (Re-architected)
 * ===================================================================
 *
 * This script now serves as a unified, single-endpoint processor for creating 
 * and editing products, handling both simple and variable product submissions 
 * via a single AJAX call. It always returns a JSON response.
 *
 * WORKFLOW:
 * 1. Receives a POST request with a JSON payload from variant_form.php.
 * 2. Determines if the request is for creating/editing a single product or 
 *    generating multiple variants.
 * 3. Constructs an array of product data based on the input.
 * 4. Calls the central API endpoint (/api/products.php) to process the creation.
 * 5. Synchronizes tags for any newly created products.
 * 6. Returns a JSON response indicating success or failure.
 *
 */

session_start();
require_once 'api_client.php';

// Authentication Check
if (!isset($_SESSION['user_logged_in']) || $_SESSION['user_logged_in'] !== true) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized access. Please login first.']);
    exit();
}

// Set content type to JSON for all responses
header('Content-Type: application/json');

/**
 * تابع کمکی برای استانداردسازی حروف فارسی (ی و ک)
 */
function normalize_persian_chars($string) {
    if (empty($string)) return $string;
    $replacements = [
        'ی' => 'ي', // Persian Ye to Arabic Yeh
        'ك' => 'ک', // Arabic Kaf to Persian Kaf
        '٤' => '۴',
        '٥' => '۵',
        '٦' => '۶',
        'ة' => 'ه'
    ];
    return strtr($string, $replacements);
}

try {
    // 1. --- Get Data ---
    // This script now only accepts JSON input.
    if (strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === false) {
        throw new InvalidArgumentException('Invalid request format. JSON expected.');
    }
    $data = json_decode(file_get_contents('php://input'), true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new InvalidArgumentException('Invalid JSON payload.');
    }

    $action = $data['action'] ?? 'create';
    $is_variable_mode = !empty($data['sizes']) && is_array($data['color_ids']);
    $products_to_process = [];
    
    // 2. --- Build Product Payload ---

    // A. MODE: VARIABLE PRODUCT CREATION
    if ($action === 'create' && $is_variable_mode) {
        $color_ids = $data['color_ids'];
        if (isset($data['sizes']) && is_array($data['sizes'])) {
            $raw_sizes = $data['sizes'];
        } else {
            $sizes_str = (string)($data['sizes'] ?? '');
            $persian_digits = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
            $arabic_digits  = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
            $english_digits = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
            $sizes_str = str_replace($persian_digits, $english_digits, $sizes_str);
            $sizes_str = str_replace($arabic_digits, $english_digits, $sizes_str);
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
        $brand_id = (int)$data['brand_id'];
        $model_id = (int)$data['model_id'];

        if (empty($brand_id) || empty($model_id) || empty($color_ids) || empty($sizes)) {
            throw new InvalidArgumentException("برای محصول متغیر، برند، مدل، حداقل یک رنگ و حداقل یک سایز الزامی است.");
        }

        // Fetch brand, model, and color names for building the full_name
        $brand_result = api_get('/brands.php', ['id' => $brand_id]);
        $brand_name = $brand_result['name'] ?? '';

        $model_result = api_get('/models.php', ['id' => $model_id]);
        $model_name = $model_result['name'] ?? '';

        $all_colors_data = api_get('/colors.php', ['limit' => 500]);
        $all_colors = array_column($all_colors_data['data'] ?? [], 'name', 'id');

        foreach ($color_ids as $color_id) {
            foreach ($sizes as $size) {
                if (empty($size)) continue;

                $color_name = $all_colors[(int)$color_id] ?? '';
                $full_name = normalize_persian_chars(trim("{$brand_name} {$model_name} {$color_name} {$size}"));
                
                $products_to_process[] = [
                    'full_name' => $full_name,
                    'brand_id' => $brand_id,
                    'model_id' => $model_id,
                    'color_id' => (int)$color_id,
                    'size' => $size,
                    'purchase_price' => (float)($data['purchase_price'] ?? 0),
                    'base_selling_price' => (float)($data['base_selling_price'] ?? 0),
                    'initial_stock' => (int)($data['initial_stock'] ?? 0),
                    'default_accounting_warehouse_id' => (int)($data['default_accounting_warehouse_id'] ?? 0),
                    'pack_size' => (int)($data['pack_size'] ?? 1),
                    'sales_type' => $data['sales_type'] ?? 'RETAIL',
                ];
            }
        }

    // B. MODE: SIMPLE PRODUCT CREATE / EDIT
    } else {
        $product_data = [
            'sku' => $data['sku'] ?? null,
            'brand_id' => (int)($data['brand_id'] ?? 0),
            'model_id' => (int)($data['model_id'] ?? 0),
            'color_id' => (int)($data['color_id'] ?? 0),
            'size' => $data['size'] ?? '',
            'full_name' => $data['full_name'] ?? '',
            'purchase_price' => (float)($data['purchase_price'] ?? 0),
            'base_selling_price' => (float)($data['base_selling_price'] ?? 0),
            'sales_type' => $data['sales_type'] ?? 'RETAIL',
            'pack_size' => (int)($data['pack_size'] ?? 1),
            'initial_stock' => (int)($data['initial_stock'] ?? 0),
            'default_accounting_warehouse_id' => (int)($data['default_accounting_warehouse_id'] ?? 0)
        ];

        if (empty($product_data['brand_id']) || empty($product_data['model_id']) || empty($product_data['color_id']) || empty($product_data['size'])) {
            throw new InvalidArgumentException('برای محصول ساده، برند، مدل، رنگ و سایز الزامی است.');
        }
        $products_to_process[] = $product_data;
    }

    if (empty($products_to_process)) {
        throw new InvalidArgumentException('هیچ محصولی برای پردازش وجود ندارد.');
    }

    // 3. --- Call API ---
    $api_payload = [
        'products' => $products_to_process,
        'action' => $action
    ];

    $result = api_post('/products.php', $api_payload);

    // 4. --- Sync Tags ---
    $tag_ids = $data['tag_ids'] ?? [];
    $target_skus = [];

    // Collect SKUs from creation result
    if (isset($result['created_skus']) && is_array($result['created_skus'])) {
        $target_skus = array_merge($target_skus, $result['created_skus']);
    }

    // Collect SKU from edit request
    if ($action === 'edit' && !empty($data['sku'])) {
        $target_skus[] = $data['sku'];
    }
    
    // Remove duplicates just in case
    $target_skus = array_unique($target_skus);

    if (!empty($tag_ids) && !empty($target_skus)) {
        foreach ($target_skus as $sku) {
            $tag_sync_data = [
                'taggable_type' => 'variant',
                'taggable_id'   => $sku,
                'tag_ids'       => array_map('intval', $tag_ids)
            ];
            // Use call_api which is better for "fire-and-forget" with error logging
            call_api('POST', '/taggables.php', $tag_sync_data);
        }
    }
    
    // 5. --- Return Success Response ---
    $message = $result['message'] ?? 'عملیات با موفقیت انجام شد.';
    if ($action === 'create' && isset($result['created_skus'])) {
        $message = "تعداد " . count($result['created_skus']) . " محصول جدید با موفقیت در صف همگام‌سازی قرار گرفت.";
    }

    http_response_code(200);
    echo json_encode([
        'success' => true,
        'message' => $message,
        'redirect_url' => 'products.php' // Provide URL for frontend to redirect
    ]);

} catch (Exception $e) {
    // Centralized error handling
    $error_message = $e->getMessage();
    $error_code = $e->getCode();
    
    // Determine appropriate HTTP status code
    $http_status_code = ($e instanceof InvalidArgumentException) ? 400 : 500;
    if ($error_code >= 400 && $error_code < 600) {
        $http_status_code = $error_code;
    }

    http_response_code($http_status_code);
    error_log("variant_action.php Error: " . $error_message); // Log the error
    echo json_encode([
        'success' => false,
        'error' => $error_message
    ]);
}

exit();
