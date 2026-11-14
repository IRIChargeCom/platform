<?php
// pachin_ui/roles.php
$page_title = "مدیریت نقش‌ها و دسترسی‌ها";
require_once 'includes/header.php';
require_once 'api_client.php';

// کنترل دسترسی
$user_perms = $_SESSION['user_permissions'] ?? [];
$user_role_slug = $_SESSION['user_role'] ?? '';
if (!in_array('roles_manage', $user_perms) && !in_array('users_manage', $user_perms) && $user_role_slug !== 'admin') {
    echo '<div class="container my-5"><div class="alert alert-danger"><i class="bi bi-shield-x me-2"></i> دسترسی غیرمجاز. شما مجوز مدیریت نقش‌ها را ندارید.</div></div>';
    require_once 'includes/footer.php';
    exit();
}

// Fetch Roles
$roles = [];
try {
    $roles = api_get('/roles.php');
} catch (Exception $e) {
    $error = $e->getMessage();
}
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
    <div>
        <h1 class="h3 mb-1 text-primary fw-bold"><i class="bi bi-shield-lock-fill me-2"></i><?php echo $page_title; ?></h1>
        <p class="text-muted small mb-0">تنظیم سطوح دسترسی کاربران به صفحات منوی سیستم، عملیات انبار، قیمت‌گذاری و تحویل اسنپ</p>
    </div>
    <div>
        <a href="role_form.php?action=create" class="btn btn-primary rounded-pill px-4 shadow-sm">
            <i class="bi bi-shield-plus me-1"></i> تعریف نقش جدید
        </a>
    </div>
</div>

<?php if (isset($error)): ?>
    <div class="alert alert-danger shadow-sm"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<div class="card shadow-sm border-0 rounded-3">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="py-3 ps-3">نام نقش</th>
                        <th class="py-3">شناسه سیستمی (Slug)</th>
                        <th class="py-3">توضیحات</th>
                        <th class="py-3 text-center">تعداد دسترسی‌ها</th>
                        <th class="py-3 text-end pe-3">عملیات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($roles)): ?>
                        <?php foreach ($roles as $role): 
                            $permCount = is_array($role['permissions']) ? count($role['permissions']) : 0;
                            $isAdmin = ($role['slug'] === 'admin');
                        ?>
                            <tr>
                                <td class="ps-3 fw-bold">
                                    <div class="d-flex align-items-center gap-2">
                                        <div class="rounded-circle d-flex align-items-center justify-content-center bg-light text-primary" style="width: 38px; height: 38px;">
                                            <i class="bi <?= $isAdmin ? 'bi-shield-shaded text-danger' : 'bi-person-badge'; ?> fs-5"></i>
                                        </div>
                                        <div>
                                            <span><?= htmlspecialchars($role['name']); ?></span>
                                            <?php if ($isAdmin): ?>
                                                <span class="badge bg-danger ms-1 small">مدیر ارشد (دسترسی کامل)</span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <code class="text-dark bg-light px-2 py-1 rounded small"><?= htmlspecialchars($role['slug']); ?></code>
                                </td>
                                <td>
                                    <span class="text-muted small"><?= htmlspecialchars($role['description'] ?? '-'); ?></span>
                                </td>
                                <td class="text-center">
                                    <?php if ($isAdmin): ?>
                                        <span class="badge bg-success text-white px-3 py-2 rounded-pill"><i class="bi bi-check-all me-1"></i> تمام دسترسی‌ها</span>
                                    <?php else: ?>
                                        <span class="badge bg-primary-subtle text-primary border border-primary px-3 py-2 rounded-pill fw-semibold">
                                            <?= $permCount; ?> دسترسی
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end pe-3">
                                    <a href="role_form.php?action=edit&id=<?= $role['id']; ?>" class="btn btn-sm btn-outline-warning rounded-pill px-3 me-1" title="ویرایش دسترسی‌ها">
                                        <i class="bi bi-pencil-square me-1"></i> ویرایش
                                    </a>
                                    <?php if (!$isAdmin): ?>
                                    <button onclick="deleteRole(<?= $role['id']; ?>)" class="btn btn-sm btn-outline-danger rounded-pill px-2" title="حذف نقش">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="5" class="text-center text-muted py-5">هیچ نقشی تعریف نشده است.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
function deleteRole(id) {
    if(confirm('آیا از حذف این نقش اطمینان دارید؟ کاربرانی که این نقش را دارند بدون نقش خواهند شد!')) {
        fetch(`<?php echo API_BASE_URL; ?>/roles.php?id=${id}`, {
            method: 'DELETE',
            headers: { 'X-Api-Key': '<?php echo UI_API_KEY; ?>' }
        }).then(res => res.json()).then(data => {
            alert(data.message || 'عملیات با موفقیت انجام شد');
            location.reload();
        }).catch(err => alert('خطا در حذف'));
    }
}
</script>

<?php require_once 'includes/footer.php'; ?>
