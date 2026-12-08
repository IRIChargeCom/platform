<?php
require_once 'config.php';

// اگر از طریق بوک‌مارکت برای ذخیره خودکار توکن فراخوانی شده است
if (isset($_GET['save_token']) || isset($_POST['save_token'])) {
    $token = trim($_GET['save_token'] ?? $_POST['save_token'] ?? '');
    if (!empty($token)) {
        if (stripos($token, 'Bearer ') === 0) {
            $token = trim(substr($token, 7));
        }
        $parts = explode('.', $token);
        $expiresAt = null;
        if (count($parts) === 3) {
            $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
            $expiresAt = $payload['exp'] ?? null;
        }
        save_snapp_config([
            'seller_code' => 'DoG2mo',
            'token' => $token,
            'token_updated_at' => date('Y-m-d H:i:s'),
            'token_expires_at' => $expiresAt
        ]);
        ?>
        <!DOCTYPE html>
        <html lang="fa" dir="rtl">
        <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>ذخیره توکن اسنپ‌شاپ</title>
            <link href="assets/css/bootstrap.rtl.min.css" rel="stylesheet">
            <style>
                body { background: #f0fdf4; height: 100vh; display: flex; align-items: center; justify-content: center; font-family: Tahoma, sans-serif; margin: 0; }
                .card-box { background: white; padding: 25px; border-radius: 20px; box-shadow: 0 10px 30px rgba(0,0,0,0.08); text-align: center; border: 1px solid #bbf7d0; max-width: 380px; width: 90%; }
            </style>
        </head>
        <body>
            <div class="card-box">
                <div style="font-size: 40px; margin-bottom: 10px;">✅</div>
                <h5 style="color: #15803d; font-weight: bold; margin-bottom: 8px;">توکن با موفقیت ذخیره شد!</h5>
                <p style="color: #4b5563; font-size: 13px; margin-bottom: 12px;">سیستم پاچین به اسنپ‌شاپ متصل است.</p>
                <div style="background: #f3f4f6; padding: 6px 12px; border-radius: 8px; font-size: 12px; color: #374151;">
                    انقضا: <?php echo $expiresAt ? date('Y/m/d H:i', $expiresAt) : '۷ روز آینده'; ?>
                </div>
            </div>
            <script>
                setTimeout(function() {
                    window.close();
                }, 1300);
            </script>
        </body>
        </html>
        <?php
        exit();
    }
}

$page_title = "تحویل سفارشات اسنپ‌شاپ";
require_once 'includes/header.php';

// کنترل دسترسی پایه صفحه
if (!isset($_SESSION['user_id'])) {
    echo '<div class="container my-5"><div class="alert alert-danger">لطفاً ابتدا وارد سیستم شوید.</div></div>';
    require_once 'includes/footer.php';
    exit();
}

$user_role_slug = $_SESSION['user_role'] ?? '';
$user_permissions = $_SESSION['user_permissions'] ?? [];
$is_admin = ($user_role_slug === 'admin');

// کنترل مجوز دسترسی به بخش تحویل اسنپ
$has_snapp_access = $is_admin 
    || in_array('snapp_orders', $user_permissions) 
    || in_array('snapp_view_prices', $user_permissions) 
    || in_array('snapp_view_customers', $user_permissions) 
    || in_array('orders_manage', $user_permissions);

if (!$has_snapp_access) {
    echo '<div class="container my-5"><div class="alert alert-danger"><i class="bi bi-shield-x"></i> دسترسی غیرمجاز: شما مجوز دسترسی به بخش تحویل سفارشات اسنپ را ندارید.</div></div>';
    require_once 'includes/footer.php';
    exit();
}

// دسترسی مشاهده قیمت‌های فروش و فاکتور
$can_view_prices = $is_admin || in_array('snapp_view_prices', $user_permissions);
// دسترسی مشاهده بانک اطلاعات مشتریان اسنپ
$can_view_customers = $is_admin || in_array('snapp_view_customers', $user_permissions);
?>

<!-- استایل‌های اختصاصی نسخه موبایل و سوئیچ حالت دسکتاپ/موبایل -->
<style>
/* تفکیک واکنش‌گرای صفحه به صورت پیش‌فرض */
@media (max-width: 991.98px) {
    #snapp-desktop-view-container { display: none !important; }
    #snapp-mobile-view-container { display: block !important; }
}
@media (min-width: 992px) {
    #snapp-desktop-view-container { display: block !important; }
    #snapp-mobile-view-container { display: none !important; }
}

/* حالت‌های اجباری انتخابی توسط کاربر (Force View Mode) */
body.snapp-force-desktop #snapp-desktop-view-container { display: block !important; }
body.snapp-force-desktop #snapp-mobile-view-container { display: none !important; }
body.snapp-force-mobile #snapp-desktop-view-container { display: none !important; }
body.snapp-force-mobile #snapp-mobile-view-container { display: block !important; }

/* استایل‌های اختصاصی نسخه موبایل */
.snapp-mobile-app {
    max-width: 600px;
    margin: 0 auto;
    padding-bottom: 70px;
}
.mobile-app-header {
    background: linear-gradient(135deg, #10b981 0%, #059669 100%);
    border-radius: 18px;
    color: white;
    box-shadow: 0 8px 24px rgba(16, 185, 129, 0.22);
}
.mobile-nav-tabs-wrapper {
    position: sticky;
    top: 65px;
    z-index: 1040;
    background: rgba(240, 242, 245, 0.95);
    backdrop-filter: blur(10px);
    padding: 8px 0;
    margin-bottom: 12px;
}
.mobile-nav-tabs {
    display: flex;
    background: #ffffff;
    border-radius: 14px;
    padding: 4px;
    box-shadow: 0 2px 10px rgba(0,0,0,0.05);
    border: 1px solid rgba(0,0,0,0.06);
}
.mobile-nav-tab-btn {
    flex: 1;
    border: none;
    background: transparent;
    padding: 10px 4px;
    border-radius: 10px;
    font-size: 0.82rem;
    font-weight: 700;
    color: #64748b;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    transition: all 0.2s ease;
    text-decoration: none;
}
.mobile-nav-tab-btn.active {
    background: #10b981;
    color: #ffffff !important;
    box-shadow: 0 3px 8px rgba(16, 185, 129, 0.35);
}
.mobile-card {
    background: #ffffff;
    border-radius: 16px;
    border: 1px solid rgba(0,0,0,0.06);
    box-shadow: 0 4px 14px rgba(0,0,0,0.03);
    margin-bottom: 14px;
    overflow: hidden;
}
.mobile-card-header {
    padding: 12px 16px;
    border-bottom: 1px solid #f1f5f9;
    display: flex;
    align-items: center;
    justify-content: space-between;
}
.mobile-card-body {
    padding: 14px 16px;
}
.mobile-code-input {
    font-size: 1.85rem !important;
    letter-spacing: 6px !important;
    font-weight: 800 !important;
    text-align: center !important;
    height: 62px;
    border-radius: 14px !important;
    border: 2px solid #10b981 !important;
    background: #f0fdf4 !important;
    color: #065f46 !important;
}
.mobile-code-input:focus {
    background: #ffffff !important;
    box-shadow: 0 0 0 4px rgba(16, 185, 129, 0.25) !important;
}
.mobile-item-row {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    padding: 10px 12px;
    margin-bottom: 8px;
}
.mobile-call-pill {
    background: #ecfdf5;
    color: #059669;
    border: 1px solid #a7f3d0;
    border-radius: 20px;
    padding: 3px 10px;
    font-size: 0.78rem;
    font-weight: 600;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    gap: 4px;
}
.mobile-call-pill:hover, .mobile-call-pill:focus {
    background: #10b981;
    color: white;
}

/* هایلایت اخطار برای فیلد محدوده آدرس در صورت خالی بودن */
.address-area-highlight {
    border: 3px solid #f59e0b !important;
    background-color: #fffbeb !important;
    font-size: 1.15rem !important;
    font-weight: 700 !important;
    color: #92400e !important;
    box-shadow: 0 0 16px rgba(245, 158, 11, 0.55) !important;
    transition: all 0.25s ease-in-out !important;
}
.address-label-highlight {
    color: #d97706 !important;
    font-size: 1rem !important;
    font-weight: 800 !important;
    transition: all 0.25s ease-in-out !important;
}

/* ======================================================== */
/* استایل‌های جامع ریسپانسیو برای بانک اطلاعات مشتریان CRM     */
/* ======================================================== */
#crm-customers-section {
    width: 100% !important;
    max-width: 100% !important;
    margin-left: 0 !important;
    margin-right: 0 !important;
}

#crm-customers-section > .col-12 {
    padding-left: 0 !important;
    padding-right: 0 !important;
    width: 100% !important;
    max-width: 100% !important;
}

.crm-main-card {
    border-radius: 18px !important;
    overflow: visible !important;
    background: #ffffff !important;
    width: 100% !important;
    max-width: 100% !important;
    box-shadow: 0 4px 20px rgba(0, 0, 0, 0.05) !important;
    border: 1px solid rgba(0, 0, 0, 0.06) !important;
}

.crm-main-card .card-body {
    width: 100% !important;
    max-width: 100% !important;
    overflow: hidden !important;
    padding: 14px 12px !important;
}

@media (min-width: 768px) {
    .crm-main-card .card-body {
        padding: 22px 24px !important;
    }
}

.crm-main-card-header {
    background: #ffffff !important;
    padding: 14px 16px !important;
    border-bottom: 1px solid #f1f5f9 !important;
    display: flex;
    flex-direction: column;
    gap: 12px;
    width: 100% !important;
}

@media (min-width: 992px) {
    .crm-main-card-header {
        flex-direction: row !important;
        align-items: center !important;
        justify-content: space-between !important;
        padding: 18px 24px !important;
        gap: 16px;
    }
}

.crm-header-title-box {
    min-width: 0;
    flex: 1 1 auto;
}

.crm-header-actions-box {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    width: 100%;
}

@media (min-width: 992px) {
    .crm-header-actions-box {
        width: auto !important;
        justify-content: flex-end !important;
        flex: 0 0 auto;
    }
}

.crm-search-input-group {
    flex: 1 1 200px;
    min-width: 180px;
    max-width: 320px;
}

@media (max-width: 767.98px) {
    .crm-search-input-group {
        max-width: 100% !important;
        width: 100% !important;
        flex: 1 1 100% !important;
    }
}

/* جدول ریسپانسیو اختصاصی با اسکرول افقی بسیار روان */
.crm-table-responsive-wrapper {
    width: 100% !important;
    max-width: 100% !important;
    overflow-x: auto !important;
    overflow-y: hidden !important;
    -webkit-overflow-scrolling: touch;
    border: 1px solid #e2e8f0;
    border-radius: 14px;
    background: #ffffff;
    position: relative;
    box-shadow: inset 0 1px 3px rgba(0,0,0,0.02);
    margin-bottom: 14px;
}

/* اسکرول‌بار نرم و مدرن افقی */
.crm-table-responsive-wrapper::-webkit-scrollbar {
    height: 8px;
}
.crm-table-responsive-wrapper::-webkit-scrollbar-track {
    background: #f8fafc;
    border-radius: 10px;
}
.crm-table-responsive-wrapper::-webkit-scrollbar-thumb {
    background: #cbd5e1;
    border-radius: 10px;
}
.crm-table-responsive-wrapper::-webkit-scrollbar-thumb:hover {
    background: #94a3b8;
}

.crm-responsive-table {
    width: 100%;
    table-layout: auto;
    margin-bottom: 0 !important;
    font-size: 0.8rem;
    border-collapse: separate;
    border-spacing: 0;
}

.crm-responsive-table thead th {
    background: #f8fafc !important;
    color: #475569 !important;
    font-weight: 700 !important;
    font-size: 0.76rem !important;
    padding: 9px 6px !important;
    white-space: normal !important;
    line-height: 1.3 !important;
    border-bottom: 2px solid #e2e8f0 !important;
    vertical-align: middle !important;
}

.crm-responsive-table tbody td {
    padding: 7px 6px !important;
    vertical-align: middle !important;
    white-space: normal;
    font-size: 0.79rem;
    border-bottom: 1px solid #f1f5f9 !important;
}

.crm-responsive-table tbody tr:hover td {
    background-color: #f0fdf4 !important;
}

.crm-col-area {
    white-space: normal !important;
    max-width: 145px !important;
    min-width: 85px !important;
    line-height: 1.35 !important;
    font-size: 0.76rem !important;
    word-break: break-word !important;
}

.crm-col-items {
    white-space: normal !important;
    max-width: 170px !important;
    min-width: 110px !important;
    line-height: 1.35 !important;
    font-size: 0.76rem !important;
    text-align: right !important;
    word-break: break-word !important;
}

.crm-badge-wrap {
    white-space: normal !important;
    text-align: right !important;
    line-height: 1.35 !important;
    display: inline-block !important;
    max-width: 100% !important;
    word-break: break-word !important;
}

.crm-mobile-swipe-hint {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    font-size: 0.78rem;
}

.crm-mobile-card {
    width: 100% !important;
    max-width: 100% !important;
    overflow: hidden !important;
    word-break: break-word;
    border-radius: 16px;
    border: 1px solid rgba(0,0,0,0.07);
    box-shadow: 0 4px 12px rgba(0,0,0,0.03);
    background: #ffffff;
    margin-bottom: 14px;
}

#mobile-saved-customers-container {
    width: 100% !important;
    max-width: 100% !important;
    overflow: hidden !important;
}
</style>

<!-- ======================================================== -->
<!-- شروع بخش اختصاصی نسخه موبایل (Mobile View)                -->
<!-- ======================================================== -->
<div id="snapp-mobile-view-container" class="snapp-mobile-app" dir="rtl">
    
    <!-- سربرگ اختصاصی اپلیکیشن موبایل اسنپ -->
    <div class="mobile-app-header p-3 mb-3">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <div class="d-flex align-items-center gap-2">
                <i class="bi bi-bicycle fs-3"></i>
                <div>
                    <h5 class="fw-bold mb-0" style="font-size: 1.05rem;">اسنپ‌شاپ اکسپرس</h5>
                    <small class="opacity-90" style="font-size: 0.72rem;">تحویل آنی کالا و فاکتور به پیک</small>
                </div>
            </div>
            <div class="d-flex align-items-center gap-1">
                <!-- دکمه جابجایی دستی به نمای دسکتاپ -->
                <button type="button" class="btn btn-sm btn-light bg-white text-dark rounded-pill py-1 px-2 border-0 shadow-sm" style="font-size: 0.72rem;" onclick="toggleForceViewMode('desktop')" title="مشاهده نسخه دسکتاپ">
                    <i class="bi bi-display"></i> دسکتاپ
                </button>
                <!-- دکمه تنظیمات / افزودن پنل API در موبایل -->
                <button type="button" class="btn btn-sm btn-light bg-white text-success rounded-circle p-2 border-0 shadow-sm" onclick="openApiPanelModal(currentActivePanelId)" title="تنظیمات پنل API">
                    <i class="bi bi-gear-fill"></i>
                </button>
            </div>
        </div>

        <div class="d-flex justify-content-between align-items-center pt-2 border-top border-white border-opacity-25">
            <!-- دراپ‌داون پنل فعال برای موبایل -->
            <div class="dropdown">
                <button class="btn btn-sm btn-light text-dark fw-bold rounded-pill px-3 shadow-sm dropdown-toggle d-flex align-items-center gap-1" type="button" id="mobilePanelDropdown" data-bs-toggle="dropdown" aria-expanded="false" style="font-size: 0.8rem;">
                    <i class="bi bi-shop text-success"></i>
                    <span id="mobile-current-active-panel-name">پنل اسنپ اصلی</span>
                </button>
                <ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2" id="mobile-panels-dropdown-list" style="border-radius: 14px; min-width: 245px; z-index: 2000;">
                    <li><h6 class="dropdown-header text-muted small">انتخاب پنل کاری اسنپ (API رسمی):</h6></li>
                    <div id="mobile-panels-list-items"></div>
                    <li><hr class="dropdown-divider my-2"></li>
                    <li>
                        <button type="button" class="dropdown-item d-flex align-items-center gap-2 text-success fw-bold py-2 rounded-3" onclick="openNewApiPanelModal()">
                            <i class="bi bi-plus-circle-fill"></i>
                            <span>+ افزودن پنل API مستقل</span>
                        </button>
                    </li>
                </ul>
            </div>

            <!-- نشانگر وضعیت اتصال توکن در موبایل -->
            <div id="mobile-token-status-badge" class="badge bg-white text-dark py-1 px-2 rounded-pill d-flex align-items-center gap-1 shadow-sm" style="font-size: 0.75rem;">
                <span class="spinner-border spinner-border-sm text-success" role="status"></span>
                <span>بررسی اتصال...</span>
            </div>
        </div>
    </div>

    <!-- ناوبری تب‌های موبایل (چند تب مجزا جهت سهولت لمس و کاربری سریع) -->
    <div class="mobile-nav-tabs-wrapper">
        <div class="mobile-nav-tabs">
            <button type="button" class="mobile-nav-tab-btn active" id="tab-btn-handover" onclick="switchMobileTab('handover')">
                <i class="bi bi-qr-code-scan"></i>
                <span>تحویل سفارش</span>
            </button>
            <button type="button" class="mobile-nav-tab-btn" id="tab-btn-orders" onclick="switchMobileTab('orders')">
                <i class="bi bi-list-task"></i>
                <span>سفارش‌ها</span>
                <span id="mobile-express-badge" class="badge bg-danger rounded-pill px-1 small" style="font-size: 0.65rem;">۰</span>
            </button>
            <button type="button" class="mobile-nav-tab-btn" id="tab-btn-warehouse" onclick="switchMobileTab('warehouse')">
                <i class="bi bi-boxes"></i>
                <span>انبار اسنپ</span>
            </button>
            <?php if ($can_view_customers): ?>
            <button type="button" class="mobile-nav-tab-btn" id="tab-btn-crm" onclick="switchMobileTab('crm')">
                <i class="bi bi-people-fill"></i>
                <span>مشتریان CRM</span>
            </button>
            <?php endif; ?>
        </div>
    </div>

    <!-- تب ۱: ثبت تحویل به پیک و استعلام بارکد (Handover Tab) -->
    <div id="mobile-tab-content-handover" class="mobile-tab-pane">
        
        <!-- کارت جستجو و اسکن بارکد در موبایل -->
        <div class="mobile-card">
            <div class="mobile-card-header bg-light bg-opacity-50">
                <span class="fw-bold small text-primary d-flex align-items-center gap-1">
                    <i class="bi bi-upc-scan"></i> استعلام یا اسکن شماره سفارش
                </span>
                <button type="button" class="btn btn-sm btn-link text-muted p-0 text-decoration-none" onclick="clearMobileOrderSearch()" title="پاک کردن فرم">
                    <i class="bi bi-x-circle"></i> پاک‌سازی
                </button>
            </div>
            <div class="mobile-card-body">
                <form id="mobile-order-search-form" onsubmit="searchOrder(event, 'mobile')">
                    <div class="input-group mb-2 shadow-sm rounded-3 overflow-hidden">
                        <span class="input-group-text bg-light border-0"><i class="bi bi-search text-muted"></i></span>
                        <input type="text" id="mobile-order-query-input" class="form-control border-0 bg-light text-center fw-bold" 
                               placeholder="شماره سفارش اسنپ یا بارکد..." autocomplete="off">
                        <button type="submit" class="btn btn-primary px-3 fw-bold" id="mobile-btn-search-order">
                            استعلام
                        </button>
                    </div>
                </form>
                <div class="d-flex justify-content-between align-items-center text-muted small mt-2 px-1">
                    <span><i class="bi bi-info-circle me-1"></i> شماره را اسکن کنید یا از تب «سفارش‌ها» انتخاب فرمایید.</span>
                </div>
            </div>
        </div>

        <!-- پیام‌ها و بازخوردهای استعلام در موبایل -->
        <div id="mobile-search-feedback"></div>

        <!-- حالت انتظار و لودینگ در موبایل -->
        <div id="mobile-order-loading-state" class="mobile-card text-center py-4 d-none">
            <div class="spinner-border text-success mb-2" role="status"></div>
            <div class="fw-bold small text-secondary">در حال دریافت اقلام فاکتور از اسنپ‌شاپ...</div>
        </div>

        <!-- حالت خالی (بدون سفارش انتخابی) در موبایل -->
        <div id="mobile-order-empty-state" class="mobile-card text-center py-4 text-muted">
            <i class="bi bi-box-seam display-4 opacity-40 mb-2 text-secondary d-block"></i>
            <h6 class="fw-bold mb-1">هنوز سفارشی انتخاب نشده است</h6>
            <p class="small text-secondary mb-3">شماره سفارش را اسکن کنید یا از لیست سفارش‌ها انتخاب نمایید.</p>
            <button type="button" class="btn btn-outline-primary btn-sm rounded-pill px-3" onclick="switchMobileTab('orders')">
                <i class="bi bi-list-task"></i> رفتن به لیست سفارش‌های امروز
            </button>
        </div>

        <!-- کارت جزئیات سفارش بارگذاری شده در موبایل -->
        <div id="mobile-order-details-content" class="d-none">
            
            <!-- خلاصه متادیتای سفارش در موبایل -->
            <div class="mobile-card">
                <div class="mobile-card-header bg-success bg-opacity-10 border-success border-opacity-25">
                    <div>
                        <span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1 rounded-pill" id="mobile-detail-order-status">
                            آماده تحویل
                        </span>
                    </div>
                    <small class="text-muted font-monospace" id="mobile-batch-token-display">-</small>
                </div>
                <div class="mobile-card-body">
                    <div class="d-flex justify-content-between align-items-center mb-2 pb-2 border-bottom">
                        <span class="text-muted small">شماره سفارش:</span>
                        <span class="fw-bold fs-6 text-primary font-monospace" id="mobile-detail-order-number">-</span>
                    </div>
                    <div class="d-flex justify-content-between align-items-center mb-2 pb-2 border-bottom">
                        <span class="text-muted small">نام گیرنده:</span>
                        <span class="fw-bold text-dark" id="mobile-detail-customer-name">-</span>
                    </div>
                    <div class="d-flex justify-content-between align-items-center mb-2 pb-2 border-bottom">
                        <span class="text-muted small">تعداد اقلام فاکتور:</span>
                        <span class="badge bg-primary rounded-pill px-2 py-1" id="mobile-detail-items-count">۰ قلم</span>
                    </div>
                    <div class="d-flex justify-content-between align-items-center" id="mobile-biker-row">
                        <span class="text-muted small">مشخصات پیک:</span>
                        <span id="mobile-detail-biker-info" class="small">-</span>
                    </div>
                </div>
            </div>

            <!-- محتویات بسته فاکتور در موبایل -->
            <div class="mobile-card">
                <div class="mobile-card-header bg-light">
                    <span class="fw-bold small text-dark d-flex align-items-center gap-1">
                        <i class="bi bi-bag-check-fill text-primary"></i> اقلام قابل تحویل در بسته
                    </span>
                    <span class="badge bg-secondary-subtle text-secondary small" id="mobile-items-badge-counter">فاکتور</span>
                </div>
                <div class="mobile-card-body p-2" id="mobile-order-items-container">
                    <!-- اقلام کالا به صورت کارت‌های لمسی به اینجا تزریق می‌شوند -->
                </div>
            </div>

            <!-- فرم ثبت کد تحویل به پیک در موبایل -->
            <div id="mobile-handover-action-box" class="mobile-card border-success border-2 shadow-sm">
                <div class="mobile-card-header bg-success text-white py-2">
                    <span class="fw-bold small d-flex align-items-center gap-2">
                        <i class="bi bi-key-fill text-warning fs-6"></i> ثبت کد تحویل پیک (POP)
                    </span>
                    <span class="badge bg-white text-success small">الزامی</span>
                </div>
                <div class="mobile-card-body">
                    <form id="mobile-verify-form" onsubmit="submitDeliveryCode(event, true)">
                        
                        <!-- کد تحویل پیک ۶ رقمی -->
                        <div class="mb-3 text-center">
                            <label class="form-label fw-bold text-dark small mb-1">
                                کد ۶ رقمی اعلامی از جانب پیک اسنپ:
                            </label>
                            <input type="text" id="mobile-delivery-code-input" class="form-control mobile-code-input" 
                                   placeholder="------" maxlength="10" inputmode="numeric" required>
                        </div>

                        <!-- شماره تماس مشتری -->
                        <div class="mb-2">
                            <label class="form-label fw-bold small text-secondary mb-1">
                                <i class="bi bi-telephone-fill text-primary"></i> موبایل مشتری (دریافت از پیک): <span class="text-danger fw-bold">*</span>
                            </label>
                            <input type="tel" id="mobile-customer-phone-input" class="form-control form-control-sm text-center font-monospace rounded-3" 
                                   placeholder="0912..." maxlength="15" inputmode="tel" required>
                        </div>

                        <!-- محله و آدرس -->
                        <div class="mb-2">
                            <label id="mobile-address-area-label" class="form-label fw-bold small text-secondary mb-1">
                                <i class="bi bi-geo-alt-fill text-danger"></i> محدوده محله مقصد:
                            </label>
                            <input type="text" id="mobile-address-area-input" class="form-control form-control-sm rounded-3" 
                                   placeholder="مثال: صادقیه، سعادت‌آباد...">
                        </div>

                        <!-- یادداشت دلخواه -->
                        <div class="mb-3">
                            <label class="form-label fw-bold small text-secondary mb-1">
                                <i class="bi bi-chat-left-text text-muted"></i> یادداشت:
                            </label>
                            <input type="text" id="mobile-notes-input" class="form-control form-control-sm rounded-3" 
                                   placeholder="واحد، نکته خاص و...">
                        </div>

                        <!-- دکمه تایید نهایی در موبایل -->
                        <button type="submit" id="mobile-btn-verify-submit" class="btn btn-success btn-lg w-100 py-3 fw-bold rounded-3 shadow-sm d-flex align-items-center justify-content-center gap-2">
                            <i class="bi bi-check-circle-fill fs-5"></i>
                            <span>تایید تحویل به پیک</span>
                        </button>
                    </form>
                </div>
            </div>

        </div>

    </div>

    <!-- تب ۲: لیست سفارش‌های اکسپرس اخیر اسنپ (Orders Tab) -->
    <div id="mobile-tab-content-orders" class="mobile-tab-pane d-none">
        
        <div class="d-flex justify-content-between align-items-center mb-2 px-1">
            <div>
                <h6 class="fw-bold mb-0 text-dark">سفارش‌های اکسپرس اسنپ</h6>
                <small class="text-muted" id="mobile-express-count-text">در حال بارگذاری...</small>
            </div>
            <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3 shadow-sm" onclick="loadExpressOrdersList()">
                <i class="bi bi-arrow-clockwise"></i> به‌روزرسانی
            </button>
        </div>

        <!-- فیلتر وضعیت سفارش‌ها در موبایل -->
        <div class="d-flex gap-1 overflow-auto pb-2 mb-2" style="scrollbar-width: none;">
            <button type="button" class="btn btn-sm btn-primary rounded-pill px-3 text-nowrap express-status-pill" data-status="all" onclick="setExpressStatusFilter('all')">همه</button>
            <button type="button" class="btn btn-sm btn-outline-warning text-dark rounded-pill px-3 text-nowrap express-status-pill" data-status="pending" onclick="setExpressStatusFilter('pending')">در انتظار تایید</button>
            <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3 text-nowrap express-status-pill" data-status="approved" onclick="setExpressStatusFilter('approved')">آماده تحویل به پیک</button>
            <button type="button" class="btn btn-sm btn-outline-success rounded-pill px-3 text-nowrap express-status-pill" data-status="delivered" onclick="setExpressStatusFilter('delivered')">تحویل شده</button>
        </div>

        <!-- فیلتر جستجوی محلی سفارش‌ها در موبایل -->
        <div class="input-group input-group-sm mb-3 shadow-sm rounded-3 overflow-hidden">
            <span class="input-group-text bg-white border-0"><i class="bi bi-search text-muted"></i></span>
            <input type="text" id="mobile-express-search-filter" class="form-control border-0 bg-white" 
                   placeholder="فیلتر سفارش بر اساس نام یا شماره..." onkeyup="filterMobileExpressCards()">
        </div>

        <!-- لیست کارت‌های سفارش اکسپرس در موبایل -->
        <div id="mobile-express-orders-container">
            <div class="text-center py-4 text-muted">
                <div class="spinner-border spinner-border-sm text-primary mb-2" role="status"></div>
                <div>در حال دریافت سفارش‌های اکسپرس...</div>
            </div>
        </div>

    </div>

    <?php if ($can_view_customers): ?>
    <!-- تب ۳: باشگاه مشتریان و سفارش‌های ثبت‌شده (CRM Tab) -->
    <div id="mobile-tab-content-crm" class="mobile-tab-pane d-none">
        
        <div class="d-flex justify-content-between align-items-center mb-3 px-1">
            <div class="min-w-0">
                <h6 class="fw-bold mb-1 text-success d-flex align-items-center gap-1" style="font-size: 0.95rem;">
                    <i class="bi bi-people-fill"></i>
                    <span>بانک اطلاعات مشتریان اسنپ‌شاپ (CRM یکپارچه)</span>
                </h6>
                <small class="text-muted" id="mobile-customers-total-count-text">تعداد کل سفارشات: ۰</small>
            </div>
            <div class="d-flex align-items-center gap-1">
                <a href="crm_action.php?action=export_csv&channel=snapp_shop" class="btn btn-sm btn-outline-success rounded-pill px-2 shadow-sm" title="دانلود اکسل">
                    <i class="bi bi-file-earmark-excel"></i>
                </a>
                <a href="crm.php" class="btn btn-sm btn-outline-primary rounded-pill px-2 shadow-sm" title="CRM جامع">
                    <i class="bi bi-box-arrow-up-right"></i>
                </a>
                <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-2 shadow-sm" onclick="loadSavedCustomersList(1)" title="تازه‌سازی">
                    <i class="bi bi-arrow-clockwise"></i>
                </button>
            </div>
        </div>

        <!-- جستجو در CRM برای موبایل -->
        <div class="input-group input-group-sm mb-3 shadow-sm rounded-3 overflow-hidden">
            <input type="text" id="mobile-customer-search-input" class="form-control border-0 bg-white" 
                   placeholder="جستجوی نام، تلفن یا محله..." onkeyup="if(event.key==='Enter') loadSavedCustomersList(1)">
            <button class="btn btn-success border-0 px-3" onclick="loadSavedCustomersList(1)">
                <i class="bi bi-search"></i>
            </button>
        </div>

        <!-- لیست کارت‌های مشتریان در موبایل -->
        <div id="mobile-saved-customers-container">
            <div class="text-center py-4 text-muted">
                <div class="spinner-border spinner-border-sm text-success mb-2" role="status"></div>
                <div>در حال بارگذاری اطلاعات مشتریان...</div>
            </div>
        </div>

        <!-- صفحه‌بندی اختصاصی موبایل برای CRM -->
        <div class="d-flex justify-content-center align-items-center gap-1 flex-wrap mt-3" id="mobile-customers-pagination-wrapper">
            <ul class="pagination pagination-sm mb-0 flex-wrap justify-content-center" id="mobile-customers-pagination"></ul>
        </div>

    </div>
    <?php endif; ?>

    <!-- تب ۴: تحویل به انبار اسنپ در موبایل -->
    <div id="mobile-tab-content-warehouse" class="mobile-tab-pane d-none">
        <div class="mobile-card">
            <div class="mobile-card-body text-center py-4">
                <i class="bi bi-boxes text-success display-5 d-block mb-2"></i>
                <h6 class="fw-bold mb-1">مدیریت تحویل به انبار و چاپ لیبل</h6>
                <p class="small text-muted mb-3">برای مشاهده جدول تعهدات، ثبت RTS و چاپ بارکد لیبل‌ها وارد نمای کامل تحویل به انبار شوید.</p>
                <button type="button" class="btn btn-success rounded-pill px-4 fw-bold" onclick="toggleForceViewMode('desktop'); switchDesktopTab('warehouse');">
                    <i class="bi bi-box-arrow-in-left"></i> باز کردن بخش تحویل به انبار
                </button>
            </div>
        </div>
    </div>

</div>
<!-- ======================================================== -->
<!-- پایان بخش اختصاصی نسخه موبایل (Mobile View)                -->
<!-- ======================================================== -->


<!-- ======================================================== -->
<!-- شروع بخش نسخه دسکتاپ اصلی اسنپ‌شاپ (Desktop View)          -->
<!-- ======================================================== -->
<div id="snapp-desktop-view-container" class="container-fluid px-3 px-md-4 py-3" style="max-width: 1400px;" dir="rtl">
    
    <!-- Top Header -->
    <div class="card mb-4 border-0 shadow-sm" style="border-radius: 16px; background: linear-gradient(135deg, #10b981 0%, #059669 100%); color: white; position: relative; z-index: 1050; overflow: visible;">
        <div class="card-body p-4 d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3" style="overflow: visible;">
            <div>
                <div class="d-flex align-items-center gap-2 mb-1">
                    <i class="bi bi-bicycle fs-2"></i>
                    <h3 class="fw-bold mb-0" style="font-family: inherit;">تحویل سفارشات اکسپرس اسنپ‌شاپ</h3>
                </div>
                <p class="mb-0 opacity-90 small">
                    استعلام اقلام، بررسی فاکتور و ثبت آنی کد تحویل پیک (POP) بدون نیاز به ورود به پنل وب اسنپ.
                </p>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2" style="position: relative; z-index: 1055;">
                <!-- دکمه جابجایی دستی به نمای موبایل -->
                <button type="button" class="btn btn-outline-light rounded-pill px-3 shadow-sm d-flex align-items-center gap-1" onclick="toggleForceViewMode('mobile')" title="مشاهده نسخه موبایل">
                    <i class="bi bi-phone"></i>
                    <span>نسخه موبایل</span>
                </button>

                <!-- Multi-Panel Selector Dropdown -->
                <div class="dropdown" style="position: relative; z-index: 1060;">
                    <button class="btn btn-light text-dark fw-bold rounded-pill px-3 shadow-sm dropdown-toggle d-flex align-items-center gap-2" type="button" id="panelSelectDropdown" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="bi bi-shop text-success"></i>
                        <span id="current-active-panel-name">پنل اسنپ اصلی</span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2" id="panels-dropdown-list" style="border-radius: 14px; min-width: 270px; z-index: 2000; box-shadow: 0 10px 30px rgba(0,0,0,0.18) !important;">
                        <li><h6 class="dropdown-header text-muted small">انتخاب پنل کاری اسنپ (API اتوماسیون):</h6></li>
                        <div id="panels-list-items"></div>
                        <li><hr class="dropdown-divider my-2"></li>
                        <li>
                            <button type="button" class="dropdown-item d-flex align-items-center gap-2 text-success fw-bold py-2 rounded-3" onclick="openNewApiPanelModal()">
                                <i class="bi bi-plus-circle-fill"></i>
                                <span>+ افزودن پنل API مستقل</span>
                            </button>
                        </li>
                    </ul>
                </div>

                <!-- Status Badge -->
                <div id="token-status-badge" class="badge bg-white text-dark py-2 px-3 rounded-pill d-flex align-items-center gap-2 shadow-sm">
                    <span class="spinner-border spinner-border-sm text-success" role="status"></span>
                    <span>در حال بررسی اتصال API...</span>
                </div>
                <!-- Standalone API Panel Settings Button -->
                <button type="button" onclick="openApiPanelModal(currentActivePanelId)" class="btn btn-light text-success fw-bold rounded-pill px-3 shadow-sm d-flex align-items-center gap-1" title="مدیریت مستقل پنل‌های API (سازگار با هاست مجزا بدون دسترسی SQL به ووکامرس)">
                    <i class="bi bi-gear-fill"></i>
                    <span>تنظیمات پنل API</span>
                </button>
            </div>
        </div>
    </div>

    <!-- Desktop Main Tabs Navigation -->
    <ul class="nav nav-pills bg-white p-2 rounded-4 shadow-sm mb-4 gap-2" id="snapp-desktop-tabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button type="button" class="nav-link active fw-bold rounded-pill px-4 d-flex align-items-center gap-2" id="desktop-tab-btn-express" onclick="switchDesktopTab('express')">
                <i class="bi bi-bicycle"></i>
                <span>سفارش‌های اکسپرس</span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button type="button" class="nav-link fw-bold rounded-pill px-4 d-flex align-items-center gap-2" id="desktop-tab-btn-warehouse" onclick="switchDesktopTab('warehouse')">
                <i class="bi bi-boxes"></i>
                <span>تحویل به انبار (Normal)</span>
            </button>
        </li>
        <?php if ($can_view_customers): ?>
        <li class="nav-item" role="presentation">
            <button type="button" class="nav-link fw-bold rounded-pill px-4 d-flex align-items-center gap-2" id="desktop-tab-btn-crm" onclick="switchDesktopTab('crm')">
                <i class="bi bi-people-fill"></i>
                <span>بانک مشتریان (CRM)</span>
            </button>
        </li>
        <?php endif; ?>
    </ul>

    <!-- Desktop Tab 1: Express Orders -->
    <div id="desktop-pane-express" class="desktop-tab-pane">

    <!-- Main Grid -->
    <div class="row g-4">
        
        <!-- Left / Top Column: Fast Handover Box -->
        <div class="col-lg-5 col-xl-4">
            <div class="card border-0 shadow-sm h-100" style="border-radius: 16px;">
                <div class="card-header bg-transparent border-0 pt-4 px-4 pb-2">
                    <h5 class="fw-bold d-flex align-items-center gap-2 mb-0 text-primary">
                        <i class="bi bi-qr-code-scan"></i>
                        <span>ثبت تحویل به پیک</span>
                    </h5>
                    <small class="text-muted">شماره سفارش را اسکن یا وارد کنید</small>
                </div>
                <div class="card-body p-4">
                    
                    <!-- Search / Scan Form -->
                    <form id="order-search-form" onsubmit="searchOrder(event)" class="mb-4">
                        <label class="form-label fw-bold small text-secondary">شماره سفارش یا بارکد مرسوله:</label>
                        <div class="input-group input-group-lg shadow-sm" style="border-radius: 12px; overflow: hidden;">
                            <span class="input-group-text bg-light border-0"><i class="bi bi-upc-scan text-muted"></i></span>
                            <input type="text" id="order-query-input" class="form-control border-0 bg-light text-center fw-bold" 
                                   placeholder="مثال: 1580881612" autofocus required autocomplete="off">
                            <button type="submit" class="btn btn-primary px-3" id="btn-search-order">
                                <i class="bi bi-search"></i> استعلام
                            </button>
                        </div>
                    </form>

                    <!-- Handover Verification Box (Visible when order is loaded) -->
                    <div id="handover-action-box" class="p-3 border rounded-3 bg-light d-none">
                        <div class="d-flex align-items-center justify-content-between mb-3">
                            <span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1 rounded-pill">
                                <i class="bi bi-check2-circle"></i> مرسوله آماده تحویل
                            </span>
                            <small class="text-muted" id="batch-token-display"></small>
                        </div>

                        <form id="verify-form" onsubmit="submitDeliveryCode(event)">
                            
                            <!-- Delivery Code (Required) -->
                            <div class="mb-3">
                                <label class="form-label fw-bold text-dark mb-1">
                                    <i class="bi bi-key-fill text-warning"></i> کد تحویل اعلامی پیک (۶ رقم): <span class="text-danger">*</span>
                                </label>
                                <input type="text" id="delivery-code-input" class="form-control form-control-lg text-center fw-bold" 
                                       placeholder="مثال: 771592" maxlength="10" 
                                       style="font-size: 1.6rem; letter-spacing: 4px; border: 2px solid #10b981; border-radius: 12px;" required>
                            </div>

                            <!-- Customer Phone (From Courier) -->
                            <div class="mb-3">
                                <label class="form-label fw-bold small text-secondary mb-1">
                                    <i class="bi bi-telephone-fill text-primary"></i> شماره موبایل مشتری (دریافت از پیک): <span class="text-danger fw-bold">*</span>
                                </label>
                                <input type="tel" id="customer-phone-input" class="form-control text-center font-monospace" 
                                       placeholder="مثال: 09123456789" maxlength="15" style="border-radius: 10px;" required>
                            </div>

                            <!-- Address Area / Neighborhood (From Courier) -->
                            <div class="mb-3">
                                <label id="address-area-label" class="form-label fw-bold small text-secondary mb-1">
                                    <i class="bi bi-geo-alt-fill text-danger"></i> محدوده آدرس / محله مقصد:
                                </label>
                                <input type="text" id="address-area-input" class="form-control" 
                                       placeholder="مثال: سعادت‌آباد، صادقیه، پیروزی..." style="border-radius: 10px;">
                            </div>

                            <!-- Optional Notes -->
                            <div class="mb-3">
                                <label class="form-label fw-bold small text-secondary mb-1">
                                    <i class="bi bi-chat-left-text text-muted"></i> یادداشت / توضیحات:
                                </label>
                                <input type="text" id="notes-input" class="form-control form-control-sm" 
                                       placeholder="پلاک، واحد، نکته خاص..." style="border-radius: 8px;">
                            </div>
                            
                            <button type="submit" id="btn-verify-submit" class="btn btn-success btn-lg w-100 py-3 fw-bold shadow-sm d-flex align-items-center justify-content-center gap-2" style="border-radius: 12px;">
                                <i class="bi bi-check-circle-fill fs-5"></i>
                                <span>تایید تحویل و ثبت اطلاعات مشتری</span>
                            </button>
                        </form>
                    </div>

                    <!-- Quick Helper Alerts -->
                    <div id="search-feedback" class="mt-3"></div>

                </div>
            </div>
        </div>

        <!-- Right / Bottom Column: Order Details & Invoice Items Preview -->
        <div class="col-lg-7 col-xl-8">
            <div class="card border-0 shadow-sm h-100" style="border-radius: 16px;">
                <div class="card-header bg-transparent border-0 pt-4 px-4 pb-2 d-flex justify-content-between align-items-center">
                    <div>
                        <h5 class="fw-bold d-flex align-items-center gap-2 mb-0">
                            <i class="bi bi-receipt-cutoff text-success"></i>
                            <span>جزئیات و محتویات بسته (فاکتور)</span>
                        </h5>
                        <small class="text-muted">اقلام داخل بسته را قبل از تحویل به پیک تطبیق دهید</small>
                    </div>
                    <button class="btn btn-sm btn-outline-secondary rounded-pill px-3" onclick="refreshActiveBatches()">
                        <i class="bi bi-arrow-clockwise"></i> به‌روزرسانی لیست
                    </button>
                </div>
                
                <div class="card-body p-4">
                    
                    <!-- Empty Initial State -->
                    <div id="order-empty-state" class="text-center py-5 text-muted">
                        <i class="bi bi-box-seam display-3 opacity-50 mb-3 text-secondary d-block"></i>
                        <h6 class="fw-bold">هنوز سفارشی انتخاب نشده است</h6>
                        <p class="small text-secondary mb-0">شماره سفارش را در باکس سمت راست اسکن کنید یا از لیست زیر انتخاب فرمایید.</p>
                    </div>

                    <!-- Loading State -->
                    <div id="order-loading-state" class="text-center py-5 d-none">
                        <div class="spinner-border text-success mb-3" role="status"></div>
                        <h6 class="fw-bold text-secondary">در حال دریافت اطلاعات فاکتور از اسنپ‌شاپ...</h6>
                    </div>

                    <!-- Order Details Content -->
                    <div id="order-details-content" class="d-none">
                        
                        <!-- Order Meta Header -->
                        <div class="row g-3 mb-4 bg-light p-3 rounded-3 border">
                            <div class="col-sm-6 col-md-3">
                                <small class="text-muted d-block">شماره سفارش:</small>
                                <span class="fw-bold text-dark fs-6" id="detail-order-number">-</span>
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <small class="text-muted d-block">نام مشتری / گیرنده:</small>
                                <span class="fw-bold text-dark fs-6" id="detail-customer-name">-</span>
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <small class="text-muted d-block">وضعیت ارسال:</small>
                                <span class="badge bg-primary rounded-pill" id="detail-order-status">-</span>
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <small class="text-muted d-block">تعداد کل اقلام:</small>
                                <span class="fw-bold text-success fs-6" id="detail-items-count">۰ عدد</span>
                            </div>
                        </div>

                        <!-- Items Table -->
                        <h6 class="fw-bold mb-3 d-flex align-items-center gap-2">
                            <i class="bi bi-bag-check-fill text-primary"></i>
                            <span>اقلام قابل تحویل در این مرسوله:</span>
                        </h6>
                        <div class="table-responsive border rounded-3 overflow-hidden mb-3">
                            <table class="table table-hover align-middle mb-0 text-center" style="font-size: 0.92rem;">
                                <thead class="table-light">
                                    <tr>
                                        <th class="text-end ps-3">نام و مشخصات کالا</th>
                                        <th>تنوع / رنگ / سایز</th>
                                        <th>کد محصول (SKU)</th>
                                        <th>تعداد</th>
                                        <th class="text-start pe-3">قیمت واحد</th>
                                    </tr>
                                </thead>
                                <tbody id="order-items-tbody">
                                    <!-- Dynamic Items -->
                                </tbody>
                            </table>
                        </div>

                        <!-- Raw JSON Data (Collapsible for Debugging) -->
                        <div class="mt-3">
                            <a class="small text-muted text-decoration-none" data-bs-toggle="collapse" href="#rawJsonCollapse" role="button">
                                <i class="bi bi-code-slash"></i> مشاهده دیتای خام سرور
                            </a>
                            <div class="collapse mt-2" id="rawJsonCollapse">
                                <pre id="raw-json-viewer" class="p-3 bg-dark text-light rounded small mb-0" style="max-height: 250px; overflow-y: auto; direction: ltr; text-align: left;"></pre>
                            </div>
                        </div>

                    </div>

                </div>
            </div>
        </div>

    </div>

    <!-- Live Express Orders Table Section -->
    <div class="row mt-4">
        <div class="col-12">
            <div class="card border-0 shadow-sm" style="border-radius: 16px;">
                <div class="card-header bg-transparent border-0 pt-4 px-4 pb-2 d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
                    <div>
                        <h5 class="fw-bold d-flex align-items-center gap-2 mb-0">
                            <i class="bi bi-list-stars text-primary"></i>
                            <span>لیست آخرین سفارش‌های اکسپرس اسنپ‌شاپ</span>
                        </h5>
                        <small class="text-muted">مشاهده وضعیت، مشخصات پیک و انتخاب سریع برای تحویل کالا</small>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <div class="btn-group btn-group-sm" role="group" aria-label="فیلتر وضعیت سفارش‌ها">
                            <button type="button" class="btn btn-primary express-status-pill" data-status="all" onclick="setExpressStatusFilter('all')">همه</button>
                            <button type="button" class="btn btn-outline-warning text-dark express-status-pill" data-status="pending" onclick="setExpressStatusFilter('pending')">در انتظار تایید</button>
                            <button type="button" class="btn btn-outline-primary express-status-pill" data-status="approved" onclick="setExpressStatusFilter('approved')">آماده تحویل به پیک</button>
                            <button type="button" class="btn btn-outline-success express-status-pill" data-status="delivered" onclick="setExpressStatusFilter('delivered')">تحویل شده</button>
                        </div>
                        <span id="express-orders-count-badge" class="badge bg-secondary-subtle text-secondary border px-3 py-2 rounded-pill">
                            ۰ سفارش
                        </span>
                        <button class="btn btn-sm btn-outline-primary rounded-pill px-3" onclick="loadExpressOrdersList()">
                            <i class="bi bi-arrow-clockwise"></i> به‌روزرسانی لیست
                        </button>
                    </div>
                </div>

                <div class="card-body p-4">
                    <div class="table-responsive border rounded-3 overflow-hidden">
                        <table class="table table-hover align-middle mb-0 text-center" style="font-size: 0.9rem;">
                            <thead class="table-light">
                                <tr>
                                    <th>#</th>
                                    <th>شماره سفارش اسنپ</th>
                                    <th>شماره سفارش پیک (رهگیری)</th>
                                    <th>نام مشتری</th>
                                    <th>مشخصات پیک اسنپ</th>
                                    <th>مبلغ کل</th>
                                    <th>وضعیت سفارش</th>
                                    <th>زمان تحویل</th>
                                    <th>عملیات</th>
                                </tr>
                            </thead>
                            <tbody id="express-orders-tbody">
                                <tr>
                                    <td colspan="9" class="py-4 text-center text-muted">
                                        <div class="spinner-border spinner-border-sm text-primary me-1" role="status"></div>
                                        در حال دریافت لیست سفارش‌های اکسپرس از اسنپ‌شاپ...
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    </div>
    <!-- End Desktop Tab 1: Express Orders -->

    <!-- Desktop Tab 2: Warehouse Normal Orders -->
    <div id="desktop-pane-warehouse" class="desktop-tab-pane d-none">
        <?php include __DIR__ . '/snapp_warehouse_tab.php'; ?>
    </div>

    <?php if ($can_view_customers): ?>
    <!-- Desktop Tab 3: CRM Saved Customers Database Section -->
    <div id="desktop-pane-crm" class="desktop-tab-pane d-none">
    <div class="row mt-2 mb-4" id="crm-customers-section">
        <div class="col-12">
            <div class="card border-0 shadow-sm crm-main-card">
                <div class="card-header crm-main-card-header">
                    <div class="crm-header-title-box">
                        <h5 class="fw-bold d-flex align-items-center gap-2 mb-1 text-success">
                            <i class="bi bi-people-fill fs-5"></i>
                            <span>بانک اطلاعات مشتریان اسنپ‌شاپ (CRM یکپارچه)</span>
                        </h5>
                        <small class="text-muted d-block">ثبت‌شده از کد تحویل پیک — شناسه پنل در هر ردیف نمایش داده می‌شود</small>
                    </div>
                    <div class="crm-header-actions-box">
                        <!-- Search Box -->
                        <div class="input-group input-group-sm crm-search-input-group">
                            <input type="text" id="customer-search-input" class="form-control" placeholder="جستجوی نام، تلفن، محله..." onkeyup="if(event.key==='Enter') loadSavedCustomersList(1)">
                            <button class="btn btn-outline-secondary" onclick="loadSavedCustomersList(1)" title="جستجو"><i class="bi bi-search"></i></button>
                        </div>
                        <!-- Action Buttons -->
                        <div class="d-flex align-items-center gap-1 flex-wrap">
                            <!-- انتخاب ستون‌های نمایشی جدول -->
                            <div class="dropdown">
                                <button class="btn btn-sm btn-outline-dark rounded-pill px-3 dropdown-toggle d-inline-flex align-items-center gap-1"
                                        type="button" id="crmColumnsDropdownBtn" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"
                                        title="انتخاب ستون‌های جدول">
                                    <i class="bi bi-layout-three-columns"></i>
                                    <span>ستون‌ها</span>
                                    <span class="badge bg-secondary-subtle text-dark rounded-pill" id="crm-visible-cols-badge"></span>
                                </button>
                                <div class="dropdown-menu dropdown-menu-end shadow-lg border-0 p-3" style="min-width: 250px; border-radius: 14px; z-index: 2050;" dir="rtl">
                                    <div class="d-flex justify-content-between align-items-center mb-2 pb-2 border-bottom">
                                        <span class="fw-bold small text-dark"><i class="bi bi-ui-checks-grid text-success me-1"></i> ستون‌های جدول CRM</span>
                                        <div class="btn-group btn-group-sm" role="group">
                                            <button type="button" class="btn btn-outline-secondary py-0 px-2" style="font-size: 0.72rem;" onclick="setCrmColumnsPreset('compact')" title="نمایش خلاصه و ساده">ساده</button>
                                            <button type="button" class="btn btn-outline-secondary py-0 px-2" style="font-size: 0.72rem;" onclick="setCrmColumnsPreset('all')" title="نمایش تمام ستون‌ها">همه</button>
                                        </div>
                                    </div>
                                    <div id="crm-columns-checklist" class="d-flex flex-column gap-1"></div>
                                </div>
                            </div>
                            <a href="crm_action.php?action=export_csv&channel=snapp_shop" class="btn btn-sm btn-success rounded-pill px-3 shadow-sm d-inline-flex align-items-center gap-1" title="دانلود اکسل مشتریان">
                                <i class="bi bi-file-earmark-excel-fill"></i>
                                <span>دانلود اکسل</span>
                            </a>
                            <a href="crm.php" class="btn btn-sm btn-outline-primary rounded-pill px-3 d-inline-flex align-items-center gap-1" title="ورود به CRM کامل">
                                <i class="bi bi-box-arrow-up-right"></i>
                                <span>CRM کامل</span>
                            </a>
                            <button class="btn btn-sm btn-outline-secondary rounded-pill px-2" onclick="loadSavedCustomersList(1)" title="تازه‌سازی">
                                <i class="bi bi-arrow-clockwise"></i>
                            </button>
                        </div>
                    </div>
                </div>

                <style id="crm-column-visibility-style"></style>
                <div class="card-body p-3 p-md-4">
                    <!-- راهنمای اسکرول در صفحات کوچک/موبایل -->
                    <div class="d-flex d-xl-none align-items-center justify-content-between p-2 px-3 mb-2 rounded-3 crm-mobile-swipe-hint">
                        <span class="d-flex align-items-center gap-1 small text-muted">
                            <i class="bi bi-arrows-expand text-success"></i>
                            <span>برای مشاهده تمام ستون‌ها (تلفن، محله، اقلام، دکمه ویرایش)، جدول را به چپ و راست بکشید.</span>
                        </span>
                        <span class="badge bg-light text-dark border small font-monospace">↔️ اسکرول افقی</span>
                    </div>

                    <!-- Responsive Table Wrapper -->
                    <div class="crm-table-responsive-wrapper">
                        <table id="crm-customers-table" class="table table-hover align-middle mb-0 text-center crm-responsive-table">
                            <thead class="table-light">
                                <tr>
                                    <th data-crm-col="row_index" style="width: 38px;">#</th>
                                    <th data-crm-col="order_number">شماره سفارش</th>
                                    <th data-crm-col="customer_name">نام خریدار</th>
                                    <th data-crm-col="customer_phone">شماره موبایل مشتری</th>
                                    <th data-crm-col="address_area">محدوده آدرس / محله</th>
                                    <th data-crm-col="biker_info">نام و شماره پیک</th>
                                    <?php if ($can_view_prices): ?>
                                    <th data-crm-col="total_price">مبلغ فاکتور</th>
                                    <?php endif; ?>
                                    <th data-crm-col="items_summary">اقلام سفارش</th>
                                    <th data-crm-col="panel_label">پنل اسنپ</th>
                                    <th data-crm-col="created_at">تاریخ ثبت</th>
                                    <th data-crm-col="actions">عملیات</th>
                                </tr>
                            </thead>
                            <tbody id="saved-customers-tbody">
                                <tr>
                                    <td colspan="<?= $can_view_prices ? 11 : 10 ?>" class="py-4 text-center text-muted">
                                        <div class="spinner-border spinner-border-sm text-success me-1" role="status"></div>
                                        در حال بارگذاری بانک اطلاعات مشتریان...
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- CRM Pagination -->
                    <div class="d-flex flex-column flex-sm-row justify-content-between align-items-center gap-2 mt-3 pt-2 border-top" id="customers-pagination-wrapper">
                        <small class="text-muted" id="customers-total-count-text">تعداد کل سفارشات: ۰</small>
                        <ul class="pagination pagination-sm mb-0 flex-wrap justify-content-center" id="customers-pagination"></ul>
                    </div>
                </div>
            </div>
        </div>
    </div>
    </div>
    <?php endif; ?>

</div>
<!-- ======================================================== -->
<!-- پایان بخش نسخه دسکتاپ اصلی اسنپ‌شاپ (Desktop View)          -->
<!-- ======================================================== -->

<!-- Modal مدیریت مستقل پنل‌های API اتوماسیون (بدون نیاز به دسترسی SQL ووکامرس) -->
<div class="modal fade" id="apiPanelModal" tabindex="-1" aria-labelledby="apiPanelModalLabel" aria-hidden="true" dir="rtl">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 18px; overflow: hidden;">
            <div class="modal-header bg-light border-0 py-3 px-4">
                <h5 class="modal-title fw-bold text-dark d-flex align-items-center gap-2 mb-0" id="apiPanelModalLabel">
                    <i class="bi bi-plug-fill text-success fs-5"></i>
                    <span>تنظیمات پنل API اتوماسیون اسنپ‌شاپ</span>
                </h5>
                <button type="button" class="btn-close ms-0 me-auto" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>
            <div class="modal-body p-4">
                <div id="api-panel-sync-note" class="alert alert-info py-2 px-3 small rounded-3 mb-3 d-none"></div>

                <form id="api-panel-form" onsubmit="saveApiPanelSettings(event)">
                    <input type="hidden" id="api-panel-id" value="">

                    <div class="mb-3">
                        <label class="form-label fw-bold small text-secondary">نام نمایشی فروشگاه / پنل: <span class="text-danger">*</span></label>
                        <input type="text" id="api-panel-label" class="form-control rounded-3" placeholder="مثال: ویانزا، نصر..." required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small text-secondary">کد فروشنده (`Vendor ID` / `seller_code`): <span class="text-danger">*</span></label>
                        <input type="text" id="api-panel-seller-code" class="form-control font-monospace rounded-3" dir="ltr" placeholder="مثال: DoG2mo" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small text-secondary">کد یکتای شناسایی (`User-Agent`):</label>
                        <input type="text" id="api-panel-user-agent" class="form-control font-monospace rounded-3" dir="ltr" placeholder="مثال: SNV_DoG2mo...">
                        <div class="form-text small">در پنل فروشندگان اسنپ‌شاپ (بخش API) قابل مشاهده است.</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small text-secondary">توکن دسترسی بلندمدت (`Bearer Token`):</label>
                        <textarea id="api-panel-token" class="form-control font-monospace rounded-3" rows="3" dir="ltr" style="font-size: 0.8rem;" placeholder="در صورت ویرایش و عدم تغییر توکن، خالی بگذارید..."></textarea>
                    </div>

                    <div class="d-flex justify-content-between align-items-center mt-4 pt-2 border-top">
                        <div>
                            <button type="button" id="btn-delete-api-panel" class="btn btn-outline-danger btn-sm rounded-pill px-3 d-none" onclick="deleteApiPanel()">
                                <i class="bi bi-trash"></i> حذف پنل
                            </button>
                        </div>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-light rounded-pill px-3" data-bs-dismiss="modal">بستن</button>
                            <button type="submit" id="btn-save-api-panel" class="btn btn-success rounded-pill px-4 fw-bold">
                                <i class="bi bi-check-lg"></i> ذخیره پنل
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Modal ویرایش اطلاعات مشتری (تلفن و محدوده آدرس) -->
<div class="modal fade" id="editCustomerModal" tabindex="-1" aria-labelledby="editCustomerModalLabel" aria-hidden="true" dir="rtl">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 18px; overflow: hidden;">
            <div class="modal-header bg-light border-0 py-3 px-4">
                <h5 class="modal-title fw-bold text-dark d-flex align-items-center gap-2 mb-0" id="editCustomerModalLabel">
                    <i class="bi bi-pencil-square text-primary fs-5"></i>
                    <span>ویرایش اطلاعات مشتری اسنپ‌شاپ</span>
                </h5>
                <button type="button" class="btn-close ms-0 me-auto" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>
            <div class="modal-body p-4">
                <!-- خلاصه مشخصات سفارش -->
                <div class="p-3 bg-light bg-opacity-75 rounded-3 border mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="text-muted small">شماره سفارش:</span>
                        <span class="fw-bold text-primary font-monospace fs-6" id="modal-edit-order-number">-</span>
                    </div>
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="text-muted small">نام خریدار:</span>
                        <span class="fw-bold text-dark" id="modal-edit-customer-name">-</span>
                    </div>
                </div>

                <form id="edit-customer-form" onsubmit="saveCustomerEdit(event)">
                    <input type="hidden" id="modal-edit-order-input" value="">

                    <!-- شماره موبایل -->
                    <div class="mb-3">
                        <label class="form-label fw-bold small text-secondary mb-1">
                            <i class="bi bi-telephone-fill text-primary"></i> شماره موبایل مشتری: <span class="text-danger fw-bold">*</span>
                        </label>
                        <input type="tel" id="modal-edit-phone-input" class="form-control text-center font-monospace form-control-lg rounded-3" 
                               placeholder="مثال: 09123456789" maxlength="20" dir="ltr" required>
                    </div>

                    <!-- محدوده آدرس / محله -->
                    <div class="mb-3">
                        <label class="form-label fw-bold small text-secondary mb-1">
                            <i class="bi bi-geo-alt-fill text-danger"></i> محدوده آدرس / محله مقصد:
                        </label>
                        <input type="text" id="modal-edit-area-input" class="form-control rounded-3" 
                               placeholder="مثال: سعادت‌آباد، صادقیه، پاسداران، تهرانپارس...">
                        <div class="form-text small text-muted">این محدوده در بانک مشتریان و CRM جهت گزارش‌گیری مناطق ثبت می‌شود.</div>
                    </div>

                    <!-- پیام بازخورد در مدال -->
                    <div id="modal-edit-feedback"></div>

                    <div class="d-flex justify-content-end gap-2 mt-4 pt-2 border-top">
                        <button type="button" class="btn btn-light rounded-pill px-4" data-bs-dismiss="modal">انصراف</button>
                        <button type="submit" id="modal-edit-submit-btn" class="btn btn-primary rounded-pill px-4 fw-bold shadow-sm d-flex align-items-center gap-2">
                            <i class="bi bi-check-circle-fill"></i>
                            <span>ذخیره تغییرات</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- JavaScript Logic -->
<script>
const CAN_VIEW_PRICES = <?= json_encode($can_view_prices) ?>;
let currentLoadedBatch = null;
let currentActivePanelId = 'all';
let allPanelsCache = [];
let allExpressOrdersCache = [];

function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

document.addEventListener('DOMContentLoaded', function() {
    initViewModePreference();
    initCrmColumnsControl();
    checkTokenStatus();
    loadExpressOrdersList();
    loadSavedCustomersList(1);

    if (window.location.hash === '#crm' || window.location.hash === '#crm-customers-section') {
        switchMobileTab('crm');
        switchDesktopTab('crm');
    } else if (window.location.hash === '#warehouse') {
        switchMobileTab('warehouse');
        switchDesktopTab('warehouse');
    }
});

/**
 * سوئیچ بین تب‌های نسخه دسکتاپ (اکسپرس / تحویل به انبار / CRM)
 */
function switchDesktopTab(tabKey) {
    const tabs = ['express', 'warehouse', 'crm'];
    tabs.forEach(t => {
        const btn = document.getElementById(`desktop-tab-btn-${t}`);
        const pane = document.getElementById(`desktop-pane-${t}`);
        if (btn) {
            btn.classList.toggle('active', t === tabKey);
        }
        if (pane) {
            pane.classList.toggle('d-none', t !== tabKey);
        }
    });
    if (tabKey === 'warehouse' && typeof initWarehouseTabIfNeeded === 'function') {
        initWarehouseTabIfNeeded();
    }
}

/**
 * مدیریت حالت انتخابی کاربر بین نسخه موبایل و نسخه دسکتاپ
 */
function initViewModePreference() {
    const savedMode = localStorage.getItem('snapp_view_mode');
    if (savedMode === 'desktop') {
        document.body.classList.add('snapp-force-desktop');
        document.body.classList.remove('snapp-force-mobile');
    } else if (savedMode === 'mobile') {
        document.body.classList.add('snapp-force-mobile');
        document.body.classList.remove('snapp-force-desktop');
    }
}

function toggleForceViewMode(targetMode) {
    if (targetMode === 'desktop') {
        document.body.classList.add('snapp-force-desktop');
        document.body.classList.remove('snapp-force-mobile');
        localStorage.setItem('snapp_view_mode', 'desktop');
    } else if (targetMode === 'mobile') {
        document.body.classList.add('snapp-force-mobile');
        document.body.classList.remove('snapp-force-desktop');
        localStorage.setItem('snapp_view_mode', 'mobile');
    } else {
        document.body.classList.remove('snapp-force-desktop');
        document.body.classList.remove('snapp-force-mobile');
        localStorage.removeItem('snapp_view_mode');
    }
}

/**
 * سوئیچ بین تب‌های نسخه موبایل
 */
function switchMobileTab(tabKey) {
    const tabs = ['handover', 'orders', 'warehouse', 'crm'];
    tabs.forEach(t => {
        const btn = document.getElementById(`tab-btn-${t}`);
        const content = document.getElementById(`mobile-tab-content-${t}`);
        if (btn) {
            if (t === tabKey) {
                btn.classList.add('active');
            } else {
                btn.classList.remove('active');
            }
        }
        if (content) {
            if (t === tabKey) {
                content.classList.remove('d-none');
            } else {
                content.classList.add('d-none');
            }
        }
    });
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function clearMobileOrderSearch() {
    const input = document.getElementById('mobile-order-query-input');
    if (input) {
        input.value = '';
        input.focus();
    }
    const emptyState = document.getElementById('mobile-order-empty-state');
    const detailsContent = document.getElementById('mobile-order-details-content');
    const feedback = document.getElementById('mobile-search-feedback');
    if (emptyState) emptyState.classList.remove('d-none');
    if (detailsContent) detailsContent.classList.add('d-none');
    if (feedback) feedback.innerHTML = '';
}

/**
 * بررسی وضعیت اتصال API اتوماسیون و بارگذاری لیست پنل‌های ووکامرس
 */
function checkTokenStatus() {
    fetch('snapp_action.php?action=get_panels')
        .then(res => res.json())
        .then(data => {
            const badge = document.getElementById('token-status-badge');
            const activeNameSpan = document.getElementById('current-active-panel-name');
            const panelsListDiv = document.getElementById('panels-list-items');

            // المان‌های نسخه موبایل
            const mobileBadge = document.getElementById('mobile-token-status-badge');
            const mobileActiveNameSpan = document.getElementById('mobile-current-active-panel-name');
            const mobilePanelsListDiv = document.getElementById('mobile-panels-list-items');

            if (data.panels && Array.isArray(data.panels)) {
                allPanelsCache = data.panels;
            }

            // در صورت ورود اولیه ('all') حالت نمایش یکپارچه تمام پنل‌ها حفظ می‌شود
            if (currentActivePanelId !== 'all') {
                const exists = allPanelsCache.some(p => p.id === currentActivePanelId);
                if (!exists) {
                    currentActivePanelId = 'all';
                }
            }

            // به‌روزرسانی دراپ‌داون پنل‌ها
            if (currentActivePanelId === 'all') {
                const names = allPanelsCache.map(p => p.panel_label || p.seller_code).filter(Boolean);
                const unifiedTitle = names.length > 0 ? `همه پنل‌ها (${names.join(' + ')})` : 'همه پنل‌ها';
                if (activeNameSpan) activeNameSpan.innerText = unifiedTitle;
                if (mobileActiveNameSpan) mobileActiveNameSpan.innerText = 'همه پنل‌ها';
            } else {
                const selectedPanel = allPanelsCache.find(p => p.id === currentActivePanelId);
                const pLabel = selectedPanel ? selectedPanel.panel_label : (data.panel_label || 'پنل اسنپ اصلی');
                const pCode = selectedPanel ? selectedPanel.seller_code : (data.seller_code || '');
                if (activeNameSpan) activeNameSpan.innerText = pCode ? `${pLabel} (${pCode})` : pLabel;
                if (mobileActiveNameSpan) mobileActiveNameSpan.innerText = pLabel;
            }

            const renderPanelsListHtml = () => {
                const isAllActive = (currentActivePanelId === 'all');
                let html = `
                    <li>
                        <div class="dropdown-item d-flex align-items-center justify-content-between py-2 rounded-2 ${isAllActive ? 'bg-success-subtle text-success fw-bold' : ''}" style="cursor: pointer;" onclick="switchActivePanel('all')">
                            <div class="d-flex align-items-center gap-2 flex-grow-1">
                                <i class="bi ${isAllActive ? 'bi-check-circle-fill text-success' : 'bi-grid-fill text-primary'}"></i>
                                <div>
                                    <div class="small">همه پنل‌ها (نمای یکپارچه)</div>
                                    <div class="text-muted" style="font-size: 11px;">نمایش هم‌زمان سفارش‌های تمام فروشگاه‌ها</div>
                                </div>
                            </div>
                            <span class="badge bg-primary-subtle text-primary border border-primary-subtle px-2 small">${allPanelsCache.length}</span>
                        </div>
                    </li>
                    <li><hr class="dropdown-divider my-1"></li>
                `;
                allPanelsCache.forEach(p => {
                    const isActive = p.id === currentActivePanelId;
                    const syncTag = p.managed_by === 'wsc_vendors' ? 'همگام ووکامرس' : 'محلی / مستقل';
                    const statusDot = p.status === 'active'
                        ? '<span class="badge bg-success-subtle text-success border border-success-subtle px-2 small">متصل</span>'
                        : (p.status === 'expired'
                            ? '<span class="badge bg-danger-subtle text-danger border border-danger-subtle px-2 small">منقضی</span>'
                            : '<span class="badge bg-warning-subtle text-dark border border-warning-subtle px-2 small">تنظیم‌نشده</span>');

                    html += `
                        <li>
                            <div class="dropdown-item d-flex align-items-center justify-content-between py-2 rounded-2 ${isActive ? 'bg-light fw-bold' : ''}" style="cursor: pointer;" onclick="switchActivePanel('${p.id}')">
                                <div class="d-flex align-items-center gap-2 flex-grow-1">
                                    <i class="bi ${isActive ? 'bi-check-circle-fill text-success' : 'bi-circle text-muted'}"></i>
                                    <div>
                                        <div class="small">${escapeHtml(p.panel_label || 'پنل بدون نام')}</div>
                                        <div class="font-monospace text-muted" style="font-size: 11px;">${escapeHtml(p.seller_code)} • <span class="text-secondary" style="font-family: inherit;">${syncTag}</span></div>
                                    </div>
                                </div>
                                <div class="d-flex align-items-center gap-1">
                                    ${statusDot}
                                    <button type="button" class="btn btn-sm btn-link text-secondary p-0 ms-1" title="تنظیمات پنل" onclick="event.stopPropagation(); openApiPanelModal('${p.id}')">
                                        <i class="bi bi-pencil-square"></i>
                                    </button>
                                </div>
                            </div>
                        </li>
                    `;
                });
                return html;
            };

            const panelsHtml = renderPanelsListHtml();
            if (panelsListDiv) panelsListDiv.innerHTML = panelsHtml;
            if (mobilePanelsListDiv) mobilePanelsListDiv.innerHTML = panelsHtml;

            // وضعیت پنل فعال در Header Badge
            const isStandalone = (data.source === 'standalone_json');
            const activeTargetObj = (currentActivePanelId === 'all')
                ? null
                : allPanelsCache.find(p => p.id === currentActivePanelId);
            const activeStatus = activeTargetObj ? activeTargetObj.status : (allPanelsCache.some(p => p.status === 'active') ? 'active' : data.status);
            const activeCodeLabel = activeTargetObj ? activeTargetObj.seller_code : `${allPanelsCache.filter(p => p.status === 'active').length} فروشگاه`;

            if (activeStatus === 'active') {
                const modeTitle = (currentActivePanelId === 'all')
                    ? 'همه پنل‌ها متصل'
                    : (isStandalone ? 'API مستقل متصل' : 'API اتوماسیون متصل');
                const badgeHtml = `<i class="bi bi-check-circle-fill text-success"></i><span>${modeTitle} (${escapeHtml(activeCodeLabel)})</span>`;
                if (badge) {
                    badge.className = 'badge bg-white text-success py-2 px-3 rounded-pill d-flex align-items-center gap-2 shadow-sm border border-success-subtle';
                    badge.innerHTML = badgeHtml;
                }
                if (mobileBadge) {
                    mobileBadge.className = 'badge bg-white text-success py-1 px-2 rounded-pill d-flex align-items-center gap-1 shadow-sm border border-success-subtle';
                    mobileBadge.innerHTML = `<i class="bi bi-check-circle-fill text-success"></i><span>${currentActivePanelId === 'all' ? 'همه پنل‌ها' : 'API متصل'}</span>`;
                }
            } else if (activeStatus === 'expired') {
                const badgeHtml = `<i class="bi bi-exclamation-triangle-fill text-danger"></i><span>توکن API منقضی شده!</span>`;
                if (badge) {
                    badge.className = 'badge bg-white text-danger py-2 px-3 rounded-pill d-flex align-items-center gap-2 shadow-sm border border-danger-subtle';
                    badge.innerHTML = badgeHtml;
                }
                if (mobileBadge) {
                    mobileBadge.className = 'badge bg-white text-danger py-1 px-2 rounded-pill d-flex align-items-center gap-1 shadow-sm border border-danger-subtle';
                    mobileBadge.innerHTML = badgeHtml;
                }
            } else {
                const badgeHtml = `<i class="bi bi-question-circle-fill text-warning"></i><span>توکن API تنظیم نشده</span>`;
                if (badge) {
                    badge.className = 'badge bg-white text-warning py-2 px-3 rounded-pill d-flex align-items-center gap-2 shadow-sm border border-warning-subtle';
                    badge.innerHTML = badgeHtml;
                }
                if (mobileBadge) {
                    mobileBadge.className = 'badge bg-white text-warning py-1 px-2 rounded-pill d-flex align-items-center gap-1 shadow-sm border border-warning-subtle';
                    mobileBadge.innerHTML = badgeHtml;
                }
            }
        })
        .catch(err => {
            console.error('Error fetching config:', err);
        });
}

function openNewApiPanelModal() {
    document.getElementById('apiPanelModalLabel').innerHTML = '<i class="bi bi-plus-circle-fill text-success fs-5"></i><span>افزودن پنل API اتوماسیون مستقل</span>';
    document.getElementById('api-panel-id').value = '';
    document.getElementById('api-panel-label').value = '';
    document.getElementById('api-panel-seller-code').value = '';
    document.getElementById('api-panel-user-agent').value = '';
    document.getElementById('api-panel-token').value = '';
    document.getElementById('api-panel-token').required = true;

    const noteEl = document.getElementById('api-panel-sync-note');
    noteEl.className = 'alert alert-success py-2 px-3 small rounded-3 mb-3';
    noteEl.innerHTML = 'این پنل مستقیماً در <code>snapp_config.json</code> ذخیره می‌شود و حتی در صورت انتقال ووکامرس به سرور دیگر (بدون دسترسی SQL) کاملاً کار می‌کند.';
    noteEl.classList.remove('d-none');

    ['api-panel-label', 'api-panel-seller-code', 'api-panel-user-agent', 'api-panel-token'].forEach(id => {
        document.getElementById(id).disabled = false;
    });
    document.getElementById('btn-save-api-panel').classList.remove('d-none');
    document.getElementById('btn-delete-api-panel').classList.add('d-none');

    bootstrap.Modal.getOrCreateInstance(document.getElementById('apiPanelModal')).show();
}

function openApiPanelModal(panelId) {
    let targetId = panelId;
    if ((!targetId || targetId === 'all') && allPanelsCache && allPanelsCache.length > 0) {
        targetId = allPanelsCache[0].id;
    }
    const p = (allPanelsCache || []).find(item => item.id === targetId);
    if (!p) {
        openNewApiPanelModal();
        return;
    }

    const isWscManaged = (p.managed_by === 'wsc_vendors');
    document.getElementById('apiPanelModalLabel').innerHTML = `<i class="bi bi-plug-fill text-success fs-5"></i><span>مشخصات پنل: ${escapeHtml(p.panel_label || p.seller_code)}</span>`;
    document.getElementById('api-panel-id').value = p.id;
    document.getElementById('api-panel-label').value = p.panel_label || '';
    document.getElementById('api-panel-seller-code').value = p.seller_code || '';
    document.getElementById('api-panel-user-agent').value = p.api_user_agent || '';
    document.getElementById('api-panel-token').value = '';
    document.getElementById('api-panel-token').required = false;

    const noteEl = document.getElementById('api-panel-sync-note');
    const saveBtn = document.getElementById('btn-save-api-panel');
    const delBtn = document.getElementById('btn-delete-api-panel');

    if (isWscManaged) {
        noteEl.className = 'alert alert-info py-2 px-3 small rounded-3 mb-3';
        noteEl.innerHTML = 'این پنل به‌صورت خودکار از دیتابیس ووکامرس همگام و در کش محلی ذخیره شده است. اگر ووکامرس روی هاست دیگری منتقل شود، به‌طور خودکار در حالت مستقل قابل ویرایش خواهد شد. <div class="mt-2"><a href="../wp-admin/admin.php?page=wsc-vendors" target="_blank" class="fw-bold">مدیریت در ووکامرس</a> یا <button type="button" class="btn btn-link btn-sm p-0 fw-bold" onclick="openNewApiPanelModal()">افزودن پنل مستقل جدید</button></div>';
        noteEl.classList.remove('d-none');
        ['api-panel-label', 'api-panel-seller-code', 'api-panel-user-agent', 'api-panel-token'].forEach(id => {
            document.getElementById(id).disabled = true;
        });
        saveBtn.classList.add('d-none');
        delBtn.classList.add('d-none');
    } else {
        noteEl.className = 'alert alert-secondary py-2 px-3 small rounded-3 mb-3';
        noteEl.innerHTML = 'حالت مستقل: اطلاعات این پنل در <code>snapp_config.json</code> نگهداری می‌شود و بدون نیاز به SQL ووکامرس قابل ویرایش است.';
        noteEl.classList.remove('d-none');
        ['api-panel-label', 'api-panel-seller-code', 'api-panel-user-agent', 'api-panel-token'].forEach(id => {
            document.getElementById(id).disabled = false;
        });
        saveBtn.classList.remove('d-none');
        if ((allPanelsCache || []).length > 1) {
            delBtn.classList.remove('d-none');
        } else {
            delBtn.classList.add('d-none');
        }
    }

    bootstrap.Modal.getOrCreateInstance(document.getElementById('apiPanelModal')).show();
}

function saveApiPanelSettings(e) {
    e.preventDefault();
    const btn = document.getElementById('btn-save-api-panel');
    const panelId = document.getElementById('api-panel-id').value.trim();
    const label = document.getElementById('api-panel-label').value.trim();
    const sellerCode = document.getElementById('api-panel-seller-code').value.trim();
    const userAgent = document.getElementById('api-panel-user-agent').value.trim();
    const token = document.getElementById('api-panel-token').value.trim();

    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال ذخیره...';

    const fd = new FormData();
    if (panelId) fd.append('panel_id', panelId);
    fd.append('panel_label', label);
    fd.append('seller_code', sellerCode);
    fd.append('api_user_agent', userAgent);
    if (token) fd.append('token', token);

    fetch('snapp_action.php?action=save_panel', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-check-lg"></i> ذخیره پنل';
            if (res.success) {
                bootstrap.Modal.getOrCreateInstance(document.getElementById('apiPanelModal')).hide();
                if (res.panel_id) currentActivePanelId = res.panel_id;
                checkTokenStatus();
                loadExpressOrdersList();
            } else {
                alert(res.message || 'خطا در ذخیره پنل.');
            }
        })
        .catch(() => {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-check-lg"></i> ذخیره پنل';
            alert('خطا در ارتباط با سرور.');
        });
}

function deleteApiPanel() {
    const panelId = document.getElementById('api-panel-id').value.trim();
    if (!panelId || !confirm('آیا از حذف این پنل مستقل اطمینان دارید؟')) return;

    const fd = new FormData();
    fd.append('panel_id', panelId);
    fetch('snapp_action.php?action=delete_panel', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            if (res.success) {
                bootstrap.Modal.getOrCreateInstance(document.getElementById('apiPanelModal')).hide();
                checkTokenStatus();
                loadExpressOrdersList();
            } else {
                alert(res.message || 'خطا در حذف پنل.');
            }
        });
}

/**
 * جابجایی بین پنل‌های اسنپ
 */
function switchActivePanel(panelId) {
    if (panelId === currentActivePanelId) return;

    fetch(`snapp_action.php?action=set_active_panel&panel_id=${encodeURIComponent(panelId)}`)
        .then(res => res.json())
        .then(res => {
            if (res.success) {
                currentActivePanelId = panelId;
                checkTokenStatus();
                loadExpressOrdersList();
                loadSavedCustomersList(1);
                if (typeof whTabInitialized !== 'undefined' && whTabInitialized && typeof loadNormalCommitments === 'function') {
                    loadNormalCommitments();
                }
            } else {
                alert('خطا در تغییر پنل: ' + res.message);
            }
        });
}

/**
 * استعلام و جستجوی سفارش
 */
// پشتیبانی از هر دو نسخه دسکتاپ و موبایل به صورت همگام
function searchOrder(e, source = 'desktop', explicitQuery = null, explicitPanelId = null) {
    if (e) e.preventDefault();

    let query = explicitQuery;
    if (!query) {
        if (source === 'mobile') {
            const mobInput = document.getElementById('mobile-order-query-input');
            query = mobInput ? mobInput.value.trim() : '';
        } else {
            const deskInput = document.getElementById('order-query-input');
            query = deskInput ? deskInput.value.trim() : '';
        }
    }
    if (!query) return;

    // همگام‌سازی فیلدهای ورودی در هر دو نما
    const deskQueryInput = document.getElementById('order-query-input');
    const mobQueryInput = document.getElementById('mobile-order-query-input');
    if (deskQueryInput) deskQueryInput.value = query;
    if (mobQueryInput) mobQueryInput.value = query;

    // عناصر دسکتاپ
    const btn = document.getElementById('btn-search-order');
    const emptyState = document.getElementById('order-empty-state');
    const loadingState = document.getElementById('order-loading-state');
    const detailsContent = document.getElementById('order-details-content');
    const handoverBox = document.getElementById('handover-action-box');
    const feedback = document.getElementById('search-feedback');

    // عناصر موبایل
    const mobBtn = document.getElementById('mobile-btn-search-order');
    const mobEmptyState = document.getElementById('mobile-order-empty-state');
    const mobLoadingState = document.getElementById('mobile-order-loading-state');
    const mobDetailsContent = document.getElementById('mobile-order-details-content');
    const mobHandoverBox = document.getElementById('mobile-handover-action-box');
    const mobFeedback = document.getElementById('mobile-search-feedback');

    if (emptyState) emptyState.classList.add('d-none');
    if (detailsContent) detailsContent.classList.add('d-none');
    if (handoverBox) handoverBox.classList.add('d-none');
    if (loadingState) loadingState.classList.remove('d-none');
    if (feedback) feedback.innerHTML = '';
    if (btn) btn.disabled = true;

    if (mobEmptyState) mobEmptyState.classList.add('d-none');
    if (mobDetailsContent) mobDetailsContent.classList.add('d-none');
    if (mobHandoverBox) mobHandoverBox.classList.add('d-none');
    if (mobLoadingState) mobLoadingState.classList.remove('d-none');
    if (mobFeedback) mobFeedback.innerHTML = '';
    if (mobBtn) mobBtn.disabled = true;

    const targetPanelForSearch = explicitPanelId || currentActivePanelId;
    fetch(`snapp_action.php?action=search_batch&query=${encodeURIComponent(query)}&panel_id=${encodeURIComponent(targetPanelForSearch)}`)
        .then(res => res.json())
        .then(res => {
            if (btn) btn.disabled = false;
            if (mobBtn) mobBtn.disabled = false;
            if (loadingState) loadingState.classList.add('d-none');
            if (mobLoadingState) mobLoadingState.classList.add('d-none');

            if (res.is_unauthorized) {
                const unauthMsg = `<div class="alert alert-danger py-2 small mb-3">${res.message} <a href="../wp-admin/admin.php?page=wsc-vendors" target="_blank" class="alert-link">بررسی پنل در ووکامرس</a></div>`;
                if (feedback) feedback.innerHTML = unauthMsg;
                if (mobFeedback) mobFeedback.innerHTML = unauthMsg;
                return;
            }

            if (!res.success || !res.data) {
                const notFoundMsg = `<div class="alert alert-warning py-2 small mb-3">${res.message || 'سفارشی با این مشخصات یافت نشد.'}</div>`;
                if (feedback) feedback.innerHTML = notFoundMsg;
                if (mobFeedback) mobFeedback.innerHTML = notFoundMsg;
                if (emptyState) emptyState.classList.remove('d-none');
                if (mobEmptyState) mobEmptyState.classList.remove('d-none');
                return;
            }

            renderOrderDetails(res.data, query);
        })
        .catch(err => {
            if (btn) btn.disabled = false;
            if (mobBtn) mobBtn.disabled = false;
            if (loadingState) loadingState.classList.add('d-none');
            if (mobLoadingState) mobLoadingState.classList.add('d-none');
            if (emptyState) emptyState.classList.remove('d-none');
            if (mobEmptyState) mobEmptyState.classList.remove('d-none');
            const errHtml = `<div class="alert alert-danger py-2 small mb-3">خطا در ارتباط با سرور.</div>`;
            if (feedback) feedback.innerHTML = errHtml;
            if (mobFeedback) mobFeedback.innerHTML = errHtml;
        });
}

/**
 * رندر اطلاعات سفارش و اقلام
 */
function renderOrderDetails(data, query) {
    const detailsContent = document.getElementById('order-details-content');
    const handoverBox = document.getElementById('handover-action-box');
    const rawViewer = document.getElementById('raw-json-viewer');
    const tbody = document.getElementById('order-items-tbody');

    // عناصر متناظر نسخه موبایل
    const mobDetailsContent = document.getElementById('mobile-order-details-content');
    const mobHandoverBox = document.getElementById('mobile-handover-action-box');
    const mobItemsContainer = document.getElementById('mobile-order-items-container');

    if (rawViewer) rawViewer.innerText = JSON.stringify(data, null, 2);

    // بررسی ساختار داده
    let batchData = Array.isArray(data) ? data[0] : (data.data ? (Array.isArray(data.data) ? data.data[0] : data.data) : data);
    if (!batchData) {
        batchData = {};
    }

    let batchToken = batchData.token || batchData.id || batchData.code || batchData.batch_token || '';
    let orderNumber = batchData.order_number || batchData.order_id || query;
    let trackingId = batchData.tracking_id || batchData.shipment_tracking_id || '';
    let customerName = batchData.customer_name || batchData.recipient_name || (batchData.customer ? batchData.customer.name : (batchData.first_name ? `${batchData.first_name} ${batchData.last_name || ''}`.trim() : 'مشتری اسنپ‌شاپ'));
    let statusTitle = batchData.status_title || batchData.status || 'در انتظار تحویل';
    let totalPrice = batchData.total_price || batchData.price || 0;
    let bikerName = '';
    let bikerPhone = '';
    let items = batchData.items || batchData.order_items || batchData.products || [];

    // استخراج اطلاعات پیک
    if (batchData.shipment && batchData.shipment.biker_info) {
        bikerName = batchData.shipment.biker_info.full_name || '';
        bikerPhone = batchData.shipment.biker_info.mobile || '';
    }

    // بررسی وضعیت تحویل (آیا قبلاً تحویل شده؟)
    const isAlreadyDelivered = (batchData.shipment && batchData.shipment.status === 'delivered_to_the_biker')
        || (batchData.status === 'delivered')
        || (batchData.pop_code_verified_at)
        || (batchData.show_pop_box === false);

    const verifiedAtText = batchData.pop_code_verified_at ? batchData.pop_code_verified_at : '';

    let itemsSummaryList = [];
    if (items && items.length > 0) {
        items.forEach(it => {
            const itSnappTitle = it.title || it.product_name || (it.vendor_inventory ? it.vendor_inventory.title : '') || it.name || 'کالا';
            const itPachinTitle = it.pachin_title ? String(it.pachin_title).trim() : '';
            // اگر نام کالا در پاچین یافت شده باشد، اول نام پاچین و بعد داخل پرانتز نام محصول در اسنپ
            const itTitle = itPachinTitle ? `${itPachinTitle} (نام محصول در اسنپ: ${itSnappTitle})` : itSnappTitle;
            const itQty = it.quantity || it.count || 1;
            itemsSummaryList.push(`${itTitle} (${itQty} عدد)`);
        });
    }

    currentLoadedBatch = {
        token: batchToken,
        orderNumber: orderNumber,
        trackingId: trackingId,
        customerName: customerName,
        totalPrice: totalPrice,
        bikerName: bikerName,
        bikerPhone: bikerPhone,
        itemsSummary: itemsSummaryList.join(' | '),
        isDelivered: isAlreadyDelivered,
        panelId: batchData._panel_id || (currentActivePanelId !== 'all' ? currentActivePanelId : ''),
        panelLabel: batchData._panel_label || ''
    };

    // به‌روزرسانی متن‌ها در دسکتاپ
    const deskOrderNum = document.getElementById('detail-order-number');
    const deskCustName = document.getElementById('detail-customer-name');
    const deskBatchToken = document.getElementById('batch-token-display');
    const panelTagHtml = batchData._panel_label
        ? ` <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle ms-1" style="font-size: 0.72rem;"><i class="bi bi-shop"></i> ${escapeHtml(batchData._panel_label)}</span>`
        : '';
    if (deskOrderNum) deskOrderNum.innerHTML = escapeHtml(orderNumber) + panelTagHtml;
    if (deskCustName) deskCustName.innerText = customerName;
    if (deskBatchToken) deskBatchToken.innerText = batchToken ? `شناسه مرسوله: ${batchToken}` : `کد رهگیری: ${trackingId || orderNumber}`;

    // به‌روزرسانی متن‌ها در موبایل
    const mobOrderNum = document.getElementById('mobile-detail-order-number');
    const mobCustName = document.getElementById('mobile-detail-customer-name');
    const mobBatchToken = document.getElementById('mobile-batch-token-display');
    const mobBikerInfo = document.getElementById('mobile-detail-biker-info');
    if (mobOrderNum) mobOrderNum.innerHTML = escapeHtml(orderNumber) + panelTagHtml;
    if (mobCustName) mobCustName.innerText = customerName;
    if (mobBatchToken) mobBatchToken.innerText = batchToken ? `شناسه: ${batchToken}` : `رهگیری: ${trackingId || orderNumber}`;
    if (mobBikerInfo) {
        if (bikerName) {
            mobBikerInfo.innerHTML = `
                <span class="fw-bold text-dark">${bikerName}</span>
                ${bikerPhone ? `<a href="tel:${bikerPhone}" class="mobile-call-pill ms-1"><i class="bi bi-telephone-fill"></i> ${bikerPhone}</a>` : ''}
            `;
        } else {
            mobBikerInfo.innerHTML = '<span class="text-muted">در انتظار تخصیص پیک</span>';
        }
    }

    // برچسب وضعیت در پنل بالا
    const statusBadge = document.getElementById('detail-order-status');
    const mobStatusBadge = document.getElementById('mobile-detail-order-status');
    if (isAlreadyDelivered) {
        const deliveredHtml = `<i class="bi bi-check-all"></i> تحویل شده به پیک ${verifiedAtText ? '(' + verifiedAtText.substring(11, 16) + ')' : ''}`;
        if (statusBadge) {
            statusBadge.className = 'badge bg-success rounded-pill px-3 py-2';
            statusBadge.innerHTML = deliveredHtml;
        }
        if (mobStatusBadge) {
            mobStatusBadge.className = 'badge bg-success-subtle text-success border border-success-subtle px-2 py-1 rounded-pill';
            mobStatusBadge.innerHTML = deliveredHtml;
        }
    } else {
        const readyHtml = `<i class="bi bi-hourglass-split"></i> آماده تحویل به پیک`;
        if (statusBadge) {
            statusBadge.className = 'badge bg-primary rounded-pill px-3 py-2';
            statusBadge.innerHTML = readyHtml;
        }
        if (mobStatusBadge) {
            mobStatusBadge.className = 'badge bg-primary-subtle text-primary border border-primary-subtle px-2 py-1 rounded-pill';
            mobStatusBadge.innerHTML = readyHtml;
        }
    }

    // رندر آیتم‌ها
    if (tbody) tbody.innerHTML = '';
    if (mobItemsContainer) mobItemsContainer.innerHTML = '';

    if (items && items.length > 0) {
        const deskItemsCount = document.getElementById('detail-items-count');
        const mobItemsCount = document.getElementById('mobile-detail-items-count');
        const mobBadgeCounter = document.getElementById('mobile-items-badge-counter');
        if (deskItemsCount) deskItemsCount.innerText = `${items.length} قلم کالا`;
        if (mobItemsCount) mobItemsCount.innerText = `${items.length} قلم کالا`;
        if (mobBadgeCounter) mobBadgeCounter.innerText = `${items.length} قلم`;

        items.forEach((item, idx) => {
            const inv = item.vendor_inventory || {};
            const snappTitle = item.title || item.product_name || inv.title || item.name || `کالای شماره ${idx + 1}`;
            
            // استخراج رنگ و ویژگی‌ها
            let variant = item.variant_title || item.variant || item.color || item.size || '';
            if (!variant && inv.variation_attributes && inv.variation_attributes.length > 0) {
                variant = inv.variation_attributes.map(va => (va.attribute ? va.attribute.title + ': ' : '') + (va.value ? va.value.title : '')).join(' - ');
            }
            if (!variant) variant = '-';

            const sku = item.sku || inv.sku || item.code || item.barcode || '-';
            const count = item.quantity || item.count || 1;
            const price = item.special_price || item.price || inv.price || 0;
            const priceFormatted = price ? Number(price).toLocaleString('fa-IR') + ' تومان' : '-';

            // نام محصول در پاچین (استخراج‌شده بر اساس کد SKU از دیتابیس مرکزی پاچین)
            const pachinTitle = item.pachin_title ? String(item.pachin_title).trim() : '';

            // تشکیل عنوان نمایشی کالا:
            // در صورت تطابق SKU در دیتابیس پاچین: ابتدا نام در پاچین، سپس داخل پرانتز (نام محصول در اسنپ: ...)
            // در صورت عدم وجود SKU یا پیدا نشدن در دیتابیس پاچین: فقط نام محصول در اسنپ
            let displayTitle = '';
            if (pachinTitle) {
                displayTitle = `${pachinTitle} <span class="text-secondary fw-normal small">(نام محصول در اسنپ: ${snappTitle})</span>`;
            } else {
                displayTitle = snappTitle;
            }

            // رندر ردیف جدول دسکتاپ
            if (tbody) {
                tbody.innerHTML += `
                    <tr>
                        <td class="text-end ps-3 fw-bold text-dark">${displayTitle}</td>
                        <td><span class="badge bg-secondary-subtle text-secondary border px-2 py-1">${variant}</span></td>
                        <td class="font-monospace small text-muted">${sku}</td>
                        <td><span class="badge bg-success fs-6 px-3 py-1 rounded-pill">${count} عدد</span></td>
                        <td class="text-start pe-3 fw-bold text-secondary">${priceFormatted}</td>
                    </tr>
                `;
            }

            // رندر کارت کالا در نسخه موبایل
            if (mobItemsContainer) {
                mobItemsContainer.innerHTML += `
                    <div class="mobile-item-row">
                        <div class="d-flex justify-content-between align-items-start mb-1">
                            <span class="fw-bold text-dark small">${displayTitle}</span>
                            <span class="badge bg-success rounded-pill px-2 py-1 ms-2" style="font-size: 0.78rem;">${count} عدد</span>
                        </div>
                        <div class="d-flex justify-content-between align-items-center text-muted" style="font-size: 0.75rem;">
                            <span>تنوع: <span class="text-dark fw-bold">${variant}</span></span>
                            <span>قیمت: <span class="text-secondary fw-bold">${priceFormatted}</span></span>
                        </div>
                        <div class="text-muted font-monospace mt-1" style="font-size: 0.7rem;">
                            SKU: ${sku}
                        </div>
                    </div>
                `;
            }
        });
    } else {
        const deskItemsCount = document.getElementById('detail-items-count');
        const mobItemsCount = document.getElementById('mobile-detail-items-count');
        if (deskItemsCount) deskItemsCount.innerText = `۱ بسته کامل`;
        if (mobItemsCount) mobItemsCount.innerText = `۱ بسته کامل`;

        if (tbody) {
            tbody.innerHTML = `
                <tr>
                    <td colspan="5" class="py-3 text-muted">
                        <i class="bi bi-info-circle me-1"></i> بسته شماره ${orderNumber}
                    </td>
                </tr>
            `;
        }
        if (mobItemsContainer) {
            mobItemsContainer.innerHTML = `
                <div class="p-3 text-center text-muted small">
                    <i class="bi bi-info-circle me-1"></i> مرسوله کامل شماره ${orderNumber}
                </div>
            `;
        }
    }

    if (detailsContent) detailsContent.classList.remove('d-none');
    if (handoverBox) handoverBox.classList.remove('d-none');
    if (mobDetailsContent) mobDetailsContent.classList.remove('d-none');
    if (mobHandoverBox) mobHandoverBox.classList.remove('d-none');

    // تنظیم باکس ثبت تحویل بر اساس وضعیت سفارش
    const verifyForm = document.getElementById('verify-form');
    const btnSubmit = document.getElementById('btn-verify-submit');
    const codeInput = document.getElementById('delivery-code-input');

    const mobBtnSubmit = document.getElementById('mobile-btn-verify-submit');
    const mobCodeInput = document.getElementById('mobile-delivery-code-input');

    // اطلاعات ذخیره‌شده قبلی مشتری در CRM (برای هر وضعیت سفارش پیش‌فرض نمایش داده و قابل ویرایش است)
    const savedPhone = batchData.saved_customer_phone || '';
    const savedArea = batchData.saved_address_area || '';
    const savedNotes = batchData.saved_notes || '';
    const hasSavedCrm = Boolean(batchData.saved_crm_registered || savedPhone || savedArea);

    const deskPhone = document.getElementById('customer-phone-input');
    const deskArea = document.getElementById('address-area-input');
    const deskNotes = document.getElementById('notes-input');
    const mobPhone = document.getElementById('mobile-customer-phone-input');
    const mobArea = document.getElementById('mobile-address-area-input');
    const mobNotes = document.getElementById('mobile-notes-input');

    [deskPhone, mobPhone].forEach(el => {
        if (el) {
            el.value = savedPhone;
            el.disabled = false;
            el.classList.remove('is-invalid');
        }
    });
    [deskArea, mobArea].forEach(el => {
        if (el) {
            el.value = savedArea;
            el.disabled = false;
            el.classList.remove('address-area-highlight', 'is-invalid');
        }
    });
    [deskNotes, mobNotes].forEach(el => {
        if (el) {
            el.value = savedNotes;
            el.disabled = false;
        }
    });

    const dAreaLabel = document.getElementById('address-area-label');
    const mAreaLabel = document.getElementById('mobile-address-area-label');
    if (dAreaLabel) dAreaLabel.classList.remove('address-label-highlight');
    if (mAreaLabel) mAreaLabel.classList.remove('address-label-highlight');

    const deskEditLabel = hasSavedCrm
        ? '<i class="bi bi-pencil-square"></i><span>ذخیره تغییرات شماره و محدوده آدرس در CRM</span>'
        : '<i class="bi bi-person-plus-fill"></i><span>ثبت دستی اطلاعات مشتری در CRM</span>';
    const mobEditLabel = hasSavedCrm
        ? '<i class="bi bi-pencil-square"></i><span>ذخیره تغییرات در CRM</span>'
        : '<i class="bi bi-person-plus-fill"></i><span>ثبت دستی در CRM</span>';

    // دکمه اختصاصی ذخیره / ثبت CRM در دسکتاپ (همیشه فعال برای ثبت یا ویرایش مستقیم)
    let deskEditBtn = document.getElementById('btn-update-delivered-customer');
    if (!deskEditBtn && btnSubmit && btnSubmit.parentNode) {
        deskEditBtn = document.createElement('button');
        deskEditBtn.id = 'btn-update-delivered-customer';
        deskEditBtn.type = 'button';
        deskEditBtn.onclick = () => saveDeliveredOrderCustomer(false);
        btnSubmit.parentNode.insertBefore(deskEditBtn, btnSubmit.nextSibling);
    }
    if (deskEditBtn) {
        deskEditBtn.className = (hasSavedCrm ? 'btn btn-primary' : 'btn btn-outline-primary') + ' btn-lg w-100 py-2 fw-bold mt-2 shadow-sm d-flex align-items-center justify-content-center gap-2 rounded-3';
        deskEditBtn.innerHTML = deskEditLabel;
        deskEditBtn.classList.remove('d-none');
    }

    // دکمه اختصاصی ذخیره / ثبت CRM در موبایل
    let mobEditBtn = document.getElementById('mobile-btn-update-delivered-customer');
    if (!mobEditBtn && mobBtnSubmit && mobBtnSubmit.parentNode) {
        mobEditBtn = document.createElement('button');
        mobEditBtn.id = 'mobile-btn-update-delivered-customer';
        mobEditBtn.type = 'button';
        mobEditBtn.onclick = () => saveDeliveredOrderCustomer(true);
        mobBtnSubmit.parentNode.insertBefore(mobEditBtn, mobBtnSubmit.nextSibling);
    }
    if (mobEditBtn) {
        mobEditBtn.className = (hasSavedCrm ? 'btn btn-primary' : 'btn btn-outline-primary') + ' btn-lg w-100 py-2 fw-bold rounded-3 mt-2 shadow-sm d-flex align-items-center justify-content-center gap-2';
        mobEditBtn.innerHTML = mobEditLabel;
        mobEditBtn.classList.remove('d-none');
    }

    const deskFeedback = document.getElementById('search-feedback');
    const mobFeedback = document.getElementById('mobile-search-feedback');
    const isPendingApproval = (batchData.status === 'pending') && !isAlreadyDelivered;

    if (isPendingApproval) {
        const pickupTimes = Array.isArray(batchData.pickup_times) ? batchData.pickup_times : [];
        const buildApproveBox = (selectId, btnId) => {
            const slotsHtml = pickupTimes.length > 0
                ? `<select id="${selectId}" class="form-select form-select-sm mb-2">
                       <option value="">انتخاب خودکار بهترین زمان توسط اسنپ‌شاپ</option>
                       ${pickupTimes.map(pt => `<option value="${escapeHtml(pt)}">${escapeHtml(pt)}</option>`).join('')}
                   </select>`
                : '';
            return `
                <div class="alert alert-warning border-0 shadow-sm p-3 rounded-3 mt-3 animate__animated animate__fadeIn">
                    <h6 class="fw-bold mb-1"><i class="bi bi-hourglass-top"></i> این سفارش در انتظار تایید فروشگاه و درخواست پیک است</h6>
                    <p class="small mb-2">پس از بررسی اقلام، سفارش را تایید کنید تا پیک اسنپ‌شاپ اختصاص داده شود.</p>
                    ${slotsHtml}
                    <button type="button" id="${btnId}" class="btn btn-warning fw-bold w-100 rounded-3 d-flex align-items-center justify-content-center gap-2"
                            onclick="approveExpressOrder('${escapeHtml(orderNumber)}', '${selectId}', this, '${escapeHtml(batchData._panel_id || '')}')">
                        <i class="bi bi-check2-circle"></i>
                        <span>تایید سفارش و درخواست پیک</span>
                    </button>
                </div>
            `;
        };
        if (deskFeedback) deskFeedback.innerHTML = buildApproveBox('desk-pickup-time-select', 'desk-btn-approve-order');
        if (mobFeedback) mobFeedback.innerHTML = buildApproveBox('mob-pickup-time-select', 'mob-btn-approve-order');
    }

    if (isAlreadyDelivered) {
        const crmStatusNote = hasSavedCrm
            ? `<div class="small mt-1 text-success-emphasis"><i class="bi bi-database-check"></i> شماره ثبت‌شده در CRM: <strong class="font-monospace" dir="ltr">${escapeHtml(savedPhone || 'ثبت نشده')}</strong></div>`
            : `<div class="small mt-1 text-warning-emphasis fw-semibold"><i class="bi bi-exclamation-triangle-fill"></i> این سفارش هنوز در CRM ثبت نشده است — با وارد کردن شماره و زدن دکمه «ثبت دستی اطلاعات مشتری در CRM»، در سیستم ثبت می‌شود.</div>`;
        const deliveredAlert = `
            <div class="alert alert-success border-0 shadow-sm p-3 rounded-3 mt-3 animate__animated animate__fadeIn">
                <h6 class="fw-bold mb-1"><i class="bi bi-check-circle-fill"></i> این سفارش قبلاً تحویل پیک شده است</h6>
                <p class="small mb-0">کد تحویل مرسوله قبلاً در سامانه اسنپ ثبت و تایید شده است ${verifiedAtText ? 'در تاریخ ' + verifiedAtText : ''}.</p>
                ${crmStatusNote}
            </div>
        `;
        if (deskFeedback) deskFeedback.innerHTML = deliveredAlert;
        if (mobFeedback) mobFeedback.innerHTML = deliveredAlert;

        if (btnSubmit) {
            btnSubmit.disabled = true;
            btnSubmit.className = 'btn btn-secondary btn-lg w-100 py-3 fw-bold';
            btnSubmit.innerHTML = '<i class="bi bi-check2-all fs-5"></i><span>این سفارش قبلاً تحویل شده است</span>';
        }
        if (codeInput) {
            codeInput.disabled = true;
            codeInput.value = 'تایید شده';
        }

        if (mobBtnSubmit) {
            mobBtnSubmit.disabled = true;
            mobBtnSubmit.className = 'btn btn-secondary btn-lg w-100 py-3 fw-bold rounded-3';
            mobBtnSubmit.innerHTML = '<i class="bi bi-check2-all fs-5"></i><span>این سفارش قبلاً تحویل شده است</span>';
        }
        if (mobCodeInput) {
            mobCodeInput.disabled = true;
            mobCodeInput.value = 'تایید شده';
        }
    } else {
        if (!isPendingApproval && hasSavedCrm) {
            const prefillHint = `
                <div class="alert alert-info border-0 shadow-sm py-2 px-3 rounded-3 mt-3 small">
                    <i class="bi bi-database-check"></i> اطلاعات قبلی از CRM بارگذاری شد: <strong class="font-monospace" dir="ltr">${escapeHtml(savedPhone || '-')}</strong>
                </div>
            `;
            if (deskFeedback) deskFeedback.innerHTML = prefillHint;
            if (mobFeedback) mobFeedback.innerHTML = prefillHint;
        }
        if (btnSubmit) {
            btnSubmit.disabled = false;
            btnSubmit.className = 'btn btn-success btn-lg w-100 py-3 fw-bold shadow-sm d-flex align-items-center justify-content-center gap-2';
            btnSubmit.innerHTML = '<i class="bi bi-check-circle-fill fs-5"></i><span>تایید تحویل و ثبت اطلاعات مشتری</span>';
        }
        if (codeInput) {
            codeInput.disabled = false;
            codeInput.value = '';
            codeInput.focus();
        }

        if (mobBtnSubmit) {
            mobBtnSubmit.disabled = false;
            mobBtnSubmit.className = 'btn btn-success btn-lg w-100 py-3 fw-bold rounded-3 shadow-sm d-flex align-items-center justify-content-center gap-2';
            mobBtnSubmit.innerHTML = '<i class="bi bi-check-circle-fill fs-5"></i><span>تایید تحویل به پیک</span>';
        }
        if (mobCodeInput) {
            mobCodeInput.disabled = false;
            mobCodeInput.value = '';
            mobCodeInput.focus();
        }
    }
}

/**
 * ثبت و ارسال کد تحویل پیک + ذخیره اطلاعات مشتری
 */
function submitDeliveryCode(e, isMobile = false) {
    e.preventDefault();
    if (!currentLoadedBatch) {
        alert('ابتدا سفارش را استعلام کنید.');
        return;
    }

    if (currentLoadedBatch.isDelivered) {
        alert('این سفارش قبلاً تحویل داده شده است و نیازی به ثبت مجدد کد ندارد.');
        return;
    }

    let code = '';
    let customerPhone = '';
    let addressArea = '';
    let notes = '';

    const deskCodeInput = document.getElementById('delivery-code-input');
    const mobCodeInput = document.getElementById('mobile-delivery-code-input');

    if (isMobile) {
        code = mobCodeInput ? mobCodeInput.value.trim() : '';
        const phoneEl = document.getElementById('mobile-customer-phone-input');
        const areaEl = document.getElementById('mobile-address-area-input');
        const notesEl = document.getElementById('mobile-notes-input');
        customerPhone = phoneEl ? phoneEl.value.trim() : '';
        addressArea = areaEl ? areaEl.value.trim() : '';
        notes = notesEl ? notesEl.value.trim() : '';
    } else {
        code = deskCodeInput ? deskCodeInput.value.trim() : '';
        const phoneEl = document.getElementById('customer-phone-input');
        const areaEl = document.getElementById('address-area-input');
        const notesEl = document.getElementById('notes-input');
        customerPhone = phoneEl ? phoneEl.value.trim() : '';
        addressArea = areaEl ? areaEl.value.trim() : '';
        notes = notesEl ? notesEl.value.trim() : '';
    }

    if (!code) {
        alert('لطفاً کد اعلامی پیک را وارد نمایید.');
        if (isMobile && mobCodeInput) mobCodeInput.focus();
        else if (deskCodeInput) deskCodeInput.focus();
        return;
    }

    const currentPhoneEl = isMobile ? document.getElementById('mobile-customer-phone-input') : document.getElementById('customer-phone-input');
    const currentAreaEl = isMobile ? document.getElementById('mobile-address-area-input') : document.getElementById('address-area-input');
    const currentAreaLabelEl = isMobile ? document.getElementById('mobile-address-area-label') : document.getElementById('address-area-label');

    // ۱. بررسی اجباری بودن شماره موبایل مشتری
    if (!customerPhone) {
        alert('⚠️ فیلد «شماره موبایل مشتری (دریافت از پیک)» اجباری است. لطفاً آن را وارد نمایید.');
        if (currentPhoneEl) {
            currentPhoneEl.classList.add('is-invalid');
            currentPhoneEl.focus();
            currentPhoneEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
            currentPhoneEl.addEventListener('input', function() {
                currentPhoneEl.classList.remove('is-invalid');
            }, { once: true });
        }
        return;
    }

    // ۲. در صورت خالی بودن محدوده آدرس، هشدار داده شود و فیلد با رنگ و فونت بولد و بزرگتر مشخص شود
    if (!addressArea) {
        if (currentAreaEl) {
            currentAreaEl.classList.add('address-area-highlight');
            if (currentAreaLabelEl) currentAreaLabelEl.classList.add('address-label-highlight');
            currentAreaEl.focus();
            currentAreaEl.scrollIntoView({ behavior: 'smooth', block: 'center' });

            const clearAreaHighlight = () => {
                currentAreaEl.classList.remove('address-area-highlight');
                if (currentAreaLabelEl) currentAreaLabelEl.classList.remove('address-label-highlight');
            };
            currentAreaEl.addEventListener('input', clearAreaHighlight, { once: true });
        }

        const confirmProceed = confirm('⚠️ توجه: فیلد «محدوده آدرس / محله مقصد» هنوز خالی است!\n\nپر کردن این فیلد برای ثبت اطلاعات دقیق مشتری توصیه می‌شود.\nآیا مایلید ابتدا این فیلد را تکمیل کنید؟\n\n- برای تکمیل آدرس: روی دکمه Cancel (انصراف) کلیک کنید.\n- برای ثبت بدون آدرس: روی دکمه OK (تایید) کلیک کنید.');
        if (!confirmProceed) {
            if (currentAreaEl) currentAreaEl.focus();
            return;
        }
    }

    const btn = document.getElementById('btn-verify-submit');
    const mobBtn = document.getElementById('mobile-btn-verify-submit');
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال تایید با اسنپ‌شاپ...';
    }
    if (mobBtn) {
        mobBtn.disabled = true;
        mobBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال تایید با اسنپ‌شاپ...';
    }

    const formData = new FormData();
    formData.append('code', code);
    formData.append('order_number', currentLoadedBatch.orderNumber);
    formData.append('tracking_id', currentLoadedBatch.trackingId);
    formData.append('customer_name', currentLoadedBatch.customerName);
    formData.append('customer_phone', customerPhone);
    formData.append('address_area', addressArea);
    formData.append('biker_name', currentLoadedBatch.bikerName);
    formData.append('biker_phone', currentLoadedBatch.bikerPhone);
    formData.append('total_price', currentLoadedBatch.totalPrice);
    formData.append('items_summary', currentLoadedBatch.itemsSummary);
    const resolvedPanelId = (currentLoadedBatch.panelId && currentLoadedBatch.panelId !== 'all')
        ? currentLoadedBatch.panelId
        : (currentActivePanelId !== 'all' ? currentActivePanelId : '');
    formData.append('notes', notes);
    formData.append('panel_id', resolvedPanelId);

    fetch('snapp_action.php?action=verify_pickup', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(res => {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-check-circle-fill fs-5"></i><span>تایید تحویل و ثبت اطلاعات مشتری</span>';
        }
        if (mobBtn) {
            mobBtn.disabled = false;
            mobBtn.innerHTML = '<i class="bi bi-check-circle-fill fs-5"></i><span>تایید تحویل به پیک</span>';
        }

        if (res.success) {
            // بازخورد موفقیت‌آمیز
            const successHtml = `
                <div class="alert alert-success border-0 shadow-sm p-3 rounded-3 animate__animated animate__bounceIn mb-3">
                    <h6 class="fw-bold mb-1"><i class="bi bi-check-circle-fill"></i> تحویل با موفقیت ثبت و مشتری به بانک اطلاعاتی افزوده شد!</h6>
                    <p class="small mb-0">کالای سفارش ${currentLoadedBatch.orderNumber} با کد ${code} به پیک تحویل داده شد.</p>
                </div>
            `;
            const deskFeedback = document.getElementById('search-feedback');
            const mobFeedback = document.getElementById('mobile-search-feedback');
            if (deskFeedback) deskFeedback.innerHTML = successHtml;
            if (mobFeedback) mobFeedback.innerHTML = successHtml;

            // ریست فرم
            const deskHandoverBox = document.getElementById('handover-action-box');
            const mobHandoverBox = document.getElementById('mobile-handover-action-box');
            if (deskHandoverBox) deskHandoverBox.classList.add('d-none');
            if (mobHandoverBox) mobHandoverBox.classList.add('d-none');

            // پاکسازی فیلدهای ورودی و حذف استایل‌های هشدار
            ['customer-phone-input', 'address-area-input', 'notes-input', 'mobile-customer-phone-input', 'mobile-address-area-input', 'mobile-notes-input'].forEach(id => {
                const el = document.getElementById(id);
                if (el) {
                    el.value = '';
                    el.classList.remove('address-area-highlight', 'is-invalid');
                }
            });
            const deskAreaLabel = document.getElementById('address-area-label');
            const mobAreaLabel = document.getElementById('mobile-address-area-label');
            if (deskAreaLabel) deskAreaLabel.classList.remove('address-label-highlight');
            if (mobAreaLabel) mobAreaLabel.classList.remove('address-label-highlight');

            const deskQueryInput = document.getElementById('order-query-input');
            const mobQueryInput = document.getElementById('mobile-order-query-input');
            if (deskQueryInput) {
                deskQueryInput.value = '';
                deskQueryInput.focus();
            }
            if (mobQueryInput) {
                mobQueryInput.value = '';
                mobQueryInput.focus();
            }

            currentLoadedBatch = null;

            // صدای بوق موفقیت
            playSuccessBeep();

            // به‌روزرسانی جداول
            loadExpressOrdersList();
            loadSavedCustomersList(1);
        } else {
            alert('خطا در تایید کد پیک: ' + (res.message || 'کد نامعتبر است.'));
            if (isMobile && mobCodeInput) {
                mobCodeInput.select();
                mobCodeInput.focus();
            } else if (deskCodeInput) {
                deskCodeInput.select();
                deskCodeInput.focus();
            }
        }
    })
    .catch(err => {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-check-circle-fill fs-5"></i><span>تایید تحویل و ثبت اطلاعات مشتری</span>';
        }
        if (mobBtn) {
            mobBtn.disabled = false;
            mobBtn.innerHTML = '<i class="bi bi-check-circle-fill fs-5"></i><span>تایید تحویل به پیک</span>';
        }
        alert('خطا در ارتباط با سرور.');
    });
}

function playSuccessBeep() {
    try {
        const ctx = new (window.AudioContext || window.webkitAudioContext)();
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.type = 'sine';
        osc.frequency.setValueAtTime(800, ctx.currentTime);
        gain.gain.setValueAtTime(0.1, ctx.currentTime);
        osc.connect(gain);
        gain.connect(ctx.destination);
        osc.start();
        osc.stop(ctx.currentTime + 0.2);
    } catch(e) {}
}

function refreshActiveBatches() {
    loadExpressOrdersList();
}

let currentExpressStatusFilter = 'all';

function setExpressStatusFilter(statusKey) {
    currentExpressStatusFilter = statusKey || 'all';
    document.querySelectorAll('.express-status-pill').forEach(btn => {
        const st = btn.getAttribute('data-status');
        const active = (st === currentExpressStatusFilter);
        btn.classList.remove('btn-primary', 'btn-warning', 'btn-success', 'btn-outline-primary', 'btn-outline-warning', 'btn-outline-success');
        if (st === 'pending') {
            btn.classList.add(active ? 'btn-warning' : 'btn-outline-warning', 'text-dark');
        } else if (st === 'delivered') {
            btn.classList.add(active ? 'btn-success' : 'btn-outline-success');
        } else {
            btn.classList.add(active ? 'btn-primary' : 'btn-outline-primary');
        }
    });
    loadExpressOrdersList();
}

/**
 * تایید سفارش اکسپرس و درخواست پیک از طریق API اتوماسیون
 */
function approveExpressOrder(orderNumber, pickupSelectId = null, btnEl = null, explicitPanelId = null) {
    if (!orderNumber) return;
    let pickupTime = '';
    if (pickupSelectId) {
        const sel = document.getElementById(pickupSelectId);
        if (sel) pickupTime = sel.value.trim();
    }

    const prevHtml = btnEl ? btnEl.innerHTML : '';
    if (btnEl) {
        btnEl.disabled = true;
        btnEl.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال تایید...';
    }

    const targetPanelId = explicitPanelId
        || (currentLoadedBatch && String(currentLoadedBatch.orderNumber) === String(orderNumber) ? currentLoadedBatch.panelId : '')
        || (currentActivePanelId !== 'all' ? currentActivePanelId : '');

    const formData = new FormData();
    formData.append('order_number', orderNumber);
    if (pickupTime) formData.append('pickup_time', pickupTime);
    if (targetPanelId) formData.append('panel_id', targetPanelId);

    fetch('snapp_action.php?action=approve_express_order', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(res => {
        if (btnEl) {
            btnEl.disabled = false;
            btnEl.innerHTML = prevHtml;
        }
        if (res.success) {
            playSuccessBeep();
            alert('✅ ' + (res.message || 'سفارش تایید و پیک درخواست شد.'));
            loadExpressOrdersList();
            if (currentLoadedBatch && String(currentLoadedBatch.orderNumber) === String(orderNumber)) {
                searchOrder(null, 'desktop', orderNumber, targetPanelId || null);
            }
        } else {
            alert('❌ ' + (res.message || 'خطا در تایید سفارش.'));
        }
    })
    .catch(() => {
        if (btnEl) {
            btnEl.disabled = false;
            btnEl.innerHTML = prevHtml;
        }
        alert('خطا در ارتباط با سرور.');
    });
}

/**
 * دریافت لیست سفارش‌های اکسپرس از API اتوماسیون اسنپ‌شاپ
 */
function loadExpressOrdersList() {
    const tbody = document.getElementById('express-orders-tbody');
    const badge = document.getElementById('express-orders-count-badge');
    const mobContainer = document.getElementById('mobile-express-orders-container');
    const mobBadge = document.getElementById('mobile-express-badge');
    const mobCountText = document.getElementById('mobile-express-count-text');

    if (tbody) {
        tbody.innerHTML = `
            <tr>
                <td colspan="9" class="py-4 text-center text-muted">
                    <div class="spinner-border spinner-border-sm text-primary me-1" role="status"></div>
                    در حال دریافت لیست سفارش‌های اکسپرس از اسنپ‌شاپ...
                </td>
            </tr>
        `;
    }

    if (mobContainer) {
        mobContainer.innerHTML = `
            <div class="text-center py-4 text-muted">
                <div class="spinner-border spinner-border-sm text-primary mb-2" role="status"></div>
                <div>در حال دریافت سفارش‌های اکسپرس...</div>
            </div>
        `;
    }

    const statusParam = currentExpressStatusFilter && currentExpressStatusFilter !== 'all'
        ? `&status=${encodeURIComponent(currentExpressStatusFilter)}`
        : '';

    fetch(`snapp_action.php?action=get_express_orders&page=1${statusParam}&panel_id=${encodeURIComponent(currentActivePanelId)}`)
        .then(res => res.json())
        .then(res => {
            if (!res.success || !res.data || res.data.length === 0) {
                allExpressOrdersCache = [];
                if (tbody) {
                    tbody.innerHTML = `
                        <tr>
                            <td colspan="9" class="py-4 text-center text-muted">
                                <i class="bi bi-inbox fs-4 d-block mb-1"></i>
                                هیچ سفارش اکسپرسی در حال حاضر یافت نشد.
                            </td>
                        </tr>
                    `;
                }
                if (badge) badge.innerText = '۰ سفارش';
                if (mobBadge) mobBadge.innerText = '۰';
                if (mobCountText) mobCountText.innerText = 'هیچ سفارشی یافت نشد';
                if (mobContainer) {
                    mobContainer.innerHTML = `
                        <div class="mobile-card text-center py-4 text-muted">
                            <i class="bi bi-inbox fs-3 d-block mb-2 text-secondary"></i>
                            <div class="fw-bold small">هیچ سفارش اکسپرسی در این پنل یافت نشد.</div>
                        </div>
                    `;
                }
                return;
            }

            const orders = res.data;
            allExpressOrdersCache = orders;
            if (badge) badge.innerText = `${orders.length} سفارش اخیر`;
            if (mobBadge) mobBadge.innerText = orders.length;
            if (mobCountText) mobCountText.innerText = `${orders.length} سفارش ثبت‌شده`;

            if (tbody) tbody.innerHTML = '';
            if (mobContainer) mobContainer.innerHTML = '';

            orders.forEach((order, index) => {
                const orderNum = order.order_number || '-';
                const trackingId = order.tracking_id || '-';
                const customerName = `${order.first_name || ''} ${order.last_name || ''}`.trim() || 'مشتری اسنپ';
                const price = order.total_price ? Number(order.total_price).toLocaleString('fa-IR') + ' تومان' : '-';
                
                // اطلاعات پیک
                let bikerText = '<span class="text-muted small">تعیین نشده</span>';
                let bikerRawName = '';
                let bikerRawPhone = '';
                if (order.shipment && order.shipment.biker_info && order.shipment.biker_info.full_name) {
                    bikerRawName = order.shipment.biker_info.full_name;
                    bikerRawPhone = order.shipment.biker_info.mobile || '';
                    bikerText = `<div class="fw-bold text-dark small">${bikerRawName}</div><div class="text-muted small font-monospace">${bikerRawPhone}</div>`;
                }

                // وضعیت سفارش و پیک
                let statusBadge = '<span class="badge bg-secondary">نامشخص</span>';
                let mobStatusBadge = '<span class="badge bg-secondary small">نامشخص</span>';
                let isDelivered = false;
                let isPendingApproval = false;

                if ((order.shipment && order.shipment.status === 'delivered_to_the_biker') || order.pop_code_verified_at || order.status === 'delivered') {
                    statusBadge = '<span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1"><i class="bi bi-check-all"></i> تحویل شده</span>';
                    mobStatusBadge = '<span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1 small"><i class="bi bi-check-all"></i> تحویل شده</span>';
                    isDelivered = true;
                } else if (order.status === 'canceled' || order.status === 'nfc' || order.status === 'auto_nfc') {
                    const cancelText = order.status === 'canceled' ? 'لغو شده' : 'عدم تامین';
                    statusBadge = `<span class="badge bg-danger-subtle text-danger border border-danger-subtle px-2 py-1">${cancelText}</span>`;
                    mobStatusBadge = `<span class="badge bg-danger-subtle text-danger border border-danger-subtle px-2 py-1 small">${cancelText}</span>`;
                } else if (order.status === 'pending') {
                    statusBadge = '<span class="badge bg-warning text-dark px-2 py-1"><i class="bi bi-bell-fill"></i> در انتظار تایید</span>';
                    mobStatusBadge = '<span class="badge bg-warning text-dark px-2 py-1 small">در انتظار تایید</span>';
                    isPendingApproval = true;
                } else {
                    statusBadge = '<span class="badge bg-primary-subtle text-primary border border-primary-subtle px-2 py-1"><i class="bi bi-hourglass-split"></i> آماده تحویل به پیک</span>';
                    mobStatusBadge = '<span class="badge bg-primary-subtle text-primary border border-primary-subtle px-2 py-1 small">آماده تحویل پیک</span>';
                }

                const deliveryTime = order.created_at ? order.created_at.substring(0, 16) : '-';
                const orderPanelId = order._panel_id || '';
                const orderPanelLabel = order._panel_label || '';
                const storeBadgeHtml = orderPanelLabel
                    ? `<div class="mt-1"><span class="badge bg-info-subtle text-info-emphasis border border-info-subtle" style="font-size: 0.7rem;"><i class="bi bi-shop"></i> ${escapeHtml(orderPanelLabel)}</span></div>`
                    : '';
                const storeBadgeInline = orderPanelLabel
                    ? `<span class="badge bg-info-subtle text-info-emphasis border border-info-subtle ms-1" style="font-size: 0.68rem;"><i class="bi bi-shop"></i> ${escapeHtml(orderPanelLabel)}</span>`
                    : '';
                const savedPhone = order.saved_customer_phone || '';
                const hasCrm = Boolean(order.saved_crm_registered || savedPhone || order.saved_address_area);
                const crmBtnClass = hasCrm ? 'btn-outline-primary' : 'btn-outline-warning text-dark';
                const crmBtnText = hasCrm
                    ? (savedPhone ? `ویرایش CRM (${escapeHtml(savedPhone)})` : 'ویرایش CRM')
                    : 'ثبت دستی CRM';

                // ردیف دسکتاپ
                if (tbody) {
                    const approveBtnDesk = isPendingApproval
                        ? `<button type="button" class="btn btn-sm btn-warning rounded-pill px-3 fw-bold"
                                   onclick="approveExpressOrder('${orderNum}', null, this, '${escapeHtml(orderPanelId)}')"
                                   title="تایید سفارش و درخواست پیک">
                               <i class="bi bi-check2-circle"></i> تایید و درخواست پیک
                           </button>`
                        : '';
                    tbody.innerHTML += `
                        <tr>
                            <td class="text-muted small">${index + 1}</td>
                            <td class="fw-bold text-primary font-monospace">${orderNum}${storeBadgeHtml}</td>
                            <td class="fw-bold text-dark font-monospace"><span class="badge bg-light text-dark border">${trackingId}</span></td>
                            <td>${customerName}</td>
                            <td>${bikerText}</td>
                            <td class="fw-bold text-secondary">${price}</td>
                            <td>${statusBadge}</td>
                            <td class="small text-muted">${deliveryTime}</td>
                            <td>
                                <div class="d-flex flex-wrap justify-content-center gap-1">
                                    ${approveBtnDesk}
                                    <button class="btn btn-sm ${isDelivered ? 'btn-outline-secondary' : 'btn-success'} rounded-pill px-3" 
                                            onclick="selectOrderForDelivery('${orderNum}', '${escapeHtml(orderPanelId)}')">
                                        <i class="bi ${isDelivered ? 'bi-eye' : 'bi-box-seam'}"></i>
                                        ${isDelivered ? 'مشاهده اقلام' : 'ثبت تحویل پیک'}
                                    </button>
                                    <button type="button" class="btn btn-sm ${crmBtnClass} rounded-pill px-2 fw-semibold"
                                            onclick="openExpressOrderCrmModal(${index})"
                                            title="ثبت یا ویرایش شماره و آدرس مشتری در CRM">
                                        <i class="bi ${hasCrm ? 'bi-pencil-square' : 'bi-person-plus'}"></i>
                                        <span class="small">${crmBtnText}</span>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    `;
                }

                // کارت لمسی نسخه موبایل
                if (mobContainer) {
                    const approveBtnMob = isPendingApproval
                        ? `<button type="button" class="btn btn-sm btn-warning w-100 py-2 fw-bold rounded-3 shadow-sm d-flex align-items-center justify-content-center gap-1"
                                   onclick="approveExpressOrder('${orderNum}', null, this, '${escapeHtml(orderPanelId)}')">
                               <i class="bi bi-check2-circle"></i>
                               <span>تایید و درخواست پیک</span>
                           </button>`
                        : '';
                    mobContainer.innerHTML += `
                        <div class="mobile-card mobile-express-order-card" data-order-number="${orderNum}" data-customer-name="${customerName}">
                            <div class="mobile-card-header bg-light bg-opacity-50">
                                <div>
                                    <span class="fw-bold text-primary font-monospace" style="font-size: 0.95rem;">${orderNum}</span>
                                    <span class="badge bg-light text-dark border font-monospace ms-1" style="font-size: 0.7rem;">${trackingId}</span>
                                    ${storeBadgeInline}
                                </div>
                                <div>
                                    ${mobStatusBadge}
                                </div>
                            </div>
                            <div class="mobile-card-body">
                                <div class="d-flex justify-content-between align-items-center mb-2 pb-2 border-bottom">
                                    <span class="text-muted small"><i class="bi bi-person me-1"></i> خریدار:</span>
                                    <span class="fw-bold text-dark small">${customerName}</span>
                                </div>
                                <div class="d-flex justify-content-between align-items-center mb-2 pb-2 border-bottom">
                                    <span class="text-muted small"><i class="bi bi-bicycle me-1"></i> پیک:</span>
                                    <div class="text-end">
                                        <span class="small fw-bold">${bikerRawName || 'تعیین نشده'}</span>
                                        ${bikerRawPhone ? `<a href="tel:${bikerRawPhone}" class="mobile-call-pill ms-1"><i class="bi bi-telephone-fill"></i> تماس</a>` : ''}
                                    </div>
                                </div>
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <span class="text-muted small"><i class="bi bi-cash me-1"></i> مبلغ کل:</span>
                                    <span class="fw-bold text-secondary small">${price}</span>
                                </div>
                                <div class="d-flex flex-column gap-2">
                                    ${approveBtnMob}
                                    <button class="btn btn-sm ${isDelivered ? 'btn-outline-secondary' : 'btn-success'} w-100 py-2 fw-bold rounded-3 shadow-sm d-flex align-items-center justify-content-center gap-1"
                                            onclick="selectOrderForDelivery('${orderNum}', '${escapeHtml(orderPanelId)}')">
                                        <i class="bi ${isDelivered ? 'bi-eye' : 'bi-box-seam'}"></i>
                                        <span>${isDelivered ? 'مشاهده جزئیات سفارش' : 'تحویل به پیک'}</span>
                                    </button>
                                    <button type="button" class="btn btn-sm ${crmBtnClass} w-100 py-2 fw-bold rounded-3 d-flex align-items-center justify-content-center gap-1"
                                            onclick="openExpressOrderCrmModal(${index})">
                                        <i class="bi ${hasCrm ? 'bi-pencil-square' : 'bi-person-plus'}"></i>
                                        <span>${crmBtnText}</span>
                                    </button>
                                </div>
                            </div>
                        </div>
                    `;
                }
            });
        })
        .catch(err => {
            if (tbody) {
                tbody.innerHTML = `
                    <tr>
                        <td colspan="9" class="py-4 text-center text-danger">
                            خطا در دریافت لیست سفارش‌ها از سرور اسنپ‌شاپ.
                        </td>
                    </tr>
                `;
            }
            if (mobContainer) {
                mobContainer.innerHTML = `
                    <div class="mobile-card text-center py-4 text-danger">
                        خطا در دریافت سفارش‌ها از سرور اسنپ‌شاپ.
                    </div>
                `;
            }
        });
}

/**
 * فیلتر سریع کارت‌های سفارش در نسخه موبایل
 */
function filterMobileExpressCards() {
    const val = (document.getElementById('mobile-express-search-filter').value || '').trim().toLowerCase();
    const cards = document.querySelectorAll('.mobile-express-order-card');
    cards.forEach(card => {
        const orderNum = (card.getAttribute('data-order-number') || '').toLowerCase();
        const custName = (card.getAttribute('data-customer-name') || '').toLowerCase();
        if (!val || orderNum.includes(val) || custName.includes(val)) {
            card.classList.remove('d-none');
        } else {
            card.classList.add('d-none');
        }
    });
}

/**
 * انتخاب مستقیم سفارش از جدول جهت تحویل به پیک
 */
// پشتیبانی از انتخاب مستقیم در نسخه موبایل (کارت‌ها) و دسکتاپ (جدول)
function selectOrderForDelivery(orderNumber, panelId = null) {
    const deskInput = document.getElementById('order-query-input');
    const mobInput = document.getElementById('mobile-order-query-input');
    if (deskInput) deskInput.value = orderNumber;
    if (mobInput) mobInput.value = orderNumber;

    // سوئیچ به تب تحویل سریع در نمای موبایل
    switchMobileTab('handover');

    searchOrder(null, 'desktop', orderNumber, panelId || null);
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

/**
 * دریافت لیست سفارشات اسنپ از جداول CRM یکپارچه (جایگزین snapp_customers قدیمی)
 * پشتیبانی از چندپنل: نام و کد پنل در هر ردیف نمایش داده می‌شود
 */
let currentCrmPage = 1;
const CRM_COLUMNS_STORAGE_KEY = 'snapp_crm_visible_columns_v1';
const CRM_COLUMNS_DEF = [
    { key: 'row_index', label: 'ردیف (#)', compact: false },
    { key: 'order_number', label: 'شماره سفارش', compact: true },
    { key: 'customer_name', label: 'نام خریدار', compact: true },
    { key: 'customer_phone', label: 'شماره موبایل مشتری', compact: true },
    { key: 'address_area', label: 'محدوده آدرس / محله', compact: true },
    { key: 'biker_info', label: 'نام و شماره پیک', compact: false },
    ...(CAN_VIEW_PRICES ? [{ key: 'total_price', label: 'مبلغ فاکتور', compact: true }] : []),
    { key: 'items_summary', label: 'اقلام سفارش', compact: false },
    { key: 'panel_label', label: 'پنل اسنپ', compact: false },
    { key: 'created_at', label: 'تاریخ ثبت', compact: false },
    { key: 'actions', label: 'عملیات (ویرایش)', compact: true }
];
let crmVisibleColumns = new Set(CRM_COLUMNS_DEF.map(c => c.key));

function initCrmColumnsControl() {
    try {
        const raw = localStorage.getItem(CRM_COLUMNS_STORAGE_KEY);
        if (raw) {
            const parsed = JSON.parse(raw);
            if (Array.isArray(parsed) && parsed.length > 0) {
                const validKeys = new Set(CRM_COLUMNS_DEF.map(c => c.key));
                const filtered = parsed.filter(k => validKeys.has(k));
                if (filtered.length > 0) {
                    crmVisibleColumns = new Set(filtered);
                }
            }
        }
    } catch (e) {}

    renderCrmColumnsChecklist();
    applyCrmColumnVisibility();
}

function getVisibleCrmColumnsCount() {
    return Math.max(1, crmVisibleColumns.size);
}

function renderCrmColumnsChecklist() {
    const container = document.getElementById('crm-columns-checklist');
    if (!container) return;

    container.innerHTML = CRM_COLUMNS_DEF.map(col => {
        const checked = crmVisibleColumns.has(col.key) ? 'checked' : '';
        const inputId = `crm-col-chk-${col.key}`;
        return `
            <label class="form-check d-flex align-items-center justify-content-between py-1 px-2 rounded-2 mb-0"
                   for="${inputId}" style="cursor: pointer; background: ${checked ? '#f0fdf4' : 'transparent'};">
                <span class="form-check-label small text-dark">${escapeHtml(col.label)}</span>
                <input class="form-check-input m-0" type="checkbox" id="${inputId}" value="${col.key}"
                       ${checked} onchange="toggleCrmColumn('${col.key}', this.checked)">
            </label>
        `;
    }).join('');
}

function toggleCrmColumn(colKey, isChecked) {
    if (!isChecked && crmVisibleColumns.size <= 1) {
        renderCrmColumnsChecklist();
        return;
    }
    if (isChecked) {
        crmVisibleColumns.add(colKey);
    } else {
        crmVisibleColumns.delete(colKey);
    }
    saveAndApplyCrmColumns();
}

function setCrmColumnsPreset(mode) {
    if (mode === 'compact') {
        crmVisibleColumns = new Set(CRM_COLUMNS_DEF.filter(c => c.compact).map(c => c.key));
    } else {
        crmVisibleColumns = new Set(CRM_COLUMNS_DEF.map(c => c.key));
    }
    saveAndApplyCrmColumns();
}

function saveAndApplyCrmColumns() {
    try {
        localStorage.setItem(CRM_COLUMNS_STORAGE_KEY, JSON.stringify(Array.from(crmVisibleColumns)));
    } catch (e) {}
    renderCrmColumnsChecklist();
    applyCrmColumnVisibility();
}

function applyCrmColumnVisibility() {
    const styleEl = document.getElementById('crm-column-visibility-style');
    if (styleEl) {
        const hiddenRules = CRM_COLUMNS_DEF
            .filter(c => !crmVisibleColumns.has(c.key))
            .map(c => `#crm-customers-table [data-crm-col="${c.key}"] { display: none !important; }`);
        styleEl.textContent = hiddenRules.join('\n');
    }

    const badgeEl = document.getElementById('crm-visible-cols-badge');
    if (badgeEl) {
        badgeEl.innerText = `${crmVisibleColumns.size}/${CRM_COLUMNS_DEF.length}`;
    }
}

function loadSavedCustomersList(page = 1) {
    currentCrmPage = page;
    const tbody = document.getElementById('saved-customers-tbody');
    const deskSearchVal = document.getElementById('customer-search-input') ? document.getElementById('customer-search-input').value.trim() : '';
    const mobSearchVal = document.getElementById('mobile-customer-search-input') ? document.getElementById('mobile-customer-search-input').value.trim() : '';
    const searchVal = deskSearchVal || mobSearchVal;

    const countText = document.getElementById('customers-total-count-text');
    const mobCountText = document.getElementById('mobile-customers-total-count-text');
    const mobContainer = document.getElementById('mobile-saved-customers-container');
    const totalCols = getVisibleCrmColumnsCount();

    if (tbody) {
        tbody.innerHTML = `
            <tr>
                <td colspan="${totalCols}" class="py-4 text-center text-muted">
                    <div class="spinner-border spinner-border-sm text-success me-1" role="status"></div>
                    در حال بارگذاری اطلاعات مشتریان...
                </td>
            </tr>
        `;
    }

    if (mobContainer) {
        mobContainer.innerHTML = `
            <div class="text-center py-4 text-muted">
                <div class="spinner-border spinner-border-sm text-success mb-2" role="status"></div>
                <div>در حال بارگذاری اطلاعات مشتریان CRM...</div>
            </div>
        `;
    }

    fetch(`crm_action.php?action=get_snapp_orders&page=${page}&search=${encodeURIComponent(searchVal)}`)
        .then(res => res.json())
        .then(res => {
            if (!res.success || !res.data || res.data.length === 0) {
                if (tbody) {
                    tbody.innerHTML = `
                        <tr>
                            <td colspan="${totalCols}" class="py-5 text-center text-muted">
                                <i class="bi bi-people fs-2 d-block mb-2 text-secondary opacity-50"></i>
                                <div class="fw-bold">هنوز سفارشی در بانک اطلاعات مشتریان ثبت نشده است.</div>
                                <small class="text-muted">با ثبت اولین کد تحویل پیک، مشخصات مشتریان به طور خودکار به این جدول افزوده می‌شود.</small>
                            </td>
                        </tr>
                    `;
                }
                if (mobContainer) {
                    mobContainer.innerHTML = `
                        <div class="mobile-card crm-mobile-card text-center py-4 text-muted p-3">
                            <i class="bi bi-people fs-2 d-block mb-2 text-secondary opacity-50"></i>
                            <div class="fw-bold small">هنوز سفارشی در بانک مشتریان ثبت نشده است.</div>
                            <small class="text-muted d-block mt-1">با ثبت اولین تحویل پیک، اطلاعات در اینجا نمایش داده می‌شود.</small>
                        </div>
                    `;
                }
                if (countText) countText.innerText = 'تعداد کل سفارشات: ۰';
                if (mobCountText) mobCountText.innerText = 'تعداد کل: ۰';
                renderCustomersPagination(1, 1);
                return;
            }

            if (countText) countText.innerText = `تعداد کل سفارشات: ${res.total}`;
            if (mobCountText) mobCountText.innerText = `تعداد کل: ${res.total}`;

            if (tbody) tbody.innerHTML = '';
            if (mobContainer) mobContainer.innerHTML = '';

            res.data.forEach((row, index) => {
                const phone = row.customer_phone
                    ? `<span class="badge bg-light text-dark border font-monospace" style="font-size: 0.78rem;">${escapeHtml(row.customer_phone)}</span>`
                    : '<span class="text-muted small">ثبت نشده</span>';

                const rawArea = (row.address_area || row.destination_address || '').trim();
                const areaBadgeDesktop = rawArea
                    ? `<span class="badge bg-danger-subtle text-danger border border-danger-subtle px-2 py-1 crm-badge-wrap" title="${escapeHtml(rawArea)}"><i class="bi bi-geo-alt"></i> ${escapeHtml(rawArea)}</span>`
                    : '<span class="text-muted small">-</span>';

                const areaBadgeMobile = rawArea
                    ? `<span class="badge bg-danger-subtle text-danger border border-danger-subtle px-2 py-1 crm-badge-wrap text-end" style="max-width: 100%; font-size: 0.78rem;" title="${escapeHtml(rawArea)}"><i class="bi bi-geo-alt"></i> ${escapeHtml(rawArea)}</span>`
                    : '<span class="text-muted small">ثبت نشده</span>';

                const price = row.total_price
                    ? Number(row.total_price).toLocaleString('fa-IR') + ' تومان'
                    : '-';

                const bikerDesktop = row.biker_name
                    ? `${escapeHtml(row.biker_name)} <span class="text-muted small font-monospace">(${escapeHtml(row.biker_phone || '')})</span>`
                    : '-';

                const date = row.created_at ? row.created_at.substring(0, 16) : '-';

                const itemsDesktop = row.items_summary
                    ? `<small class="text-truncate d-inline-block" style="max-width: 155px;" title="${escapeHtml(row.items_summary)}">${escapeHtml(row.items_summary)}</small>`
                    : '-';

                // نمایش پنل: badge رنگی بر اساس seller_code
                const panelBadge = row.panel_label
                    ? `<span class="badge bg-primary-subtle text-primary border border-primary-subtle px-2 py-1" style="font-size: 0.73rem;">
                           <i class="bi bi-shop"></i> ${escapeHtml(row.panel_label)}
                       </span>`
                    : '<span class="text-muted small">-</span>';

                const safeOrderNum = JSON.stringify(row.order_number || '');
                const safeCustName = JSON.stringify(row.customer_name || 'مشتری اسنپ‌شاپ');
                const safePhone = JSON.stringify(row.customer_phone || '');
                const safeArea = JSON.stringify(row.address_area || row.destination_address || '');

                const priceCol = CAN_VIEW_PRICES ? `<td data-crm-col="total_price" class="fw-bold font-monospace text-secondary text-nowrap">${price}</td>` : '';

                // ردیف جدول دسکتاپ
                if (tbody) {
                    tbody.innerHTML += `
                        <tr>
                            <td data-crm-col="row_index" class="text-muted small">${(page - 1) * 20 + index + 1}</td>
                            <td data-crm-col="order_number" class="fw-bold font-monospace text-primary text-nowrap">${escapeHtml(row.order_number || '-')}</td>
                            <td data-crm-col="customer_name" class="fw-bold text-dark">${escapeHtml(row.customer_name || 'مشتری اسنپ')}</td>
                            <td data-crm-col="customer_phone" class="text-nowrap">${phone}</td>
                            <td data-crm-col="address_area" class="crm-col-area">${areaBadgeDesktop}</td>
                            <td data-crm-col="biker_info" class="small">${bikerDesktop}</td>
                            ${priceCol}
                            <td data-crm-col="items_summary" class="crm-col-items text-end">${itemsDesktop}</td>
                            <td data-crm-col="panel_label">${panelBadge}</td>
                            <td data-crm-col="created_at" class="small text-muted font-monospace text-nowrap">${date}</td>
                            <td data-crm-col="actions">
                                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-2 py-1 shadow-sm d-inline-flex align-items-center gap-1 fw-bold"
                                        onclick='openEditCustomerModal(${safeOrderNum}, ${safeCustName}, ${safePhone}, ${safeArea})'
                                        title="ویرایش شماره تماس و محدوده آدرس">
                                    <i class="bi bi-pencil-square"></i>
                                    <span>ویرایش</span>
                                </button>
                            </td>
                        </tr>
                    `;
                }

                // کارت لمسی موبایل برای هر مشتری CRM
                if (mobContainer) {
                    mobContainer.innerHTML += `
                        <div class="mobile-card crm-mobile-card">
                            <div class="mobile-card-header bg-light bg-opacity-50 d-flex flex-wrap align-items-center justify-content-between gap-2 py-2 px-3">
                                <div class="d-flex align-items-center gap-1 flex-wrap min-w-0">
                                    <span class="fw-bold text-primary font-monospace" style="font-size: 0.95rem;">${escapeHtml(row.order_number || '-')}</span>
                                    ${row.panel_label ? `<span class="badge bg-primary-subtle text-primary border border-primary-subtle" style="font-size: 0.7rem;">${escapeHtml(row.panel_label)}</span>` : ''}
                                </div>
                                <span class="text-muted small font-monospace" style="font-size: 0.72rem;">${date}</span>
                            </div>
                            <div class="mobile-card-body p-3">
                                <div class="d-flex justify-content-between align-items-center mb-2 pb-2 border-bottom">
                                    <span class="text-muted small text-nowrap"><i class="bi bi-person text-secondary me-1"></i> نام مشتری:</span>
                                    <span class="fw-bold text-dark text-truncate ms-2" style="max-width: 65%;" title="${escapeHtml(row.customer_name || 'مشتری اسنپ')}">${escapeHtml(row.customer_name || 'مشتری اسنپ')}</span>
                                </div>
                                <div class="d-flex justify-content-between align-items-center mb-2 pb-2 border-bottom">
                                    <span class="text-muted small text-nowrap"><i class="bi bi-telephone text-primary me-1"></i> شماره موبایل:</span>
                                    <div class="ms-2">
                                        ${row.customer_phone ? `<a href="tel:${escapeHtml(row.customer_phone)}" class="mobile-call-pill font-monospace"><i class="bi bi-telephone-fill"></i> ${escapeHtml(row.customer_phone)}</a>` : '<span class="text-muted small">ثبت نشده</span>'}
                                    </div>
                                </div>
                                <div class="d-flex justify-content-between align-items-start mb-2 pb-2 border-bottom">
                                    <span class="text-muted small text-nowrap"><i class="bi bi-geo-alt text-danger me-1"></i> محدوده محله:</span>
                                    <div class="text-end min-w-0 ms-2" style="max-width: 65%;">
                                        ${areaBadgeMobile}
                                    </div>
                                </div>
                                <div class="d-flex justify-content-between align-items-start mb-2 pb-2 border-bottom">
                                    <span class="text-muted small text-nowrap"><i class="bi bi-bicycle text-success me-1"></i> پیک تحویل:</span>
                                    <div class="text-end min-w-0 ms-2" style="max-width: 65%;">
                                        <span class="small fw-semibold d-block">${escapeHtml(row.biker_name || 'تعیین‌نشده')}</span>
                                        ${row.biker_phone ? `<a href="tel:${escapeHtml(row.biker_phone)}" class="text-muted small text-decoration-none font-monospace"><i class="bi bi-telephone"></i> ${escapeHtml(row.biker_phone)}</a>` : ''}
                                    </div>
                                </div>
                                ${CAN_VIEW_PRICES ? `
                                <div class="d-flex justify-content-between align-items-center mb-2 pb-2 border-bottom">
                                    <span class="text-muted small text-nowrap"><i class="bi bi-cash text-success me-1"></i> مبلغ فاکتور:</span>
                                    <span class="fw-bold font-monospace text-secondary small ms-2">${price}</span>
                                </div>
                                ` : ''}
                                <div class="d-flex justify-content-between align-items-start mb-2 pb-2 border-bottom">
                                    <span class="text-muted small text-nowrap"><i class="bi bi-bag text-warning me-1"></i> اقلام:</span>
                                    <div class="text-end min-w-0 ms-2" style="max-width: 68%;">
                                        <span class="small text-muted d-inline-block text-break" style="line-height: 1.4;" title="${escapeHtml(row.items_summary || '')}">${escapeHtml(row.items_summary || '-')}</span>
                                    </div>
                                </div>
                                <div class="mt-3 pt-1">
                                    <button type="button" class="btn btn-sm btn-outline-primary w-100 py-2 fw-bold rounded-3 shadow-sm d-flex align-items-center justify-content-center gap-1"
                                            onclick='openEditCustomerModal(${safeOrderNum}, ${safeCustName}, ${safePhone}, ${safeArea})'>
                                        <i class="bi bi-pencil-square"></i>
                                        <span>ویرایش شماره تلفن و محدوده آدرس</span>
                                    </button>
                                </div>
                            </div>
                        </div>
                    `;
                }
            });

            renderCustomersPagination(res.page, res.total_pages);
        })
        .catch(err => {
            if (tbody) {
                tbody.innerHTML = `
                    <tr>
                        <td colspan="${totalCols}" class="py-4 text-center text-danger">خطا در دریافت لیست مشتریان از دیتابیس.</td>
                    </tr>
                `;
            }
            if (mobContainer) {
                mobContainer.innerHTML = `
                    <div class="mobile-card crm-mobile-card text-center py-4 text-danger p-3">
                        خطا در دریافت اطلاعات مشتریان.
                    </div>
                `;
            }
        });
}

function renderCustomersPagination(currentPage, totalPages) {
    const ul = document.getElementById('customers-pagination');
    const mobUl = document.getElementById('mobile-customers-pagination');
    if (ul) ul.innerHTML = '';
    if (mobUl) mobUl.innerHTML = '';
    if (totalPages <= 1) return;

    let paginationHtml = '';
    for (let p = 1; p <= totalPages; p++) {
        const activeClass = (p === currentPage) ? 'active' : '';
        paginationHtml += `<li class="page-item ${activeClass}"><button class="page-link" onclick="loadSavedCustomersList(${p})">${p}</button></li>`;
    }
    if (ul) ul.innerHTML = paginationHtml;
    if (mobUl) mobUl.innerHTML = paginationHtml;
}

let currentEditingOrderMeta = null;

function buildExpressOrderMeta(order) {
    if (!order) return null;
    const customerName = `${order.first_name || ''} ${order.last_name || ''}`.trim() || 'مشتری اسنپ';
    const bikerName = (order.shipment && order.shipment.biker_info) ? (order.shipment.biker_info.full_name || '') : '';
    const bikerPhone = (order.shipment && order.shipment.biker_info) ? (order.shipment.biker_info.mobile || '') : '';
    const itemsList = [];
    if (Array.isArray(order.items)) {
        order.items.forEach(it => {
            const snappTitle = it.title || it.product_name || (it.vendor_inventory ? it.vendor_inventory.title : '') || it.name || '';
            const pachinTitle = it.pachin_title ? String(it.pachin_title).trim() : '';
            if (!snappTitle && !pachinTitle) return;
            const title = (pachinTitle && snappTitle)
                ? `${pachinTitle} (نام محصول در اسنپ: ${snappTitle})`
                : (pachinTitle || snappTitle);
            const qty = it.quantity || it.count || 1;
            itemsList.push(`${title} (${qty} عدد)`);
        });
    }
    return {
        tracking_id: order.tracking_id || '',
        customer_name: customerName,
        biker_name: bikerName,
        biker_phone: bikerPhone,
        total_price: order.total_price || 0,
        items_summary: itemsList.join(' | '),
        panel_id: order._panel_id || (currentActivePanelId !== 'all' ? currentActivePanelId : '')
    };
}

function openExpressOrderCrmModal(index) {
    const order = allExpressOrdersCache[index];
    if (!order || !order.order_number) return;
    const meta = buildExpressOrderMeta(order);
    openEditCustomerModal(
        order.order_number,
        meta ? meta.customer_name : 'مشتری اسنپ‌شاپ',
        order.saved_customer_phone || '',
        order.saved_address_area || '',
        meta
    );
}

/**
 * باز کردن مدال ویرایش اطلاعات مشتری اسنپ
 */
function openEditCustomerModal(orderNumber, customerName, phone, addressArea, orderMeta = null) {
    const orderNumEl = document.getElementById('modal-edit-order-number');
    const orderInpEl = document.getElementById('modal-edit-order-input');
    const custNameEl = document.getElementById('modal-edit-customer-name');
    const phoneInp = document.getElementById('modal-edit-phone-input');
    const areaInp = document.getElementById('modal-edit-area-input');
    const feedback = document.getElementById('modal-edit-feedback');

    if (orderMeta) {
        currentEditingOrderMeta = orderMeta;
    } else if (currentLoadedBatch && (currentLoadedBatch.orderNumber === orderNumber || currentLoadedBatch.trackingId === orderNumber)) {
        currentEditingOrderMeta = {
            tracking_id: currentLoadedBatch.trackingId || '',
            customer_name: currentLoadedBatch.customerName || customerName || '',
            biker_name: currentLoadedBatch.bikerName || '',
            biker_phone: currentLoadedBatch.bikerPhone || '',
            total_price: currentLoadedBatch.totalPrice || 0,
            items_summary: currentLoadedBatch.itemsSummary || '',
            panel_id: currentActivePanelId || ''
        };
    } else {
        const cachedOrder = (allExpressOrdersCache || []).find(o => String(o.order_number) === String(orderNumber));
        currentEditingOrderMeta = cachedOrder ? buildExpressOrderMeta(cachedOrder) : {
            customer_name: customerName || '',
            panel_id: currentActivePanelId || ''
        };
    }

    if (orderNumEl) orderNumEl.innerText = orderNumber || '-';
    if (orderInpEl) orderInpEl.value = orderNumber || '';
    if (custNameEl) custNameEl.innerText = customerName || (currentEditingOrderMeta && currentEditingOrderMeta.customer_name) || 'مشتری اسنپ‌شاپ';
    if (phoneInp) phoneInp.value = phone || '';
    if (areaInp) areaInp.value = addressArea || '';
    if (feedback) feedback.innerHTML = '';

    const modalEl = document.getElementById('editCustomerModal');
    if (modalEl) {
        const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        modal.show();
        setTimeout(() => {
            if (phoneInp) phoneInp.focus();
        }, 300);
    }
}

/**
 * ذخیره اطلاعات ویرایش‌شده مشتری از داخل مدال
 */
function saveCustomerEdit(e) {
    if (e) e.preventDefault();

    const orderNumber = document.getElementById('modal-edit-order-input').value.trim();
    const phone = document.getElementById('modal-edit-phone-input').value.trim();
    const addressArea = document.getElementById('modal-edit-area-input').value.trim();
    const feedback = document.getElementById('modal-edit-feedback');
    const submitBtn = document.getElementById('modal-edit-submit-btn');

    if (!orderNumber) {
        alert('شماره سفارش مشخص نشده است.');
        return;
    }

    if (!phone) {
        if (feedback) {
            feedback.innerHTML = `
                <div class="alert alert-warning py-2 px-3 small rounded-3 mt-2">
                    لطفاً شماره موبایل مشتری را وارد نمایید.
                </div>
            `;
        }
        document.getElementById('modal-edit-phone-input').focus();
        return;
    }

    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> در حال ذخیره...';
    }
    if (feedback) feedback.innerHTML = '';

    const formData = new FormData();
    formData.append('order_number', orderNumber);
    formData.append('customer_phone', phone);
    formData.append('address_area', addressArea);
    if (currentEditingOrderMeta) {
        if (currentEditingOrderMeta.tracking_id) formData.append('tracking_id', currentEditingOrderMeta.tracking_id);
        if (currentEditingOrderMeta.customer_name) formData.append('customer_name', currentEditingOrderMeta.customer_name);
        if (currentEditingOrderMeta.biker_name) formData.append('biker_name', currentEditingOrderMeta.biker_name);
        if (currentEditingOrderMeta.biker_phone) formData.append('biker_phone', currentEditingOrderMeta.biker_phone);
        if (currentEditingOrderMeta.total_price) formData.append('total_price', currentEditingOrderMeta.total_price);
        if (currentEditingOrderMeta.items_summary) formData.append('items_summary', currentEditingOrderMeta.items_summary);
        if (currentEditingOrderMeta.panel_id) formData.append('panel_id', currentEditingOrderMeta.panel_id);
    }

    fetch('snapp_action.php?action=update_customer', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(res => {
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.innerHTML = '<i class="bi bi-check-circle-fill"></i><span>ذخیره تغییرات</span>';
        }

        if (res.success) {
            if (feedback) {
                feedback.innerHTML = `
                    <div class="alert alert-success py-2 px-3 small rounded-3 mt-2 d-flex align-items-center gap-2">
                        <i class="bi bi-check-circle-fill fs-6"></i>
                        <span>${res.message || 'اطلاعات با موفقیت به‌روزرسانی شد.'}</span>
                    </div>
                `;
            }

            // در صورتی که سفارش در باکس بالای صفحه لود باشد، فیلدهای آن هم به‌روز شوند
            if (currentLoadedBatch && (currentLoadedBatch.orderNumber === orderNumber || currentLoadedBatch.trackingId === orderNumber)) {
                const deskPhone = document.getElementById('customer-phone-input');
                const deskArea = document.getElementById('address-area-input');
                const mobPhone = document.getElementById('mobile-customer-phone-input');
                const mobArea = document.getElementById('mobile-address-area-input');
                if (deskPhone) deskPhone.value = phone;
                if (deskArea) deskArea.value = addressArea;
                if (mobPhone) mobPhone.value = phone;
                if (mobArea) mobArea.value = addressArea;
            }

            playSuccessBeep();

            // بستن خودکار مدال و تازه‌سازی هر دو لیست سفارش‌ها و CRM
            setTimeout(() => {
                const modalEl = document.getElementById('editCustomerModal');
                if (modalEl) {
                    const modal = bootstrap.Modal.getInstance(modalEl);
                    if (modal) modal.hide();
                }
                loadSavedCustomersList(currentCrmPage);
                loadExpressOrdersList();
            }, 600);
        } else {
            if (feedback) {
                feedback.innerHTML = `
                    <div class="alert alert-danger py-2 px-3 small rounded-3 mt-2">
                        ${res.message || 'خطا در ثبت تغییرات.'}
                    </div>
                `;
            }
        }
    })
    .catch(err => {
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.innerHTML = '<i class="bi bi-check-circle-fill"></i><span>ذخیره تغییرات</span>';
        }
        if (feedback) {
            feedback.innerHTML = `
                <div class="alert alert-danger py-2 px-3 small rounded-3 mt-2">
                    خطا در برقراری ارتباط با سرور.
                </div>
            `;
        }
    });
}

/**
 * ذخیره مستقیم شماره و آدرس سفارش در باکس بالای صفحه (حتی اگر قبلاً در CRM ثبت نشده باشد)
 */
function saveDeliveredOrderCustomer(isMobile = false) {
    if (!currentLoadedBatch || !currentLoadedBatch.orderNumber) {
        alert('ابتدا سفارش را استعلام کنید.');
        return;
    }

    const orderNumber = currentLoadedBatch.orderNumber;
    let phone = '';
    let addressArea = '';
    let notes = '';

    if (isMobile) {
        const phoneEl = document.getElementById('mobile-customer-phone-input');
        const areaEl = document.getElementById('mobile-address-area-input');
        const notesEl = document.getElementById('mobile-notes-input');
        phone = phoneEl ? phoneEl.value.trim() : '';
        addressArea = areaEl ? areaEl.value.trim() : '';
        notes = notesEl ? notesEl.value.trim() : '';
    } else {
        const phoneEl = document.getElementById('customer-phone-input');
        const areaEl = document.getElementById('address-area-input');
        const notesEl = document.getElementById('notes-input');
        phone = phoneEl ? phoneEl.value.trim() : '';
        addressArea = areaEl ? areaEl.value.trim() : '';
        notes = notesEl ? notesEl.value.trim() : '';
    }

    if (!phone) {
        alert('لطفاً شماره موبایل مشتری را وارد نمایید.');
        const phoneInp = isMobile ? document.getElementById('mobile-customer-phone-input') : document.getElementById('customer-phone-input');
        if (phoneInp) phoneInp.focus();
        return;
    }

    const editBtn = isMobile ? document.getElementById('mobile-btn-update-delivered-customer') : document.getElementById('btn-update-delivered-customer');
    const prevBtnHtml = editBtn ? editBtn.innerHTML : '';
    if (editBtn) {
        editBtn.disabled = true;
        editBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> در حال ذخیره...';
    }

    const formData = new FormData();
    formData.append('order_number', orderNumber);
    formData.append('customer_phone', phone);
    formData.append('address_area', addressArea);
    formData.append('notes', notes);
    formData.append('tracking_id', currentLoadedBatch.trackingId || '');
    formData.append('customer_name', currentLoadedBatch.customerName || '');
    formData.append('biker_name', currentLoadedBatch.bikerName || '');
    formData.append('biker_phone', currentLoadedBatch.bikerPhone || '');
    formData.append('total_price', currentLoadedBatch.totalPrice || 0);
    formData.append('items_summary', currentLoadedBatch.itemsSummary || '');
    formData.append('panel_id', (currentLoadedBatch.panelId && currentLoadedBatch.panelId !== 'all') ? currentLoadedBatch.panelId : (currentActivePanelId !== 'all' ? currentActivePanelId : ''));

    fetch('snapp_action.php?action=update_customer', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(res => {
        if (editBtn) {
            editBtn.disabled = false;
            editBtn.innerHTML = res.success
                ? '<i class="bi bi-pencil-square"></i><span>ذخیره تغییرات شماره و محدوده آدرس در CRM</span>'
                : prevBtnHtml;
        }

        const feedbackId = isMobile ? 'mobile-search-feedback' : 'search-feedback';
        const feedbackEl = document.getElementById(feedbackId);

        if (res.success) {
            const deskPhone = document.getElementById('customer-phone-input');
            const deskArea = document.getElementById('address-area-input');
            const mobPhone = document.getElementById('mobile-customer-phone-input');
            const mobArea = document.getElementById('mobile-address-area-input');
            if (deskPhone) deskPhone.value = phone;
            if (deskArea) deskArea.value = addressArea;
            if (mobPhone) mobPhone.value = phone;
            if (mobArea) mobArea.value = addressArea;

            if (feedbackEl) {
                feedbackEl.innerHTML = `
                    <div class="alert alert-success border-0 shadow-sm p-3 rounded-3 mt-3 animate__animated animate__fadeIn">
                        <h6 class="fw-bold mb-1"><i class="bi bi-check-circle-fill"></i> ${res.message || 'اطلاعات با موفقیت در CRM ذخیره شد!'}</h6>
                        <p class="small mb-0">شماره تماس (${phone}) و محدوده آدرس (${addressArea || 'ثبت نشده'}) برای سفارش ${orderNumber} ذخیره گردید.</p>
                    </div>
                `;
            }
            playSuccessBeep();
            loadSavedCustomersList(currentCrmPage);
            loadExpressOrdersList();
        } else {
            alert('خطا در ذخیره تغییرات: ' + (res.message || 'خطای نامشخص'));
        }
    })
    .catch(err => {
        if (editBtn) {
            editBtn.disabled = false;
            editBtn.innerHTML = prevBtnHtml || '<i class="bi bi-pencil-square"></i><span>ذخیره تغییرات شماره و محدوده آدرس</span>';
        }
        alert('خطا در ارتباط با سرور.');
    });
}

</script>

<?php require_once 'includes/footer.php'; ?>
