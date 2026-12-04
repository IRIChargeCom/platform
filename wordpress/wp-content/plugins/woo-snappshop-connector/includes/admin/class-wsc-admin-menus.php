<?php
// File: woo-snappshop-connector/includes/admin/class-wsc-admin-menus.php
// خروج در صورت دسترسی مستقیم
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * کلاس WSC_Admin_Menus
 *
 * مسئول ایجاد منوهای افزونه در پنل مدیریت وردپرس.
 */
class WSC_Admin_Menus {

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_plugin_menu' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_scripts' ) );
        add_filter( 'set-screen-option', array( $this, 'set_screen_option' ), 10, 3 );
	}

    public function set_screen_option( $status, $option, $value ) {
        if ( in_array( $option, array( 'wsc_products_per_page', 'wsc_logs_per_page', 'wsc_orphaned_per_page' ) ) ) {
            return $value;
        }
        return $status;
    }

    public function enqueue_admin_scripts( $hook ) {
        if ( strpos( $hook, 'wsc-manual-sync' ) !== false ) {
            wp_enqueue_script( 'wsc-admin', WSC_PLUGIN_URL . 'assets/js/wsc-admin.js', array( 'jquery' ), WSC_VERSION, true );
            wp_localize_script( 'wsc-admin', 'wsc_ajax', array(
                'ajax_url' => admin_url( 'admin-ajax.php' ),
                'nonce'    => wp_create_nonce( 'wsc_sync_nonce' ),
            ) );
        }

        if ( strpos( $hook, 'wsc-discounts' ) !== false ) {
            wp_enqueue_script( 'wsc-discounts', WSC_PLUGIN_URL . 'assets/js/wsc-discounts.js', array( 'jquery' ), WSC_VERSION, true );
            $allowed_tabs = array( 'apply', 'review', 'buybox' );
            $initial_tab  = ( isset( $_GET['tab'] ) && in_array( $_GET['tab'], $allowed_tabs, true ) ) ? sanitize_key( $_GET['tab'] ) : 'apply';
            wp_localize_script( 'wsc-discounts', 'wsc_discounts_vars', array(
                'ajax_url'          => admin_url( 'admin-ajax.php' ),
                'nonce'             => wp_create_nonce( 'wsc_sync_nonce' ),
                'today'             => current_time( 'Y-m-d' ),
                'default_days'      => 7,
                'initial_tab'       => $initial_tab,
                'threshold_percent' => (float) WSC_Settings::get( 'max_discount_alert_percent', 10 ),
            ) );
        }

        if ( strpos( $hook, 'wsc-order-list' ) !== false ) {
            wp_enqueue_script( 'jquery-ui-datepicker' );
            wp_enqueue_style( 'jquery-ui-style', '//code.jquery.com/ui/1.12.1/themes/base/jquery-ui.css' );
            wp_add_inline_script( 'jquery-ui-datepicker', 'jQuery(function($){ $(".wsc-datepicker").datepicker({dateFormat:"yy-mm-dd"}); });' );
            wp_localize_script( 'jquery', 'wsc_order_ajax', array(
                'ajax_url' => admin_url( 'admin-ajax.php' ),
                'nonce'    => wp_create_nonce( 'wsc_order_nonce' ),
            ) );
        }
    }

	/**
	 * افزودن منوهای افزونه با روش Lazy Loading برای جلوگیری از اشغال حافظه
	 */
	public function add_plugin_menu() {
		// منوی اصلی
		add_menu_page(
			__( 'اسنپ شاپ', 'woo-snappshop-connector' ),
			__( 'اسنپ شاپ', 'woo-snappshop-connector' ),
			'manage_woocommerce',
			'wsc-main-page',
			array( $this, 'render_main_page' ),
			'dashicons-store',
			56
		);

		// ۱. داشبورد
		add_submenu_page( 'wsc-main-page', 'داشبورد', 'داشبورد', 'manage_woocommerce', 'wsc-main-page', array( $this, 'render_main_page' ) );

		// ۲. تنظیمات
		add_submenu_page( 'wsc-main-page', 'تنظیمات', 'تنظیمات', 'manage_options', 'wsc-settings-page', array( $this, 'render_settings_page' ) );

		// ۳. ثبت سفارش دستی (Lazy Loaded)
		add_submenu_page( 'wsc-main-page', 'ثبت سفارش دستی', 'ثبت سفارش دستی', 'edit_shop_orders', 'wsc-manual-order', function() {
			require_once WSC_PLUGIN_DIR . 'includes/admin/class-wsc-manual-order-page.php';
			WSC_Manual_Order_Page::render();
		});

		// ۴. درون‌ریزی CSV (Lazy Loaded)
		add_submenu_page( 'wsc-main-page', 'درون‌ریزی CSV', 'درون‌ریزی CSV', 'manage_woocommerce', 'wsc-csv-import', function() {
			require_once WSC_PLUGIN_DIR . 'includes/admin/class-wsc-csv-import-page.php';
			WSC_CSV_Import_Page::render();
		});

		// ۵. مهاجرت (Lazy Loaded)
		add_submenu_page( 'wsc-main-page', 'مهاجرت', 'مهاجرت', 'manage_woocommerce', 'wsc-migration', function() {
			require_once WSC_PLUGIN_DIR . 'includes/admin/class-wsc-migration-page.php';
			$page = new WSC_Migration_Page();
			$page->render_page();
		});

		// ۶. اعلان‌ها (Lazy Loaded)
		add_submenu_page( 'wsc-main-page', 'اعلان‌ها', 'اعلان‌ها', 'manage_woocommerce', 'wsc-notifications', function() {
			require_once WSC_PLUGIN_DIR . 'includes/class-wsc-notification-manager.php';
			require_once WSC_PLUGIN_DIR . 'includes/admin/class-wsc-notifications-page.php';
			$page = new WSC_Notifications_Page();
			$page->render_page();
		});

        // ۷. لاگ‌های همگام‌سازی (Lazy Loaded)
        $logs_hook = add_submenu_page( 'wsc-main-page', 'لاگ‌ها', 'لاگ‌ها', 'manage_woocommerce', 'wsc-sync-logs', function() {
			require_once WSC_PLUGIN_DIR . 'includes/class-wsc-sync-log-repository.php';
			require_once WSC_PLUGIN_DIR . 'includes/admin/class-wsc-sync-logs-list-table.php';
			require_once WSC_PLUGIN_DIR . 'includes/admin/class-wsc-sync-logs-page.php';
			$page = new WSC_Sync_Logs_Page();
			$page->render_page();
		});
        add_action( "load-$logs_hook", function() {
            add_screen_option( 'per_page', array(
                'label'   => __( 'تعداد لاگ‌ها در صفحه', 'woo-snappshop-connector' ),
                'default' => 20,
                'option'  => 'wsc_logs_per_page'
            ) );
        });
        
        // ۸. لیست سفارشات (Lazy Loaded)
        add_submenu_page( 'wsc-main-page', 'لیست سفارشات', 'لیست سفارشات', 'manage_woocommerce', 'wsc-order-list', function() {
			require_once WSC_PLUGIN_DIR . 'includes/orders/class-wsc-order-sync-repository.php';
			require_once WSC_PLUGIN_DIR . 'includes/admin/class-wsc-order-list-page.php';
			$page = new WSC_Order_List_Page();
			$page->render_page();
		});

        // ۹. همگام‌سازی دستی (Lazy Loaded)
        $sync_hook = add_submenu_page( 'wsc-main-page', 'همگام‌سازی دستی', 'همگام‌سازی دستی', 'manage_woocommerce', 'wsc-manual-sync', function() {
			require_once WSC_PLUGIN_DIR . 'includes/class-wsc-mapping-repository.php';
            require_once WSC_PLUGIN_DIR . 'includes/admin/class-wsc-products-list-table.php';
			require_once WSC_PLUGIN_DIR . 'includes/admin/class-wsc-manual-sync-page.php';
			$page = new WSC_Manual_Sync_Page();
			$page->render_page();
		});
        add_action( "load-$sync_hook", function() {
            add_screen_option( 'per_page', array(
                'label'   => __( 'تعداد محصولات در صفحه', 'woo-snappshop-connector' ),
                'default' => 20,
                'option'  => 'wsc_products_per_page'
            ) );
        });

        // ۱۰. محصولات ناموجود (Orphaned) با بج شمارش
        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-mapping-repository.php';
        $orphaned_repo = new WSC_Mapping_Repository();
        $orphaned_count = $orphaned_repo->count_orphaned();
        $badge = $orphaned_count > 0
            ? ' <span class="awaiting-mod update-plugins count-' . $orphaned_count . '"><span class="plugin-count">' . number_format_i18n( $orphaned_count ) . '</span></span>'
            : '';

        $orphaned_hook = add_submenu_page( 'wsc-main-page',
            __( 'محصولات ناموجود', 'woo-snappshop-connector' ),
            __( 'محصولات ناموجود', 'woo-snappshop-connector' ) . $badge,
            'manage_woocommerce', 'wsc-orphaned-products', function() {
                require_once WSC_PLUGIN_DIR . 'includes/class-wsc-mapping-repository.php';
                require_once WSC_PLUGIN_DIR . 'includes/admin/class-wsc-orphaned-list-table.php';
                require_once WSC_PLUGIN_DIR . 'includes/admin/class-wsc-orphaned-products-page.php';
                $page = new WSC_Orphaned_Products_Page();
                $page->render_page();
            }
        );
        add_action( "load-$orphaned_hook", function() {
            add_screen_option( 'per_page', array(
                'label'   => __( 'تعداد در صفحه', 'woo-snappshop-connector' ),
                'default' => 20,
                'option'  => 'wsc_orphaned_per_page'
            ) );
        });

        // ۱۱. کالاهای امانی اسنپ (Lazy Loaded)
        add_submenu_page(
            'wsc-main-page',
            __( 'کالاهای امانی اسنپ', 'woo-snappshop-connector' ),
            __( 'کالاهای امانی اسنپ', 'woo-snappshop-connector' ),
            'manage_woocommerce',
            'wsc-fbs-report',
            function() {
                require_once WSC_PLUGIN_DIR . 'includes/admin/class-wsc-fbs-report-page.php';
                $page = new WSC_FBS_Report_Page();
                $page->render_page();
            }
        );

        // ۱۲. پیگیری خسارت‌ها و مطالبات (Lazy Loaded) با بج شمارش مطالبات باز
        global $wpdb;
        $claims_table = $wpdb->prefix . 'wsc_snapp_orders';
        $pending_claims_cnt = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$claims_table} WHERE is_damaged = 1 AND claim_status IN ('pending_snapp', 'needs_followup')" );
        $claims_badge = $pending_claims_cnt > 0
            ? ' <span class="awaiting-mod update-plugins count-' . $pending_claims_cnt . '" style="background-color:#d63638;"><span class="plugin-count">' . number_format_i18n( $pending_claims_cnt ) . '</span></span>'
            : '';

        add_submenu_page(
            'wsc-main-page',
            __( 'پیگیری خسارت‌ها', 'woo-snappshop-connector' ),
            __( 'پیگیری خسارت‌ها', 'woo-snappshop-connector' ) . $claims_badge,
            'manage_woocommerce',
            'wsc-claims',
            function() {
                require_once WSC_PLUGIN_DIR . 'includes/admin/class-wsc-claims-page.php';
                $page = new WSC_Claims_Page();
                $page->render_page();
            }
        );

        // ۱۳. حسابداری و تسویه فروشگاه (انبار پژواک و سود و زیان سایر انبارها)
        add_submenu_page(
            'wsc-main-page',
            __( 'تسویه حساب و سود و زیان', 'woo-snappshop-connector' ),
            __( 'تسویه حساب و سود و زیان', 'woo-snappshop-connector' ),
            'manage_woocommerce',
            'wsc-store-settlement',
            function() {
                require_once WSC_PLUGIN_DIR . 'includes/admin/class-wsc-store-settlement-page.php';
                $page = new WSC_Store_Settlement_Page();
                $page->render_page();
            }
        );

        // ۱۴. مدیریت و اعمال تخفیف‌های اسنپ شاپ (Lazy Loaded) با بج هشدار تخفیف‌های بیش از حد مجاز
        $excessive_alert_count = $orphaned_repo->count_excessive_discounts( null, 'pending' );
        $discounts_badge       = $excessive_alert_count > 0
            ? ' <span class="awaiting-mod update-plugins count-' . $excessive_alert_count . '" style="background-color:#d63638;"><span class="plugin-count">' . number_format_i18n( $excessive_alert_count ) . '</span></span>'
            : '';

        add_submenu_page(
            'wsc-main-page',
            __( 'تخفیف‌های اسنپ شاپ', 'woo-snappshop-connector' ),
            __( 'تخفیف‌های اسنپ شاپ', 'woo-snappshop-connector' ) . $discounts_badge,
            'manage_woocommerce',
            'wsc-discounts',
            function() {
                require_once WSC_PLUGIN_DIR . 'includes/admin/class-wsc-discounts-page.php';
                $page = new WSC_Discounts_Page();
                $page->render_page();
            }
        );
	}


	/**
	 * رندر صفحه اصلی (داشبورد) – با بررسی دسترسی
	 */
	public function render_main_page() {
		// 🔒 بررسی دسترسی (دفاع در عمق)
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( __( 'شما دسترسی کافی برای مشاهده این صفحه ندارید.', 'woo-snappshop-connector' ) );
		}

		// منطق شروع جاب دریافت محصولات
		if ( isset( $_POST['wsc_action'] ) && $_POST['wsc_action'] === 'fetch_ids' ) {
			if ( check_admin_referer( 'wsc_fetch_ids_action' ) ) {
				$queue = new WSC_Queue_Manager();
				$queue->schedule_id_fetch_job( 1 );
				echo '<div class="notice notice-success is-dismissible"><p>' . __( 'عملیات دریافت محصولات در پس‌زمینه آغاز شد.', 'woo-snappshop-connector' ) . '</p></div>';
			}
		}

		// منطق اجرای فوری مغایرت‌گیری از داشبورد
		if ( isset( $_POST['wsc_action'] ) && $_POST['wsc_action'] === 'run_reconciliation_now' ) {
			if ( check_admin_referer( 'wsc_reconciliation_action' ) ) {
				require_once WSC_PLUGIN_DIR . 'includes/class-wsc-reconciliation-cron.php';
				$reconciliation = new WSC_Reconciliation_Cron();
				$reconciliation->run_reconciliation();
				echo '<div class="notice notice-success is-dismissible"><p>' . __( 'عملیات بررسی و رفع مغایرت‌های موجودی و قیمت با موفقیت اجرا شد.', 'woo-snappshop-connector' ) . '</p></div>';
			}
		}

		// منطق ذخیره سریع تنظیمات مغایرت‌گیری از داشبورد
		if ( isset( $_POST['wsc_action'] ) && $_POST['wsc_action'] === 'save_reconciliation_dashboard' ) {
			if ( check_admin_referer( 'wsc_save_reconcile_dashboard' ) ) {
				$current_options = get_option( 'wsc_settings', array() );
				$current_options['enable_auto_reconciliation'] = isset( $_POST['enable_auto_reconciliation'] ) ? 1 : 0;
				if ( isset( $_POST['auto_reconciliation_interval'] ) ) {
					$current_options['auto_reconciliation_interval'] = sanitize_text_field( $_POST['auto_reconciliation_interval'] );
				}
				update_option( 'wsc_settings', $current_options );
				
				// بازتنظیم زمان‌بندی کرون
				wp_clear_scheduled_hook( WSC_Reconciliation_Cron::HOOK_NAME );
				if ( $current_options['enable_auto_reconciliation'] ) {
					wp_schedule_event( time() + 60, $current_options['auto_reconciliation_interval'], WSC_Reconciliation_Cron::HOOK_NAME );
				}
				
				echo '<div class="notice notice-success is-dismissible"><p>' . __( 'تنظیمات همگام‌سازی خودکار مغایرت‌ها با موفقیت ذخیره شد.', 'woo-snappshop-connector' ) . '</p></div>';
			}
		}

		require_once WSC_PLUGIN_DIR . 'includes/class-wsc-reconciliation-cron.php';
		$reconcile_cron = new WSC_Reconciliation_Cron();
		$mismatched_items = $reconcile_cron->get_mismatched_product_ids( 200 );
		$mismatched_count = count( $mismatched_items );
		$is_reconcile_enabled = (bool) WSC_Settings::get( 'enable_auto_reconciliation', 1 );
		$current_interval = WSC_Settings::get( 'auto_reconciliation_interval', 'every_hour' );
		$next_run = wp_next_scheduled( WSC_Reconciliation_Cron::HOOK_NAME );
		$next_run_str = $next_run ? date_i18n( 'Y/m/d H:i:s', $next_run + ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) ) : __( 'تعیین نشده', 'woo-snappshop-connector' );

		require_once WSC_PLUGIN_DIR . 'includes/class-wsc-mapping-repository.php';
		$dash_mapping_repo  = new WSC_Mapping_Repository();
		$dash_threshold     = (float) WSC_Settings::get( 'max_discount_alert_percent', 10 );
		$excessive_count    = $dash_mapping_repo->count_excessive_discounts( $dash_threshold, 'pending' );
		
		?>
		<div class="wrap">
			<h1><?php _e( 'داشبورد اتصال به اسنپ شاپ', 'woo-snappshop-connector' ); ?></h1>
			<p><?php _e( 'به افزونه اتصال ووکامرس به اسنپ شاپ خوش آمدید.', 'woo-snappshop-connector' ); ?></p>
			
			<h2><?php _e( 'همگام‌سازی خودکار و مغایرت‌گیری (Reconciliation)', 'woo-snappshop-connector' ); ?></h2>
			<div class="card" style="max-width: 800px; border-right: 4px solid #2271b1;">
				<h3 class="title" style="display:flex; justify-content:space-between; align-items:center;">
					<span><?php _e( 'پایش و رفع خودکار مغایرت‌های موجودی و قیمت', 'woo-snappshop-connector' ); ?></span>
					<span style="font-size:12px; font-weight:normal; padding: 3px 8px; border-radius: 4px; background: <?php echo $is_reconcile_enabled ? '#d1fae5; color: #065f46;' : '#f3f4f6; color: #4b5563;'; ?>">
						<?php echo $is_reconcile_enabled ? '● فعال' : '○ غیرفعال'; ?>
					</span>
				</h3>
				<p><?php _e( 'این سیستم به صورت دوره‌ای در پس‌زمینه دیتابیس را بررسی کرده و در صورت وجود هرگونه اختلاف موجودی یا قیمت بین ووکامرس و اسنپ (به‌ویژه صفر شدن موجودی جهت پیشگیری از جریمه اسنپ)، اطلاعات را به صورت خودکار تصحیح می‌کند.', 'woo-snappshop-connector' ); ?></p>
				
				<div style="background: #f8fafc; border: 1px solid #e2e8f0; padding: 12px 16px; border-radius: 6px; margin: 12px 0;">
					<p style="margin: 4px 0;">
						<strong><?php _e( 'تعداد کالاهای دارای مغایرت در حال حاضر:', 'woo-snappshop-connector' ); ?></strong>
						<span style="color: <?php echo $mismatched_count > 0 ? '#dc2626' : '#16a34a'; ?>; font-weight: bold; font-size: 15px;">
							<?php echo number_format_i18n( $mismatched_count ); ?> <?php _e( 'کالا', 'woo-snappshop-connector' ); ?>
						</span>
					</p>
					<p style="margin: 4px 0;">
						<strong><?php _e( 'زمان اجرای بعدی کرون‌جاب:', 'woo-snappshop-connector' ); ?></strong>
						<span><?php echo esc_html( $next_run_str ); ?></span>
					</p>
				</div>

				<form method="post" action="" style="margin-top: 15px; padding-top: 12px; border-top: 1px solid #eee;">
					<?php wp_nonce_field( 'wsc_save_reconcile_dashboard' ); ?>
					<input type="hidden" name="wsc_action" value="save_reconciliation_dashboard" />
					<label style="display: block; margin-bottom: 8px;">
						<input type="checkbox" name="enable_auto_reconciliation" value="1" <?php checked( $is_reconcile_enabled, true ); ?> />
						<strong><?php _e( 'فعال‌سازی همگام‌سازی خودکار مغایرت‌ها در پس‌زمینه', 'woo-snappshop-connector' ); ?></strong>
					</label>
					<div style="margin-bottom: 12px; display: flex; align-items: center; gap: 8px;">
						<label for="auto_reconciliation_interval"><?php _e( 'بازه زمانی اجرا:', 'woo-snappshop-connector' ); ?></label>
						<select name="auto_reconciliation_interval" id="auto_reconciliation_interval">
							<option value="every_thirty_minutes" <?php selected( $current_interval, 'every_thirty_minutes' ); ?>><?php _e( 'هر ۳۰ دقیقه', 'woo-snappshop-connector' ); ?></option>
							<option value="every_hour" <?php selected( $current_interval, 'every_hour' ); ?>><?php _e( 'هر ۱ ساعت (پیش‌فرض)', 'woo-snappshop-connector' ); ?></option>
							<option value="every_two_hours" <?php selected( $current_interval, 'every_two_hours' ); ?>><?php _e( 'هر ۲ ساعت', 'woo-snappshop-connector' ); ?></option>
							<option value="every_six_hours" <?php selected( $current_interval, 'every_six_hours' ); ?>><?php _e( 'هر ۶ ساعت', 'woo-snappshop-connector' ); ?></option>
						</select>
						<button type="submit" class="button button-secondary"><?php _e( 'ذخیره تنظیمات', 'woo-snappshop-connector' ); ?></button>
					</div>
				</form>

				<form method="post" action="" style="display:inline-block; margin-top: 5px;">
					<?php wp_nonce_field( 'wsc_reconciliation_action' ); ?>
					<button type="submit" name="wsc_action" value="run_reconciliation_now" class="button button-primary"><?php _e( '⚡ اجرای فوری بررسی و رفع مغایرت‌ها', 'woo-snappshop-connector' ); ?></button>
				</form>
			</div>

			<h2><?php _e( 'سایر عملیات‌های همگام‌سازی', 'woo-snappshop-connector' ); ?></h2>
			<div class="card" style="max-width: 800px;">
				<h3 class="title"><?php _e( 'دریافت محصولات از اسنپ شاپ', 'woo-snappshop-connector' ); ?></h3>
				<p><?php _e( 'برای شروع، لیست محصولات خود در اسنپ شاپ را دریافت کنید تا جدول نگاشت (ارتباط SKU با ID اسنپ) ساخته شود. این کار برای حل مشکل SKU تکراری ضروری است.', 'woo-snappshop-connector' ); ?></p>
				
				<form method="post" action="">
					<?php wp_nonce_field( 'wsc_fetch_ids_action' ); ?>
					<button type="submit" name="wsc_action" value="fetch_ids" class="button button-secondary"><?php _e( 'شروع دریافت و ساخت نگاشت محصولات', 'woo-snappshop-connector' ); ?></button>
					<p class="description"><?php _e( 'این عملیات ممکن است بسته به تعداد محصولات شما طول بکشد و در پس‌زمینه اجرا می‌شود. پس از هر تغییر دستی در پنل اسنپ شاپ، این دکمه را بزنید تا قیمت‌های جدید خوانده و بررسی شوند.', 'woo-snappshop-connector' ); ?></p>
				</form>
				<?php if ( $excessive_count > 0 ) : ?>
					<div style="margin-top:12px; padding:10px 12px; background:#fef2f2; border:1px solid #fecaca; border-right:4px solid #dc2626; border-radius:4px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
						<span style="color:#991b1b; font-weight:600;">
							<?php printf( __( '⚠️ %s محصول در اسنپ دارای تخفیف یا افت قیمت بیش از %s٪ نسبت به قیمت پایه مورد انتظار هستند.', 'woo-snappshop-connector' ), number_format_i18n( $excessive_count ), esc_html( $dash_threshold ) ); ?>
						</span>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=wsc-discounts&tab=review' ) ); ?>" class="button button-primary button-small">
							<?php _e( 'بررسی و اصلاح / تایید استثناها', 'woo-snappshop-connector' ); ?>
						</a>
					</div>
				<?php endif; ?>
			</div>
			
			<div class="card" style="max-width: 800px;">
				<h3 class="title"><?php _e( 'وضعیت صف (Queue)', 'woo-snappshop-connector' ); ?></h3>
				<p><?php _e( 'در اینجا می‌توانید با رفتن به بخش Action Scheduler در ووکامرس وضعیت صف پردازش‌ها را بررسی کنید.', 'woo-snappshop-connector' ); ?></p>
				<a href="<?php echo admin_url('admin.php?page=wc-status&tab=action-scheduler'); ?>" class="button"><?php _e( 'مشاهده صف پردازش', 'woo-snappshop-connector' ); ?></a>
			</div>
		</div>
		<?php
	}

	/**
	 * رندر صفحه تنظیمات – با بررسی دسترسی
	 */
	public function render_settings_page() {
		// 🔒 بررسی دسترسی (دفاع در عمق)
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( __( 'شما دسترسی کافی برای تغییر تنظیمات ندارید.', 'woo-snappshop-connector' ) );
		}
		?>
		<div class="wrap">
			<h1><?php _e( 'تنظیمات اتصال به اسنپ شاپ', 'woo-snappshop-connector' ); ?></h1>
			<form method="post" action="options.php">
				<?php
				settings_fields( 'wsc_settings_group' );
				do_settings_sections( 'wsc-settings-page' );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}
}