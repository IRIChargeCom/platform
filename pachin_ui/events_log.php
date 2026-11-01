<?php
$page_title = "مدیریت لاگ رویدادها";
require_once 'includes/header.php';
require_once 'api_client.php';

// Access Control
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    echo '<div class="container mt-5"><div class="alert alert-danger shadow-sm"><i class="bi bi-lock-fill me-2"></i>دسترسی غیرمجاز. این صفحه مخصوص مدیران است.</div></div>';
    require_once 'includes/footer.php';
    exit();
}

$log_data = ['items' => [], 'total_items' => 0];
$error_message = null;
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 20;

$filters = ['page' => $page, 'limit' => $limit];
if (!empty($_GET['event_type'])) {
    $filters['event_type'] = $_GET['event_type'];
}
if (!empty($_GET['source'])) {
    $filters['source'] = $_GET['source'];
}
// Add new filter for hiding no-change events
$hide_no_change = isset($_GET['hide_no_change']) && $_GET['hide_no_change'] == '1';
if ($hide_no_change) {
    // Note: The backend API /events_log.php needs to support this filter logic (WHERE payload NOT LIKE '%No inventory change%')
    // For now, we might have to filter in UI if API doesn't support it, but ideally pass it.
    // Let's assume we update the API or filter client-side if API ignores it.
    // For now, let's pass it.
    $filters['hide_no_change'] = '1';
}

try {
    $log_data = api_get('/events_log.php', $filters);
} catch (Exception $e) {
    $error_message = "خطا در دریافت لاگ‌ها: " . $e->getMessage();
}

$log_items = $log_data['items'] ?? [];
$total_items = $log_data['total_items'] ?? 0;
$total_pages = ceil($total_items / $limit);

function get_row_class($eventType, $payloadJson) {
    $type = strtoupper($eventType);
    
    // Check for failure first
    $data = json_decode($payloadJson, true);
    if (isset($data['processing_status']) && strtoupper($data['processing_status']) === 'FAILED') {
        return 'table-warning'; // Yellow for errors
    }

    if (strpos($type, 'PURCHASE') !== false || strpos($type, 'VOROD') !== false || strpos($type, 'SALE_RETURN') !== false) {
        return 'table-success'; // Green for incoming/buy
    }
    if (strpos($type, 'SALE') !== false || strpos($type, 'KHOROJ') !== false || strpos($type, 'PROFORMA') !== false) {
        return 'table-danger'; // Red for outgoing/sell
    }
    
    return ''; // Default white
}

function get_processing_message($payloadJson) {
    $data = json_decode($payloadJson, true);
    return $data['processing_message'] ?? '-';
}

function get_invoice_number($payloadJson) {
    $data = json_decode($payloadJson, true);
    if (isset($data['original_payload']['InvoiceNumber'])) {
        return $data['original_payload']['InvoiceNumber'];
    }
    // Fallback to finding it in raw payload string if needed, or document code
    return $data['original_payload']['DocumentCode'] ?? '-';
}
?>

<div class="container-fluid mt-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h2 class="text-primary"><i class="bi bi-journal-text me-2"></i>لاگ رویدادهای سرور</h2>
        <button id="clear-log-btn" class="btn btn-danger shadow-sm">
            <i class="bi bi-trash-fill me-2"></i>پاک‌سازی کل لاگ‌ها
        </button>
    </div>

    <?php if ($error_message): ?>
        <div class="alert alert-danger shadow-sm"><i class="bi bi-exclamation-octagon-fill me-2"></i><?= htmlspecialchars($error_message) ?></div>
    <?php endif; ?>

    <!-- Filters Card -->
    <div class="card shadow-sm mb-4">
        <div class="card-header bg-light py-3">
            <h5 class="mb-0"><i class="bi bi-funnel-fill me-2"></i>فیلترها</h5>
        </div>
        <div class="card-body">
            <form action="events_log.php" method="GET" class="row g-3 align-items-end">
                <div class="col-md-3">
                    <label for="event_type" class="form-label fw-bold">نوع رویداد</label>
                    <select id="event_type" name="event_type" class="form-select">
                        <option value="">همه</option>
                        <option value="SALE_INVOICE_UPDATED" <?= ($_GET['event_type'] ?? '') == 'SALE_INVOICE_UPDATED' ? 'selected' : '' ?>>فروش (Sale Updated)</option>
                        <option value="PURCHASE_INVOICE_UPDATED" <?= ($_GET['event_type'] ?? '') == 'PURCHASE_INVOICE_UPDATED' ? 'selected' : '' ?>>خرید (Purchase Updated)</option>
                        <option value="PROFORMA_INVOICE_UPDATED" <?= ($_GET['event_type'] ?? '') == 'PROFORMA_INVOICE_UPDATED' ? 'selected' : '' ?>>پیش‌فاکتور (Proforma)</option>
                        <option value="FAILED" <?= ($_GET['event_type'] ?? '') == 'FAILED' ? 'selected' : '' ?>>خطاها (Failed)</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label for="source" class="form-label fw-bold">منبع</label>
                    <input type="text" id="source" name="source" class="form-control" placeholder="مثلاً local_agent" value="<?= htmlspecialchars($_GET['source'] ?? ''); ?>">
                </div>
                <div class="col-md-3">
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" id="hide_no_change" name="hide_no_change" value="1" <?= $hide_no_change ? 'checked' : '' ?>>
                        <label class="form-check-label" for="hide_no_change">
                            مخفی کردن موارد بدون تغییر
                        </label>
                    </div>
                </div>
                <div class="col-md-3">
                    <button type="submit" class="btn btn-primary w-100"><i class="bi bi-search me-2"></i>اعمال فیلتر</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Logs Table -->
    <div class="card shadow-sm">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover table-bordered table-sm align-middle mb-0 text-center">
                    <thead class="table-light">
                        <tr>
                            <th style="width: 5%">شناسه</th>
                            <th style="width: 12%">زمان</th>
                            <th style="width: 15%">نوع رویداد</th>
                            <th style="width: 10%">شماره سند</th>
                            <th style="width: 8%">وضعیت</th>
                            <th style="width: 35%">پیام سیستم</th>
                            <th style="width: 10%">جزئیات</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($log_items)): ?>
                            <?php foreach ($log_items as $item): 
                                // Client-side filtering fallback if API ignores 'hide_no_change'
                                if ($hide_no_change && strpos($item['payload'], 'No inventory change') !== false) {
                                    continue; 
                                }
                            ?>
                                <tr class="<?= get_row_class($item['event_type'], $item['payload']); ?>">
                                    <td><?= htmlspecialchars($item['id']); ?></td>
                                    <td class="small" dir="ltr"><?= htmlspecialchars($item['created_at']); ?></td>
                                    <td class="small fw-bold"><?= htmlspecialchars($item['event_type']); ?></td>
                                    <td class="fw-bold"><?= get_invoice_number($item['payload']); ?></td>
                                    <td>
                                        <?php 
                                            $status = json_decode($item['payload'], true)['processing_status'] ?? 'N/A';
                                            $badgeClass = match(strtoupper($status)) {
                                                'SUCCESS' => 'bg-success',
                                                'FAILED' => 'bg-danger',
                                                default => 'bg-secondary'
                                            };
                                        ?>
                                        <span class="badge <?= $badgeClass ?>"><?= strtoupper($status) ?></span>
                                    </td>
                                    <td class="text-start small text-truncate" style="max-width: 300px;" title="<?= htmlspecialchars(get_processing_message($item['payload'])); ?>">
                                        <?= htmlspecialchars(get_processing_message($item['payload'])); ?>
                                    </td>
                                    <td>
                                        <button class="btn btn-outline-dark btn-sm view-payload-btn" 
                                                data-bs-toggle="modal" 
                                                data-bs-target="#payloadModal" 
                                                data-payload='<?= htmlspecialchars($item['payload'], ENT_QUOTES, 'UTF-8'); ?>'>
                                            <i class="bi bi-eye-fill"></i>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="7" class="text-center text-muted py-4">
                                    <i class="bi bi-inbox fs-1 d-block mb-2"></i>
                                    هیچ رویدادی یافت نشد.
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="card-footer bg-light">
            <nav aria-label="Page navigation">
                <ul class="pagination justify-content-center mb-0">
                    <?php 
                        $query_params = $_GET;
                        unset($query_params['page']);
                        $base_link = '?' . http_build_query($query_params) . '&page=';
                    ?>
                    <li class="page-item <?= ($page <= 1) ? 'disabled' : '' ?>">
                        <a class="page-link" href="<?= $base_link . ($page - 1) ?>">قبلی</a>
                    </li>
                    <li class="page-item active">
                        <span class="page-link">صفحه <?= $page ?> از <?= $total_pages ?></span>
                    </li>
                    <li class="page-item <?= ($page >= $total_pages) ? 'disabled' : '' ?>">
                        <a class="page-link" href="<?= $base_link . ($page + 1) ?>">بعدی</a>
                    </li>
                </ul>
            </nav>
        </div>
    </div>
</div>

<!-- Payload Modal -->
<div class="modal fade" id="payloadModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title"><i class="bi bi-code-slash me-2"></i>جزئیات فنی (JSON)</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body bg-light">
                <pre id="modal-json-content" class="p-3 bg-white border rounded" style="direction: ltr; text-align: left; font-size: 0.85rem;"></pre>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">بستن</button>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Clear Log Button
    const clearButton = document.getElementById('clear-log-btn');
    if (clearButton) {
        clearButton.addEventListener('click', function() {
            if (confirm('آیا مطمئن هستید که می‌خواهید تمام لاگ‌ها را پاک کنید؟ این عملیات قابل بازگشت نیست.')) {
                api_post_js('/clear_events_log.php', {})
                    .then(response => {
                        showToast(response.message || 'لاگ‌ها با موفقیت پاک شدند.', 'success');
                        setTimeout(() => window.location.reload(), 1500);
                    })
                    .catch(error => {
                        console.error('Error clearing logs:', error);
                        showToast(error.message || 'خطا در پاک‌سازی لاگ‌ها.', 'error');
                    });
            }
        });
    }

    // Modal Payload Viewer
    const payloadModal = document.getElementById('payloadModal');
    if (payloadModal) {
        payloadModal.addEventListener('show.bs.modal', function (event) {
            const button = event.relatedTarget;
            const payloadRaw = button.getAttribute('data-payload');
            const modalBodyPre = document.getElementById('modal-json-content');
            
            try {
                const jsonObj = JSON.parse(payloadRaw);
                // Extract only original payload if exists to keep it cleaner, or show full
                const displayObj = jsonObj.original_payload ? jsonObj.original_payload : jsonObj;
                modalBodyPre.textContent = JSON.stringify(displayObj, null, 4); // Pretty print
            } catch (e) {
                modalBodyPre.textContent = payloadRaw; // Fallback to raw text
            }
        });
    }
});
</script>

<?php require_once 'includes/footer.php'; ?>