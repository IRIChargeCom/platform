<?php
$page_title = "لاگ فعالیت کاربران";
require_once 'includes/header.php';
require_once 'api_client.php';

// Access Control
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    echo '<div class="alert alert-danger mt-4">دسترسی غیرمجاز.</div>';
    require_once 'includes/footer.php';
    exit();
}

$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 50;
$offset = ($page - 1) * $limit;
$search = $_GET['search'] ?? '';

// Handle Cleanup
if (isset($_POST['cleanup'])) {
    $days = (int)$_POST['days'];
    $result = call_api('DELETE', "/activity_logs.php?days=$days");
    if (isset($result['body']['success']) && $result['body']['success']) {
        echo "<div class='alert alert-success'>لاگ‌های قدیمی‌تر از $days روز پاک شدند.</div>";
    } else {
        echo "<div class='alert alert-danger'>خطا در پاک‌سازی.</div>";
    }
}

// Fetch Logs
$logs = [];
$total_logs = 0;
try {
    $params = ['limit' => $limit, 'offset' => $offset];
    if ($search) $params['search'] = $search;
    
    $response = api_get('/activity_logs.php', $params);
    $logs = $response['data'] ?? [];
    $total_logs = $response['total'] ?? 0;
    
} catch (Exception $e) {
    echo "<div class='alert alert-danger'>خطا در دریافت لاگ‌ها: " . $e->getMessage() . "</div>";
}

$total_pages = ceil($total_logs / $limit);
?>

<h1 class="mb-4 text-primary"><i class="bi bi-clock-history me-2"></i>گزارش فعالیت‌ها</h1>

<div class="card mb-4">
    <div class="card-body d-flex justify-content-between align-items-center flex-wrap gap-3">
        <!-- Search -->
        <form method="GET" class="d-flex gap-2 flex-grow-1">
            <input type="text" name="search" class="form-control" placeholder="جستجو در نام کاربر، نوع عملیات یا جزئیات..." value="<?= htmlspecialchars($search) ?>">
            <button type="submit" class="btn btn-info">جستجو</button>
        </form>

        <!-- Cleanup -->
        <form method="POST" class="d-flex gap-2 align-items-center" onsubmit="return confirm('آیا مطمئن هستید؟ این عملیات قابل بازگشت نیست.');">
            <label class="text-nowrap">پاک کردن قدیمی‌تر از:</label>
            <input type="number" name="days" class="form-control" value="100" style="width: 80px;">
            <span class="text-nowrap">روز</span>
            <button type="submit" name="cleanup" class="btn btn-outline-danger">اجرا</button>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <table class="table table-striped mb-0 table-responsive-card">
            <thead class="table-dark">
                <tr>
                    <th>شناسه</th>
                    <th>کاربر</th>
                    <th>عملیات</th>
                    <th>جزئیات</th>
                    <th>IP</th>
                    <th>زمان</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($logs)): ?>
                    <tr><td colspan="6" class="text-center p-4 text-muted">هیچ رکوردی یافت نشد.</td></tr>
                <?php else: ?>
                    <?php foreach ($logs as $log): ?>
                        <tr>
                            <td data-label="شناسه"><?= $log['id'] ?></td>
                            <td data-label="کاربر">
                                <span class="fw-bold"><?= htmlspecialchars($log['username'] ?? 'Guest') ?></span>
                                <?php if($log['user_id']) echo "<small class='text-muted ms-1'>(ID: {$log['user_id']})</small>"; ?>
                            </td>
                            <td data-label="عملیات"><span class="badge bg-secondary"><?= htmlspecialchars($log['action']) ?></span></td>
                            <td data-label="جزئیات" class="small text-wrap" style="max-width: 400px;"><?= htmlspecialchars($log['details']) ?></td>
                            <td data-label="IP" class="small font-monospace"><?= $log['ip_address'] ?></td>
                            <td data-label="زمان" dir="ltr" class="text-end small"><?= $log['created_at'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Pagination -->
<?php if ($total_pages > 1): ?>
<nav class="mt-4">
    <ul class="pagination justify-content-center">
        <?php for ($i = 1; $i <= $total_pages; $i++): ?>
            <li class="page-item <?= ($i == $page) ? 'active' : '' ?>">
                <a class="page-link" href="?page=<?= $i ?>&search=<?= urlencode($search) ?>"><?= $i ?></a>
            </li>
        <?php endfor; ?>
    </ul>
</nav>
<?php endif; ?>

<?php require_once 'includes/footer.php'; ?>
