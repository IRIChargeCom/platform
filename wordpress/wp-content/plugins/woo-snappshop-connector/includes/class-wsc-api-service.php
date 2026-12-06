<?php
/**
 * فایل: class-wsc-api-service.php
 * مسیر: woo-snappshop-connector/includes/class-wsc-api-service.php
 * 
 * کلاس اتصال به API اسنپ شاپ – نسخه مقاوم‌شده (Hardened)
 * 
 * امکانات:
 * - اعتبارسنجی JSON Decode
 * - اعتبارسنجی Schema پاسخ API
 * - Retry خودکار با Exponential Backoff برای خطاهای موقت (5xx، timeout، 429)
 * - مدیریت Rate Limit با استفاده از Retry-After
 * - لاگ کامل خطاها برای دیباگ
 * 
 * @package WooCommerce SnappShop Connector
 * @since 2.0.0
 * @author علی احمدزاده
 *
 * سرویس ارتباط با API اسنپ شاپ – شامل دریافت محصولات، به‌روزرسانی قیمت/موجودی و دریافت رویدادهای سفارش
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_API_Service {

    private $base_url = 'https://apix.snappshop.ir/automation/v1';
    private $options;
    private $vendor_account_id = 1;

    const MAX_RETRIES = 3;
    const BASE_DELAY = 2;
    const MAX_DELAY = 60;

    /**
     * @param WSC_Settings|array|null $config_source شیء تنظیمات یا آرایه مشخصات پنل
     */
    public function __construct( $config_source = null ) {
        if ( $config_source instanceof WSC_Settings ) {
            $this->options = $config_source->get_options();
            if ( class_exists( 'WSC_Vendor_Repository' ) ) {
                $repo    = new WSC_Vendor_Repository();
                $primary = $repo->get_primary();
                if ( $primary ) {
                    $this->vendor_account_id = (int) $primary['id'];
                    $this->options           = $primary;
                }
            }
        } elseif ( is_array( $config_source ) ) {
            $this->options           = $config_source;
            $this->vendor_account_id = isset( $config_source['id'] ) ? (int) $config_source['id'] : 1;
        } else {
            $this->options = function_exists( 'get_option' ) ? get_option( 'wsc_settings', array() ) : array();
        }
    }

    /**
     * دریافت نمونه سرویس API اختصاصی یک پنل (بر اساس vendor_account_id)
     *
     * @param int|null $vendor_account_id
     * @return self
     */
    public static function for_vendor( $vendor_account_id = null ) {
        if ( class_exists( 'WSC_Vendor_Repository' ) ) {
            $repo   = new WSC_Vendor_Repository();
            $vendor = $vendor_account_id ? $repo->get_by_id( $vendor_account_id ) : $repo->get_primary();
            if ( $vendor ) {
                return new self( $vendor );
            }
        }
        return new self( null );
    }

    /**
     * شناسه رکورد پنل جاری در جدول wp_wsc_vendors
     */
    public function get_vendor_account_id() {
        return (int) $this->vendor_account_id;
    }

    /**
     * کد فروشگاه اسنپ (Vendor ID) پنل جاری
     */
    public function get_vendor_code() {
        return isset( $this->options['api_vendor_id'] )
            ? (string) $this->options['api_vendor_id']
            : ( isset( $this->options['vendor_code'] ) ? (string) $this->options['vendor_code'] : '' );
    }

    private function get_headers() {
        $token = isset( $this->options['api_token'] ) ? $this->options['api_token'] : '';
        $user_agent = isset( $this->options['api_user_agent'] ) ? $this->options['api_user_agent'] : '';

        if ( empty( $token ) || empty( $user_agent ) ) {
            error_log( 'WSC Error: Snapp! Shop API Token or User-Agent is missing.' );
            return false;
        }

        return array(
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json',
            'User-Agent'    => $user_agent,
            'Authorization' => 'Bearer ' . $token,
        );
    }

    // ======================== محصولات ========================

    public function get_products_page( $page = 1, $retry = self::MAX_RETRIES, $per_page = 50 ) {
        $headers = $this->get_headers();
        if ( ! $headers ) {
            return new WP_Error( 'auth_failed', __( 'اطلاعات احراز هویت اسنپ شاپ کامل نیست.', 'woo-snappshop-connector' ) );
        }

        $vendor_id = isset( $this->options['api_vendor_id'] ) ? $this->options['api_vendor_id'] : '';
        if ( empty( $vendor_id ) ) {
            return new WP_Error( 'no_vendor_id', __( 'شناسه فروشگاه (Vendor ID) اسنپ شاپ تنظیم نشده.', 'woo-snappshop-connector' ) );
        }

        $page     = max( 1, (int) $page );
        $per_page = max( 1, min( 50, (int) $per_page ) );
        $url      = "{$this->base_url}/vendors/{$vendor_id}/products?page={$page}&per_page={$per_page}";
        $args     = array( 'headers' => $headers, 'timeout' => 45 );
        $response = wp_remote_get( $url, $args );
        return $this->handle_response_with_retry( $response, $retry, $url, $args, 'get_products_page' );
    }

    /**
     * دریافت جزئیات یک محصول خاص از اسنپ شاپ
     *
     * @param string $product_id شناسه محصول در اسنپ
     * @param int    $retry      تعداد دفعات تلاش مجدد
     * @return array|WP_Error
     */
    public function get_product_details( $product_id, $retry = self::MAX_RETRIES ) {
        $headers = $this->get_headers();
        if ( ! $headers ) {
            return new WP_Error( 'auth_failed', __( 'اطلاعات احراز هویت اسنپ شاپ کامل نیست.', 'woo-snappshop-connector' ) );
        }

        $vendor_id = isset( $this->options['api_vendor_id'] ) ? $this->options['api_vendor_id'] : '';
        if ( empty( $vendor_id ) ) {
            return new WP_Error( 'no_vendor_id', __( 'شناسه فروشگاه (Vendor ID) اسنپ شاپ تنظیم نشده.', 'woo-snappshop-connector' ) );
        }

        $url = "{$this->base_url}/vendors/{$vendor_id}/products/{$product_id}";
        $args = array( 'headers' => $headers, 'timeout' => 45 );
        $response = wp_remote_get( $url, $args );
        return $this->handle_response_with_retry( $response, $retry, $url, $args, 'get_product_details' );
    }

    public function patch_products( $products_payload, $retry = self::MAX_RETRIES ) {
        $headers = $this->get_headers();
        if ( ! $headers ) {
            return new WP_Error( 'auth_failed', __( 'اطلاعات احراز هویت اسنپ شاپ کامل نیست.', 'woo-snappshop-connector' ) );
        }

        $vendor_id = isset( $this->options['api_vendor_id'] ) ? $this->options['api_vendor_id'] : '';
        if ( empty( $vendor_id ) ) {
            return new WP_Error( 'no_vendor_id', __( 'شناسه فروشگاه (Vendor ID) اسنپ شاپ تنظیم نشده.', 'woo-snappshop-connector' ) );
        }
        
        $url = "{$this->base_url}/vendors/{$vendor_id}/products";
        $body = wp_json_encode( array( 'products' => $products_payload ) );
        if ( $body === false ) {
            return new WP_Error( 'json_encode_failed', 'خطا در تبدیل داده به JSON.' );
        }

        $args = array(
            'method'  => 'PATCH',
            'headers' => $headers,
            'body'    => $body,
            'timeout' => 45,
        );

        $response = wp_remote_request( $url, $args );
        return $this->handle_response_with_retry( $response, $retry, $url, $args, 'patch_products' );
    }

    // ======================== سفارشات ========================

    /**
     * دریافت رویدادهای سفارشات از API اسنپ شاپ
     * بر اساس مستندات: GET vendors/{vendor_id}/orders/events?cursor={cursor_value}
     *
     * @param string $cursor (اختیاری) نشانه دریافت صفحه بعدی رویدادها
     * @param int    $retry
     * @return array|WP_Error
     */
    public function get_order_events( $cursor = '', $retry = self::MAX_RETRIES ) {
        $headers = $this->get_headers();
        if ( ! $headers ) {
            return new WP_Error( 'auth_failed', __( 'اطلاعات احراز هویت اسنپ شاپ کامل نیست.', 'woo-snappshop-connector' ) );
        }

        $vendor_id = isset( $this->options['api_vendor_id'] ) ? $this->options['api_vendor_id'] : '';
        if ( empty( $vendor_id ) ) {
            return new WP_Error( 'no_vendor_id', __( 'شناسه فروشگاه (Vendor ID) اسنپ شاپ تنظیم نشده.', 'woo-snappshop-connector' ) );
        }

        $url = "{$this->base_url}/vendors/{$vendor_id}/orders/events";
        if ( ! empty( $cursor ) ) {
            $url = add_query_arg( array( 'cursor' => $cursor ), $url );
        }

        $args = array(
            'headers' => $headers,
            'timeout' => 45,
        );

        $response = wp_remote_get( $url, $args );
        return $this->handle_response_with_retry( $response, $retry, $url, $args, 'get_order_events' );
    }

    /**
     * دریافت جزئیات یک سفارش خاص از API اسنپ شاپ
     * بر اساس مستندات: GET vendors/{vendor_id}/orders/{order_number}
     *
     * @param string $order_number شماره سفارش
     * @param int    $retry
     * @return array|WP_Error
     */
    public function get_order_details( $order_number, $retry = self::MAX_RETRIES ) {
        $headers = $this->get_headers();
        if ( ! $headers ) {
            return new WP_Error( 'auth_failed', __( 'اطلاعات احراز هویت اسنپ شاپ کامل نیست.', 'woo-snappshop-connector' ) );
        }

        $vendor_id = isset( $this->options['api_vendor_id'] ) ? $this->options['api_vendor_id'] : '';
        if ( empty( $vendor_id ) ) {
            return new WP_Error( 'no_vendor_id', __( 'شناسه فروشگاه (Vendor ID) اسنپ شاپ تنظیم نشده.', 'woo-snappshop-connector' ) );
        }

        $url = "{$this->base_url}/vendors/{$vendor_id}/orders/{$order_number}";

        $args = array(
            'headers' => $headers,
            'timeout' => 45,
        );

        $response = wp_remote_get( $url, $args );
        return $this->handle_response_with_retry( $response, $retry, $url, $args, 'get_order_details' );
    }

    /**
     * دریافت لیست سفارشات از API اسنپ شاپ (با فیلترهای اختیاری تاریخ یا کرسر)
     * GET vendors/{vendor_id}/orders/
     *
     * @param array $params شامل start_date, end_date, cursor
     * @param int   $retry
     * @return array|WP_Error
     */
    public function get_orders_list( $params = array(), $retry = self::MAX_RETRIES ) {
        $headers = $this->get_headers();
        if ( ! $headers ) {
            return new WP_Error( 'auth_failed', __( 'اطلاعات احراز هویت اسنپ شاپ کامل نیست.', 'woo-snappshop-connector' ) );
        }

        $vendor_id = isset( $this->options['api_vendor_id'] ) ? $this->options['api_vendor_id'] : '';
        if ( empty( $vendor_id ) ) {
            return new WP_Error( 'no_vendor_id', __( 'شناسه فروشگاه (Vendor ID) اسنپ شاپ تنظیم نشده.', 'woo-snappshop-connector' ) );
        }

        $url = "{$this->base_url}/vendors/{$vendor_id}/orders";
        
        $query_args = array();
        if ( ! empty( $params['cursor'] ) ) {
            $query_args['cursor'] = $params['cursor'];
        }
        if ( ! empty( $params['start_date'] ) ) {
            $query_args['start_date'] = $params['start_date'];
        }
        if ( ! empty( $params['end_date'] ) ) {
            $query_args['end_date'] = $params['end_date'];
        }

        if ( ! empty( $query_args ) ) {
            $url = add_query_arg( $query_args, $url );
        }

        $args = array(
            'headers' => $headers,
            'timeout' => 45,
        );

        $response = wp_remote_get( $url, $args );
        return $this->handle_response_with_retry( $response, $retry, $url, $args, 'get_orders_list' );
    }

    // ======================== پردازش پاسخ و Retry ========================

    private function handle_response_with_retry( $response, $retry, $url, $args, $context ) {
        // خطاهای WP_Error (اتصال، timeout و ...)
        if ( is_wp_error( $response ) ) {
            error_log( "WSC WP_Error in {$context}: " . $response->get_error_message() );
            $retryable_errors = array( 'http_request_failed', 'timeout', 'connection_failed', 'curl_error' );
            if ( $retry > 0 && in_array( $response->get_error_code(), $retryable_errors, true ) ) {
                return $this->retry( $context, $url, $args, $retry );
            }
            return $response;
        }

        $http_code = wp_remote_retrieve_response_code( $response );
        $body      = wp_remote_retrieve_body( $response );

        // اعتبارسنجی JSON
        $data = json_decode( $body, true );
        if ( json_last_error() !== JSON_ERROR_NONE ) {
            $json_error = json_last_error_msg();
            error_log( "WSC JSON Decode Error (HTTP $http_code) in {$context}: $json_error" );
            if ( $retry > 0 ) {
                return $this->retry( $context, $url, $args, $retry );
            }
            return new WP_Error( 'json_decode_failed', __( 'پاسخ API قابل تجزیه نیست.', 'woo-snappshop-connector' ), array( 'http_code' => $http_code ) );
        }

        // Rate Limit (429)
        if ( 429 === $http_code ) {
            $retry_after = wp_remote_retrieve_header( $response, 'Retry-After' );
            $delay = is_numeric( $retry_after ) ? (int) $retry_after : 30;
            error_log( "WSC Rate limit hit in {$context}. Retry after: {$delay} seconds" );
            if ( $retry > 0 ) {
                sleep( min( $delay, self::MAX_DELAY ) );
                return $this->retry( $context, $url, $args, $retry - 1 );
            }
            return new WP_Error( 'rate_limit', __( 'محدودیت نرخ درخواست. لطفاً بعداً تلاش کنید.', 'woo-snappshop-connector' ), array( 'retry_after' => $delay ) );
        }

        // خطاهای سرور (5xx)
        if ( $http_code >= 500 && $http_code < 600 ) {
            error_log( "WSC Server Error (HTTP $http_code) in {$context}" );
            if ( $retry > 0 ) {
                return $this->retry( $context, $url, $args, $retry );
            }
            return new WP_Error( 'server_error_' . $http_code, __( 'خطای سرور اسنپ شاپ. لطفاً بعداً تلاش کنید.', 'woo-snappshop-connector' ), array( 'http_code' => $http_code ) );
        }

        // موفقیت (2xx)
        if ( $http_code >= 200 && $http_code < 300 ) {
            return $this->validate_response_schema( $data, $context );
        }

        // سایر خطاهای HTTP (4xx به جز 429)
        $message = isset( $data['message'] ) ? $data['message'] : __( 'خطای ناشناخته از API اسنپ شاپ', 'woo-snappshop-connector' );
        if ( 401 === $http_code ) {
            $message = __( 'خطای احراز هویت (401). توکن یا User-Agent شما نامعتبر است.', 'woo-snappshop-connector' );
        } elseif ( 403 === $http_code ) {
            $message = __( 'خطای دسترسی (403). شما مجوز انجام این عملیات را ندارید.', 'woo-snappshop-connector' );
        } elseif ( 404 === $http_code ) {
            $message = __( 'منبع درخواستی یافت نشد (404).', 'woo-snappshop-connector' );
        } elseif ( in_array( $http_code, array( 400, 422 ), true ) ) {
            if ( ! empty( $data['errors'] ) ) {
                $err_details = is_array( $data['errors'] ) ? wp_json_encode( $data['errors'], JSON_UNESCAPED_UNICODE ) : (string) $data['errors'];
                $message .= ' - ' . $err_details;
            }
        }
        error_log( "WSC API Error (HTTP $http_code) in {$context}: $message" );
        return new WP_Error( 'api_error_' . $http_code, $message, $data );
    }

    private function retry( $context, $url, $args, $retry_remaining ) {
        $delay = min( self::BASE_DELAY * ( self::MAX_RETRIES - $retry_remaining + 1 ), self::MAX_DELAY );
        error_log( "WSC Retry {$context}: retry #" . (self::MAX_RETRIES - $retry_remaining + 1) . " after {$delay} seconds" );
        sleep( $delay );
        
        if ( $context === 'get_products_page' ) {
            $page = $this->extract_page_from_url( $url );
            return $this->get_products_page( $page, $retry_remaining - 1 );
        } elseif ( $context === 'patch_products' ) {
            $payload = $this->extract_payload_from_args( $args );
            return $this->patch_products( $payload, $retry_remaining - 1 );
        } elseif ( $context === 'get_order_events' ) {
            $cursor = $this->extract_cursor_from_url( $url );
            return $this->get_order_events( $cursor, $retry_remaining - 1 );
        } elseif ( $context === 'get_order_details' ) {
            $order_number = $this->extract_order_number_from_url( $url );
            return $this->get_order_details( $order_number, $retry_remaining - 1 );
        } elseif ( $context === 'get_product_details' ) {
            $product_id = $this->extract_product_id_from_url( $url );
            return $this->get_product_details( $product_id, $retry_remaining - 1 );
        } elseif ( $context === 'get_orders_list' ) {
            $url_params = array();
            if ( preg_match( '/[&?]cursor=([^&]+)/', $url, $matches ) ) {
                $url_params['cursor'] = urldecode( $matches[1] );
            }
            if ( preg_match( '/[&?]start_date=([^&]+)/', $url, $matches ) ) {
                $url_params['start_date'] = urldecode( $matches[1] );
            }
            if ( preg_match( '/[&?]end_date=([^&]+)/', $url, $matches ) ) {
                $url_params['end_date'] = urldecode( $matches[1] );
            }
            return $this->get_orders_list( $url_params, $retry_remaining - 1 );
        }
        return new WP_Error( 'unknown_retry_context', 'Unknown context for retry' );
    }

    private function extract_product_id_from_url( $url ) {
        $parts = explode( '/', rtrim( $url, '/' ) );
        return end( $parts );
    }

    private function extract_page_from_url( $url ) {
        if ( preg_match( '/[&?]page=(\d+)/', $url, $matches ) ) {
            return (int) $matches[1];
        }
        return 1;
    }

    private function extract_payload_from_args( $args ) {
        if ( isset( $args['body'] ) ) {
            $body = json_decode( $args['body'], true );
            return isset( $body['products'] ) ? $body['products'] : array();
        }
        return array();
    }

    private function extract_cursor_from_url( $url ) {
        if ( preg_match( '/[&?]cursor=([^&]+)/', $url, $matches ) ) {
            return urldecode( $matches[1] );
        }
        return '';
    }

    private function extract_order_number_from_url( $url ) {
        $parts = explode( '/', rtrim( $url, '/' ) );
        return end( $parts );
    }

    private function validate_response_schema( $data, $context ) {
        if ( ! is_array( $data ) ) {
            error_log( "WSC Schema Error in {$context}: response is not an array" );
            return new WP_Error( 'invalid_schema', __( 'ساختار پاسخ API نامعتبر است.', 'woo-snappshop-connector' ), array( 'data_type' => gettype( $data ) ) );
        }

        if ( $context === 'get_products_page' ) {
            if ( ! isset( $data['data'] ) || ! is_array( $data['data'] ) ) {
                return new WP_Error( 'invalid_schema', __( 'ساختار پاسخ API فاقد داده محصولات است.', 'woo-snappshop-connector' ) );
            }
        } elseif ( $context === 'patch_products' ) {
            if ( ! isset( $data['data'] ) && ! isset( $data['status'] ) ) {
                return new WP_Error( 'invalid_schema', __( 'ساختار پاسخ API به‌روزرسانی نامعتبر است.', 'woo-snappshop-connector' ) );
            }
        } elseif ( $context === 'get_order_events' ) {
            if ( ! isset( $data['data'] ) || ! is_array( $data['data'] ) ) {
                return new WP_Error( 'invalid_schema', __( 'ساختار پاسخ API رویدادها نامعتبر است.', 'woo-snappshop-connector' ) );
            }
        } elseif ( $context === 'get_order_details' ) {
            if ( ! isset( $data['data'] ) ) {
                return new WP_Error( 'invalid_schema', __( 'ساختار پاسخ API جزئیات سفارش نامعتبر است.', 'woo-snappshop-connector' ) );
            }
        } elseif ( $context === 'get_product_details' ) {
            if ( ! isset( $data['data'] ) ) {
                return new WP_Error( 'invalid_schema', __( 'ساختار پاسخ API جزئیات محصول نامعتبر است.', 'woo-snappshop-connector' ) );
            }
        } elseif ( $context === 'get_orders_list' ) {
            if ( ! isset( $data['data'] ) || ! is_array( $data['data'] ) ) {
                return new WP_Error( 'invalid_schema', __( 'ساختار پاسخ API لیست سفارشات نامعتبر است.', 'woo-snappshop-connector' ) );
            }
        }
        return $data;
    }
}
