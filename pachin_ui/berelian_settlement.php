<?php
$page_title = "حسابداری برلیان، دفتر معین امانی پژواک و کانال‌های فروش";
require_once 'includes/header.php';

$current_user_id = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
$current_username = $_SESSION['username'] ?? '';
$current_user_role = $_SESSION['user_role'] ?? '';
$eff_perms = $_SESSION['user_permissions'] ?? [];
$can_berelian_tab = pachin_has_effective_permission('berelian_settlement', ['accounting_documents'], $eff_perms, $current_user_role);
$can_pezhvak_tab = pachin_has_effective_permission('pezhvak_ledger', ['berelian_settlement', 'accounting_documents'], $eff_perms, $current_user_role);
$is_manager_user = ($current_user_role === 'admin' || $can_berelian_tab || $can_pezhvak_tab);
$is_sandbox_mode = !empty($_SESSION['oms_sandbox_mode']);
?>
<link rel="stylesheet" href="assets/css/persian-datepicker.min.css">
<script src="assets/js/persian-date.min.js"></script>
<script src="assets/js/persian-datepicker.min.js"></script>
<script src="assets/js/oms_jalali.js"></script>

<style>
    .ber-header-card {
        background: linear-gradient(135deg, #0f172a 0%, #1e3a5f 100%);
        color: #f8fafc;
        border-radius: 16px;
        padding: 1.15rem 1.4rem;
        box-shadow: 0 10px 24px rgba(15, 23, 42, 0.16);
    }
    .ber-kpi-card {
        border-radius: 14px;
        border: 1px solid rgba(15, 23, 42, 0.08);
        transition: transform 0.15s ease;
    }
    .ber-kpi-card:hover { transform: translateY(-2px); }
    .nav-pills .nav-link.active { font-weight: 700; }
    .diff-box {
        background: #f8fafc;
        border: 1px solid #cbd5e1;
        border-radius: 10px;
        padding: 0.75rem;
    }
    body.dark .diff-box {
        background: #1e293b;
        border-color: #334155;
    }
</style>

<div class="ber-header-card mb-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <h4 class="mb-1 fw-bold"><i class="bi bi-bank2 text-info"></i> پل حسابداری برلیان، دفتر معین امانی پژواک و کانال‌های فروش</h4>
            <div class="small text-white-50">تجمیع روزانه بر پایه قیمت خرید پاچین، کنترل دوطرفه تغییر اسناد برلیان، حساب جاری امانی (آماده اتصال حسابیکس) و رجیستری کانال‌ها</div>
        </div>
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <?php if (!$is_sandbox_mode): ?>
            <form method="POST" action="sandbox_toggle.php" class="d-inline">
                <input type="hidden" name="enable" value="1">
                <input type="hidden" name="redirect" value="berelian_settlement.php">
                <button type="submit" class="btn btn-sm btn-warning fw-bold">
                    <i class="bi bi-mortarboard-fill"></i> حالت آموزش (شبیهسازی)
                </button>
            </form>
            <?php endif; ?>
            <span id="berSafetyBadge" class="badge bg-warning text-dark fs-6 py-2 px-3">
                <i class="bi bi-shield-lock-fill"></i> در حال بررسی وضعیت ایمنی برلیان...
            </span>
            <span id="berAlertBadge" class="badge bg-secondary fs-6 py-2 px-3">
                هشدار ویرایش باز: <span id="berPendingAlertCount">0</span>
            </span>
        </div>
    </div>
</div>

<?php if ($is_sandbox_mode): ?>
<div class="alert border-2 border-warning shadow-sm sticky-top mb-3 py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2" style="background:#fff7ed; color:#9a3412; border-color:#f97316 !important; z-index:1030;">
    <div class="fw-bold small">
        <i class="bi bi-cone-striped text-warning fs-5 me-1"></i>
        حالت شبیهسازی و آموزش فعال است — دیتابیس آزمایشی (<code>dafeir_oms_sandbox</code>) | هیچ تغییری روی فروش واقعی، اسنپ، سایت یا برلیان اعمال نمیشود.
    </div>
    <div class="d-flex flex-wrap align-items-center gap-1">
        <button type="button" class="btn btn-sm btn-outline-danger fw-bold" id="berSbInitReset">ریست محیط آموزش</button>
        <form method="POST" action="sandbox_toggle.php" class="d-inline">
            <input type="hidden" name="enable" value="0">
            <input type="hidden" name="redirect" value="berelian_settlement.php">
            <button type="submit" class="btn btn-sm btn-dark fw-bold">خروج به سیستم واقعی</button>
        </form>
    </div>
</div>
<?php endif; ?>

<div class="toast-container position-fixed bottom-0 start-0 p-3" style="z-index: 10900;" id="berToastContainer"></div>

<!-- Workbench Tabs -->
<ul class="nav nav-pills mb-3 gap-2" id="berTabs" role="tablist">
    <?php if ($can_berelian_tab): ?>
    <li class="nav-item">
        <button class="nav-link active" id="tabBtnDailySync" data-rbac-section="berelian_daily_sync" data-bs-toggle="pill" data-bs-target="#paneDailySync" type="button">
            <i class="bi bi-calendar2-check"></i> ارسال تجمیعی روزانه برلیان
        </button>
    </li>
    <li class="nav-item">
        <button class="nav-link" id="tabBtnEditAlerts" data-rbac-section="berelian_edit_alerts" data-bs-toggle="pill" data-bs-target="#paneEditAlerts" type="button">
            <i class="bi bi-exclamation-triangle-fill text-warning"></i> هشدارهای ویرایش برلیان
            <span class="badge bg-danger ms-1 d-none" id="tabEditAlertPill">0</span>
        </button>
    </li>
    <?php endif; ?>
    <?php if ($can_pezhvak_tab): ?>
    <li class="nav-item">
        <button class="nav-link <?= !$can_berelian_tab ? 'active' : '' ?>" id="tabBtnPezhvak" data-rbac-section="pezhvak_ledger" data-bs-toggle="pill" data-bs-target="#panePezhvak" type="button">
            <i class="bi bi-journal-bookmark-fill"></i> حساب جاری / دفتر معین پژواک
        </button>
    </li>
    <?php endif; ?>
    <?php if ($can_berelian_tab): ?>
    <li class="nav-item">
        <button class="nav-link" id="tabBtnChannels" data-rbac-section="berelian_channels" data-bs-toggle="pill" data-bs-target="#paneChannels" type="button">
            <i class="bi bi-diagram-3-fill"></i> کانال‌های فروش پویا
        </button>
    </li>
    <li class="nav-item">
        <button class="nav-link" id="tabBtnSettings" data-rbac-section="berelian_settings" data-bs-toggle="pill" data-bs-target="#paneSettings" type="button">
            <i class="bi bi-sliders"></i> تنظیمات برلیان
        </button>
    </li>
    <?php endif; ?>
</ul>

<div class="tab-content">
    <!-- TAB 1: DAILY BATCH SYNC -->
    <div class="tab-pane fade <?= $can_berelian_tab ? 'show active' : '' ?>" id="paneDailySync">
        <div class="card shadow-sm mb-3">
            <div class="card-body">
                <div class="row g-3 align-items-end">
                    <div class="col-md-3">
                        <label class="form-label fw-bold small">تاریخ تجمیع (شمسی)</label>
                        <input type="text" id="berBatchDateShamsi" class="form-control fw-bold" autocomplete="off" placeholder="۱۴۰۵/۰۱/۰۱">
                        <input type="hidden" id="berBatchDate" value="">
                    </div>
                    <div class="col-md-4 d-flex gap-2">
                        <button type="button" class="btn btn-outline-primary fw-bold" id="btnPreviewBatch">
                            <i class="bi bi-eye"></i> پیش‌نمایش Dry-Run (بدون ارسال)
                        </button>
                        <button type="button" class="btn btn-success fw-bold" id="btnDispatchBatch">
                            <i class="bi bi-send-check"></i> ارسال دستی به برلیان
                        </button>
                    </div>
                    <div class="col-md-5 text-end small text-muted">
                        <div>ساعت برش خودکار: <strong id="lblCutoffTime">23:59</strong> | انبارهای حسابداری: <strong>W1 (پاندا) و W2 (پژواک)</strong></div>
                        <div>شرح خط برلیان به صورت خودکار فقط شامل <strong>شماره سفارش تمیز</strong> (&le;۵۰ کاراکتر) است.</div>
                    </div>
                </div>
            </div>
        </div>

        <div id="berPreviewContainer" class="mb-4"></div>

        <div class="card shadow-sm">
            <div class="card-header fw-bold d-flex justify-content-between align-items-center">
                <span><i class="bi bi-journal-text"></i> تاریخچه دسته‌های ارسالی به برلیان (oms_berelian_batches)</span>
                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="BerWorkbench.loadDashboard()">بروزرسانی</button>
            </div>
            <div class="card-body p-0 table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>کلید دسته</th>
                            <th>نوع</th>
                            <th>تاریخ (شمسی)</th>
                            <th>Tcode / مالیات</th>
                            <th>تعداد ردیف</th>
                            <th>جمع کل (M_kol)</th>
                            <th>شماره سند برلیان</th>
                            <th>وضعیت</th>
                            <th>کاربر</th>
                        </tr>
                    </thead>
                    <tbody id="berBatchHistoryBody"></tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- TAB 2: BRILIAN EDIT ALERTS -->
    <div class="tab-pane fade" id="paneEditAlerts">
        <div class="alert alert-info small">
            <strong>گارد حلقه برگشتی (Echo-Loop Guard):</strong> هر سندی که توسط پاچین در برلیان ثبت شده باشد با Snapshot مبنا مقایسه می‌شود. تبدیل پیش‌فاکتور به فاکتور بدون تغییر کالا کاملاً نادیده گرفته می‌شود؛ اما هرگونه تغییر در برلیان بدون تغییر خودکار موجودی پاچین، به‌عنوان هشدار در این بخش برای تایید مدیر ثبت می‌گردد.
        </div>
        <div id="berAlertsContainer"></div>
    </div>

    <!-- TAB 3: PEZHVAK CURRENT ACCOUNT LEDGER & UNIT SETTLEMENT -->
    <div class="tab-pane fade <?= (!$can_berelian_tab && $can_pezhvak_tab) ? 'show active' : '' ?>" id="panePezhvak">
        <!-- 6 Current Account KPI Cards -->
        <div class="row g-2 mb-3">
            <div class="col-md-2 col-6">
                <div class="card ber-kpi-card bg-light h-100">
                    <div class="card-body p-2">
                        <div class="small text-muted">مانده از دوره قبل</div>
                        <div class="fs-6 fw-bold text-dark mt-1" id="pezhKpiOpening">۰</div>
                    </div>
                </div>
            </div>
            <div class="col-md-2 col-6">
                <div class="card ber-kpi-card bg-primary-subtle h-100">
                    <div class="card-body p-2">
                        <div class="small text-muted">فروش امانی دوره</div>
                        <div class="fs-6 fw-bold text-primary mt-1" id="pezhKpiSales">۰</div>
                    </div>
                </div>
            </div>
            <div class="col-md-2 col-6">
                <div class="card ber-kpi-card bg-info-subtle h-100">
                    <div class="card-body p-2">
                        <div class="small text-muted">کارمزد دوره (<span id="pezhCommLbl">۱۴</span>٪)</div>
                        <div class="fs-6 fw-bold text-info-emphasis mt-1" id="pezhKpiComm">۰</div>
                    </div>
                </div>
            </div>
            <div class="col-md-2 col-6">
                <div class="card ber-kpi-card bg-warning-subtle h-100">
                    <div class="card-body p-2">
                        <div class="small text-muted">حواله‌های دستی / عودت</div>
                        <div class="small fw-bold mt-1" id="pezhKpiManual">۰</div>
                    </div>
                </div>
            </div>
            <div class="col-md-2 col-6">
                <div class="card ber-kpi-card bg-success-subtle h-100">
                    <div class="card-body p-2">
                        <div class="small text-muted">پرداخت‌های مرحله‌ای دوره</div>
                        <div class="fs-6 fw-bold text-success mt-1" id="pezhKpiPayments">۰</div>
                    </div>
                </div>
            </div>
            <div class="col-md-2 col-6">
                <div class="card ber-kpi-card bg-danger-subtle border-danger h-100">
                    <div class="card-body p-2">
                        <div class="small text-muted fw-bold">مانده قابل پرداخت (نهایی)</div>
                        <div class="fs-5 fw-bold text-danger mt-1" id="pezhKpiClosing">۰</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Period Filter & Action Bar -->
        <div class="card shadow-sm mb-3">
            <div class="card-body">
                <div class="row g-2 align-items-end">
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">انتخاب دوره بر اساس ماه شمسی</label>
                        <select id="pezhShamsiMonthSelect" class="form-select form-select-sm fw-bold"></select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold">از تاریخ (شمسی)</label>
                        <input type="text" id="pezhDateFromShamsi" class="form-control form-control-sm" autocomplete="off" placeholder="۱۴۰۵/۰۱/۰۱">
                        <input type="hidden" id="pezhDateFrom">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold">تا تاریخ (شمسی)</label>
                        <input type="text" id="pezhDateToShamsi" class="form-control form-control-sm" autocomplete="off" placeholder="۱۴۰۵/۱۲/۲۹">
                        <input type="hidden" id="pezhDateTo">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold">نوع ردیف</label>
                        <select id="pezhLedgerTypeFilter" class="form-select form-select-sm">
                            <option value="ALL">همه گردش‌ها</option>
                            <option value="CONSIGNMENT_SALE">فروش امانی</option>
                            <option value="COMMISSION">کارمزد امانی</option>
                            <option value="PAYMENT">پرداخت مرحله‌ای</option>
                            <option value="CONSIGNMENT_RETURN">عودت توافقی</option>
                            <option value="MANUAL_CREDIT">حواله بستانکاری دستی</option>
                            <option value="MANUAL_DEBIT">حواله بدهکاری دستی</option>
                        </select>
                    </div>
                    <div class="col-md-3 d-flex gap-1 flex-wrap">
                        <button type="button" class="btn btn-sm btn-primary fw-bold flex-grow-1" id="btnPezhFilter">اعمال فیلتر</button>
                        <button type="button" class="btn btn-sm btn-success fw-bold" id="btnOpenPezhPaymentModal">
                            <i class="bi bi-cash-stack"></i> ثبت پرداخت مرحله‌ای
                        </button>
                        <button type="button" class="btn btn-sm btn-warning fw-bold text-dark" id="btnOpenPezhVoucherModal">
                            <i class="bi bi-file-earmark-plus"></i> حواله دستی
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Sub-navigation inside Pezhvak Tab -->
        <ul class="nav nav-tabs mb-2" role="tablist">
            <li class="nav-item">
                <button class="nav-link active fw-bold" id="subtabLedgerBtn" data-bs-toggle="tab" data-bs-target="#subpaneLedger" type="button">
                    <i class="bi bi-list-columns-reverse"></i> دفتر معین / حساب جاری (Running Ledger)
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link fw-bold" id="subtabPayablesBtn" data-bs-toggle="tab" data-bs-target="#subpanePayables" type="button">
                    <i class="bi bi-card-checklist"></i> ریز واحدهای امانی (فروش به تفکیک کالا)
                </button>
            </li>
        </ul>

        <div class="tab-content">
            <!-- Running Ledger Subpane -->
            <div class="tab-pane fade show active" id="subpaneLedger">
                <div class="card shadow-sm">
                    <div class="card-body p-0 table-responsive">
                        <table class="table table-sm table-striped table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>تاریخ (شمسی)</th>
                                    <th>نوع سند</th>
                                    <th>مرجع / سفارش</th>
                                    <th>شرح / کالا</th>
                                    <th>بستانکار (+)</th>
                                    <th>بدهکار (-)</th>
                                    <th>مانده جاری</th>
                                    <th>اپراتور / اتصال حسابیکس</th>
                                </tr>
                            </thead>
                            <tbody id="pezhLedgerBody">
                                <tr><td colspan="8" class="text-center text-muted py-4">در حال بارگذاری...</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Individual Payables Breakdown Subpane -->
            <div class="tab-pane fade" id="subpanePayables">
                <div class="card shadow-sm mb-2">
                    <div class="card-body py-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div class="d-flex align-items-center gap-2">
                            <select id="pezhStatusFilter" class="form-select form-select-sm" style="width:auto;">
                                <option value="OPEN">فقط باز (OPEN)</option>
                                <option value="ALL">همه وضعیت‌ها</option>
                                <option value="SETTLED">تسویه‌شده (SETTLED)</option>
                                <option value="REVERSED_BY_AGREEMENT">عودت توافقی</option>
                            </select>
                            <span class="small text-muted" id="pezhUnitSummaryHint"></span>
                        </div>
                        <div class="input-group input-group-sm" style="max-width: 360px;">
                            <input type="text" id="pezhSettleRef" class="form-control" placeholder="شماره سند/پیگیری تسویه...">
                            <button type="button" class="btn btn-success fw-bold" id="btnSettlePezhvak">تسویه موارد انتخاب‌شده</button>
                        </div>
                    </div>
                </div>
                <div class="card shadow-sm">
                    <div class="card-body p-0 table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th><input type="checkbox" id="pezhSelectAll"></th>
                                    <th>سفارش / کانال</th>
                                    <th>کالا / سایز</th>
                                    <th>تاریخ (شمسی)</th>
                                    <th>مبلغ پایه</th>
                                    <th>کارمزد</th>
                                    <th>جمع قابل پرداخت</th>
                                    <th>وضعیت</th>
                                    <th>عملیات</th>
                                </tr>
                            </thead>
                            <tbody id="pezhTableBody"></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- TAB 4: DYNAMIC SALES CHANNELS (Full-Width Table + Collapsible Form Card — Zero Clipping) -->
    <div class="tab-pane fade" id="paneChannels">
        <div class="card shadow-sm mb-3">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span class="fw-bold"><i class="bi bi-diagram-3-fill text-primary me-1"></i> لیست کانال‌های فروش (oms_sales_channels)</span>
                <button type="button" class="btn btn-sm btn-primary fw-bold" data-bs-toggle="collapse" data-bs-target="#channelFormCollapse" aria-expanded="false" aria-controls="channelFormCollapse">
                    <i class="bi bi-plus-circle me-1"></i> افزودن / ویرایش کانال فروش
                </button>
            </div>
            <div class="collapse border-bottom" id="channelFormCollapse">
                <div class="p-3" style="background: var(--oms-surface-soft);">
                    <form id="channelSaveForm">
                        <div class="row g-3 align-items-end">
                            <div class="col-sm-6 col-md-3">
                                <label class="form-label small fw-bold">کد کانال (انگلیسی بزرگ)</label>
                                <input type="text" id="chCode" class="form-control form-control-sm" style="direction:ltr;" placeholder="مثلاً DIGIKALA" required>
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <label class="form-label small fw-bold">نام فارسی</label>
                                <input type="text" id="chName" class="form-control form-control-sm" placeholder="مثلاً دیجی‌کالا" required>
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <label class="form-label small fw-bold">نوع کانال</label>
                                <select id="chType" class="form-select form-select-sm">
                                    <option value="MARKETPLACE">مارکت‌پلیس (MARKETPLACE)</option>
                                    <option value="WEBSITE">وب‌سایت (WEBSITE)</option>
                                    <option value="IN_STORE">حضوری (IN_STORE)</option>
                                    <option value="OTHER">سایر (OTHER)</option>
                                </select>
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <label class="form-label small fw-bold">ترتیب نمایش</label>
                                <input type="number" id="chSort" class="form-control form-control-sm" value="70">
                            </div>
                            <div class="col-12 d-flex flex-wrap align-items-center justify-content-between gap-3 pt-1">
                                <div class="d-flex flex-wrap gap-3">
                                    <div class="form-check form-switch mb-0">
                                        <input class="form-check-input" type="checkbox" id="chActive" checked>
                                        <label class="form-check-label small fw-bold" for="chActive">فعال</label>
                                    </div>
                                    <div class="form-check form-switch mb-0">
                                        <input class="form-check-input" type="checkbox" id="chPrintReceipt" checked>
                                        <label class="form-check-label small fw-bold" for="chPrintReceipt">چاپ خودکار رسید ۵۷mm</label>
                                    </div>
                                    <div class="form-check form-switch mb-0">
                                        <input class="form-check-input" type="checkbox" id="chSnappSync">
                                        <label class="form-check-label small fw-bold" for="chSnappSync">
                                            متصل به API اسنپ‌شاپ
                                            <i class="bi bi-question-circle-fill text-info ms-1" data-bs-toggle="tooltip" title="فعال‌سازی همگام‌سازی مستقیم لیبل، کد تحویل پیک (POP) و موجودی انبار اسنپ (FBS) از طریق API اسنپ‌شاپ"></i>
                                        </label>
                                    </div>
                                </div>
                                <div class="d-flex gap-2">
                                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="collapse" data-bs-target="#channelFormCollapse">بستن فرم</button>
                                    <button type="submit" class="btn btn-primary btn-sm px-4 fw-bold"><i class="bi bi-check2-circle me-1"></i> ذخیره کانال</button>
                                </div>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
            <div class="card-body p-0 table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>کد</th>
                            <th>نام فارسی</th>
                            <th>نوع</th>
                            <th>
                                متصل به API اسنپ‌شاپ
                                <i class="bi bi-info-circle-fill text-info ms-1" data-bs-toggle="tooltip" title="مشخص می‌کند آیا سفارش‌های این کانال با API اسنپ‌شاپ (دریافت لیبل، ثبت POP و تطبیق موجودی FBS) همگام‌سازی شوند یا خیر."></i>
                            </th>
                            <th>چاپ رسید ۵۷mm</th>
                            <th>وضعیت</th>
                            <th>ترتیب</th>
                            <th>ویرایش</th>
                        </tr>
                    </thead>
                    <tbody id="channelsTableBody"></tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- TAB 5: BERELIAN SETTINGS -->
    <div class="tab-pane fade" id="paneSettings">
        <div class="card shadow-sm">
            <div class="card-header fw-bold">پیکربندی پل حسابداری برلیان و کارمزدها</div>
            <div class="card-body">
                <form id="berSettingsForm">
                    <div class="alert alert-warning mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="setSyncEnabled">
                            <label class="form-check-label fw-bold" for="setSyncEnabled">
                                فعال‌سازی ارسال اسناد به برلیان (<code>berelian_sync_enabled</code>) — قبل از Cutover نهایی خاموش (0) نگه دارید
                            </label>
                        </div>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fw-bold small">ساعت برش تجمیع روزانه (<code>berelian_daily_sync_time</code>)</label>
                            <input type="text" id="setSyncTime" class="form-control" value="23:59" placeholder="23:59">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold small">کد طرف‌حساب سفارش و مرجوعی آنلاین (<code>tcode</code>)</label>
                            <input type="number" id="setTcodeOnline" class="form-control" value="13">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold small">کد طرف‌حساب اصلاحات موجودی (<code>tcode</code>)</label>
                            <input type="number" id="setTcodeAdj" class="form-control" value="33">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold small">درصد ستون <code>maliat</code> برای اسناد آنلاین</label>
                            <input type="number" step="0.01" id="setMaliatOnline" class="form-control" value="14">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold small">درصد ستون <code>maliat</code> برای اصلاحات موجودی</label>
                            <input type="number" step="0.01" id="setMaliatAdj" class="form-control" value="0">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold small">درصد کارمزد امانی پژواک</label>
                            <input type="number" step="0.01" id="setPezhComm" class="form-control" value="14">
                        </div>
                    </div>
                    <div class="mt-3">
                        <button type="submit" class="btn btn-primary fw-bold px-4">ذخیره تنظیمات برلیان</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Pezhvak Staged Payment Modal -->
<div class="modal fade" id="pezhPaymentModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-cash-stack"></i> ثبت پرداخت مرحله‌ای / علی‌الحساب به پژواک</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form id="pezhPaymentForm">
                <div class="modal-body">
                    <div class="mb-2">
                        <label class="form-label small fw-bold">مبلغ پرداختی *</label>
                        <input type="number" min="1" step="1" class="form-control fw-bold" id="pezhPayAmount" required placeholder="مثلاً 5000000">
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">تاریخ پرداخت (شمسی) *</label>
                        <input type="text" class="form-control" id="pezhPayDateShamsi" autocomplete="off" required>
                        <input type="hidden" id="pezhPayDateGreg">
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">شماره پیگیری بانکی / حساب</label>
                        <input type="text" class="form-control" id="pezhPayRef" placeholder="مثلاً پایا ۴۸۱۹۲۰ یا شماره کارت...">
                    </div>
                    <div class="mb-0">
                        <label class="form-label small fw-bold">توضیحات</label>
                        <input type="text" class="form-control" id="pezhPayDesc" value="پرداخت مرحله‌ای / علی‌الحساب امانی پژواک">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-success fw-bold">ثبت در دفتر معین</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Pezhvak Manual Voucher Modal -->
<div class="modal fade" id="pezhVoucherModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-warning">
                <h5 class="modal-title fw-bold text-dark"><i class="bi bi-file-earmark-plus"></i> ثبت حواله بستانکاری / بدهکاری دستی</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="pezhVoucherForm">
                <div class="modal-body">
                    <div class="mb-2">
                        <label class="form-label small fw-bold">نوع حواله *</label>
                        <select class="form-select fw-bold" id="pezhVoucherType">
                            <option value="MANUAL_CREDIT">حواله بستانکاری دستی (افزایش طلب پژواک +)</option>
                            <option value="MANUAL_DEBIT">حواله بدهکاری دستی (کسر از طلب پژواک -)</option>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">مبلغ *</label>
                        <input type="number" min="1" step="1" class="form-control fw-bold" id="pezhVoucherAmount" required placeholder="مبلغ...">
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">تاریخ حواله (شمسی) *</label>
                        <input type="text" class="form-control" id="pezhVoucherDateShamsi" autocomplete="off" required>
                        <input type="hidden" id="pezhVoucherDateGreg">
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">شماره مرجع (اختیاری)</label>
                        <input type="text" class="form-control" id="pezhVoucherRef" placeholder="شماره سند یا توافق...">
                    </div>
                    <div class="mb-0">
                        <label class="form-label small fw-bold">شرح کامل حواله *</label>
                        <input type="text" class="form-control" id="pezhVoucherDesc" required placeholder="مثلاً تخفیف توافقی، هزینه بسته‌بندی یا تعدیل نرخ...">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-warning fw-bold text-dark">ثبت حواله در حساب جاری</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Reusable Action / Confirm / Note Modal (replaces alert/confirm/prompt) -->
<div class="modal fade" id="berActionModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header" id="berActionHeader">
                <h5 class="modal-title fw-bold" id="berActionTitle">تایید</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="berActionForm">
                <div class="modal-body">
                    <p id="berActionMsg" class="mb-2"></p>
                    <div id="berActionInputWrap" class="d-none">
                        <label class="form-label small fw-bold" id="berActionInputLabel">توضیح</label>
                        <input type="text" class="form-control" id="berActionInput">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-primary fw-bold" id="berActionSubmitBtn">تایید</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    const apiBase = <?php echo json_encode(API_BASE_URL); ?>;
    const apiKey = <?php echo json_encode(UI_API_KEY); ?>;
    const currentUserId = <?php echo $current_user_id > 0 ? $current_user_id : 'null'; ?>;
    const currentUsername = <?php echo json_encode($current_username); ?>;
    const isManager = <?php echo $is_manager_user ? 'true' : 'false'; ?>;
    const sandboxMode = <?php echo $is_sandbox_mode ? 'true' : 'false'; ?>;

    function esc(v) {
        return String(v ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    function fmtNum(v) {
        return Number(v || 0).toLocaleString('fa-IR');
    }
    function fmtDate(v) {
        return window.OmsJalali ? OmsJalali.formatDate(v) : String(v || '—');
    }
    function fmtDateTime(v) {
        return window.OmsJalali ? OmsJalali.formatDateTime(v) : String(v || '—');
    }

    function showToast(msg, type = 'success') {
        const container = document.getElementById('berToastContainer');
        const bg = type === 'danger' ? 'text-bg-danger' : (type === 'warning' ? 'text-bg-warning' : 'text-bg-success');
        const el = document.createElement('div');
        el.className = `toast align-items-center ${bg} border-0`;
        el.innerHTML = `<div class="d-flex"><div class="toast-body fw-bold">${esc(msg)}</div><button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button></div>`;
        container.appendChild(el);
        const t = new bootstrap.Toast(el, { delay: 4200 });
        t.show();
        el.addEventListener('hidden.bs.toast', () => el.remove());
    }

    function openActionModal({ title, message, showInput = false, inputLabel = 'توضیح', inputDefault = '', submitText = 'تایید', headerClass = 'bg-primary text-white', submitClass = 'btn-primary' }) {
        return new Promise((resolve) => {
            const modalEl = document.getElementById('berActionModal');
            document.getElementById('berActionHeader').className = `modal-header ${headerClass}`;
            document.getElementById('berActionTitle').textContent = title;
            document.getElementById('berActionMsg').textContent = message;
            const wrap = document.getElementById('berActionInputWrap');
            const inp = document.getElementById('berActionInput');
            if (showInput) {
                wrap.classList.remove('d-none');
                document.getElementById('berActionInputLabel').textContent = inputLabel;
                inp.value = inputDefault;
            } else {
                wrap.classList.add('d-none');
            }
            const btn = document.getElementById('berActionSubmitBtn');
            btn.textContent = submitText;
            btn.className = `btn fw-bold ${submitClass}`;

            let settled = false;
            const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
            const onSubmit = (e) => {
                e.preventDefault();
                settled = true;
                cleanup();
                modal.hide();
                resolve({ confirmed: true, value: inp.value.trim() });
            };
            const onHide = () => {
                if (!settled) {
                    settled = true;
                    cleanup();
                    resolve({ confirmed: false, value: '' });
                }
            };
            const form = document.getElementById('berActionForm');
            function cleanup() {
                form.removeEventListener('submit', onSubmit);
                modalEl.removeEventListener('hidden.bs.modal', onHide);
            }
            form.addEventListener('submit', onSubmit);
            modalEl.addEventListener('hidden.bs.modal', onHide);
            modal.show();
        });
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

    function renderPreview(preview) {
        const box = document.getElementById('berPreviewContainer');
        const batches = preview.batches || [];
        if (batches.length === 0) {
            box.innerHTML = '<div class="alert alert-secondary mb-0">هیچ ردیف ارسال‌نشده‌ای برای این تاریخ وجود ندارد.</div>';
            return;
        }
        box.innerHTML = batches.map((b) => `
            <div class="card shadow-sm border-primary mb-3">
                <div class="card-header bg-primary-subtle fw-bold d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span>
                        <span class="badge bg-dark">${esc(b.batch_type)} ${esc(b.direction || '')}</span>
                        طرف‌حساب (Tcode): <strong>${esc(b.tcode)}</strong> |
                        مالیات/کارمزد: <strong>${esc(b.maliat_percent)}%</strong>
                    </span>
                    <span class="badge bg-primary fs-6">جمع کل (M_kol): ${fmtNum(b.total_amount)}</span>
                </div>
                <div class="card-body p-0 table-responsive">
                    <table class="table table-sm table-striped mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>#</th>
                                <th>سفارش / مرجع</th>
                                <th>کانال</th>
                                <th>SKU</th>
                                <th>انبار</th>
                                <th>تعداد</th>
                                <th>قیمت خرید پاچین (Gh)</th>
                                <th>جمع با مالیات</th>
                                <th>توضیح خط برلیان (&le;۵۰ کاراکتر)</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${(b.lines || []).map((l) => `
                                <tr>
                                    <td>${esc(l.s_index)}</td>
                                    <td class="font-monospace fw-bold">${esc(l.order_ref)}</td>
                                    <td><span class="badge bg-info text-dark">${esc(l.channel_code)}</span></td>
                                    <td class="font-monospace">${esc(l.shipped_sku)}</td>
                                    <td>W${esc(l.warehouse_id)}</td>
                                    <td dir="ltr">${esc(l.quantity)}</td>
                                    <td>${fmtNum(l.purchase_price)}</td>
                                    <td class="fw-bold">${fmtNum(l.line_total_with_maliat)}</td>
                                    <td><span class="small font-monospace">${esc(l.line_comment)}</span></td>
                                </tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>
            </div>
        `).join('');
    }

    function renderBatches(batches) {
        const tbody = document.getElementById('berBatchHistoryBody');
        if (!batches || batches.length === 0) {
            tbody.innerHTML = '<tr><td colspan="9" class="text-center text-muted py-4">هنوز دسته‌ای ثبت نشده است.</td></tr>';
            return;
        }
        tbody.innerHTML = batches.map((b) => {
            const stCls = b.status === 'SYNCED' ? 'bg-success' : (b.status === 'FAILED' ? 'bg-danger' : 'bg-warning text-dark');
            return `
                <tr>
                    <td class="font-monospace small fw-bold">${esc(b.batch_key)}</td>
                    <td><span class="badge bg-secondary">${esc(b.batch_type)}</span></td>
                    <td>${esc(fmtDate(b.batch_date))}</td>
                    <td>T:${esc(b.tcode)} / ${esc(b.maliat_percent)}%</td>
                    <td>${esc(b.line_count)}</td>
                    <td class="fw-bold">${fmtNum(b.total_amount)}</td>
                    <td class="font-monospace">${b.document_number ? `#${esc(b.document_number)} (C:${esc(b.document_code)})` : '-'}</td>
                    <td><span class="badge ${stCls}">${esc(b.status)}</span></td>
                    <td class="small">${esc(b.created_by_username || 'system')}</td>
                </tr>
            `;
        }).join('');
    }

    function renderAlerts(alerts) {
        const box = document.getElementById('berAlertsContainer');
        if (!alerts || alerts.length === 0) {
            box.innerHTML = '<div class="alert alert-success">هیچ هشدار مغایرت یا ویرایش برلیان ثبت نشده است.</div>';
            return;
        }
        box.innerHTML = alerts.map((a) => {
            const isPending = a.status === 'PENDING';
            const stBadge = isPending
                ? '<span class="badge bg-danger">در انتظار تصمیم (PENDING)</span>'
                : (a.status === 'APPLIED_INTENTIONAL' ? '<span class="badge bg-success">تغییر عمدی اعمال شد</span>' : '<span class="badge bg-secondary">نادیده گرفته شد (سهوی)</span>');
            const matched = a.matched_lines || [];
            return `
                <div class="card shadow-sm mb-3 ${isPending ? 'border-danger' : ''}">
                    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div>
                            ${stBadge}
                            <strong class="ms-2">سند برلیان #${esc(a.document_number || a.document_code)}</strong>
                            <span class="text-muted small ms-2">دسته: ${esc(a.batch_key || '-')} | کاربر برلیان: ${esc(a.resolved_username || a.berelian_userno || 'نامشخص')}</span>
                        </div>
                        <small class="text-muted">${esc(fmtDateTime(a.created_at))}</small>
                    </div>
                    <div class="card-body">
                        <div class="row g-3">
                            ${matched.map((ml) => `
                                <div class="col-md-6">
                                    <div class="diff-box h-100">
                                        <div class="fw-bold small mb-1">
                                            <span class="badge bg-primary">${esc(ml.change_type)}</span>
                                            سفارش: ${esc(ml.order_ref || '-')} ${ml.customer_name ? `(${esc(ml.customer_name)})` : ''}
                                        </div>
                                        <div class="small">
                                            <div>ردیف اصلی پاچین: <strong class="font-monospace text-danger">${esc(ml.old_sku || '-')}</strong> (${esc(ml.line_comment || '')})</div>
                                            <div>تغییر ثبت‌شده در برلیان: <strong class="font-monospace text-success">${esc(ml.new_sku || 'حذف‌شده')}</strong> (انبار W${esc(ml.warehouse_id || 1)} | تعداد ${esc(ml.qty || 1)})</div>
                                        </div>
                                    </div>
                                </div>
                            `).join('')}
                        </div>
                        ${isPending ? `
                            <div class="mt-3 d-flex flex-wrap gap-2">
                                <button type="button" class="btn btn-success fw-bold" onclick="BerWorkbench.resolveAlert(${a.id}, 'APPLIED_INTENTIONAL')">
                                    <i class="bi bi-check2-circle"></i> تغییر عمدی بود (ثبت جایگزینی در پاچین)
                                </button>
                                <button type="button" class="btn btn-outline-secondary fw-bold" onclick="BerWorkbench.resolveAlert(${a.id}, 'IGNORED_ACCIDENTAL')">
                                    <i class="bi bi-x-circle"></i> سهوی بود (نادیده بگیر)
                                </button>
                            </div>
                        ` : `<div class="mt-2 small text-muted">تصمیم توسط: <strong>${esc(a.decided_by_username || '-')}</strong> در ${esc(fmtDateTime(a.decided_at))} ${a.decision_note ? `— ${esc(a.decision_note)}` : ''}</div>`}
                    </div>
                </div>
            `;
        }).join('');
    }

    function applySettingsUI(s) {
        const badge = document.getElementById('berSafetyBadge');
        if (s.berelian_sync_enabled) {
            badge.className = 'badge bg-success fs-6 py-2 px-3';
            badge.innerHTML = '<i class="bi bi-broadcast"></i> ارسال به برلیان: فعال (ON)';
        } else {
            badge.className = 'badge bg-warning text-dark fs-6 py-2 px-3';
            badge.innerHTML = '<i class="bi bi-shield-lock-fill"></i> ارسال به برلیان: خاموش / ایمن (OFF)';
        }
        document.getElementById('lblCutoffTime').textContent = s.berelian_daily_sync_time || '23:59';
        document.getElementById('setSyncEnabled').checked = Boolean(s.berelian_sync_enabled);
        document.getElementById('setSyncTime').value = s.berelian_daily_sync_time || '23:59';
        document.getElementById('setTcodeOnline').value = s.berelian_tcode_online ?? 13;
        document.getElementById('setTcodeAdj').value = s.berelian_tcode_adjustment ?? 33;
        document.getElementById('setMaliatOnline').value = s.berelian_maliat_percent_online ?? 14;
        document.getElementById('setMaliatAdj').value = s.berelian_maliat_percent_adjustment ?? 0;
        document.getElementById('setPezhComm').value = s.berelian_pezhvak_commission_percent ?? 14;
    }

    async function loadDashboard() {
        const bdate = document.getElementById('berBatchDate').value || '';
        const res = await apiCall(`berelian_ops.php?action=dashboard${bdate ? `&batch_date=${encodeURIComponent(bdate)}` : ''}`);
        if (!bdate && res.preview?.batch_date && window.OmsJalali) {
            OmsJalali.setPickerValue('#berBatchDateShamsi', '#berBatchDate', res.preview.batch_date);
        }
        applySettingsUI(res.settings || {});
        renderPreview(res.preview || {});
        renderBatches(res.batches || []);
        renderAlerts(res.alerts || []);
        const pCnt = res.pending_alert_count || 0;
        document.getElementById('berPendingAlertCount').textContent = pCnt;
        const pill = document.getElementById('tabEditAlertPill');
        pill.textContent = pCnt;
        pill.classList.toggle('d-none', pCnt <= 0);
    }

    async function resolveAlert(alertId, decision) {
        const defNote = decision === 'APPLIED_INTENTIONAL' ? 'تایید تغییر عمدی و اعمال جایگزینی' : 'تغییر سهوی حسابدار';
        const dlg = await openActionModal({
            title: decision === 'APPLIED_INTENTIONAL' ? 'تایید تغییر عمدی برلیان' : 'نادیده گرفتن تغییر سهوی',
            message: 'توضیح تصمیم مدیر برای ثبت در لاگ ممیزی:',
            showInput: true,
            inputLabel: 'توضیح (اختیاری)',
            inputDefault: defNote,
            submitText: 'ثبت تصمیم',
            headerClass: decision === 'APPLIED_INTENTIONAL' ? 'bg-success text-white' : 'bg-secondary text-white',
            submitClass: decision === 'APPLIED_INTENTIONAL' ? 'btn-success' : 'btn-secondary',
        });
        if (!dlg.confirmed) return;
        try {
            await apiCall('berelian_ops.php?action=resolve_alert', 'POST', { alert_id: alertId, decision, note: dlg.value || defNote });
            showToast('تصمیم روی هشدار با موفقیت ثبت شد.');
            await loadDashboard();
        } catch (err) {
            showToast(err.message, 'danger');
        }
    }

    const LEDGER_TYPE_META = {
        CONSIGNMENT_SALE: { label: 'فروش امانی', cls: 'bg-primary' },
        COMMISSION: { label: 'کارمزد امانی', cls: 'bg-info text-dark' },
        CONSIGNMENT_RETURN: { label: 'عودت توافقی', cls: 'bg-secondary' },
        PAYMENT: { label: 'پرداخت مرحله‌ای', cls: 'bg-success' },
        MANUAL_CREDIT: { label: 'حواله بستانکاری', cls: 'bg-warning text-dark' },
        MANUAL_DEBIT: { label: 'حواله بدهکاری', cls: 'bg-danger' },
    };

    async function loadPezhvak() {
        const st = document.getElementById('pezhStatusFilter').value;
        const df = document.getElementById('pezhDateFrom').value;
        const dt = document.getElementById('pezhDateTo').value;
        const etype = document.getElementById('pezhLedgerTypeFilter').value;
        const res = await apiCall(`pezhvak_ops.php?action=dashboard&status=${encodeURIComponent(st)}&entry_type=${encodeURIComponent(etype)}&date_from=${encodeURIComponent(df)}&date_to=${encodeURIComponent(dt)}`);
        const sum = res.summary || {};
        const led = res.ledger || {};
        const ps = led.period_summary || {};
        const commPct = res.commission_percent ?? led.commission_percent ?? 14;

        document.getElementById('pezhCommLbl').textContent = window.OmsJalali ? OmsJalali.toFaDigits(commPct) : commPct;
        document.getElementById('pezhKpiOpening').textContent = fmtNum(led.opening_balance ?? 0);
        document.getElementById('pezhKpiSales').textContent = fmtNum(ps.consignment_sales ?? 0);
        document.getElementById('pezhKpiComm').textContent = fmtNum(ps.commissions ?? 0);
        document.getElementById('pezhKpiManual').innerHTML = `<span class="text-success">+${fmtNum(ps.manual_credits ?? 0)}</span> / <span class="text-danger">-${fmtNum((ps.manual_debits ?? 0) + (ps.consignment_returns ?? 0))}</span>`;
        document.getElementById('pezhKpiPayments').textContent = fmtNum(ps.payments ?? 0);
        document.getElementById('pezhKpiClosing').textContent = fmtNum(led.closing_balance ?? 0);

        const hint = document.getElementById('pezhUnitSummaryHint');
        if (hint) {
            hint.textContent = `بدهی باز تفکیکی: ${fmtNum(sum.open_count)} جفت (${fmtNum(sum.open_total_payable)})`;
        }

        // Render Ledger Running Statement
        const lBody = document.getElementById('pezhLedgerBody');
        const entries = led.entries || [];
        if (!entries.length) {
            lBody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-4">در بازه انتخاب‌شده گردشی ثبت نشده است.</td></tr>';
        } else {
            lBody.innerHTML = entries.map((e) => {
                const meta = LEDGER_TYPE_META[e.entry_type] || { label: e.entry_type, cls: 'bg-secondary' };
                const hesabixBadge = e.external_accounting_id
                    ? `<span class="badge bg-success">${esc(e.external_accounting_provider || 'HESABIX')}: ${esc(e.external_accounting_id)}</span>`
                    : '<span class="badge bg-light text-muted border">آماده حسابیکس</span>';
                return `
                    <tr>
                        <td class="small">${esc(fmtDate(e.entry_date))}</td>
                        <td><span class="badge ${meta.cls}">${esc(meta.label)}</span></td>
                        <td class="small font-monospace">${esc(e.order_number || e.reference_no || '-')}</td>
                        <td class="small">
                            <div>${esc(e.description || '-')}</div>
                            ${e.product_name ? `<div class="text-muted">${esc(e.product_name)} ${e.size ? `(سایز ${esc(e.size)})` : ''}</div>` : ''}
                        </td>
                        <td class="fw-bold text-primary">${e.credit_amount > 0 ? fmtNum(e.credit_amount) : '—'}</td>
                        <td class="fw-bold text-success">${e.debit_amount > 0 ? fmtNum(e.debit_amount) : '—'}</td>
                        <td class="fw-bold ${Number(e.running_balance) > 0 ? 'text-danger' : 'text-success'}">${fmtNum(e.running_balance)}</td>
                        <td class="small">
                            <div>${esc(e.actor_username || 'سیستم')}</div>
                            ${hesabixBadge}
                        </td>
                    </tr>
                `;
            }).join('');
        }

        // Render unit payables table
        const tbody = document.getElementById('pezhTableBody');
        const items = res.items || [];
        tbody.innerHTML = items.length === 0
            ? '<tr><td colspan="9" class="text-center text-muted py-4">ردیفی یافت نشد.</td></tr>'
            : items.map((r) => `
                <tr>
                    <td>${r.status === 'OPEN' ? `<input type="checkbox" class="pezh-cb" value="${r.id}">` : ''}</td>
                    <td><div class="fw-bold font-monospace">#${esc(r.order_number || r.unit_id)}</div><small class="text-muted">${esc(r.channel_code || 'SNAPP')}</small></td>
                    <td><div>${esc(r.full_name || r.sku)}</div><small class="font-monospace">${esc(r.sku)} (${esc(r.size || '-')})</small></td>
                    <td class="small">${esc(fmtDate(r.created_at))}</td>
                    <td>${fmtNum(r.base_cost)}</td>
                    <td>${fmtNum(r.fee_amount)}</td>
                    <td class="fw-bold">${fmtNum(r.total_payable)}</td>
                    <td><span class="badge ${r.status === 'OPEN' ? 'bg-warning text-dark' : (r.status === 'SETTLED' ? 'bg-success' : 'bg-secondary')}">${esc(r.status)}</span></td>
                    <td>
                        ${r.status === 'OPEN' && isManager ? `<button type="button" class="btn btn-xs btn-outline-danger" onclick="BerWorkbench.reversePezhvak(${r.id})">عودت توافقی</button>` : `<small class="text-muted">${esc(r.settlement_ref || '')}</small>`}
                    </td>
                </tr>
            `).join('');
    }

    async function reversePezhvak(id) {
        const dlg = await openActionModal({
            title: 'عودت توافقی امانی پژواک',
            message: 'توضیح برگشت توافقی و کارمزد این واحد را وارد کنید:',
            showInput: true,
            inputLabel: 'توضیح عودت',
            inputDefault: 'عودت توافقی و برگشت کارمزد',
            submitText: 'ثبت عودت توافقی',
            headerClass: 'bg-danger text-white',
            submitClass: 'btn-danger',
        });
        if (!dlg.confirmed) return;
        try {
            await apiCall('pezhvak_ops.php?action=reverse', 'POST', { payable_id: id, refund_fee: true, is_manager: isManager, note: dlg.value || 'عودت توافقی و برگشت کارمزد' });
            showToast('عودت توافقی ثبت و دفتر معین بروزرسانی شد.');
            await loadPezhvak();
        } catch (err) {
            showToast(err.message, 'danger');
        }
    }

    async function loadChannels() {
        const res = await apiCall('channels_ops.php?action=list');
        const rows = res.channels || [];
        document.getElementById('channelsTableBody').innerHTML = rows.map((c) => `
            <tr>
                <td class="font-monospace fw-bold">${esc(c.code)}</td>
                <td>${esc(c.name)}</td>
                <td><span class="badge bg-info text-dark">${esc(c.channel_type)}</span></td>
                <td>${c.requires_snapp_sync == 1 ? '<span class="badge bg-success">بله (متصل به API)</span>' : '<span class="text-muted">خیر</span>'}</td>
                <td>${c.default_print_receipt == 1 ? 'بله' : 'خیر'}</td>
                <td><span class="badge ${c.is_active == 1 ? 'bg-success' : 'bg-secondary'}">${c.is_active == 1 ? 'فعال' : 'غیرفعال'}</span></td>
                <td>${esc(c.sort_order)}</td>
                <td><button type="button" class="btn btn-xs btn-outline-primary" onclick='BerWorkbench.editChannel(${JSON.stringify(c)})'>ویرایش</button></td>
            </tr>
        `).join('');
    }

    function editChannel(c) {
        document.getElementById('chCode').value = c.code;
        document.getElementById('chName').value = c.name;
        document.getElementById('chType').value = c.channel_type;
        document.getElementById('chSort').value = c.sort_order;
        document.getElementById('chActive').checked = Number(c.is_active) === 1;
        document.getElementById('chPrintReceipt').checked = Number(c.default_print_receipt) === 1;
        document.getElementById('chSnappSync').checked = Number(c.requires_snapp_sync) === 1;
        const collapseEl = document.getElementById('channelFormCollapse');
        if (collapseEl && window.bootstrap && window.bootstrap.Collapse) {
            bootstrap.Collapse.getOrCreateInstance(collapseEl).show();
            collapseEl.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
    }

    function initTooltips() {
        if (!window.bootstrap || !window.bootstrap.Tooltip) return;
        document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach((el) => {
            if (!bootstrap.Tooltip.getInstance(el)) {
                new bootstrap.Tooltip(el, { trigger: 'hover' });
            }
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        initTooltips();

        if (window.OmsJalali) {
            OmsJalali.attachShamsiPicker('#berBatchDateShamsi', '#berBatchDate', {
                onChange: () => loadDashboard().catch((e) => showToast(e.message, 'danger')),
            });
            OmsJalali.attachShamsiPicker('#pezhDateFromShamsi', '#pezhDateFrom', {
                onChange: () => {
                    const sel = document.getElementById('pezhShamsiMonthSelect');
                    if (sel) sel.value = 'CUSTOM';
                },
            });
            OmsJalali.attachShamsiPicker('#pezhDateToShamsi', '#pezhDateTo', {
                onChange: () => {
                    const sel = document.getElementById('pezhShamsiMonthSelect');
                    if (sel) sel.value = 'CUSTOM';
                },
            });
            OmsJalali.attachShamsiPicker('#pezhPayDateShamsi', '#pezhPayDateGreg', { defaultGregorian: OmsJalali.getTodayGregorianYmd() });
            OmsJalali.attachShamsiPicker('#pezhVoucherDateShamsi', '#pezhVoucherDateGreg', { defaultGregorian: OmsJalali.getTodayGregorianYmd() });

            const mSel = document.getElementById('pezhShamsiMonthSelect');
            const mOpts = OmsJalali.getShamsiMonthOptions(14);
            mSel.innerHTML = `<option value="ALL">کل دوره‌ها (بدون محدودیت تاریخ)</option>`
                + mOpts.map((m) => `<option value="${m.value}" data-df="${m.dateFrom}" data-dt="${m.dateTo}">${esc(m.label)}</option>`).join('')
                + `<option value="CUSTOM">بازه تاریخ دلخواه</option>`;
            mSel.addEventListener('change', () => {
                const v = mSel.value;
                if (v === 'ALL') {
                    OmsJalali.setPickerValue('#pezhDateFromShamsi', '#pezhDateFrom', '');
                    OmsJalali.setPickerValue('#pezhDateToShamsi', '#pezhDateTo', '');
                    loadPezhvak().catch((e) => showToast(e.message, 'danger'));
                } else if (v !== 'CUSTOM') {
                    const opt = mSel.options[mSel.selectedIndex];
                    OmsJalali.setPickerValue('#pezhDateFromShamsi', '#pezhDateFrom', opt.dataset.df || '');
                    OmsJalali.setPickerValue('#pezhDateToShamsi', '#pezhDateTo', opt.dataset.dt || '');
                    loadPezhvak().catch((e) => showToast(e.message, 'danger'));
                }
            });
        }

        document.getElementById('berSbInitReset')?.addEventListener('click', async () => {
            try {
                const res = await apiCall('sandbox/init-or-reset', 'POST', {});
                showToast(res.message || 'محیط آموزش ریست شد.');
                await loadDashboard();
                await loadPezhvak();
                await loadChannels();
            } catch (e) {
                showToast(e.message, 'danger');
            }
        });

        const canBerelianTab = <?= $can_berelian_tab ? 'true' : 'false' ?>;
        const canPezhvakTab = <?= $can_pezhvak_tab ? 'true' : 'false' ?>;
        if (canBerelianTab) {
            loadDashboard().catch((e) => {
                if (sandboxMode && String(e.message).includes('ساخته نشده')) {
                    apiCall('sandbox/init-or-reset', 'POST', {}).then(() => loadDashboard()).catch((e2) => showToast(e2.message, 'danger'));
                } else {
                    showToast(e.message, 'danger');
                }
            });
            loadChannels().catch(() => {});
        }
        if (canPezhvakTab) {
            loadPezhvak().catch(() => {});
        }

        document.getElementById('btnPreviewBatch').addEventListener('click', () => loadDashboard().catch((e) => showToast(e.message, 'danger')));
        document.getElementById('btnDispatchBatch').addEventListener('click', async () => {
            const dlg = await openActionModal({
                title: 'ارسال بسته روزانه به برلیان',
                message: 'آیا مطمئن هستید که می‌خواهید بسته روزانه انتخاب‌شده را به صف ارسال برلیان بفرستید؟',
                submitText: 'تایید و ارسال به برلیان',
                headerClass: 'bg-success text-white',
                submitClass: 'btn-success',
            });
            if (!dlg.confirmed) return;
            try {
                const bdate = document.getElementById('berBatchDate').value;
                const res = await apiCall('berelian_ops.php?action=dispatch_batch', 'POST', { batch_date: bdate, dry_run: false });
                showToast(`تعداد ${(res.enqueued_batches || []).length} دسته در صف ارسال برلیان قرار گرفت.`);
                await loadDashboard();
            } catch (e) {
                showToast(e.message, 'danger');
            }
        });

        document.getElementById('berSettingsForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                const res = await apiCall('berelian_ops.php?action=save_settings', 'POST', {
                    berelian_sync_enabled: document.getElementById('setSyncEnabled').checked ? 1 : 0,
                    berelian_daily_sync_time: document.getElementById('setSyncTime').value.trim(),
                    berelian_tcode_online: parseInt(document.getElementById('setTcodeOnline').value, 10),
                    berelian_tcode_adjustment: parseInt(document.getElementById('setTcodeAdj').value, 10),
                    berelian_maliat_percent_online: parseFloat(document.getElementById('setMaliatOnline').value),
                    berelian_maliat_percent_adjustment: parseFloat(document.getElementById('setMaliatAdj').value),
                    berelian_pezhvak_commission_percent: parseFloat(document.getElementById('setPezhComm').value),
                });
                applySettingsUI(res.settings);
                showToast('تنظیمات برلیان با موفقیت ذخیره شد.');
            } catch (err) {
                showToast(err.message, 'danger');
            }
        });

        document.getElementById('btnPezhFilter').addEventListener('click', () => loadPezhvak().catch((e) => showToast(e.message, 'danger')));
        document.getElementById('pezhStatusFilter').addEventListener('change', () => loadPezhvak().catch((e) => showToast(e.message, 'danger')));
        document.getElementById('pezhLedgerTypeFilter').addEventListener('change', () => loadPezhvak().catch((e) => showToast(e.message, 'danger')));

        document.getElementById('btnOpenPezhPaymentModal').addEventListener('click', () => {
            document.getElementById('pezhPaymentForm').reset();
            document.getElementById('pezhPayDesc').value = 'پرداخت مرحله‌ای / علی‌الحساب امانی پژواک';
            if (window.OmsJalali) {
                OmsJalali.setPickerValue('#pezhPayDateShamsi', '#pezhPayDateGreg', OmsJalali.getTodayGregorianYmd());
            }
            bootstrap.Modal.getOrCreateInstance(document.getElementById('pezhPaymentModal')).show();
        });

        document.getElementById('pezhPaymentForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                const res = await apiCall('pezhvak_ops.php?action=payment', 'POST', {
                    amount: Number(document.getElementById('pezhPayAmount').value),
                    entry_date: document.getElementById('pezhPayDateGreg').value,
                    reference_no: document.getElementById('pezhPayRef').value.trim(),
                    description: document.getElementById('pezhPayDesc').value.trim(),
                });
                bootstrap.Modal.getOrCreateInstance(document.getElementById('pezhPaymentModal')).hide();
                showToast(`پرداخت با موفقیت ثبت شد. مانده جاری جدید: ${fmtNum(res.current_balance ?? 0)}`);
                await loadPezhvak();
            } catch (err) {
                showToast(err.message, 'danger');
            }
        });

        document.getElementById('btnOpenPezhVoucherModal').addEventListener('click', () => {
            document.getElementById('pezhVoucherForm').reset();
            if (window.OmsJalali) {
                OmsJalali.setPickerValue('#pezhVoucherDateShamsi', '#pezhVoucherDateGreg', OmsJalali.getTodayGregorianYmd());
            }
            bootstrap.Modal.getOrCreateInstance(document.getElementById('pezhVoucherModal')).show();
        });

        document.getElementById('pezhVoucherForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                const res = await apiCall('pezhvak_ops.php?action=voucher', 'POST', {
                    voucher_type: document.getElementById('pezhVoucherType').value,
                    amount: Number(document.getElementById('pezhVoucherAmount').value),
                    entry_date: document.getElementById('pezhVoucherDateGreg').value,
                    reference_no: document.getElementById('pezhVoucherRef').value.trim(),
                    description: document.getElementById('pezhVoucherDesc').value.trim(),
                });
                bootstrap.Modal.getOrCreateInstance(document.getElementById('pezhVoucherModal')).hide();
                showToast(`حواله دستی ثبت شد. مانده جاری جدید: ${fmtNum(res.current_balance ?? 0)}`);
                await loadPezhvak();
            } catch (err) {
                showToast(err.message, 'danger');
            }
        });

        document.getElementById('pezhSelectAll').addEventListener('change', (e) => {
            document.querySelectorAll('.pezh-cb').forEach((cb) => { cb.checked = e.target.checked; });
        });
        document.getElementById('btnSettlePezhvak').addEventListener('click', async () => {
            const ids = Array.from(document.querySelectorAll('.pezh-cb:checked')).map((cb) => parseInt(cb.value, 10));
            if (ids.length === 0) {
                showToast('حداقل یک ردیف باز را انتخاب کنید.', 'warning');
                return;
            }
            try {
                const res = await apiCall('pezhvak_ops.php?action=settle', 'POST', {
                    payable_ids: ids,
                    settlement_ref: document.getElementById('pezhSettleRef').value.trim(),
                });
                showToast(`${res.settled_count} ردیف با مبلغ ${fmtNum(res.total_settled_payable)} تسویه و در دفتر معین ثبت شد.`);
                await loadPezhvak();
            } catch (e) {
                showToast(e.message, 'danger');
            }
        });

        document.getElementById('channelSaveForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                await apiCall('channels_ops.php?action=save', 'POST', {
                    code: document.getElementById('chCode').value.trim().toUpperCase(),
                    name: document.getElementById('chName').value.trim(),
                    channel_type: document.getElementById('chType').value,
                    sort_order: parseInt(document.getElementById('chSort').value, 10) || 100,
                    is_active: document.getElementById('chActive').checked,
                    default_print_receipt: document.getElementById('chPrintReceipt').checked,
                    requires_snapp_sync: document.getElementById('chSnappSync').checked,
                });
                await loadChannels();
                showToast('کانال فروش ذخیره شد.');
            } catch (err) {
                showToast(err.message, 'danger');
            }
        });
    });

    window.BerWorkbench = {
        loadDashboard,
        resolveAlert,
        loadPezhvak,
        reversePezhvak,
        editChannel,
    };
})();
</script>

<?php require_once 'includes/footer.php'; ?>
