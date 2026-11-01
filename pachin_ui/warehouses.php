<?php
$page_title = "مدیریت انبارها";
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

$warehouses = [];
$error_message = null;
try {
    $warehouses = api_get('/warehouses.php');
} catch (Exception $e) {
    $error_message = "خطا در دریافت لیست انبارها: " . $e->getMessage();
}
?>

<h1 class="mb-4"><?php echo $page_title; ?></h1>

<?php if ($error_message): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($error_message) ?></div>
<?php endif; ?>

<div class="mb-4">
    <a href="warehouse_form.php?action=create" class="btn btn-primary">افزودن انبار جدید</a>
</div>

<div class="card">
    <div class="card-header">لیست انبارها</div>
    <div class="card-body">
        <table class="table table-striped table-hover">
            <thead><tr><th>شناسه</th><th>نام</th><th>متصل به حسابداری</th><th>عملیات</th></tr></thead>
            <tbody>
                <?php if (!empty($warehouses)): ?>
                    <?php foreach ($warehouses as $warehouse): ?>
                        <tr>
                            <td><?= htmlspecialchars($warehouse['id']); ?></td>
                            <td><?= htmlspecialchars($warehouse['name']); ?></td>
                            <td><?= $warehouse['is_linked_to_accounting'] ? 'بله' : 'خیر'; ?></td>
                            <td>
                                <a href="warehouse_form.php?action=edit&id=<?= $warehouse['id']; ?>" class="btn btn-sm btn-warning">ویرایش</a>
                                <form action="warehouse_action.php" method="POST" class="d-inline" onsubmit="return confirm('آیا از حذف مطمئن هستید؟');">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= $warehouse['id']; ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">حذف</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="4" class="text-center text-muted">انباری یافت نشد.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>