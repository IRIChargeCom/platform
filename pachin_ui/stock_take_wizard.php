<?php
/**
 * stock_take_wizard.php - Mobile-first Stock Take Wizard (انبارگردانی)
 */
$page_title = "انبارگردانی هوشمند";
require_once 'includes/header.php';
require_once 'api_client.php';

// Fetch initial data (categories, warehouses, colors)
$categories_result = api_get('/categories.php', ['tree' => 1]);
$categories_tree = is_array($categories_result) && isset($categories_result['data'])
    ? $categories_result['data']
    : (is_array($categories_result) ? $categories_result : []);

$warehouses_result = api_get('/warehouses.php');
$warehouses = is_array($warehouses_result) && isset($warehouses_result['data']) ? $warehouses_result['data'] : (is_array($warehouses_result) ? $warehouses_result : []);

$colors_result = api_get('/colors.php', ['limit' => 500]);
$colors = is_array($colors_result) && isset($colors_result['data']) ? $colors_result['data'] : (is_array($colors_result) ? $colors_result : []);
?>

<style>
/* Mobile-First Wizard Styles */
.wizard-step { display: none; }
.wizard-step.active { display: block; animation: fadeIn 0.3s ease; }
@keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }

/* Big mobile touch targets */
.touch-btn { height: 60px; font-size: 1.2rem; border-radius: 12px; }
.qty-btn { width: 50px; height: 50px; font-size: 1.5rem; display: flex; align-items: center; justify-content: center; border-radius: 50%; padding: 0;}
.qty-input { width: 80px !important; text-align: center; font-size: 1.5rem; font-weight: bold; border: none; background: transparent;}
.qty-control { background: #f8f9fa; border: 2px solid #dee2e6; border-radius: 30px; padding: 5px; display: inline-flex; align-items: center; }

/* Sticky bottom bar for mobile */
.sticky-bottom-bar { 
    position: fixed; bottom: 85px; left: 0; right: 0; 
    background: white; box-shadow: 0 -4px 15px rgba(0,0,0,0.1); 
    padding: 15px; z-index: 1000; display: flex; justify-content: space-between; align-items: center;
}
body { padding-bottom: 170px; } /* Prevent content from hiding behind sticky bar */

/* Variant Card */
.variant-card { border-left: 5px solid #0d6efd; transition: all 0.2s; }
.variant-card.counted { background-color: #f8fff9; } /* removed border-left-color override to preserve inline hex */
.variant-card.discrepancy { } /* removed border-left-color override to preserve inline hex */

/* Autocomplete Custom List */
.autocomplete-results {
    position: absolute; z-index: 1050; width: 100%; max-height: 250px; overflow-y: auto;
    background: white; border: 1px solid #ced4da; border-radius: 0 0 12px 12px;
    box-shadow: 0 4px 6px rgba(0,0,0,0.1); display: none; margin-top: -5px; padding: 0; list-style: none;
}
.autocomplete-results li { padding: 12px 15px; border-bottom: 1px solid #f1f1f1; cursor: pointer; }
.autocomplete-results li:hover { background-color: #f8f9fa; }

/* Review Table Print */
@media print {
    .sticky-bottom-bar, .navbar, .sidebar, .btn { display: none !important; }
    body { padding-bottom: 0; }
    .wizard-step { display: none !important; }
    #step5 { display: block !important; }
    .card { border: none !important; box-shadow: none !important; }
}
</style>

<div class="container pb-5">
    <!-- Progress Indicator -->
    <div class="row mb-4">
        <div class="col-12 px-4">
            <div class="progress" style="height: 10px; border-radius: 10px;">
                <div id="progress-bar" class="progress-bar progress-bar-striped progress-bar-animated" role="progressbar" style="width: 16%"></div>
            </div>
            <div class="d-flex justify-content-between mt-2 small text-muted fw-bold">
                <span id="step1-label" class="text-primary">۱. تنظیمات پایه‌</span>
                <span id="step2-label">۲. جستجوی کالا</span>
                <span id="step3-label">۳. شمارش</span>
                <span id="step4-label">۴. مرحله بعد</span>
                <span id="step5-label">۵. گزارش</span>
            </div>
        </div>
    </div>

    <div id="alert-container"></div>

    <!-- STEP 1: Global Setup (Warehouse & Category) -->
    <div id="step1" class="wizard-step active">
        <div class="card shadow-sm border-0 rounded-4">
            <div class="card-body p-4">
                <h4 class="mb-4 text-center"><i class="bi bi-gear text-primary"></i> تنظیمات فرم انبارگردانی</h4>
                <p class="text-muted text-center mb-4">این تنظیمات برای کل فرآیند انبارگردانی ثابت خواهد بود.</p>

                <div class="mb-4">
                    <label class="form-label text-muted fw-bold">انبار مورد نظر</label>
                    <select class="form-select form-select-lg bg-light" id="warehouseSelect">
                        <?php foreach($warehouses as $wh): ?>
                            <option value="<?= $wh['id'] ?>" <?= ($wh['id'] == 2) ? 'selected' : '' ?>><?= htmlspecialchars($wh['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="mb-4">
                    <label class="form-label text-muted fw-bold">دسته‌بندی اصلی</label>
                    <select class="form-select form-select-lg" id="parentCategorySelect">
                        <option value="">-- همه دسته‌ها --</option>
                        <?php foreach($categories_tree as $cat): ?>
                            <option value="<?= (int)$cat['id'] ?>"><?= htmlspecialchars($cat['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="mb-4 d-none" id="subcategoryWrapper">
                    <label class="form-label text-muted fw-bold">زیردسته (اختیاری)</label>
                    <select class="form-select form-select-lg" id="subcategorySelect" disabled>
                        <option value="">-- همه زیردسته‌ها --</option>
                    </select>
                </div>

                <button class="btn btn-primary w-100 touch-btn shadow mt-2" onclick="goToStep(2)">
                    مرحله بعد: جستجو و شمارش <i class="bi bi-arrow-left"></i>
                </button>
            </div>
        </div>
    </div>

    <!-- STEP 2: Find Product (Loop Entry) -->
    <div id="step2" class="wizard-step">
        <div class="card shadow-sm border-0 rounded-4">
            <div class="card-body p-4">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <button class="btn btn-light rounded-circle shadow-sm" style="width: 45px; height: 45px;" onclick="goToStep(1)" id="btnBackToStep1">
                        <i class="bi bi-gear fs-5"></i>
                    </button>
                    <h5 class="mb-0 fw-bold text-center" style="flex:1;"><i class="bi bi-search text-primary"></i> افزودن کالا به لیست</h5>
                    <div style="width:45px;"></div>
                </div>
                
                <div class="alert alert-info border-0 rounded-4 p-3 mb-4 d-flex align-items-center">
                    <i class="bi bi-info-circle-fill me-3 fs-3"></i>
                    <div>
                        <div class="small text-muted">تنظیمات جاری:</div>
                        <strong><span id="lblCurrentWarehouse">-</span></strong> | 
                        <strong><span id="lblCurrentCategory">همه دسته‌ها</span></strong>
                    </div>
                </div>

                <div class="mb-4 position-relative">
                    <label class="form-label text-muted fw-bold">نام یا کد مدل (سرچ کنید)</label>
                    <div class="input-group input-group-lg">
                        <span class="input-group-text bg-white"><i class="bi bi-search text-muted"></i></span>
                        <input type="text" class="form-control border-start-0 ps-0" id="modelSearchInput" placeholder="مثلاً: اسنیکر جردن..." autocomplete="off">
                    </div>
                    <!-- Selected state (Hidden params) -->
                    <input type="hidden" id="selectedModelId">
                    <input type="hidden" id="selectedBrandId">
                    <ul id="modelAutocompleteList" class="autocomplete-results"></ul>
                </div>

                <div class="mb-4">
                    <label class="form-label text-muted fw-bold">رده سنی (اختیاری)</label>
                    <select class="form-select form-select-lg" id="ageGroupSelect">
                        <option value="">-- همه رده‌ها --</option>
                        <option value="بزرگسال">بزرگسال (40-45 / 36-41)</option>
                        <option value="نوجوان">نوجوان (31-36)</option>
                        <option value="بچه‌گانه">بچه‌گانه (26-31)</option>
                        <option value="نوپا">نوپا (17-26)</option>
                    </select>
                </div>

                <button class="btn btn-primary w-100 touch-btn shadow mt-2" id="btnGoToStep3" disabled>
                    تایید و شمارش این کالا <i class="bi bi-list-ol"></i>
                </button>
            </div>
        </div>
    </div>

    <!-- STEP 3: Count Stock for Single Model -->
    <div id="step3" class="wizard-step">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <button class="btn btn-light rounded-circle shadow-sm" style="width: 45px; height: 45px;" onclick="goToStep(2)">
                <i class="bi bi-arrow-right fs-4"></i>
            </button>
            <h5 class="mb-0 fw-bold text-center" id="step3-title" style="flex:1;">در حال بارگذاری...</h5>
            <div style="width: 45px;"></div>
        </div>

        <div id="variantsContainer" class="row g-3 mb-5">
            <!-- Variants will be loaded here via JS -->
            <div class="text-center py-5 text-muted" id="step3-loading">
                <div class="spinner-border text-primary" role="status"></div>
                <p class="mt-3">در حال دریافت لیست کالاها...</p>
            </div>
        </div>
    </div>

    <!-- STEP 4: Next Action (Add another or Finish) -->
    <div id="step4" class="wizard-step">
        <div class="card shadow-sm border-0 rounded-4">
            <div class="card-body p-5 text-center">
                <div class="mb-4">
                    <i class="bi bi-check-circle text-success" style="font-size: 4rem;"></i>
                </div>
                <h4 class="mb-3 fw-bold">شمارش مدل با موفقیت ثبت شد</h4>
                <p class="text-muted mb-5">تنوع‌های شمرده شده تا الان: <span id="lblMasterCountStep4" class="fw-bold fs-5 text-primary">0</span></p>

                <div class="d-grid gap-3">
                    <button class="btn btn-outline-primary btn-lg touch-btn shadow-sm" onclick="goToStep(2)">
                        <i class="bi bi-plus-circle me-2"></i> اضافه کردن مدل دیگر
                    </button>
                    <button class="btn btn-success btn-lg touch-btn shadow" onclick="prepareReview()">
                        پایان شمارش و مشاهده گزارش <i class="bi bi-arrow-left ms-2"></i>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- STEP 5: Review & Submit All Counted Items -->
    <div id="step5" class="wizard-step">
        <div class="d-flex justify-content-between align-items-center mb-3 d-print-none">
            <button class="btn btn-light rounded-circle shadow-sm" style="width: 45px; height: 45px;" onclick="goToStep(4)">
                <i class="bi bi-arrow-right fs-4"></i>
            </button>
            <h5 class="mb-0 fw-bold">پیش‌گزارش و تایید نهایی</h5>
            <button class="btn btn-outline-secondary rounded-circle shadow-sm" style="width: 45px; height: 45px;" onclick="window.print()">
                <i class="bi bi-printer fs-4"></i>
            </button>
        </div>

        <div class="card shadow-sm border-0 rounded-4 mb-4 d-print-none">
            <div class="card-body p-4 bg-light rounded-4 border border-warning" style="border-width: 2px !important;">
                <h6 class="text-danger fw-bold"><i class="bi bi-exclamation-triangle-fill"></i> مهم: نحوه اعمال به نرم‌افزار حسابداری و انبار</h6>
                <p class="text-muted small mb-3">آیا می‌خواهید نتیجه این انبارگردانی برای رفع مغایرت در سند حسابداری و موجودی انبار ثبت شود؟</p>
                
                <div class="form-check form-switch form-switch-lg mb-0" style="padding-right: 3em;">
                    <input class="form-check-input" type="checkbox" id="syncAccountingCheck" style="transform: scale(1.5); margin-right: -2.5em; cursor: pointer;" checked>
                    <label class="form-check-label fw-bold" for="syncAccountingCheck">ثبت پیش‌فاکتور / سفارش خرید در حسابداری</label>
                </div>
            </div>
        </div>

        <div class="card shadow-sm border-0 rounded-4 mb-5">
            <div class="card-header bg-white border-bottom">
                <h6 class="mb-0 fw-bold text-center">خلاصه پیش‌گزارش مغایرت‌ها</h6>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0" id="reviewTable">
                        <thead class="table-light">
                            <tr>
                                <th>#</th>
                                <th>مشخصات کالا</th>
                                <th class="text-center">سیستم</th>
                                <th class="text-center">فیزیکی</th>
                                <th class="text-center">اختلاف</th>
                            </tr>
                        </thead>
                        <tbody>
                            <!-- Filled by JS -->
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- STEP 6: Success / End Data -->
    <div id="step6" class="wizard-step">
        <div class="card shadow-sm border-0 rounded-4">
            <div class="card-body p-5 text-center">
                <i class="bi bi-shield-check text-success" style="font-size: 5rem;"></i>
                <h3 class="mt-4 fw-bold">پایان انبارگردانی</h3>
                <p class="text-muted mt-3 fs-5">اطلاعات با موفقیت ثبت و پردازش شد.</p>
                
                <div class="alert alert-light border mt-4 text-start" id="finalResultOutput">
                    <!-- Results from server appended here -->
                </div>

                <a href="warehouse_panel.php" class="btn btn-primary btn-lg touch-btn mt-4 w-100 shadow">
                    بازگشت به پنل انبار <i class="bi bi-house-door"></i>
                </a>
            </div>
        </div>
    </div>
</div>

<!-- Sticky Bottom Bars -->
<div id="stickyBarStep3" class="sticky-bottom-bar d-none d-print-none">
    <button class="btn btn-outline-secondary touch-btn px-4" onclick="goToStep(2)">
        لغو شمارش <i class="bi bi-x"></i>
    </button>
    <button class="btn btn-success touch-btn px-4 shadow" onclick="saveCurrentModelToList()">
        تایید و ثبت <i class="bi bi-check-circle"></i>
    </button>
</div>

<div id="stickyBarStep5" class="sticky-bottom-bar d-none d-print-none">
    <div>
        <span class="text-muted small d-block mb-1">اقدام نهایی:</span>
        <span class="fs-6 fw-bold text-primary" id="finalActionLabel">ثبت در حسابداری</span>
    </div>
    <button class="btn btn-primary touch-btn px-4 shadow" id="btnFinalSubmit">
        <i class="bi bi-flag-fill"></i> تایید نهایی و ارتباط با سرور
    </button>
</div>


<script>
const API_BASE = 'https://<?php echo $_SERVER['HTTP_HOST']; ?>/central_api/api';
const API_KEY = '<?php echo UI_API_KEY; ?>';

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

// --- State ---
let currentStep = 1;
// Master list holds all counted SKUs across multiple models
// Format: { sku: { sku, full_name, size, system_qty, physical_qty, purchase_price } }
let masterList = {}; 

const colorMapping = {
    <?php foreach($colors as $c):
        $normCode = isset($c['code']) && $c['code'] !== '' ? (string)(int)$c['code'] : '';
        if ($normCode === '') continue;
    ?>
    "<?= htmlspecialchars($normCode) ?>": "<?= htmlspecialchars($c['hex_code'] ?? '') ?>",
    <?php endforeach; ?>
};
const colorMappingById = {
    <?php foreach($colors as $c):
        if (empty($c['id'])) continue;
        $normCode = isset($c['code']) && $c['code'] !== '' ? (string)(int)$c['code'] : '';
    ?>
    "<?= (int)$c['id'] ?>": { code: "<?= htmlspecialchars($normCode) ?>", hex: "<?= htmlspecialchars($c['hex_code'] ?? '') ?>" },
    <?php endforeach; ?>
};

const categoriesTree = <?= json_encode($categories_tree, JSON_UNESCAPED_UNICODE) ?>;

// Temporary list for the currently viewed model in Step 2
let currentActiveVariants = []; 
let currentWarehouseId = 2;

// --- UI Elements ---
const parentCategorySelect = document.getElementById('parentCategorySelect');
const subcategorySelect = document.getElementById('subcategorySelect');
const subcategoryWrapper = document.getElementById('subcategoryWrapper');

function flattenCategoryChildren(children, depth = 0) {
    let out = [];
    if (!Array.isArray(children)) return out;
    children.forEach(ch => {
        const prefix = depth > 0 ? '↳ '.repeat(depth) : '';
        out.push({ id: String(ch.id), name: ch.name, label: prefix + ch.name });
        if (Array.isArray(ch.children) && ch.children.length > 0) {
            out = out.concat(flattenCategoryChildren(ch.children, depth + 1));
        }
    });
    return out;
}

function populateSubcategories() {
    const parentId = parentCategorySelect.value;
    subcategorySelect.innerHTML = '<option value="">-- همه زیردسته‌ها --</option>';
    if (!parentId) {
        subcategorySelect.disabled = true;
        subcategoryWrapper.classList.add('d-none');
        return;
    }
    const rootNode = categoriesTree.find(c => String(c.id) === String(parentId));
    const flatChildren = rootNode && Array.isArray(rootNode.children) ? flattenCategoryChildren(rootNode.children) : [];
    if (flatChildren.length === 0) {
        subcategorySelect.disabled = true;
        subcategoryWrapper.classList.add('d-none');
        return;
    }
    flatChildren.forEach(ch => {
        const opt = document.createElement('option');
        opt.value = ch.id;
        opt.textContent = ch.label;
        opt.dataset.rawName = ch.name;
        subcategorySelect.appendChild(opt);
    });
    subcategorySelect.disabled = false;
    subcategoryWrapper.classList.remove('d-none');
}

function getSelectedCategoryId() {
    return (subcategorySelect && !subcategorySelect.disabled && subcategorySelect.value)
        ? subcategorySelect.value
        : (parentCategorySelect ? parentCategorySelect.value : '');
}

function getSelectedCategoryLabel() {
    const pVal = parentCategorySelect ? parentCategorySelect.value : '';
    if (!pVal) return 'همه دسته‌ها';
    const pLabel = parentCategorySelect.options[parentCategorySelect.selectedIndex]?.text || '';
    if (subcategorySelect && !subcategorySelect.disabled && subcategorySelect.value) {
        const sOpt = subcategorySelect.options[subcategorySelect.selectedIndex];
        const sLabel = (sOpt?.dataset?.rawName || sOpt?.text || '').trim();
        return `${pLabel} / ${sLabel}`;
    }
    return pLabel;
}

parentCategorySelect.addEventListener('change', populateSubcategories);
const modelSearchInput = document.getElementById('modelSearchInput');
const selectedModelIdInput = document.getElementById('selectedModelId');
const selectedBrandIdInput = document.getElementById('selectedBrandId'); // Added
const modelAutocompleteList = document.getElementById('modelAutocompleteList');
const ageGroupSelect = document.getElementById('ageGroupSelect');
const btnGoToStep3 = document.getElementById('btnGoToStep3');
const warehouseSelect = document.getElementById('warehouseSelect');

// --- Initialization ---
document.addEventListener('DOMContentLoaded', () => {
    // Sync Accounting Toggle Listener
    document.getElementById('syncAccountingCheck').addEventListener('change', function() {
        const label = document.getElementById('finalActionLabel');
        if(this.checked) {
            label.textContent = "ثبت در حسابداری";
            label.className = "fs-6 fw-bold text-primary";
        } else {
            label.textContent = "فقط آپدیت لوکال";
            label.className = "fs-6 fw-bold text-warning";
        }
    });
    
    // Lock warehouse if items are already in master list
    warehouseSelect.addEventListener('change', function() {
        currentWarehouseId = this.value;
    });
});

// --- Step 1: Model Server-Side Autocomplete ---
let searchTimeout = null;

modelSearchInput.addEventListener('input', function() {
    clearTimeout(searchTimeout);
    const term = this.value.trim();
    const categoryId = getSelectedCategoryId();
    
    // Invalidate prev selection if typing
    selectedModelIdInput.value = '';
    selectedBrandIdInput.value = '';
    btnGoToStep3.disabled = true;
    
    if(term.length < 2) {
        modelAutocompleteList.style.display = 'none';
        return;
    }
    
    searchTimeout = setTimeout(() => {
        modelAutocompleteList.innerHTML = '<li class="text-muted text-center"><span class="spinner-border spinner-border-sm"></span> در حال جستجو...</li>';
        modelAutocompleteList.style.display = 'block';
        
        // Fetch from models API
        let endpoint = `models.php?search=${encodeURIComponent(term)}`;
        if(categoryId) endpoint += `&category_id=${categoryId}`;

        apiFetch(endpoint)
            .then(models => {
                modelAutocompleteList.innerHTML = '';
                // Unwrap if nested in data property
                let list = Array.isArray(models) ? models : (models.data || []);
                if(list.length > 0) {
                    list.forEach(m => {
                        const li = document.createElement('li');
                        li.innerHTML = `<strong>${m.name}</strong> <small class="text-muted">${m.code ? '#'+m.code : ''}</small>`;
                        li.onclick = () => {
                            modelSearchInput.value = m.name;
                            selectedModelIdInput.value = m.id;
                            selectedBrandIdInput.value = m.brand_id;
                            modelAutocompleteList.style.display = 'none';
                            btnGoToStep3.disabled = false;
                        };
                        modelAutocompleteList.appendChild(li);
                    });
                } else {
                    modelAutocompleteList.innerHTML = '<li class="text-muted text-center">هیچ مدلی یافت نشد.</li>';
                }
            })
            .catch((e) => {
                console.error(e);
                modelAutocompleteList.innerHTML = '<li class="text-danger text-center">خطا در ارتباط با سرور.</li>';
            });
    }, 400); // 400ms debounce
});

// Hide autocomplete when clicking outside
document.addEventListener('click', function(e) {
    if(e.target !== modelSearchInput && e.target !== modelAutocompleteList) {
        modelAutocompleteList.style.display = 'none';
    }
});

// --- Step 3: Fetch and Render Variants ---
btnGoToStep3.addEventListener('click', async function() {
    const modelId = selectedModelIdInput.value;
    const brandId = selectedBrandIdInput.value;
    const ageGroup = ageGroupSelect.value;
    const modelName = modelSearchInput.value;

    if(!modelId) return;
    
    // Lock warehouse select once we start counting
    warehouseSelect.disabled = true;

    goToStep(3);
    
    // Set title
    document.getElementById('step3-title').innerHTML = `شمارش: <span class="text-primary">${modelName}</span>`;
    
    // Reset State
    currentActiveVariants = [];
    document.getElementById('variantsContainer').innerHTML = `
        <div class="text-center py-5 text-muted w-100">
            <div class="spinner-border text-primary" role="status"></div>
            <p class="mt-3">در حال دریافت و ترکیب اطلاعات...</p>
        </div>
    `;

    try {
        // 1. Fetch variants using the existing bulk price API
        const payload = {
            form_action: 'preview',
            filter_brand_id: brandId,
            filter_model_id: modelId,
            filter_age_group: ageGroup
        };

        const response = await fetch('price_updater.php?ajax=1', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });

        const data = await response.json();
        
        if (data.error) {
            throw new Error(data.error);
        }
        
        if(data.products && data.products.length > 0) {
            // Transform data & merge with masterList if already counted previously
            currentActiveVariants = data.products.map(p => {
                // If this SKU was already counted in this session, pre-fill it
                const existing = masterList[p.sku];
                return {
                    sku: p.sku,
                    full_name: p.full_name,
                    size: p.size || '-',
                    color_id: p.color_id || null,
                    color_code: p.color_code !== undefined ? p.color_code : null,
                    color_name: p.color_name || null,
                    color_hex: p.color_hex || null,
                    purchase_price: p.purchase_price,
                    system_qty: 0, 
                    physical_qty: existing ? existing.physical_qty : null
                };
            });

            // 2. Fetch realtime stock for each from central
            await fetchRealtimeStock();
            
            // 3. Render
            renderVariants();
        } else {
            document.getElementById('variantsContainer').innerHTML = `
                <div class="alert alert-warning border text-center rounded-4 w-100 mt-3">
                    <i class="bi bi-exclamation-circle fs-1 d-block mb-2"></i>
                    هیچ کالایی با این مشخصات یافت نشد.
                </div>
            `;
        }

    } catch(err) {
        document.getElementById('variantsContainer').innerHTML = `
            <div class="alert alert-danger text-center w-100 mt-3">${err.message || 'خطا در ارتباط با سرور'}</div>
        `;
    }
});

async function fetchRealtimeStock() {
    const promises = currentActiveVariants.map(async (p, idx) => {
        try {
            const data = await apiFetch(`inventory.php?sku=${encodeURIComponent(p.sku)}`);
            if(data && Array.isArray(data)) {
                const whStock = data.find(inv => inv.warehouse_id == currentWarehouseId);
                const sysQty = whStock ? parseInt(whStock.quantity) : 0;
                
                currentActiveVariants[idx].system_qty = sysQty;
                
                // Set initial physical quantity to 0 so the user can count up
                if(currentActiveVariants[idx].physical_qty === null) {
                    currentActiveVariants[idx].physical_qty = 0;
                }
            } else {
                currentActiveVariants[idx].system_qty = 0;
                if(currentActiveVariants[idx].physical_qty === null) {
                    currentActiveVariants[idx].physical_qty = 0;
                }
            }
        } catch(e) { console.error('Error fetching stock for', p.sku); }
    });
    await Promise.all(promises);
}

function renderVariants() {
    const container = document.getElementById('variantsContainer');
    container.innerHTML = '';
    
    currentActiveVariants.forEach((p, idx) => {
        const col = document.createElement('div');
        col.className = 'col-12 col-md-6';
        
        let cardClass = "card shadow-sm rounded-4 variant-card";
        if (p.physical_qty !== null && p.physical_qty !== p.system_qty) cardClass += " discrepancy";
        else if (p.physical_qty !== null && p.physical_qty === p.system_qty) cardClass += " counted";

        let cardStyle = "";
        let hex = p.color_hex || "";
        if (!hex && p.color_code !== undefined && p.color_code !== null && String(p.color_code).trim() !== '') {
            const cCode = String(parseInt(p.color_code, 10));
            if (colorMapping[cCode]) hex = colorMapping[cCode];
        }
        if (!hex && p.color_id && colorMappingById[String(p.color_id)]) {
            hex = colorMappingById[String(p.color_id)].hex || "";
        }
        if (!hex && p.sku) {
            const skuParts = p.sku.split('-');
            let cCode = "";
            if (skuParts.length >= 5) {
                const parsed = parseInt(skuParts[skuParts.length - 2], 10);
                if (!isNaN(parsed)) cCode = String(parsed);
            } else if (skuParts.length >= 3) {
                const parsed = parseInt(skuParts[2], 10);
                if (!isNaN(parsed)) cCode = String(parsed);
            }
            if (cCode && colorMapping[cCode]) hex = colorMapping[cCode];
        }
        if (hex) {
            if (/^#[0-9A-F]{3}$/i.test(hex)) {
                hex = '#' + hex[1]+hex[1]+hex[2]+hex[2]+hex[3]+hex[3];
            }
            if (/^#[0-9A-F]{6}$/i.test(hex) && hex.toLowerCase() !== '#ffffff') {
                cardStyle = `style="background-color: ${hex}15; border-left-color: ${hex} !important;"`;
            }
        }

        col.innerHTML = `
            <div class="${cardClass}" id="card-${idx}" ${cardStyle}>
                <div class="card-body p-3 d-flex justify-content-between align-items-center">
                    <div>
                        <div class="fw-bold mb-1" style="font-size: 0.95rem;">${p.full_name || p.sku}</div>
                        <div class="text-muted small sku-text" dir="ltr">
                            ${p.sku}
                            ${p.size !== '-' ? `<span class="badge bg-light text-dark border ms-2">سایز: ${p.size}</span>` : ''}
                        </div>
                        <div class="mt-2 small text-secondary">
                            موجودی سیستم: <span class="badge bg-secondary rounded-pill fs-6" id="sys-${idx}">${p.system_qty}</span>
                        </div>
                    </div>
                    <div>
                        <div class="qty-control shadow-sm">
                            <button class="btn btn-light qty-btn text-danger" onclick="adjustQty(${idx}, -1)">
                                <i class="bi bi-dash"></i>
                            </button>
                            <input type="number" class="form-control qty-input" id="input-${idx}" value="${p.physical_qty}" onchange="manualInput(${idx}, this.value)" onClick="this.select();">
                            <button class="btn btn-light qty-btn text-success" onclick="adjustQty(${idx}, 1)">
                                <i class="bi bi-plus"></i>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        `;
        container.appendChild(col);
    });
}

// --- Interaction Logic ---
window.adjustQty = function(idx, change) {
    let currentVal = parseInt(document.getElementById(`input-${idx}`).value) || 0;
    currentVal = Math.max(0, currentVal + change);
    document.getElementById(`input-${idx}`).value = currentVal;
    currentActiveVariants[idx].physical_qty = currentVal;
    checkCardStatus(idx);
};

window.manualInput = function(idx, value) {
    let currentVal = parseInt(value) || 0;
    currentVal = Math.max(0, currentVal);
    document.getElementById(`input-${idx}`).value = currentVal;
    currentActiveVariants[idx].physical_qty = currentVal;
    checkCardStatus(idx);
};

function checkCardStatus(idx) {
    const p = currentActiveVariants[idx];
    const card = document.getElementById(`card-${idx}`);
    card.classList.remove('discrepancy', 'counted');
    if (p.physical_qty !== null && p.physical_qty !== p.system_qty) {
        card.classList.add('discrepancy');
    } else {
        card.classList.add('counted');
    }
}

// --- List Management ---
window.saveCurrentModelToList = function() {
    let itemsAdded = 0;
    currentActiveVariants.forEach(p => {
        // Only add to master list if they touched it (or confirmed system stock)
        if(p.physical_qty !== null) {
            masterList[p.sku] = p;
            itemsAdded++;
        }
    });
    
    showAlert(`${itemsAdded} تنوع با موفقیت به لیست انبارگردانی اضافه شد. مدل بعدی را جستجو کنید.`, 'success');
    
    // Update master count for step 4
    const totalCount = Object.keys(masterList).length;
    document.getElementById('lblMasterCountStep4').textContent = totalCount;
    
    // Clear search for next iteration
    modelSearchInput.value = '';
    selectedModelIdInput.value = '';
    btnGoToStep3.disabled = true;
    
    // Go to Next Action Step
    goToStep(4);
}

// --- Navigation & Flow Management ---
window.goToStep = function(stepNumber) {
    if (stepNumber === 2) {
        // Coming into Step 2, lock Warehouse/Category and show them in info box
        currentWarehouseId = warehouseSelect.value;
        const whName = warehouseSelect.options[warehouseSelect.selectedIndex].text;
        const catName = getSelectedCategoryLabel();
        
        document.getElementById('lblCurrentWarehouse').textContent = whName;
        document.getElementById('lblCurrentCategory').textContent = catName;
        
        // Prevent going back to Step 1 if we have items in Master List to prevent mismatches
        const totalCount = Object.keys(masterList).length;
        btnBackToStep1.disabled = (totalCount > 0);
        if(totalCount > 0) {
            btnBackToStep1.classList.add('opacity-50');
            btnBackToStep1.title = "برای تغییر انبار باید لیست فعلی را نهایی یا پاک کنید.";
        } else {
            btnBackToStep1.classList.remove('opacity-50');
            btnBackToStep1.title = "";
        }
    }

    document.querySelectorAll('.wizard-step').forEach(el => el.classList.remove('active'));
    document.getElementById(`step${stepNumber}`).classList.add('active');
    
    currentStep = stepNumber;
    
    // Update progress bar
    const perc = (stepNumber / 6) * 100;
    document.getElementById('progress-bar').style.width = perc + '%';
    
    // Update labels (steps 1 through 5)
    for(let i=1; i<=5; i++) {
        const lbl = document.getElementById(`step${i}-label`);
        if(!lbl) continue;
        if(i === stepNumber) {
            lbl.className = "text-primary fw-bold";
        } else if(i < stepNumber) {
            lbl.className = "text-success fw-bold";
        } else {
            lbl.className = "text-muted";
        }
    }
    
    updateStickyBars();
    window.scrollTo(0,0);
}

function updateStickyBars() {
    document.getElementById('stickyBarStep3').classList.add('d-none');
    document.getElementById('stickyBarStep5').classList.add('d-none');
    
    if (currentStep === 3) document.getElementById('stickyBarStep3').classList.remove('d-none');
    if (currentStep === 5) document.getElementById('stickyBarStep5').classList.remove('d-none');
}

// --- Step 5: Final Review ---
window.prepareReview = function() {
    const tbody = document.querySelector('#reviewTable tbody');
    tbody.innerHTML = '';
    let hasDifferences = false;
    let index = 1;

    Object.values(masterList).forEach(p => {
        if(p.physical_qty !== p.system_qty) {
            hasDifferences = true;
            const diff = p.physical_qty - p.system_qty;
            const diffSpan = diff > 0 
                ? `<span class="badge bg-success bg-opacity-10 text-success rounded-pill px-3 py-2">+${diff}</span> (اضافه)`
                : `<span class="badge bg-danger bg-opacity-10 text-danger rounded-pill px-3 py-2">${diff}</span> (کسری)`;
            
            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td class="text-muted">${index++}</td>
                <td>
                    <div class="fw-bold">${p.full_name || p.sku}</div>
                    <div class="text-muted small sku-text" dir="ltr">
                        ${p.sku}
                        ${p.size !== '-' ? `<span class="badge bg-light text-dark border ms-2">سایز: ${p.size}</span>` : ''}
                    </div>
                </td>
                <td class="text-center fs-5 text-secondary">${p.system_qty}</td>
                <td class="text-center fs-5 fw-bold">${p.physical_qty}</td>
                <td class="text-center fw-bold">${diffSpan}</td>
            `;
            tbody.appendChild(tr);
        }
    });

    if(!hasDifferences) {
        tbody.innerHTML = `<tr><td colspan="5" class="text-center py-5 text-success">
            <i class="bi bi-check-circle fs-1 d-block mb-3"></i>
            در میان تمام کالاهای اسکن شده هیچ مغایرتی با سیستم یافت نشد. نیازی به ثبت تنظیمات نیست!
        </td></tr>`;
        document.getElementById('btnFinalSubmit').disabled = true;
    } else {
        document.getElementById('btnFinalSubmit').disabled = false;
    }

    goToStep(5);
}

// --- Submission ---
document.getElementById('btnFinalSubmit').addEventListener('click', async function() {
    this.disabled = true;
    this.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال ارسال...';
    
    // Filter only those that actually changed
    const itemsToSubmit = Object.values(masterList)
        .filter(p => p.physical_qty !== null && p.physical_qty !== p.system_qty)
        .map(p => ({
            sku: p.sku,
            quantity: p.physical_qty,
            purchase_price: p.purchase_price
        }));

    if(itemsToSubmit.length === 0) {
        showAlert('هیچ مغایرتی برای ثبت وجود ندارد.', 'warning');
        this.disabled = false;
        this.innerHTML = '<i class="bi bi-flag-fill"></i> تایید نهایی و ارتباط با سرور';
        return;
    }

    const payload = {
        warehouse_id: currentWarehouseId,
        sync_with_accounting: document.getElementById('syncAccountingCheck').checked,
        items: itemsToSubmit
    };

    try {
        const response = await fetch('api_stock_take_action.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        
        const resData = await response.json();
        
        if(resData.success) {
            showAlert(resData.message || 'انبارگردانی فرستاده شد، در حال پردازش.', 'success');
            
            // Output summary to step 6 screen
            const out = document.getElementById('finalResultOutput');
            out.innerHTML = `
                <div class="d-flex align-items-center mb-2">
                    <i class="bi bi-check-circle-fill text-success fs-4 me-2"></i>
                    <span class="fw-bold">${resData.message}</span>
                </div>
            `;
            
            // Clear Master list
            masterList = {};
            
            // Navigate to final screen
            goToStep(6);
            document.getElementById('stickyBarStep5').classList.add('d-none');
            warehouseSelect.disabled = false; 
            window.scrollTo(0,0);
        } else {
            throw new Error(resData.error || 'خطای سرور');
        }
    } catch(err) {
        showAlert(err.message, 'danger');
        this.disabled = false;
        this.innerHTML = '<i class="bi bi-flag-fill"></i> تایید نهایی و ارتباط با سرور';
    }
});

// --- General Functions ---
function goToStep(stepNumber) {
    document.querySelectorAll('.wizard-step').forEach(el => el.classList.remove('active'));
    document.getElementById(`step${stepNumber}`).classList.add('active');
    
    currentStep = stepNumber;
    
    // Update progress bar
    const perc = (stepNumber / 3) * 100;
    document.getElementById('progress-bar').style.width = perc + '%';
    
    // Update labels
    for(let i=1; i<=3; i++) {
        const lbl = document.getElementById(`step${i}-label`);
        if(i === stepNumber) {
            lbl.className = "text-primary fw-bold";
        } else if(i < stepNumber) {
            lbl.className = "text-success fw-bold";
        } else {
            lbl.className = "text-muted";
        }
    }
    
    updateStickyBars();
    window.scrollTo(0,0);
}

function showAlert(msg, type) {
    const alertBox = `<div class="alert alert-${type} mt-3 mb-3 shadow-sm rounded-4 alert-dismissible fade show">
        <i class="bi bi-info-circle-fill me-2"></i> ${msg}
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>`;
    
    const container = document.getElementById('alert-container');
    container.innerHTML = alertBox;
    setTimeout(() => { container.innerHTML = ''; }, 5000); // auto clear after 5s
}
</script>

<?php require_once 'includes/footer.php'; ?>
