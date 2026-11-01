<?php
// Exit if accessed directly
if (!defined('ABSPATH')) exit;

function ds($data)
{
    echo "<pre dir='ltr'>";
    print_r($data);
    echo "<pre>";
    exit();
}

function enqueue_dargahno_ajax_script()
{
    wp_enqueue_script('dargahno-ajax-script', DARGAHNO_PLUGIN_URL . '/assets/js/dargahno-ajax-script.js', array('jquery'), '1.1.0', true);
    wp_localize_script('dargahno-ajax-script', 'dargahno_ajax_object', array(
        'ajax_url' => admin_url('admin-ajax.php')));
}

add_action('admin_enqueue_scripts', 'enqueue_dargahno_ajax_script');
function load_dargahno_reports()
{
    $page = isset($_POST['page']) ? absint($_POST['page']) : 1;

    $content = dargahno_transaction_list($page);

    echo display_data_dargahno($content);
    wp_die();
}

add_action('wp_ajax_load_dargahno_reports', 'load_dargahno_reports');
add_action('wp_ajax_nopriv_load_dargahno_reports', 'load_dargahno_reports');
// functions.php or your custom plugin file
// Function to display the content of the Dargahno Reports page
function dargahno_reports_page_content()
{
    $dargahno = get_option('woocommerce_dargahno_settings');
    // You can add your custom content here
    echo '<div id="dargahno-reports-container" class="wrap">';
    echo '<h1>گزارش پرداخت ها</h1><div style="position: relative" id="dargahno-reports-content">';
    if ($dargahno) {
        $transient_name = 'dargahno_transactions_report';
        $transactions = get_transient($transient_name);
        if (false === $transactions) {
            $transactions = dargahno_transaction_list();
            set_transient($transient_name, $transactions, 12 * HOUR_IN_SECONDS);
        }
        //$transactions = dargahno_transaction_list();
        echo display_data_dargahno($transactions);
    } else { ?>
        <div class="updated woocommerce-message">
            <p><?php __('The payment gateway settings have not been set. Please refer to the WooCommerce configuration section of the payment menu to set it up.', 'dargahno-for-woocommerce'); ?></p>
        </div>
        <?php
    }
    // Add more content or include reports as needed
    echo '</div></div>';
}

// Function to add the Dargahno Reports admin menu page
function add_dargahno_reports_page()
{
    add_menu_page(
        ' درگاه نو',        // Page title
        ' درگاه نو',        // Menu title
        'manage_options',          // Capability required to access the page
        'dargahno-reports',        // Menu slug
        'dargahno_reports_page_content', // Callback function to display the page content
        'dashicons-chart-bar',     // Icon URL or dashicon name
        30                         // Menu position
    );

    add_submenu_page(
        'dargahno-reports', // parent slug
        'گزارش درگاه نو',        // Page title
        'گزارش درگاه نو',        // Menu title
        'manage_options',          // Capability required to access the page
        'dargahno-reports',        // Menu slug
        'dargahno_reports_page_content'
    );


    add_submenu_page(
        'dargahno-reports', // parent slug
        'تنظیمات درگاه نو', // page title
        'تنظیمات درگاه نو', // menu title
        'manage_options', // capability
        'dargahno-settings', // menu slug
        'dargahno_settings_page' // function to display the page
    );

    add_submenu_page(
        'dargahno-reports', // parent slug
        'خوش آمدید', // page title
        'خوش آمدید', // menu title
        'manage_options', // capability
        'dargahno-plugin-welcome', // menu slug
        'my_plugin_welcome_page' // function to display the page
    );
}

// Hook to add the admin menu page
add_action('admin_menu', 'add_dargahno_reports_page');
// functions.php or your custom plugin file
function display_data_dargahno($data)
{
    // Start building the table HTML
    $output = '<table class="wp-list-table widefat fixed striped table-view-list dargahno-reports">
                <thead>
                <tr>
                  <th>شناسه</th>
                  <th>مبلغ سفارش</th>
                  <th>شماره فاکتور</th>
                  <th>وضعیت</th>
                  <th>تاریخ ایجاد</th>
                  <th>مبلغ پرداخت</th>
              </tr></thead><tbody>';
    // Loop through each data item
    foreach ($data->items as $item) {
        $output .= '<tr>';
        $output .= '<td>' . esc_html($item->id) . '</td>';
        $output .= '<td>' . number_format($item->price) . '</td>';
        $output .= '<td>' . esc_html($item->factor_number) . '</td>';
        $output .= '<td>' . dargahno_status($item->status) . '</td>';
        $output .= '<td>' . esc_html($item->create_date_time) . '</td>';
        $output .= '<td>' . number_format($item->new_price) . '</td>';
        $output .= '</tr>';
    }
    $output .= '</tbody><tfoot>
                <tr>
                  <th>شناسه</th>
                  <th>مبلغ سفارش</th>
                  <th>شماره فاکتور</th>
                  <th>وضعیت</th>
                  <th>تاریخ ایجاد</th>
                  <th>مبلغ پرداخت</th>
              </tr>
            </tfoot></table><br />';
    for ($page = 0; $page < $data->pages; $page++) {
        if ($data->page == ($page + 1)) {
            $output .= ' <span class="button disabled " >' . ($page + 1) . '</span> ';
        } else {
            $output .= ' <a href="#" class="next-page button pagination-link" data-page="' . ($page + 1) . '">' . ($page + 1) . '</a> ';
        }
    }
    return $output;
}

function dargahno_api_token()
{
    $api_url = 'https://dargahno.net/api/v2';
    $dargahno = get_option('woocommerce_dargahno_settings');
    $username = get_option("dargahno_username");
    $password = get_option("dargahno_password");

    // کش کردن توکن به مدت 24 ساعت
    $transient_name = 'dargahno_api_token';
    $cached_token = get_transient($transient_name);

    if ($cached_token !== false) {
        return $cached_token; // اگه توکن توی کش بود، برش گردون
    }

    $url = sprintf('%s/auth/login', $api_url);
    $args = array(
        'headers' => array(
            'Content-Type' => 'application/x-www-form-urlencoded',
            'accept' => '*'
        ),
        'body' => array(
            'username' => $username,
            'password' => $password
        ),
        'timeout' => 60
    );

    $response = wp_remote_post($url, $args);

    if (is_wp_error($response)) {
        return false;
    } else {
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body);
        $response_code = wp_remote_retrieve_response_code($response);

        if ($response_code === 200) {
            set_transient($transient_name, $data, 24 * HOUR_IN_SECONDS); // کش کردن به مدت 24 ساعت
            return $data;
        } else {
            if (!empty($username) && !empty($password)) {
                return wp_kses_data(json_encode($data->detail));
            }
        }
    }
}


function dargahno_transaction_list($page = 1)
{
    $api_url = 'https://dargahno.net/api/v2';
    $token = dargahno_api_token();
    $url = sprintf('%s/transaction/list?page=%s&size=20', $api_url, $page);
    $body = array();
    $args = array(
        'headers' => array(
            'Content-Type' => 'application/json-patch+json',
            'accept' => '*/*',
            'Authorization' => 'Bearer ' . $token->access_token
        ),
        //'body' => json_encode($body),
        'timeout' => 60
    );
    $response = wp_remote_get($url, $args);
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
            return wp_kses_data(json_encode($data->detail));
            //exit;
        }
    }
}

function dargahno_transaction_info($authority)
{
    $api_url = 'https://dargahno.net/api/v2';
    $token = dargahno_api_token();
    $url = sprintf('%s/transaction/payment', $api_url);
    $body = array('authority' => $authority);
    $args = array(
        'headers' => array(
            'Content-Type' => 'application/json-patch+json',
            'accept' => '*/*',
            'Authorization' => 'Bearer ' . $token->access_token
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
            return wp_kses_data(json_encode($data->detail));
            //exit;
        }
    }
}


function dargahno_checked_version()
{
    $api_url = 'https://dargahno.net/api/v2';
    $token = dargahno_api_token();
    $url = sprintf('%s/plugin/info', $api_url);
    $body = array();
    $args = array(
        'headers' => array(
            'Content-Type' => 'application/json-patch+json',
            'accept' => '*/*',
            'Authorization' => 'Bearer ' . $token->access_token
        ),
        //'body' => json_encode($body),
        'timeout' => 60
    );
    $response = wp_remote_get($url, $args);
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
            return wp_kses_data(json_encode($data->detail));
            //exit;
        }
    }
}

// اضافه کردن بازه زمانی 5 دقیقه ای
add_filter('cron_schedules', 'dargahno_add_cron_interval');
function dargahno_add_cron_interval($schedules)
{
    $schedules['five_minutes'] = array(
        'interval' => 300, // 5 minutes in seconds
        'display' => esc_html__('Every Five Minutes'),
    );
    return $schedules;
}

// زمانبندی اجرای تابع
function dargahno_schedule_version_check()
{
    if (!wp_next_scheduled('dargahno_check_version_event')) {
        wp_schedule_event(time(), 'five_minutes', 'dargahno_check_version_event');
    }
}

add_action('wp', 'dargahno_schedule_version_check'); // در یک هوک مناسب مثل wp این کار رو انجام بده

// تابع برای اجرای چک کردن ورژن و ذخیره نتیجه
add_action('dargahno_check_version_event', 'dargahno_run_version_check');
function dargahno_run_version_check()
{
    $version_info = dargahno_checked_version(); // تابع اصلی رو اجرا کن

    if ($version_info && !is_wp_error($version_info)) {
        // اگه نتیجه درست بود، ذخیره‌اش کن.
        update_option('dargahno_last_checked_version', $version_info);
    }
}

// تابعی که در پنل مدیریت نمایش داده می شود
add_action("admin_init", "update_dargahno");
function update_dargahno()
{
    $last_checked_version = get_option('dargahno_last_checked_version');

    // اگه اطلاعاتی توی دیتابیس نبود، یعنی هنوز چک نکردیم. پس هیچی برنگردون.
    if (!$last_checked_version) {
        return;
    }
    $version = $last_checked_version->latest_version;
    $link_update = $last_checked_version->donwload_link;

    if (DARGAHNO_VERSION < $version) {
        add_action('admin_notices', 'dargahno_update_notice');
    }
}

// نمایش پیغام آپدیت
function dargahno_update_notice()
{
    $last_checked_version = get_option('dargahno_last_checked_version');
    $version = $last_checked_version->latest_version;
    $link_update = $last_checked_version->donwload_link;
    ?>
    <div class="notice notice-warning is-dismissible">
        <h3>یک آپدیت از افزونه درگاه نو در دسترس است ، جهت آپدیت از دکمه زیر نسخه آخر رو دانلود و روی سایت خود فعال
            کنید</h3>
        <p>
            نسخه فعلی: <?php echo DARGAHNO_VERSION; ?> <br>
            آخرین نسخه: <?php echo $version; ?> <br>
        </p>
        <div class="e-notice__actions" style='margin-bottom: 16px;'><a
                    href="<?php echo $link_update . '/?version=' . $version; ?>"
                    target="_blank" class="e-button e-button"><span>دانلود آخرین نسخه</span></a>
        </div>
    </div>
    <?php
}