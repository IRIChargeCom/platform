<?php
/**
 * Smart Price Updater - Stage 3: Matching & Resolution (7 Tabs)
 */
?>
<div class="wizard-card mb-4 wizard-stage d-none" id="stage-3">
    <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
        <div>
            <h5 class="card-title fw-bold text-dark mb-1">
                <i class="bi bi-puzzle-fill text-primary me-2"></i>گام سوم: تطبیق مدل‌ها، تفکیک سایز والدهای ترکیبی و حل تداخل
            </h5>
            <p class="text-muted small mb-0">قیمت‌های جدید محاسبه شده‌اند. وضعیت تطبیق و تیک سایزها را بررسی و تایید نمایید.</p>
        </div>
        <div class="d-flex gap-2 align-items-center">
            <span class="badge bg-primary-subtle text-primary border border-primary-subtle fs-6 px-3 py-2 rounded-pill fw-bold" id="badgeMatchedCount">0 مچ‌شده</span>
            <span class="badge bg-danger-subtle text-danger border border-danger-subtle fs-6 px-3 py-2 rounded-pill fw-bold d-none" id="badgeConflictCount">0 تداخل سایز</span>
            <span class="badge bg-warning-subtle text-dark border border-warning-subtle fs-6 px-3 py-2 rounded-pill fw-bold d-none" id="badgeMixedCount">0 والد ترکیبی</span>
        </div>
    </div>

    <!-- Summary Statistics Pills -->
    <div class="bg-light p-3 border-bottom">
        <div class="row g-2 text-center" id="matchingStatsRow">
            <div class="col-6 col-md-3">
                <div class="p-2 bg-white rounded border h-100 stat-clickable-card shadow-sm" id="cardMaxIncrease" style="cursor: pointer;" title="برای مشاهده ۱۰ مدل برتر افزایش قیمت کلیک کنید">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <small class="text-muted text-truncate">بیشترین افزایش</small>
                        <i class="bi bi-box-arrow-up-right text-primary small"></i>
                    </div>
                    <span class="fw-bold text-danger fs-6" id="statMaxIncrease">-</span>
                    <small class="text-primary d-block mt-1" style="font-size: 0.72rem;">مشاهده ۱۰ مدل برتر <i class="bi bi-chevron-left"></i></small>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="p-2 bg-white rounded border h-100 stat-clickable-card shadow-sm" id="cardMaxDecrease" style="cursor: pointer;" title="برای مشاهده ۱۰ مدل برتر کاهش قیمت کلیک کنید">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <small class="text-muted text-truncate">بیشترین کاهش</small>
                        <i class="bi bi-box-arrow-up-right text-primary small"></i>
                    </div>
                    <span class="fw-bold text-success fs-6" id="statMaxDecrease">-</span>
                    <small class="text-primary d-block mt-1" style="font-size: 0.72rem;">مشاهده ۱۰ مدل برتر <i class="bi bi-chevron-left"></i></small>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="p-2 bg-white rounded border h-100">
                    <small class="text-muted d-block text-truncate">بدون تغییر قیمت</small>
                    <span class="fw-bold text-secondary" id="statUnchanged">-</span>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="p-2 bg-white rounded border h-100">
                    <small class="text-muted d-block text-truncate">مدل‌های غایب</small>
                    <span class="fw-bold text-warning" id="statRemoved">-</span>
                </div>
            </div>
        </div>
    </div>

    <div class="card-body p-0">
        <!-- Filter Tabs in Stage 3 (معماری ۷ زبانه هوشمند با اسکرول افقی در موبایل) -->
        <ul class="nav nav-tabs px-3 pt-2 bg-light border-bottom mobile-chips-scroll" id="matchingTabs">
            <li class="nav-item">
                <button class="nav-link active fw-bold" data-filter="all">
                    <i class="bi bi-list-stars me-1 text-primary"></i>همه موارد (<span id="countTabAll">0</span>)
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link text-primary fw-bold" data-filter="matched">
                    <i class="bi bi-hourglass-split me-1"></i>تطبیق‌های جدید / نیازمند بررسی (<span id="countTabMatched">0</span>)
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link text-success fw-bold" data-filter="approved">
                    <i class="bi bi-patch-check-fill me-1"></i>تأیید شده‌های نهایی (<span id="countTabApproved">0</span>)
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
                <button class="nav-link text-primary fw-bold" data-filter="mixed" data-bs-toggle="tooltip" data-bs-placement="top" title="مدل‌هایی که شامل چند رده سنی/جنسیتی (مانند زنانه و مردانه) هستند و کارخانه برای هر رده قیمت جدا دارد">
                    <i class="bi bi-layers-half me-1"></i>والدهای ترکیبی (<span id="countTabMixed">0</span>)
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link text-danger fw-bold" data-filter="conflicts">
                    <i class="bi bi-exclamation-triangle me-1"></i>تداخل سایزها (<span id="countTabConflicts">0</span>)
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link text-secondary fw-bold" data-filter="duplicates">
                    <i class="bi bi-files me-1"></i>تکراری در فایل (<span id="countTabDuplicates">0</span>)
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

    <div class="snapp-action-footer">
        <span class="step-footer-badge">
            <i class="bi bi-layers-half me-1 text-primary"></i>مرحله ۳ از ۴
        </span>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-snapp-back" id="btnBackTo2">
                <i class="bi bi-arrow-right me-1"></i>بازگشت
            </button>
            <button type="button" class="btn btn-success px-4 py-2 fw-bold shadow-sm rounded-3" id="btnApplyAll">
                <i class="bi bi-check2-all me-1"></i>تأیید نهایی و اعمال تغییرات در سیستم
            </button>
        </div>
    </div>
</div>
