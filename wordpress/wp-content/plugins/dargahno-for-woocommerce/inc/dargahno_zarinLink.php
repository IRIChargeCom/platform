<?php
if (!defined('ABSPATH')) exit;
add_action('plugins_loaded', 'woocommerce_gateway_ow_woo_dargahno_init_zl', 0);
function woocommerce_gateway_ow_woo_dargahno_init_zl()
{
    if (!class_exists('WC_Payment_Gateway')) return;

    class Dargahno_Gateway_Zarin_Link extends WC_Payment_Gateway
    {
        public function __construct()
        {
            $this->error_text = '';
            $this->api_url = 'https://dargahno.net/api/v2';
            $this->icon = apply_filters('woocommerce_dargahno_icon', DARGAHNO_PLUGIN_URL . '/images/logo.png');
            $this->gateway_url = 'https://pay.dargahno.net/';
            $this->id = 'dargahno2';
            $this->method_title = __('پرداخت درگاه نو', 'dargahno-for-woocommerce');
            $this->method_description = "درگاه پرداخت مستقیم با زرین پال";
            $this->has_fields = true;
            $this->supports = array(
                'products'
            );
            $this->init_form_fields();
            $this->init_settings();
            // Define user set variables.
            $this->title = $this->get_option('title');
            $this->description = $this->get_option('description');
            $this->username = get_option('dargahno_username', true);
            $this->password = get_option('dargahno_password', true);
            $this->shop_id = $this->get_option('shop_id');
            $this->transaction_fee_side = $this->get_option('transaction_fee_side');
            if ($this->list_dargah_active()) {
                $this->category = "ZarinLink";
            } else {
                $this->category = "Forwarder";
            }
            $this->success_pm = $this->get_option('success_pm');
            $this->gateway_internal = 'yes' === $this->get_option('gateway_internal', 'no');
            $this->address_optimization = 'yes' === $this->get_option('address_optimization', 'no');
            $this->iran_currency = 'yes' === $this->get_option('iran_currency', 'no');
            $this->order_item_titles = 'yes' === $this->get_option('order_item_titles', 'no');
            if (version_compare(WOOCOMMERCE_VERSION, '2.0.0', '>=')) {
                add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
            } else {
                add_action('woocommerce_update_options_payment_gateways', array($this, 'process_admin_options'));
            }
            add_action('woocommerce_receipt_' . $this->id . '', array($this, 'receipt_page'));
            add_action('woocommerce_api_' . strtolower('WC_Dargahno_Gateway_Zarin_Link') . '', array($this, 'back_from_bank'));
            add_action('woocommerce_order_details_before_order_table', array($this, 'add_actions_to_order'), 10, 2);
            if ($this->address_optimization) {
                add_filter('woocommerce_localisation_address_formats', array($this, 'address_formats'));
                add_filter('woocommerce_get_country_locale', array($this, 'country_locale'));
            }
            if ($this->iran_currency) {
                add_filter('woocommerce_currencies', array($this, 'add_IR_currency'));
                add_filter('woocommerce_currency_symbol', array($this, 'add_IR_currency_symbol'), 10, 2);
            }
        }


        private function list_dargah_active()
        {
            $zarinlink = get_option("woocommerce_dargahno2_settings", true);
            if (is_array($zarinlink) && array_key_exists('enabled', $zarinlink)) {
                $z_active = $zarinlink["enabled"];
                if ($z_active && $z_active == "yes") {
                    return true;
                } else {
                    return false;
                }
            } else {
                return false;
            }
        }

        public function receipt_page($order)
        {
            echo wp_kses($this->generate_dargahno_form($order), true);
        }

        public function process_payment($order_id)
        {
            $order = new WC_Order($order_id);
            $doseis = !empty($_POST[esc_attr($this->id) . '-card-doseis']) ? intval($_POST[esc_attr($this->id) . '-card-doseis']) : 0;
            if ($doseis > 0) {
                $this->generic_add_meta($order_id, '_doseis', $doseis);
            }
            $current_version = get_option('woocommerce_version', null);
            return array('result' => 'success', 'redirect' => $this->get_redirect_url($order));
        }

        public function get_redirect_url($order)
        {
            global $woocommerce;
            $current_version = get_option('woocommerce_version', null);
            if (version_compare($current_version, '2.2.0', '<')) { //older version
                return add_query_arg('order', $order->id, add_query_arg('key', $order->order_key, get_permalink(woocommerce_get_page_id('pay'))));
            } else if (version_compare($current_version, '2.4.0', '<')) { //older version
                return add_query_arg('order-pay', $order->id, add_query_arg('key', $order->order_key, get_permalink(woocommerce_get_page_id('pay'))));
            } else if (version_compare($current_version, '3.0.0', '<')) { //older version
                return add_query_arg('order-pay', $order->id, add_query_arg('key', $order->order_key, wc_get_page_permalink('checkout')));
            } else {
                return add_query_arg('order-pay', $order->get_id(), add_query_arg('key', $order->get_order_key(), wc_get_page_permalink('checkout')));
            }
            return add_query_arg('order-pay', $order->get_id(), add_query_arg('key', $order->get_order_key(), wc_get_page_permalink('checkout')));
        }

        private function get_api_token()
        {
            $url = sprintf('%s/auth/login', $this->api_url);
            $args = array(
                'headers' => array(
                    'Content-Type' => 'application/x-www-form-urlencoded',
                    'accept' => '*/*'
                ),
                'body' => array(
                    'username' => $this->username,
                    'password' => $this->password
                ),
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
                    $this->set_error($data->detail);
                }
            }
        }

        // Save access token and expiration time in WooCommerce session
        private function save_access_token($token_data, $expire_time, $order_id)
        {
            $order = wc_get_order($order_id);
            $order->update_meta_data('_dargahno_token_data', $token_data);
            $order->update_meta_data('_dargahno_access_token_expire_time', $expire_time);
            $order->save();
        }

        private function save_register_transaction($order_id, $register_transaction)
        {
            $order = wc_get_order($order_id);
            $order->update_meta_data('_dargahno_register_transaction', $register_transaction);
            $order->save();
        }

        // Get access token from WooCommerce session or API if expired
        private function get_access_token($order_id)
        {
            $order = wc_get_order($order_id);
            $token_data = $order->get_meta('_dargahno_token_data');
            $expire_time = $order->get_meta('_dargahno_access_token_expire_time');
            if (empty($token_data) || time() > $expire_time) {
                // Get new access token from API
                $token_data = $this->get_api_token();
                if (!$token_data) {
                    return false;
                }
                $expire_time = time() + (intval($token_data->expire_time) * 60);
                // Save new access token in WooCommerce session
                $this->save_access_token($token_data, $expire_time, $order_id);
            }
            return $token_data;
        }

        private function order_item_titles($order_id)
        {
            $order = wc_get_order($order_id);
            $titles = [];
            foreach ($order->get_items() as $item_id => $item) {
                $product = $item->get_product(); // Product object gives you access to all product data
                $titles[] = $product->get_name() . '*' . $item->get_quantity();
            }
            return implode('; ', $titles);
        }

        private function removePrefixFromPhone($phoneNumber, $prefix)
        {
            // Check if the phone number starts with the specified prefix
            if (strpos($phoneNumber, $prefix) === 0) {
                // Remove the prefix from the phone number
                $phoneNumber = substr($phoneNumber, strlen($prefix));
            }
            return $phoneNumber;
        }

        private function register_transaction($order, $token)
        {
            $mobile_num = $this->_phone_by_id($order);
            $mobile_num = sprintf("0%02d", $this->removePrefixFromPhone(sprintf("0%02d", $mobile_num), '098'));
            $dargahno_gurl = WC()->api_request_url(strtolower('WC_Dargahno_Gateway'));


            $payment_ipn = site_url('/dargahno-ipn/' . $order->get_id() . '/' . $order->get_order_key());
            $payment_data = [
                'merchent_id' => $token->user_info->merchent_id,
                'shop_id' => $this->shop_id,
                'price' => $this->iran_currency($order->get_total()),
                'description' => esc_html("Order Number {$order->get_id()}", $order->get_id(), 'dargahno-for-woocommerce'),
                'name' => sprintf("%s %s", $order->get_billing_first_name(), $order->get_billing_last_name()),
                'category' => $this->category,
                'transaction_fee_side' => $this->transaction_fee_side,
                'factor_number' => $order->get_id(),
                'agent' => 'Plugin',
                'ipn' => $payment_ipn,
                'callback_url' => add_query_arg(['wc_order' => $order->get_id(), 'key' => $order->get_order_key()], $dargahno_gurl)
            ];


            if ($mobile_num && $mobile_num != "000") {
                $mob = $mobile_num;
                $payment_data["mobile"] = $mob;
            }

            if ($order->get_billing_email()) {
                $email = $order->get_billing_email();
                $payment_data["email"] = $email;

            }

            $orders_id = get_option("order_ids_payment_dargahno", true);

            if (!$orders_id || !is_array($orders_id)) {
                $orders_id = array();
            }

            $orders_id[$order->get_id()] = [
                'date' => date("Y-m-d H:i:s"),
                'checked' => 0
            ];
            update_option("order_ids_payment_dargahno", $orders_id);


            if ($this->order_item_titles == 'yes') {
                $payment_data['description'] = $this->order_item_titles($order->get_id());
            }
            $url = sprintf('%s/transaction/register', $this->api_url);
            $args = array(
                'headers' => array(
                    'Content-Type' => 'application/json-patch+json',
                    'accept' => '*/*',
                    'Authorization' => 'Bearer ' . $token->access_token
                ),
                'body' => json_encode($payment_data),
                'timeout' => 60
            );

            update_post_meta($order->get_id(), "test_data", $payment_data);

            $response = wp_remote_post($url, $args);
            if (is_wp_error($response)) {
                return false;
            } else {
                $body = wp_remote_retrieve_body($response);
                $data = json_decode($body);
                // Handle response.
                $response_code = wp_remote_retrieve_response_code($response);
                if ($response_code === 200 or $response_code == 201) {
                    // Handle response.
                    return $data;
                } else {
                    $this->set_error($data->detail);
                }
            }
        }

        private function set_error($error_text)
        {
            $this->error_text = $error_text;
        }

        private function get_error()
        {
            return $this->error_text;
        }

        private function check_transaction($token, $authority)
        {
            //$authority = str_replace('=', '%3D', urlencode($authority));
            $url = sprintf('%s/transaction/check', $this->api_url);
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
                    $this->set_error($data->detail);
                }
            }
        }

        private function _phone_by_id($order)
        {
            $user_id = $order->get_user_id();
            // Check if user ID exists and is valid
            if (!$user_id || $user_id <= 0) {
                return $order->get_billing_phone();
            }
            // Try fetching phone from 'digits_phone'
            $phone = get_user_meta($user_id, 'digits_phone', true);
            if (empty($phone)) {
                // If 'digits_phone' is empty, try 'digits_phone_no'
                $phone = get_user_meta($user_id, 'digits_phone_no', true);
            }
            if (empty($phone)) {
                // If 'digits_phone_no' is also empty, try 'billing_phone'
                $phone = get_user_meta($user_id, 'billing_phone', true);
            }
            return !empty($phone) ? $phone : false;
        }

        public function generate_dargahno_form($order_id)
        {
            global $woocommerce;
            $order = new WC_Order($order_id);
            $get_token = $this->get_access_token($order_id);

            // ذخیره توکن
            update_post_meta($order_id, '_dargahno_access_token', $get_token);


            if (!$get_token || $this->get_error()) {

                // ذخیره خطای دریافت توکن
                $error = $this->get_error() ? $this->get_error() : __('The selected payment gateway is currently unavailable. Please use another payment gateway.', 'dargahno-for-woocommerce');
                update_post_meta($order_id, '_dargahno_token_error', $error); // ذخیره خطا


                wc_add_notice($error, 'notice');
                $order->add_order_note($error);
                if ($order->get_status() == 'pending') {  // از متد get_status() استفاده کن
                    $redirect_url = site_url('/my-account/view-order/' . $order_id);
                } else {
                    $redirect_url = $woocommerce->cart->get_checkout_url();
                }
                wp_redirect($redirect_url);
                exit(); // حتماً بعد از ریدایرکت،  exit  کن
            } else {
                $register_transaction = $order->get_meta('_dargahno_register_transaction');
                if (!$register_transaction) {
                    $register_transaction = $this->register_transaction($order, $get_token);

                    // ذخیره اطلاعات تراکنش
                    if ($register_transaction) {
                        $this->save_register_transaction($order_id, $register_transaction); // این تابع رو داری
                        update_post_meta($order_id, '_dargahno_register_transaction', $register_transaction);
                    }
                }

                if ($register_transaction) {
                    $payment_method = $order->get_meta("pay_dar_no");

                    // ذخیره متد پرداخت
                    update_post_meta($order_id, '_dargahno_payment_method', $payment_method);

                    if ($payment_method != "dargahno") {
                        //$payment_url = $register_transaction->zarin_link;
                        $payment_url = site_url('/dargahno/' . $order_id . '/' . $register_transaction->authority);
                    } else {
                        if ($this->gateway_internal) {
                            $payment_url = site_url('/dargahno/' . $order_id . '/' . $register_transaction->authority);
                        } else {
                            $authority = str_replace('=', '%3D', urlencode($register_transaction->authority));
                            $payment_url = add_query_arg(['authority' => $authority], $this->gateway_url);
                        }
                    }

                    // ذخیره لینک پرداخت
                    update_post_meta($order_id, '_dargahno_payment_url', $payment_url);

                    wp_redirect($payment_url);
                    exit();
                } else {
                    // ذخیره خطای تراکنش
                    $error = $this->get_error() ? $this->get_error() : __('The selected payment gateway is currently unavailable. Please use another payment gateway.', 'dargahno-for-woocommerce');
                    update_post_meta($order_id, '_dargahno_transaction_error', $error);


                    wc_add_notice($error, 'notice');
                    $order->add_order_note($error);
                    if ($order->get_status() == 'pending') {
                        $redirect_url = site_url('/my-account/view-order/' . $order_id);
                    } else {
                        $redirect_url = $woocommerce->cart->get_checkout_url();
                    }
                    wp_redirect($redirect_url);
                    exit();
                }
            }
        }

        public function back_from_bank()
        {
            global $woocommerce;
            $confirm_do = false;
            $key = filter_input(INPUT_GET, 'key', FILTER_SANITIZE_STRING);

            $confirm = filter_input(INPUT_GET, 'confirm', FILTER_SANITIZE_STRING);
            if (function_exists('wc_get_order_id_by_order_key') and isset($_GET['key'])) {
                $order_id = wc_get_order_id_by_order_key(sanitize_text_field(wp_unslash($key)));
            } else {
                if (isset($_GET['wc_order'])) {
                    $order_id = absint($_GET['wc_order']);
                } else {
                    wp_redirect(site_url('/'));;
                }
            }
            if (isset($_GET['confirm'])) {
                if (sanitize_title(wp_unslash($confirm)) == 'do') {
                    $confirm_do = true;
                }
            }
            $error = '';
            $order = new WC_Order($order_id);
            if ($order->get_status() !== 'completed') {
                $get_token = $this->get_access_token($order_id);
                if ($this->get_error()) {
                    $error = $this->get_error();
                } else {
                    $register_transaction = $order->get_meta('_dargahno_register_transaction');
                    if ($register_transaction->authority) {
                        $check_transaction = $this->check_transaction($get_token->access_token, $register_transaction->authority);
                        if ($this->get_error()) {
                            $error = $this->get_error();
                        } else {
                            // print_r($check_transaction); exit;
                            if ($check_transaction->status === 1) {
                                $transaction_id = $order_id;
                                $success_note = esc_html(sprintf('کد رهگیری پرداخت : %s', $transaction_id));
                                $success_notice = str_replace(['{transaction_id}', '{order_id}'], [$transaction_id, $order_id], $this->success_pm);
                                wc_add_notice($success_notice, 'success');
                                $order->add_order_note($success_note);
                                $order->add_order_note($success_note, 1);
                                $order->payment_complete($transaction_id);
                                WC()->cart->empty_cart();
                                $success_url = add_query_arg('wc_status', 'success', $this->get_return_url($order));
                                if (!$confirm_do) {
                                    wp_redirect($success_url);
                                } else {
                                    wp_send_json_success(array('message' => $success_notice));
                                    return;
                                }
                                exit;
                            } else {
                                $payment_error = __('Your transaction was not confirmed.', 'dargahno-for-woocommerce');
                                wc_add_notice($payment_error, 'notice');
                                $order->add_order_note($payment_error);
                                $redirect_url = site_url('/my-account/view-order/' . $order_id);
                                if (!$confirm_do) {
                                    wp_redirect($redirect_url);
                                } else {
                                    wp_send_json_error(array('message' => $payment_error));
                                    return;
                                }
                                exit;
                            }
                        }

                    } else {
                        $payment_error = __('This operation is not allowed', 'dargahno-for-woocommerce');
                        wc_add_notice($payment_error, 'notice');
                        $order->add_order_note($payment_error);
                        $redirect_url = site_url('/my-account/view-order/' . $order_id);
                        if (!$confirm_do) {
                            wp_redirect($redirect_url);
                        } else {
                            wp_send_json_error(array('message' => $payment_error));
                            return;
                        }
                        exit;
                    }
                }
                if ($error) {
                    wc_add_notice(__('This order has already been processed and completed.', 'dargahno-for-woocommerce'), 'notice');
                    $redirect_url = site_url('/my-account/view-order/' . $order_id);
                    if (!$confirm_do) {
                        wp_redirect($redirect_url);
                    }
                    exit;
                }
            } else {
                wc_add_notice(__('This order has already been processed and completed.', 'dargahno-for-woocommerce'), 'notice');
                $redirect_url = site_url('/my-account/view-order/' . $order_id);
                if (!$confirm_do) {
                    wp_redirect($redirect_url);
                }
                exit;
            }
        }

        public function iran_currency($Amount)
        {
            $currency = get_woocommerce_currency();
            $strToLowerCurrency = strtolower($currency);
            if (
                ($strToLowerCurrency === strtolower('IRT')) ||
                ($strToLowerCurrency === strtolower('TOMAN')) ||
                $strToLowerCurrency === strtolower('Iran TOMAN') ||
                $strToLowerCurrency === strtolower('Iranian TOMAN') ||
                $strToLowerCurrency === strtolower('Iran-TOMAN') ||
                $strToLowerCurrency === strtolower('Iranian-TOMAN') ||
                $strToLowerCurrency === strtolower('Iran_TOMAN') ||
                $strToLowerCurrency === strtolower('Iranian_TOMAN') ||
                $strToLowerCurrency === strtolower('تومان') ||
                $strToLowerCurrency === strtolower('تومان ایران')
            ) {
                $Amount *= 10;
            } else if (strtolower($currency) === strtolower('IRHT')) {
                $Amount *= 10000;
            } else if (strtolower($currency) === strtolower('IRHR')) {
                $Amount *= 1000;
            } else if (strtolower($currency) === strtolower('IRR')) {
                $Amount *= 1;
            }
            return $Amount;
        }

        public function add_IR_currency($currencies)
        {
            $currencies['IRR'] = __('ریال', 'woocommerce');
            $currencies['IRT'] = __('تومان', 'woocommerce');
            $currencies['IRHR'] = __('هزار ریال', 'woocommerce');
            $currencies['IRHT'] = __('هزار تومان', 'woocommerce');
            return $currencies;
        }

        public function add_IR_currency_symbol($currency_symbol, $currency)
        {
            switch ($currency) {
                case 'IRR':
                    $currency_symbol = 'ریال';
                    break;
                case 'IRT':
                    $currency_symbol = 'تومان';
                    break;
                case 'IRHR':
                    $currency_symbol = 'هزار ریال';
                    break;
                case 'IRHT':
                    $currency_symbol = 'هزار تومان';
                    break;
            }
            return $currency_symbol;
        }

        public function add_actions_to_order($order)
        {
            global $woocommerce;
            if ($order->get_status() !== 'completed' and !$order->is_paid()) {
                $register_transaction = $order->get_meta('_dargahno_register_transaction');
                if ($register_transaction) {
                    $dargahno_gurl = WC()->api_request_url(strtolower('WC_Dargahno_Gateway'));
                    $check_url = add_query_arg(['wc_order' => $order->get_id(), 'key' => $order->order_key], $dargahno_gurl);
                    echo '<p style="text-align: center">';
                    echo '<a href="' . esc_url($check_url) . '" class="woocommerce-button button">' . esc_html(__('Check Payment', 'dargahno-for-woocommerce')) . '</a>';
                    echo '</p>';
                }
            }
            $actions = wc_get_account_orders_actions($order); // print_r($actions);
            unset($actions['view']);
            if (!empty($actions)) {
                echo '<p style="text-align: center">';
                foreach ($actions as $key => $action) { // phpcs:ignore WordPress.WP.GlobalVariablesOverride.OverrideProhibited
                    echo '<a href="' . esc_url($action['url']) . '" class="woocommerce-button button ' . sanitize_html_class($key) . '">' . esc_html($action['name']) . '</a>    ';
                }
                echo '</p>';
            }
        }

        public function address_formats($formats)
        {
            $formats['IR'] = "{first_name} {last_name}\n{company}\n{country}\n{state}\n{city}\n{address_1}\n{address_2}\n{postcode}";
            return $formats;
        }

        public function country_locale($country)
        {
            $country['IR'] = array(
                'state' => array(
                    'priority' => 62,
                ),
                'city' => array(
                    'priority' => 63,
                ),
                'address_1' => array(
                    'priority' => 64,
                ),
                'address_2' => array(
                    'required' => true,
                    'priority' => 65,
                ),
                'postcode' => array(
                    'priority' => 68,
                )
            );
            return $country;
        }

        public function init_form_fields()
        {
            $this->form_fields = array(
                'enabled' => array(
                    'title' => __('Enable/Disable', 'woocommerce'),
                    'label' => __('Enable', 'woocommerce'),
                    'type' => 'checkbox',
                    'description' => '',
                    'default' => 'no',
                ),
                'title' => array(
                    'title' => __('Title', 'woocommerce'),
                    'type' => 'text',
                    'description' => __('Title', 'woocommerce'),
                    'default' => "درگاه مستقیم",
                    'desc_tip' => true,
                ),
                'description' => array(
                    'title' => __('Description', 'woocommerce'),
                    'type' => 'textarea',
                    'description' => __('Payment method description that the customer will see on your checkout.', 'woocommerce'),
                    'default' => "پرداخت مستقیم با زرین پال",
                    'desc_tip' => true,
                ),
                'shop_id' => array(
                    'title' => __('شناسه فروشگاه (shop id)', 'dargahno-for-woocommerce'),
                    'type' => 'text',
                    'description' => __('Shop ID', 'dargahno-for-woocommerce'),
                    'default' => '',
                    'desc_tip' => true,
                ),
                'transaction_fee_side' => array(
                    'title' => __('کسر کارمزد درگاه نو از:', 'dargahno-for-woocommerce'),
                    'type' => 'select',
                    'default' => 'Seller', // EndUser
                    'options' => array('Seller' => 'پذیرنده(شما)', 'EndUser' => 'خریدار(مشتری شما)'),
                ),
                'transaction_fee_side_zarinlink' => array(
                    'title' => __('کسر کارمزد زرین پال از: (تذکر:نیاز به تنظیم همزمان در پنل زرین پال)', 'dargahno-for-woocommerce'),
                    'type' => 'select',
                    'default' => 'Seller', // EndUser
                    'options' => array('Seller' => 'پذیرنده(شما)', 'EndUser' => 'خریدار(مشتری شما)'),

                ),
                'success_pm' => array(
                    'title' => __('متن پیام خرید موفق', 'dargahno-for-woocommerce'),
                    'type' => 'textarea',
                    'description' => __('متن پیام خرید موفق', 'dargahno-for-woocommerce'),
                    'default' => __('از سفارش شما سپاس گذاریم ، اگر از انتقال مبلغ مطمئن هستید و تا 24 ساعت سفارش تایید نشد از طریق پشتیبانی پیگیری کنید.', 'dargahno-for-woocommerce'),
                    'desc_tip' => true,
                ),
                'gateway_internal' => array(
                    'type' => 'hidden',
                    'default' => 'yes',
                    /* translators: %s: URL */
                ),
                'address_optimization' => array(
                    'title' => __('بهینه سازی آدرس مشتری', 'dargahno-for-woocommerce'),
                    'type' => 'checkbox',
                    'label' => __('با فعالسازی این گزینه جای فیلد استان و شهر در صفحه پرداخت تغییر میکند.', 'dargahno-for-woocommerce'),
                    'default' => 'no',
                    /* translators: %s: URL */

                ),
                'iran_currency' => array(
                    'title' => __('واحدهای پول ایران', 'dargahno-for-woocommerce'),
                    'type' => 'checkbox',
                    'label' => __('اگر واحد های پولی ایران(ریال و تومان) در صفحه سفارشات سایت شما نمایش داده نمیشود این گزینه را فعال کنید.(این تنظیمات معمولا به طور پیشفرض در ووکامرس فارسی فعال است.)', 'dargahno-for-woocommerce'),
                    'default' => 'no',
                    /* translators: %s: URL */
                ),


            );
        }
    }

    /**
     * Add the Gateway to WooCommerce
     **/
    function woocommerce_add_gateway_ow_woo_dargahno_gateway_zl($methods)
    {
        $methods[] = 'Dargahno_Gateway_Zarin_Link';
        return $methods;
    }

    add_filter('woocommerce_payment_gateways', 'woocommerce_add_gateway_ow_woo_dargahno_gateway_zl');
}