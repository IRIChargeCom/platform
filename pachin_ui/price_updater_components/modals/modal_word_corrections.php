<?php
/**
 * Smart Price Updater - Modal: Dynamic Word Corrections Dictionary
 * مدیریت واژه‌نامه و تصحیح کلمات غلط و شکسته در PDF کارخانه‌ها
 */
?>
<div class="modal fade" id="modalWordCorrections" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-fullscreen-sm-down">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-dark text-white py-3">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi bi-spellcheck fs-4 text-info"></i>
                    <div>
                        <h5 class="modal-title fw-bold mb-0">مدیریت واژه‌نامه و تصحیح کلمات PDF</h5>
                        <small class="text-light opacity-75">تعریف کلمات شکسته‌شده یا غلط املایی فونت‌های فارسی بدون نیاز به تغییر کد</small>
                    </div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div id="wordCorrAlert"></div>

                <!-- Form to Add New Correction Rule -->
                <div class="card bg-light border-0 mb-4">
                    <div class="card-body p-3">
                        <h6 class="fw-bold text-primary mb-3">
                            <i class="bi bi-plus-circle-fill me-1"></i>افزودن قاعده تصحیح جدید
                        </h6>
                        <form id="formAddWordCorrection">
                            <div class="row g-3 align-items-end">
                                <div class="col-md-3">
                                    <label class="form-label small fw-bold">کلمه اشتباه در PDF <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control form-control-sm" id="inputWrongWord" placeholder="مثال: میالن یا دخ ترانه" required dir="auto">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small fw-bold">کلمه صحیح و استاندارد <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control form-control-sm" id="inputCorrectWord" placeholder="مثال: میلان یا دخترانه" required dir="auto">
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label small fw-bold">محدود به برند</label>
                                    <select class="form-select form-select-sm" id="selectCorrBrand">
                                        <option value="">عمومی (همه برندها)</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label small fw-bold">توضیح اختیاری</label>
                                    <input type="text" class="form-control form-control-sm" id="inputCorrDesc" placeholder="مثال: اصلاح کرنینگ فونت پاپا">
                                </div>
                                <div class="col-md-2 d-flex gap-2">
                                    <div class="form-check me-1 align-self-center d-flex align-items-center">
                                        <input class="form-check-input me-1" type="checkbox" id="checkCorrRegex">
                                        <label class="form-check-label small fw-bold me-1 user-select-none" for="checkCorrRegex">Regex</label>
                                        <a href="javascript:void(0)" class="text-primary text-decoration-none" id="btnRegexHelp" tabindex="0" role="button" data-bs-toggle="popover" data-bs-trigger="hover focus" data-bs-placement="top" data-bs-html="true" title="<i class='bi bi-info-circle me-1 text-primary'></i>راهنمای گزینه Regex" data-bs-content="<div class='small text-end' dir='rtl'><p class='mb-2'><b>تیک خاموش (حالت عادی - پیش‌فرض):</b><br>سیستم دقیقاً عین کلمه را جایگزین می‌کند (مثلاً: <code>میالن</code> به <code>میلان</code>).<br><span class='text-success fw-bold'>💡 برای ۹۵٪ کارهای روزمره نیازی به زدن این تیک ندارید.</span></p><hr class='my-1'><p class='mb-0'><b>تیک روشن (عبارت منظم / فرمول):</b><br>برای الگوهای متغیر فونت با فاصله‌های نامنظم (مثلاً: <code>دخ\s+ترانه</code> برای تبدیل تمام حالات <code>دخ ترانه</code> و <code>دخ  ترانه</code> به <code>دخترانه</code>).</p></div>">
                                            <i class="bi bi-question-circle-fill text-info" style="font-size: 0.95rem;"></i>
                                        </a>
                                    </div>
                                    <button type="submit" class="btn btn-sm btn-primary fw-bold w-100" id="btnSaveWordCorrection">
                                        <i class="bi bi-check-lg me-1"></i>ثبت قاعده
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Search and Stats -->
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <div class="input-group input-group-sm" style="max-width: 320px;">
                        <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
                        <input type="text" class="form-control" id="searchWordCorr" placeholder="جستجو در قوانین واژه‌نامه...">
                    </div>
                    <div>
                        <span class="badge bg-secondary" id="countWordCorrections">0 قاعده فعال</span>
                    </div>
                </div>

                <!-- Rules Table -->
                <div class="table-responsive rounded border" style="max-height: 400px; overflow-y: auto;">
                    <table class="table table-hover align-middle mb-0 text-center" id="tableWordCorrections">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th width="60">#</th>
                                <th>کلمه اشتباه در PDF</th>
                                <th width="50"><i class="bi bi-arrow-left"></i></th>
                                <th>کلمه صحیح جایگزین</th>
                                <th>برند</th>
                                <th>نوع</th>
                                <th>توضیحات</th>
                                <th width="90">عملیات</th>
                            </tr>
                        </thead>
                        <tbody id="tbodyWordCorrections">
                            <tr>
                                <td colspan="8" class="text-muted py-4">در حال دریافت واژه‌نامه...</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer py-2 bg-light justify-content-end">
                <button type="button" class="btn btn-secondary btn-sm px-4" data-bs-dismiss="modal">بستن</button>
            </div>
        </div>
    </div>
</div>
