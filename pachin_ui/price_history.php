<?php
/**
 * ===================================================================
 * Pachin UI - Price Update History & Audit Logs
 * ===================================================================
 * صفحه گزارش و تاریخچه دسته‌های تغییر قیمت و لاگ خطاهای سیستمی
 * 
 * ویژگی‌ها:
 * ۱. مشاهده لیست کامل بچ‌های آپدیت‌شده (Batch History)
 * ۲. مشاهده ریز اقلام هر بچ به همراه درصد تغییر قیمت خرید و فروش
 * ۳. مشاهده لاگ خطاهای سیستمی (Error Audit Log) جهت راستی‌آزمایی عملکرد
 */

$page_title = "تاریخچه و لاگ بروزرسانی قیمت‌ها";
require_once 'includes/header.php';
require_once 'config.php';
require_once 'api_client.php';

// بررسی دسترسی
$user_permissions = $_SESSION['user_permissions'] ?? [];
$user_role_slug = $_SESSION['user_role'] ?? '';
$is_admin = ($user_role_slug === 'admin');

if (!$is_admin && !in_array('price_update', $user_permissions) && !in_array('logs_view', $user_permissions)) {
    echo "<div class='alert alert-danger my-5 text-center'>شما دسترسی به مشاهده تاریخچه قیمت‌ها را ندارید.</div>";
    require_once 'includes/footer.php';
    exit;
}
?>

<div class="container-fluid py-3">
    <!-- Header -->
    <div class="d-flex justify-content-between align-items-center mb-4 pb-2 border-bottom">
        <div>
            <h2 class="h4 fw-bold text-primary mb-1">
                <i class="bi bi-clock-history text-info me-2"></i>تاریخچه و لاگ بروزرسانی قیمت‌ها
            </h2>
            <p class="text-muted small mb-0">رهگیری کامل تغییرات قیمت خرید و فروش، بررسی دسته‌های اعمال‌شده و خطایابی سیستمی</p>
        </div>
        <div class="d-flex gap-2">
            <a href="smart_price_updater.php" class="btn btn-primary btn-sm">
                <i class="bi bi-lightning-charge-fill me-1"></i>آپدیت جدید
            </a>
            <a href="price_rules_manager.php" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-sliders me-1"></i>قوانین قیمت‌گذاری
            </a>
        </div>
    </div>

    <!-- Main Tabs -->
    <ul class="nav nav-pills mb-3 bg-white p-2 rounded shadow-sm" id="historyTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active fw-bold" id="tab-batches-btn" data-bs-toggle="pill" data-bs-target="#tab-batches" type="button" role="tab">
                <i class="bi bi-collection me-1"></i>دسته‌های اعمال‌شده (Batches)
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link fw-bold text-danger" id="tab-errors-btn" data-bs-toggle="pill" data-bs-target="#tab-errors" type="button" role="tab">
                <i class="bi bi-exclamation-octagon me-1"></i>لاگ خطاهای سیستمی (System Errors)
            </button>
        </li>
    </ul>

    <div class="tab-content" id="historyTabsContent">
        <!-- ========================================== -->
        <!-- TAB 1: BATCHES                             -->
        <!-- ========================================== -->
        <div class="tab-pane fade show active" id="tab-batches" role="tabpanel">
            <div class="card shadow-sm border-0 mb-4">
                <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
                    <h5 class="card-title fw-bold text-dark mb-0">دسته‌های تغییر قیمت اخیر</h5>
                    <button type="button" class="btn btn-sm btn-outline-primary" id="btnRefreshBatches">
                        <i class="bi bi-arrow-clockwise me-1"></i>بروزرسانی لیست
                    </button>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" id="tableBatches">
                            <thead class="table-light">
                                <tr>
                                    <th>شناسه دسته (Batch ID)</th>
                                    <th>برند</th>
                                    <th>دسته‌بندی</th>
                                    <th>فایل منبع</th>
                                    <th class="text-center">تعداد اقلام</th>
                                    <th class="text-center">متغیرهای آپدیت‌شده</th>
                                    <th>کاربر</th>
                                    <th>تاریخ و زمان</th>
                                    <th>وضعیت</th>
                                    <th class="text-center">عملیات</th>
                                </tr>
                            </thead>
                            <tbody id="tbodyBatches">
                                <tr><td colspan="10" class="text-center py-4 text-muted">در حال بارگذاری دسته‌ها...</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- ========================================== -->
        <!-- TAB 2: SYSTEM ERRORS                       -->
        <!-- ========================================== -->
        <div class="tab-pane fade" id="tab-errors" role="tabpanel">
            <div class="card shadow-sm border-0 mb-4">
                <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
                    <h5 class="card-title fw-bold text-danger mb-0">لاگ خطاهای ثبت‌شده در سیستم</h5>
                    <button type="button" class="btn btn-sm btn-outline-danger" id="btnRefreshErrors">
                        <i class="bi bi-arrow-clockwise me-1"></i>بروزرسانی لاگ‌ها
                    </button>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" id="tableErrors">
                            <thead class="table-light">
                                <tr>
                                    <th>#</th>
                                    <th>نوع خطا</th>
                                    <th>برند</th>
                                    <th>آیتم / مدل</th>
                                    <th>پیام خطا</th>
                                    <th>زمان وقوع</th>
                                    <th>جزئیات خام</th>
                                </tr>
                            </thead>
                            <tbody id="tbodyErrors">
                                <tr><td colspan="7" class="text-center py-4 text-muted">در حال بارگذاری لاگ‌ها...</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Batch Detail Items -->
<div class="modal fade" id="batchDetailModal" tabindex="-1">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title fw-bold mb-1">ریز تغییرات قیمت دسته</h5>
                    <small class="text-muted font-monospace" id="modalBatchIdLabel">-</small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th>مدل کالا</th>
                                <th>SKU</th>
                                <th>سایز</th>
                                <th>خرید قبلی (تومان)</th>
                                <th>خرید جدید (تومان)</th>
                                <th class="text-center">تغییر خرید</th>
                                <th>فروش جدید (تومان)</th>
                            </tr>
                        </thead>
                        <tbody id="tbodyBatchDetail"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">بستن</button>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const API_URL = '../central_api/api/smart_price_updater.php';
    const API_KEY = '<?= UI_API_KEY ?>';

    const batchDetailModal = new bootstrap.Modal(document.getElementById('batchDetailModal'));

    // Load Batches
    function loadBatches() {
        const tbody = document.getElementById('tbodyBatches');
        tbody.innerHTML = '<tr><td colspan="10" class="text-center py-4 text-muted"><span class="spinner-border spinner-border-sm me-2"></span>در حال دریافت...</td></tr>';

        fetch(`${API_URL}?action=get_batches&limit=50`, {
            headers: { 'X-API-KEY': API_KEY }
        })
        .then(r => r.json())
        .then(data => {
            if (data.success && data.batches && data.batches.length > 0) {
                tbody.innerHTML = '';
                data.batches.forEach(b => {
                    let statusBadge = '<span class="badge bg-success">اعمال شده</span>';
                    if (b.status === 'draft') statusBadge = '<span class="badge bg-secondary">پیش‌نویس</span>';
                    else if (b.status === 'rolled_back') statusBadge = '<span class="badge bg-danger">برگشت‌خورده</span>';

                    tbody.innerHTML += `
                        <tr>
                            <td><span class="font-monospace small fw-bold">${b.id}</span></td>
                            <td><b>${b.brand_name || '-'}</b></td>
                            <td>${b.category_name || '-'}</td>
                            <td><small class="text-muted">${b.source_file || '-'}</small></td>
                            <td class="text-center">${b.total_items}</td>
                            <td class="text-center fw-bold text-primary">${b.updated_items}</td>
                            <td><small>${b.applied_by || '-'}</small></td>
                            <td><small class="text-muted">${b.applied_at || b.created_at}</small></td>
                            <td>${statusBadge}</td>
                            <td class="text-center">
                                <button type="button" class="btn btn-sm btn-outline-primary btn-view-batch" data-batch-id="${b.id}">
                                    <i class="bi bi-eye me-1"></i>مشاهده ریز اقلام
                                </button>
                            </td>
                        </tr>
                    `;
                });

                // View Batch Details Click
                tbody.querySelectorAll('.btn-view-batch').forEach(btn => {
                    btn.addEventListener('click', () => {
                        const batchId = btn.dataset.batchId;
                        showBatchDetail(batchId);
                    });
                });
            } else {
                tbody.innerHTML = '<tr><td colspan="10" class="text-center py-4 text-muted">هنوز هیچ دسته‌ای ثبت نشده است.</td></tr>';
            }
        });
    }
    loadBatches();
    document.getElementById('btnRefreshBatches').addEventListener('click', loadBatches);

    // Show Batch Detail Modal
    function showBatchDetail(batchId) {
        document.getElementById('modalBatchIdLabel').textContent = batchId;
        const tbody = document.getElementById('tbodyBatchDetail');
        tbody.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-muted"><span class="spinner-border spinner-border-sm me-2"></span>در حال بارگذاری ریز اقلام...</td></tr>';
        batchDetailModal.show();

        fetch(`${API_URL}?action=get_batch_detail&batch_id=${batchId}`, {
            headers: { 'X-API-KEY': API_KEY }
        })
        .then(r => r.json())
        .then(data => {
            if (data.success && data.logs && data.logs.length > 0) {
                tbody.innerHTML = '';
                data.logs.forEach(l => {
                    let chgBadge = '<span class="badge bg-secondary">0%</span>';
                    if (l.change_percent > 0) chgBadge = `<span class="badge bg-danger">+${l.change_percent}%</span>`;
                    else if (l.change_percent < 0) chgBadge = `<span class="badge bg-success">${l.change_percent}%</span>`;

                    tbody.innerHTML += `
                        <tr>
                            <td><b>${l.model_name || '-'}</b></td>
                            <td><code class="small text-muted">${l.sku}</code></td>
                            <td><span class="badge bg-light text-dark border">${l.size || '-'}</span></td>
                            <td>${Math.round(l.old_purchase_price).toLocaleString()}</td>
                            <td><b class="text-primary">${Math.round(l.new_purchase_price).toLocaleString()}</b></td>
                            <td class="text-center">${chgBadge}</td>
                            <td><b class="text-dark">${Math.round(l.new_selling_price).toLocaleString()}</b></td>
                        </tr>
                    `;
                });
            } else {
                tbody.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-muted">هیچ ردیفی در این دسته ثبت نشده است.</td></tr>';
            }
        });
    }

    // Load System Errors
    function loadErrors() {
        const tbody = document.getElementById('tbodyErrors');
        tbody.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-muted"><span class="spinner-border spinner-border-sm me-2"></span>در حال دریافت لاگ‌ها...</td></tr>';

        fetch(`${API_URL}?action=get_errors&limit=50`, {
            headers: { 'X-API-KEY': API_KEY }
        })
        .then(r => r.json())
        .then(data => {
            if (data.success && data.errors && data.errors.length > 0) {
                tbody.innerHTML = '';
                data.errors.forEach((err, idx) => {
                    tbody.innerHTML += `
                        <tr>
                            <td>${idx + 1}</td>
                            <td><span class="badge bg-danger">${err.error_type}</span></td>
                            <td>${err.brand_name || '-'}</td>
                            <td><code>${err.item_identifier || '-'}</code></td>
                            <td class="text-danger small">${err.error_message}</td>
                            <td><small class="text-muted">${err.occurred_at}</small></td>
                            <td>
                                ${err.payload_json ? `<button class="btn btn-sm btn-link p-0" onclick="alert('${escapeJs(err.payload_json)}')">مشاهده JSON</button>` : '-'}
                            </td>
                        </tr>
                    `;
                });
            } else {
                tbody.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-muted">هیچ خطایی در سیستم ثبت نشده است (سیستم کاملاً پایدار).</td></tr>';
            }
        });
    }
    document.getElementById('btnRefreshErrors').addEventListener('click', loadErrors);
    document.getElementById('tab-errors-btn').addEventListener('click', loadErrors);

    function escapeJs(str) {
        return String(str || '').replace(/'/g, "\\'").replace(/"/g, '&quot;');
    }
});
</script>

<?php require_once 'includes/footer.php'; ?>
