<?php
// E:\proje\my_api\pachin_ui\bot_activities.php
// Version: 4.0 - Premium Live Bot Activity Monitor & Stats Dashboard

$page_title = "مانیتورینگ زنده رویدادهای ربات";
require_once 'includes/header.php';
require_once 'config.php';
?>

<div class="container-fluid py-4">
    <!-- Header -->
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
        <div>
            <h2 class="text-primary fw-bold mb-1"><i class="bi bi-activity me-2"></i>مانیتورینگ زنده فعالیت ربات‌ها</h2>
            <p class="text-muted small mb-0">رصد لحظه‌ای کنش‌های اعضا در پیام‌رسان‌ها به همراه آمارهای روزانه فعالیت</p>
        </div>
        <div class="d-flex gap-2">
            <button id="btnRefreshLogs" class="btn btn-light shadow-sm rounded-pill btn-sm" onclick="loadActivities()">
                <i class="bi bi-arrow-clockwise me-1"></i>بروزرسانی لحظه‌ای
            </button>
            <button id="btnClearActivities" class="btn btn-outline-danger shadow-sm rounded-pill btn-sm" onclick="clearActivityLogs()">
                <i class="bi bi-trash3-fill me-1"></i>پاک‌سازی کل رویدادها
            </button>
            <a href="telegram_users.php" class="btn btn-outline-primary shadow-sm rounded-pill btn-sm">
                <i class="bi bi-arrow-right me-1"></i>پروفایل‌های CRM
            </a>
        </div>
    </div>

    <!-- Live Stats Widget Cards (Today's counters) -->
    <div class="row mb-4">
        <!-- New Starts Today Card -->
        <div class="col-md-4 col-sm-12 mb-3">
            <div class="card border-0 bg-primary text-white shadow shadow-sm position-relative overflow-hidden h-100" style="background: linear-gradient(135deg, #3b82f6 0%, #1d4ed8 100%) !important;">
                <div class="card-body py-4">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="text-white-50 small fw-bold mb-1">عضویت‌ها و استارت‌های جدید امروز</h6>
                            <h2 class="fw-bold mb-0" id="statStartsToday">0</h2>
                        </div>
                        <div class="bg-white bg-opacity-20 rounded-circle p-3">
                            <i class="bi bi-person-plus-fill fs-3"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Stock Inquiries Today Card -->
        <div class="col-md-4 col-sm-12 mb-3">
            <div class="card border-0 bg-success text-white shadow shadow-sm position-relative overflow-hidden h-100" style="background: linear-gradient(135deg, #10b981 0%, #047857 100%) !important;">
                <div class="card-body py-4">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="text-white-50 small fw-bold mb-1">استعلام‌های موجودی امروز</h6>
                            <h2 class="fw-bold mb-0" id="statInquiriesToday">0</h2>
                        </div>
                        <div class="bg-white bg-opacity-20 rounded-circle p-3">
                            <i class="bi bi-box-seam-fill fs-3"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Order Trackings Today Card -->
        <div class="col-md-4 col-sm-12 mb-3">
            <div class="card border-0 bg-warning text-dark shadow shadow-sm position-relative overflow-hidden h-100" style="background: linear-gradient(135deg, #f59e0b 0%, #b45309 100%) !important; color: white !important;">
                <div class="card-body py-4">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="text-white-50 small fw-bold mb-1">رهگیری‌های پستی سفارشات امروز</h6>
                            <h2 class="fw-bold mb-0" id="statTrackingsToday">0</h2>
                        </div>
                        <div class="bg-white bg-opacity-20 rounded-circle p-3">
                            <i class="bi bi-truck fs-3"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <!-- Dynamic Event Timeline Table (Right - 9 Columns) -->
        <div class="col-lg-9 col-md-12 mb-4">
            <div class="card shadow-sm border-0 animate__animated animate__fadeInUp">
                <div class="card-header bg-light py-3 border-0 d-flex justify-content-between align-items-center">
                    <h5 class="mb-0 fw-bold text-secondary"><i class="bi bi-clock-history me-2"></i>گزارش رویدادهای زنده کاربران</h5>
                    <span class="badge bg-success-subtle text-success border border-success px-3 py-1 rounded-pill" id="liveIndicator">
                        <span class="spinner-grow spinner-grow-sm me-1 text-success" style="width: 8px; height: 8px;" role="status"></span>زنده
                    </span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-4" style="width: 15%">زمان ثبت</th>
                                    <th style="width: 15%">کاربر ربات</th>
                                    <th style="width: 12%">پیام‌رسان</th>
                                    <th style="width: 15%">نوع کنش</th>
                                    <th style="width: 35%">شرح رویداد</th>
                                    <th class="pe-4 text-center" style="width: 8%">جزئیات</th>
                                </tr>
                            </thead>
                            <tbody id="activitiesTableBody">
                                <tr><td colspan="6" class="text-center p-5"><div class="spinner-border text-primary" role="status"></div><div class="mt-2 small text-muted">در حال بارگذاری لاگ رویدادها...</div></td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Monitoring Config Sidebar (Left - 3 Columns) -->
        <div class="col-lg-3 col-md-12">
            <!-- Dynamic Limit Config Card -->
            <div class="card shadow-sm border-0 mb-4 animate__animated animate__fadeInRight">
                <div class="card-header bg-light py-3 border-0">
                    <h5 class="mb-0 fw-bold text-secondary"><i class="bi bi-sliders me-2"></i>تنظیمات مانیتورینگ</h5>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <label for="configLimit" class="form-label fw-bold small text-muted">حداکثر نمایش رویدادهای اخیر:</label>
                        <select id="configLimit" class="form-select" onchange="updateLimitSetting(this.value)">
                            <option value="50">۵۰ رویداد اخیر</option>
                            <option value="100">۱۰۰ رویداد اخیر (پیش‌فرض)</option>
                            <option value="200">۲۰۰ رویداد اخیر</option>
                            <option value="500">۵۰۰ رویداد اخیر</option>
                            <option value="1000">۱۰۰۰ رویداد اخیر</option>
                        </select>
                        <div class="form-text small mt-2">تعداد کل لاگ‌های اخیری که مایل هستید جهت بررسی رفتار زنده در جدول لود شود را تعیین کنید.</div>
                    </div>
                </div>
            </div>

            <!-- Bot Diagnostic Info Card -->
            <div class="card shadow-sm border-0 mb-4 animate__animated animate__fadeInRight animate__delay-1s">
                <div class="card-header bg-light py-3 border-0">
                    <h5 class="mb-0 fw-bold text-secondary"><i class="bi bi-info-circle-fill me-2"></i>راهنمای انواع رویداد</h5>
                </div>
                <div class="card-body">
                    <div class="mb-2">
                        <span class="badge bg-success-subtle text-success border border-success me-1">register_complete</span>
                        <div class="small text-muted mt-1">عضویت موفق کاربر و اتمام ویزارد تعاملی CRM.</div>
                    </div>
                    <hr class="my-2">
                    <div class="mb-2">
                        <span class="badge bg-primary-subtle text-primary border border-primary me-1">stock_check_complete</span>
                        <div class="small text-muted mt-1">استعلام نهایی موجودی کالاها از روی برند، مدل و سایز.</div>
                    </div>
                    <hr class="my-2">
                    <div class="mb-0">
                        <span class="badge bg-warning-subtle text-warning border border-warning me-1">order_track_auto</span>
                        <div class="small text-muted mt-1">رهگیری اتوماتیک سفارش‌های ثبت شده در ووکامرس.</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Payload View Modal -->
<div class="modal fade" id="payloadModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-dark text-white border-0 py-3">
                <h5 class="modal-title fw-bold"><i class="bi bi-code-slash me-2"></i>جزئیات فنی رویداد (JSON)</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body bg-light p-4">
                <pre id="modalJsonContent" class="p-3 bg-white border rounded text-start" dir="ltr" style="font-size: 0.85rem; max-height: 400px; overflow-y: auto;"></pre>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn btn-secondary rounded-pill btn-sm" data-bs-dismiss="modal">بستن</button>
            </div>
        </div>
    </div>
</div>

<script>
const API_BASE = '<?php echo API_BASE_URL; ?>';
const API_KEY = '<?php echo UI_API_KEY; ?>';

// Default limit retrieval from safe localStorage with fallback to 100
function getLimitSetting() {
    try {
        const stored = localStorage.getItem('bot_events_limit');
        return stored ? parseInt(stored) : 100;
    } catch(e) {
        return 100;
    }
}

function updateLimitSetting(value) {
    try {
        localStorage.setItem('bot_events_limit', value);
    } catch(e) {
        console.warn('localStorage write failed:', e);
    }
    loadActivities(); // Reload table immediately with the new limit!
}

function loadActivities() {
    const limit = getLimitSetting();
    
    // Sync UI select value
    document.getElementById('configLimit').value = limit;

    fetch(`${API_BASE}/bot_activities.php?limit=${limit}`, {
        headers: { 'X-Api-Key': API_KEY }
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            // Render Stats Widgets
            document.getElementById('statStartsToday').textContent = res.stats.starts_today;
            document.getElementById('statInquiriesToday').textContent = res.stats.inquiries_today;
            document.getElementById('statTrackingsToday').textContent = res.stats.trackings_today;

            // Render Table
            renderTable(res.data);
        } else {
            console.error('API Error:', res.error);
        }
    })
    .catch(err => {
        console.error('Network Error:', err);
    });
}

function renderTable(activities) {
    const tbody = document.getElementById('activitiesTableBody');

    if (!activities || activities.length === 0) {
        tbody.innerHTML = '<tr><td colspan="6" class="text-center p-5 text-muted"><i class="bi bi-clock fs-2 d-block mb-2"></i>هیچ رویدادی تاکنون ثبت نشده است.</td></tr>';
        return;
    }

    let html = '';
    activities.forEach(act => {
        // Platform badges
        let platformHtml = '';
        if (act.messenger_type === 'telegram') {
            platformHtml = '<span class="badge bg-info-subtle text-info border border-info rounded-pill px-3 py-1"><i class="bi bi-telegram me-1"></i>تلگرام</span>';
        } else if (act.messenger_type === 'bale') {
            platformHtml = '<span class="badge bg-success-subtle text-success border border-success rounded-pill px-3 py-1"><i class="bi bi-chat-dots-fill me-1"></i>بله</span>';
        } else if (act.messenger_type === 'rubika') {
            platformHtml = '<span class="badge bg-warning-subtle text-warning border border-warning rounded-pill px-3 py-1"><i class="bi bi-play-circle-fill me-1"></i>روبیکا</span>';
        }

        // Event type badges with harmony HSL color codes
        let eventBadgeClass = 'bg-secondary';
        if (act.event_type.includes('start') || act.event_type.includes('complete')) {
            eventBadgeClass = 'bg-success';
        } else if (act.event_type.includes('track')) {
            eventBadgeClass = 'bg-warning text-dark';
        } else if (act.event_type.includes('check') || act.event_type.includes('search')) {
            eventBadgeClass = 'bg-primary';
        }

        // Formatted Phone / User details
        let userDetailsHtml = '';
        if (act.phone_number) {
            userDetailsHtml = `<div><strong class="text-dark d-block">${act.first_name}</strong><span class="text-muted small" dir="ltr">${act.phone_number}</span></div>`;
        } else {
            userDetailsHtml = `<div><strong class="text-dark d-block">${act.first_name}</strong><span class="text-muted small">بدون شماره</span></div>`;
        }

        // Parse details payload for modal viewer button
        const detailsEscaped = act.details ? encodeURIComponent(act.details) : '';
        let viewDetailsBtn = '-';
        if (act.details && act.details !== 'null') {
            viewDetailsBtn = `<button class="btn btn-sm btn-outline-dark rounded-pill" onclick="showEventDetails('${detailsEscaped}')"><i class="bi bi-eye-fill"></i></button>`;
        }

        html += `
            <tr>
                <td class="ps-4 small text-muted" dir="ltr">${act.created_at}</td>
                <td>${userDetailsHtml}</td>
                <td>${platformHtml}</td>
                <td><span class="badge ${eventBadgeClass} px-2 py-1 rounded-pill small">${act.event_type}</span></td>
                <td class="small fw-bold text-dark text-start">${act.description || '-'}</td>
                <td class="pe-4 text-center">${viewDetailsBtn}</td>
            </tr>
        `;
    });
    tbody.innerHTML = html;
}

function showEventDetails(detailsEscaped) {
    try {
        const rawJson = decodeURIComponent(detailsEscaped);
        const parsed = JSON.parse(rawJson);
        document.getElementById('modalJsonContent').textContent = JSON.stringify(parsed, null, 4);
    } catch(e) {
        document.getElementById('modalJsonContent').textContent = decodeURIComponent(detailsEscaped);
    }
    new bootstrap.Modal(document.getElementById('payloadModal')).show();
}

function clearActivityLogs() {
    if (!confirm('⚠️ هشدار امنیتی:\n\nآیا از پاک‌سازی تمام سوابق و تاریخچه فعالیت کاربران ربات مطمئن هستید؟ این عملیات قابل بازگشت نخواهد بود.')) {
        return;
    }

    fetch(`${API_BASE}/bot_activities.php`, {
        method: 'DELETE',
        headers: { 'X-Api-Key': API_KEY }
    })
    .then(r => r.json())
    .then(res => {
        if(res.success) {
            alert('تمامی سوابق با موفقیت پاک‌سازی شدند. ✅');
            loadActivities();
        } else {
            alert(res.error || 'خطایی رخ داد.');
        }
    })
    .catch(err => {
        console.error('Error clearing bot activity logs:', err);
    });
}

document.addEventListener('DOMContentLoaded', () => {
    loadActivities();
    
    // Auto-refresh logs every 15 seconds to feel alive and real-time!
    setInterval(loadActivities, 15000);
});
</script>

<?php require_once 'includes/footer.php'; ?>
