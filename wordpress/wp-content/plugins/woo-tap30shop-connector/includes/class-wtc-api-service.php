<?php // File: woo-tap30shop-connector/includes/class-wtc-api-service.php
// خروج در صورت دسترسی مستقیم
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * کلاس WTC_API_Service
 *
 * این کلاس مسئول تمام ارتباطات با API تپسی۳۰ است.
 * بازنویسی شده بر اساس مستندات Postman تپسی۳۰.
 */
class WTC_API_Service {

	private $base_url = 'https://vendorgw.tapsi.shop/Web/Hub/vendors/v1';
	private $options; // این اکنون آرایه تنظیمات است

	/**
	 * @param array $options_snapshot یک اسنپ‌شات از تنظیمات برای جلوگیری از race condition.
	 */
	public function __construct( $options_snapshot ) {
		$this->options = $options_snapshot;
	}

	/**
	 * دریافت هدرهای لازم برای احراز هویت
	 * @return array|WP_Error
	 */
	private function get_headers() {
		$token = isset( $this->options['api_token'] ) ? $this->options['api_token'] : '';

		if ( empty( $token ) ) {
			return new WP_Error( 'auth_failed', __( 'توکن دسترسی (Bearer Token) در تنظیمات افزونه وارد نشده است.', 'woo-tap30shop-connector' ) );
		}

		return array(
			'Content-Type'                => 'application/json',
			'accept'                      => 'text/plain',
			'client-name'                 => 'Swagger on HIT.Hastim.Hub.Endpoints.WebApi',
			'client-version'              => '1.0.0.0',
			'TapsiShop.Hub.Authorization' => $token,
		);
	}
	
	/**
	 * تست اتصال به API (GET)
	 * با درخواست یک محصول، اتصال را تست می‌کند.
	 * @return array|WP_Error
	 */
	public function test_connection() {
		// برای تست، فقط یک محصول را درخواست می‌کنیم.
		return $this->get_products_page( 1, 1 );
	}

	/**
	 * تست آپدیت به API (PUT) با SKU داینامیک
	 * @param string $sku
	 * @return array|WP_Error
	 */
	public function test_put_request( $sku ) {
		if ( empty( $sku ) ) {
			return new WP_Error( 'missing_sku', 'SKU برای تست ارائه نشده است.' );
		}

		// برای تست، از قیمت‌ها و موجودی ثابت استفاده می‌کنیم اما SKU داینامیک است
		$test_payload = array(
			array(
				'id'         => $sku,
				'stock'      => 5,
				'price'      => 15000, // originalPrice
				'specialprice' => 10000, // finalPrice
			)
		);
		
		return $this->put_products( $test_payload );
	}

	/**
	 * دریافت لیست محصولات از تپسی۳۰
	 * @param int $page شماره صفحه
	 * @param int $per_page تعداد آیتم در هر صفحه
	 * @return array|WP_Error
	 */
	public function get_products_page( $page = 1, $per_page = 50 ) {
		$headers = $this->get_headers();
		if ( is_wp_error( $headers ) ) {
			return $headers;
		}
		
		$url = "{$this->base_url}/products/{$page}/{$per_page}";

		$response = wp_remote_get( $url, array(
			'headers' => $headers,
			'timeout' => 30,
		) );

		return $this->handle_response( $response );
	}

	/**
	 * ارسال آپدیت دسته‌ای قیمت و موجودی با متد PUT
	 *
	 * @author Gemini
	 * @since 1.2.0
	 *
	 * بر اساس مستندات curl ارائه شده توسط کاربر:
	 * curl --location 'https://vendorgw.tapsi.shop/web/hub/vendors/v1/products' \
	 * --request 'PUT' \
	 * --header 'Content-Type: application/json' \
	 * --header 'TapsiShop.Hub.Authorization: {{token}}' \
	 * --data '{
	 *   "products": [
	 *     {
	 *       "id": "the sku of your product",
	 *       "stock": 10,
	 *       "price": 20000,
	 *       "specialprice": 10000,
	 *       "referenceCode": "your request reference code"
	 *     }
	 *   ]
	 * }'
	 *
	 * توضیحات کاربر:
	 * - 'price' در payload همان 'originalPrice' (قیمت اصلی) است.
	 * - 'specialprice' در payload همان 'finalPrice' (قیمت نهایی) است.
	 *
	 * @param array $products_payload آرایه‌ای از محصولات برای آپدیت
	 * @return array|WP_Error
	 */
	public function put_products( $products_payload ) {
		$headers = $this->get_headers();
		if ( is_wp_error( $headers ) ) {
			return $headers;
		}
		
		$url = "{$this->base_url}/products";
		
		// بر اساس مستندات جدید، بدنه درخواست یک آبجکت با کلید 'products' است.
		$body = wp_json_encode( array( 'products' => $products_payload ) );

		$response = wp_remote_request( $url, array(
			'method'  => 'PUT',
			'headers' => $headers,
			'body'    => $body,
			'timeout' => 45,
		) );

		return $this->handle_response( $response );
	}

	/**
	 * [جدید] دریافت اطلاعات یک سفارش خاص از تپسی ۳۰
	 * @param string $order_id شناسه سفارش در تپسی ۳۰
	 * @return array|WP_Error
	 */
	public function get_order_by_id( $order_id ) {
		$headers = $this->get_headers();
		if ( is_wp_error( $headers ) ) {
			return $headers;
		}
		
		$url = "{$this->base_url}/orders/{$order_id}";

		$response = wp_remote_get( $url, array(
			'headers' => $headers,
			'timeout' => 30,
		) );

		return $this->handle_response( $response );
	}


	/**
	 * مدیریت پاسخ‌های API
	 * @param array|WP_Error $response
	 * @return array|WP_Error
	 */
	private function handle_response( $response ) {
		if ( is_wp_error( $response ) ) {
			$error_message = $response->get_error_message();
			wtc_log_to_db( 'WTC WP_Error: ' . $error_message );
			return new WP_Error('http_request_failed', sprintf( __( 'خطای اتصال وردپرس: %s', 'woo-tap30shop-connector' ), $error_message ) );
		}

		$http_code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		// لاگ کردن درخواست برای دیباگ
		$log_message = sprintf("API Response | Code: %s | Body: %s", $http_code, wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
		wtc_log_to_db($log_message);

		if ( $http_code >= 200 && $http_code < 300 ) {
			return $data;
		}
		
		// مدیریت خطاهای رایج
		$error_message_key = 'message';
		if (isset($data['errors']) && is_array($data['errors'])) {
			// اگر ساختار خطا به صورت { "errors": { "field": ["message"] } } باشد
			$first_error = reset($data['errors']);
			$message = is_array($first_error) ? reset($first_error) : __( 'خطای ناشناخته از API تپسی۳۰', 'woo-tap30shop-connector' );
		} else {
			$message = isset( $data[$error_message_key] ) ? $data[$error_message_key] : __( 'خطای ناشناخته از API تپسی۳۰', 'woo-tap30shop-connector' );
		}
		
		if ( $http_code === 401 ) {
			$message = __( 'خطای احراز هویت (401). توکن دسترسی شما نامعتبر است.', 'woo-tap30shop-connector' );
		}
		if ( $http_code === 404 ) {
			$message = __( 'خطای (404). آدرس API یافت نشد.', 'woo-tap30shop-connector' );
		}
		if ( $http_code === 422 ) {
			$message = __( 'خطای اعتبارسنجی (422). داده‌های ارسالی نامعتبر است. جزئیات: ', 'woo-tap30shop-connector' ) . $message;
		}
		
		wtc_log_to_db( "WTC Tap30 API Error (HTTP $http_code): " . $message );
		return new WP_Error( 'api_error_' . $http_code, $message, $data );
	}
}
