<?php
// pachin_ui/roles.php
$page_title = "مدیریت نقش‌ها و دسترسی‌ها";
require_once 'includes/header.php';
require_once 'api_client.php';

// Fetch Roles
$roles = [];
try {
    $roles = api_get('/roles.php');
} catch (Exception $e) {
    $error = $e->getMessage();
}
?>

<h1 class="mb-4"><?php echo $page_title; ?></h1>

<?php if (isset($error)): ?>
    <div class="alert alert-danger"><?= $error ?></div>
<?php endif; ?>

<div class="mb-4">
    <a href="role_form.php?action=create" class="btn btn-primary">
        <i class="bi bi-shield-plus"></i> تعریف نقش جدید
    </a>
</div>

<div class="card shadow-sm">
    <div class="card-body">
        <table class="table table-striped align-middle">
            <thead>
                <tr>
                    <th>نام نقش</th>
                    <th>شناسه (Slug)</th>
                    <th>توضیحات</th>
                    <th>تعداد دسترسی</th>
                    <th>عملیات</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($roles)): ?>
                    <?php foreach ($roles as $role): 
                        $permCount = is_array($role['permissions']) ? count($role['permissions']) : 0;
                    ?>
                        <tr>
                            <td class="fw-bold"><?= htmlspecialchars($role['name']); ?></td>
                            <td><span class="badge bg-secondary"><?= htmlspecialchars($role['slug']); ?></span></td>
                            <td><?= htmlspecialchars($role['description'] ?? '-'); ?></td>
                            <td><span class="badge bg-info text-dark"><?= $permCount; ?> دسترسی</span></td>
                            <td>
                                <a href="role_form.php?action=edit&id=<?= $role['id']; ?>" class="btn btn-sm btn-warning">
                                    <i class="bi bi-pencil"></i> ویرایش
                                </a>
                                <?php if ($role['slug'] !== 'admin'): ?>
                                <button onclick="deleteRole(<?= $role['id']; ?>)" class="btn btn-sm btn-outline-danger">
                                    <i class="bi bi-trash"></i>
                                </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="5" class="text-center text-muted">هیچ نقشی تعریف نشده است.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
function deleteRole(id) {
    if(confirm('آیا از حذف این نقش اطمینان دارید؟ کاربرانی که این نقش را دارند بی‌پناه می‌شوند!')) {
        fetch(`<?php echo API_BASE_URL; ?>/roles.php?id=${id}`, {
            method: 'DELETE',
            headers: { 'X-Api-Key': '<?php echo UI_API_KEY; ?>' }
        }).then(res => res.json()).then(data => {
            alert(data.message);
            location.reload();
        }).catch(err => alert('خطا در حذف'));
    }
}
</script>

<?php require_once 'includes/footer.php'; ?>