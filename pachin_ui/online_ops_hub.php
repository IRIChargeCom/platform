<?php
$page_title = "مرکز عملیات سفارشات آنلاین (WMS Hub)";
require_once 'includes/header.php';

$current_user_id = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
$current_username = $_SESSION['username'] ?? '';
$current_user_role = $_SESSION['user_role'] ?? '';
$eff_perms = $_SESSION['user_permissions'] ?? [];
$eff_fields = $_SESSION['user_field_permissions'] ?? [];
$is_eff_admin = ($current_user_role === 'admin');
$can_st1 = pachin_has_effective_permission('oms_station_1', [], $eff_perms, $current_user_role);
$can_st2 = pachin_has_effective_permission('oms_station_2', ['oms_station_2_express_pop', 'oms_station_2_manual_order', 'oms_station_2_print'], $eff_perms, $current_user_role);
$can_st2_manual = pachin_has_effective_permission('oms_station_2_manual_order', ['oms_station_2'], $eff_perms, $current_user_role);
$can_st2_pop = pachin_has_effective_permission('oms_station_2_express_pop', ['oms_station_2'], $eff_perms, $current_user_role);
$can_st2_print = pachin_has_effective_permission('oms_station_2_print', ['oms_station_2'], $eff_perms, $current_user_role);
$can_st3 = pachin_has_effective_permission('oms_station_3', [], $eff_perms, $current_user_role);
$can_st4 = pachin_has_effective_permission('oms_station_4', [], $eff_perms, $current_user_role);
$can_wh_transfers = pachin_has_effective_permission('warehouse_transfers', ['stock_adjust', 'warehouse_management'], $eff_perms, $current_user_role);
$can_berelian = pachin_has_effective_permission('berelian_settlement', ['pezhvak_ledger', 'accounting_documents'], $eff_perms, $current_user_role);
$can_neg_stock = pachin_has_effective_permission('stock_adjust', ['warehouse_management'], $eff_perms, $current_user_role);
$can_dlq = ($can_st1 || $can_st4);
$is_manager_user = ($is_eff_admin || pachin_has_effective_permission('warehouse_management', ['stock_adjust'], $eff_perms, $current_user_role));

$show_prices = $is_eff_admin || (($eff_fields['show_prices'] ?? true) !== false);
$show_sales_source = $is_eff_admin || (($eff_fields['show_sales_source'] ?? true) !== false);
$show_customer_phone = $is_eff_admin || (($eff_fields['show_customer_phone'] ?? true) !== false);
$allow_wh_override = $is_eff_admin || (($eff_fields['allow_manual_warehouse_override'] ?? true) !== false);
$allow_free_sub = $is_eff_admin || (($eff_fields['allow_free_substitution'] ?? true) !== false);
$allow_no_barcode = $is_eff_admin || (($eff_fields['allow_without_barcode'] ?? true) !== false);

$default_station = $can_st1 ? 'normal' : ($can_st2 ? 'express' : ($can_st3 ? 'returns' : ($can_st4 ? 'claims' : 'express')));
$is_sandbox_mode = !empty($_SESSION['oms_sandbox_mode']);
?>

<style>
    .ops-hub-header {
        background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
        color: #f8fafc;
        border-radius: 16px;
        padding: 1rem 1.25rem;
        box-shadow: 0 10px 25px rgba(15, 23, 42, 0.18);
    }
    .ops-counter-pill {
        cursor: pointer;
        border-radius: 12px;
        padding: 0.55rem 0.9rem;
        background: rgba(255, 255, 255, 0.08);
        border: 1px solid rgba(255, 255, 255, 0.14);
        transition: transform 0.15s ease, background 0.15s ease;
    }
    .ops-counter-pill:hover {
        transform: translateY(-2px);
        background: rgba(255, 255, 255, 0.16);
    }
    @keyframes urgentPulse {
        0%, 100% { background-color: #dc2626; box-shadow: 0 0 0 0 rgba(220, 38, 38, 0.7); }
        50% { background-color: #991b1b; box-shadow: 0 0 24px 4px rgba(239, 68, 68, 0.65); }
    }
    .urgent-recall-banner {
        animation: urgentPulse 1.15s infinite;
        color: #fff;
        border-radius: 14px;
        cursor: pointer;
        border: 2px solid #fecaca;
    }
    .scanner-input-giant {
        font-size: 1.35rem;
        font-weight: 700;
        letter-spacing: 0.5px;
        padding: 0.85rem 1.1rem;
        border: 3px solid #2563eb;
        border-radius: 14px;
        background: #f8fafc;
        direction: ltr;
        text-align: center;
    }
    .scanner-input-giant:focus {
        box-shadow: 0 0 0 5px rgba(37, 99, 235, 0.25);
        background: #ffffff;
    }
    .station-tab-btn {
        border-radius: 12px;
        font-weight: 700;
        padding: 0.75rem 1.1rem;
    }
    .express-order-card-item {
        cursor: pointer;
        border-right: 5px solid transparent;
        transition: all 0.12s ease;
        color: #0f172a;
        background-color: #ffffff;
    }
    .express-order-card-item.is-canceled-order,
    .list-group-item.express-order-card-item.is-canceled-order {
        background-color: #fef2f2 !important;
        border-right: 5px solid #dc2626 !important;
    }
    .express-order-card-item.is-canceled-order .cancel-strike {
        text-decoration: line-through;
        text-decoration-color: #dc2626;
        text-decoration-thickness: 2px;
        color: #991b1b;
    }
    .s2-canceled-strike {
        text-decoration: line-through;
        text-decoration-color: #dc2626;
        text-decoration-thickness: 2px;
    }
    body.dark .express-order-card-item.is-canceled-order,
    body.dark .list-group-item.express-order-card-item.is-canceled-order {
        background-color: rgba(220, 38, 38, 0.16) !important;
        border-right-color: #ef4444 !important;
    }
    .express-order-card-item.active,
    .list-group-item.express-order-card-item.active {
        background-color: #dbeafe !important;
        color: #0f172a !important;
        border-color: #bfdbfe !important;
        border-right: 5px solid #1d4ed8 !important;
    }
    .express-order-card-item.active .text-muted,
    .express-order-card-item.active .text-secondary {
        color: #334155 !important;
    }
    body.dark .express-order-card-item {
        color: #e2e8f0;
        background-color: #1e293b;
    }
    body.dark .express-order-card-item.active,
    body.dark .list-group-item.express-order-card-item.active {
        background-color: #1e3a8a !important;
        color: #f8fafc !important;
        border-right-color: #60a5fa !important;
    }
    body.dark .express-order-card-item.active .text-muted,
    body.dark .express-order-card-item.active .text-secondary {
        color: #cbd5e1 !important;
    }
    .giant-size-badge {
        font-size: 2.5rem;
        font-weight: 900;
        padding: 0.35rem 1.35rem;
        border-radius: 16px;
        line-height: 1.1;
    }
    .fullscreen-flash-overlay {
        position: fixed;
        inset: 0;
        z-index: 9999;
        display: none;
        align-items: center;
        justify-content: center;
        padding: 1.5rem;
    }
    .fullscreen-flash-overlay.show {
        display: flex;
    }
    .fullscreen-flash-error {
        background: rgba(185, 28, 28, 0.96);
        color: #ffffff;
    }
    .fullscreen-flash-success {
        background: rgba(22, 163, 74, 0.28);
        pointer-events: none;
    }
    .kbd-hint {
        display: inline-block;
        padding: 0.15rem 0.45rem;
        font-size: 0.75rem;
        font-weight: 800;
        border-radius: 6px;
        background: rgba(0, 0, 0, 0.2);
        border: 1px solid rgba(255, 255, 255, 0.3);
        font-family: monospace;
    }
    .pachin-fast-search-menu,
    .pachin-fast-search-portal {
        position: fixed !important;
        z-index: 99999 !important;
        max-height: 320px;
        overflow-y: auto;
        box-shadow: 0 18px 42px rgba(15, 23, 42, 0.28);
        border: 1px solid #cbd5e1;
        border-radius: 10px;
        background: #ffffff;
        color: #0f172a;
    }
    body.dark .pachin-fast-search-portal {
        background: #1e293b;
        color: #f8fafc;
        border-color: #334155;
    }
    .pachin-fast-search-item {
        cursor: pointer;
    }
    .pachin-fast-search-item:hover {
        background: #eff6ff;
    }
    .ops-toast-stack {
        position: fixed;
        bottom: 1.25rem;
        left: 1.25rem;
        z-index: 1090;
        display: flex;
        flex-direction: column;
        gap: 0.5rem;
        max-width: 390px;
    }
</style>

<!-- Full-Screen Flash Overlay (Green Ding / Red Block + 3-Key Express Substitution) -->
<div id="opsFlashOverlay" class="fullscreen-flash-overlay" tabindex="-1">
    <div id="opsFlashContent" class="text-center w-100" style="max-width: 780px;"></div>
</div>

<!-- GLOBAL HUB HEADER (Always Visible) -->
<div class="ops-hub-header mb-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <h4 class="mb-1 fw-bold d-flex align-items-center gap-2" data-rbac-section="oms_hub_header">
                <i class="bi bi-upc-scan text-info"></i>
                <span>مرکز عملیات سفارشات آنلاین</span>
                <span class="badge bg-success-subtle text-success border border-success fs-6">Zero-Mouse WMS</span>
            </h4>
            <div class="small text-white-50">
                اسکنر همیشه فوکوس | ثبت آنی محلی (&lt;100ms) | همگام‌سازی غیرمسدودکننده از طریق Outbox
            </div>
        </div>

        <div class="d-flex flex-wrap gap-2 align-items-center oms-kpi-grid">
            <div class="ops-counter-pill" onclick="OpsHub.switchStation('<?= $can_st1 ? 'normal' : 'express' ?>')" title="پرش به صف بسته‌بندی">
                <div class="small text-white-50">آماده بسته‌بندی</div>
                <div class="fw-bold fs-5">
                    <span id="hdrPackTotal">0</span>
                    <?php if ($show_sales_source && $can_st1): ?>
                    <small class="fs-6 text-info fw-normal">(N:<span id="hdrPackNormal">0</span> | E:<span id="hdrPackExpress">0</span> | FBM:<span id="hdrPackFbm">0</span>)</small>
                    <?php endif; ?>
                </div>
            </div>

            <div class="ops-counter-pill" onclick="OpsHub.switchStation('<?= $can_st1 ? 'normal' : 'express' ?>')" title="پرش به تحویل">
                <div class="small text-white-50">آماده تحویل<?= $show_sales_source ? ' اسنپ/پیک' : ' پیک' ?></div>
                <div class="fw-bold fs-5 text-warning">
                    <span id="hdrHandoverTotal">0</span>
                    <?php if ($show_sales_source && $can_st1): ?>
                    <small class="fs-6 text-white-50 fw-normal">(N:<span id="hdrHandoverNormal">0</span> | E:<span id="hdrHandoverExpress">0</span>)</small>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($can_st3): ?>
            <div class="ops-counter-pill" onclick="OpsHub.switchStation('returns')" title="پرش به دریافت مرجوعی">
                <div class="small text-white-50">انتظار مرجوعی</div>
                <div class="fw-bold fs-5 text-light" id="hdrReturnExpected">0</div>
            </div>
            <?php endif; ?>

            <?php if ($can_st4): ?>
            <div class="ops-counter-pill" onclick="OpsHub.switchStation('claims')" title="تطبیق موجودی انبار اسنپ (FBS) و پرونده‌های خسارت">
                <div class="small text-white-50">آماده ثبت خسارت اسنپ</div>
                <div class="fw-bold fs-5 text-danger-emphasis">
                    <span id="hdrFbsReadyClaim">0</span>
                    <small class="fs-6 text-white-50 fw-normal">(<span id="hdrFbsModeBadge">حالت گزارش</span>)</small>
                </div>
            </div>
            <?php endif; ?>

            <div class="ops-counter-pill" onclick="OpsHub.switchStation('cancellations')" title="کنسلی‌های نزد اسنپ و پیگیری سفارش‌های لغوشده">
                <div class="small text-white-50">کنسلی‌های نزد اسنپ</div>
                <div class="fw-bold fs-5 text-warning">
                    <span id="hdrCanceledAtSnapp">0</span>
                    <small class="fs-6 text-white-50 fw-normal">(E:<span id="hdrCancelExpress">0</span> | N:<span id="hdrCancelNormal">0</span>)</small>
                </div>
            </div>

            <?php if ($can_dlq): ?>
            <button type="button" class="btn btn-outline-warning fw-bold position-relative px-3 py-2" id="btnOpenDlqModal">
                <i class="bi bi-bug-fill"></i> صف خطا (DLQ)
                <span class="badge bg-danger ms-1" id="hdrDlqCount">0</span>
            </button>
            <?php endif; ?>

            <?php if ($can_neg_stock): ?>
            <a href="products.php?negative_stock=1" class="btn btn-outline-danger fw-bold px-3 py-2">
                <i class="bi bi-exclamation-octagon"></i> موجودی منفی
            </a>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- RED FLASHING ALERT BANNER (requires_urgent_fbs_recall = 1 AND state = 'RETURNED_TO_SNAPP') -->
<div id="urgentRecallBanner" class="urgent-recall-banner p-3 mb-3 d-none" onclick="OpsHub.openUrgentRecallModal()">
    <div class="d-flex align-items-center justify-content-between gap-3">
        <div class="d-flex align-items-center gap-3">
            <i class="bi bi-exclamation-triangle-fill fs-2"></i>
            <div>
                <div class="fw-bold fs-5" id="urgentRecallBannerText">
                    هشدار فوری: 0 جفت کالای جایگزین‌شده به انبار اسنپ مرجوع شده است — فوری درخواست عودت از انبار اسنپ ثبت کنید تا با سایز اشتباه مجدداً فروخته نشود!
                </div>
                <small class="text-white-50">برای مشاهده جزئیات و ثبت عودت کلیک کنید</small>
            </div>
        </div>
        <span class="btn btn-light text-danger fw-bold px-3">مشاهده و ثبت عودت</span>
    </div>
</div>

<!-- URGENT EXPRESS POST-HANDOVER CANCELLATION BANNER -->
<div id="urgentExpressCancelBanner" class="urgent-recall-banner p-3 mb-3 d-none" onclick="OpsHub.switchStation('cancellations', 'EXPRESS_POST_HANDOVER')">
    <div class="d-flex align-items-center justify-content-between gap-3">
        <div class="d-flex align-items-center gap-3">
            <i class="bi bi-telephone-fill fs-2"></i>
            <div>
                <div class="fw-bold fs-5" id="urgentExpressCancelBannerText">
                    0 سفارش اکسپرس پس از تحویل به پیک لغو شده — نیاز به تماس فوری با مشتری
                </div>
                <small class="text-white-50">برای مشاهده شماره موبایل مشتری، ثبت تماس و پیگیری کلیک کنید</small>
            </div>
        </div>
        <span class="btn btn-light text-danger fw-bold px-3">پیگیری فوری</span>
    </div>
</div>

<?php if ($is_sandbox_mode): ?>
<div class="alert border-2 border-warning shadow-sm sticky-top mb-3 py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2" style="background:#fff7ed; color:#9a3412; border-color:#f97316 !important; z-index:1030;">
    <div class="fw-bold small">
        <i class="bi bi-cone-striped text-warning fs-5 me-1"></i>
        حالت شبیهسازی و آموزش فعال است — دیتابیس آزمایشی (<code>dafeir_oms_sandbox</code>) | هیچ تغییری روی فروش واقعی، اسنپ، سایت یا برلیان اعمال نمیشود. (کد تحویل پیک آزمایشی: <code>123456</code>)
    </div>
    <div class="d-flex flex-wrap align-items-center gap-1">
        <button type="button" class="btn btn-sm btn-warning fw-bold" id="sbBtnSeedScenarios">ساخت بسته سفارشهای فرضی</button>
        <div class="btn-group btn-group-sm">
            <button type="button" class="btn btn-primary fw-bold" id="sbBtnSpawnOrder">ورود ۱ سفارش جدید + فیش ۵۷mm</button>
            <button type="button" class="btn btn-primary dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown"></button>
            <ul class="dropdown-menu">
                <li><a class="dropdown-item" href="#" onclick="OpsHub.sandboxSpawnOrder('express'); return false;">اسنپ Express (POP: 123456)</a></li>
                <li><a class="dropdown-item" href="#" onclick="OpsHub.sandboxSpawnOrder('normal_early'); return false;">اسنپ Normal (پیش از بارکد ۲۴ ساعته)</a></li>
                <li><a class="dropdown-item" href="#" onclick="OpsHub.sandboxSpawnOrder('normal_ready'); return false;">اسنپ Normal (آماده چاپ BIXOLON)</a></li>
                <li><a class="dropdown-item" href="#" onclick="OpsHub.sandboxSpawnOrder('woo'); return false;">سفارش سایت ووکامرس</a></li>
            </ul>
        </div>
        <button type="button" class="btn btn-sm btn-outline-dark fw-bold" id="sbBtnUnlock24h">باز کردن بارکد ۲۴ ساعته</button>
        <button type="button" class="btn btn-sm btn-danger fw-bold" onclick="OpsHub.sandboxSimulateCancel('express')" title="شبیه‌سازی سفارش اکسپرس تحویل‌داده‌شده به پیک و سپس لغوشده در اسنپ">شبیه‌سازی کنسلی اکسپرس</button>
        <button type="button" class="btn btn-sm btn-outline-danger fw-bold" onclick="OpsHub.sandboxSimulateCancel('normal')" title="شبیه‌سازی سفارش عادی خارج‌شده (Gate Scan) و سپس لغوشده در اسنپ">شبیه‌سازی کنسلی عادی</button>
        <button type="button" class="btn btn-sm btn-outline-danger fw-bold" id="sbBtnInitReset">ریست محیط آموزش</button>
        <form method="POST" action="sandbox_toggle.php" class="d-inline">
            <input type="hidden" name="enable" value="0">
            <input type="hidden" name="redirect" value="online_ops_hub.php">
            <button type="submit" class="btn btn-sm btn-dark fw-bold">خروج به سیستم واقعی</button>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- STATION TABS -->
<div class="oms-station-tabs-bar mb-3">
    <div class="oms-station-tabs-scroll">
    <?php if ($can_st1): ?>
    <button type="button" class="btn btn-primary station-tab-btn" id="tabBtnNormal" data-rbac-section="oms_station_1" onclick="OpsHub.switchStation('normal')">
        <i class="bi bi-printer-fill"></i> ایستگاه ۱: تحویل Normal + چاپ BIXOLON
    </button>
    <?php endif; ?>
    <?php if ($can_st2): ?>
    <button type="button" class="btn <?= !$can_st1 ? 'btn-primary' : 'btn-outline-primary' ?> station-tab-btn" id="tabBtnExpress" data-rbac-section="oms_station_2" onclick="OpsHub.switchStation('express')">
        <i class="bi bi-lightning-charge-fill"></i> ایستگاه ۲: بسته‌بندی و تحویل پیک<?= $show_sales_source ? ' (Express / FBM / POP)' : ' (POP)' ?>
    </button>
    <?php endif; ?>
    <?php if ($can_st3): ?>
    <button type="button" class="btn btn-outline-primary station-tab-btn" id="tabBtnReturns" data-rbac-section="oms_station_3" onclick="OpsHub.switchStation('returns')">
        <i class="bi bi-arrow-return-left"></i> ایستگاه ۳: دریافت مرجوعی فیزیکی
    </button>
    <?php endif; ?>
    <?php if ($can_st4): ?>
    <button type="button" class="btn btn-outline-primary station-tab-btn" id="tabBtnClaims" data-rbac-section="oms_station_4" onclick="OpsHub.switchStation('claims')">
        <i class="bi bi-shield-exclamation"></i> ایستگاه ۴: تطبیق و خسارت اسنپ
    </button>
    <?php endif; ?>
    <button type="button" class="btn btn-outline-danger station-tab-btn position-relative" id="tabBtnCancellations" onclick="OpsHub.switchStation('cancellations')">
        <i class="bi bi-x-octagon-fill"></i> کنسلی‌ها و پیگیری اسنپ
        <span class="badge bg-danger ms-1 d-none" id="tabCancelBadge">0</span>
    </button>
    </div>
    <div class="ms-auto d-flex align-items-center gap-2 oms-hub-actions">
        <?php if (!$is_sandbox_mode && $is_manager_user): ?>
        <form method="POST" action="sandbox_toggle.php" class="d-inline">
            <input type="hidden" name="enable" value="1">
            <input type="hidden" name="redirect" value="online_ops_hub.php">
            <button type="submit" class="btn btn-sm btn-outline-warning text-dark fw-bold">
                <i class="bi bi-mortarboard-fill"></i> حالت آموزش (شبیهسازی)
            </button>
        </form>
        <?php endif; ?>
        <?php if ($can_wh_transfers): ?>
        <button type="button" class="btn btn-sm btn-outline-info fw-bold" id="btnOpenHubTransferModal">
            <i class="bi bi-arrow-left-right"></i> انتقال انبارها
        </button>
        <?php endif; ?>
        <?php if ($is_manager_user || $can_st2_print): ?>
        <button type="button" class="btn btn-sm btn-outline-primary fw-bold" id="btnOpenHubSettingsModal" data-rbac-section="oms_station_2_print">
            <i class="bi bi-sliders2"></i> تنظیمات فیلدها/چاپ
        </button>
        <?php endif; ?>
        <?php if ($can_berelian): ?>
        <a href="berelian_settlement.php" class="btn btn-sm btn-outline-dark fw-bold">
            <i class="bi bi-bank2"></i> تسویه برلیان و پژواک
        </a>
        <?php endif; ?>
        <span id="opsToastBox" class="badge bg-dark fs-6 py-2 px-3 d-none"></span>
    </div>
</div>

<!-- =========================================================================
     STATION 1: NORMAL HANDOVER + BIXOLON PRINT-CONFIRMED COMMIT
     ========================================================================= -->
<div id="stationNormal" class="station-pane">
    <div id="s1PanelTabsStrip" class="d-flex flex-wrap gap-2 mb-3"></div>
    <div class="card shadow-sm mb-3 border-0">
        <div class="card-body">
            <div class="row g-3 align-items-end">
                <div class="col-md-3">
                    <label class="form-label fw-bold small">پنل فروشنده اسنپ</label>
                    <select id="s1VendorSelect" class="form-select fw-bold"></select>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold small">حالت اسکن</label>
                    <select id="s1ScanMode" class="form-select">
                        <option value="AUTO">خودکار (اولویت تعهد سفارش)</option>
                        <option value="COMMITMENT">فقط تعهد سفارش (COMMITMENT)</option>
                        <option value="CONSIGNMENT">ارسال امانی (CONSIGNMENT)</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small">تعداد / جمع آماده</label>
                    <div class="d-flex justify-content-between small fw-bold mb-1">
                        <span>تعهد: <span id="s1CommStats" class="text-primary">0/0</span></span>
                        <span>امانی: <span id="s1ConsStats" class="text-info">0/0</span></span>
                    </div>
                    <div class="progress" style="height: 22px;">
                        <div id="s1ProgressBar" class="progress-bar bg-success fw-bold" style="width: 0%">0 / 0</div>
                    </div>
                </div>
                <div class="col-md-4 d-flex flex-column gap-2">
                    <button type="button" class="btn btn-primary fw-bold w-100" id="s1BtnOpenRtsCreate" data-bs-toggle="tooltip" title="مرحله اول: انتخاب تاریخ تحویل (امروز/فردا) و نوع خودرو برای ثبت محموله آماده ارسال در اسنپ">
                        <i class="bi bi-box2-heart"></i> ساخت محموله (RTS)
                        <span class="badge bg-light text-primary ms-1" id="s1RtsReadyBadge">0</span>
                    </button>
                    <button type="button" class="btn btn-success fw-bold w-100" id="s1BtnOpenGateScan" data-bs-toggle="tooltip" title="مرحله دوم: اسکن مجدد بارکد روی هر جعبه هنگام تحویل فیزیکی به راننده و ثبت ساعت خروج">
                        <i class="bi bi-upc-scan"></i> اسکن خروج و تحویل نهایی
                        <span class="badge bg-light text-success ms-1" id="s1GatePendingBadge">0</span>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Scan-to-Print Box -->
    <div class="card shadow-sm mb-3 border-primary">
        <div class="card-body">
            <div class="row g-3 align-items-center">
                <div class="col-lg-7">
                    <label class="form-label fw-bold text-primary"><i class="bi bi-upc-scan"></i> اسکن بارکد جعبه یا جستجوی سریع (نام مدل / رنگ / سایز / SKU)</label>
                    <div class="position-relative">
                        <div class="input-group">
                            <input type="text" id="s1BarcodeInput" class="form-control scanner-input-giant" placeholder="بارکد جعبه را اسکن کنید یا نام کالا را جستجو کنید..." autocomplete="off">
                            <button type="button" class="btn btn-outline-primary fw-bold" id="s1BtnNoBarcodeStage" data-bs-toggle="tooltip" title="کنارگذاری ۲۴ ساعته قبل از صدور بارکد اسنپ">
                                <i class="bi bi-box-seam"></i> کنار گذاشته شد (بدون بارکد)
                            </button>
                            <button type="button" class="btn btn-primary fw-bold" id="s1BtnNoBarcodePrint" data-bs-toggle="tooltip" title="ثبت و چاپ مستقیم ردیف انتخاب‌شده بدون اسکن بارکد داخلی">
                                <i class="bi bi-hand-index-thumb"></i> بدون بارکد (۱ کلیک)
                            </button>
                        </div>
                        <div id="s1FastSearchResults" class="list-group pachin-fast-search-menu d-none"></div>
                    </div>
                    <div class="row g-2 align-items-center mt-2">
                        <div class="col-md-5">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text fw-bold bg-light">انبار مبدا (کسر):</span>
                                <select id="s1SourceWarehouseSelect" class="form-select form-select-sm fw-bold">
                                    <option value="">خودکار طبق اولویت فعال</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-7" id="s1SelectedSkuStocks"></div>
                    </div>
                    <div class="d-flex justify-content-between align-items-center mt-2 small text-muted">
                        <span>جایگزینی سایز در ارسال عادی اکیداً ممنوع است (خطای قرمز سخت).</span>
                        <div class="form-check form-switch mb-0" data-bs-toggle="tooltip" title="در صورتی که نرم‌افزار چاپگر رومیزی (پچین) روی سیستم روشن نیست، چاپ به صورت خودکار تایید فرض شود">
                            <input class="form-check-input" type="checkbox" id="s1AutoConfirmLocalSpooler">
                            <label class="form-check-label" for="s1AutoConfirmLocalSpooler">تایید سریع اسپولر (در نبود نرم‌افزار چاپ)</label>
                        </div>
                    </div>
                </div>
                <div class="col-lg-5">
                    <div id="s1PrintStatusCard" class="border rounded-3 p-3 bg-light">
                        <div class="fw-bold text-secondary mb-1"><i class="bi bi-printer"></i> وضعیت چاپ BIXOLON</div>
                        <div id="s1PrintStatusText" class="small text-muted">آماده اسکن جفت بعدی...</div>
                        <div id="s1PrintActionRow" class="mt-2 d-none d-flex flex-wrap gap-2"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-lg-6">
            <div class="card shadow-sm mb-3">
                <div class="card-header bg-primary-subtle fw-bold d-flex justify-content-between">
                    <span><i class="bi bi-hourglass-split"></i> در انتظار بارکد اسنپ (کنارگذاری زودهنگام ۲۴ ساعته)</span>
                    <span class="badge bg-primary" id="s1DueCountBadge">0</span>
                </div>
                <div class="card-body p-0 table-responsive" style="max-height: 290px; overflow-y: auto;">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>نوع</th>
                                <th>سفارش / SKU</th>
                                <th>کالا و سایز</th>
                                <th>عملیات ۱ کلیک</th>
                            </tr>
                        </thead>
                        <tbody id="s1DueTableBody"></tbody>
                    </table>
                </div>
            </div>

            <div class="card shadow-sm border-warning">
                <div class="card-header bg-warning-subtle fw-bold d-flex justify-content-between">
                    <span><i class="bi bi-archive-fill"></i> کنارگذاشته‌شده (منتظر بارکد اسنپ برای چاپ BIXOLON)</span>
                    <span class="badge bg-warning text-dark" id="s1StagedCountBadge">0</span>
                </div>
                <div class="card-body p-0 table-responsive" style="max-height: 220px; overflow-y: auto;">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>سفارش / SKU</th>
                                <th>انبار و کاربر</th>
                                <th>انتشار بارکد</th>
                            </tr>
                        </thead>
                        <tbody id="s1StagedTableBody"></tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="card shadow-sm h-100">
                <div class="card-header bg-success-subtle fw-bold d-flex justify-content-between">
                    <span><i class="bi bi-check2-square"></i> آماده چاپ / لیبل‌خورده BIXOLON (PICKED_AND_PACKED)</span>
                    <span class="badge bg-success" id="s1PackedCountBadge">0</span>
                </div>
                <div class="card-body p-0 table-responsive" style="max-height: 430px; overflow-y: auto;">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>سفارش / SKU</th>
                                <th>سریال لیبل اسنپ</th>
                                <th>انبار مبدا</th>
                                <th>چاپ مجدد</th>
                            </tr>
                        </thead>
                        <tbody id="s1PackedTableBody"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- =========================================================================
     STATION 2: EXPRESS / FBM / SBS + POP + RAPID SUBSTITUTION
     ========================================================================= -->
<div id="stationExpress" class="station-pane d-none">
    <div class="row g-3">
        <!-- Left: Live Queue + Awaiting Handover + History -->
        <div class="col-lg-5">
            <div class="card shadow-sm h-100">
                <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div class="btn-group btn-group-sm" role="group">
                        <button type="button" class="btn btn-primary active" id="s2SubtabPending" onclick="OpsHub.setExpressSubtab('pending')">
                            در انتظار (<span id="s2CntPending">0</span>)
                        </button>
                        <button type="button" class="btn btn-outline-warning text-dark" id="s2SubtabHandover" onclick="OpsHub.setExpressSubtab('awaiting')">
                            منتظر POP (<span id="s2CntAwaiting">0</span>)
                        </button>
                        <button type="button" class="btn btn-outline-secondary" id="s2SubtabHistory" onclick="OpsHub.setExpressSubtab('history')">
                            تاریخچه ارسال (<span id="s2CntHistory">0</span>)
                        </button>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <?php if ($can_st2_manual): ?>
                        <span data-rbac-section="oms_station_2_manual_order" class="d-inline-flex align-items-center">
                            <button type="button" class="btn btn-sm btn-success fw-bold" id="s2BtnOpenManualOrderModal">
                                <i class="bi bi-plus-circle"></i> <?= $show_sales_source ? 'ثبت سفارش چندکاناله' : 'ثبت سفارش حضوری (از پاچین)' ?>
                            </button>
                        </span>
                        <?php endif; ?>
                        <select id="s2VendorFilter" class="form-select form-select-sm <?= !$show_sales_source ? 'd-none' : '' ?>" style="width: auto;"></select>
                    </div>
                </div>
                <div class="p-2 border-bottom bg-light">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
                        <input type="text" id="s2QueueSearchInput" class="form-control" placeholder="جستجوی فوری نام مشتری یا شماره سفارش..." autocomplete="off">
                    </div>
                </div>
                <div class="list-group list-group-flush" id="s2QueueList" style="max-height: 600px; overflow-y: auto;"></div>
            </div>
        </div>

        <!-- Right: Active Order Giant Card + Barcode Scan + POP Verify -->
        <div class="col-lg-7">
            <div class="card shadow-sm border-primary" id="s2ActiveCard">
                <div class="card-body text-center py-5 text-muted" id="s2EmptyState">
                    <i class="bi bi-inbox fs-1 d-block mb-2"></i>
                    یک سفارش Express / FBM / SBS را از صف سمت راست انتخاب کنید
                </div>

                <div class="card-body d-none" id="s2DetailState">
                    <div id="s2CanceledAlertBanner" class="alert alert-danger border-2 border-danger d-none mb-3 py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div class="fw-bold">
                            <i class="bi bi-x-octagon-fill me-1"></i>
                            <span id="s2CanceledAlertText">این سفارش توسط اسنپ لغو شده است</span>
                        </div>
                        <button type="button" class="btn btn-sm btn-danger fw-bold" onclick="OpsHub.switchStation('cancellations')">
                            <i class="bi bi-telephone-x-fill"></i> مشاهده در تب کنسلی‌ها
                        </button>
                    </div>
                    <div class="row g-3 align-items-center mb-3">
                        <div class="col-md-4 text-center">
                            <img id="s2OrderPhoto" src="" alt="تصویر کالا" class="img-fluid rounded-3 border shadow-sm d-none" style="max-height: 170px; object-fit: contain;">
                            <div id="s2OrderPhotoPlaceholder" class="border rounded-3 bg-light d-flex align-items-center justify-content-center text-muted" style="height: 150px;">
                                <i class="bi bi-image fs-1"></i>
                            </div>
                        </div>
                        <div class="col-md-8">
                            <h4 class="fw-bold mb-1 text-primary" id="s2CustomerHeading">-</h4>
                            <div class="d-flex flex-wrap gap-2 mb-2 align-items-center">
                                <span class="badge bg-dark fs-6" id="s2OrderNumberBadge">#-</span>
                                <span class="badge bg-info text-dark fs-6" id="s2ShippingTypeBadge">EXPRESS</span>
                                <span class="badge bg-secondary fs-6" id="s2VendorBadge">-</span>
                                <span class="badge bg-warning text-dark fs-6" id="s2SourceLocBadge">انبار: -</span>
                                <span class="badge bg-warning-subtle text-dark border fs-6 d-none" id="s2DeliveryTimeBadge"><i class="bi bi-clock"></i> -</span>
                                <button type="button" class="btn btn-xs btn-success fw-bold d-none" id="s2BtnApproveSnappExpress">
                                    <i class="bi bi-check2-circle"></i> تایید و آماده ارسال اسنپ
                                </button>
                                <button type="button" class="btn btn-xs btn-outline-secondary ms-auto" id="s2BtnOpenUnitHistory">
                                    <i class="bi bi-clock-history"></i> تاریخچه / کاربر (<span id="s2LastActorBadge">-</span>)
                                </button>
                            </div>
                            <h5 class="fw-bold mb-2" id="s2ModelTitle">-</h5>
                            <div class="d-flex flex-wrap align-items-center gap-3 mb-2">
                                <span class="fs-5 fw-bold text-secondary">رنگ: <span id="s2ColorName" class="text-dark">-</span></span>
                                <span class="badge bg-primary giant-size-badge" id="s2OrderedSize">-</span>
                            </div>
                            <div id="s2SubSummaryBadge" class="alert alert-warning py-2 px-3 fw-bold d-none mb-2"></div>
                            <div id="s2CrmBikerBar" class="border rounded-3 p-2 bg-light small">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                                    <div>
                                        <span class="fw-bold text-dark"><i class="bi bi-person-badge"></i> مشتری: <span id="s2CrmName">-</span></span>
                                        <span class="<?= !$show_customer_phone ? 'd-none' : '' ?>">
                                            <span class="mx-1 text-muted">|</span>
                                            <span class="font-monospace" id="s2CrmMobileDisplay">-</span>
                                        </span>
                                        <span class="mx-1 text-muted">|</span>
                                        <span>محله: <strong id="s2CrmNeighborhoodDisplay">-</strong></span>
                                    </div>
                                    <div class="d-flex gap-1">
                                        <?php if ($can_st2_pop): ?>
                                        <button type="button" class="btn btn-xs btn-outline-primary" id="s2BtnEditCrm" data-bs-toggle="tooltip" title="ثبت یا ویرایش اطلاعات مشتری در باشگاه مشتریان">
                                            <i class="bi bi-pencil-square"></i> ویرایش اطلاعات مشتری
                                        </button>
                                        <?php endif; ?>
                                        <?php if ($can_st2_print): ?>
                                        <button type="button" class="btn btn-xs btn-outline-dark" id="s2BtnPrintReceipt57" data-bs-toggle="tooltip" title="چاپ فیش ۵۷mm تجمیعی و برچسب‌های تکی سبد">
                                            <i class="bi bi-printer"></i> چاپ فیش ۵۷mm و برچسب سبد
                                        </button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-1 text-muted">
                                    <span><i class="bi bi-bicycle"></i> پیک اسنپ: <strong class="text-dark" id="s2BikerDisplay">نامشخص</strong></span>
                                    <span><i class="bi bi-clock"></i> زمان تحویل: <strong class="text-dark font-monospace" id="s2DeliveredAtDisplay">-</strong></span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Multi-Item Order Checklist -->
                    <div id="s2OrderUnitsPanel" class="border rounded-3 p-2 mb-3 bg-light d-none">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="fw-bold small text-dark"><i class="bi bi-list-check text-primary"></i> اقلام این سفارش</span>
                            <span class="badge bg-primary" id="s2OrderProgressBadge">0 / 0 آماده</span>
                        </div>
                        <div id="s2OrderUnitsChecklist" class="d-flex flex-column gap-1"></div>
                    </div>

                    <div id="s2PopLockNotice" class="alert alert-warning small fw-bold py-2 mb-3 d-none">
                        <i class="bi bi-lock-fill"></i> این سفارش چندقلمی است؛ تا زمانی که تمام اقلام (<span id="s2PopLockRemaining">0</span> مورد) بسته‌بندی نشوند، تحویل نهایی به پیک قفل است.
                    </div>

                    <hr>

                    <!-- Step A: Scan Box Barcode + No-Barcode 1-Click + Free Substitution Picker -->
                    <div id="s2ScanSection" class="mb-3 <?= !$can_st2_pop ? 'd-none' : '' ?>">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="fw-bold small text-primary" data-rbac-section="oms_station_2_express_pop">
                                <i class="bi bi-box-seam"></i> اسکن بسته‌بندی و تحویل پیک (POP)
                            </span>
                        </div>
                        <div class="row g-2 align-items-center mb-2">
                            <div class="col-md-5 <?= !$allow_wh_override ? 'd-none' : '' ?>">
                                <div class="input-group input-group-sm">
                                    <span class="input-group-text fw-bold bg-light">انبار مبدا:</span>
                                    <select id="s2SourceWarehouseSelect" class="form-select form-select-sm fw-bold">
                                        <option value="">خودکار طبق اولویت فعال</option>
                                    </select>
                                </div>
                            </div>
                            <div class="<?= !$allow_wh_override ? 'col-12' : 'col-md-7' ?>" id="s2SelectedSkuStocks"></div>
                        </div>
                        <label class="form-label fw-bold text-primary"><i class="bi bi-upc-scan"></i> اسکن بارکد جعبه کفش</label>
                        <div class="input-group">
                            <input type="text" id="s2BarcodeInput" class="form-control scanner-input-giant" placeholder="اسکن جعبه کفش..." autocomplete="off">
                            <?php if ($allow_no_barcode): ?>
                            <button type="button" class="btn btn-primary fw-bold px-3" id="s2BtnNoBarcodePack">
                                <i class="bi bi-hand-index-thumb"></i> بدون بارکد (۱ کلیک)
                            </button>
                            <?php endif; ?>
                        </div>

                        <div class="mt-3 p-2 border rounded bg-light <?= !$allow_free_sub ? 'd-none' : '' ?>">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="fw-bold small text-secondary"><i class="bi bi-arrow-left-right"></i> جایگزینی آزاد (جستجوی چندکلمه‌ای نام، رنگ، سایز یا SKU)</span>
                            </div>
                            <input type="text" id="s2FreeSubSearchInput" class="form-control form-control-sm mb-2" placeholder="مثلاً «هانی مشکی ۴۲» یا بخشی از SKU...">
                            <div id="s2FreeSubResults" class="list-group list-group-flush" style="max-height: 200px; overflow-y: auto;"></div>
                        </div>
                    </div>

                    <!-- Step B: POP Input + Exit Basket Verification + CRM Capture -->
                    <div id="s2PopSection" class="d-none">
                        <div id="s2BasketVerifyBox" class="border border-info rounded-3 p-2 mb-3 bg-info-subtle">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="fw-bold small text-dark"><i class="bi bi-upc-scan text-info"></i> اسکن خروج از سبد آماده‌سازی (برچسب سبد یا بارکد جعبه کفش)</span>
                                <span class="badge bg-info text-dark" id="s2BasketProgressBadge">0 / 0 تایید خروج</span>
                            </div>
                            <div class="input-group input-group-sm mb-2">
                                <input type="text" id="s2BasketScanInput" class="form-control fw-bold" style="direction:ltr;" placeholder="اسکن برچسب U-123 یا SKU جعبه..." autocomplete="off">
                                <button type="button" class="btn btn-outline-secondary fw-bold" id="s2BtnBasketManualFallback">
                                    بدون اسکن / تایید دستی سبد
                                </button>
                            </div>
                            <div id="s2BasketUnitsBadges" class="d-flex flex-wrap gap-1"></div>
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-md-6 <?= !$show_customer_phone ? 'd-none' : '' ?>">
                                <label class="form-label small fw-bold mb-1" id="s2CrmPhoneLabel">شماره موبایل مشتری (۰۹xxxxxxxxx — اختیاری)</label>
                                <input type="text" id="s2CrmPhone" class="form-control form-control-sm" style="direction:ltr;" placeholder="مثلاً 09123456789">
                                <div id="s2CrmPhoneErr" class="text-danger small d-none mt-1"></div>
                            </div>
                            <div class="<?= !$show_customer_phone ? 'col-12' : 'col-md-6' ?>">
                                <label class="form-label small fw-bold mb-1" id="s2CrmNeighborhoodLabel">محله / محدوده تحویل (اختیاری)</label>
                                <input type="text" id="s2CrmNeighborhood" class="form-control form-control-sm" placeholder="مثلاً هفت‌حوض / سعادت‌آباد...">
                            </div>
                        </div>
                        <div id="s2PopInputWrap">
                            <label class="form-label fw-bold text-success"><i class="bi bi-shield-check"></i> کد تحویل پیک (POP Code) — <span class="kbd-hint bg-dark text-white">Enter</span></label>
                            <div class="input-group input-group-lg">
                                <input type="text" id="s2PopInput" class="form-control scanner-input-giant border-success" placeholder="کد POP پیک را وارد و Enter بزنید..." autocomplete="off">
                                <button type="button" class="btn btn-success fw-bold px-4" id="s2BtnVerifyPop">تایید تحویل</button>
                            </div>
                            <div class="mt-2 d-flex justify-content-between align-items-center small">
                                <span class="text-muted">در صورت قطع یا تاخیر شبکه اسنپ، سفارش به وضعیت «در انتظار تایید» می‌رود و از بین نمی‌رود.</span>
                                <div class="form-check form-switch mb-0">
                                    <input class="form-check-input" type="checkbox" id="s2SimPopOk">
                                    <label class="form-check-label" for="s2SimPopOk">حالت تست محلی POP</label>
                                </div>
                            </div>
                        </div>
                        <div id="s2DirectHandoverWrap" class="d-none d-grid mt-2">
                            <button type="button" class="btn btn-success btn-lg fw-bold" id="s2BtnDirectHandover">
                                <i class="bi bi-box-arrow-up-right me-1"></i> تحویل به پست/پیک (خروج از انبار کنارگذاری)
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- =========================================================================
     STATION 3: PHYSICAL RETURN RECEIVING + SELF-HEALING + CLAIMS
     ========================================================================= -->
<div id="stationReturns" class="station-pane d-none">
    <div class="card shadow-sm mb-3 border-0">
        <div class="card-body">
            <div class="row g-3 align-items-end">
                <div class="col-md-3">
                    <label class="form-label fw-bold small">پنل فروشنده</label>
                    <select id="s3VendorSelect" class="form-select fw-bold"></select>
                </div>
                <div class="col-md-5">
                    <label class="form-label fw-bold small text-primary">اسکن ۱: سریال لیبل اسنپ یا شماره سفارش</label>
                    <input type="text" id="s3LookupInput" class="form-control form-control-lg fw-bold" style="direction:ltr; text-align:center;" placeholder="سریال لیبل / شماره سفارش / بارکد در حالت لیبل مخدوش..." autocomplete="off">
                </div>
                <div class="col-md-2">
                    <div class="form-check form-switch mb-2" data-bs-toggle="tooltip" title="اگر لیبل اسنپ پاره یا مخدوش است، فعال کنید تا سیستم با بارکد داخلی جعبه، قدیمی‌ترین مرجوعی یا سفارش ارسالی همان SKU را پیدا کند">
                        <input class="form-check-input" type="checkbox" id="s3TornLabelFallback">
                        <label class="form-check-label small fw-bold" for="s3TornLabelFallback">لیبل اسنپ مخدوش است (FIFO)</label>
                    </div>
                </div>
                <div class="col-md-2">
                    <button type="button" class="btn btn-outline-danger w-100 fw-bold" id="s3BtnCloseBatchLost" data-bs-toggle="tooltip" title="بستن لیست اقلامی که در انتظار مرجوعی هستند اما فیزیکی تحویل انبار نشدند و انتقال آن‌ها به صف پیگیری خسارت">
                        بستن بچ (نرسید = گمشده)
                    </button>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3">
        <!-- Left: Active Return Unit & Scan 2 + Condition Keys -->
        <div class="col-lg-6">
            <div class="card shadow-sm border-primary h-100">
                <div class="card-header bg-primary text-white fw-bold">دریافت فیزیکی و تعیین تکلیف</div>
                <div class="card-body">
                    <div id="s3NoUnitSelected" class="text-center py-5 text-muted">
                        ابتدا سریال لیبل اسنپ یا شماره سفارش را اسکن کنید (یا از لیست انتظار مرجوعی انتخاب کنید).
                    </div>

                    <div id="s3ActiveReturnPanel" class="d-none">
                        <div class="row g-3 align-items-center mb-3">
                            <div class="col-md-4 text-center">
                                <img id="s3RetPhoto" src="" alt="تصویر کالا" class="img-fluid rounded-3 border shadow-sm d-none" style="max-height: 170px; object-fit: contain;">
                                <div id="s3RetPhotoPlaceholder" class="border rounded-3 bg-light d-flex align-items-center justify-content-center text-muted" style="height: 150px;">
                                    <i class="bi bi-image fs-1"></i>
                                </div>
                            </div>
                            <div class="col-md-8">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <span class="badge bg-dark fs-6" id="s3RetOrderNum">#-</span>
                                    <span class="badge bg-info text-dark fs-6" id="s3RetState">-</span>
                                </div>
                                <h5 class="fw-bold mb-1" id="s3RetProductName">-</h5>
                                <div class="small text-muted">SKU سفارش: <span class="font-monospace fw-bold" id="s3RetOrderedSku">-</span> (سایز <span id="s3RetOrderedSize">-</span>)</div>
                            </div>
                        </div>

                        <div id="s3RecordedSubBanner" class="alert alert-warning fw-bold d-none py-2"></div>

                        <div class="mb-3">
                            <label class="form-label fw-bold text-primary">اسکن ۲: بارکد جعبه کفش یا جستجوی سریع کالای داخل بسته</label>
                            <div class="position-relative">
                                <div class="input-group">
                                    <input type="text" id="s3BoxBarcodeInput" class="form-control scanner-input-giant" placeholder="بارکد جعبه را اسکن یا نام/رنگ/سایز کالا را تایپ کنید..." autocomplete="off">
                                    <button type="button" class="btn btn-outline-success fw-bold" id="s3BtnNoBarcodeReturn">
                                        <i class="bi bi-hand-index-thumb"></i> بدون بارکد (۱ کلیک)
                                    </button>
                                </div>
                                <div id="s3FastSearchResults" class="list-group pachin-fast-search-menu d-none"></div>
                            </div>
                        </div>

                        <div id="s3SelfHealBanner" class="alert alert-warning fw-bold d-none"></div>

                        <!-- Damaged Photo Attachment (optional for F3) -->
                        <div class="mb-3">
                            <label class="form-label small fw-bold">پیوست عکس خسارت (اختیاری برای خرابی F3):</label>
                            <input type="file" id="s3DamagePhotoInput" accept="image/*" capture="environment" class="form-control form-control-sm">
                        </div>

                        <!-- Destination Warehouse for Salable Returns + 1-Key Condition Disposition -->
                        <div class="mb-2">
                            <label class="form-label small fw-bold mb-1 text-success">انبار مقصد ورود کالای سالم (پیش‌فرض: اولویت اول فعال)</label>
                            <select id="s3ReturnDestWarehouseSelect" class="form-select form-select-sm fw-bold border-success"></select>
                        </div>
                        <div class="d-grid gap-2">
                            <button type="button" class="btn btn-success btn-lg fw-bold" id="s3BtnOkW1">
                                <span class="kbd-hint">Enter</span> سالم (ورود مستقیم به <span id="s3BtnOkWhLabel">انبار اولویت اول</span>)
                            </button>
                            <div class="row g-2">
                                <div class="col-6">
                                    <button type="button" class="btn btn-warning w-100 fw-bold" id="s3BtnDamaged">
                                        <span class="kbd-hint">F3</span> خراب / استفاده‌شده
                                    </button>
                                </div>
                                <div class="col-6">
                                    <button type="button" class="btn btn-danger w-100 fw-bold" id="s3BtnQuarantine">
                                        <span class="kbd-hint">F4</span> قرنطینه / ناقص / کالای اشتباه
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Manager-only Agreed Pezhvak Return Corner -->
                        <div class="mt-3 pt-2 border-top small text-muted <?= $is_manager_user ? '' : 'opacity-50'; ?>">
                            <div class="form-check form-check-inline" data-bs-toggle="tooltip" title="فقط برای کالاهای سالم: پس از ثبت مرجوعی سالم، سند برگشت امانی از پژواک را ثبت می‌کند">
                                <input class="form-check-input" type="checkbox" id="s3AgreedPezhvakReturn" <?= $is_manager_user ? '' : 'disabled'; ?>>
                                <label class="form-check-label" for="s3AgreedPezhvakReturn">عودت توافقی به پژواک (فقط سالم / مدیر)</label>
                            </div>
                            <div class="form-check form-check-inline" data-bs-toggle="tooltip" title="در صورت تیک زدن، کارمزد ۱۴٪ پژواک در محاسبه تسویه برگردانده می‌شود (فقط همراه با عودت توافقی سالم)">
                                <input class="form-check-input" type="checkbox" id="s3RefundPezhvakFee" disabled>
                                <label class="form-check-label" for="s3RefundPezhvakFee">برگشت کارمزد ۱۴٪</label>
                            </div>
                            <div id="s3PezhvakGuardNote" class="text-danger small mt-1 d-none"></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Right: Expected Returns List -->
        <div class="col-lg-6">
            <div class="card shadow-sm h-100">
                <div class="card-header fw-bold d-flex justify-content-between">
                    <span>اقلام در انتظار مرجوعی فیزیکی</span>
                    <span class="badge bg-secondary" id="s3QueueCountBadge">0</span>
                </div>
                <div class="card-body p-0 table-responsive" style="max-height: 520px; overflow-y: auto;">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>سفارش / سریال</th>
                                <th>کالا / جایگزینی</th>
                                <th>وضعیت / پیگیری</th>
                                <th>انتخاب / مدیریت</th>
                            </tr>
                        </thead>
                        <tbody id="s3QueueTableBody"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Multi-Channel & Recent FBS Manual Orders Return / Exchange / Cancel Panel -->
    <div class="card shadow-sm mt-3 border-info">
        <div class="card-header bg-info-subtle fw-bold d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span><i class="bi bi-arrow-repeat"></i> مرجوعی / تعویض / کنسلی سایت و سایر کانال‌ها + لیست دستی سفارشات (بدون بارکد)</span>
            <div class="d-flex gap-2">
                <select id="s3McChannelFilter" class="form-select form-select-sm" style="width: auto;">
                    <option value="">همه کانال‌ها</option>
                </select>
                <input type="text" id="s3McSearchInput" class="form-control form-control-sm" style="min-width: 220px;" placeholder="شماره سفارش، نام مشتری، موبایل یا SKU...">
                <button type="button" class="btn btn-sm btn-primary fw-bold" onclick="OpsHub.loadMultiChannelOrders()">جستجو</button>
            </div>
        </div>
        <div class="card-body p-0 table-responsive" style="max-height: 360px; overflow-y: auto;">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>عکس</th>
                        <th>سفارش / کانال</th>
                        <th>مشتری</th>
                        <th>کالا / سایز</th>
                        <th>وضعیت / کاربر</th>
                        <th>عملیات</th>
                    </tr>
                </thead>
                <tbody id="s3McOrdersTableBody"></tbody>
            </table>
        </div>
    </div>
</div>

<!-- =========================================================================
     STATION 4: 3-WAY FBS RECONCILIATION & CLAIMS (PERSIAN)
     ========================================================================= -->
<div id="stationClaims" class="station-pane d-none">
    <!-- Collapsible 4-line Guide -->
    <div class="mb-3">
        <button class="btn btn-sm btn-outline-info fw-bold" type="button" data-bs-toggle="collapse" data-bs-target="#s4GuideCollapse">
            <i class="bi bi-info-circle-fill"></i> راهنمای این ایستگاه
        </button>
        <div class="collapse mt-2" id="s4GuideCollapse">
            <div class="alert alert-info mb-0 small py-2">
                <div><strong>۱. تطبیق ۳طرفه:</strong> سیستم موجودی امانی ثبت‌شده در انبار اسنپ (FBS) را به صورت دوره‌ای با موجودی واقعی و سفارش‌های باز مقایسه می‌کند.</div>
                <div><strong>۲. حالت آزمایشی در برابر حالت عملیاتی:</strong> در «حالت گزارش»، مغایرت‌ها فقط گزارش می‌شوند و موجودی تغییر نمی‌کند؛ در «حالت عملیاتی فعال»، مغایرت‌های تثبیت‌شده برای ثبت خسارت آماده می‌شوند.</div>
                <div><strong>۳. مهلت تا خسارت:</strong> به مغایرت‌های تازه چند ساعت (پیش‌فرض ۷۲ ساعت) فرصت داده می‌شود تا اگر سفارش یا مرجوعی در راه است خودش صاف شود و پس از آن به صف خسارت منتقل شود.</div>
                <div><strong>۴. مراحل پرونده خسارت:</strong> ثبت درخواست به اسنپ ← تایید مبلغ خسارت ← تسویه نهایی یا ثبت زیان قطعی (محدود به مدیر).</div>
            </div>
        </div>
    </div>

    <div class="card shadow-sm mb-3 border-0">
        <div class="card-body">
            <div class="row g-3 align-items-end">
                <div class="col-md-2">
                    <label class="form-label fw-bold small">پنل فروشنده</label>
                    <select id="s4VendorSelect" class="form-select fw-bold"></select>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold small">حالت موتور تطبیق ۳طرفه</label>
                    <select id="s4ReconcileMode" class="form-select fw-bold" data-bs-toggle="tooltip" title="در حالت گزارش فقط اختلاف موجودی نمایش داده می‌شود؛ در حالت عملیاتی اختلاف‌های تاییدشده آماده طرح خسارت می‌شوند" <?= $is_manager_user ? '' : 'disabled'; ?>>
                        <option value="SHADOW_REPORT_ONLY">حالت گزارش (فقط مشاهده بدون تغییر موجودی)</option>
                        <option value="ACTIVE">حالت عملیاتی فعال (آماده‌سازی خودکار برای خسارت)</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small">مهلت تا خسارت (ساعت)</label>
                    <input type="number" id="s4GraceHours" class="form-control fw-bold text-center" min="1" max="336" value="72" data-bs-toggle="tooltip" title="مدت زمان انتظار قبل از آن‌که مغایرت تاییدشده وارد صف مطالبه خسارت شود" <?= $is_manager_user ? '' : 'disabled'; ?>>
                </div>
                <div class="col-md-2">
                    <button type="button" class="btn btn-primary w-100 fw-bold" id="s4BtnSaveConfig" data-bs-toggle="tooltip" title="ذخیره حالت تطبیق و ساعت مهلت برای پنل انتخاب‌شده" <?= $is_manager_user ? '' : 'disabled'; ?>>
                        <i class="bi bi-sliders"></i> ذخیره تنظیمات
                    </button>
                </div>
                <div class="col-md-3 d-flex flex-wrap gap-2 align-items-center">
                    <button type="button" class="btn btn-outline-warning text-dark fw-bold flex-fill" id="s4BtnPromoteGrace" data-bs-toggle="tooltip" title="بررسی اقلامی که مهلت انتظار آن‌ها به پایان رسیده و انتقال به صف آماده خسارت">
                        <i class="bi bi-clock-history"></i> بررسی مهلت
                    </button>
                    <button type="button" class="btn btn-outline-dark fw-bold flex-fill" id="s4BtnOpenCutover" data-bs-toggle="tooltip" title="تطبیق و هم‌ترازی اولیه موجودی انبار اسنپ در روز شروع به کار (فقط یک‌بار)">
                        <i class="bi bi-rocket-takeoff"></i> تثبیت نقطه شروع روز اول
                    </button>
                    <span id="s4CutoverDoneBadge" class="badge bg-success w-100 py-2 d-none">
                        <i class="bi bi-check-circle-fill"></i> نقطه شروع روز اول قبلاً تثبیت شده است
                    </span>
                </div>
            </div>
        </div>
    </div>

    <!-- KPI Row -->
    <div class="row g-2 mb-3">
        <div class="col-6 col-md-2">
            <div class="card border-0 shadow-sm text-center p-2">
                <div class="small text-muted">تثبیت (۱ اسنپ‌شات)</div>
                <div class="fs-4 fw-bold text-secondary" id="s4StatPending">0</div>
            </div>
        </div>
        <div class="col-6 col-md-2">
            <div class="card border-0 shadow-sm text-center p-2">
                <div class="small text-muted">مغایرت باز</div>
                <div class="fs-4 fw-bold text-warning" id="s4StatOpen">0</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card border-0 shadow-sm text-center p-2 border-danger border-start border-4">
                <div class="small text-danger fw-bold">آماده ثبت خسارت</div>
                <div class="fs-4 fw-bold text-danger" id="s4StatReady">0</div>
            </div>
        </div>
        <div class="col-6 col-md-2">
            <div class="card border-0 shadow-sm text-center p-2">
                <div class="small text-muted">پرونده‌های باز اسنپ</div>
                <div class="fs-4 fw-bold text-primary" id="s4StatReq">0</div>
            </div>
        </div>
        <div class="col-12 col-md-3">
            <div class="card border-0 shadow-sm text-center p-2">
                <div class="small text-muted">جمع خسارت تایید / پرداخت‌شده</div>
                <div class="fs-5 fw-bold text-success" id="s4StatPaid">0</div>
            </div>
        </div>
    </div>

    <!-- Subtabs -->
    <div class="d-flex flex-wrap gap-2 mb-3">
        <button type="button" class="btn btn-danger fw-bold" id="s4SubtabBtnReady" onclick="OpsHub.setClaimsSubtab('ready')">
            آماده ثبت خسارت
        </button>
        <button type="button" class="btn btn-outline-primary fw-bold" id="s4SubtabBtnClaims" onclick="OpsHub.setClaimsSubtab('claims')">
            پرونده‌های خسارت (ثبت درخواست ← تایید ← تسویه)
        </button>
        <button type="button" class="btn btn-outline-secondary fw-bold" id="s4SubtabBtnDisc" onclick="OpsHub.setClaimsSubtab('discrepancies')">
            گزارش مغایرت‌ها و حالت گزارش
        </button>
        <button type="button" class="btn btn-sm btn-outline-dark ms-auto" onclick="OpsHub.loadClaimsDashboard()">
            <i class="bi bi-arrow-clockwise"></i> بروزرسانی
        </button>
    </div>

    <!-- Ready for Claim Table -->
    <div id="s4PaneReady" class="card shadow-sm">
        <div class="card-body p-0 table-responsive" style="max-height: 520px; overflow-y: auto;">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>واحد / سفارش</th>
                        <th>پنل</th>
                        <th>کالا / SKU</th>
                        <th>وضعیت</th>
                        <th>سریال لیبل / زمان تحویل</th>
                        <th>ارزش برآوردی</th>
                        <th>اقدام</th>
                    </tr>
                </thead>
                <tbody id="s4ReadyTableBody"></tbody>
            </table>
        </div>
    </div>

    <!-- Claims Lifecycle Table -->
    <div id="s4PaneClaims" class="card shadow-sm d-none">
        <div class="card-body p-0 table-responsive" style="max-height: 520px; overflow-y: auto;">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th># پرونده / تیکت</th>
                        <th>پنل</th>
                        <th>کالا / سفارش</th>
                        <th>دلیل</th>
                        <th>وضعیت</th>
                        <th>مبالغ (مطالبه / تایید / پرداخت)</th>
                        <th>مستندات</th>
                        <th>اقدام مرحله بعدی</th>
                    </tr>
                </thead>
                <tbody id="s4ClaimsTableBody"></tbody>
            </table>
        </div>
    </div>

    <!-- Discrepancies & Shadow Report Table -->
    <div id="s4PaneDisc" class="card shadow-sm d-none">
        <div class="card-body p-0 table-responsive" style="max-height: 520px; overflow-y: auto;">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>پنل</th>
                        <th>شناسه تنوع اسنپ / SKU</th>
                        <th>اختلاف موجودی</th>
                        <th>تکرار اسنپ‌شات</th>
                        <th>حالت / وضعیت</th>
                        <th>شبیه‌سازی گزارش / جزئیات</th>
                        <th>زمان</th>
                    </tr>
                </thead>
                <tbody id="s4DiscTableBody"></tbody>
            </table>
        </div>
    </div>
</div>

<!-- =========================================================================
     STATION 5: SNAPPSHOP CANCELLATIONS TRACKING, ALERTS & FOLLOW-UP
     ========================================================================= -->
<div id="stationCancellations" class="d-none">
    <div class="card shadow-sm border-0 mb-3">
        <div class="card-body py-3">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <h5 class="mb-0 fw-bold text-danger"><i class="bi bi-telephone-x-fill me-1"></i>کنسلی‌ها و پیگیری اسنپ</h5>
                    <span class="badge bg-light text-dark border small" id="cancelLastSyncBadge">آخرین استعلام: ثبت نشده</span>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <select id="cancelVendorFilter" class="form-select form-select-sm" style="width:auto; min-width:140px;" onchange="OpsHub.loadCancellations()">
                        <option value="0">همه پنل‌ها</option>
                    </select>
                    <select id="cancelStatusFilter" class="form-select form-select-sm" style="width:auto; min-width:130px;" onchange="OpsHub.loadCancellations()">
                        <option value="OPEN">فقط بازها</option>
                        <option value="">همه وضعیت‌ها</option>
                        <option value="NEW">جدید</option>
                        <option value="CALLED_WAITING_RETURN">تماس گرفته‌شده</option>
                        <option value="MOVED_TO_RETURNS">ارجاع به ایستگاه ۳</option>
                        <option value="ESCALATED_TO_CLAIM">ارجاع به خسارت</option>
                        <option value="RESOLVED">مختومه</option>
                    </select>
                    <input type="text" id="cancelSearchInput" class="form-control form-control-sm" style="width:210px;" placeholder="جستجو: سفارش / موبایل / SKU">
                    <button type="button" class="btn btn-sm btn-primary fw-bold" id="btnCancelManualSync" onclick="OpsHub.syncCancellationsNow()">
                        <i class="bi bi-arrow-repeat"></i> استعلام فوری کنسلی‌ها
                    </button>
                </div>
            </div>

            <div class="btn-group w-100 mb-3" role="group">
                <button type="button" class="btn btn-danger fw-bold" id="cancelSubtabExpress" onclick="OpsHub.setCancelSubtab('EXPRESS_POST_HANDOVER')">
                    اکسپرس پس از تحویل (تماس فوری) <span class="badge bg-light text-danger ms-1" id="cancelCntExpress">0</span>
                </button>
                <button type="button" class="btn btn-outline-warning text-dark fw-bold" id="cancelSubtabNormal" onclick="OpsHub.setCancelSubtab('NORMAL_POST_HANDOVER')">
                    عادی پس از تحویل (نزد انبار اسنپ) <span class="badge bg-warning text-dark ms-1" id="cancelCntNormal">0</span>
                </button>
                <button type="button" class="btn btn-outline-secondary fw-bold" id="cancelSubtabPre" onclick="OpsHub.setCancelSubtab('PRE_HANDOVER')">
                    پیش از تحویل (برداشتن از سبد) <span class="badge bg-secondary ms-1" id="cancelCntPre">0</span>
                </button>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small" id="cancelTable">
                    <thead class="table-light" id="cancelTableHead"></thead>
                    <tbody id="cancelTableBody">
                        <tr><td colspan="7" class="text-center text-muted py-4">برای بارگذاری لیست کنسلی‌ها کلیک کنید...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Follow-up Modal for SnappShop Cancellations -->
<div class="modal fade" id="cancelFollowupModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white">
                <h6 class="modal-title fw-bold" id="cancelFollowupModalTitle">ثبت تماس و علت کنسلی</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="cfAlertId">
                <input type="hidden" id="cfMode" value="followup">
                <div class="mb-3" id="cfReasonGroup">
                    <label class="form-label fw-bold small">علت کنسلی (اظهار مشتری)</label>
                    <select id="cfReasonSelect" class="form-select">
                        <option value="COURIER_NO_SHOW">عدم مراجعه / عدم تحویل توسط پیک</option>
                        <option value="CUSTOMER_CHANGED_MIND">انصراف مشتری</option>
                        <option value="WRONG_ADDRESS_PHONE">آدرس یا شماره اشتباه / عدم پاسخ</option>
                        <option value="DELAY">تأخیر در ارسال</option>
                        <option value="SNAPP_SYSTEM_CANCEL">لغو سیستمی اسنپ‌شاپ</option>
                        <option value="OTHER">سایر موارد</option>
                    </select>
                </div>
                <div class="mb-3" id="cfStatusGroup">
                    <label class="form-label fw-bold small">وضعیت جدید پیگیری</label>
                    <select id="cfStatusSelect" class="form-select">
                        <option value="CALLED_WAITING_RETURN">تماس گرفته شد — منتظر بازگشت کالا</option>
                        <option value="RESOLVED">مختومه کردن هشدار</option>
                    </select>
                </div>
                <div class="mb-2">
                    <label class="form-label fw-bold small">یادداشت پیگیری</label>
                    <textarea id="cfNoteInput" class="form-control" rows="3" placeholder="خلاصه مکالمه با مشتری یا پیک..."></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">انصراف</button>
                <button type="button" class="btn btn-primary btn-sm fw-bold" id="cfSubmitBtn" onclick="OpsHub.submitCancelFollowup()">ثبت</button>
            </div>
        </div>
    </div>
</div>

<!-- =========================================================================
     MODALS: URGENT RECALL | DLQ VPI MAP+REPLAY | SUPERVISOR PIN | MISTAKE FIX
     ========================================================================= -->

<!-- Urgent FBS Recall Modal -->
<div class="modal fade" id="urgentRecallModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-danger border-2">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-exclamation-triangle-fill"></i> هشدار فوری عودت کالاهای جایگزین‌شده از انبار اسنپ</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="urgentRecallModalBody"></div>
        </div>
    </div>
</div>

<!-- Dead-Letter Queue (DLQ) + 1-Click VPI Mapping & Replay Modal -->
<div class="modal fade" id="dlqModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-warning-subtle">
                <h5 class="modal-title fw-bold"><i class="bi bi-bug-fill text-danger"></i> صف رویدادهای خطادار اسنپ (Dead-Letter Queue)</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="dlqModalBody">در حال بارگذاری...</div>
        </div>
    </div>
</div>

<!-- Supervisor PIN Override Modal (Different Model/Color in Station 2) -->
<div class="modal fade" id="supervisorPinModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-danger">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title fw-bold">تایید سرپرست برای ارسال مدل/رنگ متفاوت</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form id="supervisorPinForm">
                <div class="modal-body">
                    <div class="alert alert-danger small" id="supMismatchDesc"></div>
                    <label class="form-label fw-bold">پین / رمز سرپرست</label>
                    <input type="password" class="form-control form-control-lg text-center" id="supPinInput" required placeholder="پین سرپرست">
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-danger fw-bold">تایید و ارسال جایگزین</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Item Swap / Post-Shipment Mistake Correction Modal (Station 2: All Tabs) -->
<div class="modal fade" id="mistakeFixModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-warning-subtle">
                <h5 class="modal-title fw-bold" id="mistakeModalTitle">تعویض / اصلاح کالای ارسالی</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="mistakeFixForm">
                <div class="modal-body">
                    <input type="hidden" id="mistakeUnitId">
                    <input type="hidden" id="mistakeMode" value="swap">
                    <div class="mb-2 small text-muted" id="mistakeOrderInfo"></div>
                    <div class="mb-3 position-relative">
                        <label class="form-label fw-bold" id="mistakeBarcodeLabel">جستجو، بارکد یا کد کالای جایگزین</label>
                        <input type="text" class="form-control form-control-lg" id="mistakeActualBarcode" style="direction:ltr; text-align:center;" required placeholder="نام مدل، رنگ، سایز، بارکد یا SKU..." autocomplete="off">
                        <div id="mistakeSkuSearchResults" class="list-group pachin-fast-search-menu d-none"></div>
                    </div>
                    <div class="mb-0">
                        <label class="form-label fw-bold small">توضیح</label>
                        <input type="text" class="form-control" id="mistakeNote" value="تعویض / جایگزینی کالا پیش از تحویل">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-warning fw-bold" id="mistakeSubmitBtn">ثبت تعویض کالا</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Phase 5 Evidence Bundle Modal -->
<div class="modal fade" id="fbsEvidenceModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-file-earmark-text"></i> بسته مستندات خسارت اسنپ‌شاپ</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="fbsEvidenceModalBody"></div>
        </div>
    </div>
</div>

<!-- Phase 5 Day-1 Cutover Modal -->
<div class="modal fade" id="fbsCutoverModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-rocket-takeoff"></i> تثبیت نقطه شروع روز اول موجودی انبار اسنپ</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="d-flex flex-wrap gap-2 mb-3 align-items-center">
                    <button type="button" class="btn btn-outline-primary fw-bold" id="s4BtnCutoverDryRun">
                        <i class="bi bi-eye"></i> پیش‌نمایش آزمایشی (بدون تغییر دیتابیس)
                    </button>
                    <div class="form-check ms-2">
                        <input class="form-check-input" type="checkbox" id="s4CutoverAllowCached" checked>
                        <label class="form-check-label small" for="s4CutoverAllowCached">اجازه استفاده از آخرین کش وردپرس در صورت خطای سرویس زنده</label>
                    </div>
                    <?php if ($is_manager_user): ?>
                    <button type="button" class="btn btn-danger fw-bold ms-auto d-none" id="s4BtnCutoverApply" data-bs-toggle="tooltip" title="ثبت قطعی نقطه شروع موجودی (پس از اجرا این دکمه غیرفعال می‌شود و نیازمند تایید دو مرحله‌ای مدیر است)">
                        <i class="bi bi-check2-circle"></i> تایید نهایی و تثبیت نقطه شروع
                    </button>
                    <?php endif; ?>
                </div>
                <div id="fbsCutoverReportBody" class="text-muted">برای مشاهده گزارش تطبیق بدون تغییر در دیتابیس، روی دکمه «پیش‌نمایش آزمایشی» کلیک کنید.</div>
            </div>
        </div>
    </div>
</div>

<!-- Phase 6: Create Multi-Channel Order Modal -->
<div class="modal fade" id="manualChannelOrderModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-bag-plus-fill"></i> ثبت سفارش چندکاناله و کسر آنی موجودی</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form id="manualChannelOrderForm">
                <div class="modal-body">
                    <div class="row g-2 mb-3">
                        <div class="col-md-4 <?= !$show_sales_source ? 'd-none' : '' ?>">
                            <label class="form-label small fw-bold">کانال فروش *</label>
                            <select id="mcChannelCode" class="form-select" required></select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">شماره سفارش (خالی = خودکار)</label>
                            <input type="text" id="mcOrderNum" class="form-control" style="direction:ltr;" placeholder="مثلاً 84512">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">روش خرید</label>
                            <select id="mcPurchaseMethod" class="form-select">
                                <option value="ONLINE">آنلاین (ONLINE)</option>
                                <option value="IN_STORE">حضوری (IN_STORE)</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">نام مشتری</label>
                            <input type="text" id="mcCustomerName" class="form-control" placeholder="نام و نام خانوادگی">
                        </div>
                        <div class="col-md-3 <?= !$show_customer_phone ? 'd-none' : '' ?>">
                            <label class="form-label small fw-bold" id="mcCustomerMobileLabel">شماره موبایل (۰۹xxxxxxxxx)</label>
                            <input type="text" id="mcCustomerMobile" class="form-control" style="direction:ltr;" placeholder="09123456789">
                            <div id="mcCustomerMobileErr" class="text-danger small d-none mt-1"></div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold" id="mcCustomerNeighborhoodLabel">محله / محدوده آدرس</label>
                            <input type="text" id="mcCustomerNeighborhood" class="form-control" placeholder="مثلاً هفت‌حوض / نیاوران...">
                        </div>
                        <div class="col-md-4 <?= !$allow_wh_override ? 'd-none' : '' ?>">
                            <label class="form-label small fw-bold">انبار مبدا (کسر موجودی)</label>
                            <select id="mcSourceWarehouseSelect" class="form-select form-select-sm fw-bold">
                                <option value="">خودکار طبق اولویت فعال</option>
                            </select>
                        </div>
                        <div class="col-md-2 d-flex align-items-end">
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" id="mcPrintReceipt" checked>
                                <label class="form-check-label small fw-bold" for="mcPrintReceipt">چاپ فیش ۵۷mm</label>
                            </div>
                        </div>
                    </div>

                    <div class="border rounded p-2 bg-light mb-2">
                        <label class="form-label small fw-bold">جستجو و افزودن کالا (نام مدل / رنگ / سایز / SKU / بارکد)</label>
                        <input type="text" id="mcSkuSearchInput" class="form-control form-control-sm mb-2" placeholder="مثلاً «هانی مشکی ۴۲» یا بارکد..." autocomplete="off">
                        <div id="mcSkuSearchResults" class="list-group list-group-flush mb-2" style="max-height: 140px; overflow-y: auto;"></div>
                        <table class="table table-sm mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>SKU</th>
                                    <th>نام</th>
                                    <th>تعداد</th>
                                    <?php if ($show_prices): ?><th>قیمت واحد</th><?php endif; ?>
                                    <th>حذف</th>
                                </tr>
                            </thead>
                            <tbody id="mcSelectedItemsBody"></tbody>
                        </table>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">بستن</button>
                    <button type="submit" class="btn btn-success fw-bold">ثبت سفارش و کسر موجودی</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Phase 6: Multi-Channel Exchange Modal -->
<div class="modal fade" id="multiChannelExchangeModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-arrow-left-right"></i> تعویض کالا (هر سایز، رنگ یا مدل دیگر)</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="exchUnitId">
                <div class="alert alert-info small" id="exchOrderInfo"></div>
                <div class="row g-2 mb-2">
                    <div class="col-md-4">
                        <label class="form-label small fw-bold">وضعیت کالای برگشتی</label>
                        <select id="exchCondition" class="form-select form-select-sm">
                            <option value="SALABLE">سالم (ورود به انبار سالم)</option>
                            <option value="DAMAGED">آسیب‌دیده (W1_DAMAGED)</option>
                            <option value="QUARANTINE">قرنطینه (W1_QC)</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-bold">انبار مقصد کالای سالم</label>
                        <select id="exchReturnDestLoc" class="form-select form-select-sm"></select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-bold">توضیح تعویض</label>
                        <input type="text" id="exchNote" class="form-control form-control-sm" value="تعویض به درخواست مشتری">
                    </div>
                </div>
                <label class="form-label small fw-bold">انتخاب کالای جایگزین (جستجوی چندکلمه‌ای نام، رنگ، سایز یا SKU):</label>
                <input type="text" id="exchSearchInput" class="form-control mb-2" placeholder="مثلاً «هانی مشکی ۴۲» یا بارکد..." autocomplete="off">
                <div id="exchSearchResults" class="list-group" style="max-height: 220px; overflow-y: auto;"></div>
            </div>
        </div>
    </div>
</div>

<!-- Phase 6: Unit Actor Audit History Modal -->
<div class="modal fade" id="unitHistoryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-clock-history"></i> تاریخچه عملیات و کاربران</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="unitHistoryModalBody">در حال بارگذاری...</div>
        </div>
    </div>
</div>

<!-- Sandbox / Live Isolated 57mm Receipt & Per-Unit Basket Barcode Label Preview Modal -->
<div class="modal fade" id="sandboxPrintPreviewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-warning-subtle">
                <h5 class="modal-title fw-bold" id="sbPrintPreviewTitle"><i class="bi bi-printer"></i> پیش‌نمایش فیش تجمیعی ۵۷mm و برچسب‌های تکی سبد</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body d-flex flex-wrap justify-content-center gap-3 bg-light" id="sbPrintPreviewBody">
                <div id="sbPrintPreviewArea" class="bg-white border border-dark p-3 shadow-sm" style="width: 240px; font-family: Tahoma, sans-serif; font-size: 12px; direction: rtl;"></div>
            </div>
            <div class="modal-footer flex-wrap gap-2">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">بستن</button>
                <button type="button" class="btn btn-warning fw-bold text-dark" id="sbBtnSendToLocalAgent">
                    <i class="bi bi-send-fill"></i> ارسال به پرینتر ایجنت (صف چاپ محلی)
                </button>
                <button type="button" class="btn btn-outline-primary fw-bold" id="sbBtnPrintLabelsOnly">
                    <i class="bi bi-upc-scan"></i> چاپ تکی برچسب‌های سبد
                </button>
                <button type="button" class="btn btn-primary fw-bold" onclick="OpsHub.printCurrentPreviewIsolated()">
                    <i class="bi bi-printer-fill"></i> چاپ مجزای فیش و برچسب‌ها
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Admin Settings Modal (Mobile / Neighborhood Requirement & Printer/Label Settings) -->
<div class="modal fade" id="hubSettingsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-sliders2"></i> تنظیمات فیلدهای اجباری، پرینتر و سایز لیبل</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form id="hubSettingsModalForm">
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <h6 class="fw-bold text-primary border-bottom pb-1 mb-2">قواعد فیلدهای مشتری</h6>
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" id="hubSetReqMobManual">
                                <label class="form-check-label small fw-bold" for="hubSetReqMobManual">اجباری بودن موبایل در ثبت سفارش چندکاناله</label>
                            </div>
                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" id="hubSetReqNbManual">
                                <label class="form-check-label small fw-bold" for="hubSetReqNbManual">اجباری بودن منطقه/محله در ثبت سفارش چندکاناله</label>
                            </div>
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" id="hubSetReqMobPop">
                                <label class="form-check-label small fw-bold" for="hubSetReqMobPop">اجباری بودن موبایل در تحویل اکسپرس (POP)</label>
                            </div>
                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" id="hubSetReqNbPop">
                                <label class="form-check-label small fw-bold" for="hubSetReqNbPop">اجباری بودن منطقه/محله در تحویل اکسپرس (POP)</label>
                            </div>
                            <label class="form-label small fw-bold">حالت پیش‌فرض چاپ برچسب‌های تکی سبد:</label>
                            <select id="hubSetUnitPrintMode" class="form-select form-select-sm mb-2">
                                <option value="BIXOLON">لیبل‌پرینتر BIXOLON (پیش‌فرض)</option>
                                <option value="THERMAL_57_SLIP">فیش حرارتی ۵۷mm برش‌خورده</option>
                            </select>
                            <div class="small text-muted">در حالت اختیاری، وارد شدن موبایل با فرمت نادرست (غیراز ۱۱ رقم با شروع ۰۹) همچنان کنترل می‌شود.</div>
                        </div>
                        <div class="col-md-6">
                            <h6 class="fw-bold text-primary border-bottom pb-1 mb-2">تنظیمات پرینتر و سایز لیبل</h6>
                            <div class="mb-2">
                                <label class="form-label small fw-bold">نوع رول چاپگر لیبل</label>
                                <select id="hubSetRollMode" class="form-select form-select-sm">
                                    <option value="DIE_CUT">برچسب تکی پشت‌چسب‌دار (BIXOLON 50x30)</option>
                                    <option value="CONTINUOUS_ROLL">رول حرارتی پیوسته (۵۷mm)</option>
                                </select>
                            </div>
                            <div class="row g-2 mb-2">
                                <div class="col-4">
                                    <label class="form-label small fw-bold">عرض لیبل (mm)</label>
                                    <input type="number" step="0.5" min="20" max="110" id="hubSetLabelW" class="form-control form-control-sm" value="50">
                                </div>
                                <div class="col-4">
                                    <label class="form-label small fw-bold">ارتفاع لیبل (mm)</label>
                                    <input type="number" step="0.5" min="15" max="120" id="hubSetLabelH" class="form-control form-control-sm" value="30">
                                </div>
                                <div class="col-4">
                                    <label class="form-label small fw-bold">عرض کاغذ (mm)</label>
                                    <input type="number" step="0.5" min="30" max="120" id="hubSetPaperW" class="form-control form-control-sm" value="55">
                                </div>
                            </div>
                            <div class="form-check form-switch mb-1">
                                <input class="form-check-input" type="checkbox" id="hubSetShowPanel" checked>
                                <label class="form-check-label small" for="hubSetShowPanel">نمایش نام مشتری / فروشگاه روی لیبل</label>
                            </div>
                            <div class="form-check form-switch mb-1">
                                <input class="form-check-input" type="checkbox" id="hubSetShowTitle" checked>
                                <label class="form-check-label small" for="hubSetShowTitle">نمایش مدل / رنگ / سایز کالا</label>
                            </div>
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input" type="checkbox" id="hubSetShowSku" checked>
                                <label class="form-check-label small" for="hubSetShowSku">نمایش کد SKU / بارکد متنی</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <a href="print_settings.php" class="btn btn-outline-primary me-auto fw-bold"><i class="bi bi-printer"></i> صفحه کامل تنظیمات چاپ و مامور محلی</a>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-primary fw-bold">ذخیره تنظیمات</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- In-Page Inter-Warehouse Transfer Modal -->
<div class="modal fade" id="hubTransferModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-arrow-left-right text-info"></i> انتقال فیزیکی کالا بین انبارها</h5>
                <div class="d-flex align-items-center gap-2 ms-auto">
                    <a href="warehouse_transfers.php" class="btn btn-xs btn-outline-light">مشاهده تاریخچه کامل</a>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
            </div>
            <div class="modal-body">
                <div class="row g-2 mb-3">
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">انبار مبدا *</label>
                        <select class="form-select form-select-sm fw-bold" id="hubTrfSourceLoc"></select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">انبار مقصد *</label>
                        <select class="form-select form-select-sm fw-bold" id="hubTrfDestLoc"></select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold">جستجوی کالا یا اسکن بارکد جعبه (با Enter)</label>
                        <input type="text" class="form-control form-control-sm fw-bold" id="hubTrfSkuInput" autocomplete="off" placeholder="نام مدل، رنگ، سایز یا کد SKU را تایپ/اسکن کنید...">
                        <div id="hubTrfFastSearchMenu" class="list-group d-none"></div>
                    </div>
                </div>
                <div class="table-responsive border rounded mb-3" style="max-height: 260px;">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>کالا</th>
                                <th>SKU</th>
                                <th>موجودی انبارها</th>
                                <th style="width:95px;">تعداد</th>
                                <th>یادداشت</th>
                                <th style="width:55px;">حذف</th>
                            </tr>
                        </thead>
                        <tbody id="hubTrfBasketBody">
                            <tr><td colspan="6" class="text-center text-muted py-3">هنوز کالایی اضافه نشده است.</td></tr>
                        </tbody>
                    </table>
                </div>
                <div>
                    <label class="form-label small fw-bold">توضیحات انتقال (اختیاری)</label>
                    <input type="text" class="form-control form-control-sm" id="hubTrfNote" placeholder="مثلاً: جابه‌جایی تکمیل سایز بین انبارها...">
                </div>
            </div>
            <div class="modal-footer">
                <span class="small text-muted me-auto">انتقال فیزیکی بدون ثبت سند فروش، مرجوعی، برلیان یا بدهی پژواک</span>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">بستن</button>
                <button type="button" class="btn btn-success fw-bold" id="hubTrfSubmitBtn">
                    <i class="bi bi-check2-circle"></i> تایید و اجرای انتقال
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Floating Toast Stack -->
<div id="opsToastContainer" class="ops-toast-stack"></div>

<!-- Station 1: Step 1 RTS Shipment Creation Modal -->
<div class="modal fade" id="s1RtsCreateModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-box2-heart"></i> ساخت محموله (RTS) ارسال عادی اسنپ</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label fw-bold small">تاریخ تحویل به پیک اسنپ</label>
                        <div class="btn-group w-100" role="group">
                            <input type="radio" class="btn-check" name="s1RtsDateChoice" id="s1RtsDateToday" value="today" checked>
                            <label class="btn btn-outline-primary fw-bold" for="s1RtsDateToday">امروز (<span id="s1RtsTodayLabel">-</span>)</label>
                            <input type="radio" class="btn-check" name="s1RtsDateChoice" id="s1RtsDateTomorrow" value="tomorrow">
                            <label class="btn btn-outline-primary fw-bold" for="s1RtsDateTomorrow">فردا (<span id="s1RtsTomorrowLabel">-</span>)</label>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold small">نوع وسیله نقلیه پیشنهادی</label>
                        <select id="s1RtsVehicleType" class="form-select fw-bold">
                            <option value="motorcycle">موتور (بسته‌های کوچک/متوسط)</option>
                            <option value="pickup_truck">وانت (محموله‌های حجیم)</option>
                        </select>
                    </div>
                </div>
                <div class="alert alert-info py-2 small" id="s1RtsPreviewSummary">در حال محاسبه اقلام بسته‌بندی‌شده...</div>
                <div class="alert alert-warning py-2 small d-none" id="s1RtsPartialWarning"></div>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" id="s1RtsSubmitSnappApi">
                    <label class="form-check-label small fw-bold" for="s1RtsSubmitSnappApi">
                        هم‌زمان درخواست RTS را در API اسنپ‌شاپ برای <strong>همین پنل و تاریخ</strong> ثبت کن (هشدار: شامل کل تعهدات آن روز پنل است)
                    </label>
                </div>
                <div class="table-responsive" style="max-height: 250px;">
                    <table class="table table-sm align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th style="width:36px;"><input type="checkbox" class="form-check-input" id="s1RtsSelectAll" checked></th>
                                <th>سفارش / SKU</th>
                                <th>کالا</th>
                                <th>سریال لیبل</th>
                                <th>تاریخ پیک</th>
                            </tr>
                        </thead>
                        <tbody id="s1RtsPreviewUnitsBody"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                <button type="button" class="btn btn-primary fw-bold" id="s1BtnConfirmRtsCreate">
                    <i class="bi bi-check2-circle"></i> ثبت و ساخت محموله (RTS)
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Station 1: Step 2 Final Gate Scan Modal -->
<div class="modal fade" id="s1GateScanModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-success border-2">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-upc-scan"></i> اسکن خروج و تحویل نهایی به راننده اسنپ</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3 align-items-end mb-3">
                    <div class="col-md-5">
                        <label class="form-label fw-bold small">انتخاب محموله ثبت‌شده (RTS)</label>
                        <select id="s1GateShipmentSelect" class="form-select fw-bold"></select>
                    </div>
                    <div class="col-md-4">
                        <div class="d-flex justify-content-between small fw-bold mb-1">
                            <span>اسکن‌شده هنگام تحویل:</span>
                            <span id="s1GateProgressText" class="text-success">0 / 0</span>
                        </div>
                        <div class="progress" style="height: 24px;">
                            <div id="s1GateProgressBar" class="progress-bar bg-success fw-bold" style="width: 0%">0 / 0</div>
                        </div>
                    </div>
                    <div class="col-md-3 text-end small text-muted" id="s1GateShipmentMeta"></div>
                </div>

                <div class="mb-3">
                    <label class="form-label fw-bold text-success">اسکن بارکد لیبل چسبانده‌شده روی کارتن (سریال اسنپ):</label>
                    <input type="text" id="s1GateScanInput" class="form-control scanner-input-giant border-success" placeholder="بارکد روی کارتن را اسکن و Enter بزنید..." autocomplete="off">
                    <div id="s1GateAlertBox" class="alert mt-2 d-none fw-bold"></div>
                </div>

                <!-- Damaged Label Manual Confirm Panel -->
                <div id="s1GateManualPanel" class="card border-warning bg-warning-subtle mb-3 d-none">
                    <div class="card-body py-2">
                        <div class="fw-bold small mb-1" id="s1GateManualTargetText">تایید اضطراری خروج (برچسب مخدوش)</div>
                        <div class="input-group input-group-sm">
                            <input type="hidden" id="s1GateManualUnitId">
                            <input type="text" id="s1GateManualReason" class="form-control" placeholder="دلیل تایید دستی (مثلاً مخدوش شدن بارکد هنگام بسته‌بندی)..." value="بارکد چاپی مخدوش شده بود - تایید چشمی هنگام تحویل">
                            <button type="button" class="btn btn-warning fw-bold" id="s1GateManualConfirmBtn">ثبت خروج دستی</button>
                            <button type="button" class="btn btn-outline-secondary" onclick="document.getElementById('s1GateManualPanel').classList.add('d-none')">انصراف</button>
                        </div>
                    </div>
                </div>

                <div class="table-responsive" style="max-height: 290px;">
                    <table class="table table-sm align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>وضعیت خروج</th>
                                <th>سریال لیبل اسنپ</th>
                                <th>سفارش / SKU</th>
                                <th>کالا و سایز</th>
                                <th>ساعت خروج / کاربر</th>
                                <th>اضطراری</th>
                            </tr>
                        </thead>
                        <tbody id="s1GateUnitsBody"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">بستن</button>
            </div>
        </div>
    </div>
</div>

<!-- Station 2: Edit Customer Mobile & Neighborhood (CRM) Modal -->
<div class="modal fade" id="s2EditCrmModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-person-lines-fill"></i> ویرایش اطلاعات مشتری (باشگاه مشتریان)</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form id="s2EditCrmForm">
                <div class="modal-body">
                    <input type="hidden" id="s2EditCrmUnitId">
                    <div class="mb-3">
                        <label class="form-label fw-bold small">نام مشتری</label>
                        <input type="text" id="s2EditCrmName" class="form-control" placeholder="نام و نام خانوادگی">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">شماره موبایل (الزامی: ۰۹xxxxxxxxx)</label>
                        <input type="text" id="s2EditCrmPhone" class="form-control" style="direction:ltr;" placeholder="09123456789" required>
                        <div id="s2EditCrmPhoneErr" class="text-danger small d-none mt-1"></div>
                    </div>
                    <div class="mb-0">
                        <label class="form-label fw-bold small">محله / محدوده آدرس</label>
                        <input type="text" id="s2EditCrmNeighborhood" class="form-control" placeholder="مثلاً هفت‌حوض / نیاوران...">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-primary fw-bold">ذخیره در باشگاه مشتریان</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Station 3: Close Batch Missing Confirmation Modal -->
<div class="modal fade" id="s3CloseBatchModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-danger border-2">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-exclamation-octagon-fill"></i> تایید بستن بچ مرجوعی (ثبت مفقودی)</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-warning small fw-bold">
                    اقلام زیر هنوز به انبار نرسیده‌اند و با تایید شما به وضعیت «مفقودشده / مشکوک به مفقودی» منتقل می‌شوند تا در صف خسارت پیگیری شوند:
                </div>
                <div class="table-responsive" style="max-height: 260px;">
                    <table class="table table-sm table-bordered align-middle mb-3">
                        <thead class="table-light">
                            <tr>
                                <th>#</th>
                                <th>شماره سفارش</th>
                                <th>کالا / SKU</th>
                                <th>سریال لیبل / پیگیری</th>
                                <th>وضعیت فعلی</th>
                            </tr>
                        </thead>
                        <tbody id="s3CloseBatchItemsBody"></tbody>
                    </table>
                </div>
                <label class="form-label fw-bold small">توضیح بسته شدن بچ:</label>
                <input type="text" id="s3CloseBatchNote" class="form-control" value="بستن بچ مرجوعی توسط انباردار — کالا تحویل انبار نشد">
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                <button type="button" class="btn btn-danger fw-bold" id="s3BtnConfirmCloseBatch">تایید و ثبت مفقودی اقلام</button>
            </div>
        </div>
    </div>
</div>

<!-- Station 3: Declare Manual In-Transit Return Modal -->
<div class="modal fade" id="s3DeclareReturnModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-warning-subtle">
                <h5 class="modal-title fw-bold"><i class="bi bi-truck"></i> اعلام مرجوعی (در مسیر برگشت)</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="s3DeclareReturnForm">
                <div class="modal-body">
                    <input type="hidden" id="s3DeclUnitId">
                    <div class="alert alert-info small py-2" id="s3DeclOrderInfo"></div>
                    <div class="small text-muted mb-3">در این مرحله بدون تغییر موجودی انبار، سفارش در لیست انتظار مرجوعی فیزیکی قرار می‌گیرد. کد رهگیری پستی اختیاری است و بعداً نیز قابل ثبت است.</div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">روش ارسال برگشتی</label>
                        <select id="s3DeclMethod" class="form-select">
                            <option value="POST">پست</option>
                            <option value="TIPAX">تیپاکس</option>
                            <option value="COURIER">پیک</option>
                            <option value="IN_PERSON">تحویل حضوری</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">کد رهگیری (اختیاری)</label>
                        <input type="text" id="s3DeclTracking" class="form-control" style="direction:ltr;" placeholder="می‌تواند فعلاً خالی بماند...">
                    </div>
                    <div class="mb-0">
                        <label class="form-label fw-bold small">یادداشت اولیه (اختیاری)</label>
                        <input type="text" id="s3DeclNote" class="form-control" placeholder="مثلاً هماهنگ شده با مشتری جهت ارسال با پست...">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-warning fw-bold">ثبت در لیست انتظار مرجوعی</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Station 3: Edit Tracking / Shipping Method / Append Note for In-Transit Return -->
<div class="modal fade" id="s3EditInTransitModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-pencil-square"></i> ویرایش پیگیری و یادداشت مرجوعی در مسیر</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form id="s3EditInTransitForm">
                <div class="modal-body">
                    <input type="hidden" id="s3EditItUnitId">
                    <div class="alert alert-secondary small py-2 mb-3" id="s3EditItInfo"></div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label fw-bold small">روش ارسال برگشتی</label>
                            <select id="s3EditItMethod" class="form-select">
                                <option value="POST">پست</option>
                                <option value="TIPAX">تیپاکس</option>
                                <option value="COURIER">پیک</option>
                                <option value="IN_PERSON">تحویل حضوری</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold small">کد رهگیری پستی / تیپاکس</label>
                            <input type="text" id="s3EditItTracking" class="form-control" style="direction:ltr;" placeholder="کد رهگیری...">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">افزودن یادداشت جدید (با نام کاربر و ساعت ثبت می‌شود)</label>
                        <textarea id="s3EditItNote" class="form-control" rows="2" placeholder="مثلاً با مشتری تماس گرفته شد، کد رهگیری جدید اعلام گردید..."></textarea>
                    </div>
                    <div class="border rounded p-2 bg-light">
                        <div class="fw-bold small mb-2">تاریخچه یادداشت‌ها:</div>
                        <div id="s3EditItNotesHistory" class="small text-muted" style="max-height: 180px; overflow-y: auto;"></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">بستن</button>
                    <button type="submit" class="btn btn-primary fw-bold">ذخیره تغییرات و یادداشت</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Station 3: Cancel In-Transit Return Modal -->
<div class="modal fade" id="s3CancelReturnModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-secondary text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-arrow-counterclockwise"></i> انصراف از مرجوعی</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form id="s3CancelReturnForm">
                <div class="modal-body">
                    <input type="hidden" id="s3CancelItUnitId">
                    <div class="alert alert-light border small" id="s3CancelItInfo"></div>
                    <div class="small text-muted mb-2">سفارش بدون هیچ تغییر موجودی یا حسابداری به وضعیت قبلی (ارسال/تحویل‌شده) بازمی‌گردد.</div>
                    <label class="form-label fw-bold small">دلیل انصراف (اختیاری)</label>
                    <input type="text" id="s3CancelItReason" class="form-control" placeholder="مثلاً مشتری از مرجوع کردن منصرف شد...">
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-danger fw-bold">تایید بازگشت به وضعیت قبلی</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Station 4: Two-Step Manager Cutover Confirmation Modal -->
<div class="modal fade" id="s4CutoverConfirmModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-danger border-2">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-shield-lock-fill"></i> تایید دو مرحله‌ای مدیر برای تثبیت نقطه شروع</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-danger small fw-bold">
                    هشدار مهم: تثبیت نقطه شروع روز اول، تراز پایه موجودی انبار اسنپ را در سیستم ثبت می‌کند و فقط یک‌بار هنگام راه‌اندازی انجام می‌شود.
                </div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="s4CutoverStep1Check">
                    <label class="form-check-label fw-bold small" for="s4CutoverStep1Check">
                        مرحله ۱: گزارش پیش‌نمایش را کامل بررسی کرده‌ام و مسئولیت تغییر تراز پایه را می‌پذیرم.
                    </label>
                </div>
                <div>
                    <label class="form-label fw-bold small">مرحله ۲: برای تایید قطعی عبارت «تثبیت» را در کادر زیر تایپ کنید:</label>
                    <input type="text" id="s4CutoverStep2Input" class="form-control text-center fw-bold" placeholder="تثبیت">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                <button type="button" class="btn btn-danger fw-bold" id="s4BtnCutoverFinalExecute" disabled>اجرای قطعی تثبیت روز اول</button>
            </div>
        </div>
    </div>
</div>

<!-- Reusable Generic Action Modal (Replaces raw confirm() and prompt() globally) -->
<div class="modal fade" id="opsActionModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header" id="opsActionModalHeader">
                <h5 class="modal-title fw-bold" id="opsActionModalTitle">تایید عملیات</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="opsActionModalForm">
                <div class="modal-body">
                    <p id="opsActionModalMessage" class="mb-3"></p>
                    <div id="opsActionModalFields"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-primary fw-bold" id="opsActionModalSubmitBtn">تایید</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
window.OPS_HUB_CONFIG = {
    apiBaseUrl: <?php echo json_encode(API_BASE_URL); ?>,
    apiKey: <?php echo json_encode(UI_API_KEY); ?>,
    currentUserId: <?php echo $current_user_id > 0 ? $current_user_id : 'null'; ?>,
    currentUsername: <?php echo json_encode($current_username); ?>,
    isManager: <?php echo $is_manager_user ? 'true' : 'false'; ?>,
    sandboxMode: <?php echo $is_sandbox_mode ? 'true' : 'false'; ?>,
    defaultStation: <?php echo json_encode($default_station); ?>,
    rbac: {
        canStation1: <?php echo $can_st1 ? 'true' : 'false'; ?>,
        canStation2: <?php echo $can_st2 ? 'true' : 'false'; ?>,
        canStation2Manual: <?php echo $can_st2_manual ? 'true' : 'false'; ?>,
        canStation2Pop: <?php echo $can_st2_pop ? 'true' : 'false'; ?>,
        canStation2Print: <?php echo $can_st2_print ? 'true' : 'false'; ?>,
        canStation3: <?php echo $can_st3 ? 'true' : 'false'; ?>,
        canStation4: <?php echo $can_st4 ? 'true' : 'false'; ?>,
        canDlq: <?php echo $can_dlq ? 'true' : 'false'; ?>,
        showPrices: <?php echo $show_prices ? 'true' : 'false'; ?>,
        showSalesSource: <?php echo $show_sales_source ? 'true' : 'false'; ?>,
        showCustomerPhone: <?php echo $show_customer_phone ? 'true' : 'false'; ?>,
        allowManualWarehouseOverride: <?php echo $allow_wh_override ? 'true' : 'false'; ?>,
        allowFreeSubstitution: <?php echo $allow_free_sub ? 'true' : 'false'; ?>,
        allowWithoutBarcode: <?php echo $allow_no_barcode ? 'true' : 'false'; ?>
    }
};
</script>
<script src="assets/js/JsBarcode.all.min.js?v=<?= @filemtime(__DIR__ . '/assets/js/JsBarcode.all.min.js') ?: 1; ?>"></script>
<script src="assets/js/oms_jalali.js?v=<?= @filemtime(__DIR__ . '/assets/js/oms_jalali.js') ?: 1; ?>"></script>
<script src="assets/js/online_ops_hub.js?v=<?= @filemtime(__DIR__ . '/assets/js/online_ops_hub.js') ?: time(); ?>"></script>

<?php require_once 'includes/footer.php'; ?>
