<?php
/**
 * stock_take_wizard_v2.php - Mobile-first Stock Take Wizard V2 (انبارگردانی لمسی)
 */
$page_title = "انبارگردانی هوشمند (نسخه ۲)";
require_once 'includes/header.php';
require_once 'api_client.php';

// Fetch initial data
$categories_result = api_get('/categories.php', ['tree' => 1]);
$categories_tree = is_array($categories_result) && isset($categories_result['data'])
    ? $categories_result['data']
    : (is_array($categories_result) ? $categories_result : []);

$warehouses_result = api_get('/warehouses.php');
$warehouses = is_array($warehouses_result) && isset($warehouses_result['data']) ? $warehouses_result['data'] : (is_array($warehouses_result) ? $warehouses_result : []);

$colors_result = api_get('/colors.php', ['limit' => 500]);
$colors = is_array($colors_result) && isset($colors_result['data']) ? $colors_result['data'] : (is_array($colors_result) ? $colors_result : []);
?>

<style>
/* Hide mobile bottom nav in this wizard to maximize space */
.mobile-bottom-nav { display: none !important; }

/* V2 Mobile-First Styles & Effects */
body { background-color: #f4f6f9; padding-bottom: 100px; font-family: 'Vazirmatn', sans-serif;}

/* Fullscreen Counting Mode (Maximizing Space) */
body.counting-mode #progressContainer {
    display: none !important;
}
@media (max-width: 991.98px) {
    body.counting-mode .navbar,
    body.counting-mode .mobile-header,
    body.counting-mode .mobile-bottom-nav {
        display: none !important;
    }
    body.counting-mode .content-container {
        padding-top: 15px !important;
    }
}

/* Wizard Navigation */
.wizard-step { display: none; }
.wizard-step.active { display: block; animation: fadeInUp 0.4s ease-out; }
@keyframes fadeInUp { from { opacity: 0; transform: translateY(20px); } to { opacity: 1; transform: translateY(0); } }

/* Shared Buttons */
.touch-btn { height: 60px; font-size: 1.15rem; border-radius: 16px; transition: transform 0.1s ease, box-shadow 0.1s; display: flex; align-items: center; justify-content: center; font-weight: bold;}
.touch-btn:active { transform: scale(0.97); box-shadow: inset 0 3px 5px rgba(0,0,0,0.125); }

/* V2 Layout Specific: Color Swatches Row */
.color-scroll-container {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    padding: 10px 5px 15px 5px; 
    gap: 8px;
}

.color-tab {
    flex: 0 0 auto;
    width: auto;
    height: 38px;
    border-radius: 20px;
    background-color: #fff;
    border: 2px solid transparent;
    box-shadow: 0 2px 5px rgba(0,0,0,0.06);
    display: flex;
    flex-direction: row-reverse; /* Put color on right, text on left */
    align-items: center;
    justify-content: center;
    padding: 4px 12px 4px 6px; /* text 12px, color 6px padding */
    cursor: pointer;
    transition: all 0.2s cubic-bezier(0.175, 0.885, 0.32, 1.275);
    position: relative;
    gap: 10px;
}
.color-tab:active { transform: scale(0.95); }
.color-tab.active {
    border-color: #0d6efd;
    background-color: #f8fbff;
    transform: translateY(-2px);
    box-shadow: 0 4px 10px rgba(13, 110, 253, 0.15);
}
.color-swatch-circle {
    width: 22px;
    height: 22px;
    border-radius: 50%;
    box-shadow: inset 0 1px 3px rgba(0,0,0,0.12);
    border: 1px solid #dee2e6;
    flex-shrink: 0;
}
.color-tab-content {
    display: flex;
    flex-direction: column;
    justify-content: center;
    align-items: center;
}
.color-tab-name { 
    font-size: 0.9rem; 
    font-weight: 700; 
    color: #343a40; 
    white-space: nowrap;
    line-height: 1;
}
.color-tab-code { display: none; }
.color-tab.active .color-tab-name { color: #0d6efd; }

/* V2 Layout Specific: Size Buttons Grid */
.size-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(100px, 1fr));
    gap: 15px;
    padding: 10px 0;
}
.size-btn-container { position: relative; }
.size-btn {
    width: 100%;
    aspect-ratio: 1; /* Makes it a square */
    border-radius: 24px;
    border: none;
    background: linear-gradient(145deg, #ffffff, #f0f0f0);
    box-shadow: 5px 5px 10px #e6e6e6, -5px -5px 10px #ffffff;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    font-size: 1.8rem;
    font-weight: 900;
    color: #212529;
    cursor: pointer;
    transition: all 0.15s ease;
    user-select: none; /* Prevent text selection on rapid tap */
    -webkit-tap-highlight-color: transparent;
}
.size-btn:active, .size-btn.tapped {
    background: #e9ecef;
    box-shadow: inset 5px 5px 10px #d1d1d1, inset -5px -5px 10px #ffffff;
    transform: scale(0.95);
    color: #0d6efd;
}
.size-btn.has-count {
    background: linear-gradient(145deg, #e3f2fd, #bbdefb);
    color: #084298;
    box-shadow: 4px 4px 8px #b6d4f0, -4px -4px 8px #ffffff;
}
.size-btn.status-match {
    background: linear-gradient(145deg, #d1e7dd, #a3cfbb) !important;
    color: #0f5132 !important;
    box-shadow: 4px 4px 8px #92baa8, -4px -4px 8px #ffffff !important;
}
.size-btn.status-under {
    background: linear-gradient(145deg, #fff3cd, #ffecb5) !important;
    color: #997404 !important;
    box-shadow: 4px 4px 8px #e6d4a3, -4px -4px 8px #ffffff !important;
}
.size-btn.status-over {
    background: linear-gradient(145deg, #f8d7da, #f1aeb5) !important;
    color: #842029 !important;
    box-shadow: 4px 4px 8px #d99da3, -4px -4px 8px #ffffff !important;
}
.size-badge {
    position: absolute;
    top: -5px;
    right: -5px;
    background-color: #ff4757;
    color: white;
    font-size: 0.9rem;
    font-weight: bold;
    min-width: 28px;
    height: 28px;
    border-radius: 14px;
    display: flex;
    align-items: center;
    justify-content: center;
    box-shadow: 0 4px 8px rgba(255, 71, 87, 0.4);
    animation: popIn 0.3s cubic-bezier(0.175, 0.885, 0.32, 1.275);
    z-index: 2;
}
@keyframes popIn { 0% { transform: scale(0); } 80% { transform: scale(1.2); } 100% { transform: scale(1); } }

.edit-qty-icon {
    position: absolute;
    bottom: 5px;
    right: 5px;
    background: rgba(255,255,255,0.8);
    border-radius: 50%;
    width: 24px;
    height: 24px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 0.75rem;
    color: #6c757d;
    box-shadow: 0 1px 3px rgba(0,0,0,0.1);
    z-index: 2;
    cursor: pointer;
}

/* System Qty Indicator */
.sys-qty-indicator {
    position: absolute;
    top: 5px;
    left: 5px;
    font-size: 0.7rem;
    color: #adb5bd;
    background: rgba(255,255,255,0.9);
    padding: 2px 6px;
    border-radius: 8px;
    font-weight: bold;
}

/* Card overrides */
.card { border-radius: 1.5rem; border: none; box-shadow: 0 10px 30px rgba(0,0,0,0.03); }

/* Sticky bottom bar for mobile/desktop */
.sticky-bottom-bar { 
    position: fixed; bottom: 0; left: 0; right: 0; 
    max-width: 800px; margin: 0 auto;
    background: rgba(255, 255, 255, 0.95); backdrop-filter: blur(10px);
    border-top: 1px solid rgba(0,0,0,0.1);
    box-shadow: 0 -5px 20px rgba(0,0,0,0.05) !important;
    padding: 15px; z-index: 1000; display: flex; justify-content: space-between; align-items: center;
    border-radius: 24px 24px 0 0;
    padding-bottom: calc(15px + env(safe-area-inset-bottom));
}

/* Autocomplete Custom List */
.autocomplete-results {
    position: absolute; z-index: 1050; width: 100%; max-height: 250px; overflow-y: auto;
    background: white; border: 1px solid #ced4da; border-radius: 0 0 12px 12px;
    box-shadow: 0 10px 20px rgba(0,0,0,0.1); display: none; margin-top: -5px; padding: 0; list-style: none;
}
.autocomplete-results li { padding: 15px; border-bottom: 1px solid #f1f1f1; cursor: pointer; transition: background 0.2s;}
.autocomplete-results li:hover { background-color: #f8f9fa; }

/* Keyboard NumPad Modal overrides */
#numpadModal .modal-content { border-radius: 24px; border: none; box-shadow: 0 20px 40px rgba(0,0,0,0.2); }
#numpadModal .modal-body { padding: 2rem; }
.numpad-input { font-size: 3rem; text-align: center; border: none; border-bottom: 3px solid #0d6efd; border-radius: 0; background: transparent; font-weight: 900; color: #0d6efd; width: 100%; padding: 0;}
.numpad-input:focus { outline: none; box-shadow: none; border-color: #0b5ed7;}

/* Long Press Hint */
.long-press-hint {
    font-size: 0.65rem;
    color: #888;
    position: absolute;
    bottom: 5px;
    left: 5px;
    pointer-events: none;
    user-select: none;
}
.size-btn.has-count + .long-press-hint { display: block; }
.size-btn:not(.has-count) + .long-press-hint { display: none; }

/* Print */
@media print {
    .sticky-bottom-bar, .navbar, .sidebar, .btn, .d-print-none { display: none !important; }
    body { padding-bottom: 0; background: white; }
    .wizard-step { display: none !important; }
    #step5 { display: block !important; }
    .card { border: none !important; box-shadow: none !important; }
}
</style>

<div class="container pb-5">
    <!-- Progress Indicator -->
    <div class="row mb-4 d-print-none" id="progressContainer">
        <div class="col-12 px-4">
            <div class="progress shadow-sm" style="height: 12px; border-radius: 10px; background-color: #e9ecef;">
                <div id="progress-bar" class="progress-bar progress-bar-striped progress-bar-animated bg-primary" role="progressbar" style="width: 16%"></div>
            </div>
            <div class="d-flex justify-content-between mt-2 small text-muted fw-bold" style="font-size: 0.75rem;">
                <span id="step1-label" class="text-primary">تنظیمات</span>
                <span id="step2-label">انتخاب</span>
                <span id="step3-label">شمارش (V2)</span>
                <span id="step5-label">گزارش</span>
            </div>
        </div>
    </div>

    <div id="alert-container"></div>

    <!-- STEP 1: Global Setup -->
    <div id="step1" class="wizard-step active">
        <div class="card">
            <div class="card-body p-4 p-md-5">
                <div class="text-center mb-5">
                    <div class="d-inline-flex align-items-center justify-content-center bg-primary bg-opacity-10 text-primary rounded-circle mb-3" style="width: 80px; height: 80px;">
                        <i class="bi bi-box-seam fs-1"></i>
                    </div>
                    <h3 class="fw-bold">تنظیمات انبارگردانی <span class="badge bg-danger rounded-pill fs-6 ms-2">V2 لمسی</span></h3>
                    <p class="text-muted">این تنظیمات برای کل فرآیند ثابت خواهد بود.</p>
                </div>

                <div class="mb-4">
                    <label class="form-label text-secondary fw-bold ms-1">انبار مورد نظر</label>
                    <select class="form-select form-select-lg bg-light border-0 shadow-sm" id="warehouseSelect" style="border-radius: 16px;">
                        <?php foreach($warehouses as $wh): ?>
                            <option value="<?= $wh['id'] ?>" <?= ($wh['id'] == 2) ? 'selected' : '' ?>><?= htmlspecialchars($wh['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="mb-4">
                    <label class="form-label text-secondary fw-bold ms-1">دسته‌بندی اصلی</label>
                    <select class="form-select form-select-lg bg-light border-0 shadow-sm" id="parentCategorySelect" style="border-radius: 16px;">
                        <option value="">-- همه دسته‌ها --</option>
                        <?php foreach($categories_tree as $cat): ?>
                            <option value="<?= (int)$cat['id'] ?>"><?= htmlspecialchars($cat['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="mb-5 d-none" id="subcategoryWrapper">
                    <label class="form-label text-secondary fw-bold ms-1">زیردسته (اختیاری)</label>
                    <select class="form-select form-select-lg bg-light border-0 shadow-sm" id="subcategorySelect" style="border-radius: 16px;" disabled>
                        <option value="">-- همه زیردسته‌ها --</option>
                    </select>
                </div>

                <button class="btn btn-primary w-100 touch-btn shadow-lg" onclick="goToStep(2)">
                    مرحله بعد: جستجو <i class="bi bi-arrow-left ms-2 fs-4"></i>
                </button>
            </div>
        </div>
    </div>

    <!-- STEP 2: Find Product -->
    <div id="step2" class="wizard-step">
        <div class="card">
            <div class="card-body p-4 p-md-5">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <button class="btn btn-light rounded-circle shadow-sm" style="width: 45px; height: 45px;" onclick="goToStep(1)" id="btnBackToStep1">
                        <i class="bi bi-gear fs-5 text-secondary"></i>
                    </button>
                    <h4 class="mb-0 fw-bold text-center" style="Flex:1;">جستجوی مدل</h4>
                    <div style="width:45px;"></div>
                </div>
                
                <div class="alert alert-info border-0 rounded-4 p-3 mb-4 d-flex align-items-center bg-info bg-opacity-10">
                    <i class="bi bi-info-circle-fill me-3 fs-3 text-info"></i>
                    <div>
                        <div class="small text-secondary mb-1">تنظیمات جاری:</div>
                        <strong><span id="lblCurrentWarehouse" class="text-dark">-</span></strong> | 
                        <strong><span id="lblCurrentCategory" class="text-dark">همه دسته‌ها</span></strong>
                    </div>
                </div>

                <div class="mb-4 position-relative">
                    <label class="form-label text-secondary fw-bold ms-1">نام یا کد مدل را جستجو کنید</label>
                    <div class="input-group input-group-lg shadow-sm" style="border-radius: 16px; overflow: hidden;">
                        <span class="input-group-text bg-white border-0 ps-4"><i class="bi bi-search text-muted"></i></span>
                        <input type="text" class="form-control border-0 ps-2" id="modelSearchInput" placeholder="مثلاً: استانبول..." autocomplete="off">
                    </div>
                    <input type="hidden" id="selectedModelId">
                    <input type="hidden" id="selectedBrandId">
                    <ul id="modelAutocompleteList" class="autocomplete-results"></ul>
                </div>

                <div class="mb-5">
                    <label class="form-label text-secondary fw-bold ms-1">رده سنی (اختیاری جهت محدودسازی)</label>
                    <select class="form-select form-select-lg bg-light border-0 shadow-sm" id="ageGroupSelect" style="border-radius: 16px;">
                        <option value="">-- همه رده‌ها --</option>
                        <option value="بزرگسال">بزرگسال (40-45 / 36-41)</option>
                        <option value="نوجوان">نوجوان (31-36)</option>
                        <option value="بچه‌گانه">بچه‌گانه (26-31)</option>
                        <option value="نوپا">نوپا (17-26)</option>
                    </select>
                </div>

                <button class="btn btn-primary w-100 touch-btn shadow-lg" id="btnGoToStep3" disabled>
                    شروع شمارش سریع <i class="bi bi-list-ol ms-2 fs-4"></i>
                </button>
            </div>
        </div>
    </div>

    <!-- STEP 3: V2 Tap-to-Count Interface -->
    <div id="step3" class="wizard-step">
        <div class="d-flex justify-content-between align-items-center mb-1 px-2">
            <button class="btn btn-white rounded-circle shadow-sm" style="width: 45px; height: 45px;" onclick="goToStep(2)">
                <i class="bi bi-arrow-right fs-4"></i>
            </button>
            <h5 class="mb-0 fw-bold text-center text-truncate px-2" id="step3-title" style="flex:1;">...</h5>
            <div class="text-center">
                 <span class="badge bg-primary rounded-pill d-block fs-6" id="totalModelCountBadge">0</span>
                 <span class="small text-muted" style="font-size:0.65rem;">شمرده شده</span>
            </div>
        </div>

        <div id="v2CountingWorkspace" class="mt-4">
            <!-- Loading -->
            <div class="text-center py-5 text-muted w-100" id="step3-loading">
                <div class="spinner-grow text-primary mb-3" role="status" style="width: 3rem; height: 3rem;"></div>
                <h5 class="fw-bold">در حال پردازش مدل...</h5>
                <p class="small text-secondary">گروه‌بندی رنگ و سایز</p>
            </div>
            
            <!-- V2 Structure -->
            <div id="v2Interface" style="display: none;">
                <!-- Color Tabs -->
                <div class="mb-2 px-2">
                    <h6 class="text-muted fw-bold mb-2 small"><i class="bi bi-palette me-1"></i> ۱. رنگ را انتخاب کنید:</h6>
                    <div id="colorTabsContainer" class="color-scroll-container pb-2">
                        <!-- Colors injected here -->
                    </div>
                </div>

                <hr class="text-muted my-2 opacity-25">

                <!-- Size Buttons -->
                <div class="px-2 mb-5 pb-5">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <h6 class="text-muted fw-bold mb-0 small"><i class="bi bi-grid-3x3-gap me-1"></i> ۲. برای شمارش روی سایز ضربه بزنید:</h6>
                        <button class="btn btn-sm btn-success shadow-sm" id="btnAddFullSet" onclick="addFullSet()" style="font-size: 0.8rem; padding: 4px 12px;">
                            <i class="bi bi-plus-circle me-1"></i> افزودن ۱ ست کامل
                        </button>
                    </div>
                    <div id="sizeGridContainer" class="size-grid">
                        <!-- Sizes injected here -->
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- STEP 4: Next Action -->
    <div id="step4" class="wizard-step">
        <div class="card">
            <div class="card-body p-4 p-md-5 text-center">
                <div class="mb-4">
                    <div class="bg-success bg-opacity-10 d-inline-flex justify-content-center align-items-center rounded-circle" style="width: 100px; height: 100px;">
                        <i class="bi bi-check2-all text-success" style="font-size: 3.5rem;"></i>
                    </div>
                </div>
                <h3 class="mb-3 fw-bold">مدل با موفقیت ذخیره شد</h3>
                <p class="text-muted mb-5 fs-5">جمع کل تنوع‌های شمرده شده: <span id="lblMasterCountStep4" class="fw-bold fs-3 text-primary mx-2">0</span> قلم</p>

                <div class="d-grid gap-3">
                    <button class="btn btn-outline-primary touch-btn shadow-sm bg-white" onclick="goToStep(2)">
                        <i class="bi bi-plus-lg ms-2 fs-5"></i> ادامه شمارش (مدل دیگر)
                    </button>
                    <button class="btn btn-success touch-btn shadow-lg" onclick="prepareReview()">
                         مشاهده گزارش نهایی <i class="bi bi-arrow-left me-2 fs-5"></i>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- STEP 5: Review & Submit -->
    <div id="step5" class="wizard-step">
        <div class="d-flex justify-content-between align-items-center mb-4 d-print-none px-2">
            <button class="btn btn-white rounded-circle shadow-sm" style="width: 45px; height: 45px;" onclick="goToStep(4)">
                <i class="bi bi-arrow-right fs-4"></i>
            </button>
            <h4 class="mb-0 fw-bold">تایید و ارسال</h4>
            <button class="btn btn-light rounded-circle shadow-sm" style="width: 45px; height: 45px;" onclick="window.print()">
                <i class="bi bi-printer fs-4 text-secondary"></i>
            </button>
        </div>

        <div class="card mb-4 d-print-none">
            <div class="card-body p-4 bg-warning bg-opacity-10 rounded-4 border-start border-warning border-4">
                <h6 class="text-dark fw-bold mb-2"><i class="bi bi-server text-warning me-2"></i> اتصال به نرم‌افزار حسابداری</h6>
                <p class="text-muted small mb-3">آیا می‌خواهید مغایرت‌های یافت شده (پیش‌فاکتور/سفارش خرید) در صورت‌حساب‌های حسابداری نیز اعمال شوند؟</p>
                
                <div class="form-check form-switch form-switch-lg mb-0 d-flex align-items-center">
                    <input class="form-check-input mt-0 me-3 shadow-sm" type="checkbox" id="syncAccountingCheck" style="transform: scale(1.3); cursor: pointer;" checked>
                    <label class="form-check-label fw-bold text-dark mb-0" for="syncAccountingCheck">ثبت اسناد در حسابداری</label>
                </div>
            </div>
        </div>

        <div class="card mb-5">
            <div class="card-header bg-white border-bottom py-3">
                <h6 class="mb-0 fw-bold text-center">جزئیات مغایرت‌های یافت شده</h6>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0" id="reviewTable">
                        <thead class="table-light">
                            <tr>
                                <th class="py-3 px-3">کالا</th>
                                <th class="text-center py-3">سیستم</th>
                                <th class="text-center py-3">فیزیکی</th>
                                <th class="text-center py-3">اختلاف</th>
                            </tr>
                        </thead>
                        <tbody>
                            <!-- Filled by JS -->
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- STEP 6: Success -->
    <div id="step6" class="wizard-step">
        <div class="card">
            <div class="card-body p-4 p-md-5 text-center">
                <div class="mb-4">
                    <i class="bi bi-check-circle-fill text-success" style="font-size: 5rem; filter: drop-shadow(0 10px 10px rgba(25,135,84,0.3));"></i>
                </div>
                <h2 class="fw-bold mb-3">پایان عملیات</h2>
                <p class="text-muted fs-5 mb-4">انبارگردانی شما با موفقیت در سیستم مرکزی ثبت شد.</p>
                
                <div class="alert alert-light border shadow-sm rounded-4 text-start mb-5" id="finalResultOutput">
                    <!-- Results from server appended here -->
                </div>
                
                <div class="d-flex flex-column gap-3">
                    <button class="btn btn-outline-secondary touch-btn shadow-sm" onclick="window.print()">
                        <i class="bi bi-printer me-2 fs-5"></i> چاپ این فرم
                    </button>
                    <a href="warehouse_panel.php" class="btn btn-primary touch-btn shadow-lg">
                        بازگشت به کنترل پنل <i class="bi bi-house-door ms-2 fs-5"></i>
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Numpad Modal for Manual Edit -->
<div class="modal fade" id="numpadModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-sm">
    <div class="modal-content">
      <div class="modal-body text-center">
        <h6 class="text-muted fw-bold mb-4" id="numpadTitle">ویرایش سریع تعداد</h6>
        <input type="number" inputmode="numeric" class="numpad-input mb-4" id="numpadValue" onClick="this.select();">
        <div class="d-flex gap-2">
            <button class="btn btn-light w-50 py-3 rounded-4 fw-bold" data-bs-dismiss="modal">انصراف</button>
            <button class="btn btn-primary w-50 py-3 rounded-4 shadow-sm fw-bold" id="btnNumpadSave">تایید</button>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- Sticky Bottom Bars -->
<div id="stickyBarStep3" class="sticky-bottom-bar d-none shadow-lg d-flex justify-content-center border-0 p-3 pt-4">
    <button class="btn btn-outline-danger touch-btn fs-6 shadow-sm mx-2 bg-white" onclick="goToStep(2)" style="width: 90px; flex-shrink: 0;">
        لغو
    </button>
    <button class="btn btn-success touch-btn fs-5 shadow-lg flex-grow-1 mx-2" onclick="saveCurrentModelToList()" style="white-space: nowrap;">
        <i class="bi bi-check2-circle me-1"></i> تایید شمارش
    </button>
</div>

<div id="stickyBarStep5" class="sticky-bottom-bar d-none shadow-lg d-print-none p-3 pt-4 border-0">
    <div class="w-100 d-flex flex-column gap-2 mb-2">
        <div class="d-flex justify-content-between align-items-center px-1 mb-2">
            <span class="text-muted fw-bold small">وضعیت ثبت:</span>
            <span class="badge bg-primary rounded-pill px-3 py-2 fw-bold" id="finalActionLabel">تطبیق با سیستم حسابداری</span>
        </div>
        <button class="btn btn-primary touch-btn shadow w-100 fs-5" id="btnFinalSubmit">
            <i class="bi bi-cloud-arrow-up-fill me-2 fs-4 text-white p-2 border-end border-light"></i> ارسال نهایی به سرور
        </button>
    </div>
</div>

<script>
const API_BASE = 'https://<?php echo $_SERVER['HTTP_HOST']; ?>/central_api/api';
// API_KEY is defined globally from footer.php in newer layouts

// API Fetch Helper
async function apiFetch(endpoint, options = {}) {
    const separator = endpoint.includes('?') ? '&' : '?';
    const url = `${API_BASE}/${endpoint}${separator}key=${encodeURIComponent(API_KEY)}`;
    const defaults = { headers: { 'Content-Type': 'application/json', 'X-API-KEY': API_KEY } };
    const response = await fetch(url, { ...defaults, ...options });
    return await response.json();
}

// State
let currentStep = 1;
// MasterList stores everything we finished counting across all models. { sku: { sku, full_name, size, physical_qty, system_qty, purchase_price } }
let masterList = {}; 

// Data for current model being processed
// Organised by Color Code: { "colorCode1": [ {variant1}, {variant2} ], "colorCode2": [...] }
let v2DataTree = {}; 
let currentColorCode = null; // The color tab currently selected

// Colors Map
const colorMapping = {
    <?php foreach($colors as $c):
        $normCode = isset($c['code']) && $c['code'] !== '' ? (string)(int)$c['code'] : '';
        if ($normCode === '') continue;
    ?>
    "<?= htmlspecialchars($normCode) ?>": { id: <?= (int)($c['id'] ?? 0) ?>, hex: "<?= htmlspecialchars($c['hex_code'] ?? '') ?>", name: "<?= htmlspecialchars($c['name'] ?? 'نامشخص') ?>" },
    <?php endforeach; ?>
};
const colorMappingById = {
    <?php foreach($colors as $c):
        if (empty($c['id'])) continue;
        $normCode = isset($c['code']) && $c['code'] !== '' ? (string)(int)$c['code'] : '';
    ?>
    "<?= (int)$c['id'] ?>": { code: "<?= htmlspecialchars($normCode) ?>", hex: "<?= htmlspecialchars($c['hex_code'] ?? '') ?>", name: "<?= htmlspecialchars($c['name'] ?? 'نامشخص') ?>" },
    <?php endforeach; ?>
};

const categoriesTree = <?= json_encode($categories_tree, JSON_UNESCAPED_UNICODE) ?>;
const parentCategorySelect = document.getElementById('parentCategorySelect');
const subcategorySelect = document.getElementById('subcategorySelect');
const subcategoryWrapper = document.getElementById('subcategoryWrapper');

function flattenCategoryChildren(children, depth = 0) {
    let out = [];
    if (!Array.isArray(children)) return out;
    children.forEach(ch => {
        const prefix = depth > 0 ? '↳ '.repeat(depth) : '';
        out.push({ id: String(ch.id), name: ch.name, label: prefix + ch.name });
        if (Array.isArray(ch.children) && ch.children.length > 0) {
            out = out.concat(flattenCategoryChildren(ch.children, depth + 1));
        }
    });
    return out;
}

function populateSubcategories() {
    const parentId = parentCategorySelect.value;
    subcategorySelect.innerHTML = '<option value="">-- همه زیردسته‌ها --</option>';
    if (!parentId) {
        subcategorySelect.disabled = true;
        subcategoryWrapper.classList.add('d-none');
        return;
    }
    const rootNode = categoriesTree.find(c => String(c.id) === String(parentId));
    const flatChildren = rootNode && Array.isArray(rootNode.children) ? flattenCategoryChildren(rootNode.children) : [];
    if (flatChildren.length === 0) {
        subcategorySelect.disabled = true;
        subcategoryWrapper.classList.add('d-none');
        return;
    }
    flatChildren.forEach(ch => {
        const opt = document.createElement('option');
        opt.value = ch.id;
        opt.textContent = ch.label;
        opt.dataset.rawName = ch.name;
        subcategorySelect.appendChild(opt);
    });
    subcategorySelect.disabled = false;
    subcategoryWrapper.classList.remove('d-none');
}

function getSelectedCategoryId() {
    return (subcategorySelect && !subcategorySelect.disabled && subcategorySelect.value)
        ? subcategorySelect.value
        : (parentCategorySelect ? parentCategorySelect.value : '');
}

function getSelectedCategoryLabel() {
    const pVal = parentCategorySelect ? parentCategorySelect.value : '';
    if (!pVal) return 'همه دسته‌ها';
    const pLabel = parentCategorySelect.options[parentCategorySelect.selectedIndex]?.text || '';
    if (subcategorySelect && !subcategorySelect.disabled && subcategorySelect.value) {
        const sOpt = subcategorySelect.options[subcategorySelect.selectedIndex];
        const sLabel = (sOpt?.dataset?.rawName || sOpt?.text || '').trim();
        return `${pLabel} / ${sLabel}`;
    }
    return pLabel;
}

parentCategorySelect.addEventListener('change', populateSubcategories);
const modelSearchInput = document.getElementById('modelSearchInput');
const selectedModelIdInput = document.getElementById('selectedModelId');
const selectedBrandIdInput = document.getElementById('selectedBrandId');
const modelAutocompleteList = document.getElementById('modelAutocompleteList');
const ageGroupSelect = document.getElementById('ageGroupSelect');
const btnGoToStep3 = document.getElementById('btnGoToStep3');
const warehouseSelect = document.getElementById('warehouseSelect');
let currentWarehouseId = 2;
let currentlyEditingSku = null;

// Initialization
document.addEventListener('DOMContentLoaded', () => {
    document.getElementById('syncAccountingCheck').addEventListener('change', function() {
        const label = document.getElementById('finalActionLabel');
        if(this.checked) {
            label.textContent = "تطبیق با سیستم حسابداری";
            label.className = "badge bg-primary rounded-pill px-3 py-2 fw-bold";
        } else {
            label.textContent = "فقط آپدیت دیتابیس لوکال";
            label.className = "badge bg-warning text-dark rounded-pill px-3 py-2 fw-bold";
        }
    });
    
    warehouseSelect.addEventListener('change', function() { currentWarehouseId = this.value; });
    
    // Numpad Modal Save event
    document.getElementById('btnNumpadSave').addEventListener('click', saveNumpadValue);
    
    // Pressing Enter in Numpad
    document.getElementById('numpadValue').addEventListener('keypress', function(e) {
        if(e.key === 'Enter') saveNumpadValue();
    });
});

// Step 1: Autocomplete Search
let searchTimeout = null;
modelSearchInput.addEventListener('input', function() {
    clearTimeout(searchTimeout);
    const term = this.value.trim();
    selectedModelIdInput.value = ''; selectedBrandIdInput.value = ''; btnGoToStep3.disabled = true;
    
    if(term.length < 2) { modelAutocompleteList.style.display = 'none'; return; }
    
    searchTimeout = setTimeout(() => {
        modelAutocompleteList.innerHTML = '<li class="text-muted text-center"><span class="spinner-grow spinner-grow-sm text-primary"></span></li>';
        modelAutocompleteList.style.display = 'block';
        
        let endpoint = `models.php?search=${encodeURIComponent(term)}`;
        const selectedCatId = getSelectedCategoryId();
        if(selectedCatId) endpoint += `&category_id=${selectedCatId}`;

        apiFetch(endpoint).then(models => {
            modelAutocompleteList.innerHTML = '';
            let list = Array.isArray(models) ? models : (models.data || []);
            if(list.length > 0) {
                list.forEach(m => {
                    const li = document.createElement('li');
                    li.innerHTML = `<div class="fw-bold text-dark">${m.name}</div><div class="small text-muted">${m.code ? '#'+m.code : ''}</div>`;
                    li.onclick = () => {
                        modelSearchInput.value = m.name;
                        selectedModelIdInput.value = m.id;
                        selectedBrandIdInput.value = m.brand_id;
                        modelAutocompleteList.style.display = 'none';
                        btnGoToStep3.disabled = false;
                    };
                    modelAutocompleteList.appendChild(li);
                });
            } else {
                modelAutocompleteList.innerHTML = '<li class="text-muted text-center p-3">نتیجه‌ای یافت نشد.</li>';
            }
        }).catch(() => { modelAutocompleteList.innerHTML = '<li class="text-danger text-center">خطا در ارتباط</li>'; });
    }, 400); 
});

document.addEventListener('click', function(e) {
    if(e.target !== modelSearchInput && e.target !== modelAutocompleteList) modelAutocompleteList.style.display = 'none';
});

// Step 3: Fetch Data and Build V2 Tree
btnGoToStep3.addEventListener('click', async function() {
    const modelId = selectedModelIdInput.value;
    const brandId = selectedBrandIdInput.value;
    if(!modelId) return;
    
    warehouseSelect.disabled = true; // Lock warehouse
    goToStep(3);
    
    document.getElementById('step3-title').textContent = modelSearchInput.value;
    document.getElementById('step3-loading').style.display = 'block';
    document.getElementById('v2Interface').style.display = 'none';
    
    v2DataTree = {}; 
    updateTotalModelCountBadge();

    try {
        // 1. Fetch products
        const payload = { form_action: 'preview', filter_brand_id: brandId, filter_model_id: modelId, filter_age_group: ageGroupSelect.value };
        const response = await fetch('price_updater.php?ajax=1', {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload)
        });
        const data = await response.json();
        if (data.error) throw new Error(data.error);
        
        if(data.products && data.products.length > 0) {
            // Arrays for realtime stock fetching
            let skusToFetch = [];
            
            // 2. Build the Tree
            data.products.forEach(p => {
                let cCode = "Unknown";
                if (p.color_code !== undefined && p.color_code !== null && String(p.color_code).trim() !== '') {
                    const parsedCode = parseInt(p.color_code, 10);
                    if (!isNaN(parsedCode)) {
                        cCode = String(parsedCode);
                        if (!colorMapping[cCode] && (p.color_name || p.color_hex)) {
                            colorMapping[cCode] = { id: p.color_id || 0, hex: p.color_hex || '#dee2e6', name: p.color_name || 'نامشخص' };
                        }
                    }
                } else if (p.color_id && colorMappingById[String(p.color_id)]) {
                    cCode = colorMappingById[String(p.color_id)].code || "Unknown";
                } else if (p.sku) {
                    const skuParts = p.sku.split('-');
                    if (skuParts.length >= 5) {
                        const parsed = parseInt(skuParts[skuParts.length - 2], 10);
                        if (!isNaN(parsed)) cCode = String(parsed);
                    } else if (skuParts.length >= 3) {
                        const parsed = parseInt(skuParts[2], 10);
                        if (!isNaN(parsed)) cCode = String(parsed);
                    }
                }
                
                if(!v2DataTree[cCode]) v2DataTree[cCode] = [];
                
                // Inherit existing count if previously counted in this session
                let physQty = masterList[p.sku] ? masterList[p.sku].physical_qty : null;
                
                v2DataTree[cCode].push({
                    sku: p.sku,
                    full_name: p.full_name,
                    size: p.size || '-',
                    purchase_price: p.purchase_price,
                    system_qty: 0,
                    physical_qty: physQty
                });
                skusToFetch.push(p.sku);
            });

            // Re-sort sizes within each color organically (numerically if possible)
            Object.keys(v2DataTree).forEach(cCode => {
                v2DataTree[cCode].sort((a,b) => {
                    const sa = parseInt(a.size); const sb = parseInt(b.size);
                    if(!isNaN(sa) && !isNaN(sb)) return sa - sb;
                    return String(a.size).localeCompare(String(b.size));
                });
            });

            // 3. Fetch Realtime Stock for all SKUs
            await fetchRealtimeStock(skusToFetch);
            
            // Render UI
            document.getElementById('step3-loading').style.display = 'none';
            document.getElementById('v2Interface').style.display = 'block';
            
            renderColorTabs();
            // Automatically select first color
            const firstColor = Object.keys(v2DataTree)[0];
            if(firstColor) selectColor(firstColor);

            updateTotalModelCountBadge();
        } else {
            document.getElementById('v2CountingWorkspace').innerHTML = `<div class="alert alert-warning rounded-4 mt-3 text-center"><i class="bi bi-x-circle fs-3 d-block mb-2"></i>کالایی برای این مدل یافت نشد.</div>`;
        }
    } catch(err) {
        document.getElementById('v2CountingWorkspace').innerHTML = `<div class="alert alert-danger rounded-4 mt-3 text-center">${err.message}</div>`;
    }
});

async function fetchRealtimeStock(skus) {
    const chunk_size = 20; // safe chunking
    for (let i=0; i < skus.length; i+=chunk_size) {
        const chunk = skus.slice(i, i+chunk_size);
        const promises = chunk.map(async (sku) => {
            try {
                const data = await apiFetch(`inventory.php?sku=${encodeURIComponent(sku)}`);
                let sysQty = 0;
                if(data && Array.isArray(data)) {
                    const whStock = data.find(inv => inv.warehouse_id == currentWarehouseId);
                    if(whStock) sysQty = parseInt(whStock.quantity);
                }
                // Find and update in Tree
                updateSysQtyInTree(sku, sysQty);
            } catch(e) {}
        });
        await Promise.all(promises);
    }
}

function updateSysQtyInTree(sku, sysQty) {
    for(let cCode in v2DataTree) {
        const item = v2DataTree[cCode].find(v => v.sku === sku);
        if(item) {
            item.system_qty = sysQty;
            if(item.physical_qty === null) item.physical_qty = 0; // init to 0 ready to count
            break;
        }
    }
}

// Render V2 Color Swatches
function renderColorTabs() {
    const container = document.getElementById('colorTabsContainer');
    container.innerHTML = '';
    
    Object.keys(v2DataTree).forEach(cCode => {
        let colorInfo = colorMapping[cCode] || { hex: '#dee2e6', name: 'نامشخص' };
        let hex = colorInfo.hex;
        let cName = colorInfo.name;

        if(/^#[0-9A-F]{3}$/i.test(hex)) hex = '#' + hex[1]+hex[1]+hex[2]+hex[2]+hex[3]+hex[3];
        if(!/^#[0-9A-F]{6}$/i.test(hex)) hex = '#dee2e6';

        const tab = document.createElement('div');
        tab.className = 'color-tab shadow-sm';
        tab.id = `ctab-${cCode}`;
        tab.onclick = () => selectColor(cCode);
        
        let displayName = cCode === "Unknown" ? "نامشخص" : cName;
        let displayCode = cCode === "Unknown" ? "" : "کد " + cCode;
        
        tab.innerHTML = `
            <div class="color-swatch-circle" style="background-color: ${hex}; border: 3px solid rgba(255,255,255,0.5);"></div>
            <div class="color-tab-content">
                <div class="color-tab-name">${displayName}</div>
                ${displayCode ? `<div class="color-tab-code">${displayCode}</div>` : ''}
            </div>
        `;
        container.appendChild(tab);
    });
}

// Select a Color and Render its Sizes
function selectColor(cCode) {
    currentColorCode = cCode;
    
    // Update active tab styles
    document.querySelectorAll('.color-tab').forEach(t => t.classList.remove('active'));
    const activeTab = document.getElementById(`ctab-${cCode}`);
    if(activeTab) {
        activeTab.classList.add('active');
        activeTab.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'center' }); // center scroll
    }
    
    renderSizeGrid(cCode);
}

// Render Size Buttons Grid
function renderSizeGrid(cCode) {
    const container = document.getElementById('sizeGridContainer');
    container.innerHTML = '';
    
    const variants = v2DataTree[cCode] || [];
    
    variants.forEach(p => {
        const btnContainer = document.createElement('div');
        btnContainer.className = 'size-btn-container';
        
        const countBadgeId = `badge-${p.sku}`;
        const btnId = `btn-${p.sku}`;
        
        // Initial state logic
        const hasCount = p.physical_qty > 0;
        const dispQty = p.physical_qty || 0;
        
        let statusClass = '';
        if (hasCount) {
            if (p.physical_qty === p.system_qty) statusClass = 'has-count status-match';
            else if (p.physical_qty > p.system_qty) statusClass = 'has-count status-over';
            else statusClass = 'has-count status-under';
        }
        
        btnContainer.innerHTML = `
            ${hasCount ? `<div class="size-badge" id="${countBadgeId}">${dispQty}</div>` : `<div class="size-badge" id="${countBadgeId}" style="display:none;">0</div>`}
            <div class="sys-qty-indicator" title="موجودی سیستم">${p.system_qty}</div>
            
            <button class="size-btn ${statusClass}" id="${btnId}" 
                onmousedown="startPress('${p.sku}', false)" onmouseup="endPress('${p.sku}', false)" onmouseleave="cancelPress(false)"
                ontouchstart="startPress('${p.sku}', true);" ontouchend="endPress('${p.sku}', true);" ontouchcancel="cancelPress(true)">
                <span>${(!p.size || p.size === '-' || String(p.size).trim().toUpperCase() === 'OS') ? 'تک‌سایز' : p.size}</span>
            </button>
            <div class="long-press-hint">نگه دارید -1</div>
            <div class="edit-qty-icon" onclick="openNumpad('${p.sku}')"><i class="bi bi-pencil-square"></i></div>
        `;
        container.appendChild(btnContainer);
    });
}

// The Core Tapping & Long Press Interaction
let pressTimer = null;
let isLongPress = false;
let ignoreMouse = false;

window.startPress = function(sku, isTouch = false) {
    if (isTouch) ignoreMouse = true;
    if (!isTouch && ignoreMouse) return;

    isLongPress = false;
    pressTimer = setTimeout(() => {
        isLongPress = true;
        decrementCounter(sku);
    }, 500); // 500ms counts as a long press
};

window.endPress = function(sku, isTouch = false) {
    if (!isTouch && ignoreMouse) {
        setTimeout(() => { ignoreMouse = false; }, 300);
        return;
    }

    if (pressTimer) clearTimeout(pressTimer);
    if (!isLongPress) {
        tapCounter(sku);
    }
};

window.cancelPress = function(isTouch = false) {
    if (!isTouch && ignoreMouse) return;
    if (pressTimer) clearTimeout(pressTimer);
};

window.tapCounter = function(sku) {
    // Throttle per-SKU: prevent double-tap within 200ms
    const now = Date.now();
    const minInterval = 200;
    
    if (!window.lastTapTime) window.lastTapTime = {};
    
    if (window.lastTapTime[sku] && (now - window.lastTapTime[sku]) < minInterval) {
        return; // Ignore rapid tap
    }
    
    window.lastTapTime[sku] = now;
    
    const item = v2DataTree[currentColorCode].find(v => v.sku === sku);
    if(!item) return;
    
    item.physical_qty = (item.physical_qty || 0) + 1;
    
    updateCounterUI(sku, item);
};

window.decrementCounter = function(sku) {
    const item = v2DataTree[currentColorCode].find(v => v.sku === sku);
    if(!item || !item.physical_qty || item.physical_qty <= 0) return;
    
    item.physical_qty -= 1;
    
    // Add a visual feedback for decrementing (red flash)
    const btn = document.getElementById(`btn-${sku}`);
    btn.style.boxShadow = "inset 0 0 15px rgba(255, 71, 87, 0.5)";
    setTimeout(() => btn.style.boxShadow = "", 300);
    
    if ('vibrate' in navigator) navigator.vibrate(50); // specific feedback for deletion
    
    updateCounterUI(sku, item);
};

function updateCounterUI(sku, item) {
    const btn = document.getElementById(`btn-${sku}`);
    const badge = document.getElementById(`badge-${sku}`);
    
    btn.classList.remove('has-count', 'text-primary', 'status-match', 'status-over', 'status-under');

    if(item.physical_qty > 0) {
        let statusClass = 'status-under';
        if (item.physical_qty === item.system_qty) statusClass = 'status-match';
        else if (item.physical_qty > item.system_qty) statusClass = 'status-over';

        btn.classList.add('tapped', 'has-count', statusClass);
        badge.textContent = item.physical_qty;
        badge.style.display = 'flex';
        
        badge.style.animation = 'none';
        badge.offsetHeight; // force reflow
        badge.style.animation = null; 
    } else {
        badge.style.display = 'none';
    }
    
    setTimeout(() => btn.classList.remove('tapped'), 150); // fast spring back
    updateTotalModelCountBadge();
}

// Open Numpad for bulk entry
window.openNumpad = function(sku) {
    const item = v2DataTree[currentColorCode].find(v => v.sku === sku);
    if(!item) return;
    
    currentlyEditingSku = sku;
    document.getElementById('numpadTitle').textContent = `تعداد فیزیکی - سایز ${item.size}`;
    const input = document.getElementById('numpadValue');
    input.value = item.physical_qty || 0;
    
    const modal = new bootstrap.Modal(document.getElementById('numpadModal'));
    modal.show();
    
    setTimeout(() => { input.focus(); input.select(); }, 400); // Focus after transition
};

function saveNumpadValue() {
    if(!currentlyEditingSku) return;
    
    let val = parseInt(document.getElementById('numpadValue').value);
    if(isNaN(val) || val < 0) val = 0;
    
    const item = v2DataTree[currentColorCode].find(v => v.sku === currentlyEditingSku);
    if(item) {
        item.physical_qty = val;
        updateCounterUI(currentlyEditingSku, item);
    }
    
    bootstrap.Modal.getInstance(document.getElementById('numpadModal')).hide();
    currentlyEditingSku = null;
}

function updateTotalModelCountBadge() {
    let sum = 0;
    Object.keys(v2DataTree).forEach(cCode => {
        v2DataTree[cCode].forEach(v => {
            if(v.physical_qty) sum += v.physical_qty;
        });
    });
    document.getElementById('totalModelCountBadge').textContent = sum;
}

// Add Full Set: increment all sizes of current color by 1
window.addFullSet = function() {
    if (!currentColorCode || !v2DataTree[currentColorCode]) return;
    
    const variants = v2DataTree[currentColorCode];
    let addedCount = 0;
    
    variants.forEach(p => {
        p.physical_qty = (p.physical_qty || 0) + 1;
        updateCounterUI(p.sku, p);
        addedCount++;
    });
    
    // Visual feedback
    if ('vibrate' in navigator) navigator.vibrate([50, 30, 50]);
    
    // Show toast notification
    showAlert(`✅ یک ست کامل (${addedCount} سایز) اضافه شد`, 'success');
};

// Flow Management
window.saveCurrentModelToList = function() {
    let itemsAdded = 0;
    
    Object.keys(v2DataTree).forEach(cCode => {
        v2DataTree[cCode].forEach(p => {
            if(p.physical_qty !== null) {
                masterList[p.sku] = p;
                itemsAdded++;
            }
        });
    });
    
    showAlert(`اطلاعات شمارش شده به لیست تجمیعی اضافه شد.`, 'success');
    
    const totalCount = Object.keys(masterList).length;
    document.getElementById('lblMasterCountStep4').textContent = totalCount;
    
    modelSearchInput.value = ''; selectedModelIdInput.value = ''; btnGoToStep3.disabled = true;
    goToStep(4);
}

function goToStep(stepNumber) {
    if (stepNumber === 2) {
        currentWarehouseId = warehouseSelect.value;
        document.getElementById('lblCurrentWarehouse').textContent = warehouseSelect.options[warehouseSelect.selectedIndex].text;
        document.getElementById('lblCurrentCategory').textContent = getSelectedCategoryLabel();
    }

    document.querySelectorAll('.wizard-step').forEach(el => el.classList.remove('active'));
    
    // Slight display trick to get the pop-up CSS animation
    const nextStep = document.getElementById(`step${stepNumber}`);
    nextStep.classList.remove('active');
    void nextStep.offsetWidth; // trigger layout
    nextStep.classList.add('active');

    if (stepNumber === 3) {
        document.body.classList.add('counting-mode');
    } else {
        document.body.classList.remove('counting-mode');
    }

    currentStep = stepNumber;
    
    let visualStep = stepNumber;
    if(stepNumber === 4) visualStep = 3;
    if(stepNumber === 5) visualStep = 4;
    if(stepNumber === 6) visualStep = 5;
    
    document.getElementById('progress-bar').style.width = ((visualStep / 4) * 100) + '%';
    
    updateStickyBars();
    window.scrollTo({top: 0, behavior: 'smooth'});
}

function updateStickyBars() {
    const b3 = document.getElementById('stickyBarStep3');
    const b5 = document.getElementById('stickyBarStep5');
    
    b3.classList.add('d-none'); b3.classList.remove('d-flex');
    b5.classList.add('d-none'); b5.classList.remove('d-flex');
    
    if (currentStep === 3) { b3.classList.replace('d-none', 'd-flex'); }
    if (currentStep === 5) { b5.classList.replace('d-none', 'd-flex'); }
}

// Step 5: Final Review
window.prepareReview = function() {
    const tbody = document.querySelector('#reviewTable tbody');
    tbody.innerHTML = '';
    let hasDifferences = false;

    Object.values(masterList).forEach(p => {
        if(p.physical_qty !== p.system_qty) {
            hasDifferences = true;
            const diff = p.physical_qty - p.system_qty;
            const diffSpan = diff > 0 
                ? `<span class="badge w-100 bg-success bg-opacity-10 border border-success text-success rounded-pill py-2 fs-6 shadow-sm">+${diff}</span> <div class="small fw-bold text-success mt-1">اضافه</div>`
                : `<span class="badge w-100 bg-danger bg-opacity-10 border border-danger text-danger rounded-pill py-2 fs-6 shadow-sm">${diff}</span> <div class="small fw-bold text-danger mt-1">کسری</div>`;
            
            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td class="px-3">
                    <div class="fw-bold fs-6 text-dark mb-1">${p.full_name || p.sku}</div>
                    <div class="text-secondary small" dir="ltr">${p.sku}</div>
                    ${p.size !== '-' ? `<span class="badge bg-light text-dark shadow-sm border mt-2">سایز: ${p.size}</span>` : ''}
                </td>
                <td class="text-center align-middle fs-5 fw-bold text-secondary">${p.system_qty}</td>
                <td class="text-center align-middle fs-3 fw-bold text-primary">${p.physical_qty}</td>
                <td class="text-center align-middle">${diffSpan}</td>
            `;
            tbody.appendChild(tr);
        }
    });

    if(!hasDifferences) {
        tbody.innerHTML = `<tr><td colspan="4" class="text-center py-5 text-success fw-bold">
            <i class="bi bi-shield-check fs-1 d-block mb-3"></i>
            هیچ مغایرتی یافت نشد. نیازی به ارسال نیست!
        </td></tr>`;
        document.getElementById('btnFinalSubmit').disabled = true;
    } else {
        document.getElementById('btnFinalSubmit').disabled = false;
    }
    goToStep(5);
}

// Submission
document.getElementById('btnFinalSubmit').addEventListener('click', async function() {
    this.disabled = true;
    this.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span> در حال سرور...';
    
    const itemsToSubmit = Object.values(masterList)
        .filter(p => p.physical_qty !== null && p.physical_qty !== p.system_qty)
        .map(p => ({ sku: p.sku, quantity: p.physical_qty, purchase_price: p.purchase_price }));

    if(itemsToSubmit.length === 0) return;

    const payload = { warehouse_id: currentWarehouseId, sync_with_accounting: document.getElementById('syncAccountingCheck').checked, items: itemsToSubmit };

    try {
        const response = await fetch('api_stock_take_action.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
        const resData = await response.json();
        
        if(resData.success) {
            document.getElementById('finalResultOutput').innerHTML = `<div class="d-flex align-items-center"><i class="bi bi-check-circle-fill text-success fs-3 me-3"></i><span class="fw-bold text-dark">${resData.message}</span></div>`;
            masterList = {};
            goToStep(6);
        } else {
            throw new Error(resData.error || 'خطای سرور است');
        }
    } catch(err) {
        showAlert(err.message, 'danger');
        this.disabled = false;
        this.innerHTML = '<i class="bi bi-cloud-arrow-up-fill me-2 fs-4 text-white p-2 border-end border-light"></i> ارسال نهایی به سرور';
    }
});

function showAlert(msg, type) {
    document.getElementById('alert-container').innerHTML = `<div class="alert alert-${type} mt-3 mx-3 shadow-lg border-0 rounded-4 alert-dismissible fade show"><i class="bi bi-info-circle-fill fs-5 me-2 align-middle"></i> ${msg}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>`;
    setTimeout(() => { document.getElementById('alert-container').innerHTML = ''; }, 4000);
}
</script>

<?php require_once 'includes/footer.php'; ?>
