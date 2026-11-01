<?php include 'includes/header.php'; ?>

<style>
    .tab-card {
        border: none;
        border-radius: 20px;
        overflow: hidden;
    }
    .nav-tabs .nav-link {
        border: none;
        color: #6c757d;
        padding: 12px 24px;
        font-weight: 600;
        border-radius: 0;
        transition: all 0.3s;
    }
    .nav-tabs .nav-link.active {
        color: #764ba2;
        border-bottom: 3px solid #764ba2;
        background: transparent;
    }
    .family-card {
        background: #fff;
        border-radius: 16px;
        padding: 20px;
        margin-bottom: 12px;
        box-shadow: 0 2px 10px rgba(0,0,0,0.04);
        transition: all 0.2s;
    }
    .family-card:hover {
        transform: translateX(-3px);
        box-shadow: 0 5px 15px rgba(0,0,0,0.08);
    }
    .member-chip {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        background: rgba(102,126,234,0.1);
        color: #667eea;
        padding: 4px 12px;
        border-radius: 20px;
        font-size: 0.8rem;
        margin: 3px;
    }
    .member-chip .remove-btn {
        cursor: pointer;
        color: #dc3545;
        font-weight: bold;
    }
    
    /* Profile Cards */
    .profile-card {
        background: #fff;
        border-radius: 16px;
        padding: 20px;
        margin-bottom: 12px;
        box-shadow: 0 2px 10px rgba(0,0,0,0.04);
        border-right: 4px solid #667eea;
        transition: all 0.2s;
    }
    .profile-card:hover {
        transform: translateX(-3px);
        box-shadow: 0 5px 15px rgba(0,0,0,0.08);
    }
    .profile-card.inactive {
        opacity: 0.6;
        border-right-color: #6c757d;
    }
    .formula-preview {
        background: linear-gradient(135deg, #f8f9fa, #e9ecef);
        border-radius: 12px;
        padding: 12px 16px;
        font-family: monospace;
        font-size: 0.85rem;
        color: #495057;
    }
    .calc-result {
        background: linear-gradient(135deg, #11998e, #38ef7d);
        color: #fff;
        border-radius: 12px;
        padding: 15px;
        text-align: center;
        font-size: 1.3rem;
        font-weight: bold;
    }
</style>

<!-- Page Header -->
<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h4 class="mb-1"><i class="bi bi-diagram-3-fill text-primary"></i> مدیریت خانواده‌ها و قیمت‌گذاری</h4>
        <small class="text-muted">تعریف خانواده محصولات و پروفایل‌های قیمت‌گذاری عمده</small>
    </div>
</div>

<!-- Tabs -->
<div class="card tab-card">
    <div class="card-header p-0">
        <ul class="nav nav-tabs" id="mainTabs">
            <li class="nav-item">
                <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#familiesTab">
                    <i class="bi bi-people-fill me-1"></i> خانواده‌ها
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link" data-bs-toggle="tab" data-bs-target="#pricingTab">
                    <i class="bi bi-tag-fill me-1"></i> پروفایل قیمت‌گذاری
                </button>
            </li>
        </ul>
    </div>
    <div class="card-body p-4">
        <div class="tab-content">
            
            <!-- Families Tab -->
            <div class="tab-pane active" id="familiesTab">
                <div class="d-flex justify-content-between mb-3">
                    <input type="text" id="familySearch" class="form-control" style="max-width:300px" placeholder="جستجوی خانواده..." onkeyup="loadFamilies()">
                    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#familyModal" onclick="resetFamilyForm()">
                        <i class="bi bi-plus-lg me-1"></i> خانواده جدید
                    </button>
                </div>
                <div id="familyList">
                    <div class="text-center py-5 text-muted">در حال بارگذاری...</div>
                </div>
            </div>

            <!-- Pricing Tab -->
            <div class="tab-pane" id="pricingTab">
                <div class="d-flex justify-content-between mb-3">
                    <h6 class="mt-2">پروفایل‌های تعریف شده</h6>
                    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#profileModal" onclick="resetProfileForm()">
                        <i class="bi bi-plus-lg me-1"></i> پروفایل جدید
                    </button>
                </div>
                <div id="profileList">
                    <div class="text-center py-5 text-muted">در حال بارگذاری...</div>
                </div>
                
                <!-- Price Calculator -->
                <div class="card mt-4 border-0" style="background:linear-gradient(135deg,#f8f9fa,#e9ecef);border-radius:20px;">
                    <div class="card-body p-4">
                        <h6><i class="bi bi-calculator me-2"></i>ماشین‌حساب قیمت</h6>
                        <div class="row g-3 mt-2">
                            <div class="col-md-4">
                                <label class="form-label small">پروفایل</label>
                                <select id="calcProfile" class="form-select"></select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small">قیمت ارزی</label>
                                <input type="number" id="calcPrice" class="form-control" value="10" step="0.01">
                            </div>
                            <div class="col-md-4 d-flex align-items-end">
                                <button class="btn btn-success w-100" onclick="calculatePrice()">
                                    <i class="bi bi-play-fill me-1"></i> محاسبه
                                </button>
                            </div>
                        </div>
                        <div id="calcResult" class="mt-3" style="display:none"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Family Modal -->
<div class="modal fade" id="familyModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content rounded-4 border-0">
            <div class="modal-header border-0">
                <h5 class="modal-title" id="familyModalTitle">خانواده جدید</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="familyId">
                <div class="mb-3">
                    <label class="form-label">نام خانواده *</label>
                    <input type="text" id="familyName" class="form-control" placeholder="مثلاً: صندل مردانه Nike">
                </div>
                <div class="mb-3">
                    <label class="form-label">برند</label>
                    <select id="familyBrand" class="form-select">
                        <option value="">بدون برند</option>
                    </select>
                </div>
            </div>
            <div class="modal-footer border-0">
                <button class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                <button class="btn btn-success" onclick="saveFamily()">
                    <i class="bi bi-check-lg me-1"></i> ذخیره
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Family Detail Modal (Members) -->
<div class="modal fade" id="familyDetailModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content rounded-4 border-0">
            <div class="modal-header border-0">
                <h5 class="modal-title" id="familyDetailTitle">اعضای خانواده</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="familyDetailContent">
            </div>
        </div>
    </div>
</div>

<!-- Profile Modal -->
<div class="modal fade" id="profileModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content rounded-4 border-0">
            <div class="modal-header border-0">
                <h5 class="modal-title" id="profileModalTitle">پروفایل قیمت‌گذاری</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="profileId">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">نام پروفایل *</label>
                        <input type="text" id="profileName" class="form-control" placeholder="مثلاً: حاشیه سود ۳۰٪ دلاری">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">ارز پایه</label>
                        <select id="profileCurrency" class="form-select">
                            <option value="USD">دلار (USD)</option>
                            <option value="AED">درهم (AED)</option>
                            <option value="IRR">ریال (IRR)</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">درصد سود (Markup %)</label>
                        <input type="number" id="profileMarkup" class="form-control" value="30" step="0.01">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">هزینه ثابت (تومان)</label>
                        <input type="number" id="profileFixedCost" class="form-control" value="0">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">درصد تخفیف</label>
                        <input type="number" id="profileDiscountPct" class="form-control" value="0" step="0.01">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">تخفیف ثابت (تومان)</label>
                        <input type="number" id="profileDiscountFixed" class="form-control" value="0">
                    </div>
                    <div class="col-md-12">
                        <div class="formula-preview">
                            <strong>فرمول:</strong> (قیمت_ارزی × نرخ_ارز + هزینه_ثابت) × (1 + سود%) - تخفیف_ثابت - (نتیجه × تخفیف%)
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer border-0">
                <button class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                <button class="btn btn-success" onclick="saveProfile()">
                    <i class="bi bi-check-lg me-1"></i> ذخیره
                </button>
            </div>
        </div>
    </div>
</div>

<script src="assets/js/bootstrap.bundle.min.js"></script>
<script>
const API_BASE = 'https://<?php echo $_SERVER['HTTP_HOST']; ?>/central_api/api';
const API_KEY = '<?php echo UI_API_KEY; ?>';

document.addEventListener('DOMContentLoaded', () => {
    loadFamilies();
    loadProfiles();
    loadBrands();
});

async function apiFetch(endpoint, options = {}) {
    const separator = endpoint.includes('?') ? '&' : '?';
    const url = `${API_BASE}/${endpoint}${separator}key=${encodeURIComponent(API_KEY)}`;
    const defaults = { headers: { 'Content-Type': 'application/json', 'X-API-KEY': API_KEY } };
    const response = await fetch(url, { ...defaults, ...options });
    return await response.json();
}

// ===== BRANDS =====
async function loadBrands() {
    try {
        const data = await apiFetch('brands.php');
        const brands = data.data || data.records || [];
        const sel = document.getElementById('familyBrand');
        brands.forEach(b => {
            const opt = document.createElement('option');
            opt.value = b.id;
            opt.textContent = b.name;
            sel.appendChild(opt);
        });
    } catch(e) { console.error(e); }
}

// ===== FAMILIES =====
async function loadFamilies() {
    const search = document.getElementById('familySearch').value;
    let params = 'product_families.php?action=list';
    if (search) params += `&search=${encodeURIComponent(search)}`;

    try {
        const data = await apiFetch(params);
        const container = document.getElementById('familyList');
        const families = data.data || [];

        if (families.length === 0) {
            container.innerHTML = '<div class="text-center py-4 text-muted"><i class="bi bi-folder2-open fs-1"></i><p class="mt-2">خانواده‌ای تعریف نشده.</p></div>';
            return;
        }

        let html = '';
        families.forEach(f => {
            html += `
                <div class="family-card d-flex justify-content-between align-items-center">
                    <div>
                        <div class="fw-bold"><i class="bi bi-diagram-3 me-2 text-primary"></i>${f.name}</div>
                        <small class="text-muted">${f.brand_name || 'بدون برند'} | ${f.member_count} عضو</small>
                    </div>
                    <div>
                        <button class="btn btn-sm btn-outline-primary me-1" onclick="viewFamily(${f.id})"><i class="bi bi-eye"></i></button>
                        <button class="btn btn-sm btn-outline-secondary me-1" onclick="editFamily(${f.id},'${f.name}',${f.brand_id || 'null'})"><i class="bi bi-pencil"></i></button>
                        <button class="btn btn-sm btn-outline-danger" onclick="deleteFamily(${f.id})"><i class="bi bi-trash"></i></button>
                    </div>
                </div>
            `;
        });
        container.innerHTML = html;
    } catch(e) {
        document.getElementById('familyList').innerHTML = `<div class="alert alert-danger">${e.message}</div>`;
    }
}

function resetFamilyForm() {
    document.getElementById('familyId').value = '';
    document.getElementById('familyName').value = '';
    document.getElementById('familyBrand').value = '';
    document.getElementById('familyModalTitle').textContent = 'خانواده جدید';
}

function editFamily(id, name, brandId) {
    document.getElementById('familyId').value = id;
    document.getElementById('familyName').value = name;
    document.getElementById('familyBrand').value = brandId || '';
    document.getElementById('familyModalTitle').textContent = 'ویرایش خانواده';
    new bootstrap.Modal(document.getElementById('familyModal')).show();
}

async function saveFamily() {
    const id = document.getElementById('familyId').value;
    const name = document.getElementById('familyName').value.trim();
    const brandId = document.getElementById('familyBrand').value || null;

    if (!name) { alert('نام خانواده الزامی است.'); return; }

    const action = id ? 'update' : 'create';
    const body = { action, name, brand_id: brandId ? parseInt(brandId) : null };
    if (id) body.id = parseInt(id);

    const data = await apiFetch('product_families.php', {
        method: 'POST',
        body: JSON.stringify(body)
    });

    if (data.success) {
        alert('✅ ' + data.message);
        bootstrap.Modal.getInstance(document.getElementById('familyModal')).hide();
        loadFamilies();
    } else {
        alert('❌ ' + data.message);
    }
}

async function deleteFamily(id) {
    if (!confirm('آیا مطمئنید؟')) return;
    const data = await apiFetch('product_families.php', {
        method: 'POST',
        body: JSON.stringify({ action: 'delete', id })
    });
    if (data.success) { loadFamilies(); } else { alert(data.message); }
}

async function viewFamily(id) {
    const data = await apiFetch(`product_families.php?action=get&id=${id}`);
    if (!data.success) { alert(data.message); return; }

    const f = data.data;
    let members = f.members || [];
    let membersHtml = '';
    if (members.length > 0) {
        members.forEach(m => {
            membersHtml += `<span class="member-chip">
                ${m.brand_name || ''} ${m.model_name || ''} ${m.model_label ? '(' + m.model_label + ')' : ''} 
                ${m.size_range ? '| سایز: ' + m.size_range : ''}
                ${m.skus ? '| ' + m.skus : ''}
                <span class="remove-btn" onclick="removeMember(${m.id}, ${id})" title="حذف">×</span>
            </span>`;
        });
    } else {
        membersHtml = '<p class="text-muted mb-0">هنوز عضوی اضافه نشده.</p>';
    }

    document.getElementById('familyDetailTitle').textContent = f.name;
    document.getElementById('familyDetailContent').innerHTML = `
        <div class="mb-3">${membersHtml}</div>
        <hr>
        <h6>افزودن عضو جدید</h6>
        <div class="row g-2">
            <div class="col-md-4">
                <input type="number" id="addMemberProductId" class="form-control" placeholder="شناسه محصول (product_id)">
            </div>
            <div class="col-md-3">
                <input type="text" id="addMemberLabel" class="form-control" placeholder="برچسب (مثلاً مردانه)">
            </div>
            <div class="col-md-3">
                <input type="text" id="addMemberSizeRange" class="form-control" placeholder="رنج سایز (40-44)">
            </div>
            <div class="col-md-2">
                <button class="btn btn-success w-100" onclick="addMember(${id})"><i class="bi bi-plus"></i></button>
            </div>
        </div>
    `;
    new bootstrap.Modal(document.getElementById('familyDetailModal')).show();
}

async function addMember(familyId) {
    const body = {
        action: 'add_member',
        family_id: familyId,
        product_id: parseInt(document.getElementById('addMemberProductId').value) || null,
        model_label: document.getElementById('addMemberLabel').value || null,
        size_range: document.getElementById('addMemberSizeRange').value || null,
    };
    const data = await apiFetch('product_families.php', {
        method: 'POST', body: JSON.stringify(body)
    });
    if (data.success) { viewFamily(familyId); } else { alert(data.message); }
}

async function removeMember(memberId, familyId) {
    if (!confirm('حذف این عضو؟')) return;
    const data = await apiFetch('product_families.php', {
        method: 'POST', body: JSON.stringify({ action: 'remove_member', member_id: memberId })
    });
    if (data.success) { viewFamily(familyId); } else { alert(data.message); }
}

// ===== PRICING PROFILES =====
async function loadProfiles() {
    try {
        const data = await apiFetch('pricing_profiles.php?action=list');
        const container = document.getElementById('profileList');
        const calcSel = document.getElementById('calcProfile');
        const profiles = data.data || [];

        calcSel.innerHTML = '';

        if (profiles.length === 0) {
            container.innerHTML = '<div class="text-center py-4 text-muted"><i class="bi bi-tag fs-1"></i><p class="mt-2">پروفایلی تعریف نشده.</p></div>';
            return;
        }

        let html = '';
        profiles.forEach(p => {
            const inactiveClass = p.is_active == 0 ? 'inactive' : '';
            html += `
                <div class="profile-card ${inactiveClass}">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <h6 class="mb-1">${p.name}</h6>
                            <div class="text-muted small">
                                ارز: <strong>${p.currency_code}</strong> | 
                                سود: <strong>${p.markup_percent}%</strong> | 
                                هزینه ثابت: <strong>${Number(p.fixed_cost).toLocaleString('fa-IR')}</strong> | 
                                تخفیف: <strong>${p.discount_percent}%</strong> + <strong>${Number(p.discount_fixed).toLocaleString('fa-IR')}</strong>
                            </div>
                        </div>
                        <div>
                            <div class="form-check form-switch d-inline-block me-2">
                                <input class="form-check-input" type="checkbox" ${p.is_active == 1 ? 'checked' : ''} 
                                       onchange="toggleProfile(${p.id}, this.checked)">
                            </div>
                            <button class="btn btn-sm btn-outline-secondary me-1" onclick="editProfile(${JSON.stringify(p).replace(/"/g, '&quot;')})"><i class="bi bi-pencil"></i></button>
                            <button class="btn btn-sm btn-outline-danger" onclick="deleteProfile(${p.id})"><i class="bi bi-trash"></i></button>
                        </div>
                    </div>
                </div>
            `;
            // Add to calculator dropdown
            const opt = document.createElement('option');
            opt.value = p.id;
            opt.textContent = p.name;
            calcSel.appendChild(opt);
        });
        container.innerHTML = html;
    } catch(e) {
        document.getElementById('profileList').innerHTML = `<div class="alert alert-danger">${e.message}</div>`;
    }
}

function resetProfileForm() {
    document.getElementById('profileId').value = '';
    document.getElementById('profileName').value = '';
    document.getElementById('profileCurrency').value = 'USD';
    document.getElementById('profileMarkup').value = '30';
    document.getElementById('profileFixedCost').value = '0';
    document.getElementById('profileDiscountPct').value = '0';
    document.getElementById('profileDiscountFixed').value = '0';
    document.getElementById('profileModalTitle').textContent = 'پروفایل جدید';
}

function editProfile(p) {
    document.getElementById('profileId').value = p.id;
    document.getElementById('profileName').value = p.name;
    document.getElementById('profileCurrency').value = p.currency_code;
    document.getElementById('profileMarkup').value = p.markup_percent;
    document.getElementById('profileFixedCost').value = p.fixed_cost;
    document.getElementById('profileDiscountPct').value = p.discount_percent;
    document.getElementById('profileDiscountFixed').value = p.discount_fixed;
    document.getElementById('profileModalTitle').textContent = 'ویرایش پروفایل';
    new bootstrap.Modal(document.getElementById('profileModal')).show();
}

async function saveProfile() {
    const id = document.getElementById('profileId').value;
    const body = {
        action: id ? 'update' : 'create',
        name: document.getElementById('profileName').value.trim(),
        currency_code: document.getElementById('profileCurrency').value,
        markup_percent: parseFloat(document.getElementById('profileMarkup').value) || 0,
        fixed_cost: parseFloat(document.getElementById('profileFixedCost').value) || 0,
        discount_percent: parseFloat(document.getElementById('profileDiscountPct').value) || 0,
        discount_fixed: parseFloat(document.getElementById('profileDiscountFixed').value) || 0,
        is_active: 1,
    };
    if (id) body.id = parseInt(id);

    if (!body.name) { alert('نام پروفایل الزامی است.'); return; }

    const data = await apiFetch('pricing_profiles.php', {
        method: 'POST',
        body: JSON.stringify(body)
    });

    if (data.success) {
        alert('✅ ' + data.message);
        bootstrap.Modal.getInstance(document.getElementById('profileModal')).hide();
        loadProfiles();
    } else {
        alert('❌ ' + data.message);
    }
}

async function deleteProfile(id) {
    if (!confirm('آیا مطمئنید؟')) return;
    const data = await apiFetch('pricing_profiles.php', {
        method: 'POST',
        body: JSON.stringify({ action: 'delete', id })
    });
    if (data.success) { loadProfiles(); } else { alert(data.message); }
}

async function toggleProfile(id, active) {
    await apiFetch('pricing_profiles.php', {
        method: 'POST',
        body: JSON.stringify({ action: 'toggle', id, is_active: active })
    });
    loadProfiles();
}

async function calculatePrice() {
    const profileId = parseInt(document.getElementById('calcProfile').value);
    const foreignPrice = parseFloat(document.getElementById('calcPrice').value);
    
    if (!profileId || !foreignPrice) { alert('لطفاً پروفایل و قیمت را وارد کنید.'); return; }

    const data = await apiFetch('pricing_profiles.php', {
        method: 'POST',
        body: JSON.stringify({ action: 'calculate', profile_id: profileId, foreign_price: foreignPrice })
    });

    const resultEl = document.getElementById('calcResult');
    if (data.success) {
        const d = data.data;
        resultEl.style.display = 'block';
        resultEl.innerHTML = `
            <div class="calc-result">
                ${d.foreign_price} ${d.currency} × ${Number(d.exchange_rate).toLocaleString('fa-IR')} = 
                <strong>${d.formatted}</strong>
            </div>
        `;
    } else {
        resultEl.style.display = 'block';
        resultEl.innerHTML = `<div class="alert alert-danger">${data.message}</div>`;
    }
}
</script>

<?php include 'includes/footer.php'; ?>
