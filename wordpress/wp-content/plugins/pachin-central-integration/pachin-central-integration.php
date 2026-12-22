<?php
/**
 * Plugin Name: Pachin Central Integration
 * Description: یکپارچه‌سازی ووکامرس با سرویس مرکزی پچین (بهینه‌شده برای سرعت و حفظ تغییرات دستی)
 * Version: 2.6
 * Author: Ali King & Gemini
 */

if (!defined('ABSPATH')) {
    exit; // جلوگیری از دسترسی مستقیم
}

if (!class_exists('PachinCentralIntegration')) {

    class PachinCentralIntegration {

        // --- تنظیمات و آدرس‌های API ---
        const NEW_ORDER_API_URL = 'http://localhost/central_api/api/new_order.php';
        const VARIANTS_API_URL = 'http://localhost/central_api/api/variants.php';
        const TELEGRAM_BROADCAST_API_URL = 'http://localhost/central_api/api/telegram_broadcast.php';
        const PRODUCT_WEBHOOK_URL = 'http://localhost/central_api/api/webhook-product-updated.php';
        const CHANNEL_ID = 1;
        const SECRET_KEY = 'P@ch!n_U!_S3cr3t_K$y_2024';

        public function __construct() {
            /**
             * ۱. هوک‌های همگام‌سازی محصول (ارسال از وردپرس به سرور مرکزی)
             * این بخش فقط SKU و تصاویر را می‌فرستد. 
             * فیلد Name حذف شده تا عنوان‌های دستی در وردپرس با دیتای سرور مرکزی اوررایت نشوند.
             */
            add_action('save_post_product', [$this, 'sync_product_to_central'], 10, 3);
            add_action('woocommerce_update_product', [$this, 'sync_product_to_central_wrapper'], 10, 1);

            /**
             * ۲. هوک‌های همگام‌سازی سفارشات
             */
            add_action('woocommerce_checkout_order_processed', [$this, 'send_order_to_central_api'], 10, 1);
            add_action('woocommerce_order_status_changed', [$this, 'send_order_to_central_api_on_status_change'], 10, 3);

            /**
             * ۳. حذف هوک‌های کُندکننده (Optimization)
             * هوک woocommerce_get_availability حذف شد چون در هر بار لود صفحه چندین API call می‌زد.
             * حالا موجودی فقط در لحظه حساس "افزودن به سبد خرید" چک می‌شود.
             */
            add_filter('woocommerce_add_to_cart_validation', [$this, 'validate_stock_before_cart'], 10, 5);

            /**
             * ۴. قابلیت‌های جانبی (تلگرام)
             */
            add_action('add_meta_boxes', [$this, 'add_telegram_meta_box']);
            add_action('wp_ajax_pci_telegram_broadcast', [$this, 'handle_telegram_broadcast']);
        }

        /**
         * متد اصلی برای همگام‌سازی محصول
         */
        public function sync_product_to_central_wrapper($product_id) {
            $this->sync_product_to_central($product_id, null, null);
        }

        public function sync_product_to_central($post_id, $post, $update) {
            if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
            if ($post && $post->post_status === 'auto-draft') return;

            $product = wc_get_product($post_id);
            if (!$product) return;

            $this->_sync_single_product($product);

            // اگر محصول متغیر است، تمام زیرمجموعه‌ها (Variations) را هم آپدیت کن
            if ($product->is_type('variable')) {
                foreach ($product->get_children() as $child_id) {
                    $child_product = wc_get_product($child_id);
                    if ($child_product) $this->_sync_single_product($child_product);
                }
            }
        }

        /**
         * ارسال داده به سرور مرکزی
         * نکته: در این بخش فیلد 'name' عمداً حذف شده است.
         */
        private function _sync_single_product($product) {
            $sku = $product->get_sku();
            if (empty($sku)) return;

            // استخراج تصاویر
            $images = [];
            $main_image_id = $product->get_image_id();
            if ($main_image_id) {
                $url = wp_get_attachment_url($main_image_id);
                if ($url) $images[] = ['src' => $url, 'position' => 0];
            }

            // ارسال شناسه، SKU و تصاویر (فیلد name حذف شده تا عناوین دستی تغییر نکنند)
            $payload = [
                'id'        => $product->get_id(),
                'parent_id' => $product->get_parent_id(),
                'sku'       => $sku,
                'images'    => $images
            ];

            wp_remote_post(self::PRODUCT_WEBHOOK_URL, [
                'body'    => json_encode($payload),
                'headers' => ['Content-Type' => 'application/json', 'X-Pachin-Secret' => self::SECRET_KEY],
                'timeout' => 5,
                'blocking' => true,
                'sslverify' => false,
            ]);
        }

        /**
         * چک کردن موجودی زنده از API (فقط هنگام کلیک روی دکمه خرید)
         * این کار باعث لود سریع صفحات و امنیت موجودی در لحظه پرداخت می‌شود.
         */
        public function validate_stock_before_cart($passed, $product_id, $quantity, $variation_id = 0, $variations = null) {
            $target_id = $variation_id > 0 ? $variation_id : $product_id;
            // ۲. فراخوانی API برای دریافت آخرین موجودی
            // error_log("PCI Debug: Validation started for Product ID $target_id | Quant: $quantity | VarID: $variation_id");

            $product = wc_get_product($target_id);
            if (!$product) {
                // error_log("PCI Debug: Product Object NOT found for ID $target_id");
                return $passed;
            }

            $sku = $product->get_sku();
            // error_log("PCI Debug: SKU found: " . ($sku ? $sku : 'EMPTY'));

            if (!$sku) return $passed;

            // Cache check
            $transient_key = 'pci_stock_' . $sku;
            $cached_stock = get_transient($transient_key);
            
            if ($cached_stock !== false) {
                 // error_log("PCI Debug: Cache HIT for $sku. Stock: $cached_stock. Req: $quantity");
                 if ($cached_stock < $quantity) {
                    wc_add_notice("متاسفانه موجودی کافی نیست. (موجودی فعلی: $cached_stock)", 'error');
                    return false;
                 }
                 return $passed;
            }

            // error_log("PCI Debug: Cache MISS. Calling API for $sku...");
            $response = wp_remote_get(
                self::VARIANTS_API_URL . '?sku=' . rawurlencode($sku),
                [
                    'timeout'   => 6,
                    'sslverify' => false,
                    'headers'   => [
                        'Accept'    => 'application/json',
                        'X-Api-Key' => self::SECRET_KEY,
                    ],
                ]
            );
            
            // 1. Connection Error
            if (is_wp_error($response)) {
                 // error_log("PCI Debug: API Connection Error: " . $response->get_error_message());
                 wc_add_notice("خطا در برقراری ارتباط با انبار مرکزی. لطفاً با پشتیبانی تماس بگیرید. (Err: Connection)", 'error');
                 return false; 
            }

            // 2. HTTP Error (e.g. 500, 404)
            $response_code = wp_remote_retrieve_response_code($response);
            if ($response_code !== 200) {
                wc_add_notice("خطا در استعلام موجودی (Status: $response_code). لطفاً با پشتیبانی تماس بگیرید.", 'error');
                return false;
            }

            $body = json_decode(wp_remote_retrieve_body($response), true);

            // 3. Validate Response Structure
            if (empty($body) || !isset($body[0]['inventory'])) {
                 // If Central API returns 200 but empty, it means product not found there.
                 wc_add_notice("اطلاعات این محصول در انبار مرکزی یافت نشد. خرید امکان‌پذیر نیست.", 'error');
                 return false;
            }

            if (!empty($body) && isset($body[0])) {
                $row0 = $body[0];
                $wh1_raw = isset($row0['wh1_raw']) ? (int)$row0['wh1_raw'] : null;
                $wh2_raw = isset($row0['wh2_raw']) ? (int)$row0['wh2_raw'] : null;

                if (isset($row0['online_atp'])) {
                    $total_stock = max(0, (int)$row0['online_atp']);
                } else {
                    $inventory = isset($row0['inventory']) ? json_decode($row0['inventory'], true) : [];
                    $total_stock = 0;
                    $allowed_warehouses = [1, 2, 3];
                    if (is_array($inventory)) {
                        foreach ($inventory as $inv) {
                            if (!is_array($inv) || !isset($inv['warehouse_id'])) {
                                continue;
                            }
                            $wid = (int)$inv['warehouse_id'];
                            $qty = (int)($inv['quantity'] ?? 0);
                            if ($wid === 1 && $wh1_raw === null) {
                                $wh1_raw = $qty;
                            } elseif ($wid === 2 && $wh2_raw === null) {
                                $wh2_raw = $qty;
                            }
                            if (in_array($wid, $allowed_warehouses, true)) {
                                $total_stock += max(0, $qty);
                            }
                        }
                    }
                    $total_stock = max(0, (int)$total_stock);
                }

                set_transient($transient_key, $total_stock, 60);

                /**
                 * بروزرسانی مخفی موجودی محلی (Lazy Sync)
                 * موجودی ووکامرس همیشه >= 0 ذخیره می‌شود؛ مقادیر خام signed فقط در متادیتای فقط-خواندنی نگه داشته می‌شوند.
                 */
                $needs_save = ((int)$product->get_stock_quantity() !== $total_stock);
                if ($wh1_raw !== null && (string)$product->get_meta('_pachin_wh1_raw') !== (string)$wh1_raw) {
                    $product->update_meta_data('_pachin_wh1_raw', (string)$wh1_raw);
                    $needs_save = true;
                }
                if ($wh2_raw !== null && (string)$product->get_meta('_pachin_wh2_raw') !== (string)$wh2_raw) {
                    $product->update_meta_data('_pachin_wh2_raw', (string)$wh2_raw);
                    $needs_save = true;
                }

                if ($needs_save) {
                    // موقتاً هوک‌های ذخیره را بردار تا لوپ ایجاد نشود
                    remove_action('save_post_product', [$this, 'sync_product_to_central'], 10);
                    $product->set_stock_quantity($total_stock);
                    $product->save();
                    add_action('save_post_product', [$this, 'sync_product_to_central'], 10, 3);
                }

                if ($total_stock < $quantity) {
                    wc_add_notice("موجودی در انبار مرکزی تغییر کرده است. موجودی در دسترس: $total_stock", 'error');
                    return false;
                }
            }

            return $passed;
        }

        /**
         * ارسال سفارش به سرور مرکزی
         */
        public function send_order_to_central_api_on_status_change($order_id, $old_status, $new_status) {
            $this->send_order_to_central_api($order_id);
        }

        public function send_order_to_central_api($order_id) {
            $order = wc_get_order($order_id);
            if (!$order) return;

            // اگر سفارش از انبار اسنپ ارسال می‌شود، از ارسال آن به سیستم مرکزی و حسابداری جلوگیری کن
            if ($order->get_meta('_snapp_fulfilled_by_warehouse') === 'yes') {
                return;
            }

            $raw_status = strtolower(str_replace('wc-', '', (string)$order->get_status()));
            $is_snapp = ($order->get_meta('_is_snapp_order') === 'yes');
            $is_basalam = (strpos($raw_status, 'bslm-') === 0);
            $basalam_invoice_id = null;

            global $wpdb;
            $basalam_table = $wpdb->prefix . 'sync_basalam_payments';
            if (!$is_snapp && $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $basalam_table)) === $basalam_table) {
                $basalam_invoice_id = $wpdb->get_var($wpdb->prepare("SELECT invoice_id FROM {$basalam_table} WHERE order_id = %d LIMIT 1", $order->get_id()));
                if ($basalam_invoice_id) {
                    $is_basalam = true;
                }
            }

            // لایه ۱ محافظ: جلوگیری از ارسال سفارش‌های پرداخت‌نشده وب‌سایت به new_order.php (و جلوگیری از بلاک شدن ۳۰ ثانیه‌ای در checkout)
            if (!$is_snapp && !$is_basalam) {
                $already_synced = ($order->get_meta('_pachin_synced') === 'yes');
                $paid_statuses = ['processing', 'completed'];
                $cancel_statuses = ['cancelled', 'failed', 'refunded'];

                if (in_array($raw_status, $paid_statuses, true)) {
                    // مجاز: سفارش پرداخت‌شده / تاییدشده
                } elseif (in_array($raw_status, $cancel_statuses, true) && $already_synced) {
                    // مجاز: فقط اگر قبلاً به پاچین ارسال شده باشد
                } else {
                    // رد کردن pending, pending-payment, checkout-draft, on-hold و لغو سفارش‌های ارسال‌نشده
                    return;
                }
            }

            // اگر سفارش اسنپ است و تاریخ ثبت آن قبل از تاریخ شروع همگام‌سازی است، از ارسال آن به حسابداری جلوگیری کن
            if ($order->get_meta('_is_snapp_order') === 'yes') {
                $wsc_settings = get_option('wsc_settings', []);
                $start_date = isset($wsc_settings['accounting_sync_start_date']) ? trim($wsc_settings['accounting_sync_start_date']) : '';
                if (!empty($start_date)) {
                    $order_date = $order->get_date_created();
                    if ($order_date) {
                        if ($order_date->getTimestamp() < strtotime($start_date)) {
                            $order->add_order_note(__('عدم ارسال به حسابداری پچین: تاریخ ثبت سفارش قبل از تاریخ شروع همگام‌سازی انتخاب شده است.', 'woo-snappshop-connector'));
                            return;
                        }
                    }
                }
            }

            $snapp_order_number  = $order->get_meta('_snapp_order_number');
            $snapp_buyer_name    = $order->get_meta('_snapp_buyer_name');
            $snapp_delivery_type = $order->get_meta('_snapp_delivery_type');
            $wsc_vendor_code       = trim((string)$order->get_meta('_wsc_vendor_code'));
            $wsc_vendor_account_id = trim((string)$order->get_meta('_wsc_vendor_account_id'));
            $wsc_vendor_label      = trim((string)$order->get_meta('_wsc_vendor_label'));

            if (empty($snapp_buyer_name)) {
                $bFirst = $order->get_billing_first_name();
                $bLast  = $order->get_billing_last_name();
                $snapp_buyer_name = trim("{$bFirst} {$bLast}");
                if (empty($snapp_buyer_name)) {
                    $snapp_buyer_name = $order->get_formatted_billing_full_name();
                }
            }

            if (empty($snapp_order_number)) {
                if (!empty($basalam_invoice_id)) {
                    $snapp_order_number = 'باسلام: ' . $basalam_invoice_id;
                    if (empty($snapp_buyer_name)) {
                        $snapp_buyer_name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
                    }
                }
            } else {
                $snapp_order_number = 'اسنپ: ' . $snapp_order_number;
            }

            $line_items = [];
            foreach ($order->get_items() as $item) {
                $product = $item->get_product();
                $line_items[] = [
                    'sku'          => $product ? $product->get_sku() : 'no-sku',
                    'product_name' => $item->get_name(),
                    'quantity'     => $item->get_quantity(),
                    'price'        => $item->get_subtotal() / max(1, $item->get_quantity()),
                ];
            }

            $payload = [
                'id'                  => (string)$order->get_id(),
                'date_created'        => (string)current_time('timestamp'),
                'total'               => $order->get_total(),
                'current_status'      => $order->get_status(),
                'channel_id'          => self::CHANNEL_ID,
                'line_items'          => $line_items,
                'snapp_order_number'  => $snapp_order_number ?: null,
                'snapp_buyer_name'    => $snapp_buyer_name ?: null,
                'snapp_delivery_type' => $snapp_delivery_type ?: null,
                '_wsc_vendor_code'       => $wsc_vendor_code !== '' ? $wsc_vendor_code : null,
                '_wsc_vendor_account_id' => $wsc_vendor_account_id !== '' ? $wsc_vendor_account_id : null,
                '_wsc_vendor_label'      => $wsc_vendor_label !== '' ? $wsc_vendor_label : null,
                'billing' => [
                    'first_name' => $order->get_billing_first_name(),
                    'last_name'  => $order->get_billing_last_name(),
                    'phone'      => $order->get_billing_phone(),
                    'city'       => $order->get_billing_city(),
                    'state'      => $order->get_billing_state(),
                    'address_1'  => $order->get_billing_address_1(),
                    'postcode'   => $order->get_billing_postcode(),
                ],
                'shipping' => [
                    'first_name' => $order->get_shipping_first_name() ?: $order->get_billing_first_name(),
                    'last_name'  => $order->get_shipping_last_name() ?: $order->get_billing_last_name(),
                    'phone'      => $order->get_shipping_phone() ?: $order->get_billing_phone(),
                    'city'       => $order->get_shipping_city() ?: $order->get_billing_city(),
                    'state'      => $order->get_shipping_state() ?: $order->get_billing_state(),
                    'address_1'  => $order->get_shipping_address_1() ?: $order->get_billing_address_1(),
                    'postcode'   => $order->get_shipping_postcode() ?: $order->get_billing_postcode(),
                ],
            ];

            $resp = wp_remote_post(self::NEW_ORDER_API_URL, [
                'body'    => json_encode($payload),
                'headers' => ['Content-Type' => 'application/json', 'X-Pachin-Secret' => self::SECRET_KEY],
                'timeout' => 15,
                'sslverify' => false,
            ]);

            if (!is_wp_error($resp)) {
                $code = (int)wp_remote_retrieve_response_code($resp);
                if ($code >= 200 && $code < 300 && $order->get_meta('_pachin_synced') !== 'yes') {
                    $order->update_meta_data('_pachin_synced', 'yes');
                    $order->save_meta_data();
                }
            }
        }

        /**
         * بخش مدیریت تلگرام (ارسال دستی از پنل محصول)
         */
        public function add_telegram_meta_box() {
            add_meta_box('pci_tg_box', 'ارسال به تلگرام (پچین)', [$this, 'render_telegram_meta_box'], 'product', 'side', 'high');
        }

        public function render_telegram_meta_box($post) {
            wp_nonce_field('pci_tg_action', 'pci_nonce');
            echo '<button type="button" id="pci_tg_btn" class="button button-primary" style="width:100%">ارسال/بروزرسانی تلگرام</button>';
            echo '<script>
                jQuery("#pci_tg_btn").click(function(){
                    var btn = jQuery(this); btn.prop("disabled", true).text("در حال ارسال...");
                    jQuery.post(ajaxurl, {action:"pci_telegram_broadcast", product_id:'.$post->ID.', _ajax_nonce:jQuery("#pci_nonce").val()}, function(res){
                        alert(res.data.message); btn.prop("disabled", false).text("ارسال/بروزرسانی تلگرام");
                    });
                });
            </script>';
        }

        public function handle_telegram_broadcast() {
            check_ajax_referer('pci_tg_action', '_ajax_nonce');
            $product = wc_get_product($_POST['product_id']);
            $sku = $product ? $product->get_sku() : '';
            
            if (!$sku && $product->is_type('variable')) {
                $child = wc_get_product(current($product->get_children()));
                if ($child) $sku = $child->get_sku();
            }

            if (!$sku) wp_send_json_error(['message' => 'محصول SKU ندارد!']);

            $res = wp_remote_post(self::TELEGRAM_BROADCAST_API_URL, [
                'body' => json_encode(['sku' => $sku, 'force_resend' => true]),
                'headers' => ['Content-Type' => 'application/json', 'X-Api-Key' => self::SECRET_KEY],
                'timeout' => 60, 'sslverify' => false
            ]);

            wp_send_json_success(['message' => 'درخواست به سرور تلگرام ارسال شد.']);
        }
    }

    new PachinCentralIntegration();
}