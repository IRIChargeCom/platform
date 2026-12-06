<?php
/**
 * فایل: includes/admin/class-wsc-store-settlement-page.php
 * صفحه حسابداری، تسویه حساب انبار پژواک (کارمزد ۱۴٪ از خرید) و گزارش سود و زیان سایر انبارها با فیلتر زمانی پیشرفته
 * 
 * @package WooCommerce SnappShop Connector
 * @since 2.1.5
 * @updated 2.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once WSC_PLUGIN_DIR . 'includes/class-wsc-fbs-helper.php';
require_once WSC_PLUGIN_DIR . 'includes/admin/class-wsc-fbs-report-page.php';

class WSC_Store_Settlement_Page {

    private $dafeir_pdo = null;

    /**
     * اتصال به دیتابیس مرکزی (dafeir_server) برای استخراج انبار و قیمت خرید
     */
    private function get_dafeir_connection() {
        if ( $this->dafeir_pdo !== null ) {
            return $this->dafeir_pdo;
        }
        try {
            $this->dafeir_pdo = new PDO( "mysql:host=localhost;dbname=dafeir_server;charset=utf8mb4", "root", "", array(
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ) );
            return $this->dafeir_pdo;
        } catch ( Exception $e ) {
            WSC_Logger::error( "WSC Accounting: Failed to connect to dafeir_server: " . $e->getMessage() );
            return null;
        }
    }

    /**
     * دریافت اطلاعات قیمت خرید و انبار SKUها از دیتابیس مرکزی
     */
    private function get_variants_info( array $skus ) {
        if ( empty( $skus ) ) {
            return array();
        }
        $pdo = $this->get_dafeir_connection();
        if ( ! $pdo ) {
            return array();
        }

        $placeholders = implode( ',', array_fill( 0, count( $skus ), '?' ) );
        $sql = "
            SELECT 
                pv.sku, 
                pv.full_name, 
                pv.purchase_price, 
                pv.default_accounting_warehouse_id,
                w.name AS warehouse_name
            FROM product_variants pv
            LEFT JOIN warehouses w ON w.id = pv.default_accounting_warehouse_id
            WHERE pv.sku IN ({$placeholders})
        ";

        try {
            $stmt = $pdo->prepare( $sql );
            $stmt->execute( $skus );
            $results = array();
            while ( $row = $stmt->fetch() ) {
                $results[ $row['sku'] ] = $row;
            }
            return $results;
        } catch ( Exception $e ) {
            WSC_Logger::error( "WSC Accounting: Error fetching product variants: " . $e->getMessage() );
            return array();
        }
    }

    /**
     * رندر صفحه حسابداری و تسویه با فیلتر زمانی
     */
    public function render_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'edit_shop_orders' ) ) {
            wp_die( __( 'شما دسترسی کافی ندارید.', 'woo-snappshop-connector' ) );
        }

        if ( class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'reports_accounting' ) ) {
            echo '<div class="wrap"><h1>' . __( 'حسابداری و تسویه فروشگاه', 'woo-snappshop-connector' ) . '</h1>' . WSC_License_Manager::get_locked_notice_html( 'reports_accounting' ) . '</div>';
            return;
        }

        global $wpdb;
        $table_orders = $wpdb->prefix . 'wsc_snapp_orders';

        $v_repo         = class_exists( 'WSC_Vendor_Repository' ) ? new WSC_Vendor_Repository() : null;
        $vendors        = $v_repo ? $v_repo->get_all( false ) : array();
        $vendor_map     = array();
        foreach ( $vendors as $v ) {
            $vendor_map[ (int) $v['id'] ] = $v;
        }
        $vendor_id      = isset( $_GET['vendor_id'] ) ? (int) $_GET['vendor_id'] : 0;
        $active_tab     = isset( $_GET['tab'] ) ? sanitize_text_field( $_GET['tab'] ) : 'pezhvak';
        $settled_filter = isset( $_GET['settled_status'] ) ? sanitize_text_field( $_GET['settled_status'] ) : '';
        $start_date     = isset( $_GET['start_date'] ) ? sanitize_text_field( $_GET['start_date'] ) : '';
        $end_date       = isset( $_GET['end_date'] ) ? sanitize_text_field( $_GET['end_date'] ) : '';
        $preset         = isset( $_GET['preset'] ) ? sanitize_text_field( $_GET['preset'] ) : '';

        // محاسبه بازه‌های زمانی پیش‌فرض در صورت کلیک روی دکمه‌های سریع
        $today = date( 'Y-m-d' );
        if ( empty( $start_date ) && empty( $end_date ) && ! empty( $preset ) ) {
            switch ( $preset ) {
                case 'today':
                    $start_date = $today;
                    $end_date   = $today;
                    break;
                case 'yesterday':
                    $start_date = date( 'Y-m-d', strtotime( '-1 day' ) );
                    $end_date   = date( 'Y-m-d', strtotime( '-1 day' ) );
                    break;
                case '7days':
                    $start_date = date( 'Y-m-d', strtotime( '-7 days' ) );
                    $end_date   = $today;
                    break;
                case '30days':
                    $start_date = date( 'Y-m-d', strtotime( '-30 days' ) );
                    $end_date   = $today;
                    break;
                case 'this_month':
                    $start_date = date( 'Y-m-01' );
                    $end_date   = $today;
                    break;
            }
        }

        // دریافت تمام سفارشات تکمیل/ارسال شده اسنپ در بازه مشخص‌شده
        $where = " WHERE local_status IN ('created', 'completed') ";
        if ( $vendor_id > 0 ) {
            $where .= $wpdb->prepare( " AND vendor_account_id = %d", $vendor_id );
        }
        if ( ! empty( $start_date ) ) {
            $where .= $wpdb->prepare( " AND order_date >= %s", $start_date . ' 00:00:00' );
        }
        if ( ! empty( $end_date ) ) {
            $where .= $wpdb->prepare( " AND order_date <= %s", $end_date . ' 23:59:59' );
        }

        $orders = $wpdb->get_results( "SELECT * FROM {$table_orders} {$where} ORDER BY order_date DESC" );

        // جمع‌آوری تمامی SKUها جهت واکشی یک‌جای قیمت خرید و انبار از dafeir_server
        $all_skus = array();
        foreach ( $orders as $ord ) {
            $items = json_decode( $ord->items_json, true );
            if ( is_array( $items ) ) {
                foreach ( $items as $it ) {
                    $s = isset( $it['sku'] ) ? trim( $it['sku'] ) : '';
                    if ( ! empty( $s ) ) {
                        $all_skus[ $s ] = $s;
                    }
                }
            }
        }

        $variants_map = $this->get_variants_info( array_values( $all_skus ) );

        // تفکیک داده‌ها به انبار پژواک (فروشگاه) و سایر انبارها
        $pezhvak_rows = array();
        $other_rows   = array();

        // آمارهای انبار پژواک در بازه
        $pezhvak_total_sales      = 0;
        $pezhvak_total_net_snapp  = 0;
        $pezhvak_total_cost       = 0;
        $pezhvak_total_comm       = 0;
        $pezhvak_total_debt       = 0;
        $pezhvak_settled_debt     = 0;
        $pezhvak_unsettled_debt   = 0;
        $pezhvak_net_profit       = 0;
        $pezhvak_order_count      = 0;

        // آمارهای سایر انبارها در بازه
        $other_total_sales        = 0;
        $other_total_snapp_ded    = 0;
        $other_total_net_snapp    = 0;
        $other_total_cost         = 0;
        $other_total_profit       = 0;
        $other_order_count        = 0;

        $store_comm_pct = floatval( WSC_Settings::get( 'store_commission_percent', 14 ) );

        foreach ( $orders as $ord ) {
            $items = json_decode( $ord->items_json, true );
            if ( ! is_array( $items ) ) {
                continue;
            }

            $order_has_pezhvak = false;
            $order_has_other   = false;

            foreach ( $items as $it ) {
                $sku = isset( $it['sku'] ) ? trim( $it['sku'] ) : '';
                $qty = isset( $it['quantity'] ) ? max( 1, intval( $it['quantity'] ) ) : ( isset( $it['deliverable_quantity'] ) ? max( 1, intval( $it['deliverable_quantity'] ) ) : 1 );
                $selling_price = isset( $it['final_price'] ) ? floatval( $it['final_price'] ) : 0;
                if ( $selling_price <= 0 && $ord->total_amount > 0 ) {
                    $selling_price = $ord->total_amount;
                }

                $var_info = isset( $variants_map[ $sku ] ) ? $variants_map[ $sku ] : null;
                
                // استفاده از قیمت خرید فریز شده در لحظه فروش (غیر متغیر با تغییرات آتی)
                $unit_cost = isset( $it['purchase_price'] ) && $it['purchase_price'] > 0 
                    ? floatval( $it['purchase_price'] ) 
                    : ( $var_info ? floatval( $var_info['purchase_price'] ) : 0 );

                $wh_id = isset( $it['warehouse_id'] ) && $it['warehouse_id'] > 0
                    ? intval( $it['warehouse_id'] ) 
                    : ( $var_info ? intval( $var_info['default_accounting_warehouse_id'] ) : 2 );

                $wh_name = isset( $it['warehouse_name'] ) && ! empty( $it['warehouse_name'] ) 
                    ? $it['warehouse_name'] 
                    : ( $var_info && ! empty( $var_info['warehouse_name'] ) ? $var_info['warehouse_name'] : ( $wh_id === 2 ? 'پژواک' : 'سایر' ) );

                $total_cost = $unit_cost * $qty;
                $claim_calc = WSC_FBS_Report_Page::calculate_snapp_claim_amount( $selling_price );
                $item_net_snapp = $claim_calc * $qty;

                // ۱. اقلام انبار پژواک (مدل کارمزد توافقی از خرید به فروشگاه)
                if ( $wh_id === 2 ) {
                    $order_has_pezhvak = true;
                    $comm_store = ( $store_comm_pct / 100 ) * $total_cost;
                    $store_debt = $total_cost + $comm_store; // بدهی به فروشگاه = بهای خرید + کارمزد سهم فروشگاه

                    $is_settled = (bool) $ord->store_settled;

                    $pezhvak_total_sales     += ( $selling_price * $qty );
                    $pezhvak_total_net_snapp += $item_net_snapp;
                    $pezhvak_total_cost      += $total_cost;
                    $pezhvak_total_comm      += $comm_store;
                    $pezhvak_total_debt      += $store_debt;

                    if ( $is_settled ) {
                        $pezhvak_settled_debt += $store_debt;
                    } else {
                        $pezhvak_unsettled_debt += $store_debt;
                    }

                    // اعمال فیلتر تسویه
                    if ( $settled_filter === 'settled' && ! $is_settled ) continue;
                    if ( $settled_filter === 'unsettled' && $is_settled ) continue;

                    $pezhvak_rows[] = array(
                        'order_id'          => $ord->id,
                        'vendor_account_id' => isset( $ord->vendor_account_id ) ? (int) $ord->vendor_account_id : 1,
                        'order_number'      => $ord->order_number,
                        'wc_order_id'    => $ord->wc_order_id,
                        'order_date'     => $ord->order_date,
                        'sku'            => $sku,
                        'name'           => $var_info ? $var_info['full_name'] : $sku,
                        'qty'            => $qty,
                        'selling_price'  => $selling_price,
                        'unit_cost'      => $unit_cost,
                        'total_cost'     => $total_cost,
                        'comm_store'     => $comm_store,
                        'store_debt'     => $store_debt,
                        'net_snapp_rev'  => $item_net_snapp,
                        'is_settled'     => $is_settled,
                        'settled_date'   => $ord->store_settled_date,
                        'notes'          => $ord->store_settlement_notes,
                    );
                } 
                // ۲. اقلام سایر انبارها (مدل سود و زیان فروش)
                else {
                    $order_has_other = true;
                    $snapp_deductions = ( $selling_price * $qty ) - $item_net_snapp;
                    $gross_profit     = $item_net_snapp - $total_cost;
                    $profit_margin    = $item_net_snapp > 0 ? ( $gross_profit / $item_net_snapp ) * 100 : 0;

                    $other_total_sales     += ( $selling_price * $qty );
                    $other_total_snapp_ded += $snapp_deductions;
                    $other_total_net_snapp += $item_net_snapp;
                    $other_total_cost      += $total_cost;
                    $other_total_profit    += $gross_profit;

                    $other_rows[] = array(
                        'vendor_account_id' => isset( $ord->vendor_account_id ) ? (int) $ord->vendor_account_id : 1,
                        'order_number'    => $ord->order_number,
                        'wc_order_id'     => $ord->wc_order_id,
                        'order_date'      => $ord->order_date,
                        'warehouse_name'  => $wh_name,
                        'sku'             => $sku,
                        'name'            => $var_info ? $var_info['full_name'] : $sku,
                        'qty'             => $qty,
                        'selling_price'   => $selling_price * $qty,
                        'snapp_deductions'=> $snapp_deductions,
                        'net_snapp_rev'   => $item_net_snapp,
                        'total_cost'      => $total_cost,
                        'gross_profit'    => $gross_profit,
                        'profit_margin'   => $profit_margin,
                    );
                }
            }

            if ( $order_has_pezhvak ) {
                $pezhvak_order_count++;
            }
            if ( $order_has_other ) {
                $other_order_count++;
            }
        }

        // سود خالص ما از فروش پژواک در این بازه = دریافتی خالص اسنپ منهای کل بدهی پرداختی به فروشگاه
        $pezhvak_net_profit = $pezhvak_total_net_snapp - $pezhvak_total_debt;

        $has_active_date_filter = ! empty( $start_date ) || ! empty( $end_date );
        ?>
        <div class="wrap wsc-accounting-wrap">
            <h1 class="wp-heading-inline"><?php _e( 'حسابداری، تسویه فروشگاه و سود و زیان انبارها', 'woo-snappshop-connector' ); ?></h1>
            <p style="color:#64748b; font-size:13px; margin:4px 0 15px 0;">
                <?php _e( 'محاسبه بدهی و کارمزد فروشگاه برای انبار پژواک، و گزارش درآمد خالص، بهای تمام‌شده و سودآوری سایر انبارها در اسنپ‌شاپ با فیلتر زمانی دلخواه.', 'woo-snappshop-connector' ); ?>
            </p>

            <!-- تب‌های ناوبری -->
            <?php $vendor_qs = $vendor_id > 0 ? '&vendor_id=' . $vendor_id : ''; ?>
            <h2 class="nav-tab-wrapper" style="margin-bottom: 15px;">
                <a href="<?php echo admin_url( 'admin.php?page=wsc-store-settlement&tab=pezhvak' . $vendor_qs . ( $start_date ? '&start_date=' . esc_attr( $start_date ) : '' ) . ( $end_date ? '&end_date=' . esc_attr( $end_date ) : '' ) ); ?>" class="nav-tab <?php echo $active_tab === 'pezhvak' ? 'nav-tab-active' : ''; ?>">
                    🏢 <?php printf( __( 'تسویه حساب انبار پژواک (کارمزد %s٪ از خرید)', 'woo-snappshop-connector' ), $store_comm_pct ); ?>
                </a>
                <a href="<?php echo admin_url( 'admin.php?page=wsc-store-settlement&tab=other_warehouses' . $vendor_qs . ( $start_date ? '&start_date=' . esc_attr( $start_date ) : '' ) . ( $end_date ? '&end_date=' . esc_attr( $end_date ) : '' ) ); ?>" class="nav-tab <?php echo $active_tab === 'other_warehouses' ? 'nav-tab-active' : ''; ?>">
                    📊 <?php _e( 'گزارش سود و زیان سایر انبارها (پاندا، ویانزا و...)', 'woo-snappshop-connector' ); ?>
                </a>
            </h2>

            <!-- نوار فیلتر زمانی و بازه‌های سریع (مشترک برای هر دو تب) -->
            <div class="wsc-date-filter-bar">
                <form method="get" class="wsc-date-filter-form">
                    <input type="hidden" name="page" value="wsc-store-settlement" />
                    <input type="hidden" name="tab" value="<?php echo esc_attr( $active_tab ); ?>" />

                    <div class="wsc-filter-row">
                        <!-- دکمه‌های بازه سریع -->
                        <div class="wsc-preset-buttons">
                            <span class="wsc-preset-label">📅 بازه سریع:</span>
                            <a href="<?php echo admin_url( 'admin.php?page=wsc-store-settlement&tab=' . $active_tab . $vendor_qs . '&start_date=' . $today . '&end_date=' . $today ); ?>" class="button button-small <?php echo ( $start_date === $today && $end_date === $today ) ? 'button-primary' : ''; ?>">امروز</a>
                            <a href="<?php echo admin_url( 'admin.php?page=wsc-store-settlement&tab=' . $active_tab . $vendor_qs . '&start_date=' . date( 'Y-m-d', strtotime( '-1 day' ) ) . '&end_date=' . date( 'Y-m-d', strtotime( '-1 day' ) ) ); ?>" class="button button-small <?php echo ( $start_date === date( 'Y-m-d', strtotime( '-1 day' ) ) && $end_date === date( 'Y-m-d', strtotime( '-1 day' ) ) ) ? 'button-primary' : ''; ?>">دیروز</a>
                            <a href="<?php echo admin_url( 'admin.php?page=wsc-store-settlement&tab=' . $active_tab . $vendor_qs . '&start_date=' . date( 'Y-m-d', strtotime( '-7 days' ) ) . '&end_date=' . $today ); ?>" class="button button-small <?php echo ( $start_date === date( 'Y-m-d', strtotime( '-7 days' ) ) && $end_date === $today ) ? 'button-primary' : ''; ?>">۷ روز گذشته</a>
                            <a href="<?php echo admin_url( 'admin.php?page=wsc-store-settlement&tab=' . $active_tab . $vendor_qs . '&start_date=' . date( 'Y-m-d', strtotime( '-30 days' ) ) . '&end_date=' . $today ); ?>" class="button button-small <?php echo ( $start_date === date( 'Y-m-d', strtotime( '-30 days' ) ) && $end_date === $today ) ? 'button-primary' : ''; ?>">۳۰ روز گذشته</a>
                            <a href="<?php echo admin_url( 'admin.php?page=wsc-store-settlement&tab=' . $active_tab . $vendor_qs . '&start_date=' . date( 'Y-m-01' ) . '&end_date=' . $today ); ?>" class="button button-small <?php echo ( $start_date === date( 'Y-m-01' ) && $end_date === $today ) ? 'button-primary' : ''; ?>">ماه جاری</a>
                            <a href="<?php echo admin_url( 'admin.php?page=wsc-store-settlement&tab=' . $active_tab ); ?>" class="button button-small <?php echo ( ! $has_active_date_filter && empty( $settled_filter ) && $vendor_id === 0 ) ? 'button-primary' : ''; ?>">کل تاریخچه</a>
                        </div>

                        <!-- انتخاب دستی تاریخ تقویمی -->
                        <div class="wsc-custom-dates">
                            <?php if ( ! empty( $vendors ) ) : ?>
                                <span class="wsc-field-group">
                                    <label for="wsc_settlement_vendor_id">پنل فروش:</label>
                                    <select id="wsc_settlement_vendor_id" name="vendor_id">
                                        <option value="0"><?php _e( 'همه پنل‌ها', 'woo-snappshop-connector' ); ?></option>
                                        <?php foreach ( $vendors as $v ) : ?>
                                            <option value="<?php echo (int) $v['id']; ?>" <?php selected( $vendor_id, (int) $v['id'] ); ?>>
                                                <?php echo esc_html( $v['label'] ); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </span>
                            <?php endif; ?>
                            <span class="wsc-field-group">
                                <label for="start_date">از تاریخ:</label>
                                <input type="date" id="start_date" name="start_date" value="<?php echo esc_attr( $start_date ); ?>" />
                            </span>
                            <span class="wsc-field-group">
                                <label for="end_date">تا تاریخ:</label>
                                <input type="date" id="end_date" name="end_date" value="<?php echo esc_attr( $end_date ); ?>" />
                            </span>

                            <?php if ( $active_tab === 'pezhvak' ) : ?>
                                <span class="wsc-field-group">
                                    <label for="settled_status">وضعیت تسویه:</label>
                                    <select id="settled_status" name="settled_status">
                                        <option value=""><?php _e( 'همه وضعیت‌ها', 'woo-snappshop-connector' ); ?></option>
                                        <option value="unsettled" <?php selected( $settled_filter, 'unsettled' ); ?>><?php _e( 'تسویه نشده (بدهی جاری)', 'woo-snappshop-connector' ); ?></option>
                                        <option value="settled" <?php selected( $settled_filter, 'settled' ); ?>><?php _e( 'تسویه شده', 'woo-snappshop-connector' ); ?></option>
                                    </select>
                                </span>
                            <?php endif; ?>

                            <button type="submit" class="button button-primary"><?php _e( '🔍 مشاهده گزارش بازه', 'woo-snappshop-connector' ); ?></button>
                            <?php if ( $has_active_date_filter || ! empty( $settled_filter ) ) : ?>
                                <a href="<?php echo admin_url( 'admin.php?page=wsc-store-settlement&tab=' . $active_tab ); ?>" class="button"><?php _e( 'پاکسازی فیلتر', 'woo-snappshop-connector' ); ?></a>
                            <?php endif; ?>
                        </div>
                    </div>
                </form>

                <!-- پیام وضعیت فیلتر فعال -->
                <?php if ( $has_active_date_filter ) : ?>
                    <div class="wsc-filter-active-notice">
                        📌 <strong>بازه انتخابی فعال:</strong> 
                        از تاریخ <code><?php echo esc_html( $start_date ?: 'آغاز' ); ?></code> 
                        تا تاریخ <code><?php echo esc_html( $end_date ?: 'اکنون' ); ?></code>
                        — تعداد سفارشات این بازه: <strong><?php echo $active_tab === 'pezhvak' ? $pezhvak_order_count : $other_order_count; ?> سفارش</strong>
                    </div>
                <?php endif; ?>
            </div>

            <?php if ( $active_tab === 'pezhvak' ) : ?>
                <!-- کارت‌های آماری انبار پژواک در بازه انتخابی -->
                <div class="wsc-stats-row">
                    <div class="wsc-stat-card">
                        <span class="wsc-stat-number"><?php echo wc_price( $pezhvak_total_sales ); ?></span>
                        <span class="wsc-stat-label"><?php _e( 'کل فروش ناخالص اسنپ در بازه', 'woo-snappshop-connector' ); ?></span>
                    </div>
                    <div class="wsc-stat-card">
                        <span class="wsc-stat-number"><?php echo wc_price( $pezhvak_total_cost ); ?></span>
                        <span class="wsc-stat-label"><?php _e( 'بهای خرید اولیه اقلام', 'woo-snappshop-connector' ); ?></span>
                    </div>
                    <div class="wsc-stat-card wsc-stat-card--info">
                        <span class="wsc-stat-number" style="color:#2563eb;"><?php echo wc_price( $pezhvak_total_comm ); ?></span>
                        <span class="wsc-stat-label"><?php printf( __( 'کارمزد %s٪ سهم فروشگاه', 'woo-snappshop-connector' ), $store_comm_pct ); ?></span>
                    </div>
                    <div class="wsc-stat-card wsc-stat-card--warning">
                        <span class="wsc-stat-number" style="color:#d97706;"><?php echo wc_price( $pezhvak_total_debt ); ?></span>
                        <span class="wsc-stat-label"><?php printf( __( 'کل بستانکاری فروشگاه (خرید+%s٪)', 'woo-snappshop-connector' ), $store_comm_pct ); ?></span>
                    </div>
                    <div class="wsc-stat-card wsc-stat-card--danger">
                        <span class="wsc-stat-number" style="color:#dc2626;"><?php echo wc_price( $pezhvak_unsettled_debt ); ?></span>
                        <span class="wsc-stat-label"><?php _e( 'مانده بدهی تسویه نشده در بازه', 'woo-snappshop-connector' ); ?></span>
                    </div>
                    <div class="wsc-stat-card wsc-stat-card--success">
                        <span class="wsc-stat-number" style="color:#059669;"><?php echo wc_price( $pezhvak_settled_debt ); ?></span>
                        <span class="wsc-stat-label"><?php _e( 'مبالغ تسویه شده در بازه', 'woo-snappshop-connector' ); ?></span>
                    </div>
                    <div class="wsc-stat-card" style="border-color:#8b5cf6; background:#f5f3ff;">
                        <span class="wsc-stat-number" style="color:<?php echo $pezhvak_net_profit >= 0 ? '#6d28d9' : '#dc2626'; ?>;"><?php echo wc_price( $pezhvak_net_profit ); ?></span>
                        <span class="wsc-stat-label"><?php _e( 'سود خالص شما از فروش پژواک', 'woo-snappshop-connector' ); ?></span>
                    </div>
                </div>

                <!-- جدول تسویه انبار پژواک -->
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th style="width:110px;"><?php _e( 'شماره سفارش', 'woo-snappshop-connector' ); ?></th>
                            <th style="width:100px;"><?php _e( 'تاریخ سفارش', 'woo-snappshop-connector' ); ?></th>
                            <th><?php _e( 'کالا و SKU (انبار پژواک)', 'woo-snappshop-connector' ); ?></th>
                            <th class="wsc-text-center" style="width:50px;"><?php _e( 'تعداد', 'woo-snappshop-connector' ); ?></th>
                            <th style="width:100px;"><?php _e( 'فروش اسنپ', 'woo-snappshop-connector' ); ?></th>
                            <th style="width:90px;"><?php _e( 'بهای خرید', 'woo-snappshop-connector' ); ?></th>
                            <th style="width:100px;"><?php printf( __( 'کارمزد %s٪ فروشگاه', 'woo-snappshop-connector' ), $store_comm_pct ); ?></th>
                            <th style="width:110px;"><?php _e( 'بستانکاری فروشگاه', 'woo-snappshop-connector' ); ?></th>
                            <th style="width:100px;"><?php _e( 'وضعیت تسویه', 'woo-snappshop-connector' ); ?></th>
                            <th style="width:120px;"><?php _e( 'عملیات تسویه', 'woo-snappshop-connector' ); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ( empty( $pezhvak_rows ) ) : ?>
                            <tr>
                                <td colspan="10" class="wsc-text-center" style="padding:25px;">
                                    <?php _e( 'هیچ رکوردی برای انبار پژواک با این فیلترها در بازه زمانی انتخابی یافت نشد.', 'woo-snappshop-connector' ); ?>
                                </td>
                            </tr>
                        <?php else : ?>
                            <?php foreach ( $pezhvak_rows as $row ) : ?>
                            <tr id="wsc-settle-row-<?php echo $row['order_id']; ?>">
                                <td>
                                    <strong>#<?php echo esc_html( $row['order_number'] ); ?></strong>
                                    <?php
                                        $rv_id = isset( $row['vendor_account_id'] ) ? (int) $row['vendor_account_id'] : 1;
                                        $rv    = isset( $vendor_map[ $rv_id ] ) ? $vendor_map[ $rv_id ] : null;
                                    ?>
                                    <br><span style="display:inline-block; background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe; border-radius:4px; padding:1px 5px; font-size:10px; margin-top:2px;"><?php echo $rv ? esc_html( $rv['label'] ) : '#' . $rv_id; ?></span>
                                    <?php if ( $row['wc_order_id'] ) : ?>
                                        <br><a href="<?php echo get_edit_post_link( $row['wc_order_id'] ); ?>" target="_blank" style="font-size:11px;">ووکامرس #<?php echo $row['wc_order_id']; ?></a>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo esc_html( date( 'Y-m-d', strtotime( $row['order_date'] ) ) ); ?></td>
                                <td>
                                    <strong><?php echo esc_html( $row['name'] ); ?></strong><br>
                                    <code><?php echo esc_html( $row['sku'] ); ?></code>
                                </td>
                                <td class="wsc-text-center"><strong><?php echo $row['qty']; ?></strong></td>
                                <td><?php echo wc_price( $row['selling_price'] * $row['qty'] ); ?></td>
                                <td><?php echo wc_price( $row['total_cost'] ); ?></td>
                                <td style="color:#2563eb; font-weight:600;"><?php echo wc_price( $row['comm_store'] ); ?></td>
                                <td style="color:#d97706; font-weight:bold;"><?php echo wc_price( $row['store_debt'] ); ?></td>
                                <td>
                                    <?php if ( $row['is_settled'] ) : ?>
                                        <span class="wsc-badge wsc-badge--success" title="<?php echo esc_attr( $row['settled_date'] ); ?>">تسویه شد</span>
                                    <?php else : ?>
                                        <span class="wsc-badge wsc-badge--danger">تسویه نشده</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ( $row['is_settled'] ) : ?>
                                        <button type="button" class="button button-small wsc-btn-toggle-settle" data-id="<?php echo $row['order_id']; ?>" data-settle="0" style="color:#64748b;">
                                            ↩ لغو تسویه
                                        </button>
                                    <?php else : ?>
                                        <button type="button" class="button button-small button-primary wsc-btn-toggle-settle" data-id="<?php echo $row['order_id']; ?>" data-settle="1" style="background:#059669; border-color:#047857;">
                                            ✓ ثبت تسویه
                                        </button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>

            <?php else : ?>
                <!-- تب ۲: گزارش سود و زیان سایر انبارها در بازه انتخابی -->
                <div class="wsc-stats-row">
                    <div class="wsc-stat-card">
                        <span class="wsc-stat-number"><?php echo wc_price( $other_total_sales ); ?></span>
                        <span class="wsc-stat-label"><?php _e( 'کل فروش ناخالص در بازه', 'woo-snappshop-connector' ); ?></span>
                    </div>
                    <div class="wsc-stat-card wsc-stat-card--warning">
                        <span class="wsc-stat-number" style="color:#d97706;"><?php echo wc_price( $other_total_snapp_ded ); ?></span>
                        <span class="wsc-stat-label"><?php _e( 'کل کسورات و کارمزد اسنپ', 'woo-snappshop-connector' ); ?></span>
                    </div>
                    <div class="wsc-stat-card wsc-stat-card--info">
                        <span class="wsc-stat-number" style="color:#2563eb;"><?php echo wc_price( $other_total_net_snapp ); ?></span>
                        <span class="wsc-stat-label"><?php _e( 'درآمد خالص دریافتی از اسنپ', 'woo-snappshop-connector' ); ?></span>
                    </div>
                    <div class="wsc-stat-card">
                        <span class="wsc-stat-number"><?php echo wc_price( $other_total_cost ); ?></span>
                        <span class="wsc-stat-label"><?php _e( 'کل بهای تمام‌شده خرید', 'woo-snappshop-connector' ); ?></span>
                    </div>
                    <div class="wsc-stat-card wsc-stat-card--success">
                        <span class="wsc-stat-number" style="color:#059669;"><?php echo wc_price( $other_total_profit ); ?></span>
                        <span class="wsc-stat-label"><?php _e( 'سود ناخالص کسب‌شده در بازه', 'woo-snappshop-connector' ); ?></span>
                    </div>
                    <div class="wsc-stat-card">
                        <span class="wsc-stat-number" style="color:<?php echo $other_total_profit >= 0 ? '#059669' : '#dc2626'; ?>;">
                            <?php echo $other_total_net_snapp > 0 ? round( ( $other_total_profit / $other_total_net_snapp ) * 100, 1 ) : 0; ?>%
                        </span>
                        <span class="wsc-stat-label"><?php _e( 'حاشیه سود میانگین', 'woo-snappshop-connector' ); ?></span>
                    </div>
                </div>

                <!-- جدول سود و زیان سایر انبارها -->
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th style="width:110px;"><?php _e( 'شماره سفارش', 'woo-snappshop-connector' ); ?></th>
                            <th style="width:100px;"><?php _e( 'تاریخ سفارش', 'woo-snappshop-connector' ); ?></th>
                            <th style="width:90px;"><?php _e( 'انبار', 'woo-snappshop-connector' ); ?></th>
                            <th><?php _e( 'کالا و مشخصات', 'woo-snappshop-connector' ); ?></th>
                            <th class="wsc-text-center" style="width:50px;"><?php _e( 'تعداد', 'woo-snappshop-connector' ); ?></th>
                            <th style="width:100px;"><?php _e( 'فروش اسنپ', 'woo-snappshop-connector' ); ?></th>
                            <th style="width:100px;"><?php _e( 'کسورات اسنپ', 'woo-snappshop-connector' ); ?></th>
                            <th style="width:100px;"><?php _e( 'درآمد خالص', 'woo-snappshop-connector' ); ?></th>
                            <th style="width:90px;"><?php _e( 'بهای خرید', 'woo-snappshop-connector' ); ?></th>
                            <th style="width:100px;"><?php _e( 'سود ناخالص', 'woo-snappshop-connector' ); ?></th>
                            <th style="width:70px;" class="wsc-text-center"><?php _e( 'حاشیه سود', 'woo-snappshop-connector' ); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ( empty( $other_rows ) ) : ?>
                            <tr>
                                <td colspan="11" class="wsc-text-center" style="padding:25px;">
                                    <?php _e( 'هیچ رکوردی برای سایر انبارها با این فیلترها در بازه زمانی انتخابی یافت نشد.', 'woo-snappshop-connector' ); ?>
                                </td>
                            </tr>
                        <?php else : ?>
                            <?php foreach ( $other_rows as $row ) : ?>
                            <tr>
                                <td>
                                    <strong>#<?php echo esc_html( $row['order_number'] ); ?></strong>
                                    <?php
                                        $rv_id = isset( $row['vendor_account_id'] ) ? (int) $row['vendor_account_id'] : 1;
                                        $rv    = isset( $vendor_map[ $rv_id ] ) ? $vendor_map[ $rv_id ] : null;
                                    ?>
                                    <br><span style="display:inline-block; background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe; border-radius:4px; padding:1px 5px; font-size:10px; margin-top:2px;"><?php echo $rv ? esc_html( $rv['label'] ) : '#' . $rv_id; ?></span>
                                    <?php if ( $row['wc_order_id'] ) : ?>
                                        <br><a href="<?php echo get_edit_post_link( $row['wc_order_id'] ); ?>" target="_blank" style="font-size:11px;">ووکامرس #<?php echo $row['wc_order_id']; ?></a>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo esc_html( date( 'Y-m-d', strtotime( $row['order_date'] ) ) ); ?></td>
                                <td><span class="wsc-badge wsc-badge--info"><?php echo esc_html( $row['warehouse_name'] ); ?></span></td>
                                <td>
                                    <strong><?php echo esc_html( $row['name'] ); ?></strong><br>
                                    <code><?php echo esc_html( $row['sku'] ); ?></code>
                                </td>
                                <td class="wsc-text-center"><strong><?php echo $row['qty']; ?></strong></td>
                                <td><?php echo wc_price( $row['selling_price'] ); ?></td>
                                <td style="color:#d97706;"><?php echo wc_price( $row['snapp_deductions'] ); ?></td>
                                <td style="color:#2563eb; font-weight:600;"><?php echo wc_price( $row['net_snapp_rev'] ); ?></td>
                                <td><?php echo wc_price( $row['total_cost'] ); ?></td>
                                <td style="color:<?php echo $row['gross_profit'] >= 0 ? '#059669' : '#dc2626'; ?>; font-weight:bold;">
                                    <?php echo wc_price( $row['gross_profit'] ); ?>
                                </td>
                                <td class="wsc-text-center" style="font-weight:bold; color:<?php echo $row['profit_margin'] >= 0 ? '#059669' : '#dc2626'; ?>;">
                                    <?php echo round( $row['profit_margin'], 1 ); ?>%
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <style>
            .wsc-accounting-wrap { max-width: 1350px; }
            .wsc-date-filter-bar { background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px 16px; margin-bottom: 20px; }
            .wsc-filter-row { display: flex; flex-wrap: wrap; gap: 15px; justify-content: space-between; align-items: center; }
            .wsc-preset-buttons { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
            .wsc-preset-label { font-weight: 600; font-size: 12px; color: #475569; margin-left: 4px; }
            .wsc-custom-dates { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
            .wsc-field-group { display: flex; align-items: center; gap: 5px; font-size: 12px; color: #334155; }
            .wsc-field-group input[type="date"], .wsc-field-group select { font-size: 12px; padding: 3px 8px; border-radius: 4px; border: 1px solid #cbd5e1; }
            .wsc-filter-active-notice { margin-top: 10px; padding-top: 10px; border-top: 1px dashed #e2e8f0; font-size: 12px; color: #0369a1; }
            .wsc-filter-active-notice code { background: #e0f2fe; color: #0284c7; padding: 2px 6px; border-radius: 4px; }

            .wsc-stats-row { display: flex; gap: 10px; margin-bottom: 20px; flex-wrap: wrap; }
            .wsc-stat-card { display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 12px 14px; border-radius: 8px; min-width: 135px; background: #fff; border: 1px solid #e2e8f0; flex: 1; text-align: center; }
            .wsc-stat-card--warning { border-color: #f59e0b; background: #fffbeb; }
            .wsc-stat-card--danger  { border-color: #ef4444; background: #fef2f2; }
            .wsc-stat-card--success { border-color: #10b981; background: #ecfdf5; }
            .wsc-stat-card--info    { border-color: #3b82f6; background: #eff6ff; }
            .wsc-stat-number { font-size: 17px; font-weight: 700; color: #1e293b; line-height: 1.2; }
            .wsc-stat-label  { font-size: 11px; color: #64748b; margin-top: 4px; }
            .wsc-badge { display: inline-block; padding: 3px 8px; border-radius: 10px; font-size: 11px; font-weight: 600; white-space: nowrap; }
            .wsc-badge--warning { background: #fef3c7; color: #92400e; border: 1px solid #f59e0b; }
            .wsc-badge--danger  { background: #fee2e2; color: #991b1b; border: 1px solid #ef4444; }
            .wsc-badge--success { background: #d1fae5; color: #065f46; border: 1px solid #10b981; }
            .wsc-badge--info    { background: #dbeafe; color: #1e40af; border: 1px solid #3b82f6; }
            .wsc-text-center { text-align: center; }
        </style>

        <script>
        jQuery(document).ready(function($) {
            $('.wsc-btn-toggle-settle').on('click', function() {
                var btn = $(this);
                var orderId = btn.data('id');
                var settleVal = btn.data('settle');

                if (!confirm(settleVal ? 'آیا از ثبت تسویه حساب این سفارش با فروشگاه اطمینان دارید؟' : 'آیا از لغو تسویه حساب اطمینان دارید؟')) {
                    return;
                }

                btn.prop('disabled', true).text('...');

                $.post(ajaxurl, {
                    action: 'wsc_toggle_store_settled',
                    order_id: orderId,
                    settle_val: settleVal,
                    nonce: '<?php echo wp_create_nonce( "wsc_settle_nonce" ); ?>'
                }, function(res) {
                    if (res.success) {
                        location.reload();
                    } else {
                        alert(res.data && res.data.message ? res.data.message : 'خطا در ثبت تسویه');
                        btn.prop('disabled', false);
                    }
                }).fail(function() {
                    alert('خطا در ارتباط با سرور');
                    btn.prop('disabled', false);
                });
            });
        });
        </script>
        <?php
    }
}
