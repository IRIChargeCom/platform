<?php
/**
 * pachin_ui/snapp_warehouse_tab.php
 * ماژول UI و اسکریپت بخش «تحویل به انبار اسنپ‌شاپ (Normal Orders)»
 * شامل: لیست تعهدات کالا، وضعیت و ثبت Ready To Ship، پیش‌نمایش JsBarcode،
 * چاپ مدل ۱ (وب) و چاپ مدل ۲ (صف پرینتر حرارتی مامور محلی + تنظیمات متغیر رول/لیبل)
 */
?>
<div id="warehouse-normal-module" dir="rtl">

    <!-- نوار ابزار و فیلتر تاریخ تحویل به انبار -->
    <div class="card border-0 shadow-sm mb-4" style="border-radius: 16px;">
        <div class="card-body p-3 p-md-4">
            <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-3">
                <div>
                    <h5 class="fw-bold d-flex align-items-center gap-2 mb-1 text-dark">
                        <i class="bi bi-boxes text-success fs-4"></i>
                        <span>تعهدات تحویل به انبار اسنپ‌شاپ (Normal Orders)</span>
                    </h5>
                    <small class="text-muted">مشاهده تعهدات بر اساس محصول، ثبت درخواست آماده‌سازی (RTS) و چاپ بارکد سریال‌های کالا</small>
                </div>

                <div class="d-flex flex-wrap align-items-center gap-2">
                    <button type="button" class="btn btn-outline-dark btn-sm rounded-pill px-3" onclick="testWarehouseBarcodePrint(this)" title="ارسال ۲ لیبل آزمایشی به پرینتر حرارتی مامور محلی">
                        <i class="bi bi-upc"></i> تست چاپ بارکد
                    </button>
                    <button type="button" class="btn btn-outline-secondary btn-sm rounded-pill px-3" onclick="openWarehouseLabelSettingsModal()">
                        <i class="bi bi-sliders"></i> تنظیمات پرینتر لیبل
                    </button>
                    <button type="button" class="btn btn-outline-primary btn-sm rounded-pill px-3" onclick="loadNormalCommitments()">
                        <i class="bi bi-arrow-clockwise"></i> به‌روزرسانی تعهدات
                    </button>
                </div>
            </div>

            <hr class="my-3 opacity-10">

            <div class="row g-3 align-items-end">
                <div class="col-md-5 col-lg-4">
                    <label class="form-label fw-bold small text-secondary mb-1">
                        <i class="bi bi-calendar-event text-success"></i> تاریخ تحویل به انبار (`pickup_time`):
                    </label>
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-white"><i class="bi bi-calendar3 text-success"></i></span>
                        <input type="text" id="wh-pickup-date-jalali" class="form-control fw-bold text-center bg-white" readonly style="cursor:pointer;" placeholder="انتخاب تاریخ شمسی...">
                        <input type="hidden" id="wh-pickup-date" value="">
                        <button type="button" class="btn btn-outline-success" onclick="setWarehouseQuickDate(0)">امروز</button>
                        <button type="button" class="btn btn-outline-secondary" onclick="setWarehouseQuickDate(1)">فردا</button>
                        <button type="button" class="btn btn-outline-secondary" onclick="setWarehouseQuickDate(2)">پس‌فردا</button>
                    </div>
                    <div class="form-text small text-muted" id="wh-jalali-date-label">-</div>
                </div>

                <div class="col-md-4 col-lg-4">
                    <label class="form-label fw-bold small text-secondary mb-1">
                        <i class="bi bi-search text-primary"></i> جستجوی نام کالا یا SKU (حداقل ۲ حرف):
                    </label>
                    <div class="input-group input-group-sm">
                        <input type="text" id="wh-search-query" class="form-control" placeholder="نام محصول یا SKU..." onkeyup="if(event.key==='Enter') loadNormalCommitments()">
                        <button type="button" class="btn btn-primary px-3" onclick="loadNormalCommitments()">جستجو</button>
                    </div>
                </div>

                <div class="col-md-3 col-lg-4 d-flex flex-wrap justify-content-lg-end gap-2">
                    <button type="button" class="btn btn-success btn-sm rounded-pill px-3 fw-bold" onclick="batchPrintSelectedProducts('web')" id="btn-wh-batch-web" disabled>
                        <i class="bi bi-printer"></i> چاپ وب انتخاب‌شده‌ها (<span id="wh-selected-count">0</span>)
                    </button>
                    <button type="button" class="btn btn-sm rounded-pill px-3 fw-bold text-white" style="background:#7c3aed;" onclick="batchPrintSelectedProducts('thermal')" id="btn-wh-batch-thermal" disabled>
                        <i class="bi bi-lightning-charge-fill"></i> ارسال انتخاب‌شده‌ها به پرینتر حرارتی
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- نوار وضعیت و دکمه Ready To Ship به تفکیک هر پنل -->
    <div id="wh-rts-panels-container" class="row g-3 mb-4"></div>

    <!-- جدول تعهدات ارسال به انبار -->
    <div class="card border-0 shadow-sm" style="border-radius: 16px;">
        <div class="card-header bg-transparent border-0 pt-3 px-4 pb-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div class="d-flex align-items-center gap-2">
                <h6 class="fw-bold mb-0">لیست کالاهای تعهدی انبار</h6>
                <span id="wh-commitments-count-badge" class="badge bg-success-subtle text-success border border-success-subtle rounded-pill px-3">۰ کالا</span>
            </div>
            <div class="small text-muted">
                کل تعداد تعهد این لیست: <strong id="wh-total-commitment-qty" class="text-dark">۰</strong> عدد
            </div>
        </div>

        <div class="card-body p-3 p-md-4">
            <div id="wh-feedback-box"></div>

            <div class="table-responsive border rounded-3 overflow-hidden">
                <table class="table table-hover align-middle mb-0 text-center" style="font-size: 0.9rem;">
                    <thead class="table-light">
                        <tr>
                            <th style="width: 38px;">
                                <input type="checkbox" class="form-check-input" id="wh-select-all-chk" onchange="toggleAllWarehouseRows(this.checked)" title="انتخاب همه">
                            </th>
                            <th>#</th>
                            <th class="text-end">نام کالا (پاچین / اسنپ) و SKU</th>
                            <th>پنل</th>
                            <th>تعداد تعهد</th>
                            <th>محموله‌شده / کل</th>
                            <th>مبلغ کل</th>
                            <th>عملیات و چاپ لیبل</th>
                        </tr>
                    </thead>
                    <tbody id="wh-commitments-tbody">
                        <tr>
                            <td colspan="8" class="py-5 text-center text-muted">
                                <i class="bi bi-box-seam fs-2 d-block mb-2 opacity-50"></i>
                                برای مشاهده تعهدات انبار، تاریخ را انتخاب کنید یا دکمه «به‌روزرسانی تعهدات» را بزنید.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

</div>

<!-- Modal پیش‌نمایش سریال‌ها، سفارش‌ها و انتخاب لیبل‌های یک محصول -->
<div class="modal fade" id="whProductLabelsModal" tabindex="-1" aria-hidden="true" dir="rtl">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 18px;">
            <div class="modal-header bg-light border-0 py-3 px-4">
                <div>
                    <h5 class="modal-title fw-bold mb-1" id="wh-modal-title">سریال‌ها و بارکدهای کالا</h5>
                    <div class="small text-muted font-monospace" id="wh-modal-subtitle">-</div>
                </div>
                <button type="button" class="btn-close ms-0 me-auto" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>
            <div class="modal-body p-4">
                <div id="wh-modal-loading" class="text-center py-5 d-none">
                    <div class="spinner-border text-success mb-2" role="status"></div>
                    <div class="small fw-bold text-secondary">در حال دریافت لیست سریال‌ها و سفارش‌ها از اسنپ‌شاپ...</div>
                </div>

                <div id="wh-modal-content" class="d-none">
                    <!-- نوار کنترل لیبل‌ها -->
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 p-3 bg-light rounded-3 border mb-3">
                        <div class="d-flex align-items-center gap-3">
                            <span class="fw-bold small">لیبل‌های دریافتی: <span id="wh-modal-labels-count" class="badge bg-success rounded-pill">۰</span></span>
                            <label class="form-check-label small fw-bold" style="cursor:pointer;">
                                <input type="checkbox" class="form-check-input me-1" id="wh-modal-select-all-labels" checked onchange="toggleAllModalLabels(this.checked)">
                                انتخاب همه سریال‌ها
                            </label>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-success btn-sm rounded-pill px-3 fw-bold" onclick="printModalSelectedLabels('web')">
                                <i class="bi bi-printer"></i> چاپ مدل ۱ (مرورگر / A4)
                            </button>
                            <button type="button" class="btn btn-sm rounded-pill px-3 fw-bold text-white" style="background:#7c3aed;" onclick="printModalSelectedLabels('thermal')">
                                <i class="bi bi-lightning-charge-fill"></i> چاپ مدل ۲ (پرینتر حرارتی BIXOLON)
                            </button>
                        </div>
                    </div>

                    <!-- گرید پیش‌نمایش بارکدهای JsBarcode -->
                    <div id="wh-modal-labels-empty" class="alert alert-warning d-none">
                        <i class="bi bi-exclamation-triangle-fill me-1"></i>
                        هنوز لیبلی برای این کالا در تاریخ انتخاب‌شده ایجاد نشده است (مطمئن شوید درخواست آماده‌سازی ارسال / RTS ثبت شده باشد).
                    </div>
                    <div id="wh-modal-labels-grid" class="row g-3 mb-4"></div>

                    <!-- جدول سفارش‌های زیرمجموعه این محصول -->
                    <h6 class="fw-bold mb-2 d-flex align-items-center gap-2">
                        <i class="bi bi-receipt text-primary"></i>
                        <span>سفارش‌های مربوط به این کالا (<span id="wh-modal-orders-count">0</span>)</span>
                    </h6>
                    <div class="table-responsive border rounded-3">
                        <table class="table table-sm table-hover align-middle mb-0 text-center" style="font-size: 0.85rem;">
                            <thead class="table-light">
                                <tr>
                                    <th>شماره سفارش</th>
                                    <th>تعداد</th>
                                    <th>وضعیت</th>
                                    <th>بازه تحویل</th>
                                    <th>تاریخ ثبت</th>
                                    <th>مبلغ</th>
                                </tr>
                            </thead>
                            <tbody id="wh-modal-orders-tbody"></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Modal تنظیمات متغیر چاپ لیبل حرارتی (مدل ۲ - ذخیره در سرور مرکزی) -->
<div class="modal fade" id="warehouseLabelSettingsModal" tabindex="-1" aria-hidden="true" dir="rtl">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 18px;">
            <div class="modal-header bg-light border-0 py-3 px-4">
                <h5 class="modal-title fw-bold mb-0 d-flex align-items-center gap-2">
                    <i class="bi bi-sliders text-primary"></i>
                    <span>تنظیمات و استایل چاپ لیبل روی پرینتر حرارتی (BIXOLON SLP-T400)</span>
                </h5>
                <button type="button" class="btn-close ms-0 me-auto" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>
            <div class="modal-body p-4">
                <div class="alert alert-info small py-2 rounded-3 mb-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span>این تنظیمات در سرور مرکزی ذخیره می‌شوند و <strong>مامور محلی C#</strong> در چرخه بعدی به‌صورت خودکار مطابق همین ابعاد، ارتفاع بخش‌ها و استایل چاپ می‌کند. <span class="text-muted">(در وضوح 203 DPI هر ۸ پیکسل ≈ ۱ میلی‌متر است)</span></span>
                    <a href="print_settings.php" class="btn btn-xs btn-primary fw-bold text-nowrap"><i class="bi bi-printer"></i> تنظیمات کامل چاپ</a>
                </div>
                <form id="wh-label-settings-form" onsubmit="saveWarehouseLabelSettings(event)">
                    <div class="row g-4">
                        <!-- ستون تنظیمات -->
                        <div class="col-lg-8">
                            <div class="row g-2">
                                <div class="col-12"><h6 class="fw-bold text-primary border-bottom pb-1 mb-1 small">۱. ابعاد کاغذ و رول</h6></div>
                                <div class="col-md-6">
                                    <label class="form-label fw-bold small mb-1">حالت کاغذ / رول:</label>
                                    <select id="lbl-set-roll-mode" class="form-select form-select-sm" onchange="onLabelRollModeChange(); renderWarehouseSettingsPreview();">
                                        <option value="CONTINUOUS_ROLL">رول کاغذی پیوسته (۵۵–۵۷mm با خط برش)</option>
                                        <option value="DIE_CUT_LABEL">رول برچسب پشت‌چسب‌دار برش‌خورده (تکی / دوتایی)</option>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-bold small mb-1">تعداد ستون:</label>
                                    <select id="lbl-set-columns" class="form-select form-select-sm" onchange="renderWarehouseSettingsPreview()">
                                        <option value="1">۱ ستون (تکی)</option>
                                        <option value="2">۲ ستون (دوتایی)</option>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-bold small mb-1">عرض کل رول (mm):</label>
                                    <input type="number" step="0.5" min="30" max="120" id="lbl-set-paper-width" class="form-control form-control-sm" value="55" oninput="renderWarehouseSettingsPreview()">
                                </div>

                                <div class="col-md-3">
                                    <label class="form-label fw-bold small mb-1">ارتفاع لیبل پیوسته (mm):</label>
                                    <input type="number" step="0.5" min="15" max="150" id="lbl-set-cont-height" class="form-control form-control-sm" value="30" oninput="renderWarehouseSettingsPreview()">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-bold small mb-1">عرض برچسب تکی (mm):</label>
                                    <input type="number" step="0.5" min="20" max="110" id="lbl-set-label-width" class="form-control form-control-sm" value="50" oninput="renderWarehouseSettingsPreview()">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-bold small mb-1">ارتفاع برچسب تکی (mm):</label>
                                    <input type="number" step="0.5" min="15" max="120" id="lbl-set-label-height" class="form-control form-control-sm" value="30" oninput="renderWarehouseSettingsPreview()">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-bold small mb-1">فاصله افقی / عمودی (mm):</label>
                                    <div class="input-group input-group-sm">
                                        <input type="number" step="0.5" min="0" max="15" id="lbl-set-gap-x" class="form-control" value="2" title="فاصله افقی">
                                        <input type="number" step="0.5" min="0" max="20" id="lbl-set-gap-y" class="form-control" value="2" title="فاصله عمودی">
                                    </div>
                                </div>

                                <div class="col-12 mt-3"><h6 class="fw-bold text-primary border-bottom pb-1 mb-1 small">۲. استایل نام فروشگاه و بخش‌های لیبل</h6></div>
                                <div class="col-md-3">
                                    <label class="form-label fw-bold small mb-1">جایگاه نام فروشگاه:</label>
                                    <select id="lbl-set-panel-pos" class="form-select form-select-sm" onchange="renderWarehouseSettingsPreview()">
                                        <option value="top">بالای لیبل (هدر)</option>
                                        <option value="bottom">پایین لیبل (کنار SKU)</option>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-bold small mb-1">استایل نام فروشگاه:</label>
                                    <select id="lbl-set-panel-style" class="form-select form-select-sm" onchange="renderWarehouseSettingsPreview()">
                                        <option value="pill-dark">کادر مشکی بولد</option>
                                        <option value="pill-outline">کادر خط‌دار بولد</option>
                                        <option value="bold-plain">متن ساده بولد</option>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-bold small mb-1">فونت فروشگاه (pt):</label>
                                    <input type="number" step="0.5" min="5.5" max="16" id="lbl-set-panel-font" class="form-control form-control-sm" value="8.5" oninput="renderWarehouseSettingsPreview()">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-bold small mb-1">ارتفاع بخش فروشگاه (px):</label>
                                    <input type="number" step="2" min="16" max="120" id="lbl-set-panel-height" class="form-control form-control-sm" value="28" oninput="renderWarehouseSettingsPreview()">
                                </div>

                                <div class="col-md-3">
                                    <label class="form-label fw-bold small mb-1">فونت نام کالا (pt):</label>
                                    <input type="number" step="0.5" min="5.5" max="12" id="lbl-set-font-size" class="form-control form-control-sm" value="7.5" oninput="renderWarehouseSettingsPreview()">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-bold small mb-1">ارتفاع بخش کالا (px):</label>
                                    <input type="number" step="2" min="18" max="160" id="lbl-set-title-height" class="form-control form-control-sm" value="38" oninput="renderWarehouseSettingsPreview()">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-bold small mb-1">ارتفاع بارکد (px):</label>
                                    <input type="number" step="2" min="24" max="200" id="lbl-set-barcode-height" class="form-control form-control-sm" value="54" oninput="renderWarehouseSettingsPreview()">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-bold small mb-1">ضخامت خط بارکد:</label>
                                    <select id="lbl-set-barcode-module" class="form-select form-select-sm" onchange="renderWarehouseSettingsPreview()">
                                        <option value="0">خودکار (بهترین برازش)</option>
                                        <option value="1">نازک (1px)</option>
                                        <option value="2">متوسط (2px)</option>
                                        <option value="3">ضخیم (3px)</option>
                                    </select>
                                </div>

                                <div class="col-md-3">
                                    <label class="form-label fw-bold small mb-1">ارتفاع بخش SKU (px):</label>
                                    <input type="number" step="2" min="14" max="100" id="lbl-set-meta-height" class="form-control form-control-sm" value="22" oninput="renderWarehouseSettingsPreview()">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-bold small mb-1">فاصله بین بخش‌ها (px):</label>
                                    <input type="number" step="1" min="0" max="24" id="lbl-set-section-gap" class="form-control form-control-sm" value="4" oninput="renderWarehouseSettingsPreview()">
                                </div>
                                <div class="col-md-6 d-flex align-items-end">
                                    <div class="d-flex flex-wrap gap-3 pb-1">
                                        <label class="form-check-label small fw-bold">
                                            <input type="checkbox" class="form-check-input me-1" id="lbl-set-show-panel" checked onchange="renderWarehouseSettingsPreview()"> نام فروشگاه
                                        </label>
                                        <label class="form-check-label small fw-bold">
                                            <input type="checkbox" class="form-check-input me-1" id="lbl-set-show-name" checked onchange="renderWarehouseSettingsPreview()"> نام کالا
                                        </label>
                                        <label class="form-check-label small fw-bold">
                                            <input type="checkbox" class="form-check-input me-1" id="lbl-set-show-sku" checked onchange="renderWarehouseSettingsPreview()"> کد SKU
                                        </label>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- ستون پیش‌نمایش زنده -->
                        <div class="col-lg-4 d-flex flex-column align-items-center justify-content-center bg-light rounded-4 p-3 border">
                            <div class="small fw-bold text-secondary mb-2"><i class="bi bi-eye"></i> پیش‌نمایش تقریبی لیبل</div>
                            <div id="wh-settings-live-preview" class="bg-white border border-dark-subtle shadow-sm d-flex flex-column align-items-center justify-content-between text-center p-2" style="width: 55mm; min-height: 30mm; overflow: hidden;"></div>
                            <div class="small text-muted mt-2 text-center" id="wh-settings-preview-dim">-</div>
                        </div>
                    </div>

                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-4 pt-3 border-top">
                        <button type="button" class="btn btn-outline-dark rounded-pill px-3" onclick="testWarehouseBarcodePrint(this)">
                            <i class="bi bi-upc"></i> تست چاپ بارکد
                        </button>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-light rounded-pill px-4" data-bs-dismiss="modal">انصراف</button>
                            <button type="submit" id="btn-save-lbl-settings" class="btn btn-primary rounded-pill px-4 fw-bold">
                                <i class="bi bi-check-circle-fill"></i> ذخیره تنظیمات پیش‌فرض
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- فرم مخفی POST برای ارسال امن لیست لیبل‌ها به صفحه چاپ مدل ۱ -->
<form id="wh-print-post-form" method="POST" action="snapp_label_print.php" target="_blank" class="d-none">
    <input type="hidden" name="payload" id="wh-print-post-payload" value="">
</form>

<script src="assets/js/persian-date.min.js"></script>
<script src="assets/js/persian-datepicker.min.js"></script>
<script src="assets/js/JsBarcode.all.min.js"></script>
<script>
let whTabInitialized = false;
let whCommitmentsCache = [];
let whRtsStatusesCache = {};
let whSelectedIndices = new Set();
let whModalCurrentContext = null;
let whDatepickerInstance = null;

function formatLocalDateYmd(d) {
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
}

function updateWarehouseJalaliLabel() {
    const val = document.getElementById('wh-pickup-date')?.value;
    const lbl = document.getElementById('wh-jalali-date-label');
    if (!lbl) return;
    if (!val) {
        lbl.textContent = 'همه تاریخ‌های آتی';
        return;
    }
    try {
        const parts = val.split('-').map(Number);
        const dt = new Date(parts[0], parts[1] - 1, parts[2]);
        const jalaliText = new Intl.DateTimeFormat('fa-IR', {
            weekday: 'long', year: 'numeric', month: 'long', day: 'numeric'
        }).format(dt);
        lbl.textContent = `${jalaliText} (${val})`;
    } catch (e) {
        lbl.textContent = val;
    }
}

function syncJalaliInputDisplay(d) {
    const jalaliInp = document.getElementById('wh-pickup-date-jalali');
    if (!jalaliInp) return;
    if (typeof persianDate !== 'undefined') {
        try {
            const pd = new persianDate(d);
            pd.toCalendar('persian');
            jalaliInp.value = pd.format('YYYY/MM/DD');
        } catch (e) {
            jalaliInp.value = new Intl.DateTimeFormat('fa-IR-u-nu-latn').format(d);
        }
    } else {
        jalaliInp.value = new Intl.DateTimeFormat('fa-IR-u-nu-latn').format(d);
    }
}

function setWarehouseQuickDate(offsetDays) {
    const d = new Date();
    d.setDate(d.getDate() + offsetDays);
    const inp = document.getElementById('wh-pickup-date');
    if (inp) {
        inp.value = formatLocalDateYmd(d);
    }
    if (whDatepickerInstance && typeof whDatepickerInstance.setDate === 'function') {
        whDatepickerInstance.setDate(d.getTime());
    }
    syncJalaliInputDisplay(d);
    onWarehouseDateChanged();
}

function onWarehouseDateChanged() {
    updateWarehouseJalaliLabel();
    loadNormalCommitments();
}

function initWarehousePersianDatepicker(defaultDate) {
    if (typeof $ === 'undefined' || typeof $.fn.persianDatepicker !== 'function') {
        syncJalaliInputDisplay(defaultDate);
        return;
    }
    if (!whDatepickerInstance) {
        whDatepickerInstance = $('#wh-pickup-date-jalali').persianDatepicker({
            format: 'YYYY/MM/DD',
            autoClose: true,
            initialValue: true,
            initialValueType: 'gregorian',
            persianDigit: false,
            calendar: {
                persian: { locale: 'fa' }
            },
            onSelect: function(unix) {
                const selectedDate = new Date(unix);
                const hiddenInp = document.getElementById('wh-pickup-date');
                if (hiddenInp) {
                    hiddenInp.value = formatLocalDateYmd(selectedDate);
                }
                onWarehouseDateChanged();
            }
        });
    }
    syncJalaliInputDisplay(defaultDate);
}

function initWarehouseTabIfNeeded() {
    if (!whTabInitialized) {
        whTabInitialized = true;
        const today = new Date();
        const inp = document.getElementById('wh-pickup-date');
        if (inp && !inp.value) {
            inp.value = formatLocalDateYmd(today);
        }
        initWarehousePersianDatepicker(today);
        updateWarehouseJalaliLabel();
        loadNormalCommitments();
    }
}

function getWarehouseCommitmentTitle(row) {
    const inv = row.vendor_inventory || {};
    const snappTitle = inv.title || row.title || 'کالا';
    const pachinTitle = row.pachin_title ? String(row.pachin_title).trim() : '';
    return {
        pachinTitle,
        snappTitle,
        displayPrimary: pachinTitle || snappTitle
    };
}

function loadNormalCommitments() {
    const tbody = document.getElementById('wh-commitments-tbody');
    const rtsContainer = document.getElementById('wh-rts-panels-container');
    const feedback = document.getElementById('wh-feedback-box');
    const badge = document.getElementById('wh-commitments-count-badge');
    const totalQtyEl = document.getElementById('wh-total-commitment-qty');
    const pickupTime = document.getElementById('wh-pickup-date')?.value || '';
    const query = document.getElementById('wh-search-query')?.value.trim() || '';

    whSelectedIndices.clear();
    updateWarehouseSelectionButtons();
    const selectAllChk = document.getElementById('wh-select-all-chk');
    if (selectAllChk) selectAllChk.checked = false;

    if (feedback) feedback.innerHTML = '';
    if (tbody) {
        tbody.innerHTML = `
            <tr>
                <td colspan="8" class="py-5 text-center text-muted">
                    <div class="spinner-border spinner-border-sm text-success me-2" role="status"></div>
                    در حال دریافت تعهدات انبار از اسنپ‌شاپ...
                </td>
            </tr>
        `;
    }

    const params = new URLSearchParams({
        action: 'get_normal_commitments',
        panel_id: currentActivePanelId,
        per_page: '100'
    });
    if (pickupTime) params.set('pickup_time', pickupTime);
    if (query.length >= 2) params.set('query', query);

    fetch(`snapp_action.php?${params.toString()}`)
        .then(r => r.json())
        .then(res => {
            if (!res.success) {
                if (feedback) {
                    feedback.innerHTML = `<div class="alert alert-danger py-2 small">${escapeHtml(res.message || 'خطا در دریافت تعهدات انبار.')}</div>`;
                }
                if (tbody) {
                    tbody.innerHTML = `<tr><td colspan="8" class="py-4 text-center text-muted">اطلاعاتی دریافت نشد.</td></tr>`;
                }
                return;
            }

            if (res.panel_errors && res.panel_errors.length > 0 && feedback) {
                feedback.innerHTML = `<div class="alert alert-warning py-2 small">${res.panel_errors.map(escapeHtml).join('<br>')}</div>`;
            }

            whRtsStatusesCache = res.rts_statuses || {};
            renderRtsPanelsBar(whRtsStatusesCache, pickupTime);

            const rows = res.data || [];
            whCommitmentsCache = rows;
            if (badge) badge.textContent = `${rows.length} کالا`;

            let totalCommit = 0;
            rows.forEach(r => totalCommit += Number(r.commitment_quantity ?? r.sum_quantity ?? 0));
            if (totalQtyEl) totalQtyEl.textContent = totalCommit.toLocaleString('fa-IR');

            if (rows.length === 0) {
                if (tbody) {
                    tbody.innerHTML = `
                        <tr>
                            <td colspan="8" class="py-5 text-center text-muted">
                                <i class="bi bi-inbox fs-2 d-block mb-2 opacity-50"></i>
                                هیچ تعهد ارسال به انباری برای این تاریخ یافت نشد.
                            </td>
                        </tr>
                    `;
                }
                return;
            }

            tbody.innerHTML = '';
            rows.forEach((row, idx) => {
                const inv = row.vendor_inventory || {};
                const sku = inv.sku || '-';
                const invProdId = row.inventory_product_id || inv.id || '';
                const titles = getWarehouseCommitmentTitle(row);
                const commitQty = Number(row.commitment_quantity ?? row.sum_quantity ?? 0);
                const consignQty = Number(row.consignment_quantity ?? 0);
                const totalQty = Number(row.total_quantity ?? commitQty);
                const expiredCount = Number(row.number_of_expired_orders ?? 0);
                const sumPrice = Number(row.sum_total_price ?? 0);
                const panelLabel = row._panel_label || row._seller_code || '-';

                let titleHtml = '';
                if (titles.pachinTitle) {
                    titleHtml = `<div class="fw-bold text-dark">${escapeHtml(titles.pachinTitle)}</div>
                                 <div class="text-muted small">اسنپ: ${escapeHtml(titles.snappTitle)}</div>`;
                } else {
                    titleHtml = `<div class="fw-bold text-dark">${escapeHtml(titles.snappTitle)}</div>`;
                }
                titleHtml += `<div class="font-monospace text-secondary mt-1" style="font-size:0.75rem;">SKU: ${escapeHtml(sku)} | ID: ${escapeHtml(invProdId)}</div>`;

                const expiredBadge = expiredCount > 0
                    ? `<div class="mt-1"><span class="badge bg-danger-subtle text-danger border border-danger-subtle" style="font-size:0.7rem;">${expiredCount} منقضی</span></div>`
                    : '';

                tbody.innerHTML += `
                    <tr>
                        <td>
                            <input type="checkbox" class="form-check-input wh-row-chk" data-idx="${idx}" onchange="toggleWarehouseRow(${idx}, this.checked)">
                        </td>
                        <td class="text-muted">${idx + 1}</td>
                        <td class="text-end">${titleHtml}</td>
                        <td><span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">${escapeHtml(panelLabel)}</span></td>
                        <td>
                            <span class="badge bg-success fs-6 px-3 py-1 rounded-pill">${commitQty}</span>
                            ${expiredBadge}
                        </td>
                        <td class="small text-secondary">${consignQty} / ${totalQty}</td>
                        <td class="fw-bold text-secondary small">${sumPrice ? sumPrice.toLocaleString('fa-IR') + ' ت' : '-'}</td>
                        <td>
                            <div class="d-flex flex-wrap justify-content-center gap-1">
                                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-2" onclick="openWarehouseLabelsModal(${idx})" title="مشاهده سریال‌ها و سفارش‌ها">
                                    <i class="bi bi-upc-scan"></i> سریال‌ها
                                </button>
                                <button type="button" class="btn btn-sm btn-outline-success rounded-pill px-2" onclick="quickPrintWarehouseRow(${idx}, 'web')" title="چاپ وب مدل ۱">
                                    <i class="bi bi-printer"></i> وب
                                </button>
                                <button type="button" class="btn btn-sm rounded-pill px-2 text-white" style="background:#7c3aed;" onclick="quickPrintWarehouseRow(${idx}, 'thermal')" title="چاپ حرارتی مدل ۲ (مامور محلی)">
                                    <i class="bi bi-lightning-charge-fill"></i> حرارتی
                                </button>
                            </div>
                        </td>
                    </tr>
                `;
            });
        })
        .catch(err => {
            if (feedback) {
                feedback.innerHTML = `<div class="alert alert-danger py-2 small">خطا در ارتباط با سرور: ${escapeHtml(err.message)}</div>`;
            }
        });
}

function renderRtsPanelsBar(statuses, pickupTime) {
    const container = document.getElementById('wh-rts-panels-container');
    if (!container) return;
    const keys = Object.keys(statuses || {});
    if (keys.length === 0) {
        container.innerHTML = '';
        return;
    }

    container.innerHTML = keys.map(pId => {
        const st = statuses[pId];
        const isPending = !!st.exists_pending_inbound_shipment;
        const statusBadge = isPending
            ? '<span class="badge bg-warning text-dark px-2 py-1 rounded-pill"><i class="bi bi-hourglass-split"></i> درخواست RTS در حال انتظار ثبت شده است</span>'
            : '<span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1 rounded-pill"><i class="bi bi-check-circle"></i> آماده ثبت درخواست تحویل (RTS)</span>';

        return `
            <div class="col-lg-${keys.length > 1 ? '6' : '12'}">
                <div class="card border-0 shadow-sm h-100" style="border-radius: 14px; border-right: 4px solid ${isPending ? '#f59e0b' : '#10b981'} !important;">
                    <div class="card-body p-3 d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
                        <div>
                            <div class="fw-bold text-dark d-flex align-items-center gap-2 mb-1">
                                <i class="bi bi-shop text-success"></i>
                                <span>${escapeHtml(st.panel_label)}</span>
                                <span class="font-monospace small text-muted">(${escapeHtml(st.seller_code)})</span>
                            </div>
                            ${statusBadge}
                        </div>
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <select id="wh-vehicle-${escapeHtml(pId)}" class="form-select form-select-sm" style="width: auto;" ${isPending ? 'disabled' : ''}>
                                <option value="motorcycle">موتورسیکلت</option>
                                <option value="pickup_truck">وانت</option>
                            </select>
                            <button type="button" class="btn btn-sm ${isPending ? 'btn-secondary' : 'btn-warning fw-bold'} rounded-pill px-3"
                                    onclick="requestNormalRts('${escapeHtml(pId)}', this)" ${isPending ? 'disabled' : ''}>
                                <i class="bi bi-truck"></i> درخواست تحویل به انبار (RTS)
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        `;
    }).join('');
}

function requestNormalRts(panelId, btnEl) {
    const pickupTime = document.getElementById('wh-pickup-date')?.value || '';
    const vehicleSel = document.getElementById(`wh-vehicle-${panelId}`);
    const vehicleType = vehicleSel ? vehicleSel.value : 'motorcycle';

    const confirmMsg = `آیا از ثبت درخواست آماده‌سازی ارسال به انبار (Ready To Ship) برای تاریخ ${pickupTime || 'امروز'} با وسیله «${vehicleType === 'pickup_truck' ? 'وانت' : 'موتورسیکلت'}» اطمینان دارید؟`;
    if (!confirm(confirmMsg)) return;

    const prev = btnEl.innerHTML;
    btnEl.disabled = true;
    btnEl.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال ثبت...';

    const fd = new FormData();
    fd.append('panel_id', panelId);
    if (pickupTime) fd.append('pickup_time', pickupTime);
    fd.append('vehicle_type', vehicleType);

    fetch('snapp_action.php?action=request_normal_rts', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            btnEl.disabled = false;
            btnEl.innerHTML = prev;
            if (res.success) {
                alert('✅ ' + res.message);
                loadNormalCommitments();
            } else {
                alert('❌ ' + (res.message || 'خطا در ثبت RTS.'));
            }
        })
        .catch(err => {
            btnEl.disabled = false;
            btnEl.innerHTML = prev;
            alert('خطا در ارتباط با سرور: ' + err.message);
        });
}

function toggleWarehouseRow(idx, checked) {
    if (checked) whSelectedIndices.add(idx);
    else whSelectedIndices.delete(idx);
    updateWarehouseSelectionButtons();
}

function toggleAllWarehouseRows(checked) {
    whSelectedIndices.clear();
    document.querySelectorAll('.wh-row-chk').forEach(chk => {
        chk.checked = checked;
        if (checked) whSelectedIndices.add(Number(chk.dataset.idx));
    });
    updateWarehouseSelectionButtons();
}

function updateWarehouseSelectionButtons() {
    const count = whSelectedIndices.size;
    const countSpan = document.getElementById('wh-selected-count');
    const btnWeb = document.getElementById('btn-wh-batch-web');
    const btnThermal = document.getElementById('btn-wh-batch-thermal');
    if (countSpan) countSpan.textContent = count;
    if (btnWeb) btnWeb.disabled = count === 0;
    if (btnThermal) btnThermal.disabled = count === 0;
}

async function fetchProductLabelsFromSnapp(row) {
    const inv = row.vendor_inventory || {};
    const invProdId = row.inventory_product_id || inv.id || '';
    const sku = inv.sku || '';
    const pickupTime = document.getElementById('wh-pickup-date')?.value || '';
    const panelId = row._panel_id || '';

    const qs = new URLSearchParams({
        action: 'get_normal_labels',
        inventory_product_id: invProdId,
        panel_id: panelId,
        pickup_time: pickupTime,
        sku: sku
    });
    const res = await fetch(`snapp_action.php?${qs.toString()}`);
    const json = await res.json();
    if (!json.success || !json.data) {
        throw new Error(json.message || 'خطا در دریافت لیبل‌ها');
    }
    return json.data;
}

async function openWarehouseLabelsModal(idx) {
    const row = whCommitmentsCache[idx];
    if (!row) return;

    const inv = row.vendor_inventory || {};
    const invProdId = row.inventory_product_id || inv.id || '';
    const sku = inv.sku || '';
    const titles = getWarehouseCommitmentTitle(row);

    document.getElementById('wh-modal-title').textContent = titles.displayPrimary;
    document.getElementById('wh-modal-subtitle').textContent = `SKU: ${sku || '-'} | Inventory ID: ${invProdId} | پنل: ${row._panel_label || '-'}`;

    const loadingEl = document.getElementById('wh-modal-loading');
    const contentEl = document.getElementById('wh-modal-content');
    loadingEl.classList.remove('d-none');
    contentEl.classList.add('d-none');

    bootstrap.Modal.getOrCreateInstance(document.getElementById('whProductLabelsModal')).show();

    try {
        const data = await fetchProductLabelsFromSnapp(row);
        loadingEl.classList.add('d-none');
        contentEl.classList.remove('d-none');

        const labels = data.labels || [];
        const orders = data.orders || [];

        whModalCurrentContext = {
            row,
            data,
            productName: data.pachin_title || titles.displayPrimary,
            snappTitle: titles.snappTitle,
            sku,
            invProdId,
            panelLabel: row._panel_label || data.panel_label || '',
            pickupTime: data.pickup_time || document.getElementById('wh-pickup-date')?.value || ''
        };

        document.getElementById('wh-modal-labels-count').textContent = labels.length;
        document.getElementById('wh-modal-orders-count').textContent = orders.length;

        const grid = document.getElementById('wh-modal-labels-grid');
        const emptyBox = document.getElementById('wh-modal-labels-empty');
        grid.innerHTML = '';

        if (labels.length === 0) {
            emptyBox.classList.remove('d-none');
        } else {
            emptyBox.classList.add('d-none');
            document.getElementById('wh-modal-select-all-labels').checked = true;

            labels.forEach((code, lIdx) => {
                const col = document.createElement('div');
                col.className = 'col-sm-6 col-md-4 col-lg-3';
                col.innerHTML = `
                    <label class="card border h-100 p-2 text-center shadow-sm" style="border-radius:12px; cursor:pointer;">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <input type="checkbox" class="form-check-input wh-modal-lbl-chk" value="${escapeHtml(code)}" checked>
                            <span class="badge bg-light text-dark border small">#${lIdx + 1}</span>
                        </div>
                        <div class="small fw-bold text-truncate mb-1" title="${escapeHtml(whModalCurrentContext.productName)}">${escapeHtml(whModalCurrentContext.productName)}</div>
                        <svg id="wh-prev-bc-${lIdx}" class="mx-auto" style="max-width:100%;"></svg>
                        <div class="font-monospace fw-bold small mt-1">${escapeHtml(code)}</div>
                    </label>
                `;
                grid.appendChild(col);
                try {
                    JsBarcode(`#wh-prev-bc-${lIdx}`, String(code), {
                        format: 'CODE128',
                        width: 1.4,
                        height: 36,
                        displayValue: false,
                        margin: 2
                    });
                } catch (e) {}
            });
        }

        const oTbody = document.getElementById('wh-modal-orders-tbody');
        oTbody.innerHTML = orders.length === 0
            ? '<tr><td colspan="6" class="py-3 text-muted">سفارشی ثبت نشده است.</td></tr>'
            : orders.map(o => `
                <tr>
                    <td class="font-monospace fw-bold">${escapeHtml(o.order_number || o.id || '-')}</td>
                    <td><span class="badge bg-primary rounded-pill">${Number(o.quantity || 1)}</span></td>
                    <td><span class="badge bg-secondary-subtle text-dark border">${escapeHtml(o.status || '-')}</span></td>
                    <td class="small font-monospace" dir="ltr">${escapeHtml((o.pickup_time_start_time || '').slice(0, 16))}</td>
                    <td class="small font-monospace" dir="ltr">${escapeHtml((o.created_at || '').slice(0, 16))}</td>
                    <td class="small fw-bold">${o.total_price ? Number(o.total_price).toLocaleString('fa-IR') + ' ت' : '-'}</td>
                </tr>
            `).join('');
    } catch (err) {
        loadingEl.classList.add('d-none');
        contentEl.classList.remove('d-none');
        document.getElementById('wh-modal-labels-grid').innerHTML = `<div class="col-12"><div class="alert alert-danger">${escapeHtml(err.message)}</div></div>`;
    }
}

function toggleAllModalLabels(checked) {
    document.querySelectorAll('.wh-modal-lbl-chk').forEach(c => c.checked = checked);
}

function buildLabelObjects(codes, ctx) {
    return codes.map(code => ({
        barcode: String(code),
        product_name: ctx.productName,
        snapp_title: ctx.snappTitle,
        sku: ctx.sku,
        panel_label: ctx.panelLabel,
        pickup_time: ctx.pickupTime
    }));
}

function submitWebPrintPayload(labelObjects) {
    const form = document.getElementById('wh-print-post-form');
    const input = document.getElementById('wh-print-post-payload');
    input.value = JSON.stringify({ labels: labelObjects });
    form.submit();
}

async function enqueueThermalPrint(labelObjects, meta = {}) {
    const res = await api_post_js('/print_queue.php', {
        action: 'enqueue',
        print_type: 'WAREHOUSE_LABEL',
        inventory_product_id: meta.invProdId || '',
        product_name: meta.productName || (labelObjects[0]?.product_name || 'لیبل انبار اسنپ'),
        sku: meta.sku || (labelObjects[0]?.sku || ''),
        panel_label: meta.panelLabel || (labelObjects[0]?.panel_label || ''),
        pickup_time: meta.pickupTime || '',
        labels: labelObjects
    });
    return res;
}

async function printModalSelectedLabels(mode) {
    if (!whModalCurrentContext) return;
    const selectedCodes = Array.from(document.querySelectorAll('.wh-modal-lbl-chk:checked')).map(c => c.value);
    if (selectedCodes.length === 0) {
        alert('لطفاً حداقل یک سریال را انتخاب کنید.');
        return;
    }

    const labelObjects = buildLabelObjects(selectedCodes, whModalCurrentContext);
    if (mode === 'web') {
        submitWebPrintPayload(labelObjects);
    } else {
        try {
            const res = await enqueueThermalPrint(labelObjects, whModalCurrentContext);
            alert('✅ ' + (res.message || `${labelObjects.length} لیبل در صف پرینتر حرارتی ثبت شد.`));
        } catch (err) {
            alert('❌ خطا در ارسال به صف پرینتر: ' + err.message);
        }
    }
}

async function quickPrintWarehouseRow(idx, mode) {
    const row = whCommitmentsCache[idx];
    if (!row) return;
    const inv = row.vendor_inventory || {};
    const invProdId = row.inventory_product_id || inv.id || '';
    const sku = inv.sku || '';
    const titles = getWarehouseCommitmentTitle(row);
    const pickupTime = document.getElementById('wh-pickup-date')?.value || '';

    if (mode === 'web') {
        const qs = new URLSearchParams({
            panel_id: row._panel_id || '',
            inventory_product_id: invProdId,
            pickup_time: pickupTime,
            product_name: titles.displayPrimary,
            snapp_title: titles.snappTitle,
            sku: sku
        });
        window.open(`snapp_label_print.php?${qs.toString()}`, '_blank');
        return;
    }

    try {
        const data = await fetchProductLabelsFromSnapp(row);
        const labels = data.labels || [];
        if (labels.length === 0) {
            alert('هیچ لیبلی برای این کالا توسط اسنپ ایجاد نشده است.');
            return;
        }
        const ctx = {
            productName: data.pachin_title || titles.displayPrimary,
            snappTitle: titles.snappTitle,
            sku,
            invProdId,
            panelLabel: row._panel_label || data.panel_label || '',
            pickupTime
        };
        const labelObjects = buildLabelObjects(labels, ctx);
        const res = await enqueueThermalPrint(labelObjects, ctx);
        alert(`✅ ${labels.length} لیبل برای «${ctx.productName}» به صف پرینتر حرارتی ارسال شد.`);
    } catch (err) {
        alert('❌ ' + err.message);
    }
}

async function batchPrintSelectedProducts(mode) {
    if (whSelectedIndices.size === 0) return;

    const allLabelObjects = [];
    const errors = [];
    const pickupTime = document.getElementById('wh-pickup-date')?.value || '';

    for (const idx of whSelectedIndices) {
        const row = whCommitmentsCache[idx];
        if (!row) continue;
        const inv = row.vendor_inventory || {};
        const titles = getWarehouseCommitmentTitle(row);
        try {
            const data = await fetchProductLabelsFromSnapp(row);
            const labels = data.labels || [];
            if (labels.length === 0) {
                errors.push(`${titles.displayPrimary}: لیبلی ایجاد نشده`);
                continue;
            }
            const ctx = {
                productName: data.pachin_title || titles.displayPrimary,
                snappTitle: titles.snappTitle,
                sku: inv.sku || '',
                panelLabel: row._panel_label || data.panel_label || '',
                pickupTime
            };
            allLabelObjects.push(...buildLabelObjects(labels, ctx));
        } catch (err) {
            errors.push(`${titles.displayPrimary}: ${err.message}`);
        }
    }

    if (allLabelObjects.length === 0) {
        alert('هیچ لیبلی برای چاپ یافت نشد.\n' + errors.join('\n'));
        return;
    }

    if (mode === 'web') {
        submitWebPrintPayload(allLabelObjects);
    } else {
        try {
            const res = await enqueueThermalPrint(allLabelObjects, {
                productName: `چاپ گروهی (${whSelectedIndices.size} کالا / ${allLabelObjects.length} لیبل)`,
                pickupTime
            });
            alert(`✅ ${allLabelObjects.length} لیبل در صف پرینتر حرارتی ثبت شد.` + (errors.length ? `\n\nموارد بدون لیبل:\n${errors.join('\n')}` : ''));
        } catch (err) {
            alert('❌ خطا در ارسال صف پرینتر: ' + err.message);
        }
    }
}

function onLabelRollModeChange() {
    const mode = document.getElementById('lbl-set-roll-mode')?.value;
    const colsEl = document.getElementById('lbl-set-columns');
    if (mode === 'CONTINUOUS_ROLL' && colsEl) {
        colsEl.value = '1';
    }
}

function collectWarehouseLabelSettingsForm() {
    return {
        roll_mode: document.getElementById('lbl-set-roll-mode').value,
        columns: Number(document.getElementById('lbl-set-columns').value || 1),
        paper_width_mm: Number(document.getElementById('lbl-set-paper-width').value || 55),
        continuous_label_height_mm: Number(document.getElementById('lbl-set-cont-height').value || 30),
        label_width_mm: Number(document.getElementById('lbl-set-label-width').value || 50),
        label_height_mm: Number(document.getElementById('lbl-set-label-height').value || 30),
        gap_x_mm: Number(document.getElementById('lbl-set-gap-x').value || 2),
        gap_y_mm: Number(document.getElementById('lbl-set-gap-y').value || 2),
        panel_position: document.getElementById('lbl-set-panel-pos').value,
        panel_style: document.getElementById('lbl-set-panel-style').value,
        panel_font_size_pt: Number(document.getElementById('lbl-set-panel-font').value || 8.5),
        panel_height_px: Number(document.getElementById('lbl-set-panel-height').value || 28),
        font_size_pt: Number(document.getElementById('lbl-set-font-size').value || 7.5),
        title_height_px: Number(document.getElementById('lbl-set-title-height').value || 38),
        barcode_height_px: Number(document.getElementById('lbl-set-barcode-height').value || 54),
        barcode_module_px: Number(document.getElementById('lbl-set-barcode-module').value || 0),
        meta_height_px: Number(document.getElementById('lbl-set-meta-height').value || 22),
        section_gap_px: Number(document.getElementById('lbl-set-section-gap').value || 4),
        show_product_name: document.getElementById('lbl-set-show-name').checked,
        show_sku: document.getElementById('lbl-set-show-sku').checked,
        show_panel_label: document.getElementById('lbl-set-show-panel').checked
    };
}

function renderWarehouseSettingsPreview() {
    const box = document.getElementById('wh-settings-live-preview');
    const dim = document.getElementById('wh-settings-preview-dim');
    if (!box) return;

    const s = collectWarehouseLabelSettingsForm();
    const isCont = s.roll_mode === 'CONTINUOUS_ROLL';
    const wMm = isCont ? s.paper_width_mm : s.label_width_mm;
    const hMm = isCont ? s.continuous_label_height_mm : s.label_height_mm;

    box.style.width = `${Math.max(30, Math.min(90, wMm))}mm`;
    box.style.minHeight = `${Math.max(15, Math.min(80, hMm))}mm`;
    box.style.gap = `${Math.round(s.section_gap_px / 2)}px`;
    if (dim) {
        dim.textContent = `ابعاد لیبل: ${wMm} × ${hMm} mm (${isCont ? 'رول پیوسته' : `${s.columns} ستونه برچسبی`})`;
    }

    let panelBadgeStyle = `font-size:${s.panel_font_size_pt}pt; font-weight:900; line-height:1.2; padding:1px 7px; border-radius:3px; display:inline-block;`;
    if (s.panel_style === 'pill-dark') {
        panelBadgeStyle += 'background:#000; color:#fff;';
    } else if (s.panel_style === 'pill-outline') {
        panelBadgeStyle += 'background:#fff; color:#000; border:1.5px solid #000;';
    } else {
        panelBadgeStyle += 'background:transparent; color:#000;';
    }

    const panelHtml = s.show_panel_label
        ? `<div style="min-height:${Math.round(s.panel_height_px / 2)}px;"><span style="${panelBadgeStyle}">ویانزا</span></div>`
        : '';
    const titleHtml = s.show_product_name
        ? `<div style="font-size:${s.font_size_pt}pt; font-weight:700; max-height:${Math.round(s.title_height_px / 1.5)}px; overflow:hidden; line-height:1.25;">آریا فامیلی پولیشی اسماعیل زیتونی</div>`
        : '';
    const skuHtml = s.show_sku
        ? `<span style="font-family:monospace; font-size:6.5pt; font-weight:700;">SKU: ARF-25-57-4243</span>`
        : '';

    const bottomMeta = (s.panel_position === 'bottom' ? panelHtml : '') + skuHtml;

    box.innerHTML = `
        ${s.panel_position === 'top' ? panelHtml : ''}
        ${titleHtml}
        <div class="w-100 d-flex flex-column align-items-center">
            <svg id="wh-settings-prev-svg" style="max-width:100%;"></svg>
            <div style="font-family:monospace; font-size:7.5pt; font-weight:900;">RDJTJ65B</div>
        </div>
        ${bottomMeta ? `<div class="d-flex align-items-center justify-content-center gap-1 flex-wrap" style="min-height:${Math.round(s.meta_height_px / 2)}px;">${bottomMeta}</div>` : ''}
    `;

    try {
        JsBarcode('#wh-settings-prev-svg', 'RDJTJ65B', {
            format: 'CODE128',
            width: s.barcode_module_px > 0 ? s.barcode_module_px : 1.4,
            height: Math.max(18, Math.round(s.barcode_height_px * 0.55)),
            displayValue: false,
            margin: 1
        });
    } catch (e) {}
}

async function openWarehouseLabelSettingsModal() {
    bootstrap.Modal.getOrCreateInstance(document.getElementById('warehouseLabelSettingsModal')).show();
    renderWarehouseSettingsPreview();
    try {
        const res = await api_get_js(`/print_queue.php?mode=settings&_t=${Date.now()}`);
        if (res.success && res.settings) {
            const s = res.settings;
            document.getElementById('lbl-set-roll-mode').value = s.roll_mode || 'CONTINUOUS_ROLL';
            document.getElementById('lbl-set-columns').value = String(s.columns || 1);
            document.getElementById('lbl-set-paper-width').value = s.paper_width_mm ?? 55;
            document.getElementById('lbl-set-cont-height').value = s.continuous_label_height_mm ?? s.label_height_mm ?? 30;
            document.getElementById('lbl-set-label-width').value = s.label_width_mm ?? 50;
            document.getElementById('lbl-set-label-height').value = s.label_height_mm ?? 30;
            document.getElementById('lbl-set-gap-x').value = s.gap_x_mm ?? 2;
            document.getElementById('lbl-set-gap-y').value = s.gap_y_mm ?? 2;
            document.getElementById('lbl-set-panel-pos').value = s.panel_position || 'top';
            document.getElementById('lbl-set-panel-style').value = s.panel_style || 'pill-dark';
            document.getElementById('lbl-set-panel-font').value = s.panel_font_size_pt ?? 8.5;
            document.getElementById('lbl-set-panel-height').value = s.panel_height_px ?? 28;
            document.getElementById('lbl-set-font-size').value = s.font_size_pt ?? 7.5;
            document.getElementById('lbl-set-title-height').value = s.title_height_px ?? 38;
            document.getElementById('lbl-set-barcode-height').value = s.barcode_height_px ?? 54;
            document.getElementById('lbl-set-barcode-module').value = String(s.barcode_module_px ?? 0);
            document.getElementById('lbl-set-meta-height').value = s.meta_height_px ?? 22;
            document.getElementById('lbl-set-section-gap').value = s.section_gap_px ?? 4;
            document.getElementById('lbl-set-show-name').checked = s.show_product_name !== false;
            document.getElementById('lbl-set-show-sku').checked = s.show_sku !== false;
            document.getElementById('lbl-set-show-panel').checked = s.show_panel_label !== false;
            renderWarehouseSettingsPreview();
        }
    } catch (err) {
        console.warn('Could not load label settings:', err);
    }
}

async function saveWarehouseLabelSettings(e) {
    e.preventDefault();
    const btn = document.getElementById('btn-save-lbl-settings');
    const prev = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال ذخیره...';

    try {
        const settings = collectWarehouseLabelSettingsForm();

        const res = await api_post_js('/print_queue.php', {
            action: 'save_settings',
            settings
        });

        if (res.success) {
            bootstrap.Modal.getOrCreateInstance(document.getElementById('warehouseLabelSettingsModal')).hide();
            alert('✅ ' + (res.message || 'تنظیمات چاپ ذخیره شد.'));
        } else {
            alert('❌ ' + (res.message || 'خطا در ذخیره تنظیمات.'));
        }
    } catch (err) {
        alert('❌ خطا: ' + err.message);
    } finally {
        btn.disabled = false;
        btn.innerHTML = prev;
    }
}

async function testWarehouseBarcodePrint(btnEl) {
    const prev = btnEl ? btnEl.innerHTML : '';
    if (btnEl) {
        btnEl.disabled = true;
        btnEl.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال ارسال تست...';
    }

    try {
        const testLabels = [
            {
                barcode: '12345678',
                product_name: 'تست لیبل انبار اسنپ (نمونه ۱)',
                sku: 'TEST-128-01',
                panel_label: 'تست سیستم',
                pickup_time: formatLocalDateYmd(new Date())
            },
            {
                barcode: '87654321',
                product_name: 'تست لیبل انبار اسنپ (نمونه ۲)',
                sku: 'TEST-128-02',
                panel_label: 'تست سیستم',
                pickup_time: formatLocalDateYmd(new Date())
            }
        ];

        const res = await enqueueThermalPrint(testLabels, {
            invProdId: 'TEST-BARCODE',
            productName: 'تست چاپ بارکد Code128 (۲ لیبل)',
            sku: 'TEST-128',
            panelLabel: 'تست سیستم',
            pickupTime: formatLocalDateYmd(new Date())
        });

        alert('✅ ' + (res.message || '۲ لیبل تست بارکد به صف پرینتر حرارتی ارسال شد. ظرف چند ثانیه روی BIXOLON چاپ می‌شود.'));
    } catch (err) {
        alert('❌ خطا در ارسال تست بارکد: ' + err.message);
    } finally {
        if (btnEl) {
            btnEl.disabled = false;
            btnEl.innerHTML = prev;
        }
    }
}
</script>
