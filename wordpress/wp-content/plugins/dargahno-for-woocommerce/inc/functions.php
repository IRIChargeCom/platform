<?php
if (!defined('ABSPATH')) exit;


$ip_address = $_SERVER['REMOTE_ADDR'];
if ("5.122.203.171" == $ip_address) {
    //add_action('init', 'show_order_id_on_checkout');
}
function show_order_id_on_checkout()
{
    $order_id = 1428;
    if ($order_id) {
// 1. ذخیره توکن دسترسی دریافتی از درگاه پرداخت
        $token = get_post_meta($order_id, '_dargahno_access_token', true);


// 2. ذخیره خطای احتمالی در هنگام دریافت توکن از درگاه پرداخت
        $token_error = get_post_meta($order_id, '_dargahno_token_error', true);


// 3. ذخیره اطلاعات تراکنش ثبت‌شده (احتمالاً از تابع register_transaction برمی‌گردد
        $transaction_data = get_post_meta($order_id, '_dargahno_register_transaction', true);


// 4. ذخیره روش پرداخت
        $payment_method = get_post_meta($order_id, '_dargahno_payment_method', true);


// 5. ذخیره URL صفحه پرداخت در درگاه
        $payment_url = get_post_meta($order_id, '_dargahno_payment_url', true);


// 6. ذخیره خطای احتمالی در هنگام ثبت تراکنش یا ایجاد لینک پرداخت
        $transaction_error = get_post_meta($order_id, '_dargahno_transaction_error', true);

// 7. ذحیره توکن
        $check_token = get_post_meta($order_id, 'check_token', true);

// 8. ذخیره خطا
        $check_error = get_post_meta($order_id, 'check_error', true);


        $data = get_post_meta($order_id, "test_data", true);
        echo "
<pre dir='ltr'>";
        print_r($data);
        echo "</pre>";
    }


    exit();
}


add_action("admin_footer", "scripts_custom_for_dargahno", 9999999999);

function scripts_custom_for_dargahno()
{
    ?>
    <script>

        jQuery(document).ready(function ($) {
            $("#pw_pw_gateways_checkout").remove();
        });
    </script>

    <?php
}


// اضافه کردن فیلد به صفحه تسویه حساب
add_action('woocommerce_after_checkout_billing_form', 'add_unique_id_field_to_checkout');
function add_unique_id_field_to_checkout($checkout)
{

    // تولید رشته 32 رقمی یونیک
    $unique_id = wp_generate_password(32, false);

    echo '<div id="unique_id_hidden_field">';
    woocommerce_form_field('unique_id', array(
        'type' => 'hidden',
        'class' => array('input-hidden'),
        'label' => __('شناسه یونیک'),
        'placeholder' => __('شناسه یونیک'),
        'default' => $unique_id,
    ), $checkout->get_value('unique_id'));
    echo '</div>';


    echo wp_nonce_field('my_action', 'my_nonce_field');


}

// ذخیره فیلد در جدول meta پست سفارش
add_action('woocommerce_checkout_update_order_meta', 'save_unique_id_field_to_order_meta');
function save_unique_id_field_to_order_meta($order_id)
{
    $nonce = filter_input(INPUT_POST, 'my_nonce_field', FILTER_SANITIZE_STRING);

    if (!empty($nonce) && wp_verify_nonce($nonce, 'my_action') && !empty($_POST['unique_id'])) {
        update_post_meta($order_id, '_unique_id', sanitize_text_field(wp_unslash($_POST['unique_id'])));
    }
}


add_filter('woocommerce_checkout_fields', 'remove_default_payment_method_checked');

function remove_default_payment_method_checked($fields)
{

    if (isset($fields['payment']['payment_method'])) {
        foreach ($fields['payment']['payment_method']['options'] as $key => $value) {
            $fields['payment']['payment_method']['options'][$key] = str_replace(' checked="checked"', '', $value);
        }
    }
    return $fields;
}

add_action('wp_ajax_update_payment_method', 'update_payment_method_callback');
add_action('wp_ajax_nopriv_update_payment_method', 'update_payment_method_callback');
function update_payment_method_callback()
{
    check_ajax_referer('update_payment_method_nonce', 'security');

    $order_id = filter_input(INPUT_POST, 'order_id', FILTER_SANITIZE_NUMBER_INT);
    $payment_method = filter_input(INPUT_POST, 'payment_method', FILTER_SANITIZE_STRING);

    $order = wc_get_order($order_id);
    if (!$order) {
        wp_send_json_error(array('message' => __('Order not found.', 'textdomain')));
        wp_die();
    }

    $order->update_meta_data('pay_dar_no', $payment_method);
    $order->save();

    wp_send_json_success(array('message' => __('Payment method updated.', 'textdomain')));
    wp_die();
}

add_action('woocommerce_review_order_before_payment', 'add_update_payment_method_script');

function add_update_payment_method_script()
{
    // دریافت order_id
    $order_id = WC()->session->get('order_awaiting_payment');
    $order = wc_get_order($order_id);
    ?>
    <script type="text/javascript">
        jQuery(document).ready(function ($) {
        <?php if ($order): ?>
            lsetInterval(function () {
                let paymentMethod = '<?php echo esc_js($order->get_meta("pay_dar_no")); ?>';
                if (paymentMethod) {
                    $('input[name="payment_method"][value="' + paymentMethod + '"]').prop('checked', true);
                }
            }, 1200)
            <?php endif; ?>
        });


        jQuery(function ($) {
            $(document.body).on('change', 'input[name="payment_method"]', function () {
                $('body').trigger('update_checkout');

                // بررسی وجود order_id در سمت جاوا اسکریپت
        <?php if ($order_id) : ?>
                let order_id = <?php echo esc_js($order_id) ?>;
                let payment_method = $(this).val();
                let security = '<?php echo esc_js(wp_create_nonce('update_payment_method_nonce')); ?>';

                $.ajax({
                    type: 'POST',
                    url: '<?php echo esc_url(admin_url('admin-ajax.php')); ?>',
                    data: {
                        action: 'update_payment_method',
                        order_id: order_id,
                        payment_method: payment_method,
                        security: security
                    },
                    success: function (response) {
                        console.log(response);
                    },
                    error: function (response) {
                        console.log(response);
                    }
                });
                <?php endif; ?>
        });
    });
    </script>
    <?php
}


function custom_update_order_status($order_id)
{
    $order = wc_get_order($order_id);
    if ($order) {
        $order->update_status('processing', 'Order status updated to processing.');
        WC()->cart->empty_cart();
        return 'Order status updated and cart emptied.';
    } else {
        return 'Order not found.';
    }
}

function encodeNumber($number)
{
    return base64_encode((string)$number);
}


function decodeString($encodedString)
{
    return (int)base64_decode($encodedString);
}

function encodeEmail($email)
{
    return base64_encode($email);
}

function decodeEmail($encodedEmail)
{
    return base64_decode($encodedEmail);
}

function get_number_from_url()
{
    $current_url = home_url(add_query_arg(null));
    if (preg_match('/\/dargahno\/(\d+)\//', $current_url, $matches)) {
        return $matches[1];
    }
    return null;

}

function get_order_details($order_id)
{
    // بررسی وجود سفارش
    $order = wc_get_order($order_id);

    if (!$order) {
        return 'سفارش یافت نشد.';
    }

    // دریافت اطلاعات سفارش
    $payment_status = $order->get_status(); // وضعیت پرداخت
    $total_amount = $order->get_total(); // مبلغ کل سفارش
    $billing_name = $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(); // نام و نام خانوادگی
    $billing_email = $order->get_billing_email(); // ایمیل مشتری
    $billing_phone = $order->get_billing_phone(); // شماره تماس مشتری

    // محصولات خریداری شده
    $items = $order->get_items();
    $products = [];
    foreach ($items as $item) {
        $product_name = $item->get_name(); // نام محصول
        $products[] = $product_name;
    }

    // خروجی اطلاعات
    return [
        'payment_status' => $payment_status,
        'total_amount' => $total_amount,
        'billing_name' => $billing_name,
        'billing_email' => $billing_email,
        'billing_phone' => $billing_phone,
        'products' => $products,
    ];
}


add_shortcode("order-dargahno", "order_dargahno");
function order_dargahno()
{
    if (isset($_GET["order_key"]) && !empty($_GET["order_key"]) && isset($_GET["unique_key"]) && !empty($_GET["unique_key"])):
        $order_key = filter_input(INPUT_GET, 'order_key', FILTER_SANITIZE_STRING);
        $order_id = decodeString($order_key);
        $email_user = filter_input(INPUT_GET, 'unique_key', FILTER_SANITIZE_EMAIL);
        $order = get_order_details($order_id);
        $order_2 = wc_get_order($order_id);
        $order_date = $order_2->get_date_created()->date('Y-m-d H:i:s');

        if ($email_user == get_post_meta($order_id, "_unique_id", true)):
            custom_update_order_status($order_id);

            include DARGAHNO_TEMPLATE_PATH . "thankyou.php";

        else: ?>
            <p>
                این سفارش متعلق به شما نمی باشد
            </p>
        <?php endif; ?>
    <?php else:
        echo "شماره سفارش اشتباه است.";
    endif;
}


add_action('wp_ajax_dargahno_check_order_status', 'dargahno_check_order_status');
add_action('wp_ajax_nopriv_dargahno_check_order_status', 'dargahno_check_order_status'); // If you want non-logged-in users to access it
function dargahno_check_order_status()
{
    $by_api = false;
    // Check if order ID is provided in the AJAX request
    if (isset($_POST['order_id'])) {
        $order_id = intval($_POST['order_id']);
        if (isset($_POST['by_api'])) {
            $by_api = filter_input(INPUT_POST, 'by_api', FILTER_SANITIZE_STRING);
        }
        $order = wc_get_order($order_id);
        // Check if the order exists and if the payment is complete
        if ($order && $order->is_paid()) {
            // If payment is complete, return true
            WC()->cart->empty_cart();
            echo 'true';
        } else {
            if ($order and $by_api) {
                dargahno_check_sucess_status($order);
            } else {
                // If payment is not complete or order doesn't exist, return false
                echo 'false';
            }

        }
    }

    // Always remember to exit
    wp_die();
}

function dargahno_check_sucess_status($order)
{
    $order_id = $order->get_id();
    $register_transaction = $order->get_meta('_dargahno_register_transaction');
    if (!$register_transaction) {
        echo 'false';
        exit;
    }
    if ($register_transaction->authority) {
        $dargahno = get_option('woocommerce_dargahno_settings');
        $api_token = dargahno_get_access_token($order_id);
        if ($api_token->access_token) {
            $check_transaction = dargahno_check_transaction($api_token->access_token, $register_transaction->authority);
            if ($check_transaction) {
                if ($check_transaction->status === 1) {
                    $success_note = esc_html(sprintf('کد رهگیری پرداخت : %s', $order_id));
                    //$success_notice = str_replace(['{order_id}', '{order_id}'], [$order_id, $order_id], $dargahno['success_pm']);
                    // wc_add_notice($success_notice, 'success');
                    $order->add_order_note($success_note);
                    $order->add_order_note($success_note, 1);
                    $order->payment_complete($order_id);
                    echo 'true';
                } else {
                    echo 'false';
                }
            } else {
                echo 'false';
            }
        } else {
            echo 'false';
        }
    } else {
        echo 'false';
    }
}

function dargahno_get_access_token($order_id)
{
    $order = wc_get_order($order_id);
    $token_data = $order->get_meta('_dargahno_token_data');
    $expire_time = $order->get_meta('_dargahno_access_token_expire_time');
    if (empty($token_data) || time() > $expire_time) {
        // Get new access token from API
        $token_data = dargahno_api_token();
        if (!$token_data) {
            return false;
        }
        $expire_time = time() + (intval($token_data->expire_time) * 60);
        // Save new access token in WooCommerce session
        $order->update_meta_data('_dargahno_token_data', $token_data);
        $order->update_meta_data('_dargahno_access_token_expire_time', $expire_time);
        $order->save();
    }
    return $token_data;
}

function dargahno_check_transaction($token, $authority)
{
    $api_url = 'https://dargahno.net/api/v2';
    $url = sprintf('%s/transaction/check', $api_url);
    $body = array('authority' => $authority);
    $args = array(
        'headers' => array(
            'Content-Type' => 'application/json-patch+json',
            'accept' => '*/*',
            'Authorization' => 'Bearer ' . $token
        ),
        'body' => json_encode($body),
        'timeout' => 60
    );
    $response = wp_remote_post($url, $args);
    if (is_wp_error($response)) {
        // Handle error.
        return false;
    } else {
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body);
        $response_code = wp_remote_retrieve_response_code($response);
        if ($response_code === 200) {
            // Handle response.
            return $data;
        } else {
            // print_r($data);
            // echo wp_kses_data($data->detail); exit;
        }
    }
}

function dargahno_add_spaces_every_4_chars($string)
{
    // Remove any existing spaces from the string
    $string = str_replace(' ', '', $string);

    // Add spaces every 4 characters
    $spaced_string = chunk_split($string, 4, '&nbsp;&nbsp;');

    // Trim any trailing space added by chunk_split
    $spaced_string = rtrim($spaced_string);

    return $spaced_string;
}

function dargahno_pay_rewrite_rule()
{
    add_rewrite_rule('^dargahno/([^/]+)/([^/]+)/?', 'index.php?order-id=$matches[1]&dargahno-token=$matches[2]', 'top');
    add_rewrite_rule('^dargahno-ipn/([^/]+)/([^/]+)/?', 'index.php?order-id=$matches[1]&dargahno-order-key=$matches[2]', 'top');
}

add_action('init', 'dargahno_pay_rewrite_rule');
function dargahno_pay_query_vars($query_vars)
{
    $query_vars[] = 'order-id';
    $query_vars[] = 'dargahno-order-key';
    $query_vars[] = 'dargahno-token';
    return $query_vars;
}

add_filter('query_vars', 'dargahno_pay_query_vars');
add_filter('template_include', 'dargahno_pay_plugin_templates', 999);
function dargahno_pay_plugin_templates($template)
{
    if (get_query_var('order-id') && get_query_var('dargahno-order-key')) {
        if (function_exists('wc_get_order_id_by_order_key') and get_query_var('dargahno-order-key')) {
            $order_id = wc_get_order_id_by_order_key(sanitize_text_field(get_query_var('dargahno-order-key')));
        } elseif (get_query_var('order-id')) {
            $order_id = absint(get_query_var('order-id'));
        }
        if ($order_id) {
            $order = new WC_Order($order_id);
            dargahno_check_sucess_status($order);
        }
        return;
    }
    if (get_query_var('dargahno-token') && file_exists(DARGAHNO_TEMPLATE_PATH . "/dargahno.php")) {
        $template = DARGAHNO_TEMPLATE_PATH . "/dargahno.php";
    }
    return $template;
}

function dargahno_status($status)
{
    switch ($status) {
        case 1:
            return 'پرداخت شده';
            break;

        default:
            return 'پرداخت نشده';
            break;
    }
}

function dargahno_convert_numbers($text)
{
    $old_numbers = range(0, 9);
    $new_numbers = array('۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹');
    $text = str_replace($old_numbers, $new_numbers, $text);
    return $text;
}


function dargahno_check_sucess_status_sm()
{
    if (empty($_GET["post_type"]) || $_GET["post_type"] !== "shop_order") {
        return;
    }

    $orders_id = get_option("order_ids_payment_dargahno", array());
    if (empty($orders_id)) {
        return;
    }

    foreach ($orders_id as $order_id => $date) {
        if ($date["checked"] >= 120) {
            continue;
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            error_log("Order with ID $order_id not found.");
            continue;
        }

        $register_transaction = $order->get_meta('_dargahno_register_transaction');
        if (!$register_transaction || !$register_transaction->authority) {
            continue;
        }

        $dargahno = get_option('woocommerce_dargahno_settings');
        $api_token = dargahno_get_access_token($order_id);

        if (!$api_token || !$api_token->access_token) {
            continue;
        }

        $check_transaction = dargahno_check_transaction($api_token->access_token, $register_transaction->authority);
        if (!$check_transaction) {
            continue;
        }

        if ($check_transaction->status === 1) {
            $success_note = esc_html(sprintf('کد رهگیری پرداخت : %s', $order_id));
            $order->add_order_note($success_note);
            $order->add_order_note($success_note, 1);
            $order->payment_complete($order_id);

            unset($orders_id[$order_id]);
            update_option("order_ids_payment_dargahno", $orders_id);
            return "true";
        }

        $orders_id[$order_id]["checked"]++;
        update_option("order_ids_payment_dargahno", $orders_id);
        return 'false';
    }
}

//add_action("admin_init", "dargahno_check_sucess_status_sm");

function dargahno_daily_check()
{
    $orders_id = get_option("order_ids_payment_dargahno", true);
    if (count($orders_id) > 0) {
        foreach ($orders_id as $order_id => $date) {

            // تبدیل تاریخ ذخیره شده به timestamp
            $date_timestamp = strtotime($date["date"]);

            // محاسبه timestamp 24 ساعت قبل
            $yesterday_timestamp = strtotime('-1 day');

            // بررسی اینکه آیا تاریخ ذخیره شده بیشتر از 24 ساعت گذشته است یا خیر
            if ($date_timestamp < $yesterday_timestamp) {
                unset($orders_id["$order_id"]);
                update_option("order_ids_payment_dargahno", $orders_id);
            }
        }
    }
}

if (!wp_next_scheduled('dargahno_daily_check')) {
    wp_schedule_event(time(), 'daily', 'dargahno_daily_check');
}


function my_plugin_redirect()
{
    if (get_option('dargahno_plugin_activated', false)) {
        delete_option('dargahno_plugin_activated');
        wp_redirect(admin_url('admin.php?page=dargahno-plugin-welcome'));
        exit;
    }
}

add_action('admin_init', 'my_plugin_redirect');


function my_plugin_welcome_page()
{
    ?>
    <div class="wrap dargahno__welcome">
        <style>
            @font-face {
                font-family: Shabnam;
                src: url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam.eot');
                src: url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam.eot?#iefix') format('embedded-opentype'),
                url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam.woff2') format('woff2'),
                url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam.woff') format('woff'),
                url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam.ttf') format('truetype');
                font-weight: normal;
            }

            @font-face {
                font-family: Shabnam;
                src: url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam-Bold.eot');
                src: url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam-Bold.eot?#iefix') format('embedded-opentype'),
                url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam-Bold.woff2') format('woff2'),
                url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam-Bold.woff') format('woff'),
                url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam-Bold.ttf') format('truetype');
                font-weight: bold;
            }

            @font-face {
                font-family: Shabnam;
                src: url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam-Thin.eot');
                src: url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam-Thin.eot?#iefix') format('embedded-opentype'),
                url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam-Thin.woff2') format('woff2'),
                url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam-Thin.woff') format('woff'),
                url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam-Thin.ttf') format('truetype');
                font-weight: 100;
            }

            @font-face {
                font-family: Shabnam;
                src: url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam-Light.eot');
                src: url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam-Light.eot?#iefix') format('embedded-opentype'),
                url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam-Light.woff2') format('woff2'),
                url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam-Light.woff') format('woff'),
                url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam-Light.ttf') format('truetype');
                font-weight: 300;
            }

            @font-face {
                font-family: Shabnam;
                src: url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam-Medium.eot');
                src: url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam-Medium.eot?#iefix') format('embedded-opentype'),
                url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam-Medium.woff2') format('woff2'),
                url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam-Medium.woff') format('woff'),
                url('<?php echo DARGAHNO_PLUGIN_URL ; ?>/assets/fonts/Shabnam-Medium.ttf') format('truetype');
                font-weight: 500;
            }

            .dargahno__welcome {
                font-family: Shabnam !important;
            }

            .dargahno__welcome h2, .dargahno__welcome h3 {
                font-family: Shabnam !important;
                font-weight: 700;
            }
        </style>
        <h1>خوش آمدید به افزونه درگاه نو!

            <a class="e-button e-button"
               href="<?php echo admin_url("/admin.php?page=wc-settings&tab=checkout"); ?>">رفتن
                به تنظیمات درگاه پرداخت</a>
        </h1>
        <h2>
            به جمع هزاران پذیرنده درگاه نو خوش آمدید🎉
        </h2>
        <p style="font-size: 16px;">
            ما راه حل های خلاقانه برای مشکلات شما ارائه میدهیم،
            با این پلاگین میتوانید مشکل پرداخت آنلاین سایت فروشگاهی خودتون رو بدون نیاز به اینماد و کد مالیاتی حل
            کنید.🤝
        </p>
        <h3>لطفاً قبل از هر اقدامی توضیحات این صفحه را به دقت بخوانید🙏</h3>
        <ul>
            <li> 1)قبل از شروع، در هر مرحله ای میتوانید برای راهنمایی از طریق تلگرام یا پیامرسان بله به آیدی
                پشتیبانی ما پیام
                دهید.
                <br><br>
                پیام به ما در تلگرام:
                <br>
                <a href="https://telegram.me/Dargahnoadmin">https://telegram.me/Dargahnoadmin</a>
                <br><br>
                پیام به ما در پیامرسان بله:
                <br>

                <a href="https://ble.ir/Dargahnoadmin">https://ble.ir/Dargahnoadmin</a>
                <br><br>
                آدرس کانال ما در تلگرام:
                <br>

                <a href="https://t.me/dargahno">https://t.me/dargahno</a>
                <br><br>
                آدرس کانال ما در بله:
                <br>
                <a href="https://ble.ir/Dargahno">https://ble.ir/Dargahno</a>
                <br><br>
            </li>
            <li>
                2)برای استفاده از پلاگین لازم است در پنل "درگاه‌نو" ثبت نام کنید و سپس نام کاربری(همان شماره موبایل)
                و رمز
                پنل(که موقع ثبت نام تعریف میکنید) به همراه شناسه فروشگاه(shop_id) را در تنظیمات پلاگین وارد کنید.
                اگر قبلاً در درگاه نو ثبت نام نکرده اید ابتدا از طریق این لینک در پنل درگاه نو ثبت نام کنید:
                <br>
                <a href="https://panel.dargahno.net/auth/register">https://panel.dargahno.net/auth/register</a>
                <br>
                بعد از ثبت نام به قسمت فروشگاه رفته و افزودن فروشگاه را بزنید و بعد بسته 50 تراکنش رایگان را فعال
                کنید.
                کارمزد از خریدار(پرداخت کننده) کسر شود و کارمزد برای شما رایگان باشد.
                <br><br>
            </li>
            <li>
                3)در این پلاگین در حال حاضر 2 درگاه وجود دارد، شما میتوانید همزمان هر دو یا یکی از آنها را فعال
                کنید. ویدیو
                زیر نحوه فعالسازی و تنظیمات درگاه را نشان میدهد:
                <br>
                <video style="width: 65%;overflow: hidden;margin: 32px auto;display: block;border-radius: 16px;background: #fff;border: 3px solid #fff;"
                       controls>
                    <source src="https://dargahno.com/dl/dargahno-plugin-config.mp4" type="video/mp4">
                </video>
            </li>
            <li>
                4) کارمزد هر تراکنش 1000 (هزار) تومان مبلغ ثابت به ازای هر تراکنش موفق است که شما میتوانید تنظیم
                کنید این کارمزد از خریدار(پرداخت کننده) کسر شود و کارمزد برای شما رایگان
            </li>
        </ul>

    </div>
    <?php
}

function dargahno_settings_page()
{
    ?>
    <div class="wrap">
        <h2>تنظیمات درگاه نو</h2>
        <form method="post" action="options.php">
            <?php
            settings_fields('dargahno-settings-group');
            do_settings_sections('dargahno-settings');
            ?>
            <table class="form-table">
                <tr valign="top">
                    <th scope="row">یوزرنیم</th>
                    <td>
                        <input type="text" name="dargahno_username" id="dargahno_username"
                               value="<?php echo esc_attr(get_option('dargahno_username')); ?>"/>
                        <label for="dargahno_username"></label>
                    </td>
                </tr>

                <tr valign="top">
                    <th scope="row">پسوورد</th>
                    <td>
                        <input type="text" name="dargahno_password" id="dargahno_password"
                               value="<?php echo esc_attr(get_option('dargahno_password')); ?>"/>
                        <label for="dargahno_password"></label>
                    </td>
                </tr>


                <tr valign="top">
                    <th scope="row">تنظیمات درگاه</th>
                    <td>
                        <input type="checkbox" name="dargahno_zarinpal_enabled" id="dargahno_zarinpal_enabled"
                               value="1" <?php checked(1, get_option('dargahno_zarinpal_enabled'), true); ?> />
                        <label for="dargahno_zarinpal_enabled">در صورت فعال بودن مبالغ بیش از 10 میلیون ،
                            درگاه زرین پال فقط فعال مییاشد و درگاه کارت به کارت غیر فعال میشود</label>
                    </td>
                </tr>

                <tr valign="top">
                    <th scope="row">تخفیف کارت به کارت</th>
                    <td>
                        <input type="checkbox" name="dargahno_card_discount_enabled"
                               id="dargahno_card_discount_enabled"
                               value="1" <?php checked(1, get_option('dargahno_card_discount_enabled'), true); ?> />
                        <label for="dargahno_card_discount_enabled">در صورت فعال بودن روی درگاه کارت به کارت تخفیف
                            قرار
                            میگیرد ( در صورت فعالسازی به تنظیمات درگاه رفته و در متن توضیحات به کاربر اطلاع دهید
                            )</label>
                    </td>
                </tr>

                <tr valign="top">
                    <th scope="row">نوع تخفیف</th>
                    <td>
                        <select name="dargahno_discount_type" id="dargahno_discount_type">
                            <option value="percentage" <?php selected(get_option('dargahno_discount_type'), 'percentage'); ?>>
                                درصد
                            </option>
                            <option value="fixed" <?php selected(get_option('dargahno_discount_type'), 'fixed'); ?>>
                                مبلغ
                                ثابت
                            </option>
                        </select>
                    </td>
                </tr>

                <tr valign="top">
                    <th scope="row">مبلغ تخفیف</th>
                    <td>
                        <input type="number" name="dargahno_discount_amount" id="dargahno_discount_amount"
                               value="<?php echo esc_attr(get_option('dargahno_discount_amount')); ?>"/>
                        <span class="description">
              <?php
              if (get_option('dargahno_discount_type') == 'percentage') {
                  echo 'درصد تخفیف را وارد کنید (مثلاً 10 برای 10٪)';
              } else {
                  echo 'مبلغ تخفیف را به ریال وارد کنید (مثلاً 10000)';
              }
              ?>
            </span>
                    </td>
                </tr>
            </table>
            <?php submit_button(); ?>
        </form>
    </div>
    <?php
}

function dargahno_register_settings()
{
    register_setting('dargahno-settings-group', 'dargahno_username');
    register_setting('dargahno-settings-group', 'dargahno_password');
    register_setting('dargahno-settings-group', 'dargahno_shopID');

    register_setting('dargahno-settings-group', 'dargahno_zarinpal_enabled');
    register_setting('dargahno-settings-group', 'dargahno_card_discount_enabled');
    register_setting('dargahno-settings-group', 'dargahno_discount_type');
    register_setting('dargahno-settings-group', 'dargahno_discount_amount');
}

add_action('admin_init', 'dargahno_register_settings');


add_action('woocommerce_init', 'hide_dargahno_gateway_init');

function hide_dargahno_gateway_init()
{
    add_filter('woocommerce_available_payment_gateways', 'hide_dargahno_gateway');
}

function hide_dargahno_gateway($available_gateways)
{

    $dargahno_zarinpal_enabled = get_option('dargahno_zarinpal_enabled');

    // بررسی کنید که آیا WC()->cart یک شیء است یا خیر
    if (is_object(WC()->cart)) {
        $cart_total = WC()->cart->total;

        if ($dargahno_zarinpal_enabled && $cart_total > 10000000) {
            unset($available_gateways['dargahno']);
        }
    }

    return $available_gateways;
}


add_action('wp_ajax_track_order', 'track_order_callback');
add_action('wp_ajax_nopriv_track_order', 'track_order_callback');

function track_order_callback()
{
    if (isset($_POST['order_id'])) {
        $order_id = sanitize_text_field($_POST['order_id']);
        $order = wc_get_order($order_id);
        if ($order) {
            $register_transaction = $order->get_meta('_dargahno_register_transaction');
            if (!$register_transaction) {
                return 'false';
            }
            if ($register_transaction->authority) {
                $dargahno = get_option('woocommerce_dargahno_settings');
                $api_token = dargahno_get_access_token($order_id);
                if ($api_token->access_token) {
                    $check_transaction = dargahno_check_transaction($api_token->access_token, $register_transaction->authority);
                    if ($check_transaction) {
                        if ($check_transaction->status === 1) {
                            $success_note = esc_html(sprintf('کد رهگیری پرداخت : %s', $order_id));
                            //$success_notice = str_replace(['{order_id}', '{order_id}'], [$order_id, $order_id], $dargahno['success_pm']);
                            // wc_add_notice($success_notice, 'success');
                            $order->add_order_note($success_note);
                            $order->add_order_note($success_note, 1);
                            $order->payment_complete($order_id);
                            return "true";
                        }
                    } else {
                        return 'false';
                    }
                } else {
                    return 'false';
                }
            } else {
                return 'false';
            }
        } else {
            wp_send_json_error('سفارشی یافت نشد !');
        }
    } else {
        wp_send_json_error('شناسه سفارش پیدا نشد');
    }

    wp_die();
}

add_shortcode("Order-tracking", "Order_tracking");

function Order_tracking()
{

    include DARGAHNO_TEMPLATE_PATH . "Order-tracking.php";
}


function check_pending_orders()
{
    $orders_id = get_option("order_ids_payment_dargahno", array());
    if (empty($orders_id)) {
        return;
    }
    foreach ($orders_id as $order_id => $date) {
        if ($date["checked"] >= 120) {
            unset($orders_id[$order_id]);
            continue;
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            error_log("Order with ID $order_id not found.");
            continue;
        }

        $register_transaction = $order->get_meta('_dargahno_register_transaction');
        if (!$register_transaction || !$register_transaction->authority) {
            continue;
        }

        $dargahno = get_option('woocommerce_dargahno_settings');
        $api_token = dargahno_get_access_token($order_id);

        if (!$api_token || !$api_token->access_token) {
            continue;
        }

        $check_transaction = dargahno_check_transaction($api_token->access_token, $register_transaction->authority);
        if (!$check_transaction) {
            continue;
        }

        if ($check_transaction->status === 1) {
            $success_note = esc_html(sprintf('کد رهگیری پرداخت : %s', $order_id));
            $order->add_order_note($success_note);
            $order->add_order_note($success_note, 1);
            $order->payment_complete($order_id);

            unset($orders_id[$order_id]);
            update_option("order_ids_payment_dargahno", $orders_id);
            return "true";
        }

        $orders_id[$order_id]["checked"]++;
        update_option("order_ids_payment_dargahno", $orders_id);
        return 'false';
    }
}

add_action('check_pending_orders_event', 'check_pending_orders');