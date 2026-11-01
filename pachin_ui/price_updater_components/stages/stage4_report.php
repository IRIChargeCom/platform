<?php
/**
 * Smart Price Updater - Stage 4: Report & Success
 */
?>
<div class="wizard-card mb-4 wizard-stage d-none" id="stage-4">
    <div class="card-body py-5 text-center">
        <div class="mb-4">
            <i class="bi bi-check-circle-fill text-success" style="font-size: 4.5rem;"></i>
        </div>
        <h3 class="fw-bold text-success mb-2">بروزرسانی گروهی قیمت‌ها با موفقیت انجام شد!</h3>
        <p class="text-muted fs-6" id="successSummaryMessage">تمام تغییرات در دیتابیس ثبت شده و به صف همگام‌سازی ووکامرس و انبار ارسال گردید.</p>

        <div class="row justify-content-center my-4">
            <div class="col-md-6">
                <div class="card bg-light border p-3">
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted">شناسه دسته (Batch ID):</span>
                        <span class="font-monospace fw-bold" id="reportBatchId">-</span>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted">تعداد متغیرهای آپدیت‌شده:</span>
                        <span class="fw-bold text-primary" id="reportUpdatedVariants">0</span>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted">تعداد مدل‌های اعمال‌شده:</span>
                        <span class="fw-bold text-dark" id="reportUpdatedModels">0</span>
                    </div>
                    <div class="d-flex justify-content-between mb-2" id="reportWooParentsRow">
                        <span class="text-muted">ارسال به صف ووکامرس (دسته‌ای):</span>
                        <span class="badge bg-primary" id="reportWooEnqueuedParents">0 مدل والد</span>
                    </div>
                    <div class="d-flex justify-content-between">
                        <span class="text-muted">وضعیت ارسال به صف‌ها:</span>
                        <span class="badge bg-success">در حال صف‌بندی (Sync Pending)</span>
                    </div>
                </div>
            </div>
        </div>

        <div class="d-flex justify-content-center gap-3">
            <button type="button" class="btn btn-primary" onclick="location.reload()">
                <i class="bi bi-arrow-repeat me-1"></i>بروزرسانی فایل جدید
            </button>
            <a href="price_history.php" class="btn btn-outline-secondary">
                <i class="bi bi-clock-history me-1"></i>مشاهده تاریخچه و لاگ این بچ
            </a>
        </div>
    </div>
</div>
