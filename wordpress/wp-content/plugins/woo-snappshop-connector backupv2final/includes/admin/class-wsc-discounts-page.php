<?php
/**
 * فایل: includes/admin/class-wsc-discounts-page.php
 * صفحه مدیریت و اعمال تخفیف‌های اسنپ شاپ بر اساس مدل SKU
 *
 * @package WooCommerce SnappShop Connector
 * @since 2.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_Discounts_Page {

    public function render_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( __( 'شما دسترسی کافی برای مشاهده این صفحه ندارید.', 'woo-snappshop-connector' ) );
        }

        if ( class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'discounts_manager' ) ) {
            echo '<div class="wrap"><h1>' . __( 'مدیریت و اعمال تخفیف‌های اسنپ شاپ', 'woo-snappshop-connector' ) . '</h1>' . WSC_License_Manager::get_locked_notice_html( 'discounts_manager' ) . '</div>';
            return;
        }

        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-mapping-repository.php';
        $v_repo            = class_exists( 'WSC_Vendor_Repository' ) ? new WSC_Vendor_Repository() : null;
        $vendors           = $v_repo ? $v_repo->get_all( false ) : array();
        $default_vid       = $v_repo ? $v_repo->get_default_vendor_id() : 1;
        $current_vid       = isset( $_GET['vendor_id'] ) && (int) $_GET['vendor_id'] > 0 ? (int) $_GET['vendor_id'] : $default_vid;
        $current_vendor    = $v_repo ? $v_repo->get_by_id( $current_vid ) : null;
        if ( ! $current_vendor && ! empty( $vendors ) ) {
            $current_vendor = $vendors[0];
            $current_vid    = (int) $current_vendor['id'];
        }

        $mapping_repo      = new WSC_Mapping_Repository();
        $threshold_percent = $current_vendor ? (float) $current_vendor['max_discount_alert_percent'] : (float) WSC_Settings::get( 'max_discount_alert_percent', 10 );
        $active_count      = $mapping_repo->count_active_discounts( $current_vid );
        $expired_count     = $mapping_repo->count_expired_discounts( $current_vid );
        $pending_count     = $mapping_repo->count_excessive_discounts( $threshold_percent, 'pending', false, $current_vid );
        $pending_total     = $mapping_repo->count_excessive_discounts( $threshold_percent, 'pending', true, $current_vid );
        $pending_oos_count = max( 0, $pending_total - $pending_count );
        $approved_count    = $mapping_repo->count_excessive_discounts( $threshold_percent, 'approved', false, $current_vid );
        $today             = current_time( 'Y-m-d' );
        $default_days      = 7;
        $default_end       = date( 'Y-m-d', strtotime( $today . ' +' . $default_days . ' days' ) );
        $initial_sku       = isset( $_GET['sku'] ) ? sanitize_text_field( wp_unslash( $_GET['sku'] ) ) : '';
        $allowed_tabs      = array( 'apply', 'review', 'buybox' );
        $initial_tab       = ( isset( $_GET['tab'] ) && in_array( $_GET['tab'], $allowed_tabs, true ) ) ? sanitize_key( $_GET['tab'] ) : 'apply';
        $min_profit_pct       = $current_vendor ? (float) $current_vendor['min_net_profit_percent'] : (float) WSC_Settings::get( 'min_net_profit_percent', 0 );
        $undercut_step        = $current_vendor ? (int) $current_vendor['buybox_undercut_step'] : (int) WSC_Settings::get( 'buybox_undercut_step', 1000 );
        $auto_reprice_enabled = $current_vendor ? ! empty( $current_vendor['enable_auto_reprice'] ) : (bool) WSC_Settings::get( 'enable_auto_reprice', 0 );
        $auto_reprice_mode    = ( $current_vendor ? ( $current_vendor['auto_reprice_mode'] ?? 'dry_run' ) : WSC_Settings::get( 'auto_reprice_mode', 'dry_run' ) ) === 'live' ? 'live' : 'dry_run';
        $max_step_pct         = $current_vendor ? (float) $current_vendor['reprice_max_step_percent'] : (float) WSC_Settings::get( 'reprice_max_step_percent', 5 );
        $max_disc_cap         = $current_vendor ? (float) $current_vendor['reprice_max_total_discount_percent'] : (float) WSC_Settings::get( 'reprice_max_total_discount_percent', 20 );
        $reprice_batch_limit  = $current_vendor ? (int) $current_vendor['reprice_batch_limit'] : (int) WSC_Settings::get( 'reprice_batch_limit', 20 );
        ?>
        <div class="wrap wsc-discounts-wrap">
            <h1 class="wp-heading-inline">
                <?php _e( 'مدیریت و اعمال تخفیف‌های اسنپ شاپ', 'woo-snappshop-connector' ); ?>
            </h1>
            <span class="wsc-badge-pill" id="wsc-active-discounts-badge">
                <?php printf( __( 'تخفیف‌های ثبت‌شده فعال: %s مورد', 'woo-snappshop-connector' ), '<strong id="wsc-active-discounts-count">' . number_format_i18n( $active_count ) . '</strong>' ); ?>
            </span>
            <span class="wsc-badge-pill wsc-badge-pill--alert" id="wsc-pending-alert-badge" <?php echo $pending_count > 0 ? '' : 'style="display:none;"'; ?>>
                <?php printf( __( 'تخفیف / افت قیمت مشکوک (بیش از %s٪): %s مورد', 'woo-snappshop-connector' ), esc_html( $threshold_percent ), '<strong id="wsc-pending-alert-count">' . number_format_i18n( $pending_count ) . '</strong>' ); ?>
            </span>
            <?php if ( ! empty( $vendors ) ) : ?>
                <div class="wsc-card" style="padding:10px 14px; margin-top:10px; margin-bottom:8px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; border-right:4px solid #0f766e;">
                    <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                        <label for="wsc-active-vendor-select" style="font-weight:700; font-size:13px;">🏪 <?php _e( 'پنل اسنپ‌شاپ فعال:', 'woo-snappshop-connector' ); ?></label>
                        <select id="wsc-active-vendor-select" style="min-width:280px; font-weight:600;">
                            <?php foreach ( $vendors as $v ) : ?>
                                <option value="<?php echo (int) $v['id']; ?>" <?php selected( $current_vid, (int) $v['id'] ); ?>>
                                    <?php
                                    echo esc_html( sprintf(
                                        '#%d %s (%s) — افزایش قیمت: %s٪ | حداقل سود: %s٪',
                                        $v['id'],
                                        $v['label'],
                                        $v['vendor_code'],
                                        $v['default_price_percent'],
                                        $v['min_net_profit_percent']
                                    ) );
                                    ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=wsc-settings-page#wsc-vendor-form' ) ); ?>" class="button button-small">
                        <?php _e( '⚙️ مدیریت و افزودن پنل جدید', 'woo-snappshop-connector' ); ?>
                    </a>
                </div>
            <?php endif; ?>
            <p class="description" style="margin-top: 6px;">
                <?php _e( 'کد مدل یا بخشی از SKU (مثلاً ARF-25-11) را جستجو کنید تا تمام متغیرهای تعریف‌شده در اسنپ شاپ لیست شوند، یا محصولاتی را که تخفیف/افت قیمت آن‌ها بیش از آستانه تنظیمات است بررسی و اصلاح یا تایید کنید.', 'woo-snappshop-connector' ); ?>
            </p>

            <h2 class="nav-tab-wrapper wsc-discounts-tabs" style="margin-top: 10px;">
                <a href="#apply" class="nav-tab <?php echo $initial_tab === 'apply' ? 'nav-tab-active' : ''; ?>" data-tab="apply">
                    <?php _e( '🏷️ جستجو و اعمال تخفیف', 'woo-snappshop-connector' ); ?>
                </a>
                <a href="#review" class="nav-tab <?php echo $initial_tab === 'review' ? 'nav-tab-active' : ''; ?>" data-tab="review">
                    <?php printf( __( '⚠️ بررسی تخفیف‌ها و قیمت‌های بیش از %s٪', 'woo-snappshop-connector' ), esc_html( $threshold_percent ) ); ?>
                    <span class="wsc-tab-count" id="wsc-tab-pending-count" <?php echo $pending_count > 0 ? '' : 'style="display:none;"'; ?>><?php echo number_format_i18n( $pending_count ); ?></span>
                </a>
                <a href="#buybox" class="nav-tab <?php echo $initial_tab === 'buybox' ? 'nav-tab-active' : ''; ?>" data-tab="buybox">
                    <?php _e( '🎯 رصد بای باکس رقبا و کف سود', 'woo-snappshop-connector' ); ?>
                </a>
            </h2>
            <hr class="wp-header-end">

            <!-- پیام نتیجه عملیات -->
            <div id="wsc-discount-notice" style="display:none;"></div>

            <!-- ==================== تب اول: جستجو و اعمال تخفیف ==================== -->
            <div id="wsc-tab-apply" class="wsc-tab-panel" style="<?php echo $initial_tab === 'apply' ? '' : 'display:none;'; ?>">
                <?php if ( $pending_count > 0 ) : ?>
                    <div class="wsc-review-callout">
                        <span>
                            <?php printf( __( '⚠️ در حال حاضر %s محصول در اسنپ بیش از %s٪ پایین‌تر از قیمت پایه مورد انتظار هستند.', 'woo-snappshop-connector' ), '<strong class="wsc-pending-sync-num">' . number_format_i18n( $pending_count ) . '</strong>', esc_html( $threshold_percent ) ); ?>
                        </span>
                        <button type="button" class="button button-secondary button-small wsc-goto-review-btn">
                            <?php _e( 'مشاهده و بررسی لیست', 'woo-snappshop-connector' ); ?>
                        </button>
                    </div>
                <?php endif; ?>

            <!-- باکس جستجو -->
            <div class="wsc-card wsc-search-card">
                <form id="wsc-discount-search-form" class="wsc-search-row">
                    <div class="wsc-search-input-wrap">
                        <label for="wsc-discount-sku-input"><?php _e( 'کد SKU نمونه / مدل:', 'woo-snappshop-connector' ); ?></label>
                        <input
                            type="text"
                            id="wsc-discount-sku-input"
                            class="regular-text ltr"
                            value="<?php echo esc_attr( $initial_sku ); ?>"
                            placeholder="ARF-25-11"
                            autocomplete="off"
                        />
                    </div>
                    <button type="submit" id="wsc-discount-search-btn" class="button button-primary button-large">
                        <?php _e( '🔍 جستجوی متغیرهای اسنپ', 'woo-snappshop-connector' ); ?>
                    </button>
                    <button type="button" id="wsc-discount-show-active-btn" class="button button-large">
                        <?php _e( '🏷️ نمایش موارد دارای تخفیف', 'woo-snappshop-connector' ); ?>
                    </button>
                    <button type="button" id="wsc-discount-show-expired-btn" class="button button-large">
                        <?php printf( __( '⏳ تخفیف‌های منقضی‌شده (%s)', 'woo-snappshop-connector' ), '<span id="wsc-expired-discount-count">' . number_format_i18n( $expired_count ) . '</span>' ); ?>
                    </button>
                    <button type="button" id="wsc-discount-live-refresh-btn" class="button button-large" style="display:none; background:#e0f2fe; color:#0369a1; border-color:#bae6fd;">
                        <?php _e( '🔄 استعلام لایو از اسنپ', 'woo-snappshop-connector' ); ?>
                    </button>
                    <span id="wsc-discount-search-spinner" class="spinner" style="float:none; margin:0 6px;"></span>
                </form>
            </div>

            <!-- باکس اعمال گروهی (Bulk) -->
            <div class="wsc-card wsc-bulk-card" id="wsc-discount-bulk-card" style="display:none;">
                <div class="wsc-bulk-header">
                    <h3><?php _e( '⚡ تنظیم و اعمال گروهی تخفیف روی موارد انتخاب‌شده', 'woo-snappshop-connector' ); ?></h3>
                    <span id="wsc-selected-counter" class="wsc-selected-counter">0 مورد انتخاب شده</span>
                </div>

                <div class="wsc-bulk-grid">
                    <div class="wsc-bulk-field">
                        <label for="wsc-bulk-markup-percent"><?php _e( 'افزایش قیمت پایه (٪):', 'woo-snappshop-connector' ); ?></label>
                        <input type="number" id="wsc-bulk-markup-percent" class="ltr" min="0" max="500" step="0.5" value="0" placeholder="0" />
                    </div>

                    <div class="wsc-bulk-field">
                        <label for="wsc-bulk-price-mode"><?php _e( 'نحوه تعیین قیمت تخفیف:', 'woo-snappshop-connector' ); ?></label>
                        <select id="wsc-bulk-price-mode">
                            <option value="fixed"><?php _e( 'قیمت نهایی ثابت (تومان)', 'woo-snappshop-connector' ); ?></option>
                            <option value="percent"><?php _e( 'درصد تخفیف از قیمت پایه جدید (٪)', 'woo-snappshop-connector' ); ?></option>
                        </select>
                    </div>

                    <div class="wsc-bulk-field" id="wsc-bulk-fixed-price-wrap">
                        <label for="wsc-bulk-special-price"><?php _e( 'قیمت نهایی تخفیف (تومان):', 'woo-snappshop-connector' ); ?></label>
                        <input type="number" id="wsc-bulk-special-price" class="ltr" min="1" step="1" placeholder="<?php esc_attr_e( 'مثلاً 450000', 'woo-snappshop-connector' ); ?>" />
                    </div>

                    <div class="wsc-bulk-field" id="wsc-bulk-percent-wrap" style="display:none;">
                        <label for="wsc-bulk-discount-percent"><?php _e( 'درصد تخفیف (٪):', 'woo-snappshop-connector' ); ?></label>
                        <input type="number" id="wsc-bulk-discount-percent" class="ltr" min="1" max="99" step="0.5" placeholder="<?php esc_attr_e( 'مثلاً 15', 'woo-snappshop-connector' ); ?>" />
                    </div>

                    <div class="wsc-bulk-field">
                        <label for="wsc-bulk-stock-mode"><?php _e( 'موجودی در تخفیف:', 'woo-snappshop-connector' ); ?></label>
                        <select id="wsc-bulk-stock-mode">
                            <option value="default"><?php _e( 'پیش‌فرض (کل موجودی هر متغیر)', 'woo-snappshop-connector' ); ?></option>
                            <option value="custom"><?php _e( 'مقدار ثابت دلخواه', 'woo-snappshop-connector' ); ?></option>
                        </select>
                        <input type="number" id="wsc-bulk-special-stock" class="ltr" min="1" step="1" style="display:none; margin-top:6px;" placeholder="<?php esc_attr_e( 'تعداد موجودی در تخفیف', 'woo-snappshop-connector' ); ?>" />
                    </div>

                    <div class="wsc-bulk-field">
                        <label for="wsc-bulk-start-at"><?php _e( 'تاریخ شروع (میلادی):', 'woo-snappshop-connector' ); ?></label>
                        <input type="date" id="wsc-bulk-start-at" class="ltr wsc-date-input" value="<?php echo esc_attr( $today ); ?>" />
                        <span class="wsc-jalali-hint" id="wsc-bulk-start-jalali"></span>
                    </div>

                    <div class="wsc-bulk-field">
                        <label for="wsc-bulk-days"><?php _e( 'تعداد روز تخفیف:', 'woo-snappshop-connector' ); ?></label>
                        <input type="number" id="wsc-bulk-days" class="ltr" min="0" step="1" value="<?php echo esc_attr( $default_days ); ?>" />
                    </div>

                    <div class="wsc-bulk-field">
                        <label for="wsc-bulk-end-at"><?php _e( 'تاریخ پایان (میلادی):', 'woo-snappshop-connector' ); ?></label>
                        <input type="date" id="wsc-bulk-end-at" class="ltr wsc-date-input" value="<?php echo esc_attr( $default_end ); ?>" />
                        <span class="wsc-jalali-hint" id="wsc-bulk-end-jalali"></span>
                    </div>
                </div>

                <div class="wsc-bulk-actions">
                    <button type="button" id="wsc-bulk-fill-btn" class="button">
                        <?php _e( '⬇ پر کردن مقادیر بالا در ردیف‌های انتخاب‌شده', 'woo-snappshop-connector' ); ?>
                    </button>
                    <button type="button" id="wsc-bulk-apply-btn" class="button button-primary">
                        <?php _e( '✅ اعمال تخفیف روی انتخاب‌شده‌ها (ارسال به اسنپ)', 'woo-snappshop-connector' ); ?>
                    </button>
                    <button type="button" id="wsc-bulk-remove-btn" class="button wsc-btn-danger">
                        <?php _e( '🗑️ حذف تخفیف انتخاب‌شده‌ها', 'woo-snappshop-connector' ); ?>
                    </button>
                    <span id="wsc-bulk-action-spinner" class="spinner" style="float:none; margin:0 6px;"></span>
                </div>
            </div>

            <!-- جدول نتایج -->
            <div class="wsc-card" id="wsc-discount-results-card" style="display:none; padding:0; overflow-x:auto;">
                <table class="wp-list-table widefat fixed striped wsc-discount-table">
                    <thead>
                        <tr>
                            <th class="check-column" style="width:42px; text-align:center;">
                                <input type="checkbox" id="wsc-select-all-top" title="<?php esc_attr_e( 'انتخاب همه', 'woo-snappshop-connector' ); ?>" />
                            </th>
                            <th style="width:20%;"><?php _e( 'SKU / محصول در اسنپ', 'woo-snappshop-connector' ); ?></th>
                            <th style="width:18%;"><?php _e( 'قیمت پایه، افزایش (٪) و موجودی', 'woo-snappshop-connector' ); ?></th>
                            <th style="width:14%;"><?php _e( 'قیمت نهایی تخفیف (تومان)', 'woo-snappshop-connector' ); ?></th>
                            <th style="width:11%;"><?php _e( 'موجودی در تخفیف', 'woo-snappshop-connector' ); ?></th>
                            <th style="width:23%;"><?php _e( 'بازه زمانی (شروع / روز / پایان)', 'woo-snappshop-connector' ); ?></th>
                            <th style="width:14%;"><?php _e( 'وضعیت و عملیات', 'woo-snappshop-connector' ); ?></th>
                        </tr>
                    </thead>
                    <tbody id="wsc-discount-tbody"></tbody>
                    <tfoot>
                        <tr>
                            <th class="check-column" style="text-align:center;">
                                <input type="checkbox" id="wsc-select-all-bottom" title="<?php esc_attr_e( 'انتخاب همه', 'woo-snappshop-connector' ); ?>" />
                            </th>
                            <th><?php _e( 'SKU / محصول در اسنپ', 'woo-snappshop-connector' ); ?></th>
                            <th><?php _e( 'قیمت پایه، افزایش (٪) و موجودی', 'woo-snappshop-connector' ); ?></th>
                            <th><?php _e( 'قیمت نهایی تخفیف (تومان)', 'woo-snappshop-connector' ); ?></th>
                            <th><?php _e( 'موجودی در تخفیف', 'woo-snappshop-connector' ); ?></th>
                            <th><?php _e( 'بازه زمانی (شروع / روز / پایان)', 'woo-snappshop-connector' ); ?></th>
                            <th><?php _e( 'وضعیت و عملیات', 'woo-snappshop-connector' ); ?></th>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <!-- وضعیت خالی -->
            <div class="wsc-card" id="wsc-discount-empty-state" style="text-align:center; padding:36px 20px; color:#64748b;">
                <p style="font-size:15px; margin:0;">
                    <?php _e( 'برای شروع، یک کد SKU نمونه (مثلاً <code>ARF-25-11</code>) را در کادر بالا وارد کرده و جستجو کنید.', 'woo-snappshop-connector' ); ?>
                </p>
            </div>
            </div><!-- پایان تب اول -->

            <!-- ==================== تب دوم: بررسی تخفیف‌ها و قیمت‌های بیش از حد مجاز ==================== -->
            <div id="wsc-tab-review" class="wsc-tab-panel" style="<?php echo $initial_tab === 'review' ? '' : 'display:none;'; ?>">
                <div class="wsc-card">
                    <div class="wsc-review-toolbar">
                        <div class="wsc-review-filters">
                            <button type="button" class="button wsc-review-filter-btn button-primary" data-status="pending">
                                <?php _e( '⏳ نیازمند بررسی', 'woo-snappshop-connector' ); ?>
                                (<span id="wsc-review-pending-count"><?php echo number_format_i18n( $pending_count ); ?></span>)
                            </button>
                            <button type="button" class="button wsc-review-filter-btn" data-status="approved">
                                <?php _e( '✅ استثناهای تاییدشده', 'woo-snappshop-connector' ); ?>
                                (<span id="wsc-review-approved-count"><?php echo number_format_i18n( $approved_count ); ?></span>)
                            </button>
                            <label class="wsc-oos-toggle-label" style="display:inline-flex; align-items:center; gap:5px; margin-right:10px; cursor:pointer; font-size:13px;">
                                <input type="checkbox" id="wsc-review-include-oos" value="1" />
                                <span><?php _e( 'نمایش کالاهای کاملاً ناموجود (موجودی صفر)', 'woo-snappshop-connector' ); ?></span>
                                <span id="wsc-review-oos-badge" style="color:#64748b; font-size:12px;">(<?php printf( __( '%s مورد پنهان', 'woo-snappshop-connector' ), '<span id="wsc-review-oos-count">' . number_format_i18n( $pending_oos_count ) . '</span>' ); ?>)</span>
                            </label>
                        </div>

                        <div class="wsc-review-search-wrap">
                            <input type="text" id="wsc-review-search-input" class="regular-text ltr" placeholder="<?php esc_attr_e( 'جستجو بر اساس SKU یا نام محصول...', 'woo-snappshop-connector' ); ?>" />
                            <button type="button" id="wsc-review-refresh-btn" class="button">
                                <?php _e( '🔄 بروزرسانی لیست', 'woo-snappshop-connector' ); ?>
                            </button>
                            <a href="<?php echo esc_url( admin_url( 'admin.php?page=wsc-settings-page#max_discount_alert_percent' ) ); ?>" class="button">
                                <?php printf( __( '⚙️ تغییر حد مجاز (%s٪)', 'woo-snappshop-connector' ), esc_html( $threshold_percent ) ); ?>
                            </a>
                            <span id="wsc-review-spinner" class="spinner" style="float:none; margin:0 4px;"></span>
                        </div>
                    </div>

                    <p class="description" style="margin-top:10px;">
                        <?php _e( 'هر زمان در پنل اسنپ تغییری دادید، از داشبورد دکمه «شروع دریافت و ساخت نگاشت محصولات» را بزنید تا قیمت‌های جدید خوانده شوند. موارد دارای بیش از درصد مجاز افت قیمت در اینجا نمایش داده می‌شوند: با «اصلاح» تخفیف حذف و قیمت پایه اصلی ووکامرس در اسنپ بازگردانده می‌شود، و با «تایید استثنا» مورد از لیست هشدار خارج می‌شود.', 'woo-snappshop-connector' ); ?>
                    </p>

                    <div class="wsc-review-bulk-bar" id="wsc-review-bulk-bar" style="display:none;">
                        <span id="wsc-review-selected-counter" class="wsc-selected-counter">0 مورد انتخاب شده</span>
                        <button type="button" id="wsc-review-bulk-fix-btn" class="button wsc-btn-danger">
                            <?php _e( '🔧 اصلاح انتخاب‌شده‌ها (بازگشت به قیمت پایه)', 'woo-snappshop-connector' ); ?>
                        </button>
                        <button type="button" id="wsc-review-bulk-approve-btn" class="button button-primary">
                            <?php _e( '✅ تایید استثنای انتخاب‌شده‌ها', 'woo-snappshop-connector' ); ?>
                        </button>
                        <button type="button" id="wsc-review-bulk-revoke-btn" class="button" style="display:none;">
                            <?php _e( '↩️ لغو تایید استثنای انتخاب‌شده‌ها', 'woo-snappshop-connector' ); ?>
                        </button>
                    </div>
                </div>

                <div class="wsc-card" id="wsc-review-results-card" style="display:none; padding:0; overflow-x:auto;">
                    <table class="wp-list-table widefat fixed striped wsc-discount-table" id="wsc-review-table">
                        <thead>
                            <tr>
                                <th class="check-column" style="width:42px; text-align:center;">
                                    <input type="checkbox" id="wsc-review-select-all-top" />
                                </th>
                                <th style="width:22%;"><?php _e( 'SKU / محصول در اسنپ و ووکامرس', 'woo-snappshop-connector' ); ?></th>
                                <th style="width:19%;"><?php _e( 'قیمت فروش ووکامرس / پایه مورد انتظار اسنپ', 'woo-snappshop-connector' ); ?></th>
                                <th style="width:24%;"><?php _e( 'قیمت و تخفیف فعلی در اسنپ', 'woo-snappshop-connector' ); ?></th>
                                <th style="width:14%;"><?php _e( 'میزان افت / تخفیف واقعی', 'woo-snappshop-connector' ); ?></th>
                                <th style="width:21%;"><?php _e( 'عملیات', 'woo-snappshop-connector' ); ?></th>
                            </tr>
                        </thead>
                        <tbody id="wsc-review-tbody"></tbody>
                    </table>
                </div>

                <div class="wsc-card" id="wsc-review-empty-state" style="display:none; text-align:center; padding:36px 20px; color:#64748b;">
                    <p style="font-size:15px; margin:0;"></p>
                </div>
            </div><!-- پایان تب دوم -->

            <!-- ==================== تب سوم: رصد بای باکس رقبا و کف سود ==================== -->
            <div id="wsc-tab-buybox" class="wsc-tab-panel" style="<?php echo $initial_tab === 'buybox' ? '' : 'display:none;'; ?>">
                <?php if ( class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'buybox_monitor' ) ) : ?>
                    <?php echo WSC_License_Manager::get_locked_notice_html( 'buybox_monitor' ); ?>
                <?php else : ?>
                <div class="wsc-bb-kpi-grid" id="wsc-bb-stats-strip">
                    <div class="wsc-bb-kpi-card">
                        <span class="wsc-bb-kpi-label"><?php _e( 'کل رصدشده', 'woo-snappshop-connector' ); ?></span>
                        <strong class="wsc-bb-kpi-val" id="wsc-bb-stat-scanned">-</strong>
                    </div>
                    <div class="wsc-bb-kpi-card is-win">
                        <span class="wsc-bb-kpi-label"><?php _e( 'برنده بای باکس ✅', 'woo-snappshop-connector' ); ?></span>
                        <strong class="wsc-bb-kpi-val" id="wsc-bb-stat-winners">-</strong>
                    </div>
                    <div class="wsc-bb-kpi-card is-win">
                        <span class="wsc-bb-kpi-label"><?php _e( 'برنده در پنل دیگر ما 🏪', 'woo-snappshop-connector' ); ?></span>
                        <strong class="wsc-bb-kpi-val" id="wsc-bb-stat-self-won">-</strong>
                    </div>
                    <div class="wsc-bb-kpi-card is-prof">
                        <span class="wsc-bb-kpi-label"><?php _e( 'بازنده قابل رقابت ⚡', 'woo-snappshop-connector' ); ?></span>
                        <strong class="wsc-bb-kpi-val" id="wsc-bb-stat-losing-prof">-</strong>
                    </div>
                    <div class="wsc-bb-kpi-card is-loss">
                        <span class="wsc-bb-kpi-label"><?php _e( 'زیر کف سود / توقف 🛑', 'woo-snappshop-connector' ); ?></span>
                        <strong class="wsc-bb-kpi-val" id="wsc-bb-stat-losing-unprof">-</strong>
                    </div>
                    <div class="wsc-bb-kpi-card is-tied">
                        <span class="wsc-bb-kpi-label"><?php _e( 'هم‌قیمت با رقیب 🤝', 'woo-snappshop-connector' ); ?></span>
                        <strong class="wsc-bb-kpi-val" id="wsc-bb-stat-tied">-</strong>
                    </div>
                    <div class="wsc-bb-kpi-card is-bl">
                        <span class="wsc-bb-kpi-label"><?php _e( 'بلک‌لیست ⛔', 'woo-snappshop-connector' ); ?></span>
                        <strong class="wsc-bb-kpi-val" id="wsc-bb-stat-blacklist">-</strong>
                    </div>
                </div>

                <?php if ( class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'auto_reprice' ) ) : ?>
                    <div class="wsc-card" style="padding:10px 14px;">
                        <?php echo WSC_License_Manager::get_locked_notice_html( 'auto_reprice' ); ?>
                    </div>
                <?php else : ?>
                <div class="wsc-card" id="wsc-bb-auto-card" style="border-right:4px solid <?php echo $auto_reprice_enabled ? ( $auto_reprice_mode === 'live' ? '#16a34a' : '#d97706' ) : '#dc2626'; ?>;">
                    <div class="wsc-bb-scan-row" style="justify-content:space-between;">
                        <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                            <strong style="font-size:14px;"><?php _e( '🎛️ کنترل کاهش قیمت خودکار (پله‌ای ضدضرر):', 'woo-snappshop-connector' ); ?></strong>
                            <span id="wsc-bb-auto-status-badge" class="wsc-status-badge <?php echo $auto_reprice_enabled ? ( $auto_reprice_mode === 'live' ? 'wsc-status-active' : 'wsc-status-scheduled' ) : 'wsc-status-expired'; ?>" style="margin-bottom:0;">
                                <?php
                                if ( ! $auto_reprice_enabled ) {
                                    _e( '🔴 غیرفعال (حالت امن)', 'woo-snappshop-connector' );
                                } elseif ( $auto_reprice_mode === 'live' ) {
                                    _e( '🟢 فعال — حالت زنده (Live)', 'woo-snappshop-connector' );
                                } else {
                                    _e( '🟡 فعال — فقط شبیه‌سازی (Dry Run)', 'woo-snappshop-connector' );
                                }
                                ?>
                            </span>
                            <span id="wsc-bb-next-cron" style="font-size:12px; color:#64748b;"></span>
                        </div>
                        <a href="<?php echo esc_url( admin_url( 'admin.php?page=wsc-settings-page#enable_auto_reprice' ) ); ?>" class="button button-small">
                            <?php printf( __( '⚙️ پله: %s٪ | سقف تخفیف: %s٪ | سقف اجرا: %d', 'woo-snappshop-connector' ), esc_html( $max_step_pct ), esc_html( $max_disc_cap ), $reprice_batch_limit ); ?>
                        </a>
                    </div>

                    <div class="wsc-bb-scan-row" style="margin-top:12px; padding-top:10px; border-top:1px solid #e2e8f0;">
                        <label style="display:inline-flex; align-items:center; gap:6px; font-weight:600; font-size:13px; cursor:pointer;">
                            <input type="checkbox" id="wsc-bb-auto-enabled" value="1" <?php checked( $auto_reprice_enabled, true ); ?> />
                            <span><?php _e( 'فعال‌سازی رپرایس خودکار دوره‌ای', 'woo-snappshop-connector' ); ?></span>
                        </label>

                        <select id="wsc-bb-auto-mode" style="min-width:260px;">
                            <option value="dry_run" <?php selected( $auto_reprice_mode, 'dry_run' ); ?>><?php _e( '🟡 حالت شبیه‌سازی (فقط گزارش - بدون تغییر قیمت)', 'woo-snappshop-connector' ); ?></option>
                            <option value="live" <?php selected( $auto_reprice_mode, 'live' ); ?>><?php _e( '🟢 حالت زنده (ارسال واقعی تخفیف به اسنپ)', 'woo-snappshop-connector' ); ?></option>
                        </select>

                        <button type="button" id="wsc-bb-save-auto-btn" class="button button-secondary">
                            <?php _e( '💾 ذخیره وضعیت خودکار', 'woo-snappshop-connector' ); ?>
                        </button>

                        <button type="button" id="wsc-bb-dry-run-btn" class="button">
                            <?php _e( '🔍 پیش‌نمایش شبیه‌سازی (بدون تغییر قیمت)', 'woo-snappshop-connector' ); ?>
                        </button>

                        <button type="button" id="wsc-bb-live-run-btn" class="button button-primary" <?php echo ( $auto_reprice_enabled && $auto_reprice_mode === 'live' ) ? '' : 'disabled'; ?>>
                            <?php _e( '⚡ اجرای یک نوبت خودکار اکنون (Live)', 'woo-snappshop-connector' ); ?>
                        </button>
                        <span id="wsc-bb-auto-spinner" class="spinner" style="float:none; margin:0 4px;"></span>
                    </div>

                    <div id="wsc-bb-reprice-report-box" style="display:none; margin-top:12px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:10px;">
                        <div id="wsc-bb-reprice-report-summary" style="font-size:12px; font-weight:600; color:#1e293b; margin-bottom:8px;"></div>
                        <div style="max-height:240px; overflow:auto;">
                            <table class="wp-list-table widefat fixed striped" style="font-size:12px;">
                                <thead>
                                    <tr>
                                        <th>SKU</th>
                                        <th><?php _e( 'فعلی اسنپ', 'woo-snappshop-connector' ); ?></th>
                                        <th><?php _e( 'بای باکس', 'woo-snappshop-connector' ); ?></th>
                                        <th><?php _e( 'کف سخت', 'woo-snappshop-connector' ); ?></th>
                                        <th><?php _e( 'قیمت پله جدید', 'woo-snappshop-connector' ); ?></th>
                                        <th><?php _e( 'سود پس از پله', 'woo-snappshop-connector' ); ?></th>
                                        <th><?php _e( 'نوع / وضعیت', 'woo-snappshop-connector' ); ?></th>
                                    </tr>
                                </thead>
                                <tbody id="wsc-bb-reprice-report-tbody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <div class="wsc-card">
                    <div class="wsc-bb-scan-row">
                        <button type="button" id="wsc-bb-scan-btn" class="button button-primary button-large">
                            <?php _e( '🔄 رصد زنده بای باکس کل محصولات (۵۰تایی)', 'woo-snappshop-connector' ); ?>
                        </button>
                        <button type="button" id="wsc-bb-stop-btn" class="button wsc-btn-danger" style="display:none;">
                            <?php _e( '⏹ توقف رصد', 'woo-snappshop-connector' ); ?>
                        </button>
                        <a href="<?php echo esc_url( admin_url( 'admin.php?page=wsc-settings-page#min_net_profit_percent' ) ); ?>" id="wsc-bb-settings-pill-link" class="button">
                            <?php printf( __( '⚙️ حداقل سود: %s٪ | پله کاهش: %s تومان', 'woo-snappshop-connector' ), esc_html( $min_profit_pct ), esc_html( number_format_i18n( $undercut_step ) ) ); ?>
                        </a>
                        <span class="wsc-bb-last-scan" id="wsc-bb-last-scan"></span>
                    </div>

                    <div id="wsc-bb-scan-progress-wrap" style="display:none; margin-top:12px;">
                        <div class="wsc-bb-progress-track">
                            <div class="wsc-bb-progress-fill" id="wsc-bb-scan-bar" style="width:0%;"></div>
                        </div>
                        <div id="wsc-bb-scan-status" style="font-size:12px; color:#334155; margin-top:6px;"></div>
                    </div>

                    <div class="wsc-review-toolbar" style="margin-top:14px; padding-top:12px; border-top:1px solid #e2e8f0;">
                        <div class="wsc-review-filters">
                            <label for="wsc-bb-filter" style="font-weight:600; font-size:13px;"><?php _e( 'فیلتر وضعیت:', 'woo-snappshop-connector' ); ?></label>
                            <select id="wsc-bb-filter" style="min-width:250px;">
                                <option value="losing_profitable"><?php _e( '⚡ بازنده بای باکس (سودآور و قابل رقابت)', 'woo-snappshop-connector' ); ?></option>
                                <option value="losing_unprofitable"><?php _e( '🛑 بازنده زیر کف سود (توقف رقابت)', 'woo-snappshop-connector' ); ?></option>
                                <option value="losing_all"><?php _e( '📉 همه بازنده‌های بای باکس', 'woo-snappshop-connector' ); ?></option>
                                <option value="tied"><?php _e( '🤝 هم‌قیمت با رقیب', 'woo-snappshop-connector' ); ?></option>
                                <option value="winners"><?php _e( '✅ برنده‌های بای باکس', 'woo-snappshop-connector' ); ?></option>
                                <option value="self_won"><?php _e( '🏪 برنده در پنل دیگر خودمان', 'woo-snappshop-connector' ); ?></option>
                                <option value="blacklist"><?php _e( '⛔ بلک‌لیست / سقف قیمت', 'woo-snappshop-connector' ); ?></option>
                                <option value="all"><?php _e( '📋 همه موارد رصدشده', 'woo-snappshop-connector' ); ?></option>
                            </select>

                            <label style="display:inline-flex; align-items:center; gap:5px; margin-right:10px; cursor:pointer; font-size:13px;">
                                <input type="checkbox" id="wsc-bb-only-instock" value="1" checked />
                                <span><?php _e( 'فقط کالاهای دارای موجودی', 'woo-snappshop-connector' ); ?></span>
                            </label>
                        </div>

                        <div class="wsc-review-search-wrap">
                            <input type="text" id="wsc-bb-search-input" class="regular-text ltr" placeholder="<?php esc_attr_e( 'جستجو بر اساس SKU یا نام محصول...', 'woo-snappshop-connector' ); ?>" />
                            <button type="button" id="wsc-bb-refresh-btn" class="button">
                                <?php _e( '🔄 نمایش لیست', 'woo-snappshop-connector' ); ?>
                            </button>
                            <span id="wsc-bb-spinner" class="spinner" style="float:none; margin:0 4px;"></span>
                        </div>
                    </div>

                    <p class="description" style="margin-top:10px;">
                        <?php _e( 'کف سود ایمن بر اساس قیمت خرید (دیتابیس دافیر)، کارمزد انبار پژواک، کمیسیون و هزینه ارسال اسنپ و حداقل سود خالص تنظیمات محاسبه می‌شود. اسنپ روی یک مدل ممکن است پرچم برنده بای باکس را فقط روی یکی از سایزها بگذارد؛ سیستم هم‌گروهی‌های همان مدل را نیز لحاظ می‌کند.', 'woo-snappshop-connector' ); ?>
                    </p>
                </div>

                <details class="wsc-card" id="wsc-bb-profit-ladder-card" style="display:none; border-right:4px solid #2563eb;" open>
                    <summary style="cursor:pointer; font-weight:700; font-size:13px; color:#1e3a8a;">
                        <?php _e( '📊 جدول هوشمند تصمیم‌گیری: تعداد کالاهای قابل رقابت به ازای حداقل سود خالص', 'woo-snappshop-connector' ); ?>
                        <span style="font-weight:400; color:#64748b; margin-right:8px;"><?php _e( '(پله‌های پرش هوشمند + سطوح کلیدی)', 'woo-snappshop-connector' ); ?></span>
                    </summary>
                    <div style="margin-top:10px; overflow-x:auto;">
                        <table class="wp-list-table widefat fixed striped" style="font-size:12px;">
                            <thead>
                                <tr>
                                    <th style="width:28%;"><?php _e( 'حداقل سود خالص مجاز (٪)', 'woo-snappshop-connector' ); ?></th>
                                    <th style="width:22%;"><?php _e( 'تعداد کالاهای قابل رقابت', 'woo-snappshop-connector' ); ?></th>
                                    <th style="width:28%;"><?php _e( 'تغییر نسبت به تنظیم فعلی', 'woo-snappshop-connector' ); ?></th>
                                    <th style="width:22%;"><?php _e( 'اعمال سریع در تنظیمات', 'woo-snappshop-connector' ); ?></th>
                                </tr>
                            </thead>
                            <tbody id="wsc-bb-ladder-tbody"></tbody>
                        </table>
                    </div>
                </details>

                <div class="wsc-card" id="wsc-bb-results-card" style="display:none; padding:0; overflow-x:auto;">
                    <table class="wp-list-table widefat fixed striped wsc-discount-table" id="wsc-bb-table">
                        <thead>
                            <tr>
                                <th style="width:20%;"><?php _e( 'SKU / متغیر و موجودی', 'woo-snappshop-connector' ); ?></th>
                                <th style="width:17%;"><?php _e( 'قیمت فروش ما در اسنپ', 'woo-snappshop-connector' ); ?></th>
                                <th style="width:21%;"><?php _e( 'بای باکس و وضعیت رقابت', 'woo-snappshop-connector' ); ?></th>
                                <th style="width:20%;"><?php _e( 'قیمت خرید و کف سود ایمن', 'woo-snappshop-connector' ); ?></th>
                                <th style="width:22%;"><?php _e( 'پیشنهاد هوشمند و عملیات', 'woo-snappshop-connector' ); ?></th>
                            </tr>
                        </thead>
                        <tbody id="wsc-bb-tbody"></tbody>
                    </table>
                </div>

                <div class="wsc-card" id="wsc-bb-empty-state" style="display:none; text-align:center; padding:36px 20px; color:#64748b;">
                    <p style="font-size:15px; margin:0;"></p>
                </div>
                <?php endif; ?>
            </div><!-- پایان تب سوم -->

            <!-- نمایشگر آخرین Payload ارسالی به API اسنپ -->
            <details class="wsc-card" id="wsc-payload-debug-box" style="display:none; margin-top:15px;">
                <summary style="cursor:pointer; font-weight:600; color:#334155;">
                    <?php _e( '📦 مشاهده آخرین Payload ارسالی به API اسنپ شاپ (PATCH /vendors/{vendor_id}/products)', 'woo-snappshop-connector' ); ?>
                </summary>
                <pre id="wsc-payload-debug-json" class="ltr" style="background:#0f172a; color:#e2e8f0; padding:12px; border-radius:6px; overflow-x:auto; margin-top:10px; font-size:12px; line-height:1.6;"></pre>
            </details>
        </div>

        <style>
            .wsc-discounts-wrap .wsc-badge-pill {
                display: inline-block;
                background: #ecfdf5;
                color: #065f46;
                border: 1px solid #a7f3d0;
                padding: 3px 10px;
                border-radius: 999px;
                font-size: 12px;
                margin-right: 10px;
                vertical-align: middle;
            }
            .wsc-discounts-wrap .wsc-badge-pill--alert {
                background: #fef2f2;
                color: #991b1b;
                border-color: #fecaca;
            }
            .wsc-tab-count {
                display: inline-block;
                background: #dc2626;
                color: #fff;
                border-radius: 999px;
                padding: 0 7px;
                font-size: 11px;
                line-height: 18px;
                margin-right: 5px;
            }
            .wsc-review-callout {
                margin-top: 12px;
                padding: 10px 14px;
                background: #fffbeb;
                border: 1px solid #fde68a;
                border-right: 4px solid #d97706;
                border-radius: 6px;
                display: flex;
                justify-content: space-between;
                align-items: center;
                flex-wrap: wrap;
                gap: 8px;
            }
            .wsc-review-toolbar {
                display: flex;
                justify-content: space-between;
                align-items: center;
                flex-wrap: wrap;
                gap: 10px;
            }
            .wsc-review-filters, .wsc-review-search-wrap {
                display: flex;
                align-items: center;
                flex-wrap: wrap;
                gap: 8px;
            }
            .wsc-review-bulk-bar {
                margin-top: 12px;
                padding-top: 12px;
                border-top: 1px solid #f1f5f9;
                display: flex;
                align-items: center;
                flex-wrap: wrap;
                gap: 8px;
            }
            .wsc-drop-badge {
                display: inline-block;
                padding: 4px 10px;
                border-radius: 6px;
                background: #fee2e2;
                color: #991b1b;
                font-weight: 700;
                font-size: 13px;
            }
            .wsc-discounts-wrap .wsc-card {
                background: #fff;
                border: 1px solid #e2e8f0;
                border-radius: 8px;
                padding: 16px;
                margin-top: 15px;
                box-shadow: 0 1px 2px rgba(0,0,0,0.03);
            }
            .wsc-search-row {
                display: flex;
                flex-wrap: wrap;
                align-items: flex-end;
                gap: 10px;
            }
            .wsc-search-input-wrap {
                display: flex;
                flex-direction: column;
                gap: 5px;
                min-width: 280px;
            }
            .wsc-search-input-wrap label {
                font-weight: 600;
                color: #1e293b;
            }
            .wsc-search-input-wrap input {
                height: 36px;
                font-size: 14px;
            }
            .wsc-bulk-header {
                display: flex;
                justify-content: space-between;
                align-items: center;
                border-bottom: 1px solid #f1f5f9;
                padding-bottom: 10px;
                margin-bottom: 14px;
            }
            .wsc-bulk-header h3 {
                margin: 0;
                font-size: 15px;
                color: #0f172a;
            }
            .wsc-selected-counter {
                background: #eff6ff;
                color: #1d4ed8;
                border: 1px solid #bfdbfe;
                padding: 3px 10px;
                border-radius: 999px;
                font-weight: 600;
                font-size: 12px;
            }
            .wsc-bulk-grid {
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(175px, 1fr));
                gap: 12px;
                align-items: start;
            }
            .wsc-bulk-field {
                display: flex;
                flex-direction: column;
                gap: 5px;
            }
            .wsc-bulk-field label {
                font-weight: 600;
                font-size: 12px;
                color: #334155;
            }
            .wsc-bulk-field input,
            .wsc-bulk-field select {
                width: 100%;
                height: 34px;
            }
            .wsc-bulk-actions {
                margin-top: 14px;
                padding-top: 12px;
                border-top: 1px solid #f1f5f9;
                display: flex;
                flex-wrap: wrap;
                gap: 8px;
                align-items: center;
            }
            .wsc-jalali-hint {
                font-size: 11px;
                color: #0369a1;
                min-height: 16px;
            }
            .wsc-discount-table th {
                font-weight: 600 !important;
            }
            .wsc-discount-table td {
                vertical-align: top !important;
                padding: 10px 8px !important;
            }
            .wsc-sku-code {
                font-family: monospace;
                font-weight: 700;
                font-size: 13px;
                color: #0f172a;
                display: inline-block;
                background: #f1f5f9;
                padding: 2px 6px;
                border-radius: 4px;
                direction: ltr;
            }
            .wsc-snapp-id-code {
                font-family: monospace;
                font-size: 11px;
                color: #475569;
                direction: ltr;
            }
            .wsc-row-dates-grid {
                display: grid;
                grid-template-columns: 1fr 70px;
                gap: 6px;
                align-items: center;
            }
            .wsc-row-dates-grid .wsc-date-pair {
                grid-column: 1 / -1;
                display: flex;
                flex-direction: column;
                gap: 2px;
            }
            .wsc-row-dates-grid label {
                font-size: 11px;
                color: #475569;
                display: block;
                margin-bottom: 2px;
            }
            .wsc-row-dates-grid input {
                width: 100%;
                font-size: 12px;
                padding: 2px 5px;
                height: 30px;
            }
            .wsc-row-price-input, .wsc-row-stock-input, .wsc-row-special-price, .wsc-row-special-stock {
                width: 100%;
                height: 32px;
                font-size: 13px;
            }
            .wsc-markup-box {
                margin-top: 6px;
                padding: 6px;
                background: #f8fafc;
                border: 1px solid #e2e8f0;
                border-radius: 5px;
            }
            .wsc-markup-box label {
                display: block;
                font-size: 11px;
                font-weight: 600;
                color: #334155;
                margin-bottom: 3px;
            }
            .wsc-row-markup-percent {
                width: 100%;
                height: 28px;
                font-size: 12px;
            }
            .wsc-effective-price-line {
                margin-top: 4px;
                font-size: 11px;
                color: #1d4ed8;
                font-weight: 600;
            }
            .wsc-percent-badge {
                display: inline-block;
                margin-top: 4px;
                font-size: 11px;
                font-weight: 600;
                padding: 1px 6px;
                border-radius: 4px;
                background: #fef3c7;
                color: #92400e;
            }
            .wsc-status-badge {
                display: inline-block;
                font-size: 11px;
                font-weight: 600;
                padding: 2px 7px;
                border-radius: 4px;
                margin-bottom: 6px;
            }
            .wsc-status-active { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
            .wsc-status-scheduled { background: #e0f2fe; color: #075985; border: 1px solid #7dd3fc; }
            .wsc-status-expired { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
            .wsc-status-none { background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; }
            .wsc-row-actions {
                display: flex;
                flex-direction: column;
                gap: 5px;
            }
            .wsc-btn-danger {
                color: #b91c1c !important;
                border-color: #fca5a5 !important;
                background: #fef2f2 !important;
            }
            .wsc-btn-danger:hover {
                background: #fee2e2 !important;
            }
            .wsc-row-feedback {
                margin-top: 5px;
                font-size: 11px;
                line-height: 1.4;
            }
            .wsc-row-feedback.is-ok { color: #15803d; font-weight: 600; }
            .wsc-row-feedback.is-err { color: #b91c1c; font-weight: 600; }
            .wsc-fbs-tag {
                background: #fffbeb;
                color: #d97706;
                border: 1px solid #fde68a;
                font-size: 10px;
                font-weight: 600;
                padding: 1px 5px;
                border-radius: 4px;
                display: inline-block;
            }
            .wsc-bb-kpi-grid {
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
                gap: 10px;
                margin-bottom: 14px;
            }
            .wsc-bb-kpi-card {
                background: #fff;
                border: 1px solid #e2e8f0;
                border-radius: 8px;
                padding: 12px 14px;
                display: flex;
                flex-direction: column;
                gap: 4px;
            }
            .wsc-bb-kpi-card.is-win { border-right: 4px solid #16a34a; }
            .wsc-bb-kpi-card.is-prof { border-right: 4px solid #2563eb; }
            .wsc-bb-kpi-card.is-loss { border-right: 4px solid #dc2626; }
            .wsc-bb-kpi-card.is-tied { border-right: 4px solid #0d9488; }
            .wsc-bb-kpi-card.is-bl { border-right: 4px solid #475569; }
            .wsc-bb-kpi-label { font-size: 12px; color: #64748b; }
            .wsc-bb-kpi-val { font-size: 20px; color: #0f172a; }
            .wsc-bb-scan-row {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                gap: 10px;
            }
            .wsc-bb-last-scan {
                font-size: 12px;
                color: #64748b;
                margin-right: auto;
            }
            .wsc-bb-progress-track {
                width: 100%;
                height: 10px;
                background: #e2e8f0;
                border-radius: 999px;
                overflow: hidden;
            }
            .wsc-bb-progress-fill {
                height: 100%;
                background: linear-gradient(90deg, #2563eb, #0ea5e9);
                transition: width 0.25s ease;
            }
            @media screen and (max-width: 960px) {
                .wsc-bulk-grid {
                    grid-template-columns: 1fr 1fr;
                }
            }
        </style>
        <?php
    }
}
