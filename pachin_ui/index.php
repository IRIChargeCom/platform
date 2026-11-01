<?php
$page_title = "داشبورد";
require_once 'includes/header.php';
require_once 'api_client.php';

// --- Fetch data for dashboard widgets ---

$error_messages = [];
$stats = [
    'products' => 0,
    'brands' => 0,
    'models' => 0,
    'colors' => 0,
    'warehouses' => 0,
    'sync_pending' => 0,
    'sync_failed' => 0,
    'total_inventory' => 0,
    'inventory_valuation' => 0,
    'woocommerce_pending' => 0
];

try {
    $result = api_get('/dashboard_stats.php');
    if (isset($result['success']) && $result['success']) {
        $stats = array_merge($stats, $result['data']);
    } else {
        throw new Exception($result['error'] ?? 'خطای نامشخص در دریافت آمار');
    }
} catch (Exception $e) {
    $error_messages[] = "Dashboard Stats: " . $e->getMessage();
}

// Permissions check
$can_view_purchase_price = in_array('view_purchase_price', $_SESSION['user_permissions'] ?? []) || ($_SESSION['user_role'] ?? '') === 'admin';

// Assign to variables for template compatibility
$brands_count = $stats['brands'];
$colors_count = $stats['colors'];
$products_count = $stats['products'];
$models_count = $stats['models'];
$warehouses_count = $stats['warehouses'];
$sync_queue_count = $stats['sync_pending'];
$failed_items_count = $stats['sync_failed'];
$total_inventory = $stats['total_inventory'];
$inventory_valuation = $stats['inventory_valuation'];
$woocommerce_pending = $stats['woocommerce_pending'];
?>

<h1 class="mb-4">داشبورد مدیریتی</h1>

<?php if(!empty($error_messages)): ?>
<div class="alert alert-danger">
    <strong>خطا در دریافت اطلاعات داشبورد:</strong>
    <ul>
        <?php foreach($error_messages as $msg): ?>
            <li><?= htmlspecialchars($msg) ?></li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<div class="row">
    <!-- Brands Widget -->
    <div class="col-md-4 mb-4">
        <div class="card text-white bg-primary h-100">
            <div class="card-body">
                <h5 class="card-title">تعداد کل برندها</h5>
                <p class="card-text fs-1 fw-bold"><?= $brands_count; ?></p>
            </div>
            <div class="card-footer">
                <a href="brands.php" class="text-white text-decoration-none">مشاهده جزئیات &rarr;</a>
            </div>
        </div>
    </div>

    <!-- Colors Widget -->
    <div class="col-md-4 mb-4">
        <div class="card text-white bg-success h-100">
            <div class="card-body">
                <h5 class="card-title">تعداد کل رنگ‌ها</h5>
                <p class="card-text fs-1 fw-bold"><?= $colors_count; ?></p>
            </div>
            <div class="card-footer">
                <a href="colors.php" class="text-white text-decoration-none">مشاهده جزئیات &rarr;</a>
            </div>
        </div>
    </div>

    <!-- Products Widget -->
    <div class="col-md-4 mb-4">
        <div class="card text-white bg-secondary h-100">
            <div class="card-body">
                <h5 class="card-title">تعداد کل محصولات</h5>
                <p class="card-text fs-1 fw-bold"><?= $products_count; ?></p>
            </div>
            <div class="card-footer">
                <a href="products.php" class="text-white text-decoration-none">جستجوی محصولات &rarr;</a>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <!-- Models Widget -->
    <div class="col-md-4 mb-4">
        <div class="card text-white bg-info h-100">
            <div class="card-body">
                <h5 class="card-title">تعداد کل مدل‌ها</h5>
                <p class="card-text fs-1 fw-bold"><?= $models_count; ?></p>
            </div>
            <div class="card-footer">
                <a href="models.php" class="text-white text-decoration-none">مشاهده جزئیات &rarr;</a>
            </div>
        </div>
    </div>

    <!-- Warehouses Widget -->
    <div class="col-md-4 mb-4">
        <div class="card text-white bg-warning h-100">
            <div class="card-body">
                <h5 class="card-title">تعداد کل انبارها</h5>
                <p class="card-text fs-1 fw-bold"><?= $warehouses_count; ?></p>
            </div>
            <div class="card-footer">
                <a href="warehouses.php" class="text-white text-decoration-none">مشاهده جزئیات &rarr;</a>
            </div>
        </div>
    </div>

    <!-- Unsynced Products Widget -->
    <div class="col-md-4 mb-4">
        <div class="card text-white bg-danger h-100">
            <div class="card-body">
                <h5 class="card-title">محصولات ارسال نشده به حسابداری</h5>
                <p class="card-text fs-1 fw-bold"><?= $sync_queue_count; ?></p>
            </div>
            <div class="card-footer">
                <a href="queue.php?status=PENDING" class="text-white text-decoration-none">بررسی صف &rarr;</a>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <!-- Failed Items Widget -->
    <div class="col-md-4 mb-4">
        <div class="card text-white bg-dark h-100">
            <div class="card-body">
                <h5 class="card-title">موارد ناموفق در صف</h5>
                <p class="card-text fs-1 fw-bold"><?= $failed_items_count; ?></p>
            </div>
            <div class="card-footer">
                <a href="queue.php?status=FAILED" class="text-white text-decoration-none">بررسی موارد ناموفق &rarr;</a>
            </div>
        </div>
    </div>

    <!-- Total Inventory Widget -->
    <div class="col-md-4 mb-4">
        <div class="card text-white h-100" style="background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);">
            <div class="card-body">
                <h5 class="card-title">موجودی کل انبارها</h5>
                <p class="card-text fs-1 fw-bold"><?= number_format($total_inventory); ?> <small class="fs-6 fw-normal">عدد</small></p>
            </div>
            <div class="card-footer" style="background: rgba(0,0,0,0.1); border-top: none;">
                <a href="products.php" class="text-white text-decoration-none">جستجوی کالاها &rarr;</a>
            </div>
        </div>
    </div>

    <!-- WooCommerce Sync Widget -->
    <div class="col-md-4 mb-4">
        <div class="card text-white h-100" style="background: #96588a;">
            <div class="card-body">
                <h5 class="card-title">صف همگام‌سازی ووکامرس</h5>
                <p class="card-text fs-1 fw-bold"><?= number_format($woocommerce_pending); ?> <small class="fs-6 fw-normal">محصول</small></p>
            </div>
            <div class="card-footer" style="background: rgba(0,0,0,0.1); border-top: none;">
                <a href="woocommerce_queue.php" class="text-white text-decoration-none">مشاهده صف ووکامرس &rarr;</a>
            </div>
        </div>
    </div>
</div>

<?php if ($can_view_purchase_price): ?>
<div class="row">
    <!-- Inventory Valuation Widget -->
    <div class="col-md-4 mb-4">
        <div class="card text-white h-100" style="background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);">
            <div class="card-body">
                <h5 class="card-title">ارزش ریالی کل انبار (خرید)</h5>
                <p class="card-text fs-1 fw-bold"><?= number_format($inventory_valuation); ?> <small class="fs-6 fw-normal">تومان</small></p>
            </div>
            <div class="card-footer" style="background: rgba(0,0,0,0.1); border-top: none;">
                <a href="products.php" class="text-white text-decoration-none">بررسی قیمت‌ها &rarr;</a>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php require_once 'includes/footer.php'; ?>