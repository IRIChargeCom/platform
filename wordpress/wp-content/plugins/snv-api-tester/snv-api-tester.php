<?php
/**
 * Plugin Name: SNV API Tester
 * Description: تست ساده API سبدنو
 * Version: 1.0
 * Author: Test
 */

if (!defined('ABSPATH')) exit;

class SNV_API_Tester {
    
    private $api_token = 'eyJ0eXAiOiJKV1QiLCJhbGciOiJSUzI1NiJ9.eyJhdWQiOiIxMDQiLCJqdGkiOiJjMTE2MGQ3MmM1MWIyZTA0YjhlZDFmNzMzM2RmNzNlYmZiZjk5YTc5NWZhNDFmMmVmZmIwMjliYzNlZjE1YTc2OTkyOWE0YjFmNzY3MmJhMiIsImlhdCI6MTc0MTM0Mzg2MS4yNDg5MzUsIm5iZiI6MTc0MTM0Mzg2MS4yNDg5MzgsImV4cCI6MTc3Mjg3OTg2MS4yMzk2MjEsInN1YiI6IjgwIiwic2NvcGVzIjpbXX0.CeUhgO1ONWIS6DhZbMlUmLgiYEfpWI2D3dWP8ymYvzAQTw3kq4WQ_sZfg_ypXV3ybWLPZPEBBsXDNFOt1xX5hjVC7QumaUSmYTFJSDUdEzCZU1iZbiv7IWbkrLbhqW9trPMIcV98GRRIS4CdD48VvLTYO8Bgss3NA7Ctbpv5DcSc8pmupZafKP9TK9XV1_GcSuKbHHZ6fJmpafbWWg80Rou7clGrgGCgU-pptPyGpbM7ushvC6Pd1AF8JmtacaZ0aEZbeyoLRgIsriyZZ9w-osZgcHrNr4VhEi0zRsPgDlQ9y9mD6jEjBbpXASMiOzzSzrk7HrHaDpPEOMXsOql63WwO_pFMWHn84fG1nqLFjq4hL8pcVq5FgK7GkbfxlJPfbENcg_Vb4c0Mg8PB92DspGSNg_ZUbZ8yuwzfnUJVZ7XlsMoOfSFvBzyiI511pMhX1PUiY82i1lqU43a8chDUgLBVLg7Tli34PZ_jGay4z-F2tC9kiCV5r32KDBE2nT1ysLBq2mI3Hl5NfMMAM96LqN-p3oWJmhQBnakZnENRFdbzmKvZEyDzb0QuE5JE88KBn2pI7Kpr0jvXfmIUhcLXodsL_HGwXFwcVVB9HysWmjhhUO_9HP-EmSp7vV4up0_fJw0_naELk172-pqwJlLn21xq_V-Vb2CEuACwxsigj6U';
    private $shop_id = 'gRppvW';
    private $base_url = 'https://apix.snappshop.ir/automation/v1/';
    
    public function __construct() {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_scripts'));
        add_action('wp_ajax_snv_test_api', array($this, 'ajax_test_api'));
    }
    
    public function add_admin_menu() {
        add_menu_page(
            'تست API سبدنو',
            'تست API',
            'manage_options',
            'snv-api-tester',
            array($this, 'admin_page'),
            'dashicons-rest-api',
            30
        );
    }
    
    public function enqueue_scripts($hook) {
        if ($hook != 'toplevel_page_snv-api-tester') return;
        
        wp_enqueue_style('snv-api-tester', plugin_dir_url(__FILE__) . 'style.css');
        wp_enqueue_script('snv-api-tester', plugin_dir_url(__FILE__) . 'script.js', array('jquery'), '1.0', true);
        
        wp_localize_script('snv-api-tester', 'snvAjax', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('snv_test_nonce')
        ));
    }
    
    public function admin_page() {
        ?>
        <div class="wrap snv-tester">
            <h1>🧪 تست API سبدنو</h1>
            
            <div class="snv-card">
                <h2>اطلاعات اتصال</h2>
                <div class="info-grid">
                    <div><strong>شناسه فروشگاه:</strong> <?php echo esc_html($this->shop_id); ?></div>
                    <div><strong>وضعیت توکن:</strong> <span class="badge badge-success">فعال</span></div>
                </div>
            </div>

            <div class="snv-grid">
                <!-- دریافت اطلاعات فروشگاه -->
                <div class="snv-card">
                    <h3>📊 اطلاعات فروشگاه</h3>
                    <button class="btn btn-primary" onclick="testAPI('get_shop_info')">
                        دریافت اطلاعات
                    </button>
                    <div id="result-get_shop_info" class="result-box"></div>
                </div>

                <!-- لیست محصولات -->
                <div class="snv-card">
                    <h3>📦 لیست محصولات</h3>
                    <button class="btn btn-primary" onclick="testAPI('get_products')">
                        دریافت لیست
                    </button>
                    <div id="result-get_products" class="result-box"></div>
                </div>

                <!-- اطلاعات محصول تستی -->
                <div class="snv-card">
                    <h3>🔍 محصول تستی (ID: a84GyL)</h3>
                    <button class="btn btn-primary" onclick="testAPI('get_product')">
                        دریافت اطلاعات
                    </button>
                    <div id="result-get_product" class="result-box"></div>
                </div>

                <!-- بروزرسانی قیمت و موجودی یک محصول تستی -->
                <div class="snv-card">
                    <h3>💰📈 بروزرسانی محصول (ID: a84GyL)</h3>
                    <input type="number" id="new_price" placeholder="قیمت جدید" value="105000" class="input-field">
                    <input type="number" id="new_stock" placeholder="موجودی جدید" value="30" class="input-field">
                    <button class="btn btn-success" onclick="testAPI('update_product')">
                        بروزرسانی
                    </button>
                    <div id="result-update_product" class="result-box"></div>
                </div>

                <!-- تست اتصال -->
                <div class="snv-card">
                    <h3>🔌 تست اتصال سرور</h3>
                    <button class="btn btn-info" onclick="testAPI('test_connection')">
                        تست اتصال
                    </button>
                    <div id="result-test_connection" class="result-box"></div>
                </div>
            </div>

            <div class="snv-card">
                <h3>📝 لاگ کامل درخواست‌ها</h3>
                <div id="full-log" class="log-box"></div>
            </div>
        </div>
        <?php
    }
    
    public function ajax_test_api() {
        check_ajax_referer('snv_test_nonce', 'nonce');
        
        $action = sanitize_text_field($_POST['test_action']);
        $result = array('success' => false, 'data' => '', 'log' => '');
        
        $log = "🔵 شروع تست: " . $action . "\n";
        $log .= "⏰ زمان: " . current_time('Y-m-d H:i:s') . "\n\n";
        
        try {
            switch ($action) {
                case 'test_connection':
                    $result = $this->test_connection($log);
                    break;
                    
                case 'get_shop_info':
                    $result = $this->get_shop_info($log);
                    break;
                    
                case 'get_products':
                    $result = $this->get_products($log);
                    break;
                    
                case 'get_product':
                    $result = $this->get_product('a84GyL', $log);
                    break;
                    
                case 'update_product':
                    $price = intval($_POST['price']);
                    $stock = intval($_POST['stock']);
                    
                    // فراخوانی تابعی که هر دو مقدار را ارسال می‌کند
                    $result = $this->update_product('a84GyL', $price, $stock, $log);
                    break;
            }
        } catch (Exception $e) {
            $result['log'] .= "❌ خطا: " . $e->getMessage();
        }
        
        wp_send_json($result);
    }
    
    private function api_request($endpoint, $method = 'GET', $body = null, &$log = '') {
        $url = $this->base_url . $endpoint;
        
        $log .= "🌐 URL: {$url}\n";
        $log .= "📤 Method: {$method}\n";
        
        $args = array(
            'method' => $method,
            'headers' => array(
                'Authorization' => 'Bearer ' . $this->api_token,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ),
            'timeout' => 30,
            'sslverify' => true,
        );
        
        if ($body && in_array($method, array('POST', 'PUT', 'PATCH'))) {
            $args['body'] = json_encode($body);
            $log .= "📦 Body: " . json_encode($body, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
        }
        
        $log .= "\n⏳ در حال ارسال درخواست...\n";
        
        $response = wp_remote_request($url, $args);
        
        if (is_wp_error($response)) {
            $log .= "❌ خطای WP: " . $response->get_error_message() . "\n";
            return array(
                'success' => false,
                'data' => 'خطای اتصال: ' . $response->get_error_message(),
                'log' => $log
            );
        }
        
        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        
        $log .= "📨 Status Code: {$status_code}\n";
        $log .= "📥 Response: " . $body . "\n";
        
        $data = json_decode($body, true);
        
        if ($status_code >= 200 && $status_code < 300) {
            $log .= "✅ درخواست موفق\n";
            return array(
                'success' => true,
                'data' => $data,
                'log' => $log
            );
        } else {
            $log .= "❌ درخواست ناموفق\n";
            return array(
                'success' => false,
                'data' => $data ?: $body,
                'log' => $log
            );
        }
    }
    
    private function test_connection(&$log) {
        $log .= "🔍 تست اتصال به سرور API...\n\n";
        return $this->api_request('vendors/' . $this->shop_id, 'GET', null, $log);
    }
    
    private function get_shop_info(&$log) {
        return $this->api_request('vendors/' . $this->shop_id, 'GET', null, $log);
    }
    
    private function get_products(&$log) {
        return $this->api_request('vendors/' . $this->shop_id . '/products?page=1', 'GET', null, $log);
    }
    
    private function get_product($product_id, &$log) {
        return $this->api_request('vendors/' . $this->shop_id . '/products/' . $product_id, 'GET', null, $log);
    }
    
    /**
     * محصول را بر اساس مستندات API اسنپ‌شاپ آپدیت می‌کند
     * PATCH: /vendors/{vendor_id}/products
     */
    /**
     * محصول را بر اساس مستندات API اسنپ‌شاپ آپدیت می‌کند
     * PATCH: /vendors/{vendor_id}/products
     */
    private function update_product($product_id, $price, $stock, &$log) {
        
        $log .= "📦 در حال آماده‌سازی بدنه درخواست آپدیت...\n";
        
        // ۱. آماده‌سازی بدنه بر اساس مستندات [cite: 193, 194, 206-217]
        $product_data = array(
            'id'    => $product_id,
            'stock' => $stock,
            'price' => $price
        );
        
        // بدنه اصلی باید شامل کلید "products" باشد که یک آرایه است [cite: 207]
        $body = array(
            'products' => array($product_data)
        );

        // ۲. تنظیم Endpoint صحیح [cite: 204]
        $endpoint = 'vendors/' . $this->shop_id . '/products';
        
        // ۳. ارسال درخواست
        return $this->api_request($endpoint, 'PATCH', $body, $log);
    }
}

new SNV_API_Tester();