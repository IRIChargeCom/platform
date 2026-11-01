<?php

require_once('PASAZHAPIPasazhProduct.php');
/*
Plugin Name: Pasazh
Plugin URI: https://epasazh.com
Description: Using this plugin, you can connect your store to Pasazh. Just activate it, then go to your admin panel on the Pasazh website and complete the remaining steps to establish the connection.
Version: 1.22
Author: aliparsa
Author URI: https://profiles.wordpress.org/aliparsa/
License: GPL2
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Domain Path: /languages
Text Domain: Pasazh
*/

const PASAZHAPI_papi_version = "1.22";
add_action('rest_api_init', function () {
    register_rest_route('papi', '/products', array(
        'methods' => 'GET',
        'callback' => 'PASAZHAPI_products',
        'permission_callback' => '__return_true'
    ));
});
add_action('rest_api_init', function () {
    register_rest_route('papi', '/products/count', array(
        'methods' => 'GET',
        'callback' => 'PASAZHAPI_products_count',
        'permission_callback' => '__return_true'
    ));
});
add_action('rest_api_init', function () {
    register_rest_route('papi', '/info', array(
        'methods' => 'GET',
        'callback' => 'PASAZHAPI_info',
        'permission_callback' => '__return_true'
    ));
});
add_action('deleted_post', 'PASAZHAPI_delete_product');
add_action('save_post', 'PASAZHAPI_sync_product');
add_action('woocommerce_payment_complete', 'handle_payment_complete');
add_action('woocommerce_order_status_changed', 'handle_order_status_changed', 10, 4);

add_action('admin_menu', 'PASAZHAPI_register_admin_menu');
add_action('admin_enqueue_scripts', 'PASAZHAPI_enqueue_resync_assets');
add_action('wp_ajax_pasazh_resync_batch', 'PASAZHAPI_ajax_resync_batch');
add_action('wp_ajax_pasazh_test_webhook', 'PASAZHAPI_ajax_test_webhook');

const BASE_WEBHOOK_URL = "https://epasazh.com/api/webhooks/woocommerce";

//region api functions

function handle_order_status_changed($order_id, $old_status, $new_status, $order) {
    if ($new_status === 'cancelled') {
        foreach ($order->get_items() as $item) {
            $product_id = $item->get_product_id();
            if (!$product_id) continue;
            PASAZHAPI_sync_product($product_id);
        }
    }
}

function handle_payment_complete($order_id) {
    $order = wc_get_order($order_id);
    if (!$order) return;

    $order_status = $order->get_status();

    if($order_status !== "processing")
        return;

    foreach ($order->get_items() as $item) {
        $product_id = $item->get_product_id();
        if (!$product_id) continue;
        PASAZHAPI_sync_product($product_id);
    }

}

function PASAZHAPI_info($product_id)
{
    $started = microtime(true);
    $request_id = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : uniqid('papi-', true);
    PASAZHAPI_api_request_log('info', 'Incoming Pasazh API request started.', [
        'request_id' => $request_id, 'endpoint' => '/wp-json/papi/info', 'method' => 'GET'
    ]);
    $logo_url = null;
    $attachment_image_src = wp_get_attachment_image_src(get_theme_mod('custom_logo'), 'full');
    if(is_array($attachment_image_src))
        $logo_url = $attachment_image_src[0];

    $response = [
        'name' => get_bloginfo('name'),
        'url' => get_site_url(),
        'logo' => $logo_url,
        'papi_version' => PASAZHAPI_papi_version
    ];
    PASAZHAPI_api_request_log('info', 'Incoming Pasazh API request completed.', [
        'request_id' => $request_id, 'endpoint' => '/wp-json/papi/info', 'http_status' => 200,
        'duration_ms' => (int) round((microtime(true) - $started) * 1000)
    ]);
    return new WP_REST_Response($response, 200);
}

function PASAZHAPI_products_count(){
    $started = microtime(true);
    $request_id = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : uniqid('papi-', true);
    PASAZHAPI_api_request_log('info', 'Incoming Pasazh API request started.', [
        'request_id' => $request_id, 'endpoint' => '/wp-json/papi/products/count', 'method' => 'GET'
    ]);
    $counts = wp_count_posts('product');
    PASAZHAPI_api_request_log('info', 'Incoming Pasazh API request completed.', [
        'request_id' => $request_id, 'endpoint' => '/wp-json/papi/products/count', 'http_status' => 200,
        'published_count' => isset($counts->publish) ? (int) $counts->publish : 0,
        'duration_ms' => (int) round((microtime(true) - $started) * 1000)
    ]);
    return new WP_REST_Response($counts, 200);
}

function PASAZHAPI_products($data)
{
    $started = microtime(true);
    $request_id = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : uniqid('papi-', true);
    $request_params = $data->get_params();
    PASAZHAPI_api_request_log('info', 'Incoming Pasazh API request started.', [
        'request_id' => $request_id, 'endpoint' => '/wp-json/papi/products', 'method' => 'GET',
        'has_query_parameter' => isset($request_params['query'])
    ]);
    $base64 = isset($request_params["query"]) ? $request_params["query"] : '';
    $json = base64_decode($base64);
    $query = json_decode($json, true);
    if(!isset($query['status'])){
        $query['status'] = [ 'trash', 'publish'];
    }

    if(isset($query['field'])){
        $query['return'] = $query['field'];
        unset($query['field']);
    }

    $pasazh_products = [];
    $items = wc_get_products($query);
    if(count($items) > 0){
        if(is_int($items[0])){
            foreach ($items as $productId) {
                $pasazh_products[] = $productId;
            }
        }else{
            foreach ($items as $product) {
                $pasazh_product = PASAZHAPI_get_pasazh_product_from_wc_product($product);
                $pasazh_products[] = $pasazh_product;
            }
        }
    }
    $response = [];
    $response["meta"] = [
        "count" => sizeof($pasazh_products)
    ];
    $response["products"] = $pasazh_products;
    PASAZHAPI_api_request_log('info', 'Incoming Pasazh API request completed.', [
        'request_id' => $request_id, 'endpoint' => '/wp-json/papi/products', 'http_status' => 200,
        'requested_statuses' => isset($query['status']) ? $query['status'] : null,
        'returned_count' => count($pasazh_products),
        'duration_ms' => (int) round((microtime(true) - $started) * 1000)
    ]);
    return new WP_REST_Response($response, 200);
}

function PASAZHAPI_delete_product($product_id)
{
    try {
        if (get_transient("papi_product_id") == $product_id) return;
        set_transient('papi_product_id', $product_id, 1);

        $post = get_post($product_id);
        if (!$post) return;

        $post_type = $post->post_type;
        if ($post_type != "product") return;

        wp_remote_get(BASE_WEBHOOK_URL . "/addon-product-deleted/$product_id", [
            "headers" => [
                "papi-source-url" => get_site_url()
            ]
        ]);
    } catch (Exception $e) {}
}

function PASAZHAPI_sync_product($product_id)
{
    try {
        if (get_transient("papi_product_id") == $product_id) return;
        set_transient('papi_product_id', $product_id, 1);
        $post = get_post($product_id);
        if (!$post) return;

        $post_type = $post->post_type;
        if ($post_type != "product") return;

        $product = wc_get_product($product_id);
        $data = $product->get_data();
        $data['type'] = $product->get_type();
        if ($product->is_type('variable')) {
            $data['variations'] = $product->get_available_variations();
        }

        $res = wp_remote_get(BASE_WEBHOOK_URL . "/addon-product-updated/$product_id", [
            "headers" => [
                "papi-source-url" => get_site_url()
            ]
        ]);
    } catch (Exception $e) {
        error_log($e->getMessage());
    }
}



/**
 * Add a guarded admin tool for re-notifying Pasazh about published products
 * that have a valid featured image.
 */
function PASAZHAPI_render_api_logs_page() {
    if (!current_user_can('manage_woocommerce')) {
        wp_die(esc_html__('You do not have permission to access this page.', 'pasazh'));
    }
    $upload = wp_upload_dir();
    $dir = !empty($upload['basedir']) ? trailingslashit($upload['basedir']) . 'wc-logs' : '';
    $file = $dir ? trailingslashit($dir) . 'pasazh-api-requests-custom-' . gmdate('Y-m') . '.log' : '';
    $lines = [];
    if ($file && is_readable($file)) {
        $raw_lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($raw_lines)) {
            $lines = array_slice(array_reverse($raw_lines), 0, 200);
        }
    }
    ?>
    <div class="wrap">
        <h1>پاساژ — گزارش درخواست‌های API</h1>
        <p>این صفحه درخواست‌هایی را نشان می‌دهد که به endpointهای API فروشگاه رسیده‌اند. اگر بعد از زدن همگام‌سازی در پنل پاساژ هیچ رویداد جدیدی ثبت نشود، احتمالاً درخواست به این endpointها نرسیده است یا خطا پیش از اجرای WordPress رخ داده است.</p>
        <p><strong>فایل گزارش ماه جاری:</strong> <code><?php echo esc_html($file ? basename($file) : 'unavailable'); ?></code></p>
        <?php if (!$lines) : ?>
            <div class="notice notice-info"><p>هنوز گزارشی برای ماه جاری ثبت نشده است. از پنل پاساژ یک‌بار همگام‌سازی را اجرا کن و این صفحه را تازه‌سازی کن.</p></div>
        <?php else : ?>
            <table class="widefat striped">
                <thead><tr><th>زمان (UTC)</th><th>سطح</th><th>رویداد</th><th>جزئیات</th></tr></thead><tbody>
                <?php foreach ($lines as $line) :
                    $entry = json_decode($line, true);
                    if (!is_array($entry)) continue;
                    ?>
                    <tr>
                        <td><?php echo esc_html(isset($entry['time_utc']) ? $entry['time_utc'] : ''); ?></td>
                        <td><?php echo esc_html(isset($entry['level']) ? $entry['level'] : ''); ?></td>
                        <td><?php echo esc_html(isset($entry['message']) ? $entry['message'] : ''); ?></td>
                        <td><code style="white-space:pre-wrap;word-break:break-word;"><?php echo esc_html(wp_json_encode(isset($entry['context']) ? $entry['context'] : [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); ?></code></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    <?php
}

function PASAZHAPI_register_admin_menu() {
    add_menu_page(
        'Pasazh', 'Pasazh', 'manage_woocommerce', 'pasazh',
        'PASAZHAPI_render_resync_page', 'dashicons-update', 56
    );
    add_submenu_page('pasazh', 'Product resync', 'همگام‌سازی محصولات', 'manage_woocommerce', 'pasazh', 'PASAZHAPI_render_resync_page');
    add_submenu_page('pasazh', 'API request logs', 'گزارش درخواست‌های API', 'manage_woocommerce', 'pasazh-api-logs', 'PASAZHAPI_render_api_logs_page');
}

function PASAZHAPI_render_resync_page() {
    if (!current_user_can('manage_woocommerce')) {
        wp_die(esc_html__('You do not have permission to access this page.', 'pasazh'));
    }
    ?>
    <div class="wrap">
        <h1><?php echo esc_html__('Pasazh product resync', 'pasazh'); ?></h1>
        <p><?php echo esc_html__('Sends update notifications in batches for published products with a valid featured image. This notifies Pasazh; it does not directly upload product data or images.', 'pasazh'); ?></p>
        <h2>تست اتصال با یک محصول</h2>
        <p>ابتدا شناسه یک محصول منتشرشده و دارای تصویر شاخص را وارد کن. فقط یک اعلان آزمایشی به endpoint پاساژ ارسال می‌شود و پاسخ HTTP و متن پاسخ همین‌جا نمایش داده می‌شود.</p>
        <p><label for="pasazh-test-product-id">شناسه محصول: </label> <input type="number" min="1" step="1" id="pasazh-test-product-id" value="" /> <button type="button" class="button" id="pasazh-test-webhook">تست تک‌محصولی</button></p>
        <pre id="pasazh-test-result" style="white-space:pre-wrap;max-width:900px;"></pre>
        <hr />
        <h2>همگام‌سازی گروهی</h2>
        <p><strong><?php echo esc_html__('Batch size:', 'pasazh'); ?></strong> 5</p>
        <p><button type="button" class="button button-primary" id="pasazh-resync-start"><?php echo esc_html__('Start resync', 'pasazh'); ?></button></p>
        <div id="pasazh-resync-status" role="status" aria-live="polite"></div>
        <progress id="pasazh-resync-progress" value="0" max="100" style="width: min(600px, 100%); display:none;"></progress>
        <div id="pasazh-resync-results"></div>
    </div>
    <?php
}

function PASAZHAPI_enqueue_resync_assets($hook) {
    if (!in_array($hook, ['toplevel_page_pasazh', 'pasazh_page_pasazh-api-logs', 'woocommerce_page_pasazh-resync'], true)) {
        return;
    }

    wp_enqueue_script('jquery');
    wp_add_inline_script('jquery', 'window.PasazhResync = ' . wp_json_encode([
        'ajaxUrl' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('pasazh_resync_batch'),
        'batchSize' => 5,
        'labels' => [
            'confirm' => 'Start resync for all published products with a valid featured image?',
            'working' => 'Processing batch…',
            'done' => 'Resync run finished.',
            'failed' => 'Batch request failed. Check the logs and retry.',
        ],
    ]) . ';', 'before');
    wp_add_inline_script('jquery', <<<'JS'
jQuery(function ($) {
    $('#pasazh-test-webhook').on('click', function () {
        var productId = parseInt($('#pasazh-test-product-id').val(), 10);
        if (!productId || productId < 1) {
            $('#pasazh-test-result').text('لطفاً شناسه معتبر محصول را وارد کن.');
            return;
        }
        var $button = $(this);
        $button.prop('disabled', true);
        $('#pasazh-test-result').text('در حال ارسال درخواست آزمایشی...');
        $.post(PasazhResync.ajaxUrl, {
            action: 'pasazh_test_webhook', nonce: PasazhResync.nonce, product_id: productId
        }).done(function (response) {
            $('#pasazh-test-result').text(JSON.stringify(response, null, 2));
        }).fail(function (xhr) {
            $('#pasazh-test-result').text('AJAX error (' + xhr.status + '): ' + (xhr.responseText || 'No response body'));
        }).always(function () { $button.prop('disabled', false); });
    });

    var running = false;
    var offset = 0;
    var stats = {checked: 0, success: 0, failed: 0, skipped: 0};

    function render(message) {
        $('#pasazh-resync-status').text(message);
        $('#pasazh-resync-results').text(
            'Checked: ' + stats.checked + ' | HTTP success: ' + stats.success +
            ' | Failed: ' + stats.failed + ' | Skipped: ' + stats.skipped
        );
    }

    function nextBatch() {
        $.post(PasazhResync.ajaxUrl, {
            action: 'pasazh_resync_batch',
            nonce: PasazhResync.nonce,
            offset: offset,
            batch_size: PasazhResync.batchSize
        }).done(function (response) {
            if (!response || !response.success || !response.data) {
                running = false;
                $('#pasazh-resync-start').prop('disabled', false);
                render(PasazhResync.labels.failed);
                return;
            }

            var d = response.data;
            offset = d.next_offset;
            stats.checked += d.checked;
            stats.success += d.success;
            stats.failed += d.failed;
            stats.skipped += d.skipped;
            $('#pasazh-resync-progress').show().val(d.progress || 0);
            render(PasazhResync.labels.working + ' ' + (d.progress || 0) + '%');

            if (d.done) {
                running = false;
                $('#pasazh-resync-start').prop('disabled', false);
                render(PasazhResync.labels.done);
                $('#pasazh-resync-progress').val(100);
            } else {
                nextBatch();
            }
        }).fail(function () {
            running = false;
            $('#pasazh-resync-start').prop('disabled', false);
            render(PasazhResync.labels.failed);
        });
    }

    $('#pasazh-resync-start').on('click', function () {
        if (running || !window.confirm(PasazhResync.labels.confirm)) {
            return;
        }
        running = true;
        offset = 0;
        stats = {checked: 0, success: 0, failed: 0, skipped: 0};
        $('#pasazh-resync-start').prop('disabled', true);
        $('#pasazh-resync-progress').show().val(0);
        render(PasazhResync.labels.working);
        nextBatch();
    });
});
JS
    );
}

/**
 * Write the same structured event to WooCommerce's logger and a dedicated file.
 * The dedicated file is stored in WooCommerce's standard log directory, alongside
 * WooCommerce Logger output and its normal access protections.
 */
function PASAZHAPI_api_request_log($level, $message, array $context = []) {
    $context['source'] = 'pasazh-api-requests';
    PASAZHAPI_write_log_record('pasazh-api-requests', $level, $message, $context);
}

function PASAZHAPI_resync_log($level, $message, array $context = []) {
    $context['source'] = 'pasazh-resync';
    PASAZHAPI_write_log_record('pasazh-resync', $level, $message, $context);
}

function PASAZHAPI_write_log_record($prefix, $level, $message, array $context = []) {
    $context['time_utc'] = gmdate('c');

    if (function_exists('wc_get_logger')) {
        $logger = wc_get_logger();
        if (in_array($level, ['error', 'critical'], true)) {
            $logger->error($message, $context);
        } elseif ($level === 'warning' && method_exists($logger, 'warning')) {
            $logger->warning($message, $context);
        } else {
            $logger->info($message, $context);
        }
    }

    // WooCommerce's standard log directory is used for the dedicated file,
    // rather than creating a new log folder directly under public uploads.
    $upload = wp_upload_dir();
    if (empty($upload['basedir']) || !empty($upload['error'])) {
        error_log('[Pasazh resync] Upload/log directory unavailable; file logging skipped.');
        return;
    }

    $dir = trailingslashit($upload['basedir']) . 'wc-logs';
    if (!is_dir($dir) && !wp_mkdir_p($dir)) {
        error_log('[Pasazh resync] Could not create WooCommerce log directory.');
        return;
    }

    // Match the basic protections used by WooCommerce log directories.
    if (!file_exists($dir . '/index.php')) {
        @file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
    }
    if (!file_exists($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Deny from all\n");
    }

    $record = [
        'time_utc' => $context['time_utc'],
        'level' => $level,
        'message' => $message,
        'context' => $context,
    ];
    $line = wp_json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($line !== false) {
        $written = @file_put_contents(
            trailingslashit($dir) . $prefix . '-custom-' . gmdate('Y-m') . '.log',
            $line . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
        if ($written === false) {
            error_log('[Pasazh resync] Could not write dedicated log file.');
        }
    }
}

/**
 * Send the existing Pasazh update notification and record the HTTP outcome.
 * A 2xx response means the endpoint responded successfully, not that the
 * marketplace has necessarily completed its downstream import.
 */
function PASAZHAPI_resync_notify_product($product_id, $include_details = false) {
    $product = wc_get_product($product_id);
    if (!$product || $product->get_status() !== 'publish') {
        PASAZHAPI_resync_log('warning', 'Product no longer qualifies for resync.', [
            'product_id' => (int) $product_id,
            'reason' => 'missing_product_or_not_published',
        ]);
        return $include_details ? ['result' => 'skipped', 'reason' => 'missing_product_or_not_published'] : 'skipped';
    }

    $image_id = (int) $product->get_image_id();
    $image_url = $image_id > 0 ? wp_get_attachment_image_url($image_id, 'full') : false;
    if (!$image_url) {
        PASAZHAPI_resync_log('warning', 'Product has no valid featured image.', [
            'product_id' => (int) $product_id,
            'reason' => 'missing_featured_image',
        ]);
        return $include_details ? ['result' => 'skipped', 'reason' => 'missing_featured_image'] : 'skipped';
    }

    $url = BASE_WEBHOOK_URL . '/addon-product-updated/' . (int) $product_id;
    $started = microtime(true);
    $response = wp_remote_get($url, [
        'headers' => ['papi-source-url' => get_site_url()],
        'timeout' => 5,
        'redirection' => 3,
        'limit_response_size' => 8192,
    ]);
    $duration_ms = (int) round((microtime(true) - $started) * 1000);

    if (is_wp_error($response)) {
        PASAZHAPI_resync_log('error', 'Pasazh update notification failed at transport level.', [
            'product_id' => (int) $product_id,
            'url' => $url,
            'error_code' => $response->get_error_code(),
            'error_message' => $response->get_error_message(),
            'duration_ms' => $duration_ms,
        ]);
        return $include_details ? [
            'result' => 'failed', 'url' => $url, 'error_code' => $response->get_error_code(),
            'error_message' => $response->get_error_message(), 'duration_ms' => $duration_ms
        ] : 'failed';
    }

    $status = (int) wp_remote_retrieve_response_code($response);
    $body = (string) wp_remote_retrieve_body($response);
    $context = [
        'product_id' => (int) $product_id,
        'url' => $url,
        'http_status' => $status,
        'duration_ms' => $duration_ms,
        'response_excerpt' => substr(wp_strip_all_tags($body), 0, 500),
    ];

    if ($status >= 200 && $status < 300) {
        PASAZHAPI_resync_log('info', 'Pasazh update notification received a 2xx response.', $context);
        return $include_details ? array_merge(['result' => 'success'], $context) : 'success';
    }

    PASAZHAPI_resync_log('error', 'Pasazh update notification returned a non-2xx response.', $context);
    return $include_details ? array_merge(['result' => 'failed'], $context) : 'failed';
}

function PASAZHAPI_ajax_test_webhook() {
    if (!current_user_can('manage_woocommerce')) {
        wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
    }
    check_ajax_referer('pasazh_resync_batch', 'nonce');
    $product_id = isset($_POST['product_id']) ? absint($_POST['product_id']) : 0;
    if (!$product_id) {
        wp_send_json_error(['message' => 'A valid product ID is required.'], 400);
    }
    $product = wc_get_product($product_id);
    if (!$product || $product->get_status() !== 'publish') {
        wp_send_json_error(['message' => 'Product does not exist or is not published.'], 400);
    }
    if (!(int) $product->get_image_id() || !wp_get_attachment_image_url((int) $product->get_image_id(), 'full')) {
        wp_send_json_error(['message' => 'Product must have a valid featured image.'], 400);
    }

    $result = PASAZHAPI_resync_notify_product($product_id, true);
    $result['product_id'] = $product_id;
    $result['note'] = 'HTTP success means the notification endpoint responded successfully; it does not prove the marketplace finished importing the product.';
    wp_send_json_success($result);
}

function PASAZHAPI_ajax_resync_batch() {
    if (!current_user_can('manage_woocommerce')) {
        wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
    }
    check_ajax_referer('pasazh_resync_batch', 'nonce');

    if (!function_exists('wc_get_product')) {
        wp_send_json_error(['message' => 'WooCommerce is not available.'], 503);
    }

    $offset = isset($_POST['offset']) ? absint($_POST['offset']) : 0;
    $batch_size = isset($_POST['batch_size']) ? absint($_POST['batch_size']) : 5;
    $batch_size = max(1, min(5, $batch_size));

    $query = new WP_Query([
        'post_type' => 'product',
        'post_status' => 'publish',
        'posts_per_page' => $batch_size,
        'offset' => $offset,
        'orderby' => 'ID',
        'order' => 'ASC',
        'fields' => 'ids',
        'meta_query' => [
            [
                'key' => '_thumbnail_id',
                'value' => 0,
                'compare' => '>',
                'type' => 'NUMERIC',
            ],
        ],
        'no_found_rows' => false,
        'ignore_sticky_posts' => true,
    ]);

    $ids = $query->posts;
    $checked = 0;
    $success = 0;
    $failed = 0;
    $skipped = 0;

    foreach ($ids as $product_id) {
        $checked++;
        try {
            $result = PASAZHAPI_resync_notify_product($product_id);
            if ($result === 'success') {
                $success++;
            } elseif ($result === 'failed') {
                $failed++;
            } else {
                $skipped++;
            }
        } catch (Throwable $e) {
            $failed++;
            PASAZHAPI_resync_log('error', 'Unexpected exception during product resync.', [
                'product_id' => (int) $product_id,
                'error_message' => $e->getMessage(),
            ]);
        }
    }

    $next_offset = $offset + count($ids);
    $total = (int) $query->found_posts;
    $done = $next_offset >= $total || count($ids) === 0;
    $progress = $total > 0 ? min(100, (int) floor(($next_offset / $total) * 100)) : 100;

    PASAZHAPI_resync_log('info', 'Resync batch completed.', [
        'offset' => $offset,
        'next_offset' => $next_offset,
        'total_eligible_query_results' => $total,
        'checked' => $checked,
        'success' => $success,
        'failed' => $failed,
        'skipped' => $skipped,
        'done' => $done,
    ]);

    wp_reset_postdata();
    wp_send_json_success([
        'checked' => $checked,
        'success' => $success,
        'failed' => $failed,
        'skipped' => $skipped,
        'next_offset' => $next_offset,
        'progress' => $progress,
        'done' => $done,
    ]);
}

//endregion

//region helpers

function get_readable_product_attributes($product_id) {
    $product = wc_get_product($product_id);
    if (!$product) {
        return [];
    }

    $attributes = $product->get_attributes();
    $readable_attributes = [];

    foreach ($attributes as $attribute) {
        $attribute_data = [
            'name' => '',
            'values' => [],
            'visible' => $attribute->get_visible(),
            'variation' => $attribute->get_variation(),
        ];

        if ($attribute->is_taxonomy()) {
            // If the attribute is a taxonomy type
            $taxonomy = $attribute->get_name(); // e.g., pa_color
            $attribute_data['name'] = wc_attribute_label($taxonomy); // Get attribute label
            $terms = wc_get_product_terms($product_id, $taxonomy, ['fields' => 'names']); // Get attribute values
            $attribute_data['values'] = $terms;
        } else {
            // If the attribute is a custom (non-taxonomy) type
            $attribute_data['name'] = $attribute->get_name(); // Get attribute name
            $attribute_data['values'] = $attribute->get_options(); // Get attribute values
        }

        $readable_attributes[] = $attribute_data;
    }

    return $readable_attributes;
}

function get_quantity_for_normal_product($product){
    $quantity = $product->get_stock_quantity();
    if ($quantity === null) {
        // If stock management is disabled, consider it "in stock"
        $quantity = $product->is_in_stock() ? 1 : 0;
    }
    return $quantity;
}

function PASAZHAPI_get_pasazh_product_from_wc_product($product)
{
    $product_status = $product->get_status();

    $pasazh_product = new PASAZHAPIPasazhProduct();
    $pasazh_product->setId($product->get_id());
    $pasazh_product->setName($product->get_name());
    $pasazh_product->setUrl(get_permalink($product->get_id()));

    $attributes = get_readable_product_attributes($product->get_id());
    $pasazh_product->attributes = $attributes;

    $description = apply_filters( 'the_content', $product->get_description() );

    if (strlen($description) == 0) {
        $description = $product->get_short_description();
        if (strlen($description) == 0) {
            foreach ($attributes as $attribute) {
                $is_visible = $attribute['visible'];
                if ($is_visible) {
                    $description .= $attribute['name'] . " : \r\n";
                    $description .= implode(' , ', $attribute['values']);
                    $description .= "\r\n\r\n";
                }
            }
        }
    }

    if(strlen($description) > 0)
        $pasazh_product->setDescription($description);

    // region technical desc
    $technical_description = "";
    $attrs = $product->get_attributes();

    foreach ($attrs as $attr) {
        if ($attr["visible"] != true) continue;
        if ($attr["variation"] == true) continue;
        if (strlen($technical_description) > 0)
            $technical_description .= "\n\n";
        $data = $attr->get_data();
        $technical_description .= $data["name"] . " : \n";
        $options_text = "";
        foreach ($data["options"] as $option) {
            if (strlen($options_text) > 0)
                $options_text .= " | ";
            $options_text .= $option;
        }
        $technical_description .= $options_text;
    }

    if (strlen($technical_description) > 0)
        $pasazh_product->setTechnicalDescription($technical_description);

    if (strlen($product->get_weight()) > 0)
        $pasazh_product->setWeight($product->get_weight());

    if ($product->is_type('variable')) {
        $specification_arr = [];
        foreach ($product->get_available_variations() as $variation) {
            $is_in_stock = isset($variation['is_in_stock']) && $variation['is_in_stock'] == 1;
            $specification_object = new \stdClass();
            $specification_object->name = "";
            foreach ($variation["attributes"] as $attribute) {
                $specification_object->name .= $attribute . " ";
            }
            $specification_object->name = trim($specification_object->name);
            $specification_object->price = $variation["display_price"];
            $specification_object->is_in_stock = $is_in_stock;
            $specification_arr [] = $specification_object;
        }

        if (sizeof($specification_arr) > 0) {
            $pasazh_product->setSpecifications($specification_arr);
        }
    }

    //region set quantity
    $quantity = 0;
    if ($product->is_type('variable')) {
        if(count($product->get_available_variations())){
            foreach ($product->get_available_variations() as $variation) {
                $isInStock = $variation['is_in_stock'] ?? false;
                $maxQty = isset($variation['max_qty']) ? $variation['max_qty'] : null;
                $quantity += strlen($maxQty) > 0 ? $maxQty : ($isInStock ? 1 : 0);
            }
        }else{
            $quantity = get_quantity_for_normal_product($product);
        }

    }else{
        $quantity = get_quantity_for_normal_product($product);
    }

    $pasazh_product->setQuantity($quantity);
    //endregion

    if (
        strlen($product->get_regular_price()) > 0 &&
        strlen($product->get_sale_price()) > 0 &&
        $product->get_regular_price() != $product->get_sale_price()
    ) {
        $pasazh_product->setPrice($product->get_regular_price());
        $percent_discount = ($product->get_sale_price() * 100) / $product->get_regular_price();
        $pasazh_product->setPercentDiscount(intval(100 - $percent_discount));
    } else {
        $pasazh_product->setPrice($product->get_price());
        $pasazh_product->setPercentDiscount(0);
    }

    if (strlen($product->get_sku()) > 0) {
        $pasazh_product->setCommodityId($product->get_sku());
    }

    //region extract images
    $image_id = (int)$product->get_image_id();
    $image_ids = $product->get_gallery_image_ids();
    if (!is_array($image_ids))
        $image_ids = [];
    array_unshift($image_ids, $image_id);
    $image_ids = array_unique($image_ids);
    $arr_images = [];
    foreach ($image_ids as $id) {
        $image_url = wp_get_attachment_image_url($id, 'full');
        $arr_images[] = $image_url;
    }
    $pasazh_product->setImages($arr_images);
    //endregion

    //region visibility status
    if ($product->get_status() == "publish") {
        $pasazh_product->setVisibilityStatus(1);
    } else {
        $pasazh_product->setVisibilityStatus(0);
    }

    return $pasazh_product;
}

//endregion

?>
