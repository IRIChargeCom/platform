<?php
$page_title = "Product Sync Queue";
require_once 'includes/header.php';
require_once 'api_client.php';

// Access Control
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    echo '<div class="alert alert-danger mt-3">Access Denied. This page is for administrators only.</div>';
    require_once 'includes/footer.php';
    exit();
}

$queue_data = ['items' => [], 'total_items' => 0];
$error_message = null;
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 10;

$filters = ['page' => $page, 'limit' => $limit];
if (!empty($_GET['sku'])) {
    $filters['sku'] = $_GET['sku'];
}
if (!empty($_GET['status'])) {
    $filters['status'] = $_GET['status'];
}

try {
    $queue_data = api_get('/queue.php', $filters);
} catch (Exception $e) {
    $error_message = "Error fetching queue data: " . $e->getMessage();
}

$queue_items = $queue_data['items'];
$total_items = $queue_data['total_items'];
$total_pages = ceil($total_items / $limit);

function get_status_badge_class($status) {
    switch ($status) {
        case 'PENDING':
        case 'PENDING_CREATE':
        case 'PENDING_UPDATE':
        case 'PENDING_ORDER_PROFORMA':
        case 'PENDING_RETAIL_PURCHASE':
            return 'bg-primary';
        case 'PENDING_STOCK_ADJUSTMENT':
        case 'WOOCOMMERCE_SYNC':
            return 'bg-info';
        case 'SYNCING':
            return 'bg-warning';
        case 'FAILED':
            return 'bg-danger';
        case 'SENT':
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

<div class="card mb-4">
    <div class="card-header">Filter Queue</div>
    <div class="card-body">
        <form action="queue.php" method="GET">
            <div class="row align-items-end">
                <div class="col-md-5">
                    <label for="sku" class="form-label">SKU</label>
                    <input type="text" id="sku" name="sku" class="form-control" value="<?= htmlspecialchars($_GET['sku'] ?? ''); ?>">
                </div>
                <div class="col-md-5">
                    <label for="status" class="form-label">Status</label>
                    <select id="status" name="status" class="form-select">
                        <option value="">All Statuses</option>
                        <option value="PENDING" <?= (($_GET['status'] ?? '') == 'PENDING') ? 'selected' : ''; ?>>PENDING (همه موارد در انتظار)</option>
                        <option value="PENDING_ORDER_PROFORMA" <?= (($_GET['status'] ?? '') == 'PENDING_ORDER_PROFORMA') ? 'selected' : ''; ?>>PENDING_ORDER_PROFORMA (پیش‌فاکتور دستی)</option>
                        <option value="PENDING_CREATE" <?= (($_GET['status'] ?? '') == 'PENDING_CREATE') ? 'selected' : ''; ?>>PENDING_CREATE</option>
                        <option value="PENDING_UPDATE" <?= (($_GET['status'] ?? '') == 'PENDING_UPDATE') ? 'selected' : ''; ?>>PENDING_UPDATE</option>
                        <option value="PENDING_STOCK_ADJUSTMENT" <?= (($_GET['status'] ?? '') == 'PENDING_STOCK_ADJUSTMENT') ? 'selected' : ''; ?>>PENDING_STOCK_ADJUSTMENT</option>
                        <option value="WOOCOMMERCE_SYNC" <?= (($_GET['status'] ?? '') == 'WOOCOMMERCE_SYNC') ? 'selected' : ''; ?>>WOOCOMMERCE_SYNC</option>
                        <option value="SYNCING" <?= (($_GET['status'] ?? '') == 'SYNCING') ? 'selected' : ''; ?>>SYNCING</option>
                        <option value="FAILED" <?= (($_GET['status'] ?? '') == 'FAILED') ? 'selected' : ''; ?>>FAILED</option>
                        <option value="SENT" <?= (($_GET['status'] ?? '') == 'SENT') ? 'selected' : ''; ?>>SENT</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-primary w-100">Filter</button>
                </div>
            </div>
        </form>
    </div>
    <div class="card-footer">
        <button id="reset-stuck-btn" class="btn btn-warning">Reset Stuck Syncing Items</button>
        <button id="reset-failed-btn" class="btn btn-info text-white">Reset Failed Items</button>
        <button id="clear-queue-btn" class="btn btn-danger">Clear Queue</button>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header bg-white border-bottom-0 fw-bold">Sync Queue</div>
    <div class="card-body p-0">
        <table class="table table-striped table-hover mb-0 table-responsive-card">
            <thead class="table-light">
                <tr>
                    <th>SKU</th>
                    <th>Status</th>
                    <th>Attempts</th>
                    <th>Last Error</th>
                    <th>Last Updated</th>
                    <th>Payload</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($queue_items)): ?>
                    <?php foreach ($queue_items as $item): 
                        // Determine row color based on status
                        $rowClass = '';
                        $status = strtoupper($item['status']);
                        if (strpos($status, 'PENDING') === 0 || $status === 'WOOCOMMERCE_SYNC') {
                            $rowClass = 'table-primary';
                        } elseif ($status === 'SYNCING') {
                            $rowClass = 'table-warning';
                        } elseif ($status === 'FAILED') {
                            $rowClass = 'table-danger';
                        } elseif ($status === 'SENT') {
                            $rowClass = 'table-success';
                        }
                    ?>
                        <tr class="<?= $rowClass ?>">
                            <td data-label="SKU" class="fw-bold"><?= htmlspecialchars($item['sku']); ?></td>
                            <td data-label="Status"><span class="badge <?= get_status_badge_class($item['status']); ?>"><?= htmlspecialchars($item['status']); ?></span></td>
                            <td data-label="Attempts"><?= htmlspecialchars($item['attempts']); ?></td>
                            <td data-label="Last Error" class="small text-truncate" style="max-width: 200px;" title="<?= htmlspecialchars($item['last_error'] ?? ''); ?>"><?= htmlspecialchars($item['last_error'] ?? '-'); ?></td>
                            <td data-label="Updated" class="small" dir="ltr"><?= htmlspecialchars($item['updated_at']); ?></td>
                            <td data-label="Payload">
                                <button class="btn btn-outline-dark btn-sm view-payload-btn" 
                                        data-bs-toggle="modal" 
                                        data-bs-target="#payloadModal" 
                                        data-payload='<?= htmlspecialchars(is_string($item['payload']) ? $item['payload'] : json_encode($item['payload']), ENT_QUOTES, 'UTF-8'); ?>'>
                                    <i class="bi bi-eye-fill"></i> مشاهده
                                </button>
                            </td>
                            <td data-label="Actions">
                                <?php if ($item['status'] === 'FAILED'): ?>
                                    <div class="d-flex gap-1 justify-content-center">
                                        <button class="btn btn-sm btn-success retry-btn" data-id="<?= $item['id']; ?>" title="تلاش مجدد"><i class="bi bi-arrow-clockwise"></i></button>
                                        <button class="btn btn-sm btn-danger delete-btn" data-id="<?= $item['id']; ?>" title="حذف"><i class="bi bi-trash"></i></button>
                                    </div>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="7" class="text-center text-muted py-4">No items found.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="card-footer">
        <nav aria-label="Page navigation">
            <ul class="pagination justify-content-center mb-0">
                <?php if ($page > 1): ?>
                    <li class="page-item"><a class="page-link" href="?page=<?= $page - 1 ?>&sku=<?= htmlspecialchars($_GET['sku'] ?? '') ?>&status=<?= htmlspecialchars($_GET['status'] ?? '') ?>">Previous</a></li>
                <?php endif; ?>
                <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                    <li class="page-item <?= ($i == $page) ? 'active' : '' ?>"><a class="page-link" href="?page=<?= $i ?>&sku=<?= htmlspecialchars($_GET['sku'] ?? '') ?>&status=<?= htmlspecialchars($_GET['status'] ?? '') ?>"><?= $i ?></a></li>
                <?php endfor; ?>
                <?php if ($page < $total_pages): ?>
                    <li class="page-item"><a class="page-link" href="?page=<?= $page + 1 ?>&sku=<?= htmlspecialchars($_GET['sku'] ?? '') ?>&status=<?= htmlspecialchars($_GET['status'] ?? '') ?>">Next</a></li>
                <?php endif; ?>
            </ul>
        </nav>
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
                <pre id="modal-json-content" class="p-3 bg-white border rounded" style="direction: ltr; text-align: left; font-size: 0.85rem; max-height: 500px; overflow-y: auto;"></pre>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">بستن</button>
            </div>
        </div>
    </div>
</div>

<script>
(function() {
    const initQueuePage = function() {
        const apiBaseUrl = '<?php echo API_BASE_URL; ?>';
        const apiKey = '<?php echo UI_API_KEY; ?>';

        // Guard clause
        const clearBtn = document.getElementById('clear-queue-btn');
        if (!clearBtn) return;

        clearBtn.onclick = function() {
            if (confirm('Are you sure you want to clear the entire queue? This action cannot be undone.')) {
                fetch(`${apiBaseUrl}/clear_queue.php`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-Api-Key': apiKey
                    }
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        alert('Queue cleared successfully.');
                        location.reload(); // Full reload to reflect changes
                    } else {
                        alert('Error clearing queue: ' + (data.error || 'Unknown error'));
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    alert('An unexpected error occurred.');
                });
            }
        };

        const resetBtn = document.getElementById('reset-stuck-btn');
        if(resetBtn) resetBtn.onclick = function() {
            if (confirm('Are you sure you want to reset all items stuck in SYNCING state? They will be re-queued for processing.')) {
                fetch(`${apiBaseUrl}/force_retry_stuck_items.php`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-Api-Key': apiKey
                    }
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        alert(data.message || 'Stuck items have been reset.');
                        location.reload();
                    } else {
                        alert('Error resetting items: ' + (data.error || 'Unknown error'));
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    alert('An unexpected error occurred.');
                });
            }
        };

        const resetFailedBtn = document.getElementById('reset-failed-btn');
        if(resetFailedBtn) resetFailedBtn.onclick = function() {
            if (confirm('Are you sure you want to reset all FAILED items? They will be re-queued for processing.')) {
                fetch(`${apiBaseUrl}/reset_failed_items.php`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-Api-Key': apiKey
                    }
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        alert(data.message || 'Failed items have been reset.');
                        location.reload();
                    } else {
                        alert('Error resetting items: ' + (data.error || 'Unknown error'));
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    alert('An unexpected error occurred.');
                });
            }
        };

        document.querySelectorAll('.retry-btn').forEach(button => {
            button.onclick = function() {
                const itemId = this.dataset.id;
                if (confirm('Are you sure you want to retry this item?')) {
                    fetch(`${apiBaseUrl}/retry_queue_item.php`, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-Api-Key': apiKey
                        },
                        body: JSON.stringify({ id: itemId })
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            alert('Item will be retried.');
                            location.reload();
                        } else {
                            alert('Error retrying item: ' + (data.error || 'Unknown error'));
                        }
                    })
                    .catch(error => {
                        console.error('Error:', error);
                        alert('An unexpected error occurred.');
                    });
                }
            };
        });

        document.querySelectorAll('.delete-btn').forEach(button => {
            button.onclick = function() {
                const itemId = this.dataset.id;
                if (confirm('Are you sure you want to delete this item?')) {
                    fetch(`${apiBaseUrl}/delete_queue_item.php`, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-Api-Key': apiKey
                        },
                        body: JSON.stringify({ id: itemId })
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            alert('Item deleted successfully.');
                            location.reload();
                        } else {
                            alert('Error deleting item: ' + (data.error || 'Unknown error'));
                        }
                    })
                    .catch(error => {
                        console.error('Error:', error);
                        alert('An unexpected error occurred.');
                    });
                }
            };
        });

        // Modal Payload Viewer
        const payloadModal = document.getElementById('payloadModal');
        if (payloadModal) {
            payloadModal.addEventListener('show.bs.modal', function (event) {
                const button = event.relatedTarget;
                const payloadRaw = button.getAttribute('data-payload');
                const modalBodyPre = document.getElementById('modal-json-content');
                
                try {
                    let jsonObj = payloadRaw;
                    if (typeof payloadRaw === 'string') {
                        // Sometimes the payload is double JSON encoded or needs unescaping
                        try { jsonObj = JSON.parse(payloadRaw); } catch(e) {}
                        if (typeof jsonObj === 'string') {
                            try { jsonObj = JSON.parse(jsonObj); } catch(e) {}
                        }
                    }
                    modalBodyPre.textContent = JSON.stringify(jsonObj, null, 4); // Pretty print
                } catch (e) {
                    modalBodyPre.textContent = payloadRaw; // Fallback
                }
            });
        }

    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initQueuePage);
    } else {
        initQueuePage();
    }
})();
</script>

<?php require_once 'includes/footer.php'; ?>