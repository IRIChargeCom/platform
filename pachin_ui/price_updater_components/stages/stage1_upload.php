<?php
/**
 * Smart Price Updater - Stage 1: Upload & Settings
 */
?>
<div class="wizard-card mb-4 wizard-stage" id="stage-1">
    <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
        <div>
            <h5 class="card-title fw-bold text-dark mb-1">
                <i class="bi bi-cloud-arrow-up-fill text-primary me-2"></i>گام اول: آپلود لیست قیمت کارخانه و تعیین فرمول سود
            </h5>
            <p class="text-muted small mb-0">فایل لیست قیمت PDF را بارگذاری نموده یا متن آن را مستقیماً کپی و الصاق نمایید.</p>
        </div>
        <span class="step-footer-badge">
            <i class="bi bi-diagram-3 me-1 text-primary"></i>مرحله ۱ از ۴
        </span>
    </div>
    <div class="card-body">
        <form id="uploadForm">
            <div class="row g-4">
                <!-- Left: File / Text input -->
                <div class="col-lg-7">
                    <!-- Input Type Tabs -->
                    <ul class="nav nav-pills mb-3 align-items-center" id="inputMethodTabs" role="tablist">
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
                        <li class="nav-item ms-auto" role="presentation">
                            <button class="btn btn-sm btn-outline-primary fw-bold" id="btnOpenAiPromptModal" type="button" title="تولید پرامپت مهندسی‌شده جهت استخراج توسط ChatGPT یا کلود">
                                <i class="bi bi-robot me-1"></i>🤖 دستیار پرامپت هوش مصنوعی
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
                            <div class="alert alert-info py-2 px-3 small d-flex flex-wrap justify-content-between align-items-center mb-2 gap-2">
                                <div>
                                    <i class="bi bi-robot me-1 text-primary"></i>
                                    <span>برای فایل‌های تصویری (مانند بانی پاژ) یا فونت‌های خاص:</span>
                                </div>
                                <button type="button" class="btn btn-sm btn-primary fw-bold" id="btnOpenAiPromptModal2">
                                    <i class="bi bi-lightning-charge me-1"></i>تولید پرامپت آماده هوش مصنوعی
                                </button>
                            </div>
                            <label class="form-label small text-muted">متن پیام یا لیست قیمت دریافتی از تامین‌کننده یا خروجی هوش مصنوعی (هر سطر یک مدل، قیمت و اختیاری کارتن):</label>
                            <textarea class="form-control font-monospace" id="rawTextInput" rows="8" placeholder="مثال همراه با تعداد در کارتن:&#10;کاسپین مردانه: 3120000 | کارتن: 16 جفت&#10;کاسپین زنانه: 2490000 | کارتن: 16 جفت&#10;لوسی میانه: 3632400 | کارتن: 12 جفت&#10;&#10;یا حالت ساده فقط قیمت:&#10;پرفکت مردانه: 416000&#10;ونس مردانه: 581000"></textarea>
                        </div>
                    </div>
                </div>

                <!-- Right: Brand & Pricing Strategy Options -->
                <div class="col-lg-5">
                    <div class="bg-light p-3 rounded border">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h6 class="fw-bold text-secondary mb-0">
                                <i class="bi bi-sliders me-1"></i>تنظیمات دسته‌بندی و فرمول
                            </h6>
                            <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2 fw-bold" id="btnOpenBrandRulesModal" title="مشاهده و ویرایش جدول قوانین برندها">
                                <i class="bi bi-gear-fill me-1"></i>تنظیمات برندها
                            </button>
                        </div>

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
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="form-label small fw-bold mb-0">درصد سود محاسبه قیمت فروش (%)</label>
                                <span class="badge bg-light text-muted border font-monospace small" id="profitRuleBadge">۸۰٪</span>
                            </div>
                            <div class="input-group">
                                <input type="number" step="0.5" class="form-control text-center fw-bold" id="inputProfitMargin" value="80">
                                <span class="input-group-text">%</span>
                            </div>
                            <div class="form-text small" id="ruleSourceNotice">پیش‌فرض: ۸۰٪</div>
                        </div>

                        <!-- Price Unit Override -->
                        <div class="mb-2">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="form-label small fw-bold mb-0">واحد قیمت در لیست کارخانه</label>
                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle font-monospace small" id="brandUnitSourceBadge">ریال</span>
                            </div>
                            <div class="d-flex gap-3 mt-2">
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="priceUnit" id="unitRial" value="rial" checked>
                                    <label class="form-check-label small user-select-none" for="unitRial">ریال (تقسیم بر ۱۰)</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="priceUnit" id="unitToman" value="toman">
                                    <label class="form-check-label small user-select-none" for="unitToman">تومان (مستقیم)</label>
                                </div>
                            </div>
                            <!-- چک‌باکس ذخیره تنظیم به عنوان پیش‌فرض این برند -->
                            <div class="form-check mt-2 pt-2 border-top">
                                <input class="form-check-input mt-0" type="checkbox" id="chkSaveBrandDefaultRule" checked>
                                <label class="form-check-label small text-muted user-select-none" for="chkSaveBrandDefaultRule" style="font-size: 0.78rem;">
                                    <i class="bi bi-bookmark-check me-1 text-success"></i>حفظ این واحد و درصد سود به عنوان تنظیم پیش‌فرض این برند برای دفعات بعدی
                                </label>
                            </div>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-snapp-next w-100 mt-3 py-2 fw-bold" id="btnStartParsing">
                        <span>تایید و مرحله بعد (استخراج جدول کالاها)</span>
                        <i class="bi bi-arrow-left ms-2"></i>
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>
