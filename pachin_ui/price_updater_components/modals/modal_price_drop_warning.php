<?php
/**
 * Smart Price Updater - Modal Price Drop Warning (Safety Guard)
 * صفحه هشدار امنیتی و تاییدیه اجباری در صورت تشخیص کاهش غیرعادی قیمت خرید یا افت شدید فروش
 */
?>
<div class="modal fade" id="modalPriceDropAlert" tabindex="-1" aria-labelledby="modalPriceDropAlertLabel" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-danger shadow-lg">
            <div class="modal-header bg-danger text-white py-3">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi bi-shield-fill-exclamation fs-3 animate__animated animate__flash animate__infinite"></i>
                    <div>
                        <h5 class="modal-title fw-bold mb-0" id="modalPriceDropAlertLabel">هشدار امنیتی بسیار مهم: کاهش غیرعادی قیمت کالاها</h5>
                        <small class="text-white-50">تشخیص کاهش قیمت خرید یا افت بیش از ۲۰٪ قیمت فروش</small>
                    </div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>
            <div class="modal-body p-4">
                <div class="alert alert-danger d-flex align-items-start gap-3 mb-3 border-danger shadow-sm">
                    <i class="bi bi-exclamation-triangle-fill fs-2 text-danger flex-shrink-0"></i>
                    <div>
                        <strong class="d-block mb-1 fs-6">توجه اپراتور محترم سیستم:</strong>
                        <p class="mb-0 small text-dark leading-relaxed">
                            در شرایط اقتصادی و تورمی، <strong>قیمت خرید جدید کالاها هیچ‌گاه نباید از قیمت خرید قبلی کمتر باشد (حتی ۱ درصد)</strong> مگر آن‌که کارخانه حراج فصلی اعلام کرده باشد یا خطایی در تبدیل ریال به تومان رخ داده باشد. 
                            سیستم اقلام زیر را شناسایی کرده که دارای کاهش قیمت خرید یا افت شدید قیمت فروش هستند:
                        </p>
                    </div>
                </div>

                <!-- جدول اقلام دارای افت قیمت -->
                <div class="table-responsive rounded border mb-3" style="max-height: 280px; overflow-y: auto;">
                    <table class="table table-hover table-striped align-middle mb-0 small text-center">
                        <thead class="table-dark sticky-top">
                            <tr>
                                <th>#</th>
                                <th class="text-start">نام مدل (والد)</th>
                                <th>خرید قدیم</th>
                                <th>خرید جدید</th>
                                <th>فروش قدیم</th>
                                <th>فروش جدید</th>
                                <th>درصد تغییر</th>
                                <th>علت اخطار</th>
                            </tr>
                        </thead>
                        <tbody id="tbodyPriceDropWarning">
                            <!-- ردیف‌ها با جاوااسکریپت پر می‌شوند -->
                        </tbody>
                    </table>
                </div>

                <!-- چک‌باکس تاییدیه الزامی -->
                <div class="p-3 bg-danger-subtle border border-danger rounded mb-2">
                    <div class="form-check d-flex align-items-center gap-2">
                        <input class="form-check-input mt-0 border-danger" type="checkbox" id="chkConfirmSpecialPrice" style="width: 1.35em; height: 1.35em; cursor: pointer;">
                        <label class="form-check-label fw-bold text-danger user-select-none" for="chkConfirmSpecialPrice" style="cursor: pointer;">
                            این تغییرات را بررسی کردم و تأیید می‌کنم که این کاهش قیمت‌ها عمدی بوده و مربوط به «قیمت ویژه / حراج یا تخفیف قطعی کارخانه» است.
                        </label>
                    </div>
                    <small class="text-muted d-block mt-1 me-4">
                        (تا زمانی که تیک این گزینه زده نشود، امکان ثبت این قیمت‌ها در پایگاه داده وجود ندارد).
                    </small>
                </div>
            </div>
            <div class="modal-footer bg-light py-2 px-3 d-flex justify-content-between">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
                    <i class="bi bi-x-circle me-1"></i>انصراف و اصلاح قیمت‌ها در جدول
                </button>
                <button type="button" class="btn btn-danger fw-bold px-4" id="btnConfirmProceedWithPriceDrop" disabled>
                    <i class="bi bi-shield-check me-1"></i>تأیید نهایی و ثبت قیمت‌های ویژه
                </button>
            </div>
        </div>
    </div>
</div>
