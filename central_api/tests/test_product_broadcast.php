<?php
// E:\proje\my_api\central_api\tests\test_product_broadcast.php

ini_set('display_errors', 1);
error_reporting(E_ALL);

header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/TelegramProductService.php';
require_once __DIR__ . '/../repositories/ProductVariantRepository.php';

// Verification Key Check
$providedKey = $_GET['key'] ?? '';
if (empty($providedKey) || $providedKey !== (defined('UI_API_KEY') ? UI_API_KEY : '')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'سند اعتبار نامعتبر است. پارامتر key را در آدرس مشخص کنید.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$sku = $_GET['sku'] ?? '';

try {
    $database = new Database();
    $db = $database->getConnection();

    $variantRepo = new ProductVariantRepository($db);
    $broadcaster = new TelegramProductService($db);

    $product = null;
    $mockCreated = false;

    // 1. Load product from DB or create a mock product
    if (!empty($sku)) {
        $product = $variantRepo->findBySku($sku);
    }

    if (!$product) {
        // Find any existing variant in DB
        $stmt = $db->query("SELECT sku FROM product_variants LIMIT 1");
        $existingSku = $stmt->fetchColumn();

        if ($existingSku) {
            $product = $variantRepo->findBySku($existingSku);
            $sku = $existingSku;
        }
    }

    if (!$product) {
        // Create mock product in database for testing
        $sku = 'TEST-SHOES-100';
        
        // Ensure test brand, model, categories exist
        $db->exec("INSERT IGNORE INTO categories (id, name, is_active) VALUES (999, 'کفش ورزشی تست', 1)");
        $db->exec("INSERT IGNORE INTO brands (id, name) VALUES (999, 'برند تستی')");
        $db->exec("INSERT IGNORE INTO models (id, name, brand_id) VALUES (999, 'مدل کتانی تست', 999)");
        $db->exec("INSERT IGNORE INTO products (id, model_id, brand_id, category_id, description) VALUES (999, 999, 999, 999, 'این یک کفش ورزشی فوق‌العاده باکیفیت و ارگونومیک برای دویدن طولانی مدت است.')");
        
        $db->exec("INSERT IGNORE INTO colors (id, name, hex_code) VALUES (999, 'قرمز آتشین', '#FF0000')");
        $db->exec("INSERT IGNORE INTO product_variants 
                    (sku, ItemCode, product_id, color_id, size, full_name, purchase_price, base_selling_price, wholesale_selling_price, sales_type, gender, age_group, pack_size, sync_status)
                   VALUES 
                    ('$sku', 99999, 999, 999, '42', 'کتانی ورزشی نایک مدل زوم تست', 150000, 380000, 310000, 'RETAIL', 'آقایان', 'بزرگسال', 1, 'SYNCED')");
        
        $db->exec("INSERT IGNORE INTO inventory (sku, warehouse_id, quantity) VALUES ('$sku', 2, 5)"); // Add stock to warehouse 2

        $product = $variantRepo->findBySku($sku);
        $mockCreated = true;
    }

    // 2. Prepare WooCommerce minimal response data
    $wooResponse = [
        'permalink' => "https://1dafe.ir/product/test-nike-zoom-shoes/",
        'short_description' => "توضیحات کوتاه برای کتانی ورزشی نایک فوق العاده شکیل و خوش ساخت.",
        'images' => [
            ['src' => 'https://images.unsplash.com/photo-1542291026-7eec264c27ff?w=800'] // Image for testing
        ],
        'tags' => [
            ['name' => 'کتانی'],
            ['name' => 'ورزشی'],
            ['name' => 'نایک']
        ]
    ];

    // 3. Trigger immediate broadcast (bypassing the posting queue so we see immediate results)
    error_log("Testing Product Broadcast for SKU: {$sku} immediately...");
    $broadcaster->broadcastProduct($product, $wooResponse, true, false);

    // 4. Clean up mock product if we created it
    if ($mockCreated) {
        $db->exec("DELETE FROM inventory WHERE sku = '$sku'");
        $db->exec("DELETE FROM product_variants WHERE sku = '$sku'");
        $db->exec("DELETE FROM products WHERE id = 999");
        $db->exec("DELETE FROM models WHERE id = 999");
        $db->exec("DELETE FROM brands WHERE id = 999");
        $db->exec("DELETE FROM colors WHERE id = 999");
        $db->exec("DELETE FROM categories WHERE id = 999");
    }

    echo json_encode([
        'success' => true,
        'message' => 'ارسال آزمایشی محصول با موفقیت به صف پردازش فوری رفت. نتیجه اجرای کانال‌ها را در کانال‌های خود مشاهده کنید. ✅',
        'tested_sku' => $sku,
        'mock_product_used' => $mockCreated
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString()
    ], JSON_UNESCAPED_UNICODE);
}
