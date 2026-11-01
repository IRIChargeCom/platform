<?php
$page_title = "تاریخچه تغییرات موجودی";
require_once 'includes/header.php';
require_once 'api_client.php';

// Access Control
if (!isset($_SESSION['user_role'])) {
    header('Location: login.php');
    exit();
}

$history_data = [];
$product_info = null;
$error_message = null;
$sku = $_GET['sku'] ?? '';

if (!empty($sku)) {
    try {
        // 1. Get History
        $response = api_get('/inventory_history.php?sku=' . urlencode($sku));
        $history_data = $response['history'] ?? [];

        // 2. Get Current Product Info for Display
        $products = api_get('/products.php?sku=' . urlencode($sku));
        if (!empty($products)) {
            $product_info = $products[0];

            // Calculate total_stock from inventory JSON (the API returns per-warehouse data, not a total)
            $total_stock = 0;
            if (!empty($product_info['inventory'])) {
                $inventory_items = json_decode($product_info['inventory'], true);
                if (is_array($inventory_items)) {
                    foreach ($inventory_items as $inv) {
                        $total_stock += (int)($inv['quantity'] ?? 0);
                    }
                }
            }
            $product_info['total_stock'] = $total_stock;
        }
    } catch (Exception $e) {
        $error_message = "خطا در دریافت اطلاعات: " . $e->getMessage();
    }
}

function get_event_type_info($eventType) {
    $type = strtoupper($eventType);
    if (strpos($type, 'SALE_INVOICE') !== false) return ['label' => 'فروش کالا', 'class' => 'bg-danger', 'icon' => 'bi-cart-dash'];
    if (strpos($type, 'PURCHASE_INVOICE') !== false) return ['label' => 'خرید کالا', 'class' => 'bg-success', 'icon' => 'bi-cart-plus'];
    if (strpos($type, 'SALE_RETURN') !== false) return ['label' => 'مرجوعی از فروش', 'class' => 'bg-info', 'icon' => 'bi-arrow-return-left'];
    if (strpos($type, 'PROFORMA') !== false) return ['label' => 'پیش‌فاکتور (رزرو)', 'class' => 'bg-warning text-dark', 'icon' => 'bi-file-earmark-text'];
    if (strpos($type, 'MANUAL') !== false) return ['label' => 'اصلاح دستی', 'class' => 'bg-dark', 'icon' => 'bi-pencil-square'];
    return ['label' => $eventType, 'class' => 'bg-secondary', 'icon' => 'bi-info-circle'];
}
?>

<style>
    .timeline-item {
        border-right: 3px solid #dee2e6;
        padding-right: 20px;
        position: relative;
        margin-bottom: 20px;
    }
    .timeline-item::after {
        content: '';
        position: absolute;
        right: -10px;
        top: 0;
        width: 18px;
        height: 18px;
        background: #fff;
        border: 3px solid #0d6efd;
        border-radius: 50%;
    }
    .change-positive { color: #198754; font-weight: bold; }
    .change-negative { color: #dc3545; font-weight: bold; }
    .search-results {
        position: absolute;
        top: 100%;
        left: 0;
        right: 0;
        z-index: 9999 !important;
        background: white;
        box-shadow: 0 15px 35px rgba(0,0,0,0.2);
        border-radius: 0 0 12px 12px;
        max-height: 400px;
        overflow-y: auto;
        border: 1px solid #ced4da;
        border-top: none;
    }
    .list-group-item-action {
        z-index: 10000 !important;
    }
    .search-results::-webkit-scrollbar {
        width: 8px;
    }
    .search-results::-webkit-scrollbar-track {
        background: #f1f1f1;
    }
    .search-results::-webkit-scrollbar-thumb {
        background: #ccc;
        border-radius: 4px;
    }
    .search-results::-webkit-scrollbar-thumb:hover {
        background: #aaa;
    }
</style>

<div class="container-fluid py-4">
    <div class="row justify-content-center">
        <div class="col-lg-10">
            
            <!-- Search Section -->
            <div class="card shadow-sm border-0 mb-4 animate__animated animate__fadeInDown" style="overflow: visible; position: relative; z-index: 100;">
                <div class="card-body p-4">
                    <h4 class="mb-3 text-primary"><i class="bi bi-clock-history me-2"></i>پیگیری لحظه‌ای موجودی</h4>
                    <form action="inventory_history.php" method="GET" class="row g-2">
                        <div class="col-md-9 position-relative">
                            <input type="text" class="form-control form-control-lg shadow-none border-primary-subtle" 
                                   id="sku_search" name="sku" placeholder="SKU یا نام محصول را وارد کنید..." 
                                   value="<?= htmlspecialchars($sku) ?>" autocomplete="off" required>
                            <div id="search_results" class="list-group search-results d-none"></div>
                        </div>
                        <div class="col-md-3">
                            <button type="submit" class="btn btn-primary btn-lg w-100 h-100 shadow-sm">
                                <i class="bi bi-search"></i> جستجو
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <?php if ($error_message): ?>
                <div class="alert alert-danger shadow-sm animate__animated animate__shakeX"><?= htmlspecialchars($error_message) ?></div>
            <?php endif; ?>

            <?php if ($product_info): ?>
                <!-- Product Header Info -->
                <div class="row g-3 mb-4 animate__animated animate__fadeIn">
                    <div class="col-md-8">
                        <div class="card h-100 shadow-sm border-0 bg-white p-3 d-flex flex-row align-items-center">
                            <div class="rounded-circle bg-primary-subtle p-3 me-3">
                                <i class="bi bi-box-seam fs-2 text-primary"></i>
                            </div>
                            <div>
                                <h5 class="mb-1 fw-bold"><?= htmlspecialchars($product_info['full_name']) ?></h5>
                                <span class="badge bg-light text-dark border">SKU: <?= htmlspecialchars($product_info['sku']) ?></span>
                                <span class="badge bg-light text-dark border">کد حسابداری: <?= htmlspecialchars($product_info['ItemCode'] ?? 'ثبت نشده') ?></span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="card h-100 shadow-sm border-0 bg-primary text-white p-3 text-center">
                            <div class="small opacity-75 mb-1 text-white">موجودی فعلی (کل)</div>
                            <div class="display-5 fw-bold text-white"><?= number_format($product_info['total_stock'] ?? 0) ?></div>
                        </div>
                    </div>
                </div>

                <!-- History Timeline -->
                <div class="card shadow-sm border-0 animate__animated animate__fadeInUp">
                    <div class="card-header bg-white py-3 border-bottom-0">
                        <h5 class="mb-0 fw-bold">تایم‌لاین تغییرات</h5>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0 text-center">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width: 18%">زمان ثبت</th>
                                        <th style="width: 12%">انبار</th>
                                        <th style="width: 18%">نوع عملیات</th>
                                        <th style="width: 10%">تغییر</th>
                                        <th style="width: 10%">مانده</th>
                                        <th>توضیحات / سند مرجع</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (!empty($history_data)): ?>
                                        <?php foreach ($history_data as $row): 
                                            $info = get_event_type_info($row['event_type']);
                                        ?>
                                            <tr>
                                                <td class="small text-muted" dir="ltr"><?= htmlspecialchars(format_jalali_datetime($row['created_at'])) ?></td>
                                                <td><span class="badge bg-light text-dark border"><?= htmlspecialchars($row['warehouse_name']) ?></span></td>
                                                <td>
                                                    <div class="d-flex align-items-center justify-content-center">
                                                        <i class="bi <?= $info['icon'] ?> me-2 fs-5"></i>
                                                        <span class="small fw-bold"><?= $info['label'] ?></span>
                                                    </div>
                                                </td>
                                                <td class="fs-5 <?= $row['quantity_change'] > 0 ? 'change-positive' : 'change-negative' ?>">
                                                    <?= ($row['quantity_change'] > 0 ? '+' : '') . $row['quantity_change'] ?>
                                                </td>
                                                <td class="fw-bold"><?= $row['quantity_after_change'] ?></td>
                                                <td class="text-start">
                                                    <div class="small fw-bold"><?= htmlspecialchars($row['reason'] ?? 'توضیح ندارد') ?></div>
                                                    <?php if (!empty($row['reference_id'])): ?>
                                                            <?php
                                                                // حذف prefix تکراری «شماره سند:» اگر قبلاً در reference_id ذخیره شده
                                                                $cleanRef = preg_replace('/^شماره سند:\s*/u', '', $row['reference_id']);
                                                                $isAccountingDoc = !empty($row['event_type']) && (
                                                                    str_contains($row['event_type'], 'INVOICE') || 
                                                                    str_contains($row['event_type'], 'ORDER') || 
                                                                    str_contains($row['event_type'], 'PROFORMA') || 
                                                                    str_contains($row['event_type'], 'RETURN')
                                                                );
                                                            ?>
                                                            <?php if ($isAccountingDoc): ?>
                                                                <a href="accounting_documents.php?search=<?= urlencode($cleanRef) ?>" class="text-decoration-none fw-bold">
                                                                    <i class="bi bi-tag-fill me-1"></i> شماره سند: <?= htmlspecialchars($cleanRef) ?>
                                                                </a>
                                                            <?php else: ?>
                                                                <i class="bi bi-tag-fill me-1"></i> شماره سند: <?= htmlspecialchars($cleanRef) ?>
                                                            <?php endif; ?>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="6" class="py-5 text-muted">
                                                <i class="bi bi-calendar-x fs-1 d-block mb-3"></i>
                                                هیچ تراکنشی برای این کالا ثبت نشده است.
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            <?php elseif (!empty($sku)): ?>
                <div class="text-center py-5 text-muted">
                    <i class="bi bi-search fs-1 mb-3 d-block"></i>
                    محصولی با SKU وارد شده یافت نشد.
                </div>
            <?php endif; ?>

        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const apiBaseUrl = '<?php echo API_BASE_URL; ?>';
    const apiKey = '<?php echo UI_API_KEY; ?>';
    const searchInput = document.getElementById('sku_search');
    const resultsDiv = document.getElementById('search_results');
    let timeout = null;

    searchInput.addEventListener('input', function() {
        clearTimeout(timeout);
        const term = this.value.trim();
        if (term.length < 2) { resultsDiv.classList.add('d-none'); return; }

        timeout = setTimeout(async () => {
            try {
                const response = await fetch(`${apiBaseUrl}/variants.php?search=${encodeURIComponent(term)}&limit=5`, {
                    headers: { 'X-Api-Key': apiKey }
                });
                const data = await response.json();
                resultsDiv.innerHTML = '';
                if (data.length > 0) {
                    data.forEach(item => {
                        const btn = document.createElement('button');
                        btn.className = 'list-group-item list-group-item-action text-start';
                        btn.innerHTML = `<strong>${item.sku}</strong> <span class="small ms-2 text-muted">${item.full_name}</span>`;
                        btn.onclick = () => {
                            searchInput.value = item.sku;
                            resultsDiv.classList.add('d-none');
                            searchInput.closest('form').submit();
                        };
                        resultsDiv.appendChild(btn);
                    });
                    resultsDiv.classList.remove('d-none');
                } else {
                    resultsDiv.classList.add('d-none');
                }
            } catch (e) { console.error(e); }
        }, 300);
    });

    document.addEventListener('click', (e) => {
        if (!searchInput.contains(e.target)) resultsDiv.classList.add('d-none');
    });
});
</script>

<?php require_once 'includes/footer.php'; ?>