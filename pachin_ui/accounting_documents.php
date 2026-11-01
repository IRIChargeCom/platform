<?php
$page_title = "اسناد حسابداری محلی (Bas90)";
require_once 'includes/header.php';
require_once 'config.php';

// Access Control
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    echo '<div class="basalam-container" style="margin-top: 40px;"><div class="alert alert-danger">دسترسی غیرمجاز. این صفحه مخصوص مدیر سیستم است.</div></div>';
    require_once 'includes/footer.php';
    exit();
}
?>

<!-- Persian Datepicker CSS (Loaded Locally) -->
<link rel="stylesheet" href="assets/css/persian-datepicker.min.css"/>

<div class="basalam-container pb-5">
    <div class="basalam-header">
        <div class="basalam-header-data">
            <div style="text-align: right; flex: 1;">
                <h2 class="basalam-h" style="margin-bottom: 8px !important;">اسناد حسابداری محلی (Bas90)</h2>
                <p class="basalam-p" style="text-align: right;">
                    مشاهده فاکتورها، پیش‌فاکتورها، سفارشات خرید و اسناد همگام‌سازی شده از نرم‌افزار حسابداری برجسته.
                </p>
            </div>
        </div>
    </div>

    <!-- Filters Section -->
    <div class="card shadow-sm border-0 mb-4 rounded-4 animate__animated animate__fadeIn" style="background: var(--bg-surface); backdrop-filter: blur(10px);">
        <div class="card-body p-4">
            <form id="filterForm" onsubmit="event.preventDefault(); loadDocuments(1);">
                <div class="row g-3">
                    <div class="col-md-3 col-12">
                        <label class="form-label small fw-bold text-secondary">جستجو (شماره فاکتور یا کد داخلی)</label>
                        <div class="input-group">
                            <span class="input-group-text bg-light border-end-0"><i class="bi bi-search text-muted"></i></span>
                            <input type="text" id="searchQuery" class="form-control bg-light border-start-0" placeholder="مثلاً: 552 یا 554...">
                        </div>
                    </div>
                    <div class="col-md-2 col-6">
                        <label class="form-label small fw-bold text-secondary">نوع سند</label>
                        <select id="docTypeFilter" class="form-select bg-light">
                            <option value="">همه اسناد</option>
                            <option value="khoroj">فاکتور فروش / برگشت خرید</option>
                            <option value="khoroj_order">پیش‌فاکتور فروش</option>
                            <option value="vorod">فاکتور خرید / برگشت فروش</option>
                            <option value="vorod_order">سفارش خرید</option>
                        </select>
                    </div>
                    <div class="col-md-2 col-6">
                        <label class="form-label small fw-bold text-secondary">انبار</label>
                        <select id="warehouseFilter" class="form-select bg-light">
                            <option value="">همه انبارها</option>
                            <!-- Populated dynamically -->
                        </select>
                    </div>
                    <div class="col-md-1 col-6">
                        <label class="form-label small fw-bold text-secondary">کد طرف حساب</label>
                        <input type="text" id="customerFilter" class="form-control bg-light" placeholder="کد مشتری...">
                    </div>
                    <div class="col-md-2 col-6">
                        <label class="form-label small fw-bold text-secondary">از تاریخ (شمسی)</label>
                        <input type="text" id="fromDateFilter" class="form-control bg-light" placeholder="انتخاب تاریخ..." autocomplete="off">
                    </div>
                    <div class="col-md-2 col-6">
                        <label class="form-label small fw-bold text-secondary">تا تاریخ (شمسی)</label>
                        <input type="text" id="toDateFilter" class="form-control bg-light" placeholder="انتخاب تاریخ..." autocomplete="off">
                    </div>
                    <div class="col-12 d-flex justify-content-end gap-2 mt-3">
                        <button type="button" class="btn btn-outline-secondary px-4 py-2" onclick="resetFilters()">پاک کردن فیلترها</button>
                        <button type="submit" class="btn btn-primary px-5 py-2 shadow-sm fw-bold">
                            <i class="bi bi-funnel-fill"></i> اعمال فیلتر
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Documents List -->
    <div class="card shadow-sm border-0 rounded-4" style="background: var(--bg-surface); backdrop-filter: blur(10px);">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-striped table-hover mb-0 align-middle table-responsive-card" style="font-family: PelakFA; direction: rtl;">
                    <thead class="table-light">
                        <tr>
                            <th class="py-3 px-4">کد سند (سیستم)</th>
                            <th class="py-3">شماره سند (حسابداری)</th>
                            <th class="py-3">نوع سند</th>
                            <th class="py-3">انبار</th>
                            <th class="py-3">کد طرف حساب</th>
                            <th class="py-3">تاریخ سند</th>
                            <th class="py-3">تعداد اقلام</th>
                            <th class="py-3">مبلغ کل (تومان)</th>
                            <th class="py-3 px-4 text-center">عملیات</th>
                        </tr>
                    </thead>
                    <tbody id="documentsTableBody">
                        <tr>
                            <td colspan="9" class="text-center py-5">
                                <div class="spinner-border text-primary spinner-border-sm me-2" role="status"></div>
                                در حال بارگذاری اسناد...
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Pagination -->
    <div class="d-flex justify-content-center mt-4">
        <ul class="pagination pagination-sm shadow-sm" id="paginationContainer"></ul>
    </div>
</div>

<!-- Document Details Modal -->
<div class="modal fade" id="docDetailsModal" tabindex="-1" aria-hidden="true" dir="rtl">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content rounded-4 border-0 shadow-lg" style="background: var(--bg-surface); backdrop-filter: blur(15px);">
            <div class="modal-header border-bottom-0 pb-0 d-flex justify-content-between align-items-center p-4">
                <h5 class="modal-title fw-bold" style="color: var(--text-primary);">
                    <i class="bi bi-file-earmark-text text-primary me-2"></i>
                    جزئیات سند حسابداری شماره <span id="modal-invoice-number" class="text-primary"></span>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close" style="margin: 0;"></button>
            </div>
            <div class="modal-body p-4">
                <!-- Info Header -->
                <div class="row g-3 mb-4 p-3 bg-light rounded-3 text-secondary" style="font-size: 0.9rem;">
                    <div class="col-6 col-md-3">
                        <span class="fw-bold text-dark d-block">نوع سند:</span>
                        <span id="modal-doc-type" class="badge"></span>
                    </div>
                    <div class="col-6 col-md-3">
                        <span class="fw-bold text-dark d-block">کد داخلی سند:</span>
                        <code id="modal-doc-code"></code>
                    </div>
                    <div class="col-6 col-md-3">
                        <span class="fw-bold text-dark d-block">کد طرف حساب:</span>
                        <span id="modal-customer-code"></span>
                    </div>
                    <div class="col-6 col-md-3">
                        <span class="fw-bold text-dark d-block">تاریخ سند:</span>
                        <span id="modal-date"></span>
                    </div>
                    <div class="col-6 col-md-3 mt-2">
                        <span class="fw-bold text-dark d-block">انبار مربوطه:</span>
                        <span id="modal-warehouse"></span>
                    </div>
                    <div class="col-6 col-md-3 mt-2">
                        <span class="fw-bold text-dark d-block">جمع کل سند:</span>
                        <span id="modal-total-amount" class="fw-bold text-success"></span>
                    </div>
                    <div class="col-12 col-md-6 mt-2">
                        <span class="fw-bold text-dark d-block">توضیحات / وضعیت:</span>
                        <span id="modal-status-text"></span>
                    </div>
                </div>

                <!-- Items Table -->
                <h6 class="fw-bold mb-3" style="color: var(--text-primary);">لیست اقلام سند</h6>
                <div class="table-responsive rounded-3 border">
                    <table class="table table-striped table-hover align-middle mb-0 table-responsive-card" style="font-family: PelakFA; font-size: 0.9rem; direction: rtl;">
                        <thead class="table-light">
                            <tr>
                                <th style="text-align: right;">ردیف</th>
                                <th style="text-align: right;">نام محصول / شناسه کالا</th>
                                <th style="text-align: right;">کد کالا (داخلی)</th>
                                <th style="text-align: center;">تعداد</th>
                                <th style="text-align: left;">قیمت واحد (ریال)</th>
                                <th style="text-align: left;">جمع کل (ریال)</th>
                                <th style="text-align: right;">توضیحات</th>
                            </tr>
                        </thead>
                        <tbody id="modalItemsBody">
                            <!-- Populated dynamically -->
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer border-top-0 p-4">
                <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">بستن پنجره</button>
            </div>
        </div>
    </div>
</div>

<!-- Persian Datepicker JS Dependencies (Loaded Locally) -->
<script src="assets/js/persian-date.min.js"></script>
<script src="assets/js/persian-datepicker.min.js"></script>

<script>
document.addEventListener('DOMContentLoaded', function() {
    loadWarehouses();
    loadDocuments(1);

    // Initialize Persian Datepicker
    $('#fromDateFilter').persianDatepicker({
        format: 'YYYY/MM/DD',
        autoClose: true,
        initialValue: false,
        observer: true,
        persianDigit: false
    });

    $('#toDateFilter').persianDatepicker({
        format: 'YYYY/MM/DD',
        autoClose: true,
        initialValue: false,
        observer: true,
        persianDigit: false
    });
});

function getJalaliIntFromShamsiInput(shamsiStr) {
    if (!shamsiStr) return null;
    
    // Normalize Persian digits to English digits
    let normalized = shamsiStr.replace(/[۰-۹]/g, d => '0123456789'['۰۱۲۳۴۵۶۷۸۹'.indexOf(d)]);
    
    // Remove slashes
    let cleaned = normalized.replace(/\//g, '');
    
    if (cleaned.length === 8) {
        return parseInt(cleaned);
    }
    return null;
}

async function loadWarehouses() {
    try {
        const warehouses = await api_get_js('/warehouses.php');
        const select = document.getElementById('warehouseFilter');
        select.innerHTML = '<option value="">همه انبارها</option>';
        warehouses.forEach(w => {
            const opt = document.createElement('option');
            opt.value = w.id;
            opt.textContent = w.name + (w.is_linked_to_accounting ? '' : ' (مجازی)');
            select.appendChild(opt);
        });
    } catch (e) {
        console.error('Error loading warehouses:', e);
    }
}

function resetFilters() {
    document.getElementById('searchQuery').value = '';
    document.getElementById('docTypeFilter').value = '';
    document.getElementById('warehouseFilter').value = '';
    document.getElementById('customerFilter').value = '';
    document.getElementById('fromDateFilter').value = '';
    document.getElementById('toDateFilter').value = '';
    loadDocuments(1);
}

async function loadDocuments(page = 1) {
    const tbody = document.getElementById('documentsTableBody');
    tbody.innerHTML = `
        <tr>
            <td colspan="9" class="text-center py-5">
                <div class="spinner-border text-primary spinner-border-sm me-2" role="status"></div>
                در حال بارگذاری اسناد...
            </td>
        </tr>
    `;

    const search = document.getElementById('searchQuery').value.trim();
    const docType = document.getElementById('docTypeFilter').value;
    const warehouseId = document.getElementById('warehouseFilter').value;
    const customer = document.getElementById('customerFilter').value.trim();
    const fromDate = document.getElementById('fromDateFilter').value;
    const toDate = document.getElementById('toDateFilter').value;

    let url = `/accounting_documents.php?page=${page}&limit=15`;
    if (search) url += `&search=${encodeURIComponent(search)}`;
    if (docType) url += `&doc_type=${encodeURIComponent(docType)}`;
    if (warehouseId) url += `&warehouse_id=${warehouseId}`;
    if (customer) url += `&customer=${encodeURIComponent(customer)}`;
    
    const fromDateJalali = getJalaliIntFromShamsiInput(fromDate);
    if (fromDateJalali) url += `&from_date=${fromDateJalali}`;

    const toDateJalali = getJalaliIntFromShamsiInput(toDate);
    if (toDateJalali) url += `&to_date=${toDateJalali}`;

    try {
        const response = await api_get_js(url);
        if (response.success) {
            renderTable(response.data);
            renderPagination(response.pagination);
        } else {
            tbody.innerHTML = `<tr><td colspan="9" class="text-center text-danger py-4">خطا: ${response.message || 'خطای نامشخص'}</td></tr>`;
        }
    } catch (error) {
        console.error(error);
        tbody.innerHTML = `<tr><td colspan="9" class="text-center text-danger py-4">خطا در ارتباط با سرور: ${error.message}</td></tr>`;
    }
}

function renderTable(documents) {
    const tbody = document.getElementById('documentsTableBody');
    tbody.innerHTML = '';

    if (documents.length === 0) {
        tbody.innerHTML = `<tr><td colspan="9" class="text-center py-5 text-muted">هیچ سند حسابداری منطبقی یافت نشد.</td></tr>`;
        return;
    }

    documents.forEach(doc => {
        const formattedAmount = new Intl.NumberFormat('fa-IR').format(doc.total_amount);
        
        tbody.innerHTML += `
            <tr class="animate__animated animate__fadeIn">
                <td data-label="کد سند (سیستم)" class="px-4"><code>${doc.document_code}</code></td>
                <td data-label="شماره سند (حسابداری)"><span class="badge bg-light text-dark border">${doc.invoice_number}</span></td>
                <td data-label="نوع سند"><span class="badge ${doc.type_class}">${doc.type_label}</span></td>
                <td data-label="انبار"><span class="badge bg-secondary">${doc.warehouse_name}</span></td>
                <td data-label="کد طرف حساب">${doc.customer_code}</td>
                <td data-label="تاریخ سند" dir="ltr">${doc.date}</td>
                <td data-label="تعداد اقلام" class="text-center fw-bold">${doc.items_count}</td>
                <td data-label="مبلغ کل (تومان)" class="fw-bold text-success">${formattedAmount} تومان</td>
                <td data-label="عملیات" class="px-4 text-center">
                    <button class="btn btn-sm btn-outline-primary rounded-pill px-3" onclick="viewDetails(${doc.document_code}, '${doc.document_type}')">
                        <i class="bi bi-eye"></i> مشاهده جزئیات
                    </button>
                </td>
            </tr>
        `;
    });
}

function renderPagination(pagination) {
    const container = document.getElementById('paginationContainer');
    container.innerHTML = '';

    if (pagination.pages <= 1) return;

    // Previous Button
    if (pagination.page > 1) {
        container.innerHTML += `
            <li class="page-item">
                <a class="page-link" href="#" onclick="loadDocuments(${pagination.page - 1}); return false;">قبلی</a>
            </li>
        `;
    }

    // Page Numbers
    for (let i = 1; i <= pagination.pages; i++) {
        if (i === 1 || i === pagination.pages || (i >= pagination.page - 2 && i <= pagination.page + 2)) {
            container.innerHTML += `
                <li class="page-item ${i === pagination.page ? 'active' : ''}">
                    <a class="page-link" href="#" onclick="loadDocuments(${i}); return false;">${i}</a>
                </li>
            `;
        } else if (i === pagination.page - 3 || i === pagination.page + 3) {
            container.innerHTML += `<li class="page-item disabled"><span class="page-link">...</span></li>`;
        }
    }

    // Next Button
    if (pagination.page < pagination.pages) {
        container.innerHTML += `
            <li class="page-item">
                <a class="page-link" href="#" onclick="loadDocuments(${pagination.page + 1}); return false;">بعدی</a>
            </li>
        `;
    }
}

async function viewDetails(code, type) {
    const modal = new bootstrap.Modal(document.getElementById('docDetailsModal'));
    
    // Reset modal content and show loading
    document.getElementById('modal-invoice-number').innerText = '...';
    document.getElementById('modal-doc-type').innerText = 'در حال دریافت...';
    document.getElementById('modal-doc-type').className = 'badge bg-secondary';
    document.getElementById('modal-doc-code').innerText = '...';
    document.getElementById('modal-customer-code').innerText = '...';
    document.getElementById('modal-date').innerText = '...';
    document.getElementById('modal-warehouse').innerText = '...';
    document.getElementById('modal-total-amount').innerText = '...';
    document.getElementById('modal-status-text').innerText = '...';
    document.getElementById('modalItemsBody').innerHTML = '<tr><td colspan="7" class="text-center py-4">در حال دریافت اقلام...</td></tr>';
    
    modal.show();

    try {
        const response = await api_get_js(`/accounting_documents.php?code=${code}&type=${type}`);
        if (response.success && response.data) {
            const doc = response.data;
            const header = doc.Header || {};
            const items = doc.Items || [];

            // Set Header details
            document.getElementById('modal-invoice-number').innerText = header.InvoiceNumber || code;
            document.getElementById('modal-doc-code').innerText = code;
            document.getElementById('modal-customer-code').innerText = header.CustomerCode || '-';
            document.getElementById('modal-date').innerText = doc.Header.JalaliDate || header.Date || '-';
            
            // Get warehouse name dynamically
            let whName = header.WarehouseId || '-';
            const select = document.getElementById('warehouseFilter');
            for(let option of select.options) {
                if(option.value == header.WarehouseId) {
                    whName = option.text;
                    break;
                }
            }
            document.getElementById('modal-warehouse').innerText = whName;
            
            document.getElementById('modal-total-amount').innerText = new Intl.NumberFormat('fa-IR').format(header.TotalAmount || 0) + ' ریال';
            document.getElementById('modal-status-text').innerText = header.Status || '-';

            // Document Type badges
            const typeBadge = document.getElementById('modal-doc-type');
            switch (type) {
                case 'khoroj_order':
                    typeBadge.innerText = 'پیش‌فاکتور فروش';
                    typeBadge.className = 'badge bg-warning text-dark';
                    break;
                case 'khoroj':
                    typeBadge.innerText = (header.Status && header.Status.includes('برگشت')) ? 'برگشت از خرید' : 'فاکتور فروش';
                    typeBadge.className = 'badge bg-danger';
                    break;
                case 'vorod_order':
                    typeBadge.innerText = 'سفارش خرید';
                    typeBadge.className = 'badge bg-info text-dark';
                    break;
                case 'vorod':
                    typeBadge.innerText = (header.Status && header.Status.includes('برگشت')) ? 'برگشت از فروش' : 'فاکتور خرید';
                    typeBadge.className = 'badge bg-success';
                    break;
            }

            // Populate Items
            const itemsBody = document.getElementById('modalItemsBody');
            itemsBody.innerHTML = '';
            
            if (items.length === 0) {
                itemsBody.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-muted">این سند هیچ قلم کالایی ندارد.</td></tr>';
                return;
            }

            items.forEach((item, index) => {
                const total = new Intl.NumberFormat('fa-IR').format(item.Quantity * item.Price);
                const price = new Intl.NumberFormat('fa-IR').format(item.Price);
                
                itemsBody.innerHTML += `
                    <tr>
                        <td data-label="ردیف" style="text-align: right;">${index + 1}</td>
                        <td data-label="نام محصول / بارکد" style="text-align: right;">
                            <span class="fw-bold text-dark d-block mb-1">${item.ProductName || 'کالای تعریف نشده در پاچین'}</span>
                            <small class="text-muted d-block" style="font-size:0.75rem;">SKU: ${item.SKU || '-'}</small>
                        </td>
                        <td data-label="کد کالا" style="text-align: right;"><code>${item.ItemCode}</code></td>
                        <td data-label="تعداد" style="text-align: center;" class="fw-bold">${item.Quantity}</td>
                        <td data-label="قیمت واحد" style="text-align: left;">${price} ریال</td>
                        <td data-label="جمع کل" style="text-align: left;" class="fw-bold text-success">${total} ریال</td>
                        <td data-label="توضیحات" style="text-align: right; font-size: 0.85rem;">${item.Description || '-'}</td>
                    </tr>
                `;
            });

        } else {
            alert('خطا در بارگذاری جزئیات سند');
            modal.hide();
        }
    } catch (e) {
        console.error(e);
        alert('خطا در ارتباط با سرور: ' + e.message);
        modal.hide();
    }
}
</script>

<?php
require_once 'includes/footer.php';
?>
