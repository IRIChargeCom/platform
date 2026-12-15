<?php
$page_title = "مدیریت کاربران";
require_once 'includes/header.php';
require_once 'api_client.php';

// Access Control (New RBAC)
$user_perms = $_SESSION['user_permissions'] ?? [];
$user_role_slug = $_SESSION['user_role'] ?? '';
if (!pachin_has_effective_permission('users_manage', ['roles_manage', 'users_roles'], $user_perms, $user_role_slug)) {
    echo '<div class="alert alert-danger mt-3">دسترسی غیرمجاز. شما مجوز مدیریت کاربران را ندارید.</div>';
    require_once 'includes/footer.php';
    exit();
}

// Fetch Roles for Dropdown
$roles = [];
try {
    $roles = api_get('/roles.php');
} catch (Exception $e) {
    $error_message = "خطا در دریافت نقش‌ها";
}

// Handle Toggle Scope (Local-Only vs Global)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'toggle_scope') {
    try {
        $result = api_post('/users.php', [
            'action' => 'toggle_local_only',
            'id' => $_POST['id'],
            'is_local_only' => (int)$_POST['is_local_only']
        ]);
        if (isset($result['success']) && $result['success']) {
            $message = "محدوده دسترسی کاربر با موفقیت تغییر کرد.";
            $msg_type = "info";
        } else {
            throw new Exception($result['error'] ?? 'خطا در تغییر وضعیت دسترسی');
        }
    } catch (Exception $e) {
        $message = $e->getMessage();
        $msg_type = "danger";
    }
}

// Handle Update Berelian UserNo
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_berelian_userno') {
    try {
        $result = api_post('/users.php', [
            'action' => 'update_berelian_userno',
            'id' => $_POST['id'],
            'berelian_userno' => $_POST['berelian_userno'] ?? ''
        ]);
        if (isset($result['success']) && $result['success']) {
            $message = "کد کاربر برلیان با موفقیت ذخیره شد.";
            $msg_type = "success";
        } else {
            throw new Exception($result['error'] ?? 'خطا در ذخیره کد برلیان');
        }
    } catch (Exception $e) {
        $message = $e->getMessage();
        $msg_type = "danger";
    }
}

// Handle Update Policy Override
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_policy') {
    try {
        $result = api_post('/users.php', [
            'action' => 'update_policy',
            'id' => (int) $_POST['id'],
            'access_policy_override' => $_POST['access_policy_override'] ?? 'INHERIT',
        ]);
        if (!empty($result['success'])) {
            $message = "سیاست اتصال کاربر بروزرسانی شد.";
            $msg_type = "info";
        } else {
            throw new Exception($result['error'] ?? 'خطا در بروزرسانی سیاست اتصال');
        }
    } catch (Exception $e) {
        $message = $e->getMessage();
        $msg_type = "danger";
    }
}

// Handle Form Submission (Add User)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create') {
    $payload = [
        'action' => 'create',
        'username' => $_POST['username'],
        'password' => $_POST['password'],
        'role_id' => $_POST['role_id'], // Send ID
        'full_name' => $_POST['full_name'],
        'berelian_userno' => $_POST['berelian_userno'] ?? '',
        'is_local_only' => isset($_POST['is_local_only']) ? 1 : 0,
        'access_policy_override' => $_POST['access_policy_override'] ?? 'INHERIT',
    ];
    
    try {
        $result = api_post('/users.php', $payload);
        if (isset($result['success']) && $result['success']) {
            $message = "کاربر با موفقیت ایجاد شد.";
            $msg_type = "success";
        } else {
            throw new Exception($result['error'] ?? 'خطا در ایجاد کاربر');
        }
    } catch (Exception $e) {
        $message = $e->getMessage();
        $msg_type = "danger";
    }
}

// Handle Delete
if (isset($_POST['action']) && $_POST['action'] === 'delete') {
    try {
        $result = api_post('/users.php', ['action' => 'delete', 'id' => $_POST['id']]);
        if (isset($result['success']) && $result['success']) {
            $message = "کاربر حذف شد.";
            $msg_type = "warning";
        } else {
            throw new Exception($result['error'] ?? 'خطا در حذف');
        }
    } catch (Exception $e) {
        $message = $e->getMessage();
        $msg_type = "danger";
    }
}

// Fetch Users
$users = [];
try {
    $response = api_get('/users.php');
    $users = $response['data'] ?? [];
} catch (Exception $e) {
    $error_message = "خطا در دریافت کاربران: " . $e->getMessage();
}

// Fetch Recent Logs
$recent_logs = [];
// Check if user has permission to view logs
if (in_array('logs_view', $user_perms) || $_SESSION['user_role'] === 'admin') {
    try {
        $logs_response = api_get('/activity_logs.php', ['limit' => 10]);
        $recent_logs = $logs_response['data'] ?? [];
    } catch (Exception $e) {
        // Silent fail for logs widget
    }
}
?>

<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 data-rbac-section="module_users_roles"><?php echo $page_title; ?></h1>
        <div>
            <?php if (in_array('logs_view', $user_perms) || $_SESSION['user_role'] === 'admin'): ?>
            <a href="activity_log.php" class="btn btn-outline-info me-2">
                <i class="bi bi-clock-history me-2"></i>مشاهده گزارش کامل فعالیت‌ها
            </a>
            <?php endif; ?>
            <a href="roles.php" class="btn btn-secondary">
                <i class="bi bi-shield-lock me-2"></i>مدیریت نقش‌ها
            </a>
        </div>
    </div>

    <?php if (isset($message)): ?>
        <div class="alert alert-<?= $msg_type ?> alert-dismissible fade show">
            <?= htmlspecialchars($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="row">
        <!-- List Users -->
        <div class="col-md-8">
            <div class="card shadow-sm">
                <div class="card-header bg-white">
                    <h5 class="mb-0">لیست کاربران</h5>
                </div>
                <div class="card-body p-0">
                    <table class="table table-striped mb-0 table-responsive-card">
                        <thead class="table-light">
                            <tr>
                                <th>#</th>
                                <th>نام کاربری</th>
                                <th>نام کامل</th>
                                <th>کد کاربر در برلیان</th>
                                <th>نقش</th>
                                <th>محدوده دسترسی</th>
                                <th>عملیات</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($users)): ?>
                                <?php foreach ($users as $user): ?>
                                    <tr>
                                        <td data-label="#"><?= $user['id'] ?></td>
                                        <td data-label="نام کاربری"><?= htmlspecialchars($user['username']) ?></td>
                                        <td data-label="نام کامل"><?= htmlspecialchars($user['full_name']) ?></td>
                                        <td data-label="کد کاربر در برلیان">
                                            <form method="POST" class="d-flex align-items-center gap-1" style="max-width: 140px;">
                                                <input type="hidden" name="action" value="update_berelian_userno">
                                                <input type="hidden" name="id" value="<?= $user['id'] ?>">
                                                <input type="number" name="berelian_userno" class="form-control form-control-sm text-center" value="<?= htmlspecialchars((string)($user['berelian_userno'] ?? '')) ?>" placeholder="مثلاً 1">
                                                <button type="submit" class="btn btn-sm btn-outline-primary" title="ذخیره کد برلیان"><i class="bi bi-check2"></i></button>
                                            </form>
                                        </td>
                                        <td data-label="نقش">
                                            <span class="badge bg-info text-dark"><?= htmlspecialchars($user['role_name'] ?? 'نامشخص'); ?></span>
                                        </td>
                                        <td data-label="محدوده دسترسی">
                                            <?php
                                                $po = $user['access_policy_override'] ?? 'INHERIT';
                                                $rolePol = $user['role_access_policy'] ?? 'ONLINE';
                                            ?>
                                            <form method="POST" class="d-flex align-items-center gap-1">
                                                <input type="hidden" name="action" value="update_policy">
                                                <input type="hidden" name="id" value="<?= (int)$user['id'] ?>">
                                                <select name="access_policy_override" class="form-select form-select-sm" style="max-width: 170px;" onchange="this.form.submit()" <?= ($user['username'] === 'admin') ? 'disabled' : '' ?>>
                                                    <option value="INHERIT" <?= $po === 'INHERIT' ? 'selected' : '' ?>>ارث‌بری از گروه (<?= $rolePol === 'SHOP_NETWORK_ONLY' ? 'فقط فروشگاه' : ($rolePol === 'TRUSTED_DEVICE' ? 'دستگاه مجاز' : 'آنلاین') ?>)</option>
                                                    <option value="ONLINE" <?= $po === 'ONLINE' ? 'selected' : '' ?>>اجباری: آنلاین</option>
                                                    <option value="SHOP_NETWORK_ONLY" <?= $po === 'SHOP_NETWORK_ONLY' ? 'selected' : '' ?>>اجباری: فقط شبکه فروشگاه</option>
                                                    <option value="TRUSTED_DEVICE" <?= $po === 'TRUSTED_DEVICE' ? 'selected' : '' ?>>اجباری: دستگاه تاییدشده</option>
                                                </select>
                                            </form>
                                            <?php if (!empty($user['is_local_only'])): ?>
                                                <span class="badge bg-warning text-dark mt-1"><i class="bi bi-hdd-network me-1"></i>Local-Only</span>
                                            <?php endif; ?>
                                        </td>
                                        <td data-label="عملیات">
                                            <?php if($user['username'] !== 'admin' && $user['username'] !== $_SESSION['username']): ?>
                                                <form method="POST" class="d-inline me-1">
                                                    <input type="hidden" name="action" value="toggle_scope">
                                                    <input type="hidden" name="id" value="<?= $user['id'] ?>">
                                                    <input type="hidden" name="is_local_only" value="<?= !empty($user['is_local_only']) ? 0 : 1 ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-secondary" title="<?= !empty($user['is_local_only']) ? 'تبدیل به دسترسی سراسری (اینترنت + لوکال)' : 'محدودسازی به شبکه محلی (فقط لوکال)' ?>">
                                                        <i class="bi bi-arrow-repeat"></i>
                                                    </button>
                                                </form>
                                                <form method="POST" class="d-inline user-delete-form">
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="id" value="<?= $user['id'] ?>">
                                                    <button type="button" class="btn btn-sm btn-outline-danger btn-user-del" data-username="<?= htmlspecialchars($user['username']) ?>">حذف</button>
                                                </form>
                                            <?php else: ?>
                                                <span class="text-muted small">غیرقابل حذف</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr><td colspan="7" class="text-center text-muted p-3">کاربری یافت نشد.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Create User -->
        <div class="col-md-4">
            <div class="card shadow-sm">
                <div class="card-header bg-primary text-white">
                    <h5 class="mb-0">افزودن کاربر جدید</h5>
                </div>
                <div class="card-body">
                    <form method="POST">
                        <input type="hidden" name="action" value="create">
                        <div class="mb-3">
                            <label class="form-label">نام کاربری *</label>
                            <input type="text" name="username" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">رمز عبور *</label>
                            <input type="password" name="password" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">نام کامل</label>
                            <input type="text" name="full_name" class="form-control">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">کد کاربر در برلیان (`berelian_userno` - اختیاری)</label>
                            <input type="number" name="berelian_userno" class="form-control" placeholder="مثلاً 1 یا 5">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">نقش کاربری</label>
                            <select name="role_id" class="form-select" required>
                                <option value="">انتخاب نقش...</option>
                                <?php foreach ($roles as $r): ?>
                                    <option value="<?= $r['id']; ?>"><?= htmlspecialchars($r['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3 p-3 bg-light rounded border">
                            <div class="form-check form-switch mb-1">
                                <input class="form-check-input" type="checkbox" name="is_local_only" id="is_local_only" value="1">
                                <label class="form-check-label fw-bold text-dark" for="is_local_only">
                                    <i class="bi bi-hdd-network me-1"></i>مخصوص شبکه محلی (فقط لوکال)
                                </label>
                            </div>
                            <small class="text-muted d-block">در صورت فعال‌بودن، ورود با این حساب فقط از طریق دستگاه‌های متصل به شبکه محلی/وای‌فای مجاز است و از اینترنت مسدود می‌شود.</small>
                        </div>
                        <button type="submit" class="btn btn-primary w-100">ایجاد کاربر</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Recent Activities Widget -->
    <?php if (in_array('logs_view', $user_perms) || $_SESSION['user_role'] === 'admin'): ?>
    <div class="card shadow-sm mt-4">
        <div class="card-header bg-light d-flex justify-content-between align-items-center">
            <h5 class="mb-0 text-muted small fw-bold text-uppercase">آخرین فعالیت‌های سیستم</h5>
            <a href="activity_log.php" class="btn btn-sm btn-link text-decoration-none">مشاهده همه</a>
        </div>
        <div class="card-body p-0">
            <table class="table table-sm table-hover mb-0 table-responsive-card">
                <thead class="table-light">
                    <tr>
                        <th>کاربر</th>
                        <th>عملیات</th>
                        <th>جزئیات</th>
                        <th>زمان</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($recent_logs)): ?>
                        <tr><td colspan="4" class="text-center text-muted py-3">فعالیتی ثبت نشده است.</td></tr>
                    <?php else: ?>
                        <?php foreach ($recent_logs as $log): ?>
                            <tr>
                                <td data-label="کاربر" class="fw-bold small"><?= htmlspecialchars($log['username'] ?? 'System') ?></td>
                                <td data-label="عملیات"><span class="badge bg-secondary bg-opacity-75 text-white border-0"><?= htmlspecialchars($log['action']) ?></span></td>
                                <td data-label="جزئیات" class="small text-muted text-truncate" style="max-width: 300px;"><?= htmlspecialchars($log['details']) ?></td>
                                <td data-label="زمان" class="small text-end" dir="ltr"><?= $log['created_at'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>
    <!-- Delete User Confirm Modal -->
    <div class="modal fade" id="userDeleteModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content" dir="rtl">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title fw-bold">حذف کاربر</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body" id="userDeleteModalBody">آیا از حذف این کاربر اطمینان دارید؟</div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="button" class="btn btn-danger fw-bold" id="userDeleteConfirmBtn">حذف قطعی</button>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.querySelectorAll('.btn-user-del').forEach((btn) => {
    btn.addEventListener('click', () => {
        const uname = btn.dataset.username || '';
        document.getElementById('userDeleteModalBody').textContent = `آیا از حذف کاربر «${uname}» اطمینان دارید؟`;
        const confirmBtn = document.getElementById('userDeleteConfirmBtn');
        const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('userDeleteModal'));
        confirmBtn.onclick = () => {
            modal.hide();
            btn.closest('form').submit();
        };
        modal.show();
    });
});
</script>

<?php require_once 'includes/footer.php'; ?>