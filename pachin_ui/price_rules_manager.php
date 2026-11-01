<?php
/**
 * ===================================================================
 * Pachin UI - Pricing Rules & Mappings Manager
 * ===================================================================
 * صفحه مدیریت سلسله‌مراتبی قوانین قیمت‌گذاری و نگاشت واژگان تامین‌کنندگان
 * 
 * تب‌ها:
 * ۱. قوانین قیمت‌گذاری (Category -> Brand -> Model)
 * ۲. مپینگ واژگان تامین‌کنندگان (مردانه، زنانه، پسرانه...)
 * ۳. اوررایدهای سایز والدهای ترکیبی (Mixed Parent Size Overrides)
 */

$page_title = "مدیریت اصول، فرمول‌ها و مپینگ‌های قیمت‌گذاری";
require_once 'includes/header.php';
require_once 'config.php';
require_once 'api_client.php';

// بررسی دسترسی
$user_permissions = $_SESSION['user_permissions'] ?? [];
$user_role_slug = $_SESSION['user_role'] ?? '';
$is_admin = ($user_role_slug === 'admin');

if (!$is_admin && !in_array('price_settings_manage', $user_permissions) && !in_array('price_mapping_manage', $user_permissions)) {
    echo "<div class='alert alert-danger my-5 text-center'>شما دسترسی به مدیریت قوانین قیمت‌گذاری را ندارید.</div>";
    require_once 'includes/footer.php';
    exit;
}
?>

<div class="container-fluid py-3">
    <!-- Header -->
    <div class="d-flex justify-content-between align-items-center mb-4 pb-2 border-bottom">
        <div>
            <h2 class="h4 fw-bold text-primary mb-1">
                <i class="bi bi-sliders text-warning me-2"></i>اصول، فرمول‌ها و مپینگ‌های قیمت‌گذاری
            </h2>
            <p class="text-muted small mb-0">تعیین درصد سود، واحد ارز و فرمول محاسبه به تفکیک دسته‌بندی و برند + نگاشت واژگان لیست‌های کارخانه‌ها</p>
        </div>
        <div class="d-flex gap-2">
            <a href="smart_price_updater.php" class="btn btn-primary btn-sm">
                <i class="bi bi-lightning-charge-fill me-1"></i>اجرای آپدیت هوشمند قیمت
            </a>
            <a href="price_history.php" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-clock-history me-1"></i>تاریخچه تغییرات
            </a>
        </div>
    </div>

    <div id="ruleAlert"></div>

    <!-- Main Tabs -->
    <ul class="nav nav-pills mb-3 bg-white p-2 rounded shadow-sm" id="rulesTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active fw-bold" id="tab-pricing-rules-btn" data-bs-toggle="pill" data-bs-target="#tab-pricing-rules" type="button" role="tab">
                <i class="bi bi-calculator me-1"></i>قوانین قیمت‌گذاری (دسته‌بندی و برند)
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link fw-bold" id="tab-term-mappings-btn" data-bs-toggle="pill" data-bs-target="#tab-term-mappings" type="button" role="tab">
                <i class="bi bi-translate me-1"></i>نگاشت اصطلاحات شرکت‌ها (Mapping)
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link fw-bold" id="tab-size-overrides-btn" data-bs-toggle="pill" data-bs-target="#tab-size-overrides" type="button" role="tab">
                <i class="bi bi-shuffle me-1"></i>تفکیک سایز والدهای ترکیبی (Overrides)
            </button>
        </li>
    </ul>

    <div class="tab-content" id="rulesTabsContent">
        <!-- ========================================== -->
        <!-- TAB 1: PRICING RULES (HIERARCHY)           -->
        <!-- ========================================== -->
        <div class="tab-pane fade show active" id="tab-pricing-rules" role="tabpanel">
            <div class="card shadow-sm border-0 mb-4">
                <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
                    <h5 class="card-title fw-bold text-dark mb-0">قوانین ثبت‌شده بر اساس اولویت ارث‌بری</h5>
                    <button type="button" class="btn btn-sm btn-primary" id="btnOpenNewRuleModal">
                        <i class="bi bi-plus-circle me-1"></i>تعریف قانون جدید
                    </button>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" id="tableRules">
                            <thead class="table-light">
                                <tr>
                                    <th>سطح قانون</th>
                                    <th>دسته‌بندی</th>
                                    <th>برند</th>
                                    <th>مدل (استثنا)</th>
                                    <th>فرمول قیمت‌گذاری</th>
                                    <th>درصد سود</th>
                                    <th>واحد لیست</th>
                                    <th>رندسازی</th>
                                    <th>توضیحات</th>
                                </tr>
                            </thead>
                            <tbody id="tbodyRules">
                                <tr><td colspan="9" class="text-center py-4 text-muted">در حال بارگذاری قوانین...</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- ========================================== -->
        <!-- TAB 2: SUPPLIER TERM MAPPINGS              -->
        <!-- ========================================== -->
        <div class="tab-pane fade" id="tab-term-mappings" role="tabpanel">
            <div class="card shadow-sm border-0 mb-4">
                <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
                    <div class="d-flex align-items-center gap-3">
                        <h5 class="card-title fw-bold text-dark mb-0">نگاشت اصطلاحات شرکت‌ها</h5>
                        <select class="form-select form-select-sm" id="filterMappingBrand" style="max-width: 250px;">
                            <option value="">-- انتخاب برند جهت فیلتر --</option>
                        </select>
                    </div>
                    <button type="button" class="btn btn-sm btn-primary" id="btnOpenNewMappingModal">
                        <i class="bi bi-plus-circle me-1"></i>افزودن نگاشت جدید
                    </button>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" id="tableMappings">
                            <thead class="table-light">
                                <tr>
                                    <th>واژه در لیست شرکت</th>
                                    <th>پسوند افزوده شده در پاچین</th>
                                    <th>رده سنی متناظر</th>
                                    <th>حداقل سایز (Min)</th>
                                    <th>حداکثر سایز (Max)</th>
                                    <th width="140" class="text-center">عملیات</th>
                                </tr>
                            </thead>
                            <tbody id="tbodyMappings">
                                <tr><td colspan="6" class="text-center py-4 text-muted">لطفاً یک برند را از منوی بالا انتخاب کنید.</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- ========================================== -->
        <!-- TAB 3: MIXED PARENT SIZE OVERRIDES         -->
        <!-- ========================================== -->
        <div class="tab-pane fade" id="tab-size-overrides" role="tabpanel">
            <div class="card shadow-sm border-0 mb-4">
                <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
                    <div class="d-flex align-items-center gap-3">
                        <h5 class="card-title fw-bold text-dark mb-0">فیلتر سایزهای ذخیره‌شده برای والدهای ترکیبی</h5>
                        <select class="form-select form-select-sm" id="filterOverrideBrand" style="max-width: 250px;">
                            <option value="">-- انتخاب برند --</option>
                        </select>
                    </div>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" id="tableOverrides">
                            <thead class="table-light">
                                <tr>
                                    <th>نام مدل در پاچین</th>
                                    <th>واژه تامین‌کننده</th>
                                    <th>سایزهای اختصاص‌یافته</th>
                                    <th>استراتژی حل تداخل</th>
                                    <th>آخرین بروزرسانی</th>
                                </tr>
                            </thead>
                            <tbody id="tbodyOverrides">
                                <tr><td colspan="5" class="text-center py-4 text-muted">لطفاً یک برند را انتخاب کنید.</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Define New Rule -->
<div class="modal fade" id="newRuleModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold">تعریف یا ویرایش قانون قیمت‌گذاری</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="formNewRule">
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-bold">دسته‌بندی (اختیاری)</label>
                        <select class="form-select" id="ruleCategory">
                            <option value="">-- سراسری (همه دسته‌بندی‌ها) --</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">برند (اختیاری)</label>
                        <select class="form-select" id="ruleBrand">
                            <option value="">-- همه برندهای این دسته‌بندی --</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">مدل قیمت‌گذاری</label>
                        <select class="form-select" id="rulePricingModel">
                            <option value="percentage_markup">درصدی استاندارد (خرید + درصد سود)</option>
                            <option value="fixed_markup">مبلغ ثابت ریالی (خرید + سود ثابت)</option>
                            <option value="percentage_plus_fixed">درصدی + مبلغ ثابت</option>
                        </select>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">درصد سود (%)</label>
                            <input type="number" step="0.5" class="form-control" id="ruleProfit" value="80" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">واحد در لیست کارخانه</label>
                            <select class="form-select" id="ruleUnit">
                                <option value="rial">ریال</option>
                                <option value="toman">تومان</option>
                            </select>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">قانون رندسازی</label>
                        <select class="form-select" id="ruleRounding">
                            <option value="ceil_1000">رند به بالا تا ۱۰۰۰ تومان (پیش‌فرض)</option>
                            <option value="ceil_5000">رند به بالا تا ۵۰۰۰ تومان</option>
                            <option value="ceil_10000">رند به بالا تا ۱۰۰۰۰ تومان</option>
                            <option value="none">بدون رندسازی</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small">یادداشت / توضیحات</label>
                        <input type="text" class="form-control" id="ruleNotes" placeholder="مثال: نرخ سود فصلی">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-primary">ذخیره قانون</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal: Define New Mapping -->
<div class="modal fade" id="newMappingModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="mappingModalTitle">تعریف نگاشت واژه تامین‌کننده</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="formNewMapping">
                <input type="hidden" id="mapId" value="">
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-bold">برند مربوطه <span class="text-danger">*</span></label>
                        <select class="form-select" id="mapBrandSelect" required></select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">واژه در لیست شرکت <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="mapSupplierTerm" placeholder="مثال: زنانه یا پسرانه" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">پسوند متناظر در نام مدل پاچین</label>
                        <input type="text" class="form-control" id="mapPachinSuffix" placeholder="مثال: میانه یا نوجوان (خالی برای بدون پسوند)">
                        <div class="form-text small">مثال: اگر در لیست شرکت «لوسی زنانه» باشد و پسوند «میانه» باشد، با «لوسی میانه» مچ می‌شود.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">رده سنی</label>
                        <select class="form-select" id="mapAgeGroup">
                            <option value="بزرگسال">بزرگسال</option>
                            <option value="نوجوان">نوجوان</option>
                            <option value="بچه گانه">بچه گانه</option>
                            <option value="نوپا">نوپا</option>
                        </select>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-md-6">
                            <label class="form-label small">حداقل سایز (اختیاری)</label>
                            <input type="number" class="form-control" id="mapSizeMin" placeholder="مثال: 40">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small">حداکثر سایز (اختیاری)</label>
                            <input type="number" class="form-control" id="mapSizeMax" placeholder="مثال: 45">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-primary">ذخیره نگاشت</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const API_URL = '../central_api/api/smart_price_updater.php';
    const API_KEY = '<?= UI_API_KEY ?>';

    let allCategories = [];
    let allBrands = [];

    const newRuleModal = new bootstrap.Modal(document.getElementById('newRuleModal'));
    const newMappingModal = new bootstrap.Modal(document.getElementById('newMappingModal'));

    function showMsg(msg, type = 'success') {
        document.getElementById('ruleAlert').innerHTML = `
            <div class="alert alert-${type} alert-dismissible fade show" role="alert">
                ${msg}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        `;
    }

    // 1. Fetch Categories and Brands
    fetch(`${API_URL}?action=get_categories_and_brands`, {
        headers: { 'X-API-KEY': API_KEY }
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            allCategories = data.categories || [];
            allBrands = data.brands || [];

            // Populate selects
            const catSelects = [document.getElementById('ruleCategory')];
            catSelects.forEach(sel => {
                allCategories.forEach(c => sel.innerHTML += `<option value="${c.id}">${c.name}</option>`);
            });

            const brandSelects = [
                document.getElementById('ruleBrand'),
                document.getElementById('filterMappingBrand'),
                document.getElementById('filterOverrideBrand'),
                document.getElementById('mapBrandSelect')
            ];
            brandSelects.forEach(sel => {
                if (sel.id.startsWith('filter')) {
                    sel.innerHTML = '<option value="">-- انتخاب برند جهت مشاهده --</option>';
                } else if (sel.id === 'ruleBrand') {
                    sel.innerHTML = '<option value="">-- همه برندهای این دسته‌بندی --</option>';
                }
                allBrands.forEach(b => sel.innerHTML += `<option value="${b.id}">${b.name} ${b.code ? '(' + b.code + ')' : ''}</option>`);
            });

            // Set default filter to Papa (51)
            document.getElementById('filterMappingBrand').value = '51';
            loadMappings('51');

            document.getElementById('filterOverrideBrand').value = '51';
            loadOverrides('51');
        }
    });

    // 2. Load Pricing Rules
    function loadRules() {
        fetch(`${API_URL}?action=get_rules`, {
            headers: { 'X-API-KEY': API_KEY }
        })
        .then(r => r.json())
        .then(data => {
            const tbody = document.getElementById('tbodyRules');
            if (data.success && data.rules && data.rules.length > 0) {
                tbody.innerHTML = '';
                data.rules.forEach(r => {
                    let levelBadge = '<span class="badge bg-secondary">سراسری سیستم</span>';
                    if (r.model_id) levelBadge = '<span class="badge bg-danger">استثنای مدل</span>';
                    else if (r.brand_id) levelBadge = '<span class="badge bg-primary">اختصاصی برند</span>';
                    else if (r.category_id) levelBadge = '<span class="badge bg-info text-dark">پیش‌فرض دسته‌بندی</span>';

                    tbody.innerHTML += `
                        <tr>
                            <td>${levelBadge}</td>
                            <td><b>${r.category_name || 'همه'}</b></td>
                            <td>${r.brand_name || 'همه'}</td>
                            <td>${r.model_name || '-'}</td>
                            <td><code>${r.pricing_model}</code></td>
                            <td><span class="fw-bold text-success">${r.default_profit_percent}%</span></td>
                            <td><span class="badge bg-light text-dark border">${r.price_unit === 'rial' ? 'ریال' : 'تومان'}</span></td>
                            <td><small>${r.rounding_rule}</small></td>
                            <td><small class="text-muted">${r.notes || '-'}</small></td>
                        </tr>
                    `;
                });
            } else {
                tbody.innerHTML = '<tr><td colspan="9" class="text-center py-4 text-muted">قانونی یافت نشد.</td></tr>';
            }
        });
    }
    loadRules();

    // 3. Load Mappings
    function loadMappings(brandId) {
        if (!brandId) return;
        const tbody = document.getElementById('tbodyMappings');
        tbody.innerHTML = '<tr><td colspan="6" class="text-center py-4"><span class="spinner-border spinner-border-sm"></span></td></tr>';

        fetch(`${API_URL}?action=get_mappings&brand_id=${brandId}`, {
            headers: { 'X-API-KEY': API_KEY }
        })
        .then(r => r.json())
        .then(data => {
            if (data.success && data.mappings && data.mappings.length > 0) {
                tbody.innerHTML = '';
                data.mappings.forEach(m => {
                    const isInherited = !!m.is_inherited;
                    const badgeType = isInherited
                        ? '<span class="badge bg-secondary ms-1" style="font-size:0.7rem;">پیش‌فرض عمومی</span>'
                        : '<span class="badge bg-success ms-1" style="font-size:0.7rem;">اختصاصی برند</span>';

                    let actionsHtml = '';
                    if (isInherited) {
                        actionsHtml = `
                            <button type="button" class="btn btn-sm btn-outline-primary btn-edit-mapping" data-map='${JSON.stringify(m).replace(/'/g, "&apos;")}' title="شخصی‌سازی برای این برند">
                                <i class="bi bi-pencil-square me-1"></i>شخصی‌سازی
                            </button>
                        `;
                    } else {
                        actionsHtml = `
                            <div class="btn-group btn-group-sm">
                                <button type="button" class="btn btn-outline-primary btn-edit-mapping" data-map='${JSON.stringify(m).replace(/'/g, "&apos;")}' title="ویرایش">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <button type="button" class="btn btn-outline-danger btn-delete-mapping" data-id="${m.id}" data-term="${m.supplier_term}" title="حذف">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </div>
                        `;
                    }

                    tbody.innerHTML += `
                        <tr>
                            <td>
                                <span class="badge bg-light text-dark border fs-6">${m.supplier_term}</span>
                                ${badgeType}
                            </td>
                            <td><b>${m.pachin_suffix ? m.pachin_suffix : '<i class="text-muted">(بدون پسوند)</i>'}</b></td>
                            <td><span class="badge bg-secondary">${m.age_group || '-'}</span></td>
                            <td>${m.size_min || '-'}</td>
                            <td>${m.size_max || '-'}</td>
                            <td class="text-center">${actionsHtml}</td>
                        </tr>
                    `;
                });
            } else {
                tbody.innerHTML = '<tr><td colspan="6" class="text-center py-4 text-muted">نگاشتی برای این برند ثبت نشده است.</td></tr>';
            }
        });
    }

    document.getElementById('filterMappingBrand').addEventListener('change', e => {
        loadMappings(e.target.value);
    });

    // Delegate Edit and Delete Mappings
    document.getElementById('tbodyMappings').addEventListener('click', function(e) {
        // Edit / Customize button
        const editBtn = e.target.closest('.btn-edit-mapping');
        if (editBtn) {
            const m = JSON.parse(editBtn.getAttribute('data-map'));
            const curBrand = document.getElementById('filterMappingBrand').value;
            
            document.getElementById('formNewMapping').reset();
            document.getElementById('mapBrandSelect').value = curBrand || m.brand_id;
            document.getElementById('mapSupplierTerm').value = m.supplier_term || '';
            document.getElementById('mapPachinSuffix').value = m.pachin_suffix || '';
            document.getElementById('mapAgeGroup').value = m.age_group || 'بزرگسال';
            document.getElementById('mapSizeMin').value = m.size_min || '';
            document.getElementById('mapSizeMax').value = m.size_max || '';

            if (m.is_inherited) {
                document.getElementById('mapId').value = ''; // new record override for this brand
                document.getElementById('mappingModalTitle').textContent = `شخصی‌سازی «${m.supplier_term}» برای این برند`;
            } else {
                document.getElementById('mapId').value = m.id;
                document.getElementById('mappingModalTitle').textContent = `ویرایش نگاشت «${m.supplier_term}»`;
            }
            newMappingModal.show();
            return;
        }

        // Delete button
        const deleteBtn = e.target.closest('.btn-delete-mapping');
        if (deleteBtn) {
            const id = deleteBtn.getAttribute('data-id');
            const term = deleteBtn.getAttribute('data-term');
            if (confirm(`آیا از حذف نگاشت واژه «${term}» برای این برند اطمینان دارید؟`)) {
                fetch(API_URL, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-API-KEY': API_KEY },
                    body: JSON.stringify({ action: 'delete_mapping', id: id })
                })
                .then(r => r.json())
                .then(res => {
                    if (res.success) {
                        showMsg(`نگاشت «${term}» با موفقیت حذف شد.`);
                        const curBrand = document.getElementById('filterMappingBrand').value;
                        loadMappings(curBrand);
                    } else {
                        alert(res.error || 'خطا در حذف نگاشت.');
                    }
                })
                .catch(() => {
                    alert('خطا در برقراری ارتباط با سرور.');
                });
            }
        }
    });

    // 4. Load Overrides
    function loadOverrides(brandId) {
        if (!brandId) return;
        const tbody = document.getElementById('tbodyOverrides');
        tbody.innerHTML = '<tr><td colspan="5" class="text-center py-4"><span class="spinner-border spinner-border-sm"></span></td></tr>';

        fetch(`${API_URL}?action=get_mappings&brand_id=${brandId}`, {
            headers: { 'X-API-KEY': API_KEY }
        })
        .then(r => r.json())
        .then(data => {
            if (data.success && data.overrides && data.overrides.length > 0) {
                tbody.innerHTML = '';
                data.overrides.forEach(ov => {
                    const sizesStr = (ov.size_filter_array || []).join(', ');
                    tbody.innerHTML += `
                        <tr>
                            <td><b class="text-primary">${ov.model_name}</b></td>
                            <td><span class="badge bg-light text-dark border">${ov.supplier_term}</span></td>
                            <td><code>${sizesStr || '-'}</code></td>
                            <td><span class="badge bg-info text-dark">${ov.conflict_resolution}</span></td>
                            <td><small class="text-muted">${ov.updated_at || ov.created_at}</small></td>
                        </tr>
                    `;
                });
            } else {
                tbody.innerHTML = '<tr><td colspan="5" class="text-center py-4 text-muted">هنوز هیچ اورراید سایزی برای این برند ثبت نشده است (در مرحله ۳ هنگام تایید ذخیره می‌شود).</td></tr>';
            }
        });
    }

    document.getElementById('filterOverrideBrand').addEventListener('change', e => {
        loadOverrides(e.target.value);
    });

    // Open Modals
    document.getElementById('btnOpenNewRuleModal').addEventListener('click', () => newRuleModal.show());
    document.getElementById('btnOpenNewMappingModal').addEventListener('click', () => {
        document.getElementById('formNewMapping').reset();
        document.getElementById('mapId').value = '';
        document.getElementById('mappingModalTitle').textContent = 'تعریف نگاشت واژه تامین‌کننده';
        const curBrand = document.getElementById('filterMappingBrand').value;
        if (curBrand) document.getElementById('mapBrandSelect').value = curBrand;
        newMappingModal.show();
    });

    // Save Rule Form
    document.getElementById('formNewRule').addEventListener('submit', function(e) {
        e.preventDefault();
        const payload = {
            category_id: document.getElementById('ruleCategory').value || null,
            brand_id: document.getElementById('ruleBrand').value || null,
            pricing_model: document.getElementById('rulePricingModel').value,
            default_profit_percent: document.getElementById('ruleProfit').value,
            price_unit: document.getElementById('ruleUnit').value,
            rounding_rule: document.getElementById('ruleRounding').value,
            notes: document.getElementById('ruleNotes').value
        };

        fetch(API_URL, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-API-KEY': API_KEY },
            body: JSON.stringify({ action: 'save_rule', rule: payload })
        })
        .then(r => r.json())
        .then(res => {
            if (res.success) {
                newRuleModal.hide();
                showMsg('قانون قیمت‌گذاری جدید با موفقیت ذخیره شد.');
                loadRules();
            } else {
                alert(res.error || 'خطا در ذخیره');
            }
        });
    });

    // Save Mapping Form
    document.getElementById('formNewMapping').addEventListener('submit', function(e) {
        e.preventDefault();
        const brandId = document.getElementById('mapBrandSelect').value;
        const mapId = document.getElementById('mapId').value;
        const payload = {
            id: mapId ? parseInt(mapId) : null,
            brand_id: brandId,
            supplier_term: document.getElementById('mapSupplierTerm').value.trim(),
            pachin_suffix: document.getElementById('mapPachinSuffix').value.trim(),
            age_group: document.getElementById('mapAgeGroup').value,
            size_min: document.getElementById('mapSizeMin').value || null,
            size_max: document.getElementById('mapSizeMax').value || null
        };

        fetch(API_URL, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-API-KEY': API_KEY },
            body: JSON.stringify({ action: 'save_mapping', mapping: payload })
        })
        .then(r => r.json())
        .then(res => {
            if (res.success) {
                newMappingModal.hide();
                showMsg('نگاشت با موفقیت ذخیره شد.');
                document.getElementById('filterMappingBrand').value = brandId;
                loadMappings(brandId);
            } else {
                alert(res.error || 'خطا در ذخیره');
            }
        });
    });
});
</script>

<?php require_once 'includes/footer.php'; ?>
