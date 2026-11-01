<?php
$page_title = "صف همگام‌سازی ووکامرس";
require_once 'includes/header.php';
require_once 'api_client.php';

// Access Control
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    echo '<div class="alert alert-danger mt-3">دسترسی غیرمجاز. این صفحه مخصوص مدیر سیستم است.</div>';
    require_once 'includes/footer.php';
    exit();
}

$queue_data = ['items' => [], 'total_items' => 0, 'page' => 1, 'total_pages' => 1];
$error_message = null;
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 15;

// Setup filters for the API call
$filters = ['page' => $page, 'limit' => $limit];
if (!empty($_GET['search'])) {
    $filters['search'] = $_GET['search'];
}
if (!empty($_GET['status'])) {
    $filters['status'] = $_GET['status'];
}

try {
    // Call the new WooCommerce queue API
    $queue_data = api_get('/woocommerce_queue.php', $filters);
} catch (Exception $e) {
    $error_message = "خطا در دریافت اطلاعات صف: " . $e->getMessage();
}

$queue_items = $queue_data['items'] ?? [];
$total_items = $queue_data['total_items'] ?? 0;
$total_pages = $queue_data['total_pages'] ?? 1;

function get_status_badge_class($status) {
    switch ($status) {
        case 'PENDING':
            return 'bg-primary';
        case 'SYNCING':
            return 'bg-warning text-dark';
        case 'FAILED':
            return 'bg-danger';
        case 'SYNCED':
            return 'bg-success';
        default:
            return 'bg-secondary';
    }
}
?>

<h1 class="mb-4"><?php echo $page_title; ?></h1>

<?php if ($error_message): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($error_message) ?></div>
<?php endif; ?>

<!-- Filter Form -->
<div class="card mb-4">
    <div class="card-header">فیلتر صف</div>
    <div class="card-body">
        <form action="woocommerce_queue.php" method="GET">
            <div class="row align-items-end">
                <div class="col-md-5">
                    <label for="search" class="form-label">جستجو بر اساس SKU</label>
                    <input type="text" id="search" name="search" class="form-control" value="<?= htmlspecialchars($_GET['search'] ?? ''); ?>">
                </div>
                <div class="col-md-5">
                    <label for="status" class="form-label">وضعیت</label>
                    <select id="status" name="status" class="form-select">
                        <option value="">همه وضعیت‌ها</option>
                        <option value="PENDING" <?= (($_GET['status'] ?? '') == 'PENDING') ? 'selected' : ''; ?>>در انتظار</option>
                        <option value="FAILED" <?= (($_GET['status'] ?? '') == 'FAILED') ? 'selected' : ''; ?>>ناموفق</option>
                        <option value="SYNCED" <?= (($_GET['status'] ?? '') == 'SYNCED') ? 'selected' : ''; ?>>همگام شده</option>
                        <option value="SYNCING" <?= (($_GET['status'] ?? '') == 'SYNCING') ? 'selected' : ''; ?>>در حال همگام‌سازی</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-primary w-100">فیلتر</button>
                </div>
            </div>
        </form>
    </div>
    <div class="card-footer d-flex justify-content-between">
        <button id="clear-queue-btn" class="btn btn-danger">پاک کردن کل صف</button>
        <button id="process-queue-btn" class="btn btn-success">
            <i class="bi bi-play-fill"></i> پردازش دستی صف (همین الان)
        </button>
    </div>
</div>

<!-- Queue Table -->
<div class="card">
    <div class="card-header">آیتم‌های موجود در صف</div>
    <div class="card-body">
        <table class="table table-striped table-hover">
            <thead>
                <tr>
                    <th>SKU</th>
                    <th>وضعیت</th>
                    <th>تعداد تلاش</th>
                    <th>آخرین خطا</th>
                    <th>آخرین بروزرسانی</th>
                    <th>عملیات</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($queue_items)): ?>
                    <?php foreach ($queue_items as $item): ?>
                        <tr>
                            <td><?= htmlspecialchars($item['sku']); ?></td>
                            <td><span class="badge <?= get_status_badge_class($item['status']); ?>"><?= htmlspecialchars($item['status']); ?></span></td>
                            <td><?= htmlspecialchars($item['attempts']); ?></td>
                            <td style="max-width: 300px; overflow-wrap: break-word;"><?= htmlspecialchars($item['last_error'] ?? '-'); ?></td>
                            <td><?= htmlspecialchars($item['updated_at']); ?></td>
                            <td>
                                <?php if ($item['status'] === 'FAILED'): ?>
                                    <button class="btn btn-sm btn-success retry-btn" data-id="<?= $item['id']; ?>">تلاش مجدد</button>
                                <?php endif; ?>
                                <button class="btn btn-sm btn-danger delete-btn" data-id="<?= $item['id']; ?>">حذف</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted">هیچ آیتمی در صف یافت نشد.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="card-footer">
        <nav aria-label="Page navigation">
            <ul class="pagination justify-content-center">
                <?php if ($page > 1): ?>
                    <li class="page-item"><a class="page-link" href="?page=<?= $page - 1 ?>&search=<?= htmlspecialchars($_GET['search'] ?? '') ?>&status=<?= htmlspecialchars($_GET['status'] ?? '') ?>">قبلی</a></li>
                <?php endif; ?>
                <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                    <li class="page-item <?= ($i == $page) ? 'active' : '' ?>"><a class="page-link" href="?page=<?= $i ?>&search=<?= htmlspecialchars($_GET['search'] ?? '') ?>&status=<?= htmlspecialchars($_GET['status'] ?? '') ?>"><?= $i ?></a></li>
                <?php endfor; ?>
                <?php if ($page < $total_pages): ?>
                    <li class="page-item"><a class="page-link" href="?page=<?= $page + 1 ?>&search=<?= htmlspecialchars($_GET['search'] ?? '') ?>&status=<?= htmlspecialchars($_GET['status'] ?? '') ?>">بعدی</a></li>
                <?php endif; ?>
            </ul>
        </nav>
    </div>
</div>

<script>
(function() {
    const initWooQueue = function() {
        const apiBaseUrl = '<?php echo rtrim(API_BASE_URL, '/'); ?>';
        const apiKey = '<?php echo UI_API_KEY; ?>';

        // Guard clause
        if (!document.getElementById('clear-queue-btn')) return;

        // Generic function to perform an action on the queue
        function performQueueAction(action, id = null, confirmMessage) {
            if (confirm(confirmMessage)) {
                const body = { action: action };
                if (id) {
                    body.id = id;
                }

                // UI Feedback for manual process
                const processBtn = document.getElementById('process-queue-btn');
                let originalText = '';
                if (action === 'process_manual' && processBtn) {
                    originalText = processBtn.innerHTML;
                    processBtn.disabled = true;
                    processBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال پردازش...';
                }

                fetch(`${apiBaseUrl}/woocommerce_queue.php`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-Api-Key': apiKey
                    },
                    body: JSON.stringify(body)
                })
                .then(async response => {
                    const text = await response.text();
                    try {
                        return JSON.parse(text);
                    } catch (e) {
                        // Show the actual server error in alert for debugging
                        // Strip HTML tags for cleaner alert
                        const cleanText = text.replace(/<[^>]*>?/gm, ''); 
                        throw new Error('پاسخ نامعتبر از سرور:\n' + cleanText.substring(0, 300) + '...');
                    }
                })
                .then(data => {
                    if (data.success) {
                        alert(data.message || 'عملیات با موفقیت انجام شد.');
                        // Use window.location.reload() for full refresh to update table
                        // Or re-fetch via PJAX if we implement a reload function
                        window.location.reload();
                    } else {
                        alert('خطا در انجام عملیات: ' + (data.error || 'خطای نامشخص'));
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    alert('خطا: \n' + error.message);
                })
                .finally(() => {
                    if (action === 'process_manual' && processBtn) {
                        processBtn.disabled = false;
                        processBtn.innerHTML = originalText;
                    }
                });
            }
        }

        // Event listeners
        const clearBtn = document.getElementById('clear-queue-btn');
        if(clearBtn) clearBtn.onclick = function() {
            performQueueAction('clear_all', null, 'آیا مطمئن هستید که می‌خواهید کل صف را پاک کنید؟ این عملیات غیرقابل بازگشت است.');
        };

        const processBtn = document.getElementById('process-queue-btn');
        if(processBtn) processBtn.onclick = function() {
            performQueueAction('process_manual', null, 'آیا می‌خواهید صف را همین الان به صورت دستی پردازش کنید؟ ممکن است چند ثانیه طول بکشد.');
        };

        document.querySelectorAll('.retry-btn').forEach(button => {
            button.onclick = function() {
                const itemId = this.dataset.id;
                performQueueAction('retry', itemId, 'آیا مطمئن هستید که می‌خواهید برای این آیتم تلاش مجدد انجام شود؟');
            };
        });

        document.querySelectorAll('.delete-btn').forEach(button => {
            button.onclick = function() {
                const itemId = this.dataset.id;
                performQueueAction('delete', itemId, 'آیا مطمئن هستید که می‌خواهید این آیتم را حذف کنید؟');
            };
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initWooQueue);
    } else {
        initWooQueue();
    }
})();
</script>

<?php require_once 'includes/footer.php'; ?>
