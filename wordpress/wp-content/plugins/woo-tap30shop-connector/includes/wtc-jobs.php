<?php // File: woo-tap30shop-connector/includes/wtc-jobs.php
// خروج در صورت دسترسی مستقیم
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * فایل جاب‌های پس‌زمینه برای اتصال به تپسی۳۰.
 * بازنویسی شده برای API و منطق تپسی۳۰.
 */

/**
 * جاب همگام‌سازی یک محصول تکی (قیمت و موجودی).
 * این تابع توسط Action Scheduler در پس‌زمینه اجرا می‌شود.
 *
 * @param int   $product_id       شناسه محصول ووکامرس.
 * @param array $options_snapshot یک اسنپ‌شات از تنظیمات در زمان صف‌بندی جاب.
 * @throws Exception اگر خطایی در API رخ دهد تا Action Scheduler بتواند دوباره تلاش کند.
 */
function wtc_run_single_product_sync_job( $product_id, $options_snapshot = null ) {
	wtc_log_to_db( "--- Starting single product sync job for Tap30 ---" );
	wtc_log_to_db( "Product ID received: " . $product_id );

	if ( empty( $product_id ) ) {
		wtc_log_to_db( "Error: Product ID is missing. Aborting job." );
		return;
	}
	
	if ( $options_snapshot === null ) {
		$options_snapshot = get_option('wtc_settings');
		wtc_log_to_db( "Options snapshot was null, loaded fresh options." );
	}

	$product = wc_get_product( $product_id );
	if ( ! $product ) {
		wtc_log_to_db( "Error: Could not find WC_Product with ID: $product_id. Aborting job." );
		return;
	}
	
	$sku = $product->get_sku();
	if ( empty( $sku ) ) {
		wtc_log_to_db( "Info: Product ID $product_id has no SKU. Skipping sync." );
		return;
	}

	// [GEMINI] مهم: چک می‌کنیم که آیا این SKU در جدول نگاشت ما وجود دارد یا خیر.
	// این کار از ارسال آپدیت برای محصولاتی که در تپسی نیستند، جلوگیری می‌کند.
	$mapping_repo = new WTC_Mapping_Repository();
	$mapping_exists = $mapping_repo->get_mappings_by_sku($sku);
	if ( empty($mapping_exists) ) {
		wtc_log_to_db( "Info: SKU '$sku' (Product ID: $product_id) not found in Tap30 mapping table. Skipping sync." );
		return;
	}

	// در تپسی۳۰، هر SKU یونیک است و نیازی به جستجوی چندگانه نیست.
	$stock = $product->get_stock_quantity();
	if ( $stock === null ) {
		$stock = 0; 
		wtc_log_to_db( "Info: Product ID $product_id does not manage stock. Setting stock to 0." );
	}

	// از Product Manager برای محاسبه قیمت‌های نهایی استفاده می‌کنیم
	$product_manager = new WTC_Product_Manager();
	$product_manager->options = $options_snapshot;
	$calculated_prices = $product_manager->calculate_tap30_prices( $product );
	
	// ساختار payload برای تپسی۳۰ بر اساس SKU است
	$products_payload = array(
		array(
			'id'         => $sku, // 'id' در اینجا همان SKU است
			'stock'      => (int) $stock,
			'price'      => $calculated_prices['price'], // originalPrice
			'specialprice' => $calculated_prices['specialprice'], // finalPrice
		)
	);

	wtc_log_to_db( "Final payload for SKU $sku: " . wp_json_encode($products_payload) );

	$api_service = new WTC_API_Service( $options_snapshot );
	$result = $api_service->put_products( $products_payload ); // استفاده از متد جدید put_products

	if ( is_wp_error( $result ) ) {
		$error_message = 'WTC Sync job FAILED for SKU: ' . $sku . ' Error: ' . $result->get_error_message();
		wtc_log_to_db( "FATAL: " . $error_message );
		throw new Exception( $error_message );
	}
	
	wtc_log_to_db( "SUCCESS: Sync job completed for SKU: $sku. Price: {$calculated_prices['price']}, Special Price: {$calculated_prices['specialprice']}, Stock: {$stock}." );
}
add_action( 'wtc_run_single_product_sync_job', 'wtc_run_single_product_sync_job', 10, 2 );


/**
 * جاب دریافت لیست محصولات از API تپسی۳۰ (برای پر کردن جدول نگاشت)
 *
 * @param array $args آرگومان‌های جاب، شامل 'page'.
 * @throws Exception در صورت بروز خطای جدی.
 */
function wtc_run_id_fetch_job( $args ) {
	wtc_log_to_db( "--- Starting ID fetch job for Tap30 ---" );
	
	try {
		// [FIX] Defensive code against environments that corrupt job arguments.
		$page = 1; // Default value
		if ( is_array($args) && isset($args['page']) ) {
			$page = (int) $args['page'];
		} elseif ( is_numeric($args) ) {
			$page = (int) $args;
		}
		wtc_log_to_db( "Fetching page: " . $page );
	
		$options_snapshot = get_option( 'wtc_settings' );
		if ( empty( $options_snapshot['api_token'] ) ) {
			throw new Exception( 'API Token is not set in wtc_settings.' );
		}
		
		$api_service = new WTC_API_Service( $options_snapshot );
		$result = $api_service->get_products_page( $page );
		
		if ( is_wp_error( $result ) ) {
			throw new Exception( 'API Error on get_products_page: ' . $result->get_error_message() );
		}
		
		// ساختار پاسخ تپسی ۳۰ متفاوت است. محصولات در data.items و اطلاعات صفحه بندی در data قرار دارند.
		$products = isset( $result['data']['items'] ) ? $result['data']['items'] : array();
		$pagination_data = isset( $result['data'] ) ? $result['data'] : array();
		
		// [DEBUG] لاگ کردن تعداد محصولات یافت شده
		wtc_log_to_db( "[DEBUG] Product count immediately after parsing: " . count($products) );

		$mapping_repo = new WTC_Mapping_Repository();
		if ( ! empty( $products ) ) {
			wtc_log_to_db( "Found " . count($products) . " products on page " . $page );
			foreach ( $products as $product_data ) {
				if ( ! empty( $product_data['id'] ) ) {
					// تابع insert_or_update_mapping تمام فیلدهای لازم را از پاسخ API استخراج می‌کند
					$mapping_repo->insert_or_update_mapping( $product_data );
				}
			}
		} else {
			wtc_log_to_db( "No products found on page " . $page );
		}
		
		// محاسبه صفحه بندی بر اساس ساختار جدید
		$api_current_page = isset( $pagination_data['page'] ) ? (int) $pagination_data['page'] : $page;
		$total_count = isset( $pagination_data['totalCount'] ) ? (int) $pagination_data['totalCount'] : 0;
		$page_size = isset( $pagination_data['pageSize'] ) ? (int) $pagination_data['pageSize'] : 50; // مقدار پیش فرض
		$total_pages = ( $page_size > 0 ) ? ceil( $total_count / $page_size ) : 0;
		
		// [DEBUG] لاگ کردن مقادیر صفحه بندی
		wtc_log_to_db( "[DEBUG] Pagination values: page_arg={$page}, api_currentPage={$api_current_page}, totalPages={$total_pages}, totalCount={$total_count}, pageSize={$page_size}" );

		update_option( 'wtc_fetch_status', array( 'current' => $api_current_page, 'total' => $total_pages ) );

		// [FIX] برای جلوگیری از حلقه بی‌نهایت، همیشه از شماره صفحه ورودی ($page) برای محاسبه صفحه بعدی استفاده می‌کنیم.
		if ( $page < $total_pages ) {
			$next_page = $page + 1;
			$queue_manager = new WTC_Queue_Manager();
			$queue_manager->schedule_id_fetch_job( $next_page );
			wtc_log_to_db( "Scheduled next fetch job for page " . $next_page );
		} else {
			update_option( 'wtc_fetch_status', 'complete' );
			wtc_log_to_db( "--- ID fetch process completed successfully. ---" );
		}

	} catch ( \Throwable $e ) {
		$error_message = $e->getMessage();
		update_option( 'wtc_fetch_status', 'failed: ' . $error_message );
		wtc_log_to_db( "FATAL ERROR in fetch job: " . $error_message );
	}
}
add_action( 'wtc_run_id_fetch_job', 'wtc_run_id_fetch_job', 10, 1 );


/**
 * جاب برای تست آپدیت (PUT) در پس‌زمینه
 */
function wtc_run_test_put_job() {
	try {
		update_option( 'wtc_test_put_status', 'starting' );
		$options_snapshot = get_option( 'wtc_settings' );

		if ( empty( $options_snapshot['api_token'] ) ) {
			throw new Exception( 'API Token not found in background job.' );
		}
		
		$api_service = new WTC_API_Service( $options_snapshot );
		$result = $api_service->test_put_request(); // استفاده از متد جدید test_put_request

		if ( is_wp_error( $result ) ) {
			throw new Exception( $result->get_error_message() );
		} else {
			// پاسخ موفقیت آمیز در تپسی معمولا بدنه خالی دارد
			$message = 'Success! API returned a 2xx status code. Response body: ' . wp_json_encode($result);
			update_option( 'wtc_test_put_status', 'success: ' . $message );
		}
	
	} catch ( \Throwable $e ) {
		$error_message = $e->getMessage();
		update_option( 'wtc_test_put_status', 'failed: ' . $error_message );
	}
}
add_action( 'wtc_run_test_put_job', 'wtc_run_test_put_job', 10, 1 );