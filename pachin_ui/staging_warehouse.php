<?php
$page_title = "انبار مجازی کنارگذاری (سبد ارسال)";
require_once 'includes/header.php';

if (!isset($_SESSION['user_id'])) {
    echo '<div class="container my-5"><div class="alert alert-danger">لطفاً ابتدا وارد سیستم شوید.</div></div>';
    require_once 'includes/footer.php';
    exit();
}

$current_user_id = (int) ($_SESSION['user_id'] ?? 0);
$current_username = $_SESSION['username'] ?? '';
$current_user_role = $_SESSION['user_role'] ?? '';
$eff_perms = $_SESSION['user_permissions'] ?? [];
$is_eff_admin = ($current_user_role === 'admin');
$is_sandbox_mode = !empty($_SESSION['oms_sandbox_mode']);

$can_view = $is_eff_admin || pachin_has_effective_permission(
    'staging_warehouse',
    ['oms_hub', 'oms_station_1', 'oms_station_2', 'warehouse_management', 'warehouse_transfers'],
    $eff_perms,
    $current_user_role
);
if (!$can_view) {
    echo '<div class="container my-5"><div class="alert alert-danger"><i class="bi bi-shield-x"></i> شما مجوز مشاهده انبار مجازی کنارگذاری را ندارید.</div></div>';
    require_once 'includes/footer.php';
    exit();
}

$can_manage_staging = $is_eff_admin || pachin_has_effective_permission(
    'warehouse_management',
    ['warehouse_manage'],
    $eff_perms,
    $current_user_role
);
?>
<link rel="stylesheet" href="assets/css/persian-datepicker.min.css">
<script src="assets/js/persian-date.min.js"></script>
<script src="assets/js/persian-datepicker.min.js"></script>
<script src="assets/js/oms_jalali.js?v=<?= @filemtime(__DIR__ . '/assets/js/oms_jalali.js') ?: 1; ?>"></script>

<style>
    .stg-shell { max-width: 1400px; margin: 0 auto; }
    .stg-header-card {
        background: var(--oms-surface);
        border: 1px solid var(--oms-border);
        border-radius: 18px;
        padding: 1.1rem 1.35rem;
        box-shadow: var(--card-shadow);
    }
    .stg-kpi-card {
        background: var(--oms-surface);
        border: 1px solid var(--oms-border);
        border-radius: 16px;
        padding: 1rem 1.15rem;
        box-shadow: var(--card-shadow);
        height: 100%;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 0.9rem;
        transition: transform 0.15s ease, box-shadow 0.15s ease;
    }
    .stg-kpi-card.is-clickable { cursor: pointer; }
    .stg-kpi-card.is-clickable:hover {
        transform: translateY(-2px);
        box-shadow: var(--card-shadow-hover);
    }
    .stg-kpi-danger {
        background: linear-gradient(135deg, rgba(225, 29, 72, 0.12) 0%, rgba(239, 68, 68, 0.05) 100%);
        border-color: rgba(225, 29, 72, 0.35);
    }
    .stg-kpi-icon {
        width: 48px;
        height: 48px;
        border-radius: 14px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.45rem;
        flex-shrink: 0;
    }
    .stg-panel {
        background: var(--oms-surface);
        border: 1px solid var(--oms-border);
        border-radius: 18px;
        box-shadow: var(--card-shadow);
        overflow: hidden;
    }
    .stg-tabs-bar {
        display: flex;
        flex-wrap: wrap;
        gap: 0.5rem;
        padding: 0.85rem 1.15rem;
        border-bottom: 1px solid var(--oms-border);
        background: var(--oms-surface-soft);
    }
    .stg-tab-btn {
        border: 1px solid transparent;
        background: transparent;
        color: var(--oms-text-secondary);
        font-weight: 700;
        font-size: 0.92rem;
        padding: 0.5rem 1rem;
        border-radius: 12px;
        display: inline-flex;
        align-items: center;
        gap: 0.45rem;
        cursor: pointer;
    }
    .stg-tab-btn:hover { background: var(--oms-surface); color: var(--oms-text); }
    .stg-tab-btn.active {
        background: var(--oms-accent-soft);
        color: var(--oms-accent-text);
        border-color: var(--oms-accent-border);
    }
    .stg-thumb {
        width: 46px;
        height: 46px;
        border-radius: 10px;
        object-fit: cover;
        border: 1px solid var(--oms-border);
        background: #fff;
        flex-shrink: 0;
    }
    .stg-row-stale {
        background-color: rgba(225, 29, 72, 0.06) !important;
    }
    body.dark .stg-row-stale {
        background-color: rgba(244, 63, 94, 0.13) !important;
    }
    .stg-toast-stack {
        position: fixed;
        bottom: 1.2rem;
        left: 1.2rem;
        z-index: 10950;
        display: flex;
        flex-direction: column;
        gap: 0.5rem;
        max-width: 380px;
    }
</style>

<div class="stg-shell">
    <!-- HEADER -->
    <div class="stg-header-card mb-3 d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <h4 class="mb-1 fw-bold d-flex align-items-center gap-2">
                <i class="bi bi-basket2-fill text-primary"></i>
                <span>انبار مجازی کنارگذاری (سبد ارسال)</span>
                <span class="badge bg-secondary-subtle text-secondary-emphasis border small fw-normal">غیرقابل فروش آنلاین • ایزوله از ATP</span>
            </h4>
            <div class="small text-muted">
                رهگیری لحظه‌ای جفت‌های جمع‌آوری‌شده در انتظار تحویل به پیک یا راننده اسنپ، تفکیک انبار مبدا (پاندا / پژواک)، هشدار کالاهای جامانده و کاردکس کامل ورود و خروج
            </div>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <button type="button" class="btn btn-sm btn-outline-secondary fw-bold" id="stgBtnRefresh">
                <i class="bi bi-arrow-clockwise"></i> بروزرسانی
            </button>
            <a href="operator_desk.php" class="btn btn-sm btn-primary fw-bold">
                <i class="bi bi-lightning-charge-fill"></i> میز کار اپراتور
            </a>
            <a href="warehouses.php" class="btn btn-sm btn-outline-primary fw-bold">
                <i class="bi bi-building-gear"></i> انبارهای فیزیکی
            </a>
        </div>
    </div>

    <?php if ($is_sandbox_mode): ?>
    <div class="alert border-2 border-warning shadow-sm mb-3 py-2 px-3 d-flex justify-content-between align-items-center flex-wrap gap-2" style="background:#fff7ed; color:#9a3412;">
        <div class="fw-bold small">
            <i class="bi bi-cone-striped text-warning fs-5 me-1"></i>
            حالت شبیه‌سازی فعال است (<code>dafeir_oms_sandbox</code>) — داده‌های این صفحه کاملاً ایزوله از سیستم واقعی هستند.
        </div>
        <form method="POST" action="sandbox_toggle.php" class="d-inline">
            <input type="hidden" name="enable" value="0">
            <input type="hidden" name="redirect" value="staging_warehouse.php">
            <button type="submit" class="btn btn-sm btn-dark fw-bold">خروج به سیستم واقعی</button>
        </form>
    </div>
    <?php endif; ?>

    <!-- TOP 4 KPI CARDS -->
    <div class="row g-3 mb-3">
        <div class="col-xl-3 col-md-6">
            <div class="stg-kpi-card">
                <div>
                    <div class="small text-muted fw-bold mb-1">موجودی فعلی در انبار واسط</div>
                    <div class="fs-3 fw-black" id="kpiTotalPairs">۰</div>
                    <div class="small text-muted">جفت آماده تحویل در سبد ارسال</div>
                </div>
                <div class="stg-kpi-icon bg-primary-subtle text-primary">
                    <i class="bi bi-box-seam-fill"></i>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="stg-kpi-card">
                <div>
                    <div class="small text-muted fw-bold mb-1">تفکیک اکسپرس / ارسال به انبار</div>
                    <div class="fs-5 fw-bold d-flex align-items-center gap-2">
                        <span class="badge bg-info-subtle text-info-emphasis border" id="kpiExpressPairs">اکسپرس: ۰</span>
                        <span class="badge bg-warning-subtle text-warning-emphasis border" id="kpiNormalPairs">Normal: ۰</span>
                    </div>
                    <div class="small text-muted mt-1" id="kpiManualSub">سایر/چندکاناله: ۰</div>
                </div>
                <div class="stg-kpi-icon bg-info-subtle text-info">
                    <i class="bi bi-diagram-3-fill"></i>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="stg-kpi-card">
                <div>
                    <div class="small text-muted fw-bold mb-1">ورودی و خروجی امروز</div>
                    <div class="fs-5 fw-bold d-flex align-items-center gap-2">
                        <span class="text-success" id="kpiTodayIn">+۰ ورودی</span>
                        <span class="text-muted">/</span>
                        <span class="text-primary" id="kpiTodayOut">-۰ خروجی</span>
                    </div>
                    <div class="small text-muted mt-1" id="kpiTodayBreakdown">تحویل: ۰ | برگشت: ۰</div>
                </div>
                <div class="stg-kpi-icon bg-success-subtle text-success">
                    <i class="bi bi-arrow-left-right"></i>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="stg-kpi-card stg-kpi-danger is-clickable" id="kpiStaleCard" title="کلیک برای فیلتر کالاهای جامانده">
                <div>
                    <div class="small fw-bold text-danger mb-1" id="kpiStaleTitle">کالاهای جامانده (بیش از ۲۴ ساعت)</div>
                    <div class="fs-3 fw-black text-danger" id="kpiStalePairs">۰</div>
                    <div class="small text-danger-emphasis">نیازمند پیگیری فوری تحویل یا کنسلی</div>
                </div>
                <div class="stg-kpi-icon bg-danger text-white">
                    <i class="bi bi-exclamation-triangle-fill"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- MAIN TABS SHELL -->
    <div class="stg-panel">
        <div class="stg-tabs-bar">
            <button type="button" class="stg-tab-btn active" data-stg-tab="inventory">
                <i class="bi bi-boxes"></i> موجودی فعلی داخل انبار واسط
                <span class="badge rounded-pill bg-primary" id="tabBadgeInventory">۰</span>
            </button>
            <button type="button" class="stg-tab-btn" data-stg-tab="movements">
                <i class="bi bi-journal-text"></i> کاردکس ورود و خروج
            </button>
            <button type="button" class="stg-tab-btn" data-stg-tab="settings">
                <i class="bi bi-sliders"></i> تنظیمات انبارهای واسط (آماده توسعه)
            </button>
        </div>

        <!-- TAB 1: CURRENT INVENTORY INSIDE STAGING -->
        <div class="p-3" id="stgTabInventory">
            <div class="row g-2 align-items-end mb-3">
                <div class="col-md-3">
                    <label class="form-label small fw-bold mb-1">انبار واسط</label>
                    <select class="form-select form-select-sm" id="invFilterWarehouse">
                        <option value="">همه انبارهای واسط</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold mb-1">نوع جریان</label>
                    <select class="form-select form-select-sm" id="invFilterFlow">
                        <option value="">همه</option>
                        <option value="EXPRESS">اکسپرس (EXPRESS)</option>
                        <option value="NORMAL">ارسال به انبار (NORMAL)</option>
                        <option value="MANUAL">چندکاناله (MANUAL)</option>
                        <option value="FBM">FBM</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-bold mb-1">جستجو (سفارش، SKU، U-ID، نام مدل یا مشتری)</label>
                    <input type="text" class="form-control form-control-sm" id="invFilterSearch" placeholder="مثلاً U-29 یا شماره سفارش...">
                </div>
                <div class="col-md-3 d-flex align-items-center justify-content-between gap-2">
                    <div class="form-check form-switch m-0">
                        <input class="form-check-input" type="checkbox" id="invFilterStaleOnly">
                        <label class="form-check-label small fw-bold text-danger" for="invFilterStaleOnly">فقط جامانده‌ها</label>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="invBtnResetFilters">پاک‌کردن فیلتر</button>
                </div>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>کالا</th>
                            <th>کد / برچسب</th>
                            <th>سفارش / مشتری</th>
                            <th>انبار مبدا</th>
                            <th>انبار واسط</th>
                            <th>زمان کنارگذاری و ماندگاری</th>
                        </tr>
                    </thead>
                    <tbody id="invTableBody">
                        <tr><td colspan="6" class="text-center text-muted py-4">در حال بارگذاری...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- TAB 2: MOVEMENTS KARDEX -->
        <div class="p-3 d-none" id="stgTabMovements">
            <div class="row g-2 align-items-end mb-3">
                <div class="col-md-2">
                    <label class="form-label small fw-bold mb-1">انبار واسط</label>
                    <select class="form-select form-select-sm" id="movFilterWarehouse">
                        <option value="">همه</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold mb-1">نوع حرکت</label>
                    <select class="form-select form-select-sm" id="movFilterType">
                        <option value="">همه</option>
                        <option value="STAGING_IN">ورود به سبد (IN)</option>
                        <option value="STAGING_OUT_HANDOVER">خروج تحویل پیک/راننده</option>
                        <option value="STAGING_RETURN_CANCEL">برگشت به مبدا (کنسلی)</option>
                        <option value="STAGING_RETURN_SUB">برگشت به مبدا (جایگزینی)</option>
                        <option value="STAGING_MANUAL_OUT">خروج دستی</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold mb-1">جریان</label>
                    <select class="form-select form-select-sm" id="movFilterFlow">
                        <option value="">همه</option>
                        <option value="EXPRESS">EXPRESS</option>
                        <option value="NORMAL">NORMAL</option>
                        <option value="MANUAL">MANUAL</option>
                        <option value="FBM">FBM</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold mb-1">از تاریخ (شمسی)</label>
                    <input type="text" class="form-control form-control-sm" id="movDateFromVis" placeholder="1405/09/01" autocomplete="off">
                    <input type="hidden" id="movDateFrom">
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold mb-1">تا تاریخ (شمسی)</label>
                    <input type="text" class="form-control form-control-sm" id="movDateToVis" placeholder="1405/09/30" autocomplete="off">
                    <input type="hidden" id="movDateTo">
                </div>
                <div class="col-md-2 d-flex gap-1">
                    <button type="button" class="btn btn-sm btn-primary flex-grow-1 fw-bold" id="movBtnSearch"><i class="bi bi-search"></i> فیلتر</button>
                    <button type="button" class="btn btn-sm btn-success fw-bold" id="movBtnExportCsv" title="خروجی اکسل / CSV"><i class="bi bi-file-earmark-spreadsheet"></i></button>
                </div>
                <div class="col-md-4">
                    <input type="text" class="form-control form-control-sm" id="movFilterSearch" placeholder="جستجو بر اساس SKU، سفارش، U-ID یا توضیحات...">
                </div>
                <div class="col-md-8 text-end small text-muted" id="movSummaryText"></div>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>زمان (شمسی)</th>
                            <th>نوع حرکت</th>
                            <th>انبار واسط / مبدا</th>
                            <th>کالا / سایز</th>
                            <th>کد واحد / سفارش</th>
                            <th>اپراتور و توضیحات</th>
                        </tr>
                    </thead>
                    <tbody id="movTableBody">
                        <tr><td colspan="6" class="text-center text-muted py-4">در حال بارگذاری...</td></tr>
                    </tbody>
                </table>
            </div>

            <div class="d-flex justify-content-between align-items-center mt-3 flex-wrap gap-2">
                <div class="small text-muted" id="movPageInfo"></div>
                <div class="btn-group btn-group-sm" id="movPagination"></div>
            </div>
        </div>

        <!-- TAB 3: SETTINGS & MULTI-STAGING MANAGEMENT -->
        <div class="p-3 d-none" id="stgTabSettings">
            <div class="row g-3">
                <div class="col-lg-6">
                    <div class="card h-100 border">
                        <div class="card-header fw-bold d-flex justify-content-between align-items-center">
                            <span><i class="bi bi-signpost-split text-primary"></i> مسیریابی انبارهای واسط</span>
                            <span class="badge bg-info-subtle text-info-emphasis border">آماده توسعه به ۲+ انبار</span>
                        </div>
                        <div class="card-body">
                            <form id="stgRoutingForm">
                                <div class="mb-3">
                                    <label class="form-label fw-bold small">انبار کنارگذاری پیش‌فرض (Default) *</label>
                                    <select class="form-select" id="cfgDefaultStg" <?= $can_manage_staging ? '' : 'disabled' ?>></select>
                                    <div class="form-text">اگر برای اکسپرس یا Normal انبار جداگانه انتخاب نشود، از این انبار استفاده می‌شود.</div>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-bold small">انبار اختصاصی سفارش‌های اکسپرس / چندکاناله (اختیاری)</label>
                                    <select class="form-select" id="cfgExpressStg" <?= $can_manage_staging ? '' : 'disabled' ?>></select>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-bold small">انبار اختصاصی ارسال به انبار اسنپ - Normal (اختیاری)</label>
                                    <select class="form-select" id="cfgNormalStg" <?= $can_manage_staging ? '' : 'disabled' ?>></select>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-bold small">ساعت هشدار کالای جامانده (Stale Warning Hours)</label>
                                    <input type="number" class="form-control" id="cfgStaleHours" min="1" max="720" value="24" <?= $can_manage_staging ? '' : 'disabled' ?>>
                                    <div class="form-text">کالاهایی که بیش از این مدت در سبد ارسال بمانند با هشدار قرمز نمایش داده می‌شوند.</div>
                                </div>
                                <?php if ($can_manage_staging): ?>
                                <button type="submit" class="btn btn-primary fw-bold" id="btnSaveRouting">
                                    <i class="bi bi-check2-circle"></i> ذخیره تنظیمات مسیریابی
                                </button>
                                <?php else: ?>
                                <div class="alert alert-secondary small mb-0">فقط مدیران سیستم یا مسئولان مدیریت انبارها مجاز به تغییر تنظیمات هستند.</div>
                                <?php endif; ?>
                            </form>
                        </div>
                    </div>
                </div>

                <div class="col-lg-6">
                    <div class="card h-100 border">
                        <div class="card-header fw-bold d-flex justify-content-between align-items-center">
                            <span><i class="bi bi-building-add text-success"></i> لیست انبارهای مجازی کنارگذاری</span>
                            <?php if ($can_manage_staging): ?>
                            <button type="button" class="btn btn-sm btn-success fw-bold" id="btnOpenNewStgModal">
                                <i class="bi bi-plus-circle"></i> افزودن انبار واسط جدید
                            </button>
                            <?php endif; ?>
                        </div>
                        <div class="card-body">
                            <div class="alert alert-info small py-2">
                                <i class="bi bi-shield-check"></i>
                                تمام انبارهای تعریف‌شده در این بخش دارای <code>is_staging = 1</code> و <code>is_sellable = 0</code> هستند و هرگز در موجودی قابل فروش سایت (WooCommerce)، اسنپ‌شاپ و برلیان محاسبه نمی‌شوند.
                            </div>
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th>کد</th>
                                            <th>نام انبار واسط</th>
                                            <th>موجودی فعلی</th>
                                            <th>وضعیت</th>
                                        </tr>
                                    </thead>
                                    <tbody id="cfgStgListBody"></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- MODAL: CREATE NEW VIRTUAL STAGING WAREHOUSE -->
<div class="modal fade" id="newStgModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <form id="newStgForm">
                <div class="modal-header bg-dark text-white">
                    <h5 class="modal-title fw-bold mb-0"><i class="bi bi-plus-circle text-success me-1"></i> تعریف انبار مجازی کنارگذاری جدید</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label fw-bold small">کد انبار (انگلیسی) *</label>
                        <input type="text" class="form-control dir-ltr text-uppercase" id="newStgCode" placeholder="STG-2" required pattern="[A-Za-z0-9_-]{2,30}">
                        <div class="form-text">مثال: <code>STG-2</code> یا <code>STG-NORMAL</code></div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label fw-bold small">نام فارسی انبار *</label>
                        <input type="text" class="form-control" id="newStgName" placeholder="مثلاً: قفسه ارسال به انبار اسنپ" required>
                    </div>
                    <div class="small text-muted">
                        مقادیر <code>is_staging = 1</code> و <code>is_sellable = 0</code> به‌صورت خودکار اعمال می‌شوند.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-success fw-bold" id="btnSubmitNewStg">ایجاد انبار واسط</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="stg-toast-stack" id="stgToastStack"></div>

<script>
(function () {
    'use strict';

    const CFG = {
        apiBase: <?= json_encode(rtrim(API_BASE_URL, '/')); ?>,
        apiKey: <?= json_encode(UI_API_KEY); ?>,
        sandboxMode: <?= $is_sandbox_mode ? 'true' : 'false'; ?>,
        canManage: <?= $can_manage_staging ? 'true' : 'false'; ?>,
    };

    const state = {
        activeTab: 'inventory',
        overview: null,
        movements: null,
        movPage: 1,
        searchTimer: null,
        lastMovementsItems: [],
    };

    const toFa = (v) => (window.OmsJalali ? window.OmsJalali.toFaDigits(String(v ?? '')) : String(v ?? ''));
    const fmtDate = (d) => (window.OmsJalali && d ? window.OmsJalali.formatDateTime(d) : (d || '—'));
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

    function toast(msg, type = 'success') {
        const stack = document.getElementById('stgToastStack');
        const el = document.createElement('div');
        const bg = type === 'danger' ? 'bg-danger text-white' : (type === 'warning' ? 'bg-warning text-dark' : 'bg-success text-white');
        el.className = `toast show align-items-center ${bg} border-0 shadow`;
        el.innerHTML = `<div class="d-flex"><div class="toast-body fw-bold small">${esc(msg)}</div><button type="button" class="btn-close ${type === 'warning' ? '' : 'btn-close-white'} me-2 m-auto"></button></div>`;
        el.querySelector('button').onclick = () => el.remove();
        stack.appendChild(el);
        setTimeout(() => { if (el.parentNode) el.remove(); }, 4500);
    }

    async function apiRequest(path, options = {}) {
        const headers = Object.assign({
            'X-API-KEY': CFG.apiKey,
            'Content-Type': 'application/json',
        }, options.headers || {});
        if (CFG.sandboxMode) {
            headers['X-OMS-SANDBOX'] = '1';
        }
        const res = await fetch(`${CFG.apiBase}${path}`, Object.assign({}, options, { headers, credentials: 'include' }));
        const data = await res.json().catch(() => ({}));
        if (!res.ok || data.success === false) {
            throw new Error(data.message || data.error || `HTTP ${res.status}`);
        }
        return data;
    }

    function flowBadge(flow) {
        const f = String(flow || 'EXPRESS').toUpperCase();
        if (f === 'NORMAL') return '<span class="badge bg-warning-subtle text-warning-emphasis border">ارسال به انبار (Normal)</span>';
        if (f === 'MANUAL') return '<span class="badge bg-purple-subtle text-primary border">چندکاناله / دستی</span>';
        if (f === 'FBM') return '<span class="badge bg-secondary-subtle text-secondary-emphasis border">FBM</span>';
        return '<span class="badge bg-info-subtle text-info-emphasis border">اکسپرس (Express)</span>';
    }

    function movementBadge(mtype) {
        switch (String(mtype || '')) {
            case 'STAGING_IN':
                return '<span class="badge bg-success"><i class="bi bi-box-arrow-in-down"></i> ورود به سبد ارسال</span>';
            case 'STAGING_OUT_HANDOVER':
                return '<span class="badge bg-primary"><i class="bi bi-truck"></i> خروج (تحویل پیک/راننده)</span>';
            case 'STAGING_RETURN_CANCEL':
                return '<span class="badge bg-danger"><i class="bi bi-arrow-return-right"></i> برگشت به مبدا (کنسلی)</span>';
            case 'STAGING_RETURN_SUB':
                return '<span class="badge bg-warning text-dark"><i class="bi bi-arrow-repeat"></i> برگشت به مبدا (جایگزینی)</span>';
            case 'STAGING_MANUAL_OUT':
                return '<span class="badge bg-secondary">خروج دستی</span>';
            default:
                return `<span class="badge bg-secondary">${esc(mtype)}</span>`;
        }
    }

    function formatAge(hours, isStale) {
        const h = Number(hours || 0);
        let label = '';
        if (h < 1) {
            label = `${toFa(Math.max(1, Math.round(h * 60)))} دقیقه`;
        } else if (h < 24) {
            label = `${toFa(h.toFixed(1).replace(/\.0$/, ''))} ساعت`;
        } else {
            const days = Math.floor(h / 24);
            const remH = Math.round(h % 24);
            label = `${toFa(days)} روز` + (remH > 0 ? ` و ${toFa(remH)} ساعت` : '');
        }
        return isStale
            ? `<span class="badge bg-danger"><i class="bi bi-exclamation-circle"></i> جامانده: ${label}</span>`
            : `<span class="badge bg-success-subtle text-success-emphasis border">${label}</span>`;
    }

    function populateWarehouseDropdowns(warehouses, routing) {
        const filterOpts = ['<option value="">همه انبارهای واسط</option>'];
        const reqOpts = [];
        const optOpts = ['<option value="">استفاده از انبار پیش‌فرض</option>'];
        warehouses.forEach(w => {
            const label = `${esc(w.name)} (${esc(w.code)})`;
            filterOpts.push(`<option value="${w.id}">${label}</option>`);
            reqOpts.push(`<option value="${w.id}">${label}</option>`);
            optOpts.push(`<option value="${w.id}">${label}</option>`);
        });

        ['invFilterWarehouse', 'movFilterWarehouse'].forEach(id => {
            const sel = document.getElementById(id);
            const prev = sel.value;
            sel.innerHTML = filterOpts.join('');
            if (prev) sel.value = prev;
        });

        const defSel = document.getElementById('cfgDefaultStg');
        const expSel = document.getElementById('cfgExpressStg');
        const normSel = document.getElementById('cfgNormalStg');
        defSel.innerHTML = reqOpts.join('');
        expSel.innerHTML = optOpts.join('');
        normSel.innerHTML = optOpts.join('');

        if (routing) {
            defSel.value = String(routing.default_staging_location_id || '');
            expSel.value = routing.express_staging_location_id ? String(routing.express_staging_location_id) : '';
            normSel.value = routing.normal_staging_location_id ? String(routing.normal_staging_location_id) : '';
            document.getElementById('cfgStaleHours').value = String(routing.stale_warning_hours || 24);
        }

        const listBody = document.getElementById('cfgStgListBody');
        listBody.innerHTML = warehouses.map(w => `
            <tr>
                <td><code class="fw-bold">${esc(w.code)}</code></td>
                <td class="fw-bold">${esc(w.name)}</td>
                <td><span class="badge bg-primary">${toFa(w.active_units_count)} جفت</span></td>
                <td>${w.is_active ? '<span class="badge bg-success-subtle text-success-emphasis border">فعال (غیرقابل فروش)</span>' : '<span class="badge bg-secondary">غیرفعال</span>'}</td>
            </tr>
        `).join('') || '<tr><td colspan="4" class="text-center text-muted py-3">موردی یافت نشد</td></tr>';
    }

    async function loadOverview() {
        const qs = new URLSearchParams({ action: 'overview' });
        const sloc = document.getElementById('invFilterWarehouse').value;
        const flow = document.getElementById('invFilterFlow').value;
        const q = document.getElementById('invFilterSearch').value.trim();
        const staleOnly = document.getElementById('invFilterStaleOnly').checked;
        if (sloc) qs.set('staging_location_id', sloc);
        if (flow) qs.set('flow_type', flow);
        if (q) qs.set('q', q);
        if (staleOnly) qs.set('stale_only', '1');

        const data = await apiRequest(`/oms/staging_warehouse.php?${qs.toString()}`);
        state.overview = data;

        const kpi = data.kpi || {};
        const routing = data.staging_routing || {};
        const staleH = routing.stale_warning_hours || 24;

        document.getElementById('kpiTotalPairs').textContent = toFa(kpi.total_pairs ?? 0);
        document.getElementById('tabBadgeInventory').textContent = toFa(kpi.total_pairs ?? 0);
        document.getElementById('kpiExpressPairs').textContent = `اکسپرس: ${toFa(kpi.express_pairs ?? 0)}`;
        document.getElementById('kpiNormalPairs').textContent = `Normal: ${toFa(kpi.normal_pairs ?? 0)}`;
        document.getElementById('kpiManualSub').textContent = `چندکاناله/دستی: ${toFa(kpi.manual_pairs ?? 0)}`;
        document.getElementById('kpiTodayIn').textContent = `+${toFa(kpi.today_in ?? 0)} ورودی`;
        document.getElementById('kpiTodayOut').textContent = `-${toFa(kpi.today_out ?? 0)} خروجی`;
        document.getElementById('kpiTodayBreakdown').textContent = `تحویل: ${toFa(kpi.today_handover ?? 0)} | برگشت: ${toFa(kpi.today_returned ?? 0)}`;
        document.getElementById('kpiStaleTitle').textContent = `کالاهای جامانده (بیش از ${toFa(staleH)} ساعت)`;
        document.getElementById('kpiStalePairs').textContent = toFa(kpi.stale_pairs ?? 0);

        populateWarehouseDropdowns(data.staging_warehouses || [], routing);
        renderInventoryTable(data.items || []);
    }

    function renderInventoryTable(items) {
        const tbody = document.getElementById('invTableBody');
        if (!items.length) {
            tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">در حال حاضر هیچ کالایی با این فیلتر داخل انبار کنارگذاری نیست.</td></tr>';
            return;
        }
        tbody.innerHTML = items.map(it => {
            const img = it.image_url ? `<img src="${esc(it.image_url)}" class="stg-thumb" alt="">` : '<div class="stg-thumb d-flex align-items-center justify-content-center text-muted"><i class="bi bi-image"></i></div>';
            const srcBadge = it.source_location_name
                ? `<span class="badge bg-light text-dark border">${esc(it.source_location_name)}</span>`
                : `<span class="badge bg-light text-dark border">${esc(it.source_location_code || 'W1')}</span>`;
            const stgBadge = `<span class="badge bg-primary-subtle text-primary-emphasis border">${esc(it.staging_location_name || it.staging_location_code)}</span>`;
            return `
                <tr class="${it.is_stale ? 'stg-row-stale' : ''}">
                    <td>
                        <div class="d-flex align-items-center gap-2">
                            ${img}
                            <div>
                                <div class="fw-bold small">${esc(it.full_name || it.effective_sku)}</div>
                                <div class="small text-muted">سایز: <strong>${esc(toFa(it.size || '—'))}</strong> ${it.color_name ? `• ${esc(it.color_name)}` : ''}</div>
                            </div>
                        </div>
                    </td>
                    <td>
                        <div><code class="fw-bold text-primary">${esc(it.unit_barcode)}</code></div>
                        <div class="small text-muted dir-ltr text-end">${esc(it.effective_sku)}</div>
                    </td>
                    <td>
                        <div class="fw-bold small">#${esc(it.order_number || '—')}</div>
                        <div class="small text-muted">${esc(it.customer_name || '—')} • ${esc(it.channel_label || '')}</div>
                        <div class="mt-1">${flowBadge(it.flow_type)}</div>
                    </td>
                    <td>${srcBadge}</td>
                    <td>${stgBadge}</td>
                    <td>
                        <div class="small text-muted mb-1">${esc(fmtDate(it.staged_at))}</div>
                        <div>${formatAge(it.age_hours, it.is_stale)}</div>
                    </td>
                </tr>
            `;
        }).join('');
    }

    async function loadMovements(page = 1) {
        state.movPage = page;
        const qs = new URLSearchParams({ action: 'movements', page: String(page), limit: '40' });
        const sloc = document.getElementById('movFilterWarehouse').value;
        const mtype = document.getElementById('movFilterType').value;
        const flow = document.getElementById('movFilterFlow').value;
        const dFrom = document.getElementById('movDateFrom').value;
        const dTo = document.getElementById('movDateTo').value;
        const q = document.getElementById('movFilterSearch').value.trim();

        if (sloc) qs.set('staging_location_id', sloc);
        if (mtype) qs.set('movement_type', mtype);
        if (flow) qs.set('flow_type', flow);
        if (dFrom) qs.set('date_from', dFrom);
        if (dTo) qs.set('date_to', dTo);
        if (q) qs.set('q', q);

        const data = await apiRequest(`/oms/staging_warehouse.php?${qs.toString()}`);
        state.movements = data;
        state.lastMovementsItems = data.items || [];
        renderMovementsTable(data.items || [], data.total || 0, data.page || 1, data.total_pages || 1);
    }

    function renderMovementsTable(items, total, page, totalPages) {
        const tbody = document.getElementById('movTableBody');
        document.getElementById('movSummaryText').textContent = `مجموع رکوردها: ${toFa(total)}`;
        document.getElementById('movPageInfo').textContent = `صفحه ${toFa(page)} از ${toFa(totalPages)}`;

        if (!items.length) {
            tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">حرکتی با این فیلتر یافت نشد.</td></tr>';
        } else {
            tbody.innerHTML = items.map(m => `
                <tr>
                    <td class="small">${esc(fmtDate(m.created_at))}</td>
                    <td>
                        <div>${movementBadge(m.movement_type)}</div>
                        <div class="mt-1">${flowBadge(m.flow_type)}</div>
                    </td>
                    <td>
                        <div class="small fw-bold">${esc(m.staging_location_name || m.staging_location_code || '')}</div>
                        <div class="small text-muted">مبدا: ${esc(m.source_location_name || m.source_location_code || '—')}</div>
                    </td>
                    <td>
                        <div class="fw-bold small">${esc(m.product_name || m.sku)}</div>
                        <div class="small text-muted">${esc(m.sku)} ${m.size ? `• سایز ${esc(toFa(m.size))}` : ''}</div>
                    </td>
                    <td>
                        <div>${m.unit_barcode ? `<code class="fw-bold">${esc(m.unit_barcode)}</code>` : '—'}</div>
                        <div class="small text-muted">#${esc(m.order_number || '—')}</div>
                    </td>
                    <td>
                        <div class="small fw-bold">${esc(m.actor_username || 'سیستم')}</div>
                        <div class="small text-muted">${esc(m.note || '')}</div>
                    </td>
                </tr>
            `).join('');
        }

        const pag = document.getElementById('movPagination');
        let btns = '';
        if (totalPages > 1) {
            btns += `<button type="button" class="btn btn-outline-secondary" ${page <= 1 ? 'disabled' : ''} data-page="${page - 1}">قبلی</button>`;
            btns += `<button type="button" class="btn btn-outline-secondary" ${page >= totalPages ? 'disabled' : ''} data-page="${page + 1}">بعدی</button>`;
        }
        pag.innerHTML = btns;
        pag.querySelectorAll('button[data-page]').forEach(b => {
            b.onclick = () => loadMovements(Number(b.dataset.page)).catch(e => toast(e.message, 'danger'));
        });
    }

    function exportMovementsCsv() {
        const items = state.lastMovementsItems || [];
        if (!items.length) {
            toast('رکوردی برای خروجی گرفتن وجود ندارد.', 'warning');
            return;
        }
        const headers = ['ID', 'تاریخ شمسی', 'نوع حرکت', 'جریان', 'انبار واسط', 'انبار مبدا', 'شناسه واحد', 'سفارش', 'SKU', 'نام کالا', 'سایز', 'تعداد', 'اپراتور', 'توضیحات'];
        const rows = items.map(m => [
            m.id,
            fmtDate(m.created_at),
            m.movement_type,
            m.flow_type,
            m.staging_location_name || m.staging_location_code || '',
            m.source_location_name || m.source_location_code || '',
            m.unit_barcode || '',
            m.order_number || '',
            m.sku || '',
            m.product_name || '',
            m.size || '',
            m.quantity || 1,
            m.actor_username || 'SYSTEM',
            m.note || ''
        ]);
        const escCsv = (v) => '"' + String(v ?? '').replace(/"/g, '""') + '"';
        const csv = '\uFEFF' + [headers.map(escCsv).join(','), ...rows.map(r => r.map(escCsv).join(','))].join('\r\n');
        const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `staging-kardex-${new Date().toISOString().slice(0, 10)}.csv`;
        document.body.appendChild(a);
        a.click();
        a.remove();
        URL.revokeObjectURL(url);
    }

    function switchTab(tab) {
        state.activeTab = tab;
        document.querySelectorAll('[data-stg-tab]').forEach(btn => {
            btn.classList.toggle('active', btn.dataset.stgTab === tab);
        });
        document.getElementById('stgTabInventory').classList.toggle('d-none', tab !== 'inventory');
        document.getElementById('stgTabMovements').classList.toggle('d-none', tab !== 'movements');
        document.getElementById('stgTabSettings').classList.toggle('d-none', tab !== 'settings');

        if (tab === 'movements' && !state.movements) {
            loadMovements(1).catch(e => toast(e.message, 'danger'));
        }
    }

    // Bind events
    document.querySelectorAll('[data-stg-tab]').forEach(btn => {
        btn.addEventListener('click', () => switchTab(btn.dataset.stgTab));
    });

    document.getElementById('kpiStaleCard').addEventListener('click', () => {
        switchTab('inventory');
        document.getElementById('invFilterStaleOnly').checked = true;
        loadOverview().catch(e => toast(e.message, 'danger'));
    });

    document.getElementById('stgBtnRefresh').addEventListener('click', () => {
        loadOverview().catch(e => toast(e.message, 'danger'));
        if (state.activeTab === 'movements') {
            loadMovements(state.movPage).catch(e => toast(e.message, 'danger'));
        }
    });

    ['invFilterWarehouse', 'invFilterFlow', 'invFilterStaleOnly'].forEach(id => {
        document.getElementById(id).addEventListener('change', () => loadOverview().catch(e => toast(e.message, 'danger')));
    });

    document.getElementById('invFilterSearch').addEventListener('input', () => {
        clearTimeout(state.searchTimer);
        state.searchTimer = setTimeout(() => loadOverview().catch(e => toast(e.message, 'danger')), 280);
    });

    document.getElementById('invBtnResetFilters').addEventListener('click', () => {
        document.getElementById('invFilterWarehouse').value = '';
        document.getElementById('invFilterFlow').value = '';
        document.getElementById('invFilterSearch').value = '';
        document.getElementById('invFilterStaleOnly').checked = false;
        loadOverview().catch(e => toast(e.message, 'danger'));
    });

    document.getElementById('movBtnSearch').addEventListener('click', () => loadMovements(1).catch(e => toast(e.message, 'danger')));
    document.getElementById('movFilterSearch').addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            loadMovements(1).catch(err => toast(err.message, 'danger'));
        }
    });
    document.getElementById('movBtnExportCsv').addEventListener('click', exportMovementsCsv);

    if (CFG.canManage) {
        document.getElementById('stgRoutingForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                const payload = {
                    action: 'save_routing',
                    default_staging_location_id: Number(document.getElementById('cfgDefaultStg').value || 0),
                    express_staging_location_id: document.getElementById('cfgExpressStg').value ? Number(document.getElementById('cfgExpressStg').value) : null,
                    normal_staging_location_id: document.getElementById('cfgNormalStg').value ? Number(document.getElementById('cfgNormalStg').value) : null,
                    stale_warning_hours: Number(document.getElementById('cfgStaleHours').value || 24),
                };
                const res = await apiRequest('/oms/staging_warehouse.php?action=save_routing', {
                    method: 'POST',
                    body: JSON.stringify(payload),
                });
                toast(res.message || 'تنظیمات ذخیره شد.');
                loadOverview();
            } catch (err) {
                toast(err.message, 'danger');
            }
        });

        const modalEl = document.getElementById('newStgModal');
        const bsModal = new bootstrap.Modal(modalEl);
        document.getElementById('btnOpenNewStgModal').addEventListener('click', () => {
            document.getElementById('newStgCode').value = '';
            document.getElementById('newStgName').value = '';
            bsModal.show();
        });
        document.getElementById('newStgForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                const res = await apiRequest('/oms/staging_warehouse.php?action=create_staging_warehouse', {
                    method: 'POST',
                    body: JSON.stringify({
                        action: 'create_staging_warehouse',
                        code: document.getElementById('newStgCode').value.trim(),
                        name: document.getElementById('newStgName').value.trim(),
                    }),
                });
                toast(res.message || 'انبار واسط ایجاد شد.');
                bsModal.hide();
                loadOverview();
            } catch (err) {
                toast(err.message, 'danger');
            }
        });
    }

    if (window.OmsJalali) {
        window.OmsJalali.attachShamsiPicker('#movDateFromVis', '#movDateFrom');
        window.OmsJalali.attachShamsiPicker('#movDateToVis', '#movDateTo');
    }

    loadOverview().catch(e => toast(e.message, 'danger'));
})();
</script>

<?php require_once 'includes/footer.php'; ?>
