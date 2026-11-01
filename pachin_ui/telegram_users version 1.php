<?php
$page_title = "مدیریت کاربران تلگرام";
require_once 'includes/header.php';
require_once 'config.php';
?>

<div class="container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <div class="form-check form-switch">
                <input class="form-check-input" type="checkbox" id="filterRequests">
                <label class="form-check-label fw-bold" for="filterRequests">فقط نمایش درخواست‌های همکاری</label>
            </div>
        </div>
        <div>
            <input type="text" id="searchUser" class="form-control form-control-sm" placeholder="جستجو (نام، یوزرنیم)...">
        </div>
    </div>

    <div class="card shadow-sm border-0">
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead class="table-light">
                        <tr>
                            <th>نام</th>
                            <th>نام کاربری</th>
                            <th>اطلاعات تماس</th>
                            <th>وضعیت فعلی</th>
                            <th>نوع مشتری</th>
                            <th>تاریخ عضویت</th>
                            <th>عملیات</th>
                        </tr>
                    </thead>
                    <tbody id="usersTableBody">
                        <tr><td colspan="7" class="text-center p-4">در حال بارگذاری...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
const API_BASE = '<?php echo API_BASE_URL; ?>';
const API_KEY = '<?php echo UI_API_KEY; ?>';
let allUsers = [];

function loadUsers() {
    fetch(`${API_BASE}/telegram_users.php`, {
        headers: { 'X-Api-Key': API_KEY }
    })
    .then(r => r.json())
    .then(res => {
        if(res.success) {
            allUsers = res.data;
            renderTable();
        } else alert(res.error);
    });
}

function renderTable() {
    const tbody = document.getElementById('usersTableBody');
    const showOnlyRequests = document.getElementById('filterRequests').checked;
    const searchTerm = document.getElementById('searchUser').value.toLowerCase();

    // Filter & Sort
    let filtered = allUsers.filter(u => {
        if (showOnlyRequests && u.request_wholesale != 1) return false;
        if (searchTerm && 
            !(u.first_name?.toLowerCase().includes(searchTerm) || 
              u.username?.toLowerCase().includes(searchTerm) ||
              u.phone_number?.includes(searchTerm))) return false;
        return true;
    });

    // Sort requests to top
    filtered.sort((a, b) => (b.request_wholesale || 0) - (a.request_wholesale || 0));

    if (filtered.length === 0) {
        tbody.innerHTML = '<tr><td colspan="7" class="text-center p-4 text-muted">کاربری یافت نشد.</td></tr>';
        return;
    }

    let html = '';
    filtered.forEach(u => {
        const isWholesale = (u.user_type === 'wholesale');
        const hasRequest = (u.request_wholesale == 1);
        const isBlocked = (u.is_blocked == 1);
        
        let nameHtml = `<span class="fw-bold ${isBlocked ? 'text-decoration-line-through text-danger' : ''}">${u.first_name || 'ناشناس'}</span>`;
        if (hasRequest) {
            nameHtml += ` <span class="badge bg-warning text-dark ms-2 animate__animated animate__pulse animate__infinite">درخواست همکاری</span>`;
        }
        if (isBlocked) {
            nameHtml += ` <span class="badge bg-danger ms-1">مسدود</span>`;
        }

        html += `
            <tr class="${hasRequest ? 'table-warning' : ''} ${isBlocked ? 'table-secondary' : ''}">
                <td>${nameHtml}</td>
                <td>${u.username ? '@'+u.username : '-'}</td>
                <td class="text-start" dir="ltr">${u.phone_number || '-'}</td>
                <td><span class="badge bg-light text-dark border">${u.current_state}</span></td>
                <td>
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" id="sw_${u.id}" 
                               ${isWholesale ? 'checked' : ''} 
                               ${isBlocked ? 'disabled' : ''}
                               onchange="toggleUserType(${u.id}, this.checked)">
                        <label class="form-check-label small" for="sw_${u.id}">
                            ${isWholesale ? 'عمده' : 'تک‌فروشی'}
                        </label>
                    </div>
                </td>
                <td class="small text-muted" dir="ltr">${u.created_at}</td>
                <td>
                    <button class="btn btn-sm ${isBlocked ? 'btn-success' : 'btn-outline-warning'} me-1" 
                            title="${isBlocked ? 'رفع مسدودی' : 'مسدود کردن'}"
                            onclick="toggleBlock(${u.id}, ${isBlocked})">
                        <i class="bi ${isBlocked ? 'bi-check-circle' : 'bi-slash-circle'}"></i>
                    </button>
                    <button class="btn btn-sm btn-outline-danger" title="حذف کامل" onclick="deleteUser(${u.id})">
                        <i class="bi bi-trash"></i>
                    </button>
                </td>
            </tr>
        `;
    });
    tbody.innerHTML = html;
}

// Event Listeners for Filters
document.getElementById('filterRequests').addEventListener('change', renderTable);
document.getElementById('searchUser').addEventListener('keyup', renderTable);

function toggleUserType(id, isChecked) {
    const newType = isChecked ? 'wholesale' : 'retail';
    const label = document.querySelector(`label[for="sw_${id}"]`);
    label.textContent = isChecked ? 'عمده' : 'تک‌فروشی';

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
