<?php
// خروج در صورت دسترسی مستقیم
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * کلاس WTC_Settings
 */
class WTC_Settings {

	public $options;

	public function __construct() {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'wp_ajax_wtc_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_wtc_test_put', array( $this, 'ajax_test_put_request' ) );
	}

	/**
	 * دریافت تنظیمات ذخیره شده
	 */
	public function get_options() {
		if ( ! empty( $this->options ) ) {
			return $this->options;
		}
		
		$this->options = get_option( 'wtc_settings' );
		return $this->options;
	}

	/**
	 * ثبت تنظیمات، بخش‌ها و فیلدها
	 */
	public function register_settings() {
		register_setting(
			'wtc_settings_group',
			'wtc_settings',
			array( $this, 'sanitize_settings' )
		);

		// بخش تنظیمات API
		add_settings_section(
			'wtc_api_section',
			__( 'تنظیمات API تپسی ۳۰', 'woo-tap30shop-connector' ),
			array( $this, 'print_api_section_info' ),
			'wtc-settings-page'
		);

		add_settings_field(
			'api_token',
			__( 'توکن دسترسی (Bearer Token)', 'woo-tap30shop-connector' ),
			array( $this, 'render_password_field' ),
			'wtc-settings-page',
			'wtc_api_section',
			array( 'id' => 'api_token', 'desc' => __( 'توکن دریافتی از پنل فروشندگان تپسی ۳۰ برای همگام‌سازی محصولات.', 'woo-tap30shop-connector' ) )
		);
		
		// بخش وب‌هوک
		add_settings_section(
			'wtc_webhook_section',
			__( 'تنظیمات وب‌هوک سفارش‌ها', 'woo-tap30shop-connector' ),
			array( $this, 'print_webhook_section_info' ),
			'wtc-settings-page'
		);

		add_settings_field(
			'webhook_token',
			__( 'توکن اعتبارسنجی وب‌هوک', 'woo-tap30shop-connector' ),
			array( $this, 'render_password_field' ),
			'wtc-settings-page',
			'wtc_webhook_section',
			array( 'id' => 'webhook_token', 'desc' => __( 'یک توکن امن و تصادفی برای اعتبارسنجی درخواست‌های وب‌هوک وارد کنید.', 'woo-tap30shop-connector' ) )
		);

		// بخش تست اتصال
		add_settings_section(
			'wtc_test_section',
			__( 'ابزارهای تست و اشکال‌زدایی', 'woo-tap30shop-connector' ),
			null,
			'wtc-settings-page'
		);
		
		add_settings_field(
			'api_test_button',
			__( '۱. تست اتصال (GET)', 'woo-tap30shop-connector' ),
			array( $this, 'render_test_connection_button' ),
			'wtc-settings-page',
			'wtc_test_section'
		);

		add_settings_field(
			'api_test_put_button',
			__( '۲. تست آپدیت (PUT)', 'woo-tap30shop-connector' ),
			array( $this, 'render_test_put_button' ),
			'wtc-settings-page',
			'wtc_test_section'
		);
		
		// بخش همگام‌سازی
		add_settings_section(
			'wtc_sync_section',
			__( 'تنظیمات همگام‌سازی', 'woo-tap30shop-connector' ),
			null,
			'wtc-settings-page'
		);
		
		add_settings_field(
			'default_price_percent',
			__( 'درصد افزایش قیمت سراسری', 'woo-tap30shop-connector' ),
			array( $this, 'render_number_field' ),
			'wtc-settings-page',
			'wtc_sync_section',
			array( 'id' => 'default_price_percent', 'desc' => __( 'یک درصد برای افزایش خودکار قیمت‌ها نسبت به ووکامرس (مثلاً 5). خالی بگذارید تا اعمال نشود.', 'woo-tap30shop-connector' ) )
		);

		add_settings_field(
			'debug_mode',
			__( 'حالت اشکال‌زدایی (Debug Mode)', 'woo-tap30shop-connector' ),
			array( $this, 'render_checkbox_field' ),
			'wtc-settings-page',
			'wtc_sync_section',
			array( 'id' => 'debug_mode', 'desc' => __( 'با فعال کردن این گزینه، تمام عملیات‌ها در یک لاگ اختصاصی ثبت می‌شوند تا بررسی و اشکال‌زدایی آسان‌تر شود.', 'woo-tap30shop-connector' ) )
		);

		add_settings_field(
			'global_discount_percent',
			__( 'درصد تخفیف سراسری', 'woo-tap30shop-connector' ),
			array( $this, 'render_number_field' ),
			'wtc-settings-page',
			'wtc_sync_section',
			array( 'id' => 'global_discount_percent', 'desc' => __( 'یک درصد برای اعمال تخفیف سراسری روی محصولات (مثلاً 15). این درصد از قیمت نهایی (بعد از درصد افزایش) کسر می‌شود.', 'woo-tap30shop-connector' ) )
		);

		add_settings_field(
			'global_start_date',
			__( 'تاریخ شروع تخفیف سراسری', 'woo-tap30shop-connector' ),
			array( $this, 'render_text_field' ),
			'wtc-settings-page',
			'wtc_sync_section',
			array( 'id' => 'global_start_date', 'desc' => __( 'تاریخ شروع اعمال تخفیف‌ها در تپسی ۳۰. فرمت: YYYY-MM-DD (مثال: 2024-05-21)', 'woo-tap30shop-connector' ) )
		);

		add_settings_field(
			'global_end_date',
			__( 'تاریخ پایان تخفیف سراسری', 'woo-tap30shop-connector' ),
			array( $this, 'render_text_field' ),
			'wtc-settings-page',
			'wtc_sync_section',
			array( 'id' => 'global_end_date', 'desc' => __( 'تاریخ پایان اعمال تخفیف‌ها در تپسی ۳۰. فرمت: YYYY-MM-DD (مثال: 2024-06-21)', 'woo-tap30shop-connector' ) )
		);
	}

	/**
	 * توابع رندر کردن فیلدها
	 */
	public function render_text_field( $args ) {
		$options = $this->get_options();
		$value = isset( $options[ $args['id'] ] ) ? $options[ $args['id'] ] : '';
		printf(
			'<input type="text" id="%s" name="wtc_settings[%s]" value="%s" class="regular-text ltr" /><p class="description">%s</p>',
			esc_attr( $args['id'] ),
			esc_attr( $args['id'] ),
			esc_attr( $value ),
			esc_html( $args['desc'] )
		);
	}

	public function render_checkbox_field( $args ) {
		$options = $this->get_options();
		$checked = isset( $options[ $args['id'] ] ) && $options[ $args['id'] ] == 1 ? 'checked' : '';
		printf(
			'<input type="checkbox" id="%s" name="wtc_settings[%s]" value="1" %s /> <label for="%s">%s</label>',
			esc_attr( $args['id'] ),
			esc_attr( $args['id'] ),
			$checked,
			esc_attr( $args['id'] ),
			esc_html( $args['desc'] )
		);
	}

	public function render_password_field( $args ) {
		$options = $this->get_options();
		$value = isset( $options[ $args['id'] ] ) ? $options[ $args['id'] ] : '';
		printf(
			'<input type="password" id="%s" name="wtc_settings[%s]" value="%s" class="regular-text ltr" /><p class="description">%s</p>',
			esc_attr( $args['id'] ),
			esc_attr( $args['id'] ),
			esc_attr( $value ),
			esc_html( $args['desc'] )
		);
	}
	
	public function render_number_field( $args ) {
		$options = $this->get_options();
		$value = isset( $options[ $args['id'] ] ) ? $options[ $args['id'] ] : '';
		printf(
			'<input type="number" id="%s" name="wtc_settings[%s]" value="%s" class="small-text" step="0.1" min="0" /><p class="description">%s</p>',
			esc_attr( $args['id'] ),
			esc_attr( $args['id'] ),
			esc_attr( $value ),
			esc_html( $args['desc'] )
		);
	}

	public function print_api_section_info() {
		echo '<p>' . __( 'اطلاعات مورد نیاز برای احراز هویت در API تپسی ۳۰ را وارد کنید.', 'woo-tap30shop-connector' ) . '</p>';
	}

	public function print_webhook_section_info() {
		$webhook_url = get_site_url(null, 'wp-json/wtc/v1/webhook');
		echo '<p>' . __( 'تنظیمات مربوط به دریافت سفارش‌ها از تپسی ۳۰.', 'woo-tap30shop-connector' ) . '</p>';
		echo '<p><b>' . __( 'آدرس وب‌هوک شما:', 'woo-tap30shop-connector' ) . '</b></p>';
		echo '<p><code style="direction: ltr; text-align: left; display: block; background: #f1f1f1; padding: 8px;">' . esc_url($webhook_url) . '</code></p>';
		echo '<p>' . __( 'این آدرس را در پنل فروشندگان تپسی ۳۰ در بخش وب‌هوک وارد کنید.', 'woo-tap30shop-connector' ) . '</p>';
	}

	public function sanitize_settings( $input ) {
		$sanitized_input = array();
		if ( isset( $input['api_token'] ) ) {
			$sanitized_input['api_token'] = trim( $input['api_token'] );
		}
		if ( isset( $input['webhook_token'] ) ) {
			$sanitized_input['webhook_token'] = trim( $input['webhook_token'] );
		}
		if ( isset( $input['default_price_percent'] ) ) {
			$sanitized_input['default_price_percent'] = (float) $input['default_price_percent'];
		}

		$sanitized_input['debug_mode'] = ! empty( $input['debug_mode'] ) ? 1 : 0;

		if ( isset( $input['global_discount_percent'] ) ) {
			$sanitized_input['global_discount_percent'] = (float) $input['global_discount_percent'];
		}
		if ( isset( $input['global_start_date'] ) ) {
			$sanitized_input['global_start_date'] = sanitize_text_field( $input['global_start_date'] );
		}
		if ( isset( $input['global_end_date'] ) ) {
			$sanitized_input['global_end_date'] = sanitize_text_field( $input['global_end_date'] );
		}

		return $sanitized_input;
	}
	
	/**
	 * رندر دکمه تست اتصال (GET)
	 */
	public function render_test_connection_button() {
		?>
		<button type="button" id="wtc-test-connection-btn" class="button">
			<?php _e( 'تست اتصال (GET)', 'woo-tap30shop-connector' ); ?>
		</button>
		<span id="wtc-test-connection-spinner" class="spinner"></span>
		<div id="wtc-test-connection-result" style="margin-top: 10px; font-weight: bold; display: inline-block;"></div>
		
		<script type="text/javascript">
			jQuery(document).ready(function($) {
				$('#wtc-test-connection-btn').on('click', function(e) {
					e.preventDefault();
					
					var $btn = $(this);
					var $spinner = $('#wtc-test-connection-spinner');
					var $resultDiv = $('#wtc-test-connection-result');
					
					$btn.prop('disabled', true);
					$spinner.addClass('is-active');
					$resultDiv.empty().removeClass('notice notice-success notice-error').hide();

					var data = {
						action: 'wtc_test_connection',
						_ajax_nonce: '<?php echo wp_create_nonce( "wtc_test_connection_nonce" ); ?>',
						api_token: $('#api_token').val(),
					};

					$.post(ajaxurl, data, function(response) {
						$btn.prop('disabled', false);
						$spinner.removeClass('is-active');
						
						if (response.success) {
							$resultDiv.html('<p>' + response.data.message + '</p>').addClass('notice notice-success').show();
						} else {
							$resultDiv.html('<p>' + response.data.message + '</p>').addClass('notice notice-error').show();
						}
					});
				});
			});
		</script>
		<?php
	}

	/**
	 * رندر دکمه تست آپدیت (PUT)
	 */
	public function render_test_put_button() {
		?>
		<div style="display: flex; align-items: center; gap: 10px;">
			<input type="text" id="wtc-test-put-sku" placeholder="SKU محصول تست" class="regular-text" style="width: 200px;">
			<button type="button" id="wtc-test-put-btn" class="button button-primary">
				<?php _e( 'تست آپدیت محصول (PUT)', 'woo-tap30shop-connector' ); ?>
			</button>
			<span id="wtc-test-put-spinner" class="spinner"></span>
		</div>
		<div id="wtc-test-put-result" style="margin-top: 10px; font-weight: bold; display: block;"></div>
		<p class="description"><?php _e( 'یک SKU معتبر وارد کنید. این دکمه یک درخواست واقعی برای آپدیت قیمت و موجودی آن محصول به تپسی ارسال می‌کند.', 'woo-tap30shop-connector' ); ?></p>
		
		<script type="text/javascript">
			jQuery(document).ready(function($) {
				$('#wtc-test-put-btn').on('click', function(e) {
					e.preventDefault();
					
					var $btn = $(this);
					var $spinner = $('#wtc-test-put-spinner');
					var $resultDiv = $('#wtc-test-put-result');
					var sku = $('#wtc-test-put-sku').val();

					if ( ! sku ) {
						alert('<?php _e( "لطفاً SKU محصول مورد نظر برای تست را وارد کنید.", "woo-tap30shop-connector" ); ?>');
						return;
					}
					
					if ( ! confirm("<?php _e( 'آیا مطمئن هستید؟ این یک آپدیت واقعی روی محصول با SKU وارد شده انجام خواهد داد.', 'woo-tap30shop-connector' ); ?>") ) {
						return;
					}

					$btn.prop('disabled', true);
					$spinner.addClass('is-active');
					$resultDiv.empty().removeClass('notice notice-success notice-error').hide();

					var data = {
						action: 'wtc_test_put',
						_ajax_nonce: '<?php echo wp_create_nonce( "wtc_test_put_nonce" ); ?>',
						api_token: $('#api_token').val(),
						sku: sku
					};

					$.post(ajaxurl, data, function(response) {
						$btn.prop('disabled', false);
						$spinner.removeClass('is-active');
						
						if (response.success) {
							$resultDiv.html('<p>' + response.data.message + '</p>').addClass('notice notice-success').show();
						} else {
							$resultDiv.html('<p>' + response.data.message + '</p>').addClass('notice notice-error').show();
						}
					});
				});
			});
		</script>
		<?php
	}

	/**
	 * مدیریت درخواست AJAX برای تست اتصال (GET)
	 */
	public function ajax_test_connection() {
		check_ajax_referer( 'wtc_test_connection_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'دسترسی غیرمجاز.', 'woo-tap30shop-connector' ) ), 403 );
		}

		$test_options = array(
			'api_token'      => trim( $_POST['api_token'] ),
		);
		
		$api_service = new WTC_API_Service( $test_options );
		
		$result = $api_service->test_connection();

		if ( is_wp_error( $result ) ) {
			$error_message = $result->get_error_message();
			wp_send_json_error( array( 'message' => '❌ ' . $error_message ), 400 );
		} else { // اگر پاسخ موفقیت آمیز بود
			$message = sprintf(
				__( 'اتصال با موفقیت برقرار شد. ✅ (تعداد %d محصول در پاسخ دریافت شد.)', 'woo-tap30shop-connector' ),
				isset($result['meta']['total']) ? $result['meta']['total'] : count($result['data'])
			);
			wp_send_json_success( array( 'message' => $message ) );
		}
	}

	/**
	 * مدیریت درخواست AJAX برای تست آپدیت (PUT)
	 */
	public function ajax_test_put_request() {
		check_ajax_referer( 'wtc_test_put_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'دسترسی غیرمجاز.', 'woo-tap30shop-connector' ) ), 403 );
		}

		$test_options = array(
			'api_token'      => trim( $_POST['api_token'] ),
		);
		$sku_to_test = sanitize_text_field( $_POST['sku'] );
		
		// ایجاد سرویس API با اطلاعات تست
		$api_service = new WTC_API_Service( $test_options );
		
		// فراخوانی متد تست PUT با SKU
		$result = $api_service->test_put_request( $sku_to_test );

		if ( is_wp_error( $result ) ) {
			$error_message = $result->get_error_message();
			wp_send_json_error( array( 'message' => '❌ ' . $error_message ), 400 );
		} else {
			if ( empty($result) ) {
				$message = __( 'تست آپدیت (PUT) با موفقیت ارسال شد. ✅ (پاسخ API موفقیت آمیز بود)', 'woo-tap30shop-connector' );
				wp_send_json_success( array( 'message' => $message ) );
			} else {
				$message = __( 'تست (PUT) با کد 200 برگشت اما بدنه پاسخ خالی نبود. لطفاً لاگ را بررسی کنید.', 'woo-tap30shop-connector' );
				wp_send_json_error( array( 'message' => '❌ ' . $message ), 400 );
			}
		}
	}
}