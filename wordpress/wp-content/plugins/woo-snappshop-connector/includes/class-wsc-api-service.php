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
        $page     = max( 1, (int) $page );
        $per_page = max( 1, min( 50, (int) $per_page ) );
        return $this->send_vendor_request(
            'GET',
            'products',
            array(
                'page'     => $page,
                'per_page' => $per_page,
            ),
            null,
            'get_products_page',
            $retry
        );
    }

    /**
     * دریافت لیست تمام فروشگاه‌های متصل به توکن (GET /vendors)
     *
     * @param int $retry
     * @return array|WP_Error
     */
    public function get_vendors( $retry = self::MAX_RETRIES ) {
        return $this->send_api_request( 'GET', 'vendors', array(), null, 'get_vendors', $retry );
    }

    /**
     * دریافت جزئیات یک فروشگاه مشخص (GET /vendors/{vendor_id})
     *
     * @param string|null $vendor_id
     * @param int         $retry
     * @return array|WP_Error
     */
    public function get_vendor_details( $vendor_id = null, $retry = self::MAX_RETRIES ) {
        $vid = $vendor_id !== null ? trim( (string) $vendor_id ) : $this->get_vendor_code();
        if ( $vid === '' ) {
            return new WP_Error( 'no_vendor_id', __( 'شناسه فروشگاه (Vendor ID) اسنپ شاپ تنظیم نشده.', 'woo-snappshop-connector' ) );
        }
        return $this->send_api_request( 'GET', "vendors/{$vid}", array(), null, 'get_vendor_details', $retry );
    }

    /**
     * دریافت جزئیات محصول با مسیر استاندارد جدید v2.5.0: GET /vendors/{vendor_id}/products/{vpi}/details
     *
     * @param string $vpi   شناسه vendor_product_info_id
     * @param int    $retry
     * @return array|WP_Error
     */
    public function get_product_details_by_vpi( $vpi, $retry = self::MAX_RETRIES ) {
        $vpi = trim( (string) $vpi );
        if ( $vpi === '' ) {
            return new WP_Error( 'missing_vpi', __( 'شناسه vendor_product_info_id برای دریافت جزئیات محصول الزامی است.', 'woo-snappshop-connector' ) );
        }
        return $this->send_vendor_request(
            'GET',
            "products/{$vpi}/details",
            array(),
            null,
            'get_product_details',
            $retry
        );
    }

    /**
     * دریافت جزئیات یک محصول خاص از اسنپ شاپ
     * در اولویت اول از مسیر جدید /{vpi}/details استفاده می‌کند و در صورت نبود vpi در دیتابیس آن را جستجو می‌کند.
     *
     * @param string $product_id شناسه محصول در اسنپ (snapp_shop_id / id)
     * @param int    $retry      تعداد دفعات تلاش مجدد
     * @param string $vpi        (اختیاری) شناسه vendor_product_info_id
     * @return array|WP_Error
     */
    public function get_product_details( $product_id, $retry = self::MAX_RETRIES, $vpi = '' ) {
        $vpi = trim( (string) $vpi );
        if ( $vpi === '' && ! empty( $product_id ) && class_exists( 'WSC_Mapping_Repository' ) ) {
            $repo    = new WSC_Mapping_Repository();
            $mapping = $repo->get_by_snapp_id( trim( (string) $product_id ) );
            if ( $mapping && ! empty( $mapping->vendor_product_info_id ) ) {
                $vpi = trim( (string) $mapping->vendor_product_info_id );
            }
        }

        if ( $vpi !== '' ) {
            return $this->get_product_details_by_vpi( $vpi, $retry );
        }

        // Fallback موقت فقط برای رکوردهای قدیمی که هنوز vendor_product_info_id ندارند
        $product_id = trim( (string) $product_id );
        return $this->send_vendor_request(
            'GET',
            "products/{$product_id}",
            array(),
            null,
            'get_product_details',
            $retry
        );
    }

    public function patch_products( $products_payload, $retry = self::MAX_RETRIES ) {
        return $this->send_vendor_request(
            'PATCH',
            'products',
            array(),
            array( 'products' => array_values( (array) $products_payload ) ),
            'patch_products',
            $retry
        );
    }

    /**
     * به‌روزرسانی موجودی در حالت Stock-only واقعی (طبق بخش 2-2-3-1 مستندات v2.5.0)
     * کلیدهای قیمت/تخفیف به‌طور کامل حذف می‌شوند تا تخفیف‌های فعال حذف نشوند و سقف تخفیف خودکار اعمال شود.
     *
     * @param array $stock_items هر آیتم شامل stock و یکی از id / vendor_product_info_id / sku
     * @param int   $retry
     * @return array|WP_Error
     */
    public function patch_products_stock_only( array $stock_items, $retry = self::MAX_RETRIES ) {
        $forbidden = array( 'price', 'special_price', 'special_price_stock', 'special_price_start_at', 'special_price_end_at', 'active', 'gold_details' );
        $clean     = array();

        foreach ( $stock_items as $item ) {
            if ( ! is_array( $item ) || ! array_key_exists( 'stock', $item ) ) {
                continue;
            }
            $entry = array( 'stock' => max( 0, (int) $item['stock'] ) );
            foreach ( array( 'id', 'vendor_product_info_id', 'sku' ) as $id_key ) {
                if ( ! empty( $item[ $id_key ] ) ) {
                    $entry[ $id_key ] = (string) $item[ $id_key ];
                    break;
                }
            }
            if ( count( $entry ) < 2 ) {
                continue;
            }
            foreach ( $forbidden as $fk ) {
                unset( $entry[ $fk ] );
            }
            $clean[] = $entry;
        }

        if ( empty( $clean ) ) {
            return new WP_Error( 'empty_stock_payload', __( 'آیتم معتبری برای همگام‌سازی Stock-only وجود ندارد.', 'woo-snappshop-connector' ) );
        }

        return $this->patch_products( $clean, $retry );
    }

    /**
     * تغییر وضعیت فعال/غیرفعال محصول در حالت Active-only (طبق بخش 2-2-3-2 مستندات v2.5.0)
     *
     * @param array $active_items هر آیتم شامل active (bool) و یکی از id / vendor_product_info_id / sku
     * @param int   $retry
     * @return array|WP_Error
     */
    public function patch_products_active_only( array $active_items, $retry = self::MAX_RETRIES ) {
        $clean = array();
        foreach ( $active_items as $item ) {
            if ( ! is_array( $item ) || ! array_key_exists( 'active', $item ) || $item['active'] === null ) {
                continue;
            }
            $entry = array( 'active' => (bool) $item['active'] );
            foreach ( array( 'id', 'vendor_product_info_id', 'sku' ) as $id_key ) {
                if ( ! empty( $item[ $id_key ] ) ) {
                    $entry[ $id_key ] = (string) $item[ $id_key ];
                    break;
                }
            }
            if ( count( $entry ) < 2 ) {
                continue;
            }
            $clean[] = $entry;
        }

        if ( empty( $clean ) ) {
            return new WP_Error( 'empty_active_payload', __( 'آیتم معتبری برای تغییر وضعیت فعال بودن وجود ندارد.', 'woo-snappshop-connector' ) );
        }

        return $this->patch_products( $clean, $retry );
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
        $query = array();
        if ( ! empty( $cursor ) ) {
            $query['cursor'] = $cursor;
        }
        return $this->send_vendor_request( 'GET', 'orders/events', $query, null, 'get_order_events', $retry );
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
        return $this->send_vendor_request( 'GET', "orders/{$order_number}", array(), null, 'get_order_details', $retry );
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
        return $this->send_vendor_request( 'GET', 'orders', $query_args, null, 'get_orders_list', $retry );
    }

    // ======================== عملیات مدیریت سفارش‌ها (v2.5.0) ========================

    /**
     * دریافت لیست دلایل لغو / عدم تامین سفارش (بخش 2-3-4-1)
     */
    public function get_order_reasons( $delivery_type, $action, $retry = self::MAX_RETRIES ) {
        $allowed_types   = array( 'express', 'fbm', 'ship_by_seller', 'ship_by_seller_heavy', 'normal' );
        $allowed_actions = array( 'cancel', 'nfc' );
        $delivery_type   = sanitize_key( (string) $delivery_type );
        $action          = sanitize_key( (string) $action );

        if ( ! in_array( $delivery_type, $allowed_types, true ) || ! in_array( $action, $allowed_actions, true ) ) {
            return new WP_Error( 'invalid_reason_params', __( 'نوع ارسال یا عملیات برای دریافت دلایل معتبر نیست.', 'woo-snappshop-connector' ) );
        }

        return $this->send_api_request(
            'GET',
            "reasons/{$delivery_type}/{$action}",
            array(),
            null,
            'get_order_reasons',
            $retry
        );
    }

    // --- Express (2-3-5) ---

    public function get_express_orders( $params = array(), $retry = self::MAX_RETRIES ) {
        $query = $this->filter_order_list_query( $params, array( 'status', 'pickup_time', 'page', 'per_page' ) );
        return $this->send_vendor_request( 'GET', 'orders/express', $query, null, 'get_express_orders', $retry );
    }

    public function get_express_order_details( $order_number, $retry = self::MAX_RETRIES ) {
        $order_number = rawurlencode( trim( (string) $order_number ) );
        return $this->send_vendor_request( 'GET', "orders/express/{$order_number}", array(), null, 'get_express_order_details', $retry );
    }

    public function approve_express_order( $order_number, $pickup_time = '', $retry = self::MAX_RETRIES ) {
        $order_number = rawurlencode( trim( (string) $order_number ) );
        $body         = array();
        $pickup_time  = trim( (string) $pickup_time );
        if ( $pickup_time !== '' ) {
            $body['pickup_time'] = $pickup_time;
        }
        return $this->send_vendor_request( 'POST', "orders/express/{$order_number}/approve", array(), empty( $body ) ? null : $body, 'approve_express_order', $retry );
    }

    public function cancel_express_order( $order_number, $reason_id, $unavailable_inventory_products = array(), $retry = self::MAX_RETRIES ) {
        $order_number = rawurlencode( trim( (string) $order_number ) );
        $body         = $this->build_cancel_or_nfc_body( $reason_id, $unavailable_inventory_products );
        if ( is_wp_error( $body ) ) {
            return $body;
        }
        return $this->send_vendor_request( 'POST', "orders/express/{$order_number}/cancel", array(), $body, 'cancel_express_order', $retry );
    }

    public function nfc_express_order( $order_number, $reason_id, $unavailable_inventory_products = array(), $retry = self::MAX_RETRIES ) {
        $order_number = rawurlencode( trim( (string) $order_number ) );
        $body         = $this->build_cancel_or_nfc_body( $reason_id, $unavailable_inventory_products );
        if ( is_wp_error( $body ) ) {
            return $body;
        }
        return $this->send_vendor_request( 'POST', "orders/express/{$order_number}/nfc", array(), $body, 'nfc_express_order', $retry );
    }

    public function verify_express_pop( $order_number, $code, $retry = self::MAX_RETRIES ) {
        $order_number = rawurlencode( trim( (string) $order_number ) );
        $code         = trim( (string) $code );
        if ( ! preg_match( '/^\d{6,10}$/', $code ) ) {
            return new WP_Error( 'invalid_pop_code', __( 'کد تحویل POP باید عددی و بین ۶ تا ۱۰ رقم باشد.', 'woo-snappshop-connector' ) );
        }
        return $this->send_vendor_request( 'POST', "orders/express/{$order_number}/verify-pop", array(), array( 'code' => $code ), 'verify_express_pop', $retry );
    }

    // --- FBM (2-3-6) ---

    public function get_fbm_orders( $params = array(), $retry = self::MAX_RETRIES ) {
        $query = $this->filter_order_list_query( $params, array( 'status', 'pickup_time', 'page', 'per_page' ) );
        return $this->send_vendor_request( 'GET', 'orders/fbm', $query, null, 'get_fbm_orders', $retry );
    }

    public function approve_fbm_order( $order_number, $retry = self::MAX_RETRIES ) {
        $order_number = rawurlencode( trim( (string) $order_number ) );
        return $this->send_vendor_request( 'POST', "orders/fbm/{$order_number}/approve", array(), null, 'approve_fbm_order', $retry );
    }

    public function get_fbm_labels( $order_number, $retry = self::MAX_RETRIES ) {
        $order_number = rawurlencode( trim( (string) $order_number ) );
        return $this->send_vendor_request( 'GET', "orders/fbm/{$order_number}/labels", array(), null, 'get_fbm_labels', $retry );
    }

    public function create_fbm_labels( $order_number, $quantity = 1, $retry = self::MAX_RETRIES ) {
        $order_number = rawurlencode( trim( (string) $order_number ) );
        $quantity     = max( 1, (int) $quantity );
        return $this->send_vendor_request( 'POST', "orders/fbm/{$order_number}/labels", array(), array( 'quantity' => $quantity ), 'create_fbm_labels', $retry );
    }

    public function cancel_fbm_order( $order_number, $reason_id, $unavailable_inventory_products = array(), $retry = self::MAX_RETRIES ) {
        $order_number = rawurlencode( trim( (string) $order_number ) );
        $body         = $this->build_cancel_or_nfc_body( $reason_id, $unavailable_inventory_products );
        if ( is_wp_error( $body ) ) {
            return $body;
        }
        return $this->send_vendor_request( 'POST', "orders/fbm/{$order_number}/cancel", array(), $body, 'cancel_fbm_order', $retry );
    }

    // --- Ship by Seller (2-3-7) & Heavy (2-3-8) ---

    public function get_ship_by_seller_orders( $params = array(), $retry = self::MAX_RETRIES ) {
        $query = $this->filter_order_list_query( $params, array( 'status', 'delivery_date', 'query', 'cursor', 'per_page' ) );
        return $this->send_vendor_request( 'GET', 'orders/ship-by-seller', $query, null, 'get_ship_by_seller_orders', $retry );
    }

    public function approve_ship_by_seller_order( $order_number, $retry = self::MAX_RETRIES ) {
        $order_number = rawurlencode( trim( (string) $order_number ) );
        return $this->send_vendor_request( 'POST', "orders/ship-by-seller/{$order_number}/approve", array(), null, 'approve_ship_by_seller_order', $retry );
    }

    public function cancel_ship_by_seller_order( $order_number, $reason_id, $unavailable_inventory_products = array(), $retry = self::MAX_RETRIES ) {
        $order_number = rawurlencode( trim( (string) $order_number ) );
        $body         = $this->build_cancel_or_nfc_body( $reason_id, $unavailable_inventory_products );
        if ( is_wp_error( $body ) ) {
            return $body;
        }
        return $this->send_vendor_request( 'POST', "orders/ship-by-seller/{$order_number}/cancel", array(), $body, 'cancel_ship_by_seller_order', $retry );
    }

    public function get_ship_by_seller_heavy_orders( $params = array(), $retry = self::MAX_RETRIES ) {
        $query = $this->filter_order_list_query( $params, array( 'status', 'time_slot_start', 'time_slot_end', 'query', 'cursor', 'per_page' ) );
        return $this->send_vendor_request( 'GET', 'orders/ship-by-seller-heavy', $query, null, 'get_ship_by_seller_heavy_orders', $retry );
    }

    public function approve_ship_by_seller_heavy_order( $order_number, $retry = self::MAX_RETRIES ) {
        $order_number = rawurlencode( trim( (string) $order_number ) );
        return $this->send_vendor_request( 'POST', "orders/ship-by-seller-heavy/{$order_number}/approve", array(), null, 'approve_ship_by_seller_heavy_order', $retry );
    }

    public function cancel_ship_by_seller_heavy_order( $order_number, $reason_id, $unavailable_inventory_products = array(), $retry = self::MAX_RETRIES ) {
        $order_number = rawurlencode( trim( (string) $order_number ) );
        $body         = $this->build_cancel_or_nfc_body( $reason_id, $unavailable_inventory_products );
        if ( is_wp_error( $body ) ) {
            return $body;
        }
        return $this->send_vendor_request( 'POST', "orders/ship-by-seller-heavy/{$order_number}/cancel", array(), $body, 'cancel_ship_by_seller_heavy_order', $retry );
    }

    // --- Normal (2-3-9) ---

    public function get_normal_orders( $params = array(), $retry = self::MAX_RETRIES ) {
        $query = $this->filter_order_list_query( $params, array( 'pickup_time', 'query', 'page', 'per_page' ) );
        return $this->send_vendor_request( 'GET', 'orders/normal', $query, null, 'get_normal_orders', $retry );
    }

    public function get_normal_product_orders( $inventory_product_id, $params = array(), $retry = self::MAX_RETRIES ) {
        $inventory_product_id = rawurlencode( trim( (string) $inventory_product_id ) );
        $query                = $this->filter_order_list_query( $params, array( 'pickup_time', 'page', 'per_page' ) );
        return $this->send_vendor_request( 'GET', "orders/normal/{$inventory_product_id}", $query, null, 'get_normal_product_orders', $retry );
    }

    public function get_normal_rts_status( $pickup_time = '', $retry = self::MAX_RETRIES ) {
        $query       = array();
        $pickup_time = trim( (string) $pickup_time );
        if ( $pickup_time !== '' ) {
            $query['pickup_time'] = $pickup_time;
        }
        return $this->send_vendor_request( 'GET', 'orders/normal/rts-status', $query, null, 'get_normal_rts_status', $retry );
    }

    public function request_normal_ready_to_ship( $pickup_time = '', $vehicle_type = 'motorcycle', $retry = self::MAX_RETRIES ) {
        $body        = array();
        $pickup_time = trim( (string) $pickup_time );
        if ( $pickup_time !== '' ) {
            $body['pickup_time'] = $pickup_time;
        }
        $vehicle_type = in_array( $vehicle_type, array( 'motorcycle', 'pickup_truck' ), true ) ? $vehicle_type : 'motorcycle';
        $body['vehicle_type'] = $vehicle_type;

        return $this->send_vendor_request( 'POST', 'orders/normal/ready-to-ship', array(), $body, 'request_normal_ready_to_ship', $retry );
    }

    public function cancel_normal_order_item( $package_item_id, $reason_id, $retry = self::MAX_RETRIES ) {
        $package_item_id = rawurlencode( trim( (string) $package_item_id ) );
        $reason_id       = trim( (string) $reason_id );
        if ( $package_item_id === '' || $reason_id === '' ) {
            return new WP_Error( 'missing_cancel_params', __( 'شناسه آیتم بسته و دلیل لغو الزامی است.', 'woo-snappshop-connector' ) );
        }
        return $this->send_vendor_request( 'POST', "orders/normal/{$package_item_id}/cancel", array(), array( 'reason_id' => $reason_id ), 'cancel_normal_order_item', $retry );
    }

    // ======================== هسته ارسال درخواست و Retry ========================

    private function filter_order_list_query( array $params, array $allowed_keys ) {
        $out = array();
        foreach ( $allowed_keys as $k ) {
            if ( ! isset( $params[ $k ] ) ) {
                continue;
            }
            $val = $params[ $k ];
            if ( is_array( $val ) ) {
                $clean = array_values( array_filter( array_map( 'trim', array_map( 'strval', $val ) ), 'strlen' ) );
                if ( ! empty( $clean ) ) {
                    $out[ $k ] = $clean;
                }
            } else {
                $s = trim( (string) $val );
                if ( $s !== '' ) {
                    $out[ $k ] = $s;
                }
            }
        }
        return $out;
    }

    private function build_cancel_or_nfc_body( $reason_id, $unavailable_inventory_products = array() ) {
        $reason_id = trim( (string) $reason_id );
        if ( $reason_id === '' ) {
            return new WP_Error( 'missing_reason_id', __( 'شناسه دلیل (reason_id) الزامی است.', 'woo-snappshop-connector' ) );
        }
        $body = array( 'reason_id' => $reason_id );
        if ( is_array( $unavailable_inventory_products ) ) {
            $ids = array_values( array_unique( array_filter( array_map( 'trim', array_map( 'strval', $unavailable_inventory_products ) ), 'strlen' ) ) );
            if ( ! empty( $ids ) ) {
                $body['unavailable_inventory_products'] = $ids;
            }
        }
        return $body;
    }

    private function send_vendor_request( $method, $vendor_subpath, $query_args = array(), $body_data = null, $context = '', $retry = self::MAX_RETRIES ) {
        $vendor_id = $this->get_vendor_code();
        if ( empty( $vendor_id ) ) {
            return new WP_Error( 'no_vendor_id', __( 'شناسه فروشگاه (Vendor ID) اسنپ شاپ تنظیم نشده.', 'woo-snappshop-connector' ) );
        }
        $subpath = ltrim( (string) $vendor_subpath, '/' );
        return $this->send_api_request( $method, "vendors/{$vendor_id}/{$subpath}", $query_args, $body_data, $context, $retry );
    }

    private function send_api_request( $method, $path, $query_args = array(), $body_data = null, $context = '', $retry = self::MAX_RETRIES ) {
        $headers = $this->get_headers();
        if ( ! $headers ) {
            return new WP_Error( 'auth_failed', __( 'اطلاعات احراز هویت اسنپ شاپ کامل نیست.', 'woo-snappshop-connector' ) );
        }

        // رعایت پنجره انتظار 429 ذخیره‌شده برای این پنل
        $rl_key = $this->get_rate_limit_transient_key();
        if ( function_exists( 'get_transient' ) ) {
            $until = (int) get_transient( $rl_key );
            $wait  = $until - time();
            if ( $wait > 0 ) {
                if ( $wait <= 10 ) {
                    sleep( $wait );
                } else {
                    return new WP_Error(
                        'rate_limit',
                        sprintf( __( 'محدودیت نرخ درخواست اسنپ‌شاپ فعال است. لطفاً %d ثانیه دیگر تلاش کنید.', 'woo-snappshop-connector' ), $wait ),
                        array( 'retry_after' => $wait )
                    );
                }
            }
        }

        $url = rtrim( $this->base_url, '/' ) . '/' . ltrim( (string) $path, '/' );
        if ( ! empty( $query_args ) ) {
            $qs  = http_build_query( $query_args );
            $qs  = preg_replace( '/%5B\d+%5D=/', '%5B%5D=', $qs );
            $url .= ( strpos( $url, '?' ) === false ? '?' : '&' ) . $qs;
        }

        $args = array(
            'method'  => strtoupper( $method ),
            'headers' => $headers,
            'timeout' => 45,
        );

        if ( $body_data !== null ) {
            $encoded = wp_json_encode( $body_data );
            if ( $encoded === false ) {
                return new WP_Error( 'json_encode_failed', __( 'خطا در تبدیل داده به JSON.', 'woo-snappshop-connector' ) );
            }
            $args['body'] = $encoded;
        }

        $response = wp_remote_request( $url, $args );
        return $this->handle_response_with_retry( $response, (int) $retry, $url, $args, $context );
    }

    private function get_rate_limit_transient_key() {
        $code = $this->get_vendor_code();
        return 'wsc_rl_until_' . ( $code !== '' ? md5( $code ) : 'v_' . $this->get_vendor_account_id() );
    }

    /**
     * استخراج دقیق هدر Retry-After (پشتیبانی از ثانیه عددی، اعشاری، آرایه و HTTP-Date)
     *
     * @param mixed $header_value
     * @return int|null تعداد ثانیه انتظار یا null اگر نامعتبر/غایب باشد
     */
    public static function parse_retry_after_header( $header_value ) {
        if ( is_array( $header_value ) ) {
            $header_value = end( $header_value );
        }
        if ( $header_value === null || $header_value === '' ) {
            return null;
        }
        $raw = trim( (string) $header_value );
        if ( $raw === '' ) {
            return null;
        }
        if ( is_numeric( $raw ) ) {
            return max( 1, (int) ceil( (float) $raw ) );
        }
        $ts = strtotime( $raw );
        if ( $ts !== false ) {
            return max( 1, $ts - time() );
        }
        return null;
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

        // Rate Limit (429) — بررسی پیش از JSON تا پاسخ‌های غیرJSON یا خالی 429 هم هدر Retry-After را رعایت کنند
        if ( 429 === $http_code ) {
            $retry_after_raw = wp_remote_retrieve_header( $response, 'Retry-After' );
            if ( $retry_after_raw === '' || $retry_after_raw === null ) {
                $retry_after_raw = wp_remote_retrieve_header( $response, 'retry-after' );
            }
            $parsed_delay = self::parse_retry_after_header( $retry_after_raw );
            $delay        = $parsed_delay !== null ? $parsed_delay : 15;

            error_log( "WSC Rate limit (429) hit in {$context}. Retry-After: {$delay}s (raw=" . wp_json_encode( $retry_after_raw ) . ')' );

            if ( $delay > self::MAX_DELAY ) {
                if ( function_exists( 'set_transient' ) ) {
                    set_transient( $this->get_rate_limit_transient_key(), time() + $delay, $delay + 5 );
                }
                return new WP_Error(
                    'rate_limit',
                    sprintf( __( 'محدودیت نرخ درخواست (429). لطفاً %d ثانیه دیگر تلاش کنید.', 'woo-snappshop-connector' ), $delay ),
                    array( 'retry_after' => $delay, 'http_code' => 429 )
                );
            }

            if ( $retry > 0 ) {
                sleep( $delay );
                $next_response = wp_remote_request( $url, $args );
                return $this->handle_response_with_retry( $next_response, $retry - 1, $url, $args, $context );
            }

            if ( function_exists( 'set_transient' ) ) {
                set_transient( $this->get_rate_limit_transient_key(), time() + $delay, $delay + 5 );
            }
            return new WP_Error(
                'rate_limit',
                sprintf( __( 'محدودیت نرخ درخواست (429). لطفاً %d ثانیه دیگر تلاش کنید.', 'woo-snappshop-connector' ), $delay ),
                array( 'retry_after' => $delay, 'http_code' => 429 )
            );
        }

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
        $attempt = self::MAX_RETRIES - $retry_remaining + 1;
        $delay   = min( self::BASE_DELAY * $attempt, self::MAX_DELAY );
        error_log( "WSC Retry {$context}: retry #{$attempt} after {$delay} seconds" );
        sleep( $delay );

        $response = wp_remote_request( $url, $args );
        return $this->handle_response_with_retry( $response, $retry_remaining - 1, $url, $args, $context );
    }

    private function validate_response_schema( $data, $context ) {
        if ( ! is_array( $data ) ) {
            error_log( "WSC Schema Error in {$context}: response is not an array" );
            return new WP_Error( 'invalid_schema', __( 'ساختار پاسخ API نامعتبر است.', 'woo-snappshop-connector' ), array( 'data_type' => gettype( $data ) ) );
        }

        if ( isset( $data['status'] ) && $data['status'] === false ) {
            $msg = ! empty( $data['message'] ) ? (string) $data['message'] : __( 'درخواست از سمت اسنپ‌شاپ رد شد.', 'woo-snappshop-connector' );
            return new WP_Error( 'api_status_false', $msg, $data );
        }

        $list_data_contexts = array(
            'get_products_page',
            'get_vendors',
            'get_order_events',
            'get_orders_list',
            'get_order_reasons',
            'get_express_orders',
            'get_fbm_orders',
            'get_fbm_labels',
            'get_ship_by_seller_orders',
            'get_ship_by_seller_heavy_orders',
            'get_normal_orders',
        );
        if ( in_array( $context, $list_data_contexts, true ) ) {
            if ( ! isset( $data['data'] ) || ! is_array( $data['data'] ) ) {
                return new WP_Error( 'invalid_schema', __( 'ساختار پاسخ API فاقد آرایه data معتبر است.', 'woo-snappshop-connector' ) );
            }
            return $data;
        }

        $object_data_contexts = array(
            'get_vendor_details',
            'get_order_details',
            'get_product_details',
            'get_express_order_details',
            'get_normal_product_orders',
            'get_normal_rts_status',
        );
        if ( in_array( $context, $object_data_contexts, true ) ) {
            if ( ! isset( $data['data'] ) ) {
                return new WP_Error( 'invalid_schema', __( 'ساختار پاسخ API فاقد فیلد data است.', 'woo-snappshop-connector' ) );
            }
            return $data;
        }

        if ( ! isset( $data['data'] ) && ! isset( $data['status'] ) ) {
            return new WP_Error( 'invalid_schema', __( 'ساختار پاسخ API نامعتبر است.', 'woo-snappshop-connector' ) );
        }
        return $data;
    }
}
