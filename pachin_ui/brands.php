<?php
$page_title = "مدیریت برندها";
require_once 'includes/header.php';
require_once 'api_client.php';

// Display feedback message from session
if (isset($_SESSION['message'])) {
    echo "<div class='alert alert-{$_SESSION['message_type']}'>{$_SESSION['message']}</div>";
    unset($_SESSION['message']);
    unset($_SESSION['message_type']);
}

$brands = [];
$categories = [];
$selected_category_id = isset($_GET['category_id']) ? (int)$_GET['category_id'] : null;
$error_message = null;

try {
    // Fetch categories for the filter dropdown
    $categories = api_get('/categories.php') ?? [];

    // Fetch brands, optionally filtered by category
    $params = [];
    if ($selected_category_id) {
        $params['category_id'] = $selected_category_id;
    }
    $brands = api_get('/brands.php', $params);

} catch (Exception $e) {
    $error_message = "خطا در دریافت اطلاعات: " . $e->getMessage();
}

// Helper to find category name
function get_category_name($cat_id, $categories) {
    foreach ($categories as $cat) {
        if ($cat['id'] == $cat_id) return $cat['name'];
    }
    return 'نامشخص';
}

?>

<h1 class="mb-4"><?php echo $page_title; ?></h1>

<?php if ($error_message): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($error_message) ?></div>
<?php endif; ?>

<!-- Filter Form -->
<div class="card mb-4 bg-light">
    <div class="card-body">
        <form action="brands.php" method="GET" class="row g-3 align-items-end">
            <div class="col-md-4">
                <label for="category_id" class="form-label fw-bold">فیلتر بر اساس دسته‌بندی:</label>
                <select name="category_id" id="category_id" class="form-select" onchange="this.form.submit()">
                    <option value="">-- نمایش همه دسته‌بندی‌ها --</option>
                    <?php foreach ($categories as $category): ?>
                        <option value="<?= $category['id']; ?>" <?= ($selected_category_id == $category['id']) ? 'selected' : ''; ?>>
                            <?= htmlspecialchars($category['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <a href="brands.php" class="btn btn-outline-secondary w-100">پاک کردن فیلتر</a>
            </div>
            <div class="col-md-6 text-end">
                <a href="brand_form.php?action=create" class="btn btn-primary px-4">
                    <i class="bi bi-plus-lg"></i> افزودن برند جدید
                </a>
            </div>
        </form>
    </div>
</div>

<!-- Brands List -->
<div class="card">
    <div class="card-header">
        لیست برندها
    </div>
    <div class="card-body">
        <table class="table table-striped table-hover align-middle">
            <thead>
                <tr>
                    <th>شناسه</th>
                    <th>نام برند</th>
                    <th>نام کوتاه (برلیان)</th>
                    <th>کد برند</th>
                    <th>در عنوان سئو</th>
                    <th>دسته‌بندی</th>
                    <th>عملیات</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($brands)):
                    foreach ($brands as $brand):
                ?>
                        <tr>
                            <td><?= htmlspecialchars($brand['id']); ?></td>
                            <td><strong><?= htmlspecialchars($brand['name']); ?></strong></td>
                            <td><?= !empty($brand['short_name']) ? htmlspecialchars($brand['short_name']) : '<span class="text-muted small">-</span>'; ?></td>
                            <td><span class="badge bg-secondary"><?= htmlspecialchars($brand['code']); ?></span></td>
                            <td>
                                <?php if (!isset($brand['show_in_title']) || (int)$brand['show_in_title'] === 1): ?>
                                    <span class="badge bg-success">بله</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary">خیر</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if(isset($brand['category_id'])): ?>
                                    <span class="badge bg-info text-dark">
                                        <?= htmlspecialchars(get_category_name($brand['category_id'], $categories)); ?>
                                    </span>
                                <?php else: ?>
                                    <span class="text-muted small">-</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <a href="brand_form.php?action=edit&id=<?= $brand['id']; ?>" class="btn btn-sm btn-warning">ویرایش</a>
                                <form action="brand_action.php" method="POST" class="d-inline" onsubmit="return confirm('آیا از حذف این برند مطمئن هستید؟');">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= $brand['id']; ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">حذف</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="7" class="text-center text-muted py-4">برندی یافت نشد.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
