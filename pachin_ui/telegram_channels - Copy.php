<?php
$page_title = "مدیریت کانال‌های تلگرام";
require_once 'includes/header.php';
require_once 'config.php';
require_once 'api_client.php';
?>

<div class="container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 text-gray-800"><i class="bi bi-telegram text-primary"></i> مدیریت کانال‌های تلگرام</h1>
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addChannelModal">
            <i class="bi bi-plus-lg"></i> افزودن کانال جدید
        </button>
    </div>

    <!-- لیست کانال‌ها -->
    <div class="row" id="channelsList">
        <div class="col-12 text-center p-5">
            <div class="spinner-border text-primary" role="status"></div>
            <p>در حال بارگذاری...</p>
        </div>
    </div>

    <!-- عملیات گروهی -->
    <div class="card border-0 shadow-sm mt-4">
        <div class="card-header bg-light border-0 fw-bold">عملیات گروهی</div>
        <div class="card-body">
            <div class="alert alert-warning small">
                <i class="bi bi-exclamation-triangle"></i> توجه: عملیات ارسال همگانی ممکن است زمان‌بر باشد و فشار زیادی به سرور وارد کند.
            </div>
            <button class="btn btn-outline-dark" onclick="broadcastUnsent()">
                <i class="bi bi-send"></i> ارسال محصولاتی که هنوز در تلگرام نیستند
            </button>
        </div>
    </div>
</div>

<!-- Modal: Add Channel -->
<div class="modal fade" id="addChannelModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">افزودن کانال تلگرام</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <form id="addChannelForm">
                    <input type="hidden" name="action" value="create_channel">
                    <div class="mb-3">
                        <label class="form-label">نام داخلی کانال</label>
                        <input type="text" class="form-control" name="name" placeholder="مثلاً: کانال عمده فروشی" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">شناسه چت (Chat ID)</label>
                        <input type="text" class="form-control text-start" name="chat_id" placeholder="@MyChannel OR -100123456" dir="ltr" required>
                        <small class="text-muted">نام کاربری کانال (با @) یا شناسه عددی</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">توضیحات</label>
                        <textarea class="form-control" name="description"></textarea>
                    </div>
                    <button type="submit" class="btn btn-primary w-100">ذخیره</button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Manage Rules -->
<div class="modal fade" id="rulesModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header bg-light">
                <h5 class="modal-title">قوانین ارسال به کانال <span id="rulesModalChannelName" class="fw-bold text-primary"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-info small">
                    <i class="bi bi-info-circle"></i> محصولاتی که شرایط زیر را داشته باشند، به این کانال ارسال می‌شوند.
                </div>
                
                <!-- لیست قوانین موجود -->
                <ul class="list-group mb-4" id="rulesList">
                    <!-- Rules injected by JS -->
                </ul>

                <hr>
                <h6>افزودن قانون جدید</h6>
                <form id="addRuleForm" class="row g-2 align-items-end">
                    <input type="hidden" name="action" value="add_rule">
                    <input type="hidden" name="channel_id" id="ruleChannelId">
                    
                    <div class="col-md-4">
                        <label class="form-label small">شرط</label>
                        <select class="form-select form-select-sm" name="rule_type" id="ruleTypeSelect">
                            <option value="CATEGORY">دسته‌بندی (Category)</option>
                            <option value="SALES_TYPE">نوع فروش (عمده/تک)</option>
                            <option value="TAG">تگ (Tag)</option>
                            <option value="BRAND">برند (Brand)</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small">مقدار</label>
                        <!-- Dynamic Input based on type -->
                        <div id="ruleValueContainer">
                            <input type="text" class="form-control form-select-sm" name="rule_value" placeholder="شناسه یا نام..." required>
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

// Load Categories for Rule Selector
let categories = [];
fetch(`${API_BASE}/categories.php`, {headers: {'X-Api-Key': API_KEY}}).then(r=>r.json()).then(d=>categories=d);

// --- Functions ---
function loadChannels() {
    fetch(`${API_BASE}/telegram_channels.php`, {
        headers: { 'X-Api-Key': API_KEY }
    })
    .then(response => response.json())
    .then(result => {
        const container = document.getElementById('channelsList');
        if (!result.success || result.data.length === 0) {
            container.innerHTML = '<div class="col-12 text-center text-muted p-5"><i class="bi bi-telegram fs-1"></i><p>هنوز کانالی تعریف نشده است.</p></div>';
            return;
        }

        let html = '';
        result.data.forEach(ch => {
            html += `
            <div class="col-md-6 col-lg-4 mb-4">
                <div class="card h-100 shadow-sm border-0">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <h5 class="card-title fw-bold text-dark">${ch.name}</h5>
                            <span class="badge bg-${ch.is_active == 1 ? 'success' : 'secondary'}">${ch.is_active == 1 ? 'فعال' : 'غیرفعال'}</span>
                        </div>
                        <p class="text-muted small mb-3"><i class="bi bi-hash"></i> ${ch.chat_id}</p>
                        <p class="card-text small text-secondary">${ch.description || 'بدون توضیحات'}</p>
                        
                        <div class="d-flex justify-content-between align-items-center mt-3 pt-3 border-top">
                            <button class="btn btn-outline-primary btn-sm" onclick='openRulesModal(${JSON.stringify(ch)})'>
                                <i class="bi bi-funnel"></i> مدیریت قوانین (${ch.rules ? ch.rules.length : 0})
                            </button>
                            <button class="btn btn-outline-danger btn-sm" onclick="deleteChannel(${ch.id})">
                                <i class="bi bi-trash"></i>
                            </button>
                        </div>
                    </div>
                </div>
            </div>`;
        });
        container.innerHTML = html;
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
            // Beautify logic can be added here (e.g. resolve Cat ID to Name)
            
            list.innerHTML += `
            <li class="list-group-item d-flex justify-content-between align-items-center">
                <span>
                    <span class="badge bg-info text-dark me-2">${label}</span>
                    <span class="fw-bold">${val}</span>
                </span>
                <button class="btn btn-sm btn-light text-danger" onclick="deleteRule(${rule.id}, ${channel.id})"><i class="bi bi-trash"></i></button>
            </li>`;
        });
    } else {
        list.innerHTML = '<li class="list-group-item text-muted text-center">هیچ قانونی تعریف نشده است (ارسال همه محصولات).</li>';
    }
    
    new bootstrap.Modal(document.getElementById('rulesModal')).show();
}

// Handle Add Channel
document.getElementById('addChannelForm').onsubmit = function(e) {
    e.preventDefault();
    const formData = Object.fromEntries(new FormData(e.target));
    
    fetch(`${API_BASE}/telegram_channels.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Api-Key': API_KEY },
        body: JSON.stringify(formData)
    }).then(r => r.json()).then(res => {
        if(res.success) {
            bootstrap.Modal.getInstance(document.getElementById('addChannelModal')).hide();
            e.target.reset();
            loadChannels();
        } else {
            alert('Error: ' + res.error);
        }
    });
};

// Handle Add Rule
document.getElementById('addRuleForm').onsubmit = function(e) {
    e.preventDefault();
    const formData = Object.fromEntries(new FormData(e.target));
    
    fetch(`${API_BASE}/telegram_channels.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Api-Key': API_KEY },
        body: JSON.stringify(formData)
    }).then(r => r.json()).then(res => {
        if(res.success) {
            // Close modal and reload (not ideal UX but simple)
            bootstrap.Modal.getInstance(document.getElementById('rulesModal')).hide();
            e.target.reset();
            loadChannels(); // Reloads all to get fresh rules
        } else {
            alert('Error: ' + res.error);
        }
    });
};

function deleteChannel(id) {
    if(!confirm('آیا از حذف این کانال اطمینان دارید؟')) return;
    fetch(`${API_BASE}/telegram_channels.php?id=${id}&type=channel`, { method: 'DELETE', headers: {'X-Api-Key': API_KEY} })
    .then(r => r.json())
    .then(res => { if(res.success) loadChannels(); else alert(res.error); });
}

function deleteRule(id) {
    if(!confirm('حذف قانون؟')) return;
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
    if(!confirm('آیا مطمئن هستید؟ این عملیات تمام محصولاتی که در جدول تلگرام نیستند را ارسال می‌کند.')) return;
    
    // We need an endpoint for this. For now, let's just alert.
    alert('این قابلیت در آپدیت بعدی فعال می‌شود.');
}

// Initial Load
document.addEventListener('DOMContentLoaded', loadChannels);

// Dynamic Input Change for Rules
document.getElementById('ruleTypeSelect').addEventListener('change', function(e) {
    const container = document.getElementById('ruleValueContainer');
    if(e.target.value === 'CATEGORY') {
        let options = '<option value="">انتخاب کنید...</option>';
        categories.forEach(c => options += `<option value="${c.id}">${c.name}</option>`);
        container.innerHTML = `<select class="form-select" name="rule_value" required>${options}</select>`;
    } else if (e.target.value === 'SALES_TYPE') {
        container.innerHTML = `
            <select class="form-select" name="rule_value" required>
                <option value="RETAIL">خرده فروشی (تک)</option>
                <option value="WHOLESALE">عمده فروشی</option>
            </select>`;
    } else {
        container.innerHTML = '<input type="text" class="form-control" name="rule_value" placeholder="مقدار..." required>';
    }
});
</script>

<?php require_once 'includes/footer.php'; ?>
