<?php
/**
 * فایل Debug برای بررسی مشکل نمایش نام ناقص
 * این فایل را در مسیر pachin_ui قرار دهید و از طریق مرورگر اجرا کنید
 */

session_start();
require_once 'api_client_legacy.php';
require_once 'config.php';

echo "<h2>Debug: بررسی API Calls</h2>";
echo "<pre>";

// تست 1: بررسی Brand API
echo "=== Test 1: Brand API ===\n";
$brand_id = 1; // یک ID تستی
try {
    $brand_result = call_api('GET', '/brands.php?id=' . $brand_id);
    echo "Brand Result for ID {$brand_id}:\n";
    print_r($brand_result);
    echo "\nBrand Name: " . ($brand_result['name'] ?? 'NOT FOUND') . "\n";
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}

echo "\n\n=== Test 2: Model API ===\n";
$model_id = 1; // یک ID تستی
try {
    $model_result = call_api('GET', '/models.php?id=' . $model_id);
    echo "Model Result for ID {$model_id}:\n";
    print_r($model_result);
    echo "\nModel Name: " . ($model_result['name'] ?? 'NOT FOUND') . "\n";
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}

echo "\n\n=== Test 3: Colors API ===\n";
try {
    $all_colors_result = call_api('GET', '/colors.php', ['limit' => 5]);
    echo "Colors Result (first 5):\n";
    print_r($all_colors_result);
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}

echo "\n\n=== Test 4: Simulate full_name creation ===\n";
$brand_name = $brand_result['name'] ?? '';
$model_name = $model_result['name'] ?? '';
$color_name = 'مشکی'; // تستی
$size = '40'; // تستی

$full_name = trim("{$brand_name} {$model_name} {$color_name} {$size}");
echo "Brand Name: '{$brand_name}'\n";
echo "Model Name: '{$model_name}'\n";
echo "Color Name: '{$color_name}'\n";
echo "Size: '{$size}'\n";
echo "Full Name: '{$full_name}'\n";

if (empty($brand_name) || empty($model_name)) {
    echo "\n⚠️ WARNING: Brand or Model name is empty!\n";
    echo "This will cause incomplete product names in confirmation page.\n";
}

echo "</pre>";
?>
