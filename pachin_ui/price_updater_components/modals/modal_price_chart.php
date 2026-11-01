<?php
/**
 * Smart Price Updater - Modal Price Trend Chart
 * نمایش نمودار تعاملی مسیر حرکتی قیمت مدل در فواصل زمانی مختلف بر اساس لاگ‌های پایگاه داده
 */
?>
<div class="modal fade" id="modalPriceChart" tabindex="-1" aria-labelledby="modalPriceChartLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content shadow-lg border-0">
            <div class="modal-header bg-dark text-white py-3">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi bi-graph-up-arrow fs-3 text-warning"></i>
                    <div>
                        <h5 class="modal-title fw-bold mb-0" id="modalPriceChartLabel">نمودار روند قیمت مدل</h5>
                        <small class="text-white-50" id="modalPriceChartSubTitle">تاریخچه تغییرات قیمت خرید و فروش در طول زمان</small>
                    </div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>
            <div class="modal-body p-4">
                <!-- وضعیت بارگذاری -->
                <div id="chartLoadingSpinner" class="text-center py-5 d-none">
                    <div class="spinner-border text-primary mb-3" style="width: 3rem; height: 3rem;" role="status"></div>
                    <div class="fw-bold text-secondary">در حال واکشی تاریخچه تغییرات قیمت از پایگاه داده...</div>
                </div>

                <div id="chartContainerArea">
                    <!-- خلاصه مشخصات مدل -->
                    <div class="row g-2 mb-3">
                        <div class="col-md-3">
                            <div class="p-2 bg-light border rounded text-center">
                                <small class="text-muted d-block">نام مدل</small>
                                <span class="fw-bold text-dark" id="chartModelName">-</span>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="p-2 bg-light border rounded text-center">
                                <small class="text-muted d-block">برند</small>
                                <span class="fw-bold text-primary" id="chartBrandName">-</span>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="p-2 bg-light border rounded text-center">
                                <small class="text-muted d-block">قیمت خرید فعلی</small>
                                <span class="fw-bold text-success" id="chartCurrentPurchase">-</span>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="p-2 bg-light border rounded text-center">
                                <small class="text-muted d-block">قیمت فروش فعلی</small>
                                <span class="fw-bold text-info" id="chartCurrentSelling">-</span>
                            </div>
                        </div>
                    </div>

                    <!-- بوم نمودار Chart.js -->
                    <div class="card p-3 border mb-3 shadow-sm" style="min-height: 340px;">
                        <canvas id="priceHistoryCanvas" style="max-height: 320px;"></canvas>
                    </div>

                    <!-- جدول جزئیات تاریخچه زمانی -->
                    <h6 class="fw-bold text-secondary mb-2 mt-4">
                        <i class="bi bi-clock-history me-1"></i>جدول تغییرات ثبت‌شده در فواصل زمانی
                    </h6>
                    <div class="table-responsive rounded border" style="max-height: 220px; overflow-y: auto;">
                        <table class="table table-sm table-hover align-middle mb-0 small text-center">
                            <thead class="table-light sticky-top">
                                <tr>
                                    <th>#</th>
                                    <th>تاریخ و زمان اعمال</th>
                                    <th>فایل مبدأ / روش</th>
                                    <th>قیمت خرید قدیم</th>
                                    <th>قیمت خرید جدید</th>
                                    <th>قیمت فروش قدیم</th>
                                    <th>قیمت فروش جدید</th>
                                    <th>درصد نوسان</th>
                                    <th>توسط کاربر</th>
                                </tr>
                            </thead>
                            <tbody id="tbodyPriceHistoryLog">
                                <!-- ردیف‌های تاریخچه پر می‌شوند -->
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light py-2">
                <button type="button" class="btn btn-secondary px-4" data-bs-dismiss="modal">بستن</button>
            </div>
        </div>
    </div>
</div>
