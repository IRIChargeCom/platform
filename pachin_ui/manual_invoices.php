<?php include 'includes/header.php'; ?>

<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2">صدور و مدیریت فاکتور دستی</h1>
    <div class="btn-toolbar mb-2 mb-md-0 d-flex gap-2">
        <a href="purchase_order_wizard.php" class="btn btn-sm btn-success shadow-sm">
            <i class="bi bi-cart-plus"></i> رسید خرید هوشمند (V2)
        </a>
        <button type="button" class="btn btn-sm btn-primary shadow-sm" id="btnNewInvoice">
            <i class="bi bi-plus-circle"></i> صدور فاکتور جدید
        </button>
    </div>
</div>

<!-- Locally saved invoice drafts -->
<div class="card shadow-sm mb-4 border-primary-subtle">
    <div class="card-header bg-light d-flex justify-content-between align-items-center">
        <strong><i class="bi bi-file-earmark-text"></i> پیش‌نویس‌های ذخیره‌شده</strong>
        <small class="text-muted">ذخیره خودکار روی همین مرورگر</small>
    </div>
    <div class="card-body" id="manualInvoiceDraftsList">
        <div class="text-muted small">در حال بررسی پیش‌نویس‌ها...</div>
    </div>
</div>

<!-- Invoice List Table -->
<div class="card shadow-sm mb-4">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead class="table-light">
                    <tr>
                        <th>شماره سفارش</th>
                        <th>تاریخ</th>
                        <th>تعداد اقلام</th>
                        <th>مبلغ کل (تومان)</th>
                        <th>وضعیت</th>
                        <th>عملیات</th>
                    </tr>
                </thead>
                <tbody id="invoicesTableBody">
                    <tr><td colspan="6" class="text-center">در حال بارگذاری...</td></tr>
                </tbody>
            </table>
        </div>
        <nav>
            <ul class="pagination justify-content-center" id="pagination"></ul>
        </nav>
    </div>
</div>


<!-- Manual invoice detail modal -->
<div class="modal fade" id="manualInvoiceDetailsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-light">
                <h5 class="modal-title" id="manualInvoiceDetailsTitle">جزئیات فاکتور</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>
            <div class="modal-body">
                <div id="manualInvoiceDetailsMeta" class="row g-3 mb-4">
                    <div class="col-12 text-muted">در حال دریافت اطلاعات سفارش...</div>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered table-hover align-middle">
                        <thead class="table-light">
                            <tr>
                                <th>کالا</th>
                                <th>کد کالا</th>
                                <th>رنگ</th>
                                <th>سایز</th>
                                <th>تعداد</th>
                                <th>قیمت واحد (تومان)</th>
                                <th>جمع (تومان)</th>
                            </tr>
                        </thead>
                        <tbody id="manualInvoiceDetailsItems">
                            <tr><td colspan="7" class="text-center text-muted">در حال بارگذاری...</td></tr>
                        </tbody>
                        <tfoot>
                            <tr>
                                <th colspan="6" class="text-end">مبلغ کل سفارش</th>
                                <th id="manualInvoiceDetailsTotal">—</th>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">بستن</button>
            </div>
        </div>
    </div>
</div>

<!-- Create Invoice Modal -->
<div class="modal fade" id="createInvoiceModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-light">
                <h5 class="modal-title">صدور پیش‌فاکتور جدید</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form id="invoiceForm">
                    <!-- Customer Info -->
                    <div class="row mb-3">
                        <div class="col-md-4">
                            <label class="form-label">نام مشتری (اختیاری)</label>
                            <input type="text" class="form-control" id="customerName" placeholder="مثلاً: علی رضایی">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">توضیحات</label>
                            <input type="text" class="form-control" id="invoiceDescription" placeholder="توضیحات فاکتور">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">تاریخ فاکتور شمسی (اختیاری)</label>
                            <input type="text" class="form-control" id="invoiceDate" placeholder="مثلاً: 1405/08/15 (تاریخ شمسی)" dir="ltr">
                        </div>
                    </div>

                    <hr>

                    <!-- Add Item Section -->
                    <h6 class="mb-3">افزودن کالا</h6>
                    <div class="card bg-light border-0 mb-3">
                        <div class="card-body">
                            <div class="row g-2">
                                <div class="col-md-6">
                                    <label class="form-label small">جستجوی محصول (SKU یا نام)</label>
                                    <div class="position-relative">
                                        <input type="text" class="form-control" id="productSearch" placeholder="نام یا کد محصول..." autocomplete="off">
                                        <select class="form-select position-absolute start-0 w-100 mt-1 d-none shadow" id="productSelect" style="z-index: 1050; border-top: none;"></select>
                                    </div>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label small">تعداد</label>
                                    <input type="number" class="form-control" id="itemQty" value="1" min="1">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label small">قیمت واحد (تومان)</label>
                                    <input type="text" class="form-control" id="itemPrice" placeholder="قیمت">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small">انبار</label>
                                    <select class="form-select" id="warehouseSelect">
                                        <!-- Options populated via JS -->
                                    </select>
                                </div>
                                <div class="col-md-6 d-flex align-items-end">
                                    <button type="button" class="btn btn-success w-100" id="btnAddItem">
                                        <i class="bi bi-plus"></i> افزودن به لیست
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Items Table -->
                    <div class="table-responsive mb-3" style="max-height: 250px; overflow-y: auto;">
                        <table class="table table-sm table-bordered">
                            <thead class="table-secondary sticky-top">
                                <tr>
                                    <th>محصول</th>
                                    <th>انبار</th>
                                    <th>تعداد</th>
                                    <th>قیمت واحد</th>
                                    <th>جمع</th>
                                    <th>حذف</th>
                                </tr>
                            </thead>
                            <tbody id="invoiceItemsBody">
                                <!-- Dynamic Items -->
                            </tbody>
                            <tfoot>
                                <tr>
                                    <th colspan="4" class="text-end">جمع کل فاکتور:</th>
                                    <th colspan="2" id="totalInvoiceAmount">0</th>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                <button type="button" class="btn btn-primary" id="btnSubmitInvoice">ثبت نهایی فاکتور</button>
            </div>
        </div>
    </div>
</div>

<script>
    // State
    let cartItems = [];
    let warehouses = [];
    let selectedProduct = null;
    let searchTimeout = null;

    // Local drafts persist across tab/browser closes and account logout on this browser profile.
    const DRAFTS_STORAGE_KEY = 'pachin_manual_invoice_drafts_v1';
    let invoiceDrafts = [];
    let currentDraftId = null;
    let draftSaveTimer = null;
    let suppressDraftAutosave = false;

    // --- Jalali (Shamsi) to Gregorian Date Converter ---
    // Converts a Shamsi date string (e.g., "1405/08/15") to Gregorian ISO format (e.g., "2026-11-05")
    // Used to ensure the C# agent (which uses DateTime.TryParse) always receives Gregorian dates.
    function jalaliToGregorian(jy, jm, jd) {
        jy = parseInt(jy); jm = parseInt(jm); jd = parseInt(jd);
        jy += 1595;
        var days = -355668 + (365 * jy) + (Math.floor(jy / 33) * 8) + Math.floor(((jy % 33) + 3) / 4) + jd + ((jm < 7) ? (jm - 1) * 31 : ((jm - 7) * 30 + 186));
        var gy = 400 * Math.floor(days / 146097);
        days %= 146097;
        if (days > 36524) {
            gy += 100 * Math.floor(--days / 36524);
            days %= 36524;
            if (days >= 365) days++;
        }
        gy += 4 * Math.floor(days / 1461);
        days %= 1461;
        if (days > 365) {
            gy += Math.floor((days - 1) / 365);
            days = (days - 1) % 365;
        }
        var gd = days + 1;
        var sal_a = [0, 31, ((gy % 4 === 0 && gy % 100 !== 0) || (gy % 400 === 0)) ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        var gm;
        for (gm = 0; gm < 13 && gd > sal_a[gm]; gm++) gd -= sal_a[gm];
        return gy + '-' + String(gm).padStart(2, '0') + '-' + String(gd).padStart(2, '0');
    }

    // Converts the raw invoice date input to Gregorian format for the API.
    // If the year >= 1300, it's treated as Shamsi and converted.
    // If already Gregorian or empty, returns as-is.
    function convertInvoiceDateForApi(rawDate) {
        if (!rawDate || rawDate.trim() === '') return '';
        var cleaned = rawDate.trim().replace(/[\/\-\.]/g, '/');
        var parts = cleaned.split('/');
        if (parts.length !== 3) return rawDate; // Not a recognizable date, send as-is
        var year = parseInt(parts[0]);
        var month = parseInt(parts[1]);
        var day = parseInt(parts[2]);
        if (isNaN(year) || isNaN(month) || isNaN(day)) return rawDate;
        // If year >= 1300, it's Shamsi (Jalali) -> convert to Gregorian
        if (year >= 1300 && year < 1500) {
            return jalaliToGregorian(year, month, day);
        }
        // Otherwise assume Gregorian, return in ISO format
        return year + '-' + String(month).padStart(2, '0') + '-' + String(day).padStart(2, '0');
    }

    // --- Initialization ---
    document.addEventListener('DOMContentLoaded', function() {
        loadInvoices();
        loadWarehouses();
        loadInvoiceDrafts();
        renderInvoiceDrafts();

        document.getElementById('btnNewInvoice').addEventListener('click', startNewInvoiceDraft);
        document.getElementById('customerName').addEventListener('input', scheduleDraftSave);
        document.getElementById('invoiceDescription').addEventListener('input', scheduleDraftSave);
        document.getElementById('itemQty').addEventListener('input', scheduleDraftSave);
        document.getElementById('itemPrice').addEventListener('input', scheduleDraftSave);
        document.getElementById('warehouseSelect').addEventListener('change', scheduleDraftSave);
        document.getElementById('productSearch').addEventListener('input', scheduleDraftSave);
        document.getElementById('manualInvoiceDraftsList').addEventListener('click', function(event) {
            const openButton = event.target.closest('[data-draft-open]');
            const deleteButton = event.target.closest('[data-draft-delete]');
            if (openButton) openInvoiceDraft(openButton.getAttribute('data-draft-open'));
            if (deleteButton) {
                event.stopPropagation();
                deleteInvoiceDraft(deleteButton.getAttribute('data-draft-delete'));
            }
        });
        document.getElementById('createInvoiceModal').addEventListener('hidden.bs.modal', function() {
            saveCurrentInvoiceDraft();
        });
        window.addEventListener('pagehide', saveCurrentInvoiceDraft);


        document.getElementById('invoicesTableBody').addEventListener('click', function(event) {
            const detailsButton = event.target.closest('[data-view-invoice]');
            if (detailsButton) {
                openManualInvoiceDetails(detailsButton.getAttribute('data-view-invoice'));
                return;
            }

            const approveButton = event.target.closest('[data-approve-invoice]');
            if (approveButton) {
                window.approveInvoice(approveButton.getAttribute('data-approve-invoice'));
                return;
            }

            const resendButton = event.target.closest('[data-resend-invoice]');
            if (resendButton) {
                window.resendInvoice(resendButton.getAttribute('data-resend-invoice'));
            }
        });

        // Live Search Listener with Debounce
        document.getElementById('productSearch').addEventListener('input', function(e) {
            clearTimeout(searchTimeout);
            const query = e.target.value.trim();
            
            if (query.length < 3) {
                document.getElementById('productSelect').classList.add('d-none');
                return;
            }

            searchTimeout = setTimeout(() => {
                performLiveSearch(query);
            }, 400); // 400ms delay
        });

        // Hide dropdown when clicking outside
        document.addEventListener('click', function(e) {
            if (!e.target.closest('#productSearch') && !e.target.closest('#productSelect')) {
                document.getElementById('productSelect').classList.add('d-none');
            }
        });

        // Handle selection
        document.getElementById('productSelect').addEventListener('change', selectProduct);
        // Also handle click on option for better UX
        document.getElementById('productSelect').addEventListener('click', function(e) {
            if(e.target.tagName === 'OPTION') {
                selectProduct();
            }
        });

        document.getElementById('btnAddItem').addEventListener('click', addItemToCart);
        document.getElementById('btnSubmitInvoice').addEventListener('click', submitInvoice);
    });


    function loadInvoiceDrafts() {
        try {
            const raw = localStorage.getItem(DRAFTS_STORAGE_KEY);
            const parsed = raw ? JSON.parse(raw) : [];
            invoiceDrafts = Array.isArray(parsed) ? parsed.filter(function(draft) {
                return draft && typeof draft.id === 'string';
            }) : [];
            invoiceDrafts.sort(function(a, b) {
                return String(b.updated_at || '').localeCompare(String(a.updated_at || ''));
            });
        } catch (error) {
            console.error('Unable to load local invoice drafts:', error);
            invoiceDrafts = [];
        }
    }

    function persistInvoiceDrafts() {
        try {
            localStorage.setItem(DRAFTS_STORAGE_KEY, JSON.stringify(invoiceDrafts));
            renderInvoiceDrafts();
            return true;
        } catch (error) {
            console.error('Unable to save local invoice drafts:', error);
            alert('ذخیره پیش‌نویس در مرورگر ممکن نشد. فضای ذخیره‌سازی مرورگر را بررسی کنید.');
            return false;
        }
    }

    function makeDraftId() {
        return 'draft_' + Date.now() + '_' + Math.random().toString(36).slice(2, 9);
    }

    function getCurrentDraftSnapshot() {
        return {
            id: currentDraftId,
            customer_name: document.getElementById('customerName').value,
            description: document.getElementById('invoiceDescription').value,
            invoice_date: document.getElementById('invoiceDate').value,
            items: cartItems.map(function(item) { return Object.assign({}, item); }),
            pending_item: {
                selected_product: selectedProduct ? Object.assign({}, selectedProduct) : null,
                product_search: document.getElementById('productSearch').value,
                item_qty: document.getElementById('itemQty').value,
                item_price: document.getElementById('itemPrice').value,
                warehouse_id: document.getElementById('warehouseSelect').value
            },
            updated_at: new Date().toISOString()
        };
    }

    function scheduleDraftSave() {
        if (suppressDraftAutosave || !currentDraftId) return;
        if (draftSaveTimer) clearTimeout(draftSaveTimer);
        draftSaveTimer = setTimeout(saveCurrentInvoiceDraft, 350);
    }

    function saveCurrentInvoiceDraft() {
        if (suppressDraftAutosave || !currentDraftId) return;
        if (draftSaveTimer) {
            clearTimeout(draftSaveTimer);
            draftSaveTimer = null;
        }
        const snapshot = getCurrentDraftSnapshot();
        const index = invoiceDrafts.findIndex(function(draft) { return draft.id === currentDraftId; });
        if (index >= 0) invoiceDrafts[index] = snapshot;
        else invoiceDrafts.unshift(snapshot);
        invoiceDrafts.sort(function(a, b) {
            return String(b.updated_at || '').localeCompare(String(a.updated_at || ''));
        });
        persistInvoiceDrafts();
    }

    function resetInvoiceEditor() {
        suppressDraftAutosave = true;
        document.getElementById('customerName').value = '';
        document.getElementById('invoiceDescription').value = '';
        document.getElementById('invoiceDate').value = '';
        document.getElementById('productSearch').value = '';
        document.getElementById('itemQty').value = '1';
        document.getElementById('itemPrice').value = '';
        document.getElementById('productSelect').classList.add('d-none');
        cartItems = [];
        selectedProduct = null;
        renderCart();
        suppressDraftAutosave = false;
    }

    function startNewInvoiceDraft() {
        saveCurrentInvoiceDraft();
        currentDraftId = makeDraftId();
        resetInvoiceEditor();
        invoiceDrafts.unshift(getCurrentDraftSnapshot());
        persistInvoiceDrafts();
        bootstrap.Modal.getOrCreateInstance(document.getElementById('createInvoiceModal')).show();
    }

    function openInvoiceDraft(draftId) {
        saveCurrentInvoiceDraft();
        const draft = invoiceDrafts.find(function(item) { return item.id === draftId; });
        if (!draft) return;
        currentDraftId = draft.id;
        suppressDraftAutosave = true;
        document.getElementById('customerName').value = draft.customer_name || '';
        document.getElementById('invoiceDescription').value = draft.description || '';
        document.getElementById('invoiceDate').value = draft.invoice_date || '';
        cartItems = Array.isArray(draft.items) ? draft.items.map(function(item) { return Object.assign({}, item); }) : [];
        const pending = draft.pending_item || {};
        selectedProduct = pending.selected_product ? Object.assign({}, pending.selected_product) : null;
        document.getElementById('productSearch').value = pending.product_search || '';
        document.getElementById('itemQty').value = pending.item_qty || '1';
        document.getElementById('itemPrice').value = pending.item_price || '';
        if (pending.warehouse_id) document.getElementById('warehouseSelect').value = pending.warehouse_id;
        document.getElementById('productSelect').classList.add('d-none');
        renderCart();
        suppressDraftAutosave = false;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('createInvoiceModal')).show();
    }

    function deleteInvoiceDraft(draftId) {
        const draft = invoiceDrafts.find(function(item) { return item.id === draftId; });
        if (!draft || !confirm('این پیش‌نویس حذف شود؟ این کار قابل بازگشت نیست.')) return;
        invoiceDrafts = invoiceDrafts.filter(function(item) { return item.id !== draftId; });
        if (currentDraftId === draftId) currentDraftId = null;
        persistInvoiceDrafts();
    }

    function removeCurrentInvoiceDraftAfterSubmit() {
        if (!currentDraftId) return;
        const submittedDraftId = currentDraftId;
        invoiceDrafts = invoiceDrafts.filter(function(draft) { return draft.id !== submittedDraftId; });
        currentDraftId = null;
        if (draftSaveTimer) {
            clearTimeout(draftSaveTimer);
            draftSaveTimer = null;
        }
        persistInvoiceDrafts();
    }

    function renderInvoiceDrafts() {
        const container = document.getElementById('manualInvoiceDraftsList');
        if (!container) return;
        container.innerHTML = '';
        if (!invoiceDrafts.length) {
            const empty = document.createElement('div');
            empty.className = 'text-muted small';
            empty.textContent = 'هنوز پیش‌نویسی ذخیره نشده است. برای شروع، «صدور فاکتور جدید» را بزنید.';
            container.appendChild(empty);
            return;
        }
        const list = document.createElement('div');
        list.className = 'list-group';
        invoiceDrafts.forEach(function(draft) {
            const row = document.createElement('div');
            row.className = 'list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2';
            const info = document.createElement('div');
            info.className = 'me-auto';
            const heading = document.createElement('div');
            heading.className = 'fw-bold';
            heading.textContent = draft.customer_name || 'پیش‌نویس بدون نام مشتری';
            const detail = document.createElement('small');
            detail.className = 'text-muted d-block';
            const items = Array.isArray(draft.items) ? draft.items : [];
            const total = items.reduce(function(sum, item) {
                return sum + (Number(item.total) || (Number(item.quantity) || 0) * (Number(item.price) || 0));
            }, 0);
            const dateText = draft.updated_at ? new Date(draft.updated_at).toLocaleString('fa-IR') : '';
            detail.textContent = items.length + ' قلم · ' + new Intl.NumberFormat('fa-IR').format(total) + ' تومان · آخرین ذخیره: ' + dateText;
            info.appendChild(heading);
            info.appendChild(detail);
            const actions = document.createElement('div');
            actions.className = 'd-flex gap-2';
            const open = document.createElement('button');
            open.type = 'button';
            open.className = 'btn btn-sm btn-outline-primary';
            open.textContent = 'باز کردن';
            open.setAttribute('data-draft-open', draft.id);
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'btn btn-sm btn-outline-danger';
            remove.textContent = 'حذف';
            remove.setAttribute('data-draft-delete', draft.id);
            actions.appendChild(open);
            actions.appendChild(remove);
            row.appendChild(info);
            row.appendChild(actions);
            list.appendChild(row);
        });
        container.appendChild(list);
    }


    // --- Helper Functions ---
    function formatPrice(price) {
        return new Intl.NumberFormat('fa-IR').format(price);
    }

    // --- API Calls ---

    async function loadWarehouses() {
        try {
            const data = await api_get_js('/warehouses.php');
            warehouses = data;
            const select = document.getElementById('warehouseSelect');
            select.innerHTML = '';
            warehouses.forEach(w => {
                const opt = document.createElement('option');
                opt.value = w.id;
                opt.textContent = w.name + (w.is_linked_to_accounting ? '' : ' (مجازی)');
                select.appendChild(opt);
            });
        } catch (error) {
            console.error('Error loading warehouses:', error);
        }
    }

    async function loadInvoices(page = 1) {
        const tbody = document.getElementById('invoicesTableBody');
        tbody.innerHTML = '<tr><td colspan="6" class="text-center">در حال بارگذاری...</td></tr>';

        try {
            const response = await api_get_js(`/manual_invoices_list.php?page=${page}`);
            const { data, pagination } = response;

            tbody.innerHTML = '';
            if (data.length === 0) {
                tbody.innerHTML = '<tr><td colspan="6" class="text-center">هیچ فاکتوری یافت نشد.</td></tr>';
                return;
            }

            data.forEach(order => {
                const safeId = escapeHtml(order.id);
                let actionBtn = '';
                if (order.current_status === 'pending_approval') {
                    actionBtn = '<button type="button" class="btn btn-sm btn-success" data-approve-invoice="' + safeId + '">تأیید نهایی</button>';
                } else if (order.current_status === 'processing') {
                    actionBtn = '<span class="badge bg-info">در حسابداری</span>';
                    actionBtn += ' <button type="button" class="btn btn-sm btn-outline-warning ms-1" data-resend-invoice="' + safeId + '"><i class="bi bi-arrow-repeat"></i> ارسال مجدد</button>';
                } else {
                    actionBtn = '<span class="badge bg-secondary">تکمیل شده</span>';
                }

                let statusBadge = '';
                switch(order.current_status) {
                    case 'pending_approval': statusBadge = '<span class="badge bg-warning text-dark">منتظر تأیید</span>'; break;
                    case 'processing': statusBadge = '<span class="badge bg-info">ارسال به حسابداری</span>'; break;
                    case 'completed': statusBadge = '<span class="badge bg-success">تأیید شده</span>'; break;
                    default: statusBadge = '<span class="badge bg-secondary">' + escapeHtml(order.current_status) + '</span>';
                }

                const detailsBtn = '<button type="button" class="btn btn-sm btn-outline-primary" data-view-invoice="' + safeId + '"><i class="bi bi-eye"></i> جزئیات</button>';
                const tr = '<tr>' +
                    '<td>' + safeId + '</td>' +
                    '<td>' + escapeHtml(order.formatted_date) + '</td>' +
                    '<td>' + escapeHtml(order.items_count) + '</td>' +
                    '<td>' + formatPrice(Number(order.total_amount) || 0) + '</td>' +
                    '<td>' + statusBadge + '</td>' +
                    '<td><div class="d-flex flex-wrap gap-1">' + detailsBtn + actionBtn + '</div></td>' +
                    '</tr>';
                tbody.insertAdjacentHTML('beforeend', tr);
            });

            setupPagination(pagination);

        } catch (error) {
            console.error('Error loading invoices:', error);
            tbody.innerHTML = '<tr><td colspan="6" class="text-center text-danger">خطا در بارگذاری اطلاعات.</td></tr>';
        }
    }


    function escapeHtml(value) {
        const entities = {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#39;'
        };
        return String(value === null || value === undefined ? '' : value).replace(/[&<>"']/g, function(char) {
            return entities[char];
        });
    }

    async function openManualInvoiceDetails(orderId) {
        const modalElement = document.getElementById('manualInvoiceDetailsModal');
        const meta = document.getElementById('manualInvoiceDetailsMeta');
        const itemsBody = document.getElementById('manualInvoiceDetailsItems');
        const totalCell = document.getElementById('manualInvoiceDetailsTotal');

        document.getElementById('manualInvoiceDetailsTitle').textContent = 'جزئیات فاکتور ' + orderId;
        meta.innerHTML = '<div class="col-12 text-muted">در حال دریافت اطلاعات سفارش...</div>';
        itemsBody.innerHTML = '<tr><td colspan="7" class="text-center text-muted">در حال بارگذاری...</td></tr>';
        totalCell.textContent = '—';
        bootstrap.Modal.getOrCreateInstance(modalElement).show();

        try {
            const response = await api_get_js('/manual_invoice_details.php?order_id=' + encodeURIComponent(orderId));
            if (!response || response.success !== true || !response.data) {
                throw new Error((response && (response.error || response.message)) || 'اطلاعات فاکتور دریافت نشد.');
            }

            const order = response.data;
            const statusLabels = {
                pending_approval: 'منتظر تأیید',
                processing: 'ارسال به حسابداری',
                completed: 'تأیید شده',
                cancelled: 'لغو شده'
            };
            const statusText = statusLabels[order.current_status] || order.current_status || 'نامشخص';
            const customerName = order.snapp_buyer_name || order.customer_name || '—';
            const orderDate = order.formatted_date || order.order_date || '—';
            const refNumber = order.snapp_order_number || '—';
            const deliveryType = order.snapp_delivery_type || '—';

            meta.innerHTML =
                '<div class="col-6 col-md-3"><div class="small text-muted">شماره سفارش</div><strong>' + escapeHtml(order.id) + '</strong></div>' +
                '<div class="col-6 col-md-3"><div class="small text-muted">تاریخ</div><strong>' + escapeHtml(orderDate) + '</strong></div>' +
                '<div class="col-6 col-md-3"><div class="small text-muted">مشتری</div><strong>' + escapeHtml(customerName) + '</strong></div>' +
                '<div class="col-6 col-md-3"><div class="small text-muted">وضعیت</div><strong>' + escapeHtml(statusText) + '</strong></div>' +
                '<div class="col-6 col-md-3"><div class="small text-muted">شناسه مشتری</div><strong>' + escapeHtml(order.customer_id || '—') + '</strong></div>' +
                '<div class="col-6 col-md-3"><div class="small text-muted">شماره مرجع</div><strong>' + escapeHtml(refNumber) + '</strong></div>' +
                '<div class="col-6 col-md-3"><div class="small text-muted">روش/نوع ارسال</div><strong>' + escapeHtml(deliveryType) + '</strong></div>' +
                '<div class="col-6 col-md-3"><div class="small text-muted">تعداد اقلام</div><strong>' + formatPrice(Array.isArray(order.items) ? order.items.length : 0) + '</strong></div>';

            const items = Array.isArray(order.items) ? order.items : [];
            if (!items.length) {
                itemsBody.innerHTML = '<tr><td colspan="7" class="text-center text-muted">برای این سفارش قلم کالایی ثبت نشده است.</td></tr>';
            } else {
                itemsBody.innerHTML = '';
                items.forEach(function(item) {
                    const quantity = Number(item.quantity) || 0;
                    const unitPrice = Number(item.price_per_item) || 0;
                    const lineTotal = quantity * unitPrice;
                    const productName = item.product_name || item.full_name || item.sku || 'کالای نامشخص';
                    const row = '<tr>' +
                        '<td>' + escapeHtml(productName) + '</td>' +
                        '<td>' + escapeHtml(item.sku || '—') + '</td>' +
                        '<td>' + escapeHtml(item.color_name || '—') + '</td>' +
                        '<td>' + escapeHtml(item.size || '—') + '</td>' +
                        '<td>' + formatPrice(quantity) + '</td>' +
                        '<td>' + formatPrice(unitPrice) + '</td>' +
                        '<td>' + formatPrice(lineTotal) + '</td>' +
                        '</tr>';
                    itemsBody.insertAdjacentHTML('beforeend', row);
                });
            }

            totalCell.textContent = formatPrice(Number(order.total_amount) || 0);
        } catch (error) {
            console.error('Unable to load manual invoice details:', error);
            meta.innerHTML = '<div class="col-12 text-danger">دریافت جزئیات سفارش ناموفق بود: ' + escapeHtml(error.message || 'خطای نامشخص') + '</div>';
            itemsBody.innerHTML = '<tr><td colspan="7" class="text-center text-muted">امکان نمایش اقلام وجود ندارد.</td></tr>';
            totalCell.textContent = '—';
        }
    }

    async function performLiveSearch(query) {
        const select = document.getElementById('productSelect');
        // Show loading state in placeholder or a small indicator
        // select.classList.remove('d-none'); // Optional: show empty list while loading? better wait for results.

        try {
            const data = await api_get_js(`/variants.php?search=${query}&limit=20`);
            
            select.innerHTML = '';
            if (data.length === 0) {
                select.classList.add('d-none');
                return;
            }

            // Populate options
            data.forEach(p => {
                const opt = document.createElement('option');
                opt.value = JSON.stringify(p);
                // Create a readable label
                const stockInfo = p.inventory ? JSON.parse(p.inventory).reduce((acc, curr) => acc + parseInt(curr.quantity), 0) : '؟';
                opt.textContent = `${p.full_name} | موجودی: ${stockInfo}`;
                select.appendChild(opt);
            });
            
            // Show the dropdown list
            select.classList.remove('d-none');
            // Make it look like a dropdown list by setting size
            select.setAttribute('size', Math.min(data.length, 10)); 

        } catch (error) {
            console.error('Search error:', error);
        }
    }

    function selectProduct() {
        const select = document.getElementById('productSelect');
        if (select.value && select.value !== '{}') {
            try {
                selectedProduct = JSON.parse(select.value);
                
                // Update Inputs
                document.getElementById('itemPrice').value = selectedProduct.base_selling_price;
                document.getElementById('productSearch').value = selectedProduct.full_name; // Put selected name in search box
                
                // Auto select warehouse
                if (selectedProduct.default_accounting_warehouse_id) {
                    document.getElementById('warehouseSelect').value = selectedProduct.default_accounting_warehouse_id;
                }
                
                // Hide dropdown after selection
                select.classList.add('d-none');
                scheduleDraftSave();
                
            } catch(e) { console.error(e); }
        }
    }

    function addItemToCart() {
        if (window.isAddingItem) return; // Prevent double-click
        if (!selectedProduct) return alert('لطفا یک محصول انتخاب کنید');
        
        window.isAddingItem = true;
        const btn = document.getElementById('btnAddItem');
        btn.disabled = true;
        
        const qty = parseInt(document.getElementById('itemQty').value);
        const price = parseInt(document.getElementById('itemPrice').value);
        const warehouseId = parseInt(document.getElementById('warehouseSelect').value);
        const warehouseName = document.getElementById('warehouseSelect').options[document.getElementById('warehouseSelect').selectedIndex].text;

        if (qty <= 0) {
            alert('تعداد نامعتبر است');
            window.isAddingItem = false;
            btn.disabled = false;
            return;
        }

        cartItems.push({
            sku: selectedProduct.sku,
            name: selectedProduct.full_name,
            quantity: qty,
            price: price,
            warehouse_id: warehouseId,
            warehouse_name: warehouseName,
            total: qty * price
        });

        renderCart();
        scheduleDraftSave();
        
        // Reset inputs
        document.getElementById('productSearch').value = '';
        document.getElementById('productSelect').classList.add('d-none');
        selectedProduct = null;
        
        // Re-enable button after 300ms
        setTimeout(() => {
            window.isAddingItem = false;
            btn.disabled = false;
        }, 300);
    }

    function renderCart() {
        const tbody = document.getElementById('invoiceItemsBody');
        tbody.innerHTML = '';
        let total = 0;

        cartItems.forEach((item, index) => {
            total += item.total;
            tbody.innerHTML += `
                <tr>
                    <td>${item.name}<br><small class="text-muted">${item.sku}</small></td>
                    <td>${item.warehouse_name}</td>
                    <td>${item.quantity}</td>
                    <td>${formatPrice(item.price)}</td>
                    <td>${formatPrice(item.total)}</td>
                    <td><button type="button" class="btn btn-sm btn-danger" onclick="removeCartItem(${index})"><i class="bi bi-trash"></i></button></td>
                </tr>
            `;
        });

        document.getElementById('totalInvoiceAmount').textContent = formatPrice(total) + ' تومان';
    }

    window.removeCartItem = function(index) {
        cartItems.splice(index, 1);
        renderCart();
        scheduleDraftSave();
    };

    async function submitInvoice() {
        if (cartItems.length === 0) return alert('سبد خرید خالی است');

        const btn = document.getElementById('btnSubmitInvoice');
        btn.disabled = true;
        btn.textContent = 'در حال ثبت...';

        const payload = {
            customer_name: document.getElementById('customerName').value,
            description: document.getElementById('invoiceDescription').value,
                invoice_date: convertInvoiceDateForApi(document.getElementById('invoiceDate').value),
            items: cartItems.map(i => ({
                sku: i.sku,
                quantity: i.quantity,
                price: i.price,
                warehouse_id: i.warehouse_id
            }))
        };

        try {
            const data = await api_post_js('/create_invoice.php', payload);
            
            if (data.success) {
                let msg = 'فاکتور(ها) با موفقیت ثبت شد.\n';
                if (data.order_ids && Array.isArray(data.order_ids)) {
                    msg += 'شماره فاکتورها: ' + data.order_ids.join(' , ') + '\n';
                }
                msg += (data.details ? data.details.join('\n') : '');
                
                alert(msg);
                
                // Remove only the submitted draft after the API confirms success.
                removeCurrentInvoiceDraftAfterSubmit();

                // Close modal and refresh
                const modal = bootstrap.Modal.getInstance(document.getElementById('createInvoiceModal'));
                modal.hide();
                cartItems = [];
                renderCart();
                loadInvoices();
            } else {
                alert('خطا: ' + data.message);
            }
        } catch (error) {
            alert('خطا در ارتباط با سرور: ' + error.message);
        } finally {
            btn.disabled = false;
            btn.textContent = 'ثبت نهایی فاکتور';
        }
    }

    window.approveInvoice = async function(orderId) {
        if (!confirm('آیا از تایید این فاکتور و کسر موجودی مطمئن هستید؟')) return;

        try {
            const data = await api_post_js('/manual_invoice_approve.php', { order_id: orderId });
            if (data.success) {
                alert(data.message);
                loadInvoices(); // Refresh list
            } else {
                alert('خطا: ' + data.error);
            }
        } catch (error) {
            alert('خطا در تایید فاکتور: ' + error.message);
        }
    };

    window.resendInvoice = async function(orderId) {
        if (!confirm('آیا از ارسال مجدد این فاکتور به حسابداری مطمئن هستید؟ توجه: در صورت وجود فاکتور قبلی در حسابداری، باید ابتدا آن را حذف کنید تا فاکتور جدید ثبت شود وگرنه دو بار ثبت می‌شود.')) return;

        try {
            const data = await api_post_js('/manual_invoice_resend.php', { order_id: orderId });
            if (data.success) {
                alert(data.message);
                loadInvoices(); // Refresh list
            } else {
                alert('خطا: ' + data.error);
            }
        } catch (error) {
            alert('خطا در ارسال مجدد فاکتور: ' + error.message);
        }
    };

    function setupPagination(pagination) {
        const nav = document.getElementById('pagination');
        nav.innerHTML = '';
        if (pagination.pages <= 1) return;

        for (let i = 1; i <= pagination.pages; i++) {
            nav.innerHTML += `
                <li class="page-item ${i === pagination.page ? 'active' : ''}">
                    <a class="page-link" href="#" onclick="loadInvoices(${i}); return false;">${i}</a>
                </li>
            `;
        }
    }
</script>

<?php include 'includes/footer.php'; ?>
