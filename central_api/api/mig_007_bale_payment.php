<?php
// central_api/api/mig_007_bale_payment.php
// Migration V0.7 — Bale Wallet Payment Gateway (Multi-Bot Architecture)
// Creates:
//   bale_bots                  — تعریف ربات‌های بله (چند ربات برای دور زدن سقف)
//   bale_wallet_config         — تنظیمات عمومی (جایگزین شده توسط bale_bots برای پارامترهای ربات)
//   bale_payments              — تاریخچه تراکنش‌ها
//   bale_installment_sessions  — نشست‌های پرداخت قسطی
//   bale_withdrawal_requests   — درخواست‌های انتقال وجه
//   bot_cart                   — سبد خرید ربات
//   bot_orders                 — سفارشات ربات

ini_set('display_errors', 1);
error_reporting(E_ALL);
header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

try {
    $database = new Database();
    $db = $database->getConnection();
    $results = [];

    // ─────────────────────────────────────────────────────────────────────
    // 1. جدول ربات‌های بله — bale_bots
    //    هسته معماری چند-ربات: هر ربات = یک کیف‌پول جداگانه
    //    وقتی یکی پر شد، سیستم به ربات بعدی می‌رود
    // ─────────────────────────────────────────────────────────────────────
    $db->exec("CREATE TABLE IF NOT EXISTS `bale_bots` (
        `id`                         INT AUTO_INCREMENT PRIMARY KEY,

        -- ── شناسایی ──
        `alias`                      VARCHAR(100) NOT NULL UNIQUE
                                     COMMENT 'نام نمایشی ربات — مثلاً: ربات اصلی، ربات پشتیبان ۱',
        `bot_username`               VARCHAR(100) DEFAULT NULL
                                     COMMENT 'یوزرنیم ربات در بله — مثلاً: @Vianza_bot',

        -- ── توکن‌ها ──
        `bot_token`                  VARCHAR(255) NOT NULL
                                     COMMENT 'توکن ربات بله (BOT_TOKEN از BotFather)',
        `payment_token`              VARCHAR(255) DEFAULT NULL
                                     COMMENT 'توکن پرداخت واقعی (PAYMENT_TOKEN از BotFather)',
        `payment_token_test`         VARCHAR(255) NOT NULL DEFAULT 'TEST'
                                     COMMENT 'توکن تست پرداخت — پیش‌فرض: TEST',
        `use_test_mode`              TINYINT(1) NOT NULL DEFAULT 1
                                     COMMENT '1=حالت تست | 0=واقعی',

        -- ── محدودیت‌های سقف این ربات (override از تنظیمات عمومی) ──
        `max_single_tx_toman`        BIGINT NOT NULL DEFAULT 5000000
                                     COMMENT 'سقف هر تراکنش این ربات (تومان)',
        `max_wallet_balance_toman`   BIGINT NOT NULL DEFAULT 15000000
                                     COMMENT 'سقف کل کیف‌پول این ربات (تومان)',
        `auto_withdrawal_threshold`  BIGINT NOT NULL DEFAULT 12000000
                                     COMMENT 'آستانه هشدار انتقال (تومان)',

        -- ── وضعیت فعلی کیف‌پول (بروز می‌شود بعد از هر تراکنش) ──
        `current_balance_toman`      BIGINT NOT NULL DEFAULT 0
                                     COMMENT 'موجودی فعلی از آخرین انتقال (تومان) — این عدد بعد از هر پرداخت +شود',
        `total_received_toman`       BIGINT NOT NULL DEFAULT 0
                                     COMMENT 'مجموع کل دریافتی از ابتدای ایجاد ربات',

        -- ── اولویت و وضعیت ──
        `priority`                   TINYINT NOT NULL DEFAULT 1
                                     COMMENT 'اولویت انتخاب — عدد کمتر = اولویت بالاتر (1=اول)',
        `status`                     ENUM('active','full','paused','inactive') NOT NULL DEFAULT 'active'
                                     COMMENT 'active=فعال | full=سقف پر | paused=توقف دستی | inactive=غیرفعال',

        -- ── حساب مقصد انتقال اختصاصی این ربات ──
        `withdrawal_shaba`           VARCHAR(30) DEFAULT NULL,
        `withdrawal_account_name`    VARCHAR(200) DEFAULT NULL,

        -- ── اعلان‌ها ──
        `admin_notify_chat_id`       BIGINT DEFAULT NULL
                                     COMMENT 'آیدی ادمین برای اعلان‌های این ربات',

        -- ── زمان‌بندی ──
        `last_payment_at`            DATETIME DEFAULT NULL,
        `last_withdrawal_at`         DATETIME DEFAULT NULL,
        `created_at`                 DATETIME DEFAULT CURRENT_TIMESTAMP,
        `updated_at`                 DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

        KEY `idx_status_priority`    (`status`, `priority`),
        KEY `idx_alias`              (`alias`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
      COMMENT='تعریف ربات‌های بله — هر ربات کیف‌پول مستقل دارد — سیستم چرخشی';");
    $results[] = "✅ جدول bale_bots ایجاد شد";

    // درج ربات پیش‌فرض (از config.php)
    $defaultBotToken = defined('BALE_BOT_TOKEN') ? BALE_BOT_TOKEN : '';
    $defaultChatId   = defined('BALE_NOTIFICATION_CHAT_ID') ? (int)BALE_NOTIFICATION_CHAT_ID : null;
    $defaultUsername = defined('BALE_BOT_USERNAME') ? BALE_BOT_USERNAME : '';

    $db->prepare(
        "INSERT IGNORE INTO `bale_bots`
         (`alias`,`bot_username`,`bot_token`,`payment_token_test`,`admin_notify_chat_id`,`priority`,`status`)
         VALUES (:alias,:user,:token,:ptest,:admin,1,'active')"
    )->execute([
        'alias' => 'ربات اصلی ویانزا',
        'user'  => $defaultUsername,
        'token' => $defaultBotToken,
        'ptest' => 'TEST',
        'admin' => $defaultChatId,
    ]);
    $results[] = "✅ ربات پیش‌فرض (از config.php) در bale_bots درج شد";

    // ─────────────────────────────────────────────────────────────────────
    // 2. جدول تنظیمات عمومی — bale_wallet_config
    //    تنظیمات مشترک که به ربات خاصی وابسته نیستند
    // ─────────────────────────────────────────────────────────────────────
    $db->exec("CREATE TABLE IF NOT EXISTS `bale_wallet_config` (
        `id`           INT AUTO_INCREMENT PRIMARY KEY,
        `config_key`   VARCHAR(100) NOT NULL UNIQUE,
        `config_value` TEXT DEFAULT NULL,
        `config_type`  ENUM('string','integer','boolean','json') NOT NULL DEFAULT 'string',
        `label`        VARCHAR(200) NOT NULL,
        `description`  TEXT DEFAULT NULL,
        `is_sensitive` TINYINT(1) NOT NULL DEFAULT 0,
        `updated_at`   DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY `idx_key`  (`config_key`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
      COMMENT='تنظیمات عمومی درگاه (مشترک بین همه ربات‌ها)';");
    $results[] = "✅ جدول bale_wallet_config ایجاد شد";

    $globalConfigs = [
        ['bot_selection_strategy', 'priority',  'string',  'استراتژی انتخاب ربات',
         "priority = اولین ربات فعال با اولویت بالاتر\nround_robin = چرخشی بین ربات‌های فعال\nlowest_balance = ربات با کمترین موجودی", 0],
        ['auto_withdrawal_enabled','0',          'boolean', 'انتقال خودکار فعال؟',
         '1=وقتی به آستانه رسید، به ادمین اعلان داده و درخواست انتقال ثبت می‌شود', 0],
        ['fallback_to_next_bot',   '1',          'boolean', 'برو سراغ ربات بعدی هنگام پر شدن؟',
         '1=اگر ربات فعال پر شود، به ربات بعدی با اولویت پایین‌تر سوئیچ کن', 0],
        ['payment_success_msg',    "✅ پرداخت موفق!\n🧾 سفارش: #{ORDER_ID}\n💵 مبلغ: {AMOUNT} تومان\n🚚 در حال پردازش...", 'string', 'پیام موفقیت پرداخت', 'متغیرها: {ORDER_ID}, {AMOUNT}', 0],
        ['installment_intro_msg',  "💳 سفارش شما به {PARTS} قسط تقسیم شده — هر قسط {AMOUNT} تومان:", 'string', 'پیام ابتدای پرداخت قسطی', 'متغیرها: {PARTS}, {AMOUNT}', 0],
        ['installment_progress_msg',"✅ قسط {CURRENT} از {TOTAL} پرداخت شد!\n▶️ لطفاً قسط بعدی را پرداخت کنید:", 'string', 'پیام پیشرفت پرداخت قسطی', 'متغیرها: {CURRENT}, {TOTAL}', 0],
        ['wallet_full_msg',        "⚠️ در حال حاضر ظرفیت پرداخت پر است. لطفاً با پشتیبانی تماس بگیرید.", 'string', 'پیام پر شدن همه کیف‌پول‌ها', '', 0],
    ];

    $insConf = $db->prepare(
        "INSERT IGNORE INTO `bale_wallet_config` (config_key,config_value,config_type,label,description,is_sensitive)
         VALUES (:k,:v,:t,:l,:d,:s)"
    );
    foreach ($globalConfigs as $r) {
        $insConf->execute(['k'=>$r[0],'v'=>$r[1],'t'=>$r[2],'l'=>$r[3],'d'=>$r[4],'s'=>$r[5]]);
    }
    $results[] = "✅ تنظیمات عمومی bale_wallet_config درج شدند";

    // ─────────────────────────────────────────────────────────────────────
    // 3. جدول تراکنش‌ها — bale_payments
    //    فیلد bot_id مشخص می‌کند کدام ربات این تراکنش را پردازش کرده
    // ─────────────────────────────────────────────────────────────────────
    $db->exec("CREATE TABLE IF NOT EXISTS `bale_payments` (
        `id`                 INT AUTO_INCREMENT PRIMARY KEY,
        `bot_id`             INT NOT NULL DEFAULT 1
                             COMMENT 'کلید خارجی به bale_bots — کدام ربات این پرداخت را انجام داد',
        `session_id`         VARCHAR(64) DEFAULT NULL
                             COMMENT 'اتصال به bale_installment_sessions (پرداخت قسطی)',
        `chat_id`            BIGINT NOT NULL,
        `order_id`           INT NOT NULL,
        `order_source`       ENUM('woocommerce','bot','manual') NOT NULL DEFAULT 'bot'
                             COMMENT 'woocommerce=از سایت | bot=از ربات | manual=فاکتور دستی با مبلغ دلخواه',
        `installment_index`  TINYINT NOT NULL DEFAULT 1,
        `installment_total`  TINYINT NOT NULL DEFAULT 1,
        `invoice_payload`    VARCHAR(128) NOT NULL UNIQUE
                             COMMENT 'payload ارسالی به بله — کلید اصلی تطبیق',
        `amount_toman`       BIGINT NOT NULL,
        `amount_rial`        BIGINT NOT NULL COMMENT 'amount_toman × 10',
        `currency`           VARCHAR(10) NOT NULL DEFAULT 'IRR',
        `status`             ENUM('pending','paid','failed','refunded','expired') NOT NULL DEFAULT 'pending',
        `bale_charge_id`     VARCHAR(255) DEFAULT NULL,
        `provider_charge_id` VARCHAR(255) DEFAULT NULL,
        `error_message`      TEXT DEFAULT NULL,
        `paid_at`            DATETIME DEFAULT NULL,
        `created_at`         DATETIME DEFAULT CURRENT_TIMESTAMP,
        `updated_at`         DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY `idx_bot`        (`bot_id`),
        KEY `idx_chat`       (`chat_id`),
        KEY `idx_order`      (`order_id`,`order_source`),
        KEY `idx_payload`    (`invoice_payload`),
        KEY `idx_session`    (`session_id`),
        KEY `idx_status`     (`status`),
        KEY `idx_paid_at`    (`paid_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
      COMMENT='تراکنش‌های درگاه بله — هر قسط یک ردیف — با bot_id برای چند-ربات';");
    $results[] = "✅ جدول bale_payments ایجاد شد";

    // ─────────────────────────────────────────────────────────────────────
    // 4. جدول نشست‌های قسطی — bale_installment_sessions
    //    یک سفارش = یک session — قسط‌ها ممکن است از ربات‌های مختلف پرداخت شوند!
    // ─────────────────────────────────────────────────────────────────────
    $db->exec("CREATE TABLE IF NOT EXISTS `bale_installment_sessions` (
        `id`                 VARCHAR(64) NOT NULL PRIMARY KEY,
        `chat_id`            BIGINT NOT NULL,
        `order_id`           INT NOT NULL,
        `order_source`       ENUM('woocommerce','bot') NOT NULL DEFAULT 'bot',
        `total_amount_toman` BIGINT NOT NULL,
        `parts_count`        TINYINT NOT NULL,
        `parts_paid`         TINYINT NOT NULL DEFAULT 0,
        `status`             ENUM('in_progress','completed','failed','cancelled') NOT NULL DEFAULT 'in_progress',
        `created_at`         DATETIME DEFAULT CURRENT_TIMESTAMP,
        `completed_at`       DATETIME DEFAULT NULL,
        KEY `idx_chat_order` (`chat_id`,`order_id`),
        KEY `idx_status`     (`status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    $results[] = "✅ جدول bale_installment_sessions ایجاد شد";

    // ─────────────────────────────────────────────────────────────────────
    // 5. جدول درخواست‌های انتقال وجه — bale_withdrawal_requests
    //    هر ربات انتقال‌های مستقل دارد (bot_id)
    // ─────────────────────────────────────────────────────────────────────
    $db->exec("CREATE TABLE IF NOT EXISTS `bale_withdrawal_requests` (
        `id`                      INT AUTO_INCREMENT PRIMARY KEY,
        `bot_id`                  INT NOT NULL DEFAULT 1
                                  COMMENT 'کدام ربات این انتقال مربوطه',
        `trigger_type`            ENUM('manual','auto_threshold','auto_schedule') NOT NULL DEFAULT 'manual',
        `wallet_balance_toman`    BIGINT NOT NULL,
        `requested_amount_toman`  BIGINT NOT NULL,
        `destination_shaba`       VARCHAR(30) DEFAULT NULL,
        `destination_name`        VARCHAR(200) DEFAULT NULL,
        `status`                  ENUM('pending','submitted','processing','completed','failed','rejected') NOT NULL DEFAULT 'pending',
        `bale_reference_id`       VARCHAR(255) DEFAULT NULL,
        `admin_note`              TEXT DEFAULT NULL,
        `requested_by_chat_id`    BIGINT DEFAULT NULL,
        `completed_at`            DATETIME DEFAULT NULL,
        `created_at`              DATETIME DEFAULT CURRENT_TIMESTAMP,
        `updated_at`              DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY `idx_bot`             (`bot_id`),
        KEY `idx_status`          (`status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    $results[] = "✅ جدول bale_withdrawal_requests ایجاد شد";

    // ─────────────────────────────────────────────────────────────────────
    // 6. جدول سبد خرید — bot_cart
    // ─────────────────────────────────────────────────────────────────────
    $db->exec("CREATE TABLE IF NOT EXISTS `bot_cart` (
        `id`               INT AUTO_INCREMENT PRIMARY KEY,
        `chat_id`          BIGINT NOT NULL,
        `messenger_type`   ENUM('bale','telegram','rubika') NOT NULL DEFAULT 'bale',
        `product_id`       INT NOT NULL,
        `woo_product_id`   INT DEFAULT NULL,
        `variant_id`       INT DEFAULT NULL,
        `product_name`     VARCHAR(255) NOT NULL,
        `variant_label`    VARCHAR(100) DEFAULT NULL,
        `qty`              SMALLINT NOT NULL DEFAULT 1,
        `unit_price_toman` BIGINT NOT NULL,
        `image_url`        TEXT DEFAULT NULL,
        `created_at`       DATETIME DEFAULT CURRENT_TIMESTAMP,
        `updated_at`       DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `unique_cart_item` (`chat_id`,`product_id`,`variant_id`),
        KEY `idx_chat`     (`chat_id`,`messenger_type`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    $results[] = "✅ جدول bot_cart ایجاد شد";

    // ─────────────────────────────────────────────────────────────────────
    // 7. جدول سفارشات ربات — bot_orders
    // ─────────────────────────────────────────────────────────────────────
    $db->exec("CREATE TABLE IF NOT EXISTS `bot_orders` (
        `id`                INT AUTO_INCREMENT PRIMARY KEY,
        `chat_id`           BIGINT NOT NULL,
        `messenger_type`    ENUM('bale','telegram','rubika') NOT NULL DEFAULT 'bale',
        `woo_order_id`      INT DEFAULT NULL,
        `customer_name`     VARCHAR(200) DEFAULT NULL,
        `phone_number`      VARCHAR(20) DEFAULT NULL,
        `address`           TEXT DEFAULT NULL,
        `city`              VARCHAR(100) DEFAULT NULL,
        `postal_code`       VARCHAR(15) DEFAULT NULL,
        `items`             JSON NOT NULL,
        `total_toman`       BIGINT NOT NULL,
        `discount_toman`    BIGINT NOT NULL DEFAULT 0,
        `final_total_toman` BIGINT NOT NULL,
        `payment_status`    ENUM('unpaid','partial','paid','refunded') NOT NULL DEFAULT 'unpaid',
        `order_status`      ENUM('pending','processing','completed','cancelled') NOT NULL DEFAULT 'pending',
        `note`              TEXT DEFAULT NULL,
        `created_at`        DATETIME DEFAULT CURRENT_TIMESTAMP,
        `updated_at`        DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY `idx_chat`      (`chat_id`),
        KEY `idx_woo_order` (`woo_order_id`),
        KEY `idx_status`    (`order_status`,`payment_status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    $results[] = "✅ جدول bot_orders ایجاد شد";

    // ─────────────────────────────────────────────────────────────────────
    // 8. Views — برای پنل مدیریت
    // ─────────────────────────────────────────────────────────────────────

    // خلاصه وضعیت هر ربات
    $db->exec("CREATE OR REPLACE VIEW `v_bale_bot_status` AS
        SELECT
            b.*,
            ROUND((b.current_balance_toman / NULLIF(b.max_wallet_balance_toman,0)) * 100, 1) AS capacity_percent,
            b.max_wallet_balance_toman - b.current_balance_toman                              AS remaining_toman,
            COALESCE(p.paid_count, 0)                                                          AS paid_count,
            COALESCE(p.pending_count, 0)                                                       AS pending_count
        FROM bale_bots b
        LEFT JOIN (
            SELECT bot_id,
                   SUM(status='paid')    AS paid_count,
                   SUM(status='pending') AS pending_count
            FROM bale_payments
            GROUP BY bot_id
        ) p ON p.bot_id = b.id
        ORDER BY b.priority;");
    $results[] = "✅ View v_bale_bot_status ایجاد شد";

    echo json_encode([
        'success' => true,
        'message' => 'مهاجرت V0.7 با معماری چند-ربات با موفقیت انجام شد ✅',
        'details' => $results,
        'tables'  => [
            'bale_bots'                 => 'تعریف ربات‌ها — هر ربات = کیف‌پول مستقل — سیستم چرخشی',
            'bale_wallet_config'        => 'تنظیمات عمومی (مشترک بین همه ربات‌ها)',
            'bale_payments'             => 'تراکنش‌ها — با bot_id برای ردیابی',
            'bale_installment_sessions' => 'نشست‌های پرداخت قسطی',
            'bale_withdrawal_requests'  => 'درخواست‌های انتقال وجه (per-bot)',
            'bot_cart'                  => 'سبد خرید موقت',
            'bot_orders'                => 'سفارشات ثبت‌شده از ربات',
            'v_bale_bot_status'         => 'نمای خلاصه وضعیت هر ربات',
        ]
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => $e->getMessage(),
        'trace'   => $e->getTraceAsString()
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
}
