<?php
// خروج در صورت دسترسی مستقیم
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * کلاس مدیریت صف برای افزونه اتصال به تپسی ۳۰
 */
class WTC_Queue_Manager {

	public function schedule_product_sync( $product_id, $options_snapshot, $priority = 'batch' ) {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		$hook = 'wtc_run_single_product_sync_job';
		$args = array( 
			$product_id,
			$options_snapshot
		);
		if ( $this->is_job_scheduled( $hook, $args ) ) {
			return;
		}
		if ( $priority === 'realtime' ) {
			as_enqueue_async_action( $hook, $args, 'wtc-realtime-sync' );
		} else {
			as_schedule_single_action( time() + 60, $hook, $args, 'wtc-batch-sync' );
		}
	}

	/**
	 * زمان‌bندی یک کار برای دریافت لیست محصولات از API
	 */
	public function schedule_id_fetch_job( $page = 1 ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		
		$hook = 'wtc_run_id_fetch_job';
		$args = array( 
			'page' => $page
		);

		// اگر کاری با همین صفحه در حالت انتظار بود، دوباره اضافه نکن
		if ( $this->is_job_scheduled( $hook, $args, 'wtc-api-fetch' ) ) {
			return;
		}

		// افزودن تأخیر برای جلوگیری از خطای "Rate Limit"
		$delay_in_seconds = ( $page === 1 ) ? 0 : 5; 

		as_schedule_single_action( time() + $delay_in_seconds, $hook, $args, 'wtc-api-fetch' );
	}

	/**
	 * بررسی اینکه آیا کاری با هوک و آرگومان‌های مشخص در صف است یا خیر
	 */
	private function is_job_scheduled( $hook, $args, $group = '' ) {
		$params = array(
			'hook'   => $hook,
			'args'   => $args,
			'status' => 'pending',
		);
		if ( ! empty( $group ) ) {
			$params['group'] = $group;
		}
		$jobs = as_get_scheduled_actions( $params );
		return ! empty( $jobs );
	}
}