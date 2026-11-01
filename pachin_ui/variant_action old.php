<?php
/**
 * ===================================================================
 *  variant_action.php - پردازشگر فرم ایجاد و ویرایش محصول
 * ===================================================================
 * 
 * این فایل به عنوان یک کنترلر مرکزی برای تمام درخواست‌های ثبت از فرم محصولات عمل می‌کند.
 * این اسکریپت سه حالت اصلی دارد:
 * 
 * ۱. حالت "ایجاد ساده" (Simple/Wholesale Creation):
 *    - زمانی که فرم در حالت عادی (بدون انتخاب گزینه محصول متغیر) ثبت می‌شود.
 *    - یک آبجکت محصول ساخته و برای ایجاد به API `product_importer.php` ارسال می‌کند.
 *    - پس از ایجاد موفق، تگ‌های انتخاب شده را به محصول ضمیمه می‌کند.
 * 
 * ۲. حالت "ایجاد متغیر" (Variable Product Generation):
 *    - زمانی که فرم با چک‌باکس "محصول متغیر" ثبت می‌شود.
 *    - تمام ترکیبات ممکن از رنگ‌ها و سایزهای ورودی را تولید می‌کند.
 *    - نام کامل هر محصول را با فراخوانی APIهای لازم می‌سازد.
 *    - لیست محصولات تولید شده را در سشن (Session) ذخیره کرده و کاربر را به صفحه `variant_confirmation.php` هدایت می‌کند.
 * 
 * ۳. حالت "تایید نهایی" (Final Confirmation):
 *    - زمانی که فرم از صفحه `variant_confirmation.php` ارسال می‌شود.
 *    - لیست محصولاتی که کاربر تایید کرده را از فرم دریافت می‌کند.
 *    - این لیست نهایی را برای ایجاد دسته‌ای به API `product_importer.php` ارسال می‌کند.
 *    - پس از ایجاد موفق، تگ‌های انتخاب شده را به تمام محصولات جدید ضمیمه می‌کند.
 *
 */

session_start();
require_once 'api_client.php';

if (!isset($_SESSION['user_logged_in'])) {
    header('Location: login.php');
    exit();
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: products.php');
    exit();
}

/**
 * تابع کمکی برای ضمیمه کردن تگ‌ها به یک SKU
 * @param string $sku SKU محصول
 * @param array $tag_ids آرایه‌ای از شناسه‌های تگ
 */
function sync_tags($sku, $tag_ids) {
    if (isset($tag_ids) && is_array($tag_ids) && !empty($sku)) {
        $tag_sync_data = [
            'taggable_type' => 'variant',
            'taggable_id'   => $sku,
            'tag_ids'       => array_map('intval', $tag_ids)
        ];
        call_api('POST', '/taggables.php', $tag_sync_data);
    }
}

// --- تشخیص حالت عملیات ---
$action = $_POST['action'] ?? '';
$is_variable_mode = isset($_POST['color_ids']) && isset($_POST['sizes']);

// حالت ۳: تایید نهایی و ایجاد محصولات متغیر
if ($action === 'confirm_create') {
    $products_to_create = [];
    if (!empty($_POST['selected_variants'])) {
        foreach ($_POST['selected_variants'] as $index => $variant_json) {
            $variant_data = json_decode($variant_json, true);
            $initial_stock_from_input = (int)($_POST['initial_stock_values'][$index] ?? 0);
            $variant_data['initial_stock'] = $initial_stock_from_input;
            $products_to_create[] = $variant_data;
        }
    }

    if (empty($products_to_create)) {
        $_SESSION['message'] = "هیچ محصولی برای ایجاد انتخاب نشده بود.";
        $_SESSION['message_type'] = "warning";
        header('Location: products.php');
        exit();
    }

    // ارسال درخواست ایجاد دسته‌ای به API
    $result = call_api('POST', '/product_importer.php', $products_to_create);

    if ($result && $result['status_code'] >= 200 && $result['status_code'] < 300) {
        $created_variants = $result['body'] ?? [];
        // ضمیمه کردن تگ‌ها به تمام محصولات ایجاد شده
        foreach ($created_variants as $variant) {
            if(isset($variant['sku'])) {
                sync_tags($variant['sku'], $_POST['tag_ids'] ?? []);
            }
        }
        $_SESSION['message'] = "تعداد " . count($created_variants) . " محصول با موفقیت ایجاد شد.";
        $_SESSION['message_type'] = "success";
    } else {
        $error_message = $result['body']['error'] ?? 'خطای نامشخص در سرور.';
        $_SESSION['message'] = "خطا در ایجاد محصولات: " . htmlspecialchars($error_message);
        $_SESSION['message_type'] = "danger";
    }
    header('Location: products.php');
    exit();

// حالت ۲: ساخت لیست محصولات متغیر برای تایید کاربر
} elseif ($is_variable_mode) {
    $color_ids = $_POST['color_ids'];
    $sizes = array_map('trim', explode(',', $_POST['sizes']));
    $brand_id = (int)$_POST['brand_id'];
    $model_id = (int)$_POST['model_id'];

    // دریافت نام برند و مدل برای ساخت نام کامل
    $brand_result = call_api('GET', '/brands.php?id=' . $brand_id);
    $brand_name = ($brand_result['status_code'] == 200) ? $brand_result['body']['name'] : '';

    $model_result = call_api('GET', '/models.php?id=' . $model_id);
    $model_name = ($model_result['status_code'] == 200) ? $model_result['body']['name'] : '';

    // دریافت تمام رنگ‌ها برای ترجمه شناسه به نام
    $all_colors_result = call_api('GET', '/colors.php', ['limit' => 500]);
    $all_colors = [];
    if ($all_colors_result['status_code'] == 200 && isset($all_colors_result['body']['data'])) {
        foreach ($all_colors_result['body']['data'] as $color) {
            $all_colors[$color['id']] = $color['name'];
        }
    }

    $variants_to_confirm = [];
    foreach ($color_ids as $color_id) {
        foreach ($sizes as $size) {
            if (empty($size)) continue;
            $color_name = $all_colors[(int)$color_id] ?? '';
            $full_name = trim("{$brand_name} {$model_name} {$color_name} {$size}");

            // ساخت آبجکت محصول برای هر ترکیب
            $variants_to_confirm[] = [
                'full_name' => $full_name,
                'brand_id' => $brand_id,
                'model_id' => $model_id,
                'color_id' => (int)$color_id,
                'size' => $size,
                'item_code' => !empty($_POST['ItemCode']) ? (int)$_POST['ItemCode'] : null,
                'purchase_price' => (float)$_POST['purchase_price'],
                'base_selling_price' => (float)$_POST['base_selling_price'],
                'sales_type' => 'RETAIL',
                'pack_size' => 1,
                'initial_stock' => (int)($_POST['initial_stock'] ?? 0),
                'default_accounting_warehouse_id' => !empty($_POST['default_accounting_warehouse_id']) ? (int)$_POST['default_accounting_warehouse_id'] : null
            ];
        }
    }

    // ذخیره لیست در سشن و هدایت به صفحه تایید
    $_SESSION['variants_for_confirmation'] = $variants_to_confirm;
    $_SESSION['tags_for_confirmation'] = $_POST['tag_ids'] ?? [];
    header('Location: variant_confirmation.php');
    exit();

// حالت ۱: ایجاد یا ویرایش یک محصول ساده
} else {
    $productData = [
        'full_name' => $_POST['full_name'],
        'brand_id' => (int)$_POST['brand_id'],
        'model_id' => (int)$_POST['model_id'],
        'color_id' => (int)$_POST['color_id'],
        'size' => $_POST['size'],
        'initial_stock' => (int)($_POST['initial_stock'] ?? 0),
        'item_code' => !empty($_POST['ItemCode']) ? (int)$_POST['ItemCode'] : null,
        'purchase_price' => (float)$_POST['purchase_price'],
        'base_selling_price' => (float)$_POST['base_selling_price'],
        'sales_type' => $_POST['sales_type'],
        'pack_size' => (int)$_POST['pack_size'],
        'default_accounting_warehouse_id' => !empty($_POST['default_accounting_warehouse_id']) ? (int)$_POST['default_accounting_warehouse_id'] : null
    ];

    // اگر در حالت ویرایش هستیم، SKU را هم به داده‌ها اضافه می‌کنیم
    if ($action === 'edit' && !empty($_POST['sku'])) {
            $productData['sku'] = $_POST['sku'];
        }
        
        // var_dump("Product Data sent:", $productData); // Debug output
        // error_log("Product Data sent: " . print_r($productData, true)); // Debug output
        $result = call_api('POST', '/product_importer.php', [$productData]);
        // var_dump("API Result:", $result); // Debug output
        // error_log("API Result: " . print_r($result, true)); // Debug output
        
    // Check for a success key in the response, or if the response itself is non-empty (for create operations)
    if ((isset($response['success']) && $response['success'] === true) || (!empty($response) && !isset($response['error']))) {
        $_SESSION['message'] = "محصول با موفقیت ذخیره و در صف همگام سازی قرار گرفت.";
        $_SESSION['message_type'] = 'success';
    } else {
        // If we are here, it means the API call was successful but returned a logical error
        $error_message = $response['error'] ?? 'خطای نامشخصی در API رخ داد.';
        $_SESSION['message'] = "خطا در ذخیره محصول: " . $error_message;
        $_SESSION['message_type'] = 'danger';
    }
    header('Location: products.php');
    exit();
}
