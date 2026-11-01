<?php
// central_api/services/BalePaymentService.php
// Version 2.0 — Multi-Bot Rotation Architecture
//
// معماری: هر ربات بله کیف‌پول مستقل دارد.
// وقتی موجودی یک ربات به سقف رسید، سیستم به ربات بعدی با اولویت پایین‌تر سوئیچ می‌کند.
// استراتژی‌های انتخاب: priority (پیش‌فرض) | round_robin | lowest_balance

class BalePaymentService {

    private PDO   $db;
    private array $globalConfig;

    public function __construct(PDO $db) {
        $this->db           = $db;
        $this->globalConfig = $this->loadGlobalConfig();
    }

    // ══════════════════════════════════════════════════════════════════════
    //  GLOBAL CONFIG
    // ══════════════════════════════════════════════════════════════════════

    private function loadGlobalConfig(): array {
        try {
            $rows = $this->db->query(
                "SELECT config_key, config_value, config_type FROM bale_wallet_config"
            )->fetchAll(PDO::FETCH_ASSOC);
            $cfg = [];
            foreach ($rows as $r) {
                $v = $r['config_value'];
                if ($r['config_type'] === 'integer') $v = (int)$v;
                if ($r['config_type'] === 'boolean') $v = (bool)(int)$v;
                $cfg[$r['config_key']] = $v;
            }
            return $cfg;
        } catch (Throwable) { return []; }
    }

    public function getGlobalConfig(string $key, mixed $default = null): mixed {
        return $this->globalConfig[$key] ?? $default;
    }

    public function updateGlobalConfig(string $key, mixed $value): bool {
        if (is_bool($value)) $value = $value ? '1' : '0';
        $ok = $this->db->prepare("UPDATE bale_wallet_config SET config_value=:v WHERE config_key=:k")
                       ->execute(['v' => (string)$value, 'k' => $key]);
        if ($ok) $this->globalConfig[$key] = $value;
        return $ok;
    }

    // ══════════════════════════════════════════════════════════════════════
    //  BOT MANAGEMENT — قلب معماری چند-ربات
    // ══════════════════════════════════════════════════════════════════════

    /**
     * دریافت همه ربات‌ها (فعال و غیرفعال) — برای پنل مدیریت
     */
    public function getAllBots(): array {
        return $this->db->query("SELECT * FROM v_bale_bot_status")->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * دریافت یک ربات با ID
     */
    public function getBotById(int $botId): ?array {
        $stmt = $this->db->prepare("SELECT * FROM bale_bots WHERE id = :id");
        $stmt->execute(['id' => $botId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * ──────────────────────────────────────────────────────────────────────
     * انتخاب بهترین ربات برای پرداخت جدید
     * ──────────────────────────────────────────────────────────────────────
     * استراتژی‌ها:
     *   priority      → اولین ربات active با کمترین عدد priority
     *   round_robin   → چرخش بین ربات‌های active (آخرین payment_at قدیمی‌ترین)
     *   lowest_balance→ ربات با کمترین current_balance (پخش یکنواخت بار)
     *
     * @param int $amountToman مبلغ اولین قسط (باید capacity داشته باشد)
     * @return array|null ربات انتخاب‌شده یا null اگر همه پر باشند
     */
    public function selectBot(int $amountToman = 0): ?array {
        $strategy = $this->getGlobalConfig('bot_selection_strategy', 'priority');

        $orderBy = match($strategy) {
            'round_robin'   => "last_payment_at ASC, priority ASC",
            'lowest_balance'=> "current_balance_toman ASC, priority ASC",
            default         => "priority ASC",
        };

        $bots = $this->db->query(
            "SELECT * FROM bale_bots
             WHERE status = 'active'
               AND (max_wallet_balance_toman - current_balance_toman) > 0
             ORDER BY $orderBy"
        )->fetchAll(PDO::FETCH_ASSOC);

        // اگر مبلغ خاصی داریم، ربات‌هایی را که ظرفیت کافی ندارند رد کن
        foreach ($bots as $bot) {
            if ($amountToman <= 0) return $bot;
            // ظرفیت باقیمانده باید حداقل برابر حداقل قسط ممکن باشد
            $minInstallment = min($bot['max_single_tx_toman'], $amountToman);
            if (($bot['max_wallet_balance_toman'] - $bot['current_balance_toman']) >= $minInstallment) {
                return $bot;
            }
        }

        return null; // همه پر هستند
    }

    /**
     * ثبت ربات جدید یا به‌روزرسانی
     */
    public function saveBotConfig(array $data, ?int $botId = null): bool {
        $fields = [
            'alias', 'bot_username', 'bot_token', 'payment_token',
            'payment_token_test', 'use_test_mode',
            'max_single_tx_toman', 'max_wallet_balance_toman', 'auto_withdrawal_threshold',
            'priority', 'status',
            'withdrawal_shaba', 'withdrawal_account_name', 'admin_notify_chat_id'
        ];
        $filtered = array_intersect_key($data, array_flip($fields));

        if ($botId) {
            $sets = implode(', ', array_map(fn($k) => "`$k`=:$k", array_keys($filtered)));
            $filtered['id'] = $botId;
            return $this->db->prepare("UPDATE bale_bots SET $sets WHERE id=:id")->execute($filtered);
        } else {
            $cols = implode(',', array_map(fn($k) => "`$k`", array_keys($filtered)));
            $phs  = implode(',', array_map(fn($k) => ":$k", array_keys($filtered)));
            return $this->db->prepare("INSERT INTO bale_bots ($cols) VALUES ($phs)")->execute($filtered);
        }
    }

    /**
     * تغییر وضعیت یک ربات
     */
    public function setBotStatus(int $botId, string $status): bool {
        return $this->db->prepare("UPDATE bale_bots SET status=:s WHERE id=:id")
                        ->execute(['s' => $status, 'id' => $botId]);
    }

    /**
     * بروزرسانی موجودی ربات پس از پرداخت موفق
     */
    public function increaseBotBalance(int $botId, int $amountToman): void {
        $this->db->prepare(
            "UPDATE bale_bots
             SET current_balance_toman  = current_balance_toman + :amt,
                 total_received_toman   = total_received_toman + :amt2,
                 last_payment_at        = NOW()
             WHERE id = :id"
        )->execute(['amt' => $amountToman, 'amt2' => $amountToman, 'id' => $botId]);

        // بررسی رسیدن به سقف
        $bot = $this->getBotById($botId);
        if (!$bot) return;

        if ($bot['current_balance_toman'] >= $bot['max_wallet_balance_toman']) {
            // ربات پر شد
            $this->setBotStatus($botId, 'full');
            $this->notifyAdmin($bot,
                "⛔ *ربات «{$bot['alias']}» پر شد!*\n\n" .
                "💰 موجودی: " . number_format($bot['current_balance_toman']) . " تومان\n" .
                "🚫 سقف: " . number_format($bot['max_wallet_balance_toman']) . " تومان\n\n" .
                "🔄 سیستم به ربات بعدی سوئیچ کرده است."
            );
        } elseif ($bot['current_balance_toman'] >= $bot['auto_withdrawal_threshold']) {
            // به آستانه هشدار رسید
            $percent = round(($bot['current_balance_toman'] / $bot['max_wallet_balance_toman']) * 100, 1);
            $this->notifyAdmin($bot,
                "⚠️ *هشدار: ربات «{$bot['alias']}» به آستانه رسید!*\n\n" .
                "💰 موجودی: " . number_format($bot['current_balance_toman']) . " تومان ($percent%)\n" .
                "🔜 سقف: " . number_format($bot['max_wallet_balance_toman']) . " تومان\n\n" .
                "💡 درخواست انتقال وجه توصیه می‌شود."
            );
            if ($this->getGlobalConfig('auto_withdrawal_enabled', false)) {
                $this->submitWithdrawalRequest($botId, $bot['current_balance_toman'], null, 'auto_threshold');
            }
        }
    }

    /**
     * ریست موجودی ربات پس از تکمیل انتقال وجه
     */
    public function resetBotBalanceAfterWithdrawal(int $botId): void {
        $this->db->prepare(
            "UPDATE bale_bots
             SET current_balance_toman = 0,
                 last_withdrawal_at    = NOW(),
                 status                = 'active'
             WHERE id = :id"
        )->execute(['id' => $botId]);
    }

    // ══════════════════════════════════════════════════════════════════════
    //  INSTALLMENT CALCULATION
    // ══════════════════════════════════════════════════════════════════════

    /**
     * محاسبه اقساط بر اساس سقف ربات انتخاب‌شده
     */
    public function calculateInstallments(int $totalToman, array $bot): array {
        $maxPerTx = (int)($bot['max_single_tx_toman'] ?? 0);
        // اگر سقف تک‌تراکنش تعیین نشده بود (صفر بود)، سقف استاندارد کیف‌پول بله (۵ میلیون تومان) را اعمال کن
        if ($maxPerTx <= 0) {
            $maxPerTx = 5000000;
        }

        if ($totalToman <= $maxPerTx) return [$totalToman];

        $parts = [];
        $rem   = $totalToman;
        while ($rem > 0 && $maxPerTx > 0) {
            $part = min($rem, $maxPerTx);
            $parts[] = $part;
            $rem -= $part;
        }
        return $parts;
    }

    // ══════════════════════════════════════════════════════════════════════
    //  PAYMENT INITIATION — با انتخاب خودکار ربات
    // ══════════════════════════════════════════════════════════════════════

    /**
     * شروع فرآیند پرداخت
     * سیستم خودکار بهترین ربات را انتخاب و Invoice ارسال می‌کند
     *
     * @return array [
     *   'success'   => bool,
     *   'bot'       => array,   -- ربات انتخاب‌شده
     *   'session_id'=> string,
     *   'parts'     => int,
     *   'error'     => string|null
     * ]
     */
    public function initiatePayment(
        int    $chatId,
        int    $orderId,
        string $orderSource,
        int    $totalToman,
        array  $items    = [],
        string $title    = ''
    ): array {

        // انتخاب ربات
        $firstInstallment = min($totalToman, 99999999); // برآورد اولیه
        $bot = $this->selectBot($firstInstallment);

        if (!$bot) {
            // همه ربات‌ها پر هستند
            $msg = $this->getGlobalConfig('wallet_full_msg', '⚠️ ظرفیت پرداخت موقتاً پر است.');
            return [
                'success' => false,
                'error'   => 'all_bots_full',
                'message' => $msg,
                'bot'     => null,
            ];
        }

        // محاسبه اقساط
        $installments = $this->calculateInstallments($totalToman, $bot);
        $partsCount   = count($installments);

        // ایجاد session برای پرداخت قسطی
        $sessionId = $partsCount > 1 ? $this->createInstallmentSession($chatId, $orderId, $orderSource, $totalToman, $partsCount) : null;

        // ارسال اولین Invoice
        $invoiceTitle = $title ?: "پرداخت سفارش #{$orderId}";
        if ($partsCount > 1) {
            $introMsg = $this->getGlobalConfig('installment_intro_msg', '💳 پرداخت به {PARTS} قسط تقسیم شده:');
            $introMsg = str_replace(['{PARTS}','{AMOUNT}'], [$partsCount, number_format($installments[0])], $introMsg);
            // این پیام قبل از Invoice ارسال می‌شود (از بیرون sendMessage می‌شود)
        }

        $payload = $this->createPaymentRecord(
            $bot['id'], $chatId, $orderId, $orderSource,
            $sessionId, 1, $partsCount, $installments[0]
        );

        $sent = $this->sendInvoice($bot, $chatId, $invoiceTitle, $payload, $installments[0], $items, $partsCount, 1);

        return [
            'success'      => $sent,
            'bot'          => $bot,
            'session_id'   => $sessionId,
            'parts'        => $partsCount,
            'installments' => $installments,
            'payload'      => $payload,
            'intro_msg'    => $partsCount > 1 ? ($introMsg ?? '') : null,
            'error'        => $sent ? null : 'invoice_send_failed',
        ];
    }

    /**
     * ارسال Invoice از طریق Bot API بله
     */
    private function sendInvoice(array $bot, int $chatId, string $title, string $payload, int $amountToman, array $items, int $totalParts, int $currentPart): bool {
        $token   = $bot['use_test_mode'] ? $bot['payment_token_test'] : ($bot['payment_token'] ?? 'TEST');
        $baseUrl = "https://tapi.bale.ai/bot{$bot['bot_token']}";
        $desc    = $this->buildDescription($items, $totalParts, $currentPart);

        $body = [
            'chat_id'               => $chatId,
            'title'                 => $title,
            'description'           => $desc,
            'payload'               => $payload,
            'provider_token'        => $token,
            'currency'              => 'IRR',
            'prices'                => [['label' => 'مبلغ پرداختی', 'amount' => $amountToman * 10]],
            'need_name'             => false,
            'need_phone_number'     => false,
            'need_email'            => false,
            'need_shipping_address' => false,
            'is_flexible'           => false,
        ];

        $ch = curl_init("$baseUrl/sendInvoice");
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => json_encode($body),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
        ]);
        $res = json_decode(curl_exec($ch), true);
        curl_close($ch);

        if (!($res['ok'] ?? false)) {
            $this->log('sendInvoice_failed', ['bot_id' => $bot['id'], 'payload' => $payload, 'res' => $res]);
        }
        return (bool)($res['ok'] ?? false);
    }

    /**
     * ارسال مجدد یک فاکتور از قبل ایجادشده
     */
    public function reSendInvoiceRecord(array $payment): bool {
        $botId = (int)$payment['bot_id'];
        $bot   = $this->getBotById($botId);
        if (!$bot) return false;

        $chatId      = (int)$payment['chat_id'];
        $orderId     = (int)$payment['order_id'];
        $amountToman = (int)$payment['amount_toman'];
        $payload     = $payment['invoice_payload'];
        $partIndex   = (int)($payment['installment_index'] ?? 1);
        $totalParts  = (int)($payment['total_parts'] ?? 1);

        $partText = ($totalParts > 1) ? " (قسط {$partIndex} از {$totalParts})" : "";
        $title    = "پرداخت سفارش #{$orderId}" . $partText;

        return $this->sendInvoice($bot, $chatId, $title, $payload, $amountToman, [], $totalParts, $partIndex);
    }

    /**
     * دریافت لیست پرداخت‌های معلق برای یک کاربر
     */
    public function getPendingPaymentsForUser(int $chatId): array {
        $stmt = $this->db->prepare(
            "SELECT p.*, b.alias as bot_alias, b.bot_username, b.bot_token, b.payment_token, b.payment_token_test, b.use_test_mode
             FROM bale_payments p
             LEFT JOIN bale_bots b ON b.id = p.bot_id
             WHERE p.chat_id = :cid AND p.status = 'pending'
             ORDER BY p.created_at DESC LIMIT 10"
        );
        $stmt->execute(['cid' => $chatId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ══════════════════════════════════════════════════════════════════════
    //  PAYMENT CONFIRMATION
    // ══════════════════════════════════════════════════════════════════════

    /**
     * پاسخ به pre_checkout_query
     */
    public function answerPreCheckoutQuery(int $botId, string $queryId, bool $ok, string $errorMsg = ''): void {
        $bot  = $this->getBotById($botId);
        if (!$bot) return;

        $body = ['pre_checkout_query_id' => $queryId, 'ok' => $ok];
        if (!$ok && $errorMsg) $body['error_message'] = $errorMsg;

        $ch = curl_init("https://tapi.bale.ai/bot{$bot['bot_token']}/answerPreCheckoutQuery");
        curl_setopt_array($ch, [
            CURLOPT_POST=>true, CURLOPT_HTTPHEADER=>['Content-Type: application/json'],
            CURLOPT_POSTFIELDS=>json_encode($body), CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>10
        ]);
        curl_exec($ch);
        curl_close($ch);
    }

    /**
     * بررسی اعتبار pre_checkout
     */
    public function validatePreCheckout(string $payload): array {
        $stmt = $this->db->prepare("SELECT * FROM bale_payments WHERE invoice_payload=:p AND status='pending'");
        $stmt->execute(['p' => $payload]);
        $record = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$record) return ['valid' => false, 'error' => 'سفارش یافت نشد'];
        return ['valid' => true, 'payment_record' => $record, 'error' => ''];
    }

    /**
     * پردازش پرداخت موفق (successful_payment)
     *
     * @return array [order_id, session_complete, next_installment, bot_id]
     */
    public function handleSuccessfulPayment(string $payload, string $baleChargeId, string $providerChargeId, int $chatId): array {
        // ثبت پرداخت
        $this->db->prepare(
            "UPDATE bale_payments
             SET status='paid', bale_charge_id=:bc, provider_charge_id=:pc, paid_at=NOW()
             WHERE invoice_payload=:p AND status='pending'"
        )->execute(['bc'=>$baleChargeId,'pc'=>$providerChargeId,'p'=>$payload]);

        $payment = $this->db->query("SELECT * FROM bale_payments WHERE invoice_payload='$payload'")->fetch(PDO::FETCH_ASSOC);
        if (!$payment) return ['order_id'=>null,'session_complete'=>false,'error'=>'not_found'];

        $orderId = (int)$payment['order_id'];
        $botId   = (int)$payment['bot_id'];

        // بروزرسانی موجودی ربات
        $this->increaseBotBalance($botId, (int)$payment['amount_toman']);

        // بررسی نشست قسطی
        if ($payment['session_id']) {
            return $this->progressInstallmentSession($payment['session_id'], $payment, $chatId);
        }

        // پرداخت یکجا — تکمیل
        $this->onOrderFullyPaid($orderId, $payment['order_source'], $chatId, (int)$payment['amount_toman'], $botId);
        return ['order_id'=>$orderId,'session_complete'=>true,'next_installment'=>null,'bot_id'=>$botId];
    }

    /**
     * پیشرفت نشست قسطی و ارسال قسط بعدی
     * نکته: قسط بعدی ممکن است از ربات دیگری ارسال شود اگر این ربات پر شده باشد!
     */
    private function progressInstallmentSession(string $sessionId, array $payment, int $chatId): array {
        $this->db->prepare(
            "UPDATE bale_installment_sessions SET parts_paid=parts_paid+1 WHERE id=:sid"
        )->execute(['sid'=>$sessionId]);

        $session    = $this->db->query("SELECT * FROM bale_installment_sessions WHERE id='$sessionId'")->fetch(PDO::FETCH_ASSOC);
        $orderId    = (int)$session['order_id'];
        $totalParts = (int)$session['parts_count'];
        $paidParts  = (int)$session['parts_paid'];

        if ($paidParts >= $totalParts) {
            // همه اقساط تمام شد
            $this->db->prepare("UPDATE bale_installment_sessions SET status='completed',completed_at=NOW() WHERE id=:sid")->execute(['sid'=>$sessionId]);
            $this->onOrderFullyPaid($orderId, $session['order_source'], $chatId, (int)$session['total_amount_toman'], (int)$payment['bot_id']);
            return ['order_id'=>$orderId,'session_complete'=>true,'next_installment'=>null,'bot_id'=>$payment['bot_id']];
        }

        // انتخاب ربات برای قسط بعدی — ممکن است ربات متفاوتی باشد!
        $nextIndex  = $paidParts + 1;
        $totalToman = (int)$session['total_amount_toman'];

        // محاسبه مبلغ قسط بعدی (باقی‌مانده تقسیم‌بندی اولیه)
        $allInstallments   = $this->splitAmount($totalToman, (int)$session['parts_count']);
        $nextAmountToman   = $allInstallments[$paidParts]; // 0-indexed

        // انتخاب ربات برای قسط بعدی
        $nextBot = $this->selectBot($nextAmountToman);
        if (!$nextBot) {
            return [
                'order_id'         => $orderId,
                'session_complete' => false,
                'next_installment' => null,
                'error'            => 'all_bots_full',
            ];
        }

        $nextPayload = $this->createPaymentRecord(
            $nextBot['id'], $chatId, $orderId, $session['order_source'],
            $sessionId, $nextIndex, $totalParts, $nextAmountToman
        );

        $progressMsg = $this->getGlobalConfig('installment_progress_msg', '✅ قسط {CURRENT} از {TOTAL} پرداخت شد!');
        $progressMsg = str_replace(['{CURRENT}','{TOTAL}'], [$paidParts, $totalParts], $progressMsg);

        $title = "پرداخت سفارش #{$orderId} — قسط {$nextIndex} از {$totalParts}";
        $sent  = $this->sendInvoice($nextBot, $chatId, $title, $nextPayload, $nextAmountToman, [], $totalParts, $nextIndex);

        return [
            'order_id'         => $orderId,
            'session_complete' => false,
            'next_installment' => [
                'index'       => $nextIndex,
                'total'       => $totalParts,
                'amount'      => $nextAmountToman,
                'payload'     => $nextPayload,
                'bot_id'      => $nextBot['id'],
                'bot_alias'   => $nextBot['alias'],
                'sent'        => $sent,
                'progress_msg'=> $progressMsg,
            ],
        ];
    }

    /**
     * تقسیم مبلغ به اقساط مساوی (تعداد از پیش مشخص)
     */
    private function splitAmount(int $totalToman, int $partsCount): array {
        $base      = (int)floor($totalToman / $partsCount);
        $remainder = $totalToman - ($base * $partsCount);
        $parts     = array_fill(0, $partsCount, $base);
        $parts[$partsCount - 1] += $remainder; // باقی‌مانده به آخرین قسط اضافه می‌شود
        return $parts;
    }

    private function onOrderFullyPaid(int $orderId, string $source, int $chatId, int $totalToman, int $botId): void {
        $bot = $this->getBotById($botId);
        if ($bot && $this->getGlobalConfig('notify_on_payment', true) !== false) {
            $this->notifyAdmin($bot,
                "💰 *پرداخت کامل شد!*\n\n" .
                "📦 سفارش: #{$orderId} ({$source})\n" .
                "👤 چت: {$chatId}\n" .
                "💵 مبلغ: " . number_format($totalToman) . " تومان\n" .
                "🤖 ربات: {$bot['alias']}\n" .
                "📊 موجودی ربات: " . number_format($bot['current_balance_toman'] + $totalToman) . " تومان"
            );
        }
    }

    // ══════════════════════════════════════════════════════════════════════
    //  WITHDRAWAL MANAGEMENT
    // ══════════════════════════════════════════════════════════════════════

    /**
     * ثبت درخواست انتقال وجه برای یک ربات خاص
     */
    public function submitWithdrawalRequest(int $botId, int $balanceToman, ?int $adminChatId = null, string $triggerType = 'manual'): ?int {
        $bot = $this->getBotById($botId);
        if (!$bot) return null;

        $stmt = $this->db->prepare(
            "INSERT INTO bale_withdrawal_requests
             (bot_id,trigger_type,wallet_balance_toman,requested_amount_toman,destination_shaba,destination_name,requested_by_chat_id)
             VALUES (:bid,:type,:balance,:amount,:shaba,:name,:admin)"
        );
        $stmt->execute([
            'bid'    => $botId,
            'type'   => $triggerType,
            'balance'=> $balanceToman,
            'amount' => $balanceToman,
            'shaba'  => $bot['withdrawal_shaba'] ?? '',
            'name'   => $bot['withdrawal_account_name'] ?? '',
            'admin'  => $adminChatId,
        ]);
        $reqId = (int)$this->db->lastInsertId();

        $this->notifyAdmin($bot,
            "🏦 *درخواست انتقال وجه ثبت شد*\n\n" .
            "🆔 شناسه: #{$reqId}\n" .
            "🤖 ربات: {$bot['alias']}\n" .
            "💰 مبلغ: " . number_format($balanceToman) . " تومان\n" .
            "🏛 شبا: " . ($bot['withdrawal_shaba'] ?: '⚠️ تعریف نشده') . "\n" .
            "🔧 نوع: {$triggerType}\n\n" .
            "⏳ منتظر اقدام هستید."
        );
        return $reqId;
    }

    /**
     * تکمیل انتقال وجه — موجودی ربات ریست می‌شود
     */
    public function completeWithdrawal(int $requestId, ?string $baleRef = null, ?string $note = null): bool {
        $req = $this->db->query("SELECT * FROM bale_withdrawal_requests WHERE id=$requestId")->fetch(PDO::FETCH_ASSOC);
        if (!$req) return false;

        $ok = $this->db->prepare(
            "UPDATE bale_withdrawal_requests
             SET status='completed',bale_reference_id=:ref,admin_note=:note,completed_at=NOW()
             WHERE id=:id"
        )->execute(['ref'=>$baleRef,'note'=>$note,'id'=>$requestId]);

        if ($ok) {
            $this->resetBotBalanceAfterWithdrawal((int)$req['bot_id']);
        }
        return $ok;
    }

    public function updateWithdrawalStatus(int $requestId, string $status, ?string $baleRef = null, ?string $note = null): bool {
        if ($status === 'completed') return $this->completeWithdrawal($requestId, $baleRef, $note);

        return $this->db->prepare(
            "UPDATE bale_withdrawal_requests SET status=:s,bale_reference_id=:ref,admin_note=:note WHERE id=:id"
        )->execute(['s'=>$status,'ref'=>$baleRef,'note'=>$note,'id'=>$requestId]);
    }

    public function getWithdrawalRequests(?string $status = null, ?int $botId = null, int $limit = 20): array {
        $where = [];
        if ($status) $where[] = "status=" . $this->db->quote($status);
        if ($botId)  $where[] = "bot_id=$botId";
        $whereClause = $where ? "WHERE " . implode(' AND ', $where) : '';

        return $this->db->query(
            "SELECT w.*, b.alias as bot_alias
             FROM bale_withdrawal_requests w
             LEFT JOIN bale_bots b ON b.id=w.bot_id
             $whereClause ORDER BY w.created_at DESC LIMIT $limit"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    // ══════════════════════════════════════════════════════════════════════
    //  DASHBOARD DATA
    // ══════════════════════════════════════════════════════════════════════

    public function getDashboard(): array {
        $bots           = $this->getAllBots();
        $withdrawals    = $this->getWithdrawalRequests(null, null, 10);
        $recentPayments = $this->db->query(
            "SELECT p.*, b.alias as bot_alias FROM bale_payments p
             LEFT JOIN bale_bots b ON b.id=p.bot_id
             ORDER BY p.created_at DESC LIMIT 15"
        )->fetchAll(PDO::FETCH_ASSOC);

        $totalStats = $this->db->query(
            "SELECT
                SUM(current_balance_toman)           AS total_current_balance,
                SUM(max_wallet_balance_toman)        AS total_max_capacity,
                COUNT(*)                             AS total_bots,
                SUM(status='active')                 AS active_bots,
                SUM(status='full')                   AS full_bots,
                SUM(total_received_toman)            AS total_received_ever
             FROM bale_bots"
        )->fetch(PDO::FETCH_ASSOC);

        $globalConfigs = $this->db->query(
            "SELECT config_key,config_value,config_type,label,description,is_sensitive FROM bale_wallet_config"
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'bots'           => $bots,
            'total_stats'    => $totalStats,
            'withdrawals'    => $withdrawals,
            'recent_payments'=> $recentPayments,
            'global_configs' => $globalConfigs,
        ];
    }

    // ══════════════════════════════════════════════════════════════════════
    //  HELPERS
    // ══════════════════════════════════════════════════════════════════════

    private function createInstallmentSession(int $chatId, int $orderId, string $source, int $totalToman, int $partsCount): string {
        $sessionId = 'sess_' . $chatId . '_' . $orderId . '_' . time();
        $this->db->prepare(
            "INSERT INTO bale_installment_sessions (id,chat_id,order_id,order_source,total_amount_toman,parts_count)
             VALUES (:sid,:cid,:oid,:src,:total,:parts)"
        )->execute(['sid'=>$sessionId,'cid'=>$chatId,'oid'=>$orderId,'src'=>$source,'total'=>$totalToman,'parts'=>$partsCount]);
        return $sessionId;
    }

    private function createPaymentRecord(int $botId, int $chatId, int $orderId, string $source, ?string $sessionId, int $idx, int $total, int $amountToman): string {
        $payload = 'bp_' . $orderId . '_' . $idx . '_' . substr(md5(uniqid()), 0, 8);
        $this->db->prepare(
            "INSERT INTO bale_payments
             (bot_id,session_id,chat_id,order_id,order_source,installment_index,installment_total,invoice_payload,amount_toman,amount_rial)
             VALUES (:bid,:sid,:cid,:oid,:src,:idx,:total,:pl,:amt,:amtr)"
        )->execute([
            'bid'=>$botId,'sid'=>$sessionId,'cid'=>$chatId,'oid'=>$orderId,'src'=>$source,
            'idx'=>$idx,'total'=>$total,'pl'=>$payload,'amt'=>$amountToman,'amtr'=>$amountToman*10
        ]);
        return $payload;
    }

    private function buildDescription(array $items, int $totalParts, int $currentPart): string {
        $lines = [];
        foreach (array_slice($items, 0, 5) as $item) {
            $lines[] = "• " . ($item['product_name'] ?? $item['name'] ?? 'کالا') . " × " . ($item['qty'] ?? 1);
        }
        $desc = implode("\n", $lines) ?: 'خرید از فروشگاه ویانزا';
        if ($totalParts > 1) $desc .= "\n\n[ قسط {$currentPart} از {$totalParts} ]";
        return $desc;
    }

    public function notifyAdmin(array $bot, string $message): void {
        $adminId = $bot['admin_notify_chat_id'] ?? null;
        if (!$adminId) $adminId = defined('BALE_NOTIFICATION_CHAT_ID') ? BALE_NOTIFICATION_CHAT_ID : null;
        if (!$adminId) return;

        $ch = curl_init("https://tapi.bale.ai/bot{$bot['bot_token']}/sendMessage");
        curl_setopt_array($ch, [
            CURLOPT_POST=>true,CURLOPT_HTTPHEADER=>['Content-Type: application/json'],
            CURLOPT_POSTFIELDS=>json_encode(['chat_id'=>$adminId,'text'=>$message,'parse_mode'=>'Markdown']),
            CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,
        ]);
        curl_exec($ch);
        curl_close($ch);
    }

    private function log(string $context, array $data = []): void {
        $logDir = __DIR__ . '/../logs';
        if (!is_dir($logDir)) @mkdir($logDir, 0755, true);
        @file_put_contents(
            "$logDir/bale_payment.log",
            '[' . date('Y-m-d H:i:s') . '] [' . $context . '] ' . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n",
            FILE_APPEND
        );
    }
}
