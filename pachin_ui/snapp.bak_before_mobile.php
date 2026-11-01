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

// دسترسی مشاهده قیمت‌های فروش و فاکتور
$can_view_prices = $is_admin || in_array('snapp_view_prices', $user_permissions);
// دسترسی مشاهده بانک اطلاعات مشتریان اسنپ
$can_view_customers = $is_admin || in_array('snapp_view_customers', $user_permissions);
?>

<div class="container-fluid px-3 px-md-4 py-3" style="max-width: 1400px;" dir="rtl">
    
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
                <!-- Multi-Panel Selector Dropdown -->
                <div class="dropdown" style="position: relative; z-index: 1060;">
                    <button class="btn btn-light text-dark fw-bold rounded-pill px-3 shadow-sm dropdown-toggle d-flex align-items-center gap-2" type="button" id="panelSelectDropdown" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="bi bi-shop text-success"></i>
                        <span id="current-active-panel-name">پنل اسنپ اصلی</span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2" id="panels-dropdown-list" style="border-radius: 14px; min-width: 250px; z-index: 2000; box-shadow: 0 10px 30px rgba(0,0,0,0.18) !important;">
                        <li><h6 class="dropdown-header text-muted small">انتخاب پنل کاری اسنپ:</h6></li>
                        <div id="panels-list-items"></div>
                        <li><hr class="dropdown-divider my-2"></li>
                        <li>
                            <button class="dropdown-item d-flex align-items-center gap-2 text-success fw-bold py-2 rounded-3" onclick="openNewPanelModal()">
                                <i class="bi bi-plus-circle-fill"></i>
                                <span>+ افزودن پنل اسنپ جدید</span>
                            </button>
                        </li>
                    </ul>
                </div>

                <!-- Status Badge -->
                <div id="token-status-badge" class="badge bg-white text-dark py-2 px-3 rounded-pill d-flex align-items-center gap-2 shadow-sm">
                    <span class="spinner-border spinner-border-sm text-success" role="status"></span>
                    <span>در حال بررسی اتصال...</span>
                </div>
                <!-- Settings Button -->
                <button class="btn btn-light text-success fw-bold rounded-pill px-3 shadow-sm d-flex align-items-center gap-1" onclick="openEditActivePanelModal()">
                    <i class="bi bi-gear-fill"></i>
                    <span>تنظیمات توکن</span>
                </button>
            </div>
        </div>
    </div>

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
                                    <i class="bi bi-telephone-fill text-primary"></i> شماره موبایل مشتری (دریافت از پیک):
                                </label>
                                <input type="tel" id="customer-phone-input" class="form-control text-center font-monospace" 
                                       placeholder="مثال: 09123456789" maxlength="15" style="border-radius: 10px;">
                            </div>

                            <!-- Address Area / Neighborhood (From Courier) -->
                            <div class="mb-3">
                                <label class="form-label fw-bold small text-secondary mb-1">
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
                    <div class="d-flex align-items-center gap-2">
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

    <?php if ($can_view_customers): ?>
    <!-- CRM: Saved Customers Database Section -->
    <div class="row mt-4 mb-4">
        <div class="col-12">
            <div class="card border-0 shadow-sm" style="border-radius: 16px;">
                <div class="card-header bg-transparent border-0 pt-4 px-4 pb-2 d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                    <div>
                        <h5 class="fw-bold d-flex align-items-center gap-2 mb-0 text-success">
                            <i class="bi bi-people-fill"></i>
                            <span>بانک اطلاعات مشتریان اسنپ‌شاپ (CRM یکپارچه)</span>
                        </h5>
                        <small class="text-muted">ثبت‌شده از کد تحویل پیک — شناسه پنل در هر ردیف نمایش داده می‌شود</small>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <!-- Search Box -->
                        <div class="input-group input-group-sm" style="width: 250px;">
                            <input type="text" id="customer-search-input" class="form-control rounded-start" placeholder="جستجوی نام، تلفن، محله..." onkeyup="if(event.key==='Enter') loadSavedCustomersList(1)">
                            <button class="btn btn-outline-secondary" onclick="loadSavedCustomersList(1)"><i class="bi bi-search"></i></button>
                        </div>
                        <!-- Export Button -->
                        <a href="crm_action.php?action=export_csv&channel=snapp_shop" class="btn btn-sm btn-success rounded-pill px-3 shadow-sm d-flex align-items-center gap-1">
                            <i class="bi bi-file-earmark-excel-fill"></i>
                            <span>دانلود اکسل مشتریان</span>
                        </a>
                        <!-- CRM Full Page Link -->
                        <a href="crm.php" class="btn btn-sm btn-outline-primary rounded-pill px-3 d-flex align-items-center gap-1">
                            <i class="bi bi-box-arrow-up-right"></i>
                            <span>CRM کامل</span>
                        </a>
                        <!-- Refresh Button -->
                        <button class="btn btn-sm btn-outline-secondary rounded-pill px-3" onclick="loadSavedCustomersList(1)">
                            <i class="bi bi-arrow-clockwise"></i>
                        </button>
                    </div>
                </div>

                <div class="card-body p-4">
                    <div class="table-responsive border rounded-3 overflow-hidden mb-3">
                        <table class="table table-hover align-middle mb-0 text-center" style="font-size: 0.9rem;">
                            <thead class="table-light">
                                <tr>
                                    <th>#</th>
                                    <th>شماره سفارش</th>
                                    <th>نام خریدار</th>
                                    <th>شماره موبایل مشتری</th>
                                    <th>محدوده آدرس / محله</th>
                                    <th>نام و شماره پیک</th>
                                    <?php if ($can_view_prices): ?>
                                    <th>مبلغ فاکتور</th>
                                    <?php endif; ?>
                                    <th>اقلام سفارش</th>
                                    <th>پنل اسنپ</th>
                                    <th>تاریخ ثبت</th>
                                </tr>
                            </thead>
                            <tbody id="saved-customers-tbody">
                                <tr>
                                    <td colspan="<?= $can_view_prices ? 10 : 9 ?>" class="py-4 text-center text-muted">
                                        <div class="spinner-border spinner-border-sm text-success me-1" role="status"></div>
                                        در حال بارگذاری بانک اطلاعات مشتریان...
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- CRM Pagination -->
                    <div class="d-flex justify-content-between align-items-center" id="customers-pagination-wrapper">
                        <small class="text-muted" id="customers-total-count-text">تعداد کل سفارشات: ۰</small>
                        <ul class="pagination pagination-sm mb-0" id="customers-pagination"></ul>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

</div>

<!-- Modal: Snapp Settings & Token -->
<div class="modal fade" id="snappSettingsModal" tabindex="-1" aria-labelledby="snappSettingsModalLabel" aria-hidden="true" dir="rtl">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow" style="border-radius: 16px;">
            <div class="modal-header bg-light border-0 py-3 px-4">
                <h5 class="modal-title fw-bold d-flex align-items-center gap-2" id="snappSettingsModalLabel">
                    <i class="bi bi-key-fill text-success"></i>
                    <span>تنظیمات اتصال و توکن اسنپ‌شاپ</span>
                </h5>
                <button type="button" class="btn-close ms-0 me-auto" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                
                <!-- Token Status Box inside Modal -->
                <div class="alert alert-secondary d-flex justify-content-between align-items-center py-2 px-3 mb-4 rounded-3">
                    <div>
                        <span class="fw-bold">وضعیت فعلی:</span>
                        <span id="modal-status-text" class="ms-2 badge bg-success">معتبر</span>
                    </div>
                    <div>
                        <span class="text-muted small">انقضا: </span>
                        <span id="modal-expires-text" class="fw-bold small">-</span>
                    </div>
                </div>

                <form id="save-token-form" onsubmit="saveTokenSettings(event)">
                    <input type="hidden" id="input-panel-id" value="">
                    
                    <div class="mb-3">
                        <label class="form-label fw-bold">نام نمایشی پنل:</label>
                        <input type="text" id="input-panel-label" class="form-control form-control-lg" placeholder="مثال: فروشگاه اسنپ اصلی، شعبه ۲..." required>
                        <div class="form-text">یک نام دلخواه برای تشخیص این پنل در لیست سفارش‌ها و باشگاه مشتریان</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold">کد فروشندگی (`seller-code`):</label>
                        <input type="text" id="input-seller-code" class="form-control" value="DoG2mo" required>
                        <div class="form-text">کد اختصاصی فروشگاه در پنل وب اسنپ‌شاپ (پیش‌فرض: DoG2mo)</div>
                    </div>

                    <div class="mb-4">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <label class="form-label fw-bold mb-0">توکن لاگین (`Bearer Token / JWT`):</label>
                            <button type="button" class="btn btn-link btn-sm text-decoration-none p-0" onclick="pasteFromClipboard()">
                                <i class="bi bi-clipboard"></i> چسباندن از حافظه (Paste)
                            </button>
                        </div>
                        <textarea id="input-token" class="form-control font-monospace" rows="5" 
                                  placeholder="توکن JWT یا Bearer کپی شده از مرورگر را اینجا قرار دهید..." 
                                  style="direction: ltr; font-size: 0.82rem;" required></textarea>
                        <div class="form-text">این توکن به مدت ۷ روز معتبر است و برای ارتباط با وب‌سرویس اسنپ‌شاپ استفاده می‌شود.</div>
                    </div>

                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <button type="button" id="btn-delete-panel" class="btn btn-outline-danger rounded-pill px-3 d-none" onclick="deleteCurrentPanel()">
                                <i class="bi bi-trash"></i> حذف این پنل
                            </button>
                        </div>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-outline-secondary rounded-pill px-3" data-bs-dismiss="modal">انصراف</button>
                            <button type="submit" id="btn-save-token" class="btn btn-success rounded-pill px-4 fw-bold">
                                <i class="bi bi-check-lg"></i> ذخیره اطلاعات پنل
                            </button>
                        </div>
                    </div>

                </form>

            </div>
        </div>
    </div>
</div>

<!-- JavaScript Logic -->
<script>
let currentLoadedBatch = null;
let currentActivePanelId = 'panel_default';
let allPanelsCache = [];

document.addEventListener('DOMContentLoaded', function() {
    checkTokenStatus();
    loadExpressOrdersList();
    loadSavedCustomersList(1);
});

/**
 * بررسی وضعیت توکن و بارگذاری لیست تمام پنل‌ها
 */
function checkTokenStatus() {
    fetch('snapp_action.php?action=get_panels')
        .then(res => res.json())
        .then(data => {
            const badge = document.getElementById('token-status-badge');
            const activeNameSpan = document.getElementById('current-active-panel-name');
            const panelsListDiv = document.getElementById('panels-list-items');

            if (data.active_panel) {
                currentActivePanelId = data.active_panel;
            }
            if (data.panels && Array.isArray(data.panels)) {
                allPanelsCache = data.panels;
            }

            // به‌روزرسانی دراپ‌داون پنل‌ها
            if (activeNameSpan) {
                activeNameSpan.innerText = data.panel_label || 'پنل اسنپ اصلی';
            }

            if (panelsListDiv) {
                panelsListDiv.innerHTML = '';
                allPanelsCache.forEach(p => {
                    const isActive = p.id === currentActivePanelId;
                    const statusDot = p.status === 'active' 
                        ? '<span class="badge bg-success-subtle text-success border border-success-subtle px-1 small">متصل</span>' 
                        : (p.status === 'expired' 
                            ? '<span class="badge bg-danger-subtle text-danger border border-danger-subtle px-1 small">منقضی</span>' 
                            : '<span class="badge bg-warning-subtle text-dark border border-warning-subtle px-1 small">تنظیم‌نشده</span>');

                    panelsListDiv.innerHTML += `
                        <li>
                            <div class="dropdown-item d-flex align-items-center justify-content-between py-2 rounded-2 ${isActive ? 'bg-light fw-bold' : ''}" style="cursor: pointer;">
                                <div class="d-flex align-items-center gap-2 flex-grow-1" onclick="switchActivePanel('${p.id}')">
                                    <i class="bi ${isActive ? 'bi-check-circle-fill text-success' : 'bi-circle text-muted'}"></i>
                                    <div>
                                        <div class="small">${p.panel_label || 'پنل بدون نام'}</div>
                                        <div class="font-monospace text-muted" style="font-size: 11px;">${p.seller_code}</div>
                                    </div>
                                </div>
                                <div class="d-flex align-items-center gap-1">
                                    ${statusDot}
                                    <button class="btn btn-sm btn-link text-secondary p-0 ms-1" title="ویرایش" onclick="event.stopPropagation(); openEditPanelModal('${p.id}')">
                                        <i class="bi bi-pencil-square"></i>
                                    </button>
                                </div>
                            </div>
                        </li>
                    `;
                });
            }

            // وضعیت پنل فعال در Header Badge
            if (data.status === 'active') {
                badge.className = 'badge bg-white text-success py-2 px-3 rounded-pill d-flex align-items-center gap-2 shadow-sm border border-success-subtle';
                badge.innerHTML = `<i class="bi bi-circle-fill text-success" style="font-size: 8px;"></i><span>متصل (${data.remaining_days} روز و ${data.remaining_hours} ساعت مانده)</span>`;
            } else if (data.status === 'expired') {
                badge.className = 'badge bg-white text-danger py-2 px-3 rounded-pill d-flex align-items-center gap-2 shadow-sm border border-danger-subtle';
                badge.innerHTML = `<i class="bi bi-exclamation-triangle-fill text-danger"></i><span>توکن منقضی شده است!</span>`;
            } else {
                badge.className = 'badge bg-white text-warning py-2 px-3 rounded-pill d-flex align-items-center gap-2 shadow-sm border border-warning-subtle';
                badge.innerHTML = `<i class="bi bi-question-circle-fill text-warning"></i><span>توکن تنظیم نشده</span>`;
            }
        })
        .catch(err => {
            console.error('Error fetching config:', err);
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
            } else {
                alert('خطا در تغییر پنل: ' + res.message);
            }
        });
}

/**
 * باز کردن فرم ایجاد پنل جدید
 */
function openNewPanelModal() {
    document.getElementById('snappSettingsModalLabel').innerHTML = '<i class="bi bi-plus-circle-fill text-success"></i> <span>افزودن پنل اسنپ‌شاپ جدید</span>';
    document.getElementById('input-panel-id').value = '';
    document.getElementById('input-panel-label').value = '';
    document.getElementById('input-seller-code').value = '';
    document.getElementById('input-token').value = '';
    document.getElementById('btn-delete-panel').classList.add('d-none');
    document.getElementById('modal-status-text').className = 'badge bg-secondary ms-2';
    document.getElementById('modal-status-text').innerText = 'پنل جدید';
    document.getElementById('modal-expires-text').innerText = '-';

    new bootstrap.Modal(document.getElementById('snappSettingsModal')).show();
}

/**
 * باز کردن فرم ویرایش پنل با شناسه مشخص
 */
function openEditPanelModal(panelId) {
    const p = allPanelsCache.find(item => item.id === panelId);
    if (!p) return;

    document.getElementById('snappSettingsModalLabel').innerHTML = '<i class="bi bi-pencil-square text-success"></i> <span>ویرایش پنل اسنپ: ' + (p.panel_label || p.seller_code) + '</span>';
    document.getElementById('input-panel-id').value = p.id;
    document.getElementById('input-panel-label').value = p.panel_label || '';
    document.getElementById('input-seller-code').value = p.seller_code || '';
    document.getElementById('input-token').value = ''; // خالی می‌ماند تا اگر مایل به تغییر نبودند دست نخورد
    document.getElementById('input-token').required = false;

    const modalStatus = document.getElementById('modal-status-text');
    const modalExpires = document.getElementById('modal-expires-text');
    if (p.status === 'active') {
        modalStatus.className = 'badge bg-success ms-2';
        modalStatus.innerText = 'فعال و معتبر';
    } else if (p.status === 'expired') {
        modalStatus.className = 'badge bg-danger ms-2';
        modalStatus.innerText = 'منقضی شده';
    } else {
        modalStatus.className = 'badge bg-warning text-dark ms-2';
        modalStatus.innerText = 'تنظیم نشده';
    }
    modalExpires.innerText = p.expires_at || '-';

    // دکمه حذف فقط زمانی که بیش از یک پنل باشد نمایش داده می‌شود
    const deleteBtn = document.getElementById('btn-delete-panel');
    if (allPanelsCache.length > 1) {
        deleteBtn.classList.remove('d-none');
    } else {
        deleteBtn.classList.add('d-none');
    }

    new bootstrap.Modal(document.getElementById('snappSettingsModal')).show();
}

/**
 * باز کردن فرم ویرایش پنل فعال فعلی
 */
function openEditActivePanelModal() {
    openEditPanelModal(currentActivePanelId);
}

/**
 * حذف پنل انتخاب‌شده
 */
function deleteCurrentPanel() {
    const panelId = document.getElementById('input-panel-id').value;
    if (!panelId) return;

    if (!confirm('آیا از حذف این پنل اسنپ اطمینان دارید؟')) return;

    const formData = new FormData();
    formData.append('panel_id', panelId);

    fetch('snapp_action.php?action=delete_panel', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(res => {
        if (res.success) {
            bootstrap.Modal.getInstance(document.getElementById('snappSettingsModal')).hide();
            checkTokenStatus();
            loadExpressOrdersList();
        } else {
            alert('خطا: ' + res.message);
        }
    });
}

/**
 * ذخیره تنظیمات پنل (ایجاد یا ویرایش)
 */
function saveTokenSettings(e) {
    e.preventDefault();
    const btn = document.getElementById('btn-save-token');
    const panelId = document.getElementById('input-panel-id').value.trim();
    const token = document.getElementById('input-token').value.trim();
    const sellerCode = document.getElementById('input-seller-code').value.trim();
    const panelLabel = document.getElementById('input-panel-label').value.trim();

    if (!token && !panelId) {
        alert('لطفاً توکن را وارد کنید.');
        return;
    }

    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال ذخیره...';

    const formData = new FormData();
    if (panelId) formData.append('panel_id', panelId);
    if (token) formData.append('token', token);
    formData.append('seller_code', sellerCode);
    formData.append('panel_label', panelLabel);

    fetch('snapp_action.php?action=save_config', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-check-lg"></i> ذخیره اطلاعات پنل';

        if (data.success) {
            alert('اطلاعات پنل با موفقیت ذخیره شد.');
            bootstrap.Modal.getInstance(document.getElementById('snappSettingsModal')).hide();
            checkTokenStatus();
            document.getElementById('input-token').value = '';
            document.getElementById('input-token').required = true;
            loadExpressOrdersList();
        } else {
            alert('خطا: ' + data.message);
        }
    })
    .catch(err => {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-check-lg"></i> ذخیره اطلاعات پنل';
        alert('خطای سیستمی در ارتباط.');
    });
}

/**
 * استعلام و جستجوی سفارش
 */
function searchOrder(e) {
    if (e) e.preventDefault();
    const queryInput = document.getElementById('order-query-input');
    const query = queryInput.value.trim();
    if (!query) return;

    const btn = document.getElementById('btn-search-order');
    const emptyState = document.getElementById('order-empty-state');
    const loadingState = document.getElementById('order-loading-state');
    const detailsContent = document.getElementById('order-details-content');
    const handoverBox = document.getElementById('handover-action-box');
    const feedback = document.getElementById('search-feedback');

    emptyState.classList.add('d-none');
    detailsContent.classList.add('d-none');
    handoverBox.classList.add('d-none');
    loadingState.classList.remove('d-none');
    feedback.innerHTML = '';
    btn.disabled = true;

    fetch(`snapp_action.php?action=search_batch&query=${encodeURIComponent(query)}&panel_id=${encodeURIComponent(currentActivePanelId)}`)
        .then(res => res.json())
        .then(res => {
            btn.disabled = false;
            loadingState.classList.add('d-none');

            if (res.is_unauthorized) {
                feedback.innerHTML = `<div class="alert alert-danger py-2 small">${res.message}</div>`;
                openEditActivePanelModal();
                return;
            }

            if (!res.success || !res.data) {
                feedback.innerHTML = `<div class="alert alert-warning py-2 small">${res.message || 'سفارشی با این مشخصات یافت نشد.'}</div>`;
                emptyState.classList.remove('d-none');
                return;
            }

            renderOrderDetails(res.data, query);
        })
        .catch(err => {
            btn.disabled = false;
            loadingState.classList.add('d-none');
            emptyState.classList.remove('d-none');
            feedback.innerHTML = `<div class="alert alert-danger py-2 small">خطا در ارتباط با سرور.</div>`;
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

    rawViewer.innerText = JSON.stringify(data, null, 2);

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
            const itTitle = it.title || it.product_name || (it.vendor_inventory ? it.vendor_inventory.title : '') || it.name || 'کالا';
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
        isDelivered: isAlreadyDelivered
    };

    document.getElementById('detail-order-number').innerText = orderNumber;
    document.getElementById('detail-customer-name').innerText = customerName;
    document.getElementById('batch-token-display').innerText = batchToken ? `شناسه مرسوله: ${batchToken}` : `کد رهگیری: ${trackingId || orderNumber}`;

    // برچسب وضعیت در پنل بالا
    const statusBadge = document.getElementById('detail-order-status');
    if (isAlreadyDelivered) {
        statusBadge.className = 'badge bg-success rounded-pill px-3 py-2';
        statusBadge.innerHTML = `<i class="bi bi-check-all"></i> تحویل شده به پیک ${verifiedAtText ? '(' + verifiedAtText.substring(11, 16) + ')' : ''}`;
    } else {
        statusBadge.className = 'badge bg-primary rounded-pill px-3 py-2';
        statusBadge.innerHTML = `<i class="bi bi-hourglass-split"></i> آماده تحویل به پیک`;
    }

    // رندر آیتم‌ها
    tbody.innerHTML = '';
    if (items && items.length > 0) {
        document.getElementById('detail-items-count').innerText = `${items.length} قلم کالا`;
        items.forEach((item, idx) => {
            const inv = item.vendor_inventory || {};
            const title = item.title || item.product_name || inv.title || item.name || `کالای شماره ${idx + 1}`;
            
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

            tbody.innerHTML += `
                <tr>
                    <td class="text-end ps-3 fw-bold text-dark">${title}</td>
                    <td><span class="badge bg-secondary-subtle text-secondary border px-2 py-1">${variant}</span></td>
                    <td class="font-monospace small text-muted">${sku}</td>
                    <td><span class="badge bg-success fs-6 px-3 py-1 rounded-pill">${count} عدد</span></td>
                    <td class="text-start pe-3 fw-bold text-secondary">${priceFormatted}</td>
                </tr>
            `;
        });
    } else {
        document.getElementById('detail-items-count').innerText = `۱ بسته کامل`;
        tbody.innerHTML = `
            <tr>
                <td colspan="5" class="py-3 text-muted">
                    <i class="bi bi-info-circle me-1"></i> بسته شماره ${orderNumber}
                </td>
            </tr>
        `;
    }

    detailsContent.classList.remove('d-none');
    handoverBox.classList.remove('d-none');

    // تنظیم باکس ثبت تحویل بر اساس وضعیت سفارش
    const verifyForm = document.getElementById('verify-form');
    const btnSubmit = document.getElementById('btn-verify-submit');
    const codeInput = document.getElementById('delivery-code-input');

    if (isAlreadyDelivered) {
        document.getElementById('search-feedback').innerHTML = `
            <div class="alert alert-success border-0 shadow-sm p-3 rounded-3 mt-3 animate__animated animate__fadeIn">
                <h6 class="fw-bold mb-1"><i class="bi bi-check-circle-fill"></i> این سفارش قبلاً تحویل پیک شده است</h6>
                <p class="small mb-0">کد تحویل مرسوله قبلاً در سامانه اسنپ ثبت و تایید شده است ${verifiedAtText ? 'در تاریخ ' + verifiedAtText : ''}.</p>
            </div>
        `;
        btnSubmit.disabled = true;
        btnSubmit.className = 'btn btn-secondary btn-lg w-100 py-3 fw-bold';
        btnSubmit.innerHTML = '<i class="bi bi-check2-all fs-5"></i><span>این سفارش قبلاً تحویل شده است</span>';
        codeInput.disabled = true;
        codeInput.value = 'تایید شده';
    } else {
        btnSubmit.disabled = false;
        btnSubmit.className = 'btn btn-success btn-lg w-100 py-3 fw-bold shadow-sm d-flex align-items-center justify-content-center gap-2';
        btnSubmit.innerHTML = '<i class="bi bi-check-circle-fill fs-5"></i><span>تایید تحویل و ثبت اطلاعات مشتری</span>';
        codeInput.disabled = false;
        codeInput.value = '';
        codeInput.focus();
    }
}

/**
 * ثبت و ارسال کد تحویل پیک + ذخیره اطلاعات مشتری
 */
function submitDeliveryCode(e) {
    e.preventDefault();
    if (!currentLoadedBatch) {
        alert('ابتدا سفارش را استعلام کنید.');
        return;
    }

    if (currentLoadedBatch.isDelivered) {
        alert('این سفارش قبلاً تحویل داده شده است و نیازی به ثبت مجدد کد ندارد.');
        return;
    }

    const codeInput = document.getElementById('delivery-code-input');
    const code = codeInput.value.trim();
    if (!code) {
        alert('لطفاً کد اعلامی پیک را وارد نمایید.');
        return;
    }

    const customerPhone = document.getElementById('customer-phone-input').value.trim();
    const addressArea = document.getElementById('address-area-input').value.trim();
    const notes = document.getElementById('notes-input').value.trim();

    const btn = document.getElementById('btn-verify-submit');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال تایید با اسنپ‌شاپ...';

    // اگر token موجود نبود، از trackingId یا id سفارش استفاده می‌کنیم
    const batchTokenToSend = currentLoadedBatch.token || currentLoadedBatch.trackingId || currentLoadedBatch.orderNumber;

    const formData = new FormData();
    formData.append('batch_token', batchTokenToSend);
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
    formData.append('notes', notes);
    formData.append('panel_id', currentActivePanelId);

    fetch('snapp_action.php?action=verify_pickup', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(res => {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-check-circle-fill fs-5"></i><span>تایید تحویل و ثبت اطلاعات مشتری</span>';

        if (res.success) {
            // بازخورد موفقیت‌آمیز
            const feedback = document.getElementById('search-feedback');
            feedback.innerHTML = `
                <div class="alert alert-success border-0 shadow-sm p-3 rounded-3 animate__animated animate__bounceIn">
                    <h6 class="fw-bold mb-1"><i class="bi bi-check-circle-fill"></i> تحویل با موفقیت ثبت و مشتری به بانک اطلاعاتی افزوده شد!</h6>
                    <p class="small mb-0">کالای سفارش ${currentLoadedBatch.orderNumber} با کد ${code} به پیک تحویل داده شد.</p>
                </div>
            `;

            // ریست فرم
            document.getElementById('handover-action-box').classList.add('d-none');
            document.getElementById('order-query-input').value = '';
            document.getElementById('order-query-input').focus();
            currentLoadedBatch = null;

            // صدای بوق موفقیت
            playSuccessBeep();

            // به‌روزرسانی جداول
            loadExpressOrdersList();
            loadSavedCustomersList(1);
        } else {
            alert('خطا در تایید کد پیک: ' + (res.message || 'کد نامعتبر است.'));
            codeInput.select();
            codeInput.focus();
        }
    })
    .catch(err => {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-check-circle-fill fs-5"></i><span>تایید تحویل و ثبت اطلاعات مشتری</span>';
        alert('خطا در ارتباط با سرور.');
    });
}

function pasteFromClipboard() {
    navigator.clipboard.readText().then(text => {
        document.getElementById('input-token').value = text;
    }).catch(err => {
        alert('دسترسی به کلیپ‌بورد مقدور نیست. لطفاً دستی Paste کنید.');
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

/**
 * دریافت لیست سفارش‌های اکسپرس اخیر از اسنپ‌شاپ
 */
function loadExpressOrdersList() {
    const tbody = document.getElementById('express-orders-tbody');
    const badge = document.getElementById('express-orders-count-badge');

    tbody.innerHTML = `
        <tr>
            <td colspan="9" class="py-4 text-center text-muted">
                <div class="spinner-border spinner-border-sm text-primary me-1" role="status"></div>
                در حال دریافت لیست سفارش‌های اکسپرس از اسنپ‌شاپ...
            </td>
        </tr>
    `;

    fetch(`snapp_action.php?action=get_express_orders&page=1&panel_id=${encodeURIComponent(currentActivePanelId)}`)
        .then(res => res.json())
        .then(res => {
            if (!res.success || !res.data || res.data.length === 0) {
                tbody.innerHTML = `
                    <tr>
                        <td colspan="9" class="py-4 text-center text-muted">
                            <i class="bi bi-inbox fs-4 d-block mb-1"></i>
                            هیچ سفارش اکسپرسی در حال حاضر یافت نشد.
                        </td>
                    </tr>
                `;
                badge.innerText = '۰ سفارش';
                return;
            }

            const orders = res.data;
            badge.innerText = `${orders.length} سفارش اخیر`;
            tbody.innerHTML = '';

            orders.forEach((order, index) => {
                const orderNum = order.order_number || '-';
                const trackingId = order.tracking_id || '-';
                const customerName = `${order.first_name || ''} ${order.last_name || ''}`.trim() || 'مشتری اسنپ';
                const price = order.total_price ? Number(order.total_price).toLocaleString('fa-IR') + ' تومان' : '-';
                
                // اطلاعات پیک
                let bikerText = '<span class="text-muted small">تعیین نشده</span>';
                if (order.shipment && order.shipment.biker_info && order.shipment.biker_info.full_name) {
                    const bName = order.shipment.biker_info.full_name;
                    const bPhone = order.shipment.biker_info.mobile || '';
                    bikerText = `<div class="fw-bold text-dark small">${bName}</div><div class="text-muted small font-monospace">${bPhone}</div>`;
                }

                // وضعیت سفارش و پیک
                let statusBadge = '<span class="badge bg-secondary">نامشخص</span>';
                let isDelivered = false;

                if (order.shipment && order.shipment.status === 'delivered_to_the_biker') {
                    statusBadge = '<span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1"><i class="bi bi-check-all"></i> تحویل شده به پیک</span>';
                    isDelivered = true;
                } else if (order.status === 'delivered') {
                    statusBadge = '<span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1"><i class="bi bi-check-circle"></i> تحویل مشتری</span>';
                    isDelivered = true;
                } else if (order.status === 'canceled') {
                    statusBadge = '<span class="badge bg-danger-subtle text-danger border border-danger-subtle px-2 py-1">لغو شده</span>';
                } else {
                    statusBadge = '<span class="badge bg-warning-subtle text-dark border border-warning-subtle px-2 py-1"><i class="bi bi-hourglass-split"></i> در انتظار پیک</span>';
                }

                const deliveryTime = order.created_at ? order.created_at.substring(0, 16) : '-';

                tbody.innerHTML += `
                    <tr>
                        <td class="text-muted small">${index + 1}</td>
                        <td class="fw-bold text-primary font-monospace">${orderNum}</td>
                        <td class="fw-bold text-dark font-monospace"><span class="badge bg-light text-dark border">${trackingId}</span></td>
                        <td>${customerName}</td>
                        <td>${bikerText}</td>
                        <td class="fw-bold text-secondary">${price}</td>
                        <td>${statusBadge}</td>
                        <td class="small text-muted">${deliveryTime}</td>
                        <td>
                            <button class="btn btn-sm ${isDelivered ? 'btn-outline-secondary' : 'btn-success'} rounded-pill px-3" 
                                    onclick="selectOrderForDelivery('${orderNum}')">
                                <i class="bi ${isDelivered ? 'bi-eye' : 'bi-box-seam'}"></i>
                                ${isDelivered ? 'مشاهده اقلام' : 'ثبت تحویل پیک'}
                            </button>
                        </td>
                    </tr>
                `;
            });
        })
        .catch(err => {
            tbody.innerHTML = `
                <tr>
                    <td colspan="9" class="py-4 text-center text-danger">
                        خطا در دریافت لیست سفارش‌ها از سرور اسنپ‌شاپ.
                    </td>
                </tr>
            `;
        });
}

/**
 * انتخاب مستقیم سفارش از جدول جهت تحویل به پیک
 */
function selectOrderForDelivery(orderNumber) {
    document.getElementById('order-query-input').value = orderNumber;
    searchOrder(null);
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

/**
 * دریافت لیست سفارشات اسنپ از جداول CRM یکپارچه (جایگزین snapp_customers قدیمی)
 * پشتیبانی از چندپنل: نام و کد پنل در هر ردیف نمایش داده می‌شود
 */
function loadSavedCustomersList(page = 1) {
    const tbody = document.getElementById('saved-customers-tbody');
    const searchVal = document.getElementById('customer-search-input').value.trim();
    const countText = document.getElementById('customers-total-count-text');

    tbody.innerHTML = `
        <tr>
            <td colspan="10" class="py-4 text-center text-muted">
                <div class="spinner-border spinner-border-sm text-success me-1" role="status"></div>
                در حال بارگذاری اطلاعات مشتریان...
            </td>
        </tr>
    `;

    fetch(`crm_action.php?action=get_snapp_orders&page=${page}&search=${encodeURIComponent(searchVal)}`)
        .then(res => res.json())
        .then(res => {
            if (!res.success || !res.data || res.data.length === 0) {
                tbody.innerHTML = `
                    <tr>
                        <td colspan="10" class="py-4 text-center text-muted">
                            <i class="bi bi-people fs-4 d-block mb-1"></i>
                            هنوز سفارشی در CRM ثبت نشده است. با ثبت اولین کد تحویل، اطلاعات به این بخش افزوده می‌شود.
                        </td>
                    </tr>
                `;
                countText.innerText = 'تعداد کل سفارشات: ۰';
                renderCustomersPagination(1, 1);
                return;
            }

            countText.innerText = `تعداد کل سفارشات: ${res.total}`;
            tbody.innerHTML = '';

            res.data.forEach((row, index) => {
                const phone = row.customer_phone
                    ? `<span class="badge bg-light text-dark border font-monospace fs-6">${row.customer_phone}</span>`
                    : '<span class="text-muted small">ثبت نشده</span>';

                const area = (row.address_area || row.destination_address)
                    ? `<span class="badge bg-danger-subtle text-danger border border-danger-subtle px-2 py-1"><i class="bi bi-geo-alt"></i> ${row.address_area || row.destination_address}</span>`
                    : '<span class="text-muted small">-</span>';

                const price = row.total_price
                    ? Number(row.total_price).toLocaleString('fa-IR') + ' تومان'
                    : '-';

                const biker = row.biker_name
                    ? `${row.biker_name} <span class="text-muted small">(${row.biker_phone || ''})</span>`
                    : '-';

                const date = row.created_at ? row.created_at.substring(0, 16) : '-';

                const items = row.items_summary
                    ? `<small class="text-truncate d-inline-block" style="max-width: 180px;" title="${row.items_summary}">${row.items_summary}</small>`
                    : '-';

                // نمایش پنل: badge رنگی بر اساس seller_code
                const panelBadge = row.panel_label
                    ? `<span class="badge bg-primary-subtle text-primary border border-primary-subtle px-2 py-1 small">
                           <i class="bi bi-shop"></i> ${row.panel_label}
                       </span>`
                    : '<span class="text-muted small">-</span>';

                tbody.innerHTML += `
                    <tr>
                        <td class="text-muted small">${(page - 1) * 20 + index + 1}</td>
                        <td class="fw-bold font-monospace text-primary">${row.order_number || '-'}</td>
                        <td class="fw-bold text-dark">${row.customer_name || 'مشتری اسنپ'}</td>
                        <td>${phone}</td>
                        <td>${area}</td>
                        <td class="small">${biker}</td>
                        <td class="fw-bold text-secondary">${price}</td>
                        <td>${items}</td>
                        <td>${panelBadge}</td>
                        <td class="small text-muted">${date}</td>
                    </tr>
                `;
            });

            renderCustomersPagination(res.page, res.total_pages);
        })
        .catch(err => {
            tbody.innerHTML = `
                <tr>
                    <td colspan="10" class="py-4 text-center text-danger">خطا در دریافت لیست مشتریان از دیتابیس.</td>
                </tr>
            `;
        });
}

function renderCustomersPagination(currentPage, totalPages) {
    const ul = document.getElementById('customers-pagination');
    ul.innerHTML = '';
    if (totalPages <= 1) return;

    for (let p = 1; p <= totalPages; p++) {
        const activeClass = (p === currentPage) ? 'active' : '';
        ul.innerHTML += `<li class="page-item ${activeClass}"><button class="page-link" onclick="loadSavedCustomersList(${p})">${p}</button></li>`;
    }
}

</script>

<?php require_once 'includes/footer.php'; ?>

