<?php // File: woo-snappshop-connector/includes/admin/class-wsc-product-admin.php
// خروج در صورت دسترسی مستقیم
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * کلاس WTC_Product_Admin
 *
 * مسئول افزودن بخش‌های UI به صفحات محصول ووکامرس:
 * 1. متاباکس قیمت دستی (در صفحه ویرایش محصول/متغیر)
 */
class WTC_Product_Admin {

	public function __construct() {
		// 1. افزودن متاباکس برای قیمت دستی (برای محصولات ساده و متغیر)
		add_action( 'woocommerce_product_options_pricing', array( $this, 'add_manual_price_field_simple' ) );
		add_action( 'woocommerce_variation_options_pricing', array( $this, 'add_manual_price_field_variable' ), 10, 3 );
		
		// 2. ذخیره فیلدهای متاباکس
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_manual_price_field_simple' ) );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save_manual_price_field_variable' ), 10, 2 );
	}

	/**
	 * 1. افزودن فیلد قیمت دستی برای محصولات ساده
	 */
	public function add_manual_price_field_simple() {
		woocommerce_wp_text_input( array(
			'id'          => '_tap30_manual_price',
			'label'       => __( 'قیمت دستی تپسی ۳۰ (تومان)', 'woo-tap30shop-connector' ),
			'description' => __( 'این قیمت، درصد افزایش سراسری را لغو (Override) می‌کند. خالی بگذارید تا از تنظیمات سراسری استفاده شود.', 'woo-tap30shop-connector' ),
			'desc_tip'    => true,
			'data_type'   => 'price',
		) );
	}

	/**
	 * 1. افزودن فیلد قیمت دستی برای متغیرها
	 */
	public function add_manual_price_field_variable( $loop, $variation_data, $variation ) {
		woocommerce_wp_text_input( array(
			'id'          => "_tap30_manual_price[{$loop}]",
			'name'        => "_tap30_manual_price[{$loop}]",
			'label'       => __( 'قیمت دستی تپسی ۳۰ (تومان)', 'woo-tap30shop-connector' ),
			'wrapper_class' => 'form-row form-row-first',
			'value'       => get_post_meta( $variation->ID, '_tap30_manual_price', true ),
			'data_type'   => 'price',
			'desc_tip'    => true,
			'description' => __( 'این قیمت، درصد افزایش سراسری را لغو (Override) می‌کند.', 'woo-tap30shop-connector' ),
		) );
	}

	/**
	 * 2. ذخیره فیلد محصول ساده
	 */
	public function save_manual_price_field_simple( $post_id ) {
		$price = isset( $_POST['_tap30_manual_price'] ) ? wc_clean( $_POST['_tap30_manual_price'] ) : '';
		update_post_meta( $post_id, '_tap30_manual_price', $price );
	}

	/**
	 * 2. ذخیره فیلد متغیر
	 */
	public function save_manual_price_field_variable( $variation_id, $i ) {
		$price = isset( $_POST['_tap30_manual_price'][ $i ] ) ? wc_clean( $_POST['_tap30_manual_price'][ $i ] ) : '';
		update_post_meta( $variation_id, '_tap30_manual_price', $price );
	}
}