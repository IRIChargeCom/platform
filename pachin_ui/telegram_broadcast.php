<?php
// E:\proje\my_api\pachin_ui\telegram_broadcast.php
// Version: 4.0 - Targeted Segmented CRM Broadcaster

$page_title = "ارسال پیام هدفمند - کمپین هوشمند";
require_once 'includes/header.php';
require_once 'config.php';
?>

<div class="container-fluid py-4">
    <!-- Header -->
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
        <div>
            <h2 class="text-primary fw-bold mb-1"><i class="bi bi-megaphone-fill me-2"></i>طراحی و ارسال کمپین هوشمند</h2>
            <p class="text-muted small mb-0">ایجاد پیام انبوه شخصی‌سازی شده و هدفمند برای بخش‌های مختلف مشتریان ربات‌ها</p>
        </div>
        <div>
            <a href="telegram_users.php" class="btn btn-outline-secondary shadow-sm rounded-pill btn-sm">
                <i class="bi bi-arrow-right me-1"></i>بازگشت به کاربران
            </a>
        </div>
    </div>

    <div class="row">
        <!-- Message Composer Form (Right) -->
        <div class="col-lg-8 col-md-12 mb-4">
            <div class="card shadow-sm border-0 h-100 animate__animated animate__fadeInLeft">
                <div class="card-header bg-light py-3 border-0">
                    <h5 class="mb-0 fw-bold text-secondary"><i class="bi bi-pencil-square me-2"></i>طراحی پیام کمپین</h5>
                </div>
                <div class="card-body">
                    <!-- Filters section inside composer to calculate target count -->
                    <h6 class="fw-bold text-primary mb-3"><i class="bi bi-funnel me-1"></i>۱. تعیین فیلترهای هدف (مخاطبین کمپین)</h6>
                    
                    <div class="row g-3 mb-4 bg-light p-3 rounded-3">
                        <!-- Platform Filter -->
                        <div class="col-md-6">
                            <label class="form-label fw-bold small text-muted">پیام‌رسان مبدا:</label>
                            <div class="d-flex flex-wrap gap-3">
                                <div class="form-check">
                                    <input class="form-check-input filter-trigger" type="checkbox" value="telegram" id="c_plat_tg" checked>
                                    <label class="form-check-label small" for="c_plat_tg">تلگرام 🔵</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input filter-trigger" type="checkbox" value="bale" id="c_plat_bale" checked>
                                    <label class="form-check-label small" for="c_plat_bale">بله 🟢</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input filter-trigger" type="checkbox" value="rubika" id="c_plat_rb" checked>
                                    <label class="form-check-label small" for="c_plat_rb">روبیکا 🟡</label>
                                </div>
                            </div>
                        </div>

                        <!-- Buyer Type Filter -->
                        <div class="col-md-6">
                            <label class="form-label fw-bold small text-muted">بخش‌بندی مشتریان (User Type):</label>
                            <div class="d-flex flex-wrap gap-3">
                                <div class="form-check">
                                    <input class="form-check-input filter-trigger" type="checkbox" value="retail" id="c_type_rt" checked>
                                    <label class="form-check-label small" for="c_type_rt">خرید تکی (خرده‌فروشی)</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input filter-trigger" type="checkbox" value="wholesale" id="c_type_ws" checked>
                                    <label class="form-check-label small" for="c_type_ws">همکار عمده</label>
                                </div>
                            </div>
                        </div>

                        <!-- Gender Filter -->
                        <div class="col-md-6">
                            <label class="form-label fw-bold small text-muted">جنسیت مخاطب:</label>
                            <div class="d-flex flex-wrap gap-3">
                                <div class="form-check">
                                    <input class="form-check-input filter-trigger" type="checkbox" value="female" id="c_gen_f" checked>
                                    <label class="form-check-label small" for="c_gen_f">خانم 👩</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input filter-trigger" type="checkbox" value="male" id="c_gen_m" checked>
                                    <label class="form-check-label small" for="c_gen_m">آقا 👨</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input filter-trigger" type="checkbox" value="unknown" id="c_gen_u" checked>
                                    <label class="form-check-label small" for="c_gen_u">نامشخص ❓</label>
                                </div>
                            </div>
                        </div>

                        <!-- Region Filter -->
                        <div class="col-md-6">
                            <label class="form-label fw-bold small text-muted">محل سکونت:</label>
                            <div class="d-flex flex-wrap gap-3">
                                <div class="form-check">
                                    <input class="form-check-input filter-trigger" type="checkbox" value="تهران" id="c_reg_th" checked>
                                    <label class="form-check-label small" for="c_reg_th">تهران 🏙️</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input filter-trigger" type="checkbox" value="سایر شهرستان‌ها" id="c_reg_sh" checked>
                                    <label class="form-check-label small" for="c_reg_sh">سایر شهرستان‌ها 🌍</label>
                                </div>
                            </div>
                        </div>

                        <hr class="text-muted my-2">

                        <!-- Category Preferences -->
                        <div class="col-12">
                            <label class="form-label fw-bold small text-muted d-block">دسته‌بندی‌های ترجیحی (اختیاری):</label>
                            <div class="d-flex flex-wrap gap-3">
                                <div class="form-check">
                                    <input class="form-check-input filter-trigger" type="checkbox" value="clothing" id="p_cat_cloth">
                                    <label class="form-check-label small" for="p_cat_cloth">پوشاک</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input filter-trigger" type="checkbox" value="home" id="p_cat_home">
                                    <label class="form-check-label small" for="p_cat_home">لوازم خانگی</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input filter-trigger" type="checkbox" value="slippers" id="p_cat_slip">
                                    <label class="form-check-label small" for="p_cat_slip">دمپایی</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input filter-trigger" type="checkbox" value="kids_shoes" id="p_cat_kids">
                                    <label class="form-check-label small" for="p_cat_kids">کفش بچه‌گانه</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input filter-trigger" type="checkbox" value="bags" id="p_cat_bags">
                                    <label class="form-check-label small" for="p_cat_bags">کیف</label>
                                </div>
                            </div>
                        </div>

                        <!-- Size Preferences -->
                        <div class="col-12 mt-2">
                            <label class="form-label fw-bold small text-muted d-block">رده‌های سایزی ترجیحی (اختیاری):</label>
                            <div class="d-flex flex-wrap gap-3">
                                <div class="form-check">
                                    <input class="form-check-input filter-trigger" type="checkbox" value="infant" id="p_sz_inf">
                                    <label class="form-check-label small" for="p_sz_inf">👶 نوپا (۱۶-۲۴)</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input filter-trigger" type="checkbox" value="kids" id="p_sz_kids">
                                    <label class="form-check-label small" for="p_sz_kids">👦 بچه‌گانه (۲۵-۳۰)</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input filter-trigger" type="checkbox" value="teen" id="p_sz_teen">
                                    <label class="form-check-label small" for="p_sz_teen">👧 نوجوان (۳۰-۳۵)</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input filter-trigger" type="checkbox" value="mid" id="p_sz_mid">
                                    <label class="form-check-label small" for="p_sz_mid">👩 میانه (۳۵-۴۰)</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input filter-trigger" type="checkbox" value="men" id="p_sz_men">
                                    <label class="form-check-label small" for="p_sz_men">👨 مردانه (۴۰-۴۷)</label>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Message text composer -->
                    <h6 class="fw-bold text-primary mb-3"><i class="bi bi-chat-text-fill me-1"></i>۲. نگارش متن پیام عمومی کمپین</h6>
                    <div class="mb-4">
                        <textarea id="broadcastMessage" class="form-control text-start" dir="rtl" rows="8" 
                                  placeholder="سلام #اسم عزیز،&#10;شگفتانه آخر فصل ویانزا آغاز شد! کفش‌های جدید رده سایز مورد علاقه شما آماده است..."></textarea>
                        <div class="form-text small mt-1">شما مجاز به استفاده از کدهای متغیر پویا هستید. راهنمای درج کدها در پنل سمت چپ درج شده است.</div>
                    </div>

                    <!-- Counter and Submit -->
                    <div class="d-flex justify-content-between align-items-center bg-light p-3 rounded-3 flex-wrap gap-2">
                        <div class="d-flex align-items-center gap-2">
                            <span class="fw-bold text-secondary">حجم مخاطبین کمپین:</span>
                            <span class="badge bg-primary fs-6 px-3 py-2 rounded-pill shadow-sm" id="matchingCountLabel">
                                <span class="spinner-border spinner-border-sm me-1" role="status"></span>محاسبه...
                            </span>
                        </div>
                        <div>
                            <button type="button" id="btnLaunchBroadcast" class="btn btn-success shadow px-4 rounded-pill fw-bold" onclick="confirmBroadcast()">
                                <i class="bi bi-send-fill me-2"></i>ارسال نهایی کمپین پیام انبوه
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Placeholders and Guidelines Guide (Left) -->
        <div class="col-lg-4 col-md-12">
            <!-- Guidelines Card -->
            <div class="card shadow-sm border-0 mb-4 animate__animated animate__fadeInRight">
                <div class="card-header bg-light py-3 border-0">
                    <h5 class="mb-0 fw-bold text-secondary"><i class="bi bi-magic me-2"></i>کدهای شخصی‌سازی پویا</h5>
                </div>
                <div class="card-body">
                    <p class="text-muted small">هنگام ارسال پیام، سیستم به طور خودکار اطلاعات واقعی هر مخاطب را به جای عبارت‌های زیر جایگزین می‌کند تا صمیمیت و جذابیت پیام افزایش یابد:</p>
                    
                    <div class="table-responsive">
                        <table class="table table-bordered table-sm align-middle small mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>عبارت درج شده</th>
                                    <th>جایگزینی برای کاربر</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td><code class="text-danger fw-bold fs-6">#اسم</code></td>
                                    <td>نام کوچک یا نام مستعار مخاطب (مثال: علی)</td>
                                </tr>
                                <tr>
                                    <td><code class="text-danger fw-bold fs-6">#فامیلی</code></td>
                                    <td>به صورت پیش‌فرض کلمه <span class="badge bg-secondary">گرامی</span> درج می‌شود.</td>
                                </tr>
                                <tr>
                                    <td><code class="text-danger fw-bold fs-6">#تلفن</code></td>
                                    <td>شماره تلفن همراه ثبت شده کاربر (مثال: 09121234567)</td>
                                </tr>
                                <tr>
                                    <td><code class="text-danger fw-bold fs-6">#منطقه</code></td>
                                    <td>استان/منطقه ثبت شده (تهران یا سایر شهرستان‌ها)</td>
                                </tr>
                                <tr>
                                    <td><code class="text-danger fw-bold fs-6">#پلتفرم</code></td>
                                    <td>پیام‌رسان مبدا به زبان فارسی (مثال: تلگرام، بله، روبیکا)</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="alert alert-warning mt-3 mb-0 small">
                        <i class="bi bi-info-circle-fill me-2"></i><strong>توجه:</strong> اگر کاربری فیلدهای اختیاری (مثل نام یا منطقه) را در ربات ثبت نکرده باشد، سیستم به طور هوشمند عبارات عمومی (مانند "عزیز" یا "نامشخص") را جایگزین خواهد کرد تا پیام دچار اختلال نشود.
                    </div>
                </div>
            </div>

            <!-- Pro Tips Card -->
            <div class="card shadow-sm border-0 animate__animated animate__fadeInRight animate__delay-1s">
                <div class="card-header bg-light py-3 border-0">
                    <h5 class="mb-0 fw-bold text-secondary"><i class="bi bi-lightning-charge-fill me-2"></i>نکات کلیدی کمپین‌ها</h5>
                </div>
                <div class="card-body">
                    <ul class="text-muted small ps-3 mb-0">
                        <li class="mb-2"><strong>احترام به حریم خصوصی:</strong> تلاش کنید پیام‌های ارسالی جشنواره حاوی کدهای تخفیف واقعی باشند تا مخاطبین نسبت به ماندگاری در ربات تمایل پیدا کنند.</li>
                        <li class="mb-2"><strong>سایز بندی هدفمند:</strong> اگر صندل بچه گانه موجود کرده‌اید، فقط برای والدینی که رده سایزی <strong>👶 نوپا</strong> یا <strong>👦 بچه‌گانه</strong> را انتخاب کرده‌اند پیام ارسال کنید.</li>
                        <li class="mb-0"><strong>تنظیمات ضد اسپم:</strong> سیستم به طور خودکار بین ارسال هر پیام ۵۰ میلی‌ثانیه تاخیر اعمال می‌کند تا احتمال مسدود شدن بات توسط سرورهای پیام‌رسان‌ها به صفر برسد.</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Launch Progress/Loading Modal -->
<div class="modal fade" id="statusModal" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-body p-5 text-center" id="statusModalBody">
                <div class="spinner-grow text-success" style="width: 3rem; height: 3rem;" role="status"></div>
                <h5 class="fw-bold mt-4 mb-2 text-dark">در حال ارسال کمپین پیام انبوه...</h5>
                <p class="text-muted small mb-0">سیستم در حال تطبیق متغیرها و ارسال پیام‌ها است. لطفاً پنجره را نبندید.</p>
            </div>
        </div>
    </div>
</div>

<script>
const API_BASE = '<?php echo API_BASE_URL; ?>';
const API_KEY = '<?php echo UI_API_KEY; ?>';
let activeCount = 0;

function getActiveFilters() {
    const filters = {};
    
    // Platforms
    const platforms = [];
    if(document.getElementById('c_plat_tg').checked) platforms.push('telegram');
    if(document.getElementById('c_plat_bale').checked) platforms.push('bale');
    if(document.getElementById('c_plat_rb').checked) platforms.push('rubika');
    filters.messenger_types = platforms;

    // Buyer Types
    const userTypes = [];
    if(document.getElementById('c_type_rt').checked) userTypes.push('retail');
    if(document.getElementById('c_type_ws').checked) userTypes.push('wholesale');
    filters.user_types = userTypes;

    // Genders
    const genders = [];
    if(document.getElementById('c_gen_f').checked) genders.push('female');
    if(document.getElementById('c_gen_m').checked) genders.push('male');
    if(document.getElementById('c_gen_u').checked) genders.push('unknown');
    filters.genders = genders;

    // Regions
    const regions = [];
    if(document.getElementById('c_reg_th').checked) regions.push('تهران');
    if(document.getElementById('c_reg_sh').checked) regions.push('سایر شهرستان‌ها');
    filters.regions = regions;

    // Preferred Categories
    const cats = [];
    if(document.getElementById('p_cat_cloth').checked) cats.push('clothing');
    if(document.getElementById('p_cat_home').checked) cats.push('home');
    if(document.getElementById('p_cat_slip').checked) cats.push('slippers');
    if(document.getElementById('p_cat_kids').checked) cats.push('kids_shoes');
    if(document.getElementById('p_cat_bags').checked) cats.push('bags');
    if(cats.length > 0) filters.preferred_categories = cats;

    // Preferred Sizes
    const sizes = [];
    if(document.getElementById('p_sz_inf').checked) sizes.push('infant');
    if(document.getElementById('p_sz_kids').checked) sizes.push('kids');
    if(document.getElementById('p_sz_teen').checked) sizes.push('teen');
    if(document.getElementById('p_sz_mid').checked) sizes.push('mid');
    if(document.getElementById('p_sz_men').checked) sizes.push('men');
    if(sizes.length > 0) filters.preferred_sizes = sizes;

    return filters;
}

function calculateTargetCount() {
    const label = document.getElementById('matchingCountLabel');
    label.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span>محاسبه...';

    const filters = getActiveFilters();

    fetch(`${API_BASE}/crm_broadcast.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Api-Key': API_KEY },
        body: JSON.stringify({ action: 'count', filters: filters })
    })
    .then(r => r.json())
    .then(res => {
        if(res.success) {
            activeCount = res.count;
            label.textContent = `${activeCount} نفر`;
            
            // Disable send button if count is 0
            document.getElementById('btnLaunchBroadcast').disabled = (activeCount === 0);
        } else {
            label.textContent = 'خطا در محاسبه';
        }
    })
    .catch(err => {
        console.error('Error counting target users:', err);
        label.textContent = 'خطا در اتصال';
    });
}

function confirmBroadcast() {
    const message = document.getElementById('broadcastMessage').value.trim();
    if (!message) {
        alert('لطفاً ابتدا متن پیام کمپین را بنویسید.');
        return;
    }

    if (activeCount === 0) {
        alert('تعداد مخاطبان هدف کمپین صفر است. ارسال پیام مقدور نیست.');
        return;
    }

    if (!confirm(`⚠️ هشدار امنیتی:\n\nآیا از ارسال این پیام برای ${activeCount} نفر از اعضای واقعی ربات‌ها اطمینان دارید؟ این عملیات بلافاصله انجام شده و قابل توقف نخواهد بود.`)) {
        return;
    }

    // Open loading modal
    const modalEl = document.getElementById('statusModal');
    const modal = new bootstrap.Modal(modalEl);
    modal.show();

    const filters = getActiveFilters();

    fetch(`${API_BASE}/crm_broadcast.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Api-Key': API_KEY },
        body: JSON.stringify({ action: 'send', message: message, filters: filters })
    })
    .then(r => r.json())
    .then(res => {
        if(res.success) {
            document.getElementById('statusModalBody').innerHTML = `
                <div class="text-success fs-1 mb-3 animate__animated animate__zoomIn"><i class="bi bi-check-circle-fill"></i></div>
                <h5 class="fw-bold text-dark">ارسال کمپین با موفقیت پایان یافت! ✅</h5>
                <p class="text-muted small mb-4">${res.message}</p>
                <button type="button" class="btn btn-primary rounded-pill px-4 btn-sm" onclick="window.location.reload()">تایید و بستن</button>
            `;
        } else {
            document.getElementById('statusModalBody').innerHTML = `
                <div class="text-danger fs-1 mb-3 animate__animated animate__headShake"><i class="bi bi-exclamation-triangle-fill"></i></div>
                <h5 class="fw-bold text-dark">بروز خطا در کمپین ❌</h5>
                <p class="text-muted small mb-4">${res.error || 'خطای سرور رخ داد.'}</p>
                <button type="button" class="btn btn-secondary rounded-pill px-4 btn-sm" data-bs-dismiss="modal">بازگشت و اصلاح</button>
            `;
        }
    })
    .catch(err => {
        console.error('Error during broadcast campaign:', err);
        document.getElementById('statusModalBody').innerHTML = `
            <div class="text-danger fs-1 mb-3"><i class="bi bi-wifi-off"></i></div>
            <h5 class="fw-bold text-dark">خطای عدم اتصال شبکه</h5>
            <p class="text-muted small mb-4">بروز خطا در اتصال به سرور مرکزی.</p>
            <button type="button" class="btn btn-secondary rounded-pill px-4 btn-sm" data-bs-dismiss="modal">بستن</button>
        `;
    });
}

document.addEventListener('DOMContentLoaded', () => {
    // Add event listeners to all filters to trigger live count recalculation
    document.querySelectorAll('.filter-trigger').forEach(el => {
        el.addEventListener('change', calculateTargetCount);
    });
    
    // Initial calculation
    calculateTargetCount();
});
</script>

<?php require_once 'includes/footer.php'; ?>
