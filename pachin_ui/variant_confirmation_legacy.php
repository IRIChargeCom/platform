<?php
$page_title = "تایید ایجاد محصولات متغیر";
require_once 'includes/header.php';

// دریافت واریانت‌ها از سشن
$variants = $_SESSION['variants_for_confirmation'] ?? [];
$tags = $_SESSION['tags_for_confirmation'] ?? [];

// پاک کردن سشن برای جلوگیری از ارسال مجدد اشتباه
unset($_SESSION['variants_for_confirmation']);
unset($_SESSION['tags_for_confirmation']);

if (empty($variants)) {
    echo "<div class='container mt-5'><div class='alert alert-warning shadow-sm'>هیچ محصولی برای تایید یافت نشد. لطفاً از فرم ایجاد محصول شروع کنید.</div><a href='variant_form.php' class='btn btn-primary'>بازگشت به فرم</a></div>";
    require_once 'includes/footer.php';
    exit();
}

// بررسی اینکه آیا انبار پشتیبان انتخاب شده است؟ (از اولین آیتم چک می‌کنیم)
$has_secondary_warehouse = !empty($variants[0]['secondary_accounting_warehouse_id']);
?>

<div class="container-fluid py-4">
    <h2 class="mb-4 fw-bold text-primary"><?php echo $page_title; ?></h2>

    <div class="alert alert-info shadow-sm border-0 border-start border-4 border-info">
        <h5 class="alert-heading"><i class="bi bi-info-circle-fill me-2"></i>راهنما</h5>
        <p class="mb-0">لیست زیر، تمام ترکیبات محصولی است که بر اساس انتخاب‌های شما ساخته شده است. لطفاً قیمت‌ها و موجودی اولیه هر انبار را بررسی و در صورت نیاز ویرایش کنید.</p>
    </div>

    <div class="card shadow-sm">
        <div class="card-body">
            <form action="variant_action_legacy.php" method="POST" id="confirmationForm">
                <input type="hidden" name="action" value="confirm_create">
                
                <!-- انتقال تگ‌ها -->
                <?php foreach($tags as $tag_id): ?>
                    <input type="hidden" name="tag_ids[]" value="<?php echo $tag_id; ?>">
                <?php endforeach; ?>

                <!-- پنل اعمال گروهی موجودی -->
                <div class="card mb-4 border-secondary bg-light">
                    <div class="card-header bg-secondary text-white">
                        <i class="bi bi-collection me-2"></i>تنظیم سریع موجودی برای همه
                    </div>
                    <div class="card-body">
                        <div class="row align-items-end g-3">
                            <div class="col-md-4">
                                <label for="bulk_primary" class="form-label fw-bold text-primary">موجودی انبار اصلی</label>
                                <input type="number" class="form-control" id="bulk_primary" placeholder="تعداد...">
                            </div>
                            
                            <?php if ($has_secondary_warehouse): ?>
                            <div class="col-md-4">
                                <label for="bulk_secondary" class="form-label fw-bold text-info">موجودی انبار پشتیبان</label>
                                <input type="number" class="form-control" id="bulk_secondary" placeholder="تعداد...">
                            </div>
                            <?php endif; ?>

                            <div class="col-md-4">
                                <button type="button" class="btn btn-dark w-100" id="apply_bulk_stock">
                                    <i class="bi bi-arrow-down-square me-2"></i>اعمال به تمام ردیف‌ها
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="table-responsive-card-wrapper">
                    <table class="table table-hover table-bordered align-middle table-responsive-card">
                        <thead class="table-light">
                            <tr class="text-center">
                                <th style="width: 40px;">
                                    <input type="checkbox" class="form-check-input" id="select_all_checkbox" checked>
                                </th>
                                <th>نام کامل (سایت / پاچین)</th>
                                <th style="min-width: 240px;">نام برلیان (حسابداری ≤۵۰)</th>
                                <th>جنسیت</th>
                                <th>رده سنی</th>
                                <th>سایز</th>
                                <th>قیمت خرید (تومان)</th>
                                <th>قیمت فروش (تومان)</th>
                                <th style="width: 150px;" class="bg-primary bg-opacity-10 text-primary">موجودی اصلی</th>
                                <?php if ($has_secondary_warehouse): ?>
                                <th style="width: 150px;" class="bg-info bg-opacity-10 text-info">موجودی پشتیبان</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($variants as $index => $variant): ?>
                                <tr>
                                    <td class="text-center" data-label="انتخاب">
                                        <input type="checkbox" 
                                               class="form-check-input variant-checkbox" 
                                               name="selected_variants[]" 
                                               value="<?php echo base64_encode(json_encode($variant)); ?>" 
                                               checked>
                                    </td>
                                    <td data-label="نام کامل">
                                        <input type="text"
                                               class="form-control form-control-sm fw-bold full-name-input"
                                               name="full_names[<?php echo $index; ?>]"
                                               value="<?php echo htmlspecialchars($variant['full_name'] ?? ''); ?>">
                                    </td>
                                    <td data-label="نام برلیان">
                                        <?php
                                        $accVal = (string)($variant['accounting_name'] ?? '');
                                        $accLen = mb_strlen($accVal, 'UTF-8');
                                        $badgeCls = $accLen >= 50 ? 'bg-danger' : ($accLen >= 43 ? 'bg-warning text-dark' : 'bg-success');
                                        ?>
                                        <div class="input-group input-group-sm">
                                            <input type="text"
                                                   class="form-control accounting-name-input"
                                                   name="accounting_names[<?php echo $index; ?>]"
                                                   maxlength="50"
                                                   value="<?php echo htmlspecialchars($accVal); ?>"
                                                   placeholder="خالی = fallback به نام کامل">
                                            <span class="input-group-text p-1"><span class="badge <?php echo $badgeCls; ?> acc-counter" dir="ltr"><?php echo $accLen; ?> / 50</span></span>
                                        </div>
                                    </td>
                                    <td class="text-center" data-label="جنسیت"><?php echo htmlspecialchars($variant['gender'] ?? '-'); ?></td>
                                    <td class="text-center" data-label="رده سنی"><?php echo htmlspecialchars($variant['age_group'] ?? '-'); ?></td>
                                    <td class="text-center" data-label="سایز"><span class="badge bg-secondary"><?php echo strtoupper(trim((string)($variant['size'] ?? ''))) === 'OS' ? 'تک‌سایز' : htmlspecialchars($variant['size']); ?></span></td>
                                    <td class="text-center" data-label="قیمت خرید"><?php echo number_format($variant['purchase_price']); ?></td>
                                    <td class="text-center" data-label="قیمت فروش"><?php echo number_format($variant['base_selling_price']); ?></td>
                                    
                                    <!-- Primary Stock -->
                                    <td class="bg-primary bg-opacity-10" data-label="موجودی اصلی">
                                        <div class="input-group input-group-sm flex-nowrap justify-content-center" style="min-width: 130px;">
                                            <button class="btn btn-outline-primary btn-minus bg-white" type="button"><i class="bi bi-dash-lg"></i></button>
                                            <input type="number" 
                                                   class="form-control text-center primary-stock-input fw-bold border-primary" 
                                                   name="initial_stock_values[<?php echo $index; ?>]" 
                                                   value="0" 
                                                   min="0">
                                            <button class="btn btn-outline-primary btn-plus bg-white" type="button"><i class="bi bi-plus-lg"></i></button>
                                        </div>
                                    </td>

                                    <!-- Secondary Stock -->
                                    <?php if ($has_secondary_warehouse): ?>
                                    <td class="bg-info bg-opacity-10" data-label="موجودی پشتیبان">
                                        <div class="input-group input-group-sm flex-nowrap justify-content-center" style="min-width: 130px;">
                                            <button class="btn btn-outline-info btn-minus bg-white" type="button"><i class="bi bi-dash-lg"></i></button>
                                            <input type="number" 
                                                   class="form-control text-center secondary-stock-input fw-bold border-info" 
                                                   name="initial_stock_secondary_values[<?php echo $index; ?>]" 
                                                   value="0" 
                                                   min="0">
                                            <button class="btn btn-outline-info btn-plus bg-white" type="button"><i class="bi bi-plus-lg"></i></button>
                                        </div>
                                    </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <hr class="my-4">

                <div class="d-flex justify-content-between align-items-center">
                    <a href="variant_form.php?action=create" class="btn btn-outline-secondary">
                        <i class="bi bi-arrow-right me-2"></i>بازگشت و اصلاح
                    </a>
                    <button type="submit" class="btn btn-success btn-lg px-5 shadow">
                        <i class="bi bi-check-lg me-2"></i>تایید نهایی و ایجاد محصولات
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const selectAllCheckbox = document.getElementById('select_all_checkbox');
    const variantCheckboxes = document.querySelectorAll('.variant-checkbox');
    
    // Bulk Apply Elements
    const btnBulkApply = document.getElementById('apply_bulk_stock');
    const inputBulkPrimary = document.getElementById('bulk_primary');
    const inputBulkSecondary = document.getElementById('bulk_secondary'); // Might be null

    // Target Inputs
    const primaryInputs = document.querySelectorAll('.primary-stock-input');
    const secondaryInputs = document.querySelectorAll('.secondary-stock-input');

    // Select All Logic
    selectAllCheckbox.addEventListener('change', function() {
        variantCheckboxes.forEach(checkbox => {
            checkbox.checked = this.checked;
        });
    });

    // --- Quantity Spinner Logic (Touch Friendly) ---
    document.addEventListener('click', function(e) {
        const btn = e.target.closest('.btn-plus, .btn-minus');
        if (!btn) return;

        const inputGroup = btn.closest('.input-group');
        const input = inputGroup.querySelector('input[type="number"]');
        if (!input) return;

        let val = parseInt(input.value) || 0;

        if (btn.classList.contains('btn-plus')) {
            val++;
        } else {
            if (val > 0) val--;
        }

        input.value = val;
        // Trigger change event manually if needed by other scripts
        input.dispatchEvent(new Event('change'));
    });

    // Bulk Apply Logic
    btnBulkApply.addEventListener('click', function() {
        const pVal = inputBulkPrimary.value;
        if (pVal !== '') {
            primaryInputs.forEach(input => {
                input.value = pVal;
                // Highlight effect
                input.classList.add('bg-warning', 'bg-opacity-25');
                setTimeout(() => input.classList.remove('bg-warning', 'bg-opacity-25'), 500);
            });
        }

        if (inputBulkSecondary) {
            const sVal = inputBulkSecondary.value;
            if (sVal !== '') {
                secondaryInputs.forEach(input => {
                    input.value = sVal;
                    // Highlight effect
                    input.classList.add('bg-warning', 'bg-opacity-25');
                    setTimeout(() => input.classList.remove('bg-warning', 'bg-opacity-25'), 500);
                });
            }
        }
    });

    // Live 50-char counter for each Berelian accounting_name row
    document.querySelectorAll('.accounting-name-input').forEach(input => {
        input.addEventListener('input', function() {
            const len = Array.from(this.value).length;
            const badge = this.closest('.input-group')?.querySelector('.acc-counter');
            if (!badge) return;
            badge.textContent = `${len} / 50`;
            badge.className = 'badge acc-counter ' + (len >= 50 ? 'bg-danger' : (len >= 43 ? 'bg-warning text-dark' : 'bg-success'));
        });
    });

    // --- AJAX Form Submission ---
    const confirmationForm = document.getElementById('confirmationForm');
    const submitBtn = confirmationForm.querySelector('button[type="submit"]');

    confirmationForm.addEventListener('submit', function(e) {
        e.preventDefault();

        // 1. UI State: Loading
        const originalBtnText = submitBtn.innerHTML;
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>در حال ایجاد محصولات...';

        // 2. Data Collection (Using FormData automatically handles checkboxes and arrays)
        const formData = new FormData(confirmationForm);
        
        // Convert FormData to JSON object for easier backend handling if needed, 
        // OR send as JSON string since variant_action_legacy.php checks for 'application/json'
        const dataObj = Object.fromEntries(formData.entries());
        
        // Handle array inputs (checkboxes, stock arrays) manually because Object.fromEntries doesn't handle multiple values for same key well
        const payload = {
            action: formData.get('action'),
            tag_ids: formData.getAll('tag_ids[]'),
            selected_variants: formData.getAll('selected_variants[]'),
            full_names: {},
            accounting_names: {},
            initial_stock_values: {},
            initial_stock_secondary_values: {}
        };

        // Manually build the indexed arrays for stock and editable names to preserve keys
        for (let [key, value] of formData.entries()) {
            if (key.startsWith('initial_stock_values[')) {
                const index = key.match(/\[(\d+)\]/)[1];
                payload.initial_stock_values[index] = value;
            }
            if (key.startsWith('initial_stock_secondary_values[')) {
                const index = key.match(/\[(\d+)\]/)[1];
                payload.initial_stock_secondary_values[index] = value;
            }
            if (key.startsWith('full_names[')) {
                const index = key.match(/\[(\d+)\]/)[1];
                payload.full_names[index] = value;
            }
            if (key.startsWith('accounting_names[')) {
                const index = key.match(/\[(\d+)\]/)[1];
                payload.accounting_names[index] = value;
            }
        }

        // 3. Send Request
        fetch('variant_action_legacy.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify(payload)
        })
        .then(response => {
            // Check HTTP status first
            if (!response.ok) {
                // If it's a 4xx or 5xx, try to parse JSON error message, otherwise throw status text
                return response.text().then(text => {
                    try {
                        const json = JSON.parse(text);
                        throw new Error(json.error || json.message || `خطای سرور: ${response.status}`);
                    } catch (e) {
                        // If response is not JSON (e.g. fatal error HTML), throw generic or raw text
                        throw new Error(`خطای ارتباط با سرور (${response.status})`);
                    }
                });
            }
            return response.json();
        })
        .then(data => {
            if (data.success) {
                // Success: Show message and redirect
                // You can replace alert with a nicer modal if available
                alert('✅ ' + (data.message || 'عملیات با موفقیت انجام شد.'));
                window.location.href = data.redirect_url || 'products.php';
            } else {
                // Logical Error from API (success: false)
                throw new Error(data.error || data.message || 'خطای ناشناخته در پردازش.');
            }
        })
        .catch(error => {
            console.error('Submission Error:', error);
            alert('❌ ' + error.message);
            
            // Revert Button State
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalHtml; // Restore original HTML (icon + text)
        })
        .finally(() => {
            if (!submitBtn.disabled) return; // If successful redirect happens, don't revert
            // If we are here, it means we caught an error and stayed on page, 
            // BUT wait, success path redirects. So only revert if we didn't redirect?
            // Actually 'finally' runs always. We handled revert in catch block.
            // But let's be safe: if window.location hasn't changed... (hard to detect)
            // It's safer to revert in catch and leave disabled in success (since page unloads).
        });
        
        // Variable to hold original HTML for restoration in catch
        var originalHtml = originalBtnText; 
    });
});
</script>

<?php require_once 'includes/footer.php'; ?>