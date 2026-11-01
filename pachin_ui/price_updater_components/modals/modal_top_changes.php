<?php
/**
 * Smart Price Updater - Modal Top Price Changes
 * نمایش ۱۰ مدل برتر دارای بیشترین افزایش یا بیشترین کاهش قیمت همراه با امکان مشاهده نمودار قیمت
 */
?>
<div class="modal fade" id="modalTopPriceChanges" tabindex="-1" aria-labelledby="modalTopPriceChangesLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content shadow-lg border-0">
            <div class="modal-header py-3" id="modalTopChangesHeader">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi bi-bar-chart-line-fill fs-3" id="modalTopChangesIcon"></i>
                    <div>
                        <h5 class="modal-title fw-bold mb-0" id="modalTopPriceChangesLabel">۱۰ مدل برتر</h5>
                        <small class="text-muted" id="modalTopChangesSubTitle">تفکیک بر اساس درصد نوسان قیمت</small>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>
            <div class="modal-body p-3">
                <div class="alert alert-info py-2 px-3 small d-flex align-items-center gap-2 mb-3">
                    <i class="bi bi-info-circle-fill fs-5 text-primary"></i>
                    <span>برای مشاهده <strong>نمودار و تاریخچه قیمت‌های قبلی</strong> هر مدل، روی دکمه نمودار آن ردیف کلیک کنید.</span>
                </div>

                <div class="table-responsive rounded border">
                    <table class="table table-hover align-middle mb-0 small text-center">
                        <thead class="table-light">
                            <tr>
                                <th style="width: 50px;">رتبه</th>
                                <th class="text-start">نام مدل (والد)</th>
                                <th>خرید قدیم</th>
                                <th>خرید جدید</th>
                                <th>فروش قدیم</th>
                                <th>فروش جدید</th>
                                <th>درصد نوسان</th>
                                <th>عملیات</th>
                            </tr>
                        </thead>
                        <tbody id="tbodyTopChanges">
                            <!-- ردیف‌ها با جاوااسکریپت پر می‌شوند -->
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer bg-light py-2">
                <button type="button" class="btn btn-secondary btn-sm px-4" data-bs-dismiss="modal">بستن</button>
            </div>
        </div>
    </div>
</div>
