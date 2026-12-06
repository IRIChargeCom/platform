<?php
/**
 * فایل: includes/admin/class-wsc-order-operations-page.php
 * صفحه مدیریت عملیات زنده سفارش‌ها (Express، FBM، Normal، Ship by Seller و Heavy)
 * مطابق با SnappShop Seller API v2.5.0 و متصل به قفل ماژولار WSC_License_Manager
 *
 * @package WooCommerce SnappShop Connector
 * @since 2.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_Order_Operations_Page {

    public function render_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( __( 'شما دسترسی کافی ندارید.', 'woo-snappshop-connector' ) );
        }

        echo '<div class="wrap">';
        echo '<h1 class="wp-heading-inline">' . esc_html__( 'مدیریت عملیات ارسال سفارش‌های اسنپ‌شاپ', 'woo-snappshop-connector' ) . '</h1> ';
        echo '<a href="' . esc_url( admin_url( 'admin.php?page=wsc-order-list' ) ) . '" class="page-title-action">' . esc_html__( 'بازگشت به لیست سفارشات همگام‌شده', 'woo-snappshop-connector' ) . '</a>';
        echo '<hr class="wp-header-end">';

        if ( class_exists( 'WSC_License_Manager' ) ) {
            if ( ! WSC_License_Manager::is_feature_enabled( 'order_sync' ) ) {
                echo WSC_License_Manager::get_locked_notice_html( 'order_sync' );
                echo '</div>';
                return;
            }
            if ( ! WSC_License_Manager::is_feature_enabled( 'order_operations' ) ) {
                echo WSC_License_Manager::get_locked_notice_html( 'order_operations' );
                echo '</div>';
                return;
            }
        }

        $v_repo      = class_exists( 'WSC_Vendor_Repository' ) ? new WSC_Vendor_Repository() : null;
        $vendors     = $v_repo ? $v_repo->get_all( true ) : array();
        $primary_vid = $v_repo ? (int) $v_repo->get_default_vendor_id() : 1;
        $mv_unlocked = ! class_exists( 'WSC_License_Manager' ) || WSC_License_Manager::is_feature_enabled( 'multi_vendor' );

        if ( ! $mv_unlocked && count( $vendors ) > 1 ) {
            $vendors = array_values( array_filter( $vendors, function( $v ) use ( $primary_vid ) {
                return (int) $v['id'] === $primary_vid;
            } ) );
        }

        $today = current_time( 'Y-m-d' );
        ?>
        <?php if ( ! $mv_unlocked ) : ?>
            <div class="notice notice-info" style="margin:12px 0;padding:8px 12px;">
                <p><?php _e( '🔒 ماژول چندپنلی در اشتراک فعلی غیرفعال است؛ عملیات سفارش‌ها فقط برای پنل اصلی فعال است.', 'woo-snappshop-connector' ); ?></p>
            </div>
        <?php endif; ?>

        <div class="wsc-op-toolbar" style="background:#fff; border:1px solid #cbd5e1; border-radius:6px; padding:12px 16px; margin:12px 0; display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
            <label for="wsc-op-vendor" style="font-weight:700;"><?php _e( 'پنل فروش:', 'woo-snappshop-connector' ); ?></label>
            <select id="wsc-op-vendor" style="min-width:220px;">
                <?php if ( empty( $vendors ) ) : ?>
                    <option value="1"><?php _e( 'پنل اصلی', 'woo-snappshop-connector' ); ?></option>
                <?php else : ?>
                    <?php foreach ( $vendors as $v ) : ?>
                        <option value="<?php echo (int) $v['id']; ?>" <?php selected( (int) $v['id'], $primary_vid ); ?>>
                            <?php echo esc_html( $v['label'] . ' (' . $v['vendor_code'] . ')' ); ?>
                        </option>
                    <?php endforeach; ?>
                <?php endif; ?>
            </select>
            <span id="wsc-op-global-status" style="font-weight:600;"></span>
        </div>

        <h2 class="nav-tab-wrapper" id="wsc-op-tabs">
            <a href="#express" class="nav-tab nav-tab-active" data-tab="express"><?php _e( '⚡ اکسپرس (Express)', 'woo-snappshop-connector' ); ?></a>
            <a href="#fbm" class="nav-tab" data-tab="fbm"><?php _e( '📦 FBM (لیبل‌گذاری)', 'woo-snappshop-connector' ); ?></a>
            <a href="#normal" class="nav-tab" data-tab="normal"><?php _e( '🏭 تعهدات عادی (Normal / RTS)', 'woo-snappshop-connector' ); ?></a>
            <a href="#ship_by_seller" class="nav-tab" data-tab="ship_by_seller"><?php _e( '🚚 ارسال فروشنده (Ship by Seller)', 'woo-snappshop-connector' ); ?></a>
            <a href="#ship_by_seller_heavy" class="nav-tab" data-tab="ship_by_seller_heavy"><?php _e( '🚛 کالای سنگین فروشنده', 'woo-snappshop-connector' ); ?></a>
        </h2>

        <!-- تب Express -->
        <div class="wsc-op-panel" id="wsc-panel-express" style="margin-top:14px;">
            <div class="wsc-op-filters" style="display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:12px;">
                <select id="wsc-exp-status">
                    <option value="pending"><?php _e( 'در انتظار تأیید (pending)', 'woo-snappshop-connector' ); ?></option>
                    <option value="approved"><?php _e( 'تأیید شده (approved)', 'woo-snappshop-connector' ); ?></option>
                    <option value="delivered"><?php _e( 'تحویل شده (delivered)', 'woo-snappshop-connector' ); ?></option>
                    <option value="nfc"><?php _e( 'عدم تأمین (nfc)', 'woo-snappshop-connector' ); ?></option>
                    <option value="auto_nfc"><?php _e( 'عدم تأمین خودکار (auto_nfc)', 'woo-snappshop-connector' ); ?></option>
                    <option value="canceled"><?php _e( 'لغو شده (canceled)', 'woo-snappshop-connector' ); ?></option>
                    <option value=""><?php _e( 'همه وضعیت‌ها', 'woo-snappshop-connector' ); ?></option>
                </select>
                <label><?php _e( 'تاریخ تحویل به پیک:', 'woo-snappshop-connector' ); ?>
                    <input type="date" id="wsc-exp-pickup" min="<?php echo esc_attr( $today ); ?>" />
                </label>
                <button type="button" class="button button-primary wsc-op-load-btn" data-tab="express"><?php _e( '🔄 بارگذاری لیست اکسپرس', 'woo-snappshop-connector' ); ?></button>
            </div>
            <div id="wsc-op-content-express"></div>
        </div>

        <!-- تب FBM -->
        <div class="wsc-op-panel" id="wsc-panel-fbm" style="display:none; margin-top:14px;">
            <div class="wsc-op-filters" style="display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:12px;">
                <select id="wsc-fbm-status">
                    <option value="pending"><?php _e( 'در انتظار تأیید (pending)', 'woo-snappshop-connector' ); ?></option>
                    <option value="approved"><?php _e( 'تأیید شده (approved)', 'woo-snappshop-connector' ); ?></option>
                    <option value="delivered"><?php _e( 'تحویل شده (delivered)', 'woo-snappshop-connector' ); ?></option>
                    <option value="nfc"><?php _e( 'عدم تأمین (nfc)', 'woo-snappshop-connector' ); ?></option>
                    <option value="auto_nfc"><?php _e( 'عدم تأمین خودکار (auto_nfc)', 'woo-snappshop-connector' ); ?></option>
                    <option value="canceled"><?php _e( 'لغو شده (canceled)', 'woo-snappshop-connector' ); ?></option>
                    <option value=""><?php _e( 'همه وضعیت‌ها', 'woo-snappshop-connector' ); ?></option>
                </select>
                <label><?php _e( 'تاریخ پیک:', 'woo-snappshop-connector' ); ?>
                    <input type="date" id="wsc-fbm-pickup" min="<?php echo esc_attr( $today ); ?>" />
                </label>
                <button type="button" class="button button-primary wsc-op-load-btn" data-tab="fbm"><?php _e( '🔄 بارگذاری لیست FBM', 'woo-snappshop-connector' ); ?></button>
            </div>
            <div id="wsc-op-content-fbm"></div>
        </div>

        <!-- تب Normal -->
        <div class="wsc-op-panel" id="wsc-panel-normal" style="display:none; margin-top:14px;">
            <div class="wsc-op-filters" style="display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:12px;">
                <label><?php _e( 'تاریخ تحویل (pickup_time):', 'woo-snappshop-connector' ); ?>
                    <input type="date" id="wsc-norm-pickup" value="<?php echo esc_attr( $today ); ?>" min="<?php echo esc_attr( $today ); ?>" />
                </label>
                <input type="text" id="wsc-norm-query" placeholder="<?php esc_attr_e( 'جستجو (حداقل ۲ حرف)...', 'woo-snappshop-connector' ); ?>" />
                <button type="button" class="button button-primary wsc-op-load-btn" data-tab="normal"><?php _e( '🔄 بارگذاری تعهدات عادی', 'woo-snappshop-connector' ); ?></button>
            </div>
            <div id="wsc-norm-rts-bar" style="background:#f8fafc; border:1px solid #cbd5e1; border-radius:6px; padding:12px 14px; margin-bottom:12px; display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
                <button type="button" id="wsc-norm-check-rts-btn" class="button"><?php _e( '🔍 بررسی وضعیت RTS', 'woo-snappshop-connector' ); ?></button>
                <span id="wsc-norm-rts-status" style="font-weight:600;"></span>
                <span style="border-right:1px solid #cbd5e1; height:20px;"></span>
                <label><?php _e( 'وسیله نقلیه:', 'woo-snappshop-connector' ); ?>
                    <select id="wsc-norm-vehicle">
                        <option value="motorcycle"><?php _e( 'موتورسیکلت (motorcycle)', 'woo-snappshop-connector' ); ?></option>
                        <option value="pickup_truck"><?php _e( 'وانت (pickup_truck)', 'woo-snappshop-connector' ); ?></option>
                    </select>
                </label>
                <button type="button" id="wsc-norm-rts-submit-btn" class="button button-secondary"><?php _e( '🚚 ثبت درخواست آماده ارسال (Ready to Ship)', 'woo-snappshop-connector' ); ?></button>
            </div>
            <div id="wsc-op-content-normal"></div>
        </div>

        <!-- تب Ship by Seller -->
        <div class="wsc-op-panel" id="wsc-panel-ship_by_seller" style="display:none; margin-top:14px;">
            <div class="wsc-op-filters" style="display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:12px;">
                <select id="wsc-sbs-status">
                    <option value="pending"><?php _e( 'در انتظار تأیید (pending)', 'woo-snappshop-connector' ); ?></option>
                    <option value="approved"><?php _e( 'تأیید شده (approved)', 'woo-snappshop-connector' ); ?></option>
                    <option value="ready_to_ship"><?php _e( 'آماده ارسال (ready_to_ship)', 'woo-snappshop-connector' ); ?></option>
                    <option value="delivered"><?php _e( 'تحویل شده (delivered)', 'woo-snappshop-connector' ); ?></option>
                    <option value="nfc"><?php _e( 'عدم تأمین (nfc)', 'woo-snappshop-connector' ); ?></option>
                    <option value="auto_nfc"><?php _e( 'عدم تأمین خودکار (auto_nfc)', 'woo-snappshop-connector' ); ?></option>
                    <option value="canceled"><?php _e( 'لغو شده (canceled)', 'woo-snappshop-connector' ); ?></option>
                    <option value=""><?php _e( 'همه وضعیت‌ها', 'woo-snappshop-connector' ); ?></option>
                </select>
                <select id="wsc-sbs-delivery-date">
                    <option value="all_days"><?php _e( 'همه روزها (all_days)', 'woo-snappshop-connector' ); ?></option>
                    <option value="other_days"><?php _e( 'سایر روزها (other_days)', 'woo-snappshop-connector' ); ?></option>
                    <option value="custom"><?php _e( 'تاریخ مشخص...', 'woo-snappshop-connector' ); ?></option>
                </select>
                <input type="date" id="wsc-sbs-custom-date" min="<?php echo esc_attr( $today ); ?>" style="display:none;" />
                <input type="text" id="wsc-sbs-query" placeholder="<?php esc_attr_e( 'جستجو شماره سفارش...', 'woo-snappshop-connector' ); ?>" />
                <button type="button" class="button button-primary wsc-op-load-btn" data-tab="ship_by_seller"><?php _e( '🔄 بارگذاری ارسال فروشنده', 'woo-snappshop-connector' ); ?></button>
            </div>
            <div id="wsc-op-content-ship_by_seller"></div>
        </div>

        <!-- تب Ship by Seller Heavy -->
        <div class="wsc-op-panel" id="wsc-panel-ship_by_seller_heavy" style="display:none; margin-top:14px;">
            <div class="wsc-op-filters" style="display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:12px;">
                <select id="wsc-sbsh-status">
                    <option value="pending"><?php _e( 'در انتظار تأیید (pending)', 'woo-snappshop-connector' ); ?></option>
                    <option value="approved"><?php _e( 'تأیید شده (approved)', 'woo-snappshop-connector' ); ?></option>
                    <option value="received"><?php _e( 'تحویل‌شده (received)', 'woo-snappshop-connector' ); ?></option>
                    <option value="delivered"><?php _e( 'ارسال شده (delivered)', 'woo-snappshop-connector' ); ?></option>
                    <option value="nfc"><?php _e( 'عدم تأمین (nfc)', 'woo-snappshop-connector' ); ?></option>
                    <option value="auto_nfc"><?php _e( 'عدم تأمین خودکار (auto_nfc)', 'woo-snappshop-connector' ); ?></option>
                    <option value="canceled"><?php _e( 'لغو شده (canceled)', 'woo-snappshop-connector' ); ?></option>
                    <option value=""><?php _e( 'همه وضعیت‌ها', 'woo-snappshop-connector' ); ?></option>
                </select>
                <label><?php _e( 'از تاریخ:', 'woo-snappshop-connector' ); ?> <input type="date" id="wsc-sbsh-start" /></label>
                <label><?php _e( 'تا تاریخ:', 'woo-snappshop-connector' ); ?> <input type="date" id="wsc-sbsh-end" /></label>
                <input type="text" id="wsc-sbsh-query" placeholder="<?php esc_attr_e( 'شماره سفارش...', 'woo-snappshop-connector' ); ?>" />
                <button type="button" class="button button-primary wsc-op-load-btn" data-tab="ship_by_seller_heavy"><?php _e( '🔄 بارگذاری کالای سنگین', 'woo-snappshop-connector' ); ?></button>
            </div>
            <div id="wsc-op-content-ship_by_seller_heavy"></div>
        </div>

        <!-- مودال عمومی عملیات (جزئیات، انتخاب زمان پیک، لیبل‌ها، کد POP، لغو/NFC با Reasons) -->
        <div id="wsc-op-modal" style="display:none; position:fixed; z-index:100000; inset:0; background:rgba(0,0,0,0.55); overflow:auto;">
            <div style="background:#fff; margin:5% auto; padding:22px 24px; border-radius:8px; width:90%; max-width:760px; direction:rtl; text-align:right; position:relative; box-shadow:0 12px 32px rgba(0,0,0,0.28);">
                <span id="wsc-op-modal-close" style="position:absolute; left:18px; top:12px; font-size:26px; cursor:pointer; color:#64748b;">&times;</span>
                <h2 id="wsc-op-modal-title" style="margin-top:0; border-bottom:1px solid #e2e8f0; padding-bottom:10px; font-size:17px;"></h2>
                <div id="wsc-op-modal-body"></div>
            </div>
        </div>
        </div>
        <?php
    }
}
