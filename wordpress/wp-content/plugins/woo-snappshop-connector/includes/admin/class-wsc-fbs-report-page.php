<?php
/**
 * فایل: includes/admin/class-wsc-fbs-report-page.php
 * صفحه گزارش و مدیریت کالاهای امانی در انبار اسنپ (FBS) با دکمه‌های واکنش سریع
 * 
 * @package WooCommerce SnappShop Connector
 * @since 2.1.5
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_FBS_Report_Page {

    /**
     * محاسبه مبلغ خالص خسارت قابل مطالبه از اسنپ طبق فرمول رسمی
     * 
     * فرمول: قیمت فروش منهای:
     * - ۱۵٪ کارمزد اسنپ
     * - ۱۰٪ مالیات بر ارزش افزوده کارمزد (۱.۵٪ قیمت)
     * - ۷٪ هزینه ارسال (با کف حداقل ۷۰,۰۰۰ تومان)
     * - ۱٪ هزینه زیرساخت
     *
     * @param float|int $selling_price قیمت فروش در اسنپ (تومان)
     * @return float مبلغ خالص قابل مطالبه
     */
    public static function calculate_snapp_claim_amount( $selling_price ) {
        $price = floatval( $selling_price );
        if ( $price <= 0 ) {
            return 0;
        }
        $comm_pct   = floatval( WSC_Settings::get( 'snapp_commission_percent', 15 ) ) / 100;
        $vat_pct    = floatval( WSC_Settings::get( 'snapp_vat_commission_percent', 10 ) ) / 100;
        $ship_pct   = floatval( WSC_Settings::get( 'snapp_shipping_percent', 7 ) ) / 100;
        $ship_floor = floatval( WSC_Settings::get( 'snapp_shipping_min_floor', 70000 ) );
        $infra_pct  = floatval( WSC_Settings::get( 'snapp_infrastructure_percent', 1 ) ) / 100;

        $commission     = $comm_pct * $price;
        $vat_commission = $vat_pct * $commission;
        $shipping       = max( $ship_floor, $ship_pct * $price );
        $infrastructure = $infra_pct * $price;

        $total_deductions = $commission + $vat_commission + $shipping + $infrastructure;
        $net_claim        = max( 0, $price - $total_deductions );

        return round( $net_claim );
    }

    /**
     * رندر صفحه گزارش و مدیریت کالاهای امانی
     */
    public function render_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'edit_shop_orders' ) ) {
            wp_die( __( 'شما دسترسی کافی ندارید.', 'woo-snappshop-connector' ) );
        }

        if ( class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'reports_accounting' ) ) {
            echo '<div class="wrap"><h1>' . __( 'گزارش انبار اسنپ (FBS)', 'woo-snappshop-connector' ) . '</h1>' . WSC_License_Manager::get_locked_notice_html( 'reports_accounting' ) . '</div>';
            return;
        }

        global $wpdb;
        $table_orders = $wpdb->prefix . 'wsc_snapp_orders';

        $v_repo     = class_exists( 'WSC_Vendor_Repository' ) ? new WSC_Vendor_Repository() : null;
        $vendors    = $v_repo ? $v_repo->get_all( false ) : array();
        $vendor_map = array();
        foreach ( $vendors as $v ) {
            $vendor_map[ (int) $v['id'] ] = $v;
        }
        $vendor_id = isset( $_GET['vendor_id'] ) ? (int) $_GET['vendor_id'] : 0;

        // ۱. دریافت تمامی سفارشات لغو شده یا مرجوع شده اسنپ که فاکتور ووکامرسی داشتند
        $v_sql = $vendor_id > 0 ? $wpdb->prepare( ' AND vendor_account_id = %d', $vendor_id ) : '';
        $cancelled_orders = $wpdb->get_results(
            "SELECT id, IFNULL(vendor_account_id, 1) AS vendor_account_id, order_number, local_status, order_date, cancel_date, return_confirmed_date, return_received_date, items_json, total_amount, is_damaged, claim_status, claim_ticket_no, claim_amount 
             FROM {$table_orders} 
             WHERE local_status IN ('cancelled', 'returned') AND wc_order_created = 1{$v_sql}
             ORDER BY order_date DESC"
        );

        // ۲. دریافت تمامی سفارشات ووکامرس که از انبار اسنپ فروخته شده‌اند (FBS)
        $fbs_sales_args = array(
            'limit' => -1,
            'meta_key' => '_snapp_fulfilled_by_warehouse',
            'meta_value' => 'yes',
            // وضعیت‌های سفارشات ووکامرس که از انبار اسنپ فروخته شده‌اند (شامل وضعیت‌های اختصاصی اسنپ)
            'status' => array( 'wc-processing', 'wc-completed', 'wc-on-hold', 'wc-pending', 'wc-snapp-pending', 'wc-snapp-shipped' ),
        );
        $fbs_sales_all = wc_get_orders( $fbs_sales_args );
        $fbs_sales     = array();
        foreach ( $fbs_sales_all as $wc_ord ) {
            $o_vid = (int) $wc_ord->get_meta( '_wsc_vendor_account_id' );
            if ( $o_vid <= 0 ) {
                $o_vid = 1;
            }
            if ( $vendor_id > 0 && $o_vid !== $vendor_id ) {
                continue;
            }
            $fbs_sales[] = $wc_ord;
        }

        // ۳. پردازش و محاسبه لایو موجودی امانی انبار اسنپ
        $inventory              = array();
        $local_by_vendor_sku    = array();
        $transactions           = array();

        // الف) پردازش کالاهای وارد شده به انبار اسنپ (لغو شده / مرجوع شده)
        foreach ( $cancelled_orders as $ord ) {
            $items = json_decode( $ord->items_json, true );
            if ( ! is_array( $items ) ) {
                continue;
            }

            $ord_vid = isset( $ord->vendor_account_id ) ? max( 1, (int) $ord->vendor_account_id ) : 1;
            $date = $ord->local_status === 'returned' ? $ord->return_confirmed_date : $ord->cancel_date;
            if ( empty( $date ) ) {
                $date = $ord->order_date;
            }

            $is_returned_to_store = ! empty( $ord->return_received_date );

            foreach ( $items as $item ) {
                $sku = isset( $item['sku'] ) ? trim( $item['sku'] ) : '';
                if ( empty( $sku ) && ! empty( $item['vendor_product_info_id'] ) ) {
                    $map_table = $wpdb->prefix . 'wsc_snappshop_mapping';
                    $sku = $wpdb->get_var( $wpdb->prepare( "SELECT wc_variation_sku FROM {$map_table} WHERE snapp_shop_id = %s", trim( $item['vendor_product_info_id'] ) ) );
                }
                if ( empty( $sku ) ) {
                    $sku = isset( $item['vendor_product_info_id'] ) ? 'SNAP-' . $item['vendor_product_info_id'] : 'unknown';
                }

                $qty = isset( $item['quantity'] ) ? intval( $item['quantity'] ) : 1;
                $item_price = isset( $item['final_price'] ) ? floatval( $item['final_price'] ) : ( $ord->total_amount > 0 ? $ord->total_amount : 0 );

                if ( ! isset( $inventory[ $sku ] ) ) {
                    $inventory[ $sku ] = array(
                        'sku'               => $sku,
                        'name'              => $this->get_product_name_by_sku( $sku ),
                        'incoming'          => 0,
                        'returned_to_store' => 0,
                        'sold'              => 0,
                        'current'           => 0,
                    );
                }

                $inventory[ $sku ]['incoming'] += $qty;

                if ( $is_returned_to_store ) {
                    $inventory[ $sku ]['returned_to_store'] += $qty;
                } else {
                    if ( ! isset( $local_by_vendor_sku[ $ord_vid ][ $sku ] ) ) {
                        $local_by_vendor_sku[ $ord_vid ][ $sku ] = 0;
                    }
                    $local_by_vendor_sku[ $ord_vid ][ $sku ] += $qty;
                }

                // محاسبه خودکار خالص خسارت
                $calculated_claim = self::calculate_snapp_claim_amount( $item_price );

                // ثبت تراکنش
                $transactions[] = array(
                    'order_id'          => $ord->id,
                    'vendor_account_id' => isset( $ord->vendor_account_id ) ? (int) $ord->vendor_account_id : 1,
                    'date'              => $date,
                    'sku'               => $sku,
                    'name'              => $inventory[ $sku ]['name'],
                    'type'              => 'incoming',
                    'type_label'        => $ord->local_status === 'returned' ? 'مرجوعی مشتری' : 'لغو سفارش',
                    'order_number'      => $ord->order_number,
                    'qty'               => $qty,
                    'item_price'        => $item_price,
                    'calculated_claim'  => $calculated_claim,
                    'status'            => $is_returned_to_store ? 'returned' : 'in_snapp',
                    'is_damaged'        => ! empty( $ord->is_damaged ),
                    'claim_status'      => $ord->claim_status,
                    'claim_ticket_no'   => $ord->claim_ticket_no,
                    'details'           => $is_returned_to_store ? sprintf( 'برگشت فیزیکی به مغازه در تاریخ %s', $ord->return_received_date ) : 'موجود در انبار اسنپ'
                );
            }
        }

        // ب) پردازش کالاهای فروخته شده از انبار اسنپ
        foreach ( $fbs_sales as $wc_order ) {
            $order_number = $wc_order->get_meta( '_snapp_order_number' );
            $o_vid        = max( 1, (int) $wc_order->get_meta( '_wsc_vendor_account_id' ) );
            $order_date = $wc_order->get_date_created() ? $wc_order->get_date_created()->date( 'Y-m-d H:i:s' ) : '';

            foreach ( $wc_order->get_items() as $item ) {
                $product = $item->get_product();
                $sku = $product ? $product->get_sku() : '';
                if ( empty( $sku ) ) {
                    continue;
                }

                $qty = $item->get_quantity();

                if ( ! isset( $inventory[ $sku ] ) ) {
                    $inventory[ $sku ] = array(
                        'sku'               => $sku,
                        'name'              => $product ? $product->get_name() : $item->get_name(),
                        'incoming'          => 0,
                        'returned_to_store' => 0,
                        'sold'              => 0,
                        'current'           => 0,
                    );
                }

                $inventory[ $sku ]['sold'] += $qty;
                if ( ! isset( $local_by_vendor_sku[ $o_vid ][ $sku ] ) ) {
                    $local_by_vendor_sku[ $o_vid ][ $sku ] = 0;
                }
                $local_by_vendor_sku[ $o_vid ][ $sku ] -= $qty;

                // ثبت تراکنش
                $transactions[] = array(
                    'order_id'          => 0,
                    'vendor_account_id' => $o_vid,
                    'date'              => $order_date,
                    'sku'               => $sku,
                    'name'              => $inventory[ $sku ]['name'],
                    'type'              => 'sold',
                    'type_label'        => 'فروش انبار اسنپ (FBS)',
                    'order_number'      => $order_number,
                    'qty'               => $qty,
                    'item_price'        => $item->get_total(),
                    'calculated_claim'  => 0,
                    'status'            => 'sold',
                    'is_damaged'        => false,
                    'claim_status'      => 'none',
                    'claim_ticket_no'   => '',
                    'details'           => 'کسر از کالاهای امانی اسنپ'
                );
            }
        }

        // ج) محاسبه موجودی نهایی انبار اسنپ و کل آمارها
        $total_incoming = 0;
        $total_returned = 0;
        $total_sold = 0;
        $total_remaining = 0;

        foreach ( $inventory as $sku => &$data ) {
            $data['current'] = $data['incoming'] - $data['returned_to_store'] - $data['sold'];
            
            $total_incoming += $data['incoming'];
            $total_returned += $data['returned_to_store'];
            $total_sold     += $data['sold'];
            $total_remaining += max( 0, $data['current'] );
        }
        unset( $data );

        // مرتب‌سازی تراکنش‌ها بر اساس تاریخ (جدیدترین به قدیمی‌ترین)
        usort( $transactions, function( $a, $b ) {
            return strtotime( $b['date'] ) - strtotime( $a['date'] );
        } );

        // د) واکشی لیست واقعی کالاهای انبار اسنپ به روایت API (warehouse_stock > 0)
        $mapping_repo       = new WSC_Mapping_Repository();
        $api_fbs_rows       = $mapping_repo->get_snapp_api_fbs_rows( $vendor_id );
        $last_api_scan_at   = $mapping_repo->get_warehouse_stock_last_scan_at( $vendor_id );
        $api_fbs_by_sku     = array();
        $api_fbs_total_qty  = 0;
        foreach ( $api_fbs_rows as $ar ) {
            $a_sku = trim( (string) $ar->wc_variation_sku );
            $a_qty = (int) $ar->snapp_warehouse_stock;
            $api_fbs_total_qty += $a_qty;
            if ( $a_sku !== '' && strpos( $a_sku, '__no_sku__' ) !== 0 ) {
                if ( ! isset( $api_fbs_by_sku[ $a_sku ] ) ) {
                    $api_fbs_by_sku[ $a_sku ] = 0;
                }
                $api_fbs_by_sku[ $a_sku ] += $a_qty;
            }
        }

        // لیست پنل‌های قابل اسکن با API
        $scan_vendors = array();
        $mv_ok        = ! class_exists( 'WSC_License_Manager' ) || WSC_License_Manager::is_feature_enabled( 'multi_vendor' );
        $prim_vid     = $v_repo ? (int) $v_repo->get_default_vendor_id() : 1;
        foreach ( $vendors as $v ) {
            $vid_i = (int) $v['id'];
            if ( empty( $v['is_active'] ) ) {
                continue;
            }
            if ( ! $mv_ok && $vid_i !== $prim_vid ) {
                continue;
            }
            if ( $vendor_id > 0 && $vid_i !== $vendor_id ) {
                continue;
            }
            $scan_vendors[] = array(
                'id'    => $vid_i,
                'label' => $v['label'] . ' (' . $v['vendor_code'] . ')',
            );
        }
        if ( empty( $scan_vendors ) ) {
            $scan_vendors[] = array(
                'id'    => $vendor_id > 0 ? $vendor_id : $prim_vid,
                'label' => __( 'پنل اصلی', 'woo-snappshop-connector' ),
            );
        }

        ?>
        <style>
            .wsc-fbs-wrap { font-family: Tahoma, Arial, sans-serif; margin-right: 15px; margin-top: 20px; }
            .wsc-fbs-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 25px; }
            .wsc-fbs-title { font-size: 24px; font-weight: bold; color: #23282d; margin: 0; }
            
            /* کارت‌های آمار */
            .wsc-stats-container { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 20px; margin-bottom: 30px; }
            .wsc-stat-card { background: #fff; border: 1px solid #e5e5e5; border-radius: 8px; padding: 20px; box-shadow: 0 1px 3px rgba(0,0,0,0.04); display: flex; align-items: center; justify-content: space-between; }
            .wsc-stat-info { display: flex; flex-direction: column; }
            .wsc-stat-title { font-size: 14px; color: #72777c; margin-bottom: 8px; }
            .wsc-stat-value { font-size: 28px; font-weight: bold; color: #32373c; }
            .wsc-stat-icon { font-size: 40px; color: #b4b9be; }
            .wsc-stat-card.remaining { border-right: 4px solid #ff9800; }
            .wsc-stat-card.incoming { border-right: 4px solid #2196f3; }
            .wsc-stat-card.returned { border-right: 4px solid #9c27b0; }
            .wsc-stat-card.sold { border-right: 4px solid #4caf50; }
            
            /* استایل جدول و دکمه‌ها */
            .wsc-card { background: #fff; border: 1px solid #e5e5e5; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.04); margin-bottom: 30px; }
            .wsc-card-header { padding: 15px 20px; border-bottom: 1px solid #eee; display: flex; justify-content: space-between; align-items: center; }
            .wsc-card-title { font-size: 16px; font-weight: bold; color: #23282d; margin: 0; }
            .wsc-card-body { padding: 20px; }
            
            .wsc-badge { padding: 4px 8px; border-radius: 4px; font-weight: bold; font-size: 11px; display: inline-block; }
            .wsc-badge.in-snapp { background-color: #ffe8cc; color: #d97706; }
            .wsc-badge.returned-store { background-color: #f3e8ff; color: #7c3aed; }
            .wsc-badge.sold-fbs { background-color: #dcfce7; color: #15803d; }
            .wsc-badge.damaged { background-color: #fee2e2; color: #b91c1c; }
            
            .wsc-text-right { text-align: right; }
            .wsc-text-center { text-align: center; }

            .wsc-action-btn-group { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; }
            .wsc-btn-quick-return { color: #047857 !important; border-color: #10b981 !important; font-weight: 600; font-size: 12px; }
            .wsc-btn-quick-return:hover { background: #ecfdf5 !important; }
            .wsc-btn-quick-claim { color: #b91c1c !important; border-color: #ef4444 !important; font-weight: 600; font-size: 12px; }
            .wsc-btn-quick-claim:hover { background: #fef2f2 !important; }
        </style>

        <div class="wrap wsc-fbs-wrap">
            <div class="wsc-fbs-header" style="flex-wrap:wrap; gap:12px;">
                <h1 class="wsc-fbs-title">📋 مدیریت و کاردکس کالاهای امانی در انبار اسنپ (FBS)</h1>
                <?php if ( ! empty( $vendors ) ) : ?>
                    <form method="get" style="display:flex; gap:8px; align-items:center;">
                        <input type="hidden" name="page" value="wsc-fbs-report" />
                        <label for="wsc_fbs_vendor_id" style="font-weight:600;"><?php _e( 'پنل فروش:', 'woo-snappshop-connector' ); ?></label>
                        <select name="vendor_id" id="wsc_fbs_vendor_id" onchange="this.form.submit();">
                            <option value="0"><?php _e( 'همه پنل‌ها', 'woo-snappshop-connector' ); ?></option>
                            <?php foreach ( $vendors as $v ) : ?>
                                <option value="<?php echo (int) $v['id']; ?>" <?php selected( $vendor_id, (int) $v['id'] ); ?>>
                                    <?php echo esc_html( $v['label'] . ' (' . $v['vendor_code'] . ')' ); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php submit_button( __( 'اعمال', 'woo-snappshop-connector' ), 'secondary', '', false ); ?>
                    </form>
                <?php endif; ?>
            </div>

            <!-- بخش آمار کلی -->
            <div class="wsc-stats-container">
                <div class="wsc-stat-card remaining">
                    <div class="wsc-stat-info">
                        <span class="wsc-stat-title">موجودی فعلی در انبار اسنپ</span>
                        <span class="wsc-stat-value"><?php echo number_format_i18n( $total_remaining ); ?></span>
                    </div>
                    <span class="dashicons dashicons-store wsc-stat-icon" style="color: #ff9800;"></span>
                </div>
                <div class="wsc-stat-card incoming">
                    <div class="wsc-stat-info">
                        <span class="wsc-stat-title">کل اقلام لغو/مرجوع شده به اسنپ</span>
                        <span class="wsc-stat-value"><?php echo number_format_i18n( $total_incoming ); ?></span>
                    </div>
                    <span class="dashicons dashicons-download wsc-stat-icon" style="color: #2196f3;"></span>
                </div>
                <div class="wsc-stat-card returned">
                    <div class="wsc-stat-info">
                        <span class="wsc-stat-title">برگشت داده شده به مغازه</span>
                        <span class="wsc-stat-value"><?php echo number_format_i18n( $total_returned ); ?></span>
                    </div>
                    <span class="dashicons dashicons-undo wsc-stat-icon" style="color: #9c27b0;"></span>
                </div>
                <div class="wsc-stat-card sold">
                    <div class="wsc-stat-info">
                        <span class="wsc-stat-title">فروخته شده از انبار اسنپ</span>
                        <span class="wsc-stat-value"><?php echo number_format_i18n( $total_sold ); ?></span>
                    </div>
                    <span class="dashicons dashicons-cart wsc-stat-icon" style="color: #4caf50;"></span>
                </div>
            </div>

            <!-- بخش کالاهای امانی واقعی به روایت API اسنپ (warehouse_stock) -->
            <div class="wsc-card" style="border-right: 4px solid #0284c7;">
                <div class="wsc-card-header" style="flex-wrap:wrap; gap:10px;">
                    <div>
                        <h2 class="wsc-card-title">🏬 لیست کالاهای موجود در انبار اسنپ به روایت API (<code>warehouse_stock</code>)</h2>
                        <div style="font-size:12px; color:#64748b; margin-top:4px;">
                            این لیست مستقیماً از فیلد <code>warehouse_stock</code> در وب‌سرویس اسنپ‌شاپ خوانده می‌شود (بدون تغییر موجودی ووکامرس).
                            <?php if ( ! empty( $last_api_scan_at ) ) : ?>
                                &nbsp;|&nbsp; <strong>آخرین استعلام:</strong> <span dir="ltr"><?php echo esc_html( $last_api_scan_at ); ?></span>
                            <?php else : ?>
                                &nbsp;|&nbsp; <span style="color:#b45309;">هنوز استعلام لایو از API انجام نشده است.</span>
                            <?php endif; ?>
                            &nbsp;|&nbsp; <strong>تعداد ردیف:</strong> <?php echo number_format_i18n( count( $api_fbs_rows ) ); ?>
                            &nbsp;|&nbsp; <strong>جمع واحد در انبار اسنپ:</strong> <span style="color:#0369a1; font-weight:bold;"><?php echo number_format_i18n( $api_fbs_total_qty ); ?></span>
                        </div>
                    </div>
                    <div style="display:flex; align-items:center; gap:8px;">
                        <button type="button" id="wsc-scan-snapp-fbs-btn" class="button button-primary" style="background:#0284c7; border-color:#0369a1;">
                            🔍 استعلام لایو از API اسنپ (warehouse_stock)
                        </button>
                    </div>
                </div>
                <div class="wsc-card-body">
                    <div id="wsc-fbs-scan-progress" style="display:none; background:#f0f9ff; border:1px solid #bae6fd; border-radius:6px; padding:10px 14px; margin-bottom:15px; font-size:13px; color:#0c4a6e;">
                        <span class="spinner is-active" style="float:none; margin:0 0 0 8px;"></span>
                        <span id="wsc-fbs-scan-status-text">در حال دریافت اطلاعات از API اسنپ‌شاپ...</span>
                    </div>

                    <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center; background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:10px 12px; margin-bottom:15px;">
                        <strong style="font-size:12px;">🧪 تست تکی Live API (فقط خواندنی):</strong>
                        <select id="wsc-probe-vendor-id">
                            <?php foreach ( $scan_vendors as $sv ) : ?>
                                <option value="<?php echo (int) $sv['id']; ?>"><?php echo esc_html( $sv['label'] ); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="text" id="wsc-probe-vpi" class="ltr" placeholder="vendor_product_info_id یا Snapp ID" style="min-width:220px;" />
                        <button type="button" id="wsc-probe-single-btn" class="button"><?php _e( 'استعلام تکی (stock / warehouse_stock)', 'woo-snappshop-connector' ); ?></button>
                        <span id="wsc-probe-result" style="font-size:12px; font-weight:600; color:#334155;"></span>
                    </div>

                    <table class="wp-list-table widefat fixed striped">
                        <thead>
                            <tr>
                                <th style="width:110px;"><?php _e( 'پنل فروش', 'woo-snappshop-connector' ); ?></th>
                                <th style="width:130px;"><?php _e( 'SKU', 'woo-snappshop-connector' ); ?></th>
                                <th style="width:95px;"><?php _e( 'Snapp ID', 'woo-snappshop-connector' ); ?></th>
                                <th><?php _e( 'نام محصول', 'woo-snappshop-connector' ); ?></th>
                                <th class="wsc-text-center" style="width:115px; background:#f0f9ff;"><?php _e( 'انبار اسنپ (API)', 'woo-snappshop-connector' ); ?></th>
                                <th class="wsc-text-center" style="width:105px;"><?php _e( 'فروشنده در اسنپ (stock)', 'woo-snappshop-connector' ); ?></th>
                                <th class="wsc-text-center" style="width:105px;"><?php _e( 'کاردکس محلی', 'woo-snappshop-connector' ); ?></th>
                                <th class="wsc-text-center" style="width:90px;"><?php _e( 'ووکامرس', 'woo-snappshop-connector' ); ?></th>
                                <th style="width:170px;"><?php _e( 'وضعیت تطابق', 'woo-snappshop-connector' ); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ( empty( $api_fbs_rows ) ) : ?>
                                <tr>
                                    <td colspan="9" class="wsc-text-center">
                                        <?php if ( empty( $last_api_scan_at ) ) : ?>
                                            برای دریافت لیست واقعی کالاهای موجود در انبار اسنپ، روی دکمه <strong>«استعلام لایو از API اسنپ»</strong> کلیک کنید.
                                        <?php else : ?>
                                            طبق آخرین استعلام API، هیچ کالایی با <code>warehouse_stock &gt; 0</code> در انبار اسنپ یافت نشد.
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php else : ?>
                                <?php foreach ( $api_fbs_rows as $ar ) :
                                    $ar_vid       = (int) $ar->vendor_account_id;
                                    $ar_v         = isset( $vendor_map[ $ar_vid ] ) ? $vendor_map[ $ar_vid ] : null;
                                    $ar_sku       = (string) $ar->wc_variation_sku;
                                    $is_no_sku    = ( strpos( $ar_sku, '__no_sku__' ) === 0 );
                                    $sku_disp     = $is_no_sku ? '—' : $ar_sku;
                                    $local_qty    = ( ! $is_no_sku && isset( $local_by_vendor_sku[ $ar_vid ][ $ar_sku ] ) ) ? max( 0, (int) $local_by_vendor_sku[ $ar_vid ][ $ar_sku ] ) : 0;
                                    $wh_qty       = (int) $ar->snapp_warehouse_stock;
                                    $vendor_stock = (int) $ar->snapp_stock;
                                    $wc_qty       = ( $ar->wc_stock !== null && $ar->wc_stock !== '' ) ? (int) $ar->wc_stock : '—';
                                    $title_disp   = ! empty( $ar->wc_title ) ? $ar->wc_title : $ar->snapp_product_name;
                                    $edit_target  = ! empty( $ar->wc_parent_id ) ? (int) $ar->wc_parent_id : (int) $ar->wc_product_id;
                                    $edit_url     = $edit_target > 0 ? get_edit_post_link( $edit_target ) : '';
                                ?>
                                <tr>
                                    <td>
                                        <span style="display:inline-block; background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe; border-radius:4px; padding:2px 6px; font-size:11px; font-weight:600;">
                                            <?php echo $ar_v ? esc_html( $ar_v['label'] ) : '#' . $ar_vid; ?>
                                        </span>
                                    </td>
                                    <td><strong><?php echo esc_html( $sku_disp ); ?></strong></td>
                                    <td><code><?php echo esc_html( $ar->snapp_shop_id ); ?></code></td>
                                    <td>
                                        <?php if ( $edit_url ) : ?>
                                            <a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $title_disp ); ?></a>
                                        <?php else : ?>
                                            <?php echo esc_html( $title_disp ); ?>
                                        <?php endif; ?>
                                    </td>
                                    <td class="wsc-text-center" style="background:#f0f9ff;">
                                        <span style="background:#0284c7; color:#fff; padding:3px 9px; border-radius:10px; font-weight:bold; font-size:13px;">
                                            <?php echo number_format_i18n( $wh_qty ); ?>
                                        </span>
                                    </td>
                                    <td class="wsc-text-center"><?php echo number_format_i18n( $vendor_stock ); ?></td>
                                    <td class="wsc-text-center"><?php echo number_format_i18n( $local_qty ); ?></td>
                                    <td class="wsc-text-center"><?php echo is_numeric( $wc_qty ) ? number_format_i18n( $wc_qty ) : '—'; ?></td>
                                    <td>
                                        <?php if ( $local_qty === $wh_qty ) : ?>
                                            <span class="wsc-badge sold-fbs">✓ مطابق کاردکس</span>
                                        <?php elseif ( $local_qty === 0 ) : ?>
                                            <span class="wsc-badge in-snapp">در اسنپ هست (خارج از کاردکس)</span>
                                        <?php else : ?>
                                            <span class="wsc-badge damaged">اختلاف (اسنپ: <?php echo $wh_qty; ?> / کاردکس: <?php echo $local_qty; ?>)</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- جدول موجودی امانی بر اساس کالا -->
            <div class="wsc-card">
                <div class="wsc-card-header">
                    <h2 class="wsc-card-title">📦 لیست موجودی امانی کالاها در اسنپ (محاسبه کاردکس محلی)</h2>
                </div>
                <div class="wsc-card-body">
                    <table class="wp-list-table widefat fixed striped">
                        <thead>
                            <tr>
                                <th><?php _e( 'کد محصول (SKU)', 'woo-snappshop-connector' ); ?></th>
                                <th><?php _e( 'نام محصول', 'woo-snappshop-connector' ); ?></th>
                                <th class="wsc-text-center"><?php _e( 'کل وارد شده به اسنپ', 'woo-snappshop-connector' ); ?></th>
                                <th class="wsc-text-center"><?php _e( 'برگشتی به مغازه', 'woo-snappshop-connector' ); ?></th>
                                <th class="wsc-text-center"><?php _e( 'فروخته شده از اسنپ', 'woo-snappshop-connector' ); ?></th>
                                <th class="wsc-text-center" style="background-color: #fafafa; font-weight: bold;"><?php _e( 'موجودی کاردکس محلی', 'woo-snappshop-connector' ); ?></th>
                                <th class="wsc-text-center" style="background-color: #f0f9ff; font-weight: bold;"><?php _e( 'انبار اسنپ (API)', 'woo-snappshop-connector' ); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ( empty( $inventory ) ) : ?>
                                <tr>
                                    <td colspan="7" class="wsc-text-center"><?php _e( 'هیچ کالای امانی در کاردکس محلی یافت نشد.', 'woo-snappshop-connector' ); ?></td>
                                </tr>
                            <?php else : ?>
                                <?php foreach ( $inventory as $sku => $data ) :
                                    $api_wh_qty = isset( $api_fbs_by_sku[ $sku ] ) ? (int) $api_fbs_by_sku[ $sku ] : 0;
                                ?>
                                <tr>
                                    <td><strong><?php echo esc_html( $sku ); ?></strong></td>
                                    <td><?php echo esc_html( $data['name'] ); ?></td>
                                    <td class="wsc-text-center"><span class="badge" style="background:#e3f2fd; color:#0d47a1; padding:3px 8px; border-radius:10px;"><?php echo $data['incoming']; ?></span></td>
                                    <td class="wsc-text-center"><span class="badge" style="background:#f3e5f5; color:#4a148c; padding:3px 8px; border-radius:10px;"><?php echo $data['returned_to_store']; ?></span></td>
                                    <td class="wsc-text-center"><span class="badge" style="background:#e8f5e9; color:#1b5e20; padding:3px 8px; border-radius:10px;"><?php echo $data['sold']; ?></span></td>
                                    <td class="wsc-text-center" style="background-color: #fafafa; font-weight: bold;">
                                        <?php if ( $data['current'] > 0 ) : ?>
                                            <span style="color: #ff9800; font-size: 15px;"><?php echo $data['current']; ?> عدد</span>
                                        <?php else : ?>
                                            <span style="color: #999;">0</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="wsc-text-center" style="background-color: #f0f9ff; font-weight: bold;">
                                        <?php if ( empty( $last_api_scan_at ) ) : ?>
                                            <span style="color:#94a3b8; font-size:11px;">استعلام نشده</span>
                                        <?php elseif ( $api_wh_qty > 0 ) : ?>
                                            <span style="color:#0369a1; font-size:15px;"><?php echo $api_wh_qty; ?> عدد</span>
                                        <?php elseif ( $data['current'] > 0 ) : ?>
                                            <span style="color:#dc2626; font-size:12px;" title="کاردکس محلی می‌گوید در اسنپ موجود است، اما API اسنپ می‌گوید 0!">0 ⚠️</span>
                                        <?php else : ?>
                                            <span style="color:#999;">0</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- جدول تاریخچه تراکنش‌های انبار اسنپ با دکمه‌های واکنش سریع -->
            <div class="wsc-card">
                <div class="wsc-card-header">
                    <h2 class="wsc-card-title">📜 تاریخچه و ریز تراکنش‌های انبار اسنپ (با دکمه‌های واکنش سریع)</h2>
                </div>
                <div class="wsc-card-body">
                    <table class="wp-list-table widefat fixed striped">
                        <thead>
                            <tr>
                                <th style="width: 120px;"><?php _e( 'تاریخ رویداد', 'woo-snappshop-connector' ); ?></th>
                                <th style="width: 110px;"><?php _e( 'پنل فروش', 'woo-snappshop-connector' ); ?></th>
                                <th style="width: 130px;"><?php _e( 'کد محصول (SKU)', 'woo-snappshop-connector' ); ?></th>
                                <th><?php _e( 'نام محصول', 'woo-snappshop-connector' ); ?></th>
                                <th style="width: 130px;"><?php _e( 'شماره سفارش اسنپ', 'woo-snappshop-connector' ); ?></th>
                                <th class="wsc-text-center" style="width: 60px;"><?php _e( 'تعداد', 'woo-snappshop-connector' ); ?></th>
                                <th style="width: 140px;"><?php _e( 'وضعیت انبار', 'woo-snappshop-connector' ); ?></th>
                                <th style="width: 220px;"><?php _e( 'دکمه‌های واکنش سریع', 'woo-snappshop-connector' ); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ( empty( $transactions ) ) : ?>
                                <tr>
                                    <td colspan="8" class="wsc-text-center"><?php _e( 'هیچ تراکنشی یافت نشد.', 'woo-snappshop-connector' ); ?></td>
                                </tr>
                            <?php else : ?>
                                <?php foreach ( $transactions as $tx ) :
                                    $tx_vid = isset( $tx['vendor_account_id'] ) ? (int) $tx['vendor_account_id'] : 1;
                                    $tx_v   = isset( $vendor_map[ $tx_vid ] ) ? $vendor_map[ $tx_vid ] : null;
                                ?>
                                <tr>
                                    <td><?php echo esc_html( $tx['date'] ); ?></td>
                                    <td>
                                        <span style="display:inline-block; background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe; border-radius:4px; padding:2px 6px; font-size:11px; font-weight:600;">
                                            <?php echo $tx_v ? esc_html( $tx_v['label'] ) : '#' . $tx_vid; ?>
                                        </span>
                                    </td>
                                    <td><strong><?php echo esc_html( $tx['sku'] ); ?></strong></td>
                                    <td><?php echo esc_html( $tx['name'] ); ?></td>
                                    <td>
                                        <a href="<?php echo admin_url( 'admin.php?page=wsc-order-list&order_number=' . urlencode( $tx['order_number'] ) ); ?>">
                                            #<?php echo esc_html( $tx['order_number'] ); ?>
                                        </a>
                                    </td>
                                    <td class="wsc-text-center"><strong><?php echo $tx['qty']; ?></strong></td>
                                    <td>
                                        <?php if ( $tx['is_damaged'] ) : ?>
                                            <span class="wsc-badge damaged">کالای معیوب (خسارتی)</span>
                                        <?php elseif ( $tx['status'] === 'in_snapp' ) : ?>
                                            <span class="wsc-badge in-snapp">موجود در انبار اسنپ</span>
                                        <?php elseif ( $tx['status'] === 'returned' ) : ?>
                                            <span class="wsc-badge returned-store" title="<?php echo esc_attr( $tx['details'] ); ?>">برگشت به مغازه</span>
                                        <?php else : ?>
                                            <span class="wsc-badge sold-fbs">فروخته شده (صادر از اسنپ)</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ( $tx['status'] === 'in_snapp' && ! $tx['is_damaged'] ) : ?>
                                            <div class="wsc-action-btn-group">
                                                <!-- دکمه واکنش سریع: بازگشت کالای سالم به مغازه -->
                                                <button type="button" class="button button-small wsc-btn-quick-return" 
                                                    data-order-id="<?php echo $tx['order_id']; ?>"
                                                    title="ثبت عودت فیزیکی کالای سالم به مغازه (افزایش موجودی)">
                                                    ↩ برگشت سالم
                                                </button>

                                                <!-- دکمه واکنش سریع: اعلام خرابی و ادعای خسارت -->
                                                <button type="button" class="button button-small wsc-btn-quick-claim"
                                                    data-order-id="<?php echo $tx['order_id']; ?>"
                                                    data-ordernum="<?php echo esc_attr( $tx['order_number'] ); ?>"
                                                    data-price="<?php echo esc_attr( $tx['item_price'] ); ?>"
                                                    data-claim="<?php echo esc_attr( $tx['calculated_claim'] ); ?>"
                                                    data-sku="<?php echo esc_attr( $tx['sku'] ); ?>"
                                                    title="کالای مرجوعی خراب است؛ محاسبه و ثبت خسارت از اسنپ">
                                                    ⚠️ ثبت خسارت
                                                </button>
                                            </div>
                                        <?php elseif ( $tx['is_damaged'] ) : ?>
                                            <a href="<?php echo admin_url( 'admin.php?page=wsc-claims&s=' . urlencode( $tx['order_number'] ) ); ?>" class="button button-small" style="color:#2563eb;">
                                                مشاهده پرونده خسارت &larr;
                                            </a>
                                        <?php elseif ( $tx['status'] === 'returned' ) : ?>
                                            <span style="font-size:11px; color:#6b7280;">✓ تحویل مغازه شده</span>
                                        <?php else : ?>
                                            <span style="font-size:11px; color:#10b981;">✓ تسویه مستقیم اسنپ</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- مودال ثبت خسارت کالای معیوب با محاسبه خودکار فرمول -->
        <div id="wsc-fbs-claim-modal" style="display:none; position:fixed; z-index:99999; left:0; top:0; width:100%; height:100%; background:rgba(0,0,0,0.5);">
            <div style="background:#fff; width:90%; max-width:540px; margin:50px auto; padding:24px; border-radius:8px; box-shadow:0 4px 15px rgba(0,0,0,0.2);">
                <h3 style="margin-top:0; color:#b91c1c;">⚠️ ثبت اعلام خرابی و ادعای خسارت از اسنپ‌شاپ</h3>
                
                <div style="background:#fef2f2; border:1px solid #fecaca; border-radius:6px; padding:12px; margin-bottom:15px; font-size:12px; color:#991b1b; line-height:1.6;">
                    <strong>فرمول رسمی محاسبه خسارت:</strong> قیمت فروش منهای [۱۵٪ کارمزد + ۱.۵٪ مالیات کارمزد + ۷٪ ارسال (کف ۷۰هزار) + ۱٪ زیرساخت]
                </div>

                <form id="wsc-fbs-claim-form">
                    <input type="hidden" id="wsc-fbs-modal-order-id" name="order_id" value="" />
                    <?php wp_nonce_field( 'wsc_claim_nonce', 'wsc_claim_nonce_field' ); ?>

                    <div style="display:flex; gap:10px; margin-bottom:10px;">
                        <div style="flex:1;">
                            <label><strong>شماره سفارش اسنپ:</strong></label>
                            <input type="text" id="wsc-fbs-modal-ordernum" class="widefat" readonly style="background:#f0f0f1;" />
                        </div>
                        <div style="flex:1;">
                            <label><strong>قیمت فروش اسنپ (تومان):</strong></label>
                            <input type="number" id="wsc-fbs-modal-price" class="widefat" />
                        </div>
                    </div>

                    <p>
                        <label><strong>مبلغ خالص خسارت قابل مطالبه (تومان - خودکار):</strong></label><br>
                        <input type="number" id="wsc-fbs-modal-claim-amount" name="claim_amount" class="widefat" style="font-size:16px; font-weight:bold; color:#065f46; background:#ecfdf5; border-color:#10b981;" />
                    </p>

                    <p>
                        <label><strong>شماره تیکت پشتیبانی اسنپ:</strong></label><br>
                        <input type="text" id="wsc-fbs-modal-ticket" name="claim_ticket_no" class="widefat" placeholder="مثال: T-994820" />
                    </p>

                    <p>
                        <label><strong>شرح عیب و خرابی کالا:</strong></label><br>
                        <input type="text" id="wsc-fbs-modal-reason" name="damage_reason" class="widefat" placeholder="مثال: شکستگی پاشنه حین ارسال پیک اسنپ / پارگی رویه" />
                    </p>

                    <p>
                        <label><strong>وضعیت اولیه:</strong></label><br>
                        <select name="claim_status" class="widefat">
                            <option value="pending_snapp">در انتظار بررسی اسنپ</option>
                            <option value="needs_followup">نیاز به پیگیری مجدد</option>
                            <option value="returned_to_factory">مرجوع به کارخانه شد</option>
                        </select>
                    </p>

                    <p>
                        <label><strong>یادداشت و توضیحات پیگیری:</strong></label><br>
                        <textarea name="claim_notes" rows="2" class="widefat" placeholder="توضیحات تکمیلی اپراتور..."></textarea>
                    </p>

                    <div style="text-align:left; margin-top:20px;">
                        <button type="button" class="button wsc-close-fbs-modal">انصراف</button>
                        <button type="submit" class="button button-primary" id="wsc-save-fbs-claim-btn" style="background:#dc2626; border-color:#b91c1c;">ثبت پرونده خسارت</button>
                    </div>
                </form>
            </div>
        </div>

        <script>
        jQuery(document).ready(function($) {
            var scanVendors = <?php echo wp_json_encode( $scan_vendors ); ?>;
            var fbsNonce    = <?php echo wp_json_encode( wp_create_nonce( 'wsc_fbs_nonce' ) ); ?>;

            $('#wsc-scan-snapp-fbs-btn').on('click', function() {
                var $btn = $(this);
                var $box = $('#wsc-fbs-scan-progress');
                var $txt = $('#wsc-fbs-scan-status-text');

                if (!scanVendors || !scanVendors.length) {
                    alert('هیچ پنل فعالی برای استعلام یافت نشد.');
                    return;
                }

                $btn.prop('disabled', true);
                $box.show();

                var vendorIdx     = 0;
                var totalFbsItems = 0;
                var totalFbsUnits = 0;

                function scanNextPage(page, scanStartedAt) {
                    if (vendorIdx >= scanVendors.length) {
                        $txt.text('استعلام تکمیل شد! (' + totalFbsItems + ' ردیف / ' + totalFbsUnits + ' عدد در انبار اسنپ) — در حال بارگذاری مجدد...');
                        location.reload();
                        return;
                    }

                    var v = scanVendors[vendorIdx];
                    $txt.text('در حال استعلام پنل «' + v.label + '» — صفحه ' + page + '...');

                    $.post(ajaxurl, {
                        action: 'wsc_fbs_scan_page',
                        nonce: fbsNonce,
                        vendor_account_id: v.id,
                        page: page,
                        scan_started_at: scanStartedAt || ''
                    }, function(res) {
                        if (!res || !res.success) {
                            var msg = (res && res.data && res.data.message) ? res.data.message : 'خطا در ارتباط با API اسنپ‌شاپ';
                            alert('خطا در استعلام پنل «' + v.label + '»: ' + msg);
                            $btn.prop('disabled', false);
                            $box.hide();
                            return;
                        }

                        var d = res.data || {};
                        totalFbsItems += parseInt(d.fbs_items_count || 0, 10);
                        totalFbsUnits += parseInt(d.fbs_units_count || 0, 10);

                        var curPage    = parseInt(d.current_page || page, 10);
                        var totalPages = parseInt(d.total_pages || curPage, 10);
                        $txt.text('پنل «' + v.label + '» — صفحه ' + curPage + ' از ' + totalPages + ' (موارد امانی یافت‌شده تا الان: ' + totalFbsItems + ' ردیف / ' + totalFbsUnits + ' عدد)');

                        if (curPage < totalPages && parseInt(d.page_count || 0, 10) > 0) {
                            scanNextPage(curPage + 1, d.scan_started_at || scanStartedAt);
                        } else {
                            vendorIdx++;
                            scanNextPage(1, '');
                        }
                    }).fail(function() {
                        alert('خطا در برقراری ارتباط با سرور هنگام استعلام پنل «' + v.label + '».');
                        $btn.prop('disabled', false);
                        $box.hide();
                    });
                }

                scanNextPage(1, '');
            });

            // تست تکی Live API (فقط خواندنی) برای بررسی stock / warehouse_stock / active پیش از فعال‌سازی prefer_fbs_drain
            $('#wsc-probe-single-btn').on('click', function() {
                var $btn = $(this);
                var $out = $('#wsc-probe-result');
                var vpi  = $('#wsc-probe-vpi').val().trim();
                var vid  = $('#wsc-probe-vendor-id').val();
                if (!vpi) {
                    $out.css('color', '#b91c1c').text('لطفاً شناسه VPI یا Snapp ID را وارد کنید.');
                    return;
                }
                $btn.prop('disabled', true);
                $out.css('color', '#334155').text('در حال استعلام از API اسنپ...');
                $.post(ajaxurl, {
                    action: 'wsc_probe_single_product',
                    nonce: '<?php echo wp_create_nonce( "wsc_sync_nonce" ); ?>',
                    vendor_account_id: vid,
                    vendor_product_info_id: vpi
                }, function(res) {
                    if (res && res.success && res.data) {
                        var d = res.data;
                        $out.css('color', '#0369a1').text(
                            'SKU: ' + (d.sku || '-') +
                            ' | stock: ' + d.stock +
                            ' | warehouse_stock: ' + d.warehouse_stock +
                            ' | active: ' + (d.active === null ? '—' : (d.active ? 'true' : 'false'))
                        );
                    } else {
                        $out.css('color', '#b91c1c').text((res && res.data && res.data.message) ? res.data.message : 'خطا در استعلام');
                    }
                }).fail(function() {
                    $out.css('color', '#b91c1c').text('خطا در ارتباط با سرور');
                }).always(function() {
                    $btn.prop('disabled', false);
                });
            });

            var snappCommPct  = <?php echo json_encode( floatval( WSC_Settings::get( 'snapp_commission_percent', 15 ) ) / 100 ); ?>;
            var snappVatPct   = <?php echo json_encode( floatval( WSC_Settings::get( 'snapp_vat_commission_percent', 10 ) ) / 100 ); ?>;
            var snappShipPct  = <?php echo json_encode( floatval( WSC_Settings::get( 'snapp_shipping_percent', 7 ) ) / 100 ); ?>;
            var snappShipFlr  = <?php echo json_encode( floatval( WSC_Settings::get( 'snapp_shipping_min_floor', 70000 ) ) ); ?>;
            var snappInfraPct = <?php echo json_encode( floatval( WSC_Settings::get( 'snapp_infrastructure_percent', 1 ) ) / 100 ); ?>;

            // فرمول محاسبه خسارت در جاوااسکریپت با متغیرهای تنظیمات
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

            // باز کردن مودال ثبت خسارت
            $(document).on('click', '.wsc-btn-quick-claim', function() {
                var btn = $(this);
                var price = parseFloat(btn.data('price')) || 0;
                var claim = parseFloat(btn.data('claim')) || calculateNetClaim(price);

                $('#wsc-fbs-modal-order-id').val(btn.data('order-id'));
                $('#wsc-fbs-modal-ordernum').val(btn.data('ordernum'));
                $('#wsc-fbs-modal-price').val(price);
                $('#wsc-fbs-modal-claim-amount').val(claim);
                $('#wsc-fbs-modal-reason').val('خرابی در حین حمل / کالای معیوب');
                $('#wsc-fbs-claim-modal').fadeIn(200);
            });

            // بازنگری آنی مبلغ خسارت در صورت تغییر قیمت فروش
            $('#wsc-fbs-modal-price').on('input', function() {
                var p = $(this).val();
                $('#wsc-fbs-modal-claim-amount').val(calculateNetClaim(p));
            });

            // بستن مودال
            $('.wsc-close-fbs-modal').on('click', function() {
                $('#wsc-fbs-claim-modal').fadeOut(200);
            });

            // ارسال فرم ثبت خسارت
            $('#wsc-fbs-claim-form').on('submit', function(e) {
                e.preventDefault();
                var $btn = $('#wsc-save-fbs-claim-btn');
                $btn.prop('disabled', true).text('در حال ثبت...');

                var data = $(this).serialize() + '&action=wsc_save_order_claim';

                $.post(ajaxurl, data, function(res) {
                    if (res.success) {
                        alert('پرونده خسارت با موفقیت ثبت شد و در صفحه «پیگیری خسارت‌ها» قرار گرفت.');
                        location.reload();
                    } else {
                        alert(res.data && res.data.message ? res.data.message : 'خطا در ثبت پرونده');
                        $btn.prop('disabled', false).text('ثبت پرونده خسارت');
                    }
                }).fail(function() {
                    alert('خطا در ارتباط با سرور');
                    $btn.prop('disabled', false).text('ثبت پرونده خسارت');
                });
            });

            // دکمه واکنش سریع: برگشت سالم به مغازه
            $(document).on('click', '.wsc-btn-quick-return', function() {
                var btn = $(this);
                var orderId = btn.data('order-id');

                // محاسبه تاریخ امروز شمسی به صورت تقریبی یا ارسال تاریخ امروز میلادی
                var today = new Date().toISOString().slice(0, 10);
                var promptDate = prompt('لطفاً تاریخ بازگشت فیزیکی کالا به مغازه را وارد کنید (شمسی):', '1405-06-01');

                if (!promptDate) {
                    return;
                }

                btn.prop('disabled', true).text('...');

                $.post(ajaxurl, {
                    action: 'wsc_set_return_date',
                    order_id: orderId,
                    return_date: promptDate,
                    nonce: '<?php echo wp_create_nonce( "wsc_order_nonce" ); ?>'
                }, function(res) {
                    if (res.success) {
                        alert('بازگشت کالای سالم به مغازه ثبت شد و موجودی به فروشگاه بازگشت.');
                        location.reload();
                    } else {
                        alert(res.data && res.data.message ? res.data.message : 'خطا در ثبت تاریخ بازگشت');
                        btn.prop('disabled', false).text('↩ برگشت سالم');
                    }
                }).fail(function() {
                    alert('خطا در ارتباط با سرور');
                    btn.prop('disabled', false).text('↩ برگشت سالم');
                });
            });
        });
        </script>
        <?php
    }

    /**
     * پیدا کردن نام محصول بر اساس SKU
     */
    private function get_product_name_by_sku( $sku ) {
        if ( strpos( $sku, 'SNAP-' ) === 0 ) {
            return 'کالای اسنپ شاپ (شناسه: ' . substr( $sku, 5 ) . ')';
        }
        $product_id = wc_get_product_id_by_sku( $sku );
        if ( $product_id ) {
            $product = wc_get_product( $product_id );
            if ( $product ) {
                return $product->get_name();
            }
        }
        return $sku;
    }
}
