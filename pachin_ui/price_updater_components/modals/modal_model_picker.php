<?php
/**
 * Smart Price Updater - Modal: Searchable Model Picker for Pachin Models
 */
?>
<div class="modal fade" id="modalModelPicker" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-fullscreen-sm-down">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-primary text-white py-3">
                <h5 class="modal-title fw-bold" id="modalModelPickerTitle">
                    <i class="bi bi-search me-2"></i>انتخاب مدل متناظر در پاچین
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-3">
                <!-- گام ۱: جستجو و انتخاب از لیست مدل‌ها -->
                <div id="modelPickerStepSearch">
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

                <!-- گام ۲: پیش‌نمایش قیمت‌ها و انتخاب سایزها قبل از تایید نهایی -->
                <div id="modelPickerStepPreview" class="d-none">
                    <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="btnBackToModelSearch">
                            <i class="bi bi-arrow-right me-1"></i>بازگشت به جستجوی مدل
                        </button>
                        <span class="badge bg-primary fs-6" id="previewModelBadge"></span>
                    </div>

                    <!-- وضعیت در حال بارگذاری -->
                    <div id="modelPreviewLoading" class="text-center py-4 d-none">
                        <div class="spinner-border text-primary" role="status"></div>
                        <div class="small text-muted mt-2">در حال استخراج سایزها و قیمت‌های مدل از دیتابیس...</div>
                    </div>

                    <!-- محتوای پیش‌نمایش -->
                    <div id="modelPreviewContent">
                        <!-- کارت مقایسه قیمت‌ها -->
                        <div class="card bg-light border-0 shadow-sm mb-3">
                            <div class="card-body p-3">
                                <div class="row g-3 text-center">
                                    <div class="col-6 col-md-3">
                                        <div class="small text-muted mb-1">خرید قبلی دیتابیس</div>
                                        <div class="fw-bold text-secondary fs-6" id="previewOldPurchase">۰ تومان</div>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <div class="small text-muted mb-1">خرید جدید کارخانه</div>
                                        <div class="input-group input-group-sm">
                                            <input type="number" class="form-control text-center fw-bold text-dark" id="previewInputPurchase">
                                            <span class="input-group-text">تومان</span>
                                        </div>
                                        <span id="previewNewPurchase" class="d-none"></span>
                                        <span class="badge" id="previewChangeBadge">۰%</span>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <div class="small text-muted mb-1">فروش قبلی دیتابیس</div>
                                        <div class="fw-bold text-secondary fs-6" id="previewOldSelling">۰ تومان</div>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <div class="small text-muted mb-1">فروش جدید پیشنهادی</div>
                                        <div class="input-group input-group-sm">
                                            <input type="number" class="form-control text-center fw-bold" id="previewInputSelling">
                                            <span class="input-group-text">تومان</span>
                                        </div>
                                        <small class="text-muted" id="previewProfitPercent">سود: ۸۰٪</small>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- کارت انتخاب سایزها -->
                        <div class="card border shadow-sm">
                            <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center">
                                <span class="fw-bold small text-dark">
                                    <i class="bi bi-check2-square text-primary me-1"></i>انتخاب سایزهای مشمول این مدل:
                                </span>
                                <div class="d-flex gap-1">
                                    <button type="button" class="btn btn-xs btn-outline-primary" id="btnPreviewSelectAllSizes">انتخاب همه</button>
                                    <button type="button" class="btn btn-xs btn-outline-secondary" id="btnPreviewDeselectAllSizes">هیچکدام</button>
                                </div>
                            </div>
                            <div class="card-body p-3">
                                <div class="d-flex flex-wrap gap-2" id="previewSizesPillsContainer">
                                    <!-- پیل‌های چک‌باکس سایزها -->
                                </div>
                                <div class="small text-muted mt-2">
                                    <i class="bi bi-info-circle me-1"></i>فقط سایزهایی که تیک دارند قیمت جدید روی آن‌ها اعمال خواهد شد.
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer py-2 bg-light justify-content-between">
                <span class="small text-muted" id="modelPickerResultsCount">0 مدل پیدا شد</span>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">انصراف</button>
                    <button type="button" class="btn btn-success btn-sm d-none" id="btnConfirmModelAndSizes">
                        <i class="bi bi-check2-circle me-1"></i>تأیید نهایی این مدل و سایزها
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>
