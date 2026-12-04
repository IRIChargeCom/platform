<?php
/**
 * Live Uncached REST API & AJAX Endpoints + WooCommerce Cart Integration.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Vianza_Rest_Ajax {

	const REST_NS = 'vianza/v1';

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		add_action( 'wp_ajax_vianza_studio_summary', array( $this, 'ajax_get_summary' ) );
		add_action( 'wp_ajax_nopriv_vianza_studio_summary', array( $this, 'ajax_get_summary' ) );

		add_action( 'wp_ajax_vianza_studio_filters', array( $this, 'ajax_get_filters' ) );
		add_action( 'wp_ajax_nopriv_vianza_studio_filters', array( $this, 'ajax_get_filters' ) );

		add_action( 'wp_ajax_vianza_studio_products', array( $this, 'ajax_get_products' ) );
		add_action( 'wp_ajax_nopriv_vianza_studio_products', array( $this, 'ajax_get_products' ) );

		add_action( 'wp_ajax_vianza_add_to_cart', array( $this, 'ajax_add_to_cart' ) );
		add_action( 'wp_ajax_nopriv_vianza_add_to_cart', array( $this, 'ajax_add_to_cart' ) );

		// Gift wrap cart & order display for celebration occasion.
		add_filter( 'woocommerce_get_item_data', array( $this, 'display_gift_wrap_cart_item' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'save_gift_wrap_order_item' ), 10, 4 );
	}

	/**
	 * Register REST API routes with no-cache headers.
	 */
	public function register_rest_routes() {
		register_rest_route(
			self::REST_NS,
			'/summary',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'rest_get_summary' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::REST_NS,
			'/filters',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'rest_get_filters' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::REST_NS,
			'/products',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'rest_get_products' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Build uncached REST response.
	 *
	 * @param array $data Payload data.
	 * @return \WP_REST_Response
	 */
	private function uncached_rest_response( $data ) {
		$response = new WP_REST_Response( $data, 200 );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	/**
	 * REST: Category live counts.
	 *
	 * @return \WP_REST_Response
	 */
	public function rest_get_summary() {
		return $this->uncached_rest_response(
			array(
				'categories' => Vianza_Catalog::get_category_summary(),
				'timestamp'  => current_time( 'timestamp' ),
			)
		);
	}

	/**
	 * REST: Step 2 sizes/occasions/gender counts.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function rest_get_filters( $request ) {
		$cat    = sanitize_key( $request->get_param( 'category' ) ?: 'slippers' );
		$gender = sanitize_title( $request->get_param( 'gender' ) ?: 'all' );
		return $this->uncached_rest_response( Vianza_Catalog::get_step2_filters( $cat, $gender ) );
	}

	/**
	 * REST: Step 3 live products.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function rest_get_products( $request ) {
		$params = array(
			'category'     => $request->get_param( 'category' ) ?: 'slippers',
			'gender'       => $request->get_param( 'gender' ) ?: 'all',
			'size'         => $request->get_param( 'size' ) ?: '',
			'bag_occasion' => $request->get_param( 'bag_occasion' ) ?: 'all',
			'tab'          => $request->get_param( 'tab' ) ?: 'bestsellers',
			'limit'        => $request->get_param( 'limit' ) ?: 24,
		);
		return $this->uncached_rest_response( Vianza_Catalog::get_live_products( $params ) );
	}

	/**
	 * AJAX fallback: Step 1 category summary.
	 */
	public function ajax_get_summary() {
		nocache_headers();
		wp_send_json_success(
			array(
				'categories' => Vianza_Catalog::get_category_summary(),
				'timestamp'  => current_time( 'timestamp' ),
			)
		);
	}

	/**
	 * AJAX fallback: Step 2 filters.
	 */
	public function ajax_get_filters() {
		nocache_headers();
		$cat    = isset( $_GET['category'] ) ? sanitize_key( wp_unslash( $_GET['category'] ) ) : 'slippers';
		$gender = isset( $_GET['gender'] ) ? sanitize_title( wp_unslash( $_GET['gender'] ) ) : 'all';
		wp_send_json_success( Vianza_Catalog::get_step2_filters( $cat, $gender ) );
	}

	/**
	 * AJAX fallback: Step 3 products.
	 */
	public function ajax_get_products() {
		nocache_headers();
		$params = array(
			'category'     => isset( $_GET['category'] ) ? sanitize_key( wp_unslash( $_GET['category'] ) ) : 'slippers',
			'gender'       => isset( $_GET['gender'] ) ? sanitize_title( wp_unslash( $_GET['gender'] ) ) : 'all',
			'size'         => isset( $_GET['size'] ) ? sanitize_text_field( wp_unslash( $_GET['size'] ) ) : '',
			'bag_occasion' => isset( $_GET['bag_occasion'] ) ? sanitize_key( wp_unslash( $_GET['bag_occasion'] ) ) : 'all',
			'tab'          => isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'bestsellers',
			'limit'        => isset( $_GET['limit'] ) ? absint( $_GET['limit'] ) : 24,
		);
		wp_send_json_success( Vianza_Catalog::get_live_products( $params ) );
	}

	/**
	 * AJAX: Add exact product_id & variation_id to WooCommerce cart.
	 */
	public function ajax_add_to_cart() {
		nocache_headers();

		if ( ! function_exists( 'WC' ) ) {
			wp_send_json_error( array( 'message' => 'ووکامرس فعال نیست.' ), 500 );
		}

		if ( null === WC()->cart ) {
			wc_load_cart();
		}

		$product_id   = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
		$variation_id = isset( $_POST['variation_id'] ) ? absint( $_POST['variation_id'] ) : 0;
		$cross_id     = isset( $_POST['cross_sell_id'] ) ? absint( $_POST['cross_sell_id'] ) : 0;
		$cross_var_id = isset( $_POST['cross_sell_var_id'] ) ? absint( $_POST['cross_sell_var_id'] ) : 0;
		$gift_wrap    = ! empty( $_POST['gift_wrap'] );

		if ( ! $product_id ) {
			wp_send_json_error( array( 'message' => 'شناسه محصول نامعتبر است.' ), 400 );
		}

		$product = wc_get_product( $product_id );
		if ( ! $product || 'publish' !== $product->get_status() ) {
			wp_send_json_error( array( 'message' => 'محصول یافت نشد.' ), 404 );
		}

		$var_attrs = array();
		if ( $variation_id > 0 ) {
			$variation = wc_get_product( $variation_id );
			if ( ! $variation || ! $variation->is_in_stock() || ( $variation->managing_stock() && (int) $variation->get_stock_quantity() <= 0 ) ) {
				wp_send_json_error( array( 'message' => 'متاسفانه این سایز یا رنگ هم‌اکنون ناموجود شده است.' ), 409 );
			}
			foreach ( $variation->get_attributes() as $k => $v ) {
				$var_attrs[ 'attribute_' . $k ] = $v;
			}
		} elseif ( ! $product->is_in_stock() || ( $product->managing_stock() && (int) $product->get_stock_quantity() <= 0 ) ) {
			wp_send_json_error( array( 'message' => 'متاسفانه این محصول هم‌اکنون ناموجود است.' ), 409 );
		}

		$cart_item_data = array();
		if ( $gift_wrap ) {
			$cart_item_data['vianza_gift_wrap'] = 'بسته‌بندی هدیه رایگان ویانزا';
		}

		$added = WC()->cart->add_to_cart( $product_id, 1, $variation_id, $var_attrs, $cart_item_data );
		if ( ! $added ) {
			wp_send_json_error( array( 'message' => 'امکان افزودن به سبد خرید وجود نداشت. لطفاً صفحه محصول را بررسی کنید.' ), 400 );
		}

		if ( $cross_id > 0 ) {
			$cross_attrs = array();
			if ( $cross_var_id > 0 ) {
				$cv = wc_get_product( $cross_var_id );
				if ( $cv && $cv->is_in_stock() ) {
					foreach ( $cv->get_attributes() as $k => $v ) {
						$cross_attrs[ 'attribute_' . $k ] = $v;
					}
					WC()->cart->add_to_cart( $cross_id, 1, $cross_var_id, $cross_attrs );
				}
			} else {
				$cp = wc_get_product( $cross_id );
				if ( $cp && $cp->is_in_stock() ) {
					WC()->cart->add_to_cart( $cross_id, 1 );
				}
			}
		}

		WC()->cart->calculate_totals();

		wp_send_json_success(
			array(
				'cartCount'   => WC()->cart->get_cart_contents_count(),
				'cartUrl'     => wc_get_cart_url(),
				'checkoutUrl' => wc_get_checkout_url(),
			)
		);
	}

	/**
	 * Show free gift wrap choice in WooCommerce cart/checkout.
	 *
	 * @param array $item_data Cart item data.
	 * @param array $cart_item Cart item array.
	 * @return array
	 */
	public function display_gift_wrap_cart_item( $item_data, $cart_item ) {
		if ( ! empty( $cart_item['vianza_gift_wrap'] ) ) {
			$item_data[] = array(
				'key'   => 'هدیه ویانزا',
				'value' => sanitize_text_field( $cart_item['vianza_gift_wrap'] ),
			);
		}
		return $item_data;
	}

	/**
	 * Persist gift wrap selection on order line item.
	 *
	 * @param \WC_Order_Item_Product $item          Order item.
	 * @param string                 $cart_item_key Cart key.
	 * @param array                  $values        Cart item values.
	 * @param \WC_Order              $order         Order object.
	 */
	public function save_gift_wrap_order_item( $item, $cart_item_key, $values, $order ) {
		if ( ! empty( $values['vianza_gift_wrap'] ) ) {
			$item->add_meta_data( 'بسته‌بندی هدیه', sanitize_text_field( $values['vianza_gift_wrap'] ), true );
		}
	}
}
