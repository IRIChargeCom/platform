<?php
/**
 * Admin Settings Page & Settings API for Vianza Smart Salesperson.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Vianza_Settings {

	const OPTION_KEY = 'vianza_studio_settings';
	const MENU_SLUG  = 'vianza-smart-salesperson';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'admin_bar_menu', array( $this, 'add_admin_bar_shortcut' ), 100 );
		add_action( 'admin_post_vianza_flush_cache', array( $this, 'handle_manual_cache_flush' ) );
	}

	/**
	 * Handle manual inventory cache flush from wp-admin.
	 */
	public function handle_manual_cache_flush() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'دسترسی غیرمجاز.', 'vianza-smart-salesperson' ) );
		}
		check_admin_referer( 'vianza_flush_cache_action' );
		Vianza_Catalog::flush_cache();
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'          => self::MENU_SLUG,
					'vianza_flushed'=> '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Default settings populated with real Phase 1 site slugs.
	 *
	 * @return array
	 */
	public static function get_defaults() {
		return array(
			'occasion'                => 'normal',
			'occasion_title'          => '',
			'occasion_speech'         => '',
			'bf_end_datetime'         => '',
			'color_theme'             => 'auto',
			'allow_theme_toggle'      => 1,
			'default_char'            => 'sara',
			'default_mode'            => 'online',
			'allow_mode_switch'       => 0,
			'size_attribute'          => 'pa_size',
			'cat_slippers_slug'       => 'sandal',
			'cat_shoes_slug'          => sanitize_title( 'کفش' ),
			'cat_shoes_include_boots' => 1,
			'cat_bags_slug'           => 'bag',
			'excluded_size_terms'     => array(),
			'excluded_gender_terms'   => array(),
			'hide_outofstock_sizes'   => 1,
			'char_sara_sheet'         => '',
			'char_niloofar_sheet'     => '',
			'char_arash_sheet'        => '',
			'char_sara_mode'          => 'sheet',
			'char_niloofar_mode'      => 'sheet',
			'char_arash_mode'         => 'sheet',
			'char_sara_poses'         => array( 'welcome' => '', 'curious' => '', 'excited' => '', 'happy' => '' ),
			'char_niloofar_poses'     => array( 'welcome' => '', 'curious' => '', 'excited' => '', 'happy' => '' ),
			'char_arash_poses'        => array( 'welcome' => '', 'curious' => '', 'excited' => '', 'happy' => '' ),
			'char_sara_poses_mobile'     => array( 'welcome' => '', 'curious' => '', 'excited' => '', 'happy' => '' ),
			'char_niloofar_poses_mobile' => array( 'welcome' => '', 'curious' => '', 'excited' => '', 'happy' => '' ),
			'char_arash_poses_mobile'    => array( 'welcome' => '', 'curious' => '', 'excited' => '', 'happy' => '' ),
			'remove_white_bg'         => 1,
			'remove_white_bg_separate'=> 1,
			'mobile_ledge_sync'       => 1,
			'bg_threshold'            => 235,
			'trim_pct'                => 1.5,
			'reverse_panels'          => 0,
		);
	}

	/**
	 * Retrieve merged settings.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$saved = get_option( self::OPTION_KEY, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::get_defaults() );
	}

	/**
	 * Register dedicated wp-admin menu (admin-only).
	 */
	public function register_admin_menu() {
		add_menu_page(
			'فروشنده هوشمند ویانزا',
			'فروشنده ویانزا',
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_admin_page' ),
			'dashicons-store',
			56
		);
	}

	/**
	 * Add shortcut to WordPress Admin Bar only for administrators.
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar Admin bar instance.
	 */
	public function add_admin_bar_shortcut( $wp_admin_bar ) {
		if ( ! is_admin_bar_showing() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$wp_admin_bar->add_node(
			array(
				'id'    => 'vianza-studio-settings',
				'title' => 'فروشنده ویانزا',
				'href'  => admin_url( 'admin.php?page=' . self::MENU_SLUG ),
			)
		);
	}

	/**
	 * Register Settings API group and sanitization callback.
	 */
	public function register_settings() {
		register_setting(
			'vianza_studio_group',
			self::OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => self::get_defaults(),
			)
		);
	}

	/**
	 * Sanitize all settings strictly.
	 *
	 * @param array $input Raw posted input.
	 * @return array
	 */
	public function sanitize_settings( $input ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return self::get_settings();
		}

		$input    = is_array( $input ) ? $input : array();
		$defaults = self::get_defaults();
		$out      = array();

		$allowed_occasions = array( 'normal', 'blackfriday', 'celebration', 'mourning' );
		$occasion          = isset( $input['occasion'] ) ? sanitize_key( $input['occasion'] ) : 'normal';
		$out['occasion']   = in_array( $occasion, $allowed_occasions, true ) ? $occasion : 'normal';

		$out['occasion_title']  = sanitize_text_field( $input['occasion_title'] ?? '' );
		$out['occasion_speech'] = sanitize_textarea_field( $input['occasion_speech'] ?? '' );
		$out['bf_end_datetime'] = sanitize_text_field( $input['bf_end_datetime'] ?? '' );

		$allowed_themes       = array( 'auto', 'light', 'dark' );
		$color_theme          = isset( $input['color_theme'] ) ? sanitize_key( $input['color_theme'] ) : 'auto';
		$out['color_theme']   = in_array( $color_theme, $allowed_themes, true ) ? $color_theme : 'auto';
		$out['allow_theme_toggle'] = ! empty( $input['allow_theme_toggle'] ) ? 1 : 0;

		$allowed_chars       = array( 'sara', 'niloofar', 'arash' );
		$default_char        = isset( $input['default_char'] ) ? sanitize_key( $input['default_char'] ) : 'sara';
		$out['default_char'] = in_array( $default_char, $allowed_chars, true ) ? $default_char : 'sara';

		$out['default_mode']      = ( isset( $input['default_mode'] ) && 'kiosk' === $input['default_mode'] ) ? 'kiosk' : 'online';
		$out['allow_mode_switch'] = ! empty( $input['allow_mode_switch'] ) ? 1 : 0;

		$out['size_attribute']          = sanitize_title( $input['size_attribute'] ?? $defaults['size_attribute'] );
		$out['cat_slippers_slug']       = sanitize_title( $input['cat_slippers_slug'] ?? $defaults['cat_slippers_slug'] );
		$out['cat_shoes_slug']          = sanitize_title( $input['cat_shoes_slug'] ?? $defaults['cat_shoes_slug'] );
		$out['cat_shoes_include_boots'] = ! empty( $input['cat_shoes_include_boots'] ) ? 1 : 0;
		$out['cat_bags_slug']           = sanitize_title( $input['cat_bags_slug'] ?? $defaults['cat_bags_slug'] );

		$out['excluded_size_terms']     = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $input['excluded_size_terms'] ?? array() ) ) ) ) );
		$out['excluded_gender_terms']   = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $input['excluded_gender_terms'] ?? array() ) ) ) ) );
		$out['hide_outofstock_sizes']   = ! empty( $input['hide_outofstock_sizes'] ) ? 1 : 0;

		$out['char_sara_sheet']     = esc_url_raw( $input['char_sara_sheet'] ?? '' );
		$out['char_niloofar_sheet'] = esc_url_raw( $input['char_niloofar_sheet'] ?? '' );
		$out['char_arash_sheet']    = esc_url_raw( $input['char_arash_sheet'] ?? '' );

		$pose_keys = array( 'welcome', 'curious', 'excited', 'happy' );
		foreach ( $allowed_chars as $cid ) {
			$mode_key         = 'char_' . $cid . '_mode';
			$poses_key        = 'char_' . $cid . '_poses';
			$poses_mob_key    = 'char_' . $cid . '_poses_mobile';
			$out[ $mode_key ] = ( isset( $input[ $mode_key ] ) && 'separate' === $input[ $mode_key ] ) ? 'separate' : 'sheet';

			$raw_poses   = isset( $input[ $poses_key ] ) && is_array( $input[ $poses_key ] ) ? $input[ $poses_key ] : array();
			$clean_poses = array();
			foreach ( $pose_keys as $pk ) {
				$clean_poses[ $pk ] = esc_url_raw( $raw_poses[ $pk ] ?? '' );
			}
			$out[ $poses_key ] = $clean_poses;

			$raw_mob   = isset( $input[ $poses_mob_key ] ) && is_array( $input[ $poses_mob_key ] ) ? $input[ $poses_mob_key ] : array();
			$clean_mob = array();
			foreach ( $pose_keys as $pk ) {
				$clean_mob[ $pk ] = esc_url_raw( $raw_mob[ $pk ] ?? '' );
			}
			$out[ $poses_mob_key ] = $clean_mob;
		}

		$out['remove_white_bg']          = ! empty( $input['remove_white_bg'] ) ? 1 : 0;
		$out['remove_white_bg_separate'] = ! empty( $input['remove_white_bg_separate'] ) ? 1 : 0;
		$out['mobile_ledge_sync']        = ! empty( $input['mobile_ledge_sync'] ) ? 1 : 0;
		$out['bg_threshold']             = max( 180, min( 252, absint( $input['bg_threshold'] ?? 235 ) ) );
		$out['trim_pct']        = max( 0, min( 8, round( floatval( $input['trim_pct'] ?? 1.5 ), 1 ) ) );
		$out['reverse_panels']  = ! empty( $input['reverse_panels'] ) ? 1 : 0;

		return $out;
	}

	/**
	 * Enqueue media library assets only on this plugin's admin screen.
	 *
	 * @param string $hook Current admin hook suffix.
	 */
	public function enqueue_admin_assets( $hook ) {
		if ( 'toplevel_page_' . self::MENU_SLUG !== $hook ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_script(
			'vianza-backdrop',
			VIANZA_STUDIO_URL . 'assets/js/vianza-backdrop.js',
			array(),
			VIANZA_STUDIO_VERSION,
			true
		);
	}

	/**
	 * Fetch real WooCommerce product categories for admin dropdowns.
	 *
	 * @return array
	 */
	private function get_wc_category_options() {
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);
		if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
			return array();
		}
		return $terms;
	}

	/**
	 * Fetch real WooCommerce product attribute taxonomies.
	 *
	 * @return array
	 */
	private function get_wc_attribute_options() {
		if ( ! function_exists( 'wc_get_attribute_taxonomies' ) ) {
			return array();
		}
		$taxes = wc_get_attribute_taxonomies();
		return is_array( $taxes ) ? $taxes : array();
	}

	/**
	 * Render wp-admin settings page.
	 */
	public function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'دسترسی غیرمجاز.', 'vianza-smart-salesperson' ) );
		}

		$s          = self::get_settings();
		$categories = $this->get_wc_category_options();
		$attributes = $this->get_wc_attribute_options();
		$smart_page = get_page_by_path( 'smart-shop' );
		$page_url   = $smart_page ? get_permalink( $smart_page->ID ) : home_url( '/smart-shop/' );
		$flush_url  = wp_nonce_url( admin_url( 'admin-post.php?action=vianza_flush_cache' ), 'vianza_flush_cache_action' );
		$size_tax   = $s['size_attribute'] ?: 'pa_size';
		$size_terms = get_terms( array( 'taxonomy' => $size_tax, 'hide_empty' => false, 'number' => 0 ) );
		$gen_terms  = get_terms( array( 'taxonomy' => 'pa_gender', 'hide_empty' => false, 'number' => 0 ) );
		?>
		<div class="wrap" dir="rtl">
			<h1 style="font-weight:900; margin-bottom:10px;">فروشنده هوشمند ۴ گامه ویانزا</h1>
			<?php if ( isset( $_GET['vianza_flushed'] ) && '1' === $_GET['vianza_flushed'] ) : ?>
				<div class="notice notice-success is-dismissible"><p>کش موجودی و سایزهای فروشنده هوشمند با موفقیت پاک‌سازی شد.</p></div>
			<?php endif; ?>
			<p style="font-size:13px; color:#555; margin-bottom:12px;">
				تمام تنظیمات فقط از پیشخوان مدیریت می‌شود و هیچ ابزار مدیریتی در صفحه مشتری رندر نمی‌شود تا کش سایت کاملاً امن بماند.
			</p>

			<div style="background:#0f172a; color:#f8fafc; padding:14px 18px; border-radius:12px; margin-bottom:20px; display:flex; flex-wrap:wrap; gap:16px; align-items:center; justify-content:space-between;">
				<div>
					<span style="color:#94a3b8; font-size:12px;">شورت‌کد استودیو (و ویجت المنتور «فروشنده هوشمند ویانزا»):</span>
					<code style="background:#1e293b; color:#fbbf24; padding:4px 10px; border-radius:6px; font-size:14px; direction:ltr; display:inline-block; margin-right:6px;">[vianza_studio]</code>
				</div>
				<div style="display:flex; gap:10px; flex-wrap:wrap;">
					<a href="<?php echo esc_url( $page_url ); ?>" target="_blank" class="button button-secondary">مشاهده صفحه آنلاین</a>
					<a href="<?php echo esc_url( add_query_arg( 'kiosk', '1', $page_url ) ); ?>" target="_blank" class="button button-primary">باز کردن حالت کیوسک (?kiosk=1)</a>
					<a href="<?php echo esc_url( $flush_url ); ?>" class="button button-secondary">پاکسازی دستی کش موجودی</a>
				</div>
			</div>

			<form method="post" action="options.php" style="max-width:980px;">
				<?php settings_fields( 'vianza_studio_group' ); ?>

				<!-- ۱. مناسبت و کمپین روز -->
				<div style="background:#fff; border:1px solid #dcdcde; border-radius:12px; padding:20px; margin-bottom:20px;">
					<h2 style="margin-top:0; border-bottom:1px solid #eee; padding-bottom:10px;">۱. مدیریت مناسبت و کمپین روز</h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="v_occasion">وضعیت فعلی مناسبت</label></th>
							<td>
								<select id="v_occasion" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[occasion]" style="min-width:300px;">
									<option value="normal" <?php selected( $s['occasion'], 'normal' ); ?>>عادی (مشاوره استاندارد ویانزا)</option>
									<option value="blackfriday" <?php selected( $s['occasion'], 'blackfriday' ); ?>>بلک فرایدی / حراج بزرگ (تایمر شمارش معکوس + تب شکار تخفیف‌ها)</option>
									<option value="celebration" <?php selected( $s['occasion'], 'celebration' ); ?>>مناسبت شاد / تبریک (رنگ‌بندی جشنواره‌ای + بسته‌بندی هدیه رایگان)</option>
									<option value="mourning" <?php selected( $s['occasion'], 'mourning' ); ?>>ایام سوگواری / تسلیت (تم تاریک مینیمال و باوقار، بدون رنگ جیغ)</option>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="v_occ_title">تیتر اختصاصی مناسبت (اختیاری)</label></th>
							<td>
								<input id="v_occ_title" type="text" class="regular-text" style="width:100%; max-width:520px;" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[occasion_title]" value="<?php echo esc_attr( $s['occasion_title'] ); ?>" placeholder="خالی بگذارید تا تیتر پیش‌فرض هوشمند نمایش داده شود" />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="v_occ_speech">متن خوش‌آمدگویی مجری در صحنه اول (اختیاری)</label></th>
							<td>
								<textarea id="v_occ_speech" rows="3" class="large-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[occasion_speech]" placeholder="مثلاً: سلام! امروز به مناسبت جشنواره ویانزا..."><?php echo esc_textarea( $s['occasion_speech'] ); ?></textarea>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="v_bf_end">تاریخ و ساعت پایان شمارش معکوس (بلک فرایدی)</label></th>
							<td>
								<input id="v_bf_end" type="datetime-local" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[bf_end_datetime]" value="<?php echo esc_attr( $s['bf_end_datetime'] ); ?>" />
								<p class="description">در صورت خالی بودن، تایمر هوشمند ۴ ساعته تا پایان روز نمایش داده می‌شود.</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="v_color_theme">حالت نمایش رنگی (تم شب و روز)</label></th>
							<td>
								<select id="v_color_theme" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[color_theme]" style="min-width:300px;">
									<option value="auto" <?php selected( $s['color_theme'], 'auto' ); ?>>خودکار بر اساس شب و روز (۰۶:۰۰ تا ۱۸:۳۰ روشن | شب تاریک)</option>
									<option value="light" <?php selected( $s['color_theme'], 'light' ); ?>>همیشه روشن (سفید مینیمال و لطیف)</option>
									<option value="dark" <?php selected( $s['color_theme'], 'dark' ); ?>>همیشه تاریک (استودیویی)</option>
								</select>
								<label style="display:block; margin-top:8px;">
									<input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[allow_theme_toggle]" value="1" <?php checked( $s['allow_theme_toggle'], 1 ); ?> />
									اجازه تغییر دستی تم (آیکون خورشید/ماه) به کاربر در هدر صفحه (ذخیره در مرورگر کاربر)
								</label>
							</td>
						</tr>
					</table>
				</div>

				<!-- ۲. کاراکترها: شیت ۴تایی یا ۴ تصویر جداگانه -->
				<div style="background:#fff; border:1px solid #dcdcde; border-radius:12px; padding:20px; margin-bottom:20px;">
					<h2 style="margin-top:0; border-bottom:1px solid #eee; padding-bottom:10px;">۲. مدیریت کاراکترهای فروشنده (شیت ۴تایی یا ۴ عکس مجزا)</h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="v_default_char">مجری پیش‌فرض</label></th>
							<td>
								<select id="v_default_char" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[default_char]" style="min-width:280px;">
									<option value="sara" <?php selected( $s['default_char'], 'sara' ); ?>>سارا (مشاور راحتی و سایزبندی)</option>
									<option value="niloofar" <?php selected( $s['default_char'], 'niloofar' ); ?>>نیلوفر (استایلیست و طراح ترند)</option>
									<option value="arash" <?php selected( $s['default_char'], 'arash' ); ?>>آرش (کارشناس انبار و تخفیف)</option>
								</select>
							</td>
						</tr>

						<?php
						$chars_meta = array(
							'sara'     => 'سارا (مشاور راحتی و سایزبندی)',
							'niloofar' => 'نیلوفر (استایلیست و طراح ترند)',
							'arash'    => 'آرش (کارشناس انبار و تخفیف)',
						);
						$pose_labels = array(
							'welcome' => 'گام ۱: خوش‌آمد (welcome)',
							'curious' => 'گام ۲: کنجکاو / فیلتر (curious)',
							'excited' => 'گام ۳: پرزنت محصول (excited)',
							'happy'   => 'گام ۴: شاد / جمع‌بندی (happy)',
						);
						foreach ( $chars_meta as $cid => $cname ) :
							$mode_key       = 'char_' . $cid . '_mode';
							$sheet_key      = 'char_' . $cid . '_sheet';
							$poses_key      = 'char_' . $cid . '_poses';
							$poses_mob_key  = 'char_' . $cid . '_poses_mobile';
							$char_mode      = $s[ $mode_key ] ?? 'sheet';
							$sheet_val      = $s[ $sheet_key ] ?? '';
							$poses_vals     = is_array( $s[ $poses_key ] ?? null ) ? $s[ $poses_key ] : array();
							$poses_mob_vals = is_array( $s[ $poses_mob_key ] ?? null ) ? $s[ $poses_mob_key ] : array();
							$has_any_mobile = ! empty( array_filter( $poses_mob_vals ) );
							?>
							<tr>
								<th scope="row"><?php echo esc_html( $cname ); ?></th>
								<td>
									<div style="border:1px solid #e2e8f0; border-radius:10px; padding:14px; background:#f8fafc;">
										<div style="display:flex; gap:18px; flex-wrap:wrap; margin-bottom:12px;">
											<label style="font-weight:600;">
												<input type="radio" class="vianza-char-mode-radio" data-char="<?php echo esc_attr( $cid ); ?>" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[<?php echo esc_attr( $mode_key ); ?>]" value="sheet" <?php checked( $char_mode, 'sheet' ); ?> />
												شیت ۴ فیگور در ۱ عکس (برش خودکار)
											</label>
											<label style="font-weight:600;">
												<input type="radio" class="vianza-char-mode-radio" data-char="<?php echo esc_attr( $cid ); ?>" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[<?php echo esc_attr( $mode_key ); ?>]" value="separate" <?php checked( $char_mode, 'separate' ); ?> />
												۴ تصویر مجزا برای هر گام (بدون برش خودکار)
											</label>
										</div>

										<!-- حالت ۱: شیت ۴تایی -->
										<div id="vianza-wrap-sheet-<?php echo esc_attr( $cid ); ?>" style="<?php echo ( 'separate' === $char_mode ) ? 'display:none;' : ''; ?>">
											<div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
												<input id="<?php echo esc_attr( $sheet_key ); ?>" type="url" class="regular-text vianza-sheet-url" dir="ltr" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[<?php echo esc_attr( $sheet_key ); ?>]" value="<?php echo esc_url( $sheet_val ); ?>" placeholder="https://1dafe.ir/wp-content/uploads/..." />
												<button type="button" class="button vianza-media-btn" data-target="<?php echo esc_attr( $sheet_key ); ?>">انتخاب شیت از رسانه</button>
												<button type="button" class="button vianza-preview-btn" data-target="<?php echo esc_attr( $sheet_key ); ?>">تست برش ۴تایی</button>
											</div>
											<div class="vianza-sheet-thumb" id="thumb-<?php echo esc_attr( $sheet_key ); ?>" style="margin-top:8px;">
												<?php if ( $sheet_val ) : ?>
													<img src="<?php echo esc_url( $sheet_val ); ?>" style="max-height:74px; border-radius:8px; border:1px solid #ddd;" alt="" />
												<?php endif; ?>
											</div>
										</div>

										<!-- حالت ۲: ۴ تصویر مجزا -->
										<div id="vianza-wrap-separate-<?php echo esc_attr( $cid ); ?>" style="<?php echo ( 'separate' !== $char_mode ) ? 'display:none;' : ''; ?>">
											<div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(180px, 1fr)); gap:10px;">
												<?php foreach ( $pose_labels as $pk => $plabel ) :
													$input_id = 'char_' . $cid . '_pose_' . $pk;
													$pval     = $poses_vals[ $pk ] ?? '';
													?>
													<div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:10px;">
														<label for="<?php echo esc_attr( $input_id ); ?>" style="display:block; font-size:12px; font-weight:700; margin-bottom:6px;"><?php echo esc_html( $plabel ); ?></label>
														<input id="<?php echo esc_attr( $input_id ); ?>" type="url" dir="ltr" style="width:100%; margin-bottom:6px; font-size:11px;" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[<?php echo esc_attr( $poses_key ); ?>][<?php echo esc_attr( $pk ); ?>]" value="<?php echo esc_url( $pval ); ?>" placeholder="URL تصویر..." />
														<div style="display:flex; gap:4px;">
															<button type="button" class="button button-small vianza-media-btn" data-target="<?php echo esc_attr( $input_id ); ?>">انتخاب عکس</button>
															<button type="button" class="button button-small vianza-clear-btn" data-target="<?php echo esc_attr( $input_id ); ?>">پاک کردن</button>
														</div>
														<div class="vianza-sheet-thumb" id="thumb-<?php echo esc_attr( $input_id ); ?>" style="margin-top:8px; text-align:center;">
															<?php if ( $pval ) : ?>
																<img src="<?php echo esc_url( $pval ); ?>" style="max-height:86px; border-radius:6px; border:1px solid #ddd;" alt="" />
															<?php endif; ?>
														</div>
													</div>
												<?php endforeach; ?>
											</div>
											<div style="margin-top:10px;">
												<button type="button" class="button vianza-preview-separate-btn" data-char="<?php echo esc_attr( $cid ); ?>">تست حذف پس‌زمینه ۴ تصویر روی استودیو تیره</button>
											</div>

											<details <?php echo $has_any_mobile ? 'open' : ''; ?> style="margin-top:14px; background:#fff; border:1px dashed #cbd5e1; border-radius:8px; padding:10px 12px;">
												<summary style="cursor:pointer; font-weight:700; font-size:12.5px; color:#0f172a;">
													تصاویر اختصاصی موبایل (اختیاری — مثلاً اشاره به پایین برای صفحه‌نمایش زیر 1024px)
												</summary>
												<p class="description" style="margin:6px 0 10px;">اگر هر گام در موبایل خالی بماند، به صورت خودکار از همان تصویر دسکتاپ استفاده می‌شود.</p>
												<div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(180px, 1fr)); gap:10px;">
													<?php foreach ( $pose_labels as $pk => $plabel ) :
														$mob_input_id = 'char_' . $cid . '_pose_' . $pk . '_mobile';
														$mval         = $poses_mob_vals[ $pk ] ?? '';
														?>
														<div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:10px;">
															<label for="<?php echo esc_attr( $mob_input_id ); ?>" style="display:block; font-size:11.5px; font-weight:700; margin-bottom:6px;"><?php echo esc_html( $plabel . ' (موبایل)' ); ?></label>
															<input id="<?php echo esc_attr( $mob_input_id ); ?>" type="url" dir="ltr" style="width:100%; margin-bottom:6px; font-size:11px;" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[<?php echo esc_attr( $poses_mob_key ); ?>][<?php echo esc_attr( $pk ); ?>]" value="<?php echo esc_url( $mval ); ?>" placeholder="URL تصویر موبایل..." />
															<div style="display:flex; gap:4px;">
																<button type="button" class="button button-small vianza-media-btn" data-target="<?php echo esc_attr( $mob_input_id ); ?>">انتخاب عکس</button>
																<button type="button" class="button button-small vianza-clear-btn" data-target="<?php echo esc_attr( $mob_input_id ); ?>">پاک کردن</button>
															</div>
															<div class="vianza-sheet-thumb" id="thumb-<?php echo esc_attr( $mob_input_id ); ?>" style="margin-top:8px; text-align:center;">
																<?php if ( $mval ) : ?>
																	<img src="<?php echo esc_url( $mval ); ?>" style="max-height:76px; border-radius:6px; border:1px solid #ddd;" alt="" />
																<?php endif; ?>
															</div>
														</div>
													<?php endforeach; ?>
												</div>
											</details>
										</div>
									</div>
								</td>
							</tr>
						<?php endforeach; ?>

						<tr>
							<th scope="row">تنظیمات هوشمند حذف پس‌زمینه (Auto Corner + Feathering)</th>
							<td>
								<label style="display:block; margin-bottom:8px;">
									<input id="v_remove_bg" type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[remove_white_bg]" value="1" <?php checked( $s['remove_white_bg'], 1 ); ?> />
									حذف هوشمند پس‌زمینه (تشخیص خودکار رنگ گوشه‌ها + نرم‌سازی لبه) برای حالت شیت ۴تایی
								</label>

								<label style="display:block; margin-bottom:12px;">
									<input id="v_remove_bg_sep" type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[remove_white_bg_separate]" value="1" <?php checked( $s['remove_white_bg_separate'], 1 ); ?> />
									حذف هوشمند پس‌زمینه روی ۴ تصویر مجزا نیز فعال باشد (PNGهای از قبل شفاف به صورت خودکار رد می‌شوند و دست‌نخورده می‌مانند)
								</label>

								<div style="display:flex; flex-wrap:wrap; gap:24px; align-items:center; margin-bottom:12px;">
									<label>
										حساسیت تشخیص پس‌زمینه:
										<strong id="v_thr_val"><?php echo esc_html( $s['bg_threshold'] ); ?></strong>
										<br />
										<input id="v_bg_threshold" type="range" min="180" max="252" step="1" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[bg_threshold]" value="<?php echo esc_attr( $s['bg_threshold'] ); ?>" style="width:200px;" />
									</label>

									<label>
										درصد برش حاشیه کادر پنل‌های شیت (Trim %):
										<br />
										<input id="v_trim_pct" type="number" step="0.5" min="0" max="8" style="width:85px;" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[trim_pct]" value="<?php echo esc_attr( $s['trim_pct'] ); ?>" />
									</label>
								</div>

								<label style="display:block; margin-bottom:8px;">
									<input id="v_reverse_panels" type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[reverse_panels]" value="1" <?php checked( $s['reverse_panels'], 1 ); ?> />
									معکوس کردن ترتیب پنل‌های شیت (راست به چپ)
								</label>

								<label style="display:block;">
									<input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[mobile_ledge_sync]" value="1" <?php checked( $s['mobile_ledge_sync'], 1 ); ?> />
									اتصال لبه بالایی جدول/کارت به زیر دست کاراکتر در موبایل و تبلت (Hand-on-Table Sync در عرض ≤ 1024px)
								</label>

								<div id="vianza-slicer-preview" style="display:none; margin-top:14px; padding:12px; background:#0b0d14; border-radius:10px;">
									<div style="color:#fbbf24; font-size:12px; margin-bottom:8px;">پیش‌نمایش برش زنده روی پس‌زمینه تیره استودیو (۴ فیگور):</div>
									<div id="vianza-slicer-grid" style="display:grid; grid-template-columns:repeat(4, minmax(0, 1fr)); gap:10px;"></div>
								</div>
							</td>
						</tr>
					</table>
				</div>

				<!-- ۳. اتصال به ووکامرس و کیوسک -->
				<div style="background:#fff; border:1px solid #dcdcde; border-radius:12px; padding:20px; margin-bottom:20px;">
					<h2 style="margin-top:0; border-bottom:1px solid #eee; padding-bottom:10px;">۳. اتصال واقعی به ووکامرس و حالت کیوسک مغازه</h2>
					<table class="form-table" role="presentation">
						<?php
						$cat_fields = array(
							'cat_slippers_slug' => 'دسته‌بندی دمپایی و صندل',
							'cat_shoes_slug'    => 'دسته‌بندی کفش و کتانی',
							'cat_bags_slug'     => 'دسته‌بندی کیف و کوله',
						);
						foreach ( $cat_fields as $key => $label ) :
							$current = $s[ $key ];
							?>
							<tr>
								<th scope="row"><label for="v_<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
								<td>
									<select id="v_<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[<?php echo esc_attr( $key ); ?>]" style="min-width:340px;">
										<?php foreach ( $categories as $cat ) : ?>
											<option value="<?php echo esc_attr( $cat->slug ); ?>" <?php selected( $current, $cat->slug ); ?>>
												<?php
												echo esc_html(
													sprintf(
														'%s (slug: %s | ID: %d | کل محصولات: %d)',
														$cat->name,
														urldecode( $cat->slug ),
														$cat->term_id,
														$cat->count
													)
												);
												?>
											</option>
										<?php endforeach; ?>
									</select>
								</td>
							</tr>
						<?php endforeach; ?>

						<tr>
							<th scope="row">دسته‌های مکمل کفش</th>
							<td>
								<label>
									<input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[cat_shoes_include_boots]" value="1" <?php checked( $s['cat_shoes_include_boots'], 1 ); ?> />
									در تب «کفش و کتانی»، محصولات «کفش و چکمه (shoes)» و «چکمه و بوت» نیز هم‌زمان نمایش داده شوند.
								</label>
							</td>
						</tr>

						<tr>
							<th scope="row"><label for="v_size_attr">ویژگی سایز ووکامرس</label></th>
							<td>
								<select id="v_size_attr" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[size_attribute]" style="min-width:340px;">
									<?php foreach ( $attributes as $att ) : ?>
										<?php $tax_slug = wc_attribute_taxonomy_name( $att->attribute_name ); ?>
										<option value="<?php echo esc_attr( $tax_slug ); ?>" <?php selected( $s['size_attribute'], $tax_slug ); ?>>
											<?php echo esc_html( sprintf( '%s (%s)', $att->attribute_label, $tax_slug ) ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>

						<tr>
							<th scope="row">حالت نمایش عمومی و کیوسک</th>
							<td>
								<select name="<?php echo esc_attr( self::OPTION_KEY ); ?>[default_mode]" style="min-width:260px;">
									<option value="online" <?php selected( $s['default_mode'], 'online' ); ?>>فروشگاه آنلاین (توصیه‌شده برای سایت عمومی)</option>
									<option value="kiosk" <?php selected( $s['default_mode'], 'kiosk' ); ?>>کیوسک داخل مغازه</option>
								</select>
								<p class="description">
									در حالت «فروشگاه آنلاین»، سایت عمومی همیشه برای مشتریان آنلاین است و با افزودن <code>?kiosk=1</code> به آدرس صفحه روی سیستم مغازه، حالت کیوسک فعال می‌شود.
								</p>
								<label style="display:block; margin-top:8px;">
									<input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[allow_mode_switch]" value="1" <?php checked( $s['allow_mode_switch'], 1 ); ?> />
									اجازه سوئیچ دستی آنلاین/کیوسک در هدر صفحه (برای جلوگیری از سردرگمی مشتری خاموش بگذارید)
								</label>
							</td>
						</tr>
					</table>
				</div>

				<!-- ۴. مدیریت نمایش و مخفی‌سازی سایزها و ویژگی‌ها -->
				<div style="background:#fff; border:1px solid #dcdcde; border-radius:12px; padding:20px; margin-bottom:20px;">
					<h2 style="margin-top:0; border-bottom:1px solid #eee; padding-bottom:10px;">۴. مدیریت نمایش و مخفی‌سازی سایزها و ویژگی‌ها</h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row">مخفی‌سازی خودکار ناموجودها</th>
							<td>
								<label>
									<input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[hide_outofstock_sizes]" value="1" <?php checked( $s['hide_outofstock_sizes'], 1 ); ?> />
									مخفی‌سازی خودکار سایزهای ناموجود (موجودی ۰) در گام دوم
								</label>
							</td>
						</tr>

						<tr>
							<th scope="row">مخفی‌سازی مقادیر سایز (<?php echo esc_html( $size_tax ); ?>)</th>
							<td>
								<p class="description" style="margin-bottom:8px;">هر سایزی را که تیک بزنید در ویترین فروشنده هوشمند نمایش داده نخواهد شد (پس از ذخیره، کش به صورت خودکار پاک می‌شود):</p>
								<input type="text" id="vianza-size-search" class="regular-text" placeholder="جستجوی سایز (مثلاً large یا 220 یا 445)..." style="margin-bottom:10px;" />
								<div id="vianza-size-excl-grid" style="display:grid; grid-template-columns:repeat(auto-fill, minmax(155px, 1fr)); gap:6px; max-height:240px; overflow-y:auto; padding:10px; border:1px solid #e2e8f0; border-radius:8px; background:#f8fafc;">
									<?php if ( ! is_wp_error( $size_terms ) && is_array( $size_terms ) ) : ?>
										<?php
										$excl_s = array_map( 'intval', (array) $s['excluded_size_terms'] );
										foreach ( $size_terms as $st ) :
											$checked = in_array( (int) $st->term_id, $excl_s, true );
											?>
											<label class="vianza-excl-item" data-search="<?php echo esc_attr( mb_strtolower( $st->name . ' ' . urldecode( $st->slug ) ) ); ?>" style="display:flex; align-items:center; gap:6px; background:#fff; padding:5px 8px; border-radius:6px; border:1px solid #e2e8f0; font-size:12px;">
												<input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[excluded_size_terms][]" value="<?php echo esc_attr( $st->term_id ); ?>" <?php checked( $checked ); ?> />
												<span><?php echo esc_html( $st->name ); ?> <small style="color:#64748b;">(<?php echo esc_html( $st->count ); ?>)</small></span>
											</label>
										<?php endforeach; ?>
									<?php endif; ?>
								</div>
							</td>
						</tr>

						<tr>
							<th scope="row">مخفی‌سازی مقادیر جنسیت (pa_gender)</th>
							<td>
								<div style="display:flex; flex-wrap:wrap; gap:10px;">
									<?php if ( ! is_wp_error( $gen_terms ) && is_array( $gen_terms ) ) : ?>
										<?php
										$excl_g = array_map( 'intval', (array) $s['excluded_gender_terms'] );
										foreach ( $gen_terms as $gt ) :
											$checked = in_array( (int) $gt->term_id, $excl_g, true );
											?>
											<label style="display:inline-flex; align-items:center; gap:6px; background:#f8fafc; padding:6px 10px; border-radius:8px; border:1px solid #e2e8f0; font-size:12px;">
												<input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[excluded_gender_terms][]" value="<?php echo esc_attr( $gt->term_id ); ?>" <?php checked( $checked ); ?> />
												<span><?php echo esc_html( $gt->name . ' (' . urldecode( $gt->slug ) . ')' ); ?></span>
											</label>
										<?php endforeach; ?>
									<?php endif; ?>
								</div>
							</td>
						</tr>
					</table>
				</div>

				<?php submit_button( 'ذخیره تنظیمات فروشنده ویانزا' ); ?>
			</form>
		</div>

		<script>
		jQuery(function($) {
			$('#vianza-size-search').on('input', function() {
				var q = $(this).val().trim().toLowerCase();
				$('#vianza-size-excl-grid .vianza-excl-item').each(function() {
					var hay = String($(this).data('search') || '');
					$(this).toggle(!q || hay.indexOf(q) !== -1);
				});
			});

			$('#v_bg_threshold').on('input change', function() {
				$('#v_thr_val').text(this.value);
			});

			$('.vianza-char-mode-radio').on('change', function() {
				var cid = $(this).data('char');
				var mode = $(this).val();
				if (mode === 'separate') {
					$('#vianza-wrap-sheet-' + cid).hide();
					$('#vianza-wrap-separate-' + cid).show();
				} else {
					$('#vianza-wrap-separate-' + cid).hide();
					$('#vianza-wrap-sheet-' + cid).show();
				}
			});

			$('.vianza-clear-btn').on('click', function() {
				var targetId = $(this).data('target');
				$('#' + targetId).val('');
				$('#thumb-' + targetId).empty();
			});

			$('.vianza-media-btn').on('click', function(e) {
				e.preventDefault();
				var targetId = $(this).data('target');
				var frame = wp.media({
					title: 'انتخاب تصویر کاراکتر',
					button: { text: 'انتخاب تصویر' },
					multiple: false
				});
				frame.on('select', function() {
					var attachment = frame.state().get('selection').first().toJSON();
					$('#' + targetId).val(attachment.url);
					$('#thumb-' + targetId).html('<img src="' + attachment.url + '" style="max-height:80px; border-radius:8px; border:1px solid #ddd;" />');
				});
				frame.open();
			});

			function runBackdropClean(ctx, w, h, thr) {
				if (window.VianzaBackdrop && typeof window.VianzaBackdrop.smartRemove === 'function') {
					return window.VianzaBackdrop.smartRemove(ctx, w, h, thr);
				}
				return false;
			}

			$('.vianza-preview-btn').on('click', function() {
				var targetId = $(this).data('target');
				var url = $('#' + targetId).val();
				if (!url) {
					alert('ابتدا تصویر شیت ۴تایی را انتخاب کنید.');
					return;
				}
				var removeBg = $('#v_remove_bg').is(':checked');
				var thr = parseInt($('#v_bg_threshold').val(), 10) || 235;
				var trimPct = parseFloat($('#v_trim_pct').val()) || 0;
				var reverse = $('#v_reverse_panels').is(':checked');

				var img = new Image();
				img.crossOrigin = 'anonymous';
				img.onload = function() {
					var pw = img.naturalWidth / 4, ph = img.naturalHeight;
					var tx = pw * (trimPct / 100), ty = ph * (trimPct / 100);
					var sw = Math.max(10, pw - tx * 2), sh = Math.max(10, ph - ty * 2);
					var sc = sh > 320 ? 320 / sh : 1;
					var ow = Math.round(sw * sc), oh = Math.round(sh * sc);
					var labels = ['۱. خوش‌آمد (welcome)', '۲. کنجکاو (curious)', '۳. هیجان‌زده (excited)', '۴. شاد (happy)'];
					var grid = $('#vianza-slicer-grid').empty();

					for (var idx = 0; idx < 4; idx++) {
						var pi = reverse ? (3 - idx) : idx;
						var c = document.createElement('canvas');
						c.width = ow; c.height = oh;
						var ctx = c.getContext('2d', { willReadFrequently: true });
						ctx.drawImage(img, pi * pw + tx, ty, sw, sh, 0, 0, ow, oh);
						if (removeBg) {
							try { runBackdropClean(ctx, ow, oh, thr); } catch (err) {}
						}
						var box = $('<div style="text-align:center; background:rgba(255,255,255,0.04); border:1px solid rgba(255,255,255,0.12); border-radius:8px; padding:8px;"></div>');
						box.append($('<img style="max-height:150px; width:auto; display:block; margin:0 auto 6px;" />').attr('src', c.toDataURL('image/png')));
						box.append($('<div style="color:#cbd5e1; font-size:11px;"></div>').text(labels[idx]));
						grid.append(box);
					}
					$('#vianza-slicer-preview').show();
				};
				img.onerror = function() {
					alert('خطا در بارگذاری تصویر برای پیش‌نمایش.');
				};
				img.src = url;
			});

			$('.vianza-preview-separate-btn').on('click', function() {
				var cid = $(this).data('char');
				var poses = [
					{ key: 'welcome', label: '۱. خوش‌آمد (welcome)' },
					{ key: 'curious', label: '۲. کنجکاو (curious)' },
					{ key: 'excited', label: '۳. هیجان‌زده (excited)' },
					{ key: 'happy',   label: '۴. شاد (happy)' }
				];
				var removeBg = $('#v_remove_bg_sep').is(':checked');
				var thr = parseInt($('#v_bg_threshold').val(), 10) || 235;
				var grid = $('#vianza-slicer-grid').empty();
				var hasAny = false;

				poses.forEach(function(p) {
					var url = $('#char_' + cid + '_pose_' + p.key).val();
					var box = $('<div style="text-align:center; background:rgba(255,255,255,0.04); border:1px solid rgba(255,255,255,0.12); border-radius:8px; padding:8px;"></div>');
					grid.append(box);
					if (!url) {
						box.append('<div style="color:#64748b; font-size:11px; padding:36px 8px;">تصویر انتخاب نشده</div>');
						box.append($('<div style="color:#cbd5e1; font-size:11px;"></div>').text(p.label));
						return;
					}
					hasAny = true;
					if (!removeBg) {
						box.append($('<img style="max-height:150px; width:auto; display:block; margin:0 auto 6px;" />').attr('src', url));
						box.append($('<div style="color:#cbd5e1; font-size:11px;"></div>').text(p.label));
						return;
					}
					var img = new Image();
					img.crossOrigin = 'anonymous';
					img.onload = function() {
						var sc = img.naturalHeight > 320 ? 320 / img.naturalHeight : 1;
						var ow = Math.round(img.naturalWidth * sc), oh = Math.round(img.naturalHeight * sc);
						var c = document.createElement('canvas');
						c.width = ow; c.height = oh;
						var ctx = c.getContext('2d', { willReadFrequently: true });
						ctx.drawImage(img, 0, 0, ow, oh);
						var outSrc = url;
						try {
							var changed = runBackdropClean(ctx, ow, oh, thr);
							if (changed) outSrc = c.toDataURL('image/png');
						} catch (err) {}
						box.append($('<img style="max-height:150px; width:auto; display:block; margin:0 auto 6px;" />').attr('src', outSrc));
						box.append($('<div style="color:#cbd5e1; font-size:11px;"></div>').text(p.label));
					};
					img.src = url;
				});

				if (!hasAny) {
					alert('حداقل یک تصویر برای این کاراکتر انتخاب کنید.');
					return;
				}
				$('#vianza-slicer-preview').show();
			});
		});
		</script>
		<?php
	}
}
