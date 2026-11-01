<?php
$page_title = "تایید ایجاد محصولات متغیر";
require_once 'includes/header.php';

// Get the generated variants from the session
$variants = $_SESSION['variants_for_confirmation'] ?? [];

// Clear the session variable so it's not reused by mistake
unset($_SESSION['variants_for_confirmation']);

if (empty($variants)) {
    echo "<div class='alert alert-warning'>هیچ محصولی برای تایید یافت نشد. لطفاً از فرم ایجاد محصول شروع کنید.</div>";
    require_once 'includes/footer.php';
    exit();
}
?>

<h1 class="mb-4"><?php echo $page_title; ?></h1>

<div class="alert alert-info">
    <p>لیست زیر، تمام ترکیبات محصولی است که بر اساس انتخاب‌های شما ساخته شده است.</p>
    <p>موارد مورد نظر خود را انتخاب کرده و برای ساخت نهایی، دکمه "تایید و ایجاد محصولات" را در پایین صفحه فشار دهید.</p>
</div>

<div class="card">
    <div class="card-body">
        <form action="variant_action.php" method="POST">
            <input type="hidden" name="action" value="confirm_create">

            <div class="mb-3 p-3 border rounded bg-light">
                <label for="global_initial_stock" class="form-label">موجودی اولیه برای همه محصولات:</label>
                <div class="input-group">
                    <input type="number" class="form-control" id="global_initial_stock" value="0">
                    <button type="button" class="btn btn-secondary" id="apply_global_stock">اعمال به همه</button>
                </div>
            </div>

            <table class="table table-striped">
                <thead>
                    <tr>
                        <th style="width: 50px;">
                            <input type="checkbox" class="form-check-input" id="select_all_checkbox" checked>
                        </th>
                        <th>نام محصول جهت ایجاد</th>
                        <th>سایز</th>
                        <th>قیمت خرید</th>
                        <th>قیمت فروش</th>
                        <th>موجودی اولیه</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($variants as $index => $variant): ?>
                        <tr>
                            <td>
                                <input type="checkbox" 
                                       class="form-check-input variant-checkbox" 
                                       name="selected_variants[]" 
                                       value="<?php echo htmlspecialchars(json_encode($variant)); ?>" 
                                       checked>
                            </td>
                            <td><?php echo htmlspecialchars($variant['full_name']); ?></td>
                            <td><?php echo htmlspecialchars($variant['size']); ?></td>
                            <td><?php echo number_format($variant['purchase_price']); ?></td>
                            <td><?php echo number_format($variant['base_selling_price']); ?></td>
                            <td>
                                <input type="number" 
                                       class="form-control form-control-sm initial-stock-input" 
                                       name="initial_stock_values[<?php echo $index; ?>]" 
                                       value="<?php echo htmlspecialchars($variant['initial_stock'] ?? 0); ?>" 
                                       min="0">
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <hr>

            <div class="mt-4">
                <button type="submit" class="btn btn-primary btn-lg">تایید و ایجاد محصولات</button>
                <a href="variant_form.php?action=create" class="btn btn-secondary">انصراف و بازگشت</a>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const selectAllCheckbox = document.getElementById('select_all_checkbox');
    const variantCheckboxes = document.querySelectorAll('.variant-checkbox');
    const globalInitialStockInput = document.getElementById('global_initial_stock');
    const applyGlobalStockButton = document.getElementById('apply_global_stock');
    const initialStockInputs = document.querySelectorAll('.initial-stock-input');

    selectAllCheckbox.addEventListener('change', function() {
        variantCheckboxes.forEach(checkbox => {
            checkbox.checked = this.checked;
        });
    });

    applyGlobalStockButton.addEventListener('click', function() {
        const globalValue = globalInitialStockInput.value;
        initialStockInputs.forEach(input => {
            input.value = globalValue;
        });
    });
});
</script>

<?php require_once 'includes/footer.php'; ?>
