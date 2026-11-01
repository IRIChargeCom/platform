<?php
$page_title = "مدیریت کاربران";
require_once 'includes/header.php';
require_once 'api_client.php';

// Access Control (New RBAC)
$user_perms = $_SESSION['user_permissions'] ?? [];
if (!in_array('users_manage', $user_perms) && $_SESSION['user_role'] !== 'admin') { // Fallback for super admin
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

// Handle Form Submission (Add User)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create') {
    $payload = [
        'action' => 'create',
        'username' => $_POST['username'],
        'password' => $_POST['password'],
        'role_id' => $_POST['role_id'], // Send ID
        'full_name' => $_POST['full_name']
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
        <h1><?php echo $page_title; ?></h1>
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
                                <th>نقش</th>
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
                                        <td data-label="نقش">
                                            <span class="badge bg-info text-dark"><?= htmlspecialchars($user['role_name'] ?? 'نامشخص'); ?></span>
                                        </td>
                                        <td data-label="عملیات">
                                            <?php if($user['username'] !== 'admin' && $user['username'] !== $_SESSION['username']): ?>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('آیا مطمئن هستید؟');">
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="id" value="<?= $user['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger">حذف</button>
                                                </form>
                                            <?php else: ?>
                                                <span class="text-muted small">غیرقابل حذف</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr><td colspan="5" class="text-center text-muted p-3">کاربری یافت نشد.</td></tr>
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
                            <label class="form-label">نقش کاربری</label>
                            <select name="role_id" class="form-select" required>
                                <option value="">انتخاب نقش...</option>
                                <?php foreach ($roles as $r): ?>
                                    <option value="<?= $r['id']; ?>"><?= htmlspecialchars($r['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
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
</div>

<?php require_once 'includes/footer.php'; ?>