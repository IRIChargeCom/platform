<?php
if ( ! defined( 'ABSPATH' ) ) exit;
use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
final class WC_Dargahno_Gateway_Blocks_ZL extends AbstractPaymentMethodType {
    private $gateway;
    protected $name = 'dargahno';// your payment gateway name
    public function initialize() {
        $this->settings = get_option( 'woocommerce_Dargahno_Gateway_Zarin_Link_settings', [] );
        $this->gateway = new Dargahno_Gateway_Zarin_Link();
    }

    public function is_active() {
        return $this->gateway->is_available();
    }

    public function get_payment_method_script_handles() {

        wp_register_script(
            'dargahno_gateway-blocks-integration',
            DARGAHNO_PLUGIN_URL . '/assets/js/checkout.js',
            [
                'wc-blocks-registry',
                'wc-settings',
                'wp-element',
                'wp-html-entities',
                'wp-i18n',
            ],
            DARGAHNO_VERSION,
            true
        );
        if( function_exists( 'wp_set_script_translations' ) ) {
            wp_set_script_translations( 'dargahno_gateway-blocks-integration');

        }
        return [ 'dargahno_gateway-blocks-integration' ];
    }

    public function get_payment_method_data() {
        return [
            'title' => $this->gateway->title,
            //'description' => $this->gateway->description,
        ];
    }

}