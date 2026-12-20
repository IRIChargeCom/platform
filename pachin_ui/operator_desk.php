<?php
$page_title = "میز کار سریع اپراتور (جمع‌آوری و تحویل)";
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
$eff_fields = $_SESSION['user_field_permissions'] ?? [];
$is_eff_admin = ($current_user_role === 'admin');

$can_access_desk = $is_eff_admin
    || pachin_has_effective_permission('oms_hub', ['oms_station_1', 'oms_station_2', 'snapp_orders', 'orders_manage'], $eff_perms, $current_user_role);

if (!$can_access_desk) {
    echo '<div class="container my-5"><div class="alert alert-danger"><i class="bi bi-shield-x"></i> شما مجوز دسترسی به میز کار اپراتور را ندارید.</div></div>';
    require_once 'includes/footer.php';
    exit();
}

$can_st1 = pachin_has_effective_permission('oms_station_1', [], $eff_perms, $current_user_role);
$can_st2 = pachin_has_effective_permission('oms_station_2', ['oms_station_2_express_pop', 'oms_station_2_print', 'snapp_orders'], $eff_perms, $current_user_role);
$can_st2_pop = pachin_has_effective_permission('oms_station_2_express_pop', ['oms_station_2', 'snapp_orders'], $eff_perms, $current_user_role);
$can_st2_print = pachin_has_effective_permission('oms_station_2_print', ['oms_station_2', 'snapp_orders'], $eff_perms, $current_user_role);
$can_wh_transfers = pachin_has_effective_permission('warehouse_transfers', ['stock_adjust', 'warehouse_management'], $eff_perms, $current_user_role);
$is_manager_user = ($is_eff_admin || pachin_has_effective_permission('warehouse_management', ['stock_adjust'], $eff_perms, $current_user_role));

$show_prices = $is_eff_admin || (($eff_fields['show_prices'] ?? true) !== false);
$show_sales_source = $is_eff_admin || (($eff_fields['show_sales_source'] ?? true) !== false);
$show_customer_phone = $is_eff_admin || (($eff_fields['show_customer_phone'] ?? true) !== false);
$allow_free_sub = $is_eff_admin || (($eff_fields['allow_free_substitution'] ?? true) !== false);
$allow_no_barcode = $is_eff_admin || (($eff_fields['allow_without_barcode'] ?? true) !== false);
$is_sandbox_mode = !empty($_SESSION['oms_sandbox_mode']);
?>

<style>
    .od-shell {
        max-width: 1380px;
        margin: 0 auto;
    }
    .od-topbar {
        background: var(--oms-surface);
        border: 1px solid var(--oms-border);
        border-radius: 16px;
        padding: 0.85rem 1.15rem;
        box-shadow: var(--card-shadow);
    }
    .od-live-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 0.3rem 0.75rem;
        border-radius: 999px;
        font-size: 0.78rem;
        font-weight: 700;
        background: var(--oms-success-soft);
        color: var(--oms-success);
        border: 1px solid rgba(5, 150, 105, 0.25);
    }
    .od-live-dot {
        width: 8px;
        height: 8px;
        border-radius: 50%;
        background: var(--oms-success);
        box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.6);
        animation: odPulseGreen 1.8s infinite;
    }
    @keyframes odPulseGreen {
        0% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.55); }
        70% { box-shadow: 0 0 0 8px rgba(16, 185, 129, 0); }
        100% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
    }

    /* Hero Cards matching user schematic */
    .od-hero-card {
        border-radius: 18px;
        padding: 1.15rem 1.25rem;
        border: 1px solid var(--oms-border);
        background: var(--oms-surface);
        box-shadow: var(--card-shadow);
        cursor: pointer;
        transition: transform 0.16s ease, box-shadow 0.16s ease, border-color 0.16s ease;
        height: 100%;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 1rem;
        text-decoration: none;
        color: var(--oms-text);
    }
    .od-hero-card:hover {
        transform: translateY(-2px);
        box-shadow: var(--card-shadow-hover);
        border-color: var(--oms-accent-border);
    }
    .od-hero-card.od-hero-primary {
        background: linear-gradient(135deg, #4F46E5 0%, #6366F1 100%);
        color: #FFFFFF !important;
        border-color: transparent;
    }
    .od-hero-card.od-hero-primary .od-hero-sub,
    .od-hero-card.od-hero-primary .small {
        color: rgba(255, 255, 255, 0.85) !important;
    }
    .od-hero-card.od-hero-primary i {
        color: #FFFFFF !important;
    }
    .od-hero-card.od-hero-primary .oms-kpi-icon {
        background: rgba(255, 255, 255, 0.2) !important;
        color: #FFFFFF !important;
    }
    .od-hero-card.od-hero-active {
        box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.25);
        border-color: var(--oms-accent);
    }
    .od-new-badge-box {
        min-width: 68px;
        text-align: center;
        flex-shrink: 0;
    }
    .od-new-count {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 56px;
        height: 54px;
        padding: 0 0.75rem;
        border-radius: 16px;
        font-size: 1.75rem;
        font-weight: 900;
        background: #E11D48;
        color: #FFFFFF;
        box-shadow: 0 6px 16px rgba(225, 29, 72, 0.34);
        line-height: 1;
    }
    .od-new-count.is-zero {
        background: var(--oms-surface-soft);
        color: var(--oms-muted);
        box-shadow: none;
        border: 1px solid var(--oms-border);
    }
    .od-hero-primary .od-new-count.is-zero {
        background: rgba(255, 255, 255, 0.16);
        color: #FFFFFF;
        border-color: rgba(255, 255, 255, 0.28);
    }
    .od-new-label {
        font-size: 0.78rem;
        font-weight: 800;
        color: #E11D48;
        margin-top: 4px;
    }
    .od-hero-primary .od-new-label {
        color: #FECDD3;
    }
    .od-new-count.is-zero + .od-new-label {
        color: var(--oms-muted);
    }
    .od-hero-primary .od-new-count.is-zero + .od-new-label {
        color: rgba(255, 255, 255, 0.7);
    }

    /* Central Smart Scanner Card */
    .od-scanner-card {
        background: var(--oms-surface);
        border: 1px solid var(--oms-border);
        border-radius: 18px;
        padding: 1.15rem 1.25rem;
        box-shadow: var(--card-shadow);
    }
    .od-smart-input-wrap {
        position: relative;
        display: flex;
        align-items: center;
        gap: 0.5rem;
    }
    .od-smart-input {
        flex: 1 1 auto;
        font-size: 1.15rem;
        font-weight: 700;
        padding: 0.85rem 1.15rem;
        border-radius: 14px;
        border: 2.5px solid var(--oms-accent);
        background: var(--oms-surface);
        color: var(--oms-text);
        box-shadow: 0 0 0 4px rgba(79, 70, 229, 0.08);
    }
    .od-smart-input:focus {
        outline: none;
        box-shadow: 0 0 0 5px rgba(79, 70, 229, 0.22);
    }
    .od-suggest-dropdown {
        position: absolute;
        top: calc(100% + 6px);
        right: 0;
        left: 0;
        z-index: 1055;
        background: var(--oms-surface);
        border: 1px solid var(--oms-border-strong);
        border-radius: 14px;
        box-shadow: 0 18px 36px rgba(15, 23, 42, 0.2);
        max-height: 310px;
        overflow-y: auto;
    }
    .od-suggest-item {
        padding: 0.65rem 0.9rem;
        border-bottom: 1px solid var(--oms-border);
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 0.75rem;
    }
    .od-suggest-item:last-child { border-bottom: none; }
    .od-suggest-item:hover {
        background: var(--oms-accent-soft);
    }

    /* Clean 2-Tab List Card */
    .od-list-card {
        background: var(--oms-surface);
        border: 1px solid var(--oms-border);
        border-radius: 18px;
        box-shadow: var(--card-shadow);
        overflow: hidden;
    }
    .od-tabs-header {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 0.75rem;
        padding: 0.85rem 1.15rem;
        border-bottom: 1px solid var(--oms-border);
    }
    .od-tab-btn {
        border: 1px solid transparent;
        background: transparent;
        color: var(--oms-text-secondary);
        font-weight: 800;
        font-size: 0.95rem;
        padding: 0.5rem 0.95rem;
        border-radius: 12px;
        display: inline-flex;
        align-items: center;
        gap: 0.5rem;
        transition: all 0.15s ease;
    }
    .od-tab-btn:hover {
        background: var(--oms-surface-soft);
        color: var(--oms-text);
    }
    .od-tab-btn.active {
        background: var(--oms-accent-soft);
        color: var(--oms-accent-text);
        border-color: var(--oms-accent-border);
    }
    .od-pick-row {
        cursor: pointer;
        transition: background-color 0.12s ease;
    }
    .od-pick-row:hover {
        background-color: var(--oms-accent-soft) !important;
    }
    .od-pick-row.od-row-urgent {
        background-color: rgba(225, 29, 72, 0.05);
    }
    body.dark .od-pick-row.od-row-urgent {
        background-color: rgba(244, 63, 94, 0.10);
    }

    /* Double-Scan Verification Modal */
    .od-verify-photo-wrap {
        width: 100%;
        max-width: 300px;
        height: 230px;
        margin: 0 auto;
        border-radius: 18px;
        border: 2px solid var(--oms-border);
        background: var(--oms-surface-soft);
        display: flex;
        align-items: center;
        justify-content: center;
        overflow: hidden;
    }
    .od-verify-photo-wrap img {
        width: 100%;
        height: 100%;
        object-fit: contain;
        background: #FFFFFF;
    }
    .od-size-giant {
        font-size: 2.3rem;
        font-weight: 900;
        padding: 0.3rem 1.35rem;
        border-radius: 14px;
        display: inline-block;
        line-height: 1.1;
    }
    .od-scan-pulse-box {
        border: 2px dashed var(--oms-accent);
        background: var(--oms-accent-soft);
        border-radius: 14px;
        padding: 0.85rem 1rem;
    }
    .od-scan-pulse-box.is-error {
        border-color: var(--oms-danger);
        background: var(--oms-danger-soft);
    }

    /* Courier Handover Item Rows */
    .od-handover-item {
        border: 1.5px solid var(--oms-border);
        border-radius: 14px;
        padding: 0.75rem 0.9rem;
        background: var(--oms-surface);
        transition: all 0.16s ease;
        cursor: pointer;
    }
    .od-handover-item:hover {
        border-color: var(--oms-accent-border);
    }
    .od-handover-item.is-pending-confirm {
        border-color: var(--oms-accent);
        box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.18);
        background: var(--oms-accent-soft);
    }
    .od-handover-item.is-verified {
        border-color: var(--oms-success);
        background: var(--oms-success-soft);
    }
    .od-handover-item.is-canceled {
        border-color: var(--oms-danger);
        background: var(--oms-danger-soft);
        opacity: 0.78;
    }
    .od-pop-input {
        font-size: 2rem;
        font-weight: 900;
        letter-spacing: 8px;
        text-align: center;
        direction: ltr;
        border: 2.5px solid var(--oms-success);
        border-radius: 16px;
        padding: 0.75rem 1rem;
    }
    .od-pop-input:focus {
        box-shadow: 0 0 0 5px rgba(16, 185, 129, 0.22);
    }

    /* Camera Scanner Viewfinder */
    .od-camera-box {
        position: relative;
        width: 100%;
        max-height: 340px;
        border-radius: 16px;
        overflow: hidden;
        background: #000;
    }
    .od-camera-box video {
        width: 100%;
        height: 300px;
        object-fit: cover;
        display: block;
    }
    .od-camera-laser {
        position: absolute;
        left: 10%;
        right: 10%;
        top: 50%;
        height: 2px;
        background: #EF4444;
        box-shadow: 0 0 12px 2px rgba(239, 68, 68, 0.85);
        animation: odLaserSweep 2s ease-in-out infinite;
        pointer-events: none;
    }
    @keyframes odLaserSweep {
        0%, 100% { transform: translateY(-48px); }
        50% { transform: translateY(48px); }
    }

    /* Toast stack */
    .od-toast-stack {
        position: fixed;
        bottom: 1.2rem;
        left: 1.2rem;
        z-index: 1095;
        display: flex;
        flex-direction: column;
        gap: 0.5rem;
        max-width: 380px;
    }

    @media (max-width: 767.98px) {
        .od-smart-input-wrap {
            flex-wrap: wrap;
        }
        .od-smart-input {
            width: 100%;
            font-size: 1rem;
            padding: 0.7rem 0.9rem;
        }
        .od-hero-card {
            padding: 0.9rem 1rem;
        }
        .od-new-count {
            min-width: 48px;
            height: 46px;
            font-size: 1.4rem;
        }
        .od-size-giant {
            font-size: 1.75rem;
            padding: 0.25rem 1rem;
        }
        .od-pop-input {
            font-size: 1.55rem;
            letter-spacing: 5px;
        }
    }
</style>

<div class="od-shell">
    <!-- TOP BAR -->
    <div class="od-topbar mb-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <h5 class="mb-0 fw-bold d-flex align-items-center gap-2">
                <i class="bi bi-lightning-charge-fill" style="color: var(--oms-accent);"></i>
                <span>میز کار سریع اپراتور</span>
            </h5>
            <span class="od-live-pill" id="odLiveBadge">
                <span class="od-live-dot"></span>
                <span>Zero-Mouse WMS • متصل</span>
            </span>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2">
            <div class="form-check form-switch m-0 px-2 py-1 rounded-3 d-flex align-items-center gap-2" style="background: var(--oms-surface-soft); border: 1px solid var(--oms-border);" title="در صورت ورود سفارش جدید، فیش فاکتور و بارکد اقلام به صورت خودکار توسط مامور محلی چاپ شود (تنظیم سراسری سرور)">
                <input class="form-check-input m-0" type="checkbox" id="odAutoPrintToggle">
                <label class="form-check-label small fw-bold" for="odAutoPrintToggle" style="cursor:pointer;">چاپ خودکار سفارش جدید</label>
            </div>

            <a href="staging_warehouse.php" class="btn btn-sm btn-outline-info fw-bold" title="مشاهده موجودی سبد ارسال و کالاهای کنارگذاشته‌شده">
                <i class="bi bi-basket2-fill"></i> سبد ارسال (کنارگذاری)
            </a>

            <a href="print_settings.php" class="btn btn-sm btn-outline-secondary fw-bold" title="تنظیمات کامل چاپ و پرینترها">
                <i class="bi bi-printer"></i> تنظیمات چاپ
            </a>

            <button type="button" class="btn btn-sm btn-outline-secondary fw-bold" id="odBtnManualRefresh" title="بروزرسانی آنی لیست‌ها">
                <i class="bi bi-arrow-clockwise"></i> بروزرسانی
            </button>

            <a href="online_ops_hub.php?tab=cancellations" class="btn btn-sm btn-outline-danger fw-bold position-relative" id="odCancelAlertsLink" title="مشاهده کنسلی‌ها و پیگیری سفارش‌های لغوشده اسنپ">
                <i class="bi bi-telephone-x-fill"></i> کنسلی‌ها
                <span class="badge bg-danger ms-1 d-none" id="odCancelAlertBadge">0</span>
            </a>

            <a href="online_ops_hub.php" class="btn btn-sm btn-outline-primary fw-bold">
                <i class="bi bi-sliders2"></i> نمای پیشرفته (ایستگاه ۱ تا ۴)
            </a>
        </div>
    </div>

    <!-- SANDBOX TEST BAR (Only when Sandbox Mode is active) -->
    <?php if ($is_sandbox_mode): ?>
    <div class="alert border-2 border-warning shadow-sm mb-3 py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2" style="background:#fff7ed; color:#9a3412; border-color:#f97316 !important;">
        <div class="fw-bold small">
            <i class="bi bi-cone-striped text-warning fs-5 me-1"></i>
            حالت آموزش فعال است (دیتابیس آزمایشی) — کد تحویل پیک آزمایشی: <code>123456</code>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-1">
            <button type="button" class="btn btn-sm btn-primary fw-bold" id="odSbSpawnExpress">
                <i class="bi bi-plus-circle"></i> ورود سفارش اکسپرس تستی + بارکد
            </button>
            <button type="button" class="btn btn-sm btn-warning fw-bold" id="odSbSpawnNormal">
                <i class="bi bi-box-seam"></i> ورود سفارش انبار تستی
            </button>
            <form method="POST" action="sandbox_toggle.php" class="d-inline">
                <input type="hidden" name="enable" value="0">
                <input type="hidden" name="redirect" value="operator_desk.php">
                <button type="submit" class="btn btn-sm btn-dark fw-bold">خروج به سیستم واقعی</button>
            </form>
        </div>
    </div>
    <?php else: ?>
    <?php if ($is_manager_user): ?>
    <div class="d-flex justify-content-end mb-2">
        <form method="POST" action="sandbox_toggle.php" class="d-inline">
            <input type="hidden" name="enable" value="1">
            <input type="hidden" name="redirect" value="operator_desk.php">
            <button type="submit" class="btn btn-xs btn-outline-warning text-dark fw-bold">
                <i class="bi bi-mortarboard-fill"></i> تست در حالت آموزش (شبیه‌سازی)
            </button>
        </form>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <!-- TOP 3 BIG HERO CARDS (Matching Schematic) -->
    <div class="row g-3 mb-3">
        <!-- Card 1: Normal / Warehouse Commitments -->
        <div class="col-12 col-md-4">
            <div class="od-hero-card" id="odCardNormal" onclick="OperatorDesk.filterPickScope('normal')">
                <div>
                    <div class="d-flex align-items-center gap-2 mb-1 small fw-bold" style="color: var(--oms-muted);">
                        <i class="bi bi-box-seam-fill fs-5" style="color: var(--oms-accent);"></i>
                        <span>ارسال به انبار (عادی)</span>
                    </div>
                    <div class="fs-3 fw-black fw-bold mb-0"><span id="odNormalReadyCount">0</span> <small class="fs-6 fw-normal od-hero-sub" style="color: var(--oms-muted);">سفارش</small></div>
                    <div class="od-hero-sub small" style="color: var(--oms-muted);">آماده تحویل به انبار</div>
                </div>
                <div class="od-new-badge-box">
                    <div class="od-new-count is-zero" id="odNormalNewCount">0</div>
                    <div class="od-new-label">جدید</div>
                </div>
            </div>
        </div>

        <!-- Card 2: Express / Website / FBM -->
        <div class="col-12 col-md-4">
            <div class="od-hero-card" id="odCardExpress" onclick="OperatorDesk.filterPickScope('express')">
                <div>
                    <div class="d-flex align-items-center gap-2 mb-1 small fw-bold" style="color: var(--oms-muted);">
                        <i class="bi bi-bicycle fs-5" style="color: var(--oms-accent);"></i>
                        <span>ارسال‌های اکسپرس <?= $show_sales_source ? '/ سایت' : '' ?></span>
                    </div>
                    <div class="fs-3 fw-bold mb-0"><span id="odExpressReadyCount">0</span> <small class="fs-6 fw-normal" style="color:var(--oms-muted);">آماده تحویل پیک</small></div>
                    <div class="small" style="color: var(--oms-muted);">کلیک برای نمایش اکسپرس‌ها</div>
                </div>
                <div class="od-new-badge-box">
                    <div class="od-new-count is-zero" id="odExpressNewCount">0</div>
                    <div class="od-new-label">جدید</div>
                </div>
            </div>
        </div>

        <!-- Card 3: Quick Handover / Warehouse Transfers -->
        <div class="col-12 col-md-4">
            <div class="d-flex flex-column gap-2 h-100">
                <div class="od-hero-card flex-grow-1 py-3" id="odCardCourierHandover" onclick="OperatorDesk.openCourierQuickSearch()">
                    <div class="d-flex align-items-center gap-3">
                        <span class="oms-kpi-icon" style="background: var(--oms-success-soft); color: var(--oms-success); width:46px; height:46px; font-size:1.35rem;">
                            <i class="bi bi-check2-circle"></i>
                        </span>
                        <div>
                            <div class="fw-bold fs-6">پیک آمد؟ تحویل سفارش</div>
                            <div class="small" style="color: var(--oms-muted);">جستجوی نام مشتری یا شماره سفارش</div>
                        </div>
                    </div>
                    <i class="bi bi-chevron-left" style="color: var(--oms-muted);"></i>
                </div>
                <?php if ($can_wh_transfers): ?>
                <a href="warehouse_transfers.php" class="od-hero-card py-2 px-3" style="height: auto;">
                    <div class="d-flex align-items-center gap-2 fw-bold small">
                        <i class="bi bi-arrow-left-right" style="color: var(--oms-accent);"></i>
                        <span>انتقال بین انبارها</span>
                    </div>
                    <i class="bi bi-box-arrow-up-left small" style="color: var(--oms-muted);"></i>
                </a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- CENTRAL SMART SCANNER BAR -->
    <div class="od-scanner-card mb-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
            <label for="odSmartInput" class="fw-bold small d-flex align-items-center gap-2 mb-0" style="color: var(--oms-text);">
                <i class="bi bi-upc-scan fs-5" style="color: var(--oms-accent);"></i>
                <span>اسکن بارکد برچسب / محصول یا جستجوی شماره سفارش و نام مشتری</span>
            </label>
            <div class="small" style="color: var(--oms-muted);">
                اسکن اول = عکس بزرگ مدل • اسکن دوم (یا <code>Enter</code>) = تایید
            </div>
        </div>

        <div class="od-smart-input-wrap">
            <input type="text" id="odSmartInput" class="od-smart-input" placeholder="بارکد U-123، کد کالا، شماره سفارش یا نام مشتری را اسکن یا تایپ کنید..." autocomplete="off">
            <button type="button" class="btn btn-primary fw-bold px-3 py-3 text-nowrap" id="odBtnCameraScan" title="باز کردن دوربین گوشی برای اسکن بارکد">
                <i class="bi bi-camera-fill fs-5"></i>
                <span class="ms-1">اسکن دوربین</span>
            </button>
            <button type="button" class="btn btn-outline-secondary fw-bold px-3 py-3 text-nowrap" id="odBtnSmartClear" title="پاک کردن کادر">
                <i class="bi bi-x-lg"></i>
            </button>
            <div id="odSuggestDropdown" class="od-suggest-dropdown d-none"></div>
        </div>
    </div>

    <!-- CLEAN 2-TAB OPERATIONAL LIST -->
    <div class="od-list-card">
        <div class="od-tabs-header">
            <div class="d-flex flex-wrap align-items-center gap-2">
                <button type="button" class="od-tab-btn active" id="odTabBtnPick" onclick="OperatorDesk.switchMainTab('pick')">
                    <i class="bi bi-basket2-fill"></i>
                    <span>لیست جمع‌آوری (نیازمند کنارگذاری)</span>
                    <span class="badge bg-danger rounded-pill" id="odTabPickBadge">0</span>
                </button>
                <button type="button" class="od-tab-btn" id="odTabBtnReady" onclick="OperatorDesk.switchMainTab('ready')">
                    <i class="bi bi-truck"></i>
                    <span>آماده ارسال / تحویل به پیک</span>
                    <span class="badge bg-success rounded-pill" id="odTabReadyBadge">0</span>
                </button>
            </div>

            <div class="d-flex align-items-center gap-2" id="odScopeFilterWrap">
                <div class="btn-group btn-group-sm" role="group">
                    <button type="button" class="btn btn-primary fw-bold" id="odFilterAll" onclick="OperatorDesk.filterPickScope('all')">همه</button>
                    <button type="button" class="btn btn-outline-secondary fw-bold" id="odFilterExpress" onclick="OperatorDesk.filterPickScope('express')">اکسپرس / سایت</button>
                    <button type="button" class="btn btn-outline-secondary fw-bold" id="odFilterNormal" onclick="OperatorDesk.filterPickScope('normal')">انبار عادی</button>
                </div>
            </div>
        </div>

        <!-- TAB 1: UNIFIED PICKING LIST (TO BE SET ASIDE IMMEDIATELY) -->
        <div id="odPanePick" class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>کالا / مدل و سایز</th>
                        <th>سفارش / بارکد</th>
                        <th>انبار</th>
                        <th>تعداد</th>
                        <th class="text-center">عملیات سریع</th>
                    </tr>
                </thead>
                <tbody id="odPickTableBody">
                    <tr>
                        <td colspan="5" class="text-center py-5 text-muted">
                            <div class="spinner-border spinner-border-sm text-primary me-1"></div>
                            در حال دریافت سفارش‌های نیازمند کنارگذاری...
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- TAB 2: READY FOR COURIER / DRIVER HANDOVER -->
        <div id="odPaneReady" class="table-responsive d-none">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>مشتری / سفارش</th>
                        <th>اقلام بسته</th>
                        <th>نوع ارسال</th>
                        <th>وضعیت</th>
                        <th class="text-center">تحویل</th>
                    </tr>
                </thead>
                <tbody id="odReadyTableBody">
                    <tr>
                        <td colspan="5" class="text-center py-5 text-muted">موردی در صف تحویل نیست.</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- =========================================================================
     MODAL 1: DOUBLE-SCAN PICK VERIFICATION (1st scan = Big Photo, 2nd scan / Enter = Confirm)
     ========================================================================= -->
<div class="modal fade" id="odPickVerifyModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header border-bottom">
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <span class="badge bg-primary fs-6" id="odPvTypeBadge">اکسپرس</span>
                    <h5 class="modal-title fw-bold mb-0" id="odPvOrderTitle">تایید کنارگذاری کالا</h5>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-4 align-items-center">
                    <div class="col-md-5 text-center">
                        <div class="od-verify-photo-wrap mb-2" id="odPvPhotoBox">
                            <i class="bi bi-image display-3 text-muted"></i>
                        </div>
                        <div class="small font-monospace fw-bold" style="color: var(--oms-muted);" id="odPvBarcodeText">U-0</div>
                    </div>
                    <div class="col-md-7">
                        <div class="small mb-1" style="color: var(--oms-muted);" id="odPvCustomerMeta">-</div>
                        <h4 class="fw-bold mb-2" id="odPvProductName">-</h4>
                        <div class="d-flex flex-wrap align-items-center gap-3 mb-3">
                            <span class="badge bg-primary od-size-giant" id="odPvSizeBadge">سایز -</span>
                            <div>
                                <div class="small" style="color: var(--oms-muted);">انبار مبدا:</div>
                                <span class="badge bg-warning text-dark fs-6" id="odPvWarehouseBadge">-</span>
                            </div>
                        </div>

                        <div id="odPvSnappMetaRow" class="d-none border rounded-3 p-2 mb-3 bg-warning-subtle d-flex flex-wrap align-items-center justify-content-between gap-2 small">
                            <div>
                                <i class="bi bi-clock text-dark me-1"></i>
                                <strong>زمان تحویل:</strong>
                                <span id="odPvDeliveryTimeText">-</span>
                            </div>
                            <button type="button" class="btn btn-xs btn-success fw-bold d-none" id="odPvApproveSnappBtn">
                                <i class="bi bi-check2-circle"></i> تایید و آماده ارسال اسنپ
                            </button>
                        </div>

                        <!-- 2nd Scan Input Box -->
                        <div class="od-scan-pulse-box mb-3" id="odPvScanBox">
                            <div class="fw-bold small mb-2 d-flex align-items-center justify-content-between">
                                <span><i class="bi bi-upc-scan me-1"></i> اسکن مجدد برای تایید کنارگذاری:</span>
                                <span class="badge bg-dark">Enter = تایید | Esc = انصراف</span>
                            </div>
                            <div class="input-group">
                                <input type="text" id="odPvSecondScanInput" class="form-control fw-bold text-center" style="direction:ltr;" placeholder="همین بارکد را دوباره اسکن کنید یا Enter بزنید..." autocomplete="off">
                                <button type="button" class="btn btn-outline-primary fw-bold" id="odPvCameraBtn" title="اسکن با دوربین گوشی">
                                    <i class="bi bi-camera-fill"></i>
                                </button>
                            </div>
                            <div id="odPvMismatchAlert" class="text-danger small fw-bold mt-2 d-none"></div>
                        </div>

                        <div class="d-grid gap-2">
                            <button type="button" class="btn btn-success btn-lg fw-bold py-3" id="odPvConfirmBtn">
                                <i class="bi bi-check-circle-fill me-1"></i> تایید و کنار گذاشته شد (Enter)
                            </button>
                            <div class="d-flex flex-wrap gap-2">
                                <?php if ($can_st2_print): ?>
                                <button type="button" class="btn btn-outline-dark btn-sm flex-fill fw-bold" id="odPvPrintBtn">
                                    <i class="bi bi-printer"></i> چاپ فاکتور + بارکد
                                </button>
                                <?php endif; ?>
                                <?php if ($allow_free_sub): ?>
                                <button type="button" class="btn btn-outline-primary btn-sm flex-fill fw-bold d-none" id="odPvToggleSubBtn">
                                    <i class="bi bi-arrow-left-right"></i> جایگزینی سایز/کالا
                                </button>
                                <?php endif; ?>
                                <button type="button" class="btn btn-outline-danger btn-sm flex-fill fw-bold d-none" id="odPvCancelItemBtn">
                                    <i class="bi bi-x-octagon"></i> عدم موجودی (کنسل قلم)
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Optional Inline Substitution Drawer -->
                <div id="odPvSubDrawer" class="mt-3 pt-3 border-top d-none">
                    <label class="form-label fw-bold small text-primary">جستجوی کالای جایگزین (نام مدل، رنگ، سایز یا SKU):</label>
                    <input type="text" id="odPvSubSearchInput" class="form-control mb-2" placeholder="مثلاً «شیما مشکی ۴۲»..." autocomplete="off">
                    <div id="odPvSubResults" class="list-group" style="max-height: 190px; overflow-y: auto;"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- =========================================================================
     MODAL 2: TWO-STEP COURIER HANDOVER (Step 1: Item Scan Checklist + Partial/Sub -> Step 2: POP & Customer)
     ========================================================================= -->
<div class="modal fade" id="odHandoverModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header border-bottom">
                <div>
                    <h5 class="modal-title fw-bold mb-0 d-flex align-items-center gap-2">
                        <i class="bi bi-bicycle text-success"></i>
                        <span id="odHoCustomerTitle">تحویل سفارش به پیک</span>
                        <span class="badge bg-dark font-monospace" id="odHoOrderBadge">#-</span>
                    </h5>
                    <div class="small" style="color: var(--oms-muted);" id="odHoMetaLine">-</div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>

            <div class="modal-body p-4">
                <!-- STEP 1: SCAN & VERIFY EACH ITEM -->
                <div id="odHoStep1">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="fw-bold small"><i class="bi bi-upc-scan text-primary me-1"></i> اسکن بارکد اقلام سبد (یا کلیک روی هر کالا):</span>
                        <span class="badge bg-primary fs-6" id="odHoProgressBadge">0 / 0 تایید شده</span>
                    </div>

                    <div class="input-group mb-3">
                        <input type="text" id="odHoScanInput" class="form-control form-control-lg fw-bold text-center" style="direction:ltr;" placeholder="اسکن بارکد U-123 یا کد کالا..." autocomplete="off">
                        <button type="button" class="btn btn-primary fw-bold px-3" id="odHoCameraBtn" title="اسکن با دوربین گوشی">
                            <i class="bi bi-camera-fill fs-5"></i>
                        </button>
                    </div>

                    <!-- Inline Photo Preview Card when 1st Scan / Tap happens -->
                    <div id="odHoConfirmPreview" class="card border-primary mb-3 d-none">
                        <div class="card-body p-3">
                            <div class="row g-3 align-items-center">
                                <div class="col-4 col-sm-3 text-center">
                                    <div id="odHoPreviewPhoto" class="rounded-3 border bg-white d-flex align-items-center justify-content-center" style="height: 92px; overflow:hidden;"></div>
                                </div>
                                <div class="col-8 col-sm-9">
                                    <div class="small text-primary fw-bold mb-1">اسکن اول ثبت شد — عکس را چک کن و دوباره اسکن کن (یا Enter بزن):</div>
                                    <div class="fw-bold fs-6" id="odHoPreviewTitle">-</div>
                                    <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                                        <span class="badge bg-primary fs-6" id="odHoPreviewSize">سایز -</span>
                                        <button type="button" class="btn btn-success btn-sm fw-bold px-3" id="odHoPreviewConfirmBtn">
                                            <i class="bi bi-check-lg"></i> تایید این کالا (Enter)
                                        </button>
                                        <button type="button" class="btn btn-outline-secondary btn-sm" id="odHoPreviewCancelBtn">انصراف</button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Order Items List -->
                    <div id="odHoItemsList" class="d-flex flex-column gap-2 mb-3"></div>

                    <!-- Inline Substitution Box inside Handover (if triggered from ⋮ menu) -->
                    <div id="odHoSubBox" class="p-3 rounded-3 border mb-3 d-none" style="background: var(--oms-surface-soft);">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="fw-bold small text-primary" id="odHoSubBoxTitle">جایگزینی کالا</span>
                            <button type="button" class="btn-close btn-sm" onclick="document.getElementById('odHoSubBox').classList.add('d-none')"></button>
                        </div>
                        <input type="text" id="odHoSubSearchInput" class="form-control form-control-sm mb-2" placeholder="جستجوی مدل، رنگ، سایز یا SKU جایگزین..." autocomplete="off">
                        <div id="odHoSubResults" class="list-group" style="max-height: 170px; overflow-y: auto;"></div>
                    </div>

                    <!-- Partial Delivery Warning Box (shown only if user clicks Next with unverified items) -->
                    <div id="odHoPartialWarnBox" class="alert alert-warning border-warning d-none mb-3">
                        <div class="fw-bold mb-1"><i class="bi bi-exclamation-triangle-fill me-1"></i> تحویل ناقص (عدم موجودی)</div>
                        <div class="small mb-2" id="odHoPartialWarnText"></div>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-danger btn-sm fw-bold" id="odHoConfirmPartialBtn">
                                بله، اقلام تاییدنشده کنسل (عدم موجودی) شوند و ادامه بده
                            </button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="document.getElementById('odHoPartialWarnBox').classList.add('d-none')">
                                بازگشت و اسکن بقیه اقلام
                            </button>
                        </div>
                    </div>

                    <div class="d-flex justify-content-between align-items-center pt-2 border-top gap-2">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">بستن</button>
                        <button type="button" class="btn btn-success btn-lg fw-bold px-4" id="odHoGoStep2Btn">
                            ادامه و ثبت تحویل به پیک <i class="bi bi-arrow-left ms-1"></i>
                        </button>
                    </div>
                </div>

                <!-- STEP 2: CLEAN POP CODE & CUSTOMER DETAILS -->
                <div id="odHoStep2" class="d-none">
                    <div class="alert alert-success py-2 px-3 small fw-bold mb-3 d-flex justify-content-between align-items-center">
                        <span><i class="bi bi-check-circle-fill me-1"></i> <span id="odHoStep2Summary">اقلام تایید شدند — آماده ثبت کد پیک</span></span>
                        <button type="button" class="btn btn-xs btn-outline-success" id="odHoBackStep1Btn">بازگشت به لیست کالاها</button>
                    </div>

                    <form id="odHoPopForm">
                        <div class="mb-3 text-center" id="odHoPopFieldWrap">
                            <label class="form-label fw-bold text-success mb-2 fs-6" id="odHoPopLabel">
                                <i class="bi bi-key-fill text-warning me-1"></i> کد تحویل اعلامی پیک (POP)
                            </label>
                            <input type="text" id="odHoPopInput" class="form-control od-pop-input" placeholder="------" inputmode="numeric" maxlength="12" autocomplete="off">
                            <?php if ($is_sandbox_mode): ?>
                            <div class="small text-muted mt-1">در حالت آموزش کد <code>123456</code> را وارد کنید.</div>
                            <?php endif; ?>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-6 <?= !$show_customer_phone ? 'd-none' : '' ?>">
                                <label class="form-label fw-bold small" id="odHoPhoneLabel">شماره موبایل مشتری (دریافت از پیک)</label>
                                <input type="tel" id="odHoPhoneInput" class="form-control text-center font-monospace" style="direction:ltr;" placeholder="09123456789" inputmode="tel">
                            </div>
                            <div class="<?= !$show_customer_phone ? 'col-12' : 'col-md-6' ?>">
                                <label class="form-label fw-bold small" id="odHoNeighborhoodLabel">محله / محدوده تحویل</label>
                                <input type="text" id="odHoNeighborhoodInput" class="form-control" placeholder="مثلاً هفت‌حوض، سعادت‌آباد...">
                            </div>
                        </div>

                        <div id="odHoPopError" class="alert alert-danger py-2 px-3 small d-none mb-3"></div>

                        <div class="d-grid gap-2">
                            <button type="submit" class="btn btn-success btn-lg fw-bold py-3" id="odHoFinalSubmitBtn">
                                <i class="bi bi-check2-all fs-5 me-1"></i> ثبت نهایی و تحویل به پیک
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- =========================================================================
     MODAL 3: MOBILE CAMERA BARCODE SCANNER (Rear Camera + Native BarcodeDetector)
     ========================================================================= -->
<div class="modal fade" id="odCameraModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header border-bottom">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-camera-video-fill text-primary me-1"></i> اسکن بارکد با دوربین گوشی</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>
            <div class="modal-body p-3 text-center">
                <div class="od-camera-box mb-2" id="odCameraBox">
                    <div id="odCameraReader" style="width:100%;"></div>
                    <video id="odCameraVideo" class="d-none" playsinline autoplay muted></video>
                    <div class="od-camera-laser"></div>
                </div>
                <div id="odCameraZoomWrap" class="d-none my-2 px-2">
                    <div class="d-flex justify-content-between align-items-center small fw-bold mb-1" style="color: var(--oms-text-secondary);">
                        <span><i class="bi bi-zoom-in me-1"></i> بزرگ‌نمایی دوربین</span>
                        <span id="odCameraZoomVal" class="font-monospace">1.5x</span>
                    </div>
                    <input type="range" class="form-range" id="odCameraZoomSlider" min="1" max="3" step="0.1" value="1.5">
                </div>
                <div id="odCameraStatus" class="small fw-bold mb-2" style="color: var(--oms-muted);">دوربین را مقابل بارکد قرار دهید...</div>
                <div class="d-flex justify-content-center gap-2">
                    <button type="button" class="btn btn-sm btn-outline-warning fw-bold d-none" id="odCameraTorchBtn">
                        <i class="bi bi-flashlight-fill"></i> چراغ قوه
                    </button>
                    <button type="button" class="btn btn-sm btn-secondary fw-bold" data-bs-dismiss="modal">بستن دوربین</button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- =========================================================================
     MODAL 4: RECEIPT 57mm + PER-UNIT BARCODES PRINT PREVIEW
     ========================================================================= -->
<div class="modal fade" id="odPrintPreviewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header border-bottom">
                <h5 class="modal-title fw-bold mb-0" id="odPrintPreviewTitle"><i class="bi bi-printer me-1"></i> فاکتور ۵۷mm و بارکد اقلام</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body d-flex flex-wrap justify-content-center gap-3 bg-light" id="odPrintPreviewBody"></div>
            <div class="modal-footer flex-wrap gap-2">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">بستن</button>
                <button type="button" class="btn btn-warning fw-bold text-dark" id="odBtnSendPrintAgent">
                    <i class="bi bi-send-fill"></i> ارسال به پرینتر مغازه (ایجنت)
                </button>
                <button type="button" class="btn btn-outline-primary fw-bold" id="odBtnPrintLabelsBrowser">
                    <i class="bi bi-upc"></i> چاپ فقط بارکدها (مرورگر)
                </button>
                <button type="button" class="btn btn-primary fw-bold" id="odBtnPrintBrowser">
                    <i class="bi bi-printer-fill"></i> چاپ فاکتور + بارکد (مرورگر)
                </button>
            </div>
        </div>
    </div>
</div>

<!-- FLOATING TOAST STACK -->
<div id="odToastContainer" class="od-toast-stack"></div>

<script>
window.OPERATOR_DESK_CONFIG = {
    apiBaseUrl: <?php echo json_encode(API_BASE_URL); ?>,
    apiKey: <?php echo json_encode(UI_API_KEY); ?>,
    currentUserId: <?php echo $current_user_id > 0 ? $current_user_id : 'null'; ?>,
    currentUsername: <?php echo json_encode($current_username); ?>,
    isManager: <?php echo $is_manager_user ? 'true' : 'false'; ?>,
    sandboxMode: <?php echo $is_sandbox_mode ? 'true' : 'false'; ?>,
    rbac: {
        canStation1: <?php echo $can_st1 ? 'true' : 'false'; ?>,
        canStation2: <?php echo $can_st2 ? 'true' : 'false'; ?>,
        canStation2Pop: <?php echo $can_st2_pop ? 'true' : 'false'; ?>,
        canStation2Print: <?php echo $can_st2_print ? 'true' : 'false'; ?>,
        showPrices: <?php echo $show_prices ? 'true' : 'false'; ?>,
        showSalesSource: <?php echo $show_sales_source ? 'true' : 'false'; ?>,
        showCustomerPhone: <?php echo $show_customer_phone ? 'true' : 'false'; ?>,
        allowFreeSubstitution: <?php echo $allow_free_sub ? 'true' : 'false'; ?>,
        allowWithoutBarcode: <?php echo $allow_no_barcode ? 'true' : 'false'; ?>
    }
};
</script>
<script src="assets/js/JsBarcode.all.min.js?v=<?= @filemtime(__DIR__ . '/assets/js/JsBarcode.all.min.js') ?: 1; ?>"></script>
<script src="assets/js/html5-qrcode.min.js?v=<?= @filemtime(__DIR__ . '/assets/js/html5-qrcode.min.js') ?: 1; ?>"></script>
<script src="assets/js/oms_jalali.js?v=<?= @filemtime(__DIR__ . '/assets/js/oms_jalali.js') ?: 1; ?>"></script>
<script src="assets/js/operator_desk.js?v=<?= @filemtime(__DIR__ . '/assets/js/operator_desk.js') ?: time(); ?>"></script>

<?php require_once 'includes/footer.php'; ?>
