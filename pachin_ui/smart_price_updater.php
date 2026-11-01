<?php
/**
 * ===================================================================
 * Pachin UI - Smart Price Updater (Wizard Coordinator)
 * ===================================================================
 * ویزارد هوشمند بروزرسانی قیمت کالاها (معماری چندفایلی و ماژولار فاز ۵)
 * 
 * ساختار فایل‌ها:
 * - مراحل ویزارد: price_updater_components/stages/
 * - پنجره‌های مودال: price_updater_components/modals/
 * - استایل‌های ماژول: price_updater_components/css/
 * - منطق جاوااسکریپت: price_updater_components/js/
 */

$page_title = "آپدیت هوشمند قیمت کالاها (ویزارد ۴ مرحله‌ای)";
require_once 'includes/header.php';
require_once 'config.php';
require_once 'api_client.php';

// بررسی دسترسی
$user_permissions = $_SESSION['user_permissions'] ?? [];
$user_role_slug = $_SESSION['user_role'] ?? '';
$is_admin = ($user_role_slug === 'admin');

if (!$is_admin && !in_array('price_update', $user_permissions)) {
    echo "<div class='alert alert-danger my-5 text-center'>شما دسترسی به ماژول بروزرسانی قیمت را ندارید.</div>";
    require_once 'includes/footer.php';
    exit;
}

// واکشی دسته‌بندی‌های مجاز کاربر
$allowed_cats = $_SESSION['user_allowed_categories'] ?? [];
?>

<!-- استایل‌های اختصاصی ماژول هوشمند بروزرسانی قیمت -->
<link rel="stylesheet" href="price_updater_components/css/price_updater.css?v=<?= time() ?>">

<div class="container-fluid py-3">
    <!-- Header & Action Buttons -->
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3 mb-4 pb-2 border-bottom">
        <div>
            <h2 class="h4 h3-md fw-bold text-primary mb-1">
                <i class="bi bi-lightning-charge-fill text-warning me-2"></i>آپدیت هوشمند قیمت کالاها
            </h2>
            <p class="text-muted small mb-0">استخراج خودکار جدول قیمت از PDF/متن، تطبیق با پاچین، تفکیک سایز والدهای ترکیبی و اعمال نهایی در چند دقیقه</p>
        </div>
        <div class="d-flex flex-wrap gap-2 align-items-center w-100 w-md-auto justify-content-start justify-content-md-end">
            <button type="button" class="btn btn-outline-dark btn-sm" id="btnOpenWordCorrections">
                <i class="bi bi-spellcheck me-1 text-primary"></i><span class="d-none d-sm-inline">واژه‌نامه و </span>تصحیح PDF
            </button>
            <a href="price_rules_manager.php" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-gear-fill me-1"></i>قوانین<span class="d-none d-sm-inline"> و مپینگ‌ها</span>
            </a>
            <a href="price_history.php" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-clock-history me-1"></i>تاریخچه
            </a>
        </div>
    </div>

    <!-- نوار پیشرفت و مراحل ویزارد به سبک پنل اسنپ‌شاپ (Snappshop Horizontal Stepper) -->
    <div class="snapp-stepper-container mb-4">
        <div class="snapp-stepper">
            <!-- خط پیوسته ترنزیشن و درصد پیشرفت -->
            <div class="stepper-track">
                <div class="stepper-progress-bar" id="stepperProgressBar" style="width: 0%;"></div>
            </div>

            <!-- گام ۱: آپلود و تنظیمات -->
            <div class="stepper-step active" id="step-nav-1" data-step="1" title="کلیک جهت رفتن به مرحله ۱">
                <div class="step-circle">
                    <span class="step-num">۱</span>
                    <i class="bi bi-check-lg step-check"></i>
                </div>
                <span class="badge d-none">۱</span>
                <div class="step-label">
                    <span class="step-title">آپلود و تنظیمات</span>
                    <span class="step-sub">دریافت فایل یا ورود متنی</span>
                </div>
            </div>

            <!-- گام ۲: بررسی بصری اقلام استخراج‌شده -->
            <div class="stepper-step pending" id="step-nav-2" data-step="2" title="کلیک جهت رفتن به مرحله ۲">
                <div class="step-circle">
                    <span class="step-num">۲</span>
                    <i class="bi bi-check-lg step-check"></i>
                </div>
                <span class="badge d-none">۲</span>
                <div class="step-label">
                    <span class="step-title">بررسی اقلام</span>
                    <span class="step-sub">راستی‌آزمایی داده‌های استخراجی</span>
                </div>
            </div>

            <!-- گام ۳: تطبیق و تفکیک سایز -->
            <div class="stepper-step pending" id="step-nav-3" data-step="3" title="کلیک جهت رفتن به مرحله ۳">
                <div class="step-circle">
                    <span class="step-num">۳</span>
                    <i class="bi bi-check-lg step-check"></i>
                </div>
                <span class="badge d-none">۳</span>
                <div class="step-label">
                    <span class="step-title">تطبیق و حل تداخل</span>
                    <span class="step-sub">تفکیک سایز و تأیید مدل‌ها</span>
                </div>
            </div>

            <!-- گام ۴: اعمال نهایی و گزارش -->
            <div class="stepper-step pending" id="step-nav-4" data-step="4" title="کلیک جهت رفتن به مرحله ۴">
                <div class="step-circle">
                    <span class="step-num">۴</span>
                    <i class="bi bi-check-lg step-check"></i>
                </div>
                <span class="badge d-none">۴</span>
                <div class="step-label">
                    <span class="step-title">تأیید و اعمال</span>
                    <span class="step-sub">ثبت نهایی و صف همگام‌سازی</span>
                </div>
            </div>
        </div>

        <!-- نوار وضعیت و راهنمای لحظه‌ای مرحله (مانند اسنپ‌شاپ) -->
        <div class="stepper-badge-bar">
            <span class="stepper-counter-pill" id="stepCounterBadge">
                <i class="bi bi-check2-circle me-1 text-primary"></i>مرحله ۱ از ۴: آپلود و تنظیمات اولیه قیمت
            </span>
            <span class="text-muted small d-none d-md-inline" id="stepHintText">
                <i class="bi bi-info-circle me-1 text-secondary"></i>فایل PDF لیست قیمت را انتخاب نمایید یا متن آن را در تب ورود دستی درج کنید.
            </span>
        </div>
    </div>

    <!-- Alert Container -->
    <div id="wizardAlert"></div>

    <!-- فراخوانی مراحل ویزارد (Stages) -->
    <?php
    require_once __DIR__ . '/price_updater_components/stages/stage1_upload.php';
    require_once __DIR__ . '/price_updater_components/stages/stage2_verify.php';
    require_once __DIR__ . '/price_updater_components/stages/stage3_matching.php';
    require_once __DIR__ . '/price_updater_components/stages/stage4_report.php';
    ?>
</div>

<!-- فراخوانی پنجره‌های مودال (Modals) -->
<?php
require_once __DIR__ . '/price_updater_components/modals/modal_model_picker.php';
require_once __DIR__ . '/price_updater_components/modals/modal_extracted_picker.php';
require_once __DIR__ . '/price_updater_components/modals/modal_word_corrections.php';
require_once __DIR__ . '/price_updater_components/modals/modal_ai_prompt.php';
require_once __DIR__ . '/price_updater_components/modals/modal_price_drop_warning.php';
require_once __DIR__ . '/price_updater_components/modals/modal_top_changes.php';
require_once __DIR__ . '/price_updater_components/modals/modal_price_chart.php';
require_once __DIR__ . '/price_updater_components/modals/modal_brand_rules.php';
?>

<!-- تنظیمات زمینه و کلیدهای API برای کلاینت JS -->
<script>
window.SMART_PRICE_CONFIG = {
    API_URL: '../central_api/api/smart_price_updater.php',
    API_KEY: '<?= UI_API_KEY ?>',
    USERNAME: '<?= htmlspecialchars($_SESSION['username'] ?? 'مدیر') ?>'
};
</script>

<!-- کتابخانه رسم نمودار Chart.js -->
<script src="assets/js/chart.umd.min.js"></script>

<!-- بارگذاری اسکریپت‌های ماژولار با سیستم جلوگیری از کش مرورگر -->
<script src="price_updater_components/js/price_updater_core.js?v=<?= time() ?>"></script>
<script src="price_updater_components/js/pickers.js?v=<?= time() ?>"></script>
<script src="price_updater_components/js/stage3_tabs.js?v=<?= time() ?>"></script>
<script src="price_updater_components/js/word_corrections.js?v=<?= time() ?>"></script>
<script src="price_updater_components/js/price_analytics.js?v=<?= time() ?>"></script>

<?php require_once 'includes/footer.php'; ?>
