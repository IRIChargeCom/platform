<?php
// Handle AJAX requests FIRST, before any HTML output
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['ajax'])) {
    // Clear any previous output buffering
    if (ob_get_length()) ob_clean();
    
    header('Content-Type: application/json');
    
    // --- CORRECTED PATHS ---
    require_once 'config.php';          // Config is in root of pachin_ui
    require_once 'api_client.php';      // Api Client is in root of pachin_ui

    // Read raw JSON input
    $input = file_get_contents("php://input");
    $jsonData = json_decode($input, true);
    
    if (!$jsonData) {
        echo json_encode(['error' => 'داده‌های ورودی نامعتبر است (JSON خراب).']);
        exit;
    }

    $action = $jsonData['form_action'] ?? 'preview'; // 'preview', 'apply', or 'sizes'

    $selectedSizes = [];
    if (isset($jsonData['filter_sizes']) && is_array($jsonData['filter_sizes'])) {
        $selectedSizes = array_values(array_filter(array_map('trim', $jsonData['filter_sizes']), function($size) {
            return $size !== '';
        }));
    }

    // Construct the payload for the central API
    $payload = [
        'dry_run' => true,
        'filters' => [
            'brand_id' => !empty($jsonData['filter_brand_id']) ? (int)$jsonData['filter_brand_id'] : null,
            'model_id' => !empty($jsonData['filter_model_id']) ? (int)$jsonData['filter_model_id'] : null,
            'age_group' => !empty($jsonData['filter_age_group']) ? $jsonData['filter_age_group'] : null,
            'size' => empty($selectedSizes) && !empty($jsonData['filter_size']) ? $jsonData['filter_size'] : null,
            'sizes' => !empty($selectedSizes) ? $selectedSizes : null
        ]
    ];

    if ($action === 'apply') {
        $payload['dry_run'] = false;
    }

    // Add updates map if applying
    if ($action === 'apply') {
        $updates = [];
        if (!empty($jsonData['new_purchase_price'])) {
            $updates['purchase_price'] = (float)$jsonData['new_purchase_price'];
        }
        if (!empty($jsonData['new_selling_price'])) {
            $updates['base_selling_price'] = (float)$jsonData['new_selling_price'];
        }
        if (!empty($jsonData['new_selling_price']) && !empty($jsonData['selling_price_increase_percent'])) {
            echo json_encode(['error' => 'برای قیمت فروش، یا مبلغ ثابت وارد کنید یا درصد افزایش؛ هر دو همزمان قابل اعمال نیستند.']);
            exit;
        }
        if (!empty($jsonData['selling_price_increase_percent'])) {
            $updates['base_selling_price_percent_add'] = (float)$jsonData['selling_price_increase_percent'];
        }
        
        if (empty($updates)) {
            echo json_encode(['error' => 'حداقل یک قیمت یا درصد افزایش قیمت فروش باید وارد شود.']);
            exit;
        }
        
        $payload['updates'] = $updates;

        if (isset($jsonData['selected_skus']) && is_array($jsonData['selected_skus'])) {
            $payload['include_skus'] = $jsonData['selected_skus'];
        }
    }

    // Remove empty filters
    $payload['filters'] = array_filter($payload['filters'], function($value) {
        return $value !== null && $value !== '' && $value !== [];
    });

    if ($action === 'sizes') {
        if (empty($payload['filters']['model_id'])) {
            echo json_encode(['sizes' => [], 'count' => 0]);
            exit;
        }

        $result = call_api('POST', '/bulk_price_updater.php', $payload);
        $products = $result['body']['products'] ?? [];
        $sizes = [];

        foreach ($products as $product) {
            $size = trim((string)($product['size'] ?? ''));
            if ($size !== '') {
                $sizes[$size] = true;
            }
        }

        $sizes = array_keys($sizes);
        natsort($sizes);
        echo json_encode([
            'sizes' => array_values($sizes),
            'count' => count($products)
        ]);
        exit;
    }

    if (empty($payload['filters']) && !isset($payload['include_skus'])) {
        echo json_encode(['error' => 'حداقل یک فیلتر برای جستجو الزامی است.']);
        exit;
    }

    $result = call_api('POST', '/bulk_price_updater.php', $payload);
    
    // فقط بدنه پاسخ را به کلاینت می‌فرستیم
    if (isset($result['body'])) {
        echo json_encode($result['body']);
    } else {
        echo json_encode(['error' => 'پاسخ نامعتبر از سرور مرکزی']);
    }
    exit; // STOP EXECUTION HERE
}

// --- HTML Page Starts Here ---
$page_title = "آپدیت هوشمند قیمت گروهی";
require_once 'includes/header.php';

// Fetch brands for dropdown (Client-side usage)
$brands_result = api_get('/brands.php');
$brands = is_array($brands_result) ? $brands_result : [];
?>

<h1 class="mb-4"><?php echo $page_title; ?></h1>

<div id="alert-container"></div>

<div class="row">
    <div class="col-md-4">
        <!-- Step 1: Filters -->
        <div class="card mb-4 shadow-sm border-primary">
            <div class="card-header bg-primary text-white">۱. انتخاب محصولات</div>
            <div class="card-body">
                <form id="previewForm">
                    <div class="mb-3">
                        <label class="form-label">برند</label>
                        <select class="form-select" id="filter_brand_id" name="filter_brand_id">
                            <option value="">-- همه برندها --</option>
                            <?php foreach ($brands as $brand): ?>
                                <option value="<?php echo $brand['id']; ?>"><?php echo htmlspecialchars($brand['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">مدل</label>
                        <div class="input-group mb-1">
                            <span class="input-group-text py-0 px-2"><i class="bi bi-search small"></i></span>
                            <input type="text" id="modelSearch" class="form-control form-control-sm" placeholder="جستجوی سریع مدل..." disabled>
                        </div>
                        <select class="form-select" id="filter_model_id" name="filter_model_id" disabled>
                            <option value="">-- ابتدا برند را انتخاب کنید --</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">رده سنی / سایزبندی</label>
                        <select class="form-select" name="filter_age_group">
                            <option value="">-- همه رده‌ها --</option>
                            <option value="بزرگسال">بزرگسال (40-45 / 36-41)</option>
                            <option value="نوجوان">نوجوان (31-36)</option>
                            <option value="بچه‌گانه">بچه‌گانه (26-31)</option>
                            <option value="نوپا">نوپا (17-26)</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">سایزها</label>
                        <div id="modelSizesContainer" class="border rounded p-2 bg-light small text-muted">
                            بعد از انتخاب مدل، سایزهای موجود همان مدل اینجا با تیک پیش‌فرض نمایش داده می‌شود.
                        </div>
                        <div id="sizeQuickActions" class="d-none mt-2 d-flex gap-2">
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="checkAllSizes">انتخاب همه</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="uncheckAllSizes">حذف همه</button>
                        </div>
                        <input type="text" class="form-control mt-2" name="filter_size" id="filter_size_manual" placeholder="یا ورود دستی سایز، مثلا: 38">
                    </div>
                    <button type="submit" id="previewBtn" class="btn btn-primary w-100">
                        <i class="bi bi-search"></i> جستجو و پیش‌نمایش
                    </button>
                </form>
            </div>
        </div>

        <!-- Step 2: Price Action (Hidden initially) -->
        <div id="priceActionCard" class="card d-none shadow-sm border-success">
            <div class="card-header bg-success text-white">۲. تعیین قیمت جدید</div>
            <div class="card-body">
                <form id="applyForm">
                    <div class="alert alert-light border small mb-3">
                        <i class="bi bi-info-circle-fill text-info"></i>
                        می‌توانید فقط قیمت خرید، فقط فروش، یا هر دو را همزمان تغییر دهید.
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold">قیمت خرید (تومان)</label>
                        <input type="number" step="1000" class="form-control price-input" id="new_purchase_price" name="new_purchase_price" placeholder="مثلا: 200000">
                    </div>

                    <div class="input-group mb-3">
                        <span class="input-group-text bg-light border-secondary border-end-0">درصد سود</span>
                        <input type="number" class="form-control border-secondary border-start-0" id="profit_margin" value="80" placeholder="مثلا: 80">
                        <span class="input-group-text bg-light border-secondary">%</span>
                        <button class="btn btn-secondary" type="button" id="calcBtn">محاسبه</button>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold">قیمت فروش (تومان)</label>
                        <input type="number" step="1000" class="form-control price-input" id="new_selling_price" name="new_selling_price" placeholder="مثلا: 360000">
                        <div class="form-text text-end" id="profitDisplay"></div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold">افزایش درصدی قیمت فروش</label>
                        <div class="input-group">
                            <input type="number" step="0.1" class="form-control" id="selling_price_increase_percent" name="selling_price_increase_percent" placeholder="مثلا: 10">
                            <span class="input-group-text">%</span>
                        </div>
                        <div class="form-text">اگر این فیلد را پر کنید، همین درصد به قیمت فروش فعلی همه محصولات انتخاب‌شده اضافه می‌شود.</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">توضیح (اختیاری)</label>
                        <input type="text" class="form-control" id="form_comment" name="comment" placeholder="مثلا: لیست قیمت جدید">
                    </div>
                    <button type="submit" id="applyBtn" class="btn btn-success w-100 btn-lg">
                        <i class="bi bi-check-circle"></i> تایید و اعمال نهایی
                    </button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-md-8">
        <!-- Results Table -->
        <div id="resultsCard" class="card d-none shadow-sm">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span>لیست محصولات یافت شده</span>
                <span class="badge bg-info" id="matchCount">0 مورد</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive" style="max-height: 600px; overflow-y: auto;">
                    <table class="table table-hover mb-0" id="productsTable">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th width="40"><input type="checkbox" id="selectAll" checked></th>
                                <th>نام محصول</th>
                                <th>SKU</th>
                                <th>سایز</th>
                                <th>خرید فعلی</th>
                                <th>فروش فعلی</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
        </div>
        
        <div id="emptyState" class="text-center py-5 text-muted">
            <i class="bi bi-arrow-right-circle" style="font-size: 3rem;"></i>
            <p class="mt-3">فیلترهای مورد نظر را در سمت راست انتخاب کرده و دکمه پیش‌نمایش را بزنید.</p>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const previewForm = document.getElementById('previewForm');
    const applyForm = document.getElementById('applyForm');
    const brandSelect = document.getElementById('filter_brand_id');
    const modelSelect = document.getElementById('filter_model_id');
    const ageGroupSelect = document.querySelector('[name="filter_age_group"]');
    const manualSizeInput = document.getElementById('filter_size_manual');
    const modelSizesContainer = document.getElementById('modelSizesContainer');
    const sizeQuickActions = document.getElementById('sizeQuickActions');
    const checkAllSizesBtn = document.getElementById('checkAllSizes');
    const uncheckAllSizesBtn = document.getElementById('uncheckAllSizes');
    const resultsCard = document.getElementById('resultsCard');
    const priceActionCard = document.getElementById('priceActionCard');
    const emptyState = document.getElementById('emptyState');
    const productsTableBody = document.querySelector('#productsTable tbody');
    const selectAll = document.getElementById('selectAll');
    const alertContainer = document.getElementById('alert-container');
    
    const purchaseInput = document.getElementById('new_purchase_price');
    const sellingInput = document.getElementById('new_selling_price');
    const profitInput = document.getElementById('profit_margin');
    const sellingIncreasePercentInput = document.getElementById('selling_price_increase_percent');
    const calcBtn = document.getElementById('calcBtn');
    const profitDisplay = document.getElementById('profitDisplay');

    // Helper to send JSON
    function sendJsonRequest(url, dataObj) {
        return fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(dataObj)
        });
    }

    function buildPreviewData(action = 'preview') {
        const formData = new FormData(previewForm);
        const dataObj = Object.fromEntries(formData.entries());
        dataObj.filter_sizes = formData.getAll('filter_sizes[]');
        dataObj.form_action = action;
        return dataObj;
    }

    function getCheckedSizes() {
        return Array.from(document.querySelectorAll('.size-check:checked')).map(cb => cb.value);
    }

    function setAllSizes(checked) {
        document.querySelectorAll('.size-check').forEach(cb => cb.checked = checked);
        applySizeSelectionToRows();
    }

    function renderSizeCheckboxes(sizes, productCount = 0) {
        if (!sizes.length) {
            modelSizesContainer.className = 'border rounded p-2 bg-light small text-muted';
            modelSizesContainer.textContent = 'برای این مدل سایزی پیدا نشد. در صورت نیاز سایز را دستی وارد کنید.';
            sizeQuickActions.classList.add('d-none');
            manualSizeInput.disabled = false;
            return;
        }

        modelSizesContainer.className = 'border rounded p-2 bg-white';
        modelSizesContainer.innerHTML = `
            <div class="text-muted small mb-2">${sizes.length} سایز از ${productCount} محصول پیدا شد؛ همه به‌صورت پیش‌فرض انتخاب شده‌اند.</div>
            ${sizes.map(size => `
            <label class="form-check form-check-inline mb-2 ms-2">
                <input class="form-check-input size-check" type="checkbox" name="filter_sizes[]" value="${escapeHtml(size)}" checked>
                <span class="form-check-label">${escapeHtml(size)}</span>
            </label>
            `).join('')}
        `;
        sizeQuickActions.classList.remove('d-none');
        manualSizeInput.value = '';
        manualSizeInput.disabled = true;
    }

    function resetSizeSelector(message) {
        modelSizesContainer.className = 'border rounded p-2 bg-light small text-muted';
        modelSizesContainer.textContent = message;
        sizeQuickActions.classList.add('d-none');
        manualSizeInput.disabled = false;
    }

    function loadModelSizes() {
        if (!modelSelect.value) {
            resetSizeSelector('بعد از انتخاب مدل، سایزهای موجود همان مدل اینجا با تیک پیش‌فرض نمایش داده می‌شود.');
            return;
        }

        modelSizesContainer.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال دریافت سایزهای مدل...';
        sizeQuickActions.classList.add('d-none');

        sendJsonRequest('price_updater.php?ajax=1', {
            form_action: 'sizes',
            filter_brand_id: brandSelect.value,
            filter_model_id: modelSelect.value,
            filter_age_group: ageGroupSelect.value
        })
            .then(res => res.json())
            .then(data => renderSizeCheckboxes(data.sizes || [], data.count || 0))
            .catch(() => resetSizeSelector('دریافت سایزها ناموفق بود. می‌توانید سایز را دستی وارد کنید.'));
    }

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, char => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
        }[char]));
    }

    function applySizeSelectionToRows() {
        const sizeChecks = document.querySelectorAll('.size-check');
        const rows = productsTableBody.querySelectorAll('tr');

        if (!sizeChecks.length || !rows.length) return;

        const checkedSizes = new Set(getCheckedSizes());
        let visibleCount = 0;

        rows.forEach(row => {
            const shouldShow = checkedSizes.has(row.dataset.size || '');
            const productCheck = row.querySelector('.product-check');
            row.classList.toggle('d-none', !shouldShow);

            if (productCheck) {
                productCheck.checked = shouldShow;
            }
            if (shouldShow) visibleCount++;
        });

        document.getElementById('matchCount').textContent = visibleCount + ' مورد';
        selectAll.checked = visibleCount > 0;
    }

    const modelSearch = document.getElementById('modelSearch');

    // Load models
    brandSelect.addEventListener('change', function() {
        const brandId = this.value;
        modelSelect.innerHTML = '<option value="">-- در حال بارگذاری... --</option>';
        modelSelect.disabled = true;
        modelSearch.disabled = true;
        modelSearch.value = '';
        resetSizeSelector('بعد از انتخاب مدل، سایزهای موجود همان مدل اینجا با تیک پیش‌فرض نمایش داده می‌شود.');

        if (!brandId) {
            modelSelect.innerHTML = '<option value="">-- ابتدا برند را انتخاب کنید --</option>';
            return;
        }
        api_get_js('/models.php?brand_id=' + brandId).then(models => {
            modelSelect.innerHTML = '<option value="">-- همه مدل‌ها --</option>';
            if (Array.isArray(models)) {
                models.forEach(m => {
                    const opt = document.createElement('option');
                    opt.value = m.id;
                    opt.textContent = m.name + (m.code ? ` (${m.code})` : '');
                    modelSelect.appendChild(opt);
                });
            }
            modelSelect.disabled = false;
            modelSearch.disabled = false;
        });
    });

    // Model Quick Search Logic
    modelSearch.addEventListener('input', function() {
        const term = this.value.toLowerCase();
        const options = modelSelect.options;
        let firstMatch = -1;

        for (let i = 0; i < options.length; i++) {
            const text = options[i].text.toLowerCase();
            const isMatch = text.includes(term) || options[i].value === "";
            options[i].style.display = isMatch ? "" : "none";
            
            if (isMatch && firstMatch === -1 && options[i].value !== "") {
                firstMatch = i;
            }
        }
        
        // Auto-select first match if searching
        if (term.length > 1 && firstMatch !== -1) {
            // modelSelect.selectedIndex = firstMatch; // Optional: auto-select
        }
    });

    modelSelect.addEventListener('change', loadModelSizes);
    ageGroupSelect.addEventListener('change', loadModelSizes);
    checkAllSizesBtn.addEventListener('click', () => setAllSizes(true));
    uncheckAllSizesBtn.addEventListener('click', () => setAllSizes(false));
    modelSizesContainer.addEventListener('change', function(e) {
        if (e.target.classList.contains('size-check')) {
            applySizeSelectionToRows();
        }
    });

    // Profit Calculation
    function calculateSellingPrice() {
        const purchase = parseFloat(purchaseInput.value);
        const margin = parseFloat(profitInput.value);
        if (!isNaN(purchase) && !isNaN(margin)) {
            let selling = purchase + (purchase * (margin / 100));
            selling = Math.ceil(selling / 1000) * 1000;
            sellingInput.value = selling;
            updateProfitDisplay();
        }
    }

    function updateProfitDisplay() {
        const purchase = parseFloat(purchaseInput.value);
        const selling = parseFloat(sellingInput.value);
        if (!isNaN(purchase) && !isNaN(selling) && purchase > 0) {
            const profit = selling - purchase;
            const margin = ((profit / purchase) * 100).toFixed(1);
            profitDisplay.textContent = `سود: ${profit.toLocaleString()} تومان (${margin}%)`;
            profitDisplay.className = 'form-text text-end ' + (profit > 0 ? 'text-success' : 'text-danger');
        } else { profitDisplay.textContent = ''; }
    }

    calcBtn.addEventListener('click', calculateSellingPrice);
    sellingInput.addEventListener('input', updateProfitDisplay);
    purchaseInput.addEventListener('input', () => profitInput.value ? calculateSellingPrice() : updateProfitDisplay());

    // Step 1: Preview
    previewForm.addEventListener('submit', function(e) {
        e.preventDefault();
        const dataObj = buildPreviewData('preview');
        if (document.querySelectorAll('.size-check').length > 0 && getCheckedSizes().length === 0) {
            showAlert('لطفا حداقل یک سایز را انتخاب کنید، یا مدل را تغییر دهید.', 'warning');
            return;
        }
        
        setLoading('previewBtn', true);
        
        sendJsonRequest('price_updater.php?ajax=1', dataObj)
            .then(res => res.text()) // Get text first
            .then(text => {
                try {
                    return JSON.parse(text);
                } catch (e) {
                    console.error("Server Raw Response:", text);
                    const snippet = text.length > 300 ? text.substring(0, 300) + '...' : text;
                    throw new Error('خطای غیرمنتظره سرور (پاسخ HTML دریافت شد):<br>' + snippet.replace(/</g, "&lt;"));
                }
            })
            .then(data => {
                if (data.products && data.products.length > 0) {
                    renderTable(data.products);
                    resultsCard.classList.remove('d-none');
                    priceActionCard.classList.remove('d-none');
                    emptyState.classList.add('d-none');
                    document.getElementById('matchCount').textContent = data.count + ' مورد';
                    if (!purchaseInput.value && data.products[0].purchase_price) purchaseInput.value = parseInt(data.products[0].purchase_price);
                } else {
                    showAlert(data.error || 'محصولی با این مشخصات یافت نشد.', 'warning');
                    resultsCard.classList.add('d-none');
                    priceActionCard.classList.add('d-none');
                    emptyState.classList.remove('d-none');
                }
            })
            .catch(err => showAlert(err.message || 'خطا در ارتباط با سرور', 'danger'))
            .finally(() => setLoading('previewBtn', false));
    });

    function renderTable(products) {
        productsTableBody.innerHTML = '';
        products.forEach(p => {
            const row = document.createElement('tr');
            row.dataset.size = p.size || '';
            row.innerHTML = `
                <td><input type="checkbox" class="product-check" value="${p.sku}" checked></td>
                <td>${p.full_name}</td>
                <td><small class="text-muted">${p.sku}</small></td>
                <td><span class="badge bg-secondary">${p.size || '-'}</span></td>
                <td>${parseInt(p.purchase_price).toLocaleString()}</td>
                <td>${parseInt(p.base_selling_price).toLocaleString()}</td>
            `;
            productsTableBody.appendChild(row);
        });
        applySizeSelectionToRows();
    }

    selectAll.addEventListener('change', function() {
        productsTableBody.querySelectorAll('tr:not(.d-none) .product-check').forEach(cb => cb.checked = this.checked);
    });

    // Step 2: Apply
    applyForm.addEventListener('submit', function(e) {
        e.preventDefault();
        const selectedSkus = Array.from(productsTableBody.querySelectorAll('tr:not(.d-none) .product-check:checked')).map(cb => cb.value);
        if (selectedSkus.length === 0) { alert('لطفا حداقل یک محصول را انتخاب کنید.'); return; }
        if (!purchaseInput.value && !sellingInput.value && !sellingIncreasePercentInput.value) {
            alert('لطفا حداقل یک قیمت یا درصد افزایش قیمت فروش را وارد کنید.');
            return;
        }
        if (sellingInput.value && sellingIncreasePercentInput.value) {
            alert('برای قیمت فروش، یا مبلغ ثابت وارد کنید یا درصد افزایش؛ هر دو همزمان قابل اعمال نیستند.');
            return;
        }

        if (!confirm(`آیا از آپدیت ${selectedSkus.length} کالا اطمینان دارید؟`)) return;

        const dataObj = buildPreviewData('apply');
        Object.assign(dataObj, Object.fromEntries(new FormData(applyForm).entries()));
        dataObj.selected_skus = selectedSkus;
        dataObj.form_action = 'apply';

        setLoading('applyBtn', true);
        sendJsonRequest('price_updater.php?ajax=1', dataObj)
            .then(res => res.text()) // Get text first
            .then(text => {
                try {
                    return JSON.parse(text);
                } catch (e) {
                    console.error("Server Raw Response:", text);
                    const snippet = text.length > 300 ? text.substring(0, 300) + '...' : text;
                    throw new Error('خطای غیرمنتظره سرور (پاسخ HTML دریافت شد):<br>' + snippet.replace(/</g, "&lt;"));
                }
            })
            .then(data => {
                if (data.success) {
                    showAlert(`موفقیت: ${data.affected_rows} کالا آپدیت شدند.`, 'success');
                    resultsCard.classList.add('d-none');
                    priceActionCard.classList.add('d-none');
                    emptyState.classList.remove('d-none');
                    applyForm.reset();
                    profitInput.value = 80;
                } else showAlert(data.error || 'خطایی رخ داد.', 'danger');
            })
            .catch(err => showAlert(err.message || 'خطای سیستمی', 'danger'))
            .finally(() => setLoading('applyBtn', false));
    });

    function showAlert(msg, type) {
        alertContainer.innerHTML = `<div class="alert alert-${type} alert-dismissible fade show">${msg}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>`;
        window.scrollTo(0, 0);
    }

    function setLoading(btnId, isLoading) {
        const btn = document.getElementById(btnId);
        btn.disabled = isLoading;
        btn.innerHTML = isLoading ? '<span class="spinner-border spinner-border-sm"></span>' : (btnId === 'previewBtn' ? '<i class="bi bi-search"></i> جستجو و پیش‌نمایش' : '<i class="bi bi-check-circle"></i> تایید و اعمال نهایی');
    }
});
</script>

<?php require_once 'includes/footer.php'; ?>
