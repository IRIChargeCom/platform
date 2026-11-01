<?php
// central_api/api/bale_payment_api.php
// REST API یکپارچه برای درگاه کیف‌پول بله
// قابل استفاده از: پنل مدیریت | ووکامرس | MCP | هر کلاینت خارجی
//
// احراز هویت: Header  X-API-KEY  یا GET param  key
// Content-Type: application/json

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/BalePaymentService.php';

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, X-API-KEY');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// ── احراز هویت ───────────────────────────────────────────────────────────────
$apiKey = $_SERVER['HTTP_X_API_KEY'] ?? ($_GET['key'] ?? '');
if ($apiKey !== UI_API_KEY) {
    http_response_code(403);
    exit(json_encode(['success' => false, 'error' => 'Unauthorized'], JSON_UNESCAPED_UNICODE));
}

// ── مسیریابی ─────────────────────────────────────────────────────────────────
$db      = (new Database())->getConnection();
$service = new BalePaymentService($db);

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$body   = json_decode(file_get_contents('php://input'), true) ?? [];
// پارامترها از body یا GET/POST
$p = array_merge($_GET, $_POST, $body);

function ok(mixed $data = null, string $message = 'OK'): never {
    echo json_encode(['success' => true, 'message' => $message, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}
function err(string $error, int $code = 400, mixed $data = null): never {
    http_response_code($code);
    echo json_encode(['success' => false, 'error' => $error, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

try {
    switch ($action) {

        // ══════════════════════════════════════════════════════════════════
        //  1. صدور فاکتور با مبلغ دلخواه (Manual Invoice)
        //     POST action=send_manual_invoice
        //     body: { chat_id, amount_toman, title, description, bot_id? }
        // ══════════════════════════════════════════════════════════════════
        case 'send_manual_invoice': {
            $chatId      = (int)($p['chat_id'] ?? 0);
            $amountToman = (int)($p['amount_toman'] ?? 0);
            $title       = trim($p['title'] ?? 'فاکتور دستی');
            $description = trim($p['description'] ?? '');
            $botId       = isset($p['bot_id']) ? (int)$p['bot_id'] : null;

            if (!$chatId)      err('chat_id الزامی است');
            if (!$amountToman) err('amount_toman الزامی است (تومان)');
            if ($amountToman < 1000) err('حداقل مبلغ ۱۰۰۰ تومان است');

            // ایجاد یک "سفارش دستی" در bot_orders
            $stmt = $db->prepare(
                "INSERT INTO bot_orders
                 (chat_id, messenger_type, items, total_toman, final_total_toman, note, order_status)
                 VALUES (:cid, 'bale', :items, :total, :total2, :note, 'pending')"
            );
            $stmt->execute([
                'cid'   => $chatId,
                'items' => json_encode([['product_name' => $title, 'qty' => 1, 'price' => $amountToman]]),
                'total' => $amountToman,
                'total2'=> $amountToman,
                'note'  => $description,
            ]);
            $orderId = (int)$db->lastInsertId();

            // اگر bot_id مشخص شده، مستقیم از آن استفاده کن وگرنه selectBot
            if ($botId) {
                $bot = $service->getBotById($botId);
                if (!$bot || $bot['status'] !== 'active') {
                    err("ربات با ID {$botId} فعال نیست");
                }
            } else {
                $bot = $service->selectBot($amountToman);
                if (!$bot) err('همه ربات‌ها پر هستند — لطفاً درخواست انتقال وجه دهید', 503);
            }

            // محاسبه اقساط
            $installments = $service->calculateInstallments($amountToman, $bot);
            $partsCount   = count($installments);

            // استفاده از initiatePayment
            $result = $service->initiatePayment(
                $chatId, $orderId, 'manual', $amountToman,
                [['product_name' => $title, 'qty' => 1]],
                $title
            );

            if (!$result['success']) {
                err($result['error'] ?? 'خطا در ارسال فاکتور', 500, $result);
            }

            ok([
                'order_id'     => $orderId,
                'bot_id'       => $result['bot']['id'],
                'bot_alias'    => $result['bot']['alias'],
                'parts'        => $result['parts'],
                'installments' => $result['installments'],
                'payload'      => $result['payload'],
                'session_id'   => $result['session_id'],
            ], "فاکتور با موفقیت برای {$chatId} ارسال شد");
        }

        // ══════════════════════════════════════════════════════════════════
        //  2. صدور فاکتور سفارش (از ووکامرس یا bot_orders)
        //     POST action=send_order_invoice
        //     body: { chat_id, order_id, order_source, bot_id? }
        // ══════════════════════════════════════════════════════════════════
        case 'send_order_invoice': {
            $chatId      = (int)($p['chat_id'] ?? 0);
            $orderId     = (int)($p['order_id'] ?? 0);
            $orderSource = $p['order_source'] ?? 'bot';
            $botId       = isset($p['bot_id']) ? (int)$p['bot_id'] : null;

            if (!$chatId || !$orderId) err('chat_id و order_id الزامی هستند');

            // دریافت مبلغ سفارش
            $totalToman = 0;
            $items      = [];
            if ($orderSource === 'bot') {
                $order = $db->query("SELECT * FROM bot_orders WHERE id=$orderId")->fetch(PDO::FETCH_ASSOC);
                if (!$order) err("سفارش ربات #{$orderId} یافت نشد", 404);
                $totalToman = (int)$order['final_total_toman'];
                $items      = json_decode($order['items'] ?? '[]', true);
            } elseif ($orderSource === 'woocommerce') {
                // خواندن از WooCommerce
                require_once __DIR__ . '/../services/WooCommerceService.php';
                $woo   = new WooCommerceService(WOOCOMMERCE_API_URL, WOOCOMMERCE_CONSUMER_KEY, WOOCOMMERCE_CONSUMER_SECRET);
                $order = $woo->getOrder($orderId);
                if (!$order) err("سفارش ووکامرس #{$orderId} یافت نشد", 404);
                $totalToman = (int)round((float)($order['total'] ?? 0));
                foreach ($order['line_items'] ?? [] as $li) {
                    $items[] = ['product_name' => $li['name'], 'qty' => $li['quantity']];
                }
            } else {
                err('order_source نامعتبر — باید bot یا woocommerce باشد');
            }

            $result = $service->initiatePayment($chatId, $orderId, $orderSource, $totalToman, $items);

            if (!$result['success']) err($result['error'] ?? 'خطا در ارسال فاکتور', 500, $result);
            ok(['order_id'=>$orderId,'parts'=>$result['parts'],'bot'=>$result['bot']['alias'],'payload'=>$result['payload']]);
        }

        // ══════════════════════════════════════════════════════════════════
        //  3. وضعیت کیف‌پول — همه ربات‌ها
        //     GET action=get_wallet_status
        // ══════════════════════════════════════════════════════════════════
        case 'get_wallet_status': {
            $bots    = $service->getAllBots();
            $total   = $db->query("SELECT SUM(current_balance_toman) AS t, SUM(max_wallet_balance_toman) AS m FROM bale_bots WHERE status != 'inactive'")->fetch(PDO::FETCH_ASSOC);
            $activeBots = array_filter($bots, fn($b) => $b['status'] === 'active');

            ok([
                'bots'               => $bots,
                'total_balance_toman'=> (int)($total['t'] ?? 0),
                'total_capacity_toman'=> (int)($total['m'] ?? 0),
                'active_bot_count'   => count($activeBots),
                'selected_bot'       => $service->selectBot(),
            ]);
        }

        // ══════════════════════════════════════════════════════════════════
        //  4. وضعیت یک ربات خاص
        //     GET action=get_bot_status&bot_id=1
        // ══════════════════════════════════════════════════════════════════
        case 'get_bot_status': {
            $botId = (int)($p['bot_id'] ?? 0);
            $bot   = $service->getBotById($botId);
            if (!$bot) err("ربات با ID {$botId} یافت نشد", 404);

            $remaining = $bot['max_wallet_balance_toman'] - $bot['current_balance_toman'];
            $percent   = $bot['max_wallet_balance_toman'] > 0
                ? round(($bot['current_balance_toman'] / $bot['max_wallet_balance_toman']) * 100, 1) : 0;

            ok(array_merge($bot, [
                'remaining_toman' => $remaining,
                'capacity_percent'=> $percent,
                'can_accept_payment' => $bot['status'] === 'active' && $remaining > 0,
            ]));
        }

        // ══════════════════════════════════════════════════════════════════
        //  5. لیست ربات‌ها
        //     GET action=list_bots
        // ══════════════════════════════════════════════════════════════════
        case 'list_bots': {
            ok($service->getAllBots());
        }

        // ══════════════════════════════════════════════════════════════════
        //  5.5 جستجوی Chat ID بر اساس شماره تلفن
        //      GET/POST action=find_chat_id_by_phone&phone=09121234567
        // ══════════════════════════════════════════════════════════════════
        case 'find_chat_id_by_phone': {
            $phone = preg_replace('/[^\d]/', '', $p['phone'] ?? '');
            if (empty($phone)) err('شماره تلفن الزامی است');

            $last10 = substr($phone, -10);

            $stmt = $db->prepare(
                "SELECT chat_id, first_name, last_name, phone_number 
                 FROM telegram_users 
                 WHERE (phone_number LIKE :p1 OR phone_number LIKE :p2) 
                   AND messenger_type = 'bale' 
                 LIMIT 1"
            );
            $stmt->execute([
                'p1' => '%' . $last10,
                'p2' => '%' . $phone,
            ]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($user && !empty($user['chat_id'])) {
                ok([
                    'chat_id'      => (int)$user['chat_id'],
                    'phone_number' => $user['phone_number'],
                    'name'         => trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')),
                ], 'کاربر بله پیدا شد');
            }

            err('کاربر با این شماره تلفن ربات بله را استارت نزده است', 404);
        }

        // ══════════════════════════════════════════════════════════════════
        //  6. افزودن / ویرایش ربات
        //     POST action=save_bot
        //     body: { id?, alias, bot_token, payment_token, ... }
        // ══════════════════════════════════════════════════════════════════
        case 'save_bot': {
            $botId = isset($p['id']) ? (int)$p['id'] : null;
            if (empty($p['alias']))     err('alias (نام ربات) الزامی است');
            if (empty($p['bot_token'])) err('bot_token الزامی است');

            $ok = $service->saveBotConfig($p, $botId);
            if (!$ok) err('خطا در ذخیره‌سازی ربات', 500);
            ok(null, $botId ? "ربات #{$botId} بروزرسانی شد" : "ربات جدید اضافه شد");
        }

        // ══════════════════════════════════════════════════════════════════
        //  7. تغییر وضعیت ربات
        //     POST action=set_bot_status
        //     body: { bot_id, status }
        // ══════════════════════════════════════════════════════════════════
        case 'set_bot_status': {
            $botId  = (int)($p['bot_id'] ?? 0);
            $status = $p['status'] ?? '';
            $allowed = ['active','paused','inactive'];
            if (!$botId)                  err('bot_id الزامی است');
            if (!in_array($status,$allowed)) err('وضعیت باید یکی از: ' . implode(', ',$allowed) . ' باشد');

            $service->setBotStatus($botId, $status);
            ok(null, "وضعیت ربات #{$botId} به «{$status}» تغییر یافت");
        }

        // ══════════════════════════════════════════════════════════════════
        //  8. درخواست انتقال وجه
        //     POST action=request_withdrawal
        //     body: { bot_id, trigger_type? }
        // ══════════════════════════════════════════════════════════════════
        case 'request_withdrawal': {
            $botId = (int)($p['bot_id'] ?? 0);
            if (!$botId) err('bot_id الزامی است');

            $bot = $service->getBotById($botId);
            if (!$bot) err("ربات #{$botId} یافت نشد", 404);

            $balance = (int)$bot['current_balance_toman'];
            if ($balance <= 0) err('موجودی ربات صفر است');

            $reqId = $service->submitWithdrawalRequest($botId, $balance, null, $p['trigger_type'] ?? 'manual');
            ok(['request_id' => $reqId, 'amount_toman' => $balance], "درخواست انتقال وجه #{$reqId} ثبت شد");
        }

        // ══════════════════════════════════════════════════════════════════
        //  9. تکمیل انتقال وجه
        //     POST action=complete_withdrawal
        //     body: { request_id, bale_ref?, note? }
        // ══════════════════════════════════════════════════════════════════
        case 'complete_withdrawal': {
            $reqId   = (int)($p['request_id'] ?? 0);
            $baleRef = $p['bale_ref'] ?? null;
            $note    = $p['note'] ?? null;
            if (!$reqId) err('request_id الزامی است');

            $ok = $service->completeWithdrawal($reqId, $baleRef, $note);
            if (!$ok) err("خطا در تکمیل انتقال #{$reqId}", 500);
            ok(null, "انتقال وجه #{$reqId} تکمیل شد — موجودی ربات ریست شد");
        }

        // ══════════════════════════════════════════════════════════════════
        //  10. بروزرسانی وضعیت درخواست انتقال
        //      POST action=update_withdrawal
        //      body: { request_id, status, bale_ref?, note? }
        // ══════════════════════════════════════════════════════════════════
        case 'update_withdrawal': {
            $reqId  = (int)($p['request_id'] ?? 0);
            $status = $p['status'] ?? '';
            if (!$reqId || !$status) err('request_id و status الزامی هستند');
            $service->updateWithdrawalStatus($reqId, $status, $p['bale_ref'] ?? null, $p['note'] ?? null);
            ok(null, "وضعیت درخواست #{$reqId} به «{$status}» تغییر یافت");
        }

        // ══════════════════════════════════════════════════════════════════
        //  11. لیست درخواست‌های انتقال
        //      GET action=list_withdrawals&bot_id=1&status=pending
        // ══════════════════════════════════════════════════════════════════
        case 'list_withdrawals': {
            $botId  = isset($p['bot_id']) ? (int)$p['bot_id'] : null;
            $status = $p['status'] ?? null;
            $limit  = min((int)($p['limit'] ?? 20), 100);
            ok($service->getWithdrawalRequests($status, $botId, $limit));
        }

        // ══════════════════════════════════════════════════════════════════
        //  12. تاریخچه تراکنش‌ها
        //      GET action=list_payments&bot_id=1&status=paid&limit=20
        // ══════════════════════════════════════════════════════════════════
        case 'list_payments': {
            $botId  = isset($p['bot_id']) ? "AND p.bot_id=" . (int)$p['bot_id'] : '';
            $status = isset($p['status'])  ? "AND p.status=" . $db->quote($p['status']) : '';
            $limit  = min((int)($p['limit'] ?? 20), 100);
            $pays   = $db->query(
                "SELECT p.*, b.alias as bot_alias
                 FROM bale_payments p
                 LEFT JOIN bale_bots b ON b.id=p.bot_id
                 WHERE 1=1 $botId $status
                 ORDER BY p.created_at DESC LIMIT $limit"
            )->fetchAll(PDO::FETCH_ASSOC);
            ok($pays);
        }

        // ══════════════════════════════════════════════════════════════════
        //  13. تنظیمات عمومی
        //      GET  action=get_config
        //      POST action=set_config body: { key, value }
        // ══════════════════════════════════════════════════════════════════
        case 'get_config': {
            $rows = $db->query(
                "SELECT config_key,config_type,label,description,is_sensitive,
                        CASE WHEN is_sensitive=1 AND config_value!='' THEN '••••••••' ELSE config_value END AS config_value
                 FROM bale_wallet_config ORDER BY id"
            )->fetchAll(PDO::FETCH_ASSOC);
            ok($rows);
        }
        case 'set_config': {
            $key = $p['key'] ?? '';
            $val = $p['value'] ?? '';
            if (!$key) err('key الزامی است');
            $service->updateGlobalConfig($key, $val);
            ok(null, "تنظیم «{$key}» ذخیره شد");
        }

        // ══════════════════════════════════════════════════════════════════
        //  14. داشبورد کامل
        //      GET action=dashboard
        // ══════════════════════════════════════════════════════════════════
        case 'dashboard': {
            ok($service->getDashboard());
        }

        // ── نقطه پیش‌فرض: لیست endpointها ────────────────────────────────
        default: {
            ok([
                'endpoints' => [
                    'send_manual_invoice'  => 'POST — ارسال فاکتور با مبلغ دلخواه به چت‌آیدی بله',
                    'send_order_invoice'   => 'POST — ارسال فاکتور سفارش (bot/woocommerce)',
                    'get_wallet_status'    => 'GET  — وضعیت کلی همه کیف‌پول‌ها',
                    'get_bot_status'       => 'GET  — وضعیت ربات خاص (bot_id)',
                    'list_bots'            => 'GET  — لیست همه ربات‌ها',
                    'save_bot'             => 'POST — افزودن یا ویرایش ربات',
                    'set_bot_status'       => 'POST — تغییر وضعیت ربات',
                    'request_withdrawal'   => 'POST — درخواست انتقال وجه',
                    'complete_withdrawal'  => 'POST — تکمیل انتقال وجه',
                    'update_withdrawal'    => 'POST — بروزرسانی وضعیت انتقال',
                    'list_withdrawals'     => 'GET  — لیست درخواست‌های انتقال',
                    'list_payments'        => 'GET  — تاریخچه تراکنش‌ها',
                    'get_config'           => 'GET  — تنظیمات عمومی',
                    'set_config'           => 'POST — ذخیره تنظیم',
                    'dashboard'            => 'GET  — داشبورد کامل',
                ],
            ], 'Bale Payment Gateway API v1.0');
        }
    }

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
