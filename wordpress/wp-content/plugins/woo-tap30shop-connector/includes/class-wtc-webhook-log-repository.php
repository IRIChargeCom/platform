<?php
// خروج در صورت دسترسی مستقیم
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * کلاس WTC_Webhook_Log_Repository
 *
 * این کلاس تمام تعاملات با جدول لاگ وب‌هوک `wp_wtc_webhook_logs` را مدیریت می‌کند.
 */
class WTC_Webhook_Log_Repository {

	private $table_name;

	public function __construct() {
		global $wpdb;
		$this->table_name = $wpdb->prefix . 'wtc_webhook_logs';
	}

	/**
	 * یک رکورد لاگ جدید در دیتابیس ثبت می‌کند.
	 *
	 * @param array  $headers هدرهای درخواست.
	 * @param string $body    بدنه خام درخواست.
	 * @param string $status  وضعیت پردازش (مثلاً 'received', 'processed', 'error').
	 * @param string $notes   یادداشت‌های اضافی یا پیام‌های خطا.
	 * @return int|false ID رکورد ثبت شده یا false در صورت خطا.
	 */
	public function log_request( $headers, $body, $status, $notes = '' ) {
		global $wpdb;

		$result = $wpdb->insert(
			$this->table_name,
			array(
				'received_at'     => current_time( 'mysql' ),
				'request_headers' => wp_json_encode( $headers, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ),
				'request_body'    => $body,
				'status'          => $status,
				'notes'           => $notes,
			),
			array(
				'%s', // received_at
				'%s', // request_headers
				'%s', // request_body
				'%s', // status
				'%s', // notes
			)
		);

		return $result ? $wpdb->insert_id : false;
	}

	/**
	 * [GEMINI] وضعیت یک لاگ موجود را آپدیت می‌کند.
	 *
	 * @param int    $log_id
	 * @param string $status
	 * @param string $notes
	 * @return bool
	 */
	public function update_log_status( $log_id, $status, $notes = '' ) {
		global $wpdb;

		if ( ! $log_id ) {
			return false;
		}

		return $wpdb->update(
			$this->table_name,
			array(
				'status' => $status,
				'notes'  => $notes,
			),
			array( 'id' => $log_id ),
			array( '%s', '%s' ), // format for data
			array( '%d' )  // format for where
		);
	}

	/**
	 * تمام رکوردهای لاگ را برای نمایش در صفحه ادمین برمی‌گرداند.
	 *
	 * @param int $per_page تعداد رکورد در هر صفحه.
	 * @param int $page_number شماره صفحه فعلی.
	 * @return array
	 */
	public function get_all_logs( $per_page = 20, $page_number = 1 ) {
		global $wpdb;

		$offset = ( $page_number - 1 ) * $per_page;

		$sql = $wpdb->prepare(
			"SELECT * FROM $this->table_name ORDER BY received_at DESC LIMIT %d OFFSET %d",
			$per_page,
			$offset
		);

		return $wpdb->get_results( $sql );
	}

	/**
	 * تعداد کل رکوردهای لاگ را برمی‌گرداند.
	 *
	 * @return int
	 */
	public function get_log_count() {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $this->table_name" );
	}
}
