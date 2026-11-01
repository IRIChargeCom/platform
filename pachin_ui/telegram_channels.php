<?php
$page_title = "مدیریت کانال‌های پیام‌رسان";
require_once 'includes/header.php';
require_once 'config.php';
require_once 'api_client.php';
?>

<div class="container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="h3 text-gray-800 fw-bold"><i class="bi bi-chat-left-quote text-primary"></i> مدیریت کانال‌های پیام‌رسان</h1>
            <p class="text-muted small mb-0">کانال‌های تلگرام، بله، ایتا و روبیکا را مدیریت، فیلتر و سیاست‌گذاری قیمت کنید.</p>
        </div>
        <button class="btn btn-primary btn-lg shadow-sm" onclick="openAddChannelModal()">
            <i class="bi bi-plus-lg"></i> افزودن کانال جدید
        </button>
    </div>

    <!-- ابزار هوشمند یافتن شناسه چت (Chat ID Finder) -->
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-light border-0 py-3 d-flex justify-content-between align-items-center" style="cursor: pointer;" data-bs-toggle="collapse" data-bs-target="#chatIdFinderCollapse">
            <span class="fw-bold text-dark"><i class="bi bi-search text-success"></i> ابزار هوشمند یافتن شناسه چت (Chat ID Finder)</span>
            <span class="text-muted small">برای باز و بسته کردن کلیک کنید <i class="bi bi-chevron-down ms-1"></i></span>
        </div>
        <div id="chatIdFinderCollapse" class="collapse">
            <div class="card-body">
                <div class="alert alert-info small border-0 mb-3">
                    <i class="bi bi-info-circle-fill"></i> <strong>راهنما:</strong> ربات خود را به گروه، کانال یا چت خصوصی اضافه کنید. یک پیام مشخص (مثلاً کلمه <code>تست</code> یا <code>پشتیبان</code>) در آن بفرستید. سپس پیام‌رسان را انتخاب کرده و دکمه جستجو را بزنید تا ربات پیام شما را پیدا کرده و شناسه (Chat ID) آن چت را به شما نشان دهد.
                </div>
                
                <div class="row g-2 align-items-end mb-3">
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">پیام‌رسان</label>
                        <select class="form-select" id="finderMessenger">
                            <option value="bale">بله (Bale)</option>
                            <option value="rubika">روبیکا (Rubika)</option>
                            <option value="telegram">تلگرام (Telegram)</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold">کلمه یا متن جستجو در پیام (اختیاری)</label>
                        <input type="text" class="form-control" id="finderSearch" placeholder="مثلاً: تست">
                    </div>
                    <div class="col-md-3">
                        <button class="btn btn-success w-100 fw-bold" onclick="searchChatId()">
                            <i class="bi bi-search"></i> جستجو و یافتن ID
                        </button>
                    </div>
                </div>

                <!-- بخش پیام خطا یا راهنمای تداخل وب‌هوک -->
                <div id="finderError" class="alert alert-danger border-0 small" style="display: none;"></div>

                <!-- جدول نتایج -->
                <div class="table-responsive" id="finderResultsWrapper" style="display: none;">
                    <table class="table table-hover table-bordered align-middle small">
                        <thead class="table-light">
                            <tr>
                                <th>نام چت / گروه</th>
                                <th>نوع چت</th>
                                <th>فرستنده پیام</th>
                                <th>متن پیام یافته شده</th>
                                <th>زمان ارسال</th>
                                <th>شناسه چت (Chat ID)</th>
                            </tr>
                        </thead>
                        <tbody id="finderResultsBody">
                            <!-- نتایج با جاوااسکریپت پر می‌شوند -->
                        </tbody>
                    </table>
                </div>
                <div id="finderNoResults" class="text-center py-4 text-muted" style="display: none;">
                    <i class="bi bi-patch-question fs-2 text-secondary"></i>
                    <p class="mt-2 mb-0">هیچ پیامی با مشخصات فوق در آپدیت‌های اخیر ربات یافت نشد. مطمئن شوید پیام جدید در گروه فرستاده‌اید.</p>
                </div>
                <div id="finderLoading" class="text-center py-4" style="display: none;">
                    <div class="spinner-border text-success" role="status"></div>
                    <p class="mt-2 mb-0">در حال جستجو و دریافت اطلاعات از سرور پیام‌رسان...</p>
                </div>
            </div>
        </div>
    </div>

    <!-- لیست کانال‌ها -->
    <div class="row" id="channelsList">
        <div class="col-12 text-center p-5">
            <div class="spinner-border text-primary" role="status"></div>
            <p class="mt-2">در حال بارگذاری کانال‌ها و تنظیمات...</p>
        </div>
    </div>

    <!-- عملیات گروهی و راهنما -->
    <div class="row mt-4">
        <div class="col-md-6 mb-3">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-light border-0 fw-bold py-3"><i class="bi bi-cpu"></i> عملیات گروهی سیستم</div>
                <div class="card-body">
                    <div class="alert alert-warning small border-0 bg-light-warning">
                        <i class="bi bi-exclamation-triangle-fill text-warning"></i> توجه: عملیات ارسال همگانی به دلیل صف‌بندی هوشمند پچین، فشار ناگهانی به سرور وارد نمی‌کند و پیام‌ها به آرامی منتشر خواهند شد.
                    </div>
                    <button class="btn btn-outline-dark" onclick="broadcastUnsent()">
                        <i class="bi bi-send-check"></i> ارسال محصولات منتشر نشده به صف ارسال
                    </button>
                </div>
            </div>
        </div>
        <div class="col-md-6 mb-3">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-light border-0 fw-bold py-3"><i class="bi bi-info-circle"></i> وضعیت ربات‌ها</div>
                <div class="card-body small">
                    <div class="d-flex align-items-center mb-2">
                        <span class="badge bg-primary me-2"><i class="bi bi-telegram"></i> تلگرام</span>
                        <span class="text-secondary">نیازمند تنظیم ربات در هاست خارج (ری‌لی). پشتیبانی از تمام امکانات و دکمه شیشه‌ای.</span>
                    </div>
                    <div class="d-flex align-items-center mb-2">
                        <span class="badge bg-success me-2"><i class="bi bi-chat-fill"></i> بله (Bale)</span>
                        <span class="text-secondary">اتصال مستقیم از سرور ایران. پشتیبانی ۱۰۰٪ از دکمه‌های شیشه‌ای و آلبوم.</span>
                    </div>
                    <div class="d-flex align-items-center mb-2">
                        <span class="badge bg-warning text-dark me-2"><i class="bi bi-chat-dots-fill"></i> ایتا (Eitaa)</span>
                        <span class="text-secondary">اتصال مستقیم از سرور ایران. بدون پشتیبانی از دکمه شیشه‌ای و ویرایش (حذف و ارسال مجدد خودکار).</span>
                    </div>
                    <div class="d-flex align-items-center">
                        <span class="badge bg-info text-dark me-2"><i class="bi bi-phone-fill"></i> روبیکا (Rubika)</span>
                        <span class="text-secondary">اتصال مستقیم از سرور ایران. پشتیبانی کامل از دکمه‌های شیشه‌ای و آلبوم.</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Add/Edit Channel -->
<div class="modal fade" id="addChannelModal" data-bs-backdrop="static" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-titlefw-bold" id="addChannelModalLabel"><i class="bi bi-plus-circle"></i> افزودن کانال پیام‌رسان</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <!-- Tabs Navigation -->
                <ul class="nav nav-pills mb-4 border-bottom pb-2" id="channelTab" role="tablist">
                    <li class="nav-item">
                        <button class="nav-link active" id="general-tab" data-bs-toggle="pill" data-bs-target="#tab-general" type="button"><i class="bi bi-info-square"></i> اطلاعات عمومی</button>
                    </li>
                    <li class="nav-item">
                        <button class="nav-link" id="pricing-tab" data-bs-toggle="pill" data-bs-target="#tab-pricing" type="button"><i class="bi bi-cash-coin"></i> فیلتر و قیمت‌گذاری</button>
                    </li>
                    <li class="nav-item">
                        <button class="nav-link" id="caption-tab" data-bs-toggle="pill" data-bs-target="#tab-caption" type="button"><i class="bi bi-body-text"></i> کپشن و واترمارک</button>
                    </li>
                </ul>

                <form id="addChannelForm">
                    <input type="hidden" name="action" value="create_channel">
                    <input type="hidden" name="id" id="channelIdField">

                    <div class="tab-content" id="channelTabContent">
                        
                        <!-- TAB 1: General Settings -->
                        <div class="tab-pane fade show active" id="tab-general">
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label fw-bold">نام داخلی کانال</label>
                                    <input type="text" class="form-control" name="name" placeholder="مثلاً: کانال همکاران بله" required>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label fw-bold">نوع پیام‌رسان</label>
                                    <select class="form-select" name="messenger_type" id="messengerTypeSelect" required>
                                        <option value="telegram">تلگرام (Telegram)</option>
                                        <option value="bale">بله (Bale)</option>
                                        <option value="eitaa">ایتا (Eitaa)</option>
                                        <option value="rubika">روبیکا (Rubika)</option>
                                    </select>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-bold">شناسه چت (Chat ID)</label>
                                <input type="text" class="form-control text-start" name="chat_id" placeholder="@MyChannel OR -100123456" dir="ltr" required>
                                <small class="text-muted">نام کاربری عمومی کانال (با @) یا شناسه عددی چت خصوصی مدیر</small>
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-bold">توضیحات</label>
                                <textarea class="form-control" name="description" rows="3" placeholder="توضیحات اختیاری برای ادمین..."></textarea>
                            </div>
                            <div class="mb-3">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" name="is_active" id="isActiveSwitch" value="1" checked>
                                    <label class="form-check-label fw-bold" for="isActiveSwitch">وضعیت فعال بودن کانال</label>
                                </div>
                            </div>
                        </div>

                        <!-- TAB 2: Pricing & Category Filtering -->
                        <div class="tab-pane fade" id="tab-pricing">
                            <div class="card bg-light border-0 mb-3">
                                <div class="card-body py-3">
                                    <h6 class="fw-bold mb-2"><i class="bi bi-funnel-fill text-primary"></i> فیلتر دسته‌بندی‌های مجاز</h6>
                                    <p class="text-muted small mb-3">دسته‌بندی‌هایی که می‌خواهید محصولات آن‌ها در این کانال منتشر شوند را علامت بزنید. اگر هیچ دسته‌بندی را انتخاب نکنید، همه محصولات منتشر می‌شوند.</p>
                                    <div class="row row-cols-2 row-cols-md-3 g-2" id="categoriesCheckboxContainer">
                                        <!-- Categories dynamically populated -->
                                        <div class="col text-muted small">در حال بارگذاری دسته‌بندی‌ها...</div>
                                    </div>
                                </div>
                            </div>

                            <div class="card bg-light border-0">
                                <div class="card-body">
                                    <h6 class="fw-bold mb-3"><i class="bi bi-currency-exchange text-primary"></i> سیاست قیمت‌گذاری اختصاصی</h6>
                                    <div class="row">
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label small fw-bold">فرمول قیمت کانال</label>
                                            <select class="form-select" name="price_policy" id="pricePolicySelect">
                                                <option value="default">قیمت پیش‌فرض سایت (خرده‌فروشی)</option>
                                                <option value="wholesale">قیمت عمده‌فروشی پچین</option>
                                                <option value="retail_plus_percent">قیمت تک + درصد مشخص</option>
                                                <option value="retail_minus_percent">قیمت تک - درصد مشخص (تخفیف کانال)</option>
                                                <option value="wholesale_plus_percent">قیمت عمده + درصد مشخص</option>
                                                <option value="wholesale_minus_percent">قیمت عمده - درصد مشخص</option>
                                            </select>
                                        </div>
                                        <div class="col-md-6 mb-3" id="priceValueWrapper" style="display:none;">
                                            <label class="form-label small fw-bold">مقدار درصد (٪)</label>
                                            <input type="number" step="0.1" min="0" class="form-control" name="price_value" value="0.00">
                                            <small class="text-muted">درصد افزایش یا تخفیف فاکتور</small>
                                        </div>
                                    </div>
                                    <hr class="my-3">
                                    <div class="row">
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label small fw-bold">نوع لینک خرید</label>
                                            <select class="form-select" name="link_type">
                                                <option value="short">لینک کوتاه بومی وردپرس (/?p=123)</option>
                                                <option value="direct">لینک مستقیم بلند (سئو شده)</option>
                                            </select>
                                        </div>
                                        <div class="col-md-6 mb-3" id="inlineKeyboardWrapper">
                                            <div class="form-check form-switch mt-4 pt-2">
                                                <input class="form-check-input" type="checkbox" name="use_inline_keyboard" id="useInlineSwitch" value="1" checked>
                                                <label class="form-check-label small fw-bold" for="useInlineSwitch">استفاده از دکمه‌های شیشه‌ای شیک</label>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- TAB 3: Caption & Watermark Settings -->
                        <div class="tab-pane fade" id="tab-caption">
                            <div class="card bg-light border-0 mb-3">
                                <div class="card-body">
                                    <h6 class="fw-bold mb-3"><i class="bi bi-body-text text-primary"></i> ساختار هوشمند کپشن</h6>
                                    <p class="text-muted small mb-3">آیتم‌هایی که مایلید در متن ارسالی به این کانال نمایش داده شوند را تیک بزنید:</p>
                                    
                                    <div class="row row-cols-1 row-cols-sm-2 g-3">
                                        <div class="col">
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="caption_opts[show_category]" id="optsCat" value="1" checked>
                                                <label class="form-check-label" for="optsCat">نمایش دسته‌بندی محصول</label>
                                            </div>
                                        </div>
                                        <div class="col">
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="caption_opts[show_tags]" id="optsTags" value="1" checked>
                                                <label class="form-check-label" for="optsTags">نمایش هشتگ تگ‌های محصول</label>
                                            </div>
                                        </div>
                                        <div class="col">
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="caption_opts[show_gender]" id="optsGender" value="1" checked>
                                                <label class="form-check-label" for="optsGender">نمایش جنسیت (پوشاک/کفش)</label>
                                            </div>
                                        </div>
                                        <div class="col">
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="caption_opts[show_age_group]" id="optsAge" value="1" checked>
                                                <label class="form-check-label" for="optsAge">نمایش رده سنی</label>
                                            </div>
                                        </div>
                                        <div class="col">
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="caption_opts[show_total_stock]" id="optsTStock" value="1" checked>
                                                <label class="form-check-label" for="optsTStock">نمایش موجودی کلی</label>
                                            </div>
                                        </div>
                                        <div class="col">
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="caption_opts[show_variants_stock]" id="optsVStock" value="1" checked>
                                                <label class="form-check-label" for="optsVStock">نمایش تفکیکی تنوع‌های موجود انبار (فقط غیر صفرها)</label>
                                            </div>
                                        </div>
                                        <div class="col">
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="caption_opts[show_short_description]" id="optsSDesc" value="1">
                                                <label class="form-check-label" for="optsSDesc">نمایش توضیحات مختصر محصول</label>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="card bg-light border-0">
                                <div class="card-body">
                                    <h6 class="fw-bold mb-3"><i class="bi bi-image text-primary"></i> سیستم واترمارک هوشمند تصاویر (PHP-GD)</h6>
                                    <div class="row">
                                        <div class="col-md-6 mb-3">
                                            <div class="form-check form-switch mt-2">
                                                <input class="form-check-input" type="checkbox" name="use_watermark" id="useWatermarkSwitch" value="1">
                                                <label class="form-check-label fw-bold" for="useWatermarkSwitch">فعال‌سازی واتر‌مارک خودکار</label>
                                            </div>
                                        </div>
                                        <div class="col-md-6 mb-3" id="watermarkPathWrapper" style="display:none;">
                                            <label class="form-label small fw-bold">آدرس فایل واترمارک PNG در هاست</label>
                                            <input type="text" class="form-control text-start" name="watermark_path" placeholder="E:/proje/my_api/central_api/watermark.png" dir="ltr">
                                            <small class="text-muted">مسیر مطلق سرور به تصویر لوگوی شفاف شما</small>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                    </div>

                    <div class="modal-footer border-top mt-4 px-0 pb-0">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                        <button type="submit" class="btn btn-primary px-4">ذخیره تنظیمات کانال</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Manage Rules (Legacy Support) -->
<div class="modal fade" id="rulesModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-light">
                <h5 class="modal-title fw-bold">قوانین جانبی کانال <span id="rulesModalChannelName" class="fw-bold text-primary"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-info small border-0">
                    <i class="bi bi-info-circle"></i> علاوه بر فیلتر دسته‌بندی اصلی، می‌توانید شرایط جانبی بیشتری در اینجا اضافه کنید.
                </div>
                
                <ul class="list-group mb-4" id="rulesList">
                    <!-- Rules injected by JS -->
                </ul>

                <hr>
                <h6 class="fw-bold"><i class="bi bi-plus-circle-fill text-success"></i> افزودن قانون جدید</h6>
                <form id="addRuleForm" class="row g-2 align-items-end">
                    <input type="hidden" name="action" value="add_rule">
                    <input type="hidden" name="channel_id" id="ruleChannelId">
                    
                    <div class="col-md-4">
                        <label class="form-label small">شرط</label>
                        <select class="form-select form-select-sm" name="rule_type" id="ruleTypeSelect">
                            <option value="CATEGORY">دسته‌بندی (Category ID)</option>
                            <option value="SALES_TYPE">نوع فروش (عمده/تک)</option>
                            <option value="TAG">تگ (Tag)</option>
                            <option value="BRAND">برند (Brand)</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small">مقدار</label>
                        <div id="ruleValueContainer">
                            <input type="text" class="form-control form-select-sm" name="rule_value" placeholder="مقدار قانون..." required>
                        </div>
                    </div>
                    <div class="col-md-2">
                        <button type="submit" class="btn btn-success btn-sm w-100"><i class="bi bi-plus"></i> افزودن</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
const API_BASE = '<?php echo API_BASE_URL; ?>';
const API_KEY = '<?php echo UI_API_KEY; ?>';

let categories = [];
let allChannels = [];

// Load Categories
fetch(`${API_BASE}/categories.php`, { headers: { 'X-Api-Key': API_KEY } })
    .then(r => r.json())
    .then(d => {
        categories = d;
        populateCategoriesForm();
    })
    .catch(err => console.error("Error loading categories:", err));

// DOM elements control
document.getElementById('pricePolicySelect').addEventListener('change', function(e) {
    const val = e.target.value;
    const wrapper = document.getElementById('priceValueWrapper');
    if (val !== 'default' && val !== 'wholesale') {
        wrapper.style.display = 'block';
        wrapper.querySelector('input').setAttribute('required', 'required');
    } else {
        wrapper.style.display = 'none';
        wrapper.querySelector('input').removeAttribute('required');
    }
});

document.getElementById('useWatermarkSwitch').addEventListener('change', function(e) {
    const wrapper = document.getElementById('watermarkPathWrapper');
    if (e.target.checked) {
        wrapper.style.display = 'block';
        wrapper.querySelector('input').setAttribute('required', 'required');
    } else {
        wrapper.style.display = 'none';
        wrapper.querySelector('input').removeAttribute('required');
    }
});

document.getElementById('messengerTypeSelect').addEventListener('change', function(e) {
    const wrapper = document.getElementById('inlineKeyboardWrapper');
    if (e.target.value === 'eitaa') {
        wrapper.style.display = 'none';
    } else {
        wrapper.style.display = 'block';
    }
});

function populateCategoriesForm() {
    const container = document.getElementById('categoriesCheckboxContainer');
    if (!categories || categories.length === 0) {
        container.innerHTML = '<div class="col text-muted small">هیچ دسته‌بندی یافت نشد.</div>';
        return;
    }
    
    let html = '';
    categories.forEach(cat => {
        html += `
        <div class="col">
            <div class="form-check">
                <input class="form-check-input cat-checkbox" type="checkbox" name="allowed_categories[]" id="catCheck_${cat.id}" value="${cat.id}">
                <label class="form-check-label small" for="catCheck_${cat.id}">${cat.name}</label>
            </div>
        </div>`;
    });
    container.innerHTML = html;
}

function openAddChannelModal() {
    document.getElementById('addChannelModalLabel').innerHTML = '<i class="bi bi-plus-circle"></i> افزودن کانال پیام‌رسان جدید';
    const form = document.getElementById('addChannelForm');
    form.reset();
    document.getElementById('channelIdField').value = '';
    document.getElementById('priceValueWrapper').style.display = 'none';
    document.getElementById('watermarkPathWrapper').style.display = 'none';
    document.getElementById('inlineKeyboardWrapper').style.display = 'block';
    
    // Check default checkboxes
    form.querySelectorAll('.cat-checkbox').forEach(cb => cb.checked = false);
    
    // Set default caption options checked
    document.getElementById('optsCat').checked = true;
    document.getElementById('optsTags').checked = true;
    document.getElementById('optsGender').checked = true;
    document.getElementById('optsAge').checked = true;
    document.getElementById('optsTStock').checked = true;
    document.getElementById('optsVStock').checked = true;
    document.getElementById('optsSDesc').checked = false;

    // Reset general tab active
    const triggerEl = document.querySelector('#general-tab');
    bootstrap.Tab.getInstance(triggerEl)?.show() || new bootstrap.Tab(triggerEl).show();

    new bootstrap.Modal(document.getElementById('addChannelModal')).show();
}

function editChannel(channelId) {
    const ch = allChannels.find(c => c.id == channelId);
    if (!ch) return;

    document.getElementById('addChannelModalLabel').innerHTML = '<i class="bi bi-pencil-square"></i> ویرایش تنظیمات کانال';
    const form = document.getElementById('addChannelForm');
    form.reset();
    
    // Set simple fields
    document.getElementById('channelIdField').value = ch.id;
    form.querySelector('[name="name"]').value = ch.name;
    form.querySelector('[name="chat_id"]').value = ch.chat_id;
    form.querySelector('[name="description"]').value = ch.description || '';
    document.getElementById('messengerTypeSelect').value = ch.messenger_type || 'telegram';
    document.getElementById('isActiveSwitch').checked = ch.is_active == 1;
    document.getElementById('pricePolicySelect').value = ch.price_policy || 'default';
    form.querySelector('[name="price_value"]').value = ch.price_value || 0.00;
    form.querySelector('[name="link_type"]').value = ch.link_type || 'short';
    document.getElementById('useInlineSwitch').checked = ch.use_inline_keyboard == 1;
    document.getElementById('useWatermarkSwitch').checked = ch.use_watermark == 1;
    form.querySelector('[name="watermark_path"]').value = ch.watermark_path || '';

    // Trigger visible wrappers
    document.getElementById('pricePolicySelect').dispatchEvent(new Event('change'));
    document.getElementById('useWatermarkSwitch').dispatchEvent(new Event('change'));
    document.getElementById('messengerTypeSelect').dispatchEvent(new Event('change'));

    // Set categories checkboxes
    const allowedCats = ch.allowed_categories ? ch.allowed_categories.split(',') : [];
    form.querySelectorAll('.cat-checkbox').forEach(cb => {
        cb.checked = allowedCats.includes(cb.value);
    });

    // Set caption options
    const captionOpts = ch.caption_options ? JSON.parse(ch.caption_options) : {};
    document.getElementById('optsCat').checked = captionOpts.show_category !== 0;
    document.getElementById('optsTags').checked = captionOpts.show_tags !== 0;
    document.getElementById('optsGender').checked = captionOpts.show_gender !== 0;
    document.getElementById('optsAge').checked = captionOpts.show_age_group !== 0;
    document.getElementById('optsTStock').checked = captionOpts.show_total_stock !== 0;
    document.getElementById('optsVStock').checked = captionOpts.show_variants_stock !== 0;
    document.getElementById('optsSDesc').checked = captionOpts.show_short_description == 1;

    // Show general tab first
    const triggerEl = document.querySelector('#general-tab');
    bootstrap.Tab.getInstance(triggerEl)?.show() || new bootstrap.Tab(triggerEl).show();

    new bootstrap.Modal(document.getElementById('addChannelModal')).show();
}

function loadChannels() {
    fetch(`${API_BASE}/telegram_channels.php`, {
        headers: { 'X-Api-Key': API_KEY }
    })
    .then(response => response.json())
    .then(result => {
        const container = document.getElementById('channelsList');
        if (!result.success || result.data.length === 0) {
            container.innerHTML = '<div class="col-12 text-center text-muted p-5"><i class="bi bi-chat-left-dots fs-1"></i><p class="mt-2">هنوز کانالی تعریف نشده است.</p></div>';
            return;
        }

        allChannels = result.data;
        let html = '';

        result.data.forEach(ch => {
            let mBadge = '';
            let mClass = 'primary';
            if (ch.messenger_type === 'bale') {
                mBadge = '<i class="bi bi-chat-fill"></i> بله';
                mClass = 'success';
            } else if (ch.messenger_type === 'eitaa') {
                mBadge = '<i class="bi bi-chat-dots-fill"></i> ایتا';
                mClass = 'warning text-dark';
            } else if (ch.messenger_type === 'rubika') {
                mBadge = '<i class="bi bi-phone-fill"></i> روبیکا';
                mClass = 'info text-dark';
            } else {
                mBadge = '<i class="bi bi-telegram"></i> تلگرام';
                mClass = 'primary';
            }

            // Allowed Categories Display
            let catText = 'همه دسته‌بندی‌ها';
            if (ch.allowed_categories) {
                const catsCount = ch.allowed_categories.split(',').length;
                catText = `${catsCount} دسته‌بندی انتخاب شده`;
            }

            // Price Policy Display
            let policyText = 'پیش‌فرض (تک)';
            if (ch.price_policy === 'wholesale') policyText = 'قیمت عمده پچین';
            else if (ch.price_policy === 'retail_plus_percent') policyText = `خرده + ${parseFloat(ch.price_value)}٪`;
            else if (ch.price_policy === 'retail_minus_percent') policyText = `خرده - ${parseFloat(ch.price_value)}٪ (تخفیف)`;
            else if (ch.price_policy === 'wholesale_plus_percent') policyText = `عمده + ${parseFloat(ch.price_value)}٪`;
            else if (ch.price_policy === 'wholesale_minus_percent') policyText = `عمده - ${parseFloat(ch.price_value)}٪`;

            html += `
            <div class="col-md-6 col-lg-4 mb-4">
                <div class="card h-100 shadow-sm border-0 position-relative overflow-hidden card-channel">
                    <div class="card-body d-flex flex-column justify-content-between">
                        <div>
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="badge bg-${mClass} px-3 py-2 shadow-sm">${mBadge}</span>
                                <span class="badge bg-${ch.is_active == 1 ? 'light-success text-success' : 'light-secondary text-secondary'}">${ch.is_active == 1 ? 'فعال' : 'غیرفعال'}</span>
                            </div>
                            <h5 class="card-title fw-bold text-dark mt-2 mb-1">${ch.name}</h5>
                            <p class="text-muted small mb-2"><i class="bi bi-hash"></i> شناسه: <code>${ch.chat_id}</code></p>
                            <p class="card-text small text-secondary mb-3">${ch.description || 'بدون توضیحات اضافی.'}</p>
                            
                            <hr class="my-2">
                            <div class="small mb-1"><i class="bi bi-funnel"></i> دسته‌بندی‌ها: <span class="fw-bold text-primary">${catText}</span></div>
                            <div class="small mb-1"><i class="bi bi-cash-coin"></i> سیاست قیمت: <span class="fw-bold text-danger">${policyText}</span></div>
                            <div class="small mb-3"><i class="bi bi-image"></i> واترمارک: <span class="fw-bold">${ch.use_watermark == 1 ? '✅ فعال' : '❌ غیرفعال'}</span></div>
                        </div>
                        
                        <div class="d-flex justify-content-between align-items-center mt-3 pt-3 border-top">
                            <button class="btn btn-outline-primary btn-sm px-3" onclick="editChannel(${ch.id})">
                                <i class="bi bi-pencil-square"></i> تنظیمات کانال
                            </button>
                            <div class="btn-group">
                                <button class="btn btn-light btn-sm text-secondary" onclick='openRulesModal(${JSON.stringify(ch)})' title="قوانین جانبی">
                                    <i class="bi bi-filter-circle"></i> (${ch.rules ? ch.rules.length : 0})
                                </button>
                                <button class="btn btn-light btn-sm text-danger" onclick="deleteChannel(${ch.id})" title="حذف کانال">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>`;
        });
        container.innerHTML = html;
    })
    .catch(err => {
        console.error("Error loading channels:", err);
        document.getElementById('channelsList').innerHTML = '<div class="col-12 text-center text-danger p-5">خطا در واکشی اطلاعات از سرور مرکزی پچین!</div>';
    });
}

function openRulesModal(channel) {
    document.getElementById('rulesModalChannelName').textContent = channel.name;
    document.getElementById('ruleChannelId').value = channel.id;
    
    const list = document.getElementById('rulesList');
    list.innerHTML = '';
    
    if (channel.rules && channel.rules.length > 0) {
        channel.rules.forEach(rule => {
            let label = rule.rule_type;
            let val = rule.rule_value;
            
            list.innerHTML += `
            <li class="list-group-item d-flex justify-content-between align-items-center border-0 border-bottom">
                <span>
                    <span class="badge bg-info text-dark me-2">${label}</span>
                    <span class="fw-bold">${val}</span>
                </span>
                <button class="btn btn-sm btn-light text-danger rounded-circle" onclick="deleteRule(${rule.id}, ${channel.id})"><i class="bi bi-trash"></i></button>
            </li>`;
        });
    } else {
        list.innerHTML = '<li class="list-group-item text-muted text-center border-0">هیچ قانون جانبی تعریف نشده است.</li>';
    }
    
    new bootstrap.Modal(document.getElementById('rulesModal')).show();
}

// Handle Form Submission (Add / Edit)
document.getElementById('addChannelForm').onsubmit = function(e) {
    e.preventDefault();
    
    const form = e.target;
    const formData = new FormData(form);
    
    // Construct allowed_categories array
    const allowedCategories = [];
    form.querySelectorAll('.cat-checkbox:checked').forEach(cb => {
        allowedCategories.push(cb.value);
    });

    // Construct caption_options
    const captionOpts = {
        show_category: document.getElementById('optsCat').checked ? 1 : 0,
        show_tags: document.getElementById('optsTags').checked ? 1 : 0,
        show_gender: document.getElementById('optsGender').checked ? 1 : 0,
        show_age_group: document.getElementById('optsAge').checked ? 1 : 0,
        show_total_stock: document.getElementById('optsTStock').checked ? 1 : 0,
        show_variants_stock: document.getElementById('optsVStock').checked ? 1 : 0,
        show_short_description: document.getElementById('optsSDesc').checked ? 1 : 0
    };

    const payload = {
        action: 'create_channel',
        id: document.getElementById('channelIdField').value || null,
        name: formData.get('name'),
        chat_id: formData.get('chat_id'),
        description: formData.get('description'),
        is_active: document.getElementById('isActiveSwitch').checked ? 1 : 0,
        messenger_type: formData.get('messenger_type'),
        price_policy: formData.get('price_policy'),
        price_value: formData.get('price_value') || 0.00,
        link_type: formData.get('link_type'),
        use_inline_keyboard: document.getElementById('useInlineSwitch').checked ? 1 : 0,
        use_watermark: document.getElementById('useWatermarkSwitch').checked ? 1 : 0,
        watermark_path: formData.get('watermark_path') || null,
        allowed_categories: allowedCategories,
        caption_options: captionOpts
    };
    
    fetch(`${API_BASE}/telegram_channels.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Api-Key': API_KEY },
        body: JSON.stringify(payload)
    })
    .then(r => r.json())
    .then(res => {
        if(res.success) {
            bootstrap.Modal.getInstance(document.getElementById('addChannelModal')).hide();
            form.reset();
            loadChannels();
        } else {
            alert('Error: ' + res.error);
        }
    })
    .catch(err => alert("Error during saving channel settings: " + err));
};

// Handle Add Rule (Legacy)
document.getElementById('addRuleForm').onsubmit = function(e) {
    e.preventDefault();
    const formData = Object.fromEntries(new FormData(e.target));
    
    fetch(`${API_BASE}/telegram_channels.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Api-Key': API_KEY },
        body: JSON.stringify(formData)
    }).then(r => r.json()).then(res => {
        if(res.success) {
            bootstrap.Modal.getInstance(document.getElementById('rulesModal')).hide();
            e.target.reset();
            loadChannels();
        } else {
            alert('Error: ' + res.error);
        }
    });
};

function deleteChannel(id) {
    if(!confirm('آیا از حذف این کانال اطمینان دارید؟ تمام پست‌های مربوط به این کانال از آرشیو پچین پاک خواهند شد.')) return;
    fetch(`${API_BASE}/telegram_channels.php?id=${id}&type=channel`, { method: 'DELETE', headers: {'X-Api-Key': API_KEY} })
    .then(r => r.json())
    .then(res => { if(res.success) loadChannels(); else alert(res.error); });
}

function deleteRule(id) {
    if(!confirm('حذف این قانون جانبی؟')) return;
    fetch(`${API_BASE}/telegram_channels.php?id=${id}&type=rule`, { method: 'DELETE', headers: {'X-Api-Key': API_KEY} })
    .then(r => r.json())
    .then(res => { 
        if(res.success) {
            bootstrap.Modal.getInstance(document.getElementById('rulesModal')).hide();
            loadChannels(); 
        }
    });
}

function broadcastUnsent() {
    if(!confirm('آیا مایلید تمام محصولاتی که تا به امروز در کانال‌ها منتشر نشده‌اند به صف ارسال افزوده شوند؟ این فرآیند زمان‌بر است اما با سرعت تنظیم‌شده صف به آرامی پیش می‌رود.')) return;
    
    fetch(`${API_BASE}/telegram_broadcast.php?action=queue_all_unsent`, {
        method: 'POST',
        headers: { 'X-Api-Key': API_KEY }
    })
    .then(r => r.json())
    .then(res => {
        if(res.success) {
            alert('تمام محصولات منتشر نشده به صف ارسال افزوده شدند و به صورت خودکار توسط کرون‌جاب ارسال خواهند شد. ✅');
        } else {
            alert('خطا: ' + res.error);
        }
    })
    .catch(err => alert("ارسال با خطا روبرو شد: " + err));
}

// Initial Load
document.addEventListener('DOMContentLoaded', loadChannels);

// Dynamic Input Change for Rules
document.getElementById('ruleTypeSelect').addEventListener('change', function(e) {
    const container = document.getElementById('ruleValueContainer');
    if(e.target.value === 'CATEGORY') {
        let options = '<option value="">انتخاب کنید...</option>';
        categories.forEach(c => options += `<option value="${c.id}">${c.name}</option>`);
        container.innerHTML = `<select class="form-select form-select-sm" name="rule_value" required>${options}</select>`;
    } else if (e.target.value === 'SALES_TYPE') {
        container.innerHTML = `
            <select class="form-select form-select-sm" name="rule_value" required>
                <option value="RETAIL">خرده فروشی (تک)</option>
                <option value="WHOLESALE">عمده فروشی</option>
            </select>`;
    } else {
        container.innerHTML = '<input type="text" class="form-control form-select-sm" name="rule_value" placeholder="مقدار..." required>';
    }
});

function searchChatId() {
    const messenger = document.getElementById('finderMessenger').value;
    const search = document.getElementById('finderSearch').value;

    const errorDiv = document.getElementById('finderError');
    const loadingDiv = document.getElementById('finderLoading');
    const resultsWrapper = document.getElementById('finderResultsWrapper');
    const resultsBody = document.getElementById('finderResultsBody');
    const noResultsDiv = document.getElementById('finderNoResults');

    // Reset view
    errorDiv.style.display = 'none';
    noResultsDiv.style.display = 'none';
    resultsWrapper.style.display = 'none';
    loadingDiv.style.display = 'block';
    resultsBody.innerHTML = '';

    fetch('chat_id_finder_action.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json'
        },
        body: JSON.stringify({ messenger: messenger, search: search })
    })
    .then(r => r.json())
    .then(res => {
        loadingDiv.style.display = 'none';
        
        if (!res.success) {
            let errorHtml = `<i class="bi bi-exclamation-triangle-fill"></i> ${res.error}`;
            if (res.webhook_conflict && res.delete_url) {
                errorHtml += `<br><br><a href="${res.delete_url}" target="_blank" class="btn btn-warning btn-sm fw-bold text-dark"><i class="bi bi-trash-fill"></i> غیرفعال کردن موقت وب‌هوک بله جهت خواندن پیام‌ها</a>`;
            }
            errorDiv.innerHTML = errorHtml;
            errorDiv.style.display = 'block';
            return;
        }

        if (res.data.length === 0) {
            noResultsDiv.style.display = 'block';
            return;
        }

        res.data.forEach(item => {
            let typeBadge = '';
            if (item.chat_type === 'group' || item.chat_type === 'supergroup') {
                typeBadge = '<span class="badge bg-success">گروه</span>';
            } else if (item.chat_type === 'channel') {
                typeBadge = '<span class="badge bg-primary">کانال</span>';
            } else {
                typeBadge = '<span class="badge bg-secondary">خصوصی</span>';
            }

            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td><strong>${item.chat_title}</strong></td>
                <td>${typeBadge}</td>
                <td>${item.sender_name} <span class="text-muted">(@${item.sender_username || '-'})</span></td>
                <td style="max-width: 250px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">${item.text}</td>
                <td>${item.date}</td>
                <td>
                    <div class="input-group input-group-sm" style="width: 200px;">
                        <input type="text" class="form-control text-center text-dark fw-bold bg-light" value="${item.chat_id}" readonly>
                        <button class="btn btn-dark" onclick="copyToClipboard('${item.chat_id}', this)" type="button">
                            <i class="bi bi-clipboard"></i> کپی
                        </button>
                    </div>
                </td>
            `;
            resultsBody.appendChild(tr);
        });

        resultsWrapper.style.display = 'block';
    })
    .catch(err => {
        loadingDiv.style.display = 'none';
        errorDiv.innerHTML = '<i class="bi bi-exclamation-triangle-fill"></i> خطا در برقراری ارتباط با فایل اکشن.';
        errorDiv.style.display = 'block';
        console.error(err);
    });
}

function copyToClipboard(text, btn) {
    navigator.clipboard.writeText(text).then(() => {
        const originalHtml = btn.innerHTML;
        btn.innerHTML = '<i class="bi bi-check-lg"></i> کپی شد';
        btn.classList.replace('btn-dark', 'btn-success');
        setTimeout(() => {
            btn.innerHTML = originalHtml;
            btn.classList.replace('btn-success', 'btn-dark');
        }, 1500);
    }).catch(err => {
        btn.innerHTML = 'خطا در کپی';
        console.error(err);
    });
}
</script>

<?php require_once 'includes/footer.php'; ?>
