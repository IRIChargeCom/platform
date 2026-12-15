<?php
$page_title = "انتقال کالا بین انبارها";
require_once 'includes/header.php';

$current_user_id = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
$current_username = $_SESSION['username'] ?? '';
$is_sandbox_mode = !empty($_SESSION['oms_sandbox_mode']);
?>
<link rel="stylesheet" href="assets/css/persian-datepicker.min.css">
<script src="assets/js/persian-date.min.js"></script>
<script src="assets/js/persian-datepicker.min.js"></script>
<script src="assets/js/oms_jalali.js"></script>

<style>
    .trf-header-card {
        background: linear-gradient(135deg, #0f172a 0%, #1e3a5f 100%);
        color: #f8fafc;
        border-radius: 16px;
        padding: 1.15rem 1.4rem;
        box-shadow: 0 10px 24px rgba(15, 23, 42, 0.16);
    }
    .pachin-fast-search-portal {
        position: fixed;
        z-index: 99999;
        background: #ffffff;
        color: #0f172a;
        border: 1px solid #cbd5e1;
        border-radius: 12px;
        box-shadow: 0 18px 40px rgba(15, 23, 42, 0.25);
        max-height: 360px;
        overflow-y: auto;
        display: none;
    }
    .pachin-fast-search-portal .fast-search-item {
        padding: 0.55rem 0.75rem;
        border-bottom: 1px solid #f1f5f9;
        cursor: pointer;
        display: flex;
        align-items: center;
        gap: 0.7rem;
    }
    .pachin-fast-search-portal .fast-search-item:hover {
        background: #eff6ff;
    }
    .pachin-fast-search-portal .fast-search-thumb {
        width: 44px;
        height: 44px;
        border-radius: 8px;
        object-fit: cover;
        border: 1px solid #e2e8f0;
        flex-shrink: 0;
        background: #f8fafc;
    }
</style>

<div class="trf-header-card mb-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <h4 class="mb-1 fw-bold" data-rbac-section="warehouse_transfers"><i class="bi bi-arrow-left-right text-info"></i> انتقال فیزیکی کالا بین انبارها (تغییر مکان بدون ثبت فروش)</h4>
            <div class="small text-white-50">جابه‌جایی اتمیک موجودی فیزیکی بین انبارهای تعریف‌شده بدون ثبت سند فروش، مرجوعی، برلیان یا بدهی پژواک — با به‌روزرسانی خودکار ATP</div>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <a href="online_ops_hub.php" class="btn btn-sm btn-outline-light fw-bold"><i class="bi bi-upc-scan"></i> مرکز عملیات</a>
            <a href="warehouses.php" class="btn btn-sm btn-warning fw-bold text-dark"><i class="bi bi-building-gear"></i> مدیریت انبارها</a>
        </div>
    </div>
</div>

<?php if ($is_sandbox_mode): ?>
<div class="alert border-2 border-warning shadow-sm mb-3 py-2 px-3 d-flex justify-content-between align-items-center flex-wrap gap-2" style="background:#fff7ed; color:#9a3412;">
    <div class="fw-bold small">
        <i class="bi bi-cone-striped text-warning fs-5 me-1"></i>
        حالت شبیهسازی فعال است (<code>dafeir_oms_sandbox</code>) — انتقال‌ها فقط روی انبارهای آزمایشی ثبت می‌شود.
    </div>
    <form method="POST" action="sandbox_toggle.php" class="d-inline">
        <input type="hidden" name="enable" value="0">
        <input type="hidden" name="redirect" value="warehouse_transfers.php">
        <button type="submit" class="btn btn-sm btn-dark fw-bold">خروج به سیستم واقعی</button>
    </form>
</div>
<?php endif; ?>

<div class="toast-container position-fixed bottom-0 start-0 p-3" style="z-index: 10900;" id="trfToastContainer"></div>

<div class="row g-3 mb-4">
    <!-- New Transfer Card -->
    <div class="col-lg-12">
        <div class="card shadow-sm border-primary">
            <div class="card-header bg-primary text-white fw-bold d-flex justify-content-between align-items-center">
                <span><i class="bi bi-box-arrow-in-left"></i> ثبت سند انتقال بین انبارها</span>
                <span class="small opacity-75">ثبت اتمیک + کسر مبدا و افزایش مقصد + ردیابی تاریخچه</span>
            </div>
            <div class="card-body">
                <div class="row g-3 mb-3">
                    <div class="col-md-3">
                        <label class="form-label fw-bold small">انبار مبدا *</label>
                        <select class="form-select fw-bold" id="trfSourceLoc"></select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label fw-bold small">انبار مقصد *</label>
                        <select class="form-select fw-bold" id="trfDestLoc"></select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold small">جستجوی سریع کالا (مدل، رنگ، سایز، SKU) یا اسکن بارکد با Enter</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-upc-scan"></i></span>
                            <input type="text" class="form-control fw-bold" id="trfItemSearchInput" autocomplete="off" placeholder="نام مدل، کد SKU یا بارکد جعبه کفش را تایپ/اسکن کنید...">
                        </div>
                    </div>
                </div>

                <!-- Basket Table -->
                <div class="table-responsive border rounded mb-3">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>تصویر / کالا</th>
                                <th>SKU / سایز</th>
                                <th>موجودی در مبدا / انبارها</th>
                                <th style="width:120px;">تعداد انتقال</th>
                                <th>یادداشت ردیف</th>
                                <th style="width:65px;">حذف</th>
                            </tr>
                        </thead>
                        <tbody id="trfBasketBody">
                            <tr><td colspan="6" class="text-center text-muted py-4">هنوز کالایی به سبد انتقال اضافه نشده است. از کادر بالا جستجو یا بارکد اسکن کنید.</td></tr>
                        </tbody>
                    </table>
                </div>

                <div class="row g-3 align-items-end">
                    <div class="col-md-8">
                        <label class="form-label fw-bold small">توضیحات انتقال (اختیاری)</label>
                        <input type="text" class="form-control" id="trfNote" placeholder="مثلاً: تکمیل موجودی انبار ویانزا از انبار ۲ پژواک جهت فروش آخر هفته...">
                    </div>
                    <div class="col-md-4 text-end">
                        <button type="button" class="btn btn-success btn-lg w-100 fw-bold" id="btnSubmitTransfer">
                            <i class="bi bi-check2-circle"></i> تایید و اجرای انتقال بین انبارها
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Transfer History Card -->
    <div class="col-lg-12">
        <div class="card shadow-sm">
            <div class="card-header bg-dark text-white d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span class="fw-bold"><i class="bi bi-clock-history text-warning"></i> تاریخچه اسناد انتقال بین انبارها</span>
                <button type="button" class="btn btn-sm btn-outline-light" id="btnRefreshHistory"><i class="bi bi-arrow-clockwise"></i> بروزرسانی</button>
            </div>
            <div class="card-body">
                <div class="row g-2 mb-3 align-items-end">
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-bold">از تاریخ (شمسی)</label>
                        <input type="text" class="form-control form-control-sm" id="histDateFromShamsi" autocomplete="off" placeholder="۱۴۰۵/۰۱/۰۱">
                        <input type="hidden" id="histDateFromGreg">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-bold">تا تاریخ (شمسی)</label>
                        <input type="text" class="form-control form-control-sm" id="histDateToShamsi" autocomplete="off" placeholder="۱۴۰۵/۱۲/۲۹">
                        <input type="hidden" id="histDateToGreg">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-bold">فیلتر مبدا</label>
                        <select class="form-select form-select-sm" id="histFromFilter"><option value="">همه</option></select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-bold">فیلتر مقصد</label>
                        <select class="form-select form-select-sm" id="histToFilter"><option value="">همه</option></select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold">جستجو (سند / SKU)</label>
                        <input type="text" class="form-control form-control-sm" id="histSearchQ" placeholder="TRF- یا SKU">
                    </div>
                    <div class="col-md-2 d-flex gap-1">
                        <button type="button" class="btn btn-sm btn-primary flex-grow-1 fw-bold" id="btnFilterHistory">اعمال فیلتر</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="btnClearHistoryFilter" title="پاک کردن فیلتر"><i class="bi bi-x-lg"></i></button>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-sm table-striped table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>شماره سند</th>
                                <th>تاریخ و ساعت (شمسی)</th>
                                <th>مسیر انتقال</th>
                                <th>اقلام و موجودی قبل ← بعد</th>
                                <th>اپراتور</th>
                                <th>توضیحات</th>
                            </tr>
                        </thead>
                        <tbody id="trfHistoryBody">
                            <tr><td colspan="6" class="text-center text-muted py-4">در حال بارگذاری...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Confirm Transfer Modal -->
<div class="modal fade" id="trfConfirmModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title fw-bold">تایید نهایی انتقال بین انبارها</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="trfConfirmBody"></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                <button type="button" class="btn btn-success fw-bold" id="trfConfirmExecuteBtn">اجرای قطعی انتقال</button>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    const apiBase = <?php echo json_encode(API_BASE_URL); ?>;
    const apiKey = <?php echo json_encode(UI_API_KEY); ?>;
    const currentUserId = <?php echo $current_user_id > 0 ? $current_user_id : 'null'; ?>;
    const currentUsername = <?php echo json_encode($current_username); ?>;
    const sandboxMode = <?php echo $is_sandbox_mode ? 'true' : 'false'; ?>;

    let warehouses = [];
    let basket = [];
    let pendingTransferPayload = null;

    function esc(v) {
        return String(v ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    function fmtNum(v) {
        return Number(v || 0).toLocaleString('fa-IR');
    }

    function showToast(msg, type = 'success') {
        const container = document.getElementById('trfToastContainer');
        const bg = type === 'danger' ? 'text-bg-danger' : (type === 'warning' ? 'text-bg-warning' : 'text-bg-success');
        const el = document.createElement('div');
        el.className = `toast align-items-center ${bg} border-0`;
        el.innerHTML = `<div class="d-flex"><div class="toast-body fw-bold">${esc(msg)}</div><button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button></div>`;
        container.appendChild(el);
        const t = new bootstrap.Toast(el, { delay: 4500 });
        t.show();
        el.addEventListener('hidden.bs.toast', () => el.remove());
    }

    async function apiCall(path, method = 'GET', body = null) {
        const headers = { 'X-API-KEY': apiKey };
        if (sandboxMode) headers['X-OMS-SANDBOX'] = '1';
        if (currentUserId) headers['X-USER-ID'] = String(currentUserId);
        if (currentUsername) headers['X-USERNAME'] = currentUsername;
        const opts = { method, headers };
        if (body !== null) {
            headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(body);
        }
        const res = await fetch(`${apiBase}/oms/${path}`, opts);
        const data = await res.json();
        if (!res.ok || data.success === false) {
            throw new Error(data.message || `HTTP ${res.status}`);
        }
        return data;
    }

    function renderWarehouseSelectors() {
        const srcEl = document.getElementById('trfSourceLoc');
        const dstEl = document.getElementById('trfDestLoc');
        const fEl = document.getElementById('histFromFilter');
        const tEl = document.getElementById('histToFilter');

        const optsHtml = warehouses.map(w => {
            const orbitNote = Number(w.is_out_of_orbit) === 1 ? ' [خارج از مدار]' : '';
            return `<option value="${w.id}">${esc((w.name || w.code) + ' (' + w.code + ')' + orbitNote)}</option>`;
        }).join('');

        srcEl.innerHTML = optsHtml;
        dstEl.innerHTML = optsHtml;
        if (warehouses.length > 1) {
            srcEl.selectedIndex = 0;
            dstEl.selectedIndex = 1;
        }
        fEl.innerHTML = `<option value="">همه مبداها</option>` + optsHtml;
        tEl.innerHTML = `<option value="">همه مقصدها</option>` + optsHtml;
    }

    function getStockAt(item, locId) {
        const ws = (item.warehouse_stocks || []).find(s => Number(s.location_id) === Number(locId));
        return ws ? Number(ws.on_hand || 0) : 0;
    }

    function renderBasket() {
        const tbody = document.getElementById('trfBasketBody');
        const srcId = Number(document.getElementById('trfSourceLoc').value || 0);
        if (!basket.length) {
            tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">هنوز کالایی به سبد انتقال اضافه نشده است. از کادر بالا جستجو یا بارکد اسکن کنید.</td></tr>';
            return;
        }
        tbody.innerHTML = basket.map((item, idx) => {
            const srcQty = getStockAt(item, srcId);
            const badges = (item.warehouse_stocks || []).map(ws => {
                const isSrc = Number(ws.location_id) === srcId;
                return `<span class="badge ${isSrc ? 'bg-primary' : 'bg-light text-dark border'} me-1">${esc(ws.code)}: ${fmtNum(ws.on_hand)}</span>`;
            }).join('');
            const warn = item.qty > srcQty ? `<div class="small text-danger fw-bold mt-1">موجودی مبدا کافی نیست (موجود: ${fmtNum(srcQty)})</div>` : '';
            return `
                <tr>
                    <td>
                        <div class="d-flex align-items-center gap-2">
                            ${item.image_url ? `<img src="${esc(item.image_url)}" class="rounded border" style="width:40px;height:40px;object-fit:cover;">` : ''}
                            <div>
                                <div class="fw-bold small">${esc(item.full_name || item.model_name || item.sku)}</div>
                                <div class="small text-muted">${esc(item.color_name || '')} ${item.size ? 'سایز ' + esc(item.size) : ''}</div>
                            </div>
                        </div>
                    </td>
                    <td><code>${esc(item.sku)}</code></td>
                    <td>${badges}${warn}</td>
                    <td>
                        <input type="number" class="form-control form-control-sm text-center fw-bold trf-qty-inp" data-idx="${idx}" min="1" value="${item.qty}">
                    </td>
                    <td>
                        <input type="text" class="form-control form-control-sm trf-note-inp" data-idx="${idx}" value="${esc(item.item_note || '')}" placeholder="یادداشت...">
                    </td>
                    <td class="text-center">
                        <button type="button" class="btn btn-sm btn-outline-danger trf-del-btn" data-idx="${idx}"><i class="bi bi-trash"></i></button>
                    </td>
                </tr>
            `;
        }).join('');
    }

    function addOrIncrementItem(row) {
        const existing = basket.find(b => b.sku === row.sku);
        if (existing) {
            existing.qty += 1;
            existing.warehouse_stocks = row.warehouse_stocks || existing.warehouse_stocks;
        } else {
            basket.push({
                sku: row.sku,
                full_name: row.full_name,
                model_name: row.model_name,
                color_name: row.color_name,
                size: row.size,
                image_url: row.image_url,
                warehouse_stocks: row.warehouse_stocks || [],
                qty: 1,
                item_note: ''
            });
        }
        renderBasket();
    }

    // Body Portal Fast Search
    function attachPortalFastSearch(inputEl, onPick) {
        const portal = document.createElement('div');
        portal.className = 'pachin-fast-search-portal';
        document.body.appendChild(portal);

        let debounceTimer = null;
        let lastResults = [];

        function positionPortal() {
            if (portal.style.display === 'none') return;
            const rect = inputEl.getBoundingClientRect();
            portal.style.left = `${rect.left}px`;
            portal.style.top = `${rect.bottom + 4}px`;
            portal.style.width = `${Math.max(rect.width, 380)}px`;
        }

        function hidePortal() {
            portal.style.display = 'none';
        }

        function renderResults(items) {
            lastResults = items;
            if (!items.length) {
                portal.innerHTML = '<div class="p-3 text-center text-muted small">کالایی یافت نشد.</div>';
            } else {
                const srcId = Number(document.getElementById('trfSourceLoc').value || 0);
                portal.innerHTML = items.map((it, idx) => {
                    const badges = (it.warehouse_stocks || []).map(ws => {
                        const cls = Number(ws.location_id) === srcId ? 'bg-primary' : 'bg-secondary-subtle text-dark';
                        return `<span class="badge ${cls} me-1">${esc(ws.code)}: ${fmtNum(ws.on_hand)}</span>`;
                    }).join('');
                    return `
                        <div class="fast-search-item" data-idx="${idx}">
                            ${it.image_url ? `<img src="${esc(it.image_url)}" class="fast-search-thumb">` : '<div class="fast-search-thumb d-flex align-items-center justify-content-center text-muted"><i class="bi bi-image"></i></div>'}
                            <div class="flex-grow-1">
                                <div class="fw-bold small">${esc(it.full_name || it.model_name || it.sku)}</div>
                                <div class="small text-muted"><code>${esc(it.sku)}</code> | سایز ${esc(it.size || '-')}</div>
                                <div class="mt-1">${badges}</div>
                            </div>
                        </div>
                    `;
                }).join('');
            }
            portal.style.display = 'block';
            positionPortal();
        }

        async function runQuery(q) {
            const res = await apiCall(`sku-search?q=${encodeURIComponent(q)}&limit=15`);
            const rows = res.data?.items || res.items || [];
            return rows;
        }

        inputEl.addEventListener('input', () => {
            clearTimeout(debounceTimer);
            const q = inputEl.value.trim();
            if (q.length < 2) {
                hidePortal();
                return;
            }
            debounceTimer = setTimeout(async () => {
                try {
                    const rows = await runQuery(q);
                    renderResults(rows);
                } catch (e) { /* ignore */ }
            }, 180);
        });

        inputEl.addEventListener('keydown', async (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const q = inputEl.value.trim();
                if (!q) return;
                try {
                    const rows = await runQuery(q);
                    if (rows.length === 1) {
                        onPick(rows[0]);
                        inputEl.value = '';
                        hidePortal();
                    } else if (rows.length > 0) {
                        const exact = rows.find(r => (r.barcode && r.barcode === q) || r.sku === q);
                        if (exact) {
                            onPick(exact);
                            inputEl.value = '';
                            hidePortal();
                        } else {
                            renderResults(rows);
                        }
                    } else {
                        showToast('کالایی با این کد/نام یافت نشد.', 'warning');
                    }
                } catch (err) {
                    showToast(err.message, 'danger');
                }
            }
        });

        portal.addEventListener('mousedown', (e) => {
            const rowEl = e.target.closest('.fast-search-item');
            if (!rowEl) return;
            e.preventDefault();
            const item = lastResults[Number(rowEl.dataset.idx)];
            if (item) {
                onPick(item);
                inputEl.value = '';
                hidePortal();
            }
        });

        window.addEventListener('scroll', positionPortal, true);
        window.addEventListener('resize', positionPortal);
        document.addEventListener('click', (e) => {
            if (e.target !== inputEl && !portal.contains(e.target)) {
                hidePortal();
            }
        });
    }

    document.getElementById('trfSourceLoc').addEventListener('change', renderBasket);

    document.getElementById('trfBasketBody').addEventListener('input', (e) => {
        const qEl = e.target.closest('.trf-qty-inp');
        if (qEl) {
            const idx = Number(qEl.dataset.idx);
            basket[idx].qty = Math.max(1, Number(qEl.value || 1));
            return;
        }
        const nEl = e.target.closest('.trf-note-inp');
        if (nEl) {
            const idx = Number(nEl.dataset.idx);
            basket[idx].item_note = nEl.value;
        }
    });

    document.getElementById('trfBasketBody').addEventListener('click', (e) => {
        const del = e.target.closest('.trf-del-btn');
        if (del) {
            basket.splice(Number(del.dataset.idx), 1);
            renderBasket();
        }
    });

    document.getElementById('btnSubmitTransfer').addEventListener('click', () => {
        const srcId = Number(document.getElementById('trfSourceLoc').value || 0);
        const dstId = Number(document.getElementById('trfDestLoc').value || 0);
        if (!srcId || !dstId || srcId === dstId) {
            showToast('انبار مبدا و مقصد نمی‌توانند یکسان باشند.', 'danger');
            return;
        }
        if (!basket.length) {
            showToast('حداقل یک کالا به سبد انتقال اضافه کنید.', 'warning');
            return;
        }
        const srcWh = warehouses.find(w => Number(w.id) === srcId);
        const dstWh = warehouses.find(w => Number(w.id) === dstId);
        const totalQty = basket.reduce((acc, it) => acc + Number(it.qty || 0), 0);

        pendingTransferPayload = {
            from_location_id: srcId,
            to_location_id: dstId,
            note: document.getElementById('trfNote').value.trim(),
            items: basket.map(b => ({ sku: b.sku, qty: Number(b.qty), item_note: b.item_note }))
        };

        document.getElementById('trfConfirmBody').innerHTML = `
            <p class="mb-2">انتقال <strong>${fmtNum(totalQty)} جفت</strong> کالا (${fmtNum(basket.length)} قلم):</p>
            <div class="alert alert-light border small mb-2">
                از مبدا: <strong>${esc(srcWh?.name || srcWh?.code)}</strong> ← به مقصد: <strong>${esc(dstWh?.name || dstWh?.code)}</strong>
            </div>
            <div class="small text-muted">این انتقال فقط جابه‌جایی فیزیکی بین انبارها است و هیچ سند فروش، برلیان یا بدهی امانی ثبت نمی‌کند.</div>
        `;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('trfConfirmModal')).show();
    });

    document.getElementById('trfConfirmExecuteBtn').addEventListener('click', async () => {
        if (!pendingTransferPayload) return;
        const btn = document.getElementById('trfConfirmExecuteBtn');
        btn.disabled = true;
        try {
            const res = await apiCall('transfers', 'POST', pendingTransferPayload);
            const doc = res.data?.transfer || res.transfer || {};
            bootstrap.Modal.getOrCreateInstance(document.getElementById('trfConfirmModal')).hide();
            showToast(`سند انتقال ${doc.transfer_number || ''} با موفقیت اجرا شد.`);
            basket = [];
            document.getElementById('trfNote').value = '';
            pendingTransferPayload = null;
            renderBasket();
            await loadHistory();
        } catch (err) {
            showToast(err.message, 'danger');
        } finally {
            btn.disabled = false;
        }
    });

    async function loadHistory() {
        const qs = new URLSearchParams();
        const df = document.getElementById('histDateFromGreg').value;
        const dt = document.getElementById('histDateToGreg').value;
        const ff = document.getElementById('histFromFilter').value;
        const tf = document.getElementById('histToFilter').value;
        const q = document.getElementById('histSearchQ').value.trim();
        if (df) qs.set('date_from', df);
        if (dt) qs.set('date_to', dt);
        if (ff) qs.set('from_location_id', ff);
        if (tf) qs.set('to_location_id', tf);
        if (q) qs.set('q', q);

        const res = await apiCall(`transfers?${qs.toString()}`);
        const list = res.data?.transfers || res.transfers || [];
        const tbody = document.getElementById('trfHistoryBody');
        if (!list.length) {
            tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">سند انتقالی با فیلترهای انتخاب‌شده یافت نشد.</td></tr>';
            return;
        }
        tbody.innerHTML = list.map(tr => {
            const itemsHtml = (tr.items || []).map(it => `
                <div class="small mb-1">
                    <strong>${esc(it.product_name || it.sku)}</strong>
                    <span class="badge bg-info text-dark">${fmtNum(it.qty)} عدد</span>
                    <span class="text-muted">(مبدا ${fmtNum(it.from_on_hand_before)}←${fmtNum(it.from_on_hand_after)} | مقصد ${fmtNum(it.to_on_hand_before)}←${fmtNum(it.to_on_hand_after)})</span>
                </div>
            `).join('');
            return `
                <tr>
                    <td><code>${esc(tr.transfer_number)}</code></td>
                    <td class="small">${esc(window.OmsJalali ? OmsJalali.formatDateTime(tr.created_at) : tr.created_at)}</td>
                    <td class="small">
                        <span class="badge bg-secondary">${esc(tr.from_location_name || tr.from_location_code)}</span>
                        <i class="bi bi-arrow-left mx-1"></i>
                        <span class="badge bg-primary">${esc(tr.to_location_name || tr.to_location_code)}</span>
                    </td>
                    <td>${itemsHtml}</td>
                    <td class="small">${esc(tr.actor_username || '-')}</td>
                    <td class="small text-muted">${esc(tr.note || '—')}</td>
                </tr>
            `;
        }).join('');
    }

    document.getElementById('btnFilterHistory').addEventListener('click', loadHistory);
    document.getElementById('btnRefreshHistory').addEventListener('click', loadHistory);
    document.getElementById('btnClearHistoryFilter').addEventListener('click', () => {
        if (window.OmsJalali) {
            OmsJalali.setPickerValue('#histDateFromShamsi', '#histDateFromGreg', '');
            OmsJalali.setPickerValue('#histDateToShamsi', '#histDateToGreg', '');
        }
        document.getElementById('histFromFilter').value = '';
        document.getElementById('histToFilter').value = '';
        document.getElementById('histSearchQ').value = '';
        loadHistory();
    });

    if (window.OmsJalali) {
        OmsJalali.attachShamsiPicker('#histDateFromShamsi', '#histDateFromGreg');
        OmsJalali.attachShamsiPicker('#histDateToShamsi', '#histDateToGreg');
    }

    attachPortalFastSearch(document.getElementById('trfItemSearchInput'), addOrIncrementItem);

    (async () => {
        try {
            const whRes = await apiCall('warehouses?include_out_of_orbit=1');
            warehouses = whRes.data?.warehouses || whRes.warehouses || [];
            renderWarehouseSelectors();
            await loadHistory();
        } catch (err) {
            showToast(err.message, 'danger');
        }
    })();
})();
</script>

<?php require_once 'includes/footer.php'; ?>
