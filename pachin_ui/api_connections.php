<?php
// pachin_ui/api_connections.php

$page_title = "مدیریت اتصالات و کلیدهای API";
require_once 'includes/header.php';
require_once 'api_client.php';

// Strict Admin Authorization
$user_role_slug = $_SESSION['user_role'] ?? '';
$is_super_admin = ($user_role_slug === 'admin');

if (!$is_super_admin) {
    echo '<div class="alert alert-danger m-4">دسترسی غیرمجاز: این بخش منحصراً در اختیار مدیر ارشد سیستم (Admin) است.</div>';
    require_once 'includes/footer.php';
    exit();
}

// Generate CSRF token if not set
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

$success_msg = null;
$error_msg = null;
$new_secret_data = null;

// Handle Form Submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submitted_token = $_POST['csrf_token'] ?? '';
    if (!hash_equals($csrf_token, $submitted_token)) {
        $error_msg = "خطای امنیتی CSRF: توکن معتبر نیست. لطفاً صفحه را رفرش کنید.";
    } else {
        $action = $_POST['action'] ?? '';
        $conn_id = isset($_POST['connection_id']) ? (int)$_POST['connection_id'] : null;

        try {
            switch ($action) {
                case 'create':
                    $name = trim($_POST['name'] ?? '');
                    $type = trim($_POST['type'] ?? 'other');
                    $description = trim($_POST['description'] ?? '');
                    $expires_at = !empty($_POST['expires_at']) ? $_POST['expires_at'] : null;

                    if (empty($name)) {
                        throw new Exception("نام اتصال الزامی است.");
                    }

                    $payload = [
                        'name' => $name,
                        'type' => $type,
                        'description' => $description,
                        'expires_at' => $expires_at
                    ];

                    $res = call_api('POST', '/api_connections.php', $payload);
                    if ($res['status_code'] === 201 && !empty($res['body']['data'])) {
                        $success_msg = "اتصال جدید با موفقیت ایجاد شد!";
                        $new_secret_data = $res['body']['data'];
                    } else {
                        throw new Exception($res['body']['message'] ?? "خطا در ایجاد اتصال");
                    }
                    break;

                case 'update_metadata':
                    if (!$conn_id) throw new Exception("شناسه اتصال معتبر نیست.");
                    $name = trim($_POST['name'] ?? '');
                    $type = trim($_POST['type'] ?? 'other');
                    $description = trim($_POST['description'] ?? '');
                    $expires_at = !empty($_POST['expires_at']) ? $_POST['expires_at'] : null;

                    $payload = [
                        'name' => $name,
                        'type' => $type,
                        'description' => $description,
                        'expires_at' => $expires_at
                    ];

                    $res = call_api('PUT', '/api_connections.php?id=' . $conn_id, $payload);
                    $success_msg = "مشخصات اتصال بروزرسانی شد.";
                    break;

                case 'rotate_key':
                    if (!$conn_id) throw new Exception("شناسه اتصال معتبر نیست.");
                    $res = call_api('POST', '/api_connections.php?action=rotate&id=' . $conn_id, []);
                    if (!empty($res['body']['data'])) {
                        $success_msg = "کلید اتصال با موفقیت بازتولید شد (Rotated)!";
                        $new_secret_data = $res['body']['data'];
                    }
                    break;

                case 'set_status':
                    if (!$conn_id) throw new Exception("شناسه اتصال معتبر نیست.");
                    $status = $_POST['status'] ?? '';
                    $res = call_api('POST', '/api_connections.php?action=set_status&id=' . $conn_id, ['status' => $status]);
                    $success_msg = "وضعیت اتصال تغییر یافت.";
                    break;

                case 'revoke':
                    if (!$conn_id) throw new Exception("شناسه اتصال معتبر نیست.");
                    $res = call_api('DELETE', '/api_connections.php?id=' . $conn_id);
                    $success_msg = "اتصال ابطال (Revoke) شد.";
                    break;

                case 'revoke_session':
                    $session_id = (int)($_POST['session_id'] ?? 0);
                    if (!$session_id) throw new Exception("شناسه سشن معتبر نیست.");
                    $res = call_api('POST', '/api_connections.php?action=revoke_session', ['session_id' => $session_id]);
                    $success_msg = "سشن با موفقیت باطل شد.";
                    break;
            }
        } catch (Exception $e) {
            $error_msg = $e->getMessage();
        }
    }
}

// Fetch connections list
$connections = [];
try {
    $res = call_api('GET', '/api_connections.php');
    $connections = $res['body']['data'] ?? [];
} catch (Exception $e) {
    $error_msg = "خطا در دریافت لیست اتصالات: " . $e->getMessage();
}

// Check if viewing sessions for a specific connection
$view_sessions_conn_id = isset($_GET['view_sessions']) ? (int)$_GET['view_sessions'] : null;
$sessions_list = [];
$active_conn_info = null;

if ($view_sessions_conn_id) {
    try {
        $sRes = call_api('GET', '/api_connections.php?action=sessions&id=' . $view_sessions_conn_id);
        $sessions_list = $sRes['body']['data'] ?? [];
        foreach ($connections as $c) {
            if ($c['id'] == $view_sessions_conn_id) {
                $active_conn_info = $c;
                break;
            }
        }
    } catch (Exception $e) {
        $error_msg = "خطا در دریافت سشن‌ها: " . $e->getMessage();
    }
}
?>

<div class="container-fluid py-3">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h2 class="fw-bold mb-1"><i class="bi bi-shield-lock text-primary me-2"></i><?= htmlspecialchars($page_title) ?></h2>
            <p class="text-muted small mb-0">مدیریت مستقل سرویس‌ها، API Keyها و سشن‌های فعال بدون تداخل در سیستم‌های قدیمی</p>
        </div>
        <div>
            <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createConnectionModal">
                <i class="bi bi-plus-lg me-1"></i> ایجاد اتصال جدید
            </button>
        </div>
    </div>

    <?php if ($success_msg): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($success_msg) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if ($error_msg): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($error_msg) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- One-time Secret Display Modal / Alert -->
    <?php if ($new_secret_data && !empty($new_secret_data['secret'])): ?>
        <div class="card border-warning bg-warning bg-opacity-10 mb-4 shadow-sm animate__animated animate__fadeInDown">
            <div class="card-body">
                <div class="d-flex align-items-start gap-3">
                    <i class="bi bi-key-fill fs-1 text-warning"></i>
                    <div class="flex-grow-1">
                        <h5 class="fw-bold text-dark mb-1">کلید API جدید با موفقیت تولید شد!</h5>
                        <div class="alert alert-danger py-2 small mb-3">
                            <i class="bi bi-exclamation-octagon-fill me-1"></i> <strong>بسیار مهم:</strong> این کلید امنیتی تنها همین یک بار نمایش داده می‌شود. لطفاً آن را فوراً کپی و در محل امن ذخیره فرمایید!
                        </div>
                        <div class="input-group mb-2" style="max-width: 650px;">
                            <input type="text" id="generatedSecretKey" class="form-control font-monospace fw-bold" readonly value="<?= htmlspecialchars($new_secret_data['secret']) ?>">
                            <button class="btn btn-warning text-dark fw-bold px-3" type="button" onclick="copySecretKey()">
                                <i class="bi bi-clipboard me-1"></i> کپی کلید
                            </button>
                        </div>
                        <small class="text-muted">پیش‌نمایش: <code><?= htmlspecialchars($new_secret_data['key_prefix'] ?? '') ?></code></small>
                    </div>
                </div>
            </div>
        </div>
        <script>
            function copySecretKey() {
                const copyText = document.getElementById("generatedSecretKey");
                copyText.select();
                copyText.setSelectionRange(0, 99999);
                navigator.clipboard.writeText(copyText.value);
                alert("کلید با موفقیت در کلیپ‌بورد کپی شد.");
            }
        </script>
    <?php endif; ?>

    <!-- Sessions Modal / Dedicated Table View -->
    <?php if ($view_sessions_conn_id && $active_conn_info): ?>
        <div class="card shadow-sm mb-4 border-primary">
            <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center">
                <h5 class="mb-0">
                    <i class="bi bi-hdd-network me-2"></i> سشن‌های فعال برای اتصال: <strong><?= htmlspecialchars($active_conn_info['name']) ?></strong>
                    <span class="badge bg-light text-primary ms-2"><?= count($sessions_list) ?> سشن</span>
                </h5>
                <a href="api_connections.php" class="btn btn-sm btn-light">بازگشت به لیست</a>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>#</th>
                                <th>Client / Agent</th>
                                <th>شناسه Session</th>
                                <th>پروتکل</th>
                                <th>IP</th>
                                <th>زمان اتصال</th>
                                <th>آخرین فعالیت</th>
                                <th>وضعیت</th>
                                <th>عملیات</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($sessions_list)): ?>
                                <tr>
                                    <td colspan="9" class="text-center py-4 text-muted">هیچ سشنی برای این اتصال ثبت نشده است.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($sessions_list as $sess): ?>
                                    <tr>
                                        <td><?= $sess['id'] ?></td>
                                        <td><?= htmlspecialchars($sess['client_name'] ?? '-') ?></td>
                                        <td><code><?= htmlspecialchars(substr($sess['session_identifier'], 0, 16)) ?>...</code></td>
                                        <td><span class="badge bg-secondary"><?= htmlspecialchars($sess['protocol'] ?? 'sse') ?></span></td>
                                        <td><small class="font-monospace"><?= htmlspecialchars($sess['remote_ip'] ?? '-') ?></small></td>
                                        <td><small><?= htmlspecialchars($sess['connected_at']) ?></small></td>
                                        <td><small><?= htmlspecialchars($sess['last_seen_at'] ?? '-') ?></small></td>
                                        <td>
                                            <?php if ($sess['status'] === 'active'): ?>
                                                <span class="badge bg-success">Active</span>
                                            <?php elseif ($sess['status'] === 'closed'): ?>
                                                <span class="badge bg-secondary">Closed</span>
                                            <?php else: ?>
                                                <span class="badge bg-danger">Revoked</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($sess['status'] === 'active'): ?>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('آیا از باطل کردن این سشن اطمینان دارید؟');">
                                                    <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                                    <input type="hidden" name="action" value="revoke_session">
                                                    <input type="hidden" name="session_id" value="<?= $sess['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger">
                                                        <i class="bi bi-x-circle"></i> باطل کردن
                                                    </button>
                                                </form>
                                            <?php else: ?>
                                                <span class="text-muted small">-</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Connections Table -->
    <div class="card shadow-sm">
        <div class="card-header bg-white py-3">
            <h5 class="mb-0 fw-bold">فهرست اتصالات ثبت‌شده (Connections)</h5>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>نام اتصال</th>
                            <th>نوع</th>
                            <th>وضعیت</th>
                            <th>پیشوند کلید</th>
                            <th>آخرین استفاده</th>
                            <th>تاریخ ایجاد</th>
                            <th class="text-center">عملیات</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($connections)): ?>
                            <tr>
                                <td colspan="7" class="text-center py-5 text-muted">هیچ اتصالی تعریف نشده است. جهت ایجاد اولین اتصال روی دکمه «ایجاد اتصال جدید» کلیک کنید.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($connections as $conn): ?>
                                <tr>
                                    <td>
                                        <div class="fw-bold"><?= htmlspecialchars($conn['name']) ?></div>
                                        <?php if (!empty($conn['description'])): ?>
                                            <small class="text-muted"><?= htmlspecialchars($conn['description']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="badge bg-info text-dark"><?= htmlspecialchars($conn['type']) ?></span>
                                    </td>
                                    <td>
                                        <?php if ($conn['status'] === 'active'): ?>
                                            <span class="badge bg-success">فعال</span>
                                        <?php elseif ($conn['status'] === 'disabled'): ?>
                                            <span class="badge bg-warning text-dark">غیرفعال</span>
                                        <?php else: ?>
                                            <span class="badge bg-danger">باطل شده (Revoked)</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <code class="text-secondary"><?= htmlspecialchars($conn['key_prefix'] ?? '---') ?></code>
                                    </td>
                                    <td>
                                        <small class="text-muted"><?= $conn['last_used_at'] ? htmlspecialchars($conn['last_used_at']) : 'استفاده نشده' ?></small>
                                    </td>
                                    <td>
                                        <small class="text-muted"><?= htmlspecialchars($conn['created_at']) ?></small>
                                    </td>
                                    <td class="text-center">
                                        <div class="btn-group btn-group-sm">
                                            <!-- Sessions View -->
                                            <a href="api_connections.php?view_sessions=<?= $conn['id'] ?>" class="btn btn-outline-secondary" title="مشاهده سشن‌ها">
                                                <i class="bi bi-hdd-network"></i> سشن‌ها
                                            </a>

                                            <?php if ($conn['status'] !== 'revoked'): ?>
                                                <!-- Edit Metadata -->
                                                <button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#editModal<?= $conn['id'] ?>" title="ویرایش مشخصات">
                                                    <i class="bi bi-pencil"></i>
                                                </button>

                                                <!-- Rotate Key -->
                                                <form method="POST" class="d-inline" onsubmit="return confirm('هشدار: با بازتولید کلید (Rotate)، کلید قبلی بلافاصله باطل شده و سیستم‌های متصل قطع خواهند شد. آیا ادامه می‌دهید؟');">
                                                    <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                                    <input type="hidden" name="action" value="rotate_key">
                                                    <input type="hidden" name="connection_id" value="<?= $conn['id'] ?>">
                                                    <button type="submit" class="btn btn-outline-warning" title="بازتولید کلید (Rotate)">
                                                        <i class="bi bi-arrow-repeat"></i>
                                                    </button>
                                                </form>

                                                <!-- Toggle Enable/Disable -->
                                                <form method="POST" class="d-inline">
                                                    <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                                    <input type="hidden" name="action" value="set_status">
                                                    <input type="hidden" name="connection_id" value="<?= $conn['id'] ?>">
                                                    <?php if ($conn['status'] === 'active'): ?>
                                                        <input type="hidden" name="status" value="disabled">
                                                        <button type="submit" class="btn btn-outline-secondary" title="غیرفعال‌سازی">
                                                            <i class="bi bi-pause-fill"></i>
                                                        </button>
                                                    <?php else: ?>
                                                        <input type="hidden" name="status" value="active">
                                                        <button type="submit" class="btn btn-outline-success" title="فعال‌سازی مجدد">
                                                            <i class="bi bi-play-fill"></i>
                                                        </button>
                                                    <?php endif; ?>
                                                </form>

                                                <!-- Revoke (Soft Delete) -->
                                                <form method="POST" class="d-inline" onsubmit="return confirm('هشدار نهایی: با ابطال اتصال، امکان فعال‌سازی مجدد وجود نخواهد داشت. ادامه می‌دهید؟');">
                                                    <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                                    <input type="hidden" name="action" value="revoke">
                                                    <input type="hidden" name="connection_id" value="<?= $conn['id'] ?>">
                                                    <button type="submit" class="btn btn-outline-danger" title="ابطال همیشگی (Revoke)">
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                </form>
                                            <?php else: ?>
                                                <span class="badge bg-light text-muted p-2">غیرقابل تغییر</span>
                                            <?php endif; ?>
                                        </div>

                                        <!-- Edit Modal for this connection -->
                                        <div class="modal fade" id="editModal<?= $conn['id'] ?>" tabindex="-1">
                                            <div class="modal-dialog">
                                                <div class="modal-content text-start">
                                                    <form method="POST">
                                                        <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                                        <input type="hidden" name="action" value="update_metadata">
                                                        <input type="hidden" name="connection_id" value="<?= $conn['id'] ?>">
                                                        <div class="modal-header">
                                                            <h5 class="modal-title">ویرایش اتصال: <?= htmlspecialchars($conn['name']) ?></h5>
                                                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                        </div>
                                                        <div class="modal-body">
                                                            <div class="mb-3">
                                                                <label class="form-label">نام اتصال <span class="text-danger">*</span></label>
                                                                <input type="text" name="name" class="form-control" required value="<?= htmlspecialchars($conn['name']) ?>">
                                                            </div>
                                                            <div class="mb-3">
                                                                <label class="form-label">نوع اتصال</label>
                                                                <select name="type" class="form-select">
                                                                    <?php
                                                                    $types = ['mcp', 'ai', 'internal_api', 'woocommerce', 'telegram', 'local_agent', 'partner', 'other'];
                                                                    foreach ($types as $t) {
                                                                        $sel = ($conn['type'] === $t) ? 'selected' : '';
                                                                        echo "<option value=\"$t\" $sel>$t</option>";
                                                                    }
                                                                    ?>
                                                                </select>
                                                            </div>
                                                            <div class="mb-3">
                                                                <label class="form-label">توضیحات</label>
                                                                <textarea name="description" class="form-control" rows="2"><?= htmlspecialchars($conn['description'] ?? '') ?></textarea>
                                                            </div>
                                                            <div class="mb-3">
                                                                <label class="form-label">تاریخ انقضا</label>
                                                                <input type="datetime-local" name="expires_at" class="form-control" value="<?= $conn['expires_at'] ? date('Y-m-d\TH:i', strtotime($conn['expires_at'])) : '' ?>">
                                                            </div>
                                                        </div>
                                                        <div class="modal-footer">
                                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                                                            <button type="submit" class="btn btn-primary">ذخیره تغییرات</button>
                                                        </div>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Modal Create Connection -->
<div class="modal fade" id="createConnectionModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                <input type="hidden" name="action" value="create">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold">ایجاد اتصال جدید</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">نام اتصال <span class="text-danger">*</span></label>
                        <input type="text" name="name" class="form-control" required placeholder="مثلاً: ربات تلگرام شماره ۲ یا MCP Server">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">نوع سرویس / کلاینت</label>
                        <select name="type" class="form-select">
                            <option value="mcp">MCP Server (Model Context Protocol)</option>
                            <option value="ai">AI Service / LLM</option>
                            <option value="internal_api">Internal API</option>
                            <option value="woocommerce">WooCommerce Webhook / Client</option>
                            <option value="telegram">Telegram Bot</option>
                            <option value="local_agent">Local Accounting Agent</option>
                            <option value="partner">Partner / B2B</option>
                            <option value="other" selected>Other (سایر موارد)</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">توضیحات</label>
                        <textarea name="description" class="form-control" rows="2" placeholder="توضیح اختیاری درباره کاربرد این اتصال..."></textarea>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">تاریخ انقضا (اختیاری)</label>
                        <input type="datetime-local" name="expires_at" class="form-control">
                        <small class="text-muted">در صورت خالی ماندن، کلید بدون انقضا خواهد بود.</small>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-primary fw-bold">ایجاد و دریافت کلید</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
