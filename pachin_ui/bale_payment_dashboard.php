<?php
// pachin_ui/bale_payment_dashboard.php
// داشبورد مدیریت درگاه کیف‌پول بله در پنل پاچین UI

require_once 'includes/header.php';
require_once 'api_client.php';

$message = '';
$msgType = 'info';

// ─── پردازش اکشن‌های فرم ──────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        // 1. صدور فاکتور با مبلغ دلخواه
        if ($action === 'send_manual_invoice') {
            $chatId      = (int)($_POST['chat_id'] ?? 0);
            $amountToman = (int)($_POST['amount_toman'] ?? 0);
            $title       = trim($_POST['title'] ?? '');
            $desc        = trim($_POST['description'] ?? '');

            $res = api_post('/bale_payment_api.php?action=send_manual_invoice', [
                'chat_id'      => $chatId,
                'amount_toman' => $amountToman,
                'title'        => $title,
                'description'  => $desc,
            ]);

            if ($res['success'] ?? false) {
                $message = "✅ " . ($res['message'] ?? 'فاکتور با موفقیت ارسال شد.');
                $msgType = 'success';
            } else {
                $message = "❌ خطا: " . ($res['error'] ?? 'خطا در ارسال فاکتور');
                $msgType = 'danger';
            }
        }

        // 2. درخواست جدید انتقال وجه
        if ($action === 'request_withdrawal') {
            $botId = (int)($_POST['bot_id'] ?? 0);
            $res = api_post('/bale_payment_api.php?action=request_withdrawal', [
                'bot_id'       => $botId,
                'trigger_type' => 'manual',
            ]);
            if ($res['success'] ?? false) {
                $message = "✅ " . ($res['message'] ?? 'درخواست انتقال ثبت شد');
                $msgType = 'success';
            } else {
                $message = "❌ خطا: " . ($res['error'] ?? 'خطا در ثبت درخواست');
                $msgType = 'danger';
            }
        }

        // 3. تکمیل / بروزرسانی انتقال وجه
        if ($action === 'update_withdrawal') {
            $reqId  = (int)($_POST['request_id'] ?? 0);
            $status = $_POST['status'] ?? '';
            $ref    = $_POST['bale_ref'] ?? null;
            $note   = $_POST['note'] ?? null;

            $res = api_post('/bale_payment_api.php?action=update_withdrawal', [
                'request_id' => $reqId,
                'status'     => $status,
                'bale_ref'   => $ref,
                'note'       => $note,
            ]);
            if ($res['success'] ?? false) {
                $message = "✅ " . ($res['message'] ?? 'وضعیت بروزرسانی شد');
                $msgType = 'success';
            } else {
                $message = "❌ خطا: " . ($res['error'] ?? 'خطا در بروزرسانی');
                $msgType = 'danger';
            }
        }

        // 4. افزودن / ویرایش ربات
        if ($action === 'save_bot') {
            $botId = !empty($_POST['bot_id']) ? (int)$_POST['bot_id'] : null;
            $payload = [
                'id'                         => $botId,
                'alias'                      => trim($_POST['alias'] ?? ''),
                'bot_username'               => trim($_POST['bot_username'] ?? ''),
                'bot_token'                  => trim($_POST['bot_token'] ?? ''),
                'payment_token'              => trim($_POST['payment_token'] ?? ''),
                'payment_token_test'         => trim($_POST['payment_token_test'] ?? 'TEST'),
                'use_test_mode'              => isset($_POST['use_test_mode']) ? 1 : 0,
                'max_single_tx_toman'        => (int)($_POST['max_single_tx_toman'] ?? 5000000),
                'max_wallet_balance_toman'   => (int)($_POST['max_wallet_balance_toman'] ?? 15000000),
                'auto_withdrawal_threshold'  => (int)($_POST['auto_withdrawal_threshold'] ?? 12000000),
                'priority'                   => (int)($_POST['priority'] ?? 1),
                'status'                     => $_POST['status'] ?? 'active',
                'withdrawal_shaba'           => trim($_POST['withdrawal_shaba'] ?? ''),
                'withdrawal_account_name'    => trim($_POST['withdrawal_account_name'] ?? ''),
                'admin_notify_chat_id'       => !empty($_POST['admin_notify_chat_id']) ? (int)$_POST['admin_notify_chat_id'] : null,
            ];

            $res = api_post('/bale_payment_api.php?action=save_bot', $payload);
            if ($res['success'] ?? false) {
                $message = "✅ " . ($res['message'] ?? 'ربات ذخیره شد');
                $msgType = 'success';
            } else {
                $message = "❌ خطا: " . ($res['error'] ?? 'خطا در ذخیره ربات');
                $msgType = 'danger';
            }
        }

        // 5. تغییر تنظیمات عمومی
        if ($action === 'set_config') {
            $key = $_POST['key'] ?? '';
            $val = $_POST['value'] ?? '';
            $res = api_post('/bale_payment_api.php?action=set_config', ['key' => $key, 'value' => $val]);
            if ($res['success'] ?? false) {
                $message = "✅ تنظیم «{$key}» ذخیره شد";
                $msgType = 'success';
            } else {
                $message = "❌ خطا در ذخیره تنظیمات";
                $msgType = 'danger';
            }
        }

    } catch (Exception $e) {
        $message = "❌ خطا: " . $e->getMessage();
        $msgType = 'danger';
    }
}

// ─── دریافت اطلاعات داشبورد از API ─────────────────────────────────────────
$dashData = [];
try {
    $resData  = api_get('/bale_payment_api.php?action=dashboard');
    $dashData = $resData['data'] ?? [];
} catch (Exception $e) {
    $message = "⚠️ امکان دریافت داده‌ها از API وجود ندارد: " . $e->getMessage();
    $msgType = 'warning';
}

$bots           = $dashData['bots'] ?? [];
$totalStats     = $dashData['total_stats'] ?? [];
$withdrawals    = $dashData['withdrawals'] ?? [];
$recentPayments = $dashData['recent_payments'] ?? [];
$globalConfigs  = $dashData['global_configs'] ?? [];

function statusBadge(string $s): string {
    $map = [
        'active'        => ['success', 'فعال 🟢'],
        'full'          => ['danger',  'سقف پر ⛔'],
        'paused'        => ['warning', 'متوقف ⏸️'],
        'inactive'      => ['secondary','غیرفعال ⚪'],
        'paid'          => ['success', 'پرداخت‌شده ✅'],
        'pending'       => ['warning', 'در انتظار ⏳'],
        'failed'        => ['danger',  'ناموفق ❌'],
        'completed'     => ['success', 'تکمیل‌شده ✅'],
        'submitted'     => ['info',    'ارسال‌شده 📩'],
        'processing'    => ['warning', 'در پردازش ⚙️'],
    ];
    [$cls, $lbl] = $map[$s] ?? ['secondary', $s];
    return "<span class='badge bg-{$cls}'>{$lbl}</span>";
}
?>

<div class="container-fluid py-4">

    <!-- Header & Title -->
    <div class="d-flex align-items-center justify-content-between mb-4">
        <div>
            <h3 class="fw-bold mb-1"><i class="bi bi-wallet2 text-primary me-2"></i>درگاه کیف‌پول بله (چند ربات)</h3>
            <p class="text-muted small mb-0">مدیریت ربات‌های کیف‌پول، صدور فاکتور دستی، سقف‌های تراکنش و درخواست انتقال وجه</p>
        </div>
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#manualInvoiceModal">
            <i class="bi bi-plus-circle me-1"></i> صدور فاکتور دستی
        </button>
    </div>

    <!-- Alert -->
    <?php if ($message): ?>
        <div class="alert alert-<?= $msgType ?> alert-dismissible fade show" role="alert">
            <?= htmlspecialchars($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- Summary Stats -->
    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <div class="card border-0 shadow-sm rounded-4 p-3 bg-body-tertiary">
                <div class="d-flex align-items-center">
                    <div class="bg-primary bg-opacity-10 text-primary p-3 rounded-3 me-3 fs-3">
                        <i class="bi bi-cash-stack"></i>
                    </div>
                    <div>
                        <div class="text-muted small">کل موجودی فعال</div>
                        <div class="fs-4 fw-bold"><?= number_format((int)($totalStats['total_current_balance'] ?? 0)) ?> <small class="fs-6 fw-normal">تومان</small></div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-0 shadow-sm rounded-4 p-3 bg-body-tertiary">
                <div class="d-flex align-items-center">
                    <div class="bg-success bg-opacity-10 text-success p-3 rounded-3 me-3 fs-3">
                        <i class="bi bi-robot"></i>
                    </div>
                    <div>
                        <div class="text-muted small">ربات‌های فعال</div>
                        <div class="fs-4 fw-bold"><?= (int)($totalStats['active_bots'] ?? 0) ?> <small class="fs-6 fw-normal">از <?= (int)($totalStats['total_bots'] ?? 0) ?></small></div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-0 shadow-sm rounded-4 p-3 bg-body-tertiary">
                <div class="d-flex align-items-center">
                    <div class="bg-warning bg-opacity-10 text-warning p-3 rounded-3 me-3 fs-3">
                        <i class="bi bi-pie-chart-fill"></i>
                    </div>
                    <div>
                        <div class="text-muted small">ظرفیت کل سیستم</div>
                        <div class="fs-4 fw-bold"><?= number_format((int)($totalStats['total_max_capacity'] ?? 0)) ?> <small class="fs-6 fw-normal">تومان</small></div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-0 shadow-sm rounded-4 p-3 bg-body-tertiary">
                <div class="d-flex align-items-center">
                    <div class="bg-info bg-opacity-10 text-info p-3 rounded-3 me-3 fs-3">
                        <i class="bi bi-graph-up-arrow"></i>
                    </div>
                    <div>
                        <div class="text-muted small">مجموع دریافتی کل</div>
                        <div class="fs-4 fw-bold"><?= number_format((int)($totalStats['total_received_ever'] ?? 0)) ?> <small class="fs-6 fw-normal">تومان</small></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Main Content Tabs -->
    <ul class="nav nav-pills mb-4 gap-2" id="baleTab" role="tablist">
        <li class="nav-item">
            <button class="nav-link active px-4 rounded-3" id="bots-tab" data-bs-toggle="tab" data-bs-target="#botsTab">
                <i class="bi bi-robot me-1"></i> وضعیت ربات‌ها (چرخشی)
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link px-4 rounded-3" id="payments-tab" data-bs-toggle="tab" data-bs-target="#paymentsTab">
                <i class="bi bi-credit-card me-1"></i> تاریخچه تراکنش‌ها
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link px-4 rounded-3" id="withdrawals-tab" data-bs-toggle="tab" data-bs-target="#withdrawalsTab">
                <i class="bi bi-bank me-1"></i> درخواست‌های انتقال وجه
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link px-4 rounded-3" id="config-tab" data-bs-toggle="tab" data-bs-target="#configTab">
                <i class="bi bi-sliders me-1"></i> تنظیمات عمومی
            </button>
        </li>
    </ul>

    <div class="tab-content" id="baleTabContent">

        <!-- TAB 1: BOTS LIST & GAUGE -->
        <div class="tab-pane fade show active" id="botsTab">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="fw-bold m-0"><i class="bi bi-cpu me-2"></i>ربات‌های تعریف‌شده</h5>
                <button class="btn btn-sm btn-outline-primary" onclick="openAddBotModal()">
                    <i class="bi bi-plus-lg me-1"></i> افزودن ربات جدید
                </button>
            </div>

            <div class="row g-4">
                <?php foreach ($bots as $b): ?>
                    <div class="col-md-6 col-lg-4">
                        <div class="card border-0 shadow-sm rounded-4 h-100 position-relative overflow-hidden">
                            <div class="card-body p-4">
                                <div class="d-flex justify-content-between align-items-start mb-3">
                                    <div>
                                        <h5 class="fw-bold mb-1"><?= htmlspecialchars($b['alias']) ?></h5>
                                        <div class="text-muted small"><?= htmlspecialchars($b['bot_username'] ?: 'بدون یوزرنیم') ?></div>
                                    </div>
                                    <div>
                                        <?= statusBadge($b['status']) ?>
                                        <span class="badge bg-secondary">اولویت <?= $b['priority'] ?></span>
                                    </div>
                                </div>

                                <!-- Progress Capacity Bar -->
                                <div class="my-3">
                                    <div class="d-flex justify-content-between text-muted small mb-1">
                                        <span>اشغال کیف‌پول</span>
                                        <span class="fw-bold"><?= $b['capacity_percent'] ?>%</span>
                                    </div>
                                    <div class="progress" style="height: 10px;">
                                        <?php
                                        $barColor = $b['capacity_percent'] >= 90 ? 'bg-danger' : ($b['capacity_percent'] >= 70 ? 'bg-warning' : 'bg-success');
                                        ?>
                                        <div class="progress-bar <?= $barColor ?>" style="width: <?= min(100, $b['capacity_percent']) ?>%"></div>
                                    </div>
                                </div>

                                <div class="bg-light p-3 rounded-3 small mb-3">
                                    <div class="d-flex justify-content-between mb-1">
                                        <span class="text-muted">موجودی فعلی:</span>
                                        <strong class="text-primary"><?= number_format((int)$b['current_balance_toman']) ?> تومان</strong>
                                    </div>
                                    <div class="d-flex justify-content-between mb-1">
                                        <span class="text-muted">سقف کل:</span>
                                        <strong><?= number_format((int)$b['max_wallet_balance_toman']) ?> تومان</strong>
                                    </div>
                                    <div class="d-flex justify-content-between">
                                        <span class="text-muted">مانده پذیرش:</span>
                                        <strong class="text-success"><?= number_format((int)$b['remaining_toman']) ?> تومان</strong>
                                    </div>
                                </div>

                                <div class="d-flex gap-2">
                                    <?php if ($b['current_balance_toman'] > 0): ?>
                                        <form method="POST" class="flex-grow-1">
                                            <input type="hidden" name="action" value="request_withdrawal">
                                            <input type="hidden" name="bot_id" value="<?= $b['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-warning w-100">
                                                <i class="bi bi-bank me-1"></i> درخواست تسویه
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                    <button class="btn btn-sm btn-outline-secondary" onclick="editBot(<?= htmlspecialchars(json_encode($b)) ?>)">
                                        <i class="bi bi-pencil me-1"></i> ویرایش
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
                <?php if (empty($bots)): ?>
                    <div class="col-12 text-center text-muted py-5">
                        <i class="bi bi-robot fs-1 d-block mb-2"></i>
                        هیچ رباتی هنوز اضافه نشده است.
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- TAB 2: PAYMENTS HISTORY -->
        <div class="tab-pane fade" id="paymentsTab">
            <div class="card border-0 shadow-sm rounded-4">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>#</th>
                                <th>ربات</th>
                                <th>چت‌آیدی</th>
                                <th>سفارش</th>
                                <th>قسط</th>
                                <th>مبلغ (تومان)</th>
                                <th>وضعیت</th>
                                <th>تاریخ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recentPayments as $p): ?>
                                <tr>
                                    <td><?= $p['id'] ?></td>
                                    <td><span class="badge bg-light text-dark border"><?= htmlspecialchars($p['bot_alias'] ?? 'اصلی') ?></span></td>
                                    <td><code><?= $p['chat_id'] ?></code></td>
                                    <td>#<?= $p['order_id'] ?> <span class="badge bg-secondary small"><?= $p['order_source'] ?></span></td>
                                    <td><?= $p['installment_index'] ?> / <?= $p['installment_total'] ?></td>
                                    <td class="fw-bold"><?= number_format((int)$p['amount_toman']) ?></td>
                                    <td><?= statusBadge($p['status']) ?></td>
                                    <td class="text-muted small"><?= format_jalali_datetime($p['created_at']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (empty($recentPayments)): ?>
                                <tr><td colspan="8" class="text-center text-muted py-4">تراکنشی ثبت نشده است</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- TAB 3: WITHDRAWALS -->
        <div class="tab-pane fade" id="withdrawalsTab">
            <div class="card border-0 shadow-sm rounded-4">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>#</th>
                                <th>ربات</th>
                                <th>نوع</th>
                                <th>مبلغ درخواست</th>
                                <th>شبا مقصد</th>
                                <th>وضعیت</th>
                                <th>تاریخ ثبت</th>
                                <th>اقدام</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($withdrawals as $w): ?>
                                <tr>
                                    <td>#<?= $w['id'] ?></td>
                                    <td><strong><?= htmlspecialchars($w['bot_alias'] ?? '—') ?></strong></td>
                                    <td><span class="badge bg-info text-dark"><?= $w['trigger_type'] ?></span></td>
                                    <td class="fw-bold text-success"><?= number_format((int)$w['requested_amount_toman']) ?> تومان</td>
                                    <td><code dir="ltr"><?= htmlspecialchars($w['destination_shaba'] ?: '—') ?></code></td>
                                    <td><?= statusBadge($w['status']) ?></td>
                                    <td class="text-muted small"><?= format_jalali_datetime($w['created_at']) ?></td>
                                    <td>
                                        <?php if ($w['status'] !== 'completed'): ?>
                                            <button class="btn btn-sm btn-success" onclick="openCompleteWithdrawalModal(<?= $w['id'] ?>, '<?= htmlspecialchars($w['bot_alias']) ?>', <?= $w['requested_amount_toman'] ?>)">
                                                <i class="bi bi-check2-circle me-1"></i> تکمیل و ریست موجودی
                                            </button>
                                        <?php else: ?>
                                            <span class="text-muted small"><i class="bi bi-check-all text-success me-1"></i>تکمیل در <?= format_jalali_datetime($w['completed_at']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (empty($withdrawals)): ?>
                                <tr><td colspan="8" class="text-center text-muted py-4">درخواستی برای انتقال ثبت نشده است</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- TAB 4: GLOBAL CONFIG -->
        <div class="tab-pane fade" id="configTab">
            <div class="card border-0 shadow-sm rounded-4 p-4">
                <h5 class="fw-bold mb-3"><i class="bi bi-gear me-2"></i>تنظیمات کلی درگاه بله</h5>
                <form method="POST">
                    <input type="hidden" name="action" value="set_config">
                    <div class="row g-3">
                        <?php foreach ($globalConfigs as $cfg): ?>
                            <div class="col-md-6">
                                <div class="bg-light p-3 rounded-3">
                                    <label class="fw-bold small mb-1"><?= htmlspecialchars($cfg['label']) ?></label>
                                    <input type="text" class="form-control" name="config_<?= $cfg['config_key'] ?>" value="<?= htmlspecialchars($cfg['config_value']) ?>" disabled>
                                    <div class="text-muted small mt-1"><?= htmlspecialchars($cfg['description']) ?></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </form>
            </div>
        </div>

    </div>
</div>

<!-- MODAL: Manual Invoice -->
<div class="modal fade" id="manualInvoiceModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" class="modal-content rounded-4 border-0">
            <input type="hidden" name="action" value="send_manual_invoice">
            <div class="modal-header border-0">
                <h5 class="modal-title fw-bold"><i class="bi bi-file-earmark-plus text-primary me-2"></i>صدور فاکتور دستی</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label small fw-bold">آیدی عددی چت کاربر در بله (Chat ID)</label>
                    <input type="number" class="form-control" name="chat_id" placeholder="مثلاً: 123456789" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">مبلغ به تومان</label>
                    <input type="number" class="form-control" name="amount_toman" placeholder="مثلاً: 15000000" min="1000" required>
                    <div class="form-text">اگر مبلغ از سقف هر تراکنش بیشتر باشد، به چرخشی چند قسط تقسیم می‌شود.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">عنوان فاکتور</label>
                    <input type="text" class="form-control" name="title" value="پرداخت فاکتور دستی" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">توضیحات فاکتور (اختیاری)</label>
                    <textarea class="form-control" name="description" rows="2" placeholder="توضیحات سفارشی..."></textarea>
                </div>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">انصراف</button>
                <button type="submit" class="btn btn-primary px-4"><i class="bi bi-send me-1"></i> ارسال فاکتور</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL: Add/Edit Bot -->
<div class="modal fade" id="botModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <form method="POST" class="modal-content rounded-4 border-0">
            <input type="hidden" name="action" value="save_bot">
            <input type="hidden" name="bot_id" id="modal_bot_id">
            <div class="modal-header border-0">
                <h5 class="modal-title fw-bold" id="botModalTitle"><i class="bi bi-robot text-primary me-2"></i>افزودن ربات بله</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label small fw-bold">نام نمایشی ربات</label>
                        <input type="text" class="form-control" name="alias" id="modal_alias" placeholder="ربات اصلی / ربات پشتیبان ۱" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold">یوزرنیم ربات (@username)</label>
                        <input type="text" class="form-control" name="bot_username" id="modal_bot_username" placeholder="@vianza_bot">
                    </div>
                    <div class="col-md-12">
                        <label class="form-label small fw-bold">توکن ربات (Bot Token از BotFather)</label>
                        <input type="text" class="form-control" name="bot_token" id="modal_bot_token" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold">توکن پرداخت تست (پیش‌فرض: TEST)</label>
                        <input type="text" class="form-control" name="payment_token_test" id="modal_payment_token_test" value="TEST">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold">توکن پرداخت واقعی</label>
                        <input type="text" class="form-control" name="payment_token" id="modal_payment_token">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-bold">سقف هر تراکنش (تومان)</label>
                        <input type="number" class="form-control" name="max_single_tx_toman" id="modal_max_single_tx_toman" value="5000000">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-bold">سقف کیف‌پول (تومان)</label>
                        <input type="number" class="form-control" name="max_wallet_balance_toman" id="modal_max_wallet_balance_toman" value="15000000">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-bold">آستانه هشدار (تومان)</label>
                        <input type="number" class="form-control" name="auto_withdrawal_threshold" id="modal_auto_withdrawal_threshold" value="12000000">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold">اولویت انتخاب (۱ بالاترین)</label>
                        <input type="number" class="form-control" name="priority" id="modal_priority" value="1">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold">وضعیت</label>
                        <select class="form-select" name="status" id="modal_status">
                            <option value="active">فعال</option>
                            <option value="paused">متوقف</option>
                            <option value="inactive">غیرفعال</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold">شماره شبا تسویه</label>
                        <input type="text" class="form-control" name="withdrawal_shaba" id="modal_withdrawal_shaba">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold">نام صاحب حساب</label>
                        <input type="text" class="form-control" name="withdrawal_account_name" id="modal_withdrawal_account_name">
                    </div>
                </div>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">انصراف</button>
                <button type="submit" class="btn btn-primary px-4">ذخیره ربات</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL: Complete Withdrawal -->
<div class="modal fade" id="completeWithdrawalModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" class="modal-content rounded-4 border-0">
            <input type="hidden" name="action" value="update_withdrawal">
            <input type="hidden" name="request_id" id="comp_request_id">
            <input type="hidden" name="status" value="completed">
            <div class="modal-header border-0">
                <h5 class="modal-title fw-bold text-success"><i class="bi bi-check-circle me-2"></i>تکمیل و تسویه کیف‌پول</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p>آیا مطمئن هستید که مبلغ <strong id="comp_amount">0</strong> تومان مربوط به ربات <strong id="comp_bot"></strong> واریز شده است؟</p>
                <div class="alert alert-warning small">
                    ⚠️ با تایید این مرحله، موجودی این ربات به <strong>صفر</strong> ریست شده و وضعیت آن خودکار <strong>فعال</strong> می‌گردد.
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">شناسه پیگیری / مرجع بانک (اختیاری)</label>
                    <input type="text" class="form-control" name="bale_ref" placeholder="کد پیگیری شبا...">
                </div>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">انصراف</button>
                <button type="submit" class="btn btn-success px-4">تایید انتقال و ریست موجودی</button>
            </div>
        </form>
    </div>
</div>

<script>
function openAddBotModal() {
    document.getElementById('botModalTitle').innerText = 'افزودن ربات بله جدید';
    document.getElementById('modal_bot_id').value = '';
    document.getElementById('modal_alias').value = '';
    document.getElementById('modal_bot_username').value = '';
    document.getElementById('modal_bot_token').value = '';
    document.getElementById('modal_payment_token').value = '';
    document.getElementById('modal_payment_token_test').value = 'TEST';
    document.getElementById('modal_max_single_tx_toman').value = 5000000;
    document.getElementById('modal_max_wallet_balance_toman').value = 15000000;
    document.getElementById('modal_auto_withdrawal_threshold').value = 12000000;
    document.getElementById('modal_priority').value = 1;
    document.getElementById('modal_status').value = 'active';
    document.getElementById('modal_withdrawal_shaba').value = '';
    document.getElementById('modal_withdrawal_account_name').value = '';

    var myModal = new bootstrap.Modal(document.getElementById('botModal'));
    myModal.show();
}

function editBot(bot) {
    document.getElementById('botModalTitle').innerText = 'ویرایش ربات: ' + bot.alias;
    document.getElementById('modal_bot_id').value = bot.id;
    document.getElementById('modal_alias').value = bot.alias;
    document.getElementById('modal_bot_username').value = bot.bot_username || '';
    document.getElementById('modal_bot_token').value = bot.bot_token || '';
    document.getElementById('modal_payment_token').value = bot.payment_token || '';
    document.getElementById('modal_payment_token_test').value = bot.payment_token_test || 'TEST';
    document.getElementById('modal_max_single_tx_toman').value = bot.max_single_tx_toman;
    document.getElementById('modal_max_wallet_balance_toman').value = bot.max_wallet_balance_toman;
    document.getElementById('modal_auto_withdrawal_threshold').value = bot.auto_withdrawal_threshold;
    document.getElementById('modal_priority').value = bot.priority;
    document.getElementById('modal_status').value = bot.status;
    document.getElementById('modal_withdrawal_shaba').value = bot.withdrawal_shaba || '';
    document.getElementById('modal_withdrawal_account_name').value = bot.withdrawal_account_name || '';

    var myModal = new bootstrap.Modal(document.getElementById('botModal'));
    myModal.show();
}

function openCompleteWithdrawalModal(id, botAlias, amount) {
    document.getElementById('comp_request_id').value = id;
    document.getElementById('comp_bot').innerText = botAlias;
    document.getElementById('comp_amount').innerText = new Intl.NumberFormat().format(amount);

    var myModal = new bootstrap.Modal(document.getElementById('completeWithdrawalModal'));
    myModal.show();
}
</script>

<?php require_once 'includes/footer.php'; ?>
