<?php // File: woo-snappshop-connector/includes/class-wsc-order-manager.php
// خروج در صورت دسترسی مستقیم
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * کلاس WSC_Order_Manager
 *
 * مسئول تمام منطق مربوط به سفارش‌ها برای مغایرت‌گیری:
 * 1. ثبت وضعیت‌های سفارشی (Pending, Shipped, Cancelled, Returned)
 * 2. افزودن یادداشت خودکار (Audit Trail) هنگام تغییر وضعیت
 */
class WSC_Order_Manager {

	public function __construct() {
		// افزودن وضعیت‌های سفارشی به لیست وضعیت‌های ووکامرس
		add_filter( 'wc_order_statuses', array( $this, 'add_custom_statuses_to_list' ) );
		
		// افزودن یادداشت خودکار هنگام تغییر وضعیت
		add_action( 'woocommerce_order_status_changed', array( $this, 'add_audit_note_on_status_change' ), 10, 4 );

		// جلوگیری از کاهش موجودی برای سفارش‌های انبار اسنپ
		add_filter( 'woocommerce_can_reduce_order_stock', array( $this, 'prevent_warehouse_order_stock_reduction' ), 10, 2 );

		// اضافه کردن ستون روش ارسال به جدول سفارشات ووکامرس
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_shipping_method_column' ) );
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_shipping_method_column' ) ); // HPOS
		
		// پر کردن مقدار ستون روش ارسال
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'populate_shipping_method_column' ), 10, 2 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'populate_shipping_method_column' ), 10, 2 ); // HPOS

		// نمایش باکس هشدار زرد رنگ در صفحه ویرایش سفارش
		add_action( 'woocommerce_admin_order_data_after_order_details', array( $this, 'display_warehouse_order_warning' ) );
	}

	/**
	 * 1. ثبت وضعیت‌های سفارش سفارشی در وردپرس
	 */
	public function register_custom_order_statuses() {
		register_post_status( 'wc-snapp-pending', array(
			'label'                     => __( 'در انتظار (اسنپ شاپ)', 'woo-snappshop-connector' ),
			'public'                    => true,
			'exclude_from_search'       => false,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			'label_count'               => _n_noop( 'در انتظار (اسنپ شاپ) <span class="count">(%s)</span>', 'در انتظار (اسنپ شاپ) <span class="count">(%s)</span>', 'woo-snappshop-connector' ),
		) );
		register_post_status( 'wc-snapp-shipped', array(
			'label'                     => __( 'ارسال شده (اسنپ شاپ)', 'woo-snappshop-connector' ),
			'public'                    => true,
			'exclude_from_search'       => false,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			'label_count'               => _n_noop( 'ارسال شده (اسنپ شاپ) <span class="count">(%s)</span>', 'ارسال شده (اسنپ شاپ) <span class="count">(%s)</span>', 'woo-snappshop-connector' ),
		) );
		register_post_status( 'wc-snapp-cancelled', array(
			'label'                     => __( 'لغو شده (اسنپ شاپ)', 'woo-snappshop-connector' ),
			'public'                    => true,
			'exclude_from_search'       => false,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			'label_count'               => _n_noop( 'لغو شده (اسنپ شاپ) <span class="count">(%s)</span>', 'لغو شده (اسنپ شاپ) <span class="count">(%s)</span>', 'woo-snappshop-connector' ),
		) );
		register_post_status( 'wc-snapp-returned', array(
			'label'                     => __( 'مرجوعی (اسنپ شاپ)', 'woo-snappshop-connector' ),
			'public'                    => true,
			'exclude_from_search'       => false,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			'label_count'               => _n_noop( 'مرجوعی (اسنپ شاپ) <span class="count">(%s)</span>', 'مرجوعی (اسنپ شاپ) <span class="count">(%s)</span>', 'woo-snappshop-connector' ),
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
				$new_statuses['wc-snapp-pending'] = __( 'در انتظار (اسنپ شاپ)', 'woo-snappshop-connector' );
				$new_statuses['wc-snapp-shipped'] = __( 'ارسال شده (اسنپ شاپ)', 'woo-snappshop-connector' );
				$new_statuses['wc-snapp-cancelled'] = __( 'لغو شده (اسنپ شاپ)', 'woo-snappshop-connector' );
				$new_statuses['wc-snapp-returned'] = __( 'مرجوعی (اسنپ شاپ)', 'woo-snappshop-connector' );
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
		$snapp_statuses = array(
			'wc-snapp-pending',
			'wc-snapp-shipped',
			'wc-snapp-cancelled',
			'wc-snapp-returned',
		);

		// اگر وضعیت جدید یکی از وضعیت‌های اسنپ شاپ است
		if ( in_array( $new_status, $snapp_statuses ) ) {
			// اگر وضعیت قبلی هم یکی از وضعیت‌های اسنپ بود، برای جلوگیری از یادداشت تکراری در زمان ایجاد، چک می‌کنیم
			if ( $old_status === $new_status && $order->get_meta('_snapp_order_just_created') === 'yes' ) {
				$order->delete_meta_data('_snapp_order_just_created');
				return;
			}

			$status_label = wc_get_order_status_name( $new_status );
			$note = sprintf(
				__( 'وضعیت سفارش به %s تغییر یافت. (تغییر از %s)', 'woo-snappshop-connector' ),
				$status_label,
				wc_get_order_status_name( $old_status )
			);
			
			// افزودن یادداشت خصوصی به سفارش
			$order->add_order_note( $note, false, false ); // is_customer_note = false, added_by_user = false
		}
	}

	/**
	 * جلوگیری از کاهش موجودی ووکامرس برای سفارش‌هایی که از انبار اسنپ ارسال می‌شوند
	 *
	 * @param bool $can_reduce
	 * @param WC_Order $order
	 * @return bool
	 */
	public function prevent_warehouse_order_stock_reduction( $can_reduce, $order ) {
		if ( $order ) {
			if ( $order->get_meta( '_snapp_fulfilled_by_warehouse' ) === 'yes' ) {
				return false;
			}
			
			// اگر سفارش اسنپ است و تاریخ ثبت آن قبل از تاریخ شروع همگام‌سازی است، موجودی ووکامرس را کاهش نده
			if ( $order->get_meta( '_is_snapp_order' ) === 'yes' ) {
				$wsc_settings = get_option( 'wsc_settings', array() );
				$start_date = isset( $wsc_settings['accounting_sync_start_date'] ) ? trim( $wsc_settings['accounting_sync_start_date'] ) : '';
				if ( ! empty( $start_date ) ) {
					$order_date = $order->get_date_created();
					if ( $order_date ) {
						if ( $order_date->getTimestamp() < strtotime( $start_date ) ) {
							return false;
						}
					}
				}
			}
		}
		return $can_reduce;
	}

	/**
	 * اضافه کردن ستون «روش ارسال» به لیست سفارشات
	 */
	public function add_shipping_method_column( $columns ) {
		$new_columns = array();
		foreach ( $columns as $key => $column ) {
			$new_columns[ $key ] = $column;
			if ( 'order_status' === $key || 'status' === $key ) {
				$new_columns['wsc_shipping_method'] = __( 'روش ارسال', 'woo-snappshop-connector' );
			}
		}
		
		if ( ! isset( $new_columns['wsc_shipping_method'] ) ) {
			$new_columns['wsc_shipping_method'] = __( 'روش ارسال', 'woo-snappshop-connector' );
		}
		
		return $new_columns;
	}

	/**
	 * پر کردن ستون روش ارسال برای هر سفارش
	 */
	public function populate_shipping_method_column( $column, $order ) {
		if ( is_numeric( $order ) ) {
			$order = wc_get_order( $order );
		}
		
		if ( 'wsc_shipping_method' === $column && $order ) {
			if ( $order->get_meta( '_is_snapp_order' ) === 'yes' ) {
				if ( $order->get_meta( '_snapp_fulfilled_by_warehouse' ) === 'yes' ) {
					echo '<span class="badge" style="background-color: #ff9800; color: #fff; padding: 4px 8px; border-radius: 4px; font-weight: bold; display: inline-block; font-size: 11px;">انبار اسنپ (FBS)</span>';
				} else {
					$delivery_type = strtoupper( $order->get_meta( '_snapp_delivery_type' ) );
					if ( $delivery_type === 'EXPRESS' ) {
						echo '<span class="badge" style="background-color: #4caf50; color: #fff; padding: 4px 8px; border-radius: 4px; font-weight: bold; display: inline-block; font-size: 11px;">پیک اکسپرس (اسنپ)</span>';
					} elseif ( $delivery_type === 'NORMAL' ) {
						echo '<span class="badge" style="background-color: #2196f3; color: #fff; padding: 4px 8px; border-radius: 4px; font-weight: bold; display: inline-block; font-size: 11px;">عادی انبار (اسنپ)</span>';
					} elseif ( $delivery_type === 'NEXT_DAY' ) {
						echo '<span class="badge" style="background-color: #9c27b0; color: #fff; padding: 4px 8px; border-radius: 4px; font-weight: bold; display: inline-block; font-size: 11px;">نکس دی انبار (اسنپ)</span>';
					} else {
						echo '<span class="badge" style="background-color: #795548; color: #fff; padding: 4px 8px; border-radius: 4px; font-weight: bold; display: inline-block; font-size: 11px;">' . esc_html( $delivery_type ) . ' (اسنپ)</span>';
					}
				}
			} else {
				$shipping_methods = $order->get_shipping_methods();
				if ( ! empty( $shipping_methods ) ) {
					$names = array();
					foreach ( $shipping_methods as $method ) {
						$names[] = $method->get_name();
					}
					echo esc_html( implode( ', ', $names ) );
				} else {
					echo '<span style="color: #999;">—</span>';
				}
			}
		}
	}

	/**
	 * نمایش باکس هشدار زرد رنگ در بالای صفحه ویرایش سفارش
	 */
	public function display_warehouse_order_warning( $order ) {
		if ( $order && $order->get_meta( '_snapp_fulfilled_by_warehouse' ) === 'yes' ) {
			echo '<div class="clear"></div>';
			echo '<div class="wsc-warehouse-order-warning" style="background-color: #fff3cd; border: 1px solid #ffeeba; color: #856404; padding: 15px; border-radius: 4px; margin-top: 20px; font-size: 14px; font-weight: bold; line-height: 1.6; clear: both; width: 100%; box-sizing: border-box; display: block;">';
			echo '⚠️ <strong>توجه مهم:</strong> این سفارش از انبار اسنپ ارسال شده است (آیتم مرجوعی قبلی در انبار اسنپ). نیازی به بسته‌بندی و ارسال مجدد توسط فروشگاه نیست و موجودی فروشگاه کاهش نیافته است.';
			echo '</div>';
		}
	}
}