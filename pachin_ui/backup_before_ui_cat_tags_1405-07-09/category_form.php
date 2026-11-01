<?php
$page_title = "فرم دسته‌بندی";
require_once 'includes/header.php';

$action = $_GET['action'] ?? 'create';
$category_id = $_GET['id'] ?? null;

$category = ['id' => '', 'name' => '', 'sku_format_rule' => ''];

if ($action === 'edit' && $category_id) {
    $page_title = "ویرایش دسته‌بندی";
    $result = call_api('GET', '/categories.php?id=' . $category_id);
    if ($result['status_code'] == 200 && !empty($result['body'])) {
        $category = $result['body'];
    }
} else {
    $page_title = "افزودن دسته‌بندی جدید";
}
?>

<h1 class="mb-4"><?php echo $page_title; ?></h1>

<div class="card">
    <div class="card-body">
        <form action="category_action.php" method="POST">
            <input type="hidden" name="action" value="<?php echo $action; ?>">
            <?php if ($category_id): ?>
                <input type="hidden" name="id" value="<?php echo $category_id; ?>">
            <?php endif; ?>

            <div class="mb-3">
                <label for="name" class="form-label">نام دسته‌بندی</label>
                <input type="text" class="form-control" id="name" name="name" value="<?php echo htmlspecialchars($category['name']); ?>" required>
            </div>

            <div class="mb-3">
                <label class="form-label">قانون ساخت SKU</label>
                
                <!-- این فیلد فقط برای نمایش به کاربر است -->
                <input type="text" id="sku_template_display" class="form-control mb-2" dir="ltr">
                
                <!-- این فیلد مخفی، مقدار نهایی JSON را برای ارسال نگه می‌دارد -->
                <input type="hidden" name="sku_format_rule" id="sku_format_rule_hidden">

                <div class="form-text mb-2">
                    برای ساخت الگو، در کادر بالا کلیک کرده و از دکمه‌های زیر استفاده کنید. می‌توانید از `-` یا `_` به عنوان جداکننده استفاده کنید.
                </div>

                <!-- دکمه‌های سازنده الگو -->
                <div class="btn-group" role="group">
                    <button type="button" class="btn btn-outline-secondary btn-sm sku-tag-btn" data-tag="{brand_code}">کد برند</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm sku-tag-btn" data-tag="{model_code}">کد مدل</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm sku-tag-btn" data-tag="{color_code}">کد رنگ</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm sku-tag-btn" data-tag="{size}">سایز</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm sku-tag-btn" data-tag="{product_id}">شناسه محصول</button>
                </div>
                    <button type="button" class="btn btn-outline-secondary btn-sm sku-tag-btn" data-tag="{product_id}">شناسه محصول</button>
                </div>
            </div>

            <!-- Shipping Matrix Config -->
            <div class="card mb-4 border-info">
                <div class="card-header bg-info text-white">
                    <i class="bi bi-truck me-2"></i> ماتریس هزینه ارسال (اختیاری)
                </div>
                <div class="card-body">
                    <p class="form-text">در این قسمت می‌توانید تعیین کنید که ارسال کارتن‌های این دسته‌بندی بر اساس تعداد یا سایز کارتن چقدر هزینه دارد. مثلاً: کارتن ۶۰ تایی = ۱۵۰,۰۰۰ تومان.</p>
                    <input type="hidden" name="shipping_matrix" id="shipping_matrix_hidden">
                    
                    <div id="shipping_matrix_container">
                        <!-- Rows will be dynamically added here -->
                    </div>
                    
                    <button type="button" class="btn btn-sm btn-outline-primary mt-3" id="add_shipping_row_btn">
                        <i class="bi bi-plus-circle me-1"></i> افزودن ردیف هزینه
                    </button>
                </div>
            </div>

            <button type="submit" class="btn btn-primary" onclick="prepareShippingMatrix()">ذخیره</button>
            <a href="categories.php" class="btn btn-secondary">انصراف</a>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const displayInput = document.getElementById('sku_template_display');
    const hiddenInput = document.getElementById('sku_format_rule_hidden');
    const tagButtons = document.querySelectorAll('.sku-tag-btn');

    // تابعی برای آپدیت کردن فیلد مخفی بر اساس فیلد نمایشی
    function updateHiddenInput() {
        const template = displayInput.value;
        if (template) {
            const jsonRule = JSON.stringify({ template: template });
            hiddenInput.value = jsonRule;
        } else {
            hiddenInput.value = '';
        }
    }

    // مقدار اولیه فرم را در حالت ویرایش، تنظیم کن
    const initialRuleJson = '<?php echo $category["sku_format_rule"]; ?>';
    if (initialRuleJson) {
        try {
            const initialRule = JSON.parse(initialRuleJson);
            if (initialRule.template) {
                displayInput.value = initialRule.template;
                updateHiddenInput();
            }
        } catch (e) {
            // در صورت وجود JSON نامعتبر، کاری انجام نده
        }
    }

    // افزودن تگ با کلیک روی دکمه‌ها
    tagButtons.forEach(button => {
        button.addEventListener('click', function() {
            const tag = this.getAttribute('data-tag');
            displayInput.value += tag;
            displayInput.focus();
            updateHiddenInput();
        });
    });

    // آپدیت فیلد مخفی با هر تغییر در فیلد نمایشی
    displayInput.addEventListener('input', updateHiddenInput);

    // --- Shipping Matrix Logic ---
    const shippingContainer = document.getElementById('shipping_matrix_container');
    const addShippingRowBtn = document.getElementById('add_shipping_row_btn');
    const shippingHiddenInput = document.getElementById('shipping_matrix_hidden');
    
    let shippingData = {};
    const initialShippingJson = '<?php echo $category["shipping_matrix"] ?? ""; ?>';
    
    if (initialShippingJson) {
        try {
            shippingData = JSON.parse(initialShippingJson);
            if (typeof shippingData === 'object' && shippingData !== null) {
                for (const [qty, cost] of Object.entries(shippingData)) {
                    addShippingRow(qty, cost);
                }
            }
        } catch(e) {}
    }

    if (shippingContainer.children.length === 0) {
        addShippingRow(); // یک ردیف پیش‌فرض خالی اضافه کن
    }

    addShippingRowBtn.addEventListener('click', () => addShippingRow());

    function addShippingRow(qty = '', cost = '') {
        const rowId = 'row_' + Date.now() + Math.floor(Math.random() * 100);
        const rowHtml = `
            <div class="row g-2 mb-2 align-items-center shipping-row" id="${rowId}">
                <div class="col-md-5">
                    <div class="input-group">
                        <span class="input-group-text">تعداد در کارتن</span>
                        <input type="number" class="form-control shipping-qty" value="${qty}" placeholder="مثلا 60">
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="input-group">
                        <span class="input-group-text">هزینه کل کارتن</span>
                        <input type="number" class="form-control shipping-cost" value="${cost}" placeholder="تومان">
                        <span class="input-group-text">تومان</span>
                    </div>
                </div>
                <div class="col-md-1 text-center">
                    <button type="button" class="btn btn-outline-danger btn-sm" onclick="removeShippingRow('${rowId}')">
                        <i class="bi bi-trash"></i>
                    </button>
                </div>
            </div>
        `;
        shippingContainer.insertAdjacentHTML('beforeend', rowHtml);
    }
    
    window.removeShippingRow = function(id) {
        const row = document.getElementById(id);
        if (row) row.remove();
    }

    // This must match the onclick="prepareShippingMatrix()" in the HTML button
    window.prepareShippingMatrix = function() {
        const rows = document.querySelectorAll('.shipping-row');
        const matrix = {};
        
        rows.forEach(row => {
            const qty = row.querySelector('.shipping-qty').value.trim();
            const cost = row.querySelector('.shipping-cost').value.trim();
            if (qty !== '' && cost !== '') {
                matrix[qty] = parseInt(cost);
            }
        });

        if (Object.keys(matrix).length > 0) {
            shippingHiddenInput.value = JSON.stringify(matrix);
        } else {
            shippingHiddenInput.value = '';
        }
    };
});
</script>

<?php require_once 'includes/footer.php'; ?>