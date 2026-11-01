<?php
/**
 * ===================================================================
 *  variant_form.php - فرم ایجاد و ویرایش محصول
 * ===================================================================
 * 
 * این فایل یک فرم پیشرفته با دو حالت اصلی برای مدیریت محصولات (SKU) فراهم می‌کند:
 * 
 * ۱. حالت ساده (پیش‌فرض):
 *    - برای ایجاد یا ویرایش یک محصول تکی یا یک بسته عمده.
 *    - تمام انتخاب‌گرها (برند، مدل، رنگ) به صورت تکی عمل می‌کنند.
 * 
 * ۲. حالت متغیر (با فعال کردن چک‌باکس):
 *    - برای ایجاد دسته‌ای محصولات بر اساس ترکیبی از رنگ‌ها و سایزها.
 *    - انتخاب‌گر رنگ به حالت چندتایی تغییر می‌کند.
 * 
 * این فرم به شدت به جاوا اسکریپت برای مدیریت حالت‌ها، نمایش مودال‌های انتخاب پیشرفته،
 * و لود کردن دینامیک مدل‌ها پس از انتخاب برند، وابسته است.
 *
 */

/**
 * ===================================================================
 *  تغییرات توسط Gemini
 * ===================================================================
 *
 *  - **مقاوم‌سازی در برابر خطا:** تمام فراخوانی‌های API که در ابتدای فایل برای دریافت
 *    داده‌های اولیه (مانند برندها، رنگ‌ها، تگ‌ها و...) انجام می‌شد، درون یک بلوک
 *    `try-catch` قرار گرفت.
 *
 *  - **مدیریت خطا:** در صورت بروز هرگونه خطا در ارتباط با API، اجرای اسکریپت متوقف
 *    نشده و یک پیام خطای واضح به کاربر نمایش داده می‌شود.
 *
 *  - **استانداردسازی:** فراخوانی‌ها برای استفاده از تابع `api_get` و پیروی از
 *    استاندارد آدرس‌دهی پروژه (شروع با `/`) اصلاح شدند.
 *
 */

$page_title = "فرم محصول (SKU)";
require_once 'includes/header.php';
require_once 'config.php';
require_once 'api_client.php';

$errors = [];
$action = $_GET['action'] ?? 'create';
$variant_sku = $_GET['sku'] ?? null;

// Default structure for the variant
$variant = [
    'sku' => '', 'ItemCode' => '', 'product_id' => '', 'size' => '', 
    'full_name' => '', 'purchase_price' => '0', 'base_selling_price' => '0', 
    'sales_type' => 'RETAIL', 'pack_size' => '1',
    'brand_id' => '', 'brand_name' => '', 'model_id' => '', 'model_name' => '', 
    'color_id' => '', 'color_name' => '', 'color_ids' => [], 'tag_ids' => [],
    'default_accounting_warehouse_id' => '', 'default_accounting_warehouse_name' => ''
];

// Initialize data arrays
$brands = [];
$colors = [];
$all_tags = [];
$accounting_warehouses = [];
$models = []; // Models are loaded via JS

try {
    // --- Fetch all necessary data for dropdowns ---
    $brands = api_get('/brands.php') ?? [];
    $colors_data = api_get('/colors.php', ['limit' => 500]);
    $colors = $colors_data['data'] ?? [];
    $all_tags = api_get('/tags.php') ?? [];
    $accounting_warehouses = api_get('/warehouses.php', ['is_linked_to_accounting' => 'true']) ?? [];

    // --- Handle Edit Mode ---
    if ($action === 'edit' && $variant_sku) {
        $page_title = "ویرایش محصول: " . htmlspecialchars($variant_sku);
        $variant_result = api_get('/variants.php', ['sku' => $variant_sku]);
        
        if (!empty($variant_result)) {
            $variant_data = $variant_result[0];
            $variant = array_merge($variant, $variant_data);
            $variant['color_ids'] = [$variant['color_id']]; // For multi-select pre-selection

            // Fetch current tags for the variant
            $current_tags = api_get('/taggables.php', ['taggable_type' => 'variant', 'taggable_id' => $variant['sku']]);
            $variant['tag_ids'] = array_column($current_tags, 'id');

        } else {
            throw new Exception("محصولی با SKU مورد نظر یافت نشد.");
        }
        echo '<style>#variable_product_switch_wrapper { display: none; }</style>';
    } else {
        $page_title = "افزودن محصول جدید";
    }

} catch (Exception $e) {
    $errors[] = "خطا در آماده‌سازی فرم: " . $e->getMessage();
}

// --- Display Session Messages ---
if (isset($_SESSION['message'])) {
    echo '<div class="alert alert-' . ($_SESSION['message_type'] ?? 'info') . ' alert-dismissible fade show" role="alert">';
    echo htmlspecialchars($_SESSION['message']);
    echo '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>';
    unset($_SESSION['message']);
    unset($_SESSION['message_type']);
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
    <input class="form-check-input" type="checkbox" role="switch" id="variable_product_switch">
    <label class="form-check-label" for="variable_product_switch"><strong>ایجاد محصول متغیر (ساخت ترکیبی از رنگ و سایز)</strong></label>
</div>

<div class="card">
    <div class="card-body">
        <form id="variant_form" action="variant_action.php" method="POST">
            <input type="hidden" name="action" value="<?php echo $action; ?>">
            <input type="hidden" name="sku" value="<?php echo htmlspecialchars($variant['sku']); ?>">
            <input type="hidden" id="brand_id" name="brand_id" value="<?php echo htmlspecialchars($variant['brand_id']); ?>">
            <input type="hidden" id="model_id" name="model_id" value="<?php echo htmlspecialchars($variant['model_id']); ?>">
            <input type="hidden" id="color_id" name="color_id" value="<?php echo htmlspecialchars($variant['color_id']); ?>">

            <div class="row">
                <div class="col-md-6">
                    <h5>اطلاعات پایه</h5><hr>
                    <div class="mb-3"><label class="form-label">برند</label><button type="button" id="brand_selector_button" class="btn btn-outline-primary selector-button" data-bs-toggle="modal" data-bs-target="#brandSelectorModal"><span id="brand_selector_text"></span></button></div>
                    <div class="mb-3"><label class="form-label">مدل</label><button type="button" id="model_selector_button" class="btn btn-outline-primary selector-button" data-bs-toggle="modal" data-bs-target="#modelSelectorModal"><span id="model_selector_text"></span></button></div>
                    
                    <div id="simple_mode_controls">
                        <div class="mb-3"><label class="form-label">رنگ</label><button type="button" id="color_selector_button_simple" class="btn btn-outline-primary selector-button" data-bs-toggle="modal" data-bs-target="#colorSelectorModal"><span id="color_selector_text_simple"></span></button></div>
                        <div class="mb-3"><label for="size" class="form-label">سایز</label><input type="text" class="form-control" id="size" name="size" placeholder="مثلا: 41" value="<?php echo htmlspecialchars($variant['size']); ?>"></div>
                    </div>

                    <div id="variable_mode_controls">
                        <div class="mb-3"><label class="form-label">رنگ‌ها</label><button type="button" class="btn btn-outline-primary w-100" data-bs-toggle="modal" data-bs-target="#colorSelectorModal"><span id="color_selector_button_text_multi"></span></button></div>
                        <div class="mb-3"><label for="sizes" class="form-label">سایزها (با کاما جدا کنید)</label><input type="text" class="form-control" id="sizes" name="sizes" placeholder="مثلا: 40,41,42"></div>
                    </div>

                    <div id="full_name_wrapper" class="mb-3"><label for="full_name" class="form-label">نام کامل محصول</label><input type="text" class="form-control" id="full_name" name="full_name" value="<?php echo htmlspecialchars($variant['full_name']); ?>" readonly></div>
                </div>

                <div class="col-md-6">
                    <h5>فروش و حسابداری</h5><hr>
                    <div class="mb-3"><label for="ItemCode">کد حسابداری</label><input type="number" class="form-control" id="ItemCode" name="ItemCode" value="<?php echo htmlspecialchars($variant['ItemCode']); ?>"></div>
                    <div id="sales_type_wrapper" class="mb-3"><label for="sales_type">نوع فروش</label><select id="sales_type" name="sales_type" class="form-select"><option value="RETAIL" <?php echo ($variant['sales_type'] == 'RETAIL') ? 'selected' : ''; ?>>تکی</option><option value="WHOLESALE" <?php echo ($variant['sales_type'] == 'WHOLESALE') ? 'selected' : ''; ?>>عمده</option></select></div>
                    <div class="mb-3"><label for="pack_size">تعداد در بسته</label><input type="number" class="form-control" id="pack_size" name="pack_size" value="<?php echo htmlspecialchars($variant['pack_size']); ?>" required></div>
                    <div class="mb-3"><label for="initial_stock">موجودی اولیه</label><input type="number" class="form-control" id="initial_stock" name="initial_stock" value="0" required></div>
                    <div class="mb-3"><label for="purchase_price">قیمت خرید</label><div class="input-group"><input type="number" class="form-control" id="purchase_price" name="purchase_price" value="<?php echo htmlspecialchars((int)$variant['purchase_price']); ?>"><span class="input-group-text">ریال</span></div></div>
                    <div class="mb-3"><label for="base_selling_price">قیمت پایه فروش</label><div class="input-group"><input type="number" class="form-control" id="base_selling_price" name="base_selling_price" value="<?php echo htmlspecialchars((int)$variant['base_selling_price']); ?>"><span class="input-group-text">ریال</span></div></div>
                    <hr><h5>همگام‌سازی حسابداری</h5>
                    <div class="mb-3">
                        <label class="form-label">انبار پیش‌فرض حسابداری <span class="text-danger">*</span></label>
                        <button type="button" id="accounting_warehouse_selector_button" class="btn btn-outline-primary selector-button" data-bs-toggle="modal" data-bs-target="#accountingWarehouseSelectorModal">
                            <span id="accounting_warehouse_selector_text"></span>
                        </button>
                        <input type="hidden" id="default_accounting_warehouse_id" name="default_accounting_warehouse_id" value="<?php echo htmlspecialchars($variant['default_accounting_warehouse_id']); ?>" required>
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
                continue; // Skip invalid items to prevent fatal errors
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

    // The 'state' object holds all client-side selections and data.
    // It's initialized with PHP for edit mode and then managed by JS.
    let state = {
        brand_id: '<?php echo $variant["brand_id"]; ?>',
        brand_name: '<?php echo $variant["brand_name"]; ?>',
        model_id: '<?php echo $variant["model_id"]; ?>',
        model_name: '<?php echo $variant["model_name"]; ?>',
        color_id: '<?php echo $variant["color_id"]; ?>',
        color_name: '<?php echo $variant["color_name"]; ?>',
        color_ids: new Set(<?php echo json_encode(array_map('strval', $variant['color_ids'])); ?>),
        tag_ids: new Set(<?php echo json_encode(array_map('strval', $variant["tag_ids"])); ?>),
        default_accounting_warehouse_id: '<?php echo $variant["default_accounting_warehouse_id"]; ?>',
        default_accounting_warehouse_name: '<?php echo $variant["default_accounting_warehouse_name"]; ?>',
    };

    // --- ELEMENT REFERENCES ---
    const form = document.getElementById('variant_form');
    const variableSwitch = document.getElementById('variable_product_switch');
    const simpleControls = document.getElementById('simple_mode_controls');
    const variableControls = document.getElementById('variable_mode_controls');
    const fullNameWrapper = document.getElementById('full_name_wrapper');

    /**
     * Generic function to set up a modal selector.
     * Handles search, selection confirmation, and state updates.
     * @param {object} config - Configuration for the modal.
     */
    function setupModal(config) {
        const modal = document.getElementById(config.modalId);
        if (!modal) return;

        // Search functionality within the modal
        modal.querySelector('.modal-search-input').addEventListener('input', function() {
            const searchTerm = this.value.toLowerCase();
            modal.querySelectorAll('.item-swatch-wrapper').forEach(wrapper => {
                wrapper.classList.toggle('hidden', !wrapper.textContent.toLowerCase().includes(searchTerm));
            });
        });

                                // Handles the 'Confirm' button click
                                modal.querySelector('.modal-confirm-btn').addEventListener('click', () => {
                                    const selected = Array.from(modal.querySelectorAll('.btn-check:checked'));            // The `isMulti` function determines if the modal is in single or multi-select mode.
            if (config.isMulti()) {
                const stateSet = state[config.stateKey];
                stateSet.clear();
                selected.forEach(el => stateSet.add(el.value));
            } else { // Single select mode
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

    /**
     * Updates all UI elements based on the current 'state' object.
     * This function keeps the UI in sync with the data.
     */
    function updateUI() {
        // Update hidden input values that will be submitted with the form
        document.getElementById('brand_id').value = state.brand_id;
        document.getElementById('model_id').value = state.model_id;
        document.getElementById('color_id').value = state.color_id;
        document.getElementById('default_accounting_warehouse_id').value = state.default_accounting_warehouse_id;

        // Update text on selector buttons
        document.getElementById('brand_selector_text').textContent = state.brand_name || 'انتخاب برند...';
        document.getElementById('model_selector_text').textContent = state.model_name || 'انتخاب مدل...';
        document.getElementById('model_selector_button').disabled = !state.brand_id;

        // Update color button text (for simple mode)
        if (state.color_id && !state.color_name) { // If we have an ID but not a name (e.g., on page load in edit mode)
             const colorOption = document.querySelector(`#item_colorSelectorModal_${state.color_id}`);
             if(colorOption) state.color_name = colorOption.nextElementSibling.textContent.trim();
        }
        document.getElementById('color_selector_text_simple').textContent = state.color_name || 'انتخاب رنگ...';
        
        // Update color button text (for variable mode)
        document.getElementById('color_selector_button_text_multi').textContent = state.color_ids.size > 0 ? `${state.color_ids.size} رنگ انتخاب شده` : 'انتخاب رنگ‌ها...';

        // Update tags button text
        document.getElementById('tag_selector_button_text').textContent = state.tag_ids.size > 0 ? `${state.tag_ids.size} تگ انتخاب شده` : 'انتخاب تگ‌ها...';

        // Update accounting warehouse button text
        if (state.default_accounting_warehouse_id && !state.default_accounting_warehouse_name) {
            const warehouseOption = document.querySelector(`#item_accountingWarehouseSelectorModal_${state.default_accounting_warehouse_id}`);
            if(warehouseOption) state.default_accounting_warehouse_name = warehouseOption.nextElementSibling.textContent.trim();
        }
        document.getElementById('accounting_warehouse_selector_text').textContent = state.default_accounting_warehouse_name || 'انتخاب انبار...';
    }

    /**
     * Automatically generates the full product name based on selected brand, model, color, and size.
     * This is primarily for simple product mode.
     */
    function updateFullName() {
        if (variableSwitch.checked || action === 'edit') return;

        const sizeInput = document.getElementById('size');
        const sizeValue = sizeInput ? sizeInput.value.trim() : '';

        const nameParts = [state.brand_name, state.model_name, state.color_name, sizeValue].filter(part => part && part.trim() !== '...');
        document.getElementById('full_name').value = nameParts.join(' ');
    }

    // Event listeners to trigger full name updates
    document.body.addEventListener('click', () => setTimeout(updateFullName, 0));
    document.body.addEventListener('input', updateFullName);

    /**
     * Fetches models from the API for a given brand and populates the model selector modal.
     * @param {string} brandId - The ID of the selected brand.
     */
    function fetchModels(brandId) {
        const modelModalBody = document.querySelector('#modelSelectorModal_body');
        modelModalBody.innerHTML = '<div class="text-center">در حال بارگذاری...</div>';
        if (!brandId) {
            modelModalBody.innerHTML = '<div class="text-center text-muted">ابتدا یک برند انتخاب کنید.</div>';
            return;
        }
        fetch(`${apiBaseUrl}/models.php?brand_id=${brandId}`, {
            headers: {
                'X-Api-Key': apiKey
            }
        })
            .then(res => res.ok ? res.json() : Promise.reject('Failed to load'))
            .then(models => {
                modelModalBody.innerHTML = '';
                if (Array.isArray(models) && models.length > 0) {
                    models.forEach(model => {
                        modelModalBody.innerHTML += `<div class="item-swatch-wrapper"><input type="radio" class="btn-check" id="item_modelSelectorModal_${model.id}" value="${model.id}" name="modelSelectorModal_modal" autocomplete="off"><label class="btn btn-outline-secondary item-swatch" for="item_modelSelectorModal_${model.id}">${model.name}</label></div>`;
                    });
                } else {
                    modelModalBody.innerHTML = '<div class="text-center text-muted">مدلی برای این برند یافت نشد.</div>';
                }
            })
            .catch(err => modelModalBody.innerHTML = '<div class="text-center text-danger">خطا در دریافت مدل‌ها</div>');
    }

    /**
     * Toggles the form between simple and variable product creation modes.
     * @param {boolean} isVariable - True if variable mode is active.
     */
    function toggleMode(isVariable) {
        simpleControls.style.display = isVariable ? 'none' : 'block';
        variableControls.style.display = isVariable ? 'block' : 'none';
        fullNameWrapper.style.display = isVariable ? 'none' : 'block';
        
        // Enable/disable controls to ensure only visible fields are submitted
        document.querySelectorAll('#simple_mode_controls input, #simple_mode_controls button').forEach(el => el.disabled = isVariable);
        document.querySelectorAll('#variable_mode_controls input, #variable_mode_controls button').forEach(el => el.disabled = !isVariable);
        
        document.getElementById('color_id').disabled = isVariable;
        document.getElementById('size').required = !isVariable;
        document.getElementById('sizes').required = isVariable;
    }
    
    /**
     * Dynamically creates hidden input fields for colors and tags before form submission.
     * This ensures that the selected IDs are sent to the server.
     */
    form.addEventListener('submit', function(e) {
        // Ensure hidden fields are updated from state before submission
        document.getElementById('brand_id').value = state.brand_id;
        document.getElementById('model_id').value = state.model_id;
        document.getElementById('color_id').value = state.color_id;
        document.getElementById('full_name').value = document.getElementById('full_name').value; // Ensure full_name is current

        // Client-side validation for default_accounting_warehouse_id
        if (!state.default_accounting_warehouse_id) {
            e.preventDefault(); // Prevent form submission
            alert('لطفاً انبار پیش‌فرض حسابداری را انتخاب کنید.');
            // Optionally, highlight the button or modal trigger
            document.getElementById('accounting_warehouse_selector_button').focus();
            return;
        }

        const hiddenContainer = form.querySelector('#hidden_form_inputs') || document.createElement('div');
        hiddenContainer.id = 'hidden_form_inputs';
        hiddenContainer.innerHTML = ''; // Clear previous values

        // Add color_ids[] if in variable mode
        if (variableSwitch.checked) {
            state.color_ids.forEach(id => {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'color_ids[]';
                input.value = id;
                hiddenContainer.appendChild(input);
            });
        }
        // Always add tag_ids[]
        state.tag_ids.forEach(id => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'tag_ids[]';
            input.value = id;
            hiddenContainer.appendChild(input);
        });
        form.appendChild(hiddenContainer);
    });

    // --- INITIALIZATION ---

    // Setup all the modals with their specific configurations
    setupModal({ 
        modalId: 'brandSelectorModal', 
        idKey: 'brand_id', 
        nameKey: 'brand_name', 
        isMulti: () => false, 
        onConfirm: () => {
            // If brand is changed, reset the model selection
            if(state.brand_id !== document.getElementById('brand_id').value) {
                state.model_id = ''; state.model_name = '';
            }
            fetchModels(state.brand_id);
        }
    });
    setupModal({ modalId: 'modelSelectorModal', idKey: 'model_id', nameKey: 'model_name', isMulti: () => false });
    setupModal({ 
        modalId: 'colorSelectorModal', 
        stateKey: 'color_ids', 
        idKey: 'color_id', 
        nameKey: 'color_name', 
        isMulti: () => variableSwitch.checked // Dynamically check mode
    });
    setupModal({ modalId: 'tagSelectorModal', stateKey: 'tag_ids', isMulti: () => true });

    setupModal({ 
        modalId: 'accountingWarehouseSelectorModal', 
        idKey: 'default_accounting_warehouse_id', 
        nameKey: 'default_accounting_warehouse_name', 
        isMulti: () => false 
    });

    // Add listener to the main switch
    variableSwitch.addEventListener('change', (e) => toggleMode(e.target.checked));

    // On page load, if in edit mode, fetch the relevant models
    if (action === 'edit') {
        fetchModels(state.brand_id);
    }
    
    // Set the initial state of the form controls
    toggleMode(variableSwitch.checked);
    updateUI();
});
</script>

<?php require_once 'includes/footer.php'; ?>
