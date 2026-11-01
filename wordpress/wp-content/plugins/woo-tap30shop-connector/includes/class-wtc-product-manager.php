<?php
// خروج در صورت دسترسی مستقیم
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * کلاس WTC_Product_Manager
 *
 * این کلاس "موتور" منطق تجاری ما است.
 * مسئول محاسبه قیمت نهایی بر اساس قوانین (قیمت دستی، درصد سراسری) است.
 */
class WTC_Product_Manager {

	public $options;

	public function __construct() {
		$this->options = get_option( 'wtc_settings', array() );
	}

	/**
	 * محاسبه قیمت‌های نهایی محصول (price و specialprice) برای ارسال به تپسی ۳۰
	 *
	 * @author Gemini
	 * @since 1.2.0
	 *
	 * این متد قوانین قیمت‌گذاری را به ترتیب زیر اعمال می‌کند:
	 *
	 * 1. محاسبه 'price' (قیمت اصلی):
	 *    - قیمت پایه از ووکامرس گرفته می‌شود.
	 *    - "درصد افزایش قیمت سراسری" (از تنظیمات) روی آن اعمال می‌شود.
	 *
	 * 2. محاسبه 'specialprice' (قیمت نهایی):
	 *    - اولویت اول: اگر "قیمت دستی تپسی" (_tap30_manual_price) برای محصول تنظیم شده باشد، از آن استفاده می‌شود.
	 *    - اولویت دوم: در غیر این صورت، "درصد تخفیف سراسری" (از تنظیمات) روی 'price' (قیمت اصلی) اعمال می‌شود.
	 *
	 * @param WC_Product $product آبجکت محصول ووکامرس
	 * @return array شامل 'price' (originalPrice) و 'specialprice' (finalPrice)
	 */
	public function calculate_tap30_prices( $product ) {
		$wc_price = (float) $product->get_price();
		
		// 1. محاسبه originalPrice (همان 'price' در API تپسی)
		$original_price = $wc_price;
		$increase_percent = isset( $this->options['default_price_percent'] ) ? floatval( $this->options['default_price_percent'] ) : 0;
		if ( $increase_percent > 0 ) {
			$original_price = $wc_price * ( 1 + ( $increase_percent / 100 ) );
		}
		$original_price = (int) round($original_price);

		// 2. محاسبه finalPrice (همان 'specialprice' در API تپسی)
		$final_price = $original_price; // پیش‌فرض: قیمت نهایی همان قیمت اصلی است

		// اولویت ۱: قیمت دستی ویژه تپسی (Override)
		$manual_tap30_price = $product->get_meta( '_tap30_manual_price' );
		if ( ! empty( $manual_tap30_price ) && is_numeric( $manual_tap30_price ) && $manual_tap30_price > 0 ) {
			$final_price = (int) round($manual_tap30_price);
		} else {
			// اولویت ۲: اعمال درصد تخفیف سراسری
			$discount_percent = isset( $this->options['global_discount_percent'] ) ? floatval( $this->options['global_discount_percent'] ) : 0;
			if ( $discount_percent > 0 && $original_price > 0 ) {
				$final_price = $original_price * ( 1 - ( $discount_percent / 100 ) );
			}
			$final_price = (int) round($final_price);
		}
		
		// اطمینان از اینکه قیمت نهایی از قیمت اصلی بیشتر نباشد (مگر اینکه دستی تنظیم شده باشد)
		if ( $final_price > $original_price && empty($manual_tap30_price) ) {
			$final_price = $original_price;
		}

		// [مهم] تبدیل قیمت‌ها از تومان به ریال برای ارسال به API تپسی
		return [
			'price'        => $original_price * 10,
			'specialprice' => $final_price * 10,
		];
	}
}