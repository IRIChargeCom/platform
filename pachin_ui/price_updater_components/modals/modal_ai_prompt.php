<?php
/**
 * Smart Price Updater - Modal: AI Prompt Generator
 */
?>
<div class="modal fade" id="modalAiPrompt" tabindex="-1" aria-labelledby="modalAiPromptLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-fullscreen-sm-down">
        <div class="modal-content shadow-lg border-0 rounded-4">
            <div class="modal-header bg-gradient bg-primary text-white border-0 py-3">
                <h6 class="modal-title fw-bold" id="modalAiPromptLabel">
                    <i class="bi bi-robot me-2"></i>دستیار پرامپت هوش مصنوعی (ChatGPT / Claude / Gemini)
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>
            <div class="modal-body p-4">
                <div class="alert alert-light border d-flex align-items-center gap-3 mb-3">
                    <i class="bi bi-lightning-charge-fill text-warning fs-3"></i>
                    <div class="small">
                        این پرامپت شامل قوانین سخت‌گیرانه برای <strong>فیلتر مدل‌های نامرتبط، اصلاح کلمات شکسته (الگا نت ⬅️ الگانت)، تفکیک پسوندهای زنانه/مردانه/بچگانه</strong> و همچنین 
                        <strong>تزریق لیست <span id="aiPromptModelsCount" class="fw-bold text-primary">0</span> مدل رسمی برند <span id="aiPromptBrandName" class="fw-bold text-dark"></span></strong> 
                        در پاچین است تا هوش مصنوعی خروجی تمیز و ۱۰۰٪ هماهنگ با سیستم تولید کند.
                    </div>
                </div>

                <!-- گزینه‌های شخصی‌سازی هوشمند پرامپت -->
                <div class="card bg-white border rounded-3 p-3 mb-3 shadow-sm">
                    <div class="fw-bold small text-dark mb-2">
                        <i class="bi bi-sliders me-1 text-primary"></i>تنظیمات هوشمندی پرامپت:
                    </div>
                    <div class="row g-2">
                        <div class="col-12 col-md-4">
                            <div class="form-check form-switch small">
                                <input class="form-check-input" type="checkbox" id="aiPromptOptFilterExisting" checked>
                                <label class="form-check-label user-select-none" for="aiPromptOptFilterExisting">
                                    <strong>فیلتر مدل‌های موجود</strong>
                                    <span class="d-block text-muted" style="font-size: 0.75rem;">حذف خودکار اقلام نامرتبط کارخانه</span>
                                </label>
                            </div>
                        </div>
                        <div class="col-12 col-md-4">
                            <div class="form-check form-switch small">
                                <input class="form-check-input" type="checkbox" id="aiPromptOptFixSpacing" checked>
                                <label class="form-check-label user-select-none" for="aiPromptOptFixSpacing">
                                    <strong>اصلاح فاصله‌ها و شکستگی</strong>
                                    <span class="d-block text-muted" style="font-size: 0.75rem;">مانند الگا نت ⬅️ الگانت</span>
                                </label>
                            </div>
                        </div>
                        <div class="col-12 col-md-4">
                            <div class="form-check form-switch small">
                                <input class="form-check-input" type="checkbox" id="aiPromptOptExtractPack" checked>
                                <label class="form-check-label user-select-none" for="aiPromptOptExtractPack">
                                    <strong>استخراج تعداد در کارتن</strong>
                                    <span class="d-block text-muted" style="font-size: 0.75rem;">مانند ۱۶ جفت در کارتن</span>
                                </label>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label class="form-label fw-bold small text-secondary mb-0">متن پرامپت مهندسی‌شده آماده ارسال:</label>
                        <button type="button" class="btn btn-sm btn-outline-success fw-bold" id="btnCopyAiPrompt">
                            <i class="bi bi-clipboard-check me-1"></i>کپی پرامپت
                        </button>
                    </div>
                    <textarea class="form-control font-monospace small bg-light" id="aiPromptTextarea" rows="12" readonly style="line-height: 1.6;"></textarea>
                </div>

                <div class="card bg-light border-0 rounded-3 p-3">
                    <h6 class="fw-bold small text-dark mb-2"><i class="bi bi-signpost-split me-1 text-primary"></i>مراحل استفاده:</h6>
                    <ol class="small text-muted mb-0 ps-3" style="line-height: 1.8;">
                        <li>با دکمه بالا پرامپت را <strong>کپی</strong> کنید.</li>
                        <li>وارد <strong>ChatGPT</strong>، <strong>Claude</strong> یا <strong>Gemini</strong> شوید و عکس یا فایل PDF لیست قیمت را ضمیمه کنید.</li>
                        <li>پرامپت کپی‌شده را پیست کرده و ارسال نمایید.</li>
                        <li>پاسخ خط‌به‌خط دریافت‌شده را کپی کرده و در تب <strong>«ورود دستی متن»</strong> پیست کنید.</li>
                    </ol>
                </div>
            </div>
            <div class="modal-footer bg-light border-0 py-2 d-flex justify-content-between">
                <button type="button" class="btn btn-secondary px-3" data-bs-dismiss="modal">بستن</button>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-success fw-bold px-4" id="btnCopyAndGoToManual">
                        <i class="bi bi-clipboard-check me-1"></i>کپی و رفتن به تب ورود دستی
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>
