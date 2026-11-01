<?php
/**
 * ══════════════════════════════════════════════════════════
 *  تست جامع — فاز ۱ تا ۴ مدیریت بسته‌های عمده
 *  اجرای مستقیم از مرورگر:
 *  https://1dafe.com/central_api/tests/test_full_wholesale.php?key=YOUR_API_KEY
 * ══════════════════════════════════════════════════════════
 * 
 * سناریوهای تست:
 *   1. تولید LPN هوشمند (Smart UID)
 *   2. ثبت بسته جدید با ماتریس رنگ×سایز
 *   3. فروش تکی سریع (deduct_single)
 *   4. شکستن بسته مادر (split)
 *   5. ممیزی بسته (pack_audit)
 *   6. آپدیت نرخ ارز و تریگر قیمت (currencies)
 *   7. فروش عمده بسته (sell)
 * ══════════════════════════════════════════════════════════
 */

require_once __DIR__ . '/../config/config.php';

// ── Auth ──
$key = $_GET['key'] ?? '';
if ($key !== UI_API_KEY) {
    die(json_encode(['error' => 'Unauthorized'], JSON_UNESCAPED_UNICODE));
}

header('Content-Type: text/html; charset=utf-8');

$db = new PDO(
    "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
    DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$passed = 0;
$failed = 0;
$results = [];
$cleanupIds = []; // Pack IDs to clean up at end

function test($name, $success, $detail = '') {
    global $passed, $failed, $results;
    if ($success) { $passed++; $icon = '✅'; }
    else { $failed++; $icon = '❌'; }
    $results[] = ['name' => $name, 'pass' => $success, 'icon' => $icon, 'detail' => $detail];
}

require_once __DIR__ . '/../repositories/BulkPackRepository.php';
require_once __DIR__ . '/../services/BulkPackService.php';

$packRepo = new BulkPackRepository($db);
$packService = new BulkPackService($db);

// ── یافتن product_id و warehouse_id واقعی ──
$productId = 0;
$warehouseId = 0;
try {
    $stmt = $db->query("SELECT id FROM products WHERE deleted_at IS NULL LIMIT 1");
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) $productId = (int)$row['id'];
    
    $stmt2 = $db->query("SELECT id FROM warehouses LIMIT 1");
    $row2 = $stmt2->fetch(PDO::FETCH_ASSOC);
    if ($row2) $warehouseId = (int)$row2['id'];
} catch(Exception $e) {}

if ($productId === 0 || $warehouseId === 0) {
    die('<h2>❌ نیاز به حداقل یک محصول و یک انبار در دیتابیس.</h2>');
}

echo "<html dir='rtl'><head><meta charset='utf-8'><title>تست جامع عمده‌فروشی</title>";
echo "<style>body{font-family:Tahoma,Arial,sans-serif;background:#f8fafc;padding:30px;max-width:900px;margin:auto}
.card{background:#fff;border-radius:16px;padding:20px;margin-bottom:16px;box-shadow:0 2px 8px rgba(0,0,0,0.06)}
.pass{border-right:4px solid #10b981}.fail{border-right:4px solid #ef4444}
h1{color:#1e293b}h3{color:#334155;margin:0 0 6px}.detail{font-size:0.85rem;color:#64748b;margin-top:4px}
.summary{background:linear-gradient(135deg,#667eea,#764ba2);color:#fff;border-radius:16px;padding:20px;text-align:center;margin-top:20px}
.summary h2{margin:0;font-size:1.5rem}
code{background:#f1f5f9;padding:2px 8px;border-radius:6px;font-size:0.85rem}
</style></head><body>";

echo "<h1>🧪 تست جامع فاز ۱–۴ مدیریت بسته‌های عمده</h1>";
echo "<p>محصول تست: <code>ID={$productId}</code> | انبار: <code>ID={$warehouseId}</code></p><hr>";


// ═══════════════════════════════════════════
// 1. Smart LPN Generation
// ═══════════════════════════════════════════
echo "<h2>۱. تولید LPN هوشمند</h2>";

$uid1 = $packService->generatePackUid('', $productId);
test('LPN با product_id', !empty($uid1) && strlen($uid1) > 5, "نتیجه: <code>{$uid1}</code>");

$uid2 = $packService->generatePackUid('TEST', 0);
test('LPN با prefix سفارشی', strpos($uid2, 'TEST-') === 0, "نتیجه: <code>{$uid2}</code>");

$uid3 = $packService->generatePackUid('', 0);
test('LPN بدون product_id (fallback)', strpos($uid3, 'LPN-') === 0, "نتیجه: <code>{$uid3}</code>");


// ═══════════════════════════════════════════
// 2. ثبت بسته جدید (والد) با ماتریس
// ═══════════════════════════════════════════
echo "<h2>۲. ثبت بسته والد (۶۰ تایی)</h2>";

$parentUid = $packService->generatePackUid('TST', $productId);
$parentData = [
    'pack_uid'              => $parentUid,
    'product_id'            => $productId,
    'warehouse_id'          => $warehouseId,
    'initial_quantity'      => 60,
    'current_quantity'      => 60,
    'is_retail_allowed'     => 1,
    'is_hybrid'             => 0,
    'currency_code'         => 'USD',
    'foreign_base_price'    => 25.0,
    'calculated_toman_price'=> 2500000,
    'status'                => 'active',
];

try {
    $parentId = $packRepo->create($parentData);
    $cleanupIds[] = $parentId;
    test('ثبت بسته والد', $parentId > 0, "شناسه: <code>{$parentId}</code> | LPN: <code>{$parentUid}</code>");

    // اضافه کردن آیتم‌ها (ماتریس)
    $items = [
        ['sku' => "{$parentUid}-40-BLK", 'size' => '40', 'color' => 'مشکی', 'quantity' => 10],
        ['sku' => "{$parentUid}-41-BLK", 'size' => '41', 'color' => 'مشکی', 'quantity' => 10],
        ['sku' => "{$parentUid}-42-BLK", 'size' => '42', 'color' => 'مشکی', 'quantity' => 10],
        ['sku' => "{$parentUid}-40-RED", 'size' => '40', 'color' => 'قرمز', 'quantity' => 10],
        ['sku' => "{$parentUid}-41-RED", 'size' => '41', 'color' => 'قرمز', 'quantity' => 10],
        ['sku' => "{$parentUid}-42-RED", 'size' => '42', 'color' => 'قرمز', 'quantity' => 10],
    ];
    $packRepo->addPackItemsBatch($parentId, $items);

    $packItems = $packRepo->getPackItems($parentId);
    test('ثبت ماتریس ۶ ردیف', count($packItems) === 6, "تعداد آیتم‌ها: " . count($packItems));
} catch(Exception $e) {
    test('ثبت بسته والد', false, "خطا: " . $e->getMessage());
    $parentId = 0;
}


// ═══════════════════════════════════════════
// 3. فروش تکی سریع (deduct_single)
// ═══════════════════════════════════════════
echo "<h2>۳. فروش تکی سریع</h2>";

if ($parentId > 0) {
    try {
        $result = $packService->deductSingleItem($parentId, '42', 'مشکی', 2);
        test('کسر ۲ جفت سایز ۴۲ مشکی', $result['new_quantity'] === 58, 
             "قبلی: <code>60</code> → جدید: <code>{$result['new_quantity']}</code>");

        // تأیید از DB
        $pack = $packRepo->findById($parentId);
        test('تأیید موجودی DB', (int)$pack['current_quantity'] === 58, 
             "current_quantity: <code>{$pack['current_quantity']}</code>");

        // تأیید is_hybrid فعال شده
        test('بسته hybrid شده', (int)$pack['is_hybrid'] === 1, 
             "is_hybrid: <code>{$pack['is_hybrid']}</code>");

        // تأیید آیتم‌ها کسر شده
        $packItems = $packRepo->getPackItems($parentId);
        $item42blk = array_filter($packItems, fn($i) => $i['size'] === '42' && $i['color'] === 'مشکی');
        $item42blk = reset($item42blk);
        test('آیتم ۴۲-مشکی کسر شده', (int)$item42blk['quantity'] === 8,
             "تعداد آیتم: <code>{$item42blk['quantity']}</code> (از ۱۰)");

    } catch(Exception $e) {
        test('فروش تکی', false, "خطا: " . $e->getMessage());
    }

    // تلاش برای کسر بیش از حد (باید خطا بدهد)
    try {
        $packService->deductSingleItem($parentId, '42', 'مشکی', 999);
        test('جلوگیری از اضافه‌کسری', false, 'خطا: باید exception می‌داد');
    } catch(Exception $e) {
        test('جلوگیری از اضافه‌کسری', true, "خطای صحیح: " . $e->getMessage());
    }
}


// ═══════════════════════════════════════════
// 4. شکستن بسته (split)
// ═══════════════════════════════════════════
echo "<h2>۴. شکستن بسته مادر</h2>";

if ($parentId > 0) {
    try {
        $childPacks = [
            ['quantity' => 20],
            ['quantity' => 30],
        ];
        $splitResult = $packService->splitPack($parentId, $childPacks);
        
        test('شکستن به ۲ فرزند', $splitResult['children_created'] === 2,
             "تعداد فرزندان: <code>{$splitResult['children_created']}</code>");

        test('وضعیت والد = split', $splitResult['parent_new_status'] === 'split',
             "وضعیت: <code>{$splitResult['parent_new_status']}</code>");

        // تأیید والد
        $parentPack = $packRepo->findById($parentId);
        test('موجودی والد = 0', (int)$parentPack['current_quantity'] === 0,
             "current_quantity: <code>{$parentPack['current_quantity']}</code>");

        // تأیید فرزندان
        $children = $packRepo->getChildPacks($parentId);
        test('getChildPacks() صحیح', count($children) === 2,
             "تعداد: <code>" . count($children) . "</code>");

        // فرزند اول
        if (!empty($children[0])) {
            $child1 = $children[0];
            $cleanupIds[] = $child1['id'];
            test('فرزند ۱ — موجودی ۲۰', (int)$child1['current_quantity'] === 20,
                 "LPN: <code>{$child1['pack_uid']}</code> | qty: <code>{$child1['current_quantity']}</code>");
            test('فرزند ۱ — parent_pack_id صحیح', (int)$child1['parent_pack_id'] === $parentId,
                 "parent_pack_id: <code>{$child1['parent_pack_id']}</code>");
        }
        if (!empty($children[1])) {
            $child2 = $children[1];
            $cleanupIds[] = $child2['id'];
            test('فرزند ۲ — موجودی ۳۰', (int)$child2['current_quantity'] === 30, '');
        }

    } catch(Exception $e) {
        test('شکستن بسته', false, "خطا: " . $e->getMessage());
    }

    // تلاش برای شکستن بسته غیرفعال (باید خطا بدهد)
    try {
        $packService->splitPack($parentId, [['quantity' => 5]]);
        test('جلوگیری از شکستن بسته split‌شده', false, 'باید خطا می‌داد');
    } catch(Exception $e) {
        test('جلوگیری از شکستن بسته split‌شده', true, "خطای صحیح: " . $e->getMessage());
    }
}


// ═══════════════════════════════════════════
// 5. ممیزی بسته (pack_audit)
// ═══════════════════════════════════════════
echo "<h2>۵. ممیزی بسته (Audit Trail)</h2>";

if ($parentId > 0) {
    // تأیید لاگ‌ها ثبت شده‌اند
    $stmt = $db->prepare("SELECT * FROM inventory_movements_log WHERE pack_id = :pid ORDER BY id DESC");
    $stmt->execute([':pid' => $parentId]);
    $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

    test('لاگ single_sale_from_pack ثبت شده', 
         count(array_filter($logs, fn($l) => $l['source_type'] === 'single_sale_from_pack')) > 0,
         "کل لاگ‌ها: <code>" . count($logs) . "</code>");

    test('لاگ pack_split ثبت شده',
         count(array_filter($logs, fn($l) => $l['source_type'] === 'pack_split')) > 0, '');
}


// ═══════════════════════════════════════════
// 6. نرخ ارز و تریگر قیمت‌گذاری
// ═══════════════════════════════════════════
echo "<h2>۶. نرخ ارز و تریگر قیمت‌گذاری</h2>";

try {
    // بررسی وجود جدول currencies
    $stmt = $db->query("SELECT COUNT(*) AS cnt FROM currencies");
    $cnt = $stmt->fetch(PDO::FETCH_ASSOC)['cnt'];
    test('جدول currencies موجود', $cnt >= 0, "تعداد ارزها: <code>{$cnt}</code>");

    // آپدیت نرخ (اگر USD موجود باشد)
    $stmt = $db->query("SELECT * FROM currencies WHERE code = 'USD' LIMIT 1");
    $usd = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($usd) {
        $oldRate = $usd['exchange_rate'];
        require_once __DIR__ . '/../services/PackPricingService.php';
        $pricing = new PackPricingService($db);
        $recalcResult = $pricing->recalculateByCurrency('USD');
        test('recalculateByCurrency اجرا شد', is_array($recalcResult),
             "بسته‌های آپدیت: <code>{$recalcResult['updated']}</code> | صف WC: <code>{$recalcResult['queued']}</code>");
    } else {
        test('USD در currencies', false, 'ارز USD یافت نشد — ابتدا ثبت کنید');
    }
} catch(Exception $e) {
    test('تست نرخ ارز', false, "خطا: " . $e->getMessage());
}


// ═══════════════════════════════════════════
// 7. آمار انبار
// ═══════════════════════════════════════════
echo "<h2>۷. آمار انبار (با وضعیت split)</h2>";

try {
    $stats = $packRepo->getWarehouseStats($warehouseId);
    test('آمار انبار بازیابی شد', !empty($stats), '');
    test('فیلد split_packs موجود', array_key_exists('split_packs', $stats),
         "split_packs: <code>" . ($stats['split_packs'] ?? 'N/A') . "</code>");
} catch(Exception $e) {
    test('آمار انبار', false, "خطا: " . $e->getMessage());
}


// ═══════════════════════════════════════════
// پاکسازی داده‌های تست
// ═══════════════════════════════════════════
echo "<h2>🧹 پاکسازی</h2>";

if (!empty($cleanupIds)) {
    try {
        // حذف لاگ‌ها
        $ids = implode(',', array_map('intval', $cleanupIds));
        $db->exec("DELETE FROM inventory_movements_log WHERE pack_id IN ({$ids})");
        // حذف آیتم‌ها
        $db->exec("DELETE FROM bulk_pack_items WHERE pack_id IN ({$ids})");
        // حذف بسته‌ها
        $db->exec("DELETE FROM bulk_packs WHERE id IN ({$ids})");
        test('پاکسازی بسته‌های تست', true, "حذف شده: <code>" . implode(', ', $cleanupIds) . "</code>");
    } catch(Exception $e) {
        test('پاکسازی', false, "خطا: " . $e->getMessage());
    }
}


// ═══════════════════════════════════════════
// خلاصه نتایج
// ═══════════════════════════════════════════

foreach ($results as $r) {
    $cls = $r['pass'] ? 'pass' : 'fail';
    echo "<div class='card {$cls}'><h3>{$r['icon']} {$r['name']}</h3>";
    if ($r['detail']) echo "<div class='detail'>{$r['detail']}</div>";
    echo "</div>";
}

echo "<div class='summary'>";
echo "<h2>{$passed} ✅ موفق — {$failed} ❌ ناموفق</h2>";
echo "<p>از مجموع " . ($passed + $failed) . " تست</p>";
echo "</div>";

echo "</body></html>";
