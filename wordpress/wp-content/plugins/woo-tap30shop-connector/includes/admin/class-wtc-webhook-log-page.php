<?php
// خروج در صورت دسترسی مستقیم
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * کلاس WTC_Webhook_Log_Page
 *
 * مسئول نمایش صفحه لاگ‌های وب‌هوک در پنل ادمین.
 */
class WTC_Webhook_Log_Page {

	public static function render() {
		$log_repo = new WTC_Webhook_Log_Repository();

		$per_page = 20;
		$current_page = isset( $_GET['paged'] ) ? max( 1, intval( $_GET['paged'] ) ) : 1;
		$total_items = $log_repo->get_log_count();
		$total_pages = ceil( $total_items / $per_page );

		$logs = $log_repo->get_all_logs( $per_page, $current_page );
		?>
		<style>
			.log-table-status {
				font-weight: bold;
				padding: 4px 8px;
				border-radius: 4px;
				color: #fff;
				text-align: center;
				display: inline-block;
				min-width: 80px;
			}
			.status-processed { background-color: #2271b1; }
			.status-received { background-color: #7e7e7e; }
			.status-unauthenticated { background-color: #d63638; }
			.status-error { background-color: #d63638; }
			
			.log-details summary {
				cursor: pointer;
				color: #2271b1;
			}
			.log-details pre {
				background-color: #f3f3f3;
				padding: 10px;
				border-radius: 4px;
				white-space: pre-wrap;
				word-break: break-all;
				direction: ltr;
				text-align: left;
			}
		</style>
		<div class="wrap">
			<h1><?php _e( 'لاگ درخواست‌های وب‌هوک تپسی ۳۰', 'woo-tap30shop-connector' ); ?></h1>
			<p><?php _e( 'در این صفحه می‌توانید تاریخچه تمام درخواست‌هایی که از طرف تپسی ۳۰ به وب‌هوک شما ارسال شده است را مشاهده کنید.', 'woo-tap30shop-connector' ); ?></p>

			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th style="width: 5%;"><?php _e( 'شناسه', 'woo-tap30shop-connector' ); ?></th>
						<th style="width: 15%;"><?php _e( 'زمان دریافت', 'woo-tap30shop-connector' ); ?></th>
						<th style="width: 10%;"><?php _e( 'وضعیت', 'woo-tap30shop-connector' ); ?></th>
						<th><?php _e( 'یادداشت / خطا', 'woo-tap30shop-connector' ); ?></th>
						<th style="width: 15%;"><?php _e( 'مشاهده درخواست', 'woo-tap30shop-connector' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $logs ) ) : ?>
						<tr>
							<td colspan="5"><?php _e( 'هیچ لاگی یافت نشد.', 'woo-tap30shop-connector' ); ?></td>
						</tr>
					<?php else : ?>
						<?php foreach ( $logs as $log ) : ?>
							<tr>
								<td><?php echo esc_html( $log->id ); ?></td>
								<td><?php echo esc_html( $log->received_at ); ?></td>
								<td>
									<span class="log-table-status status-<?php echo esc_attr( $log->status ); ?>">
										<?php echo esc_html( $log->status ); ?>
									</span>
								</td>
								<td><?php echo esc_html( $log->notes ); ?></td>
								<td>
									<details class="log-details">
										<summary><?php _e( 'نمایش جزئیات', 'woo-tap30shop-connector' ); ?></summary>
										<h4><?php _e( 'هدرهای درخواست', 'woo-tap30shop-connector' ); ?></h4>
										<pre><?php echo esc_html( wp_json_encode( json_decode($log->request_headers), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) ); ?></pre>
										<h4><?php _e( 'بدنه درخواست', 'woo-tap30shop-connector' ); ?></h4>
										<pre><?php echo esc_html( wp_json_encode( json_decode($log->request_body), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) ); ?></pre>
									</details>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<?php if ( $total_pages > 1 ) : ?>
				<div class="tablenav">
					<div class="tablenav-pages">
						<span class="displaying-num"><?php printf( __( '%s آیتم', 'woo-tap30shop-connector' ), $total_items ); ?></span>
						<span class="pagination-links">
							<?php
							echo paginate_links( array(
								'base'      => add_query_arg( 'paged', '%#%' ),
								'format'    => '',
								'prev_text' => __( '&laquo;' ),
								'next_text' => __( '&raquo;' ),
								'total'     => $total_pages,
								'current'   => $current_page,
							) );
							?>
						</span>
					</div>
				</div>
			<?php endif; ?>

		</div>
		<?php
	}
}
