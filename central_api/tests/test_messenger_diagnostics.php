<?php
// E:\proje\my_api\central_api\tests\test_messenger_diagnostics.php
// پنل مدرن دیباگ و مانیتورینگ آنی اتوماسیون پیام‌رسان‌ها (بله، تلگرام، ایتا، روبیکا)

ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

// Auth Check
$providedKey = $_GET['key'] ?? '';
if (empty($providedKey) || $providedKey !== (defined('UI_API_KEY') ? UI_API_KEY : '')) {
    http_response_code(403);
    echo "<h1>403 Forbidden</h1><p>سند اعتبار نامعتبر است. پارامتر key را در آدرس مشخص کنید.</p>";
    exit;
}

$database = new Database();
$db = $database->getConnection();

// اکشن: اجرای فوری پردازشگرهای صف (Ajax)
$ajaxAction = $_GET['ajax_action'] ?? '';
if (!empty($ajaxAction)) {
    header('Content-Type: application/json; charset=utf-8');
    
    try {
        if ($ajaxAction === 'run_woo_sync') {
            require_once __DIR__ . '/../services/ProductService.php';
            $productService = new ProductService($db);
            $res = $productService->processWooCommerceSyncQueue(
                WOOCOMMERCE_API_URL,
                WOOCOMMERCE_CONSUMER_KEY,
                WOOCOMMERCE_CONSUMER_SECRET,
                10
            );
            echo json_encode(['success' => true, 'data' => $res]);
            exit;
        }
        
        if ($ajaxAction === 'run_messenger_sync') {
            require_once __DIR__ . '/../services/MessengerQueueWorker.php';
            $msgWorker = new MessengerQueueWorker($db);
            $res = $msgWorker->processQueue();
            echo json_encode(['success' => true, 'data' => $res]);
            exit;
        }
        
        if ($ajaxAction === 'clear_logs') {
            $logFile = __DIR__ . '/../logs/messenger_debug.log';
            if (file_exists($logFile)) {
                @unlink($logFile);
            }
            echo json_encode(['success' => true, 'message' => 'لاگ دیباگ با موفقیت پاکسازی شد.']);
            exit;
        }
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
}

// واکشی آمارهای دیتابیس
// ۱. کانال‌های فعال
$channelsStmt = $db->query("SELECT * FROM telegram_channels");
$channels = $channelsStmt->fetchAll(PDO::FETCH_ASSOC);

// ۲. صف ووکامرس (woo_sync_queue)
$wooQueueStmt = $db->query("SELECT status, COUNT(*) as count FROM product_sync_queue GROUP BY status");
$wooQueueStats = $wooQueueStmt->fetchAll(PDO::FETCH_KEY_PAIR);

// ۳. صف پیام‌رسان‌ها (messenger_queue)
$msgQueueStmt = $db->query("SELECT status, COUNT(*) as count FROM messenger_queue GROUP BY status");
$msgQueueStats = $msgQueueStmt->fetchAll(PDO::FETCH_KEY_PAIR);

// خواندن لاگ دیباگ
$logFile = __DIR__ . '/../logs/messenger_debug.log';
$logLines = [];
if (file_exists($logFile)) {
    $lines = file($logFile);
    $logLines = array_slice($lines, -120); // ۱۲۰ سطر آخر
    $logLines = array_reverse($logLines); // جدیدترین‌ها اول
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>داشبورد دیباگ پیام‌رسان‌ها | پچین اتومیشن</title>
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;600;800&family=Vazirmatn:wght@300;400;700;900&display=swap" rel="stylesheet">
    <!-- FontAwesome for Premium Icons -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <style>
        :root {
            --bg-color: #0b0f19;
            --panel-bg: rgba(17, 24, 39, 0.7);
            --primary: #6366f1;
            --primary-glow: rgba(99, 102, 241, 0.4);
            --success: #10b981;
            --success-glow: rgba(16, 185, 129, 0.3);
            --danger: #ef4444;
            --danger-glow: rgba(239, 68, 68, 0.3);
            --warning: #f59e0b;
            --text-main: #f3f4f6;
            --text-muted: #9ca3af;
            --border: rgba(255, 255, 255, 0.08);
            --font-main: 'Vazirmatn', 'Outfit', sans-serif;
            --font-mono: 'Consolas', monospace;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
        }

        body {
            background-color: var(--bg-color);
            background-image: 
                radial-gradient(at 10% 20%, rgba(99, 102, 241, 0.15) 0px, transparent 50%),
                radial-gradient(at 90% 80%, rgba(16, 185, 129, 0.1) 0px, transparent 50%);
            background-attachment: fixed;
            color: var(--text-main);
            font-family: var(--font-main);
            min-height: 100vh;
            padding: 2rem 1rem;
        }

        .container {
            max-width: 1300px;
            margin: 0 auto;
        }

        /* Glassmorphism Header */
        header {
            background: var(--panel-bg);
            backdrop-filter: blur(16px);
            border: 1px solid var(--border);
            border-radius: 20px;
            padding: 1.5rem 2rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 2rem;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.3);
        }

        .brand-section {
            display: flex;
            align-items: center;
            gap: 1rem;
        }

        .brand-logo {
            width: 48px;
            height: 48px;
            background: linear-gradient(135deg, var(--primary), var(--success));
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.5rem;
            color: white;
            box-shadow: 0 0 15px var(--primary-glow);
        }

        .brand-title h1 {
            font-size: 1.25rem;
            font-weight: 800;
            letter-spacing: -0.5px;
        }

        .brand-title p {
            font-size: 0.8rem;
            color: var(--text-muted);
        }

        .status-badge {
            background: rgba(16, 185, 129, 0.1);
            color: var(--success);
            border: 1px solid rgba(16, 185, 129, 0.2);
            padding: 0.5rem 1rem;
            border-radius: 99px;
            font-size: 0.85rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .status-dot {
            width: 8px;
            height: 8px;
            background-color: var(--success);
            border-radius: 50%;
            animation: pulse 1.5s infinite;
        }

        @keyframes pulse {
            0% { transform: scale(0.9); opacity: 0.5; }
            50% { transform: scale(1.2); opacity: 1; box-shadow: 0 0 10px var(--success); }
            100% { transform: scale(0.9); opacity: 0.5; }
        }

        /* Dashboard Grid Layout */
        .dashboard-grid {
            display: grid;
            grid-template-columns: 1fr 2fr;
            gap: 1.5rem;
            margin-bottom: 2rem;
        }

        @media (max-width: 992px) {
            .dashboard-grid {
                grid-template-columns: 1fr;
            }
        }

        /* Glass Cards */
        .card {
            background: var(--panel-bg);
            backdrop-filter: blur(12px);
            border: 1px solid var(--border);
            border-radius: 20px;
            padding: 1.75rem;
            box-shadow: 0 8px 32px rgba(0, 0, 0, 0.2);
        }

        .card-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 1.5rem;
            border-bottom: 1px solid var(--border);
            padding-bottom: 0.75rem;
        }

        .card-title {
            font-size: 1.05rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 0.75rem;
        }

        .card-title i {
            color: var(--primary);
        }

        /* Quick Action Buttons */
        .actions-container {
            display: flex;
            flex-direction: column;
            gap: 1rem;
        }

        .btn {
            background: linear-gradient(135deg, rgba(99, 102, 241, 0.1), rgba(99, 102, 241, 0.2));
            color: var(--text-main);
            border: 1px solid rgba(99, 102, 241, 0.3);
            border-radius: 12px;
            padding: 0.9rem 1.25rem;
            font-family: var(--font-main);
            font-size: 0.9rem;
            font-weight: 700;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: space-between;
            text-decoration: none;
            width: 100%;
        }

        .btn:hover {
            background: var(--primary);
            box-shadow: 0 0 15px var(--primary-glow);
            border-color: var(--primary);
            transform: translateY(-2px);
        }

        .btn-success {
            background: linear-gradient(135deg, rgba(16, 185, 129, 0.1), rgba(16, 185, 129, 0.2));
            border-color: rgba(16, 185, 129, 0.3);
        }

        .btn-success:hover {
            background: var(--success);
            box-shadow: 0 0 15px var(--success-glow);
            border-color: var(--success);
        }

        .btn-danger {
            background: linear-gradient(135deg, rgba(239, 68, 68, 0.1), rgba(239, 68, 68, 0.2));
            border-color: rgba(239, 68, 68, 0.3);
        }

        .btn-danger:hover {
            background: var(--danger);
            box-shadow: 0 0 15px var(--danger-glow);
            border-color: var(--danger);
        }

        .btn-icon {
            font-size: 1.1rem;
        }

        /* Stats Cards */
        .stats-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1rem;
            margin-bottom: 1.5rem;
        }

        .stat-box {
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 1rem;
            text-align: center;
        }

        .stat-value {
            font-size: 1.8rem;
            font-weight: 800;
            color: var(--text-main);
            margin-top: 0.25rem;
        }

        .stat-value.success { color: var(--success); }
        .stat-value.danger { color: var(--danger); }
        .stat-value.warning { color: var(--warning); }
        .stat-value.primary { color: var(--primary); }

        .stat-label {
            font-size: 0.75rem;
            color: var(--text-muted);
            font-weight: 600;
        }

        /* Channel List Styling */
        .channel-list {
            display: flex;
            flex-direction: column;
            gap: 0.75rem;
            max-height: 250px;
            overflow-y: auto;
            padding-right: 0.25rem;
        }

        .channel-item {
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 0.75rem 1rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .channel-info {
            display: flex;
            align-items: center;
            gap: 0.75rem;
        }

        .channel-logo {
            width: 32px;
            height: 32px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 0.9rem;
            font-weight: bold;
        }

        .channel-logo.bale { background: #3b82f6; color: white; }
        .channel-logo.telegram { background: #0088cc; color: white; }
        .channel-logo.eitaa { background: #f97316; color: white; }
        .channel-logo.rubika { background: #e11d48; color: white; }

        .channel-details h4 {
            font-size: 0.85rem;
            font-weight: 700;
        }

        .channel-details p {
            font-size: 0.7rem;
            color: var(--text-muted);
        }

        /* Console Terminal Log UI */
        .console-card {
            display: flex;
            flex-direction: column;
            height: 600px;
        }

        .console-body {
            flex-grow: 1;
            background: #05070c;
            border: 1px solid rgba(255, 255, 255, 0.05);
            border-radius: 12px;
            padding: 1.25rem;
            overflow-y: auto;
            font-family: var(--font-mono);
            font-size: 0.85rem;
            line-height: 1.6;
            display: flex;
            flex-direction: column;
            gap: 0.5rem;
            box-shadow: inset 0 0 20px rgba(0, 0, 0, 0.8);
        }

        .log-row {
            white-space: pre-wrap;
            word-break: break-all;
            padding: 0.25rem 0.5rem;
            border-radius: 4px;
            border-left: 3px solid transparent;
        }

        /* Log colors based on steps */
        .log-row.start   { color: #ffd700; background: rgba(255, 215, 0, 0.03); border-left-color: #ffd700; }
        .log-row.success { color: #00ff7f; background: rgba(0, 255, 127, 0.03); border-left-color: #00ff7f; }
        .log-row.fail    { color: #ff4500; background: rgba(255, 69, 0, 0.03); border-left-color: #ff4500; }
        .log-row.skip    { color: #87cefa; background: rgba(135, 206, 250, 0.03); border-left-color: #87cefa; }
        .log-row.default { color: #dcdcdc; }

        .log-timestamp {
            color: #556b2f;
            user-select: none;
            margin-left: 0.5rem;
        }

        .log-tag {
            font-weight: 700;
            padding: 0 0.25rem;
            border-radius: 3px;
            margin-left: 0.5rem;
        }

        .log-tag.start   { background: rgba(255, 215, 0, 0.2); }
        .log-tag.success { background: rgba(0, 255, 127, 0.2); }
        .log-tag.fail    { background: rgba(255, 69, 0, 0.2); }
        .log-tag.skip    { background: rgba(135, 206, 250, 0.2); }

        /* Loader Overlay */
        .loader-overlay {
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(11, 15, 25, 0.85);
            backdrop-filter: blur(8px);
            z-index: 9999;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            opacity: 0;
            pointer-events: none;
        }

        .loader-overlay.active {
            opacity: 1;
            pointer-events: all;
        }

        .spinner {
            width: 60px;
            height: 60px;
            border: 4px solid var(--border);
            border-top-color: var(--primary);
            border-radius: 50%;
            animation: spin 1s infinite linear;
            box-shadow: 0 0 20px var(--primary-glow);
            margin-bottom: 1.5rem;
        }

        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }

        .loader-text {
            font-size: 1.1rem;
            font-weight: 700;
            color: var(--text-main);
        }

        /* Modal popup result */
        .popup-modal {
            position: fixed;
            top: 50%; left: 50%;
            transform: translate(-50%, -50%) scale(0.9);
            width: 90%;
            max-width: 600px;
            background: #111827;
            border: 1px solid var(--border);
            border-radius: 20px;
            padding: 2rem;
            z-index: 10000;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.5);
            opacity: 0;
            pointer-events: none;
        }

        .popup-modal.active {
            opacity: 1;
            pointer-events: all;
            transform: translate(-50%, -50%) scale(1);
        }

        .modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 1px solid var(--border);
            padding-bottom: 0.75rem;
            margin-bottom: 1.25rem;
        }

        .modal-body {
            font-family: var(--font-mono);
            font-size: 0.85rem;
            background: #000;
            padding: 1rem;
            border-radius: 10px;
            max-height: 350px;
            overflow-y: auto;
            white-space: pre-wrap;
            color: #00ff7f;
            border: 1px solid rgba(255,255,255,0.05);
        }

        .modal-close {
            background: var(--primary);
            color: white;
            border: none;
            padding: 0.5rem 1.25rem;
            border-radius: 8px;
            cursor: pointer;
            font-family: var(--font-main);
            font-weight: bold;
            margin-top: 1.25rem;
            float: left;
        }

        .modal-close:hover {
            opacity: 0.9;
        }
    </style>
</head>
<body>

<div class="loader-overlay" id="globalLoader">
    <div class="spinner"></div>
    <div class="loader-text" id="loaderText">در حال پردازش درخواست دیباگ...</div>
</div>

<div class="popup-modal" id="resultModal">
    <div class="modal-header">
        <h3 id="modalTitle" style="font-size: 1.1rem; font-weight: bold;">نتیجه عملیات</h3>
        <i class="fa-solid fa-circle-check" id="modalIcon" style="color: var(--success); font-size: 1.25rem;"></i>
    </div>
    <div class="modal-body" id="modalBody">...</div>
    <button class="modal-close" onclick="closeModal()">بستن</button>
</div>

<div class="container">
    <!-- Header -->
    <header>
        <div class="brand-section">
            <div class="brand-logo">
                <i class="fa-solid fa-tower-broadcast"></i>
            </div>
            <div class="brand-title">
                <h1>داشبورد دیباگ و مانیتورینگ بله و پیام‌رسان‌ها</h1>
                <p>سیستم پایش و ردیابی لحظه‌ای انتشار محصولات و تغییرات موجودی</p>
            </div>
        </div>
        <div class="status-badge">
            <span class="status-dot"></span>
            <span>سیستم زنده و آماده پردازش</span>
        </div>
    </header>

    <div class="dashboard-grid">
        <!-- Sidebar Controls & Stats -->
        <div class="sidebar-section" style="display: flex; flex-direction: column; gap: 1.5rem;">
            
            <!-- Stats Box -->
            <div class="card">
                <div class="card-header">
                    <span class="card-title"><i class="fa-solid fa-chart-pie"></i> وضعیت صف‌های پردازش</span>
                </div>
                
                <h4 style="font-size: 0.8rem; color: var(--text-muted); margin-bottom: 0.5rem;"><i class="fa-brands fa-wordpress"></i> صف همگام‌سازی ووکامرس (سایت):</h4>
                <div class="stats-grid">
                    <div class="stat-box">
                        <div class="stat-value warning"><?= $wooQueueStats['PENDING_SYNC'] ?? $wooQueueStats['PENDING_CREATE'] ?? $wooQueueStats['PENDING_UPDATE'] ?? 0 ?></div>
                        <div class="stat-label">در انتظار همگام‌سازی</div>
                    </div>
                    <div class="stat-box">
                        <div class="stat-value danger"><?= $wooQueueStats['FAILED'] ?? 0 ?></div>
                        <div class="stat-label">ناموفق / خطا دار</div>
                    </div>
                </div>

                <h4 style="font-size: 0.8rem; color: var(--text-muted); margin-bottom: 0.5rem;"><i class="fa-solid fa-paper-plane"></i> صف اتوماسیون پیام‌رسان‌ها (کانال‌ها):</h4>
                <div class="stats-grid">
                    <div class="stat-box">
                        <div class="stat-value primary"><?= $msgQueueStats['pending'] ?? 0 ?></div>
                        <div class="stat-label">در صف ارسال کانال</div>
                    </div>
                    <div class="stat-box">
                        <div class="stat-value success"><?= $msgQueueStats['sent'] ?? 0 ?></div>
                        <div class="stat-label">با موفقیت ارسال شده</div>
                    </div>
                </div>
            </div>

            <!-- Diagnostics Action Box -->
            <div class="card">
                <div class="card-header">
                    <span class="card-title"><i class="fa-solid fa-gears"></i> عملیات عیب‌یابی فوری</span>
                </div>
                <div class="actions-container">
                    
                    <button class="btn btn-success" onclick="runDiagnostic('run_woo_sync', 'در حال همگام‌سازی محصولات با ووکامرس...')">
                        <span>۱. پردازش صف ووکامرس (سایت)</span>
                        <i class="fa-brands fa-wordpress btn-icon"></i>
                    </button>
                    
                    <button class="btn" onclick="runDiagnostic('run_messenger_sync', 'در حال پردازش و شلیک پیام‌ها به کانال‌ها...')">
                        <span>۲. شلیک صف پیام‌رسان‌ها (بله/تلگرام)</span>
                        <i class="fa-solid fa-rocket btn-icon"></i>
                    </button>

                    <button class="btn btn-danger" onclick="runDiagnostic('clear_logs', 'در حال پاکسازی لاگ دیباگ...')">
                        <span>پاکسازی لاگ دیباگ اتوماسیون</span>
                        <i class="fa-solid fa-trash-can btn-icon"></i>
                    </button>
                    
                </div>
            </div>

            <!-- Active Channels -->
            <div class="card">
                <div class="card-header">
                    <span class="card-title"><i class="fa-solid fa-hashtag"></i> کانال‌های تعریف شده (<?= count($channels) ?>)</span>
                </div>
                <div class="channel-list">
                    <?php if (empty($channels)): ?>
                        <p style="font-size: 0.85rem; color: var(--text-muted); text-align: center;">هیچ کانالی در دیتابیس تعریف نشده است.</p>
                    <?php else: ?>
                        <?php foreach ($channels as $chan): ?>
                            <?php 
                            $mType = strtolower($chan['messenger_type'] ?? 'telegram');
                            $logoText = strtoupper(substr($mType, 0, 2));
                            ?>
                            <div class="channel-item">
                                <div class="channel-info">
                                    <div class="channel-logo <?= $mType ?>"><?= $logoText ?></div>
                                    <div class="channel-details">
                                        <h4><?= htmlspecialchars($chan['name']) ?></h4>
                                        <p>شناسه: <?= htmlspecialchars($chan['chat_id']) ?></p>
                                    </div>
                                </div>
                                <span style="font-size: 0.75rem; font-weight: bold; color: <?= $chan['is_active'] == 1 ? 'var(--success)' : 'var(--danger)' ?>">
                                    <?= $chan['is_active'] == 1 ? 'فعال' : 'غیرفعال' ?>
                                </span>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

        </div>

        <!-- Terminal Log Viewer Section -->
        <div class="console-section">
            <div class="card console-card">
                <div class="card-header" style="margin-bottom: 0.75rem;">
                    <span class="card-title"><i class="fa-solid fa-terminal"></i> مانیتورینگ آنی لاگ‌های ارتباطی (ترمینال دیباگ)</span>
                    <button class="btn" style="padding: 0.35rem 0.75rem; font-size: 0.75rem; width: auto; border-radius: 6px;" onclick="location.reload()">
                        <span>بروزرسانی لاگ</span>
                        <i class="fa-solid fa-rotate"></i>
                    </button>
                </div>
                <p style="font-size: 0.75rem; color: var(--text-muted); margin-bottom: 1rem;">
                    جدیدترین وقایع ارتباطی، خطاهای وب‌سرویس‌ها، محدودیت‌های دسته‌بندی و پاسخ‌های دریافتی از سرور بله/تلگرام را در این مانیتور مشاهده کنید (از جدید به قدیم):
                </p>
                <div class="console-body" id="consoleBody">
                    <?php if (empty($logLines)): ?>
                        <div class="log-row default" style="text-align: center; color: var(--text-muted); padding: 2rem 0;">
                            <i class="fa-solid fa-box-open" style="font-size: 2rem; margin-bottom: 0.5rem; display: block;"></i>
                            هیچ لاگ دیباگی یافت نشد. با انجام تغییر موجودی یا اجرای پردازشگرهای سمت راست، لاگ تولید کنید.
                        </div>
                    <?php else: ?>
                        <?php foreach ($logLines as $line): ?>
                            <?php 
                            // تجزیه سطر لاگ جهت رنگ‌بندی تمیز
                            $class = 'default';
                            $tagClass = '';
                            $tagText = 'INFO';
                            
                            if (preg_match('/\[(.*?)\] \[(.*?)\] \[(.*?)\] (.*)/', $line, $matches)) {
                                $timestamp = $matches[1];
                                $step = $matches[2];
                                $sku = $matches[3];
                                $msgBody = $matches[4];
                                
                                if (stripos($step, 'FAIL') !== false || stripos($step, 'ERROR') !== false) {
                                    $class = 'fail';
                                    $tagClass = 'fail';
                                    $tagText = 'FAIL';
                                } elseif (stripos($step, 'SUCCESS') !== false || stripos($step, 'SENT') !== false) {
                                    $class = 'success';
                                    $tagClass = 'success';
                                    $tagText = 'SUCCESS';
                                } elseif (stripos($step, 'START') !== false || stripos($step, 'PREPARE') !== false) {
                                    $class = 'start';
                                    $tagClass = 'start';
                                    $tagText = 'PROCESS';
                                } elseif (stripos($step, 'SKIP') !== false) {
                                    $class = 'skip';
                                    $tagClass = 'skip';
                                    $tagText = 'SKIP';
                                }
                            } else {
                                $timestamp = '';
                                $step = 'INFO';
                                $sku = '';
                                $msgBody = $line;
                            }
                            ?>
                            <div class="log-row <?= $class ?>">
                                <?php if (!empty($timestamp)): ?>
                                    <span class="log-timestamp">[<?= $timestamp ?>]</span>
                                    <span class="log-tag <?= $tagClass ?>"><?= $step ?></span>
                                    <span style="color: #da70d6; font-weight: bold;">[<?= $sku ?>]</span>
                                <?php endif; ?>
                                <span><?= htmlspecialchars($msgBody) ?></span>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    function runDiagnostic(action, loaderText) {
        const loader = document.getElementById('globalLoader');
        const text = document.getElementById('loaderText');
        
        text.innerText = loaderText;
        loader.classList.add('active');
        
        const urlParams = new URLSearchParams(window.location.search);
        const key = urlParams.get('key') || '';
        
        fetch(`?key=${key}&ajax_action=${action}`)
            .then(response => {
                if (!response.ok) {
                    throw new Error(`خطای HTTP با کد: ${response.status}`);
                }
                return response.json();
            })
            .then(data => {
                loader.classList.remove('active');
                
                let prettyData = JSON.stringify(data.data || data, null, 4);
                
                document.getElementById('modalTitle').innerText = 'عملیات با موفقیت انجام شد';
                document.getElementById('modalIcon').style.color = 'var(--success)';
                document.getElementById('modalIcon').className = 'fa-solid fa-circle-check';
                document.getElementById('modalBody').innerText = prettyData;
                
                document.getElementById('resultModal').classList.add('active');
            })
            .catch(error => {
                loader.classList.remove('active');
                
                document.getElementById('modalTitle').innerText = 'بروز خطا در عملیات';
                document.getElementById('modalIcon').style.color = 'var(--danger)';
                document.getElementById('modalIcon').className = 'fa-solid fa-circle-xmark';
                document.getElementById('modalBody').innerText = error.message;
                
                document.getElementById('resultModal').classList.add('active');
            });
    }

    function closeModal() {
        document.getElementById('resultModal').classList.remove('active');
        // Reload to update logs & stats
        location.reload();
    }
</script>
</body>
</html>
