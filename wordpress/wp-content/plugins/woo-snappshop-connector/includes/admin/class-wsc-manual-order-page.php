<?php // File: woo-snappshop-connector/includes/admin/class-wsc-manual-order-page.php
// خروج در صورت دسترسی مستقیم
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * کلاس WSC_Manual_Order_Page
 *
 * رندر و مدیریت فرم ثبت سفارش دستی برای مغایرت‌گیری.
 */
class WSC_Manual_Order_Page {

	public static function render() {
		// در اینجا باید منطق ثبت سفارش را پیاده‌سازی کنیم
		if ( 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST['wsc_manual_order_nonce'] ) ) {
			if ( wp_verify_nonce( $_POST['wsc_manual_order_nonce'], 'wsc_create_order' ) ) {
				$result = self::process_order_creation();
				if ( is_wp_error( $result ) ) {
					echo '<div class="notice notice-error"><p>' . $result->get_error_message() . '</p></div>';
				} else {
					$order_link = get_edit_post_link( $result );
					echo '<div class="notice notice-success"><p>' . sprintf( __( 'سفارش %s با موفقیت ایجاد شد. <a href="%s">مشاهده سفارش</a>', 'woo-snappshop-connector' ), $result, $order_link ) . '</p></div>';
				}
			}
		}
		
		self::render_form();
	}

	/**
	 * رندر کردن فرم HTML
	 */
	private static function render_form() {
		?>
		<div class="wrap">
			<h1><?php _e( 'ثبت سفارش دستی اسنپ شاپ', 'woo-snappshop-connector' ); ?></h1>
			<p><?php _e( 'از این فرم برای ثبت دستی سفارش‌هایی که از اسنپ شاپ دریافت می‌کنید (برای مغایرت‌گیری) استفاده کنید.', 'woo-snappshop-connector' ); ?></p>
			
			<form method="POST" action="">
				<?php wp_nonce_field( 'wsc_create_order', 'wsc_manual_order_nonce' ); ?>
				
				<h2><?php _e( 'اطلاعات مشتری', 'woo-snappshop-connector' ); ?></h2>
				<table class="form-table">
					<tr class="form-field">
						<th scope="row"><label for="customer_name"><?php _e( 'نام مشتری', 'woo-snappshop-connector' ); ?></label></th>
						<td><input type="text" name="customer_name" id="customer_name" required /></td>
					</tr>
					<tr class="form-field">
						<th scope="row"><label for="customer_phone"><?php _e( 'تلفن مشتری', 'woo-snappshop-connector' ); ?></label></th>
						<td><input type="text" name="customer_phone" id="customer_phone" class="ltr" /></td>
					</tr>
				</table>

				<h2><?php _e( 'اطلاعات سفارش', 'woo-snappshop-connector' ); ?></h2>
				<?php
					$v_repo  = class_exists( 'WSC_Vendor_Repository' ) ? new WSC_Vendor_Repository() : null;
					$vendors = $v_repo ? $v_repo->get_all( true ) : array();
				?>
				<table class="form-table">
					<?php if ( ! empty( $vendors ) ) : ?>
					<tr class="form-field">
						<th scope="row"><label for="wsc_manual_vendor_id"><?php _e( 'پنل فروش اسنپ‌شاپ', 'woo-snappshop-connector' ); ?></label></th>
						<td>
							<select name="vendor_account_id" id="wsc_manual_vendor_id">
								<?php foreach ( $vendors as $v ) : ?>
									<option value="<?php echo (int) $v['id']; ?>">
										<?php echo esc_html( $v['label'] . ' (' . $v['vendor_code'] . ')' ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<?php endif; ?>
					<tr class="form-field">
						<th scope="row"><label for="snapp_order_id"><?php _e( 'شناسه سفارش اسنپ شاپ', 'woo-snappshop-connector' ); ?></label></th>
						<td><input type="text" name="snapp_order_id" id="snapp_order_id" />
						<p class="description"><?php _e( 'شناسه سفارش در پنل اسنپ شاپ (برای ردیابی).', 'woo-snappshop-connector' ); ?></p></td>
					</tr>
					<tr class="form-field">
						<th scope="row"><label for="shipping_method"><?php _e( 'نوع ارسال (مهم)', 'woo-snappshop-connector' ); ?></label></th>
						<td>
							<select name="shipping_method" id="shipping_method" required>
								<option value=""><?php _e( 'انتخاب کنید...', 'woo-snappshop-connector' ); ?></option>
								<option value="peyk"><?php _e( 'ارسال با پیک اسنپ', 'woo-snappshop-connector' ); ?></option>
								<option value="anbar"><?php _e( 'ارسال به انبار اسنپ', 'woo-snappshop-connector' ); ?></option>
							</select>
							<p class="description"><?php _e( 'این فیلد برای تفکیک گزارش‌ها ضروری است.', 'woo-snappshop-connector' ); ?></p>
						</td>
					</tr>
				</table>
				
				<h2><?php _e( 'محصولات', 'woo-snappshop-connector' ); ?></h2>
				<p><?php _e( '(در نسخه کامل، اینجا یک جستجوگر محصول ووکامرس با قابلیت افزودن آیتم‌ها قرار خواهد گرفت.)', 'woo-snappshop-connector' ); ?></p>
				<!-- 
				در اینجا باید از select2-ajax ووکامرس برای جستجو و افزودن محصولات استفاده شود 
				نمونه: wc_enqueue_js("
					jQuery('select.wc-product-search').select2({ ... });
				");
				-->

				<?php submit_button( __( 'ایجاد سفارش', 'woo-snappshop-connector' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * پردازش ایجاد سفارش
	 * @return int|WP_Error Order ID on success, WP_Error on failure
	 */
	private static function process_order_creation() {
		try {
			// 1. ایجاد سفارش خام
			$order = wc_create_order();
			if ( is_wp_error( $order ) ) {
				throw new Exception( __( 'خطا در ایجاد سفارش ووکامرس.', 'woo-snappshop-connector' ) );
			}

			// 2. افزودن محصولات (این بخش در نسخه کامل باید از فرم دریافت شود)
			// $product_id = isset($_POST['product_id']) ? intval($_POST['product_id']) : 0;
			// $quantity = isset($_POST['quantity']) ? intval($_POST['quantity']) : 1;
			// $product = wc_get_product( $product_id );
			// if ($product) {
			// 	$order->add_product( $product, $quantity );
			// } else {
			// 	throw new Exception( __( 'محصول انتخاب شده معتبر نیست.', 'woo-snappshop-connector' ) );
			// }


			// 3. افزودن آدرس و اطلاعات مشتری
			$address = array(
				'first_name' => sanitize_text_field( $_POST['customer_name'] ),
				'phone'      => sanitize_text_field( $_POST['customer_phone'] ),
			);
			$order->set_address( $address, 'billing' );
			$order->set_address( $address, 'shipping' );

			// 4. ذخیره متادیتای سفارشی (بخش حیاتی گزارش‌گیری)
			$snapp_order_id = sanitize_text_field( $_POST['snapp_order_id'] );
			$shipping_method = sanitize_text_field( $_POST['shipping_method'] );
			
			$order->update_meta_data( '_sales_channel', 'snappshop' ); // برای فیلتر کردن
			$order->update_meta_data( '_snappshop_shipping_method', $shipping_method ); // برای فیلتر نوع ارسال
			if ( ! empty( $_POST['vendor_account_id'] ) ) {
				$vid = max( 1, (int) $_POST['vendor_account_id'] );
				$order->update_meta_data( '_wsc_vendor_account_id', $vid );
				if ( class_exists( 'WSC_Vendor_Repository' ) ) {
					$vr = ( new WSC_Vendor_Repository() )->get_by_id( $vid );
					if ( $vr ) {
						$order->update_meta_data( '_wsc_vendor_code', $vr['vendor_code'] );
						$order->update_meta_data( '_wsc_vendor_label', $vr['label'] );
					}
				}
			}
			if ( ! empty( $snapp_order_id ) ) {
				$order->update_meta_data( '_snappshop_order_id', $snapp_order_id );
			}
			
			// تگ مخصوص برای جلوگیری از یادداشت تکراری در add_audit_note_on_status_change
			$order->update_meta_data('_snapp_order_just_created', 'yes');

			// 5. محاسبه مجموع و نهایی کردن سفارش
			$order->calculate_totals();
			
			// 6. تنظیم وضعیت سفارشی ما
			// 'wc-snapp-pending'
			$order->set_status( 'wc-snapp-pending', __( 'سفارش به صورت دستی برای اسنپ شاپ ثبت شد.', 'woo-snappshop-connector' ), false ); // false = do not save yet
			
			// افزودن یادداشت خودکار (Audit Trail)
			$order->add_order_note( sprintf(
				__( 'سفارش دستی اسنپ شاپ ایجاد شد. شناسه اسنپ: %s، نوع ارسال: %s', 'woo-snappshop-connector' ),
				$snapp_order_id,
				$shipping_method
			) );

			$order_id = $order->save();
			
			return $order_id;

		} catch ( Exception $e ) {
			return new WP_Error( 'order_creation_failed', $e->getMessage() );
		}
	}
}