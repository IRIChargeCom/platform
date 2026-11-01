<?php
// central_api/api/bale_payment_panel.php
// پنل مدیریت درگاه کیف‌پول بله
// دسترسی: فقط با کلید API

header('Content-Type: text/html; charset=UTF-8');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/BalePaymentService.php';

// ─── احراز هویت ─────────────────────────────────────────────────────────────
$apiKey = $_GET['key'] ?? $_POST['key'] ?? '';
if ($apiKey !== UI_API_KEY) {
    http_response_code(403);
    die('<h1 style="font-family:sans-serif;color:red;text-align:center;margin-top:20vh">⛔ دسترسی ممنوع</h1>');
}

$db      = (new Database())->getConnection();
$service = new BalePaymentService($db);

// ─── پردازش اکشن‌های POST ────────────────────────────────────────────────────
$message = '';
$msgType = 'info';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ذخیره تنظیمات
    if ($action === 'save_config') {
        $keys = $_POST['config_keys']   ?? [];
        $vals = $_POST['config_values'] ?? [];
        $updated = 0;
        foreach ($keys as $i => $key) {
            $val = $vals[$i] ?? '';
            // مقادیر حساس که خالی فرستاده شدند (یعنی کاربر تغییر نداده)
            if ($val === '••••••••') continue;
            if ($service->updateConfig($key, $val)) $updated++;
        }
        $message = "✅ {$updated} تنظیم با موفقیت ذخیره شد.";
        $msgType = 'success';
    }

    // درخواست انتقال وجه دستی
    if ($action === 'request_withdrawal') {
        $capacity = $service->checkWalletCapacity();
        if ($capacity['current_toman'] > 0) {
            $reqId = $service->submitWithdrawalRequest($capacity['current_toman'], null, 'manual');
            $message = "✅ درخواست انتقال وجه #$reqId ثبت شد. اعلان به ادمین بله ارسال شد.";
            $msgType = 'success';
        } else {
            $message = "⚠️ موجودی کیف‌پول صفر است. چیزی برای انتقال وجود ندارد.";
            $msgType = 'warning';
        }
    }

    // بروزرسانی وضعیت درخواست انتقال
    if ($action === 'update_withdrawal') {
        $reqId  = (int)($_POST['withdrawal_id'] ?? 0);
        $status = $_POST['withdrawal_status'] ?? '';
        $ref    = $_POST['bale_ref'] ?? null;
        $note   = $_POST['admin_note'] ?? null;
        if ($reqId > 0 && $status) {
            $service->updateWithdrawalStatus($reqId, $status, $ref ?: null, $note ?: null);
            $message = "✅ وضعیت درخواست #$reqId به «$status» تغییر یافت.";
            $msgType = 'success';
        }
    }
}

// ─── بارگذاری داده‌های داشبورد ────────────────────────────────────────────────
$dashboard    = $service->getWalletDashboard();
$capacity     = $dashboard['capacity'];
$stats        = $dashboard['stats'];
$withdrawals  = $service->getWithdrawalRequests(null, 10);
$recentPays   = $dashboard['recent_payments'];
$configRows   = $dashboard['config'];

// ─── توابع کمکی ──────────────────────────────────────────────────────────────
function n(int $v): string { return number_format($v); }
function statusBadge(string $s): string {
    $map = [
        'paid'        => ['#22c55e','پرداخت‌شده'],
        'pending'     => ['#f59e0b','در انتظار'],
        'failed'      => ['#ef4444','ناموفق'],
        'refunded'    => ['#8b5cf6','برگشت‌خورده'],
        'expired'     => ['#6b7280','منقضی'],
        'completed'   => ['#22c55e','تکمیل‌شده'],
        'submitted'   => ['#3b82f6','ارسال‌شده'],
        'processing'  => ['#f59e0b','در پردازش'],
        'rejected'    => ['#ef4444','رد‌شده'],
        'manual'      => ['#6366f1','دستی'],
        'auto_threshold'=>['#f59e0b','خودکار-آستانه'],
    ];
    [$color,$label] = $map[$s] ?? ['#9ca3af',$s];
    return "<span style='background:{$color};color:#fff;padding:2px 8px;border-radius:12px;font-size:12px;'>{$label}</span>";
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>پنل مدیریت درگاه بله — ویانزا</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Vazirmatn:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<style>
  *{box-sizing:border-box;margin:0;padding:0}
  :root{
    --bg:#0f1117;--surface:#1a1d27;--surface2:#21253a;
    --border:#2e3350;--text:#e2e8f0;--muted:#94a3b8;
    --accent:#6366f1;--accent2:#8b5cf6;
    --green:#22c55e;--yellow:#f59e0b;--red:#ef4444;--blue:#3b82f6;
  }
  body{font-family:'Vazirmatn',sans-serif;background:var(--bg);color:var(--text);min-height:100vh;direction:rtl}
  a{color:var(--accent);text-decoration:none}

  /* ── Header ── */
  .header{background:linear-gradient(135deg,#1e1b4b,#312e81,#1e1b4b);padding:20px 30px;
          display:flex;align-items:center;gap:14px;border-bottom:1px solid var(--border);box-shadow:0 2px 20px rgba(99,102,241,.2)}
  .header-logo{width:44px;height:44px;background:var(--accent);border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:22px}
  .header h1{font-size:18px;font-weight:700}
  .header p{font-size:12px;color:var(--muted);margin-top:2px}
  .badge-test{background:var(--yellow);color:#000;font-size:11px;padding:2px 8px;border-radius:20px;margin-right:8px;font-weight:600}
  .badge-live{background:var(--green);color:#000;font-size:11px;padding:2px 8px;border-radius:20px;margin-right:8px;font-weight:600}

  /* ── Layout ── */
  .container{max-width:1300px;margin:0 auto;padding:24px 20px}
  .grid-2{display:grid;grid-template-columns:1fr 1fr;gap:20px}
  .grid-3{display:grid;grid-template-columns:1fr 1fr 1fr;gap:20px}
  .grid-4{display:grid;grid-template-columns:repeat(4,1fr);gap:16px}
  @media(max-width:900px){.grid-2,.grid-3,.grid-4{grid-template-columns:1fr}}

  /* ── Cards ── */
  .card{background:var(--surface);border:1px solid var(--border);border-radius:14px;padding:20px}
  .card-title{font-size:13px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;margin-bottom:16px;display:flex;align-items:center;gap:8px}

  /* ── Stat boxes ── */
  .stat{background:var(--surface2);border:1px solid var(--border);border-radius:12px;padding:18px;
        display:flex;flex-direction:column;gap:6px;transition:transform .2s}
  .stat:hover{transform:translateY(-2px)}
  .stat-icon{font-size:22px}
  .stat-value{font-size:22px;font-weight:700;color:var(--text)}
  .stat-label{font-size:12px;color:var(--muted)}
  .stat-sub{font-size:11px;color:var(--muted);margin-top:2px}

  /* ── Wallet gauge ── */
  .gauge-wrap{padding:10px 0}
  .gauge-bar{height:14px;border-radius:8px;background:var(--surface2);border:1px solid var(--border);overflow:hidden;margin:8px 0}
  .gauge-fill{height:100%;border-radius:8px;transition:width .8s ease;
              background:linear-gradient(90deg,var(--green),var(--yellow),var(--red))}
  .gauge-labels{display:flex;justify-content:space-between;font-size:11px;color:var(--muted)}

  /* ── Alert message ── */
  .alert{padding:12px 16px;border-radius:10px;margin-bottom:20px;font-size:14px;font-weight:500}
  .alert-success{background:rgba(34,197,94,.15);border:1px solid var(--green);color:var(--green)}
  .alert-warning{background:rgba(245,158,11,.15);border:1px solid var(--yellow);color:var(--yellow)}
  .alert-danger{background:rgba(239,68,68,.15);border:1px solid var(--red);color:var(--red)}
  .alert-info{background:rgba(99,102,241,.15);border:1px solid var(--accent);color:#a5b4fc}

  /* ── Tables ── */
  .table-wrap{overflow-x:auto}
  table{width:100%;border-collapse:collapse;font-size:13px}
  th{background:var(--surface2);color:var(--muted);font-weight:600;padding:10px 12px;text-align:right;border-bottom:1px solid var(--border);white-space:nowrap}
  td{padding:10px 12px;border-bottom:1px solid rgba(46,51,80,.5);vertical-align:middle}
  tr:last-child td{border-bottom:none}
  tr:hover td{background:rgba(99,102,241,.04)}

  /* ── Forms ── */
  .form-group{margin-bottom:16px}
  .form-group label{display:block;font-size:13px;color:var(--muted);margin-bottom:6px;font-weight:500}
  .form-group .desc{font-size:11px;color:rgba(148,163,184,.6);margin-top:4px}
  input[type=text],input[type=password],input[type=number],select,textarea{
    width:100%;background:var(--surface2);border:1px solid var(--border);color:var(--text);
    border-radius:8px;padding:9px 12px;font-size:14px;font-family:inherit;direction:rtl;
    transition:border-color .2s}
  input:focus,select:focus,textarea:focus{outline:none;border-color:var(--accent);box-shadow:0 0 0 3px rgba(99,102,241,.15)}
  input[type=password]{letter-spacing:2px}
  textarea{resize:vertical;min-height:70px}

  /* ── Buttons ── */
  .btn{display:inline-flex;align-items:center;gap:6px;padding:9px 18px;border-radius:8px;
       border:none;cursor:pointer;font-size:14px;font-family:inherit;font-weight:600;transition:all .2s}
  .btn-primary{background:var(--accent);color:#fff}.btn-primary:hover{background:#4f46e5}
  .btn-danger{background:var(--red);color:#fff}.btn-danger:hover{background:#dc2626}
  .btn-warning{background:var(--yellow);color:#000}.btn-warning:hover{background:#d97706}
  .btn-success{background:var(--green);color:#000}.btn-success:hover{background:#16a34a}
  .btn-ghost{background:transparent;border:1px solid var(--border);color:var(--muted)}.btn-ghost:hover{border-color:var(--accent);color:var(--accent)}
  .btn-sm{padding:5px 12px;font-size:12px}

  /* ── Tabs ── */
  .tabs{display:flex;gap:4px;background:var(--surface2);border:1px solid var(--border);border-radius:12px;padding:4px;margin-bottom:24px}
  .tab{flex:1;text-align:center;padding:10px;border-radius:8px;cursor:pointer;font-size:13px;font-weight:500;
       color:var(--muted);transition:all .2s;border:none;background:transparent;font-family:inherit}
  .tab.active{background:var(--accent);color:#fff;box-shadow:0 2px 10px rgba(99,102,241,.4)}
  .tab-panel{display:none}.tab-panel.active{display:block}

  /* ── Section titles ── */
  .section-title{font-size:16px;font-weight:700;margin-bottom:16px;display:flex;align-items:center;gap:8px;
                 padding-bottom:12px;border-bottom:1px solid var(--border)}

  /* ── Withdrawal form modal style ── */
  .inline-form{background:var(--surface2);border:1px solid var(--border);border-radius:10px;padding:16px;margin-top:12px}
</style>
</head>
<body>

<!-- Header -->
<div class="header">
  <div class="header-logo">💙</div>
  <div>
    <h1>
      پنل مدیریت درگاه کیف‌پول بله
      <?php if($service->getConfig('use_test_mode',true)): ?>
        <span class="badge-test">🧪 حالت تست</span>
      <?php else: ?>
        <span class="badge-live">🟢 واقعی</span>
      <?php endif; ?>
    </h1>
    <p>ویانزا — مدیریت پرداخت، سقف‌ها و انتقال وجه</p>
  </div>
</div>

<div class="container">

  <!-- Alert -->
  <?php if($message): ?>
    <div class="alert alert-<?= $msgType === 'success' ? 'success' : ($msgType === 'warning' ? 'warning' : 'danger') ?>">
      <?= htmlspecialchars($message) ?>
    </div>
  <?php endif; ?>

  <!-- Wallet Capacity Alert -->
  <?php if(!$capacity['allowed']): ?>
    <div class="alert alert-danger">
      ⛔ <strong>سقف کیف‌پول تکمیل شده!</strong> تا زمان انتقال وجه، پرداخت‌های جدید متوقف هستند.
    </div>
  <?php elseif($capacity['warning']): ?>
    <div class="alert alert-warning">
      ⚠️ <strong>هشدار:</strong> موجودی کیف‌پول به <?= $capacity['percent'] ?>% سقف رسیده. درخواست انتقال وجه توصیه می‌شود.
    </div>
  <?php endif; ?>

  <!-- Tabs -->
  <div class="tabs">
    <button class="tab active" onclick="showTab('dashboard')">📊 داشبورد</button>
    <button class="tab" onclick="showTab('payments')">💳 تراکنش‌ها</button>
    <button class="tab" onclick="showTab('withdrawals')">🏦 انتقال وجه</button>
    <button class="tab" onclick="showTab('settings')">⚙️ تنظیمات</button>
  </div>

  <!-- ════════════════════ TAB: DASHBOARD ════════════════════ -->
  <div id="tab-dashboard" class="tab-panel active">

    <!-- Stat cards -->
    <div class="grid-4" style="margin-bottom:20px">
      <div class="stat">
        <span class="stat-icon">💰</span>
        <span class="stat-value"><?= n($capacity['current_toman']) ?></span>
        <span class="stat-label">موجودی فعلی (تومان)</span>
        <span class="stat-sub">از آخرین انتقال</span>
      </div>
      <div class="stat">
        <span class="stat-icon">🚫</span>
        <span class="stat-value"><?= n($capacity['max_toman']) ?></span>
        <span class="stat-label">سقف کیف‌پول (تومان)</span>
        <span class="stat-sub">مانده: <?= n($capacity['remaining_toman']) ?> ت</span>
      </div>
      <div class="stat">
        <span class="stat-icon">✅</span>
        <span class="stat-value"><?= $stats['paid_count'] ?? 0 ?></span>
        <span class="stat-label">تراکنش موفق</span>
        <span class="stat-sub"><?= n((int)($stats['confirmed_received_toman'] ?? 0)) ?> تومان</span>
      </div>
      <div class="stat">
        <span class="stat-icon">⏳</span>
        <span class="stat-value"><?= $stats['pending_count'] ?? 0 ?></span>
        <span class="stat-label">در انتظار پرداخت</span>
        <span class="stat-sub"><?= n((int)($stats['pending_toman'] ?? 0)) ?> تومان</span>
      </div>
    </div>

    <!-- Wallet Gauge -->
    <div class="card" style="margin-bottom:20px">
      <div class="card-title">🔋 وضعیت ظرفیت کیف‌پول</div>
      <div class="gauge-wrap">
        <div class="gauge-labels">
          <span>۰</span>
          <span>آستانه هشدار: <?= n((int)$service->getConfig('auto_withdrawal_threshold',12000000)) ?> ت</span>
          <span>سقف: <?= n($capacity['max_toman']) ?> ت</span>
        </div>
        <div class="gauge-bar">
          <div class="gauge-fill" style="width:<?= min($capacity['percent'],100) ?>%"></div>
        </div>
        <div style="text-align:center;font-size:13px;color:<?= $capacity['warning'] ? 'var(--yellow)' : 'var(--green)' ?>">
          <strong><?= $capacity['percent'] ?>%</strong> اشغال شده
          — موجودی: <strong><?= n($capacity['current_toman']) ?> تومان</strong>
        </div>
      </div>
    </div>

    <div class="grid-2">
      <!-- Quick Actions -->
      <div class="card">
        <div class="card-title">⚡ اقدامات سریع</div>
        <form method="POST" style="display:flex;flex-direction:column;gap:12px">
          <input type="hidden" name="key" value="<?= htmlspecialchars($apiKey) ?>">
          <input type="hidden" name="action" value="request_withdrawal">
          <button type="submit" class="btn btn-warning" <?= $capacity['current_toman'] <= 0 ? 'disabled' : '' ?>>
            🏦 درخواست انتقال وجه دستی
          </button>
        </form>
        <div style="margin-top:12px;font-size:12px;color:var(--muted)">
          موجودی: <strong><?= n($capacity['current_toman']) ?> تومان</strong><br>
          آخرین انتقال: <?= $dashboard['last_withdrawal']['completed_at'] ?? '—' ?>
        </div>
      </div>

      <!-- Recent Activity -->
      <div class="card">
        <div class="card-title">📋 آخرین درخواست‌های انتقال</div>
        <?php if(empty($withdrawals)): ?>
          <p style="color:var(--muted);font-size:13px;text-align:center;padding:20px">هیچ درخواستی ثبت نشده</p>
        <?php else: ?>
          <?php foreach(array_slice($withdrawals,0,3) as $wr): ?>
            <div style="display:flex;justify-content:space-between;align-items:center;padding:8px 0;border-bottom:1px solid var(--border)">
              <div>
                <div style="font-size:13px">#<?= $wr['id'] ?> — <?= n($wr['requested_amount_toman']) ?> تومان</div>
                <div style="font-size:11px;color:var(--muted)"><?= $wr['created_at'] ?></div>
              </div>
              <?= statusBadge($wr['status']) ?>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- ════════════════════ TAB: PAYMENTS ════════════════════ -->
  <div id="tab-payments" class="tab-panel">
    <div class="section-title">💳 تاریخچه تراکنش‌ها</div>
    <div class="card">
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>#</th><th>چت‌آیدی</th><th>سفارش</th><th>قسط</th>
              <th>مبلغ (تومان)</th><th>وضعیت</th><th>Payload</th><th>تاریخ</th>
            </tr>
          </thead>
          <tbody>
            <?php
            $pays = $db->query("SELECT * FROM bale_payments ORDER BY created_at DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
            foreach($pays as $p):
            ?>
            <tr>
              <td><?= $p['id'] ?></td>
              <td><code style="font-size:11px"><?= $p['chat_id'] ?></code></td>
              <td>#<?= $p['order_id'] ?> <span style="font-size:11px;color:var(--muted)"><?= $p['order_source'] ?></span></td>
              <td style="text-align:center"><?= $p['installment_index'] ?>/<?= $p['installment_total'] ?></td>
              <td><strong><?= n($p['amount_toman']) ?></strong></td>
              <td><?= statusBadge($p['status']) ?></td>
              <td><code style="font-size:10px;color:var(--muted)"><?= htmlspecialchars($p['invoice_payload']) ?></code></td>
              <td style="font-size:11px;color:var(--muted)"><?= $p['created_at'] ?></td>
            </tr>
            <?php endforeach; ?>
            <?php if(empty($pays)): ?>
              <tr><td colspan="8" style="text-align:center;color:var(--muted);padding:30px">هیچ تراکنشی ثبت نشده</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <!-- ════════════════════ TAB: WITHDRAWALS ════════════════════ -->
  <div id="tab-withdrawals" class="tab-panel">
    <div class="section-title">🏦 مدیریت انتقال وجه</div>

    <!-- فرم درخواست دستی -->
    <div class="card" style="margin-bottom:20px">
      <div class="card-title">➕ درخواست انتقال وجه دستی</div>
      <div style="display:flex;gap:16px;align-items:center">
        <div style="flex:1">
          <p style="font-size:13px;color:var(--muted)">
            موجودی قابل انتقال: <strong style="color:var(--text)"><?= n($capacity['current_toman']) ?> تومان</strong><br>
            شبا مقصد: <strong style="color:var(--text)"><?= $service->getConfig('withdrawal_shaba','تعریف نشده') ?></strong>
          </p>
        </div>
        <form method="POST">
          <input type="hidden" name="key" value="<?= htmlspecialchars($apiKey) ?>">
          <input type="hidden" name="action" value="request_withdrawal">
          <button type="submit" class="btn btn-warning" <?= $capacity['current_toman'] <= 0 ? 'disabled' : '' ?>>
            🏦 ثبت درخواست انتقال
          </button>
        </form>
      </div>
    </div>

    <!-- لیست درخواست‌ها -->
    <div class="card">
      <div class="card-title">📋 تاریخچه درخواست‌های انتقال</div>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>#</th><th>نوع</th><th>موجودی</th><th>مبلغ درخواست</th>
              <th>وضعیت</th><th>شبا</th><th>تاریخ</th><th>اقدام</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach($withdrawals as $wr): ?>
            <tr>
              <td><?= $wr['id'] ?></td>
              <td><?= statusBadge($wr['trigger_type']) ?></td>
              <td><?= n($wr['wallet_balance_toman']) ?></td>
              <td><strong><?= n($wr['requested_amount_toman']) ?></strong></td>
              <td><?= statusBadge($wr['status']) ?></td>
              <td style="font-size:11px;direction:ltr"><?= htmlspecialchars($wr['destination_shaba'] ?? '—') ?></td>
              <td style="font-size:11px;color:var(--muted)"><?= $wr['created_at'] ?></td>
              <td>
                <?php if($wr['status'] === 'pending' || $wr['status'] === 'submitted'): ?>
                  <button class="btn btn-ghost btn-sm" onclick="toggleUpdateForm(<?= $wr['id'] ?>)">✏️ بروزرسانی</button>
                <?php else: ?>
                  <span style="color:var(--muted);font-size:12px"><?= $wr['completed_at'] ?? '—' ?></span>
                <?php endif; ?>
              </td>
            </tr>
            <!-- فرم بروزرسانی inline -->
            <tr id="update-form-<?= $wr['id'] ?>" style="display:none">
              <td colspan="8">
                <form method="POST" class="inline-form">
                  <input type="hidden" name="key" value="<?= htmlspecialchars($apiKey) ?>">
                  <input type="hidden" name="action" value="update_withdrawal">
                  <input type="hidden" name="withdrawal_id" value="<?= $wr['id'] ?>">
                  <div class="grid-2" style="gap:12px">
                    <div class="form-group">
                      <label>وضعیت جدید</label>
                      <select name="withdrawal_status">
                        <option value="submitted">ارسال‌شده به بله</option>
                        <option value="processing">در پردازش</option>
                        <option value="completed">تکمیل‌شده ✅</option>
                        <option value="failed">ناموفق ❌</option>
                        <option value="rejected">رد‌شده</option>
                      </select>
                    </div>
                    <div class="form-group">
                      <label>شناسه مرجع بله (اختیاری)</label>
                      <input type="text" name="bale_ref" placeholder="reference ID از بله">
                    </div>
                  </div>
                  <div class="form-group">
                    <label>یادداشت ادمین</label>
                    <textarea name="admin_note" rows="2" placeholder="توضیحات اختیاری..."></textarea>
                  </div>
                  <button type="submit" class="btn btn-success btn-sm">💾 ذخیره</button>
                </form>
              </td>
            </tr>
            <?php endforeach; ?>
            <?php if(empty($withdrawals)): ?>
              <tr><td colspan="8" style="text-align:center;color:var(--muted);padding:30px">هیچ درخواستی ثبت نشده</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <!-- ════════════════════ TAB: SETTINGS ════════════════════ -->
  <div id="tab-settings" class="tab-panel">
    <div class="section-title">⚙️ تنظیمات درگاه بله</div>
    <form method="POST">
      <input type="hidden" name="key" value="<?= htmlspecialchars($apiKey) ?>">
      <input type="hidden" name="action" value="save_config">

      <?php
      // گروه‌بندی تنظیمات
      $groups = [
          'توکن و حالت اتصال'  => ['payment_token','payment_token_test','use_test_mode'],
          'محدودیت‌های تراکنش' => ['max_single_transaction_toman','max_wallet_balance_toman','auto_withdrawal_threshold','auto_withdrawal_enabled'],
          'حساب مقصد انتقال'   => ['withdrawal_shaba','withdrawal_account_name'],
          'اعلان‌ها'            => ['admin_notify_chat_id','notify_on_payment','notify_on_threshold_warning'],
          'پیام‌های قابل تنظیم'=> ['payment_success_message','installment_intro_message'],
      ];
      $configByKey = [];
      foreach($configRows as $row) $configByKey[$row['config_key']] = $row;
      ?>

      <?php foreach($groups as $groupLabel => $keys): ?>
        <div class="card" style="margin-bottom:16px">
          <div class="card-title">📌 <?= $groupLabel ?></div>
          <?php foreach($keys as $key):
            $row = $configByKey[$key] ?? null;
            if(!$row) continue;
          ?>
            <div class="form-group">
              <label><?= htmlspecialchars($row['label']) ?></label>
              <?php if($row['config_type'] === 'boolean'): ?>
                <select name="config_values[]">
                  <option value="1" <?= ($row['config_value'] === '••••••••' || $row['config_value'] == '1') ? 'selected' : '' ?>>✅ فعال</option>
                  <option value="0" <?= $row['config_value'] == '0' ? 'selected' : '' ?>>❌ غیرفعال</option>
                </select>
              <?php elseif(str_contains($key,'_message')): ?>
                <textarea name="config_values[]"><?= htmlspecialchars($row['config_value']) ?></textarea>
              <?php else: ?>
                <input type="<?= $row['is_sensitive'] ? 'password' : (in_array($row['config_type'],['integer']) ? 'number' : 'text') ?>"
                       name="config_values[]"
                       value="<?= htmlspecialchars($row['config_value']) ?>">
              <?php endif; ?>
              <input type="hidden" name="config_keys[]" value="<?= htmlspecialchars($key) ?>">
              <?php if($row['description']): ?>
                <div class="desc">💡 <?= htmlspecialchars($row['description']) ?></div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>

      <div style="text-align:center;padding-top:8px">
        <button type="submit" class="btn btn-primary" style="min-width:200px">💾 ذخیره همه تنظیمات</button>
      </div>
    </form>
  </div>

</div><!-- /container -->

<script>
function showTab(name) {
  document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
  document.querySelectorAll('.tab').forEach(t => t.classList.remove('active'));
  document.getElementById('tab-' + name).classList.add('active');
  event.target.classList.add('active');
}
function toggleUpdateForm(id) {
  var row = document.getElementById('update-form-' + id);
  row.style.display = row.style.display === 'none' ? 'table-row' : 'none';
}
</script>
</body>
</html>
