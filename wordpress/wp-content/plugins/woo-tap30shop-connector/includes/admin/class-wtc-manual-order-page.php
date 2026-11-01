<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * کلاس WTC_Manual_Order_Page
 * بازطراحی کامل صفحه با قابلیت افزودن چند محصول و دریافت اطلاعات سفارش از API تپسی ۳۰
 */
class WTC_Manual_Order_Page {

	public static function init() {
		add_action( 'wp_ajax_wtc_fetch_product_names_by_sku', array( __CLASS__, 'ajax_fetch_product_names_by_sku' ) );
		add_action( 'wp_ajax_wtc_fetch_tap30_order', array( __CLASS__, 'ajax_fetch_tap30_order' ) );
	}

	/**
	 * دریافت اطلاعات سفارش از API تپسی ۳۰
	 */
	public static function ajax_fetch_tap30_order() {
		check_ajax_referer( 'wtc_manual_order_nonce' );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( array( 'message' => 'Access Denied' ), 403 );
		}

		$order_id = isset( $_POST['order_id'] ) ? sanitize_text_field( $_POST['order_id'] ) : '';
		if ( empty( $order_id ) ) {
			wp_send_json_error( array( 'message' => 'شناسه سفارش تپسی ۳۰ وارد نشده است.' ) );
		}

		$options = get_option('wtc_settings');
		$api_service = new WTC_API_Service($options);
		$result = $api_service->get_order_by_id($order_id);

		if ( is_wp_error($result) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		// فرمت کردن داده‌ها برای ارسال به فرانت‌اند
		$formatted_data = [
			'customer_name' => $result['data']['customer']['name'] ?? 'نامشخص',
			'customer_phone' => $result['data']['customer']['phone'] ?? '',
			'products' => []
		];

					if (!empty($result['data']['items'])) {
						foreach ($result['data']['items'] as $item) {
							// [GEMINI] تبدیل قیمت از ریال (API تپسی) به تومان برای نمایش در فرم
							$final_price_toman = ($item['finalPrice'] ?? 0) / 10;
							$formatted_data['products'][] = [
								'sku' => $item['productId'] ?? '', // از productId به عنوان SKU استفاده می‌کنیم
								'qty' => $item['quantity'] ?? 1,
								'price' => $final_price_toman,
								'wc_name' => '---', // این فیلدها در فرانت‌اند پر می‌شوند
								'tap30_name' => $item['product']['title'] ?? '---', // اگر عنوان محصول در آیتم‌ها باشد
							];
						}
					}
		wp_send_json_success( $formatted_data );
	}

	public static function ajax_fetch_product_names_by_sku() {
		check_ajax_referer( 'wtc_manual_order_nonce' );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( array( 'message' => 'Access Denied' ), 403 );
		}

		$sku = isset( $_POST['sku'] ) ? sanitize_text_field( $_POST['sku'] ) : '';
		if ( empty( $sku ) ) {
			wp_send_json_error();
		}

		$wc_name = '---';
		$tap30_name = '---';

		$product_id = wc_get_product_id_by_sku( $sku );
		if ( $product_id ) {
			$product = wc_get_product( $product_id );
			if ( $product ) {
				$wc_name = $product->get_name();
			}
		}

		$repo = new WTC_Mapping_Repository();
		$mappings = $repo->get_mappings_by_sku( $sku );
		if ( ! empty( $mappings ) ) {
			$tap30_name = $mappings[0]->title;
		}

		wp_send_json_success( array( 'wc_name' => $wc_name, 'tap30_name' => $tap30_name ) );
	}

	public static function render() {
		if ( 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST['wtc_manual_order_nonce'] ) ) {
			if ( wp_verify_nonce( $_POST['wtc_manual_order_nonce'], 'wtc_create_order' ) ) {
				$result = self::process_order_creation();
				if ( is_wp_error( $result ) ) {
					printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( $result->get_error_message() ) );
				} else {
					$order_link = get_edit_post_link( $result->get_id() );
					printf( '<div class="notice notice-success is-dismissible"><p>' . wp_kses_post( 'سفارش %s با موفقیت ایجاد شد. <a href="%s" target="_blank">مشاهده سفارش</a>' ) . '</p></div>', esc_html( $result->get_order_number() ), esc_url( $order_link ) );
				}
			}
		}
		
		self::render_form();
	}

	private static function render_form() {
		?>
		<style>
			.wtc-card { background: #fff; border: 1px solid #c3c4c7; box-shadow: 0 1px 1px rgba(0,0,0,.04); padding: 1px 20px 20px; margin-top: 20px; }
			.wtc-card h2 { font-size: 1.5em; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 1px solid #eee; }
			#wtc-products-repeater .repeater-row { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 15px; padding: 15px 10px; border-bottom: 1px solid #f0f0f1; }
			#wtc-products-repeater .repeater-row:last-child { border-bottom: none; }
			#wtc-products-repeater .repeater-row input { vertical-align: middle; }
			#wtc-products-repeater .sku-input { width: 180px; }
			#wtc-products-repeater .qty-input { width: 80px; }
			.wtc-add-row-btn { margin-top: 15px; }
			.product-names-display { flex-basis: 100%; margin-top: 10px; padding: 10px; background-color: #f9f9f9; border-right: 3px solid #7e8993; font-size: 0.9em; color: #3c434a; }
			.product-names-display span { display: block; }
			.product-names-display .spinner { float: none; }
			.wtc-fetch-order-wrapper { display: flex; align-items: center; gap: 10px; margin-bottom: 20px; }
		</style>

		<div class="wrap">
			<h1><?php _e( 'ثبت سفارش دستی تپسی ۳۰', 'woo-tap30shop-connector' ); ?></h1>
			<p><?php _e( 'از این فرم برای ثبت دستی سفارش‌هایی که از تپسی ۳۰ دریافت می‌کنید (برای مغایرت‌گیری) استفاده کنید.', 'woo-tap30shop-connector' ); ?></p>
			
			<form method="POST" action="">
				<?php wp_nonce_field( 'wtc_create_order', 'wtc_manual_order_nonce' ); ?>
				
				<div class="wtc-card">
					<h2><?php _e( '۱. دریافت اطلاعات از تپسی ۳۰ (اختیاری)', 'woo-tap30shop-connector' ); ?></h2>
					<div class="wtc-fetch-order-wrapper">
						<input type="text" id="tap30_order_id_fetch" class="regular-text" placeholder="<?php _e( 'شناسه سفارش تپسی ۳۰ را وارد کنید', 'woo-tap30shop-connector' ); ?>">
						<button type="button" id="wtc-fetch-order-btn" class="button button-secondary"><?php _e( 'دریافت اطلاعات سفارش', 'woo-tap30shop-connector' ); ?></button>
						<span id="wtc-fetch-spinner" class="spinner"></span>
					</div>
					<div id="wtc-fetch-result" style="display: none;"></div>
				</div>

				<div class="wtc-card">
					<h2><?php _e( '۲. اطلاعات مشتری و سفارش', 'woo-tap30shop-connector' ); ?></h2>
					<table class="form-table">
						<tr>
							<th scope="row"><label for="customer_name"><?php _e( 'نام مشتری', 'woo-tap30shop-connector' ); ?></label></th>
							<td><input type="text" name="customer_name" id="customer_name" class="regular-text" required /></td>
						</tr>
						<tr>
							<th scope="row"><label for="customer_phone"><?php _e( 'تلفن مشتری', 'woo-tap30shop-connector' ); ?></label></th>
							<td><input type="tel" name="customer_phone" id="customer_phone" class="regular-text ltr" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="tap30_order_id"><?php _e( 'شناسه سفارش تپسی ۳۰', 'woo-tap30shop-connector' ); ?></label></th>
							<td><input type="text" name="tap30_order_id" id="tap30_order_id" class="regular-text" /><p class="description"><?php _e( 'شناسه سفارش در پنل تپسی ۳۰ (برای ردیابی).', 'woo-tap30shop-connector' ); ?></p></td>
						</tr>
						<tr>
							<th scope="row"><label for="order_status"><?php _e( 'وضعیت سفارش', 'woo-tap30shop-connector' ); ?></label></th>
							<td>
								<select name="order_status" id="order_status">
									<?php
									$statuses = wc_get_order_statuses();
									foreach ( $statuses as $status_key => $status_name ) {
										printf(
											'<option value="%s" %s>%s</option>',
											esc_attr( $status_key ),
											selected( 'wc-tap30-pending', $status_key, false ),
											esc_html( $status_name )
										);
									}
									?>
								</select>
								<p class="description"><?php _e( 'وضعیت سفارش را انتخاب کنید. پیش‌فرض "در انتظار (تپسی ۳۰)" است.', 'woo-tap30shop-connector' ); ?></p>
							</td>
						</tr>
					</table>
				</div>

				<div class="wtc-card">
					<h2><?php _e( '۳. محصولات سفارش', 'woo-tap30shop-connector' ); ?></h2>
					<div id="wtc-products-repeater">
						<div class="repeater-row">
							<div>
								<input type="text" name="products[0][sku]" class="sku-input ltr" placeholder="SKU محصول" required />
								<input type="number" name="products[0][qty]" class="qty-input" value="1" min="1" placeholder="تعداد" required />
								<input type="number" name="products[0][price]" class="regular-text ltr" placeholder="قیمت فروش (تومان)" />
							</div>
							<div class="product-names-display" style="display: none;"></div>
						</div>
					</div>
					<button type="button" id="wtc-add-row-btn" class="button wtc-add-row-btn"><?php _e( 'افزودن محصول', 'woo-tap30shop-connector' ); ?></button>
					<p class="description"><?php _e( 'قیمت فروش را برای هر محصول وارد کنید. اگر خالی بگذارید، قیمت فعلی محصول در ووکامرس محاسبه می‌شود.', 'woo-tap30shop-connector' ); ?></p>
				</div>

				<?php submit_button( __( 'ایجاد سفارش', 'woo-tap30shop-connector' ), 'primary', 'submit', true, array( 'style' => 'font-size: 1.2em; height: auto; padding: 10px 25px; margin-top: 20px;' ) ); ?>
			</form>
		</div>

		<script type="text/javascript">
			jQuery(document).ready(function($) {
				let rowIndex = 1;
				const repeater = $('#wtc-products-repeater');
				const rowTemplate = repeater.find('.repeater-row').first().clone(true);
				let searchTimeout;

				function addProductRow(sku = '', qty = 1, price = '') {
					let newRow = rowTemplate.clone(true);
					let newIndex = repeater.find('.repeater-row').length;

					newRow.find('input').each(function() {
						let name = $(this).attr('name');
						$(this).attr('name', name.replace(/\[0\]/, '[' + newIndex + ']'));
						$(this).val('');
					});

					newRow.find('.sku-input').val(sku);
					newRow.find('.qty-input').val(qty);
					newRow.find('input[name$="[price]"]').val(price);
					newRow.find('.product-names-display').hide().empty();

					if (newRow.find('.wtc-remove-row-btn').length === 0) {
						newRow.find('div').first().append(' <button type="button" class="button wtc-remove-row-btn">×</button>');
					}

					repeater.append(newRow);

					if(sku) {
						newRow.find('.sku-input').trigger('keyup');
					}
				}

				$('#wtc-add-row-btn').on('click', function() {
					addProductRow();
				});

				repeater.on('click', '.wtc-remove-row-btn', function() {
					$(this).closest('.repeater-row').remove();
				});

				repeater.on('keyup', '.sku-input', function() {
					const $input = $(this);
					const sku = $input.val();
					const $namesDisplay = $input.closest('.repeater-row').find('.product-names-display');

					clearTimeout(searchTimeout);

					if (sku.length < 3) {
						$namesDisplay.hide();
						return;
					}

					$namesDisplay.show().html('<span class="spinner is-active" style="float:none;"></span>');

					searchTimeout = setTimeout(function() {
						$.post(ajaxurl, {
							action: 'wtc_fetch_product_names_by_sku',
							_ajax_nonce: '<?php echo wp_create_nonce( "wtc_manual_order_nonce" ); ?>',
							sku: sku
						}, function(response) {
							if (response.success) {
								let html = '<span><b>ووکامرس:</b> ' + response.data.wc_name + '</span>';
								html += '<span><b>تپسی ۳۰:</b> ' + response.data.tap30_name + '</span>';
								$namesDisplay.html(html);
							} else {
								$namesDisplay.html('<span>محصولی یافت نشد.</span>');
							}
						}).fail(function() {
							$namesDisplay.html('<span>خطای سرور.</span>');
						});
					}, 500);
				});

				// Fetch Tap30 Order
				$('#wtc-fetch-order-btn').on('click', function() {
					const $btn = $(this);
					const $spinner = $('#wtc-fetch-spinner');
					const $resultDiv = $('#wtc-fetch-result');
					const orderId = $('#tap30_order_id_fetch').val();

					if (!orderId) {
						alert('<?php _e( "لطفاً شناسه سفارش تپسی ۳۰ را وارد کنید.", "woo-tap30shop-connector" ); ?>');
						return;
					}

					$btn.prop('disabled', true);
					$spinner.addClass('is-active');
					$resultDiv.hide().empty();

					$.post(ajaxurl, {
						action: 'wtc_fetch_tap30_order',
						_ajax_nonce: '<?php echo wp_create_nonce( "wtc_manual_order_nonce" ); ?>',
						order_id: orderId
					}, function(response) {
						if (response.success) {
							const data = response.data;
							$('#customer_name').val(data.customer_name);
							$('#customer_phone').val(data.customer_phone);
							$('#tap30_order_id').val(orderId);

							// Clear existing product rows
							repeater.empty();

							// Add new rows from API data
							if (data.products && data.products.length > 0) {
								data.products.forEach(p => {
									addProductRow(p.sku, p.qty, p.price);
								});
							} else {
								// Add one empty row if no products found
								addProductRow();
							}

							$resultDiv.html('<p class="notice notice-success" style="margin:0;">اطلاعات سفارش با موفقیت دریافت و در فرم زیر جایگذاری شد.</p>').show();

						} else {
							$resultDiv.html('<p class="notice notice-error" style="margin:0;">' + response.data.message + '</p>').show();
						}
					}).fail(function() {
						$resultDiv.html('<p class="notice notice-error" style="margin:0;">خطای سرور هنگام دریافت اطلاعات.</p>').show();
					}).always(function() {
						$btn.prop('disabled', false);
						$spinner.removeClass('is-active');
					});
				});

			});
		</script>
		<?php
	}

	private static function process_order_creation() {
		try {
			$order = null;

			$products_data = isset( $_POST['products'] ) ? $_POST['products'] : array();

			if ( empty( $products_data ) ) {
				throw new Exception( __( 'حداقل یک محصول باید به سفارش اضافه شود.', 'woo-tap30shop-connector' ) );
			}
			
			$order = wc_create_order();
			if ( is_wp_error( $order ) ) {
				throw new Exception( __( 'خطا در ایجاد سفارش ووکامرس.', 'woo-tap30shop-connector' ) );
			}

			foreach ( $products_data as $product_item ) {
				$product_sku = isset( $product_item['sku'] ) ? sanitize_text_field( $product_item['sku'] ) : '';
				$product_qty = isset( $product_item['qty'] ) ? intval( $product_item['qty'] ) : 0;
				$product_price = isset( $product_item['price'] ) && $product_item['price'] !== '' ? wc_clean( $product_item['price'] ) : null;

				if ( empty( $product_sku ) || $product_qty <= 0 ) {
					continue;
				}

				$product_id = wc_get_product_id_by_sku( $product_sku );
				if ( ! $product_id ) {
					throw new Exception( sprintf( __( 'محصولی با SKU "%s" یافت نشد.', 'woo-tap30shop-connector' ), $product_sku ) );
				}
				
				$product = wc_get_product( $product_id );
				if ( ! $product ) {
					throw new Exception( sprintf( __( 'خطا در بارگذاری محصول با SKU "%s".', 'woo-tap30shop-connector' ), $product_sku ) );
				}

				// [GEMINI] منطق جدید قیمت‌گذاری برای فرم دستی
				$price_to_add = 0;
				if ( $product_price !== null ) {
					// اگر کاربر قیمت را دستی وارد کرده، از همان استفاده کن (به تومان)
					$price_to_add = $product_price;
				} else {
					// اگر قیمت خالی بود، از منطق محاسبه قیمت تپسی استفاده کن
					$product_manager = new WTC_Product_Manager();
					$tap30_prices = $product_manager->calculate_tap30_prices( $product );
					// specialprice به ریال است، آن را به تومان تبدیل می‌کنیم
					$price_to_add = ($tap30_prices['specialprice'] ?? 0) / 10;
				}
				
				$args = array(
					'total' => wc_format_decimal( (float)$price_to_add * (int)$product_qty ),
				);
				$order->add_product( $product, $product_qty, $args );
			}

			$address = array(
				'first_name' => sanitize_text_field( $_POST['customer_name'] ),
				'phone'      => sanitize_text_field( $_POST['customer_phone'] ),
			);
			$order->set_address( $address, 'billing' );
			$order->set_address( $address, 'shipping' );

			$tap30_order_id = sanitize_text_field( $_POST['tap30_order_id'] );
			
			$order->update_meta_data( '_sales_channel', 'tap30shop' );
			if ( ! empty( $tap30_order_id ) ) {
				$order->update_meta_data( '_tap30shop_order_id', $tap30_order_id );
			}
			
			$order->update_meta_data('_tap30_order_just_created', 'yes');

			$order->calculate_totals();
			
			// [GEMINI] استفاده از وضعیت انتخاب شده توسط کاربر
			$selected_status = sanitize_text_field( $_POST['order_status'] );
			if ( ! array_key_exists( $selected_status, wc_get_order_statuses() ) ) {
				$selected_status = 'wc-tap30-pending'; // بازگشت به حالت پیش‌فرض در صورت عدم اعتبار
			}
			$order->set_status( $selected_status, __( 'سفارش به صورت دستی برای تپسی ۳۰ ثبت شد.', 'woo-tap30shop-connector' ), false );
			
			$order->add_order_note( sprintf(
				__( 'سفارش دستی تپسی ۳۰ ایجاد شد. شناسه تپسی: %s', 'woo-tap30shop-connector' ),
				$tap30_order_id ? $tap30_order_id : '---'
			) );

			$order->save();
			
			return $order;

		} catch ( Exception $e ) {
			if ( $order && is_a($order, 'WC_Order') ) {
				wp_delete_post($order->get_id(), true);
			}
			return new WP_Error( 'order_creation_failed', $e->getMessage() );
		}
	}
}

WTC_Manual_Order_Page::init();