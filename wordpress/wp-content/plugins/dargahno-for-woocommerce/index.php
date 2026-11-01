<?php
/*
 * Plugin Name: Dargah No Payment Gateway
 * Plugin URI: https://www.dargahno.com/
 * Version: 1.5.0
 * Description: Dargahno payment gateway for WooCommerce.
 * Author: Dargahno
 * Author URI: https://www.dargahno.com/
 * Requires at least: 4.0
 * Tested up to: 6.2
 * Text Domain: dargahno-for-woocommerce
 * Domain Path: /languages
 * WC requires at least: 4.0.0
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */
// Exit if accessed directly
if (!defined('ABSPATH')) exit;


// Defining Constance
define('DARGAHNO_VERSION', '1.5.0');
define('DARGAHNO_PLUGIN_URL', plugin_dir_url(__FILE__));
define('DARGAHNO_PLUGIN_DIR', dirname(__FILE__));
define('DARGAHNO_PLUGIN_PATH', plugin_dir_path(__FILE__));
//define('DARGAHNO_PLUGIN_PATH', dirname(plugin_basename(__FILE__)));
define('DARGAHNO_TEMPLATE_PATH', untrailingslashit(plugin_dir_path(__FILE__)) . '/templates/');
add_action('plugins_loaded', 'wc_dargahno_load_textdomain');

function wc_dargahno_load_textdomain()
{
    load_plugin_textdomain('dargahno-for-woocommerce', false, DARGAHNO_PLUGIN_PATH . '/languages/');
}


register_activation_hook(__FILE__, 'dargahno_plugin_activation_function');
function dargahno_plugin_activation_function()
{
    $checkout_page_id = get_option( 'woocommerce_checkout_page_id' );

    if ( $checkout_page_id ) {

        $updated_page = array(
            'ID'           => $checkout_page_id,
            'post_content' => '[woocommerce_checkout]',
        );
        wp_update_post( $updated_page );
    }


    if (!wp_next_scheduled('check_pending_orders_event')) {
        wp_schedule_event(time(), 'hourly', 'check_pending_orders_event'); // هر 1 دقیقه
    }

    $slug = 'order-dargahno';
    $title = 'تشکر پس از خرید درگاه نو';
    $page = get_page_by_path($slug);
    if (!$page) {
        $new_page = array(
            'post_title' => $title,
            'post_content' => '[order-dargahno]',
            'post_status' => 'publish',
            'post_type' => 'page',
            'post_name' => $slug,
        );
        wp_insert_post($new_page);

    }

    $slug = 'Order-tracking';
    $title = "پیگیری سفارش";
    $page = get_page_by_path($slug);
    if (!$page) {
        $new_page = array(
            'post_title' => $title,
            'post_content' => '[Order-tracking]',
            'post_status' => 'publish',
            'post_type' => 'page',
            'post_name' => $slug,
        );
        wp_insert_post($new_page);

    }

    add_option('dargahno_plugin_activated', true);
    // Flush permalinks to ensure plugin's custom URLs are recognized
    flush_rewrite_rules();
}

function enqueue_dargahno_scripts()
{
    wp_enqueue_style('dargahno-main-css', DARGAHNO_PLUGIN_URL . "assets/css/main-dargahno.css", array(), DARGAHNO_VERSION);
    wp_enqueue_script('dargahno-ajax-script_user', DARGAHNO_PLUGIN_URL . '/assets/js/dargahno-ajax-script_user.js', array('jquery'), '1.1.0', true);
    wp_localize_script('dargahno-ajax-script_user', 'dargahno_ajax_object_user', array(
        'ajax_url' => admin_url('admin-ajax.php'),
        '_nonce' => wp_create_nonce(),
    ));
}

add_action('wp_enqueue_scripts', 'enqueue_dargahno_scripts');


/**
 * Custom function to declare compatibility with cart_checkout_blocks feature
 */
function dargahno_declare_cart_checkout_blocks_compatibility()
{
    // Check if the required class exists
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        // Declare compatibility for 'cart_checkout_blocks'
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
}

// Hook the custom function to the 'before_woocommerce_init' action
add_action('before_woocommerce_init', 'dargahno_declare_cart_checkout_blocks_compatibility');


// Hook the custom function to the 'woocommerce_blocks_loaded' action
//add_action('woocommerce_blocks_loaded', 'dargahno_register_order_approval_payment_method_type');

/**
 * Custom function to register a payment method type
 */
function dargahno_register_order_approval_payment_method_type()
{
    // Check if the required class exists
    if (!class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
        return;
    }

    // Include the custom Blocks Checkout class
    require_once DARGAHNO_PLUGIN_PATH . '/inc/block.php';


    // Hook the registration function to the 'woocommerce_blocks_payment_method_type_registration' action
    add_action(
        'woocommerce_blocks_payment_method_type_registration',
        function (Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry) {
            // Register an instance of My_Custom_Gateway_Blocks
            $payment_method_registry->register(new WC_Dargahno_Gateway_Blocks);
        }
    );

}

add_action('woocommerce_thankyou', 'custom_redirect_after_payment', 10, 1);
function custom_redirect_after_payment($order_id)
{
    $thank_you_page = get_permalink(get_option('woocommerce_thankyou_page_id')); // یا URL ثابت وارد کنید
    if (is_wc_endpoint_url('order-received')) {
        wp_redirect($thank_you_page);
        exit;
    }
}




require_once DARGAHNO_PLUGIN_PATH . '/inc/functions.php';
require_once DARGAHNO_PLUGIN_PATH . '/inc/dargahno.php';
require_once DARGAHNO_PLUGIN_PATH . '/inc/dargahno_zarinLink.php';
//require_once DARGAHNO_PLUGIN_PATH . '/inc/dargahno_stars.php';
require_once DARGAHNO_PLUGIN_PATH . '/inc/reports.php';