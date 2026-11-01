<?php include 'includes/header.php'; ?>
<link rel="stylesheet" href="assets/css/pack_wizard.css">

<style>
    /* Scanner Section */
    .scanner-card {
        background: linear-gradient(135deg, #1a1a2e 0%, #16213e 50%, #0f3460 100%);
        color: #fff;
        border-radius: 24px;
        padding: 30px;
        position: relative;
        overflow: hidden;
    }
    .scanner-card::before {
        content: '';
        position: absolute;
        top: -50%;
        right: -50%;
        width: 200%;
        height: 200%;
        background: radial-gradient(circle, rgba(102,126,234,0.1) 0%, transparent 60%);
        animation: pulse-bg 4s ease-in-out infinite;
    }
    @keyframes pulse-bg {
        0%, 100% { transform: scale(1); opacity: 0.5; }
        50% { transform: scale(1.1); opacity: 1; }
    }
    
    .scan-input-wrapper {
        position: relative;
        z-index: 2;
    }
    .scan-input {
        background: rgba(255,255,255,0.1);
        border: 2px solid rgba(255,255,255,0.2);
        border-radius: 16px;
        color: #fff;
        font-size: 1.2rem;
        padding: 15px 20px 15px 50px;
        width: 100%;
        transition: all 0.3s;
    }
    .scan-input::placeholder { color: rgba(255,255,255,0.4); }
    .scan-input:focus {
        outline: none;
        border-color: #667eea;
        background: rgba(255,255,255,0.15);
        box-shadow: 0 0 30px rgba(102,126,234,0.3);
    }
    .scan-icon {
        position: absolute;
        right: 18px;
        top: 50%;
        transform: translateY(-50%);
        font-size: 1.4rem;
        color: rgba(255,255,255,0.5);
        z-index: 3;
    }

    /* Scan Result */
    .scan-result {
        display: none;
        z-index: 2;
        position: relative;
    }
    .scan-result.active { display: block; animation: slideUp 0.4s ease-out; }
    @keyframes slideUp {
        from { opacity: 0; transform: translateY(20px); }
        to { opacity: 1; transform: translateY(0); }
    }

    /* Stat Cards */
    .stat-card {
        border-radius: 20px;
        padding: 20px;
        text-align: center;
        position: relative;
        overflow: hidden;
    }
    .stat-card .stat-value {
        font-size: 2rem;
        font-weight: 800;
        margin-bottom: 5px;
    }
    .stat-card .stat-label {
        font-size: 0.85rem;
        opacity: 0.7;
    }
    .stat-card.stat-active {
        background: linear-gradient(135deg, #11998e, #38ef7d);
        color: #fff;
    }
    .stat-card.stat-sold {
        background: linear-gradient(135deg, #667eea, #764ba2);
        color: #fff;
    }
    .stat-card.stat-total {
        background: linear-gradient(135deg, #f093fb, #f5576c);
        color: #fff;
    }
    .stat-card.stat-units {
        background: linear-gradient(135deg, #4facfe, #00f2fe);
        color: #fff;
    }

    /* Pack Items Table */
    .pack-item-badge {
        display: inline-block;
        padding: 4px 10px;
        border-radius: 8px;
        font-size: 0.8rem;
        font-weight: 600;
        margin: 2px;
    }
    .badge-size { background: rgba(102,126,234,0.1); color: #667eea; }
    .badge-color { background: rgba(17,153,142,0.1); color: #11998e; }
    
    /* Status Badges */
    .status-active { background: linear-gradient(135deg,#11998e,#38ef7d); color:#fff; padding:5px 12px; border-radius:20px; font-size:0.8rem; }
    .status-sold { background: linear-gradient(135deg,#667eea,#764ba2); color:#fff; padding:5px 12px; border-radius:20px; font-size:0.8rem; }
    .status-reserved { background: linear-gradient(135deg,#f093fb,#f5576c); color:#fff; padding:5px 12px; border-radius:20px; font-size:0.8rem; }
    .status-waste { background: #6c757d; color:#fff; padding:5px 12px; border-radius:20px; font-size:0.8rem; }

    /* Pack List */
    .pack-row {
        background: #fff;
        border-radius: 16px;
        padding: 15px 20px;
        margin-bottom: 12px;
        box-shadow: 0 2px 10px rgba(0,0,0,0.04);
        transition: all 0.2s;
        cursor: pointer;
    }
    .pack-row:hover {
        transform: translateX(-5px);
        box-shadow: 0 5px 20px rgba(0,0,0,0.08);
    }

    /* Loading */
    .loading-pulse {
        display: inline-block;
        width: 12px;
        height: 12px;
        border-radius: 50%;
        background: #667eea;
        animation: pulse 1s infinite;
    }
    @keyframes pulse {
        0%, 100% { transform: scale(0.8); opacity: 0.5; }
        50% { transform: scale(1.2); opacity: 1; }
    }
</style>

<!-- Page Header -->
<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h4 class="mb-1"><i class="bi bi-box-seam-fill text-primary"></i> پنل انبار</h4>
        <small class="text-muted">مدیریت بسته‌های عمده (LPN)</small>
    </div>
    <button class="btn btn-primary px-4" onclick="PackWizard.open()">
        <i class="bi bi-plus-lg me-1"></i> ثبت بسته جدید
    </button>
</div>

<!-- Scanner Section -->
<div class="scanner-card mb-4">
    <div class="row align-items-center">
        <div class="col-lg-8">
            <h5 class="mb-3"><i class="bi bi-upc-scan me-2"></i> اسکن بارکد / LPN</h5>
            <div class="scan-input-wrapper">
                <i class="bi bi-search scan-icon"></i>
                <input type="text" 
                       id="scanInput" 
                       class="scan-input" 
                       placeholder="بارکد را اسکن کنید یا شناسه LPN را وارد کنید..." 
                       autofocus
                       autocomplete="off">
            </div>
            <small class="d-block mt-2 text-white-50"><i class="bi bi-info-circle me-1"></i> بارکدخوان را به سمت بسته بگیرید یا شناسه LPN را تایپ کنید</small>
        </div>
        <div class="col-lg-4 text-center mt-3 mt-lg-0">
            <div id="scanStatus" class="text-white-50">
                <i class="bi bi-upc-scan" style="font-size: 3rem; opacity: 0.3;"></i>
                <p class="mt-2 mb-0">آماده اسکن...</p>
            </div>
        </div>
    </div>

    <!-- Scan Result -->
    <div id="scanResult" class="scan-result mt-4">
        <div class="card bg-white text-dark rounded-4 border-0">
            <div class="card-body p-4" id="scanResultContent">
                <!-- Filled by JS -->
            </div>
        </div>
    </div>
</div>

<!-- Stats Row -->
<div class="row g-3 mb-4" id="statsRow">
    <div class="col-6 col-lg-3">
        <div class="stat-card stat-active">
            <div class="stat-value" id="statActive">-</div>
            <div class="stat-label">بسته فعال</div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="stat-card stat-sold">
            <div class="stat-value" id="statSold">-</div>
            <div class="stat-label">فروخته شده</div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="stat-card stat-total">
            <div class="stat-value" id="statTotal">-</div>
            <div class="stat-label">کل بسته‌ها</div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="stat-card stat-units">
            <div class="stat-value" id="statUnits">-</div>
            <div class="stat-label">واحد موجود</div>
        </div>
    </div>
</div>

<!-- Filters -->
<div class="card mb-4">
    <div class="card-body p-3">
        <div class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small text-muted">انبار</label>
                <select id="filterWarehouse" class="form-select">
                    <option value="">همه انبارها</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small text-muted">وضعیت</label>
                <select id="filterStatus" class="form-select">
                    <option value="">همه</option>
                    <option value="active">فعال</option>
                    <option value="sold">فروخته شده</option>
                    <option value="split">شکسته شده (Split)</option>
                    <option value="reserved">رزرو</option>
                    <option value="waste">ضایعات</option>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label small text-muted">جستجو</label>
                <input type="text" id="filterSearch" class="form-control" placeholder="جستجوی بارکد، برند، مدل...">
            </div>
            <div class="col-md-2">
                <button class="btn btn-primary w-100" onclick="loadPacks()">
                    <i class="bi bi-search me-1"></i> فیلتر
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Pack List -->
<div id="packList">
    <div class="text-center py-5 text-muted">
        <div class="loading-pulse"></div>
        <p class="mt-3">در حال بارگذاری...</p>
    </div>
</div>

<!-- Pagination -->
<nav id="paginationNav" class="d-flex justify-content-center mt-3" style="display:none!important;">
</nav>

<!-- ═══ Pack Wizard (3-Step) ═══ -->
<div class="wizard-overlay" id="packWizardOverlay" onclick="if(event.target===this) PackWizard.close()">
    <div class="wizard-panel">
        <!-- Header -->
        <div class="wizard-header">
            <h5><i class="bi bi-plus-circle me-2"></i>ثبت بسته جدید</h5>
            <button class="wizard-close" onclick="PackWizard.close()"><i class="bi bi-x-lg"></i></button>
        </div>

        <!-- Step Bar -->
        <div class="wizard-steps">
            <div class="wz-step active" data-step="1">
                <span class="wz-step-num">۱</span>
                <span class="wz-step-label">محصول</span>
            </div>
            <div class="wz-step" data-step="2">
                <span class="wz-step-num">۲</span>
                <span class="wz-step-label">مالی</span>
            </div>
            <div class="wz-step" data-step="3">
                <span class="wz-step-num">۳</span>
                <span class="wz-step-label">محتوا</span>
            </div>
        </div>

        <!-- Body -->
        <div class="wizard-body">
            <!-- ═══ Step 1: Product ═══ -->
            <div class="wz-step-content active" id="wzStep1">
                <div class="wz-field">
                    <label><i class="bi bi-search me-1"></i> جستجوی محصول</label>
                    <div class="wz-search-box">
                        <input type="text" id="wzProductSearch" class="form-control"
                               placeholder="نام برند یا مدل را تایپ کنید..."
                               oninput="PackWizard.searchProducts(this.value)" autocomplete="off">
                        <i class="bi bi-search search-icon"></i>
                    </div>
                    <div class="wz-product-list" id="wzProductList"></div>
                </div>

                <!-- Selected Product Badge -->
                <div class="wz-product-selected" id="wzProductSelected" style="display:none">
                    <i class="bi bi-box-seam text-primary" style="font-size:1.5rem"></i>
                    <div class="product-info">
                        <div class="product-name">---</div>
                        <div class="product-meta">---</div>
                    </div>
                    <button class="btn-clear" onclick="PackWizard.clearProduct()"><i class="bi bi-x"></i></button>
                </div>

                <div class="wz-divider"></div>

                <!-- LPN -->
                <div class="wz-field">
                    <label><i class="bi bi-upc me-1"></i> شناسه LPN (بارکد)</label>
                    <div class="d-flex align-items-center gap-2">
                        <div class="wz-lpn-preview flex-grow-1">
                            <i class="bi bi-upc-scan"></i>
                            <span id="wzLpnValue">---</span>
                        </div>
                        <button class="btn btn-sm btn-outline-light" onclick="PackWizard.refreshLPN()" style="background:rgba(102,126,234,0.1);color:#667eea;border:none;border-radius:10px;padding:8px 14px">
                            <i class="bi bi-arrow-clockwise"></i>
                        </button>
                    </div>
                </div>
            </div>

            <!-- ═══ Step 2: Financial ═══ -->
            <div class="wz-step-content" id="wzStep2">
                <div class="wz-field">
                    <label><i class="bi bi-building me-1"></i> انبار *</label>
                    <select id="wzWarehouse" class="form-select"></select>
                </div>

                <div class="row g-3">
                    <div class="col-12">
                        <div class="wz-field mb-2">
                            <label><i class="bi bi-tag me-1"></i> پروفایل قیمت‌گذاری</label>
                            <select id="wzPricingProfile" class="form-select" onchange="PackWizard.handleCurrencyChange()">
                                <option value="">بدون پروفایل (قیمت دستی)</option>
                            </select>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="wz-field">
                            <label>قیمت تومان</label>
                            <input type="number" id="wzPriceToman" class="form-control" value="0">
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="wz-field">
                            <label>ارز (دستی)</label>
                            <select id="wzCurrency" class="form-control" onchange="PackWizard.handleCurrencyChange()">
                                <option value="">تومان / بدون ارز</option>
                                <option value="USD">دلار (USD)</option>
                                <option value="AED">درهم (AED)</option>
                            </select>
                            <small class="text-muted d-none" id="wzCurrencyAutoLabel" style="font-size:0.75rem"></small>
                        </div>
                    </div>
                </div>

                <div class="row g-3 mt-1" id="wzForeignPriceContainer" style="display:none;">
                    <div class="col-12">
                        <div class="wz-field">
                            <label>قیمت ارزی</label>
                            <div class="input-group">
                                <input type="number" id="wzForeignPrice" class="form-control" value="0" step="0.01" oninput="PackWizard.calcTomanPrice()">
                                <button class="btn btn-outline-secondary" type="button" onclick="PackWizard.syncToForeignPrice()" title="محاسبه معکوس ارز از روی تومان">
                                    <i class="bi bi-arrow-repeat"></i>
                                </button>
                            </div>
                            <small class="text-muted" style="font-size:0.75rem" id="wzExchangeRateLabel"></small>
                        </div>
                    </div>
                </div>

                <div class="wz-field mt-2">
                    <div class="form-check" style="padding:10px 0">
                        <input class="form-check-input" type="checkbox" id="wzRetailAllowed" style="width:22px;height:22px">
                        <label class="form-check-label ms-2" for="wzRetailAllowed" style="font-size:1rem;padding-top:2px">فروش تکی مجاز</label>
                    </div>
                </div>
            </div>

            <!-- ═══ Step 3: Content Matrix ═══ -->
            <div class="wz-step-content" id="wzStep3">
                <!-- Colors -->
                <div class="wz-field">
                    <label><i class="bi bi-palette me-1"></i> انتخاب رنگ‌ها</label>
                    <div class="wz-color-grid" id="wzColorGrid"></div>
                </div>

                <!-- Sizes -->
                <div class="wz-field">
                    <label><i class="bi bi-rulers me-1"></i> سایزها</label>
                    <input type="text" id="wzSizesInput" class="form-control wz-size-input"
                           placeholder="40-41-42-43-44" dir="ltr">
                    <div class="form-text">با <code>-</code> یا <code>و</code> یا <code>,</code> جدا کنید</div>
                </div>

                <!-- Build Matrix Button -->
                <div class="text-center mb-3">
                    <button class="btn btn-primary px-4" style="border-radius:14px;padding:10px 24px" onclick="PackWizard.buildMatrix()">
                        <i class="bi bi-grid-3x3 me-1"></i> ساخت ماتریس
                    </button>
                </div>

                <!-- Matrix -->
                <div class="wz-matrix-wrap" id="wzMatrixWrap" style="display:none">
                    <table class="wz-matrix" id="wzMatrixTable"></table>
                </div>

                <!-- Total Bar -->
                <div class="wz-total-bar">
                    <span><i class="bi bi-box-seam me-2"></i> مجموع اقلام</span>
                    <span class="total-value" id="wzTotalValue">0</span>
                </div>
            </div>
        </div>

        <!-- Footer -->
        <div class="wizard-footer">
            <button class="btn btn-wz-back" id="wzBtnBack" onclick="PackWizard.prevStep()" style="display:none">
                <i class="bi bi-arrow-right me-1"></i> قبلی
            </button>
            <button class="btn btn-wz-next" id="wzBtnNext" onclick="PackWizard.nextStep()">
                بعدی <i class="bi bi-arrow-left ms-1"></i>
            </button>
            <button class="btn btn-wz-submit" id="wzBtnSubmit" onclick="PackWizard.submit()" style="display:none">
                <i class="bi bi-check-lg me-1"></i> ثبت بسته
            </button>
        </div>
    </div>
</div>

<!-- Pack Detail Modal -->
<div class="modal fade" id="packDetailModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content rounded-4 border-0">
            <div class="modal-header border-0">
                <h5 class="modal-title"><i class="bi bi-box-seam me-2"></i>جزئیات بسته</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="packDetailContent">
                <!-- Filled by JS -->
            </div>
            <div class="modal-footer border-0" id="packDetailFooter">
            </div>
        </div>
    </div>
</div>

<script src="assets/js/bootstrap.bundle.min.js"></script>
<script>
const API_BASE = 'https://<?php echo $_SERVER['HTTP_HOST']; ?>/central_api/api';
const API_KEY = '<?php echo UI_API_KEY; ?>';

let currentPage = 1;

// ===== Init =====
document.addEventListener('DOMContentLoaded', () => {
    loadWarehouses();
    loadProducts();
    loadColors();
    
    // Auto-apply product_id filter from URL
    const urlParams = new URLSearchParams(window.location.search);
    const productIdParam = urlParams.get('product_id');
    if (productIdParam) {
        document.getElementById('filterSearch').value = ''; // Clear search
        // Will be applied as filter param in loadPacks
        window._autoFilterProductId = productIdParam;
    }
    
    loadPacks();
    loadStats(2); // Default warehouse

    // Scanner: auto-search on Enter
    document.getElementById('scanInput').addEventListener('keypress', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            scanBarcode(e.target.value.trim());
        }
    });

    // Filter on warehouse change
    document.getElementById('filterWarehouse').addEventListener('change', () => {
        const wid = document.getElementById('filterWarehouse').value;
        if (wid) loadStats(wid);
        loadPacks();
    });
});

// ===== API Helper =====
async function apiFetch(endpoint, options = {}) {
    const separator = endpoint.includes('?') ? '&' : '?';
    const url = `${API_BASE}/${endpoint}${separator}key=${encodeURIComponent(API_KEY)}`;
    
    const defaults = {
        headers: {
            'Content-Type': 'application/json',
            'X-API-KEY': API_KEY
        }
    };
    
    const response = await fetch(url, { ...defaults, ...options });
    return await response.json();
}

// ===== Load Warehouses =====
async function loadWarehouses() {
    try {
        const data = await apiFetch('warehouses.php');
        const options = data.data || data;
        const selects = ['filterWarehouse', 'newPackWarehouse'];
        selects.forEach(sid => {
            const sel = document.getElementById(sid);
            if (Array.isArray(options)) {
                options.forEach(w => {
                    const opt = document.createElement('option');
                    opt.value = w.id;
                    opt.textContent = w.name;
                    sel.appendChild(opt);
                });
            }
        });
    } catch(e) { console.error('Error loading warehouses:', e); }
}

// ===== Load Products =====
async function loadProducts() {
    try {
        const data = await apiFetch('products.php?limit=200');
        const products = data.data || data.records || [];
        const sel = document.getElementById('newPackProduct');
        products.forEach(p => {
            const opt = document.createElement('option');
            opt.value = p.id;
            opt.textContent = `${p.brand_name || ''} ${p.model_name || ''} (ID: ${p.id})`;
            sel.appendChild(opt);
        });
    } catch(e) { console.error('Error loading products:', e); }
}

// ===== Load Stats =====
async function loadStats(warehouseId) {
    try {
        const data = await apiFetch(`bulk_packs.php?stats=1&wid=${warehouseId}`);
        if (data.success) {
            const s = data.data;
            document.getElementById('statActive').textContent = s.active_packs || 0;
            document.getElementById('statSold').textContent = s.sold_packs || 0;
            document.getElementById('statTotal').textContent = s.total_packs || 0;
            document.getElementById('statUnits').textContent = s.total_active_units || 0;
        }
    } catch(e) { console.error('Error loading stats:', e); }
}

// ===== Load Packs =====
async function loadPacks(page = 1) {
    currentPage = page;
    const container = document.getElementById('packList');
    container.innerHTML = '<div class="text-center py-5 text-muted"><div class="loading-pulse"></div><p class="mt-3">در حال بارگذاری...</p></div>';

    let params = `bulk_packs.php?page=${page}&per_page=15`;
    const wid = document.getElementById('filterWarehouse').value;
    const status = document.getElementById('filterStatus').value;
    const search = document.getElementById('filterSearch').value;
    
    if (wid) params += `&warehouse_id=${wid}`;
    if (status) params += `&status=${status}`;
    if (search) params += `&search=${encodeURIComponent(search)}`;
    if (window._autoFilterProductId) params += `&product_id=${window._autoFilterProductId}`;

    try {
        const data = await apiFetch(params);
        if (!data.success) {
            container.innerHTML = `<div class="alert alert-danger">${data.message}</div>`;
            return;
        }
        
        const packs = data.data || [];
        if (packs.length === 0) {
            container.innerHTML = '<div class="text-center py-5 text-muted"><i class="bi bi-inbox" style="font-size:3rem"></i><p class="mt-2">هیچ بسته‌ای یافت نشد.</p></div>';
            return;
        }

        let html = '';
        packs.forEach(p => {
            const statusClass = `status-${p.status}`;
            html += `
                <div class="pack-row d-flex justify-content-between align-items-center" onclick="viewPack(${p.id})">
                    <div>
                        <div class="fw-bold mb-1">
                            <i class="bi bi-upc me-1 text-primary"></i> ${p.pack_uid}
                        </div>
                        <small class="text-muted">
                            ${p.brand_name || ''} ${p.model_name || ''} | 
                            <i class="bi bi-building me-1"></i>${p.warehouse_name || 'انبار ' + p.warehouse_id}
                        </small>
                    </div>
                    <div class="text-end">
                        <span class="${statusClass}">${getStatusLabel(p.status)}</span>
                        <div class="mt-1 small text-muted">
                            <strong>${p.current_quantity}</strong> / ${p.initial_quantity} واحد
                        </div>
                    </div>
                </div>
            `;
        });
        container.innerHTML = html;

        // Pagination
        if (data.pagination) {
            renderPagination(data.pagination);
        }

    } catch(e) {
        container.innerHTML = `<div class="alert alert-danger">خطا: ${e.message}</div>`;
    }
}

// ===== Scan Barcode =====
async function scanBarcode(uid) {
    if (!uid) return;
    
    const resultEl = document.getElementById('scanResult');
    const contentEl = document.getElementById('scanResultContent');
    const statusEl = document.getElementById('scanStatus');
    
    statusEl.innerHTML = '<div class="loading-pulse"></div><p class="mt-2 mb-0">در حال جستجو...</p>';
    
    try {
        const data = await apiFetch(`bulk_packs.php?scan=${encodeURIComponent(uid)}`);
        
        if (data.success) {
            const p = data.data;
            let itemsHtml = '';
            if (p.items && p.items.length > 0) {
                itemsHtml = '<div class="table-responsive mt-3"><table class="table table-sm"><thead><tr><th>SKU</th><th>سایز</th><th>رنگ</th><th>تعداد</th></tr></thead><tbody>';
                p.items.forEach(item => {
                    itemsHtml += `<tr><td>${item.sku}</td><td>${item.size || '-'}</td><td>${item.color || '-'}</td><td>${item.quantity}</td></tr>`;
                });
                itemsHtml += '</tbody></table></div>';
            }

            contentEl.innerHTML = `
                <div class="d-flex justify-content-between align-items-start mb-3">
                    <div>
                        <h5 class="mb-1"><i class="bi bi-check-circle-fill text-success me-2"></i>${p.pack_uid}</h5>
                        <p class="text-muted mb-0">${p.brand_name || ''} ${p.model_name || ''} | ${p.warehouse_name || ''}</p>
                    </div>
                    <span class="status-${p.status}">${getStatusLabel(p.status)}</span>
                </div>
                <div class="row g-3">
                    <div class="col-4 text-center">
                        <div class="bg-light rounded-3 p-3">
                            <div class="fw-bold fs-4 text-primary">${p.current_quantity}</div>
                            <small class="text-muted">موجود</small>
                        </div>
                    </div>
                    <div class="col-4 text-center">
                        <div class="bg-light rounded-3 p-3">
                            <div class="fw-bold fs-4">${p.initial_quantity}</div>
                            <small class="text-muted">اولیه</small>
                        </div>
                    </div>
                    <div class="col-4 text-center">
                        <div class="bg-light rounded-3 p-3">
                            <div class="fw-bold fs-4 text-success">${Number(p.calculated_toman_price || 0).toLocaleString('fa-IR')}</div>
                            <small class="text-muted">تومان</small>
                        </div>
                    </div>
                </div>
                ${itemsHtml}
                <div class="mt-3 d-flex gap-2">
                    ${p.status === 'active' ? `<button class="btn btn-success btn-sm" onclick="sellPack(${p.id}, ${p.version})"><i class="bi bi-cash-coin me-1"></i>فروش عمده</button>` : ''}
                    ${p.status === 'active' && p.is_retail_allowed == 1 ? `<button class="btn btn-warning btn-sm" onclick="decomposePack(${p.id})"><i class="bi bi-box-arrow-up me-1"></i>باز کردن بسته</button>` : ''}
                    <button class="btn btn-outline-danger btn-sm" onclick="deletePack(${p.id})"><i class="bi bi-trash me-1"></i>حذف</button>
                </div>
            `;
            resultEl.classList.add('active');
            statusEl.innerHTML = '<i class="bi bi-check-circle-fill text-success" style="font-size:3rem"></i><p class="mt-2 mb-0 text-success">پیدا شد!</p>';
        } else {
            contentEl.innerHTML = `<div class="text-center py-3"><i class="bi bi-x-circle text-danger fs-1"></i><p class="mt-2 text-danger mb-0">${data.message}</p></div>`;
            resultEl.classList.add('active');
            statusEl.innerHTML = '<i class="bi bi-x-circle text-danger" style="font-size:3rem"></i><p class="mt-2 mb-0 text-danger">یافت نشد</p>';
        }
    } catch(e) {
        statusEl.innerHTML = `<i class="bi bi-exclamation-triangle text-warning" style="font-size:3rem"></i><p class="mt-2 mb-0">${e.message}</p>`;
    }

    setTimeout(() => {
        statusEl.innerHTML = '<i class="bi bi-upc-scan" style="font-size:3rem;opacity:0.3"></i><p class="mt-2 mb-0">آماده اسکن...</p>';
    }, 5000);
}

// ===== View Pack Detail =====
async function viewPack(id) {
    const data = await apiFetch(`bulk_packs.php?id=${id}`);
    if (!data.success) { alert(data.message); return; }
    
    const p = data.data;
    let itemsHtml = '<p class="text-muted">هیچ آیتمی ثبت نشده.</p>';
    if (p.items && p.items.length > 0) {
        itemsHtml = '<table class="table table-sm table-striped"><thead><tr><th>SKU</th><th>نام</th><th>سایز</th><th>رنگ</th><th>تعداد</th></tr></thead><tbody>';
        p.items.forEach(i => {
            itemsHtml += `<tr><td><code>${i.sku}</code></td><td>${i.full_name || '-'}</td><td><span class="pack-item-badge badge-size">${i.size || '-'}</span></td><td><span class="pack-item-badge badge-color">${i.color || '-'}</span></td><td>${i.quantity}</td></tr>`;
        });
        itemsHtml += '</tbody></table>';
    }

    document.getElementById('packDetailContent').innerHTML = `
        <div class="row g-3 mb-4">
            <div class="col-md-6">
                <p><strong>شناسه LPN:</strong> <code>${p.pack_uid}</code></p>
                <p><strong>محصول:</strong> ${p.brand_name || ''} ${p.model_name || ''}</p>
                <p><strong>انبار:</strong> ${p.warehouse_name || 'ID: ' + p.warehouse_id}</p>
            </div>
            <div class="col-md-6">
                <p><strong>موجودی:</strong> ${p.current_quantity} / ${p.initial_quantity}</p>
                <p><strong>قیمت تومان:</strong> ${Number(p.calculated_toman_price || 0).toLocaleString('fa-IR')}</p>
                <p><strong>وضعیت:</strong> <span class="status-${p.status}">${getStatusLabel(p.status)}</span></p>
            </div>
        </div>
        <h6><i class="bi bi-list-check me-2"></i>آیتم‌های داخل بسته</h6>
        ${itemsHtml}
    `;
    
    let btnHtml = `
        <a href="barcode_label.php?pack_id=${p.id}" class="btn btn-outline-dark" target="_blank" title="پرینت لیبل بارکد">
            <i class="bi bi-printer fw-bold"></i>
        </a>
        <button class="btn btn-secondary" data-bs-dismiss="modal">بستن</button>
    `;
    if (p.status === 'active') {
        btnHtml += ` <button class="btn btn-success" onclick="sellPack(${p.id}, ${p.version})"><i class="bi bi-cash-coin me-1"></i>فروش عمده</button>`;
    }
    if (p.status === 'active' && p.is_retail_allowed == 1) {
        btnHtml += ` <button class="btn btn-warning" onclick="decomposePack(${p.id})"><i class="bi bi-box-arrow-up me-1"></i>باز کردن بسته</button>`;
    }
    btnHtml += ` <button class="btn btn-outline-danger" onclick="deletePack(${p.id})"><i class="bi bi-trash me-1"></i>حذف</button>`;
    document.getElementById('packDetailFooter').innerHTML = btnHtml;

    new bootstrap.Modal(document.getElementById('packDetailModal')).show();
}

// ===== Create Pack (with Matrix items) =====
async function createPack() {
    // Collect matrix items
    const items = [];
    const matrixInputs = document.querySelectorAll('#packMatrixTable input[data-color][data-size]');
    matrixInputs.forEach(inp => {
        const qty = parseInt(inp.value) || 0;
        if (qty > 0) {
            items.push({
                color: inp.dataset.color,
                size: inp.dataset.size,
                quantity: qty
            });
        }
    });

    // Get selected colors & parsed sizes for metadata
    const selectedColors = getSelectedColors().map(c => c.name);
    const parsedSizes = parseSizes();

    const totalQty = items.reduce((sum, it) => sum + it.quantity, 0);
    if (totalQty <= 0 && items.length === 0) {
        // If no matrix, fallback to a simple quantity
        const fallbackQty = parseInt(document.getElementById('newPackQty').value) || 0;
        if (fallbackQty <= 0) {
            alert('لطفاً در ماتریس تعداد وارد کنید یا حداقل یک قلم ثبت نمایید.');
            return;
        }
    }

    const body = {
        pack_uid: document.getElementById('newPackUid').value.trim(),
        product_id: parseInt(document.getElementById('newPackProduct').value),
        warehouse_id: parseInt(document.getElementById('newPackWarehouse').value),
        initial_quantity: totalQty > 0 ? totalQty : (parseInt(document.getElementById('newPackQty').value) || 20),
        calculated_toman_price: parseInt(document.getElementById('newPackPrice').value),
        currency_code: document.getElementById('newPackCurrency').value,
        foreign_base_price: parseFloat(document.getElementById('newPackForeignPrice').value) || 0,
        is_retail_allowed: document.getElementById('newPackRetail').checked ? 1 : 0,
    };

    // Add colors & sizes as JSON for pack metadata
    if (selectedColors.length > 0) body.available_colors = JSON.stringify(selectedColors);
    if (parsedSizes.length > 0) body.available_sizes = JSON.stringify(parsedSizes);
    if (items.length > 0) body.items = items;

    if (!body.pack_uid || !body.product_id || !body.warehouse_id) {
        alert('لطفاً فیلدهای الزامی را پر کنید.');
        return;
    }

    try {
        const data = await apiFetch('bulk_packs.php', {
            method: 'POST',
            body: JSON.stringify(body)
        });

        if (data.success) {
            alert('✅ بسته با موفقیت ثبت شد! (مجموع: ' + body.initial_quantity + ' عدد)');
            bootstrap.Modal.getInstance(document.getElementById('newPackModal')).hide();
            // Reset matrix
            document.getElementById('packMatrixContainer').style.display = 'none';
            document.getElementById('packMatrixTable').innerHTML = '';
            document.getElementById('newPackSizesInput').value = '';
            document.querySelectorAll('.color-swatch.selected').forEach(s => s.classList.remove('selected'));
            loadPacks();
            const wid = document.getElementById('filterWarehouse').value || body.warehouse_id;
            loadStats(wid);
        } else {
            alert('❌ خطا: ' + data.message);
        }
    } catch(e) {
        alert('خطا: ' + e.message);
    }
}

// ===== Load Colors from API =====
let allColors = [];
async function loadColors() {
    try {
        const data = await apiFetch('colors.php?limit=100');
        allColors = data.data || data || [];
        const grid = document.getElementById('colorPickerGrid');
        const loading = document.getElementById('colorPickerLoading');
        
        let html = '';
        allColors.forEach(c => {
            const hex = c.hex_code || '#ccc';
            html += `
                <div class="color-swatch" data-color-id="${c.id}" data-color-name="${c.name}" data-hex="${hex}" onclick="toggleColorSwatch(this)">
                    <span class="color-dot" style="background-color: ${hex};"></span>
                    <span class="color-name">${c.name}</span>
                    <span class="check-mark"><i class="bi bi-check-lg"></i></span>
                </div>
            `;
        });
        
        grid.innerHTML = html;
        loading.style.display = 'none';
        grid.style.display = 'flex';
        grid.style.setProperty('display', 'flex', 'important');
    } catch(e) {
        console.error('Error loading colors:', e);
        document.getElementById('colorPickerLoading').innerHTML = 
            '<span class="text-danger"><i class="bi bi-exclamation-circle"></i> خطا در بارگذاری رنگ‌ها</span>';
    }
}

function toggleColorSwatch(el) {
    el.classList.toggle('selected');
}

function getSelectedColors() {
    const selected = [];
    document.querySelectorAll('.color-swatch.selected').forEach(sw => {
        selected.push({
            id: sw.dataset.colorId,
            name: sw.dataset.colorName,
            hex: sw.dataset.hex
        });
    });
    return selected;
}

// ===== Parse Sizes =====
function parseSizes() {
    const raw = document.getElementById('newPackSizesInput').value.trim();
    if (!raw) return [];
    // Split by - , و (Persian "and") or space
    return raw.split(/[\-\,\،\s]+|و/)
              .map(s => s.trim())
              .filter(s => s.length > 0);
}

// ===== Generate Color × Size Matrix =====
function generateMatrix() {
    const colors = getSelectedColors();
    const sizes = parseSizes();

    if (colors.length === 0) {
        alert('لطفاً حداقل یک رنگ انتخاب کنید.');
        return;
    }
    if (sizes.length === 0) {
        alert('لطفاً سایزها را وارد کنید.');
        return;
    }

    const container = document.getElementById('packMatrixContainer');
    const table = document.getElementById('packMatrixTable');

    // Build table header (sizes)
    let html = '<thead><tr><th>رنگ \\ سایز</th>';
    sizes.forEach(s => {
        html += `<th>${s}</th>`;
    });
    html += '<th>جمع ردیف</th></tr></thead>';

    // Build rows (colors)
    html += '<tbody>';
    colors.forEach(c => {
        html += `<tr><th>
            <span class="color-dot d-inline-block me-1" style="width:14px;height:14px;border-radius:50%;background:${c.hex};border:1px solid rgba(0,0,0,0.15);vertical-align:middle;"></span>
            ${c.name}
        </th>`;
        sizes.forEach(s => {
            html += `<td>
                <input type="number" min="0" value="0" 
                       data-color="${c.name}" data-size="${s}" 
                       data-color-id="${c.id}"
                       onfocus="this.select()" 
                       oninput="recalcMatrixTotal()">
            </td>`;
        });
        html += '<td class="row-sum" id="rowSum_' + c.id + '">0</td></tr>';
    });

    // Total row
    html += '<tr class="table-primary"><th><strong>جمع ستون</strong></th>';
    sizes.forEach((s, i) => {
        html += `<td class="fw-bold" id="colSum_${i}">0</td>`;
    });
    html += '<td class="fw-bold fs-5 text-primary" id="grandTotal">0</td></tr>';
    html += '</tbody>';

    table.innerHTML = html;
    container.style.display = 'block';

    // Focus on first input
    const firstInput = table.querySelector('input[type="number"]');
    if (firstInput) firstInput.focus();
}

// ===== Recalculate Matrix Totals =====
function recalcMatrixTotal() {
    const colors = getSelectedColors();
    const sizes = parseSizes();
    let grandTotal = 0;

    // Row totals
    colors.forEach(c => {
        let rowSum = 0;
        document.querySelectorAll(`#packMatrixTable input[data-color-id="${c.id}"]`).forEach(inp => {
            rowSum += parseInt(inp.value) || 0;
        });
        const rowEl = document.getElementById('rowSum_' + c.id);
        if (rowEl) rowEl.textContent = rowSum;
        grandTotal += rowSum;
    });

    // Column totals
    sizes.forEach((s, i) => {
        let colSum = 0;
        document.querySelectorAll(`#packMatrixTable input[data-size="${s}"]`).forEach(inp => {
            colSum += parseInt(inp.value) || 0;
        });
        const colEl = document.getElementById('colSum_' + i);
        if (colEl) colEl.textContent = colSum;
    });

    // Grand total
    const gtEl = document.getElementById('grandTotal');
    if (gtEl) gtEl.textContent = grandTotal;

    // Update badge
    document.getElementById('matrixTotalBadge').textContent = 'مجموع: ' + grandTotal;
    
    // Update hidden qty field
    document.getElementById('newPackQty').value = grandTotal;
}

// ===== Generate UID =====
async function generateUid() {
    const data = await apiFetch('bulk_packs.php?generate_uid=1');
    if (data.success) {
        document.getElementById('newPackUid').value = data.pack_uid;
    }
}

// ===== Decompose Pack =====
async function decomposePack(packId) {
    if (!confirm('آیا مطمئن هستید؟ آیتم‌های داخل بسته به موجودی تکی اضافه می‌شوند.')) return;
    
    const data = await apiFetch('bulk_packs.php?action=decompose', {
        method: 'POST',
        body: JSON.stringify({ pack_id: packId })
    });

    if (data.success) {
        alert('✅ ' + data.message);
        loadPacks();
        const wid = document.getElementById('filterWarehouse').value || 2;
        loadStats(wid);
        // Close modals
        document.querySelectorAll('.modal.show').forEach(m => bootstrap.Modal.getInstance(m)?.hide());
    } else {
        alert('❌ ' + data.message);
    }
}

// ===== Delete Pack =====
async function deletePack(packId) {
    if (!confirm('آیا از حذف این بسته مطمئن هستید؟')) return;

    const data = await apiFetch(`bulk_packs.php?id=${packId}`, { method: 'DELETE' });
    if (data.success) {
        alert('✅ ' + data.message);
        loadPacks();
        document.querySelectorAll('.modal.show').forEach(m => bootstrap.Modal.getInstance(m)?.hide());
    } else {
        alert('❌ ' + data.message);
    }
}

// ===== Sell Wholesale Pack =====
async function sellPack(packId, version) {
    const customerName = prompt('نام مشتری (اختیاری):', '');
    if (customerName === null) return; // User cancelled

    if (!confirm('❗ آیا از فروش عمده این بسته مطمئن هستید؟\nفاکتور خروجی عمده صادر و موجودی کسر خواهد شد.')) return;

    try {
        const data = await apiFetch('bulk_packs.php?action=sell', {
            method: 'POST',
            body: JSON.stringify({
                pack_id: packId,
                version: version,
                customer_name: customerName || ''
            })
        });

        if (data.success) {
            const d = data.data;
            alert(`✅ بسته با موفقیت فروخته شد!\n` +
                  `شماره فاکتور: ${d.order_id}\n` +
                  `تعداد: ${d.quantity_sold} عدد\n` +
                  `مبلغ: ${Number(d.sale_price).toLocaleString('fa-IR')} تومان`);
            loadPacks();
            const wid = document.getElementById('filterWarehouse').value || 2;
            loadStats(wid);
            document.querySelectorAll('.modal.show').forEach(m => bootstrap.Modal.getInstance(m)?.hide());
        } else {
            alert('❌ ' + data.message);
        }
    } catch(e) {
        alert('خطا: ' + e.message);
    }
}

// ===== Helpers =====
function getStatusLabel(status) {
    const labels = {
        'active': 'فعال',
        'sold': 'فروخته شده',
        'split': 'شکسته شده',
        'reserved': 'رزرو',
        'waste': 'ضایعات'
    };
    return labels[status] || status;
}

function renderPagination(p) {
    const nav = document.getElementById('paginationNav');
    if (p.total_pages <= 1) { nav.style.display = 'none'; return; }
    nav.style.display = 'flex';
    
    let html = '<ul class="pagination">';
    for (let i = 1; i <= p.total_pages; i++) {
        html += `<li class="page-item ${i === p.current_page ? 'active' : ''}">
                    <a class="page-link" href="#" onclick="loadPacks(${i}); return false;">${i}</a>
                 </li>`;
    }
    html += '</ul>';
    nav.innerHTML = html;
}

// ===== Populate wizard warehouse select when warehouses load =====
const origLoadWarehouses = loadWarehouses;
loadWarehouses = async function() {
    await origLoadWarehouses();
    // Copy options to wizard
    const src = document.getElementById('filterWarehouse');
    const dst = document.getElementById('wzWarehouse');
    if (dst && src) {
        dst.innerHTML = '';
        Array.from(src.options).forEach(opt => {
            if (opt.value) {
                const o = document.createElement('option');
                o.value = opt.value;
                o.textContent = opt.textContent;
                dst.appendChild(o);
            }
        });
    }
};
</script>
<script src="assets/js/pack_wizard.js"></script>

<?php include 'includes/footer.php'; ?>
