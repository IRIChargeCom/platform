<?php
require_once 'includes/header.php';
require_once 'api_client.php';

// Display feedback message from session
if (isset($_SESSION['message'])) {
    echo "<div class='alert alert-{$_SESSION['message_type']} alert-dismissible fade show' role='alert'>
            {$_SESSION['message']}
            <button type='button' class='btn-close' data-bs-dismiss='alert' aria-label='Close'></button>
          </div>";
    unset($_SESSION['message']);
    unset($_SESSION['message_type']);
}

// Fetch warehouses for the dropdown
$warehouses = [];
$error = null;
try {
    $warehouses = api_get('/warehouses.php');
} catch (Exception $e) {
    $error = 'خطا در بارگذاری انبارها: ' . $e->getMessage();
}
?>

<style>
    .search-results {
        position: absolute;
        background: white;
        border: 1px solid #dee2e6;
        border-top: none;
        z-index: 1000;
        width: 100%;
        max-height: 300px;
        overflow-y: auto;
        box-shadow: 0 4px 6px rgba(0,0,0,0.1);
        border-bottom-left-radius: 0.375rem;
        border-bottom-right-radius: 0.375rem;
    }
    .search-results .list-group-item {
        cursor: pointer;
        padding: 0.75rem 1.25rem;
    }
    .search-results .list-group-item:hover {
        background-color: #f8f9fa;
    }
    .mode-card {
        cursor: pointer;
        transition: all 0.2s;
        border: 2px solid transparent;
    }
    .mode-card:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 8px rgba(0,0,0,0.1);
    }
    .mode-input:checked + .mode-card {
        border-color: #0d6efd;
        background-color: #f0f7ff;
    }
</style>

<div class="container mt-4">
    <div class="row justify-content-center">
        <div class="col-lg-8">
            <div class="card shadow-sm">
                <div class="card-header bg-primary text-white py-3">
                    <h4 class="mb-0"><i class="bi bi-boxes me-2"></i>اصلاح و تنظیم موجودی</h4>
                </div>
                <div class="card-body p-4">
                    
                    <?php if ($error): ?>
                        <div class="alert alert-danger"><i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($error) ?></div>
                    <?php endif; ?>

                    <form action="stock_adjustment_action.php" method="POST" id="adjustmentForm">
                        <input type="hidden" id="sku" name="sku" required>

                        <!-- Product Search -->
                        <div class="mb-4 position-relative">
                            <label for="product_search" class="form-label fw-bold">1. انتخاب محصول</label>
                            <div class="input-group">
                                <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
                                <input type="text" class="form-control form-control-lg" id="product_search" autocomplete="off" placeholder="نام محصول یا SKU را تایپ کنید...">
                            </div>
                            <div id="product_search_results" class="search-results list-group"></div>
                            
                            <div id="selected_product_container" class="mt-2 d-none">
                                <div class="alert alert-info d-flex align-items-center mb-0">
                                    <i class="bi bi-check-circle-fill fs-4 me-3"></i>
                                    <div>
                                        <div class="fw-bold" id="selected_product_name"></div>
                                        <div class="small text-muted" id="selected_product_sku"></div>
                                    </div>
                                    <button type="button" class="btn-close ms-auto" id="clear_selection"></button>
                                </div>
                            </div>
                        </div>

                        <hr class="my-4">

                        <!-- Operation Mode -->
                        <div class="mb-4">
                            <label class="form-label fw-bold mb-3">2. نوع عملیات</label>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="w-100">
                                        <input type="radio" name="is_delta" value="0" class="mode-input d-none" checked>
                                        <div class="card h-100 mode-card p-3">
                                            <div class="d-flex align-items-center mb-2">
                                                <i class="bi bi-clipboard-check text-success fs-3 me-2"></i>
                                                <h6 class="mb-0 fw-bold">انبارگردانی (تنظیم دقیق)</h6>
                                            </div>
                                            <p class="small text-muted mb-0">عددی که وارد می‌کنید، موجودی نهایی و واقعی انبار خواهد شد. سیستم خودکار مابه‌التفاوت را محاسبه می‌کند.</p>
                                        </div>
                                    </label>
                                </div>
                                <div class="col-md-6">
                                    <label class="w-100">
                                        <input type="radio" name="is_delta" value="1" class="mode-input d-none">
                                        <div class="card h-100 mode-card p-3">
                                            <div class="d-flex align-items-center mb-2">
                                                <i class="bi bi-arrow-left-right text-primary fs-3 me-2"></i>
                                                <h6 class="mb-0 fw-bold">تغییر موجودی (ورود/خروج)</h6>
                                            </div>
                                            <p class="small text-muted mb-0">عددی که وارد می‌کنید به موجودی فعلی اضافه (عدد مثبت) یا از آن کم (عدد منفی) می‌شود.</p>
                                        </div>
                                    </label>
                                </div>
                            </div>
                        </div>

                        <!-- Warehouse & Quantity & Price -->
                        <div class="row g-3 mb-4">
                            <div class="col-md-4">
                                <label for="warehouse_id" class="form-label fw-bold">3. انبار</label>
                                <select class="form-select" id="warehouse_id" name="warehouse_id" required>
                                    <option value="" selected disabled>انتخاب کنید...</option>
                                    <?php if (!empty($warehouses)):
                                        foreach ($warehouses as $warehouse):
                                    ?>
                                            <option value="<?= htmlspecialchars($warehouse['id']) ?>"><?= htmlspecialchars($warehouse['name']) ?></option>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label for="quantity" class="form-label fw-bold" id="quantity_label">4. تعداد موجودی</label>
                                <input type="number" class="form-control" id="quantity" name="quantity" required>
                                <div class="form-text" id="quantity_help">تعداد شمارش شده در انبار را وارد کنید.</div>
                            </div>
                            <div class="col-md-4">
                                <label for="price" class="form-label fw-bold">5. قیمت واحد (تومان)</label>
                                <input type="number" class="form-control" id="price" name="price" required placeholder="مثلاً: 150000">
                                <div class="form-text">قیمت واحد کالا برای این اصلاحیه.</div>
                            </div>
                        </div>

                        <!-- Advanced Options (Collapsible) -->
                        <div class="mb-4">
                            <a class="text-decoration-none d-flex align-items-center" data-bs-toggle="collapse" href="#advancedOptions" role="button">
                                <i class="bi bi-gear-fill me-2"></i>تنظیمات پیشرفته
                                <i class="bi bi-chevron-down ms-auto"></i>
                            </a>
                            <div class="collapse mt-3" id="advancedOptions">
                                <div class="card card-body bg-light border-0">
                                    
                                    <div class="mb-3">
                                        <label for="adjustment_type" class="form-label small fw-bold">نوع سند حسابداری (در صورت کاهش)</label>
                                        <select class="form-select form-select-sm" id="adjustment_type" name="adjustment_type">
                                            <option value="stock_adjustment" selected>اصلاحات داخلی / ضایعات (مرکز)</option>
                                            <option value="sale">فروش دستی (پیش‌فاکتور مشتری)</option>
                                        </select>
                                    </div>

                                    <div class="mb-3">
                                        <label for="secondary_warehouse_id" class="form-label small fw-bold">انبار پشتیبان</label>
                                        <select class="form-select form-select-sm" id="secondary_warehouse_id" name="secondary_warehouse_id">
                                            <option value="" selected>-- انتخاب نکنید --</option>
                                            <?php if (!empty($warehouses)):
                                                foreach ($warehouses as $warehouse):
                                            ?>
                                                    <option value="<?= htmlspecialchars($warehouse['id']) ?>"><?= htmlspecialchars($warehouse['name']) ?></option>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </select>
                                    </div>

                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" id="allow_secondary_consumption" name="allow_secondary_consumption" value="1">
                                        <label class="form-check-label small" for="allow_secondary_consumption">اجازه کسر از انبار پشتیبان (در صورت کسری)</label>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Skip Accounting System Option -->
                        <div class="mb-4">
                            <div class="form-check form-switch card card-body bg-light border-0 py-3">
                                <div class="d-flex align-items-start">
                                    <input class="form-check-input me-3" type="checkbox" id="skip_accounting" name="skip_accounting" value="1">
                                    <div>
                                        <label class="form-check-label fw-bold text-danger" for="skip_accounting">
                                            <i class="bi bi-cloud-slash-fill me-1"></i> فقط ثبت در سیستم مرکزی (عدم ارسال به حسابداری)
                                        </label>
                                        <div class="small text-muted mt-1">با فعال کردن این گزینه، تغییر موجودی فوراً در دیتابیس همین سایت ثبت می‌شود ولی برای سیستم حسابداری مغازه (سپیدار/پارسیان و...) و مامور محلی ارسال نخواهد شد.</div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="mb-4">
                            <label for="reason" class="form-label fw-bold">6. توضیحات</label>
                            <input type="text" class="form-control" id="reason" name="reason" required placeholder="مثال: انبارگردانی پایان ماه">
                        </div>

                        <div class="d-grid">
                            <button type="submit" class="btn btn-primary btn-lg">
                                <i class="bi bi-save me-2"></i>ثبت و اعمال تغییرات
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const apiBaseUrl = '<?php echo API_BASE_URL; ?>';
    const apiKey = '<?php echo UI_API_KEY; ?>';

    const searchInput = document.getElementById('product_search');
    const resultsContainer = document.getElementById('product_search_results');
    const skuInput = document.getElementById('sku');
    const selectedContainer = document.getElementById('selected_product_container');
    const selectedName = document.getElementById('selected_product_name');
    const selectedSku = document.getElementById('selected_product_sku');
    const clearBtn = document.getElementById('clear_selection');
    
    // Dynamic Labels
    const modeInputs = document.querySelectorAll('input[name="is_delta"]');
    const qtyLabel = document.getElementById('quantity_label');
    const qtyHelp = document.getElementById('quantity_help');

    modeInputs.forEach(input => {
        input.addEventListener('change', function() {
            if (this.value === '1') {
                qtyLabel.textContent = '4. مقدار تغییر (+/-)';
                qtyHelp.textContent = 'برای کاهش از عدد منفی و برای افزایش از عدد مثبت استفاده کنید.';
            } else {
                qtyLabel.textContent = '4. تعداد موجودی';
                qtyHelp.textContent = 'تعداد نهایی شمارش شده را وارد کنید.';
            }
        });
    });

    let debounceTimer;
    function debounce(func, delay) {
        return function(...args) {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(() => func.apply(this, args), delay);
        };
    }

    async function searchProducts(searchTerm) {
        if (searchTerm.length < 2) {
            resultsContainer.innerHTML = '';
            return;
        }

        const url = new URL(`${apiBaseUrl}/variants.php`);
        url.searchParams.append('search', searchTerm);
        url.searchParams.append('limit', 10);

        try {
            resultsContainer.innerHTML = '<div class="list-group-item text-muted"><span class="spinner-border spinner-border-sm me-2"></span>در حال جستجو...</div>';
            
            const response = await fetch(url, { headers: { 'X-Api-Key': apiKey } });
            if (!response.ok) throw new Error('Network response was not ok');

            const variants = await response.json();
            resultsContainer.innerHTML = '';

            if (variants && variants.length > 0) {
                variants.forEach(variant => {
                    const item = document.createElement('a');
                    item.href = '#';
                    item.className = 'list-group-item list-group-item-action d-flex justify-content-between align-items-center';
                    item.innerHTML = `
                        <div>
                            <div class="fw-bold">${variant.full_name}</div>
                            <small class="text-muted">SKU: ${variant.sku}</small>
                        </div>
                        <span class="badge bg-secondary rounded-pill">${variant.color_name || '-'}</span>
                    `;
                    item.onclick = (e) => {
                        e.preventDefault();
                        selectProduct(variant);
                    };
                    resultsContainer.appendChild(item);
                });
            } else {
                resultsContainer.innerHTML = '<div class="list-group-item text-muted text-center">محصولی یافت نشد</div>';
            }
        } catch (error) {
            resultsContainer.innerHTML = '<div class="list-group-item text-danger">خطا در برقراری ارتباط</div>';
        }
    }

    function selectProduct(variant) {
        skuInput.value = variant.sku;
        selectedName.textContent = variant.full_name;
        selectedSku.textContent = `SKU: ${variant.sku}`;
        selectedContainer.classList.remove('d-none');
        searchInput.value = '';
        resultsContainer.innerHTML = '';
        searchInput.parentElement.classList.add('d-none');
        
        // Auto-fill price field with product purchase_price
        const priceInput = document.getElementById('price');
        if (priceInput) {
            priceInput.value = variant.purchase_price ? parseInt(variant.purchase_price) : '';
        }
    }

    clearBtn.addEventListener('click', function() {
        skuInput.value = '';
        selectedContainer.classList.add('d-none');
        searchInput.parentElement.classList.remove('d-none');
        searchInput.focus();
    });

    searchInput.addEventListener('input', debounce(() => searchProducts(searchInput.value), 300));

    document.addEventListener('click', (e) => {
        if (!searchInput.contains(e.target) && !resultsContainer.contains(e.target)) {
            resultsContainer.innerHTML = '';
        }
    });
});
</script>

<?php require_once 'includes/footer.php'; ?>