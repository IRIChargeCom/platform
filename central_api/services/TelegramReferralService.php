<?php
// central_api/services/TelegramReferralService.php
// Version: 1.0 - Dedicated Telegram Referral and WooCommerce Reward Integration Service

/**
 * Class TelegramReferralService
 * 
 * سیستم ارجاع و کسب جایزه (دعوت از دوستان) برای ربات تلگرام.
 * این کلاس وظیفه مدیریت دعوت‌نامه‌ها، تایید ثبت‌نام‌های موفق، صدور خودکار کدهای تخفیف در ووکامرس
 * و نمایش آمار دعوت‌ها به کاربران را بر عهده دارد.
 * 
 * راهنمای توسعه در آینده (MCP Schema Info):
 * - این سرویس می‌تواند به عنوان یک ابزار MCP جهت خواندن گزارش ارجاع‌ها،
 *   بررسی کوپن‌های صادر شده و یا ثبت دستی معرف برای کاربران استفاده شود.
 */
class TelegramReferralService {
    private PDO $db;
    private WooCommerceService $wooService;
    private MessengerService $messenger;

    // پاداش‌ها و سطوح مورد نظر کاربر
    // 5 معرفی: 50 هزار تومان تخفیف
    // 10 معرفی: 100 درصد تخفیف ارسال تا سقف 100 هزار تومان
    // 20 معرفی: 300 هزار تومان تخفیف در ارسال
    // 40 معرفی: 50 درصد تخفیف تا سقف 400 هزار تومان
    private array $rewardMilestones = [
        5 => [
            'amount' => 50000,
            'type' => 'fixed_cart',
            'free_shipping' => false,
            'title' => '۵۰ هزار تومان تخفیف خرید',
            'desc' => 'کد تخفیف ۵۰ هزار تومانی بابت معرفی ۵ کاربر در تلگرام'
        ],
        10 => [
            'amount' => 100000,
            'type' => 'fixed_cart',
            'free_shipping' => true,
            'title' => 'تخفیف ارسال رایگان (تا سقف ۱۰۰ هزار تومان)',
            'desc' => 'تخفیف ۱۰۰ درصد ارسال تا سقف ۱۰۰ هزار تومان بابت معرفی ۱۰ کاربر در تلگرام'
        ],
        20 => [
            'amount' => 300000,
            'type' => 'fixed_cart',
            'free_shipping' => true,
            'title' => 'تخفیف ارسال (تا سقف ۳۰۰ هزار تومان)',
            'desc' => 'تخفیف ۳۰۰ هزار تومانی در ارسال بابت معرفی ۲۰ کاربر در تلگرام'
        ],
        40 => [
            'amount' => 50,
            'type' => 'percent',
            'free_shipping' => false,
            'title' => '۵۰ درصد تخفیف خرید (تا سقف ۴۰۰ هزار تومان)',
            'desc' => 'تخفیف ۵۰ درصد تا سقف ۴۰۰ هزار تومان بابت معرفی ۴۰ کاربر در تلگرام'
        ]
    ];

    public function __construct(PDO $db, WooCommerceService $wooService, MessengerService $messenger) {
        $this->db = $db;
        $this->wooService = $wooService;
        $this->messenger = $messenger;
    }

    /**
     * بررسی و پردازش پارامتر شروع (/start ref_XXXX)
     * در صورتی که کاربر جدید باشد، شناسه معرف او در فیلد state_data ذخیره می‌شود
     * تا بعد از تکمیل ثبت‌نام اولیه (ارسال شماره تلفن) پاداش ثبت شود.
     * 
     * @param int|string $refereeChatId شناسه تلگرام کاربر جدید
     * @param string $startParam پارامتر ارسال شده به استارت
     * @return bool آیا ارجاع معتبری شناسایی شد یا خیر
     */
    public function handleStartReferral($refereeChatId, string $startParam): bool {
        if (!str_starts_with($startParam, 'ref_')) {
            return false;
        }

        // استخراج شناسه معرف و محصول ارجاع شده (در صورت وجود)
        // فرمت: ref_{referrer_chat_id} یا ref_{referrer_chat_id}_{product_id}
        $parts = explode('_', $startParam);
        $referrerChatId = isset($parts[1]) ? trim($parts[1]) : '';
        $productId = isset($parts[2]) ? (int)$parts[2] : null;

        // کاربر نمی‌تواند خودش را دعوت کند
        if (empty($referrerChatId) || $refereeChatId === $referrerChatId) {
            return false;
        }

        // بررسی اینکه آیا معرف در سیستم وجود دارد یا خیر
        $stmt = $this->db->prepare("SELECT id FROM telegram_users WHERE chat_id = :id");
        $stmt->execute(['id' => $referrerChatId]);
        if (!$stmt->fetch()) {
            // معرف معتبر نیست
            return false;
        }

        // بررسی اینکه آیا کاربر قبلاً در سیستم ثبت‌نام قطعی کرده است؟
        // (اگر قبلاً ثبت نام کرده باشد، شامل سیستم ارجاع جدید نمی‌شود)
        $stmt = $this->db->prepare("SELECT phone_number FROM telegram_users WHERE chat_id = :id");
        $stmt->execute(['id' => $refereeChatId]);
        $referee = $stmt->fetch();
        if ($referee && !empty($referee['phone_number'])) {
            return false;
        }

        // بررسی اینکه آیا از قبل معرف دیگری برای این کاربر ثبت شده است؟
        $stmt = $this->db->prepare("SELECT id FROM telegram_referrals WHERE referred_chat_id = :id");
        $stmt->execute(['id' => $refereeChatId]);
        if ($stmt->fetch()) {
            return false;
        }

        // ذخیره موقت شناسه معرف در اطلاعات موقت کاربر (state_data)
        // تا زمان تکمیل فرآیند Onboarding و ثبت شماره همراه
        $stmt = $this->db->prepare("SELECT state_data FROM telegram_users WHERE chat_id = :id");
        $stmt->execute(['id' => $refereeChatId]);
        $userRow = $stmt->fetch();
        
        $stateData = [];
        if ($userRow && !empty($userRow['state_data'])) {
            $stateData = json_decode($userRow['state_data'], true) ?: [];
        }

        $stateData['referred_by'] = $referrerChatId;
        if ($productId) {
            $stateData['referred_product_id'] = $productId;
            // همچنین به صورت اتوماتیک به عنوان بررسی محصول در نظر می‌گیریم تا کاربر بعد از ثبت نام محصول را ببیند
            $stateData['pending_stock_check'] = $productId;
        }

        $this->db->prepare("UPDATE telegram_users SET state_data = :sd WHERE chat_id = :id")->execute([
            'sd' => json_encode($stateData),
            'id' => $refereeChatId
        ]);

        return true;
    }

    /**
     * تایید نهایی ارجاع زمانی که کاربر فرآیند ثبت‌نام اولیه (Onboarding) را کامل کند.
     * این متد شماره تلفن کاربر دعوت شده را بررسی کرده و ارجاع را نهایی می‌کند.
     * 
     * @param int|string $refereeChatId شناسه تلگرام کاربر دعوت شده
     * @return bool آیا ثبت نهایی با موفقیت انجام شد؟
     */
    public function confirmReferralOnOnboarding($refereeChatId): bool {
        // ۱. دریافت اطلاعات موقت کاربر دعوت شده
        $stmt = $this->db->prepare("SELECT phone_number, state_data, messenger_type FROM telegram_users WHERE chat_id = :id");
        $stmt->execute(['id' => $refereeChatId]);
        $referee = $stmt->fetch();

        if (!$referee || empty($referee['phone_number'])) {
            // کاربر هنوز شماره همراه خود را ثبت نکرده است
            return false;
        }

        $stateData = json_decode($referee['state_data'] ?? '[]', true) ?: [];
        $referrerChatId = $stateData['referred_by'] ?? 0;
        $productId = $stateData['referred_product_id'] ?? null;

        if ($referrerChatId <= 0) {
            return false;
        }

        // ۲. ثبت اطلاعات در جدول telegram_referrals با وضعیت completed
        try {
            // استفاده از INSERT IGNORE یا بررسی دستی جهت اطمینان از عدم تکرار
            $stmt = $this->db->prepare("
                INSERT INTO telegram_referrals (referrer_chat_id, referred_chat_id, product_id, status, completed_at)
                VALUES (:referrer, :referred, :prod_id, 'completed', NOW())
                ON DUPLICATE KEY UPDATE status = 'completed', completed_at = NOW()
            ");
            $stmt->execute([
                'referrer' => $referrerChatId,
                'referred' => $refereeChatId,
                'prod_id' => $productId
            ]);

            // ۳. پاک کردن اطلاعات ارجاع از state_data کاربر دعوت شده برای سبک نگه داشتن دیتابیس
            unset($stateData['referred_by']);
            unset($stateData['referred_product_id']);
            $this->db->prepare("UPDATE telegram_users SET state_data = :sd WHERE chat_id = :id")->execute([
                'sd' => json_encode($stateData),
                'id' => $refereeChatId
            ]);

            // ۴. لاگ کردن فعالیت ربات
            $refereeMessenger = $referee['messenger_type'] ?? 'telegram';
            
            $stmtReferrer = $this->db->prepare("SELECT messenger_type FROM telegram_users WHERE chat_id = :id");
            $stmtReferrer->execute(['id' => $referrerChatId]);
            $referrerUser = $stmtReferrer->fetch();
            $referrerMessenger = $referrerUser['messenger_type'] ?? 'telegram';

            $this->logActivity($refereeChatId, 'referral_completed', "دعوت توسط کاربر {$referrerChatId} تکمیل شد.", $refereeMessenger);
            $this->logActivity($referrerChatId, 'referral_earned', "یک معرفی موفق برای کاربر {$refereeChatId} ثبت شد.", $referrerMessenger);

            // ۵. بررسی و صدور جوایز برای معرف
            $this->checkAndIssueRewards($referrerChatId);

            return true;
        } catch (Exception $e) {
            error_log("Error in confirmReferralOnOnboarding: " . $e->getMessage());
            return false;
        }
    }

    /**
     * بررسی تعداد معرف‌ها و صدور جوایز در صورت رسیدن به حدنصاب‌ها
     * 
     * @param int|string $referrerChatId شناسه معرف
     */
    public function checkAndIssueRewards($referrerChatId) {
        // ۱. تعداد ارجاع‌های موفق کل
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM telegram_referrals WHERE referrer_chat_id = :ref AND status = 'completed'");
        $stmt->execute(['ref' => $referrerChatId]);
        $completedCount = (int)$stmt->fetchColumn();

        // ۲. جوایز صادر شده قبلی برای این کاربر
        $stmt = $this->db->prepare("SELECT reward_level FROM telegram_rewards WHERE chat_id = :id");
        $stmt->execute(['id' => $referrerChatId]);
        $issuedLevels = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

        // ۳. بررسی تمام سطوح جوایز
        foreach ($this->rewardMilestones as $level => $config) {
            // اگر کاربر به این حدنصاب رسیده و قبلاً جایزه این سطح را دریافت نکرده است
            if ($completedCount >= $level && !in_array($level, $issuedLevels)) {
                $this->issueCouponReward($referrerChatId, $level, $config);
            }
        }
    }

    /**
     * ایجاد کد تخفیف در ووکامرس و ثبت آن در دیتابیس و اطلاع‌رسانی به کاربر
     */
    private function issueCouponReward($chatId, int $level, array $config) {
        // ۱. ساخت کد تخفیف منحصر به فرد با انقضای ۳۰ روزه
        $randomSuffix = substr(md5(uniqid(rand(), true)), 0, 6);
        $couponCode = "ref" . $level . "_" . $chatId . "_" . $randomSuffix;
        $expiryDate = date('Y-m-d', strtotime('+30 days'));

        // ۲. ارسال درخواست به API ووکامرس برای ثبت کوپن
        $couponPayload = [
            'code' => $couponCode,
            'discount_type' => $config['type'],
            'amount' => (string)$config['amount'],
            'description' => $config['desc'],
            'individual_use' => true,
            'usage_limit' => 1,
            'usage_limit_per_user' => 1,
            'free_shipping' => $config['free_shipping'],
            'date_expires' => $expiryDate
        ];

        try {
            $wooResponse = $this->wooService->createCoupon($couponPayload);

            if (!$wooResponse || empty($wooResponse['id'])) {
                throw new Exception("WooCommerce API did not return a valid coupon ID.");
            }

            // ۳. ثبت جایزه در دیتابیس
            $stmt = $this->db->prepare("
                INSERT INTO telegram_rewards (chat_id, reward_level, coupon_code, amount, details)
                VALUES (:chat, :level, :code, :amount, :details)
            ");
            $stmt->execute([
                'chat' => $chatId,
                'level' => $level,
                'code' => $couponCode,
                'amount' => $config['amount'] . ($config['type'] === 'percent' ? '%' : ' تومان'),
                'details' => $config['title']
            ]);

            // ۴. ارسال پیام تبریک به معرف در پیام‌رسان مربوطه
            $stmtRef = $this->db->prepare("SELECT messenger_type FROM telegram_users WHERE chat_id = :id");
            $stmtRef->execute(['id' => $chatId]);
            $refUser = $stmtRef->fetch();
            $refMessenger = $refUser['messenger_type'] ?? 'telegram';

            $messageText = "🎉 <b>تبریک! شما به حدنصاب جدیدی در سیستم دعوت از دوستان رسیدید!</b>\n\n" .
                           "👥 تعداد کل معرفی‌های موفق شما: <b>{$level} نفر</b>\n" .
                           "🎁 جایزه شما: <b>{$config['title']}</b>\n\n" .
                           "🔑 کد تخفیف اختصاصی شما:\n" .
                           "<code>{$couponCode}</code>\n\n" .
                           "📅 این کد تخفیف به مدت <b>۳۰ روز</b> (تا تاریخ " . date('Y-m-d', strtotime('+30 days')) . ") معتبر است.\n" .
                           "شما می‌توانید در هنگام ثبت سفارش در سایت از این کد استفاده کنید.";

            $this->messenger->sendMessage($messageText, $chatId, $refMessenger, 'HTML');
            $this->logActivity($chatId, 'reward_issued', "کد تخفیف {$couponCode} برای سطح {$level} صادر شد.", $refMessenger);

        } catch (Exception $e) {
            error_log("Failed to issue coupon reward for user {$chatId} on level {$level}: " . $e->getMessage());
            // ارسال هشدار خطا به تلگرام دیباگ
            if (function_exists('sendErrorToTelegram')) {
                sendErrorToTelegram("Failed to issue coupon reward for User: {$chatId}, Level: {$level}. Error: " . $e->getMessage(), "issueCouponReward");
            }
        }
    }

    /**
     * دریافت آمار دعوت‌ها و جوایز دریافت شده کاربر جهت نمایش در منو
     * 
     * @param int|string $chatId شناسه کاربر
     * @param string $messengerType نوع پیام‌رسان (telegram, bale, rubika)
     * @return array شامل تعداد دعوت‌ها، لینک دعوت، و لیست جوایز
     */
    public function getReferralStats($chatId, string $messengerType = 'telegram'): array {
        // لینک دعوت اختصاصی بر اساس نوع پیام‌رسان
        $botUsername = 'Vianza_bot';
        $domain = 't.me';
        
        if ($messengerType === 'bale') {
            $botUsername = defined('BALE_BOT_USERNAME') ? BALE_BOT_USERNAME : 'Vianza_bot';
            $domain = 'ble.ir';
        } elseif ($messengerType === 'rubika') {
            $botUsername = defined('RUBIKA_BOT_USERNAME') ? RUBIKA_BOT_USERNAME : 'Vianza_bot';
            $domain = 'rubika.ir';
        } else {
            $botUsername = defined('TELEGRAM_BOT_USERNAME') ? TELEGRAM_BOT_USERNAME : 'Vianza_bot';
            $domain = 't.me';
        }

        if ($messengerType === 'rubika') {
            $refLink = "https://{$domain}/{$botUsername}?st=ref_" . $chatId;
        } else {
            $refLink = "https://{$domain}/{$botUsername}?start=ref_" . $chatId;
        }

        // تعداد معرفی‌های موفق
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM telegram_referrals WHERE referrer_chat_id = :id AND status = 'completed'");
        $stmt->execute(['id' => $chatId]);
        $completedCount = (int)$stmt->fetchColumn();

        // تعداد معرفی‌های معلق (کسانی که وارد شدند ولی ثبت‌نام را هنوز کامل نکرده‌اند)
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM telegram_referrals WHERE referrer_chat_id = :id AND status = 'pending'");
        $stmt->execute(['id' => $chatId]);
        $pendingCount = (int)$stmt->fetchColumn();

        // لیست کدهای تخفیف دریافت شده
        $stmt = $this->db->prepare("SELECT reward_level, coupon_code, amount, details, created_at FROM telegram_rewards WHERE chat_id = :id ORDER BY id DESC");
        $stmt->execute(['id' => $chatId]);
        $rewards = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return [
            'referral_link' => $refLink,
            'completed_count' => $completedCount,
            'pending_count' => $pendingCount,
            'rewards' => $rewards,
            'milestones' => $this->rewardMilestones
        ];
    }

    /**
     * ثبت فعالیت در جدول bot_activities
     */
    private function logActivity($chatId, $eventType, $description) {
        try {
            $stmt = $this->db->prepare("
                INSERT INTO bot_activities (chat_id, messenger_type, event_type, description)
                VALUES (:cid, 'telegram', :et, :desc)
            ");
            $stmt->execute([
                'cid' => $chatId,
                'et' => $eventType,
                'desc' => $description
            ]);
        } catch (Exception $e) {
            // نادیده گرفتن خطای لاگ فعالیت
        }
    }
}
?>
