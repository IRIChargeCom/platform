<?php
/**
 * Plugin Name: درگاه پرداخت کیف‌پول بله (با قابلیت چند-ربات و اقساط)
 * Plugin URI: https://1dafe.ir
 * Description: افزونه اختصاصی درگاه پرداخت کیف‌پول بله برای ووکامرس — پشتیبانی از سقف تراکنش، چرخش خودکار ربات‌ها، پرداخت قسطی و فاکتور مستقیم بله
 * Version: 1.0.1
 * Author: Pachin Team
 * Text Domain: bale-wallet-gateway
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

// ─── بارگذاری کلاس درگاه پس از فعال‌سازی ووکامرس ─────────────────────────────
add_action('plugins_loaded', 'bale_wallet_gateway_init', 11);

function bale_wallet_gateway_init() {

    if (!class_exists('WC_Payment_Gateway')) {
        return;
    }

    class WC_Gateway_Bale_Wallet extends WC_Payment_Gateway {

        public $api_url;
        public $api_key;
        public $bot_username;

        public function __construct() {
            $this->id                 = 'bale_wallet';
            $this->icon               = apply_filters('woocommerce_bale_wallet_icon', plugins_url('assets/bale-logo.png', __FILE__));
            $this->has_fields         = true;
            $this->method_title       = 'درگاه کیف‌پول بله (پاچین)';
            $this->method_description = 'پرداخت مستقیم از کیف‌پول پیام‌رسان بله — پشتیبانی از سقف تراکنش چند-رباتی، چرخش خودکار و پرداخت اقساطی.';

            // تعریف فیلدهای تنظیمات در پیشخوان ووکامرس
            $this->init_form_fields();
            $this->init_settings();

            $defaultApiUrl = function_exists('site_url') ? site_url('/central_api/api') : 'http://localhost/central_api/api';

            $this->title        = $this->get_option('title', 'پرداخت از کیف‌پول بله (سریع و اقساطی)');
            $this->description  = $this->get_option('description', 'با انتخاب این درگاه، فاکتور مستقیم به بله شما ارسال می‌شود. در صورت بالا بودن مبلغ، پرداخت به صورت خودکار اقساطی می‌شود.');
            $this->api_url      = rtrim($this->get_option('api_url', $defaultApiUrl), '/');
            $this->api_key      = $this->get_option('api_key', 'P@ch!n_U!_S3cr3t_K$y_2024');
            $this->bot_username = ltrim($this->get_option('bot_username', 'Vianza_bot'), '@');

            // ذخیره‌سازی تنظیمات ادمین
            add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
            
            // نمایش دکمه/راهنمای بله در صفحه پایان خرید و تشکر
            add_action('woocommerce_thankyou_' . $this->id, [$this, 'thankyou_page']);
        }

        /**
         * فیلدهای تنظیمات در پیکربندی ووکامرس > تسویه‌حساب > کیف‌پول بله
         */
        public function init_form_fields() {
            $defaultApiUrl = function_exists('site_url') ? site_url('/central_api/api') : 'http://localhost/central_api/api';

            $this->form_fields = [
                'enabled' => [
                    'title'   => 'فعال‌سازی درگاه',
                    'type'    => 'checkbox',
                    'label'   => 'فعال‌سازی پرداخت با کیف‌پول بله',
                    'default' => 'yes',
                ],
                'title' => [
                    'title'       => 'عنوان درگاه در تسویه‌حساب',
                    'type'        => 'text',
                    'description' => 'عنوانی که خریدار در صفحه تسویه‌حساب می‌بیند.',
                    'default'     => 'پرداخت از کیف‌پول بله (سریع و اقساطی)',
                    'desc_tip'    => true,
                ],
                'description' => [
                    'title'       => 'توضیحات درگاه',
                    'type'        => 'textarea',
                    'description' => 'توضیحاتی که پس از انتخاب درگاه به خریدار نمایش داده می‌شود.',
                    'default'     => 'با انتخاب این درگاه، فاکتور مستقیم به بله شما ارسال می‌شود. در صورت بالا بودن مبلغ، پرداخت به صورت خودکار اقساطی می‌شود.',
                ],
                'api_url' => [
                    'title'       => 'آدرس Central API',
                    'type'        => 'text',
                    'description' => 'مسیر API مرکزی پاچین (به صورت خودکار بر اساس دامنه یا لوکال مقداردهی می‌شود)',
                    'default'     => $defaultApiUrl,
                ],
                'api_key' => [
                    'title'       => 'کلید API (X-API-KEY)',
                    'type'        => 'password',
                    'description' => 'کلید امنیتی اتصال به Central API',
                    'default'     => 'P@ch!n_U!_S3cr3t_K$y_2024',
                ],
                'bot_username' => [
                    'title'       => 'آیدی ربات بله اصلی (بدون @)',
                    'type'        => 'text',
                    'description' => 'یوزرنیم ربات بله برای هدایت خریدار — مثلاً: Vianza_bot',
                    'default'     => 'Vianza_bot',
                ],
            ];
        }

        /**
         * فرم دریافت Chat ID در صفحه تسویه‌حساب
         */
        public function payment_fields() {
            try {
                if (!empty($this->description)) {
                    echo wp_kses_post(wpautop(wptexturize($this->description)));
                }
                ?>
                <fieldset id="wc-<?= esc_attr($this->id) ?>-form" class="wc-payment-form wc-bale-wallet-form" style="background: #f8f9fa; padding: 15px; border-radius: 8px; border: 1px solid #e2e8f0; margin-top: 10px;">
                    <div class="form-row form-row-wide">
                        <label for="bale_chat_id" style="font-weight: bold; font-size: 13px;">
                            💙 آیدی عددی چت یا شماره همراه ثبت‌شده در بله <span class="required">*</span>
                        </label>
                        <input id="bale_chat_id" name="bale_chat_id" class="input-text" type="text" placeholder="مثلاً: 660856629 یا 09121234567" style="direction: ltr; text-align: left;" required>
                        <span class="description" style="font-size: 11px; color: #64748b; margin-top: 4px; display: block;">
                            💡 فاکتور رسمی بله به این اکانت ارسال خواهد شد. آیدی عددی خود را می‌توانید از ربات بله دریافت کنید.
                        </span>
                    </div>
                </fieldset>
                <?php
            } catch (\Throwable $e) {
                echo '<div class="woocommerce-error">خطا در نمایش فرم درگاه بله: ' . esc_html($e->getMessage()) . '</div>';
            }
        }

        /**
         * اعتبارسنجی فرم تسویه‌حساب
         */
        public function validate_fields() {
            if (empty($_POST['bale_chat_id'])) {
                wc_add_notice('لطفاً آیدی چت یا شماره بله خود را جهت ارسال فاکتور وارد نمایید.', 'error');
                return false;
            }
            return true;
        }

        /**
         * پردازش اصلی پرداخت در هنگام زدن دکمه ثبت سفارش
         */
        public function process_payment($order_id) {
            $order = wc_get_order($order_id);
            if (!$order) {
                wc_add_notice('سفارش یافت نشد.', 'error');
                return ['result' => 'fail'];
            }

            $userChatIdInput = sanitize_text_field($_POST['bale_chat_id'] ?? '');

            // تبدیل شماره تلفن یا چت آیدی به عدد
            $chatId = $this->resolveChatId($userChatIdInput, $order);

            if (!$chatId) {
                wc_add_notice('شماره همراه واردشده هنوز در ربات بله ثبت‌نام/استارت نکرده است. لطفاً ابتدا ربات <strong>@' . esc_html($this->bot_username) . '</strong> را در پیام‌رسان بله استارت بزنید، یا آیدی عددی چت بله خود را وارد کنید.', 'error');
                return ['result' => 'fail'];
            }

            // فراخوانی API مرکزی برای صدور فاکتور
            $response = wp_remote_post($this->api_url . '/bale_payment_api.php?action=send_order_invoice', [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'X-API-KEY'    => $this->api_key,
                ],
                'body' => json_encode([
                    'chat_id'      => $chatId,
                    'order_id'     => $order_id,
                    'order_source' => 'woocommerce',
                ]),
                'timeout' => 20,
            ]);

            if (is_wp_error($response)) {
                wc_add_notice('خطا در ارتباط با درگاه بله: ' . $response->get_error_message(), 'error');
                return ['result' => 'fail'];
            }

            $body = json_decode(wp_remote_retrieve_body($response), true);

            if (!($body['success'] ?? false)) {
                $err = $body['error'] ?? 'امکان صدور فاکتور وجود ندارد';
                if ($err === 'all_bots_full') {
                    $err = 'ظرفیت پذیرش درگاه بله در حال حاضر تکمیل است. لطفاً لحظاتی دیگر تلاش کنید یا با پشتیبانی تماس بگیرید.';
                }
                wc_add_notice('خطای درگاه بله: ' . $err, 'error');
                return ['result' => 'fail'];
            }

            $data = $body['data'] ?? [];

            // بروزرسانی وضعیت سفارش به در انتظار پرداخت
            $order->update_status('on-hold', sprintf(
                'فاکتور پرداخت بله به چت‌آیدی %s ارسال شد. (ربات: %s | اقساط: %d)',
                $chatId,
                $data['bot'] ?? 'اصلی',
                $data['parts'] ?? 1
            ));

            // ذخیره اطلاعات فاکتور بله در سفارش
            $order->update_meta_data('_bale_chat_id', $chatId);
            $order->update_meta_data('_bale_payload', $data['payload'] ?? '');
            $order->save();

            // خالی کردن سبد خرید و هدایت به صفحه تشکر
            WC()->cart->empty_cart();

            return [
                'result'   => 'success',
                'redirect' => $this->get_return_url($order),
            ];
        }

        /**
         * پیام تشکر و لینک هدایت به بله در صفحه پایان خرید
         */
        public function thankyou_page($order_id) {
            $order = wc_get_order($order_id);
            if (!$order) return;

            $chatId = $order->get_meta('_bale_chat_id');
            $botUrl = "https://ble.ir/" . $this->bot_username . "?start=pay_" . $order_id;

            echo '<div class="bale-thankyou-box" style="background: #eff6ff; border: 2px dashed #3b82f6; border-radius: 12px; padding: 20px; text-align: center; margin: 20px 0;">';
            echo '<h4 style="color: #1e40af; font-weight: bold; margin-bottom: 10px;">💙 فاکتور پرداخت به بله شما ارسال شد!</h4>';
            echo '<p style="color: #334155; font-size: 14px;">فاکتور پرداخت این سفارش به اکانت بله شما با آیدی <strong>' . esc_html($chatId) . '</strong> فرستاده شد.</p>';
            echo '<a href="' . esc_url($botUrl) . '" target="_blank" class="button" style="background: #2563eb; color: #fff; border-radius: 8px; padding: 12px 24px; font-weight: bold; display: inline-block; margin-top: 10px; text-decoration: none;">';
            echo '📱 باز کردن پیام‌رسان بله و پرداخت فاکتور';
            echo '</a>';
            echo '</div>';
        }

        /**
         * تبدیل ورودی کاربر به Chat ID عددی
         */
        private function resolveChatId(string $input, $order): ?int {
            $cleaned = preg_replace('/[^\d]/', '', $input);
            if (empty($cleaned)) return null;

            // اگر به صورت شماره موبایل است (مثلاً 0912... یا 0936...)
            if (str_starts_with($cleaned, '09') && strlen($cleaned) === 11) {
                // جستجو در دیتابیس CRM مرکزی پاچین از طریق API
                $res = wp_remote_get($this->api_url . '/bale_payment_api.php?action=find_chat_id_by_phone&phone=' . $cleaned, [
                    'headers' => ['X-API-KEY' => $this->api_key],
                    'timeout' => 5,
                ]);
                if (!is_wp_error($res)) {
                    $b = json_decode(wp_remote_retrieve_body($res), true);
                    if (!empty($b['data']['chat_id'])) {
                        return (int)$b['data']['chat_id'];
                    }
                }
                // اگر شماره در دیتابیس کاربران بله پیدا نشد
                return null;
            }

            // اگر خود عدد آیدی چت است (مثلاً 660856629)
            return (int)$cleaned;
        }
    }
}

/**
 * افزودن درگاه بله به لیست درگاه‌های ووکامرس
 */
add_filter('woocommerce_payment_gateways', 'add_bale_wallet_gateway');

function add_bale_wallet_gateway($gateways) {
    $gateways[] = 'WC_Gateway_Bale_Wallet';
    return $gateways;
}

/**
 * نمایش باکس فاکتور بله + دکمه لغو سفارش در صفحه جزئیات سفارش (حساب کاربری خریدار)
 */
add_action('woocommerce_order_details_before_order_table', 'bale_wallet_order_details_box', 10, 1);

function bale_wallet_order_details_box($order) {
    if (!$order) return;
    if ($order->get_payment_method() !== 'bale_wallet') return;

    $status = $order->get_status();
    // فقط برای سفارش‌های در انتظار پرداخت / در انتظار بررسی
    if (!in_array($status, ['on-hold', 'pending'])) return;

    $chatId = $order->get_meta('_bale_chat_id');
    
    // دریافت تنظیمات درگاه برای آیدی ربات
    $gateways = WC()->payment_gateways()->payment_gateways();
    $baleGw   = $gateways['bale_wallet'] ?? null;
    $botUsername = $baleGw ? ltrim($baleGw->get_option('bot_username', 'Vianza_bot'), '@') : 'Vianza_bot';
    $botUrl = "https://ble.ir/" . $botUsername . "?start=pay_" . $order->get_id();

    ?>
    <div class="bale-order-details-notice" style="background: #eff6ff; border: 2px dashed #3b82f6; border-radius: 12px; padding: 20px; text-align: center; margin-bottom: 25px; direction: rtl;">
        <h4 style="color: #1e40af; font-weight: bold; margin: 0 0 10px 0; font-size: 16px;">💙 فاکتور پرداخت به بله شما ارسال شد!</h4>
        <p style="color: #334155; font-size: 14px; margin-bottom: 15px;">
            فاکتور پرداخت این سفارش به اکانت بله شما با آیدی <strong><?= esc_html($chatId ?: 'ثبت شده') ?></strong> فرستاده شد.
        </p>
        <div style="display: flex; gap: 10px; justify-content: center; flex-wrap: wrap;">
            <a href="<?= esc_url($botUrl) ?>" target="_blank" class="button" style="background: #2563eb; color: #fff; border-radius: 8px; padding: 10px 20px; font-weight: bold; text-decoration: none; display: inline-block;">
                📱 باز کردن پیام‌رسان بله و پرداخت فاکتور
            </a>
            <button type="button" onclick="baleOpenCancelModal()" class="button" style="background: #ef4444; color: #fff; border-radius: 8px; padding: 10px 20px; font-weight: bold; border: none; cursor: pointer;">
                🚫 درخواست لغو سفارش
            </button>
        </div>
    </div>

    <!-- مدال درخواست لغو سفارش -->
    <div id="baleCancelModal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.6); z-index:999999; align-items:center; justify-content:center;">
        <div style="background:#fff; border-radius:16px; padding:25px; max-width:480px; width:90%; box-shadow:0 20px 25px -5px rgba(0,0,0,0.2); direction:rtl; text-align:right;">
            <h3 style="font-weight:bold; margin-top:0; font-size:17px; color:#1e293b; border-bottom:1px solid #e2e8f0; padding-bottom:12px;">
                🚫 درخواست لغو سفارش #<?= $order->get_id() ?>
            </h3>
            <form id="baleCancelForm" method="post" action="" onsubmit="return baleValidateCancelForm();">
                <input type="hidden" name="bale_cancel_order_id" value="<?= $order->get_id() ?>">
                <?php wp_nonce_field('bale_cancel_order_action', 'bale_cancel_nonce'); ?>

                <p style="font-weight:bold; font-size:14px; margin-bottom:12px; color:#334155;">از خرید منصرف شدم به علت این‌که:</p>

                <div style="margin-bottom:10px;">
                    <label style="cursor:pointer; display:flex; align-items:center; gap:8px; font-size:13px;">
                        <input type="radio" name="cancel_reason_option" value="رنگ یا سایز مورد نظرم نبود" checked onclick="baleToggleOtherReason(false)">
                        رنگ یا سایز مورد نظرم نبود
                    </label>
                </div>
                <div style="margin-bottom:10px;">
                    <label style="cursor:pointer; display:flex; align-items:center; gap:8px; font-size:13px;">
                        <input type="radio" name="cancel_reason_option" value="ثبت سفارش اشتباهی / منصرف شدم" onclick="baleToggleOtherReason(false)">
                        ثبت سفارش اشتباهی / منصرف شدم
                    </label>
                </div>
                <div style="margin-bottom:10px;">
                    <label style="cursor:pointer; display:flex; align-items:center; gap:8px; font-size:13px;">
                        <input type="radio" name="cancel_reason_option" value="زمان ارسال محصول طولانی است" onclick="baleToggleOtherReason(false)">
                        زمان ارسال محصول طولانی است
                    </label>
                </div>
                <div style="margin-bottom:10px;">
                    <label style="cursor:pointer; display:flex; align-items:center; gap:8px; font-size:13px;">
                        <input type="radio" name="cancel_reason_option" value="پیدا کردن قیمت مناسب‌تر در جای دیگر" onclick="baleToggleOtherReason(false)">
                        پیدا کردن قیمت مناسب‌تر در جای دیگر
                    </label>
                </div>
                <div style="margin-bottom:12px;">
                    <label style="cursor:pointer; display:flex; align-items:center; gap:8px; font-size:13px;">
                        <input type="radio" name="cancel_reason_option" value="other" id="reason_other_radio" onclick="baleToggleOtherReason(true)">
                        موارد دیگر (نیاز به توضیح دستی)
                    </label>
                </div>

                <div id="bale_other_reason_wrapper" style="display:none; margin-bottom:15px; background:#f8fafc; padding:12px; border-radius:8px; border:1px solid #e2e8f0;">
                    <label style="display:block; font-size:12px; color:#475569; margin-bottom:6px; font-weight:bold;">
                        توضیحات علت لغو <span style="color:#ef4444;">(حداقل ۳ کلمه)</span>:
                    </label>
                    <textarea name="cancel_reason_other_text" id="cancel_reason_other_text" rows="3" style="width:100%; border:1px solid #cbd5e1; border-radius:8px; padding:8px; font-size:13px;" placeholder="علت لغو سفارش خود را در چند کلمه شرح دهید..."></textarea>
                </div>

                <div style="display:flex; justify-content:flex-end; gap:10px; margin-top:20px; border-top:1px solid #e2e8f0; padding-top:15px;">
                    <button type="button" onclick="baleCloseCancelModal()" style="background:#e2e8f0; color:#334155; border:none; border-radius:8px; padding:10px 18px; font-weight:bold; cursor:pointer;">
                        انصراف
                    </button>
                    <button type="submit" name="submit_bale_cancel_order" style="background:#ef4444; color:#fff; border:none; border-radius:8px; padding:10px 20px; font-weight:bold; cursor:pointer;">
                        ثبت درخواست لغو
                    </button>
                </div>
            </form>
        </div>
    </div>

    <script>
    function baleOpenCancelModal() {
        document.getElementById('baleCancelModal').style.display = 'flex';
    }
    function baleCloseCancelModal() {
        document.getElementById('baleCancelModal').style.display = 'none';
    }
    function baleToggleOtherReason(show) {
        document.getElementById('bale_other_reason_wrapper').style.display = show ? 'block' : 'none';
    }
    function baleValidateCancelForm() {
        var isOther = document.getElementById('reason_other_radio').checked;
        if (isOther) {
            var txt = document.getElementById('cancel_reason_other_text').value.trim();
            var words = txt ? txt.split(/\s+/).filter(Boolean) : [];
            if (words.length < 3) {
                alert('لطفاً دلیل لغو سفارش خود را حداقل در ۳ کلمه بنویسید.');
                return false;
            }
        }
        return confirm('آیا از لغو این سفارش اطمینان دارید؟');
    }
    </script>
    <?php
}

/**
 * پردازش فرم درخواست لغو سفارش توسط خریدار
 */
add_action('template_redirect', 'bale_wallet_handle_cancel_order');

function bale_wallet_handle_cancel_order() {
    if (!isset($_POST['submit_bale_cancel_order'])) return;

    $orderId = (int)($_POST['bale_cancel_order_id'] ?? 0);
    if (!$orderId) return;

    if (!wp_verify_nonce($_POST['bale_cancel_nonce'] ?? '', 'bale_cancel_order_action')) {
        wc_add_notice('خطای اعتبارسنجی فرم لغو سفارش.', 'error');
        return;
    }

    $order = wc_get_order($orderId);
    if (!$order) return;

    // بررسی دسترسی خریدار
    $currentUserId = get_current_user_id();
    if ($currentUserId && $order->get_user_id() !== $currentUserId) {
        wc_add_notice('شما اجازه تغییر این سفارش را ندارید.', 'error');
        return;
    }

    $option = sanitize_text_field($_POST['cancel_reason_option'] ?? '');
    $finalReason = '';

    if ($option === 'other') {
        $otherText = trim(sanitize_textarea_field($_POST['cancel_reason_other_text'] ?? ''));
        $words = !empty($otherText) ? preg_split('/\s+/', $otherText) : [];
        if (count($words) < 3) {
            wc_add_notice('لطفاً دلیل لغو سفارش را حداقل در ۳ کلمه توضیح دهید.', 'error');
            return;
        }
        $finalReason = $otherText;
    } else {
        $finalReason = $option;
    }

    // تغییر وضعیت سفارش به لغو شده
    $order->update_status('cancelled', sprintf('درخواست لغو توسط خریدار ثبت شد. علت: %s', $finalReason));
    wc_add_notice(sprintf('سفارش #%d با موفقیت لغو گردید. علت: %s', $orderId, esc_html($finalReason)), 'notice');

    wp_safe_redirect($order->get_view_order_url());
    exit;
}
