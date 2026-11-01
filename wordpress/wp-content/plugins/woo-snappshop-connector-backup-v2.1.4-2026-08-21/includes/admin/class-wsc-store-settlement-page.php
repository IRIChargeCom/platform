<?php
/**
 * فایل: includes/admin/class-wsc-store-settlement-page.php
 * صفحه حسابداری، تسویه حساب انبار پژواک (کارمزد ۱۴٪ از خرید) و گزارش سود و زیان سایر انبارها
 * 
 * @package WooCommerce SnappShop Connector
 * @since 2.1.5
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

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
     * رندر صفحه حسابداری و تسویه
     */
    public function render_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'edit_shop_orders' ) ) {
            wp_die( __( 'شما دسترسی کافی ندارید.', 'woo-snappshop-connector' ) );
        }

        global $wpdb;
        $table_orders = $wpdb->prefix . 'wsc_snapp_orders';

        $active_tab = isset( $_GET['tab'] ) ? sanitize_text_field( $_GET['tab'] ) : 'pezhvak';
        $settled_filter = isset( $_GET['settled_status'] ) ? sanitize_text_field( $_GET['settled_status'] ) : '';
        $start_date = isset( $_GET['start_date'] ) ? sanitize_text_field( $_GET['start_date'] ) : '';
        $end_date = isset( $_GET['end_date'] ) ? sanitize_text_field( $_GET['end_date'] ) : '';

        // دریافت تمام سفارشات تکمیل/ارسال شده اسنپ
        $where = " WHERE local_status IN ('created', 'completed') ";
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

        // آمارهای انبار پژواک
        $pezhvak_total_sales     = 0;
        $pezhvak_total_cost      = 0;
        $pezhvak_total_comm14    = 0;
        $pezhvak_total_debt      = 0;
        $pezhvak_settled_debt    = 0;
        $pezhvak_unsettled_debt  = 0;

        // آمارهای سایر انبارها
        $other_total_sales       = 0;
        $other_total_snapp_ded   = 0;
        $other_total_net_snapp   = 0;
        $other_total_cost        = 0;
        $other_total_profit      = 0;

        $store_comm_pct = floatval( WSC_Settings::get( 'store_commission_percent', 14 ) );

        foreach ( $orders as $ord ) {
            $items = json_decode( $ord->items_json, true );
            if ( ! is_array( $items ) ) {
                continue;
            }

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

                // ۱. اقلام انبار پژواک (مدل کارمزد توافقی از خرید به فروشگاه)
                if ( $wh_id === 2 ) {
                    $comm_14 = ( $store_comm_pct / 100 ) * $total_cost;
                    $store_debt = $total_cost + $comm_14; // بدهی به فروشگاه = بهای خرید + کارمزد سهم فروشگاه

                    $is_settled = (bool) $ord->store_settled;

                    $pezhvak_total_sales += ( $selling_price * $qty );
                    $pezhvak_total_cost  += $total_cost;
                    $pezhvak_total_comm14 += $comm_14;
                    $pezhvak_total_debt  += $store_debt;

                    if ( $is_settled ) {
                        $pezhvak_settled_debt += $store_debt;
                    } else {
                        $pezhvak_unsettled_debt += $store_debt;
                    }

                    // اعمال فیلتر تسویه
                    if ( $settled_filter === 'settled' && ! $is_settled ) continue;
                    if ( $settled_filter === 'unsettled' && $is_settled ) continue;

                    $pezhvak_rows[] = array(
                        'order_id'       => $ord->id,
                        'order_number'   => $ord->order_number,
                        'wc_order_id'    => $ord->wc_order_id,
                        'order_date'     => $ord->order_date,
                        'sku'            => $sku,
                        'name'           => $var_info ? $var_info['full_name'] : $sku,
                        'qty'            => $qty,
                        'selling_price'  => $selling_price,
                        'unit_cost'      => $unit_cost,
                        'total_cost'     => $total_cost,
                        'comm_14'        => $comm_14,
                        'store_debt'     => $store_debt,
                        'is_settled'     => $is_settled,
                        'settled_date'   => $ord->store_settled_date,
                        'notes'          => $ord->store_settlement_notes,
                    );
                } 
                // ۲. اقلام سایر انبارها (مدل سود و زیان فروش)
                else {
                    $claim_calc = WSC_FBS_Report_Page::calculate_snapp_claim_amount( $selling_price );
                    $snapp_deductions = ( $selling_price * $qty ) - ( $claim_calc * $qty );
                    $net_snapp_rev = ( $claim_calc * $qty );
                    $gross_profit = $net_snapp_rev - $total_cost;
                    $profit_margin = $net_snapp_rev > 0 ? ( $gross_profit / $net_snapp_rev ) * 100 : 0;

                    $other_total_sales     += ( $selling_price * $qty );
                    $other_total_snapp_ded += $snapp_deductions;
                    $other_total_net_snapp += $net_snapp_rev;
                    $other_total_cost      += $total_cost;
                    $other_total_profit    += $gross_profit;

                    $other_rows[] = array(
                        'order_number'    => $ord->order_number,
                        'wc_order_id'     => $ord->wc_order_id,
                        'order_date'      => $ord->order_date,
                        'warehouse_name'  => $wh_name,
                        'sku'             => $sku,
                        'name'            => $var_info ? $var_info['full_name'] : $sku,
                        'qty'             => $qty,
                        'selling_price'   => $selling_price * $qty,
                        'snapp_deductions'=> $snapp_deductions,
                        'net_snapp_rev'   => $net_snapp_rev,
                        'total_cost'      => $total_cost,
                        'gross_profit'    => $gross_profit,
                        'profit_margin'   => $profit_margin,
                    );
                }
            }
        }

        ?>
        <div class="wrap wsc-accounting-wrap">
            <h1 class="wp-heading-inline"><?php _e( 'حسابداری، تسویه فروشگاه و سود و زیان انبارها', 'woo-snappshop-connector' ); ?></h1>
            <p style="color:#64748b; font-size:13px; margin:4px 0 20px 0;">
                <?php _e( 'محاسبه بدهی و کارمزد فروشگاه برای انبار پژواک، و گزارش درآمد خالص، بهای تمام‌شده و سودآوری سایر انبارها در اسنپ‌شاپ.', 'woo-snappshop-connector' ); ?>
            </p>

            <!-- تب‌های ناوبری -->
            <h2 class="nav-tab-wrapper" style="margin-bottom: 20px;">
                <a href="<?php echo admin_url( 'admin.php?page=wsc-store-settlement&tab=pezhvak' ); ?>" class="nav-tab <?php echo $active_tab === 'pezhvak' ? 'nav-tab-active' : ''; ?>">
                    🏢 <?php printf( __( 'تسویه حساب انبار پژواک (کارمزد %s٪ از خرید)', 'woo-snappshop-connector' ), $store_comm_pct ); ?>
                </a>
                <a href="<?php echo admin_url( 'admin.php?page=wsc-store-settlement&tab=other_warehouses' ); ?>" class="nav-tab <?php echo $active_tab === 'other_warehouses' ? 'nav-tab-active' : ''; ?>">
                    📊 <?php _e( 'گزارش سود و زیان سایر انبارها (پاندا، ویانزا و...)', 'woo-snappshop-connector' ); ?>
                </a>
            </h2>

            <?php if ( $active_tab === 'pezhvak' ) : ?>
                <!-- کارت‌های آماری انبار پژواک -->
                <div class="wsc-stats-row">
                    <div class="wsc-stat-card">
                        <span class="wsc-stat-number"><?php echo wc_price( $pezhvak_total_sales ); ?></span>
                        <span class="wsc-stat-label"><?php _e( 'کل فروش ناخالص اسنپ', 'woo-snappshop-connector' ); ?></span>
                    </div>
                    <div class="wsc-stat-card">
                        <span class="wsc-stat-number"><?php echo wc_price( $pezhvak_total_cost ); ?></span>
                        <span class="wsc-stat-label"><?php _e( 'بهای خرید اولیه اقلام', 'woo-snappshop-connector' ); ?></span>
                    </div>
                    <div class="wsc-stat-card wsc-stat-card--info">
                        <span class="wsc-stat-number" style="color:#2563eb;"><?php echo wc_price( $pezhvak_total_comm14 ); ?></span>
                        <span class="wsc-stat-label"><?php printf( __( 'کارمزد %s٪ سهم فروشگاه', 'woo-snappshop-connector' ), $store_comm_pct ); ?></span>
                    </div>
                    <div class="wsc-stat-card wsc-stat-card--warning">
                        <span class="wsc-stat-number" style="color:#d97706;"><?php echo wc_price( $pezhvak_total_debt ); ?></span>
                        <span class="wsc-stat-label"><?php printf( __( 'کل بستانکاری فروشگاه (خرید+%s٪)', 'woo-snappshop-connector' ), $store_comm_pct ); ?></span>
                    </div>
                    <div class="wsc-stat-card wsc-stat-card--danger">
                        <span class="wsc-stat-number" style="color:#dc2626;"><?php echo wc_price( $pezhvak_unsettled_debt ); ?></span>
                        <span class="wsc-stat-label"><?php _e( 'مانده بدهی تسویه نشده', 'woo-snappshop-connector' ); ?></span>
                    </div>
                    <div class="wsc-stat-card wsc-stat-card--success">
                        <span class="wsc-stat-number" style="color:#059669;"><?php echo wc_price( $pezhvak_settled_debt ); ?></span>
                        <span class="wsc-stat-label"><?php _e( 'مبالغ تسویه شده', 'woo-snappshop-connector' ); ?></span>
                    </div>
                </div>

                <!-- فیلترها -->
                <form method="get" style="margin-bottom:15px; display:flex; gap:10px; align-items:center;">
                    <input type="hidden" name="page" value="wsc-store-settlement" />
                    <input type="hidden" name="tab" value="pezhvak" />
                    <select name="settled_status">
                        <option value=""><?php _e( 'همه وضعیت‌های تسویه', 'woo-snappshop-connector' ); ?></option>
                        <option value="unsettled" <?php selected( $settled_filter, 'unsettled' ); ?>><?php _e( 'فقط تسویه نشده‌ها (بدهی جاری)', 'woo-snappshop-connector' ); ?></option>
                        <option value="settled" <?php selected( $settled_filter, 'settled' ); ?>><?php _e( 'فقط تسویه شده‌ها', 'woo-snappshop-connector' ); ?></option>
                    </select>
                    <input type="date" name="start_date" value="<?php echo esc_attr( $start_date ); ?>" placeholder="از تاریخ" />
                    <input type="date" name="end_date" value="<?php echo esc_attr( $end_date ); ?>" placeholder="تا تاریخ" />
                    <?php submit_button( __( 'اعمال فیلتر', 'woo-snappshop-connector' ), 'button', false, false ); ?>
                    <?php if ( ! empty( $settled_filter ) || ! empty( $start_date ) || ! empty( $end_date ) ) : ?>
                        <a href="<?php echo admin_url( 'admin.php?page=wsc-store-settlement&tab=pezhvak' ); ?>" class="button"><?php _e( 'پاکسازی', 'woo-snappshop-connector' ); ?></a>
                    <?php endif; ?>
                </form>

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
                                    <?php _e( 'هیچ رکوردی برای انبار پژواک با این فیلترها یافت نشد.', 'woo-snappshop-connector' ); ?>
                                </td>
                            </tr>
                        <?php else : ?>
                            <?php foreach ( $pezhvak_rows as $row ) : ?>
                            <tr id="wsc-settle-row-<?php echo $row['order_id']; ?>">
                                <td>
                                    <strong>#<?php echo esc_html( $row['order_number'] ); ?></strong>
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
                                <td style="color:#2563eb; font-weight:600;"><?php echo wc_price( $row['comm_14'] ); ?></td>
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
                <!-- تب ۲: گزارش سود و زیان سایر انبارها -->
                <div class="wsc-stats-row">
                    <div class="wsc-stat-card">
                        <span class="wsc-stat-number"><?php echo wc_price( $other_total_sales ); ?></span>
                        <span class="wsc-stat-label"><?php _e( 'کل فروش سایر انبارها', 'woo-snappshop-connector' ); ?></span>
                    </div>
                    <div class="wsc-stat-card wsc-stat-card--warning">
                        <span class="wsc-stat-number" style="color:#d97706;"><?php echo wc_price( $other_total_snapp_ded ); ?></span>
                        <span class="wsc-stat-label"><?php _e( 'کل کسورات اسنپ', 'woo-snappshop-connector' ); ?></span>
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
                        <span class="wsc-stat-label"><?php _e( 'سود ناخالص کسب‌شده', 'woo-snappshop-connector' ); ?></span>
                    </div>
                </div>

                <!-- جدول سود و زیان سایر انبارها -->
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th style="width:110px;"><?php _e( 'شماره سفارش', 'woo-snappshop-connector' ); ?></th>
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
                                <td colspan="10" class="wsc-text-center" style="padding:25px;">
                                    <?php _e( 'هیچ رکوردی برای سایر انبارها یافت نشد.', 'woo-snappshop-connector' ); ?>
                                </td>
                            </tr>
                        <?php else : ?>
                            <?php foreach ( $other_rows as $row ) : ?>
                            <tr>
                                <td>
                                    <strong>#<?php echo esc_html( $row['order_number'] ); ?></strong>
                                </td>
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
            .wsc-accounting-wrap { max-width: 1300px; }
            .wsc-stats-row { display: flex; gap: 12px; margin-bottom: 20px; flex-wrap: wrap; }
            .wsc-stat-card { display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 14px 18px; border-radius: 8px; min-width: 140px; background: #fff; border: 1px solid #e2e8f0; flex: 1; }
            .wsc-stat-card--warning { border-color: #f59e0b; background: #fffbeb; }
            .wsc-stat-card--danger  { border-color: #ef4444; background: #fef2f2; }
            .wsc-stat-card--success { border-color: #10b981; background: #ecfdf5; }
            .wsc-stat-card--info    { border-color: #3b82f6; background: #eff6ff; }
            .wsc-stat-number { font-size: 18px; font-weight: 700; color: #1e293b; line-height: 1.2; }
            .wsc-stat-label  { font-size: 11px; color: #64748b; margin-top: 5px; }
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
