<?php
$page_title = "مرکز عملیات سفارشات آنلاین (WMS Hub)";
require_once 'includes/header.php';

$current_user_id = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
$current_user_role = $_SESSION['user_role'] ?? '';
$is_manager_user = ($current_user_role === 'admin' || in_array('stock_adjust', $_SESSION['user_permissions'] ?? [], true));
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
    }
    .express-order-card-item.active {
        background: #eff6ff;
        border-right-color: #2563eb;
    }
    body.dark .express-order-card-item.active {
        background: rgba(37, 99, 235, 0.22);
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
</style>

<!-- Full-Screen Flash Overlay (Green Ding / Red Block + 3-Key Express Substitution) -->
<div id="opsFlashOverlay" class="fullscreen-flash-overlay" tabindex="-1">
    <div id="opsFlashContent" class="text-center w-100" style="max-width: 780px;"></div>
</div>

<!-- GLOBAL HUB HEADER (Always Visible) -->
<div class="ops-hub-header mb-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <h4 class="mb-1 fw-bold d-flex align-items-center gap-2">
                <i class="bi bi-upc-scan text-info"></i>
                <span>مرکز عملیات سفارشات آنلاین</span>
                <span class="badge bg-success-subtle text-success border border-success fs-6">Zero-Mouse WMS</span>
            </h4>
            <div class="small text-white-50">
                اسکنر همیشه فوکوس | ثبت آنی محلی (&lt;100ms) | همگام‌سازی غیرمسدودکننده از طریق Outbox
            </div>
        </div>

        <div class="d-flex flex-wrap gap-2 align-items-center">
            <div class="ops-counter-pill" onclick="OpsHub.switchStation('normal')" title="پرش به صف بسته‌بندی">
                <div class="small text-white-50">آماده بسته‌بندی</div>
                <div class="fw-bold fs-5">
                    <span id="hdrPackTotal">0</span>
                    <small class="fs-6 text-info fw-normal">(N:<span id="hdrPackNormal">0</span> | E:<span id="hdrPackExpress">0</span> | FBM:<span id="hdrPackFbm">0</span>)</small>
                </div>
            </div>

            <div class="ops-counter-pill" onclick="OpsHub.switchStation('normal')" title="پرش به تحویل">
                <div class="small text-white-50">آماده تحویل اسنپ/پیک</div>
                <div class="fw-bold fs-5 text-warning">
                    <span id="hdrHandoverTotal">0</span>
                    <small class="fs-6 text-white-50 fw-normal">(N:<span id="hdrHandoverNormal">0</span> | E:<span id="hdrHandoverExpress">0</span>)</small>
                </div>
            </div>

            <div class="ops-counter-pill" onclick="OpsHub.switchStation('returns')" title="پرش به دریافت مرجوعی">
                <div class="small text-white-50">انتظار مرجوعی</div>
                <div class="fw-bold fs-5 text-light" id="hdrReturnExpected">0</div>
            </div>

            <button type="button" class="btn btn-outline-warning fw-bold position-relative px-3 py-2" id="btnOpenDlqModal">
                <i class="bi bi-bug-fill"></i> صف خطا (DLQ)
                <span class="badge bg-danger ms-1" id="hdrDlqCount">0</span>
            </button>

            <a href="products.php?negative_stock=1" class="btn btn-outline-danger fw-bold px-3 py-2">
                <i class="bi bi-exclamation-octagon"></i> موجودی منفی
            </a>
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

<!-- STATION TABS -->
<div class="d-flex flex-wrap gap-2 mb-3">
    <button type="button" class="btn btn-primary station-tab-btn" id="tabBtnNormal" onclick="OpsHub.switchStation('normal')">
        <i class="bi bi-printer-fill"></i> ایستگاه ۱: تحویل Normal + چاپ BIXOLON
    </button>
    <button type="button" class="btn btn-outline-primary station-tab-btn" id="tabBtnExpress" onclick="OpsHub.switchStation('express')">
        <i class="bi bi-lightning-charge-fill"></i> ایستگاه ۲: Express / FBM / SBS + POP
    </button>
    <button type="button" class="btn btn-outline-primary station-tab-btn" id="tabBtnReturns" onclick="OpsHub.switchStation('returns')">
        <i class="bi bi-arrow-return-left"></i> ایستگاه ۳: دریافت مرجوعی فیزیکی
    </button>
    <div class="ms-auto d-flex align-items-center gap-2">
        <span id="opsToastBox" class="badge bg-dark fs-6 py-2 px-3 d-none"></span>
    </div>
</div>

<!-- =========================================================================
     STATION 1: NORMAL HANDOVER + BIXOLON PRINT-CONFIRMED COMMIT
     ========================================================================= -->
<div id="stationNormal" class="station-pane">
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
                <div class="col-md-3">
                    <div class="d-flex justify-content-between small fw-bold mb-1">
                        <span>تعهد: <span id="s1CommStats" class="text-primary">0/0</span></span>
                        <span>امانی: <span id="s1ConsStats" class="text-info">0/0</span></span>
                    </div>
                    <div class="progress" style="height: 22px;">
                        <div id="s1ProgressBar" class="progress-bar bg-success fw-bold" style="width: 0%">0 / 0</div>
                    </div>
                </div>
                <div class="col-md-3 text-end">
                    <button type="button" class="btn btn-success btn-lg w-100 fw-bold" id="s1BtnBatchHandover" disabled>
                        <i class="bi bi-truck"></i>
                        ثبت تحویل محموله به اسنپ (<span id="s1PackedReadyCount">0</span>)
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
                    <label class="form-label fw-bold text-primary"><i class="bi bi-upc-scan"></i> اسکن بارکد داخلی جعبه کفش (مسیر ۰ کلیک + قفل BIXOLON)</label>
                    <input type="text" id="s1BarcodeInput" class="form-control scanner-input-giant" placeholder="بارکد جعبه را اسکن کنید و Enter بزنید..." autocomplete="off">
                    <div class="d-flex justify-content-between align-items-center mt-2 small text-muted">
                        <span>جایگزینی سایز در Normal اکیداً ممنوع است (خطای قرمز سخت).</span>
                        <div class="form-check form-switch mb-0">
                            <input class="form-check-input" type="checkbox" id="s1AutoConfirmLocalSpooler">
                            <label class="form-check-label" for="s1AutoConfirmLocalSpooler">تایید سریع اسپولر (در نبود عامل C#)</label>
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
            <div class="card shadow-sm h-100">
                <div class="card-header bg-primary-subtle fw-bold d-flex justify-content-between">
                    <span><i class="bi bi-box2-heart"></i> تعهد سفارش (COMMITMENT) و امانی در انتظار اسکن</span>
                    <span class="badge bg-primary" id="s1DueCountBadge">0</span>
                </div>
                <div class="card-body p-0" style="max-height: 430px; overflow-y: auto;">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>نوع</th>
                                <th>سفارش / SKU</th>
                                <th>کالا و سایز</th>
                                <th>انتخاب</th>
                            </tr>
                        </thead>
                        <tbody id="s1DueTableBody"></tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="card shadow-sm h-100">
                <div class="card-header bg-success-subtle fw-bold d-flex justify-content-between">
                    <span><i class="bi bi-check2-square"></i> لیبل‌خورده و آماده تحویل (PICKED_AND_PACKED)</span>
                    <span class="badge bg-success" id="s1PackedCountBadge">0</span>
                </div>
                <div class="card-body p-0" style="max-height: 430px; overflow-y: auto;">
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
                    <select id="s2VendorFilter" class="form-select form-select-sm" style="width: auto;"></select>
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
                    <div class="row g-3 align-items-center mb-3">
                        <div class="col-md-4 text-center">
                            <img id="s2OrderPhoto" src="" alt="تصویر کالا" class="img-fluid rounded-3 border shadow-sm d-none" style="max-height: 170px; object-fit: contain;">
                            <div id="s2OrderPhotoPlaceholder" class="border rounded-3 bg-light d-flex align-items-center justify-content-center text-muted" style="height: 150px;">
                                <i class="bi bi-image fs-1"></i>
                            </div>
                        </div>
                        <div class="col-md-8">
                            <div class="d-flex flex-wrap gap-2 mb-2">
                                <span class="badge bg-dark fs-6" id="s2OrderNumberBadge">#-</span>
                                <span class="badge bg-info text-dark fs-6" id="s2ShippingTypeBadge">EXPRESS</span>
                                <span class="badge bg-secondary fs-6" id="s2VendorBadge">-</span>
                                <span class="badge bg-warning text-dark fs-6" id="s2SourceLocBadge">انبار: -</span>
                            </div>
                            <h3 class="fw-bold mb-2" id="s2ModelTitle">-</h3>
                            <div class="d-flex flex-wrap align-items-center gap-3 mb-2">
                                <span class="fs-5 fw-bold text-secondary">رنگ: <span id="s2ColorName" class="text-dark">-</span></span>
                                <span class="badge bg-primary giant-size-badge" id="s2OrderedSize">-</span>
                            </div>
                            <div id="s2SubSummaryBadge" class="alert alert-warning py-2 px-3 fw-bold d-none mb-0"></div>
                        </div>
                    </div>

                    <hr>

                    <!-- Step A: Scan Box Barcode -->
                    <div id="s2ScanSection" class="mb-3">
                        <label class="form-label fw-bold text-primary"><i class="bi bi-upc-scan"></i> اسکن بارکد جعبه کفش</label>
                        <input type="text" id="s2BarcodeInput" class="form-control scanner-input-giant" placeholder="اسکن جعبه کفش..." autocomplete="off">
                    </div>

                    <!-- Step B: POP Input -->
                    <div id="s2PopSection" class="d-none">
                        <label class="form-label fw-bold text-success"><i class="bi bi-shield-check"></i> کد تحویل پیک اسنپ (POP Code) — <span class="kbd-hint bg-dark text-white">Enter</span></label>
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
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" id="s3TornLabelFallback">
                        <label class="form-check-label small fw-bold" for="s3TornLabelFallback">لیبل اسنپ مخدوش است (FIFO)</label>
                    </div>
                </div>
                <div class="col-md-2">
                    <button type="button" class="btn btn-outline-danger w-100 fw-bold" id="s3BtnCloseBatchLost">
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
                        ابتدا سریال لیبل اسنپ یا شماره سفارش را اسکن کنید (یا از لیست سمت چپ انتخاب کنید).
                    </div>

                    <div id="s3ActiveReturnPanel" class="d-none">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="badge bg-dark fs-6" id="s3RetOrderNum">#-</span>
                            <span class="badge bg-info text-dark fs-6" id="s3RetState">-</span>
                        </div>
                        <h5 class="fw-bold mb-1" id="s3RetProductName">-</h5>
                        <div class="small text-muted mb-2">SKU سفارش: <span class="font-monospace fw-bold" id="s3RetOrderedSku">-</span> (سایز <span id="s3RetOrderedSize">-</span>)</div>

                        <div id="s3RecordedSubBanner" class="alert alert-warning fw-bold d-none py-2"></div>

                        <div class="mb-3">
                            <label class="form-label fw-bold text-primary">اسکن ۲: بارکد جعبه کفش داخل بسته</label>
                            <input type="text" id="s3BoxBarcodeInput" class="form-control scanner-input-giant" placeholder="بارکد جعبه داخل بسته را اسکن کنید..." autocomplete="off">
                        </div>

                        <div id="s3SelfHealBanner" class="alert alert-warning fw-bold d-none"></div>

                        <!-- Damaged Photo Attachment (optional for F3) -->
                        <div class="mb-3">
                            <label class="form-label small fw-bold">پیوست عکس خسارت (اختیاری برای خرابی F3):</label>
                            <input type="file" id="s3DamagePhotoInput" accept="image/*" capture="environment" class="form-control form-control-sm">
                        </div>

                        <!-- 1-Key Condition Disposition -->
                        <div class="d-grid gap-2">
                            <button type="button" class="btn btn-success btn-lg fw-bold" id="s3BtnOkW1">
                                <span class="kbd-hint">Enter</span> سالم (ورود مستقیم به انبار ۱ ویانزا)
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
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="checkbox" id="s3AgreedPezhvakReturn" <?= $is_manager_user ? '' : 'disabled'; ?>>
                                <label class="form-check-label" for="s3AgreedPezhvakReturn">عودت توافقی به پژواک (فقط مدیر)</label>
                            </div>
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="checkbox" id="s3RefundPezhvakFee" disabled>
                                <label class="form-check-label" for="s3RefundPezhvakFee">برگشت کارمزد ۱۴٪</label>
                            </div>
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
                <div class="card-body p-0" style="max-height: 520px; overflow-y: auto;">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>سفارش / سریال</th>
                                <th>کالا / جایگزینی</th>
                                <th>وضعیت</th>
                                <th>انتخاب</th>
                            </tr>
                        </thead>
                        <tbody id="s3QueueTableBody"></tbody>
                    </table>
                </div>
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

<!-- Post-Shipment Mistake Correction Modal (Station 2 History) -->
<div class="modal fade" id="mistakeFixModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-warning-subtle">
                <h5 class="modal-title fw-bold">اصلاح کالای ارسالی (ثبت اشتباه سهوی)</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="mistakeFixForm">
                <div class="modal-body">
                    <input type="hidden" id="mistakeUnitId">
                    <div class="mb-2 small text-muted" id="mistakeOrderInfo"></div>
                    <div class="mb-3">
                        <label class="form-label fw-bold">بارکد یا SKU واقعی ارسال‌شده برای مشتری</label>
                        <input type="text" class="form-control form-control-lg" id="mistakeActualBarcode" style="direction:ltr; text-align:center;" required placeholder="بارکد یا SKU واقعی...">
                    </div>
                    <div class="mb-0">
                        <label class="form-label fw-bold small">توضیح</label>
                        <input type="text" class="form-control" id="mistakeNote" value="اشتباه سهوی در بسته‌بندی ارسال‌شده">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-warning fw-bold">ثبت اصلاح سند (SUBSTITUTION_RECONCILE)</button>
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
    isManager: <?php echo $is_manager_user ? 'true' : 'false'; ?>
};
</script>
<script src="assets/js/online_ops_hub.js?v=<?= @filemtime(__DIR__ . '/assets/js/online_ops_hub.js') ?: time(); ?>"></script>

<?php require_once 'includes/footer.php'; ?>
