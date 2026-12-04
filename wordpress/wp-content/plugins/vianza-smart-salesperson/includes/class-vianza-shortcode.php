<?php
/**
 * Shortcode [vianza_studio] & Frontend Asset Loader.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Vianza_Shortcode {

	/**
	 * Prevent duplicate asset enqueue on same page.
	 *
	 * @var bool
	 */
	private static $rendered = false;

	public function __construct() {
		add_shortcode( 'vianza_studio', array( $this, 'render_shortcode' ) );
		add_action( 'wp', array( $this, 'disable_unused_page_assets' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue_early' ), 20 );
	}

	/**
	 * Determine whether the current request renders Vianza Studio.
	 *
	 * @return bool
	 */
	public static function is_studio_page() {
		if ( ! is_singular() ) {
			return false;
		}
		$post = get_post();
		if ( ! $post ) {
			return false;
		}
		if ( 34363 === (int) $post->ID || 'smart-shop' === $post->post_name ) {
			return true;
		}
		$has_sc = has_shortcode( (string) $post->post_content, 'vianza_studio' );
		$el_raw = (string) get_post_meta( $post->ID, '_elementor_data', true );
		return ( $has_sc || false !== strpos( $el_raw, 'vianza_studio' ) || false !== strpos( $el_raw, 'vianza_smart_studio' ) );
	}

	/**
	 * Prevent Neshan Map SDK (Code Snippets #7/#8) from loading on studio pages where no map exists.
	 */
	public function disable_unused_page_assets() {
		if ( ! self::is_studio_page() ) {
			return;
		}
		if ( function_exists( '\Code_Snippets\code_snippets' ) ) {
			$cs = \Code_Snippets\code_snippets();
			if ( isset( $cs->evaluate_content ) && is_object( $cs->evaluate_content ) ) {
				remove_action( 'wp_head', array( $cs->evaluate_content, 'load_head_content' ) );
				remove_action( 'wp_footer', array( $cs->evaluate_content, 'load_footer_content' ) );
				remove_action( 'wp_head', array( $cs->evaluate_content, 'load_head_content_from_flat_files' ) );
				remove_action( 'wp_footer', array( $cs->evaluate_content, 'load_footer_content_from_flat_files' ) );
			}
		}
	}

	/**
	 * Pre-enqueue CSS in head when the current page uses [vianza_studio] or the Elementor widget.
	 */
	public function maybe_enqueue_early() {
		if ( self::is_studio_page() ) {
			self::enqueue_assets();
		}
	}

	/**
	 * Resolve initial light/dark mode based on setting and Tehran clock (06:00 - 18:30 = light).
	 *
	 * @param string $setting_theme Theme setting: auto | light | dark.
	 * @return string light | dark
	 */
	public static function resolve_initial_theme( $setting_theme ) {
		if ( 'light' === $setting_theme || 'dark' === $setting_theme ) {
			return $setting_theme;
		}
		try {
			$now = new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Tehran' ) );
			$hhmm = (int) $now->format( 'Hi' );
			return ( $hhmm >= 600 && $hhmm < 1830 ) ? 'light' : 'dark';
		} catch ( \Exception $e ) {
			return 'dark';
		}
	}

	/**
	 * Enqueue strictly scoped styles and scripts when studio is rendered.
	 */
	public static function enqueue_assets() {
		wp_enqueue_style(
			'vianza-studio-css',
			VIANZA_STUDIO_URL . 'assets/css/vianza-studio.css',
			array(),
			VIANZA_STUDIO_VERSION
		);

		wp_enqueue_script(
			'vianza-gsap',
			VIANZA_STUDIO_URL . 'assets/js/gsap.min.js',
			array(),
			'3.12.5',
			true
		);

		wp_enqueue_script(
			'vianza-backdrop',
			VIANZA_STUDIO_URL . 'assets/js/vianza-backdrop.js',
			array(),
			VIANZA_STUDIO_VERSION,
			true
		);

		wp_enqueue_script(
			'vianza-studio-js',
			VIANZA_STUDIO_URL . 'assets/js/vianza-studio.js',
			array( 'vianza-gsap', 'vianza-backdrop' ),
			VIANZA_STUDIO_VERSION,
			true
		);
	}

	/**
	 * Render [vianza_studio] output.
	 * NOTE: Never emits admin controls or current_user_can() flags into cached HTML.
	 *
	 * @return string
	 */
	public function render_shortcode() {
		self::enqueue_assets();

		$s       = Vianza_Settings::get_settings();
		$summary = Vianza_Catalog::get_category_summary();

		// Safe public mode detection; client JS also checks ?kiosk=1 so cached HTML still switches cleanly.
		$is_kiosk_param = isset( $_GET['kiosk'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['kiosk'] ) );
		$active_mode    = $is_kiosk_param ? 'kiosk' : $s['default_mode'];
		$initial_theme  = self::resolve_initial_theme( $s['color_theme'] );

		$config = array(
			'occasion'         => $s['occasion'],
			'occasionTitle'    => $s['occasion_title'],
			'occasionSpeech'   => $s['occasion_speech'],
			'bfEndDatetime'    => $s['bf_end_datetime'],
			'colorTheme'       => $s['color_theme'],
			'initialTheme'     => $initial_theme,
			'allowThemeToggle' => (bool) $s['allow_theme_toggle'],
			'mobileLedgeSync'  => ! empty( $s['mobile_ledge_sync'] ),
			'defaultChar'      => $s['default_char'],
			'mode'            => $active_mode,
			'allowModeSwitch' => (bool) $s['allow_mode_switch'],
			'restUrl'         => esc_url_raw( rest_url( Vianza_Rest_Ajax::REST_NS . '/' ) ),
			'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
			'cartUrl'         => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/cart/' ),
			'checkoutUrl'     => function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/checkout/' ),
			'homeUrl'         => home_url( '/' ),
			'summary'         => $summary,
			'slicer'          => array(
				'removeBg'         => (bool) $s['remove_white_bg'],
				'removeBgSeparate' => (bool) $s['remove_white_bg_separate'],
				'threshold'        => (int) $s['bg_threshold'],
				'trimPct'          => (float) $s['trim_pct'],
				'reverse'          => (bool) $s['reverse_panels'],
			),
			'charModes'       => array(
				'sara'     => $s['char_sara_mode'],
				'niloofar' => $s['char_niloofar_mode'],
				'arash'    => $s['char_arash_mode'],
			),
			'sheets'          => array(
				'sara'     => $s['char_sara_sheet'],
				'niloofar' => $s['char_niloofar_sheet'],
				'arash'    => $s['char_arash_sheet'],
			),
			'poses'           => array(
				'sara'     => $s['char_sara_poses'],
				'niloofar' => $s['char_niloofar_poses'],
				'arash'    => $s['char_arash_poses'],
			),
			'posesMobile'     => array(
				'sara'     => $s['char_sara_poses_mobile'],
				'niloofar' => $s['char_niloofar_poses_mobile'],
				'arash'    => $s['char_arash_poses_mobile'],
			),
		);

		wp_localize_script( 'vianza-studio-js', 'VianzaStudioConfig', $config );

		if ( self::$rendered ) {
			return '<div class="vianza-duplicate-notice">استودیو ویانزا در این برگه فعال است.</div>';
		}
		self::$rendered = true;

		ob_start();
		?>
		<div id="vianza-studio-root" class="vs-theme-<?php echo esc_attr( $s['occasion'] ); ?> vs-mode-<?php echo esc_attr( $initial_theme ); ?>" dir="rtl">
			<div class="vs-ambient-bg" aria-hidden="true">
				<div class="vs-ambient-grid"></div>
				<div id="vs-aura" class="vs-aura"></div>
				<div class="vs-floor-glow"></div>
			</div>

			<header class="vs-topbar">
				<div class="vs-topbar-inner">
					<a href="<?php echo esc_url( $config['homeUrl'] ); ?>" class="vs-brand">
						<span class="vs-brand-badge">V</span>
						<span class="vs-brand-text">
							<strong>VIANZA <span class="vs-brand-fa">| ویانزا</span></strong>
							<small>مشاور هوشمند خرید استودیویی</small>
						</span>
					</a>

					<div class="vs-controls">
						<div class="vs-char-switcher" role="group" aria-label="انتخاب مشاور">
							<button type="button" id="vs-char-sara" class="vs-pill-btn" data-char="sara">سارا</button>
							<button type="button" id="vs-char-niloofar" class="vs-pill-btn" data-char="niloofar">نیلوفر</button>
							<button type="button" id="vs-char-arash" class="vs-pill-btn" data-char="arash">آرش</button>
						</div>

						<?php if ( ! empty( $config['allowModeSwitch'] ) ) : ?>
							<div class="vs-mode-switcher" role="group" aria-label="حالت نمایش">
								<button type="button" id="vs-mode-online" class="vs-pill-btn" data-mode="online">آنلاین</button>
								<button type="button" id="vs-mode-kiosk" class="vs-pill-btn" data-mode="kiosk">کیوسک</button>
							</div>
						<?php endif; ?>

						<?php if ( ! empty( $config['allowThemeToggle'] ) ) : ?>
							<button type="button" id="vs-theme-toggle" class="vs-theme-toggle-btn" title="تغییر تم روشن/تاریک" aria-label="تغییر تم روشن یا تاریک"></button>
						<?php endif; ?>

						<div id="vs-kiosk-pill" class="vs-kiosk-pill" style="display:none;">حالت کیوسک مغازه</div>
					</div>
				</div>
			</header>

			<main class="vs-main">
				<section id="vs-frame" class="vs-frame">
					<div id="vs-stage" class="vs-stage" aria-live="polite"></div>

					<footer class="vs-bottom-hud">
						<div class="vs-subtitle-wrap">
							<div class="vs-subtitle-box">
								<span id="vs-speaker" class="vs-speaker"></span>
								<p id="vs-subtitle" class="vs-subtitle-text"></p>
							</div>
						</div>

						<nav class="vs-timeline" aria-label="مراحل خرید ۴ گامه">
							<button type="button" class="vs-step-tab" data-step="1">
								<span class="vs-step-bar"><span id="vs-bar-1" class="vs-step-fill"></span></span>
								<span class="vs-step-label">۰۱. خوش‌آمد و دسته</span>
							</button>
							<button type="button" class="vs-step-tab" data-step="2">
								<span class="vs-step-bar"><span id="vs-bar-2" class="vs-step-fill"></span></span>
								<span class="vs-step-label">۰۲. فیلتر هوشمند</span>
							</button>
							<button type="button" class="vs-step-tab" data-step="3">
								<span class="vs-step-bar"><span id="vs-bar-3" class="vs-step-fill"></span></span>
								<span class="vs-step-label">۰۳. پرزنت محصول</span>
							</button>
							<button type="button" class="vs-step-tab" data-step="4">
								<span class="vs-step-bar"><span id="vs-bar-4" class="vs-step-fill"></span></span>
								<span class="vs-step-label">۰۴. جمع‌بندی و اقدام</span>
							</button>
						</nav>
					</footer>
				</section>
			</main>
		</div>
		<?php
		return ob_get_clean();
	}
}
