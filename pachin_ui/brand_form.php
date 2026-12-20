<?php
$page_title = "فرم برند";
require_once 'includes/header.php';

$action = $_GET['action'] ?? 'create';
$brand_id = $_GET['id'] ?? null;

// مقادیر پیش‌فرض برای فرم ایجاد
$brand = [
    'id' => '',
    'name' => '',
    'short_name' => '',
    'code' => '',
    'show_in_title' => 1,
    'category_id' => null
];

// دریافت لیست دسته‌بندی‌ها برای نمایش در dropdown و بررسی تداخل category_code
$categories_result = call_api('GET', '/categories.php');
$categories = is_array($categories_result['body'] ?? null) ? $categories_result['body'] : [];
$existingCategoryCodes = [];
foreach ($categories as $cat) {
    if (!empty($cat['sku_format_rule'])) {
        $rule = json_decode((string)$cat['sku_format_rule'], true);
        if (is_array($rule) && !empty($rule['category_code'])) {
            $existingCategoryCodes[] = strtoupper(trim((string)$rule['category_code']));
        }
    }
}
$existingCategoryCodes = array_values(array_unique($existingCategoryCodes));

// اگر در حالت ویرایش هستیم، اطلاعات برند را دریافت کن
if ($action === 'edit' && $brand_id) {
    $page_title = "ویرایش برند";
    $brand_result = call_api('GET', '/brands.php?id=' . $brand_id);
    if ($brand_result['status_code'] == 200 && !empty($brand_result['body'])) {
        $brand = array_merge($brand, $brand_result['body']);
    }
} else {
    $page_title = "افزودن برند جدید";
}
?>

<h1 class="mb-4"><?php echo $page_title; ?></h1>

<div class="card shadow-sm border-0">
    <div class="card-body p-4">
        <form action="brand_action.php" method="POST" id="brandForm">
            <input type="hidden" name="action" value="<?php echo htmlspecialchars($action); ?>">
            <?php if ($brand_id): ?>
                <input type="hidden" name="id" value="<?php echo (int)$brand_id; ?>">
            <?php endif; ?>

            <div class="row g-3">
                <div class="col-md-6">
                    <label for="name" class="form-label fw-bold">نام برند <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="name" name="name" value="<?php echo htmlspecialchars($brand['name']); ?>" required>
                </div>

                <div class="col-md-6">
                    <label for="short_name" class="form-label fw-bold">نام کوتاه برند (مخصوص برلیان)</label>
                    <input type="text" class="form-control" id="short_name" name="short_name" maxlength="40"
                           value="<?php echo htmlspecialchars($brand['short_name'] ?? ''); ?>"
                           placeholder="مثال: آریا (به جای آریا فامیلی)">
                    <div class="form-text">در صورت خالی بودن، نام اصلی برند در حسابداری برلیان استفاده می‌شود.</div>
                </div>

                <div class="col-md-6">
                    <label for="code" class="form-label fw-bold">کد برند (SKU) <span class="text-danger">*</span></label>
                    <input type="text" class="form-control text-start" dir="ltr" id="code" name="code" maxlength="10"
                           value="<?php echo htmlspecialchars($brand['code']); ?>" required>
                    <div id="brand_code_feedback" class="invalid-feedback"></div>
                    <div class="form-text">نباید با کد دسته‌بندی‌های ریشه (<code><?php echo htmlspecialchars(implode(', ', $existingCategoryCodes) ?: 'BAG, DOL'); ?></code>) تداخل داشته باشد.</div>
                </div>

                <div class="col-md-6">
                    <label for="category_id" class="form-label fw-bold">دسته‌بندی <span class="text-danger">*</span></label>
                    <select class="form-select" id="category_id" name="category_id" required>
                        <option value="">یک دسته‌بندی انتخاب کنید</option>
                        <?php foreach ($categories as $category): ?>
                            <option value="<?php echo (int)$category['id']; ?>" <?php echo ($brand['category_id'] == $category['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($category['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-12">
                    <div class="form-check form-switch mt-2">
                        <input type="hidden" name="show_in_title" value="0">
                        <input class="form-check-input" type="checkbox" id="show_in_title" name="show_in_title" value="1"
                               <?php echo (!isset($brand['show_in_title']) || (int)$brand['show_in_title'] === 1) ? 'checked' : ''; ?>>
                        <label class="form-check-label fw-bold" for="show_in_title">
                            نمایش نام برند در عنوان سئوی محصول و نام برلیان
                        </label>
                        <div class="form-text">برای برندهای عمومی/متفرقه (مثل <code>IR</code>) این گزینه را خاموش کنید تا عنوان محصول شلوغ نشود.</div>
                    </div>
                </div>
            </div>

            <hr class="my-4">
            <button type="submit" class="btn btn-primary px-4">ذخیره</button>
            <a href="brands.php" class="btn btn-secondary px-4">انصراف</a>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const existingCategoryCodes = <?php echo json_encode($existingCategoryCodes, JSON_UNESCAPED_UNICODE); ?>;
    const codeInput = document.getElementById('code');
    const feedback = document.getElementById('brand_code_feedback');
    const form = document.getElementById('brandForm');

    function validateBrandCode() {
        if (!codeInput) return true;
        const val = codeInput.value.trim().toUpperCase();
        if (val && existingCategoryCodes.includes(val)) {
            codeInput.classList.add('is-invalid');
            if (feedback) {
                feedback.textContent = `کد برند «${val}» با کد یکی از دسته‌بندی‌ها تداخل دارد. لطفاً کد دیگری انتخاب کنید.`;
            }
            return false;
        }
        codeInput.classList.remove('is-invalid');
        if (feedback) feedback.textContent = '';
        return true;
    }

    if (codeInput) {
        codeInput.addEventListener('input', validateBrandCode);
    }
    if (form) {
        form.addEventListener('submit', function(e) {
            if (!validateBrandCode()) {
                e.preventDefault();
                codeInput.focus();
            }
        });
    }
});
</script>

<?php require_once 'includes/footer.php'; ?>
