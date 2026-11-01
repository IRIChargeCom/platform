<?php
/**
 * Smart Price Updater - Modal: Searchable Extracted Items Picker for Reverse Assignment
 */
?>
<div class="modal fade" id="modalExtractedPicker" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-fullscreen-sm-down">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-dark text-white py-3">
                <h5 class="modal-title fw-bold" id="modalExtractedPickerTitle">
                    <i class="bi bi-link-45deg me-2"></i>اتصال مدل غایب پاچین به قلمی از لیست کارخانه
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-3">
                <div class="mb-3">
                    <label class="form-label small fw-bold text-muted">جستجو در اقلام استخراج‌شده از لیست کارخانه:</label>
                    <div class="input-group">
                        <span class="input-group-text bg-white"><i class="bi bi-search text-secondary"></i></span>
                        <input type="text" class="form-control" id="searchExtractedPickerInput" placeholder="نام قلم، کد کارخانه یا کلمه کلیدی را تایپ کنید..." autocomplete="off">
                        <button class="btn btn-outline-secondary" type="button" id="btnClearSearchExtracted">پاک کردن</button>
                    </div>
                </div>
                <div id="extractedPickerContextInfo" class="alert alert-warning py-2 small mb-2"></div>
                <div class="list-group list-group-flush border rounded shadow-sm" id="extractedPickerList" style="max-height: 360px; overflow-y: auto;">
                    <!-- اقلام استخراج شده کارخانه به صورت پویا اضافه می‌شوند -->
                </div>
            </div>
            <div class="modal-footer py-2 bg-light justify-content-between">
                <span class="small text-muted" id="extractedPickerResultsCount">0 قلم پیدا شد</span>
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">انصراف</button>
            </div>
        </div>
    </div>
</div>
