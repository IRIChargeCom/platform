<?php include 'includes/header.php'; ?>

<style>
    .report-card {
        background: #fff;
        border-radius: 20px;
        box-shadow: 0 4px 16px rgba(0,0,0,0.06);
        overflow: hidden;
    }
    .table th {
        background: #f8fafc;
        color: #475569;
        font-weight: 700;
        border-bottom: 2px solid #e2e8f0;
        white-space: nowrap;
    }
    .table td {
        vertical-align: middle;
        border-bottom: 1px solid #f1f5f9;
    }
    .badge-soft-primary { background: rgba(102,126,234,0.1); color: #667eea; }
    .badge-soft-success { background: rgba(16,185,129,0.1); color: #10b981; }
    .badge-soft-warning { background: rgba(245,158,11,0.1); color: #d97706; }
    
    .stat-badge {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 12px;
        border-radius: 30px;
        font-weight: 600;
        font-size: 0.85rem;
    }
</style>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
    <div>
        <h4 class="mb-1"><i class="bi bi-pie-chart-fill text-primary"></i> گزارش موجودی بسته‌ها</h4>
        <small class="text-muted">مقایسه و آمار بسته‌های عمده‌فروشی به تفکیک محصول</small>
    </div>
    
    <div class="d-flex gap-2">
        <select id="filterWarehouse" class="form-select" style="min-width: 200px;" onchange="loadReport()">
            <option value="">همه انبارها</option>
        </select>
        <button class="btn btn-outline-primary" onclick="loadReport()">
            <i class="bi bi-arrow-clockwise"></i> بروزرسانی
        </button>
    </div>
</div>

<div class="report-card">
    <div class="table-responsive">
        <table class="table table-hover mb-0 text-center">
            <thead>
                <tr>
                    <th class="text-start">محصول</th>
                    <th>انبار</th>
                    <th>کل بسته‌ها</th>
                    <th><i class="bi bi-box-seam text-success"></i> فعال</th>
                    <th><i class="bi bi-boxes text-warning"></i> شکسته (Split)</th>
                    <th><i class="bi bi-box-arrow-right text-danger"></i> فروخته شده</th>
                    <th><i class="bi bi-123 text-primary"></i> موجودی عددی (در بسته‌ها)</th>
                </tr>
            </thead>
            <tbody id="reportTbody">
                <tr><td colspan="7" class="text-center py-5 text-muted"><div class="spinner-border text-primary spinner-border-sm me-2"></div> در حال بارگذاری...</td></tr>
            </tbody>
        </table>
    </div>
</div>

<script src="assets/js/bootstrap.bundle.min.js"></script>
<script>
const API_BASE = 'https://<?php echo $_SERVER['HTTP_HOST']; ?>/central_api/api';
const API_KEY = '<?php echo UI_API_KEY; ?>';

async function apiFetch(endpoint) {
    const separator = endpoint.includes('?') ? '&' : '?';
    const url = `${API_BASE}/${endpoint}${separator}key=${encodeURIComponent(API_KEY)}`;
    const response = await fetch(url, { headers: { 'X-API-KEY': API_KEY } });
    return await response.json();
}

document.addEventListener('DOMContentLoaded', async () => {
    await loadWarehouses();
    loadReport();
});

async function loadWarehouses() {
    try {
        const data = await apiFetch('warehouses.php');
        const select = document.getElementById('filterWarehouse');
        if (data.success && data.data) {
            data.data.forEach(w => {
                select.insertAdjacentHTML('beforeend', `<option value="${w.id}">${w.title}</option>`);
            });
        }
    } catch(e) { console.error('Error loading warehouses', e); }
}

async function loadReport() {
    const tbody = document.getElementById('reportTbody');
    const wid = document.getElementById('filterWarehouse').value;
    
    tbody.innerHTML = '<tr><td colspan="7" class="text-center py-5 text-muted"><div class="spinner-border text-primary spinner-border-sm me-2"></div> در حال بارگذاری...</td></tr>';
    
    try {
        const data = await apiFetch(`inventory_report.php?warehouse_id=${wid}`);
        
        if (!data.success || !data.data || data.data.length === 0) {
            tbody.innerHTML = '<tr><td colspan="7" class="text-center py-5 text-muted"><i class="bi bi-inbox fs-1 d-block mb-2"></i> اطلاعاتی برای نمایش یافت نشد.</td></tr>';
            return;
        }

        let totalQty = 0;
        let html = '';
        
        data.data.forEach(row => {
            const qty = parseInt(row.pack_stock) || 0;
            totalQty += qty;
            
            html += `
                <tr>
                    <td class="text-start fw-bold">
                        ${row.brand_name || '-'} ${row.model_name || ''}
                    </td>
                    <td><span class="badge bg-light text-dark border">${row.warehouse_name || '-'}</span></td>
                    <td class="fw-bold">${row.total_packs}</td>
                    <td><span class="stat-badge badge-soft-success">${row.active_packs}</span></td>
                    <td><span class="stat-badge badge-soft-warning">${row.split_packs}</span></td>
                    <td><span class="stat-badge badge-soft-danger" style="background:rgba(239,68,68,0.1);color:#ef4444">${row.sold_packs}</span></td>
                    <td><span class="stat-badge badge-soft-primary fs-6">${qty.toLocaleString('en-US')}</span></td>
                </tr>
            `;
        });
        
        // ردیف جمع کل
        html += `
            <tr class="table-primary" style="border-top: 2px solid #667eea">
                <td colspan="6" class="text-end fw-bold fs-5">جمع کل موجودی داخل بسته‌ها:</td>
                <td class="fw-bold fs-5 text-primary">${totalQty.toLocaleString('en-US')}</td>
            </tr>
        `;
        
        tbody.innerHTML = html;
        
    } catch(e) {
        tbody.innerHTML = `<tr><td colspan="7" class="text-center py-4 text-danger">خطا: ${e.message}</td></tr>`;
    }
}
</script>

<?php include 'includes/footer.php'; ?>
