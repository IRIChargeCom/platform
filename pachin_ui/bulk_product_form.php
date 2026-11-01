<?php
$page_title = "فرم محصول عمده";
require_once 'includes/header.php';
require_once 'api_client.php';

$action = $_GET['action'] ?? 'create';
$id = isset($_GET['id']) ? (int)$_GET['id'] : null;

$item = [
    'id' => '',
    'product_id' => '',
    'name' => '',
    'sku' => '',
    'wholesale_selling_price' => '',
    'purchase_price' => '',
    'allow_single_sale' => 0,
    'single_price_type' => '',
    'single_price_value' => '',
    'description' => '',
    'default_accounting_warehouse_id' => '',
];

$parent_products = [];
$categories = [];
$brands = [];
try {
    $categories_resp = api_get('/categories.php', ['limit' => 500]);
    $categories = $categories_resp['data'] ?? $categories_resp['records'] ?? $categories_resp ?? [];
} catch (Exception $e) {}

try {
    $brands_resp = api_get('/brands.php', ['limit' => 500]);
    $brands = $brands_resp['data'] ?? $brands_resp['records'] ?? $brands_resp ?? [];
} catch (Exception $e) {}

try {
    $products_resp = api_get('/products.php', ['limit' => 500]);
    $products = $products_resp['data'] ?? $products_resp['records'] ?? $products_resp ?? [];
    if (is_array($products)) {
        foreach ($products as $p) {
            $pid = (int)($p['id'] ?? 0);
            if ($pid) {
                $category_name = $p['category_name'] ?? '-';
                $parent_products[] = [
                    'id' => $pid,
                    'label' => trim(($p['brand_name'] ?? '') . ' ' . ($p['model_name'] ?? '') . ' ' . ($p['name'] ?? '')) ?: 'محصول #' . $pid,
                    'category_id' => $p['category_id'] ?? '',
                    'category_name' => $category_name,
                ];
            }
        }
    }
} catch (Exception $e) {}

if ($action === 'edit' && $id) {
    try {
        $one = api_get('/bulk_products.php', ['id' => $id]);
        if (is_array($one) && !empty($one['id'])) {
            $item = $one;
            $item['product_id'] = $one['product_id'] ?? '';
            $item['category_id'] = $one['category_id'] ?? '';
            $item['brand_id'] = $one['brand_id'] ?? '';
            $item['allow_single_sale'] = !empty($one['allow_single_sale']) ? 1 : 0;
        }
    } catch (Exception $e) {
        $_SESSION['message'] = "خطا در بارگذاری: " . $e->getMessage();
        $_SESSION['message_type'] = 'danger';
        header('Location: bulk_products.php');
        exit();
    }
    $page_title = "ویرایش محصول عمده";
} else {
    $page_title = "افزودن محصول عمده";
}
?>

<h1 class="mb-4"><?= htmlspecialchars($page_title) ?></h1>

<div class="card">
    <div class="card-body">
        <form action="bulk_product_action.php" method="POST">
            <input type="hidden" name="action" value="<?= htmlspecialchars($action) ?>">
            <?php if ($id): ?>
                <input type="hidden" name="id" value="<?= (int)$id ?>">
            <?php endif; ?>

            <div class="row g-3">
                <div class="col-md-6">
                    <label for="filter_category" class="form-label">فیلتر دسته بندی محصولات</label>
                    <select class="form-select" id="filter_category">
                        <option value="">— همه دسته‌بندی‌ها —</option>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= htmlspecialchars($cat['name']) ?>">
                                <?= htmlspecialchars($cat['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label for="product_id" class="form-label">محصول والد (اختیاری — فقط عمده خالی بگذارید)</label>
                    <select class="form-select" id="product_id" name="product_id">
                        <option value="">— بدون ارتباط با محصول تکی (محصول عمده مستقل) —</option>
                        <?php foreach ($parent_products as $p): ?>
                            <option value="<?= (int)$p['id'] ?>" data-category="<?= htmlspecialchars($p['category_name']) ?>" <?= (string)($item['product_id'] ?? '') === (string)$p['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($p['label']) ?> (<?= (int)$p['id'] ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="col-md-6">
                    <label for="category_id" class="form-label">دسته بندی (برای محصولات مستقل)</label>
                    <select class="form-select" id="category_id" name="category_id">
                        <option value="">— انتخاب دسته بندی —</option>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= (int)$cat['id'] ?>" <?= (string)($item['category_id'] ?? '') === (string)$cat['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($cat['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label for="brand_id" class="form-label">برند (برای محصولات مستقل)</label>
                    <select class="form-select" id="brand_id" name="brand_id">
                        <option value="">— انتخاب برند —</option>
                        <?php foreach ($brands as $b): ?>
                            <option value="<?= (int)$b['id'] ?>" <?= (string)($item['brand_id'] ?? '') === (string)$b['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($b['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label for="name" class="form-label">نام <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="name" name="name" value="<?= htmlspecialchars($item['name'] ?? '') ?>" required>
                </div>
                <div class="col-md-6">
                    <label for="sku" class="form-label">SKU / کد یکتا</label>
                    <input type="text" class="form-control" id="sku" name="sku" value="<?= htmlspecialchars($item['sku'] ?? '') ?>" placeholder="(در صورت خالی بودن، سیستم خودکار تولید میکند)">
                </div>
                <div class="col-md-3">
                    <label for="wholesale_selling_price" class="form-label">قیمت فروش عمده</label>
                    <input type="number" step="0.01" class="form-control" id="wholesale_selling_price" name="wholesale_selling_price" value="<?= htmlspecialchars($item['wholesale_selling_price'] ?? '') ?>">
                </div>
                <div class="col-md-3">
                    <label for="purchase_price" class="form-label">قیمت خرید</label>
                    <input type="number" step="0.01" class="form-control" id="purchase_price" name="purchase_price" value="<?= htmlspecialchars($item['purchase_price'] ?? '') ?>">
                </div>
                <div class="col-12">
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input" id="allow_single_sale" name="allow_single_sale" value="1" <?= !empty($item['allow_single_sale']) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="allow_single_sale">امکان فروش به‌صورت تک (از بسته)</label>
                    </div>
                </div>
                <div class="col-md-4">
                    <label for="single_price_type" class="form-label">نوع قیمت تک</label>
                    <select class="form-select" id="single_price_type" name="single_price_type">
                        <option value="">—</option>
                        <option value="percent" <?= ($item['single_price_type'] ?? '') === 'percent' ? 'selected' : '' ?>>درصد</option>
                        <option value="fixed" <?= ($item['single_price_type'] ?? '') === 'fixed' ? 'selected' : '' ?>>مبلغ ثابت</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label for="single_price_value" class="form-label">مقدار (درصد یا مبلغ)</label>
                    <input type="number" step="0.01" class="form-control" id="single_price_value" name="single_price_value" value="<?= htmlspecialchars($item['single_price_value'] ?? '') ?>">
                </div>
                <div class="col-12">
                    <label for="description" class="form-label">توضیحات</label>
                    <textarea class="form-control" id="description" name="description" rows="2"><?= htmlspecialchars($item['description'] ?? '') ?></textarea>
                </div>
            </div>

            <hr>
            <button type="submit" class="btn btn-primary">ذخیره</button>
            <a href="bulk_products.php" class="btn btn-secondary">انصراف</a>
        </form>
    </div>
</div>

<!-- Select2 for searchable dropdown -->
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

<script>
    $(document).ready(function() {
        // Initialize Select2
        function initSelect2() {
            $('#product_id').select2({
                dir: "rtl",
                width: '100%',
                placeholder: "جستجو در نام، برند، مدل، یا دسته‌بندی...",
                allowClear: true,
                matcher: function(params, data) {
                    if ($.trim(params.term) === '') {
                        return data;
                    }
                    if (typeof data.text === 'undefined') {
                        return null;
                    }
                    var searchTerm = params.term.toLowerCase();
                    var textToSearch = data.text.toLowerCase();
                    var categoryToSearch = $(data.element).data('category') ? $(data.element).data('category').toLowerCase() : '';

                    if (textToSearch.indexOf(searchTerm) > -1 || categoryToSearch.indexOf(searchTerm) > -1) {
                        return data;
                    }
                    return null;
                }
            });
        }
        
        initSelect2();

        $('#category_id').select2({
            dir: "rtl",
            width: '100%',
            placeholder: "— انتخاب دسته بندی —",
            allowClear: true
        });

        $('#brand_id').select2({
            dir: "rtl",
            width: '100%',
            placeholder: "— انتخاب برند —",
            allowClear: true
        });

        // Save original options
        var originalOptions = $('#product_id option').clone();

        // Category Filter Logic
        $('#filter_category').on('change', function() {
            var selectedCategory = $(this).val();
            var currentVal = $('#product_id').val();
            
            // Clear current options
            $('#product_id').empty();
            
            // Filter and append
            originalOptions.each(function() {
                var optionCategory = $(this).data('category');
                // Always keep the empty option, or if it matches the category
                if (!$(this).val() || !selectedCategory || optionCategory === selectedCategory) {
                    $('#product_id').append($(this).clone());
                }
            });
            
            // Re-apply value if it exists in the new list, otherwise clear
            if ($('#product_id option[value="' + currentVal + '"]').length > 0) {
                $('#product_id').val(currentVal);
            } else {
                $('#product_id').val('');
            }
            
            // Trigger Select2 update
            $('#product_id').trigger('change');
        });
    });
</script>

<?php require_once 'includes/footer.php'; ?>
