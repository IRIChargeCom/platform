<?php
/**
 * ===================================================================
 * Pachin UI - Smart Price Updater (Wizard)
 * ===================================================================
 * ویزارد هوشمند ۴ مرحله‌ای بروزرسانی قیمت‌ها:
 * مرحله ۱: آپلود فایل (PDF/CSV/متن) و انتخاب دسته‌بندی و برند
 * مرحله ۲: بررسی بصری جدول استخراج‌شده و امکان اصلاح دستی
 * مرحله ۳: مچینگ هوشمند با پاچین، تفکیک سایز والدهای ترکیبی و حل تداخل
 * مرحله ۴: تایید نهایی، اعمال تراکنشی در دیتابیس و صدور گزارش
 */

$page_title = "آپدیت هوشمند قیمت کالاها (ویزارد ۴ مرحله‌ای)";
require_once 'includes/header.php';
require_once 'config.php';
require_once 'api_client.php';

// بررسی دسترسی
$user_permissions = $_SESSION['user_permissions'] ?? [];
$user_role_slug = $_SESSION['user_role'] ?? '';
$is_admin = ($user_role_slug === 'admin');

if (!$is_admin && !in_array('price_update', $user_permissions)) {
    echo "<div class='alert alert-danger my-5 text-center'>شما دسترسی به ماژول بروزرسانی قیمت را ندارید.</div>";
    require_once 'includes/footer.php';
    exit;
}

// واکشی دسته‌بندی‌های مجاز کاربر
$allowed_cats = $_SESSION['user_allowed_categories'] ?? [];
?>

<div class="container-fluid py-3">
    <!-- Header & Breadcrumbs -->
    <div class="d-flex justify-content-between align-items-center mb-4 pb-2 border-bottom">
        <div>
            <h2 class="h3 fw-bold text-primary mb-1">
                <i class="bi bi-lightning-charge-fill text-warning me-2"></i>آپدیت هوشمند قیمت کالاها
            </h2>
            <p class="text-muted small mb-0">استخراج خودکار جدول قیمت از PDF/متن، تطبیق با پاچین، تفکیک سایز والدهای ترکیبی و اعمال نهایی در چند دقیقه</p>
        </div>
        <div class="d-flex gap-2">
            <a href="price_rules_manager.php" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-gear-fill me-1"></i>قوانین و مپینگ‌ها
            </a>
            <a href="price_history.php" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-clock-history me-1"></i>تاریخچه تغییرات
            </a>
        </div>
    </div>

    <!-- Wizard Stepper Navigation -->
    <div class="card shadow-sm mb-4 border-0">
        <div class="card-body p-3">
            <div class="row text-center g-2 wizard-steps">
                <div class="col-md-3 step-item active" id="step-nav-1">
                    <div class="p-2 rounded border border-primary bg-primary text-white">
                        <span class="badge bg-white text-primary rounded-pill me-1">۱</span>
                        <b>آپلود و تنظیمات</b>
                    </div>
                </div>
                <div class="col-md-3 step-item text-muted" id="step-nav-2">
                    <div class="p-2 rounded border bg-light">
                        <span class="badge bg-secondary rounded-pill me-1">۲</span>
                        <b>بررسی بصری فایل</b>
                    </div>
                </div>
                <div class="col-md-3 step-item text-muted" id="step-nav-3">
                    <div class="p-2 rounded border bg-light">
                        <span class="badge bg-secondary rounded-pill me-1">۳</span>
                        <b>تطبیق و حل تداخل سایز</b>
                    </div>
                </div>
                <div class="col-md-3 step-item text-muted" id="step-nav-4">
                    <div class="p-2 rounded border bg-light">
                        <span class="badge bg-secondary rounded-pill me-1">۴</span>
                        <b>تأیید و گزارش اعمال</b>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Alert Container -->
    <div id="wizardAlert"></div>

    <!-- ========================================== -->
    <!-- STAGE 1: UPLOAD & SETTINGS                 -->
    <!-- ========================================== -->
    <div class="card shadow-sm border-0 mb-4 wizard-stage" id="stage-1">
        <div class="card-header bg-white py-3 border-0">
            <h5 class="card-title fw-bold text-dark mb-0">
                <i class="bi bi-cloud-arrow-up-fill text-primary me-2"></i>گام اول: آپلود لیست قیمت کارخانه و تعیین برند
            </h5>
        </div>
        <div class="card-body">
            <form id="uploadForm">
                <div class="row g-4">
                    <!-- Left: File / Text input -->
                    <div class="col-lg-7">
                        <!-- Input Type Tabs -->
                        <ul class="nav nav-pills mb-3" id="inputMethodTabs" role="tablist">
                            <li class="nav-item" role="presentation">
                                <button class="nav-link active btn-sm" id="tab-pdf-btn" data-bs-toggle="pill" data-bs-target="#tab-pdf" type="button" role="tab">
                                    <i class="bi bi-file-earmark-pdf me-1"></i>آپلود فایل PDF / CSV
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link btn-sm" id="tab-text-btn" data-bs-toggle="pill" data-bs-target="#tab-text" type="button" role="tab">
                                    <i class="bi bi-textarea-t me-1"></i>ورود دستی متن (کپی-پیست)
                                </button>
                            </li>
                        </ul>

                        <div class="tab-content" id="inputMethodContent">
                            <!-- Tab 1: File Upload -->
                            <div class="tab-pane fade show active" id="tab-pdf" role="tabpanel">
                                <div class="border border-2 border-dashed rounded p-4 text-center bg-light upload-dropzone" id="dropZone">
                                    <i class="bi bi-file-earmark-arrow-up text-primary" style="font-size: 3rem;"></i>
                                    <h6 class="mt-2 fw-bold">فایل لیست قیمت (PDF یا CSV) را اینجا بکشید یا انتخاب کنید</h6>
                                    <p class="text-muted small mb-3">پشتیبانی کامل از PDFهای فارسی شرکت‌های پاپا، نگاران، شیما، زیتون و...</p>
                                    <input type="file" id="priceFile" class="d-none" accept=".pdf,.csv,.txt">
                                    <button type="button" class="btn btn-outline-primary px-4" onclick="document.getElementById('priceFile').click()">
                                        <i class="bi bi-folder2-open me-1"></i>انتخاب فایل از سیستم
                                    </button>
                                    <div id="selectedFileName" class="mt-3 fw-bold text-success d-none"></div>
                                </div>
                            </div>

                            <!-- Tab 2: Raw Text -->
                            <div class="tab-pane fade" id="tab-text" role="tabpanel">
                                <label class="form-label small text-muted">متن پیام یا لیست قیمت دریافتی از تامین‌کننده (هر سطر یک مدل و قیمت):</label>
                                <textarea class="form-control font-monospace" id="rawTextInput" rows="8" placeholder="مثال:&#10;کاسپین مردانه: 3120000&#10;کاسپین زنانه: 2490000&#10;لوسی میانه: 3632400"></textarea>
                            </div>
                        </div>
                    </div>

                    <!-- Right: Brand & Pricing Strategy Options -->
                    <div class="col-lg-5">
                        <div class="bg-light p-3 rounded border">
                            <h6 class="fw-bold text-secondary mb-3">
                                <i class="bi bi-sliders me-1"></i>تنظیمات دسته‌بندی و فرمول
                            </h6>

                            <!-- Category Selection -->
                            <div class="mb-3">
                                <label class="form-label small fw-bold">دسته‌بندی کالاها <span class="text-danger">*</span></label>
                                <select class="form-select" id="selectCategory" required>
                                    <option value="">-- در حال دریافت دسته‌بندی‌ها... --</option>
                                </select>
                            </div>

                            <!-- Brand Selection -->
                            <div class="mb-3">
                                <label class="form-label small fw-bold">برند تأمین‌کننده <span class="text-danger">*</span></label>
                                <select class="form-select" id="selectBrand" required>
                                    <option value="">-- در حال بارگذاری برندها... --</option>
                                </select>
                            </div>

                            <!-- Profit Margin Override -->
                            <div class="mb-3">
                                <label class="form-label small fw-bold">درصد سود محاسبه قیمت فروش (%)</label>
                                <div class="input-group">
                                    <input type="number" step="0.5" class="form-control text-center fw-bold" id="inputProfitMargin" value="80">
                                    <span class="input-group-text">%</span>
                                </div>
                                <div class="form-text small" id="ruleSourceNotice">پیش‌فرض: ۸۰٪ (قابل تغییر در صفحه قوانین)</div>
                            </div>

                            <!-- Price Unit Override -->
                            <div class="mb-3">
                                <label class="form-label small fw-bold">واحد قیمت در لیست تأمین‌کننده</label>
                                <div class="d-flex gap-3">
                                    <div class="form-check">
                                        <input class="form-check-input" type="radio" name="priceUnit" id="unitRial" value="rial" checked>
                                        <label class="form-check-label small" for="unitRial">ریال (تقسیم بر ۱۰ جهت ثبت به تومان)</label>
                                    </div>
                                    <div class="form-check">
                                        <input class="form-check-input" type="radio" name="priceUnit" id="unitToman" value="toman">
                                        <label class="form-check-label small" for="unitToman">تومان (مستقیم)</label>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary w-100 mt-3 py-2 fw-bold" id="btnStartParsing">
                            <i class="bi bi-arrow-left-circle me-1"></i>استخراج جدول و رفتن به گام ۲
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- ========================================== -->
    <!-- STAGE 2: VISUAL VERIFICATION               -->
    <!-- ========================================== -->
    <div class="card shadow-sm border-0 mb-4 wizard-stage d-none" id="stage-2">
        <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
            <div>
                <h5 class="card-title fw-bold text-dark mb-1">
                    <i class="bi bi-table text-primary me-2"></i>گام دوم: بررسی و راستی‌آزمایی اقلام استخراج‌شده
                </h5>
                <p class="text-muted small mb-0">ردیف‌های زیر توسط موتور OCR و پارسر استخراج شده‌اند. در صورت نیاز، نام یا قیمت را قبل از تطبیق دستی ویرایش کنید.</p>
            </div>
            <div class="d-flex gap-2 align-items-center">
                <span class="badge bg-success fs-6" id="extractedCountBadge">0 ردیف استخراج شد</span>
            </div>
        </div>
        <div class="card-body p-0">
            <!-- Search & Quick Filters -->
            <div class="p-3 bg-light border-bottom d-flex justify-content-between align-items-center">
                <div class="input-group input-group-sm" style="max-width: 350px;">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input type="text" class="form-control" id="searchExtracted" placeholder="جستجو در اقلام استخراج‌شده...">
                </div>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="btnAddCustomRow">
                        <i class="bi bi-plus-circle me-1"></i>افزودن سطر جدید دستی
                    </button>
                </div>
            </div>

            <!-- Table of extracted items -->
            <div class="table-responsive" style="max-height: 480px; overflow-y: auto;">
                <table class="table table-hover align-middle mb-0" id="tableExtracted">
                    <thead class="table-light sticky-top">
                        <tr>
                            <th width="50">#</th>
                            <th>نام کالا در لیست (اصلاح شده)</th>
                            <th width="150">بازه سایز / تعداد</th>
                            <th width="200">قیمت خام کارخانه</th>
                            <th width="100">صفحه PDF</th>
                            <th width="80" class="text-center">عملیات</th>
                        </tr>
                    </thead>
                    <tbody id="tbodyExtracted"></tbody>
                </table>
            </div>
        </div>
        <div class="card-footer bg-white py-3 border-0 d-flex justify-content-between">
            <button type="button" class="btn btn-outline-secondary px-4" id="btnBackTo1">
                <i class="bi bi-arrow-right me-1"></i>بازگشت به گام اول
            </button>
            <button type="button" class="btn btn-primary px-4 fw-bold" id="btnGoTo3">
                <i class="bi bi-arrow-left me-1"></i>تأیید اقلام و شروع تطبیق با پاچین (گام ۳)
            </button>
        </div>
    </div>

    <!-- ========================================== -->
    <!-- STAGE 3: MATCHING & RESOLUTION             -->
    <!-- ========================================== -->
    <div class="card shadow-sm border-0 mb-4 wizard-stage d-none" id="stage-3">
        <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
            <div>
                <h5 class="card-title fw-bold text-dark mb-1">
                    <i class="bi bi-puzzle-fill text-primary me-2"></i>گام سوم: تطبیق مدل‌ها، تفکیک سایز والدهای ترکیبی و حل تداخل
                </h5>
                <p class="text-muted small mb-0">قیمت‌های جدید بر اساس درصد سود محاسبه شده‌اند. تیک سایزها و مدل‌های مورد نظر جهت اعمال را بررسی کنید.</p>
            </div>
            <div class="d-flex gap-2">
                <span class="badge bg-primary fs-6" id="badgeMatchedCount">0 مچ‌شده</span>
                <span class="badge bg-danger fs-6 d-none" id="badgeConflictCount">0 تداخل سایز</span>
                <span class="badge bg-warning text-dark fs-6 d-none" id="badgeMixedCount">0 والد ترکیبی</span>
            </div>
        </div>

        <!-- Summary Statistics Pills -->
        <div class="bg-light p-3 border-bottom">
            <div class="row g-2 text-center" id="matchingStatsRow">
                <div class="col-md-3">
                    <div class="p-2 bg-white rounded border">
                        <small class="text-muted d-block">بیشترین افزایش قیمت</small>
                        <span class="fw-bold text-danger" id="statMaxIncrease">-</span>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="p-2 bg-white rounded border">
                        <small class="text-muted d-block">بیشترین کاهش قیمت</small>
                        <span class="fw-bold text-success" id="statMaxDecrease">-</span>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="p-2 bg-white rounded border">
                        <small class="text-muted d-block">مدل‌های بدون تغییر قیمت</small>
                        <span class="fw-bold text-secondary" id="statUnchanged">-</span>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="p-2 bg-white rounded border">
                        <small class="text-muted d-block">مدل‌های حذف شده از لیست جدید</small>
                        <span class="fw-bold text-warning" id="statRemoved">-</span>
                    </div>
                </div>
            </div>
        </div>

        <div class="card-body p-0">
            <!-- Filter Tabs in Stage 3 (معماری ۷ زبانه هوشمند) -->
            <ul class="nav nav-tabs px-3 pt-2 bg-light border-bottom" id="matchingTabs">
                <li class="nav-item">
                    <button class="nav-link active fw-bold" data-filter="all">
                        <i class="bi bi-list-stars me-1 text-primary"></i>همه موارد (<span id="countTabAll">0</span>)
                    </button>
                </li>
                <li class="nav-item">
                    <button class="nav-link text-success fw-bold" data-filter="matched">
                        <i class="bi bi-check2-circle me-1"></i>تطبیق‌داده‌شده‌ها (<span id="countTabMatched">0</span>)
                    </button>
                </li>
                <li class="nav-item">
                    <button class="nav-link text-warning fw-bold" data-filter="unmatched">
                        <i class="bi bi-question-circle me-1"></i>شناسایی‌نشده در پاچین (<span id="countTabUnmatched">0</span>)
                    </button>
                </li>
                <li class="nav-item">
                    <button class="nav-link text-secondary fw-bold" data-filter="removed">
                        <i class="bi bi-eye-slash me-1"></i>مدل‌های حذف / غایب (<span id="countTabRemoved">0</span>)
                    </button>
                </li>
                <li class="nav-item">
                    <button class="nav-link text-info fw-bold" data-filter="new_models">
                        <i class="bi bi-sparkles me-1"></i>مدل‌های جدید کارخانه (<span id="countTabNewModels">0</span>)
                    </button>
                </li>
                <li class="nav-item">
                    <button class="nav-link text-primary fw-bold" data-filter="mixed">
                        <i class="bi bi-layers-half me-1"></i>والدهای ترکیبی (<span id="countTabMixed">0</span>)
                    </button>
                </li>
                <li class="nav-item">
                    <button class="nav-link text-danger fw-bold" data-filter="conflicts">
                        <i class="bi bi-exclamation-triangle me-1"></i>تداخل سایزها (<span id="countTabConflicts">0</span>)
                    </button>
                </li>
            </ul>

            <!-- Table of Matched Items -->
            <div class="table-responsive" style="max-height: 540px; overflow-y: auto;">
                <table class="table table-hover align-middle mb-0" id="tableMatching">
                    <thead class="table-light sticky-top" id="theadMatching">
                        <!-- هدر جدول متناسب با هر تب بصورت پویا تغییر می‌کند -->
                    </thead>
                    <tbody id="tbodyMatching"></tbody>
                </table>
            </div>
        </div>

        <div class="card-footer bg-white py-3 border-0 d-flex justify-content-between">
            <button type="button" class="btn btn-outline-secondary px-4" id="btnBackTo2">
                <i class="bi bi-arrow-right me-1"></i>بازگشت به گام دوم
            </button>
            <button type="button" class="btn btn-success px-4 btn-lg fw-bold" id="btnApplyAll">
                <i class="bi bi-check2-all me-1"></i>تأیید نهایی و اعمال قیمت‌ها در سیستم
            </button>
        </div>
    </div>

    <!-- ========================================== -->
    <!-- STAGE 4: REPORT & SUCCESS                  -->
    <!-- ========================================== -->
    <div class="card shadow-sm border-0 mb-4 wizard-stage d-none" id="stage-4">
        <div class="card-body py-5 text-center">
            <div class="mb-4">
                <i class="bi bi-check-circle-fill text-success" style="font-size: 4.5rem;"></i>
            </div>
            <h3 class="fw-bold text-success mb-2">بروزرسانی گروهی قیمت‌ها با موفقیت انجام شد!</h3>
            <p class="text-muted fs-6" id="successSummaryMessage">تمام تغییرات در دیتابیس ثبت شده و به صف همگام‌سازی ووکامرس و انبار ارسال گردید.</p>

            <div class="row justify-content-center my-4">
                <div class="col-md-6">
                    <div class="card bg-light border p-3">
                        <div class="d-flex justify-content-between mb-2">
                            <span class="text-muted">شناسه دسته (Batch ID):</span>
                            <span class="font-monospace fw-bold" id="reportBatchId">-</span>
                        </div>
                        <div class="d-flex justify-content-between mb-2">
                            <span class="text-muted">تعداد متغیرهای آپدیت‌شده:</span>
                            <span class="fw-bold text-primary" id="reportUpdatedVariants">0</span>
                        </div>
                        <div class="d-flex justify-content-between mb-2">
                            <span class="text-muted">تعداد مدل‌های اعمال‌شده:</span>
                            <span class="fw-bold text-dark" id="reportUpdatedModels">0</span>
                        </div>
                        <div class="d-flex justify-content-between">
                            <span class="text-muted">وضعیت ارسال به صف‌ها:</span>
                            <span class="badge bg-success">در حال صف‌بندی (Sync Pending)</span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="d-flex justify-content-center gap-3">
                <button type="button" class="btn btn-primary" onclick="location.reload()">
                    <i class="bi bi-arrow-repeat me-1"></i>بروزرسانی فایل جدید
                </button>
                <a href="price_history.php" class="btn btn-outline-secondary">
                    <i class="bi bi-clock-history me-1"></i>مشاهده تاریخچه و لاگ این بچ
                </a>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Searchable Model Picker for Pachin Models -->
<div class="modal fade" id="modalModelPicker" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-primary text-white py-3">
                <h5 class="modal-title fw-bold" id="modalModelPickerTitle">
                    <i class="bi bi-search me-2"></i>انتخاب مدل متناظر در پاچین
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-3">
                <div class="mb-3">
                    <label class="form-label small fw-bold text-muted" id="modelPickerInputLabel">جستجوی سریع مدل بر اساس نام یا کد کالا:</label>
                    <div class="input-group">
                        <span class="input-group-text bg-white"><i class="bi bi-search text-primary"></i></span>
                        <input type="text" class="form-control" id="searchModelPickerInput" placeholder="نام یا کد مدل را تایپ کنید (مثلاً: سبلان، لوسی، 458)..." autocomplete="off">
                        <button class="btn btn-outline-secondary" type="button" id="btnClearSearchModel">پاک کردن</button>
                    </div>
                </div>
                <div id="modelPickerContextInfo" class="alert alert-info py-2 small mb-2 d-none"></div>
                <div class="list-group list-group-flush border rounded shadow-sm" id="modelPickerList" style="max-height: 360px; overflow-y: auto;">
                    <!-- آیتم‌های مدل‌ها به صورت پویا اضافه می‌شوند -->
                </div>
            </div>
            <div class="modal-footer py-2 bg-light justify-content-between">
                <span class="small text-muted" id="modelPickerResultsCount">0 مدل پیدا شد</span>
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">انصراف</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Searchable Extracted Items Picker for Reverse Assignment -->
<div class="modal fade" id="modalExtractedPicker" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-dark text-white py-3">
                <h5 class="modal-title fw-bold" id="modalExtractedPickerTitle">
                    <i class="bi bi-link-45deg me-2"></i>اتصال مدل غایب پاچین به قلمی از لیست کارخانه
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-3">
                <div class="mb-3">
                    <label class="form-label small fw-bold text-muted">جستجو در اقلام استخراج‌شده از لیست کارخانه:</label>
                    <div class="input-group">
                        <span class="input-group-text bg-white"><i class="bi bi-search text-secondary"></i></span>
                        <input type="text" class="form-control" id="searchExtractedPickerInput" placeholder="نام قلم، کد کارخانه یا کلمه کلیدی را تایپ کنید..." autocomplete="off">
                        <button class="btn btn-outline-secondary" type="button" id="btnClearSearchExtracted">پاک کردن</button>
                    </div>
                </div>
                <div id="extractedPickerContextInfo" class="alert alert-warning py-2 small mb-2"></div>
                <div class="list-group list-group-flush border rounded shadow-sm" id="extractedPickerList" style="max-height: 360px; overflow-y: auto;">
                    <!-- اقلام استخراج شده کارخانه به صورت پویا اضافه می‌شوند -->
                </div>
            </div>
            <div class="modal-footer py-2 bg-light justify-content-between">
                <span class="small text-muted" id="extractedPickerResultsCount">0 قلم پیدا شد</span>
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">انصراف</button>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const API_URL = '../central_api/api/smart_price_updater.php';
    const API_KEY = '<?= UI_API_KEY ?>';

    // State Variables
    let currentStage = 1;
    let extractedItems = [];
    let matchingResults = null;
    let activeFilter = 'all';
    let currentBrandModels = []; // لیست مدل‌های برند انتخابی جهت اتصال کدهای اختصاصی کارخانه

    // Elements
    const selectCategory = document.getElementById('selectCategory');
    const selectBrand = document.getElementById('selectBrand');
    const inputProfit = document.getElementById('inputProfitMargin');
    const priceFileInput = document.getElementById('priceFile');
    const selectedFileName = document.getElementById('selectedFileName');
    const rawTextInput = document.getElementById('rawTextInput');
    const tbodyExtracted = document.getElementById('tbodyExtracted');
    const tbodyMatching = document.getElementById('tbodyMatching');
    const alertBox = document.getElementById('wizardAlert');

    function showAlert(msg, type = 'danger') {
        alertBox.innerHTML = `
            <div class="alert alert-${type} alert-dismissible fade show shadow-sm" role="alert">
                ${msg}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        `;
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function clearAlert() {
        alertBox.innerHTML = '';
    }

    // واکشی لیست مدل‌های برند انتخابی از API جهت پر کردن دراپ‌داون‌های اتصال کد
    function loadBrandModels(brandId) {
        if (!brandId) {
            currentBrandModels = [];
            return Promise.resolve([]);
        }
        return fetch(`${API_URL}?action=get_brand_models&brand_id=${brandId}`, {
            headers: { 'X-API-KEY': API_KEY }
        })
        .then(r => r.json())
        .then(res => {
            if (res.success) {
                currentBrandModels = res.models || [];
                return currentBrandModels;
            }
            return [];
        })
        .catch(err => {
            console.error('Error fetching brand models:', err);
            return [];
        });
    }

    function goToStage(stageNum) {
        currentStage = stageNum;
        document.querySelectorAll('.wizard-stage').forEach(el => el.classList.add('d-none'));
        document.getElementById(`stage-${stageNum}`).classList.remove('d-none');

        // Update Stepper
        for (let i = 1; i <= 4; i++) {
            const nav = document.getElementById(`step-nav-${i}`);
            const div = nav.querySelector('div');
            const badge = nav.querySelector('.badge');
            if (i === stageNum) {
                div.className = 'p-2 rounded border border-primary bg-primary text-white';
                badge.className = 'badge bg-white text-primary rounded-pill me-1';
            } else if (i < stageNum) {
                div.className = 'p-2 rounded border border-success bg-light text-success';
                badge.className = 'badge bg-success text-white rounded-pill me-1';
            } else {
                div.className = 'p-2 rounded border bg-light text-muted';
                badge.className = 'badge bg-secondary rounded-pill me-1';
            }
        }
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    // 1. Load Categories and Brands
    fetch(`${API_URL}?action=get_categories_and_brands`, {
        headers: { 'X-API-KEY': API_KEY }
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            selectCategory.innerHTML = '<option value="">-- همه دسته‌بندی‌ها --</option>';
            data.categories.forEach(c => {
                selectCategory.innerHTML += `<option value="${c.id}">${escapeHtml(c.name)}</option>`;
            });
            // پیش‌فرض: دمپایی و صندل
            if (data.categories.some(c => c.id == 1)) {
                selectCategory.value = '1';
            }

            selectBrand.innerHTML = '<option value="">-- انتخاب برند --</option>';
            data.brands.forEach(b => {
                selectBrand.innerHTML += `<option value="${b.id}">${escapeHtml(b.name)} ${b.code ? '(' + b.code + ')' : ''}</option>`;
            });
        }
    })
    .catch(err => showAlert('خطا در بارگذاری لیست برندها و دسته‌بندی‌ها: ' + err.message));

    // رویداد تغییر برند: بارگذاری خودکار مدل‌های متناظر آن برند
    selectBrand.addEventListener('change', function() {
        loadBrandModels(this.value);
    });

    // Drag & Drop
    const dropZone = document.getElementById('dropZone');
    ['dragenter', 'dragover'].forEach(evt => {
        dropZone.addEventListener(evt, e => { e.preventDefault(); dropZone.classList.add('border-primary', 'bg-white'); });
    });
    ['dragleave', 'drop'].forEach(evt => {
        dropZone.addEventListener(evt, e => { e.preventDefault(); dropZone.classList.remove('border-primary', 'bg-white'); });
    });
    dropZone.addEventListener('drop', e => {
        if (e.dataTransfer.files.length) {
            priceFileInput.files = e.dataTransfer.files;
            handleFileSelect(priceFileInput.files[0]);
        }
    });
    priceFileInput.addEventListener('change', e => {
        if (e.target.files.length) handleFileSelect(e.target.files[0]);
    });

    function handleFileSelect(file) {
        selectedFileName.textContent = `فایل انتخاب‌شده: ${file.name} (${(file.size / 1024).toFixed(1)} KB)`;
        selectedFileName.classList.remove('d-none');
    }

    // Submit Stage 1
    document.getElementById('uploadForm').addEventListener('submit', function(e) {
        e.preventDefault();
        clearAlert();

        const brandId = selectBrand.value;
        if (!brandId) {
            showAlert('لطفاً برند مورد نظر را انتخاب کنید.', 'warning');
            return;
        }

        const btn = document.getElementById('btnStartParsing');
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>در حال استخراج اقلام از فایل...';

        const formData = new FormData();
        formData.append('action', 'parse_file');
        formData.append('brand_id', brandId);
        formData.append('category_id', selectCategory.value);

        if (priceFileInput.files.length > 0) {
            formData.append('file', priceFileInput.files[0]);
        } else if (rawTextInput.value.trim().length > 0) {
            formData.append('raw_text', rawTextInput.value.trim());
        } else {
            showAlert('لطفاً فایل PDF/CSV را انتخاب کنید یا متن را در کادر وارد نمایید.', 'warning');
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-arrow-left-circle me-1"></i>استخراج جدول و رفتن به گام ۲';
            return;
        }

        fetch(API_URL, {
            method: 'POST',
            headers: { 'X-API-KEY': API_KEY },
            body: formData
        })
        .then(r => r.json())
        .then(data => {
            if (data.success && data.items && data.items.length > 0) {
                extractedItems = data.items;
                renderStage2Table(extractedItems);
                goToStage(2);
            } else {
                showAlert(data.error || 'هیچ قلم کالایی در این فایل شناسایی نشد.', 'warning');
            }
        })
        .catch(err => showAlert('خطا در ارتباط با سرور یا پردازش فایل: ' + err.message))
        .finally(() => {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-arrow-left-circle me-1"></i>استخراج جدول و رفتن به گام ۲';
        });
    });

    // Stage 2: Render Extracted Table
    function renderStage2Table(items) {
        document.getElementById('extractedCountBadge').textContent = `${items.length} قلم استخراج شد`;
        tbodyExtracted.innerHTML = '';

        items.forEach((item, idx) => {
            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td>${idx + 1}</td>
                <td>
                    <input type="text" class="form-control form-control-sm item-name-input" data-idx="${idx}" value="${escapeHtml(item.name || '')}">
                </td>
                <td>
                    <input type="text" class="form-control form-control-sm item-size-input" data-idx="${idx}" value="${escapeHtml(item.size_range || item.pack_info || '')}" placeholder="سایز...">
                </td>
                <td>
                    <div class="input-group input-group-sm">
                        <input type="number" class="form-control form-control-sm item-price-input" data-idx="${idx}" value="${item.raw_price || 0}">
                        <span class="input-group-text small">ریال</span>
                    </div>
                </td>
                <td class="text-center text-muted small">${item.page || 1}</td>
                <td class="text-center">
                    <button type="button" class="btn btn-sm btn-outline-danger btn-delete-row" data-idx="${idx}">
                        <i class="bi bi-trash"></i>
                    </button>
                </td>
            `;
            tbodyExtracted.appendChild(tr);
        });

        // Event listeners for inline edits
        tbodyExtracted.querySelectorAll('.item-name-input').forEach(input => {
            input.addEventListener('change', e => {
                const idx = e.target.dataset.idx;
                extractedItems[idx].name = e.target.value.trim();
            });
        });
        tbodyExtracted.querySelectorAll('.item-price-input').forEach(input => {
            input.addEventListener('change', e => {
                const idx = e.target.dataset.idx;
                extractedItems[idx].raw_price = parseFloat(e.target.value) || 0;
            });
        });
        tbodyExtracted.querySelectorAll('.item-size-input').forEach(input => {
            input.addEventListener('change', e => {
                const idx = e.target.dataset.idx;
                extractedItems[idx].size_range = e.target.value.trim();
            });
        });
        tbodyExtracted.querySelectorAll('.btn-delete-row').forEach(btn => {
            btn.addEventListener('click', e => {
                const idx = btn.dataset.idx;
                extractedItems.splice(idx, 1);
                renderStage2Table(extractedItems);
            });
        });
    }

    // Add Custom Row in Stage 2
    document.getElementById('btnAddCustomRow').addEventListener('click', () => {
        extractedItems.unshift({
            name: 'مدل جدید',
            raw_price: 1000000,
            size_range: '',
            page: 1
        });
        renderStage2Table(extractedItems);
    });

    // Search Extracted in Stage 2
    document.getElementById('searchExtracted').addEventListener('input', function() {
        const query = this.value.toLowerCase().trim();
        tbodyExtracted.querySelectorAll('tr').forEach(tr => {
            const name = tr.querySelector('.item-name-input').value.toLowerCase();
            tr.classList.toggle('d-none', !name.includes(query));
        });
    });

    // Back to 1
    document.getElementById('btnBackTo1').addEventListener('click', () => goToStage(1));

    // Go to Stage 3 (Run Matching Engine)
    document.getElementById('btnGoTo3').addEventListener('click', function() {
        if (extractedItems.length === 0) {
            showAlert('هیچ ردیفی در جدول وجود ندارد.', 'warning');
            return;
        }

        const btn = this;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>در حال تطبیق با سیستم پاچین...';

        // اطمینان از بارگذاری لیست مدل‌های برند قبل از رندر گام ۳
        const loadModelsPromise = (currentBrandModels.length === 0 && selectBrand.value)
            ? loadBrandModels(selectBrand.value)
            : Promise.resolve(currentBrandModels);

        loadModelsPromise.then(() => {
            return fetch(API_URL, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-API-KEY': API_KEY },
                body: JSON.stringify({
                    action: 'preview_matching',
                    brand_id: selectBrand.value,
                    category_id: selectCategory.value,
                    profit_percent: inputProfit.value,
                    items: extractedItems
                })
            });
        })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                matchingResults = data;
                renderStage3Table(data);
                goToStage(3);
            } else {
                showAlert(data.error || 'خطا در تطبیق مدل‌ها.', 'danger');
            }
        })
        .catch(err => showAlert('خطای ارتباط با سرور: ' + err.message))
        .finally(() => {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-arrow-left me-1"></i>تأیید اقلام و شروع تطبیق با پاچین (گام ۳)';
        });
    });

    // ==========================================
    // STAGE 3: 7-TAB DASHBOARD & MATCHING ENGINE
    // ==========================================
    const theadMatching = document.getElementById('theadMatching');

    // Modals Initialization
    const modalModelPickerEl = document.getElementById('modalModelPicker');
    const modalModelPickerBs = new bootstrap.Modal(modalModelPickerEl);
    const modalExtractedPickerEl = document.getElementById('modalExtractedPicker');
    const modalExtractedPickerBs = new bootstrap.Modal(modalExtractedPickerEl);
    let currentModelPickerCallback = null;
    let currentExtractedPickerCallback = null;

    // باز کردن پنجره مودال جستجوی مدل در پاچین
    function openModelPicker(onSelect, currentSelectedId = null, title = '', contextText = '') {
        currentModelPickerCallback = onSelect;
        if (title) document.getElementById('modalModelPickerTitle').innerHTML = `<i class="bi bi-search me-2"></i>${escapeHtml(title)}`;
        const ctx = document.getElementById('modelPickerContextInfo');
        if (contextText) {
            ctx.textContent = contextText;
            ctx.classList.remove('d-none');
        } else {
            ctx.classList.add('d-none');
        }

        const searchInput = document.getElementById('searchModelPickerInput');
        searchInput.value = '';
        renderModelPickerList('');
        modalModelPickerBs.show();
        setTimeout(() => searchInput.focus(), 350);
    }

    function renderModelPickerList(filter = '') {
        const listEl = document.getElementById('modelPickerList');
        listEl.innerHTML = '';
        const q = filter.trim().toLowerCase();
        const filtered = currentBrandModels.filter(m => {
            if (!q) return true;
            const name = (m.name || '').toLowerCase();
            const code = (m.code || '').toLowerCase();
            return name.includes(q) || code.includes(q);
        });

        document.getElementById('modelPickerResultsCount').textContent = `${filtered.length} مدل از ${currentBrandModels.length} مدل`;

        if (filtered.length === 0) {
            listEl.innerHTML = '<div class="p-3 text-center text-muted"><i class="bi bi-search me-1"></i>هیچ مدلی با این نام یا کد یافت نشد.</div>';
            return;
        }

        filtered.forEach(m => {
            const a = document.createElement('a');
            a.href = 'javascript:void(0)';
            a.className = 'list-group-item list-group-item-action d-flex justify-content-between align-items-center model-picker-item py-2';
            a.innerHTML = `
                <div>
                    <span class="fw-bold text-dark">${escapeHtml(m.name)}</span>
                    ${m.code ? `<span class="badge bg-light text-dark border ms-2">کد: ${escapeHtml(m.code)}</span>` : ''}
                </div>
                <button type="button" class="btn btn-sm btn-primary py-1 px-3">
                    <i class="bi bi-check2 me-1"></i>انتخاب این مدل
                </button>
            `;
            a.addEventListener('click', () => {
                modalModelPickerBs.hide();
                if (currentModelPickerCallback) currentModelPickerCallback(m);
            });
            listEl.appendChild(a);
        });
    }

    document.getElementById('searchModelPickerInput').addEventListener('input', function() {
        renderModelPickerList(this.value);
    });
    document.getElementById('btnClearSearchModel').addEventListener('click', function() {
        const inp = document.getElementById('searchModelPickerInput');
        inp.value = '';
        renderModelPickerList('');
        inp.focus();
    });

    // باز کردن پنجره مودال اتصال معکوس به اقلام استخراج شده کارخانه
    function openExtractedPicker(onSelect, title = '', contextText = '') {
        currentExtractedPickerCallback = onSelect;
        if (title) document.getElementById('modalExtractedPickerTitle').innerHTML = `<i class="bi bi-link-45deg me-2"></i>${escapeHtml(title)}`;
        const ctx = document.getElementById('extractedPickerContextInfo');
        if (contextText) {
            ctx.textContent = contextText;
            ctx.classList.remove('d-none');
        } else {
            ctx.classList.add('d-none');
        }

        const searchInput = document.getElementById('searchExtractedPickerInput');
        searchInput.value = '';
        renderExtractedPickerList('');
        modalExtractedPickerBs.show();
        setTimeout(() => searchInput.focus(), 350);
    }

    function renderExtractedPickerList(filter = '') {
        const listEl = document.getElementById('extractedPickerList');
        listEl.innerHTML = '';
        const q = filter.trim().toLowerCase();
        const filtered = extractedItems.filter(item => {
            if (!q) return true;
            const name = (item.name || item.raw_name || '').toLowerCase();
            const code = (item.code || '').toLowerCase();
            return name.includes(q) || code.includes(q);
        });

        document.getElementById('extractedPickerResultsCount').textContent = `${filtered.length} قلم از ${extractedItems.length} قلم`;

        if (filtered.length === 0) {
            listEl.innerHTML = '<div class="p-3 text-center text-muted"><i class="bi bi-search me-1"></i>هیچ قلمی با این مشخصات در فایل یافت نشد.</div>';
            return;
        }

        filtered.forEach(item => {
            const a = document.createElement('a');
            a.href = 'javascript:void(0)';
            a.className = 'list-group-item list-group-item-action d-flex justify-content-between align-items-center extracted-picker-item py-2';
            const priceNum = Math.round(item.raw_price || item.price || 0);
            a.innerHTML = `
                <div>
                    <span class="fw-bold text-dark">${escapeHtml(item.name || item.raw_name)}</span>
                    ${item.code ? `<span class="badge bg-danger ms-2"><i class="bi bi-tag-fill me-1"></i>کد کارخانه: ${escapeHtml(item.code)}</span>` : ''}
                    ${item.size_range || item.pack_info ? `<span class="badge bg-light text-secondary border ms-1">${escapeHtml(item.size_range || item.pack_info)}</span>` : ''}
                </div>
                <div class="d-flex align-items-center gap-2">
                    <span class="fw-bold text-primary">${priceNum.toLocaleString()} ریال</span>
                    <button type="button" class="btn btn-sm btn-dark py-1 px-3">
                        <i class="bi bi-link-45deg me-1"></i>اتصال به این قلم
                    </button>
                </div>
            `;
            a.addEventListener('click', () => {
                modalExtractedPickerBs.hide();
                if (currentExtractedPickerCallback) currentExtractedPickerCallback(item);
            });
            listEl.appendChild(a);
        });
    }

    document.getElementById('searchExtractedPickerInput').addEventListener('input', function() {
        renderExtractedPickerList(this.value);
    });
    document.getElementById('btnClearSearchExtracted').addEventListener('click', function() {
        const inp = document.getElementById('searchExtractedPickerInput');
        inp.value = '';
        renderExtractedPickerList('');
        inp.focus();
    });

    // تابع اصلی رندر داشبورد گام سوم
    function renderStage3Table(data) {
        if (!data) return;
        matchingResults = data;
        const stats = data.stats || {};

        document.getElementById('badgeMatchedCount').textContent = `${data.matched_items.length} مچ‌شده`;
        
        // Stats
        if (stats.max_increase) {
            document.getElementById('statMaxIncrease').textContent = `${stats.max_increase.model_name} (+${stats.max_increase.change_percent}%)`;
        }
        if (stats.max_decrease) {
            document.getElementById('statMaxDecrease').textContent = `${stats.max_decrease.model_name} (${stats.max_decrease.change_percent}%)`;
        }
        document.getElementById('statUnchanged').textContent = `${stats.unchanged_count || 0} مدل`;
        document.getElementById('statRemoved').textContent = `${data.removed_models.length} مدل غایب`;

        // محاسبه آمار تب‌های ۷ گانه
        const conflictsCount = data.matched_items.filter(i => i.has_conflict).length;
        const mixedCount = data.matched_items.filter(i => i.is_mixed_parent).length;
        const unmatchedList = (data.unmatched_items || []);
        const newModelsCount = unmatchedList.filter(u => !!u.is_new_model).length;
        const unmatchedRegularCount = unmatchedList.filter(u => !u.is_new_model).length;

        document.getElementById('countTabAll').textContent = data.matched_items.length + unmatchedList.length;
        document.getElementById('countTabMatched').textContent = data.matched_items.length;
        document.getElementById('countTabUnmatched').textContent = unmatchedRegularCount;
        document.getElementById('countTabRemoved').textContent = data.removed_models.length;
        document.getElementById('countTabNewModels').textContent = newModelsCount;
        document.getElementById('countTabMixed').textContent = mixedCount;
        document.getElementById('countTabConflicts').textContent = conflictsCount;

        if (conflictsCount > 0) {
            const b = document.getElementById('badgeConflictCount');
            b.textContent = `${conflictsCount} تداخل سایز`;
            b.classList.remove('d-none');
        }
        if (mixedCount > 0) {
            const b = document.getElementById('badgeMixedCount');
            b.textContent = `${mixedCount} والد ترکیبی`;
            b.classList.remove('d-none');
        }

        renderStage3CurrentTab(activeFilter);
    }

    // رندر پین‌های فلکس‌باکس سایزها بدون تداخل در راست‌چین
    function renderSizePills(item, mIdx) {
        if (!item.is_mixed_parent || !item.all_model_sizes || item.all_model_sizes.length === 0) {
            return `<small class="text-muted">${item.variants_count || (item.variants ? item.variants.length : 0)} سایز / متغیر</small>`;
        }

        // مرتب‌سازی عددی و صعودی سایزها (مثلاً: 37, 38, 39, 40, 4041, 41, 42, ...)
        const sortedSizes = [...item.all_model_sizes].sort((a, b) => {
            const numA = parseInt(String(a).replace(/[^0-9]/g, '')) || 0;
            const numB = parseInt(String(b).replace(/[^0-9]/g, '')) || 0;
            const valA = (numA > 1000) ? parseInt(String(numA).substring(0, 2)) : numA;
            const valB = (numB > 1000) ? parseInt(String(numB).substring(0, 2)) : numB;
            if (valA === valB) return numA - numB;
            return valA - valB;
        });

        const pillsHtml = sortedSizes.map(sz => {
            const isChecked = item.selected_sizes.includes(sz);
            return `
                <label class="size-pill d-inline-flex align-items-center gap-1 border rounded user-select-none ${isChecked ? 'active' : ''}">
                    <input class="size-check-box form-check-input" type="checkbox" value="${sz}" ${isChecked ? 'checked' : ''} data-midx="${mIdx}">
                    <span class="font-monospace">${sz}</span>
                </label>
            `;
        }).join('');

        return `
            <div class="border rounded p-2 bg-white small mb-1 shadow-sm">
                <div class="d-flex justify-content-between align-items-center text-muted mb-2 border-bottom pb-1">
                    <div>
                        <span class="badge bg-primary me-1">والد ترکیبی</span>
                        <span class="small text-dark fw-bold">سایزهای مشمول:</span>
                    </div>
                    <div class="d-flex gap-1 align-items-center">
                        <button type="button" class="btn btn-outline-secondary btn-xs btn-quick-select-all" data-midx="${mIdx}" title="انتخاب تمام سایزها">همه</button>
                        <button type="button" class="btn btn-outline-secondary btn-xs btn-quick-deselect-all" data-midx="${mIdx}" title="لغو انتخاب تمام سایزها">هیچکدام</button>
                        <button type="button" class="btn btn-link btn-xs p-0 text-decoration-none btn-save-override" data-idx="${mIdx}" title="ذخیره این انتخاب برای استفاده در آپدیت‌های آینده">💾 ذخیره الگو</button>
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-1">
                    ${pillsHtml}
                </div>
            </div>
        `;
    }

    // رندر یک ردیف کالا برای تب‌های استاندارد (همه، تطبیق‌داده‌شده، والد ترکیبی، تداخل)
    function renderStandardMatchedRow(item, mIdx) {
        const tr = document.createElement('tr');
        tr.dataset.type = item.has_conflict ? 'conflict' : (item.is_mixed_parent ? 'mixed' : 'normal');
        tr.className = item.has_conflict ? 'table-danger' : (item.is_mixed_parent ? 'table-warning' : (item.matched_by_code ? 'table-info' : ''));

        // Price change badge
        let chgBadge = '<span class="badge bg-secondary">0%</span>';
        if (item.change_percent > 0) {
            chgBadge = `<span class="badge bg-danger">+${item.change_percent}%</span>`;
        } else if (item.change_percent < 0) {
            chgBadge = `<span class="badge bg-success">${item.change_percent}%</span>`;
        }

        // Supplier code badge
        let codeBadge = '';
        if (item.supplier_code) {
            if (item.matched_by_code) {
                codeBadge = `<span class="badge bg-success ms-1"><i class="bi bi-link-45deg me-1"></i>کد: ${item.supplier_code}</span>`;
            } else {
                codeBadge = `<span class="badge bg-light text-dark border ms-1">کد: ${item.supplier_code}</span>`;
            }
        }

        // Conflict html
        let conflictHtml = '';
        if (item.has_conflict && item.conflict_details) {
            const confSize = item.conflict_details[0].conflicting_size;
            conflictHtml = `
                <div class="alert alert-danger p-2 small mb-1">
                    <i class="bi bi-exclamation-triangle-fill me-1"></i><b>تداخل سایز ${confSize}:</b> قیمت رده‌های دیگر متفاوت است.
                    <div class="d-flex gap-2 mt-1">
                        <label><input type="radio" name="conf_${mIdx}" value="higher" checked> بالاتر</label>
                        <label><input type="radio" name="conf_${mIdx}" value="lower"> پایین‌تر</label>
                        <label><input type="radio" name="conf_${mIdx}" value="average"> میانگین</label>
                    </div>
                </div>
            `;
        }

        tr.innerHTML = `
            <td>
                <input type="checkbox" class="match-check-box" data-midx="${mIdx}" checked>
            </td>
            <td>
                <b>${escapeHtml(item.extracted_name)}</b>
                ${item.detected_term ? `<span class="badge bg-light text-dark border ms-1">${escapeHtml(item.detected_term)}</span>` : ''}
                ${codeBadge}
            </td>
            <td>
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <span class="fw-bold text-primary">${escapeHtml(item.model_name)}</span>
                        <small class="text-muted d-block">${item.model_code || ''}</small>
                    </div>
                    <button type="button" class="btn btn-outline-primary btn-xs ms-2 btn-edit-match" data-midx="${mIdx}" title="تغییر یا اصلاح مدل متناظر در پاچین">
                        <i class="bi bi-pencil-square me-1"></i>ویرایش تطبیق
                    </button>
                </div>
            </td>
            <td>
                <small class="text-muted text-decoration-line-through">${Math.round(item.current_purchase_price).toLocaleString()}</small>
                <div class="fw-bold text-dark">${Math.round(item.new_purchase_price).toLocaleString()} تومان</div>
            </td>
            <td class="text-center">${chgBadge}</td>
            <td>
                <div class="input-group input-group-sm">
                    <input type="number" class="form-control form-control-sm item-selling-input fw-bold" data-midx="${mIdx}" value="${item.new_selling_price}">
                    <span class="input-group-text">ت</span>
                </div>
                <small class="text-muted">سود: ${item.profit_percent}%</small>
            </td>
            <td>
                ${conflictHtml}
                ${renderSizePills(item, mIdx)}
            </td>
        `;

        return tr;
    }

    // رندر تب فعال
    function renderStage3CurrentTab(filter) {
        if (!matchingResults) return;
        tbodyMatching.innerHTML = '';

        if (filter === 'all') {
            // هدر تب همه موارد
            theadMatching.innerHTML = `
                <tr>
                    <th width="40"><input type="checkbox" id="selectAllMatches" checked></th>
                    <th>نام در لیست کارخانه</th>
                    <th>مدل متناظر در پاچین</th>
                    <th width="140">خرید فعلی / جدید</th>
                    <th width="80" class="text-center">تغییر</th>
                    <th width="140">فروش جدید (تومان)</th>
                    <th width="300">سایزبندی / حل تداخل</th>
                </tr>
            `;

            // ۱. ردیف‌های مشکل‌دار با رنگ قرمز در ابتدا طبق درخواست صریح کاربر:
            const unmatchedWithCode = (matchingResults.unmatched_items || []).filter(u => !!u.supplier_code);
            if (unmatchedWithCode.length > 0) {
                const sepTr = document.createElement('tr');
                sepTr.className = 'table-danger text-danger fw-bold border-top border-bottom border-danger';
                sepTr.innerHTML = `
                    <td colspan="7" class="py-2">
                        <i class="bi bi-exclamation-triangle-fill me-2 fs-6"></i>
                        اقلام دارای کد کارخانه متصل‌نشده (${unmatchedWithCode.length} مورد - با رنگ قرمز در ردیف‌های اول جهت رسیدگی فوری):
                    </td>
                `;
                tbodyMatching.appendChild(sepTr);

                unmatchedWithCode.forEach(u => {
                    const tr = document.createElement('tr');
                    tr.className = 'table-danger border-start border-danger border-4';
                    tr.innerHTML = `
                        <td class="text-center"><i class="bi bi-tag-fill text-danger fs-5"></i></td>
                        <td>
                            <b>${escapeHtml(u.extracted_name)}</b>
                            <span class="badge bg-danger fs-6 ms-1"><i class="bi bi-tag-fill me-1"></i>کد: ${escapeHtml(u.supplier_code)}</span>
                        </td>
                        <td colspan="2">
                            <button type="button" class="btn btn-sm btn-danger btn-assign-unmatched" data-code="${escapeHtml(u.supplier_code)}" data-name="${escapeHtml(u.extracted_name)}">
                                <i class="bi bi-link-45deg me-1"></i>انتخاب مدل پاچین و ذخیره اتصال دائمی
                            </button>
                        </td>
                        <td class="text-center"><span class="badge bg-danger">فاقد اتصال</span></td>
                        <td><b class="text-dark">${Math.round(u.raw_price).toLocaleString()} ریال</b></td>
                        <td><small class="text-muted">پس از اتصال، برای همیشه در تمام لیست‌های بعدی خودکار شناسایی می‌شود.</small></td>
                    `;
                    tbodyMatching.appendChild(tr);
                });

                if (matchingResults.matched_items.length > 0) {
                    const sepTr2 = document.createElement('tr');
                    sepTr2.className = 'table-light text-muted fw-bold border-top';
                    sepTr2.innerHTML = `
                        <td colspan="7" class="py-2">
                            <i class="bi bi-check2-circle me-1 text-success"></i>
                            اقلام تطبیق‌داده‌شده با پاچین (${matchingResults.matched_items.length} قلم):
                        </td>
                    `;
                    tbodyMatching.appendChild(sepTr2);
                }
            }

            // ۲. رندر اقلام مچ شده
            matchingResults.matched_items.forEach((item, mIdx) => {
                tbodyMatching.appendChild(renderStandardMatchedRow(item, mIdx));
            });

        } else if (filter === 'matched') {
            theadMatching.innerHTML = `
                <tr>
                    <th width="40"><input type="checkbox" id="selectAllMatches" checked></th>
                    <th>نام در لیست کارخانه</th>
                    <th>مدل متناظر در پاچین (امکان ویرایش تطبیق)</th>
                    <th width="140">خرید فعلی / جدید</th>
                    <th width="80" class="text-center">تغییر</th>
                    <th width="140">فروش جدید (تومان)</th>
                    <th width="300">سایزبندی و والدهای ترکیبی</th>
                </tr>
            `;

            if (matchingResults.matched_items.length === 0) {
                tbodyMatching.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-muted">هیچ مدلی هنوز تطبیق داده نشده است.</td></tr>';
                return;
            }

            matchingResults.matched_items.forEach((item, mIdx) => {
                tbodyMatching.appendChild(renderStandardMatchedRow(item, mIdx));
            });

        } else if (filter === 'unmatched') {
            theadMatching.innerHTML = `
                <tr>
                    <th width="50">#</th>
                    <th>نام قلم در لیست کارخانه</th>
                    <th width="130">کد کارخانه</th>
                    <th width="150">قیمت خام کارخانه</th>
                    <th width="220">پیشنهاد شباهت سیستم</th>
                    <th width="220" class="text-center">عملیات انتساب به پاچین</th>
                </tr>
            `;

            const unList = (matchingResults.unmatched_items || []).filter(u => !u.is_new_model);
            if (unList.length === 0) {
                tbodyMatching.innerHTML = '<tr><td colspan="6" class="text-center py-4 text-success"><i class="bi bi-check-circle-fill me-1"></i>تمام اقلام این لیست با موفقیت متناظر شده‌اند!</td></tr>';
                return;
            }

            unList.forEach((u, uIdx) => {
                const tr = document.createElement('tr');
                tr.className = u.supplier_code ? 'table-danger' : 'table-light';
                let candHtml = '<span class="text-muted small">بدون مدل مشابه</span>';
                if (u.candidate_model) {
                    candHtml = `<span class="badge bg-light text-dark border">مشابه: ${escapeHtml(u.candidate_model.name)} (${u.similarity_score}%)</span>`;
                }

                tr.innerHTML = `
                    <td>${uIdx + 1}</td>
                    <td><b>${escapeHtml(u.extracted_name)}</b></td>
                    <td>${u.supplier_code ? `<span class="badge bg-danger">کد: ${escapeHtml(u.supplier_code)}</span>` : '<span class="text-muted">-</span>'}</td>
                    <td><b class="text-dark">${Math.round(u.raw_price).toLocaleString()} ریال</b></td>
                    <td>${candHtml}</td>
                    <td class="text-center">
                        <button type="button" class="btn btn-sm btn-primary btn-assign-unmatched" data-code="${escapeHtml(u.supplier_code || '')}" data-name="${escapeHtml(u.extracted_name)}">
                            <i class="bi bi-search me-1"></i>انتخاب و انتساب مدل پاچین
                        </button>
                    </td>
                `;
                tbodyMatching.appendChild(tr);
            });

        } else if (filter === 'removed') {
            theadMatching.innerHTML = `
                <tr>
                    <th width="50">#</th>
                    <th>نام مدل در پاچین</th>
                    <th width="130">کد پاچین</th>
                    <th width="140">قیمت خرید فعلی</th>
                    <th width="140">قیمت فروش فعلی</th>
                    <th width="120">تعداد متغیرها</th>
                    <th width="240" class="text-center">عملیات (اتصال معکوس به قلم کارخانه)</th>
                </tr>
            `;

            const remList = matchingResults.removed_models || [];
            if (remList.length === 0) {
                tbodyMatching.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-muted">هیچ مدل غایبی شناسایی نشد (تمام مدل‌های پاچین در لیست کارخانه موجودند).</td></tr>';
                return;
            }

            remList.forEach((r, rIdx) => {
                const tr = document.createElement('tr');
                tr.className = 'table-secondary';
                tr.innerHTML = `
                    <td>${rIdx + 1}</td>
                    <td><b>${escapeHtml(r.name)}</b></td>
                    <td><span class="text-muted">${r.code || '-'}</span></td>
                    <td><b class="text-muted">${Math.round(r.current_purchase_price).toLocaleString()} تومان</b></td>
                    <td><b class="text-muted">${Math.round(r.current_selling_price).toLocaleString()} تومان</b></td>
                    <td><small class="text-muted">${r.variants_count} سایز / متغیر</small></td>
                    <td class="text-center">
                        <button type="button" class="btn btn-sm btn-dark btn-reverse-link" data-model-id="${r.model_id}" data-model-name="${escapeHtml(r.name)}">
                            <i class="bi bi-link-45deg me-1"></i>اتصال به قلمی از لیست کارخانه
                        </button>
                    </td>
                `;
                tbodyMatching.appendChild(tr);
            });

        } else if (filter === 'new_models') {
            theadMatching.innerHTML = `
                <tr>
                    <th width="50">#</th>
                    <th>نام قلم جدید در کارخانه</th>
                    <th width="130">کد کارخانه</th>
                    <th width="150">قیمت خام کارخانه</th>
                    <th width="180">وضعیت</th>
                    <th width="240" class="text-center">عملیات</th>
                </tr>
            `;

            const newList = (matchingResults.unmatched_items || []).filter(u => !!u.is_new_model);
            if (newList.length === 0) {
                tbodyMatching.innerHTML = '<tr><td colspan="6" class="text-center py-4 text-muted">هیچ مدل جدیدی در لیست کارخانه یافت نشد.</td></tr>';
                return;
            }

            newList.forEach((u, uIdx) => {
                const tr = document.createElement('tr');
                tr.className = 'table-info';
                tr.innerHTML = `
                    <td>${uIdx + 1}</td>
                    <td><b class="text-dark">${escapeHtml(u.extracted_name)}</b></td>
                    <td>${u.supplier_code ? `<span class="badge bg-secondary">کد: ${escapeHtml(u.supplier_code)}</span>` : '<span class="text-muted">-</span>'}</td>
                    <td><b class="text-dark">${Math.round(u.raw_price).toLocaleString()} ریال</b></td>
                    <td><span class="badge bg-info text-dark"><i class="bi bi-sparkles me-1"></i>مدل جدید کارخانه</span></td>
                    <td class="text-center">
                        <button type="button" class="btn btn-sm btn-outline-primary btn-assign-unmatched" data-code="${escapeHtml(u.supplier_code || '')}" data-name="${escapeHtml(u.extracted_name)}">
                            <i class="bi bi-link-45deg me-1"></i>اتصال به مدل موجود
                        </button>
                    </td>
                `;
                tbodyMatching.appendChild(tr);
            });

        } else if (filter === 'mixed') {
            theadMatching.innerHTML = `
                <tr>
                    <th width="40"><input type="checkbox" id="selectAllMatches" checked></th>
                    <th>نام در لیست کارخانه</th>
                    <th>مدل متناظر در پاچین</th>
                    <th width="140">خرید فعلی / جدید</th>
                    <th width="80" class="text-center">تغییر</th>
                    <th width="140">فروش جدید (تومان)</th>
                    <th width="300">سایزبندی والد ترکیبی</th>
                </tr>
            `;

            const mixedList = matchingResults.matched_items.filter(i => i.is_mixed_parent);
            if (mixedList.length === 0) {
                tbodyMatching.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-muted">هیچ والد ترکیبی در این لیست وجود ندارد.</td></tr>';
                return;
            }

            matchingResults.matched_items.forEach((item, mIdx) => {
                if (item.is_mixed_parent) {
                    tbodyMatching.appendChild(renderStandardMatchedRow(item, mIdx));
                }
            });

        } else if (filter === 'conflicts') {
            theadMatching.innerHTML = `
                <tr>
                    <th width="40"><input type="checkbox" id="selectAllMatches" checked></th>
                    <th>نام در لیست کارخانه</th>
                    <th>مدل متناظر در پاچین</th>
                    <th width="140">خرید فعلی / جدید</th>
                    <th width="80" class="text-center">تغییر</th>
                    <th width="140">فروش جدید (تومان)</th>
                    <th width="300">حل تداخل سایزها</th>
                </tr>
            `;

            const confList = matchingResults.matched_items.filter(i => i.has_conflict);
            if (confList.length === 0) {
                tbodyMatching.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-success"><i class="bi bi-check-circle me-1"></i>هیچ تداخل سایزی شناسایی نشد!</td></tr>';
                return;
            }

            matchingResults.matched_items.forEach((item, mIdx) => {
                if (item.has_conflict) {
                    tbodyMatching.appendChild(renderStandardMatchedRow(item, mIdx));
                }
            });
        }

        attachStage3EventHandlers();
    }

    function attachStage3EventHandlers() {
        // ۱. تیک زدن سایزها در والد ترکیبی
        tbodyMatching.querySelectorAll('.size-check-box').forEach(cb => {
            cb.addEventListener('change', e => {
                const mIdx = e.target.dataset.midx;
                const sz = e.target.value;
                const parentLabel = e.target.closest('.size-pill');
                if (parentLabel) parentLabel.classList.toggle('active', e.target.checked);

                if (e.target.checked) {
                    if (!matchingResults.matched_items[mIdx].selected_sizes.includes(sz)) {
                        matchingResults.matched_items[mIdx].selected_sizes.push(sz);
                    }
                } else {
                    matchingResults.matched_items[mIdx].selected_sizes = matchingResults.matched_items[mIdx].selected_sizes.filter(s => s !== sz);
                }
            });
        });

        // ۲. انتخاب سریع همه / هیچکدام سایزها در والد ترکیبی
        tbodyMatching.querySelectorAll('.btn-quick-select-all').forEach(btn => {
            btn.addEventListener('click', () => {
                const mIdx = btn.dataset.midx;
                const item = matchingResults.matched_items[mIdx];
                if (item && item.all_model_sizes) {
                    item.selected_sizes = [...item.all_model_sizes];
                    renderStage3CurrentTab(activeFilter);
                }
            });
        });

        tbodyMatching.querySelectorAll('.btn-quick-deselect-all').forEach(btn => {
            btn.addEventListener('click', () => {
                const mIdx = btn.dataset.midx;
                const item = matchingResults.matched_items[mIdx];
                if (item) {
                    item.selected_sizes = [];
                    renderStage3CurrentTab(activeFilter);
                }
            });
        });

        // ۳. ذخیره الگوی سایزبندی برای والدهای ترکیبی
        tbodyMatching.querySelectorAll('.btn-save-override').forEach(btn => {
            btn.addEventListener('click', () => {
                const mIdx = btn.dataset.idx;
                const item = matchingResults.matched_items[mIdx];
                btn.disabled = true;
                btn.textContent = 'در حال ذخیره...';

                fetch(API_URL, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-API-KEY': API_KEY },
                    body: JSON.stringify({
                        action: 'save_size_override',
                        override: {
                            brand_id: selectBrand.value,
                            model_id: item.model_id,
                            supplier_term: item.detected_term || 'پیش‌فرض',
                            size_filter: item.selected_sizes,
                            conflict_resolution: 'manual'
                        }
                    })
                })
                .then(r => r.json())
                .then(res => {
                    if (res.success) {
                        btn.textContent = '✅ ذخیره شد';
                        btn.className = 'btn btn-link btn-xs p-0 text-success fw-bold';
                    } else {
                        btn.textContent = 'خطا در ذخیره';
                        btn.disabled = false;
                    }
                });
            });
        });

        // ۴. ویرایش تطبیق کالا (تب تطبیق داده شده‌ها)
        tbodyMatching.querySelectorAll('.btn-edit-match').forEach(btn => {
            btn.addEventListener('click', () => {
                const mIdx = btn.dataset.midx;
                const item = matchingResults.matched_items[mIdx];
                openModelPicker((selectedModel) => {
                    item.model_id = selectedModel.id;
                    item.model_name = selectedModel.name;
                    item.model_code = selectedModel.code || '';
                    item.matched_by_code = false;

                    // اگر کد کارخانه داشت، پیشنهاد اتصال کد به این مدل
                    if (item.supplier_code) {
                        if (confirm(`آیا مایلید کد کارخانه «${item.supplier_code}» برای همیشه به مدل «${selectedModel.name}» متصل شود؟`)) {
                            saveSupplierCodeBinding(item.supplier_code, selectedModel.id, selectedModel.name);
                            return;
                        }
                    }

                    renderStage3CurrentTab(activeFilter);
                    showAlert(`مدل ردیف «${item.extracted_name}» به «${selectedModel.name}» تغییر داده شد.`, 'info');
                }, item.model_id, `ویرایش مدل متناظر برای: ${item.extracted_name}`, `مدل فعلی: ${item.model_name}`);
            });
        });

        // ۵. انتساب مدل به قلم شناسایی‌نشده (تب شناسایی‌نشده و مدل‌های جدید)
        tbodyMatching.querySelectorAll('.btn-assign-unmatched').forEach(btn => {
            btn.addEventListener('click', () => {
                const code = btn.dataset.code || '';
                const rawName = btn.dataset.name || '';

                openModelPicker((selectedModel) => {
                    if (code) {
                        if (confirm(`آیا از اتصال دائمی کد کارخانه «${code}» به مدل «${selectedModel.name}» در پاچین اطمینان دارید؟`)) {
                            saveSupplierCodeBinding(code, selectedModel.id, selectedModel.name);
                        }
                    } else {
                        if (confirm(`آیا از اتصال نام «${rawName}» به مدل «${selectedModel.name}» در پاچین اطمینان دارید؟`)) {
                            fetch(API_URL, {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json', 'X-API-KEY': API_KEY },
                                body: JSON.stringify({
                                    action: 'save_mapping',
                                    brand_id: selectBrand.value,
                                    supplier_term: rawName,
                                    pachin_suffix: '',
                                    age_group: null
                                })
                            })
                            .then(r => r.json())
                            .then(res => {
                                showAlert(`نگاشت نام با موفقیت ذخیره شد. در حال محاسبه مجدد تطبیق...`, 'success');
                                document.getElementById('btnGoTo3').click();
                            });
                        }
                    }
                }, null, `انتساب مدل پاچین به قلم: ${rawName}`, `نام استخراج‌شده از کارخانه: ${rawName}`);
            });
        });

        // ۶. اتصال معکوس مدل غایب پاچین به قلمی از کارخانه (تب مدل‌های غایب)
        tbodyMatching.querySelectorAll('.btn-reverse-link').forEach(btn => {
            btn.addEventListener('click', () => {
                const modelId = btn.dataset.modelId;
                const modelName = btn.dataset.modelName;

                openExtractedPicker((extractedItem) => {
                    const fCode = extractedItem.code || '';
                    const fName = extractedItem.name || extractedItem.raw_name || '';

                    if (fCode) {
                        if (confirm(`آیا از اتصال دائمی کد کارخانه «${fCode}» (${fName}) به مدل غایب «${modelName}» اطمینان دارید؟`)) {
                            saveSupplierCodeBinding(fCode, modelId, modelName);
                        }
                    } else {
                        if (confirm(`آیا از اتصال قلم «${fName}» به مدل غایب «${modelName}» اطمینان دارید؟`)) {
                            fetch(API_URL, {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json', 'X-API-KEY': API_KEY },
                                body: JSON.stringify({
                                    action: 'save_mapping',
                                    brand_id: selectBrand.value,
                                    supplier_term: fName,
                                    pachin_suffix: '',
                                    age_group: null
                                })
                            })
                            .then(r => r.json())
                            .then(res => {
                                showAlert(`اتصال برقرار شد. در حال محاسبه مجدد تطبیق...`, 'success');
                                document.getElementById('btnGoTo3').click();
                            });
                        }
                    }
                }, `اتصال مدل «${modelName}» به قلم کارخانه`, `لطفاً قلم متناظر با مدل «${modelName}» را از لیست کارخانه انتخاب نمایید:`);
            });
        });

        // ۷. انتخاب همه در جدول
        const selectAllCb = document.getElementById('selectAllMatches');
        if (selectAllCb) {
            selectAllCb.addEventListener('change', function() {
                tbodyMatching.querySelectorAll('.match-check-box').forEach(cb => cb.checked = this.checked);
            });
        }
    }

    // ذخیره اتصال کد تامین‌کننده به مدل پاچین
    function saveSupplierCodeBinding(code, modelId, modelName = '', onSuccess = null) {
        if (!code || !modelId) return;
        fetch(API_URL, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-API-KEY': API_KEY },
            body: JSON.stringify({
                action: 'save_supplier_code',
                code_data: {
                    brand_id: selectBrand.value,
                    supplier_code: code,
                    model_id: modelId,
                    notes: 'اتصال هوشمند از ویزارد آپدیت قیمت'
                }
            })
        })
        .then(r => r.json())
        .then(res => {
            if (res.success) {
                showAlert(`کد کارخانه ${code} با موفقیت به مدل «${modelName || modelId}» متصل گردید. در حال به‌روزرسانی تطبیق...`, 'success');
                if (onSuccess) onSuccess();
                else document.getElementById('btnGoTo3').click();
            } else {
                alert(res.error || 'خطا در ذخیره اتصال کد.');
            }
        })
        .catch(err => alert('خطا در ارتباط با سرور: ' + err.message));
    }

    // سوئیچ تب‌های ۷ گانه در گام سوم
    document.querySelectorAll('#matchingTabs button').forEach(btn => {
        btn.addEventListener('click', function() {
            document.querySelectorAll('#matchingTabs button').forEach(b => b.classList.remove('active'));
            this.classList.add('active');
            activeFilter = this.dataset.filter;
            renderStage3CurrentTab(activeFilter);
        });
    });

    // Back to 2
    document.getElementById('btnBackTo2').addEventListener('click', () => goToStage(2));

    // Final Apply (Stage 3 -> 4)
    document.getElementById('btnApplyAll').addEventListener('click', function() {
        const checkedBoxes = Array.from(tbodyMatching.querySelectorAll('.match-check-box:checked'));
        if (checkedBoxes.length === 0) {
            showAlert('لطفاً حداقل یک مدل را برای اعمال قیمت انتخاب کنید.', 'warning');
            return;
        }

        if (!confirm(`آیا از اعمال قطعی قیمت‌های جدید برای ${checkedBoxes.length} مدل در سیستم اطمینان دارید؟`)) {
            return;
        }

        const btn = this;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>در حال ثبت تراکنشی در پایگاه داده...';

        const itemsToApply = [];
        checkedBoxes.forEach(cb => {
            const mIdx = parseInt(cb.dataset.midx);
            const item = matchingResults.matched_items[mIdx];
            
            // Get selected SKUs based on selected_sizes
            const targetSizes = new Set(item.selected_sizes || []);
            const chosenSkus = (item.variants || [])
                .filter(v => targetSizes.size === 0 || targetSizes.has(v.size))
                .map(v => v.sku);

            // Read custom selling price if changed
            const sellInput = tbodyMatching.querySelector(`.item-selling-input[data-midx="${mIdx}"]`);
            const finalSelling = sellInput ? parseFloat(sellInput.value) : item.new_selling_price;

            itemsToApply.push({
                model_id: item.model_id,
                model_name: item.model_name,
                new_purchase_price: item.new_purchase_price,
                new_selling_price: finalSelling,
                selected_skus: chosenSkus,
                supplier_term: item.detected_term,
                selected_sizes: item.selected_sizes,
                save_override: false
            });
        });

        fetch(API_URL, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-API-KEY': API_KEY },
            body: JSON.stringify({
                action: 'apply_updates',
                items_to_apply: itemsToApply,
                metadata: {
                    brand_id: selectBrand.value,
                    category_id: selectCategory.value,
                    source_file: priceFileInput.files.length ? priceFileInput.files[0].name : 'ورودی دستی',
                    applied_by: '<?= htmlspecialchars($_SESSION['username'] ?? 'مدیر') ?>',
                    profit_percent_used: inputProfit.value
                }
            })
        })
        .then(r => r.json())
        .then(res => {
            if (res.success) {
                document.getElementById('reportBatchId').textContent = res.batch_id || '-';
                document.getElementById('reportUpdatedVariants').textContent = res.affected_products || 0;
                document.getElementById('reportUpdatedModels').textContent = res.affected_models || 0;
                document.getElementById('successSummaryMessage').textContent = res.message || 'عملیات با موفقیت انجام شد.';
                goToStage(4);
            } else {
                showAlert(res.error || 'خطا در اعمال تغییرات.', 'danger');
            }
        })
        .catch(err => showAlert('خطا در ثبت نهایی: ' + err.message))
        .finally(() => {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-check2-all me-1"></i>تأیید نهایی و اعمال قیمت‌ها در سیستم';
        });
    });

    function escapeHtml(text) {
        return String(text || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
});
</script>

<style>
.wizard-steps .step-item {
    cursor: default;
    transition: all 0.3s ease;
}
.upload-dropzone {
    border-style: dashed !important;
    cursor: pointer;
    transition: background-color 0.2s;
}
.upload-dropzone:hover {
    background-color: #eef2ff !important;
}

/* حل قطعی مشکل تداخل چک‌باکس با رقم ده‌گان سایزها در راست‌چین (RTL) */
.size-pill {
    cursor: pointer;
    transition: all 0.15s ease-in-out;
    background-color: #f8f9fa;
    border: 1px solid #dee2e6;
    padding: 3px 8px;
    font-size: 0.8rem;
    line-height: 1.2;
}
.size-pill:hover {
    background-color: #e9ecef;
    border-color: #0d6efd !important;
}
.size-pill.active {
    background-color: #e7f1ff !important;
    border-color: #0d6efd !important;
    color: #0d6efd !important;
}
.size-pill .form-check-input {
    float: none !important;
    margin: 0 !important;
    padding: 0 !important;
    width: 1.05rem !important;
    height: 1.05rem !important;
    vertical-align: middle;
}
.btn-xs {
    font-size: 0.72rem;
    padding: 2px 6px;
    line-height: 1.2;
}
.model-picker-item, .extracted-picker-item {
    cursor: pointer;
    transition: background-color 0.15s;
}
.model-picker-item:hover, .extracted-picker-item:hover {
    background-color: #f0f7ff !important;
}
</style>

<?php require_once 'includes/footer.php'; ?>
