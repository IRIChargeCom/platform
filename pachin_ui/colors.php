<?php
$page_title = "مدیریت رنگ‌ها";
require_once 'includes/header.php';
require_once 'api_client.php';

// --- دریافت پارامترهای جستجو و صفحه‌بندی از URL ---
$search = $_GET['search'] ?? '';
$category_id = isset($_GET['category_id']) && (int)$_GET['category_id'] > 0 ? (int)$_GET['category_id'] : null;
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;

// Display feedback message from session
if (isset($_SESSION['message'])) {
    echo "<div class='alert alert-{$_SESSION['message_type']}'>{$_SESSION['message']}</div>";
    unset($_SESSION['message']);
    unset($_SESSION['message_type']);
}

$colors = [];
$categories_tree = [];
$total_pages = 1;
$current_page = 1;
$error_message = null;

try {
    $cats_res = api_get('/categories.php', ['tree' => 1]) ?? [];
    $categories_tree = is_array($cats_res) && isset($cats_res['data'])
        ? $cats_res['data']
        : (is_array($cats_res) ? $cats_res : []);

    // --- فراخوانی API با پارامترهای جدید ---
    $api_params = ['page' => $page];
    if (!empty($search)) {
        $api_params['search'] = $search;
    }
    if ($category_id !== null) {
        $api_params['category_id'] = $category_id;
    }
    $result = api_get('/colors.php', $api_params);

    $colors = $result['data'] ?? [];
    $total_pages = $result['total_pages'] ?? 1;
    $current_page = $result['current_page'] ?? 1;

} catch (Exception $e) {
    $error_message = "خطا در دریافت لیست رنگ‌ها: " . $e->getMessage();
}

?>

<h1 class="mb-4"><?php echo $page_title; ?></h1>

<?php if ($error_message): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($error_message) ?></div>
<?php endif; ?>

<div class="row mb-4">
    <div class="col-md-4 mb-2 mb-md-0">
        <a href="color_form.php?action=create" class="btn btn-primary">افزودن رنگ جدید</a>
    </div>
    <div class="col-md-8">
        <!-- فرم جستجو و فیلتر دسته‌بندی -->
        <form action="colors.php" method="GET" class="d-flex gap-2">
            <select name="category_id" class="form-select" style="max-width: 220px;">
                <option value="">همه دسته‌بندی‌ها</option>
                <?php foreach ($categories_tree as $cat): ?>
                    <option value="<?= (int)$cat['id'] ?>" <?= ($category_id === (int)$cat['id']) ? 'selected' : '' ?>><?= htmlspecialchars($cat['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="text" name="search" class="form-control" placeholder="جستجو بر اساس نام یا کد..." value="<?= htmlspecialchars($search); ?>">
            <button type="submit" class="btn btn-info">بگرد</button>
            <?php if (!empty($search) || $category_id !== null): ?>
                <a href="colors.php" class="btn btn-secondary">پاک کردن</a>
            <?php endif; ?>
        </form>
    </div>
</div>

<!-- Colors List -->
<div class="card">
    <div class="card-header">لیست رنگ‌ها</div>
    <div class="card-body">
        <table class="table table-striped table-hover">
            <thead>
                <tr>
                    <th>شناسه</th>
                    <th>نمونه</th>
                    <th>نام</th>
                    <th>کد عددی</th>
                    <th>کد هگز</th>
                    <th>دسته‌بندی‌ها</th>
                    <th>عملیات</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($colors)):
                    foreach ($colors as $color):
                        $hex = $color['hex_code'] ?? '#cccccc'; // Fallback color
                ?>
                        <tr>
                            <td><?= htmlspecialchars($color['id']); ?></td>
                            <td>
                                <div style="width: 30px; height: 30px; background-color: <?= htmlspecialchars($hex) ?>; border: 1px solid #ccc; border-radius: 50%;" title="<?= htmlspecialchars($hex) ?>"></div>
                            </td>
                            <td><?= htmlspecialchars($color['name']); ?></td>
                            <td><?= htmlspecialchars($color['code']); ?></td>
                            <td><span class="badge bg-light text-dark border"><?= htmlspecialchars($hex); ?></span></td>
                            <td>
                                <?php if (empty($color['categories'])): ?>
                                    <span class="badge bg-success-subtle text-success border">عمومی (همه دسته‌ها)</span>
                                <?php else: ?>
                                    <?php foreach ($color['categories'] as $cat): ?>
                                        <span class="badge bg-primary-subtle text-primary border me-1"><?= htmlspecialchars($cat['name']) ?></span>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <a href="color_form.php?action=edit&id=<?= $color['id']; ?>" class="btn btn-sm btn-warning">ویرایش</a>
                                <form action="color_action.php" method="POST" class="d-inline" onsubmit="return confirm('آیا از حذف این رنگ مطمئن هستید؟');">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= $color['id']; ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">حذف</button>
                                </form>
                            </td>
                        </tr>
                <?php 
                    endforeach;
                else:
                ?>
                    <tr>
                        <td colspan="7" class="text-center text-muted">رنگی یافت نشد.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="card-footer">
        <!-- لینک‌های صفحه‌بندی -->
        <nav aria-label="Page navigation">
            <ul class="pagination justify-content-center">
                <?php $catQuery = $category_id !== null ? '&category_id=' . $category_id : ''; ?>
                <?php if ($current_page > 1): ?>
                    <li class="page-item"><a class="page-link" href="?page=<?= $current_page - 1; ?>&search=<?= urlencode($search); ?><?= $catQuery ?>">قبلی</a></li>
                <?php endif; ?>

                <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                    <li class="page-item <?= ($i == $current_page) ? 'active' : ''; ?>">
                        <a class="page-link" href="?page=<?= $i; ?>&search=<?= urlencode($search); ?><?= $catQuery ?>"><?= $i; ?></a>
                    </li>
                <?php endfor; ?>

                <?php if ($current_page < $total_pages): ?>
                    <li class="page-item"><a class="page-link" href="?page=<?= $current_page + 1; ?>&search=<?= urlencode($search); ?><?= $catQuery ?>">بعدی</a></li>
                <?php endif; ?>
            </ul>
        </nav>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
