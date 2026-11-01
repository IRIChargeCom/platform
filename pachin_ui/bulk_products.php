<?php
$page_title = "مدیریت محصولات عمده";
require_once 'includes/header.php';
require_once 'api_client.php';

$list = [];
$error_message = null;
$filters = [];
if (!empty($_GET['search'])) $filters['search'] = trim($_GET['search']);
if (isset($_GET['allow_single_sale']) && $_GET['allow_single_sale'] !== '') $filters['allow_single_sale'] = (int)$_GET['allow_single_sale'];
$filters['limit'] = isset($_GET['limit']) ? min(500, (int)$_GET['limit']) : 100;
$filters['offset'] = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;
$with_price = !empty($_GET['with_computed_single_price']);

try {
    $params = $filters;
    if ($with_price) $params['with_computed_single_price'] = '1';
    $list = api_get('/bulk_products.php', $params);
    if (!is_array($list)) $list = [];
} catch (Exception $e) {
    $error_message = "خطا در دریافت لیست: " . $e->getMessage();
}
?>

<h1 class="mb-4"><?= htmlspecialchars($page_title); ?></h1>

<?php if ($error_message): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($error_message) ?></div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-body">
        <form method="GET" class="row g-3 align-items-end">
            <div class="col-md-3">
                <label class="form-label">جستجو (نام / SKU)</label>
                <input type="text" name="search" class="form-control" value="<?= htmlspecialchars($_GET['search'] ?? '') ?>" placeholder="نام یا کد">
            </div>
            <div class="col-md-2">
                <label class="form-label">فروش تک</label>
                <select name="allow_single_sale" class="form-select">
                    <option value="">همه</option>
                    <option value="1" <?= isset($_GET['allow_single_sale']) && $_GET['allow_single_sale'] === '1' ? 'selected' : '' ?>>فقط قابل فروش تک</option>
                    <option value="0" <?= isset($_GET['allow_single_sale']) && $_GET['allow_single_sale'] === '0' ? 'selected' : '' ?>>فقط عمده</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">&nbsp;</label>
                <div class="form-check">
                    <input type="checkbox" name="with_computed_single_price" value="1" class="form-check-input" id="chkPrice" <?= $with_price ? 'checked' : '' ?>>
                    <label class="form-check-label" for="chkPrice">قیمت تک محاسبه‌شده</label>
                </div>
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-primary w-100">فیلتر</button>
            </div>
            <div class="col-md-3 text-end">
                <a href="bulk_product_form.php?action=create" class="btn btn-success"><i class="bi bi-plus-lg"></i> افزودن محصول عمده</a>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header">لیست محصولات عمده</div>
    <div class="card-body p-0">
        <div class="table-responsive table-responsive-card">
            <table class="table table-striped table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>شناسه</th>
                        <th>نام</th>
                        <th>SKU</th>
                        <th>برند / مدل</th>
                        <th>قیمت عمده</th>
                        <th>قیمت تک</th>
                        <th>فروش تک</th>
                        <th>عملیات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($list)): foreach ($list as $row): ?>
                        <tr>
                            <td data-label="شناسه"><?= (int)($row['id'] ?? 0) ?></td>
                            <td data-label="نام"><strong><?= htmlspecialchars($row['name'] ?? '') ?></strong></td>
                            <td data-label="SKU"><span class="badge bg-secondary"><?= htmlspecialchars($row['sku'] ?? '') ?></span></td>
                            <td data-label="برند / مدل">
                                <?php if (!empty($row['brand_name']) || !empty($row['model_name'])): ?>
                                    <?= htmlspecialchars(trim(($row['brand_name'] ?? '') . ' / ' . ($row['model_name'] ?? ''), ' /') ?: '-') ?>
                                <?php else: ?>
                                    <span class="text-muted">فقط عمده</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="قیمت عمده"><?= isset($row['wholesale_selling_price']) ? number_format((float)$row['wholesale_selling_price']) : '-' ?></td>
                            <td data-label="قیمت تک">
                                <?php if (isset($row['computed_single_unit_price'])): ?>
                                    <?= number_format((float)$row['computed_single_unit_price']) ?>
                                <?php elseif (!empty($row['allow_single_sale'])): ?>
                                    <span class="text-muted small">—</span>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                            <td data-label="فروش تک">
                                <?= !empty($row['allow_single_sale']) ? '<span class="badge bg-success">بله</span>' : '<span class="badge bg-secondary">خیر</span>' ?>
                            </td>
                            <td data-label="عملیات">
                                <a href="bulk_product_form.php?action=edit&id=<?= (int)$row['id'] ?>" class="btn btn-sm btn-warning">ویرایش</a>
                                <a href="warehouse_panel.php?product_id=<?= (int)$row['id'] ?>" class="btn btn-sm btn-info">بسته‌ها</a>
                                <form action="bulk_product_action.php" method="POST" class="d-inline" onsubmit="return confirm('حذف این محصول عمده؟');">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">حذف</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="8" class="text-center text-muted py-4">محصول عمده‌ای یافت نشد.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
