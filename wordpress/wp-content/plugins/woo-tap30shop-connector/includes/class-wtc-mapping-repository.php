<?php
// خروج در صورت دسترسی مستقیم
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * کلاس WTC_Mapping_Repository
 *
 * این کلاس تمام تعاملات با جدول سفارشی دیتابیس `wp_wtc_tap30_mapping` را مدیریت می‌کند.
 * بازنویسی شده برای API و ساختار داده تپسی ۳۰.
 */
class WTC_Mapping_Repository {

	private $table_name;

	public function __construct() {
		global $wpdb;
		$this->table_name = $wpdb->prefix . WTC_MAPPING_TABLE;
	}

	/**
	 * این متد یک آرایه کامل از اطلاعات محصول را دریافت کرده و در دیتابیس ذخیره می‌کند.
	 *
	 * @param array $product_data آرایه‌ای حاوی تمام اطلاعات محصول از API
	 */
	public function insert_or_update_mapping( $product_data ) {
		global $wpdb;
		$now = current_time( 'mysql' );

		// مقادیر پیش‌فرض برای فیلدهای جدید
		$defaults = [
			'id'              => '',
			'sku'             => '',
			'title'           => '', // عنوان از API تپسی نمی‌آید، اما فیلد آن برای آینده وجود دارد
			'originalPrice'   => 0,
			'finalPrice'      => 0,
			'availableQuantity' => 0,
		];
		$data = wp_parse_args( $product_data, $defaults );

		// کوئری INSERT ... ON DUPLICATE KEY UPDATE برای کارایی بالا
		$wpdb->query( $wpdb->prepare(
			"INSERT INTO $this->table_name (
				tap30_id, wc_sku, title, original_price, final_price, stock, last_synced
			) VALUES (
				%s, %s, %s, %d, %d, %d, %s
			)
			ON DUPLICATE KEY UPDATE
				wc_sku = VALUES(wc_sku),
				title = VALUES(title),
				original_price = VALUES(original_price),
				final_price = VALUES(final_price),
				stock = VALUES(stock),
				last_synced = VALUES(last_synced)",
			$data['id'],
			trim($data['sku']),
			$data['title'],
			$data['originalPrice'],
			$data['finalPrice'],
			$data['availableQuantity'],
			$now
		) );
	}

	/**
	 * تمام رکوردهای نگاشت مربوط به یک SKU را برمی‌گرداند.
	 * در تپسی ۳۰، هر SKU باید یکتا باشد، بنابراین انتظار داریم یک نتیجه برگردد.
	 *
	 * @param string $sku
	 * @return array|null
	 */
	public function get_mappings_by_sku( $sku ) {
		global $wpdb;
		if ( empty($sku) ) {
			return null;
		}
		$results = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM $this->table_name WHERE wc_sku = %s",
			$sku
		) );
		return $results;
	}

	/**
	 * پاک کردن تمام رکوردهای نگاشت (مثلاً قبل از همگام‌سازی مجدد)
	 */
	public function clear_all_mappings() {
		global $wpdb;
		// به جای TRUNCATE، جدول را کاملاً حذف و دوباره ایجاد می‌کنیم.
		// این تضمین می‌کند که ساختار جدول همیشه ۱۰۰٪ صحیح است (با UNIQUE KEY).
		$wpdb->query( "DROP TABLE IF EXISTS $this->table_name" );

		// فراخوانی مجدد منطق ایجاد جدول از کلاس فعال‌ساز
		if ( ! class_exists( 'WTC_Activator' ) ) {
			require_once WTC_PLUGIN_DIR . 'includes/class-wtc-activator.php';
		}
		WTC_Activator::run_creator();
	}
	
	/**
	 * دریافت تمام رکوردهای نگاشت به همراه وضعیت آن‌ها در ووکامرس
	 * @return array
	 */
	public function get_all_mappings_with_woo_status() {
		global $wpdb;
		
		// مرحله ۱: یک آرایه کمکی از SKU به ID محصول در ووکامرس تهیه می‌کنیم
		$woo_products_raw = $wpdb->get_results(
			"SELECT post_id, meta_value AS sku FROM {$wpdb->postmeta} 
			 WHERE meta_key = '_sku' AND meta_value != ''"
		);
		$woo_sku_to_id_lookup = array();
		if ($woo_products_raw) {
			foreach ($woo_products_raw as $product) {
				$woo_sku_to_id_lookup[$product->sku] = $product->post_id;
			}
		}

		// مرحله ۲: تمام رکوردهای ذخیره شده از تپسی را می‌خوانیم
		$sql = "SELECT id, wc_sku, tap30_id, original_price, final_price, stock, title FROM $this->table_name ORDER BY wc_sku ASC";
		$all_mappings = $wpdb->get_results( $sql );
		
		$report_data = array(
			'mapped' => array(),
			'woo_missing' => array(),
			'tap30_sku_missing' => array()
		);
		
		if ( $all_mappings ) {
			foreach ( $all_mappings as $row ) {
				// --- پردازش و رندر کردن ویژگی‌ها ---
				$attributes_string = '';
				// داده‌های تپسی ۳۰ فیلد variation_attributes را با ساختار متفاوتی دارند یا اصلا ندارند.
				// این بخش برای سازگاری با اسنپ‌شاپ بود و برای تپسی باید تطبیق داده شود یا حذف گردد.
				// فعلا آن را خالی می‌گذاریم تا خطا ندهد.
				$row->tap30_attributes_rendered = $attributes_string;

				$tap30_sku = trim($row->wc_sku);
				
				// دسته‌بندی رکوردها
				if ( empty( $tap30_sku ) ) {
					// حالت ۱: محصول در تپسی SKU ندارد
					$row->title = $row->title ?: '[فاقد عنوان در تپسی]'; // استفاده از عنوان ذخیره شده اگر وجود داشت
					$report_data['tap30_sku_missing'][] = $row;
				} else {
					// حالت ۲: محصول در ووکامرس یافت شد
					if ( isset( $woo_sku_to_id_lookup[ $tap30_sku ] ) ) {
						$post_id = $woo_sku_to_id_lookup[ $tap30_sku ];
						$row->title = get_the_title($post_id); // عنوان را از ووکامرس می‌خوانیم
						$report_data['mapped'][] = $row;
					} else {
						// حالت ۳: محصول در ووکامرس یافت نشد
						$row->title = $row->title ?: '[محصول در ووکامرس یافت نشد]';
						$report_data['woo_missing'][] = $row;
					}
				}
			}
		}
		
		return $report_data;
	}
}