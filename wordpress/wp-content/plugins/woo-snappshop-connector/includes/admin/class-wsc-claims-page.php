<?php
/**
 * فایل: includes/admin/class-wsc-claims-page.php
 * صفحه مدیریت و پیگیری مطالبات و خسارت‌های کالاهای معیوب از اسنپ‌شاپ
 * 
 * @package WooCommerce SnappShop Connector
 * @since 2.1.5
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_Claims_Page {

    public function render_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'edit_shop_orders' ) ) {
            wp_die( __( 'شما دسترسی کافی برای مشاهده این صفحه ندارید.', 'woo-snappshop-connector' ) );
        }

        if ( class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'reports_accounting' ) ) {
            echo '<div class="wrap"><h1>' . __( 'مطالبات و خسارت‌های اسنپ شاپ', 'woo-snappshop-connector' ) . '</h1>' . WSC_License_Manager::get_locked_notice_html( 'reports_accounting' ) . '</div>';
            return;
        }

        global $wpdb;
        $table_name = $wpdb->prefix . 'wsc_snapp_orders';

        $v_repo     = class_exists( 'WSC_Vendor_Repository' ) ? new WSC_Vendor_Repository() : null;
        $vendors    = $v_repo ? $v_repo->get_all( false ) : array();
        $vendor_map = array();
        foreach ( $vendors as $v ) {
            $vendor_map[ (int) $v['id'] ] = $v;
        }

        // دریافت فیلترها
        $vendor_id     = isset( $_GET['vendor_id'] ) ? (int) $_GET['vendor_id'] : 0;
        $status_filter = isset( $_GET['claim_status'] ) ? sanitize_text_field( $_GET['claim_status'] ) : '';
        $search = isset( $_GET['s'] ) ? sanitize_text_field( trim( $_GET['s'] ) ) : '';
        $page = isset( $_GET['paged'] ) ? max( 1, intval( $_GET['paged'] ) ) : 1;
        $per_page = 20;
        $offset = ( $page - 1 ) * $per_page;

        // ساخت کوئری
        $where = " WHERE is_damaged = 1 ";
        $params = array();

        if ( $vendor_id > 0 ) {
            $where .= " AND vendor_account_id = %d ";
            $params[] = $vendor_id;
        }

        if ( ! empty( $status_filter ) ) {
            $where .= " AND claim_status = %s ";
            $params[] = $status_filter;
        }

        if ( ! empty( $search ) ) {
            $where .= " AND (order_number LIKE %s OR claim_ticket_no LIKE %s OR items_json LIKE %s OR damage_reason LIKE %s) ";
            $like = '%' . $wpdb->esc_like( $search ) . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        // شمارش کل
        $count_sql = "SELECT COUNT(*) FROM {$table_name} {$where}";
        $total_items = ! empty( $params ) ? (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : (int) $wpdb->get_var( $count_sql );

        // واکشی ردیف‌ها
        $query_sql = "SELECT * FROM {$table_name} {$where} ORDER BY updated_at DESC LIMIT %d OFFSET %d";
        $fetch_params = array_merge( $params, array( $per_page, $offset ) );
        $items = $wpdb->get_results( $wpdb->prepare( $query_sql, $fetch_params ) );

        // آمار کارت‌های بالای صفحه
        $stats_where = "WHERE is_damaged = 1";
        if ( $vendor_id > 0 ) {
            $stats_where .= $wpdb->prepare( " AND vendor_account_id = %d", $vendor_id );
        }
        $stats = $wpdb->get_row( "
            SELECT 
                COUNT(*) AS total_claims,
                SUM(CASE WHEN claim_status = 'pending_snapp' THEN 1 ELSE 0 END) AS pending_snapp_count,
                SUM(CASE WHEN claim_status = 'needs_followup' THEN 1 ELSE 0 END) AS needs_followup_count,
                SUM(CASE WHEN claim_status = 'settled' THEN 1 ELSE 0 END) AS settled_count,
                SUM(CASE WHEN claim_status = 'returned_to_factory' THEN 1 ELSE 0 END) AS factory_count,
                SUM(CASE WHEN claim_status IN ('pending_snapp', 'needs_followup') THEN claim_amount ELSE 0 END) AS pending_amount,
                SUM(CASE WHEN claim_status = 'settled' THEN claim_amount ELSE 0 END) AS settled_amount
            FROM {$table_name}
            {$stats_where}
        " );

        $total_claims       = (int) ( $stats->total_claims ?? 0 );
        $pending_snapp_cnt  = (int) ( $stats->pending_snapp_count ?? 0 );
        $needs_followup_cnt = (int) ( $stats->needs_followup_count ?? 0 );
        $settled_cnt        = (int) ( $stats->settled_count ?? 0 );
        $factory_cnt        = (int) ( $stats->factory_count ?? 0 );
        $pending_amount     = (float) ( $stats->pending_amount ?? 0 );
        $settled_amount     = (float) ( $stats->settled_amount ?? 0 );

        ?>
        <div class="wrap wsc-claims-wrap">
            <h1 class="wp-heading-inline">
                <?php _e( 'پیگیری خسارت‌ها و مطالبات اسنپ‌شاپ', 'woo-snappshop-connector' ); ?>
                <?php if ( $pending_snapp_cnt + $needs_followup_cnt > 0 ) : ?>
                    <span class="wsc-count-badge"><?php echo number_format_i18n( $pending_snapp_cnt + $needs_followup_cnt ); ?></span>
                <?php endif; ?>
            </h1>

            <p class="wsc-page-desc">
                <?php _e( 'مدیریت و پیگیری کالاهایی که در حین حمل یا توسط مشتری معیوب و غیرقابل فروش شده‌اند، پیگیری تیکت‌های خسارت اسنپ و مرجوعی به کارخانه.', 'woo-snappshop-connector' ); ?>
            </p>

            <!-- کارت‌های آمار و گزارش -->
            <div class="wsc-stats-row">
                <div class="wsc-stat-card wsc-stat-card--warning">
                    <span class="wsc-stat-number"><?php echo number_format_i18n( $pending_snapp_cnt ); ?></span>
                    <span class="wsc-stat-label"><?php _e( 'در انتظار بررسی اسنپ', 'woo-snappshop-connector' ); ?></span>
                </div>
                <div class="wsc-stat-card wsc-stat-card--danger">
                    <span class="wsc-stat-number"><?php echo number_format_i18n( $needs_followup_cnt ); ?></span>
                    <span class="wsc-stat-label"><?php _e( 'نیاز به پیگیری مجدد', 'woo-snappshop-connector' ); ?></span>
                </div>
                <div class="wsc-stat-card wsc-stat-card--success">
                    <span class="wsc-stat-number"><?php echo number_format_i18n( $settled_cnt ); ?></span>
                    <span class="wsc-stat-label"><?php _e( 'خسارت واریز شده (تسویه)', 'woo-snappshop-connector' ); ?></span>
                </div>
                <div class="wsc-stat-card wsc-stat-card--info">
                    <span class="wsc-stat-number"><?php echo number_format_i18n( $factory_cnt ); ?></span>
                    <span class="wsc-stat-label"><?php _e( 'مرجوع به کارخانه', 'woo-snappshop-connector' ); ?></span>
                </div>
                <div class="wsc-stat-card">
                    <span class="wsc-stat-number"><?php echo wc_price( $pending_amount ); ?></span>
                    <span class="wsc-stat-label"><?php _e( 'مبلغ مطالبات در جریان', 'woo-snappshop-connector' ); ?></span>
                </div>
            </div>

            <!-- فیلترها و جستجو -->
            <form method="get" class="wsc-filter-form">
                <input type="hidden" name="page" value="wsc-claims" />
                <div class="tablenav top" style="display: flex; justify-content: space-between; align-items: center; margin: 15px 0;">
                    <div class="alignleft actions">
                        <?php if ( ! empty( $vendors ) ) : ?>
                            <select name="vendor_id">
                                <option value="0"><?php _e( 'همه پنل‌ها', 'woo-snappshop-connector' ); ?></option>
                                <?php foreach ( $vendors as $v ) : ?>
                                    <option value="<?php echo (int) $v['id']; ?>" <?php selected( $vendor_id, (int) $v['id'] ); ?>>
                                        <?php echo esc_html( $v['label'] . ' (' . $v['vendor_code'] . ')' ); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        <?php endif; ?>
                        <select name="claim_status">
                            <option value=""><?php _e( 'همه وضعیت‌های خسارت', 'woo-snappshop-connector' ); ?></option>
                            <option value="pending_snapp" <?php selected( $status_filter, 'pending_snapp' ); ?>><?php _e( 'در انتظار بررسی اسنپ', 'woo-snappshop-connector' ); ?></option>
                            <option value="needs_followup" <?php selected( $status_filter, 'needs_followup' ); ?>><?php _e( 'نیاز به پیگیری مجدد', 'woo-snappshop-connector' ); ?></option>
                            <option value="settled" <?php selected( $status_filter, 'settled' ); ?>><?php _e( 'خسارت دریافت شد / تسویه', 'woo-snappshop-connector' ); ?></option>
                            <option value="returned_to_factory" <?php selected( $status_filter, 'returned_to_factory' ); ?>><?php _e( 'مرجوع به کارخانه شد', 'woo-snappshop-connector' ); ?></option>
                            <option value="rejected" <?php selected( $status_filter, 'rejected' ); ?>><?php _e( 'رد خسارت توسط اسنپ', 'woo-snappshop-connector' ); ?></option>
                        </select>
                        <input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php _e( 'جستجوی شماره سفارش، تیکت یا SKU...', 'woo-snappshop-connector' ); ?>" style="width:220px;" />
                        <?php submit_button( __( 'فیلتر و جستجو', 'woo-snappshop-connector' ), 'button', false, false ); ?>
                        <?php if ( $vendor_id > 0 || ! empty( $status_filter ) || ! empty( $search ) ) : ?>
                            <a href="<?php echo admin_url( 'admin.php?page=wsc-claims' ); ?>" class="button"><?php _e( 'پاکسازی فیلترها', 'woo-snappshop-connector' ); ?></a>
                        <?php endif; ?>
                    </div>
                </div>
            </form>

            <!-- جدول لیست پرونده‌ها -->
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th style="width: 110px;"><?php _e( 'شماره سفارش', 'woo-snappshop-connector' ); ?></th>
                        <th style="width: 100px;"><?php _e( 'پنل فروش', 'woo-snappshop-connector' ); ?></th>
                        <th style="width: 140px;"><?php _e( 'کالا و SKU', 'woo-snappshop-connector' ); ?></th>
                        <th><?php _e( 'علت خرابی / توضیحات', 'woo-snappshop-connector' ); ?></th>
                        <th style="width: 110px;"><?php _e( 'شماره تیکت اسنپ', 'woo-snappshop-connector' ); ?></th>
                        <th style="width: 100px;"><?php _e( 'مبلغ خسارت', 'woo-snappshop-connector' ); ?></th>
                        <th style="width: 130px;"><?php _e( 'وضعیت پرونده', 'woo-snappshop-connector' ); ?></th>
                        <th style="width: 180px;"><?php _e( 'اقدامات سریع', 'woo-snappshop-connector' ); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ( empty( $items ) ) : ?>
                        <tr>
                            <td colspan="8" style="text-align: center; padding: 25px;">
                                <?php _e( 'هیچ پرونده خسارت یا کالای معیوبی با این مشخصات یافت نشد.', 'woo-snappshop-connector' ); ?>
                            </td>
                        </tr>
                    <?php else : ?>
                        <?php foreach ( $items as $row ) : 
                            $items_arr = json_decode( $row->items_json, true );
                            $item_names = array();
                            if ( is_array( $items_arr ) ) {
                                foreach ( $items_arr as $itm ) {
                                    $s = isset( $itm['sku'] ) ? $itm['sku'] : ( $itm['vendor_product_info_id'] ?? '' );
                                    $item_names[] = $s;
                                }
                            }
                            $items_display = implode( ', ', $item_names );

                            $status_badge = '';
                            switch ( $row->claim_status ) {
                                case 'pending_snapp':
                                    $status_badge = '<span class="wsc-badge wsc-badge--warning">در انتظار اسنپ</span>';
                                    break;
                                case 'needs_followup':
                                    $status_badge = '<span class="wsc-badge wsc-badge--danger">نیاز به پیگیری مجدد</span>';
                                    break;
                                case 'settled':
                                    $status_badge = '<span class="wsc-badge wsc-badge--success">تسویه و واریز شد</span>';
                                    break;
                                case 'returned_to_factory':
                                    $status_badge = '<span class="wsc-badge wsc-badge--info">مرجوع به کارخانه</span>';
                                    break;
                                case 'rejected':
                                    $status_badge = '<span class="wsc-badge wsc-badge--muted">رد شده</span>';
                                    break;
                                default:
                                    $status_badge = '<span class="wsc-badge">ثبت اولیه</span>';
                                    break;
                            }
                        ?>
                        <?php
                            $row_vid = isset( $row->vendor_account_id ) ? (int) $row->vendor_account_id : 1;
                            $row_v   = isset( $vendor_map[ $row_vid ] ) ? $vendor_map[ $row_vid ] : null;
                        ?>
                        <tr id="wsc-claim-row-<?php echo $row->id; ?>">
                            <td>
                                <strong>#<?php echo esc_html( $row->order_number ); ?></strong><br>
                                <?php if ( $row->wc_order_id ) : ?>
                                    <a href="<?php echo get_edit_post_link( $row->wc_order_id ); ?>" target="_blank" style="font-size:12px;">ووکامرس #<?php echo $row->wc_order_id; ?></a>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span style="display:inline-block; background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe; border-radius:4px; padding:2px 6px; font-size:11px; font-weight:600;">
                                    <?php echo $row_v ? esc_html( $row_v['label'] ) : '#' . $row_vid; ?>
                                </span>
                            </td>
                            <td>
                                <code><?php echo esc_html( $items_display ); ?></code>
                            </td>
                            <td>
                                <strong><?php echo esc_html( $row->damage_reason ? $row->damage_reason : __( 'خرابی حین حمل / معیوب', 'woo-snappshop-connector' ) ); ?></strong>
                                <?php if ( ! empty( $row->claim_notes ) ) : ?>
                                    <p style="font-size: 12px; color: #555; margin: 4px 0 0 0;"><?php echo nl2br( esc_html( $row->claim_notes ) ); ?></p>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ( ! empty( $row->claim_ticket_no ) ) : ?>
                                    <code><?php echo esc_html( $row->claim_ticket_no ); ?></code>
                                <?php else : ?>
                                    <span style="color:#999;">-</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <strong><?php echo $row->claim_amount > 0 ? wc_price( $row->claim_amount ) : wc_price( $row->total_amount ); ?></strong>
                            </td>
                            <td>
                                <?php echo $status_badge; ?>
                            </td>
                            <td>
                                <div style="display:flex; flex-wrap:wrap; gap:4px;">
                                    <?php if ( $row->claim_status !== 'settled' ) : ?>
                                        <button type="button" class="button button-small wsc-btn-claim-action" data-id="<?php echo $row->id; ?>" data-status="settled" title="ثبت دریافت غرامت مالی از اسنپ" style="color:#065f46; border-color:#059669;">
                                            ✓ دریافت شد
                                        </button>
                                    <?php endif; ?>

                                    <?php if ( $row->claim_status !== 'returned_to_factory' ) : ?>
                                        <button type="button" class="button button-small wsc-btn-claim-action" data-id="<?php echo $row->id; ?>" data-status="returned_to_factory" title="ثبت عودت به کارخانه و سند مرجوعی خرید" style="color:#1e40af; border-color:#2563eb;">
                                            ↩ به کارخانه
                                        </button>
                                    <?php endif; ?>

                                    <?php if ( $row->claim_status !== 'needs_followup' ) : ?>
                                        <button type="button" class="button button-small wsc-btn-claim-action" data-id="<?php echo $row->id; ?>" data-status="needs_followup" title="علامت‌گذاری برای پیگیری مجدد از اسنپ" style="color:#b91c1c; border-color:#dc2626;">
                                            ! پیگیری
                                        </button>
                                    <?php endif; ?>

                                    <button type="button" class="button button-small wsc-open-claim-modal" 
                                        data-id="<?php echo $row->id; ?>" 
                                        data-ordernum="<?php echo esc_attr( $row->order_number ); ?>"
                                        data-ticket="<?php echo esc_attr( $row->claim_ticket_no ); ?>"
                                        data-amount="<?php echo esc_attr( $row->claim_amount > 0 ? $row->claim_amount : $row->total_amount ); ?>"
                                        data-reason="<?php echo esc_attr( $row->damage_reason ); ?>"
                                        data-status="<?php echo esc_attr( $row->claim_status ); ?>"
                                        data-notes="<?php echo esc_attr( $row->claim_notes ); ?>">
                                        ویرایش
                                    </button>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>

            <!-- صفحه‌بندی -->
            <div class="tablenav bottom">
                <div class="tablenav-pages">
                    <?php
                    echo paginate_links( array(
                        'total'    => ceil( $total_items / $per_page ),
                        'current'  => $page,
                        'format'   => '&paged=%#%',
                        'add_args' => array(
                            'vendor_id'    => $vendor_id > 0 ? $vendor_id : '',
                            'claim_status' => $status_filter,
                            's'            => $search,
                        )
                    ) );
                    ?>
                </div>
            </div>
        </div>

        <!-- مودال ویرایش پرونده خسارت -->
        <div id="wsc-claim-modal" style="display:none; position:fixed; z-index:99999; left:0; top:0; width:100%; height:100%; background:rgba(0,0,0,0.5);">
            <div style="background:#fff; width:90%; max-width:500px; margin:60px auto; padding:24px; border-radius:8px; box-shadow:0 4px 15px rgba(0,0,0,0.2);">
                <h3 style="margin-top:0;" id="wsc-claim-modal-title"><?php _e( 'ثبت و ویرایش پرونده خسارت اسنپ', 'woo-snappshop-connector' ); ?></h3>
                
                <?php
                $comm_p  = floatval( WSC_Settings::get( 'snapp_commission_percent', 15 ) );
                $vat_p   = floatval( WSC_Settings::get( 'snapp_vat_commission_percent', 10 ) );
                $ship_p  = floatval( WSC_Settings::get( 'snapp_shipping_percent', 7 ) );
                $ship_fl = floatval( WSC_Settings::get( 'snapp_shipping_min_floor', 70000 ) );
                $infra_p = floatval( WSC_Settings::get( 'snapp_infrastructure_percent', 1 ) );
                ?>
                <div style="background:#fef2f2; border:1px solid #fecaca; border-radius:6px; padding:10px; margin-bottom:15px; font-size:12px; color:#991b1b; line-height:1.6;">
                    <strong>فرمول رسمی محاسبه خسارت:</strong> قیمت فروش منهای [<?php echo $comm_p; ?>٪ کارمزد + <?php echo ($comm_p * $vat_p / 100); ?>٪ مالیات کارمزد + <?php echo $ship_p; ?>٪ ارسال (کف <?php echo number_format($ship_fl); ?> تومان) + <?php echo $infra_p; ?>٪ زیرساخت]
                </div>

                <form id="wsc-claim-form">
                    <input type="hidden" id="wsc-modal-claim-id" name="order_id" value="" />
                    <?php wp_nonce_field( 'wsc_claim_nonce', 'wsc_claim_nonce_field' ); ?>

                    <div style="display:flex; gap:10px; margin-bottom:10px;">
                        <div style="flex:1;">
                            <label><strong><?php _e( 'شماره سفارش اسنپ:', 'woo-snappshop-connector' ); ?></strong></label>
                            <input type="text" id="wsc-modal-ordernum" class="widefat" readonly style="background:#f0f0f1;" />
                        </div>
                        <div style="flex:1;">
                            <label><strong><?php _e( 'قیمت فروش اسنپ (تومان):', 'woo-snappshop-connector' ); ?></strong></label>
                            <input type="number" id="wsc-modal-base-price" class="widefat" placeholder="قیمت فروش" />
                        </div>
                    </div>

                    <p>
                        <label><strong><?php _e( 'مبلغ خالص خسارت مطالبه‌شده (تومان):', 'woo-snappshop-connector' ); ?></strong></label><br>
                        <input type="number" id="wsc-modal-amount" name="claim_amount" class="widefat" placeholder="مبلغ خسارت" style="font-size:16px; font-weight:bold; color:#065f46; background:#ecfdf5; border-color:#10b981;" />
                    </p>

                    <p>
                        <label><strong><?php _e( 'شماره تیکت پشتیبانی اسنپ:', 'woo-snappshop-connector' ); ?></strong></label><br>
                        <input type="text" id="wsc-modal-ticket" name="claim_ticket_no" class="regular-text" placeholder="مثال: T-849204" />
                    </p>

                    <p>
                        <label><strong><?php _e( 'دلیل خرابی / شرح عیب کالا:', 'woo-snappshop-connector' ); ?></strong></label><br>
                        <input type="text" id="wsc-modal-reason" name="damage_reason" class="regular-text" placeholder="مثال: پارگی زیره در حین حمل / زدگی چرم" />
                    </p>

                    <p>
                        <label><strong><?php _e( 'وضعیت مطالبه:', 'woo-snappshop-connector' ); ?></strong></label><br>
                        <select id="wsc-modal-status" name="claim_status" style="width:100%;">
                            <option value="pending_snapp"><?php _e( 'در انتظار بررسی اسنپ', 'woo-snappshop-connector' ); ?></option>
                            <option value="needs_followup"><?php _e( 'نیاز به پیگیری مجدد (پاسخ رد/ناقص اسنپ)', 'woo-snappshop-connector' ); ?></option>
                            <option value="settled"><?php _e( 'خسارت دریافت شد / تسویه کامل', 'woo-snappshop-connector' ); ?></option>
                            <option value="returned_to_factory"><?php _e( 'مرجوع به کارخانه شد (سند مرجوعی خرید)', 'woo-snappshop-connector' ); ?></option>
                            <option value="rejected"><?php _e( 'رد خسارت توسط اسنپ', 'woo-snappshop-connector' ); ?></option>
                        </select>
                    </p>

                    <p>
                        <label><strong><?php _e( 'یادداشت‌های پیگیری / سوابق پاسخ‌ها:', 'woo-snappshop-connector' ); ?></strong></label><br>
                        <textarea id="wsc-modal-notes" name="claim_notes" rows="3" style="width:100%;" placeholder="توضیحات پاسخ اپراتور اسنپ، تاریخ تماس و..."></textarea>
                    </p>

                    <div style="text-align:left; margin-top:20px;">
                        <button type="button" class="button wsc-close-claim-modal"><?php _e( 'انصراف', 'woo-snappshop-connector' ); ?></button>
                        <button type="submit" class="button button-primary" id="wsc-save-claim-btn"><?php _e( 'ذخیره پرونده', 'woo-snappshop-connector' ); ?></button>
                    </div>
                </form>
            </div>
        </div>

        <style>
            .wsc-claims-wrap { max-width: 1250px; }
            .wsc-count-badge { display: inline-flex; align-items: center; justify-content: center; min-width: 22px; height: 22px; padding: 0 6px; background: #dc2626; color: #fff; border-radius: 11px; font-size: 12px; font-weight: bold; }
            .wsc-stats-row { display: flex; gap: 12px; margin-bottom: 20px; flex-wrap: wrap; }
            .wsc-stat-card { display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 12px 18px; border-radius: 8px; min-width: 130px; background: #fff; border: 1px solid #ddd; }
            .wsc-stat-card--warning { border-color: #f59e0b; background: #fffbeb; }
            .wsc-stat-card--danger  { border-color: #ef4444; background: #fef2f2; }
            .wsc-stat-card--success { border-color: #10b981; background: #ecfdf5; }
            .wsc-stat-card--info    { border-color: #3b82f6; background: #eff6ff; }
            .wsc-stat-number { font-size: 22px; font-weight: 700; color: #1e293b; line-height: 1.2; }
            .wsc-stat-label  { font-size: 12px; color: #64748b; margin-top: 4px; }
            .wsc-badge { display: inline-block; padding: 3px 8px; border-radius: 10px; font-size: 11px; font-weight: 600; white-space: nowrap; }
            .wsc-badge--warning { background: #fef3c7; color: #92400e; border: 1px solid #f59e0b; }
            .wsc-badge--danger  { background: #fee2e2; color: #991b1b; border: 1px solid #ef4444; }
            .wsc-badge--success { background: #d1fae5; color: #065f46; border: 1px solid #10b981; }
            .wsc-badge--info    { background: #dbeafe; color: #1e40af; border: 1px solid #3b82f6; }
            .wsc-badge--muted   { background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; }
        </style>

        <script>
        jQuery(document).ready(function($) {
            var snappCommPct  = <?php echo json_encode( floatval( WSC_Settings::get( 'snapp_commission_percent', 15 ) ) / 100 ); ?>;
            var snappVatPct   = <?php echo json_encode( floatval( WSC_Settings::get( 'snapp_vat_commission_percent', 10 ) ) / 100 ); ?>;
            var snappShipPct  = <?php echo json_encode( floatval( WSC_Settings::get( 'snapp_shipping_percent', 7 ) ) / 100 ); ?>;
            var snappShipFlr  = <?php echo json_encode( floatval( WSC_Settings::get( 'snapp_shipping_min_floor', 70000 ) ) ); ?>;
            var snappInfraPct = <?php echo json_encode( floatval( WSC_Settings::get( 'snapp_infrastructure_percent', 1 ) ) / 100 ); ?>;

            // محاسبه خودکار مبلغ خالص خسارت با ضرایب تنظیمات
            function calculateNetClaim(price) {
                price = parseFloat(price) || 0;
                if (price <= 0) return 0;

                var commission = snappCommPct * price;
                var vatCommission = snappVatPct * commission;
                var shipping = Math.max(snappShipFlr, snappShipPct * price);
                var infrastructure = snappInfraPct * price;

                var totalDeductions = commission + vatCommission + shipping + infrastructure;
                var netClaim = Math.max(0, price - totalDeductions);
                return Math.round(netClaim);
            }

            // باز کردن مودال ویرایش
            $(document).on('click', '.wsc-open-claim-modal', function() {
                var btn = $(this);
                var amount = btn.data('amount') || '';
                $('#wsc-modal-claim-id').val(btn.data('id'));
                $('#wsc-modal-ordernum').val(btn.data('ordernum'));
                $('#wsc-modal-base-price').val(amount);
                $('#wsc-modal-ticket').val(btn.data('ticket'));
                $('#wsc-modal-amount').val(amount);
                $('#wsc-modal-reason').val(btn.data('reason'));
                $('#wsc-modal-status').val(btn.data('status') || 'pending_snapp');
                $('#wsc-modal-notes').val(btn.data('notes'));
                $('#wsc-claim-modal').fadeIn(200);
            });

            // محاسبه بلادرنگ مبلغ با تغییر قیمت فروش
            $('#wsc-modal-base-price').on('input', function() {
                var p = $(this).val();
                if (p > 0) {
                    $('#wsc-modal-amount').val(calculateNetClaim(p));
                }
            });

            // بستن مودال
            $('.wsc-close-claim-modal').on('click', function() {
                $('#wsc-claim-modal').fadeOut(200);
            });

            // ارسال فرم ویرایش
            $('#wsc-claim-form').on('submit', function(e) {
                e.preventDefault();
                var $btn = $('#wsc-save-claim-btn');
                $btn.prop('disabled', true).text('در حال ذخیره...');

                var data = $(this).serialize() + '&action=wsc_save_order_claim';

                $.post(ajaxurl, data, function(res) {
                    if (res.success) {
                        location.reload();
                    } else {
                        alert(res.data && res.data.message ? res.data.message : 'خطا در ذخیره پرونده');
                        $btn.prop('disabled', false).text('ذخیره پرونده');
                    }
                }).fail(function() {
                    alert('خطا در ارتباط با سرور');
                    $btn.prop('disabled', false).text('ذخیره پرونده');
                });
            });

            // دکمه‌های اقدام سریع
            $(document).on('click', '.wsc-btn-claim-action', function() {
                var $btn = $(this);
                var orderId = $btn.data('id');
                var newStatus = $btn.data('status');

                if (!confirm('آیا از تغییر وضعیت این پرونده اطمینان دارید؟')) {
                    return;
                }

                $btn.prop('disabled', true).text('...');

                $.post(ajaxurl, {
                    action: 'wsc_update_claim_status',
                    order_id: orderId,
                    claim_status: newStatus,
                    _ajax_nonce: '<?php echo wp_create_nonce( "wsc_claim_action_nonce" ); ?>'
                }, function(res) {
                    if (res.success) {
                        location.reload();
                    } else {
                        alert(res.data && res.data.message ? res.data.message : 'خطا در تغییر وضعیت');
                        $btn.prop('disabled', false);
                    }
                }).fail(function() {
                    alert('خطا در ارتباط با سرور');
                    $btn.prop('disabled', false);
                });
            });
        });
        </script>
        <?php
    }
}
