<?php
$page_title = "گزارش پیگیری تطبیق دسته‌بندی‌های ووکامرس";
require_once 'includes/header.php';
require_once 'api_client.php';

// کنترل دسترسی
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    echo '<div class="alert alert-danger mt-4">دسترسی غیرمجاز. این صفحه مخصوص مدیر سیستم است.</div>';
    require_once 'includes/footer.php';
    exit();
}

$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$limit = 50;
$offset = ($page - 1) * $limit;
$search = $_GET['search'] ?? '';
$onlyFallback = isset($_GET['only_fallback']) && $_GET['only_fallback'] == '1';

// پاکسازی لاگ‌ها
if (isset($_POST['cleanup'])) {
    $days = (int)($_POST['days'] ?? 60);
    $cleanupRes = call_api('POST', '/woo_category_sync_logs.php', ['action' => 'cleanup', 'days' => $days]);
    if ($cleanupRes['status_code'] == 200) {
        echo "<div class='alert alert-success alert-dismissible fade show'>
                " . htmlspecialchars($cleanupRes['body']['message'] ?? 'پاکسازی انجام شد.') . "
                <button type='button' class='btn-close' data-bs-dismiss='alert'></button>
              </div>";
    }
}

// تغییر وضعیت لاگینگ از طریق POST
if (isset($_POST['toggle_logging'])) {
    $newStatus = (int)$_POST['logging_status'] === 1;
    call_api('POST', '/woo_category_sync_logs.php', ['action' => 'toggle_logging', 'enabled' => $newStatus]);
}

$logs = [];
$total_logs = 0;
$fallback_count = 0;
$logging_enabled = true;
$error_message = null;

try {
    $params = ['limit' => $limit, 'offset' => $offset];
    if (!empty($search)) $params['search'] = $search;
    if ($onlyFallback) $params['only_fallback'] = 1;

    $resp = call_api('GET', '/woo_category_sync_logs.php?' . http_build_query($params));
    if ($resp['status_code'] == 200 && !empty($resp['body'])) {
        $logs = $resp['body']['data'] ?? [];
        $total_logs = (int)($resp['body']['total'] ?? 0);
        $fallback_count = (int)($resp['body']['fallback_count'] ?? 0);
        $logging_enabled = (bool)($resp['body']['logging_enabled'] ?? true);
    }
} catch (Exception $e) {
    $error_message = "خطا در دریافت لاگ‌ها: " . $e->getMessage();
}

$total_pages = ceil($total_logs / $limit);
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
    <div>
        <h1 class="h3 mb-1"><i class="bi bi-journal-check text-primary me-2"></i><?php echo $page_title; ?></h1>
        <p class="text-muted mb-0">ردیابی و بررسی تطبیق هوشمند دسته‌بندی‌ها، زیردسته‌ها و تگ‌های فیلتر در زمان ارسال به ووکامرس</p>
    </div>
    <div class="d-flex gap-2 align-items-center">
        <!-- کلید روشن/خاموش لاگینگ -->
        <form method="POST" class="d-inline">
            <input type="hidden" name="toggle_logging" value="1">
            <input type="hidden" name="logging_status" value="<?= $logging_enabled ? '0' : '1' ?>">
            <button type="submit" class="btn <?= $logging_enabled ? 'btn-success' : 'btn-outline-danger' ?> d-flex align-items-center gap-2">
                <i class="bi <?= $logging_enabled ? 'bi-toggle2-on' : 'bi-toggle2-off' ?> fs-5"></i>
                <span>سیستم لاگینگ: <strong><?= $logging_enabled ? 'روشن (در حال ثبت)' : 'خاموش' ?></strong></span>
            </button>
        </form>
        <a href="categories.php" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-right me-1"></i> بازگشت به دسته‌بندی‌ها
        </a>
    </div>
</div>

<?php if ($error_message): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($error_message) ?></div>
<?php endif; ?>

<!-- کارت‌های آمار و گزارش سریع -->
<div class="row g-3 mb-4">
    <div class="col-md-4">
        <div class="card shadow-sm border-0 border-start border-primary border-4">
            <div class="card-body p-3 d-flex justify-content-between align-items-center">
                <div>
                    <span class="text-muted small d-block">کل همگام‌سازی‌های ثبت‌شده</span>
                    <span class="h4 mb-0 fw-bold"><?= number_format($total_logs) ?></span>
                </div>
                <div class="bg-primary bg-opacity-10 p-3 rounded-circle text-primary">
                    <i class="bi bi-cloud-arrow-up fs-4"></i>
                </div>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card shadow-sm border-0 border-start border-warning border-4">
            <div class="card-body p-3 d-flex justify-content-between align-items-center">
                <div>
                    <span class="text-muted small d-block">موارد بازگشت به والد (Fallback)</span>
                    <span class="h4 mb-0 fw-bold text-warning"><?= number_format($fallback_count) ?></span>
                </div>
                <div class="bg-warning bg-opacity-10 p-3 rounded-circle text-warning">
                    <i class="bi bi-diagram-3 fs-4"></i>
                </div>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card shadow-sm border-0 border-start border-success border-4">
            <div class="card-body p-3 d-flex justify-content-between align-items-center">
                <div>
                    <span class="text-muted small d-block">وضعیت حفاظت صف</span>
                    <span class="h5 mb-0 fw-bold text-success">
                        <i class="bi bi-shield-check me-1"></i> فعال و ایمن
                    </span>
                </div>
                <div class="bg-success bg-opacity-10 p-3 rounded-circle text-success">
                    <i class="bi bi-check2-all fs-4"></i>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- فیلتر و جستجو -->
<div class="card shadow-sm border-0 mb-4">
    <div class="card-body p-3 d-flex justify-content-between align-items-center flex-wrap gap-3">
        <form method="GET" class="d-flex gap-2 flex-grow-1 align-items-center flex-wrap">
            <div class="input-group" style="max-width: 380px;">
                <span class="input-group-text bg-light"><i class="bi bi-search"></i></span>
                <input type="text" name="search" class="form-control" placeholder="جستجو بر اساس SKU، نام کالا یا دسته..." value="<?= htmlspecialchars($search) ?>">
            </div>

            <div class="form-check form-switch ms-2">
                <input class="form-check-input" type="checkbox" name="only_fallback" value="1" id="chkFallback" 
                       <?= $onlyFallback ? 'checked' : '' ?> onchange="this.form.submit()">
                <label class="form-check-label fw-bold text-warning" for="chkFallback">
                    فقط نمایش مواردی که به والد Fallback شدند
                </label>
            </div>

            <button type="submit" class="btn btn-primary px-3">اعمال فیلتر</button>
            <?php if (!empty($search) || $onlyFallback): ?>
                <a href="woo_category_sync_logs.php" class="btn btn-outline-secondary">پاک کردن فیلتر</a>
            <?php endif; ?>
        </form>

        <!-- فرم پاکسازی لاگ‌ها -->
        <form method="POST" class="d-flex gap-2 align-items-center" onsubmit="return confirm('آیا از حذف لاگ‌های قدیمی اطمینان دارید؟');">
            <input type="hidden" name="cleanup" value="1">
            <span class="text-muted small text-nowrap">پاکسازی قدیمی‌تر از:</span>
            <input type="number" name="days" class="form-control form-control-sm text-center" value="60" style="width: 70px;">
            <span class="text-muted small text-nowrap">روز</span>
            <button type="submit" class="btn btn-outline-danger btn-sm text-nowrap">
                <i class="bi bi-trash"></i> پاکسازی
            </button>
        </form>
    </div>
</div>

<!-- جدول لاگ‌ها -->
<div class="card shadow-sm border-0">
    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
        <span class="fw-bold">گزارش تطبیق کالاهای ارسال‌شده به ووکامرس</span>
        <span class="badge bg-secondary"><?= number_format($total_logs) ?> رکورد</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th style="width: 80px;">شناسه</th>
                        <th>محصول (SKU و نام)</th>
                        <th>دسته‌بندی در سرور مرکزی</th>
                        <th>وضعیت تطبیق در ووکامرس</th>
                        <th>تگ‌های اعمال‌شده</th>
                        <th style="width: 150px;">تاریخ و ساعت</th>
                        <th style="width: 100px;">وضعیت</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($logs)): ?>
                        <?php foreach ($logs as $log): ?>
                            <tr>
                                <td class="text-muted fw-bold">#<?= htmlspecialchars($log['id']) ?></td>
                                <td>
                                    <div class="fw-bold text-dark"><?= htmlspecialchars($log['product_name'] ?? 'بدون نام') ?></div>
                                    <code class="text-primary small" dir="ltr"><?= htmlspecialchars($log['sku']) ?></code>
                                </td>
                                <td>
                                    <span class="badge bg-light text-dark border">
                                        <?= htmlspecialchars($log['central_category_name'] ?? "دسته #{$log['central_category_id']}") ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if (!empty($log['is_fallback'])): ?>
                                        <div class="text-warning fw-bold small">
                                            <i class="bi bi-arrow-return-left me-1"></i> جایگزین والد:
                                            <span class="badge bg-warning bg-opacity-25 text-dark border border-warning">
                                                <?= htmlspecialchars($log['fallback_parent_name'] ?? 'والد') ?> (Woo #<?= htmlspecialchars($log['woo_category_id'] ?? 'N/A') ?>)
                                            </span>
                                        </div>
                                        <small class="text-muted d-block" style="font-size: 0.75rem;">(زیردسته نقشه مستقیم نداشت، با والد ارسال شد)</small>
                                    <?php else: ?>
                                        <span class="badge bg-success bg-opacity-10 text-success border border-success">
                                            <i class="bi bi-check-circle me-1"></i> مستقیم (Woo #<?= htmlspecialchars($log['woo_category_id'] ?? 'N/A') ?>)
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php 
                                        $tags = !empty($log['applied_tags']) ? json_decode($log['applied_tags'], true) : [];
                                        if (is_array($tags) && !empty($tags)):
                                            $preview = array_slice($tags, 0, 3);
                                            foreach ($preview as $t):
                                    ?>
                                                <span class="badge bg-secondary-subtle text-secondary me-1"><?= htmlspecialchars($t) ?></span>
                                            <?php endforeach; ?>
                                            <?php if (count($tags) > 3): ?>
                                                <span class="badge bg-light text-muted" title="<?= htmlspecialchars(implode(', ', $tags)) ?>">+<?= count($tags) - 3 ?></span>
                                            <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-muted small">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-muted small" dir="ltr">
                                    <?= htmlspecialchars($log['created_at']) ?>
                                </td>
                                <td>
                                    <?php if ($log['status'] === 'SUCCESS'): ?>
                                        <span class="badge bg-success">موفق</span>
                                    <?php else: ?>
                                        <span class="badge bg-danger" title="<?= htmlspecialchars($log['details'] ?? '') ?>">خطا</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="7" class="text-center py-5 text-muted">
                                <i class="bi bi-journal-x fs-1 d-block mb-2 text-secondary opacity-50"></i>
                                هیچ رکوردی در این بخش یافت نشد. به محض ارسال کالاها به ووکامرس، گزارش آن در این جدول ثبت می‌گردد.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- صفحه‌بندی -->
    <?php if ($total_pages > 1): ?>
        <div class="card-footer bg-white py-3 d-flex justify-content-center">
            <nav>
                <ul class="pagination mb-0">
                    <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                        <li class="page-item <?= ($i == $page) ? 'active' : '' ?>">
                            <a class="page-link" href="?page=<?= $i ?><?= !empty($search) ? '&search=' . urlencode($search) : '' ?><?= $onlyFallback ? '&only_fallback=1' : '' ?>">
                                <?= $i ?>
                            </a>
                        </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        </div>
    <?php endif; ?>
</div>

<?php require_once 'includes/footer.php'; ?>
