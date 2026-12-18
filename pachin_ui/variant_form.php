<?php
/**
 * ===================================================================
 *  variant_form.php - فرم ایجاد و ویرایش محصول (نسخه اصلاح شده)
 * ===================================================================
 * 
 * این فایل فرم ایجاد و ویرایش محصول را با منطق ترکیبی جدید مدیریت می‌کند.
 * 
 * - **پیش‌فرض روی حالت متغیر:** فرم به صورت پیش‌فرض برای ایجاد محصول متغیر باز می‌شود.
 * - **منطق هوشمند ارسال:**
 *   - در حالت "محصول متغیر"، فرم به صورت عادی (POST) ارسال می‌شود تا کاربر به صفحه تایید هدایت شود.
 *   - در حالت "محصول ساده"، فرم با استفاده از AJAX ارسال شده و نتیجه با پاپ‌آپ (Toast) نمایش داده می‌شود.
 * - **رفع خطاها:** با مقداردهی اولیه تمام متغیرها، خطاهای PHP در حالت ایجاد محصول جدید به طور کامل رفع شده است.
 *
 */

$page_title = "فرم محصول (SKU)";
require_once 'includes/header.php';
require_once 'config.php';
require_once 'api_client.php';

// 1. مقداردهی اولیه متغیرها برای جلوگیری از خطا
$errors = [];
$variant = null;
$brands = [];
$colors = [];
$all_tags = [];
$accounting_warehouses = [];
$models = []; // مدل‌ها به صورت دینامیک با جاوا اسکریپت بارگذاری می‌شوند

$action = $_GET['action'] ?? 'create';
$variant_sku = $_GET['sku'] ?? null;

// 2. دریافت داده‌های اولیه از API
try {
    $brands = api_get('/brands.php') ?? [];
    $colors_data = api_get('/colors.php', ['limit' => 500]);
    $colors = $colors_data['data'] ?? [];
    $all_tags = api_get('/tags.php') ?? [];
    $accounting_warehouses = api_get('/warehouses.php', ['is_linked_to_accounting' => 'true']) ?? [];

    // 3. مدیریت حالت ویرایش
    if ($action === 'edit' && $variant_sku) {
        $page_title = "ویرایش محصول: " . htmlspecialchars($variant_sku);
        $variant_data = api_get('/variants.php', ['sku' => $variant_sku]);
        
        if (!empty($variant_data)) {
            $variant = $variant_data; // Directly use the associative array
            // Fetch current tags for the variant
            $current_tags = api_get('/taggables.php', ['taggable_type' => 'variant', 'taggable_id' => $variant['sku']]);
            $variant['tag_ids'] = array_column($current_tags, 'id');
        } else {
            throw new Exception("محصولی با SKU مورد نظر یافت نشد.");
        }
        // Hide the variable product switch in edit mode
        echo '<style>#variable_product_switch_wrapper { display: none; }</style>';
    } else {
        $page_title = "افزودن محصول جدید";
    }

} catch (Exception $e) {
    $errors[] = "خطا در آماده‌سازی فرم: " . $e->getMessage();
}

// 4. تنظیم مقادیر پیش‌فرض برای حالت ایجاد
if ($action === 'create') {
    $variant = [
        'sku' => '', 'ItemCode' => '', 'product_id' => '', 'size' => '', 
        'full_name' => '', 'purchase_price' => '0', 'base_selling_price' => '0', 
        'sales_type' => 'RETAIL', 'pack_size' => '1',
        'brand_id' => '', 'brand_name' => '', 'model_id' => '', 'model_name' => '', 
        'color_id' => '', 'color_name' => '', 'tag_ids' => [],
        'default_accounting_warehouse_id' => '', 'default_accounting_warehouse_name' => ''
    ];
}
?>

<style>
    .selector-button{text-align:right!important;justify-content:space-between;display:flex!important;align-items:center}.item-swatch-wrapper{display:inline-block;transition:opacity .3s ease,transform .2s ease}.item-swatch{margin:4px;border-radius:20px;font-size:.9rem;transition:all .2s ease-in-out;border-width:1px}.item-swatch-wrapper.hidden{transform:scale(.5);opacity:0;width:0;margin:0;pointer-events:none}.btn-check:checked+.item-swatch{background-color:#0d6efd;color:#fff;border-color:#0d6efd;transform:scale(1.05);box-shadow:0 4px 12px rgba(13,110,253,.3)}.modal-header .form-control{flex-grow:1}
</style>

<h1 class="mb-4"><?php echo $page_title; ?></h1>

<?php
if (!empty($errors)) {
    echo '<div class="alert alert-danger"><strong><i class="bi bi-exclamation-triangle-fill"></i> بروز خطا:</strong><ul>';
    foreach ($errors as $error) {
        echo '<li>' . htmlspecialchars($error) . '</li>';
    }
    echo '</ul></div>';
}
?>

<div id="variable_product_switch_wrapper" class="form-check form-switch mb-3 p-3 ps-4 border rounded bg-light">
    <input class="form-check-input" type="checkbox" role="switch" id="variable_product_switch" checked>
    <label class="form-check-label" for="variable_product_switch"><strong>ایجاد محصول متغیر (ساخت ترکیبی از رنگ و سایز)</strong></label>
</div>

<div class="card">
    <div class="card-body">
        <form id="variant_form" action="variant_action.php" method="POST">
            <input type="hidden" name="action" value="<?php echo $action; ?>">
            <input type="hidden" name="sku" value="<?php echo htmlspecialchars($variant['sku'] ?? ''); ?>">
            <input type="hidden" id="brand_id" name="brand_id" value="<?php echo htmlspecialchars($variant['brand_id'] ?? ''); ?>">
            <input type="hidden" id="model_id" name="model_id" value="<?php echo htmlspecialchars($variant['model_id'] ?? ''); ?>">
            <input type="hidden" id="color_id" name="color_id" value="<?php echo htmlspecialchars($variant['color_id'] ?? ''); ?>">

            <div class="row">
                <div class="col-md-6">
                    <h5>اطلاعات پایه</h5><hr>
                    <div class="mb-3"><label class="form-label fw-bold">۱. برند</label><button type="button" id="brand_selector_button" class="btn btn-outline-primary selector-button" data-bs-toggle="modal" data-bs-target="#brandSelectorModal"><span id="brand_selector_text"></span></button></div>
                    <div class="mb-3"><label class="form-label fw-bold">۲. مدل</label><button type="button" id="model_selector_button" class="btn btn-outline-primary selector-button" data-bs-toggle="modal" data-bs-target="#modelSelectorModal"><span id="model_selector_text"></span></button></div>
                    
                    <div id="simple_mode_controls">
                        <div class="mb-3"><label class="form-label fw-bold">۳. رنگ</label><button type="button" id="color_selector_button_simple" class="btn btn-outline-primary selector-button" data-bs-toggle="modal" data-bs-target="#colorSelectorModal"><span id="color_selector_text_simple"></span></button></div>
                        <div class="mb-3"><label for="size" class="form-label fw-bold">۴. سایز</label><input type="text" class="form-control" id="size" name="size" placeholder="مثلا: 41" value="<?php echo htmlspecialchars($variant['size'] ?? ''); ?>"></div>
                    </div>

                    <div id="variable_mode_controls">
                        <div class="mb-3"><label class="form-label fw-bold">۳. رنگ‌ها</label><button type="button" class="btn btn-outline-primary w-100" data-bs-toggle="modal" data-bs-target="#colorSelectorModal"><span id="color_selector_button_text_multi"></span></button></div>
                        <div class="mb-3"><label for="sizes" class="form-label fw-bold">۴. سایزها (جداشده با ستاره * ، نقطه . ، کاما یا فاصله)</label><input type="text" class="form-control" id="sizes" name="sizes" placeholder="مثلا: 40*41*42 یا 40.41.42 یا 40,41,42 یا 40 41 42"></div>
                    </div>

                    <div id="full_name_wrapper" class="mb-3"><label for="full_name" class="form-label">نام کامل محصول</label><input type="text" class="form-control" id="full_name" name="full_name" value="<?php echo htmlspecialchars($variant['full_name'] ?? ''); ?>" readonly></div>
                </div>

                <div class="col-md-6">
                    <h5>فروش و حسابداری</h5><hr>
                    <div class="mb-3"><label for="ItemCode">کد حسابداری</label><input type="number" class="form-control" id="ItemCode" name="ItemCode" value="<?php echo htmlspecialchars($variant['ItemCode'] ?? ''); ?>"></div>
                    <div id="sales_type_wrapper" class="mb-3"><label for="sales_type">نوع فروش</label><select id="sales_type" name="sales_type" class="form-select"><option value="RETAIL" <?php echo (($variant['sales_type'] ?? 'RETAIL') == 'RETAIL') ? 'selected' : ''; ?>>تکی</option><option value="WHOLESALE" <?php echo (($variant['sales_type'] ?? '') == 'WHOLESALE') ? 'selected' : ''; ?>>عمده</option></select></div>
                    <div class="mb-3"><label for="pack_size">تعداد در بسته</label><input type="number" class="form-control" id="pack_size" name="pack_size" value="<?php echo htmlspecialchars($variant['pack_size'] ?? '1'); ?>" required></div>
                    <div class="mb-3"><label for="initial_stock">موجودی اولیه</label><input type="number" class="form-control" id="initial_stock" name="initial_stock" value="0" required></div>
                    <div class="mb-3"><label for="purchase_price">قیمت خرید</label><div class="input-group"><input type="number" class="form-control" id="purchase_price" name="purchase_price" value="<?php echo htmlspecialchars((int)($variant['purchase_price'] ?? 0)); ?>"><span class="input-group-text">ریال</span></div></div>
                    <div class="mb-3"><label for="base_selling_price">قیمت پایه فروش</label><div class="input-group"><input type="number" class="form-control" id="base_selling_price" name="base_selling_price" value="<?php echo htmlspecialchars((int)($variant['base_selling_price'] ?? 0)); ?>"><span class="input-group-text">ریال</span></div></div>
                    <hr><h5>همگام‌سازی حسابداری</h5>
                    <div class="mb-3">
                        <label class="form-label">انبار پیش‌فرض حسابداری <span class="text-danger">*</span></label>
                        <button type="button" id="accounting_warehouse_selector_button" class="btn btn-outline-primary selector-button" data-bs-toggle="modal" data-bs-target="#accountingWarehouseSelectorModal">
                            <span id="accounting_warehouse_selector_text"></span>
                        </button>
                        <input type="hidden" id="default_accounting_warehouse_id" name="default_accounting_warehouse_id" value="<?php echo htmlspecialchars($variant['default_accounting_warehouse_id'] ?? ''); ?>" required>
                    </div>
                    <hr><h5>مدیریت تگ‌ها</h5>
                    <div class="mb-3"><label class="form-label">تگ‌ها</label><button type="button" class="btn btn-outline-secondary selector-button" data-bs-toggle="modal" data-bs-target="#tagSelectorModal"><span id="tag_selector_button_text"></span></button></div>
                </div>
            </div>
            <hr>
            <button type="submit" class="btn btn-primary">ذخیره محصول</button>
            <a href="products.php" class="btn btn-secondary">انصراف</a>
        </form>
    </div>
</div>

<!-- Modals -->
<?php
function render_modal($id, $title, $items, $name_field, $id_field, $is_multi_select = false) {
    echo sprintf('<div class="modal fade" id="%s" tabindex="-1" aria-hidden="true">', $id);
    echo '<div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">';
    echo sprintf('<div class="modal-header"><h5 class="modal-title">%s</h5><input type="search" class="form-control ms-3 modal-search-input" placeholder="جستجو..."></div>', $title);
    echo sprintf('<div class="modal-body" id="%s_body">', $id);
    if (!empty($items)) {
        foreach ($items as $item) {
            if (!is_array($item) || !isset($item[$id_field]) || !isset($item[$name_field])) {
                continue;
            }
            $item_id = $item[$id_field];
            $item_name = htmlspecialchars($item[$name_field]);
            $input_type = $is_multi_select ? 'checkbox' : 'radio';
            $input_name = $id . '_modal';
            echo sprintf('<div class="item-swatch-wrapper"><input type="%s" class="btn-check" id="item_%s_%s" value="%s" name="%s" autocomplete="off"><label class="btn btn-outline-secondary item-swatch" for="item_%s_%s">%s</label></div>',
                $input_type, $id, $item_id, $item_id, $input_name, $id, $item_id, $item_name
            );
        }
    }
    echo '</div>';
    echo '<div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button><button type="button" class="btn btn-primary modal-confirm-btn" data-bs-dismiss="modal">تایید</button></div>';
    echo '</div></div></div>';
}

render_modal('brandSelectorModal', 'انتخاب برند', $brands, 'name', 'id');
render_modal('modelSelectorModal', 'انتخاب مدل', [], 'name', 'id');
render_modal('colorSelectorModal', 'انتخاب رنگ', $colors, 'name', 'id', true);
render_modal('tagSelectorModal', 'انتخاب تگ', $all_tags, 'name', 'id', true);
render_modal('accountingWarehouseSelectorModal', 'انتخاب انبار حسابداری', $accounting_warehouses, 'name', 'id');
?>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // --- CONFIG & INITIAL STATE ---
    const apiBaseUrl = '<?php echo API_BASE_URL; ?>';
    const apiKey = '<?php echo UI_API_KEY; ?>';
    const action = '<?php echo $action; ?>';

    let state = {
        brand_id: '<?php echo $variant["brand_id"] ?? ""; ?>',
        brand_name: '<?php echo $variant["brand_name"] ?? ""; ?>',
        model_id: '<?php echo $variant["model_id"] ?? ""; ?>',
        model_name: '<?php echo $variant["model_name"] ?? ""; ?>',
        color_id: '<?php echo $variant["color_id"] ?? ""; ?>',
        color_name: '<?php echo $variant["color_name"] ?? ""; ?>',
        color_ids: new Set(<?php echo json_encode(array_map('strval', $variant['color_ids'] ?? [])); ?>),
        tag_ids: new Set(<?php echo json_encode(array_map('strval', $variant["tag_ids"] ?? [])); ?>),
        default_accounting_warehouse_id: '<?php echo $variant["default_accounting_warehouse_id"] ?? ""; ?>',
        default_accounting_warehouse_name: '<?php echo $variant["default_accounting_warehouse_name"] ?? ""; ?>',
    };

    // --- ELEMENT REFERENCES ---
    const form = document.getElementById('variant_form');
    const variableSwitch = document.getElementById('variable_product_switch');
    const simpleControls = document.getElementById('simple_mode_controls');
    const variableControls = document.getElementById('variable_mode_controls');
    const fullNameWrapper = document.getElementById('full_name_wrapper');

    function setupModal(config) {
        const modal = document.getElementById(config.modalId);
        if (!modal) return;

        modal.querySelector('.modal-search-input').addEventListener('input', function() {
            const searchTerm = this.value.toLowerCase();
            modal.querySelectorAll('.item-swatch-wrapper').forEach(wrapper => {
                wrapper.classList.toggle('hidden', !wrapper.textContent.toLowerCase().includes(searchTerm));
            });
        });

        modal.querySelector('.modal-confirm-btn').addEventListener('click', () => {
            const selected = Array.from(modal.querySelectorAll('.btn-check:checked'));
            const isMulti = config.isMulti();

            if (isMulti) {
                const stateSet = state[config.stateKey];
                stateSet.clear();
                selected.forEach(el => stateSet.add(el.value));
            } else {
                if (selected.length > 0) {
                    state[config.idKey] = selected[0].value;
                    state[config.nameKey] = selected[0].nextElementSibling.textContent.trim();
                } else {
                    state[config.idKey] = '';
                    state[config.nameKey] = '';
                }
            }
            updateUI();
            if (config.onConfirm) config.onConfirm();
        });
    }

    function updateUI() {
        document.getElementById('brand_id').value = state.brand_id;
        document.getElementById('model_id').value = state.model_id;
        document.getElementById('color_id').value = state.color_id;
        document.getElementById('default_accounting_warehouse_id').value = state.default_accounting_warehouse_id;

        document.getElementById('brand_selector_text').textContent = state.brand_name || 'انتخاب برند...';
        document.getElementById('model_selector_text').textContent = state.model_name || 'انتخاب مدل...';
        document.getElementById('model_selector_button').disabled = !state.brand_id;

        if (state.color_id && !state.color_name) {
             const colorOption = document.querySelector(`#item_colorSelectorModal_${state.color_id}`);
             if(colorOption) state.color_name = colorOption.nextElementSibling.textContent.trim();
        }
        document.getElementById('color_selector_text_simple').textContent = state.color_name || 'انتخاب رنگ...';
        
        document.getElementById('color_selector_button_text_multi').textContent = state.color_ids.size > 0 ? `${state.color_ids.size} رنگ انتخاب شده` : 'انتخاب رنگ‌ها...';
        document.getElementById('tag_selector_button_text').textContent = state.tag_ids.size > 0 ? `${state.tag_ids.size} تگ انتخاب شده` : 'انتخاب تگ‌ها...';

        if (state.default_accounting_warehouse_id && !state.default_accounting_warehouse_name) {
            const warehouseOption = document.querySelector(`#item_accountingWarehouseSelectorModal_${state.default_accounting_warehouse_id}`);
            if(warehouseOption) state.default_accounting_warehouse_name = warehouseOption.nextElementSibling.textContent.trim();
        }
        document.getElementById('accounting_warehouse_selector_text').textContent = state.default_accounting_warehouse_name || 'انتخاب انبار...';
        
        // Pre-check selected items in modals
        document.querySelectorAll(`#brandSelectorModal .btn-check`).forEach(el => el.checked = (el.value === state.brand_id));
        document.querySelectorAll(`#colorSelectorModal .btn-check`).forEach(el => el.checked = state.color_ids.has(el.value) || el.value === state.color_id);
        document.querySelectorAll(`#tagSelectorModal .btn-check`).forEach(el => el.checked = state.tag_ids.has(el.value));
        document.querySelectorAll(`#accountingWarehouseSelectorModal .btn-check`).forEach(el => el.checked = (el.value === state.default_accounting_warehouse_id));

        updateFullName();
    }

    function updateFullName() {
        if (variableSwitch.checked || action === 'edit') return;
        const sizeInput = document.getElementById('size');
        const sizeValue = sizeInput ? sizeInput.value.trim() : '';
        const nameParts = [state.brand_name, state.model_name, state.color_name, sizeValue].filter(part => part && part.trim() !== '...');
        document.getElementById('full_name').value = nameParts.join(' ');
    }

    document.body.addEventListener('click', () => setTimeout(updateFullName, 100));
    document.body.addEventListener('input', updateFullName);

    function fetchModels(brandId) {
        const modelModalBody = document.querySelector('#modelSelectorModal_body');
        modelModalBody.innerHTML = '<div class="text-center">در حال بارگذاری...</div>';
        if (!brandId) {
            modelModalBody.innerHTML = '<div class="text-center text-muted">ابتدا یک برند انتخاب کنید.</div>';
            return;
        }
        fetch(`${apiBaseUrl}/models.php?brand_id=${brandId}`, { headers: { 'X-Api-Key': apiKey } })
            .then(res => res.ok ? res.json() : Promise.reject('Failed to load'))
            .then(models => {
                modelModalBody.innerHTML = '';
                if (Array.isArray(models) && models.length > 0) {
                    models.forEach(model => {
                        const isChecked = model.id == state.model_id ? 'checked' : '';
                        modelModalBody.innerHTML += `<div class="item-swatch-wrapper"><input type="radio" class="btn-check" id="item_modelSelectorModal_${model.id}" value="${model.id}" name="modelSelectorModal_modal" ${isChecked} autocomplete="off"><label class="btn btn-outline-secondary item-swatch" for="item_modelSelectorModal_${model.id}">${model.name}</label></div>`;
                    });
                } else {
                    modelModalBody.innerHTML = '<div class="text-center text-muted">مدلی برای این برند یافت نشد.</div>';
                }
            })
            .catch(err => modelModalBody.innerHTML = '<div class="text-center text-danger">خطا در دریافت مدل‌ها</div>');
    }

    function toggleMode(isVariable) {
        simpleControls.style.display = isVariable ? 'none' : 'block';
        variableControls.style.display = isVariable ? 'block' : 'none';
        fullNameWrapper.style.display = isVariable ? 'none' : 'block';
        
        document.querySelectorAll('#simple_mode_controls input, #simple_mode_controls button').forEach(el => el.disabled = isVariable);
        document.querySelectorAll('#variable_mode_controls input, #variable_mode_controls button').forEach(el => el.disabled = !isVariable);
        
        document.getElementById('color_id').disabled = isVariable;
        document.getElementById('size').required = !isVariable;
        document.getElementById('sizes').required = isVariable;
    }
    
    form.addEventListener('submit', async function(e) {
        e.preventDefault();

        // Prepare data object
        const formData = new FormData(form);
        const plainFormData = Object.fromEntries(formData.entries());
        
        // Add complex state data
        plainFormData['tag_ids'] = Array.from(state.tag_ids);
        
        if (variableSwitch.checked) {
             plainFormData['color_ids'] = Array.from(state.color_ids);
             // 'sizes' is already in formData from the input
        }

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-Api-Key': apiKey },
                body: JSON.stringify(plainFormData)
            });

            const result = await response.json();

            if (response.ok && result.success) {
                showToast(result.message, 'success');
                // Redirect after a short delay to let the user see the toast
                setTimeout(() => { 
                    if(result.redirect_url) {
                         window.location.href = result.redirect_url;
                    } else {
                         window.location.href = 'products.php'; 
                    }
                }, 2000);
            } else {
                showToast(result.error || 'خطای نامشخص در سرور.', 'danger');
            }
        } catch (error) {
            showToast('خطا در ارتباط با سرور: ' + error.message, 'danger');
        }
    });

    function showToast(message, type = 'info') {
        const toastContainer = document.getElementById('toastContainer');
        if (!toastContainer) return;
        const toastId = 'toast-' + Date.now();
        const toastHtml = `
            <div id="${toastId}" class="toast align-items-center text-white bg-${type} border-0" role="alert" aria-live="assertive" aria-atomic="true">
                <div class="d-flex">
                    <div class="toast-body">${message}</div>
                    <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
                </div>
            </div>`;
        toastContainer.insertAdjacentHTML('beforeend', toastHtml);
        const toastEl = document.getElementById(toastId);
        const toast = new bootstrap.Toast(toastEl);
        toast.show();
        toastEl.addEventListener('hidden.bs.toast', () => toastEl.remove());
    }

    // --- INITIALIZATION ---
    setupModal({ modalId: 'brandSelectorModal', idKey: 'brand_id', nameKey: 'brand_name', isMulti: () => false, onConfirm: () => {
        if(state.brand_id !== document.getElementById('brand_id').value) { state.model_id = ''; state.model_name = ''; }
        fetchModels(state.brand_id);
    }});
    setupModal({ modalId: 'modelSelectorModal', idKey: 'model_id', nameKey: 'model_name', isMulti: () => false });
    setupModal({ modalId: 'colorSelectorModal', stateKey: 'color_ids', idKey: 'color_id', nameKey: 'color_name', isMulti: () => variableSwitch.checked });
    setupModal({ modalId: 'tagSelectorModal', stateKey: 'tag_ids', isMulti: () => true });
    setupModal({ modalId: 'accountingWarehouseSelectorModal', idKey: 'default_accounting_warehouse_id', nameKey: 'default_accounting_warehouse_name', isMulti: () => false });

    variableSwitch.addEventListener('change', (e) => toggleMode(e.target.checked));

    if (action === 'edit') {
        fetchModels(state.brand_id);
    }
    
    toggleMode(variableSwitch.checked);
    updateUI();
});
</script>

<?php require_once 'includes/footer.php'; ?>
