<?php
$page_title = "باشگاه مشتریان و CRM چندکاناله";
require_once 'includes/header.php';
require_once 'config.php';
require_once 'crm_service.php';

if (!isset($_SESSION['user_id'])) {
    echo '<div class="container my-5"><div class="alert alert-danger">لطفاً ابتدا وارد سیستم شوید.</div></div>';
    require_once 'includes/footer.php';
    exit();
}
?>

<div class="container-fluid px-3 px-md-4 py-3" style="max-width: 1500px;" dir="rtl">
    
    <!-- Top Header & Actions -->
    <div class="card mb-4 border-0 shadow-sm" style="border-radius: 16px; background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%); color: white;">
        <div class="card-body p-4 d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
            <div>
                <div class="d-flex align-items-center gap-2 mb-1" data-rbac-section="module_crm">
                    <i class="bi bi-people-fill fs-2"></i>
                    <h3 class="fw-bold mb-0" style="font-family: inherit;">باشگاه مشتریان و CRM چندکاناله</h3>
                </div>
                <p class="mb-0 opacity-90 small">
                    بانک اطلاعات یکپارچه مشتریان و تجمیع سوابق خرید از اسنپ‌شاپ، باسلام، ووکامرس، بله، تلگرام، اینستاگرام و فروش حضوری.
                </p>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <!-- Add Manual Customer / Order -->
                <button class="btn btn-light text-primary fw-bold rounded-pill px-3 shadow-sm d-flex align-items-center gap-1" data-bs-toggle="modal" data-bs-target="#addOrderModal">
                    <i class="bi bi-plus-circle-fill"></i>
                    <span>+ ثبت مشتری / سفارش دستی</span>
                </button>
                <!-- Export to CSV -->
                <button class="btn btn-outline-light rounded-pill px-3 shadow-sm d-flex align-items-center gap-1" onclick="exportCrmCsv()">
                    <i class="bi bi-file-earmark-excel-fill"></i>
                    <span>دانلود اکسل مشتریان</span>
                </button>
            </div>
        </div>
    </div>

    <!-- Stats Counter Cards -->
    <div class="row g-3 mb-4" id="crm-stats-cards">
        <div class="col-6 col-lg-3">
            <div class="card border-0 shadow-sm h-100 p-3" style="border-radius: 14px; border-right: 4px solid #4f46e5 !important;">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <small class="text-muted d-block mb-1">کل مشتریان یکتا</small>
                        <h4 class="fw-bold mb-0 text-dark" id="stat-total-customers">۰ نفر</h4>
                    </div>
                    <div class="bg-primary-subtle text-primary p-3 rounded-circle"><i class="bi bi-people fs-4"></i></div>
                </div>
            </div>
        </div>

        <div class="col-6 col-lg-3">
            <div class="card border-0 shadow-sm h-100 p-3" style="border-radius: 14px; border-right: 4px solid #10b981 !important;">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <small class="text-muted d-block mb-1">سفارش‌های اسنپ‌شاپ</small>
                        <h4 class="fw-bold mb-0 text-success" id="stat-snapp-orders">۰ سفارش</h4>
                    </div>
                    <div class="bg-success-subtle text-success p-3 rounded-circle"><i class="bi bi-bicycle fs-4"></i></div>
                </div>
            </div>
        </div>

        <div class="col-6 col-lg-3">
            <div class="card border-0 shadow-sm h-100 p-3" style="border-radius: 14px; border-right: 4px solid #f97316 !important;">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <small class="text-muted d-block mb-1">سفارش‌های باسلام</small>
                        <h4 class="fw-bold mb-0" style="color: #f97316;" id="stat-basalam-orders">۰ سفارش</h4>
                    </div>
                    <div class="p-3 rounded-circle" style="background: #ffedd5; color: #ea580c;"><i class="bi bi-shop fs-4"></i></div>
                </div>
            </div>
        </div>

        <div class="col-6 col-lg-3">
            <div class="card border-0 shadow-sm h-100 p-3" style="border-radius: 14px; border-right: 4px solid #6366f1 !important;">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <small class="text-muted d-block mb-1">سایت / پیام‌رسان‌ها</small>
                        <h4 class="fw-bold mb-0 text-primary" id="stat-other-orders">۰ سفارش</h4>
                    </div>
                    <div class="bg-primary-subtle text-primary p-3 rounded-circle"><i class="bi bi-cart-check fs-4"></i></div>
                </div>
            </div>
        </div>
    </div>

    <!-- Main CRM Table Card -->
    <div class="card border-0 shadow-sm" style="border-radius: 16px;">
        
        <!-- Filter & Search Toolbar -->
        <div class="card-header bg-transparent border-0 pt-4 px-4 pb-3">
            <div class="row g-2 align-items-center">
                
                <!-- Search Input -->
                <div class="col-12 col-md-4">
                    <div class="input-group shadow-sm" style="border-radius: 10px; overflow: hidden;">
                        <span class="input-group-text bg-light border-0"><i class="bi bi-search text-muted"></i></span>
                        <input type="text" id="filter-search" class="form-control border-0 bg-light" 
                               placeholder="جستجوی نام، تلفن، محله، کد رهگیری..." onkeyup="if(event.key==='Enter') loadCrmCustomers(1)">
                    </div>
                </div>

                <!-- Channel Filter -->
                <div class="col-6 col-md-2">
                    <select id="filter-channel" class="form-select bg-light border-0 shadow-sm" onchange="loadCrmCustomers(1)" style="border-radius: 10px;">
                        <option value="">همه کانال‌ها</option>
                        <option value="snapp_shop">🛵 اسنپ‌شاپ</option>
                        <option value="basalam">📦 باسلام</option>
                        <option value="woocommerce">🌐 سایت ووکامرس</option>
                        <option value="telegram">✈️ تلگرام</option>
                        <option value="bale">💬 پیام‌رسان بله</option>
                        <option value="instagram">📸 اینستاگرام</option>
                        <option value="in_person">🏪 فروش حضوری</option>
                    </select>
                </div>

                <!-- City / Area Filter -->
                <div class="col-6 col-md-2">
                    <input type="text" id="filter-city" class="form-control bg-light border-0 shadow-sm" 
                           placeholder="شهر / محله..." style="border-radius: 10px;" onkeyup="if(event.key==='Enter') loadCrmCustomers(1)">
                </div>

                <!-- Loyalty / Purchase Count Filter -->
                <div class="col-6 col-md-2">
                    <select id="filter-min-orders" class="form-select bg-light border-0 shadow-sm" onchange="loadCrmCustomers(1)" style="border-radius: 10px;">
                        <option value="0">همه مشتریان</option>
                        <option value="2">مشتریان وفادار (۲+ خرید)</option>
                        <option value="3">مشتریان VIP (۳+ خرید)</option>
                    </select>
                </div>

                <!-- Filter Actions -->
                <div class="col-6 col-md-2 d-flex gap-2">
                    <button class="btn btn-primary w-100 rounded-pill shadow-sm" onclick="loadCrmCustomers(1)">
                        <i class="bi bi-funnel"></i> اعمال فیلتر
                    </button>
                    <button class="btn btn-outline-secondary rounded-pill" onclick="resetCrmFilters()" title="حذف فیلترها">
                        <i class="bi bi-x-lg"></i>
                    </button>
                </div>

            </div>
        </div>

        <!-- Table Body -->
        <div class="card-body p-4 pt-0">
            <div class="table-responsive border rounded-3 overflow-hidden mb-3">
                <table class="table table-hover align-middle mb-0 text-center" style="font-size: 0.92rem;">
                    <thead class="table-light">
                        <tr>
                            <th>#</th>
                            <th class="text-end ps-3">نام و مشخصات مشتری</th>
                            <th>شماره تماس</th>
                            <th>کانال‌های خرید</th>
                            <th>شهر / محدوده آدرس</th>
                            <th>تعداد سفارشات</th>
                            <th>مجموع خرید (LTV)</th>
                            <th>آخرین خرید</th>
                            <th>عملیات</th>
                        </tr>
                    </thead>
                    <tbody id="crm-customers-tbody">
                        <tr>
                            <td colspan="9" class="py-5 text-center text-muted">
                                <div class="spinner-border spinner-border-sm text-primary me-1" role="status"></div>
                                در حال بارگذاری بانک اطلاعات مشتریان...
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Pagination Toolbar -->
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-center gap-2" id="crm-pagination-wrapper">
                <small class="text-muted" id="crm-total-count-text">نمایش مشتریان: ۰ نفر</small>
                <ul class="pagination pagination-sm mb-0" id="crm-pagination"></ul>
            </div>
        </div>

    </div>

</div>

<!-- Modal: Customer 360 Profile & Order History -->
<div class="modal fade" id="customerProfileModal" tabindex="-1" aria-labelledby="customerProfileModalLabel" aria-hidden="true" dir="rtl">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content border-0 shadow" style="border-radius: 16px;">
            <div class="modal-header bg-light border-0 py-3 px-4">
                <h5 class="modal-title fw-bold d-flex align-items-center gap-2" id="customerProfileModalLabel">
                    <i class="bi bi-person-badge-fill text-primary"></i>
                    <span>پرونده ۳۶۰ درجه مشتری: <span id="modal-cust-name" class="text-dark"></span></span>
                </h5>
                <button type="button" class="btn-close ms-0 me-auto" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                
                <!-- Customer Meta Summary -->
                <div class="row g-3 mb-4 bg-light p-3 rounded-3 border">
                    <div class="col-sm-6 col-md-3">
                        <small class="text-muted d-block">شماره موبایل:</small>
                        <span class="fw-bold font-monospace fs-6 text-dark" id="modal-cust-phone">-</span>
                    </div>
                    <div class="col-sm-6 col-md-3">
                        <small class="text-muted d-block">شهر / محدوده آدرس:</small>
                        <span class="fw-bold text-dark fs-6" id="modal-cust-city">-</span>
                    </div>
                    <div class="col-sm-6 col-md-3">
                        <small class="text-muted d-block">تعداد کل سفارشات:</small>
                        <span class="badge bg-primary fs-6 rounded-pill" id="modal-cust-orders-count">۰ سفارش</span>
                    </div>
                    <div class="col-sm-6 col-md-3">
                        <small class="text-muted d-block">مجموع ارزش خرید (LTV):</small>
                        <span class="fw-bold text-success fs-6" id="modal-cust-total-spent">۰ تومان</span>
                    </div>
                </div>

                <!-- Order History Timeline -->
                <h6 class="fw-bold mb-3 d-flex align-items-center gap-2">
                    <i class="bi bi-clock-history text-primary"></i>
                    <span>سوابق تمام سفارشات این مشتری در کانال‌های مختلف:</span>
                </h6>

                <div class="table-responsive border rounded-3 overflow-hidden mb-3">
                    <table class="table table-hover align-middle mb-0 text-center" style="font-size: 0.88rem;">
                        <thead class="table-light">
                            <tr>
                                <th>کانال خرید</th>
                                <th>شماره سفارش</th>
                                <th>کد رهگیری / پیک</th>
                                <th>شیوه ارسال</th>
                                <th>اقلام و محتویات</th>
                                <th>مبلغ (تومان)</th>
                                <th>جزئیات تکمیلی</th>
                                <th>تاریخ</th>
                            </tr>
                        </thead>
                        <tbody id="modal-cust-orders-tbody">
                            <!-- Dynamic Orders -->
                        </tbody>
                    </table>
                </div>

            </div>
            <div class="modal-footer border-0 bg-light py-2 px-4">
                <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">بستن</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Add Manual Customer / Order -->
<div class="modal fade" id="addOrderModal" tabindex="-1" aria-labelledby="addOrderModalLabel" aria-hidden="true" dir="rtl">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow" style="border-radius: 16px;">
            <div class="modal-header bg-light border-0 py-3 px-4">
                <h5 class="modal-title fw-bold d-flex align-items-center gap-2" id="addOrderModalLabel">
                    <i class="bi bi-plus-circle-fill text-primary"></i>
                    <span>ثبت سفارش / مشتری جدید</span>
                </h5>
                <button type="button" class="btn-close ms-0 me-auto" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <form id="manual-order-form" onsubmit="saveManualOrder(event)">
                    
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label fw-bold small">کانال سفارش: <span class="text-danger">*</span></label>
                            <select id="mo-channel" class="form-select" required>
                                <option value="in_person">🏪 فروش حضوری</option>
                                <option value="instagram">📸 اینستاگرام</option>
                                <option value="telegram">✈️ تلگرام</option>
                                <option value="bale">💬 پیام‌رسان بله</option>
                                <option value="woocommerce">🌐 سایت ووکامرس</option>
                                <option value="basalam">📦 باسلام</option>
                                <option value="snapp_shop">🛵 اسنپ‌شاپ</option>
                                <option value="manual">📞 تلفنی / دستی</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold small">شماره موبایل مشتری: <span class="text-danger">*</span></label>
                            <input type="tel" id="mo-phone" class="form-control font-monospace" placeholder="09123456789" required>
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label fw-bold small">نام و نام خانوادگی:</label>
                            <input type="text" id="mo-fullname" class="form-control" placeholder="نام مشتری...">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold small">شماره سفارش / فاکتور:</label>
                            <input type="text" id="mo-orderno" class="form-control font-monospace" placeholder="اختیاری (خودکار تولید می‌شود)">
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label fw-bold small">مبلغ کل فاکتور (تومان):</label>
                            <input type="number" id="mo-price" class="form-control" placeholder="مثال: 450000" min="0">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold small">شیوه ارسال:</label>
                            <input type="text" id="mo-shipping" class="form-control" placeholder="پست پیشتاز، تیپاکس، پیک، حضوری...">
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small">اقلام سفارش / کالاها:</label>
                        <input type="text" id="mo-items" class="form-control" placeholder="مثال: شلوار جین زاپ‌دار (۱ عدد) | تیشرت نخی (۲ عدد)">
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small">آدرس یا محدوده محله:</label>
                        <input type="text" id="mo-address" class="form-control" placeholder="شهر، خیابان، پلاک یا محله...">
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small">کد رهگیری مرسوله (در صورت ارسال پستی/تیپاکس):</label>
                        <input type="text" id="mo-tracking" class="form-control font-monospace" placeholder="کد رهگیری ۲۴ رقمی پست یا بارکد...">
                    </div>

                    <div class="d-flex justify-content-end gap-2 pt-2">
                        <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">انصراف</button>
                        <button type="submit" id="btn-save-manual-order" class="btn btn-primary rounded-pill px-4 fw-bold">
                            <i class="bi bi-check-lg"></i> ثبت اطلاعات در CRM
                        </button>
                    </div>

                </form>
            </div>
        </div>
    </div>
</div>

<!-- JavaScript Logic -->
<script>
const channelBadgeMap = {
    'snapp_shop': '<span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1"><i class="bi bi-bicycle"></i> اسنپ‌شاپ</span>',
    'basalam': '<span class="badge px-2 py-1 text-white" style="background:#f97316;"><i class="bi bi-shop"></i> باسلام</span>',
    'woocommerce': '<span class="badge bg-indigo-subtle text-primary border border-primary-subtle px-2 py-1"><i class="bi bi-globe2"></i> ووکامرس</span>',
    'telegram': '<span class="badge bg-info-subtle text-info border border-info-subtle px-2 py-1"><i class="bi bi-telegram"></i> تلگرام</span>',
    'bale': '<span class="badge bg-teal-subtle text-teal border border-teal-subtle px-2 py-1"><i class="bi bi-chat-dots-fill"></i> بله</span>',
    'instagram': '<span class="badge bg-pink-subtle text-danger border border-danger-subtle px-2 py-1"><i class="bi bi-instagram"></i> اینستاگرام</span>',
    'in_person': '<span class="badge bg-purple-subtle text-purple border border-purple-subtle px-2 py-1"><i class="bi bi-person-badge"></i> حضوری</span>',
    'manual': '<span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle px-2 py-1"><i class="bi bi-journal-text"></i> دستی</span>'
};

document.addEventListener('DOMContentLoaded', function() {
    loadCrmStats();
    loadCrmCustomers(1);
});

/**
 * بارگذاری آمارهای بالای صفحه
 */
function loadCrmStats() {
    fetch('crm_action.php?action=get_stats')
        .then(res => res.json())
        .then(res => {
            if (res.success && res.data) {
                const d = res.data;
                document.getElementById('stat-total-customers').innerText = `${d.total_customers.toLocaleString('fa-IR')} نفر`;
                
                const snappCount = (d.channels.snapp_shop ? d.channels.snapp_shop.count : 0);
                const basalamCount = (d.channels.basalam ? d.channels.basalam.count : 0);
                const otherCount = d.total_orders - snappCount - basalamCount;

                document.getElementById('stat-snapp-orders').innerText = `${snappCount.toLocaleString('fa-IR')} سفارش`;
                document.getElementById('stat-basalam-orders').innerText = `${basalamCount.toLocaleString('fa-IR')} سفارش`;
                document.getElementById('stat-other-orders').innerText = `${Math.max(0, otherCount).toLocaleString('fa-IR')} سفارش`;
            }
        });
}

/**
 * بارگذاری لیست مشتریان با فیلترها
 */
function loadCrmCustomers(page = 1) {
    const tbody = document.getElementById('crm-customers-tbody');
    const search = document.getElementById('filter-search').value.trim();
    const channel = document.getElementById('filter-channel').value;
    const city = document.getElementById('filter-city').value.trim();
    const minOrders = document.getElementById('filter-min-orders').value;
    const countText = document.getElementById('crm-total-count-text');

    tbody.innerHTML = `
        <tr>
            <td colspan="9" class="py-5 text-center text-muted">
                <div class="spinner-border spinner-border-sm text-primary me-1" role="status"></div>
                در حال جستجو و بارگذاری اطلاعات مشتریان...
            </td>
        </tr>
    `;

    const url = `crm_action.php?action=get_customers&page=${page}&search=${encodeURIComponent(search)}&channel=${encodeURIComponent(channel)}&city=${encodeURIComponent(city)}&min_orders=${minOrders}`;

    fetch(url)
        .then(res => res.json())
        .then(res => {
            if (!res.success || !res.data || res.data.length === 0) {
                tbody.innerHTML = `
                    <tr>
                        <td colspan="9" class="py-5 text-center text-muted">
                            <i class="bi bi-people fs-2 d-block mb-2 text-secondary opacity-50"></i>
                            هیچ مشتری با این مشخصات یافت نشد.
                        </td>
                    </tr>
                `;
                countText.innerText = 'نمایش مشتریان: ۰ نفر';
                renderCrmPagination(1, 1);
                return;
            }

            countText.innerText = `تعداد کل مشتریان منطبق: ${res.total.toLocaleString('fa-IR')} نفر (صفحه ${res.page} از ${res.total_pages})`;
            tbody.innerHTML = '';

            res.data.forEach((c, idx) => {
                const phone = c.phone ? `<span class="badge bg-light text-dark border font-monospace fs-6">${c.phone}</span>` : '<span class="text-muted small">بدون شماره</span>';
                const cityArea = [c.city, c.address_area].filter(Boolean).join(' - ') || '-';
                const spent = Number(c.total_spent || 0).toLocaleString('fa-IR') + ' تومان';
                const ordersCount = `<span class="badge ${c.total_orders_count > 1 ? 'bg-primary' : 'bg-secondary'} rounded-pill px-3 py-1">${c.total_orders_count} سفارش</span>`;
                const lastDate = c.last_order_date ? c.last_order_date.substring(0, 10) : '-';

                // کانال‌های خرید
                let chBadges = '';
                if (c.channels_used) {
                    const chs = c.channels_used.split(',');
                    chs.forEach(ch => {
                        chBadges += (channelBadgeMap[ch.trim()] || `<span class="badge bg-secondary">${ch}</span>`) + ' ';
                    });
                }

                tbody.innerHTML += `
                    <tr>
                        <td class="text-muted small">${(page - 1) * 20 + idx + 1}</td>
                        <td class="text-end ps-3">
                            <div class="fw-bold text-dark">${c.full_name || 'مشتری بدون نام'}</div>
                            <small class="text-muted">${c.province ? c.province + '، ' : ''}${c.city || ''}</small>
                        </td>
                        <td>${phone}</td>
                        <td>${chBadges}</td>
                        <td><small class="text-secondary">${cityArea}</small></td>
                        <td>${ordersCount}</td>
                        <td class="fw-bold text-success">${spent}</td>
                        <td class="small text-muted">${lastDate}</td>
                        <td>
                            <button class="btn btn-sm btn-outline-primary rounded-pill px-3 shadow-sm" onclick="showCustomerProfile(${c.id})">
                                <i class="bi bi-person-lines-fill"></i> پرونده ۳۶۰°
                            </button>
                        </td>
                    </tr>
                `;
            });

            renderCrmPagination(res.page, res.total_pages);
        })
        .catch(err => {
            tbody.innerHTML = `<tr><td colspan="9" class="py-4 text-center text-danger">خطا در دریافت لیست مشتریان.</td></tr>`;
        });
}

function renderCrmPagination(currentPage, totalPages) {
    const ul = document.getElementById('crm-pagination');
    ul.innerHTML = '';
    if (totalPages <= 1) return;

    for (let p = 1; p <= totalPages; p++) {
        const activeClass = (p === currentPage) ? 'active' : '';
        ul.innerHTML += `<li class="page-item ${activeClass}"><button class="page-link" onclick="loadCrmCustomers(${p})">${p}</button></li>`;
    }
}

function resetCrmFilters() {
    document.getElementById('filter-search').value = '';
    document.getElementById('filter-channel').value = '';
    document.getElementById('filter-city').value = '';
    document.getElementById('filter-min-orders').value = '0';
    loadCrmCustomers(1);
}

/**
 * باز کردن پرونده ۳۶۰ درجه مشتری
 */
function showCustomerProfile(customerId) {
    const modal = new bootstrap.Modal(document.getElementById('customerProfileModal'));
    const tbody = document.getElementById('modal-cust-orders-tbody');

    tbody.innerHTML = `<tr><td colspan="8" class="py-4 text-center text-muted"><div class="spinner-border spinner-border-sm text-primary"></div> در حال بارگذاری سوابق سفارشات...</td></tr>`;
    modal.show();

    fetch(`crm_action.php?action=get_customer_profile&id=${customerId}`)
        .then(res => res.json())
        .then(res => {
            if (!res.success || !res.data) {
                alert('خطا در دریافت اطلاعات مشتری.');
                return;
            }

            const c = res.data.customer;
            const orders = res.data.orders;

            document.getElementById('modal-cust-name').innerText = c.full_name || 'مشتری بدون نام';
            document.getElementById('modal-cust-phone').innerText = c.phone || 'ثبت نشده';
            document.getElementById('modal-cust-city').innerText = [c.city, c.address_area].filter(Boolean).join(' - ') || '-';
            document.getElementById('modal-cust-orders-count').innerText = `${c.total_orders_count} سفارش`;
            document.getElementById('modal-cust-total-spent').innerText = Number(c.total_spent || 0).toLocaleString('fa-IR') + ' تومان';

            tbody.innerHTML = '';
            if (!orders || orders.length === 0) {
                tbody.innerHTML = `<tr><td colspan="8" class="py-4 text-center text-muted">هیچ سفارشی برای این مشتری ثبت نشده است.</td></tr>`;
                return;
            }

            orders.forEach(o => {
                const chBadge = channelBadgeMap[o.channel] || `<span class="badge bg-secondary">${o.channel}</span>`;
                const cancelBadge = (o.status === 'canceled')
                    ? ` <span class="badge bg-danger ms-1" title="${(o.meta && o.meta.cancel_stage) ? o.meta.cancel_stage : 'لغوشده'}">لغوشده</span>`
                    : '';
                const price = Number(o.total_price || 0).toLocaleString('fa-IR') + ' تومان';
                const tracking = o.tracking_code ? `<span class="badge bg-light text-dark border font-monospace">${o.tracking_code}</span>` : '-';
                
                // اطلاعات اضافی مثل پیک اسنپ یا کد باسلام
                let extraInfo = '-';
                if (o.meta) {
                    if (o.meta.biker_name) extraInfo = `پیک: ${o.meta.biker_name} (${o.meta.biker_phone || ''})`;
                    else if (o.meta.postal_barcode) extraInfo = `کد پستی: ${o.meta.postal_barcode}`;
                    else if (o.meta.manual_note) extraInfo = o.meta.manual_note;
                }

                const date = o.created_at ? o.created_at.substring(0, 16) : '-';

                tbody.innerHTML += `
                    <tr>
                        <td>${chBadge}</td>
                        <td class="fw-bold font-monospace text-primary">${o.order_number}${cancelBadge}</td>
                        <td>${tracking}</td>
                        <td><small>${o.shipping_method || '-'}</small></td>
                        <td class="text-truncate" style="max-width: 250px;" title="${o.items_summary || ''}">${o.items_summary || '-'}</td>
                        <td class="fw-bold text-success">${price}</td>
                        <td><small class="text-muted">${extraInfo}</small></td>
                        <td class="small text-muted">${date}</td>
                    </tr>
                `;
            });
        });
}

/**
 * ذخیره سفارش دستی
 */
function saveManualOrder(e) {
    e.preventDefault();
    const btn = document.getElementById('btn-save-manual-order');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال ذخیره...';

    const formData = new FormData();
    formData.append('channel', document.getElementById('mo-channel').value);
    formData.append('phone', document.getElementById('mo-phone').value.trim());
    formData.append('full_name', document.getElementById('mo-fullname').value.trim());
    formData.append('order_number', document.getElementById('mo-orderno').value.trim());
    formData.append('total_price', document.getElementById('mo-price').value.trim());
    formData.append('shipping_method', document.getElementById('mo-shipping').value.trim());
    formData.append('items_summary', document.getElementById('mo-items').value.trim());
    formData.append('address', document.getElementById('mo-address').value.trim());
    formData.append('tracking_code', document.getElementById('mo-tracking').value.trim());

    fetch('crm_action.php?action=add_manual_order', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(res => {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-check-lg"></i> ثبت اطلاعات در CRM';

        if (res.success) {
            alert('سفارش و مشتری با موفقیت در CRM ثبت شد.');
            bootstrap.Modal.getInstance(document.getElementById('addOrderModal')).hide();
            document.getElementById('manual-order-form').reset();
            loadCrmStats();
            loadCrmCustomers(1);
        } else {
            alert('خطا: ' + res.message);
        }
    })
    .catch(err => {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-check-lg"></i> ثبت اطلاعات در CRM';
        alert('خطا در ارتباط با سرور.');
    });
}

function exportCrmCsv() {
    const search = document.getElementById('filter-search').value.trim();
    const channel = document.getElementById('filter-channel').value;
    const city = document.getElementById('filter-city').value.trim();
    const minOrders = document.getElementById('filter-min-orders').value;

    const url = `crm_action.php?action=export_csv&search=${encodeURIComponent(search)}&channel=${encodeURIComponent(channel)}&city=${encodeURIComponent(city)}&min_orders=${minOrders}`;
    window.location.href = url;
}
</script>

<?php require_once 'includes/footer.php'; ?>
