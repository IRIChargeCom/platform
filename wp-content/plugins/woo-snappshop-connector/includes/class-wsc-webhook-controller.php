<?php
/**
 * WordPress REST Controller for SnappShop Webhooks & central_api Fast-Push Wakeups.
 *
 * Routes:
 * - POST /wp-json/wsc/v1/snapp-webhook  (verifies X-Webhook-Signature, handles PING, forwards events to central_api & fast-pushes)
 * - POST /wp-json/wsc/v1/oms/push-wakeup (authenticated via X-API-KEY from central_api after POS/Pachin stock changes)
 */

if ( ! defined( 'ABSPATH' ) ) {
    if ( php_sapi_name() !== 'cli' ) {
        exit;
    }
}

class WSC_Webhook_Controller {

    public function __construct() {
        if ( function_exists( 'add_action' ) ) {
            add_action( 'rest_api_init', array( $this, 'register_routes' ) );
        }
    }

    public function register_routes() {
        register_rest_route(
            'wsc/v1',
            '/snapp-webhook',
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'handle_snapp_webhook' ),
                'permission_callback' => '__return_true',
            )
        );

        register_rest_route(
            'wsc/v1',
            '/oms/push-wakeup',
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'handle_push_wakeup' ),
                'permission_callback' => array( $this, 'verify_internal_api_key' ),
            )
        );
    }

    public function verify_internal_api_key( WP_REST_Request $request ) {
        $submitted = trim( (string) $request->get_header( 'x-api-key' ) );
        $expected  = WSC_Settings::get_central_oms_api_key();
        if ( $expected === '' || $submitted === '' || ! hash_equals( $expected, $submitted ) ) {
            return new WP_Error( 'wsc_unauthorized', 'Invalid X-API-KEY.', array( 'status' => 401 ) );
        }
        return true;
    }

    public static function verify_snapp_signature( string $secret, string $timestamp, string $signature, string $raw_body, int $tolerance = 300 ): bool {
        if ( $secret === '' || $timestamp === '' || $signature === '' ) {
            return false;
        }
        if ( abs( time() - (int) $timestamp ) > $tolerance ) {
            return false;
        }
        $expected = 'v1=' . hash_hmac( 'sha256', $timestamp . '.' . $raw_body, $secret );
        return hash_equals( $expected, $signature );
    }

    public function handle_snapp_webhook( WP_REST_Request $request ) {
        $raw_body  = (string) $request->get_body();
        $secret    = WSC_Settings::get_snapp_webhook_secret();
        $timestamp = (string) $request->get_header( 'x-webhook-timestamp' );
        $signature = (string) $request->get_header( 'x-webhook-signature' );

        if ( $secret !== '' && ! self::verify_snapp_signature( $secret, $timestamp, $signature, $raw_body ) ) {
            return new WP_REST_Response( array( 'status' => false, 'message' => 'Invalid webhook signature' ), 401 );
        }

        $decoded = json_decode( $raw_body, true );
        if ( ! is_array( $decoded ) ) {
            return new WP_REST_Response( array( 'status' => false, 'message' => 'Invalid JSON payload' ), 400 );
        }

        $vendor_account_id = $this->resolve_vendor_account_id( $request, $decoded );
        $events            = isset( $decoded['events'] ) && is_array( $decoded['events'] ) ? $decoded['events'] : array( $decoded );

        $results = array();
        foreach ( $events as $ev ) {
            if ( ! is_array( $ev ) ) {
                continue;
            }
            $type = strtoupper( trim( (string) ( $ev['type'] ?? ( $ev['event_type'] ?? '' ) ) ) );
            if ( $type === 'PING' ) {
                $results[] = array( 'type' => 'PING', 'status' => 'pong' );
                continue;
            }

            $data      = isset( $ev['data'] ) && is_array( $ev['data'] ) ? $ev['data'] : $ev;
            $event_row = array(
                'uuid'         => $ev['id'] ?? ( $data['uuid'] ?? '' ),
                'event_type'   => $type !== '' ? $type : strtoupper( trim( (string) ( $data['event_type'] ?? '' ) ) ),
                'order_number' => $data['order_number'] ?? ( $data['order']['order_number'] ?? '' ),
                'event_at'     => $data['event_at'] ?? ( $ev['occurred_at'] ?? current_time( 'mysql' ) ),
                'items'        => $data['items'] ?? ( $data['order']['items'] ?? array() ),
                'new_status'   => $data['new_status'] ?? null,
                'order'        => $data['order'] ?? null,
                'customer'     => $data['order']['customer'] ?? ( $data['customer'] ?? array() ),
            );

            $order_sync = WSC_Plugin::get_instance()->get_order_sync( $vendor_account_id );
            $results[]  = $order_sync->process_external_event( $event_row, true );
        }

        if ( WSC_Settings::is_central_oms_enabled() ) {
            $oms = new WSC_OMS_Client();
            $oms->dispatch_snapp_push_queue( 50, false );
            $oms->dispatch_woo_push_queue( 50 );
        }

        return new WP_REST_Response( array( 'status' => true, 'processed' => $results ), 200 );
    }

    public function handle_push_wakeup( WP_REST_Request $request ) {
        if ( ! WSC_Settings::is_central_oms_enabled() ) {
            return new WP_REST_Response( array( 'success' => true, 'skipped' => 'central_oms_disabled' ), 200 );
        }

        $body               = json_decode( (string) $request->get_body(), true ) ?: array();
        $high_priority_only = strtoupper( (string) ( $body['priority'] ?? '' ) ) === 'HIGH';

        $oms   = new WSC_OMS_Client();
        $snapp = $oms->dispatch_snapp_push_queue( 50, $high_priority_only );
        $woo   = $oms->dispatch_woo_push_queue( 50 );

        return new WP_REST_Response(
            array(
                'success' => true,
                'snapp'   => is_wp_error( $snapp ) ? $snapp->get_error_message() : $snapp,
                'woo'     => is_wp_error( $woo ) ? $woo->get_error_message() : $woo,
            ),
            200
        );
    }

    private function resolve_vendor_account_id( WP_REST_Request $request, array $payload ): int {
        $vid_param = $request->get_param( 'vendor_account_id' );
        if ( $vid_param !== null && (int) $vid_param > 0 ) {
            return (int) $vid_param;
        }
        $vcode = trim( (string) ( $request->get_param( 'vendor_code' ) ?? ( $payload['vendor_id'] ?? ( $payload['vendor_code'] ?? '' ) ) ) );
        if ( $vcode !== '' && class_exists( 'WSC_Vendor_Repository' ) ) {
            $repo = new WSC_Vendor_Repository();
            foreach ( $repo->get_all( false ) as $v ) {
                if ( (string) $v['vendor_code'] === $vcode || (string) $v['id'] === $vcode ) {
                    return (int) $v['id'];
                }
            }
        }
        return class_exists( 'WSC_Vendor_Repository' )
            ? (int) ( new WSC_Vendor_Repository() )->get_default_vendor_id()
            : 1;
    }
}
