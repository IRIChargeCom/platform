<?php
$page_title = "تنظیمات چاپ و پرینترها";
require_once 'includes/header.php';

$eff_perms_ps = $_SESSION['user_permissions'] ?? [];
$eff_role_ps = $_SESSION['user_role'] ?? '';
$can_edit_print_settings = ($eff_role_ps === 'admin')
    || pachin_has_effective_permission('oms_station_2_print', ['print_queue', 'settings_manage', 'warehouse_management', 'oms_hub'], $eff_perms_ps, $eff_role_ps);
?>

<style>
    .ps-shell {
        max-width: 1320px;
        margin: 0 auto;
    }
    .ps-card {
        background: var(--oms-surface);
        border: 1px solid var(--oms-border);
        border-radius: 16px;
        box-shadow: var(--card-shadow);
        padding: 1.25rem;
        margin-bottom: 1.25rem;
    }
    .ps-subcard {
        background: var(--oms-surface-soft);
        border: 1px solid var(--oms-border);
        border-radius: 14px;
        padding: 1rem;
    }
    .ps-agent-badge {
        display: inline-flex;
        align-items: center;
        gap: 0.45rem;
        padding: 0.35rem 0.85rem;
        border-radius: 999px;
        font-size: 0.84rem;
        font-weight: 700;
    }
    .ps-agent-badge.is-online {
        background: var(--oms-success-soft);
        color: var(--oms-success);
        border: 1px solid rgba(5, 150, 105, 0.3);
    }
    .ps-agent-badge.is-offline {
        background: var(--oms-danger-soft);
        color: var(--oms-danger);
        border: 1px solid rgba(225, 29, 72, 0.3);
    }
    .ps-agent-dot {
        width: 9px;
        height: 9px;
        border-radius: 50%;
        background: currentColor;
    }
    .ps-preview-stage {
        background: var(--oms-surface-soft);
        border: 1px dashed var(--oms-border-strong);
        border-radius: 14px;
        padding: 1.25rem;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        min-height: 220px;
    }
    .ps-preview-paper {
        background: #ffffff;
        color: #000000;
        border: 1.5px solid #0f172a;
        border-radius: 6px;
        padding: 6px;
        box-shadow: 0 6px 18px rgba(15, 23, 42, 0.14);
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: space-between;
        text-align: center;
        overflow: hidden;
    }
    .ps-toast-box {
        position: fixed;
        bottom: 1.25rem;
        left: 1.25rem;
        z-index: 1090;
        display: flex;
        flex-direction: column;
        gap: 0.5rem;
        max-width: 380px;
    }
</style>

<div class="ps-shell">
    <!-- Header -->
    <div class="ops-hub-header mb-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <h4 class="mb-1 fw-bold d-flex align-items-center gap-2">
                    <i class="bi bi-printer-fill" style="color: var(--oms-accent);"></i>
                    <span>تنظیمات چاپ و پرینترهای مغازه</span>
                </h4>
                <div class="small text-white-50">مدیریت متمرکز چاپ خودکار سفارش جدید، بارکد اقلام (۵۷mm / BIXOLON) و وضعیت مامور محلی پاچین</div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-warning btn-sm fw-bold px-3 py-2" id="psBtnTestPrint" <?= $can_edit_print_settings ? '' : 'disabled' ?>>
                    <i class="bi bi-receipt-cutoff me-1"></i> تست چاپ (فیش + ۱ بارکد)
                </button>
                <a href="print_queue.php" class="btn btn-outline-light btn-sm px-3 py-2">
                    <i class="bi bi-list-task me-1"></i> صف چاپ
                </a>
                <a href="operator_desk.php" class="btn btn-outline-light btn-sm px-3 py-2">
                    <i class="bi bi-lightning-charge me-1"></i> میز کار اپراتور
                </a>
            </div>
        </div>
    </div>

    <!-- Agent Heartbeat Card -->
    <div class="ps-card">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <h6 class="fw-bold mb-1 d-flex align-items-center gap-2" style="color: var(--oms-text);">
                    <i class="bi bi-hdd-network" style="color: var(--oms-info);"></i>
                    <span>وضعیت مامور محلی (Pachin Agent)</span>
                </h6>
                <div class="small" style="color: var(--oms-muted);" id="psAgentMeta">در حال بررسی آخرین پینگ مامور محلی...</div>
            </div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <span class="ps-agent-badge is-offline" id="psAgentBadge">
                    <span class="ps-agent-dot"></span>
                    <span id="psAgentStatusText">در حال بررسی...</span>
                </span>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="psBtnRefreshAgent">
                    <i class="bi bi-arrow-clockwise"></i> بروزرسانی وضعیت
                </button>
            </div>
        </div>
    </div>

    <form id="psSettingsForm">
        <!-- Auto-Print & Receipt 57mm Settings -->
        <div class="ps-card">
            <h6 class="fw-bold pb-2 mb-3 border-bottom d-flex align-items-center gap-2" style="color: var(--oms-text);">
                <i class="bi bi-magic" style="color: var(--oms-accent);"></i>
                <span>۱. تنظیمات چاپ خودکار سفارش جدید و فیش ۵۷mm</span>
            </h6>

            <div class="row g-3">
                <div class="col-12 col-lg-6">
                    <div class="ps-subcard h-100 d-flex flex-column gap-3">
                        <div class="form-check form-switch m-0">
                            <input class="form-check-input" type="checkbox" role="switch" id="psAutoPrintNewOrders" checked>
                            <label class="form-check-label fw-bold" for="psAutoPrintNewOrders" style="color: var(--oms-text);">
                                چاپ خودکار سفارش جدید توسط مامور محلی
                            </label>
                            <div class="small mt-1" style="color: var(--oms-muted);">
                                با فعال بودن این گزینه، سفارش‌های جدید به‌صورت خودکار در پس‌زمینه چاپ می‌شوند حتی اگر مرورگر بسته باشد. چاپ دستی همیشه کار می‌کند.
                            </div>
                        </div>

                        <div class="form-check form-switch m-0 pt-2 border-top" style="border-color: var(--oms-border) !important;">
                            <input class="form-check-input" type="checkbox" role="switch" id="psAutoPrintUnitBarcodes" checked>
                            <label class="form-check-label fw-bold" for="psAutoPrintUnitBarcodes" style="color: var(--oms-text);">
                                چاپ خودکار بارکد اقلام بلافاصله پس از فاکتور
                            </label>
                            <div class="small mt-1" style="color: var(--oms-muted);">
                                بلافاصله پس از چاپ فیش فاکتور سفارش، به ازای هر جفت/واحد کالا یک برچسب بارکد اختصاصی چاپ می‌شود.
                            </div>
                        </div>

                        <div class="pt-2 border-top" style="border-color: var(--oms-border) !important;">
                            <label class="form-label fw-bold small mb-1" for="psUnitBarcodeMode" style="color: var(--oms-text);">
                                خروجی بارکد اقلام
                            </label>
                            <select class="form-select" id="psUnitBarcodeMode">
                                <option value="RECEIPT_57MM">روی همان رول ۵۷mm در ادامه فاکتور (با خط برش)</option>
                                <option value="BIXOLON">پرینتر لیبل BIXOLON (مطابق تنظیمات لیبل)</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="col-12 col-lg-6">
                    <div class="ps-subcard h-100 d-flex flex-column gap-3">
                        <div>
                            <label class="form-label fw-bold small mb-1" for="psReceiptTitle" style="color: var(--oms-text);">
                                عنوان هدر فاکتور ۵۷mm
                            </label>
                            <input type="text" class="form-control" id="psReceiptTitle" maxlength="80" value="برگه آماده‌سازی و تحویل">
                        </div>

                        <div class="row g-3">
                            <div class="col-sm-6">
                                <label class="form-label fw-bold small mb-1" for="psReceiptCopies" style="color: var(--oms-text);">
                                    تعداد نسخه هر فاکتور
                                </label>
                                <select class="form-select" id="psReceiptCopies">
                                    <option value="1">۱ نسخه</option>
                                    <option value="2">۲ نسخه</option>
                                    <option value="3">۳ نسخه</option>
                                </select>
                            </div>
                            <div class="col-sm-6 d-flex align-items-end">
                                <div class="form-check form-switch m-0 pb-2">
                                    <input class="form-check-input" type="checkbox" role="switch" id="psReceiptShowPhone" checked>
                                    <label class="form-check-label fw-bold small" for="psReceiptShowPhone" style="color: var(--oms-text);">
                                        نمایش شماره موبایل خریدار
                                    </label>
                                </div>
                            </div>
                        </div>

                        <div class="alert alert-info py-2 px-3 small mb-0 rounded-3 border-0">
                            <i class="bi bi-info-circle me-1"></i>
                            کد SKU تکراری زمانی که عنوان کالا برابر با SKU باشد به‌صورت خودکار حذف می‌شود و بارکدها در وضوح 203 DPI تک‌بیت خالص چاپ می‌شوند.
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Promotional Footer Card -->
        <div class="ps-card">
            <h6 class="fw-bold pb-2 mb-3 border-bottom d-flex align-items-center gap-2" style="color: var(--oms-text);">
                <i class="bi bi-megaphone-fill" style="color: var(--oms-warning);"></i>
                <span>جمله تبلیغاتی و شماره تماس پایین فاکتور (تحویل پیک / حضوری / سایت / باسلام)</span>
            </h6>

            <div class="row g-3">
                <div class="col-12">
                    <div class="form-check form-switch m-0">
                        <input class="form-check-input" type="checkbox" role="switch" id="psPromoEnabled" checked>
                        <label class="form-check-label fw-bold" for="psPromoEnabled" style="color: var(--oms-text);">
                            نمایش جمله تبلیغاتی روی فاکتور
                        </label>
                    </div>
                </div>
                <div class="col-12 col-lg-7">
                    <label class="form-label fw-bold small mb-1" for="psPromoText" style="color: var(--oms-text);">
                        متن تبلیغاتی پایین فاکتور
                    </label>
                    <textarea class="form-control" id="psPromoText" rows="2" maxlength="300" placeholder="مثلاً: از خرید شما سپاسگزاریم! برای مشاهده مدل‌های جدید و سفارش مستقیم با ما در تماس باشید:">از خرید شما سپاسگزاریم! برای مشاهده مدل‌های جدید و سفارش مستقیم با ما در تماس باشید:</textarea>
                </div>
                <div class="col-12 col-lg-5">
                    <label class="form-label fw-bold small mb-1" for="psPromoPhone" style="color: var(--oms-text);">
                        شماره تماس / آیدی یا سایت فروشگاه
                    </label>
                    <input type="text" class="form-control" id="psPromoPhone" maxlength="120" placeholder="مثلاً: 09120000000 | @pachin_shoes">
                    <div class="small mt-2" style="color: var(--oms-muted);">
                        <i class="bi bi-shield-check me-1"></i>
                        برای سفارش‌های ارسال به انبار اسنپ (Normal) به‌صورت خودکار چاپ نمی‌شود.
                    </div>
                </div>
            </div>
        </div>

        <!-- BIXOLON & Paper Label Customization -->
        <div class="ps-card">
            <h6 class="fw-bold pb-2 mb-3 border-bottom d-flex align-items-center gap-2" style="color: var(--oms-text);">
                <i class="bi bi-upc-scan" style="color: var(--oms-success);"></i>
                <span>۲. شخصی‌سازی لیبل BIXOLON و ابعاد کاغذ</span>
            </h6>

            <div class="row g-4">
                <div class="col-lg-8">
                    <div class="row g-2">
                        <div class="col-md-6">
                            <label class="form-label fw-bold small mb-1">حالت کاغذ / رول</label>
                            <select id="psRollMode" class="form-select form-select-sm">
                                <option value="CONTINUOUS_ROLL">رول کاغذی پیوسته (۵۵–۵۷mm با خط برش)</option>
                                <option value="DIE_CUT_LABEL">رول برچسب پشت‌چسب‌دار برش‌خورده (تکی / دوتایی)</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold small mb-1">تعداد ستون</label>
                            <select id="psColumns" class="form-select form-select-sm">
                                <option value="1">۱ ستون (تکی)</option>
                                <option value="2">۲ ستون (دوتایی)</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold small mb-1">عرض کل رول (mm)</label>
                            <input type="number" step="0.5" min="30" max="120" id="psPaperWidth" class="form-control form-control-sm" value="55">
                        </div>

                        <div class="col-md-3">
                            <label class="form-label fw-bold small mb-1">ارتفاع لیبل پیوسته (mm)</label>
                            <input type="number" step="0.5" min="15" max="150" id="psContHeight" class="form-control form-control-sm" value="30">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold small mb-1">عرض برچسب تکی (mm)</label>
                            <input type="number" step="0.5" min="20" max="110" id="psLabelWidth" class="form-control form-control-sm" value="50">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold small mb-1">ارتفاع برچسب تکی (mm)</label>
                            <input type="number" step="0.5" min="15" max="120" id="psLabelHeight" class="form-control form-control-sm" value="30">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold small mb-1">فاصله افقی / عمودی (mm)</label>
                            <div class="input-group input-group-sm">
                                <input type="number" step="0.5" min="0" max="15" id="psGapX" class="form-control" value="2" title="فاصله افقی">
                                <input type="number" step="0.5" min="0" max="20" id="psGapY" class="form-control" value="2" title="فاصله عمودی">
                            </div>
                        </div>

                        <div class="col-12 mt-2"><hr class="my-1"></div>

                        <div class="col-md-3">
                            <label class="form-label fw-bold small mb-1">جایگاه نام فروشگاه/مشتری</label>
                            <select id="psPanelPos" class="form-select form-select-sm">
                                <option value="top">بالای لیبل (هدر)</option>
                                <option value="bottom">پایین لیبل (کنار SKU)</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold small mb-1">استایل نام فروشگاه</label>
                            <select id="psPanelStyle" class="form-select form-select-sm">
                                <option value="pill-dark">کادر مشکی بولد</option>
                                <option value="pill-outline">کادر خط‌دار بولد</option>
                                <option value="bold-plain">متن ساده بولد</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold small mb-1">فونت فروشگاه (pt)</label>
                            <input type="number" step="0.5" min="5.5" max="16" id="psPanelFont" class="form-control form-control-sm" value="8.5">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold small mb-1">ارتفاع بخش فروشگاه (px)</label>
                            <input type="number" step="2" min="16" max="120" id="psPanelHeight" class="form-control form-control-sm" value="28">
                        </div>

                        <div class="col-md-3">
                            <label class="form-label fw-bold small mb-1">فونت نام کالا (pt)</label>
                            <input type="number" step="0.5" min="5.5" max="12" id="psFontSize" class="form-control form-control-sm" value="7.5">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold small mb-1">ارتفاع بخش کالا (px)</label>
                            <input type="number" step="2" min="18" max="160" id="psTitleHeight" class="form-control form-control-sm" value="38">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold small mb-1">ارتفاع بارکد (px)</label>
                            <input type="number" step="2" min="24" max="200" id="psBarcodeHeight" class="form-control form-control-sm" value="54">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold small mb-1">ضخامت خط بارکد</label>
                            <select id="psBarcodeModule" class="form-select form-select-sm">
                                <option value="0">خودکار (بهترین برازش)</option>
                                <option value="1">نازک (1px)</option>
                                <option value="2">متوسط (2px)</option>
                                <option value="3">ضخیم (3px)</option>
                            </select>
                        </div>

                        <div class="col-md-3">
                            <label class="form-label fw-bold small mb-1">ارتفاع بخش SKU (px)</label>
                            <input type="number" step="2" min="14" max="100" id="psMetaHeight" class="form-control form-control-sm" value="22">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold small mb-1">فاصله بین بخش‌ها (px)</label>
                            <input type="number" step="1" min="0" max="24" id="psSectionGap" class="form-control form-control-sm" value="4">
                        </div>
                        <div class="col-md-6 d-flex align-items-end">
                            <div class="d-flex flex-wrap gap-3 pb-1">
                                <label class="form-check-label small fw-bold">
                                    <input type="checkbox" class="form-check-input me-1" id="psShowPanel" checked> نام فروشگاه/مشتری
                                </label>
                                <label class="form-check-label small fw-bold">
                                    <input type="checkbox" class="form-check-input me-1" id="psShowName" checked> نام کالا
                                </label>
                                <label class="form-check-label small fw-bold">
                                    <input type="checkbox" class="form-check-input me-1" id="psShowSku" checked> کد SKU
                                </label>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Live Label Preview -->
                <div class="col-lg-4">
                    <div class="ps-preview-stage h-100">
                        <div class="small fw-bold mb-2" style="color: var(--oms-text-secondary);">
                            <i class="bi bi-eye me-1"></i> پیش‌نمایش زنده لیبل BIXOLON
                        </div>
                        <div id="psLivePreviewBox" class="ps-preview-paper" style="width: 55mm; min-height: 30mm;"></div>
                        <div class="small mt-2 text-center" style="color: var(--oms-muted);" id="psPreviewDim">-</div>
                    </div>
                </div>
            </div>
        </div>

        <?php if ($can_edit_print_settings): ?>
        <div class="d-flex justify-content-end gap-2 mb-4">
            <button type="submit" class="btn btn-primary px-4 py-2 fw-bold" id="psBtnSave">
                <i class="bi bi-check2-circle me-1"></i> ذخیره تمام تنظیمات چاپ
            </button>
        </div>
        <?php endif; ?>
    </form>
</div>

<div class="ps-toast-box" id="psToastBox"></div>

<script src="assets/js/JsBarcode.all.min.js"></script>
<script src="assets/js/oms_jalali.js"></script>
<script>
(function () {
    const apiBase = (window.PACHIN_AUTH_CONTEXT && window.PACHIN_AUTH_CONTEXT.apiBaseUrl)
        ? window.PACHIN_AUTH_CONTEXT.apiBaseUrl.replace(/\/+$/, '')
        : <?php echo json_encode(rtrim(API_BASE_URL, '/')); ?>;
    const apiKey = <?php echo json_encode(UI_API_KEY); ?>;
    const canEdit = <?php echo $can_edit_print_settings ? 'true' : 'false'; ?>;

    function showToast(msg, type = 'success') {
        const box = document.getElementById('psToastBox');
        if (!box) return;
        const map = { success: 'bg-success text-white', danger: 'bg-danger text-white', info: 'bg-primary text-white' };
        const el = document.createElement('div');
        el.className = 'px-3 py-2 rounded-3 shadow fw-bold small ' + (map[type] || map.info);
        el.textContent = msg;
        box.appendChild(el);
        setTimeout(() => { el.remove(); }, 3500);
    }

    function fmtAge(sec) {
        if (sec === null || sec === undefined) return 'نامشخص';
        const s = Number(sec);
        if (s < 60) return `${s} ثانیه پیش`;
        const m = Math.floor(s / 60);
        if (m < 60) return `${m} دقیقه پیش`;
        return `${Math.floor(m / 60)} ساعت پیش`;
    }

    function renderAgentStatus(agent) {
        const badge = document.getElementById('psAgentBadge');
        const txt = document.getElementById('psAgentStatusText');
        const meta = document.getElementById('psAgentMeta');
        if (!agent || !agent.last_seen_at) {
            badge.className = 'ps-agent-badge is-offline';
            txt.textContent = 'آفلاین / بدون پینگ ثبت‌شده';
            meta.textContent = 'تاکنون هیچ پینگی از مامور محلی ثبت نشده است.';
            return;
        }
        badge.className = 'ps-agent-badge ' + (agent.online ? 'is-online' : 'is-offline');
        txt.textContent = agent.online ? 'آنلاین و متصل' : 'آفلاین (تاخیر پینگ)';
        const shamsi = (window.OmsJalali && typeof OmsJalali.formatShamsiDateTime === 'function')
            ? OmsJalali.formatShamsiDateTime(agent.last_seen_at)
            : agent.last_seen_at;
        meta.textContent = `کد فروشگاه: ${agent.store_code || '-'} | سیستم: ${agent.agent_label || '-'} | IP: ${agent.public_ip || '-'} | آخرین پینگ: ${shamsi} (${fmtAge(agent.age_seconds)})`;
    }

    function collectLabelSettings() {
        return {
            roll_mode: document.getElementById('psRollMode').value,
            columns: Number(document.getElementById('psColumns').value || 1),
            paper_width_mm: Number(document.getElementById('psPaperWidth').value || 55),
            continuous_label_height_mm: Number(document.getElementById('psContHeight').value || 30),
            label_width_mm: Number(document.getElementById('psLabelWidth').value || 50),
            label_height_mm: Number(document.getElementById('psLabelHeight').value || 30),
            gap_x_mm: Number(document.getElementById('psGapX').value || 2),
            gap_y_mm: Number(document.getElementById('psGapY').value || 2),
            panel_position: document.getElementById('psPanelPos').value,
            panel_style: document.getElementById('psPanelStyle').value,
            panel_font_size_pt: Number(document.getElementById('psPanelFont').value || 8.5),
            panel_height_px: Number(document.getElementById('psPanelHeight').value || 28),
            font_size_pt: Number(document.getElementById('psFontSize').value || 7.5),
            title_height_px: Number(document.getElementById('psTitleHeight').value || 38),
            barcode_height_px: Number(document.getElementById('psBarcodeHeight').value || 54),
            barcode_module_px: Number(document.getElementById('psBarcodeModule').value || 0),
            meta_height_px: Number(document.getElementById('psMetaHeight').value || 22),
            section_gap_px: Number(document.getElementById('psSectionGap').value || 4),
            show_panel_label: document.getElementById('psShowPanel').checked,
            show_product_name: document.getElementById('psShowName').checked,
            show_sku: document.getElementById('psShowSku').checked
        };
    }

    function collectPrintSettings() {
        return {
            auto_print_new_orders: document.getElementById('psAutoPrintNewOrders').checked,
            auto_print_unit_barcodes_with_invoice: document.getElementById('psAutoPrintUnitBarcodes').checked,
            unit_barcode_print_mode: document.getElementById('psUnitBarcodeMode').value,
            receipt_header_title: document.getElementById('psReceiptTitle').value.trim() || 'برگه آماده‌سازی و تحویل',
            receipt_show_phone: document.getElementById('psReceiptShowPhone').checked,
            receipt_copies: Number(document.getElementById('psReceiptCopies').value || 1),
            receipt_promo_enabled: document.getElementById('psPromoEnabled').checked,
            receipt_promo_text: document.getElementById('psPromoText').value.trim(),
            receipt_promo_phone: document.getElementById('psPromoPhone').value.trim()
        };
    }

    function renderLivePreview() {
        const box = document.getElementById('psLivePreviewBox');
        const dim = document.getElementById('psPreviewDim');
        if (!box) return;

        const s = collectLabelSettings();
        const isCont = s.roll_mode === 'CONTINUOUS_ROLL';
        const wMm = isCont ? s.paper_width_mm : s.label_width_mm;
        const hMm = isCont ? s.continuous_label_height_mm : s.label_height_mm;

        box.style.width = `${Math.max(30, Math.min(90, wMm))}mm`;
        box.style.minHeight = `${Math.max(15, Math.min(80, hMm))}mm`;
        box.style.gap = `${Math.round(s.section_gap_px / 2)}px`;
        if (dim) {
            dim.textContent = `ابعاد لیبل: ${wMm} × ${hMm} mm (${isCont ? 'رول پیوسته' : `${s.columns} ستونه برچسبی`})`;
        }

        let badgeStyle = `font-size:${s.panel_font_size_pt}pt; font-weight:900; line-height:1.2; padding:1px 7px; border-radius:3px; display:inline-block;`;
        if (s.panel_style === 'pill-dark') badgeStyle += 'background:#000; color:#fff;';
        else if (s.panel_style === 'pill-outline') badgeStyle += 'background:#fff; color:#000; border:1.5px solid #000;';
        else badgeStyle += 'background:transparent; color:#000;';

        const panelHtml = s.show_panel_label ? `<div><span style="${badgeStyle}">ویانزا</span></div>` : '';
        const titleHtml = s.show_product_name ? `<div style="font-size:${s.font_size_pt}pt; font-weight:700; line-height:1.25;">کتونی نمونه پاچین مشکی سایز ۴۲</div>` : '';
        const skuHtml = s.show_sku ? `<span style="font-family:monospace; font-size:6.5pt; font-weight:700;">SKU: TST-10-10-42</span>` : '';
        const bottomMeta = (s.panel_position === 'bottom' ? panelHtml : '') + skuHtml;

        box.innerHTML = `
            ${s.panel_position === 'top' ? panelHtml : ''}
            ${titleHtml}
            <div class="w-100 d-flex flex-column align-items-center">
                <svg id="psPrevSvg" style="max-width:100%;"></svg>
                <div style="font-family:monospace; font-size:7.5pt; font-weight:900;">U-999001</div>
            </div>
            ${bottomMeta ? `<div class="d-flex align-items-center justify-content-center gap-1 flex-wrap">${bottomMeta}</div>` : ''}
        `;

        if (typeof window.JsBarcode === 'function') {
            try {
                window.JsBarcode('#psPrevSvg', 'U-999001', {
                    format: 'CODE128',
                    width: s.barcode_module_px > 0 ? s.barcode_module_px : 1.4,
                    height: Math.max(18, Math.round(s.barcode_height_px * 0.55)),
                    displayValue: false,
                    margin: 1
                });
            } catch (e) {}
        }
    }

    function applyLoadedData(data) {
        const p = data.print_settings || {};
        document.getElementById('psAutoPrintNewOrders').checked = p.auto_print_new_orders !== false;
        document.getElementById('psAutoPrintUnitBarcodes').checked = p.auto_print_unit_barcodes_with_invoice !== false;
        document.getElementById('psUnitBarcodeMode').value = (p.unit_barcode_print_mode === 'BIXOLON') ? 'BIXOLON' : 'RECEIPT_57MM';
        document.getElementById('psReceiptTitle').value = p.receipt_header_title || 'برگه آماده‌سازی و تحویل';
        document.getElementById('psReceiptShowPhone').checked = p.receipt_show_phone !== false;
        document.getElementById('psReceiptCopies').value = String(p.receipt_copies || 1);
        document.getElementById('psPromoEnabled').checked = p.receipt_promo_enabled !== false;
        document.getElementById('psPromoText').value = p.receipt_promo_text ?? 'از خرید شما سپاسگزاریم! برای مشاهده مدل‌های جدید و سفارش مستقیم با ما در تماس باشید:';
        document.getElementById('psPromoPhone').value = p.receipt_promo_phone || '';

        const s = data.label_settings || {};
        const rm = (s.roll_mode === 'DIE_CUT' || s.roll_mode === 'DIE_CUT_LABEL') ? 'DIE_CUT_LABEL' : 'CONTINUOUS_ROLL';
        document.getElementById('psRollMode').value = rm;
        document.getElementById('psColumns').value = String(s.columns || 1);
        document.getElementById('psPaperWidth').value = s.paper_width_mm ?? 55;
        document.getElementById('psContHeight').value = s.continuous_label_height_mm ?? s.label_height_mm ?? 30;
        document.getElementById('psLabelWidth').value = s.label_width_mm ?? 50;
        document.getElementById('psLabelHeight').value = s.label_height_mm ?? 30;
        document.getElementById('psGapX').value = s.gap_x_mm ?? 2;
        document.getElementById('psGapY').value = s.gap_y_mm ?? 2;
        document.getElementById('psPanelPos').value = s.panel_position || 'top';
        document.getElementById('psPanelStyle').value = s.panel_style || 'pill-dark';
        document.getElementById('psPanelFont').value = s.panel_font_size_pt ?? 8.5;
        document.getElementById('psPanelHeight').value = s.panel_height_px ?? 28;
        document.getElementById('psFontSize').value = s.font_size_pt ?? 7.5;
        document.getElementById('psTitleHeight').value = s.title_height_px ?? 38;
        document.getElementById('psBarcodeHeight').value = s.barcode_height_px ?? 54;
        document.getElementById('psBarcodeModule').value = String(s.barcode_module_px ?? 0);
        document.getElementById('psMetaHeight').value = s.meta_height_px ?? 22;
        document.getElementById('psSectionGap').value = s.section_gap_px ?? 4;
        document.getElementById('psShowPanel').checked = s.show_panel_label !== false;
        document.getElementById('psShowName').checked = s.show_product_name !== false;
        document.getElementById('psShowSku').checked = s.show_sku !== false;

        renderAgentStatus(data.agent_status);
        renderLivePreview();
    }

    async function loadSettings() {
        try {
            const resp = await fetch(`${apiBase}/print_settings.php?_t=${Date.now()}`, {
                headers: { 'X-API-KEY': apiKey }
            });
            const json = await resp.json();
            if (!resp.ok || !json.success) throw new Error(json.message || 'خطا در دریافت تنظیمات');
            applyLoadedData(json);
        } catch (err) {
            showToast(err.message, 'danger');
        }
    }

    document.getElementById('psSettingsForm')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (!canEdit) return;
        const btn = document.getElementById('psBtnSave');
        const prev = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال ذخیره...';
        try {
            const resp = await fetch(`${apiBase}/print_settings.php`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-API-KEY': apiKey },
                body: JSON.stringify({
                    print_settings: collectPrintSettings(),
                    label_settings: collectLabelSettings()
                })
            });
            const json = await resp.json();
            if (!resp.ok || !json.success) throw new Error(json.message || 'خطا در ذخیره تنظیمات');
            applyLoadedData(json);
            showToast(json.message || 'تنظیمات چاپ ذخیره شد.', 'success');
        } catch (err) {
            showToast(err.message, 'danger');
        } finally {
            btn.disabled = false;
            btn.innerHTML = prev;
        }
    });

    document.getElementById('psBtnTestPrint')?.addEventListener('click', async () => {
        if (!canEdit) return;
        const btn = document.getElementById('psBtnTestPrint');
        const prev = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> ارسال...';
        try {
            const resp = await fetch(`${apiBase}/print_settings.php?action=test_print`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-API-KEY': apiKey },
                body: JSON.stringify({ action: 'test_print' })
            });
            const json = await resp.json();
            if (!resp.ok || !json.success) throw new Error(json.message || 'خطا در ثبت تست چاپ');
            showToast(json.message || 'تست چاپ در صف پرینتر قرار گرفت.', 'success');
        } catch (err) {
            showToast(err.message, 'danger');
        } finally {
            btn.disabled = false;
            btn.innerHTML = prev;
        }
    });

    document.getElementById('psBtnRefreshAgent')?.addEventListener('click', loadSettings);

    document.querySelectorAll('#psSettingsForm input, #psSettingsForm select').forEach((el) => {
        el.addEventListener('input', renderLivePreview);
        el.addEventListener('change', renderLivePreview);
    });

    loadSettings();
})();
</script>

<?php require_once 'includes/footer.php'; ?>
