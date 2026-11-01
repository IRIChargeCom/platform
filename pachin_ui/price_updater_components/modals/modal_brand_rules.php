<?php
/**
 * Smart Price Updater - Modal Brand Pricing Rules
 * پنجره مدیریت تنظیمات و فرمول پیش‌فرض برندها (واحد پولی، درصد سود و رندسازی)
 */
?>
<div class="modal fade" id="modalBrandPricingRules" tabindex="-1" aria-labelledby="modalBrandPricingRulesLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content shadow-lg border-0">
            <div class="modal-header bg-dark text-white py-3">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi bi-sliders2-vertical fs-3 text-warning"></i>
                    <div>
                        <h5 class="modal-title fw-bold mb-0" id="modalBrandPricingRulesLabel">تنظیمات و قوانین پیش‌فرض قیمت‌گذاری برندها</h5>
                        <small class="text-white-50">تعیین دائمی واحد پولی (ریال یا تومان) و درصد سود پیش‌فرض به تفکیک برندها</small>
                    </div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>
            <div class="modal-body p-4">
                <div class="alert alert-info py-2 px-3 small d-flex align-items-center gap-2 mb-3">
                    <i class="bi bi-shield-check fs-5 text-primary"></i>
                    <span>
                        تنظیماتی که برای هر برند در این جدول ذخیره می‌کنید، در هنگام انتخاب برند در مرحله ۱ <strong>به طور خودکار بارگذاری شده</strong> و از بروز خطای کسر صفر یا تداخل واحد پولی جلوگیری می‌کند.
                    </span>
                </div>

                <!-- فرم ثبت قانون جدید برای یک برند -->
                <div class="card p-3 bg-light border mb-4 shadow-sm">
                    <h6 class="fw-bold text-dark mb-3">
                        <i class="bi bi-plus-circle me-1 text-primary"></i>افزودن یا ویرایش سریع قانون برای برند
                    </h6>
                    <form id="formSaveBrandRule" class="row g-2 align-items-end">
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">برند تأمین‌کننده <span class="text-danger">*</span></label>
                            <select class="form-select form-select-sm" id="ruleModalSelectBrand" required>
                                <option value="">-- انتخاب برند --</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">واحد پول لیست کارخانه <span class="text-danger">*</span></label>
                            <select class="form-select form-select-sm" id="ruleModalSelectUnit" required>
                                <option value="rial">ریال (تقسیم بر ۱۰ جهت ثبت به تومان)</option>
                                <option value="toman">تومان (ثبت مستقیم بدون تغییر)</option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold">درصد سود پیش‌فرض (%)</label>
                            <input type="number" step="0.5" class="form-control form-control-sm text-center font-monospace" id="ruleModalInputProfit" value="80" required>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold">قانون رندسازی فروش</label>
                            <select class="form-select form-select-sm" id="ruleModalSelectRounding">
                                <option value="ceil_1000">گرد به بالای ۱,۰۰۰ ت</option>
                                <option value="ceil_5000">گرد به بالای ۵,۰۰۰ ت</option>
                                <option value="ceil_10000">گرد به بالای ۱۰,۰۰۰ ت</option>
                                <option value="none">بدون رندسازی</option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <button type="submit" class="btn btn-sm btn-primary w-100 fw-bold py-1">
                                <i class="bi bi-check-circle me-1"></i>ذخیره قانون
                            </button>
                        </div>
                    </form>
                </div>

                <!-- جدول قوانین موجود -->
                <h6 class="fw-bold text-secondary mb-2">
                    <i class="bi bi-table me-1"></i>قوانین فعال در پایگاه داده
                </h6>
                <div class="table-responsive rounded border" style="max-height: 320px; overflow-y: auto;">
                    <table class="table table-hover table-striped align-middle mb-0 small text-center">
                        <thead class="table-dark sticky-top">
                            <tr>
                                <th>#</th>
                                <th class="text-start">نام برند / سطح قانون</th>
                                <th>دسته‌بندی</th>
                                <th>واحد قیمت کارخانه</th>
                                <th>درصد سود</th>
                                <th>فرمول محاسبه</th>
                                <th>رندسازی</th>
                                <th>توضیحات</th>
                                <th>عملیات</th>
                            </tr>
                        </thead>
                        <tbody id="tbodyBrandPricingRules">
                            <!-- ردیف‌ها با جاوااسکریپت پر می‌شوند -->
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer bg-light py-2">
                <button type="button" class="btn btn-secondary px-4" data-bs-dismiss="modal">بستن</button>
            </div>
        </div>
    </div>
</div>
