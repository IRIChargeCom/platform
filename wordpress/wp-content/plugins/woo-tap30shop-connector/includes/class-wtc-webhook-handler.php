<?php
// خروج در صورت دسترسی مستقیم
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * کلاس WTC_Webhook_Handler
 *
 * این کلاس مسئولیت مدیریت تمام درخواست‌های ورودی از وب‌هوک تپسی۳۰ را بر عهده دارد.
 * - ثبت مسیر REST API
 * - اعتبارسنجی درخواست
 * - لاگ کردن درخواست
 * - فراخوانی Order Manager برای ایجاد سفارش
 */
class WTC_Webhook_Handler {

	/**
	 * فضای نام REST API
	 * @var string
	 */
	protected $namespace = 'wtc/v1';

	/**
	 * نام مسیر
	 * @var string
	 */
	protected $rest_base = 'webhook';

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * ثبت مسیرهای REST API
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE, // این همان POST است
					'callback'            => array( $this, 'handle_request' ),
					'permission_callback' => '__return_true', // اعتبارسنجی توکن در داخل callback انجام می‌شود
				),
			)
		);
	}

	/**
	 * مدیریت درخواست ورودی وب‌هوک
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response
	 */
	public function handle_request( $request ) {
		$log_repo = new WTC_Webhook_Log_Repository();
		$headers = $request->get_headers();
		$body = $request->get_body();
		$log_id = null;

		try {
			// 1. اعتبارسنجی توکن
			$options = get_option('wtc_settings');
			$saved_token = isset($options['webhook_token']) ? trim($options['webhook_token']) : '';
			$received_token = $request->get_header('tapsishop_hub_webhook_authorization');

			if ( empty($saved_token) || empty($received_token) || ! hash_equals( $saved_token, $received_token ) ) {
				$log_id = $log_repo->log_request($headers, $body, 'unauthenticated', 'توکن اعتبارسنجی نامعتبر یا خالی است.');
				throw new Exception( 'Authentication failed.', 401 );
			}

			// 2. لاگ کردن درخواست معتبر
			$log_id = $log_repo->log_request($headers, $body, 'received', 'درخواست با موفقیت دریافت و اعتبارسنجی شد.');

			// 3. پردازش درخواست
			$payload = json_decode( $body, true );
			if ( json_last_error() !== JSON_ERROR_NONE ) {
				throw new Exception( 'Invalid JSON format: ' . json_last_error_msg(), 400 );
			}

			$order_manager = new WTC_Order_Manager();
			$result = $order_manager->create_order_from_webhook($payload);

			if (is_wp_error($result)) {
				// اگر خطا از نوع 'not_a_purchase' یا 'duplicate_order' بود، یک خطای قابل پردازش است نه خطای سرور
				if (in_array($result->get_error_code(), ['not_a_purchase', 'duplicate_order'])) {
					throw new Exception($result->get_error_message(), 422); // 422 Unprocessable Entity
				}
				throw new Exception($result->get_error_message(), 500); // خطای داخلی سرور
			}

			// 4. ارسال پاسخ موفقیت‌آمیز
			$log_repo->update_log_status($log_id, 'processed', 'سفارش با شناسه ' . $result . ' با موفقیت ایجاد شد.');
			$response_data = array( 'succeed' => true, 'message' => 'Webhook processed successfully. Order created with ID: ' . $result );
			return new WP_REST_Response( $response_data, 200 );

		} catch (Exception $e) {
			$error_code = $e->getCode() ?: 400;
			$error_message = $e->getMessage();

			if ($log_id) {
				$log_repo->update_log_status($log_id, 'error', $error_message);
			} else {
				// اگر حتی لاگ اولیه هم ثبت نشده بود
				$log_repo->log_request($headers, $body, 'error', $error_message);
			}
			
			$error_data = array( 'succeed' => false, 'message' => $error_message );
			return new WP_REST_Response( $error_data, $error_code );
		}
	}
}
