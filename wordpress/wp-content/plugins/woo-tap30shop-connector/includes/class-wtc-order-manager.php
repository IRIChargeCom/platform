<?php
// خروج در صورت دسترسی مستقیم
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * کلاس WTC_Order_Manager
 *
 * مسئول تمام منطق مربوط به سفارش‌ها برای مغایرت‌گیری:
 * 1. ثبت وضعیت‌های سفارشی (Pending, Shipped, Cancelled, Returned)
 * 2. افزودن یادداشت خودکار (Audit Trail) هنگام تغییر وضعیت
 */
class WTC_Order_Manager {

	public function __construct() {
		// افزودن وضعیت‌های سفارشی به لیست وضعیت‌های ووکامرس
		add_filter( 'wc_order_statuses', array( $this, 'add_custom_statuses_to_list' ) );
		
		// افزودن یادداشت خودکار هنگام تغییر وضعیت
		add_action( 'woocommerce_order_status_changed', array( $this, 'add_audit_note_on_status_change' ), 10, 4 );
	}

	/**
	 * 1. ثبت وضعیت‌های سفارش سفارشی در وردپرس
	 */
	public function register_custom_order_statuses() {
		register_post_status( 'wc-tap30-pending', array(
			'label'                     => __( 'در انتظار (تپسی ۳۰)', 'woo-tap30shop-connector' ),
			'public'                    => true,
			'exclude_from_search'       => false,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			'label_count'               => _n_noop( 'در انتظار (تپسی ۳۰) <span class="count">(%s)</span>', 'در انتظار (تپسی ۳۰) <span class="count">(%s)</span>', 'woo-tap30shop-connector' ),
		) );
		register_post_status( 'wc-tap30-shipped', array(
			'label'                     => __( 'ارسال شده (تپسی ۳۰)', 'woo-tap30shop-connector' ),
			'public'                    => true,
			'exclude_from_search'       => false,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			'label_count'               => _n_noop( 'ارسال شده (تپسی ۳۰) <span class="count">(%s)</span>', 'ارسال شده (تپسی ۳۰) <span class="count">(%s)</span>', 'woo-tap30shop-connector' ),
		) );
		register_post_status( 'wc-tap30-cancelled', array(
			'label'                     => __( 'لغو شده (تپسی ۳۰)', 'woo-tap30shop-connector' ),
			'public'                    => true,
			'exclude_from_search'       => false,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			'label_count'               => _n_noop( 'لغو شده (تپسی ۳۰) <span class="count">(%s)</span>', 'لغو شده (تپسی ۳۰) <span class="count">(%s)</span>', 'woo-tap30shop-connector' ),
		) );
		register_post_status( 'wc-tap30-returned', array(
			'label'                     => __( 'مرجوعی (تپسی ۳۰)', 'woo-tap30shop-connector' ),
			'public'                    => true,
			'exclude_from_search'       => false,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			'label_count'               => _n_noop( 'مرجوعی (تپسی ۳۰) <span class="count">(%s)</span>', 'مرجوعی (تپسی ۳۰) <span class="count">(%s)</span>', 'woo-tap30shop-connector' ),
		) );
	}

	/**
	 * 2. افزودن وضعیت‌های سفارشی به لیست کشویی ووکامرس
	 */
	public function add_custom_statuses_to_list( $order_statuses ) {
		// اضافه کردن وضعیت‌ها بعد از 'wc-processing'
		$new_statuses = array();
		foreach ( $order_statuses as $key => $status ) {
			$new_statuses[ $key ] = $status;
			if ( 'wc-processing' === $key ) {
				$new_statuses['wc-tap30-pending'] = __( 'در انتظار (تپسی ۳۰)', 'woo-tap30shop-connector' );
				$new_statuses['wc-tap30-shipped'] = __( 'ارسال شده (تپسی ۳۰)', 'woo-tap30shop-connector' );
				$new_statuses['wc-tap30-cancelled'] = __( 'لغو شده (تپسی ۳۰)', 'woo-tap30shop-connector' );
				$new_statuses['wc-tap30-returned'] = __( 'مرجوعی (تپسی ۳۰)', 'woo-tap30shop-connector' );
			}
		}
		return $new_statuses;
	}

	/**
	 * 3. افزودن یادداشت خودکار (Audit Trail)
	 * @param int $order_id
	 * @param string $old_status
	 * @param string $new_status
	 * @param WC_Order $order
	 */
	public function add_audit_note_on_status_change( $order_id, $old_status, $new_status, $order ) {
		$tap30_statuses = array(
			'wc-tap30-pending',
			'wc-tap30-shipped',
			'wc-tap30-cancelled',
			'wc-tap30-returned',
		);

		// اگر وضعیت جدید یکی از وضعیت‌های تپسی ۳۰ است
		if ( in_array( $new_status, $tap30_statuses ) ) {
			// اگر وضعیت قبلی هم یکی از وضعیت‌های تپسی بود، برای جلوگیری از یادداشت تکراری در زمان ایجاد، چک می‌کنیم
			if ( $old_status === $new_status && $order->get_meta('_tap30_order_just_created') === 'yes' ) {
				$order->delete_meta_data('_tap30_order_just_created');
				return;
			}

			$status_label = wc_get_order_status_name( $new_status );
			$note = sprintf(
				__( 'وضعیت سفارش به %s تغییر یافت. (تغییر از %s)', 'woo-tap30shop-connector' ),
				$status_label,
				wc_get_order_status_name( $old_status )
			);
			
			// افزودن یادداشت خصوصی به سفارش
			$order->add_order_note( $note, false, false ); // is_customer_note = false, added_by_user = false
		}
	}

	/**
	 * [GEMINI] - ایجاد سفارش جدید از داده‌های وب‌هوک تپسی۳۰
	 *
	 * @param array $payload داده‌های خام از وب‌هوک.
	 * @return int|WP_Error ID سفارش جدید در صورت موفقیت، یا آبجکت خطا.
	 */
	public function create_order_from_webhook( $payload ) {
		// 1. اعتبارسنجی داده‌های ورودی وب‌هوک
		$order_detail = $payload['orderDetail'] ?? [];
		$items = $payload['items'] ?? [];

		if ( empty( $order_detail['orderId'] ) || empty($items) ) {
			return new WP_Error( 'invalid_payload', 'Payload وب‌هوک ناقص است (فاقد orderId یا items).' );
		}
		// بر اساس منطق جدید، فقط خریدها را پردازش می‌کنیم
		if ( (int) ($order_detail['changeType'] ?? 0) !== 1 ) {
			return new WP_Error( 'not_a_purchase', 'این وب‌هوک مربوط به خرید جدید نیست. ChangeType: ' . ($order_detail['changeType'] ?? 'N/A') );
		}

		$tap30_order_id = $order_detail['orderId'];

		// 2. جلوگیری از ثبت سفارش تکراری
		$existing_orders = wc_get_orders( array(
			'meta_key'   => '_wtc_tap30_order_id',
			'meta_value' => $tap30_order_id,
			'limit'      => 1,
		) );

		if ( ! empty( $existing_orders ) ) {
			return new WP_Error( 'duplicate_order', 'سفارش با شناسه تپسی ' . $tap30_order_id . ' قبلا ثبت شده است.' );
		}

		try {
			// 3. ایجاد سفارش جدید در ووکامرس
			$order = wc_create_order();
			if ( is_wp_error( $order ) ) {
				throw new Exception( 'خطا در ایجاد سفارش ووکامرس: ' . $order->get_error_message() );
			}

			// 4. افزودن محصولات به سفارش بر اساس payload وب‌هوک
			foreach ( $items as $item ) {
				$sku = $item['productId'] ?? null;
				// بر اساس منطق جدید، تعداد فروش رفته یک عدد منفی است
				$quantity = isset($item['quantity']) ? abs( (int) $item['quantity'] ) : 0;
				
				if ( !empty($sku) && $quantity > 0 ) {
					$product_id = wc_get_product_id_by_sku( $sku );
					if ( $product_id > 0 ) {
						$product = wc_get_product($product_id);
						
						// تبدیل قیمت‌ها از ریال (API تپسی) به تومان (ووکامرس)
						$original_price_toman = ($item['originalPrice'] ?? 0) / 10;
						$final_price_toman = ($item['finalPrice'] ?? 0) / 10;

						$order->add_product( $product, $quantity, array(
							'subtotal' => $original_price_toman,
							'total'    => $final_price_toman,
						) );
					} else {
						$note = sprintf('محصول با SKU "%s" در ووکامرس یافت نشد و به سفارش اضافه نگردید.', $sku);
						$order->add_order_note( $note );
					}
				}
			}

			// 5. ثبت اطلاعات مشتری و آدرس
			$address = array(
				'first_name' => $order_detail['customerFirstName'] ?? 'نامشخص',
				'last_name'  => $order_detail['customerLastName'] ?? '',
				'address_1'  => $order_detail['deliveryAddress'] ?? '',
				'city'       => '',
				'state'      => '',
				'postcode'   => '',
				'country'    => 'IR',
				'email'      => '',
				'phone'      => $order_detail['customerMobile'] ?? '',
			);
			$order->set_address( $address, 'billing' );
			$order->set_address( $address, 'shipping' );

			// 6. ثبت شناسه‌های تپسی برای رهگیری
			$order->update_meta_data( '_wtc_tap30_order_id', $tap30_order_id );
			$order->update_meta_data( '_wtc_tap30_order_number', $order_detail['orderNumber'] ?? '' );
			$order->update_meta_data( '_wtc_tap30_payload_full', wp_json_encode($payload, JSON_UNESCAPED_UNICODE) );

			// 7. محاسبه مجموع و ذخیره سفارش
			$order->calculate_totals();
			$order->set_status( 'wc-processing', 'سفارش جدید از طریق وب‌هوک تپسی ۳۰ ثبت شد.' );
			$order->save();

			return $order->get_id();

		} catch ( Exception $e ) {
			return new WP_Error( 'order_creation_failed', $e->getMessage() );
		}
	}
}