<?php
$page_title = "مدیریت دسته‌بندی‌ها";
require_once 'includes/header.php';
require_once 'api_client.php';

// Access Control
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    echo '<div class="alert alert-danger mt-3">دسترسی غیرمجاز. این صفحه مخصوص مدیر سیستم است.</div>';
    require_once 'includes/footer.php';
    exit();
}

if (isset($_SESSION['message'])) {
    echo "<div class='alert alert-{$_SESSION['message_type']}'>{$_SESSION['message']}</div>";
    unset($_SESSION['message']);
    unset($_SESSION['message_type']);
}

$categories = [];
$error_message = null;
try {
    $categories = api_get('/categories.php');
} catch (Exception $e) {
    $error_message = "خطا در دریافت لیست دسته‌بندی‌ها: " . $e->getMessage();
}
?>

<h1 class="mb-4"><?php echo $page_title; ?></h1>

<?php if ($error_message): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($error_message) ?></div>
<?php endif; ?>

<div class="mb-4">
    <a href="category_form.php?action=create" class="btn btn-primary">افزودن دسته‌بندی جدید</a>
</div>

<div class="card">
    <div class="card-header">لیست دسته‌بندی‌ها</div>
    <div class="card-body">
        <table class="table table-striped table-hover">
            <thead><tr><th>شناسه</th><th>نام</th><th>عملیات</th></tr></thead>
            <tbody>
                <?php if (!empty($categories)): ?>
                    <?php foreach ($categories as $category): ?>
                        <tr>
                            <td><?= htmlspecialchars($category['id']); ?></td>
                            <td><?= htmlspecialchars($category['name']); ?></td>
                            <td>
                                <a href="category_form.php?action=edit&id=<?= $category['id']; ?>" class="btn btn-sm btn-warning">ویرایش</a>
                                <form action="category_action.php" method="POST" class="d-inline" onsubmit="return confirm('آیا از حذف مطمئن هستید؟');">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= $category['id']; ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">حذف</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="3" class="text-center text-muted">موردی یافت نشد.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>