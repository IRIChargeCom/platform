<?php
/**
 * ===================================================================
 *  quick_add_color.php - افزودن سریع رنگ جدید به محصول والد
 * ===================================================================
 *  ویزارد دو مرحله‌ای سبک و پرسرعت برای ثبت رنگ‌های جدید:
 *  گام ۱: انتخاب تنبل محصول (دسته‌بندی -> برند -> مدل)
 *  گام ۲: انتخاب رنگ‌های جدید + پیش‌نمایش و تایید نهایی
 */

$page_title = "افزودن رنگ جدید به محصول";
require_once 'includes/header.php';
require_once 'config.php';
require_once 'api_client.php';

// دریافت اولیه فقط دسته‌بندی‌ها و رنگ‌ها (برند و مدل تنبل لود می‌شوند)
$categories_tree = [];
$colors = [];
$error_msg = null;

try {
    $cats_res = api_get('/categories.php', ['tree' => 1]) ?? [];
    $categories_tree = is_array($cats_res) && isset($cats_res['data'])
        ? $cats_res['data']
        : (is_array($cats_res) ? $cats_res : []);
    $colors_data = api_get('/colors.php', ['limit' => 500]);
    $colors = $colors_data['data'] ?? [];
} catch (Exception $e) {
    $error_msg = "خطا در دریافت اطلاعات اولیه: " . $e->getMessage();
}
?>

<!-- استفاده از استایل‌های مدرن و استپر اسنپ‌شاپ smart_price_updater -->
<link rel="stylesheet" href="price_updater_components/css/price_updater.css?v=<?= time() ?>">

<style>
    .quick-step-card {
        border-radius: 16px;
        border: 1px solid rgba(0,0,0,0.06);
        box-shadow: 0 4px 20px rgba(0,0,0,0.03);
        background: #fff;
    }
    body.dark .quick-step-card {
        background: #1e1e24;
        border-color: rgba(255,255,255,0.08);
    }
    .selection-pill {
        cursor: pointer;
        padding: 10px 18px;
        border-radius: 12px;
        border: 1px solid #e2e8f0;
        background: #f8fafc;
        transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
        display: inline-flex;
        align-items: center;
        gap: 8px;
        font-weight: 500;
        user-select: none;
    }
    .selection-pill:hover {
        border-color: #0d6efd;
        background: #f0f7ff;
        transform: translateY(-2px);
    }
    .selection-pill.active {
        background: #0d6efd;
        color: #fff;
        border-color: #0d6efd;
        box-shadow: 0 4px 12px rgba(13,110,253,0.3);
    }
    body.dark .selection-pill {
        background: #27272a;
        border-color: #3f3f46;
        color: #e4e4e7;
    }
    body.dark .selection-pill:hover {
        background: #3f3f46;
        border-color: #60a5fa;
    }
    body.dark .selection-pill.active {
        background: #2563eb;
        color: #fff;
    }
    .color-card-pick {
        cursor: pointer;
        border: 2px solid #e2e8f0;
        border-radius: 12px;
        padding: 8px 12px;
        display: flex;
        align-items: center;
        gap: 8px;
        transition: all 0.2s ease;
        background: #fff;
        user-select: none;
    }
    .color-card-pick:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 10px rgba(0,0,0,0.05);
    }
    .color-card-pick.selected {
        border-color: #10b981;
        background: #ecfdf5;
        box-shadow: 0 4px 12px rgba(16,185,129,0.25);
    }
    .color-swatch-box {
        width: 24px;
        height: 24px;
        border-radius: 50%;
        border: 1px solid rgba(0,0,0,0.15);
        flex-shrink: 0;
    }
    .color-used-tag {
        font-size: 0.65rem;
        background: #fef08a;
        color: #854d0e;
        padding: 2px 6px;
        border-radius: 6px;
        font-weight: bold;
    }
    .stepper-step {
        cursor: pointer;
    }
</style>

<div class="container-fluid py-3">
    <!-- Header -->
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3 mb-4 pb-2 border-bottom">
        <div>
            <h2 class="h4 h3-md fw-bold text-primary mb-1">
                <i class="bi bi-palette-fill text-warning me-2"></i>افزودن رنگ جدید به محصول
            </h2>
            <p class="text-muted small mb-0">انتخاب سریع والد (دسته‌بندی، برند و مدل) و ثبت رنگ‌های تازه بدون نیاز به پر کردن دوباره قیمت‌ها، سایزها و انبار</p>
        </div>
        <div class="d-flex gap-2">
            <a href="variant_form.php" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-plus-circle me-1"></i>فرم کامل محصول
            </a>
            <a href="products.php" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-receipt me-1"></i>لیست محصولات
            </a>
        </div>
    </div>

    <?php if ($error_msg): ?>
        <div class="alert alert-danger shadow-sm"><?= htmlspecialchars($error_msg) ?></div>
    <?php endif; ?>

    <!-- نوار پیشرفت و استپر دو مرحله‌ای -->
    <div class="snapp-stepper-container mb-4">
        <div class="snapp-stepper" style="max-width: 600px; margin: 0 auto 8px auto;">
            <!-- خط افقی ترنزیشن -->
            <div class="stepper-track" style="right: 15%; left: 15%;">
                <div class="stepper-progress-bar" id="stepperProgressBar" style="width: 0%;"></div>
            </div>

            <!-- گام ۱: انتخاب محصول -->
            <div class="stepper-step active" id="step-nav-1" data-step="1" style="width: 45%;">
                <div class="step-circle">
                    <span class="step-num">۱</span>
                    <i class="bi bi-check-lg step-check"></i>
                </div>
                <div class="step-label">
                    <span class="step-title fw-bold">انتخاب محصول والد</span>
                    <span class="step-sub text-muted small">دسته‌بندی ← برند ← مدل</span>
                </div>
            </div>

            <!-- گام ۲: انتخاب رنگ و تایید نهایی -->
            <div class="stepper-step pending" id="step-nav-2" data-step="2" style="width: 45%;">
                <div class="step-circle">
                    <span class="step-num">۲</span>
                    <i class="bi bi-check-lg step-check"></i>
                </div>
                <div class="step-label">
                    <span class="step-title fw-bold">انتخاب رنگ و ثبت</span>
                    <span class="step-sub text-muted small">پالت رنگ‌ها و تایید</span>
                </div>
            </div>
        </div>

        <div class="stepper-badge-bar mt-2">
            <span class="stepper-counter-pill" id="stepCounterBadge">
                <i class="bi bi-layers-half me-1 text-primary"></i>مرحله ۱ از ۲: انتخاب محصول والد
            </span>
            <span class="text-muted small d-none d-md-inline" id="stepHintText">
                ابتدا دسته‌بندی و سپس برند و مدل مورد نظر را انتخاب فرمایید.
            </span>
        </div>
    </div>

    <!-- Alert Box -->
    <div id="quickAlert"></div>

    <!-- ============================================================
         مرحله ۱: انتخاب تنبل محصول والد
         ============================================================ -->
    <div class="quick-step-card p-4 mb-4" id="stage-1">
        <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
            <h5 class="fw-bold mb-0 text-dark">
                <i class="bi bi-1-circle-fill text-primary me-2"></i>انتخاب دسته‌بندی، برند و مدل
            </h5>
            <span class="badge bg-light text-secondary border">بارگذاری تنبل (Lazy)</span>
        </div>

        <!-- ۱. انتخاب دسته‌بندی -->
        <div class="mb-4">
            <label class="form-label fw-bold small text-secondary">
                <span class="badge bg-primary rounded-pill me-1">الف</span> ۱. دسته‌بندی محصول را انتخاب کنید:
            </label>
            <div class="d-flex flex-wrap gap-2" id="categoryContainer">
                <?php if (!empty($categories_tree)): ?>
                    <?php foreach ($categories_tree as $cat): ?>
                        <div class="selection-pill category-pill" data-id="<?= htmlspecialchars($cat['id']) ?>" data-has-children="<?= !empty($cat['children']) ? '1' : '0' ?>">
                            <i class="bi bi-folder2-open text-primary"></i>
                            <span><?= htmlspecialchars($cat['name']) ?></span>
                            <?php if (!empty($cat['children'])): ?>
                                <i class="bi bi-chevron-left small text-muted ms-1"></i>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="text-muted small">دسته‌بندی‌ای یافت نشد.</div>
                <?php endif; ?>
            </div>
            <div class="mt-3" id="subcategorySection" style="display: none;">
                <label class="form-label fw-bold small text-secondary mb-2">
                    <i class="bi bi-diagram-3 text-primary me-1"></i>زیردسته (اختیاری):
                </label>
                <div class="d-flex flex-wrap gap-2" id="subcategoryContainer"></div>
            </div>
        </div>
        <script>
            window._quickCategoriesTree = <?= json_encode($categories_tree, JSON_UNESCAPED_UNICODE) ?>;
        </script>

        <!-- ۲. انتخاب برند (تنبل لود) -->
        <div class="mb-4" id="brandSection" style="display: none;">
            <label class="form-label fw-bold small text-secondary">
                <span class="badge bg-primary rounded-pill me-1">ب</span> ۲. برند مورد نظر را انتخاب کنید:
            </label>
            <div id="brandLoading" class="text-muted small py-2 d-none">
                <span class="spinner-border spinner-border-sm text-primary me-1"></span>در حال واکشی برندهای این دسته...
            </div>
            <div class="d-flex flex-wrap gap-2" id="brandContainer"></div>
        </div>

        <!-- ۳. انتخاب مدل (تنبل لود + جستجو) -->
        <div class="mb-3" id="modelSection" style="display: none;">
            <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 mb-2">
                <label class="form-label fw-bold small text-secondary m-0">
                    <span class="badge bg-primary rounded-pill me-1">ج</span> ۳. مدل را انتخاب کنید:
                </label>
                <div style="max-width: 250px;">
                    <input type="search" class="form-control form-control-sm" id="modelSearchInput" placeholder="جستجوی مدل...">
                </div>
            </div>
            <div id="modelLoading" class="text-muted small py-2 d-none">
                <span class="spinner-border spinner-border-sm text-primary me-1"></span>در حال واکشی مدل‌های این برند...
            </div>
            <div class="d-flex flex-wrap gap-2" id="modelContainer" style="max-height: 280px; overflow-y: auto;"></div>
        </div>
    </div>

    <!-- ============================================================
         مرحله ۲: انتخاب رنگ و پیش‌نمایش و تایید نهایی
         ============================================================ -->
    <div class="quick-step-card p-4 mb-4" id="stage-2" style="display: none;">
        <!-- اطلاعات خلاصه والد -->
        <div class="alert alert-primary shadow-sm border-0 d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
            <div>
                <span class="badge bg-primary mb-1">مدل انتخاب‌شده:</span>
                <h5 class="fw-bold mb-0 text-dark" id="summaryModelName">-</h5>
                <small class="text-muted" id="summaryDetailsText">-</small>
            </div>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-outline-primary btn-sm bg-white" id="btnBackToStage1">
                    <i class="bi bi-arrow-right me-1"></i>تغییر مدل والد
                </button>
            </div>
        </div>

        <div class="row g-4">
            <!-- ستون راست: انتخاب رنگ‌ها -->
            <div class="col-lg-7 border-end">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="fw-bold m-0 text-dark">
                        <i class="bi bi-palette text-primary me-2"></i>انتخاب رنگ‌های جدید برای این محصول
                    </h6>
                    <div style="max-width: 200px;">
                        <input type="search" class="form-control form-control-sm" id="colorSearchInput" placeholder="جستجوی رنگ...">
                    </div>
                </div>

                <div class="mb-2 text-muted small d-flex align-items-center gap-2">
                    <span><i class="bi bi-info-circle text-primary"></i> رنگ‌های زرد قبلاً ثبت شده‌اند. رنگ‌های مورد نظرتان را کلیک کنید:</span>
                </div>

                <div class="d-flex flex-wrap gap-2 mb-3" id="colorPaletteContainer" style="max-height: 380px; overflow-y: auto;">
                    <?php if (!empty($colors)): ?>
                        <?php foreach ($colors as $col): ?>
                            <?php 
                            $hex = $col['hex_code'] ?? '#cccccc';
                            $colId = $col['id'];
                            $colName = htmlspecialchars($col['name']);
                            $colCatIds = htmlspecialchars(json_encode(array_values(array_map('intval', $col['category_ids'] ?? []))));
                            ?>
                            <div class="color-card-pick" data-id="<?= $colId ?>" data-name="<?= $colName ?>" data-hex="<?= htmlspecialchars($hex) ?>" data-category-ids='<?= $colCatIds ?>'>
                                <div class="color-swatch-box" style="background-color: <?= htmlspecialchars($hex) ?>;"></div>
                                <span class="small fw-bold"><?= $colName ?></span>
                                <span class="color-status-slot"></span>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <!-- بخش سایزهای مشتق‌شده از والد -->
                <div class="p-3 bg-light rounded border mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <label class="form-label small fw-bold text-dark m-0">
                            <i class="bi bi-rulers me-1 text-primary"></i>سایزهای اعمالی برای رنگ‌های جدید:
                        </label>
                        <small class="text-muted" id="parentSizesSummary">از والد کپی شده</small>
                    </div>
                    <input type="text" class="form-control form-control-sm" id="inputCustomSizes" placeholder="مثلا: 40,41,42,43,44">
                    <small class="text-muted" style="font-size: 0.75rem;">سایزها را با کاما جدا کنید. این سایزها برای تمام رنگ‌های انتخابی ساخته خواهند شد.</small>
                </div>
            </div>

            <!-- ستون چپ: پیش‌نمایش تایید نهایی -->
            <div class="col-lg-5">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="fw-bold m-0 text-success">
                        <i class="bi bi-card-checklist me-2"></i>پیش‌نمایش محصولات قابل ثبت
                    </h6>
                    <span class="badge bg-success" id="badgePreviewCount">0 تنوع</span>
                </div>

                <!-- خلاصه قیمت و انبار والد -->
                <div class="card bg-light border-0 mb-3">
                    <div class="card-body p-3">
                        <div class="row g-2 small">
                            <div class="col-6">
                                <span class="text-muted">قیمت خرید:</span>
                                <strong class="d-block text-primary" id="previewPurchasePrice">0 تومان</strong>
                            </div>
                            <div class="col-6">
                                <span class="text-muted">قیمت فروش:</span>
                                <strong class="d-block text-success" id="previewSellingPrice">0 تومان</strong>
                            </div>
                            <div class="col-6">
                                <span class="text-muted">انبار پیش‌فرض:</span>
                                <span class="d-block fw-bold" id="previewWarehouseName">-</span>
                            </div>
                            <div class="col-6">
                                <span class="text-muted">تگ‌ها:</span>
                                <span class="d-block text-muted" id="previewTagsCount">0 تگ</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- جدول آیتم‌های تاییدیه -->
                <div class="border rounded bg-white mb-3" style="max-height: 260px; overflow-y: auto;">
                    <table class="table table-sm table-striped align-middle mb-0" style="font-size: 0.8rem;">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th>رنگ</th>
                                <th>سایز</th>
                                <th>نام کامل تنوع</th>
                            </tr>
                        </thead>
                        <tbody id="previewTableBody">
                            <tr>
                                <td colspan="3" class="text-center text-muted py-4">هنوز رنگی انتخاب نشده است.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- دکمه تایید نهایی -->
                <div class="d-grid gap-2">
                    <button type="button" class="btn btn-success btn-lg shadow" id="btnSubmitNewColors" disabled>
                        <i class="bi bi-check-circle-fill me-2"></i>تایید نهایی و ایجاد محصولات
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Modal Toast Container -->
<div id="toastContainer" class="toast-container position-fixed top-0 end-0 p-3" style="z-index: 1090;"></div>

<script>
    window.QUICK_COLOR_CONFIG = {
        apiBaseUrl: '<?= API_BASE_URL ?>',
        apiKey: '<?= UI_API_KEY ?>'
    };
</script>
<script src="js/quick_add_color.js?v=<?= time() ?>"></script>

<?php require_once 'includes/footer.php'; ?>