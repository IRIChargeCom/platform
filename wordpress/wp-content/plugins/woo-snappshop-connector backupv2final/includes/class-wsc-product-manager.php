<?php // File: woo-snappshop-connector/includes/class-wsc-product-manager.php
// خروج در صورت دسترسی مستقیم
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * کلاس WSC_Product_Manager
 *
 * این کلاس "موتور" منطق تجاری ما است.
 * مسئول محاسبه قیمت نهایی بر اساس قوانین (قیمت دستی، درصد سراسری) است.
 */
class WSC_Product_Manager {

	private $options;

	public function __construct() {
		// در یک سناریوی واقعی، تنظیمات باید تزریق شوند
		$this->options = get_option( 'wsc_settings', array() );
	}

	/**
	 * محاسبه قیمت نهایی محصول برای ارسال به اسنپ شاپ
	 *
	 * @param WC_Product $product (می‌تواند ساده یا متغیر باشد)
	 * @return int قیمت نهایی به تومان
	 */
	public function calculate_final_price( $product ) {
		
		// 1. اولویت اول: قیمت دستی مخصوص اسنپ شاپ
		$manual_price = $product->get_meta( '_snappshop_manual_price' );
		if ( ! empty( $manual_price ) && is_numeric( $manual_price ) && $manual_price > 0 ) {
			return (int) round( $manual_price, -2 );
		}

		// 2. اولویت دوم: قیمت عادی محصول (یا قیمت فروش ویژه، اگر وجود دارد)
		// get_price() به طور خودکار قیمت فروش ویژه را در صورت وجود برمی‌گرداند
		$regular_price = $product->get_price();
		if ( empty( $regular_price ) ) {
			$regular_price = 0;
		}
		
		// 3. اولویت سوم: اعمال درصد افزایش سراسری
		$default_percent = isset( $this->options['default_price_percent'] ) ? floatval( $this->options['default_price_percent'] ) : 0;
		
		if ( $default_percent > 0 ) {
			$calculated_price = $regular_price * ( 1 + ( $default_percent / 100 ) );
			return (int) round( $calculated_price, -2 );
		}

		// 4. اولویت آخر: قیمت عادی محصول
		return (int) round( $regular_price, -2 );
	}
}