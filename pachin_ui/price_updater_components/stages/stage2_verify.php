<?php
/**
 * Smart Price Updater - Stage 2: Visual Verification
 */
?>
<div class="wizard-card mb-4 wizard-stage d-none" id="stage-2">
    <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
        <div>
            <h5 class="card-title fw-bold text-dark mb-1">
                <i class="bi bi-table text-primary me-2"></i>گام دوم: بررسی و راستی‌آزمایی اقلام استخراج‌شده
            </h5>
            <p class="text-muted small mb-0">ردیف‌های زیر توسط موتور استخراج شده‌اند. در صورت نیاز نام، سایز یا قیمت را قبل از تطبیق دستی ویرایش کنید.</p>
        </div>
        <div class="d-flex gap-2 align-items-center">
            <span class="badge bg-success-subtle text-success border border-success-subtle fs-6 px-3 py-2 rounded-pill fw-bold" id="extractedCountBadge">0 ردیف استخراج شد</span>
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
    <div class="snapp-action-footer">
        <span class="step-footer-badge">
            <i class="bi bi-table me-1 text-primary"></i>مرحله ۲ از ۴
        </span>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-snapp-back" id="btnBackTo1">
                <i class="bi bi-arrow-right me-1"></i>بازگشت
            </button>
            <button type="button" class="btn btn-snapp-next" id="btnGoTo3">
                <span>تایید و مرحله بعد (تطبیق با پاچین)</span>
                <i class="bi bi-arrow-left ms-2"></i>
            </button>
        </div>
    </div>
</div>
