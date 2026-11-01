<?php
$page_title = "مدیریت تگ‌ها";
require_once 'includes/header.php';
require_once 'api_client.php';

if (isset($_SESSION['message'])) {
    echo "<div class='alert alert-{$_SESSION['message_type']}'>{$_SESSION['message']}</div>";
    unset($_SESSION['message']);
    unset($_SESSION['message_type']);
}

$tags = [];
$error_message = null;
try {
    $tags = api_get('/tags.php');
} catch (Exception $e) {
    $error_message = "خطا در دریافت لیست تگ‌ها: " . $e->getMessage();
}
?>

<h1 class="mb-4"><?php echo $page_title; ?></h1>

<?php if ($error_message): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($error_message) ?></div>
<?php endif; ?>

<div class="mb-4">
    <a href="tag_form.php?action=create" class="btn btn-primary">افزودن تگ جدید</a>
</div>

<div class="card">
    <div class="card-header">لیست تگ‌ها</div>
    <div class="card-body">
        <table class="table table-striped table-hover">
            <thead><tr><th>شناسه</th><th>نام</th><th>عملیات</th></tr></thead>
            <tbody>
                <?php if (!empty($tags)): ?>
                    <?php foreach ($tags as $tag): ?>
                        <tr>
                            <td><?= htmlspecialchars($tag['id']); ?></td>
                            <td><?= htmlspecialchars($tag['name']); ?></td>
                            <td>
                                <a href="tag_form.php?action=edit&id=<?= $tag['id']; ?>" class="btn btn-sm btn-warning">ویرایش</a>
                                <form action="tag_action.php" method="POST" class="d-inline" onsubmit="return confirm('آیا از حذف این تگ مطمئن هستید؟');">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= $tag['id']; ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">حذف</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="3" class="text-center text-muted">تگی یافت نشد.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>