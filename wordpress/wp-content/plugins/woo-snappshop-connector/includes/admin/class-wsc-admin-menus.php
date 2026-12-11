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
            $v_repo       = class_exists( 'WSC_Vendor_Repository' ) ? new WSC_Vendor_Repository() : null;
            $vendors      = $v_repo ? $v_repo->get_all( false ) : array();
            $req_vid      = isset( $_GET['vendor_id'] ) ? (int) $_GET['vendor_id'] : ( $v_repo ? $v_repo->get_default_vendor_id() : 1 );
            wp_localize_script( 'wsc-discounts', 'wsc_discounts_vars', array(
                'ajax_url'          => admin_url( 'admin-ajax.php' ),
                'nonce'             => wp_create_nonce( 'wsc_sync_nonce' ),
                'today'             => current_time( 'Y-m-d' ),
                'default_days'      => 7,
                'initial_tab'       => $initial_tab,
                'initial_vendor_id' => $req_vid,
                'vendors'           => $vendors,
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

        if ( strpos( $hook, 'wsc-order-operations' ) !== false ) {
            wp_enqueue_script( 'wsc-order-operations', WSC_PLUGIN_URL . 'assets/js/wsc-order-operations.js', array( 'jquery' ), WSC_VERSION, true );
            wp_localize_script( 'wsc-order-operations', 'wsc_order_op_ajax', array(
                'ajax_url' => admin_url( 'admin-ajax.php' ),
                'nonce'    => wp_create_nonce( 'wsc_sync_nonce' ),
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

        // ۸.۵. عملیات ارسال سفارش‌ها (اکسپرس، FBM، Normal، Ship by Seller)
        add_submenu_page( 'wsc-main-page', 'عملیات ارسال سفارش‌ها', 'عملیات ارسال سفارش‌ها', 'manage_woocommerce', 'wsc-order-operations', function() {
			require_once WSC_PLUGIN_DIR . 'includes/admin/class-wsc-order-operations-page.php';
			$page = new WSC_Order_Operations_Page();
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
				$req_vid = isset( $_POST['vendor_id'] ) ? (int) $_POST['vendor_id'] : 0;
				$queue = new WSC_Queue_Manager();
				$queue->schedule_id_fetch_job( 1, $req_vid > 0 ? $req_vid : null );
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
		$dash_v_repo        = class_exists( 'WSC_Vendor_Repository' ) ? new WSC_Vendor_Repository() : null;
		$dash_vendors       = $dash_v_repo ? $dash_v_repo->get_all( false ) : array();
		global $wpdb;
		$map_tbl_dash       = $wpdb->prefix . WSC_MAPPING_TABLE;
		$vendor_map_counts  = array();
		$cnt_rows = $wpdb->get_results( "SELECT IFNULL(vendor_account_id, 1) AS vid, COUNT(*) AS cnt FROM {$map_tbl_dash} WHERE snapp_shop_id != '' GROUP BY vid" );
		if ( is_array( $cnt_rows ) ) {
			foreach ( $cnt_rows as $cr ) {
				$vendor_map_counts[ (int) $cr->vid ] = (int) $cr->cnt;
			}
		}
		?>
		<div class="wrap">
			<h1><?php _e( 'داشبورد اتصال به اسنپ شاپ', 'woo-snappshop-connector' ); ?></h1>
			<p><?php _e( 'به افزونه اتصال ووکامرس به اسنپ شاپ خوش آمدید.', 'woo-snappshop-connector' ); ?></p>

			<?php if ( ! empty( $dash_vendors ) ) : ?>
			<h2><?php _e( 'وضعیت پنل‌های متصل اسنپ‌شاپ', 'woo-snappshop-connector' ); ?></h2>
			<div class="card" style="max-width: 960px; padding: 12px 16px;">
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th><?php _e( 'پنل فروش', 'woo-snappshop-connector' ); ?></th>
							<th>Vendor ID</th>
							<th><?php _e( 'کالاهای مپ‌شده', 'woo-snappshop-connector' ); ?></th>
							<th><?php _e( 'درصد افزایش / کف سود', 'woo-snappshop-connector' ); ?></th>
							<th><?php _e( 'رپرایس خودکار', 'woo-snappshop-connector' ); ?></th>
							<th><?php _e( 'عملیات سریع', 'woo-snappshop-connector' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $dash_vendors as $dv ) :
							$dvid = (int) $dv['id'];
							$dcnt = isset( $vendor_map_counts[ $dvid ] ) ? $vendor_map_counts[ $dvid ] : 0;
						?>
						<tr>
							<td>
								<strong><?php echo esc_html( $dv['label'] ); ?></strong>
								<?php echo ! empty( $dv['is_active'] ) ? '<span style="color:#059669; font-size:11px;">● فعال</span>' : '<span style="color:#dc2626; font-size:11px;">○ غیرفعال</span>'; ?>
							</td>
							<td><code><?php echo esc_html( $dv['vendor_code'] ); ?></code></td>
							<td><strong><?php echo number_format_i18n( $dcnt ); ?></strong></td>
							<td><?php printf( '%s٪ / %s٪', esc_html( $dv['default_price_percent'] ), esc_html( $dv['min_net_profit_percent'] ) ); ?></td>
							<td>
								<?php if ( ! empty( $dv['enable_auto_reprice'] ) ) : ?>
									<?php echo $dv['auto_reprice_mode'] === 'live' ? '<span style="color:#059669; font-weight:bold;">🟢 زنده</span>' : '<span style="color:#d97706;">🟡 شبیه‌سازی</span>'; ?>
								<?php else : ?>
									<span style="color:#64748b;">🔴 غیرفعال</span>
								<?php endif; ?>
							</td>
							<td>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=wsc-discounts&tab=buybox&vendor_id=' . $dvid ) ); ?>" class="button button-small"><?php _e( 'بای باکس', 'woo-snappshop-connector' ); ?></a>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=wsc-manual-sync&vendor_id=' . $dvid ) ); ?>" class="button button-small"><?php _e( 'محصولات', 'woo-snappshop-connector' ); ?></a>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=wsc-order-list&vendor_id=' . $dvid ) ); ?>" class="button button-small"><?php _e( 'سفارش‌ها', 'woo-snappshop-connector' ); ?></a>
							</td>
						</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php endif; ?>
			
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
					<?php if ( ! empty( $dash_vendors ) ) : ?>
						<select name="vendor_id" style="vertical-align:middle; margin-left:6px;">
							<option value="0"><?php _e( 'همه پنل‌های فعال', 'woo-snappshop-connector' ); ?></option>
							<?php foreach ( $dash_vendors as $dv ) : ?>
								<option value="<?php echo (int) $dv['id']; ?>"><?php echo esc_html( $dv['label'] . ' (' . $dv['vendor_code'] . ')' ); ?></option>
							<?php endforeach; ?>
						</select>
					<?php endif; ?>
					<button type="submit" name="wsc_action" value="fetch_ids" class="button button-secondary"><?php _e( 'شروع دریافت و ساخت نگاشت محصولات', 'woo-snappshop-connector' ); ?></button>
					<p class="description"><?php _e( 'این عملیات ممکن است بسته به تعداد محصولات شما طول بکشد و در پس‌زمینه اجرا می‌شود. پس از هر تغییر دستی در پنل اسنپ شاپ، این دکمه را بزنید تا قیمت‌های جدید خوانده و بررسی شوند.', 'woo-snappshop-connector' ); ?></p>
				</form>
				<?php $this->render_fetch_progress_widget( $dash_vendors, wp_create_nonce( 'wsc_sync_nonce' ) ); ?>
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
		$v_repo          = new WSC_Vendor_Repository();
		$vendors         = $v_repo->get_all( false );
		$mv_unlocked     = WSC_License_Manager::is_feature_enabled( 'multi_vendor' );
		$fallback_days   = max( 1, (int) WSC_Settings::get( 'order_list_fallback_days', 3 ) );
		$settings_nonce  = wp_create_nonce( 'wsc_sync_nonce' );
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

			<hr style="margin:24px 0;">

			<div class="card" style="max-width:960px; padding:16px 20px;">
				<h2 style="margin-top:0;"><?php _e( '🔄 دریافت دستی لیست کامل سفارش‌ها (یک‌باره)', 'woo-snappshop-connector' ); ?></h2>
				<p class="description">
					<?php _e( 'اگر در روزهای خلوت بررسی دوره‌ای لیست سفارش‌ها را خاموش کرده‌اید یا می‌خواهید هم‌اکنون لیست کامل چند روز اخیر برای تمام پنل‌های فعال چک شود، از این دکمه استفاده کنید.', 'woo-snappshop-connector' ); ?>
				</p>
				<div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-top:10px;">
					<label><?php _e( 'تعداد روز اخیر:', 'woo-snappshop-connector' ); ?>
						<input type="number" id="wsc-manual-fallback-days" value="<?php echo esc_attr( $fallback_days ); ?>" min="1" max="30" style="width:70px;" />
					</label>
					<button type="button" id="wsc-run-fallback-now-btn" class="button button-secondary">
						<?php _e( '🔄 یکبار اجرای دریافت لیست کامل سفارش‌ها اکنون', 'woo-snappshop-connector' ); ?>
					</button>
					<span id="wsc-fallback-now-result" style="font-weight:600;"></span>
				</div>
			</div>

			<div class="card" style="max-width:1100px; padding:16px 20px; margin-top:20px;">
				<h2 style="margin-top:0;"><?php _e( '🏪 مدیریت پنل‌های اسنپ‌شاپ (Multi-Vendor)', 'woo-snappshop-connector' ); ?></h2>
				<?php if ( ! $mv_unlocked ) : ?>
					<?php echo WSC_License_Manager::get_locked_notice_html( 'multi_vendor' ); ?>
				<?php endif; ?>
				<p class="description">
					<?php _e( 'با یک کلیک می‌توانید پنل جدید (فروشگاه دوم، سوم و ...) اضافه کنید. موجودی انبار بین همه پنل‌ها مشترک است، اما درصد قیمت، کف سود و رپرایس خودکار هر پنل کاملاً مجزا محاسبه می‌شود.', 'woo-snappshop-connector' ); ?>
				</p>

				<table class="wp-list-table widefat fixed striped" style="margin-top:12px;">
					<thead>
						<tr>
							<th style="width:55px;">ID</th>
							<th><?php _e( 'نام پنل', 'woo-snappshop-connector' ); ?></th>
							<th>Vendor ID</th>
							<th><?php _e( 'افزایش قیمت (٪)', 'woo-snappshop-connector' ); ?></th>
							<th><?php _e( 'حداقل سود (٪)', 'woo-snappshop-connector' ); ?></th>
							<th><?php _e( 'ضد خودرقابتی', 'woo-snappshop-connector' ); ?></th>
							<th><?php _e( 'وضعیت', 'woo-snappshop-connector' ); ?></th>
							<th style="width:300px;"><?php _e( 'عملیات', 'woo-snappshop-connector' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $vendors as $v ) : ?>
							<tr>
								<td><strong>#<?php echo (int) $v['id']; ?></strong></td>
								<td>
									<strong><?php echo esc_html( $v['label'] ); ?></strong>
									<?php if ( ! empty( $v['is_primary'] ) ) : ?>
										<span style="background:#dcfce7;color:#166534;padding:1px 6px;border-radius:4px;font-size:11px;margin-right:4px;"><?php _e( 'اصلی', 'woo-snappshop-connector' ); ?></span>
									<?php endif; ?>
								</td>
								<td class="ltr"><code><?php echo esc_html( $v['vendor_code'] ); ?></code></td>
								<td><?php echo esc_html( $v['default_price_percent'] ); ?>٪</td>
								<td><?php echo esc_html( $v['min_net_profit_percent'] ); ?>٪</td>
								<td><?php echo ! empty( $v['anti_self_compete'] ) ? '✅ فعال' : '❌ خاموش'; ?></td>
								<td><?php echo ! empty( $v['is_active'] ) ? '<span style="color:#15803d;font-weight:600;">فعال</span>' : '<span style="color:#b91c1c;">غیرفعال</span>'; ?></td>
								<td>
									<button type="button" class="button button-small wsc-v-test-btn" data-id="<?php echo (int) $v['id']; ?>"><?php _e( '🧪 تست', 'woo-snappshop-connector' ); ?></button>
									<button type="button" class="button button-small wsc-v-fetch-btn" data-id="<?php echo (int) $v['id']; ?>"><?php _e( '🔄 دریافت محصولات', 'woo-snappshop-connector' ); ?></button>
									<button type="button" class="button button-small wsc-v-edit-btn"
										data-vendor="<?php echo esc_attr( wp_json_encode( array(
											'id'                       => $v['id'],
											'label'                    => $v['label'],
											'vendor_code'              => $v['vendor_code'],
											'api_user_agent'           => $v['api_user_agent'],
											'is_active'                => $v['is_active'] ? 1 : 0,
											'default_price_percent'    => $v['default_price_percent'],
											'min_net_profit_percent'   => $v['min_net_profit_percent'],
											'store_commission_percent' => $v['store_commission_percent'],
											'buybox_undercut_step'     => $v['buybox_undercut_step'],
											'anti_self_compete'        => $v['anti_self_compete'] ? 1 : 0,
											'prefer_fbs_drain'         => ! empty( $v['prefer_fbs_drain'] ) ? 1 : 0,
											'last_unit_guard_enabled'  => ! isset( $v['last_unit_guard_enabled'] ) || ! empty( $v['last_unit_guard_enabled'] ) ? 1 : 0,
											'last_unit_threshold'      => isset( $v['last_unit_threshold'] ) ? (int) $v['last_unit_threshold'] : 1,
										) ) ); ?>"><?php _e( '✏️ ویرایش', 'woo-snappshop-connector' ); ?></button>
									<?php if ( empty( $v['is_primary'] ) ) : ?>
										<button type="button" class="button button-small wsc-v-primary-btn" data-id="<?php echo (int) $v['id']; ?>" style="color:#0369a1;border-color:#7dd3fc;"><?php _e( '⭐ انتخاب به‌عنوان اصلی', 'woo-snappshop-connector' ); ?></button>
										<button type="button" class="button button-small wsc-v-delete-btn" data-id="<?php echo (int) $v['id']; ?>" style="color:#b91c1c;border-color:#fca5a5;"><?php _e( '🗑️ حذف', 'woo-snappshop-connector' ); ?></button>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<div id="wsc-vendor-msg" style="margin-top:10px;font-weight:600;"></div>
				<?php $this->render_fetch_progress_widget( $vendors, $settings_nonce ); ?>

				<h3 id="wsc-vendor-form-title" style="margin-top:18px;"><?php _e( '➕ افزودن پنل اسنپ‌شاپ جدید', 'woo-snappshop-connector' ); ?></h3>
				<form id="wsc-vendor-form" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(220px, 1fr)); gap:12px; background:#f8fafc; padding:14px; border:1px solid #e2e8f0; border-radius:6px;">
					<input type="hidden" id="wsc-v-id" value="0" />
					<div>
						<label style="display:block;font-weight:600;margin-bottom:4px;"><?php _e( 'نام نمایشی پنل:', 'woo-snappshop-connector' ); ?></label>
						<input type="text" id="wsc-v-label" class="regular-text" style="width:100%;" placeholder="مثلاً پنل دوم (لنگر)" />
					</div>
					<div>
						<label style="display:block;font-weight:600;margin-bottom:4px;"><?php _e( 'شناسه فروشگاه (Vendor ID):', 'woo-snappshop-connector' ); ?></label>
						<input type="text" id="wsc-v-code" class="regular-text ltr" style="width:100%;" placeholder="مثلاً xYz123" />
					</div>
					<div>
						<label style="display:block;font-weight:600;margin-bottom:4px;"><?php _e( 'User-Agent:', 'woo-snappshop-connector' ); ?></label>
						<input type="text" id="wsc-v-ua" class="regular-text ltr" style="width:100%;" placeholder="SNV_..." />
					</div>
					<div>
						<label style="display:block;font-weight:600;margin-bottom:4px;"><?php _e( 'توکن دسترسی (Bearer Token):', 'woo-snappshop-connector' ); ?></label>
						<input type="password" id="wsc-v-token" class="regular-text ltr" style="width:100%;" placeholder="<?php esc_attr_e( 'در حالت ویرایش اگر تغییر نمی‌کند خالی بگذارید', 'woo-snappshop-connector' ); ?>" />
					</div>
					<div style="grid-column:1 / -1; display:flex; align-items:center; gap:10px; flex-wrap:wrap; background:#eff6ff; border:1px solid #bfdbfe; padding:10px 12px; border-radius:6px;">
						<button type="button" id="wsc-v-discover-btn" class="button button-secondary">
							<?php _e( '🔍 دریافت خودکار فروشگاه‌ها از توکن (GET /vendors)', 'woo-snappshop-connector' ); ?>
						</button>
						<select id="wsc-v-discover-select" style="display:none; min-width:260px;"></select>
						<span id="wsc-v-discover-status" style="font-size:12px; color:#1e3a8a;">
							<?php _e( 'ابتدا User-Agent و توکن را وارد کنید؛ سپس با یک کلیک شناسه و نام فروشگاه‌ها خودکار پر می‌شوند.', 'woo-snappshop-connector' ); ?>
						</span>
					</div>
					<div>
						<label style="display:block;font-weight:600;margin-bottom:4px;"><?php _e( 'درصد افزایش قیمت (٪):', 'woo-snappshop-connector' ); ?></label>
						<input type="number" id="wsc-v-price-pct" class="ltr" step="0.5" value="45" style="width:100%;" />
					</div>
					<div>
						<label style="display:block;font-weight:600;margin-bottom:4px;"><?php _e( 'حداقل سود خالص مجاز (٪):', 'woo-snappshop-connector' ); ?></label>
						<input type="number" id="wsc-v-min-profit" class="ltr" step="0.5" min="0" max="200" value="50" style="width:100%;" />
					</div>
					<div>
						<label style="display:block;font-weight:600;margin-bottom:4px;"><?php _e( 'کارمزد فروشگاه/پژواک (٪):', 'woo-snappshop-connector' ); ?></label>
						<input type="number" id="wsc-v-store-comm" class="ltr" step="0.5" min="0" value="14" style="width:100%;" />
					</div>
					<div>
						<label style="display:block;font-weight:600;margin-bottom:4px;"><?php _e( 'پله کاهش بای باکس (تومان):', 'woo-snappshop-connector' ); ?></label>
						<input type="number" id="wsc-v-step" class="ltr" step="100" min="100" value="1000" style="width:100%;" />
					</div>
					<div>
						<label style="display:block;font-weight:600;margin-bottom:4px;"><?php _e( 'حداقل موجودی نگه‌دارنده پنل فرعی (آستانه تک‌عددی):', 'woo-snappshop-connector' ); ?></label>
						<input type="number" id="wsc-v-last-unit-thresh" class="ltr" step="1" min="0" max="50" value="1" style="width:100%;" />
					</div>
					<div style="display:flex; align-items:center; gap:14px; grid-column:1 / -1; flex-wrap:wrap;">
						<label><input type="checkbox" id="wsc-v-anti-self" value="1" checked /> <?php _e( 'ضد خودرقابتی (اگر پنل دیگر ما برنده است رقابت نکن)', 'woo-snappshop-connector' ); ?></label>
						<label><input type="checkbox" id="wsc-v-prefer-fbs-drain" value="1" /> <?php _e( 'اولویت تخلیه انبار امانی اسنپ (اگر warehouse_stock > 0 بود، موجودی آنلاین ۰ ارسال شود)', 'woo-snappshop-connector' ); ?></label>
						<label><input type="checkbox" id="wsc-v-last-unit-guard" value="1" checked /> <?php _e( 'محافظت تک‌عددی در پنل فرعی (اگر موجودی ≤ آستانه بود فقط در پنل اصلی نمایش داده شود)', 'woo-snappshop-connector' ); ?></label>
						<label><input type="checkbox" id="wsc-v-active" value="1" checked /> <?php _e( 'پنل فعال باشد', 'woo-snappshop-connector' ); ?></label>
						<button type="submit" id="wsc-v-save-btn" class="button button-primary"><?php _e( '➕ افزودن / ذخیره پنل', 'woo-snappshop-connector' ); ?></button>
						<button type="button" id="wsc-v-reset-btn" class="button" style="display:none;"><?php _e( 'انصراف از ویرایش', 'woo-snappshop-connector' ); ?></button>
					</div>
				</form>
			</div>
		</div>
		<script>
		jQuery(function($){
			var ajaxUrl = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
			var nonce = <?php echo wp_json_encode( $settings_nonce ); ?>;

			$('#wsc-run-fallback-now-btn').on('click', function(){
				var $btn = $(this), $res = $('#wsc-fallback-now-result');
				$btn.prop('disabled', true);
				$res.css('color', '#334155').text('در حال بررسی...');
				$.post(ajaxUrl, {
					action: 'wsc_run_order_list_fallback_now',
					nonce: nonce,
					days: $('#wsc-manual-fallback-days').val() || 3
				}, function(r){
					$res.css('color', r && r.success ? '#15803d' : '#b91c1c').text(r && r.data ? r.data.message : 'خطا');
				}).always(function(){ $btn.prop('disabled', false); });
			});

			$('.wsc-v-edit-btn').on('click', function(){
				var v = JSON.parse($(this).attr('data-vendor'));
				$('#wsc-v-id').val(v.id);
				$('#wsc-v-label').val(v.label);
				$('#wsc-v-code').val(v.vendor_code);
				$('#wsc-v-ua').val(v.api_user_agent);
				$('#wsc-v-token').val('');
				$('#wsc-v-price-pct').val(v.default_price_percent);
				$('#wsc-v-min-profit').val(v.min_net_profit_percent);
				$('#wsc-v-store-comm').val(v.store_commission_percent);
				$('#wsc-v-step').val(v.buybox_undercut_step);
				$('#wsc-v-last-unit-thresh').val(typeof v.last_unit_threshold !== 'undefined' ? v.last_unit_threshold : 1);
				$('#wsc-v-anti-self').prop('checked', !!v.anti_self_compete);
				$('#wsc-v-prefer-fbs-drain').prop('checked', !!v.prefer_fbs_drain);
				$('#wsc-v-last-unit-guard').prop('checked', typeof v.last_unit_guard_enabled === 'undefined' ? true : !!v.last_unit_guard_enabled);
				$('#wsc-v-active').prop('checked', !!v.is_active);
				$('#wsc-vendor-form-title').text('✏️ ویرایش پنل #' + v.id + ' (' + v.vendor_code + ')');
				$('#wsc-v-save-btn').text('💾 ذخیره تغییرات پنل');
				$('#wsc-v-reset-btn').show();
			});

			$('#wsc-v-reset-btn').on('click', function(){
				$('#wsc-v-id').val(0);
				$('#wsc-vendor-form')[0].reset();
				$('#wsc-v-discover-select').hide().empty();
				$('#wsc-v-discover-status').css('color', '#1e3a8a').text('ابتدا User-Agent و توکن را وارد کنید؛ سپس با یک کلیک شناسه و نام فروشگاه‌ها خودکار پر می‌شوند.');
				$('#wsc-vendor-form-title').text('➕ افزودن پنل اسنپ‌شاپ جدید');
				$('#wsc-v-save-btn').text('➕ افزودن / ذخیره پنل');
				$(this).hide();
			});

			function applyDiscoveredStore(store) {
				if (!store) return;
				$('#wsc-v-code').val(store.id || '');
				if (!$('#wsc-v-label').val().trim() || $('#wsc-v-id').val() === '0') {
					$('#wsc-v-label').val(store.title || store.title_en || store.id || '');
				}
			}

			function discoverVendors(onSingleAutoDone) {
				var $btn = $('#wsc-v-discover-btn'),
					$sel = $('#wsc-v-discover-select'),
					$st  = $('#wsc-v-discover-status');
				$btn.prop('disabled', true);
				$st.css('color', '#334155').text('در حال واکشی فروشگاه‌ها از اسنپ‌شاپ...');
				$.post(ajaxUrl, {
					action: 'wsc_vendor_discover',
					nonce: nonce,
					vendor_account_id: $('#wsc-v-id').val(),
					api_user_agent: $('#wsc-v-ua').val(),
					api_token: $('#wsc-v-token').val()
				}, function(r) {
					if (!r || !r.success || !r.data || !r.data.stores || !r.data.stores.length) {
						$sel.hide().empty();
						$st.css('color', '#b91c1c').text(r && r.data && r.data.message ? r.data.message : 'خطا در دریافت لیست فروشگاه‌ها');
						if (typeof onSingleAutoDone === 'function') onSingleAutoDone(false);
						return;
					}
					var stores = r.data.stores;
					$sel.empty();
					var firstAvailable = null;
					$.each(stores, function(_, s) {
						var labelTxt = (s.title || s.title_en || s.id) + ' (' + s.id + ')' + (s.status ? ' — ' + s.status : '') + (s.already_added ? ' [ثبت‌شده]' : '');
						var $opt = $('<option></option>').val(s.id).text(labelTxt).data('store', s);
						$sel.append($opt);
						if (!firstAvailable && !s.already_added) {
							firstAvailable = s;
						}
					});
					var chosen = firstAvailable || stores[0];
					$sel.val(chosen.id);
					if (stores.length > 1) {
						$sel.show();
						$st.css('color', '#15803d').text('✅ ' + stores.length + ' فروشگاه یافت شد. فروشگاه موردنظر را از لیست انتخاب کنید.');
						applyDiscoveredStore(chosen);
						if (typeof onSingleAutoDone === 'function') onSingleAutoDone(false);
					} else {
						$sel.hide();
						applyDiscoveredStore(chosen);
						$st.css('color', '#15803d').text('✅ فروشگاه «' + (chosen.title || chosen.id) + '» شناسایی و اطلاعات آن خودکار پر شد.');
						if (typeof onSingleAutoDone === 'function') onSingleAutoDone(true);
					}
				}).fail(function() {
					$st.css('color', '#b91c1c').text('خطا در ارتباط با سرور');
					if (typeof onSingleAutoDone === 'function') onSingleAutoDone(false);
				}).always(function() {
					$btn.prop('disabled', false);
				});
			}

			$('#wsc-v-discover-btn').on('click', function(){
				discoverVendors(null);
			});

			$('#wsc-v-discover-select').on('change', function(){
				var store = $(this).find('option:selected').data('store');
				applyDiscoveredStore(store);
			});

			function submitVendorForm() {
				var $btn = $('#wsc-v-save-btn'), $msg = $('#wsc-vendor-msg');
				$btn.prop('disabled', true);
				$msg.css('color', '#334155').text('در حال ذخیره...');
				$.post(ajaxUrl, {
					action: 'wsc_vendor_save',
					nonce: nonce,
					vendor_account_id: $('#wsc-v-id').val(),
					label: $('#wsc-v-label').val(),
					vendor_code: $('#wsc-v-code').val(),
					api_user_agent: $('#wsc-v-ua').val(),
					api_token: $('#wsc-v-token').val(),
					default_price_percent: $('#wsc-v-price-pct').val(),
					min_net_profit_percent: $('#wsc-v-min-profit').val(),
					store_commission_percent: $('#wsc-v-store-comm').val(),
					buybox_undercut_step: $('#wsc-v-step').val(),
					anti_self_compete: $('#wsc-v-anti-self').is(':checked') ? 1 : 0,
					prefer_fbs_drain: $('#wsc-v-prefer-fbs-drain').is(':checked') ? 1 : 0,
					last_unit_guard_enabled: $('#wsc-v-last-unit-guard').is(':checked') ? 1 : 0,
					last_unit_threshold: $('#wsc-v-last-unit-thresh').val(),
					is_active: $('#wsc-v-active').is(':checked') ? 1 : 0
				}, function(r){
					$msg.css('color', r && r.success ? '#15803d' : '#b91c1c').text(r && r.data ? r.data.message : 'خطا');
					if (r && r.success) { setTimeout(function(){ location.reload(); }, 900); }
				}).always(function(){ $btn.prop('disabled', false); });
			}

			$('#wsc-vendor-form').on('submit', function(e){
				e.preventDefault();
				// اگر در حالت افزودن پنل، Vendor ID خالی باشد اما توکن وارد شده باشد، ابتدا با GET /vendors خودکار واکشی کن
				if ($('#wsc-v-id').val() === '0' && !$('#wsc-v-code').val().trim() && $('#wsc-v-ua').val().trim() && $('#wsc-v-token').val().trim()) {
					discoverVendors(function(autoFilledSingle){
						if (autoFilledSingle && $('#wsc-v-code').val().trim()) {
							submitVendorForm();
						}
					});
					return;
				}
				submitVendorForm();
			});

			$('.wsc-v-test-btn').on('click', function(){
				var id = $(this).data('id'), $msg = $('#wsc-vendor-msg');
				$msg.css('color', '#334155').text('در حال تست اتصال پنل #' + id + '...');
				$.post(ajaxUrl, { action: 'wsc_vendor_test', nonce: nonce, vendor_account_id: id }, function(r){
					$msg.css('color', r && r.success ? '#15803d' : '#b91c1c').text(r && r.data ? r.data.message : 'خطا');
				});
			});

			$('.wsc-v-fetch-btn').on('click', function(){
				var id = $(this).data('id'), $msg = $('#wsc-vendor-msg');
				$msg.css('color', '#334155').text('در حال ثبت صف دریافت محصولات پنل #' + id + '...');
				$.post(ajaxUrl, { action: 'wsc_vendor_fetch_ids', nonce: nonce, vendor_account_id: id }, function(r){
					$msg.css('color', r && r.success ? '#15803d' : '#b91c1c').text(r && r.data ? r.data.message : 'خطا');
					if (r && r.success && typeof window.wscStartFetchProgressPoll === 'function') {
						window.wscStartFetchProgressPoll();
					}
				});
			});

			$('.wsc-v-primary-btn').on('click', function(){
				var id = $(this).data('id');
				if (!confirm('این پنل به عنوان پنل اصلی انتخاب شود و پنل قبلی به فرعی تبدیل گردد؟ (سفارش‌ها و نگاشت‌های قبلی حفظ می‌شوند)')) return;
				$.post(ajaxUrl, { action: 'wsc_vendor_set_primary', nonce: nonce, vendor_account_id: id }, function(r){
					$('#wsc-vendor-msg').css('color', r && r.success ? '#15803d' : '#b91c1c').text(r && r.data ? r.data.message : 'خطا');
					if (r && r.success) { setTimeout(function(){ location.reload(); }, 800); }
				});
			});

			$('.wsc-v-delete-btn').on('click', function(){
				var id = $(this).data('id');
				if (!confirm('این پنل و نگاشت‌های آن حذف شود؟')) return;
				$.post(ajaxUrl, { action: 'wsc_vendor_delete', nonce: nonce, vendor_account_id: id }, function(r){
					$('#wsc-vendor-msg').css('color', r && r.success ? '#15803d' : '#b91c1c').text(r && r.data ? r.data.message : 'خطا');
					if (r && r.success) { setTimeout(function(){ location.reload(); }, 800); }
				});
			});
		});
		</script>
		<?php
	}

	/**
	 * ویجت مشترک نوار پیشرفت زنده برای جاب دریافت محصولات (در داشبورد و صفحه تنظیمات)
	 */
	private function render_fetch_progress_widget( $vendors, $nonce ) {
		if ( ! class_exists( 'WSC_Queue_Manager' ) || empty( $vendors ) ) {
			return;
		}
		$initial_items = array();
		$has_active    = false;
		foreach ( $vendors as $v ) {
			$vid                = (int) $v['id'];
			$prog               = WSC_Queue_Manager::get_fetch_progress( $vid );
			$prog['label']      = (string) ( $v['label'] ?? ( '#' . $vid ) );
			$prog['vendor_code'] = (string) ( $v['vendor_code'] ?? '' );
			if ( $prog['status'] !== 'idle' ) {
				$initial_items[ $vid ] = $prog;
			}
			if ( in_array( $prog['status'], array( 'queued', 'running' ), true ) ) {
				$has_active = true;
			}
		}
		?>
		<div id="wsc-fetch-progress-box" style="margin-top:14px;<?php echo empty( $initial_items ) ? 'display:none;' : ''; ?>">
			<div style="font-size:12px; font-weight:700; color:#1e293b; margin-bottom:6px; display:flex; justify-content:space-between; align-items:center;">
				<span><?php _e( '📊 وضعیت و پیشرفت دریافت لیست محصولات از اسنپ‌شاپ:', 'woo-snappshop-connector' ); ?></span>
				<button type="button" id="wsc-refresh-fetch-progress-btn" class="button button-small"><?php _e( 'بروزرسانی لحظه‌ای', 'woo-snappshop-connector' ); ?></button>
			</div>
			<div id="wsc-fetch-progress-list" style="display:flex; flex-direction:column; gap:8px;"></div>
		</div>
		<script>
		jQuery(function($){
			var fpAjaxUrl = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
			var fpNonce   = <?php echo wp_json_encode( $nonce ); ?>;
			var fpTimer   = null;

			function fpEsc(s) {
				return String(s || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
			}

			function renderFetchBars(items) {
				var $box = $('#wsc-fetch-progress-box');
				var $list = $('#wsc-fetch-progress-list');
				var html = '';
				var active = false;

				$.each(items || {}, function(_, p) {
					if (!p || p.status === 'idle') return;
					if (p.status === 'queued' || p.status === 'running') active = true;

					var pct = Math.max(0, Math.min(100, parseInt(p.percent || 0, 10)));
					var barColor = '#2563eb';
					var statusTxt = '⏳ در صف شروع...';
					if (p.status === 'running') {
						barColor = '#2563eb';
						statusTxt = '🔄 در حال دریافت... (' + pct + '٪)';
					} else if (p.status === 'completed') {
						barColor = '#16a34a';
						pct = 100;
						statusTxt = '✅ تکمیل شد (100٪)';
					} else if (p.status === 'error') {
						barColor = '#dc2626';
						statusTxt = '❌ خطا: ' + fpEsc(p.error_message || 'نامشخص');
					}

					var pageInfo = (p.total_pages > 0)
						? ('صفحه ' + p.current_page + ' از ' + p.total_pages)
						: 'منتظر دریافت صفحه ۱...';
					var countInfo = (p.total_products > 0)
						? (p.processed_items + ' از ' + p.total_products + ' کالا (متصل به ووکامرس: ' + p.mapped_items + ' | ناموجود: ' + p.orphaned_items + ')')
						: '';
					var timeInfo = p.finished_at
						? ('پایان: ' + fpEsc(p.finished_at))
						: (p.started_at ? ('شروع: ' + fpEsc(p.started_at)) : '');

					html += '<div style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:6px;padding:8px 12px;">' +
						'<div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:6px;font-size:12px;margin-bottom:5px;">' +
							'<strong>' + fpEsc(p.label) + ' <code>' + fpEsc(p.vendor_code) + '</code></strong>' +
							'<span style="font-weight:600;color:' + barColor + ';">' + statusTxt + '</span>' +
						'</div>' +
						'<div style="height:10px;background:#e2e8f0;border-radius:999px;overflow:hidden;">' +
							'<div style="height:100%;width:' + pct + '%;background:' + barColor + ';transition:width 0.3s;"></div>' +
						'</div>' +
						'<div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:6px;font-size:11px;color:#475569;margin-top:5px;">' +
							'<span>' + pageInfo + (countInfo ? ' — ' + countInfo : '') + '</span>' +
							'<span>' + timeInfo + '</span>' +
						'</div>' +
					'</div>';
				});

				if (html) {
					$list.html(html);
					$box.show();
				}
				return active;
			}

			function pollFetchProgress() {
				clearTimeout(fpTimer);
				$.post(fpAjaxUrl, { action: 'wsc_vendor_fetch_progress', nonce: fpNonce }, function(r) {
					if (r && r.success && r.data) {
						var stillActive = renderFetchBars(r.data.items);
						if (stillActive || r.data.has_active) {
							fpTimer = setTimeout(pollFetchProgress, 3000);
						}
					}
				});
			}

			window.wscStartFetchProgressPoll = pollFetchProgress;
			$('#wsc-refresh-fetch-progress-btn').on('click', pollFetchProgress);

			var initialActive = renderFetchBars(<?php echo wp_json_encode( $initial_items ); ?>);
			if (initialActive || <?php echo $has_active ? 'true' : 'false'; ?>) {
				fpTimer = setTimeout(pollFetchProgress, 3000);
			}
		});
		</script>
		<?php
	}
}