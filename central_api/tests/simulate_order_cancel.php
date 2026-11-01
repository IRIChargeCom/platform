<?php
/**
 * تست بازگشت موجودی هنگام لغو سفارش
 * 
 * این اسکریپت از یک محصول واقعی موجود در دیتابیس استفاده می‌کند
 * و کل چرخه (سفارش → کسر موجودی → لغو → بازگشت موجودی) را شبیه‌سازی می‌کند.
 * در انتها تمام داده‌های تستی پاک می‌شوند.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../models/Order.php';
require_once __DIR__ . '/../models/OrderItem.php';
require_once __DIR__ . '/../services/OrderService.php';
require_once __DIR__ . '/../services/InventoryService.php';
require_once __DIR__ . '/../repositories/ProductVariantRepository.php';

$database = new Database();
$db = $database->getConnection();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$orderService = new OrderService($db);

// Helper: خواندن مستقیم موجودی از جدول inventory
function getStock(PDO $db, int $warehouseId, string $sku): int {
    $stmt = $db->prepare("SELECT COALESCE(quantity, 0) FROM inventory WHERE warehouse_id = :wid AND sku = :sku");
    $stmt->execute([':wid' => $warehouseId, ':sku' => $sku]);
    return (int)$stmt->fetchColumn();
}

echo "\n========================================\n";
echo "  تست بازگشت موجودی هنگام لغو سفارش\n";
echo "========================================\n\n";

// --- مرحله ۱: پیدا کردن یک محصول واقعی با موجودی ---
echo "1. جستجوی یک محصول واقعی با موجودی...\n";
$stmt = $db->query("
    SELECT pv.sku, pv.full_name, pv.default_accounting_warehouse_id, i.quantity 
    FROM product_variants pv 
    JOIN inventory i ON i.sku = pv.sku 
    WHERE i.quantity > 0 
      AND pv.default_accounting_warehouse_id IS NOT NULL
    ORDER BY i.quantity DESC
    LIMIT 1
");
$product = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$product) {
    echo "   [ERROR] هیچ محصولی با موجودی بالای صفر پیدا نشد!\n";
    exit(1);
}

$testSku = $product['sku'];
$testWarehouseId = (int)$product['default_accounting_warehouse_id'];
$quantity = 1;
$testOrderId = 'TEST-CANCEL-' . time(); // شناسه یکتا برای جلوگیری از تداخل

echo "   محصول: {$product['full_name']}\n";
echo "   SKU: {$testSku}\n";
echo "   انبار: {$testWarehouseId}\n\n";

// --- مرحله ۲: ثبت موجودی اولیه ---
echo "2. خواندن موجودی فعلی...\n";
$initialStock = getStock($db, $testWarehouseId, $testSku);
echo "   موجودی قبل از تست: {$initialStock}\n\n";

// --- مرحله ۳: شبیه‌سازی سفارش جدید (processing) → موجودی باید کم بشه ---
echo "3. شبیه‌سازی ثبت سفارش جدید (وضعیت: processing)...\n";
$orderData = new stdClass();
$orderData->id = $testOrderId;
$orderData->status = 'processing';
$orderData->total = 500000;
$orderData->line_items = [
    (object)['sku' => $testSku, 'quantity' => $quantity, 'price' => 500000, 'total' => 500000]
];

try {
    $result = $orderService->createOrderFromWebhook($orderData);
    if ($result) {
        echo "   ✅ سفارش ایجاد شد.\n";
    } else {
        echo "   ❌ خطا در ایجاد سفارش!\n";
        exit(1);
    }
} catch (Exception $e) {
    echo "   ❌ Exception: " . $e->getMessage() . "\n";
    exit(1);
}

$stockAfterOrder = getStock($db, $testWarehouseId, $testSku);
echo "   موجودی بعد از سفارش: {$stockAfterOrder}\n";

if ($stockAfterOrder == ($initialStock - $quantity)) {
    echo "   ✅ [موفق] موجودی به درستی کسر شد (-{$quantity})\n\n";
} else {
    echo "   ❌ [ناموفق] انتظار: " . ($initialStock - $quantity) . " | واقعی: {$stockAfterOrder}\n\n";
}

// --- مرحله ۴: شبیه‌سازی لغو سفارش (cancelled) → موجودی باید برگرده ---
echo "4. شبیه‌سازی لغو سفارش (وضعیت: cancelled)...\n";
$orderData->status = 'cancelled';

try {
    $result = $orderService->createOrderFromWebhook($orderData);
    if ($result) {
        echo "   ✅ سفارش به حالت لغو تغییر کرد.\n";
    } else {
        echo "   ❌ خطا در آپدیت سفارش!\n";
        exit(1);
    }
} catch (Exception $e) {
    echo "   ❌ Exception: " . $e->getMessage() . "\n";
    exit(1);
}

$stockAfterCancel = getStock($db, $testWarehouseId, $testSku);
echo "   موجودی بعد از لغو: {$stockAfterCancel}\n";

if ($stockAfterCancel == $initialStock) {
    echo "   ✅ [موفق] موجودی به درستی بازگشت (+{$quantity})\n\n";
} else {
    echo "   ❌ [ناموفق] انتظار: {$initialStock} | واقعی: {$stockAfterCancel}\n\n";
}

// --- مرحله ۵: پاکسازی ---
echo "5. پاکسازی داده‌های تست...\n";
$db->prepare("DELETE FROM order_items WHERE order_id = :oid")->execute([':oid' => $testOrderId]);
$db->prepare("DELETE FROM order_status_history WHERE order_id = :oid")->execute([':oid' => $testOrderId]);
$db->prepare("DELETE FROM orders WHERE id = :oid")->execute([':oid' => $testOrderId]);
$db->prepare("DELETE FROM inventory_movements WHERE reference_id = :oid")->execute([':oid' => $testOrderId]);
echo "   ✅ پاکسازی انجام شد.\n";

// --- نتیجه نهایی ---
echo "\n========================================\n";
if ($stockAfterCancel == $initialStock) {
    echo "  ✅ نتیجه نهایی: تست موفق!\n";
    echo "  موجودی قبل: {$initialStock} → بعد از سفارش: {$stockAfterOrder} → بعد از لغو: {$stockAfterCancel}\n";
} else {
    echo "  ❌ نتیجه نهایی: تست ناموفق!\n";
    echo "  موجودی نهایی ({$stockAfterCancel}) با موجودی اولیه ({$initialStock}) برابر نیست.\n";
}
echo "========================================\n";
?>
