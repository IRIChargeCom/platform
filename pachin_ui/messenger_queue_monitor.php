<?php
$page_title = "مانیتورینگ صف پیام‌رسان‌ها";
require_once 'includes/header.php';

// Access Control
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    echo '<div class="alert alert-danger mt-3">دسترسی غیرمجاز.</div>';
    require_once 'includes/footer.php';
    exit();
}
?>
<style>
    .queue-card { border-left: 5px solid #ccc; transition: all 0.2s; margin-bottom: 10px; }
    .queue-card:hover { transform: translateY(-2px); box-shadow: 0 4px 8px rgba(0,0,0,0.1); }
    .queue-card.status-failed { border-left-color: #dc3545; }
    .queue-card.status-sent { border-left-color: #198754; }
    .queue-card.status-pending { border-left-color: #ffc107; }
    
    .bulk-action-bar {
        position: fixed;
        bottom: 0;
        left: 0;
        right: 0;
        background: #f8f9fa;
        padding: 15px;
        box-shadow: 0 -2px 20px rgba(0,0,0,0.15);
        z-index: 1050; /* بالاتر از سایدبار و منوی موبایل */
        display: none; /* hidden by default until items are selected */
    }
    
    @media (max-width: 991.98px) {
        .bulk-action-bar {
            bottom: 65px; /* قرارگیری بالای منوی پایینی موبایل */
        }
    }
    
    body { padding-bottom: 80px; } /* space for sticky footer */
</style>

<div class="container-fluid py-3">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h4 class="mb-0"><i class="bi bi-broadcast me-2"></i>مانیتورینگ ارسال‌ها</h4>
        <button class="btn btn-outline-primary btn-sm" type="button" data-bs-toggle="collapse" data-bs-target="#filterCollapse">
            <i class="bi bi-funnel"></i> فیلترها
        </button>
    </div>

    <!-- Filters -->
    <div class="collapse mb-4 shadow-sm" id="filterCollapse">
        <div class="card card-body">
            <form id="filterForm" class="row g-2 align-items-end">
                <div class="col-6 col-md-2">
                    <label class="form-label small">وضعیت</label>
                    <select class="form-select form-select-sm" id="filterStatus">
                        <option value="">همه</option>
                        <option value="pending">در صف (Pending)</option>
                        <option value="failed">خطا خورده (Failed)</option>
                        <option value="sent">موفق (Sent)</option>
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small">پیام‌رسان</label>
                    <select class="form-select form-select-sm" id="filterMessenger">
                        <option value="">همه</option>
                        <option value="telegram">تلگرام</option>
                        <option value="bale">بله</option>
                        <option value="rubika">روبیکا</option>
                        <option value="eitaa">ایتا</option>
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small">SKU محصول</label>
                    <input type="text" class="form-control form-control-sm" id="filterSku" placeholder="مثال: PARENT-12">
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small">از تاریخ</label>
                    <input type="date" class="form-control form-control-sm" id="filterDateFrom">
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small">تا تاریخ</label>
                    <input type="date" class="form-control form-control-sm" id="filterDateTo">
                </div>
                <div class="col-12 col-md-2">
                    <button type="submit" class="btn btn-primary btn-sm w-100"><i class="bi bi-search"></i> اعمال فیلتر</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Select All / Controls -->
    <div class="d-flex justify-content-between align-items-center mb-2 bg-light p-2 rounded border">
        <div class="form-check">
            <input class="form-check-input" type="checkbox" id="selectAll">
            <label class="form-check-label fw-bold" for="selectAll">
                انتخاب همه <span id="selectedCount" class="badge bg-secondary ms-1">0</span>
            </label>
        </div>
        <div class="small text-muted">تعداد کل: <span id="totalItemsCount">0</span></div>
    </div>

    <!-- Data Container -->
    <div id="queueContainer" class="row">
        <!-- Cards will be injected here via JS -->
        <div class="text-center py-5" id="loadingSpinner">
            <div class="spinner-border text-primary" role="status">
                <span class="visually-hidden">در حال بارگذاری...</span>
            </div>
        </div>
    </div>

    <!-- Pagination -->
    <nav class="mt-4 d-flex justify-content-center">
        <ul class="pagination pagination-sm" id="paginationControls">
            <!-- Pagination injected via JS -->
        </ul>
    </nav>
</div>

<!-- Sticky Bulk Action Footer -->
<div class="bulk-action-bar" id="bulkActionBar">
    <div class="container-fluid d-flex justify-content-around gap-2">
        <button class="btn btn-danger btn-sm flex-fill" onclick="performBulkAction('delete')">
            <i class="bi bi-trash"></i> حذف
        </button>
        <button class="btn btn-warning btn-sm flex-fill" onclick="performBulkAction('retry_normal')">
            <i class="bi bi-arrow-counterclockwise"></i> به صف
        </button>
        <button class="btn btn-primary btn-sm flex-fill" onclick="performBulkAction('retry_immediate')">
            <i class="bi bi-lightning-fill"></i> فوری الان
        </button>
    </div>
</div>

<script>
let currentPage = 1;
const limit = 20;

function fetchQueue() {
    const container = document.getElementById('queueContainer');
    container.innerHTML = '<div class="text-center py-5 w-100"><div class="spinner-border text-primary"></div></div>';
    
    const params = new URLSearchParams({
        page: currentPage,
        limit: limit,
        status: document.getElementById('filterStatus').value,
        messenger_type: document.getElementById('filterMessenger').value,
        sku: document.getElementById('filterSku').value,
        date_from: document.getElementById('filterDateFrom').value,
        date_to: document.getElementById('filterDateTo').value
    });

    fetch(`<?= API_BASE_URL ?>/messenger_queue.php?${params.toString()}`, {
        headers: { 'X-Api-Key': '<?= UI_API_KEY ?>' }
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            document.getElementById('totalItemsCount').innerText = data.total_items;
            renderCards(data.items);
            renderPagination(data.total_items);
            updateSelection(); // reset selections
        } else {
            container.innerHTML = `<div class="alert alert-danger w-100">${data.error}</div>`;
        }
    }).catch(err => {
        container.innerHTML = `<div class="alert alert-danger w-100">خطای ارتباط با سرور</div>`;
    });
}

function renderCards(items) {
    const container = document.getElementById('queueContainer');
    container.innerHTML = '';
    
    if (items.length === 0) {
        container.innerHTML = '<div class="text-center py-4 w-100 text-muted">هیچ رکوردی یافت نشد.</div>';
        return;
    }

    items.forEach(item => {
        const badgeColor = item.status === 'failed' ? 'danger' : (item.status === 'sent' ? 'success' : 'warning text-dark');
        let icon = 'telegram';
        if(item.messenger_type === 'bale') icon = 'chat-dots';
        if(item.messenger_type === 'rubika') icon = 'phone';
        
        const card = `
        <div class="col-12 col-md-6 col-lg-4">
            <div class="card queue-card status-${item.status} h-100">
                <div class="card-body p-3">
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <div class="form-check">
                            <input class="form-check-input item-checkbox" type="checkbox" value="${item.id}" id="chk_${item.id}">
                            <label class="form-check-label fw-bold" for="chk_${item.id}">${item.sku}</label>
                        </div>
                        <span class="badge bg-${badgeColor} rounded-pill">${item.status}</span>
                    </div>
                    
                    <div class="small mb-1 text-muted">
                        <i class="bi bi-${icon}"></i> ${item.channel_name || 'نامعلوم'} (${item.action})
                    </div>
                    
                    ${item.error_message ? `<div class="alert alert-danger p-1 small mt-2 mb-0" style="font-size:0.75rem;"><i class="bi bi-exclamation-triangle"></i> ${item.error_message}</div>` : ''}
                    
                    <div class="d-flex justify-content-between align-items-center mt-2" style="font-size:0.7rem; color:#888;">
                        <span>تلاش: ${item.attempts}</span>
                        <span dir="ltr">${item.updated_at}</span>
                    </div>
                </div>
            </div>
        </div>`;
        container.innerHTML += card;
    });

    // Add listener to checkboxes
    document.querySelectorAll('.item-checkbox').forEach(chk => {
        chk.addEventListener('change', updateSelection);
    });
}

function renderPagination(total) {
    const totalPages = Math.ceil(total / limit);
    const ul = document.getElementById('paginationControls');
    ul.innerHTML = '';
    
    if (totalPages <= 1) return;

    if (currentPage > 1) {
        ul.innerHTML += `<li class="page-item"><a class="page-link" href="#" onclick="changePage(${currentPage - 1})">قبلی</a></li>`;
    }
    
    ul.innerHTML += `<li class="page-item disabled"><a class="page-link">صفحه ${currentPage} از ${totalPages}</a></li>`;
    
    if (currentPage < totalPages) {
        ul.innerHTML += `<li class="page-item"><a class="page-link" href="#" onclick="changePage(${currentPage + 1})">بعدی</a></li>`;
    }
}

function changePage(page) {
    currentPage = page;
    fetchQueue();
}

function updateSelection() {
    const checkboxes = document.querySelectorAll('.item-checkbox:checked');
    const count = checkboxes.length;
    document.getElementById('selectedCount').innerText = count;
    
    const actionBar = document.getElementById('bulkActionBar');
    if (count > 0) {
        actionBar.style.display = 'block';
    } else {
        actionBar.style.display = 'none';
        document.getElementById('selectAll').checked = false;
    }
}

function performBulkAction(actionType) {
    const checkboxes = document.querySelectorAll('.item-checkbox:checked');
    const ids = Array.from(checkboxes).map(chk => chk.value);
    
    if (ids.length === 0) return;
    
    const messages = {
        'delete': 'آیا از حذف این رکوردها مطمئن هستید؟',
        'retry_normal': 'رکوردهای انتخاب شده به صف عادی برگردند؟',
        'retry_immediate': 'آیا می‌خواهید همین الان این رکوردها ارسال شوند؟ این کار ممکن است کمی طول بکشد.'
    };

    if (!confirm(messages[actionType])) return;

    // Show loading on buttons
    const actionBar = document.getElementById('bulkActionBar');
    const originalBarHTML = actionBar.innerHTML;
    actionBar.innerHTML = '<div class="text-center w-100"><div class="spinner-border spinner-border-sm text-primary"></div> در حال پردازش...</div>';

    fetch(`<?= API_BASE_URL ?>/messenger_queue_action.php`, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-Api-Key': '<?= UI_API_KEY ?>'
        },
        body: JSON.stringify({ action: actionType, ids: ids })
    })
    .then(res => res.json())
    .then(data => {
        actionBar.innerHTML = originalBarHTML;
        if (data.success) {
            let msg = `عملیات با موفقیت روی ${data.affected_rows} رکورد انجام شد.`;
            if (actionType === 'retry_immediate' && data.details) {
                msg += `\nموفق: ${data.details.success.length} | خطا: ${data.details.failed.length}`;
            }
            alert(msg);
            document.getElementById('selectAll').checked = false;
            fetchQueue();
        } else {
            alert('خطا: ' + data.error);
        }
    }).catch(err => {
        actionBar.innerHTML = originalBarHTML;
        alert('خطای ارتباط با سرور');
    });
}

// Event Listeners
document.getElementById('filterForm').addEventListener('submit', function(e) {
    e.preventDefault();
    currentPage = 1;
    fetchQueue();
});

document.getElementById('selectAll').addEventListener('change', function(e) {
    const isChecked = e.target.checked;
    document.querySelectorAll('.item-checkbox').forEach(chk => {
        chk.checked = isChecked;
    });
    updateSelection();
});

// Initial fetch
document.addEventListener('DOMContentLoaded', fetchQueue);
</script>

<?php require_once 'includes/footer.php'; ?>
