<?php
/**
 * پنل مانیتورینگ و مدیریت صف چاپ فاکتورهای ۵۷ میلی‌متری (print_queue.php)
 * 
 * مشاهده لحظه‌ای صف پرینت، ارسال مجدد دستی (فورس) و پیگیری وضعیت چاپ
 * تاریخ ایجاد: 1404/12/08
 */

$page_title = "صف چاپ فاکتورها (۵۷mm)";
require_once 'includes/header.php';
require_once 'config.php';

// بررسی سطح دسترسی
if (!isset($_SESSION['user_role']) || !in_array($_SESSION['user_role'], ['admin', 'manager', 'editor', 'operator'])) {
    echo '<div class="container mt-4"><div class="alert alert-danger">دسترسی غیرمجاز.</div></div>';
    require_once 'includes/footer.php';
    exit();
}
?>

<div class="container-fluid py-4" style="font-family: Vazirmatn, Tahoma, sans-serif;">
    
    <!-- Header Section -->
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
        <div>
            <h3 class="fw-bold mb-1 text-dark">
                🖨️ مدیریت و مانیتورینگ صف چاپ فاکتورها
            </h3>
            <p class="text-muted small mb-0">
                مشاهده لحظه‌ای فاکتورهای در انتظار، چاپ شده و امکان چاپ مجدد فوری برای زمان‌های فورس
            </p>
        </div>
        <div class="d-flex gap-2">
            <button class="btn btn-outline-primary" onclick="loadPrintQueue()">
                <i class="bi bi-arrow-clockwise"></i> بروزرسانی
            </button>
            <a href="orders.php" class="btn btn-secondary">
                <i class="bi bi-cart-check"></i> لیست کلی سفارشات
            </a>
        </div>
    </div>

    <!-- Filter Buttons -->
    <div class="card shadow-sm border-0 mb-4">
        <div class="card-body p-3">
            <div class="d-flex gap-2 flex-wrap">
                <button class="btn btn-sm btn-primary filter-btn active" data-status="all" onclick="setFilter('all', this)">همه موارد</button>
                <button class="btn btn-sm btn-outline-warning filter-btn" data-status="PENDING" onclick="setFilter('PENDING', this)">⏳ در انتظار چاپ (Pending)</button>
                <button class="btn btn-sm btn-outline-success filter-btn" data-status="PRINTED" onclick="setFilter('PRINTED', this)">✅ چاپ شده (Printed)</button>
                <button class="btn btn-sm btn-outline-danger filter-btn" data-status="FAILED" onclick="setFilter('FAILED', this)">❌ خطاخورده (Failed)</button>
            </div>
        </div>
    </div>

    <!-- Queue Table Container -->
    <div class="card shadow-sm border-0">
        <div class="card-body p-0">
            <div id="queue-container">
                <div class="text-center py-5 text-muted">
                    <div class="spinner-border spinner-border-sm text-primary" role="status"></div>
                    <span class="ms-2">در حال بارگذاری صف چاپ...</span>
                </div>
            </div>
        </div>
    </div>

    <!-- Pagination -->
    <div class="d-flex justify-content-center mt-4" id="pagination-container"></div>
</div>

<script>
let currentStatusFilter = 'all';
let currentPage = 1;

function setFilter(status, btn) {
    currentStatusFilter = status;
    currentPage = 1;
    document.querySelectorAll('.filter-btn').forEach(b => {
        b.classList.remove('btn-primary', 'btn-warning', 'btn-success', 'btn-danger');
        b.classList.add('btn-outline-' + (b.getAttribute('data-status') === 'all' ? 'primary' : (b.getAttribute('data-status') === 'PENDING' ? 'warning' : (b.getAttribute('data-status') === 'PRINTED' ? 'success' : 'danger'))));
    });
    btn.classList.remove('btn-outline-primary', 'btn-outline-warning', 'btn-outline-success', 'btn-outline-danger');
    btn.classList.add(status === 'all' ? 'btn-primary' : (status === 'PENDING' ? 'btn-warning' : (status === 'PRINTED' ? 'btn-success' : 'btn-danger')));
    loadPrintQueue();
}

function loadPrintQueue(page = currentPage) {
    currentPage = page;
    const container = document.getElementById('queue-container');
    container.innerHTML = '<div class="text-center py-5 text-muted"><div class="spinner-border spinner-border-sm text-primary"></div> در حال دریافت...</div>';

    const url = `/print_queue.php?mode=list&page=${page}&limit=20&status=${currentStatusFilter}&_t=${Date.now()}`;
    
    api_get_js(url)
        .then(res => {
            if (!res.success || !res.data) {
                container.innerHTML = '<div class="alert alert-danger m-3">خطا در بارگذاری اطلاعات.</div>';
                return;
            }
            renderTable(res.data);
            renderPagination(res.pagination);
        })
        .catch(err => {
            container.innerHTML = `<div class="alert alert-danger m-3">خطای شبکه: ${err.message}</div>`;
        });
}

function renderTable(jobs) {
    const container = document.getElementById('queue-container');
    if (jobs.length === 0) {
        container.innerHTML = '<div class="alert alert-info text-center m-4">هیچ موردی در این وضعیت یافت نشد.</div>';
        return;
    }

    let html = `
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0" style="font-size: 13px;">
                <thead class="table-light">
                    <tr>
                        <th>شناسه صف</th>
                        <th>سفارش</th>
                        <th>کانال</th>
                        <th>نام خریدار</th>
                        <th>نوع تحویل</th>
                        <th>اقلام</th>
                        <th>وضعیت چاپ</th>
                        <th>تلاش</th>
                        <th>زمان چاپ / ایجاد</th>
                        <th>عملیات</th>
                    </tr>
                </thead>
                <tbody>
    `;

    jobs.forEach(job => {
        let statusBadge = '<span class="badge bg-secondary">نامشخص</span>';
        if (job.status === 'PENDING') statusBadge = '<span class="badge bg-warning text-dark"><i class="bi bi-clock"></i> در انتظار</span>';
        else if (job.status === 'PRINTING') statusBadge = '<span class="badge bg-primary"><i class="bi bi-printer-fill"></i> در حال چاپ</span>';
        else if (job.status === 'PRINTED') statusBadge = '<span class="badge bg-success"><i class="bi bi-check2-circle"></i> چاپ شده</span>';
        else if (job.status === 'FAILED') statusBadge = '<span class="badge bg-danger"><i class="bi bi-exclamation-triangle"></i> خطا در چاپ</span>';

        const isWarehouseLabel = (job.print_type === 'WAREHOUSE_LABEL');
        let deliveryBadge = '<span class="badge bg-light text-dark border">عادی</span>';
        if (isWarehouseLabel) {
            deliveryBadge = '<span class="badge bg-purple text-white fw-bold" style="background:#7c3aed;"><i class="bi bi-upc-scan"></i> لیبل انبار اسنپ</span>';
        } else if (job.is_express == 1 || job.delivery_type === 'EXPRESS') {
            deliveryBadge = '<span class="badge bg-danger text-white fw-bold"><i class="bi bi-bicycle"></i> پیک اسنپ / اکسپرس</span>';
        } else if (job.delivery_type === 'WAREHOUSE') {
            deliveryBadge = '<span class="badge bg-info text-dark"><i class="bi bi-building"></i> ارسال به انبار</span>';
        }

        let items = [];
        try { items = JSON.parse(job.items_json || '[]'); } catch(e) {}
        let itemsSummary = '';
        if (isWarehouseLabel) {
            const firstBarcodes = items.slice(0, 2).map(i => i.barcode || '').filter(Boolean).join('، ');
            itemsSummary = `<span class="badge bg-light text-dark border me-1">${items.length} لیبل بارکد</span>` +
                (firstBarcodes ? `<span class="text-muted font-monospace small">${firstBarcodes}${items.length > 2 ? ' ...' : ''}</span>` : '');
        } else {
            itemsSummary = items.map(i => `<span class="badge bg-light text-dark border me-1">${i.product_name || i.sku} (${i.quantity}x)</span>`).join(' ');
        }

        let timeDisplay = job.printed_at ? `<div class="text-success small fw-bold">${job.printed_at}</div>` : `<div class="text-muted small">${job.created_at}</div>`;
        if (job.last_error) {
            timeDisplay += `<div class="text-danger small" title="${job.last_error}">${job.last_error.substring(0, 30)}...</div>`;
        }

        html += `
            <tr>
                <td><b>#${job.id}</b></td>
                <td>
                    <span class="badge bg-light text-dark border fw-bold">#${job.order_id}</span>
                    ${job.snapp_order_number ? `<div class="text-muted small">${job.snapp_order_number}</div>` : ''}
                </td>
                <td>${job.channel_name || 'ووکامرس'}</td>
                <td><b>${job.buyer_name || '-'}</b></td>
                <td>${deliveryBadge}</td>
                <td style="max-width: 250px;">${itemsSummary || '-'}</td>
                <td>${statusBadge}</td>
                <td>${job.attempts || 0}</td>
                <td>${timeDisplay}</td>
                <td>
                    <button class="btn btn-sm btn-outline-primary" onclick="reprintJob('${job.order_id}', ${job.id})" title="ارسال مجدد به پرینتر">
                        <i class="bi bi-printer"></i> چاپ مجدد
                    </button>
                </td>
            </tr>
        `;
    });

    html += '</tbody></table></div>';
    container.innerHTML = html;
}

function renderPagination(p) {
    const pContainer = document.getElementById('pagination-container');
    if (!p || p.total_pages <= 1) {
        pContainer.innerHTML = '';
        return;
    }

    let html = '<nav><ul class="pagination pagination-sm">';
    for (let i = 1; i <= p.total_pages; i++) {
        html += `<li class="page-item ${i === p.current_page ? 'active' : ''}">
            <a class="page-link" href="javascript:void(0)" onclick="loadPrintQueue(${i})">${i}</a>
        </li>`;
    }
    html += '</ul></nav>';
    pContainer.innerHTML = html;
}

function reprintJob(orderId, queueId) {
    if (!confirm(`آیا از ارسال مجدد فاکتور سفارش #${orderId} به پرینتر اطمینان دارید؟`)) return;

    api_post_js('/print_queue.php', { action: 'reprint', order_id: orderId, id: queueId })
        .then(res => {
            if (res.success) {
                alert('سفارش با موفقیت در وضعیت در انتظار چاپ قرار گرفت و در چرخه بعدی پرینت خواهد شد.');
                loadPrintQueue();
            } else {
                alert('خطا: ' + res.message);
            }
        })
        .catch(err => {
            alert('خطای ارتباط: ' + err.message);
        });
}

document.addEventListener('DOMContentLoaded', () => {
    loadPrintQueue();
});
</script>

<?php require_once 'includes/footer.php'; ?>
