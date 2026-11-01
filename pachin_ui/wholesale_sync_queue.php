<?php
$page_title = "صف همگام‌سازی عمده";
require_once 'includes/header.php';
require_once 'api_client.php';

// Access Control
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    echo '<div class="alert alert-danger mt-3">دسترسی غیرمجاز. این صفحه مخصوص مدیر سیستم است.</div>';
    require_once 'includes/footer.php';
    exit();
}

$queue_data = ['items' => [], 'total_items' => 0, 'page' => 1, 'total_pages' => 1, 'status_summary' => []];
$error_message = null;
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 20;

$filters = ['page' => $page, 'limit' => $limit, 'target_system' => 'woocommerce'];
if (!empty($_GET['entity_type'])) $filters['entity_type'] = $_GET['entity_type'];
if (!empty($_GET['status']))      $filters['status']      = $_GET['status'];

try {
    $queue_data = api_get('/sync_queue.php', $filters);
} catch (Exception $e) {
    $error_message = "خطا در دریافت صف: " . $e->getMessage();
}

$items       = $queue_data['items'] ?? [];
$total_items = $queue_data['total_items'] ?? 0;
$total_pages = $queue_data['total_pages'] ?? 1;
$summary     = $queue_data['status_summary'] ?? [];

function get_sync_status_badge($status) {
    return match ($status) {
        'pending'    => '<span class="badge bg-primary">در انتظار</span>',
        'processing' => '<span class="badge bg-warning text-dark">در حال پردازش</span>',
        'completed'  => '<span class="badge bg-success">تکمیل شده</span>',
        'failed'     => '<span class="badge bg-danger">خطا</span>',
        default      => '<span class="badge bg-secondary">' . htmlspecialchars($status) . '</span>',
    };
}

function get_entity_icon($type) {
    return match ($type) {
        'price'     => '<i class="bi bi-currency-dollar text-success"></i>',
        'inventory' => '<i class="bi bi-box-seam text-info"></i>',
        default     => '<i class="bi bi-question-circle text-muted"></i>',
    };
}
?>

<h1 class="mb-4"><?= htmlspecialchars($page_title) ?></h1>

<?php if ($error_message): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($error_message) ?></div>
<?php endif; ?>

<!-- Status Summary Cards -->
<div class="row mb-4">
    <div class="col-6 col-md-3">
        <div class="card text-center">
            <div class="card-body py-3">
                <div class="fs-3 fw-bold text-primary"><?= $summary['pending'] ?? 0 ?></div>
                <small class="text-muted">در انتظار</small>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card text-center">
            <div class="card-body py-3">
                <div class="fs-3 fw-bold text-warning"><?= $summary['processing'] ?? 0 ?></div>
                <small class="text-muted">در حال پردازش</small>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card text-center">
            <div class="card-body py-3">
                <div class="fs-3 fw-bold text-success"><?= $summary['completed'] ?? 0 ?></div>
                <small class="text-muted">تکمیل شده</small>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card text-center">
            <div class="card-body py-3">
                <div class="fs-3 fw-bold text-danger"><?= $summary['failed'] ?? 0 ?></div>
                <small class="text-muted">خطا</small>
            </div>
        </div>
    </div>
</div>

<!-- Filter + Actions -->
<div class="card mb-4">
    <div class="card-header">فیلتر و عملیات</div>
    <div class="card-body">
        <form method="GET" class="row g-3 align-items-end">
            <div class="col-md-3">
                <label class="form-label">نوع</label>
                <select name="entity_type" class="form-select">
                    <option value="">همه</option>
                    <option value="price" <?= ($_GET['entity_type'] ?? '') === 'price' ? 'selected' : '' ?>>💰 قیمت</option>
                    <option value="inventory" <?= ($_GET['entity_type'] ?? '') === 'inventory' ? 'selected' : '' ?>>📦 موجودی</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label">وضعیت</label>
                <select name="status" class="form-select">
                    <option value="">همه</option>
                    <option value="pending" <?= ($_GET['status'] ?? '') === 'pending' ? 'selected' : '' ?>>در انتظار</option>
                    <option value="processing" <?= ($_GET['status'] ?? '') === 'processing' ? 'selected' : '' ?>>در حال پردازش</option>
                    <option value="failed" <?= ($_GET['status'] ?? '') === 'failed' ? 'selected' : '' ?>>خطا</option>
                    <option value="completed" <?= ($_GET['status'] ?? '') === 'completed' ? 'selected' : '' ?>>تکمیل شده</option>
                </select>
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-primary w-100">فیلتر</button>
            </div>
        </form>
    </div>
    <div class="card-footer d-flex justify-content-between flex-wrap gap-2">
        <button id="clear-queue-btn" class="btn btn-outline-danger btn-sm">
            <i class="bi bi-trash"></i> پاک‌سازی تکمیل‌شده‌ها
        </button>
        <button id="process-queue-btn" class="btn btn-success btn-sm">
            <i class="bi bi-play-fill"></i> پردازش دستی (همین الان)
        </button>
    </div>
</div>

<!-- Queue Table -->
<div class="card">
    <div class="card-header">آیتم‌های صف (<?= number_format($total_items) ?> مورد)</div>
    <div class="card-body p-0">
        <div class="table-responsive table-responsive-card">
            <table class="table table-striped table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>شناسه</th>
                        <th>نوع</th>
                        <th>شناسه موجودیت</th>
                        <th>وضعیت</th>
                        <th>تلاش</th>
                        <th>محتوا</th>
                        <th>آخرین خطا</th>
                        <th>تاریخ</th>
                        <th>عملیات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($items)): foreach ($items as $item): ?>
                        <tr>
                            <td data-label="شناسه"><?= (int)$item['id'] ?></td>
                            <td data-label="نوع">
                                <?= get_entity_icon($item['entity_type']) ?>
                                <?= htmlspecialchars($item['entity_type']) ?>
                            </td>
                            <td data-label="شناسه موجودیت">
                                <span class="badge bg-secondary"><?= htmlspecialchars($item['entity_id'] ?? '-') ?></span>
                            </td>
                            <td data-label="وضعیت"><?= get_sync_status_badge($item['status']) ?></td>
                            <td data-label="تلاش"><?= (int)($item['attempts'] ?? 0) ?></td>
                            <td data-label="محتوا">
                                <?php
                                    $payload = json_decode($item['payload'] ?? '{}', true);
                                    if (!empty($payload['variation_id'])) {
                                        echo "Var: " . (int)$payload['variation_id'];
                                    }
                                    if (isset($payload['regular_price'])) {
                                        echo " | قیمت: " . number_format((float)$payload['regular_price']);
                                    }
                                    if (isset($payload['stock_quantity'])) {
                                        echo " | موجودی: " . (int)$payload['stock_quantity'];
                                    }
                                ?>
                            </td>
                            <td data-label="آخرین خطا" style="max-width: 200px; overflow-wrap: break-word;">
                                <?php if (!empty($item['last_error'])): ?>
                                    <small class="text-danger"><?= htmlspecialchars(mb_substr($item['last_error'], 0, 100)) ?></small>
                                <?php else: ?>
                                    <span class="text-muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="تاریخ">
                                <small><?= htmlspecialchars($item['created_at'] ?? $item['processed_at'] ?? '-') ?></small>
                            </td>
                            <td data-label="عملیات">
                                <?php if ($item['status'] === 'failed'): ?>
                                    <button class="btn btn-sm btn-success retry-btn" data-id="<?= (int)$item['id'] ?>">
                                        <i class="bi bi-arrow-clockwise"></i>
                                    </button>
                                <?php endif; ?>
                                <button class="btn btn-sm btn-danger delete-btn" data-id="<?= (int)$item['id'] ?>">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="9" class="text-center text-muted py-4">
                                <i class="bi bi-inbox fs-1 d-block mb-2"></i>
                                صف خالی است — هیچ آیتمی برای همگام‌سازی وجود ندارد.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php if ($total_pages > 1): ?>
    <div class="card-footer">
        <nav>
            <ul class="pagination justify-content-center mb-0">
                <?php if ($page > 1): ?>
                    <li class="page-item"><a class="page-link" href="?page=<?= $page - 1 ?>&entity_type=<?= htmlspecialchars($_GET['entity_type'] ?? '') ?>&status=<?= htmlspecialchars($_GET['status'] ?? '') ?>">قبلی</a></li>
                <?php endif; ?>
                <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                    <li class="page-item <?= ($i == $page) ? 'active' : '' ?>">
                        <a class="page-link" href="?page=<?= $i ?>&entity_type=<?= htmlspecialchars($_GET['entity_type'] ?? '') ?>&status=<?= htmlspecialchars($_GET['status'] ?? '') ?>"><?= $i ?></a>
                    </li>
                <?php endfor; ?>
                <?php if ($page < $total_pages): ?>
                    <li class="page-item"><a class="page-link" href="?page=<?= $page + 1 ?>&entity_type=<?= htmlspecialchars($_GET['entity_type'] ?? '') ?>&status=<?= htmlspecialchars($_GET['status'] ?? '') ?>">بعدی</a></li>
                <?php endif; ?>
            </ul>
        </nav>
    </div>
    <?php endif; ?>
</div>

<script>
(function() {
    const apiBaseUrl = '<?php echo rtrim(API_BASE_URL, '/'); ?>';
    const apiKey = '<?php echo UI_API_KEY; ?>';

    function doAction(action, id = null, confirmMsg) {
        if (!confirm(confirmMsg)) return;

        const body = { action: action };
        if (id) body.id = id;

        const processBtn = document.getElementById('process-queue-btn');
        let orig = '';
        if (action === 'process_now' && processBtn) {
            orig = processBtn.innerHTML;
            processBtn.disabled = true;
            processBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال پردازش...';
        }

        fetch(`${apiBaseUrl}/sync_queue.php`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Api-Key': apiKey },
            body: JSON.stringify(body)
        })
        .then(async r => {
            const text = await r.text();
            try { return JSON.parse(text); }
            catch(e) { throw new Error('پاسخ نامعتبر:\n' + text.substring(0, 300)); }
        })
        .then(data => {
            if (data.success) {
                alert(data.message || 'عملیات موفق');
                window.location.reload();
            } else {
                alert('خطا: ' + (data.error || 'نامشخص'));
            }
        })
        .catch(err => alert('خطا: ' + err.message))
        .finally(() => {
            if (action === 'process_now' && processBtn) {
                processBtn.disabled = false;
                processBtn.innerHTML = orig;
            }
        });
    }

    document.getElementById('clear-queue-btn')?.addEventListener('click', () =>
        doAction('clear_all', null, 'آیتم‌های تکمیل/خطا پاک شوند؟'));

    document.getElementById('process-queue-btn')?.addEventListener('click', () =>
        doAction('process_now', null, 'صف را همین الان پردازش کنم؟'));

    document.querySelectorAll('.retry-btn').forEach(btn =>
        btn.addEventListener('click', () => doAction('retry', btn.dataset.id, 'تلاش مجدد؟')));

    document.querySelectorAll('.delete-btn').forEach(btn =>
        btn.addEventListener('click', () => doAction('delete', btn.dataset.id, 'حذف شود؟')));
})();
</script>

<?php require_once 'includes/footer.php'; ?>
