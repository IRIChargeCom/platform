<?php include 'includes/header.php'; ?>

<style>
    .currency-card {
        background: #fff;
        border-radius: 20px;
        padding: 24px;
        box-shadow: 0 4px 16px rgba(0,0,0,0.06);
        transition: all 0.2s;
    }
    .currency-card:hover { box-shadow: 0 8px 24px rgba(0,0,0,0.1); }
    .currency-flag {
        width: 48px; height: 48px;
        border-radius: 50%;
        display: flex; align-items: center; justify-content: center;
        font-size: 1.5rem;
        flex-shrink: 0;
    }
    .flag-usd { background: linear-gradient(135deg, #667eea, #764ba2); color: #fff; }
    .flag-aed { background: linear-gradient(135deg, #11998e, #38ef7d); color: #fff; }
    .flag-eur { background: linear-gradient(135deg, #f093fb, #f5576c); color: #fff; }
    .flag-default { background: linear-gradient(135deg, #4facfe, #00f2fe); color: #fff; }
    .rate-input {
        font-size: 1.3rem;
        font-weight: 700;
        text-align: center;
        border: 2px solid #e2e8f0;
        border-radius: 14px;
        padding: 12px;
        width: 100%;
        transition: border-color 0.2s;
    }
    .rate-input:focus { border-color: #667eea; box-shadow: 0 0 0 3px rgba(102,126,234,0.12); outline: none; }
    .btn-save-rate {
        background: linear-gradient(135deg, #667eea, #764ba2);
        color: #fff;
        border: none;
        border-radius: 14px;
        padding: 12px 24px;
        font-weight: 600;
        transition: transform 0.15s;
    }
    .btn-save-rate:hover { transform: translateY(-1px); color: #fff; }
    .result-toast {
        display: none;
        background: linear-gradient(135deg, #10b981, #059669);
        color: #fff;
        padding: 12px 18px;
        border-radius: 12px;
        margin-top: 10px;
        font-size: 0.9rem;
        animation: slideUp 0.3s ease-out;
    }
    .result-toast.show { display: block; }
    @keyframes slideUp { from { opacity:0; transform:translateY(10px); } to { opacity:1; transform:translateY(0); } }
</style>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h4 class="mb-1"><i class="bi bi-currency-exchange text-primary"></i> داشبورد نرخ ارز</h4>
        <small class="text-muted">تغییر نرخ = بروزرسانی فوری قیمت تمام بسته‌ها</small>
    </div>
</div>

<div class="row g-4" id="currencyCards">
    <div class="text-center py-5 text-muted">
        <div class="spinner-border text-primary" role="status"></div>
        <p class="mt-3">در حال بارگذاری...</p>
    </div>
</div>

<script src="assets/js/bootstrap.bundle.min.js"></script>
<script>
const API_BASE = 'https://<?php echo $_SERVER['HTTP_HOST']; ?>/central_api/api';
const API_KEY = '<?php echo UI_API_KEY; ?>';

async function apiFetch(endpoint, options = {}) {
    const separator = endpoint.includes('?') ? '&' : '?';
    const url = `${API_BASE}/${endpoint}${separator}key=${encodeURIComponent(API_KEY)}`;
    const defaults = { headers: { 'Content-Type': 'application/json', 'X-API-KEY': API_KEY } };
    const response = await fetch(url, { ...defaults, ...options });
    return await response.json();
}

const flagMap = { USD: 'flag-usd', AED: 'flag-aed', EUR: 'flag-eur' };
const symbolMap = { USD: '$', AED: 'AED', EUR: '€', IRR: '﷼' };

document.addEventListener('DOMContentLoaded', loadCurrencies);

async function loadCurrencies() {
    const container = document.getElementById('currencyCards');
    try {
        const data = await apiFetch('currencies.php');
        if (!data.success || !data.data.length) {
            container.innerHTML = '<div class="col-12 text-center text-muted">هیچ ارزی ثبت نشده.</div>';
            return;
        }

        container.innerHTML = data.data.map(c => `
            <div class="col-md-6 col-lg-4">
                <div class="currency-card">
                    <div class="d-flex align-items-center gap-3 mb-3">
                        <div class="currency-flag ${flagMap[c.code] || 'flag-default'}">
                            ${symbolMap[c.code] || c.code[0]}
                        </div>
                        <div>
                            <div class="fw-bold fs-5">${c.code}</div>
                            <small class="text-muted">آخرین بروزرسانی: ${c.last_updated || '--'}</small>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small text-muted mb-1">نرخ تومانی</label>
                        <input type="number" id="rate_${c.code}" class="rate-input" 
                               value="${c.exchange_rate}" step="100" min="0" onfocus="this.select()">
                    </div>
                    <div class="mb-3">
                        <div class="form-check form-switch ps-0" style="display:flex;align-items:center;gap:10px;justify-content:center;">
                            <input class="form-check-input ms-0 mt-0" type="checkbox" role="switch" id="applyDownward_${c.code}">
                            <label class="form-check-label small mt-1" for="applyDownward_${c.code}">کاهش قیمت روی موجودی‌های قبلی اعمال شود</label>
                        </div>
                    </div>
                    <button class="btn btn-save-rate w-100" onclick="saveRate('${c.code}')">
                        <i class="bi bi-check2-circle me-1"></i> ذخیره و بروزرسانی قیمت‌ها
                    </button>
                    <div class="result-toast" id="toast_${c.code}"></div>
                </div>
            </div>
        `).join('');
    } catch(e) {
        container.innerHTML = `<div class="col-12 alert alert-danger">${e.message}</div>`;
    }
}

async function saveRate(code) {
    const input = document.getElementById('rate_' + code);
    const rate = parseFloat(input.value);
    const applyDownwardCheckbox = document.getElementById('applyDownward_' + code);
    const applyDownward = applyDownwardCheckbox ? applyDownwardCheckbox.checked : false;
    const toast = document.getElementById('toast_' + code);

    if (rate <= 0) { alert('نرخ باید عددی مثبت باشد.'); return; }

    try {
        const data = await apiFetch('currencies.php', {
            method: 'PUT',
            body: JSON.stringify({ code: code, exchange_rate: rate, apply_downward: applyDownward })
        });

        if (data.success) {
            toast.innerHTML = `<i class="bi bi-check-circle me-1"></i> ${data.message} | بسته‌های آپدیت شده: ${data.data.packs_repriced} | صف WC: ${data.data.packs_queued}`;
            toast.classList.add('show');
            setTimeout(() => toast.classList.remove('show'), 5000);
        } else {
            alert('❌ ' + data.message);
        }
    } catch(e) {
        alert('خطا: ' + e.message);
    }
}
</script>

<?php include 'includes/footer.php'; ?>
