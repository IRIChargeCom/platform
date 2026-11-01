<?php
// E:\proje\my_api\pachin_ui\telegram_users.php
// Version: 4.0 - Advanced CRM Bot Users Management

$page_title = "مدیریت و CRM کاربران ربات";
require_once 'includes/header.php';
require_once 'config.php';
?>

<div class="container-fluid py-4">
    <!-- Header Page Widget -->
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
        <div>
            <h2 class="text-primary fw-bold mb-1"><i class="bi bi-people-fill me-2"></i>مدیریت مخاطبین ربات (CRM)</h2>
            <p class="text-muted small mb-0">اطلاعات اعضای ربات‌های تلگرام، بله و روبیکا به همراه علایق و بخش‌بندی مشتریان</p>
        </div>
        <div class="d-flex gap-2">
            <a href="telegram_broadcast.php" class="btn btn-primary shadow-sm rounded-pill">
                <i class="bi bi-megaphone-fill me-2"></i>ارسال پیام هدفمند (کمپین)
            </a>
            <a href="bot_activities.php" class="btn btn-outline-primary shadow-sm rounded-pill">
                <i class="bi bi-activity me-2"></i>مانیتورینگ زنده فعالیت‌ها
            </a>
        </div>
    </div>

    <!-- Filters Section Card -->
    <div class="card shadow-sm border-0 mb-4 animate__animated animate__fadeIn">
        <div class="card-header bg-light py-3 border-0">
            <h5 class="mb-0 fw-bold text-secondary"><i class="bi bi-funnel-fill me-2"></i>فیلترهای پیشرفته مخاطبین</h5>
        </div>
        <div class="card-body">
            <form id="crmFilterForm" class="row g-3">
                <div class="col-md-3">
                    <label class="form-label fw-bold small">جستجو در مشخصات</label>
                    <div class="position-relative">
                        <i class="bi bi-search position-absolute top-50 start-0 translate-middle-y ms-3 text-muted"></i>
                        <input type="text" id="searchUser" class="form-control ps-5" placeholder="نام، شماره همراه، یوزرنیم...">
                    </div>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small">پیام‌رسان مبدا</label>
                    <select id="filterPlatform" class="form-select">
                        <option value="">همه پلتفرم‌ها</option>
                        <option value="telegram">تلگرام 🔵</option>
                        <option value="bale">بله 🟢</option>
                        <option value="rubika">روبیکا 🟡</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small">نوع مشتری</label>
                    <select id="filterUserType" class="form-select">
                        <option value="">همه موارد</option>
                        <option value="retail">تک‌فروشی (Retail)</option>
                        <option value="wholesale">همکار عمده (Wholesale)</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small">جنسیت</label>
                    <select id="filterGender" class="form-select">
                        <option value="">همه موارد</option>
                        <option value="female">خانم 👩</option>
                        <option value="male">آقا 👨</option>
                        <option value="unknown">نامشخص ❓</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold small">محل سکونت</label>
                    <select id="filterRegion" class="form-select">
                        <option value="">همه استان‌ها</option>
                        <option value="تهران">تهران 🏙️</option>
                        <option value="سایر شهرستان‌ها">سایر شهرستان‌ها 🌍</option>
                    </select>
                </div>

                <div class="col-12 mt-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div class="form-check form-switch mb-0">
                        <input class="form-check-input" type="checkbox" id="filterRequests">
                        <label class="form-check-label fw-bold text-warning" for="filterRequests">
                            ⚠️ فقط نمایش درخواست‌های جدید حساب همکار
                        </label>
                    </div>
                    <div>
                        <button type="button" onclick="clearFilters()" class="btn btn-light rounded-pill btn-sm me-2">
                            <i class="bi bi-x-circle me-1"></i>حذف فیلترها
                        </button>
                        <button type="button" onclick="renderTable()" class="btn btn-secondary rounded-pill btn-sm">
                            <i class="bi bi-filter me-1"></i>اعمال فیلتر
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- CRM User Database Table -->
    <div class="card shadow-sm border-0 animate__animated animate__fadeInUp">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light py-3 border-0">
                        <tr>
                            <th class="ps-4">نام مخاطب</th>
                            <th>پلتفرم</th>
                            <th>اطلاعات تماس</th>
                            <th>جنسیت</th>
                            <th>محل سکونت</th>
                            <th>علاقه‌مندی‌ها (CRM Tags)</th>
                            <th>سطح خرید</th>
                            <th class="pe-4 text-center">عملیات</th>
                        </tr>
                    </thead>
                    <tbody id="usersTableBody">
                        <tr><td colspan="8" class="text-center p-5"><div class="spinner-border text-primary" role="status"></div><div class="mt-2 small text-muted">در حال بارگذاری اطلاعات مخاطبین...</div></td></tr>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="card-footer bg-light py-3 border-0 d-flex justify-content-between align-items-center flex-wrap gap-2">
            <span class="small text-muted" id="totalRecordsLabel">تعداد کل رکوردها: ۰ مورد</span>
            <span class="small text-muted" id="filteredRecordsLabel">یافت شده در فیلتر: ۰ مورد</span>
        </div>
    </div>
</div>

<!-- Preferences Details Modal -->
<div class="modal fade" id="prefModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-primary text-white border-0 py-3">
                <h5 class="modal-title fw-bold"><i class="bi bi-tags-fill me-2"></i>جزئیات علاقه‌مندی‌ها و ترجیحات مخاطب</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4" id="modalPrefBody">
                <!-- Dynamic Content Inside -->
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
let allUsers = [];

// Dictionary for Farsi tags mapping
const tagDictionary = {
    'clothing': 'پوشاک 👕',
    'home': 'لوازم خانگی 🏠',
    'slippers': 'دمپایی 🩴',
    'kids_shoes': 'کفش بچه‌گانه 👟',
    'bags': 'کیف 👜',
    'infant': '👶 نوپا (سایز ۱۶-۲۴)',
    'kids': '👦 بچه‌گانه (سایز ۲۵-۳۰)',
    'teen': '👧 نوجوان (سایز ۳۰-۳۵)',
    'mid': '👩 میانه (سایز ۳۵-۴۰)',
    'men': '👨 مردانه (سایز ۴۰-۴۷)'
};

function loadUsers() {
    fetch(`${API_BASE}/telegram_users.php`, {
        headers: { 'X-Api-Key': API_KEY }
    })
    .then(r => r.json())
    .then(res => {
        if(res.success) {
            allUsers = res.data;
            document.getElementById('totalRecordsLabel').textContent = `تعداد کل رکوردها: ${allUsers.length} مورد`;
            renderTable();
        } else alert(res.error);
    })
    .catch(err => {
        console.error('Error loading CRM users:', err);
    });
}

function renderTable() {
    const tbody = document.getElementById('usersTableBody');
    const showOnlyRequests = document.getElementById('filterRequests').checked;
    const searchTerm = document.getElementById('searchUser').value.toLowerCase();
    const platform = document.getElementById('filterPlatform').value;
    const userType = document.getElementById('filterUserType').value;
    const gender = document.getElementById('filterGender').value;
    const region = document.getElementById('filterRegion').value;

    // Multi-criteria Filtering
    let filtered = allUsers.filter(u => {
        if (showOnlyRequests && u.request_wholesale != 1) return false;
        
        if (platform && u.messenger_type !== platform) return false;
        
        if (userType && u.user_type !== userType) return false;
        
        if (gender && u.gender !== gender) return false;
        
        if (region && u.region !== region) return false;

        if (searchTerm && 
            !(u.first_name?.toLowerCase().includes(searchTerm) || 
              u.username?.toLowerCase().includes(searchTerm) ||
              u.phone_number?.includes(searchTerm))) return false;
              
        return true;
    });

    // Sort requests to top
    filtered.sort((a, b) => (b.request_wholesale || 0) - (a.request_wholesale || 0));

    document.getElementById('filteredRecordsLabel').textContent = `یافت شده در فیلتر: ${filtered.length} مورد`;

    if (filtered.length === 0) {
        tbody.innerHTML = '<tr><td colspan="8" class="text-center p-5 text-muted"><i class="bi bi-inbox fs-2 d-block mb-2"></i>کاربری با مشخصات انتخابی در پایگاه داده یافت نشد.</td></tr>';
        return;
    }

    let html = '';
    filtered.forEach(u => {
        const isWholesale = (u.user_type === 'wholesale');
        const hasRequest = (u.request_wholesale == 1);
        const isBlocked = (u.is_blocked == 1);
        
        let nameHtml = `<span class="fw-bold ${isBlocked ? 'text-decoration-line-through text-danger' : ''}">${u.first_name || 'ناشناس'}</span>`;
        if (hasRequest) {
            nameHtml += ` <span class="badge bg-warning text-dark ms-2 animate__animated animate__flash animate__infinite animate__slower">درخواست حساب همکار</span>`;
        }
        if (isBlocked) {
            nameHtml += ` <span class="badge bg-danger ms-1">مسدود شده</span>`;
        }

        // Platform badges
        let platformHtml = '';
        if (u.messenger_type === 'telegram') {
            platformHtml = '<span class="badge bg-info-subtle text-info border border-info rounded-pill px-3 py-1"><i class="bi bi-telegram me-1"></i>تلگرام</span>';
        } else if (u.messenger_type === 'bale') {
            platformHtml = '<span class="badge bg-success-subtle text-success border border-success rounded-pill px-3 py-1"><i class="bi bi-chat-dots-fill me-1"></i>بله</span>';
        } else if (u.messenger_type === 'rubika') {
            platformHtml = '<span class="badge bg-warning-subtle text-warning border border-warning rounded-pill px-3 py-1"><i class="bi bi-play-circle-fill me-1"></i>روبیکا</span>';
        }

        // Gender icon/badge
        let genderHtml = '';
        if (u.gender === 'female') {
            genderHtml = '<span class="text-danger small fw-bold"><i class="bi bi-gender-female me-1"></i>خانم</span>';
        } else if (u.gender === 'male') {
            genderHtml = '<span class="text-primary small fw-bold"><i class="bi bi-gender-male me-1"></i>آقا</span>';
        } else {
            genderHtml = '<span class="text-muted small"><i class="bi bi-question-circle me-1"></i>نامشخص</span>';
        }

        // Region farsi badge
        let regionHtml = u.region ? `<span class="small text-dark fw-bold"><i class="bi bi-geo-alt-fill me-1 text-danger"></i>${u.region}</span>` : '<span class="text-muted small">-</span>';

        // Preferred categories & sizes counts
        let prefTagsHtml = '';
        let totalTagsCount = 0;
        let catsArr = u.preferred_categories ? u.preferred_categories.split(',') : [];
        let sizesArr = u.preferred_sizes ? u.preferred_sizes.split(',') : [];
        
        totalTagsCount = catsArr.length + sizesArr.length;

        if (totalTagsCount > 0) {
            let sampleTags = [];
            catsArr.slice(0, 1).forEach(c => {
                if(tagDictionary[c]) sampleTags.push(tagDictionary[c]);
            });
            sizesArr.slice(0, 1).forEach(s => {
                if(tagDictionary[s]) sampleTags.push(tagDictionary[s]);
            });

            prefTagsHtml = sampleTags.map(tag => `<span class="badge bg-light text-dark border me-1 small">${tag}</span>`).join('');
            if (totalTagsCount > 2) {
                prefTagsHtml += ` <span class="badge bg-primary-subtle text-primary border border-primary small cursor-pointer" onclick="showUserPreferences(${u.id})">+${totalTagsCount - 2} علاقه دگر</span>`;
            } else if (totalTagsCount > 0) {
                prefTagsHtml += ` <i class="bi bi-eye-fill text-muted ms-1 cursor-pointer" onclick="showUserPreferences(${u.id})" title="مشاهده همه علاقه‌مندی‌ها"></i>`;
            }
        } else {
            prefTagsHtml = '<span class="text-muted small">ثبت نشده</span>';
        }

        html += `
            <tr class="${hasRequest ? 'table-warning' : ''} ${isBlocked ? 'table-secondary opacity-75' : ''}">
                <td class="ps-4">${nameHtml}</td>
                <td>${platformHtml}</td>
                <td class="text-start" dir="ltr">${u.phone_number || '-'}</td>
                <td>${genderHtml}</td>
                <td>${regionHtml}</td>
                <td>${prefTagsHtml}</td>
                <td>
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" id="sw_${u.id}" 
                               ${isWholesale ? 'checked' : ''} 
                               ${isBlocked ? 'disabled' : ''}
                               onchange="toggleUserType(${u.id}, this.checked)">
                        <label class="form-check-label small fw-bold" for="sw_${u.id}">
                            ${isWholesale ? 'همکار عمده' : 'تک‌فروشی'}
                        </label>
                    </div>
                </td>
                <td class="pe-4 text-center">
                    <button class="btn btn-sm ${isBlocked ? 'btn-success' : 'btn-outline-warning'} rounded-pill me-1" 
                            title="${isBlocked ? 'رفع مسدودی' : 'مسدود کردن'}"
                            onclick="toggleBlock(${u.id}, ${isBlocked})">
                        <i class="bi ${isBlocked ? 'bi-check-circle' : 'bi-slash-circle'}"></i>
                    </button>
                    <button class="btn btn-sm btn-outline-danger rounded-pill" title="حذف کامل" onclick="deleteUser(${u.id})">
                        <i class="bi bi-trash"></i>
                    </button>
                </td>
            </tr>
        `;
    });
    tbody.innerHTML = html;
}

function clearFilters() {
    document.getElementById('crmFilterForm').reset();
    renderTable();
}

function showUserPreferences(userId) {
    const user = allUsers.find(u => u.id == userId);
    if (!user) return;

    let cats = user.preferred_categories ? user.preferred_categories.split(',') : [];
    let sizes = user.preferred_sizes ? user.preferred_sizes.split(',') : [];

    let html = '';
    
    html += `<div class="mb-3">
        <h6 class="fw-bold text-dark mb-2"><i class="bi bi-person-fill text-muted me-1"></i>نام مخاطب:</h6>
        <p class="mb-0 text-secondary bg-light p-2 rounded">${user.first_name || 'ناشناس'}</p>
    </div>`;

    html += `<div class="mb-3">
        <h6 class="fw-bold text-dark mb-2"><i class="bi bi-card-checklist text-muted me-1"></i>دسته‌بندی‌های ترجیحی:</h6>
        <div class="d-flex flex-wrap gap-1">`;
        if (cats.length > 0) {
            cats.forEach(c => {
                const label = tagDictionary[c] || c;
                html += `<span class="badge bg-success text-white px-3 py-2 rounded-pill small">${label}</span>`;
            });
        } else {
            html += `<span class="text-muted small">دسته‌بندی ثبت نشده است.</span>`;
        }
    html += `</div></div>`;

    html += `<div class="mb-3">
        <h6 class="fw-bold text-dark mb-2"><i class="bi bi-rulers text-muted me-1"></i>رده‌های سایز علاقه‌مندی:</h6>
        <div class="d-flex flex-wrap gap-1">`;
        if (sizes.length > 0) {
            sizes.forEach(s => {
                const label = tagDictionary[s] || s;
                html += `<span class="badge bg-info text-dark px-3 py-2 rounded-pill small">${label}</span>`;
            });
        } else {
            html += `<span class="text-muted small">سایز انتخابی ثبت نشده است.</span>`;
        }
    html += `</div></div>`;

    document.getElementById('modalPrefBody').innerHTML = html;
    new bootstrap.Modal(document.getElementById('prefModal')).show();
}

function toggleUserType(id, isChecked) {
    const newType = isChecked ? 'wholesale' : 'retail';
    const label = document.querySelector(`label[for="sw_${id}"]`);
    label.textContent = isChecked ? 'همکار عمده' : 'تک‌فروشی';

    fetch(`${API_BASE}/telegram_users.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Api-Key': API_KEY },
        body: JSON.stringify({ action: 'update_type', id: id, user_type: newType, clear_request: isChecked })
    }).then(r => r.json()).then(res => {
        if(res.success) {
            const user = allUsers.find(u => u.id == id);
            if(user) {
                user.user_type = newType;
                if(isChecked) user.request_wholesale = 0;
            }
            renderTable();
        } else {
            alert('Error: ' + res.error);
            document.getElementById(`sw_${id}`).checked = !isChecked;
        }
    });
}

function toggleBlock(id, isBlocked) {
    if(!confirm(isBlocked ? 'آیا این کاربر از مسدودی خارج شود؟' : 'آیا مطمئنید می‌خواهید این کاربر را مسدود کنید؟')) return;

    fetch(`${API_BASE}/telegram_users.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Api-Key': API_KEY },
        body: JSON.stringify({ action: 'toggle_block', id: id, is_blocked: !isBlocked })
    }).then(r => r.json()).then(res => {
        if(res.success) {
            const user = allUsers.find(u => u.id == id);
            if(user) user.is_blocked = !isBlocked ? 1 : 0;
            renderTable();
        } else alert(res.error);
    });
}

function deleteUser(id) {
    if(!confirm('هشدار: با حذف کاربر، تمام تاریخچه و وضعیت او پاک می‌شود. آیا مطمئنید؟')) return;

    fetch(`${API_BASE}/telegram_users.php?id=${id}`, {
        method: 'DELETE',
        headers: { 'X-Api-Key': API_KEY }
    }).then(r => r.json()).then(res => {
        if(res.success) {
            allUsers = allUsers.filter(u => u.id != id);
            renderTable();
        } else alert(res.error);
    });
}

document.addEventListener('DOMContentLoaded', loadUsers);
</script>

<?php require_once 'includes/footer.php'; ?>
