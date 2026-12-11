<?php
/**
 * فایل: includes/admin/class-wsc-order-list-page.php
 * صفحه لیست سفارشات اسنپ شاپ (با فیلتر، pagination، و ثبت تاریخ برگشت فیزیکی)
 * 
 * @package WooCommerce SnappShop Connector
 * @since 2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once WSC_PLUGIN_DIR . 'includes/orders/class-wsc-order-sync-repository.php';

class WSC_Order_List_Page {

    public function __construct() {
        // Constructor is kept empty as scripts and AJAX are registered globally or lazy-loaded
    }

    public function render_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( __( 'شما دسترسی کافی ندارید.', 'woo-snappshop-connector' ) );
        }

        if ( class_exists( 'WSC_License_Manager' ) && ! WSC_License_Manager::is_feature_enabled( 'order_sync' ) ) {
            echo '<div class="wrap"><h1>' . __( 'سفارشات اسنپ شاپ', 'woo-snappshop-connector' ) . '</h1>' . WSC_License_Manager::get_locked_notice_html( 'order_sync' ) . '</div>';
            return;
        }

        $repo = new WSC_Order_Sync_Repository();
        $v_repo = class_exists( 'WSC_Vendor_Repository' ) ? new WSC_Vendor_Repository() : null;
        $vendors = $v_repo ? $v_repo->get_all( false ) : array();
        $vendor_map = array();
        foreach ( $vendors as $v ) {
            $vendor_map[ (int) $v['id'] ] = $v;
        }

        $filters = array();
        if ( isset( $_GET['vendor_id'] ) && (int) $_GET['vendor_id'] > 0 ) {
            $filters['vendor_account_id'] = (int) $_GET['vendor_id'];
        }
        if ( isset( $_GET['local_status'] ) && $_GET['local_status'] ) {
            $filters['local_status'] = sanitize_text_field( $_GET['local_status'] );
        }
        if ( isset( $_GET['order_number'] ) && $_GET['order_number'] ) {
            $filters['order_number'] = sanitize_text_field( $_GET['order_number'] );
        }
        if ( isset( $_GET['return_received'] ) && in_array( $_GET['return_received'], array( 'yes', 'no' ) ) ) {
            $filters['return_received'] = $_GET['return_received'];
        }

        $per_page = 20;
        $page = isset( $_GET['paged'] ) ? max( 1, intval( $_GET['paged'] ) ) : 1;
        $result = $repo->get_orders( $filters, $per_page, $page );

        global $wpdb;
        $table_name = $wpdb->prefix . 'wsc_snapp_orders';
        $table_exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table_name ) ) === $table_name;
        $total_rows_raw = $table_exists ? $wpdb->get_var( "SELECT COUNT(*) FROM {$table_name}" ) : 0;
        $current_cursor = get_option( 'wsc_last_order_cursor', '' );
        ?>
        <div class="wrap">
            <h1 class="wp-heading-inline"><?php _e( 'سفارشات اسنپ شاپ', 'woo-snappshop-connector' ); ?></h1>
            <?php if ( ! empty( $vendors ) ) : ?>
                <select id="wsc-fetch-vendor-select" style="vertical-align:middle; margin:0 6px;">
                    <option value="0"><?php _e( 'دریافت از همه پنل‌های فعال', 'woo-snappshop-connector' ); ?></option>
                    <?php foreach ( $vendors as $v ) : ?>
                        <option value="<?php echo (int) $v['id']; ?>" <?php selected( isset( $_GET['vendor_id'] ) ? (int) $_GET['vendor_id'] : 0, (int) $v['id'] ); ?>>
                            <?php echo esc_html( $v['label'] . ' (' . $v['vendor_code'] . ')' ); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <button type="button" id="wsc-fetch-orders-btn" class="page-title-action"><?php _e( 'دریافت فوری سفارشات', 'woo-snappshop-connector' ); ?></button>
            <?php if ( ! class_exists( 'WSC_License_Manager' ) || WSC_License_Manager::is_feature_enabled( 'order_operations' ) ) : ?>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=wsc-order-operations' ) ); ?>" class="page-title-action"><?php _e( 'عملیات ارسال (اکسپرس / FBM / عادی / فروشنده)', 'woo-snappshop-connector' ); ?></a>
            <?php endif; ?>
            <span id="wsc-fetch-orders-progress" style="display:none; margin-right:10px; vertical-align: middle;">
                <span class="spinner is-active" style="float:none; margin-top:-3px; display: inline-block; visibility: visible;"></span>
                <span class="text" style="color: #666; font-size: 13px;"><?php _e( 'در حال دریافت رویدادها...', 'woo-snappshop-connector' ); ?></span>
            </span>
            <hr class="wp-header-end">

            <?php if ( empty( $result['items'] ) ) : ?>
                <div class="notice notice-info is-dismissible" style="margin-top: 15px;">
                    <p><strong><?php _e( 'راهنمای عیب‌یابی و وضعیت دیتابیس سفارشات:', 'woo-snappshop-connector' ); ?></strong></p>
                    <ul style="list-style-type: disc; margin-right: 20px;">
                        <li><?php printf( __( 'وضعیت جدول دیتابیس (%s): %s', 'woo-snappshop-connector' ), '<code>' . esc_html( $table_name ) . '</code>', $table_exists ? '<span style="color:green;font-weight:bold;">موجود و فعال</span>' : '<span style="color:red;font-weight:bold;">ناموجود!</span>' ); ?></li>
                        <li><?php printf( __( 'تعداد کل سفارشات ثبت شده در دیتابیس: %d', 'woo-snappshop-connector' ), $total_rows_raw ); ?></li>
                        <li><?php printf( __( 'مقدار توکن کرسر فعلی (Cursor): %s', 'woo-snappshop-connector' ), $current_cursor ? '<code>' . esc_html( $current_cursor ) . '</code>' : '<i>خالی (واکشی از قدیمی‌ترین سفارشات)</i>' ); ?></li>
                    </ul>
                    <?php if ( ! $table_exists ) : ?>
                        <p style="color:red; font-weight:bold;"><?php _e( 'هشدار: جدول سفارشات اسنپ‌شاپ در دیتابیس یافت نشد. لطفاً روی دکمه «دریافت فوری سفارشات» کلیک کنید تا جدول به طور خودکار بازسازی شود.', 'woo-snappshop-connector' ); ?></p>
                    <?php elseif ( $total_rows_raw == 0 ) : ?>
                        <p><?php _e( 'راهنمایی: در حال حاضر هیچ سفارشی در دیتابیس ذخیره نشده است. لطفاً روی دکمه «دریافت فوری سفارشات» کلیک کنید تا تمام سفارشات از اسنپ‌شاپ فراخوانی شوند.', 'woo-snappshop-connector' ); ?></p>
                    <?php else : ?>
                        <p><?php _e( 'راهنمایی: سفارشات در دیتابیس موجود هستند اما با فیلترهای اعمال‌شده مطابقت ندارند. لطفاً فیلترها را ریست کنید.', 'woo-snappshop-connector' ); ?></p>
                    <?php endif; ?>
                    <p style="margin-top: 15px; margin-bottom: 5px;">
                        <button type="button" id="wsc-debug-orders-btn" class="button button-secondary"><?php _e( 'تست و عیب‌یابی مستقیم ارتباط و واکشی خام API', 'woo-snappshop-connector' ); ?></button>
                    </p>
                </div>
            <?php endif; ?>

            <form method="get">
                <input type="hidden" name="page" value="wsc-order-list" />
                <div class="tablenav top">
                    <div class="alignleft actions">
                        <?php if ( ! empty( $vendors ) ) : ?>
                        <select name="vendor_id">
                            <option value=""><?php _e( 'همه پنل‌ها', 'woo-snappshop-connector' ); ?></option>
                            <?php foreach ( $vendors as $v ) : ?>
                                <option value="<?php echo (int) $v['id']; ?>" <?php selected( isset( $_GET['vendor_id'] ) ? (int) $_GET['vendor_id'] : 0, (int) $v['id'] ); ?>>
                                    <?php echo esc_html( $v['label'] . ' (' . $v['vendor_code'] . ')' ); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php endif; ?>
                        <select name="local_status">
                            <option value=""><?php _e( 'همه وضعیت‌ها', 'woo-snappshop-connector' ); ?></option>
                            <option value="pending" <?php selected( isset($_GET['local_status']) && $_GET['local_status'] == 'pending' ); ?>><?php _e( 'در انتظار', 'woo-snappshop-connector' ); ?></option>
                            <option value="created" <?php selected( isset($_GET['local_status']) && $_GET['local_status'] == 'created' ); ?>><?php _e( 'ایجاد شده در ووکامرس', 'woo-snappshop-connector' ); ?></option>
                            <option value="cancelled" <?php selected( isset($_GET['local_status']) && $_GET['local_status'] == 'cancelled' ); ?>><?php _e( 'لغو شده', 'woo-snappshop-connector' ); ?></option>
                            <option value="return_requested" <?php selected( isset($_GET['local_status']) && $_GET['local_status'] == 'return_requested' ); ?>><?php _e( 'مرجوعی درخواستی', 'woo-snappshop-connector' ); ?></option>
                            <option value="returned" <?php selected( isset($_GET['local_status']) && $_GET['local_status'] == 'returned' ); ?>><?php _e( 'مرجوعی تأیید شده', 'woo-snappshop-connector' ); ?></option>
                        </select>
                        <select name="return_received">
                            <option value=""><?php _e( 'وضعیت برگشت', 'woo-snappshop-connector' ); ?></option>
                            <option value="yes" <?php selected( isset($_GET['return_received']) && $_GET['return_received'] == 'yes' ); ?>><?php _e( 'برگشت ثبت شده', 'woo-snappshop-connector' ); ?></option>
                            <option value="no" <?php selected( isset($_GET['return_received']) && $_GET['return_received'] == 'no' ); ?>><?php _e( 'برگشت ثبت نشده', 'woo-snappshop-connector' ); ?></option>
                        </select>
                        <input type="text" name="order_number" placeholder="<?php esc_attr_e( 'شماره سفارش', 'woo-snappshop-connector' ); ?>" value="<?php echo isset($_GET['order_number']) ? esc_attr($_GET['order_number']) : ''; ?>" />
                        <button type="submit" class="button"><?php _e( 'فیلتر', 'woo-snappshop-connector' ); ?></button>
                    </div>
                </div>

                <table class="wp-list-table widefat fixed striped" style="margin-top: 10px;">
                    <thead>
                        <tr>
                            <th style="width: 120px;"><?php _e( 'شماره سفارش', 'woo-snappshop-connector' ); ?></th>
                            <th style="width: 110px;"><?php _e( 'پنل فروش', 'woo-snappshop-connector' ); ?></th>
                            <th style="width: 150px;"><?php _e( 'نام خریدار', 'woo-snappshop-connector' ); ?></th>
                            <th style="width: 135px;"><?php _e( 'تاریخ سفارش', 'woo-snappshop-connector' ); ?></th>
                            <th style="width: 110px;"><?php _e( 'وضعیت محلی', 'woo-snappshop-connector' ); ?></th>
                            <th style="width: 120px;"><?php _e( 'وضعیت اسنپ', 'woo-snappshop-connector' ); ?></th>
                            <th style="width: 110px;"><?php _e( 'سفارش ووکامرس', 'woo-snappshop-connector' ); ?></th>
                            <th style="width: 125px;"><?php _e( 'تاریخ برگشت فیزیکی', 'woo-snappshop-connector' ); ?></th>
                            <th><?php _e( 'اقدامات', 'woo-snappshop-connector' ); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ( $result['items'] as $order ) : 
                            $customer_name = '—';
                            if ( $order->wc_order_id ) {
                                $wc_order = wc_get_order( $order->wc_order_id );
                                if ( $wc_order ) {
                                    $c_name = trim( $wc_order->get_formatted_billing_full_name() );
                                    if ( ! empty( $c_name ) ) {
                                        $customer_name = $c_name;
                                    }
                                }
                            }

                            // آماده‌سازی اطلاعات غنی‌شده آیتم‌ها شامل نام محصول در ووکامرس برای مودال جزئیات
                            $items = json_decode( $order->items_json, true );
                            $enriched_items = array();
                            if ( is_array( $items ) ) {
                                foreach ( $items as $it ) {
                                    $sku = isset( $it['sku'] ) ? trim( $it['sku'] ) : '';
                                    if ( empty( $sku ) && ! empty( $it['vendor_product_info_id'] ) ) {
                                        $sku = $wpdb->get_var( $wpdb->prepare(
                                            "SELECT wc_variation_sku FROM {$wpdb->prefix}wsc_snappshop_mapping WHERE snapp_shop_id = %s",
                                            trim( $it['vendor_product_info_id'] )
                                        ) );
                                    }

                                    $product_name = 'محصول متناظر یافت نشد';
                                    $product_edit_url = '';
                                    if ( ! empty( $sku ) ) {
                                        $pid = wc_get_product_id_by_sku( $sku );
                                        if ( $pid ) {
                                            $prod = wc_get_product( $pid );
                                            if ( $prod ) {
                                                $product_name = $prod->get_name();
                                                $product_edit_url = get_edit_post_link( $prod->is_type('variation') ? $prod->get_parent_id() : $pid );
                                            }
                                        }
                                    }

                                    $it['sku'] = $sku ?: '---';
                                    $it['product_name'] = $product_name;
                                    $it['product_edit_url'] = $product_edit_url;
                                    $enriched_items[] = $it;
                                }
                            }
                        ?>
                        <?php
                            $row_vid = isset( $order->vendor_account_id ) ? (int) $order->vendor_account_id : 1;
                            $row_vendor = isset( $vendor_map[ $row_vid ] ) ? $vendor_map[ $row_vid ] : null;
                        ?>
                        <tr>
                            <td><strong>#<?php echo esc_html( $order->order_number ); ?></strong></td>
                            <td>
                                <?php if ( $row_vendor ) : ?>
                                    <span style="display:inline-block; background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe; border-radius:4px; padding:2px 6px; font-size:11px; font-weight:600;"><?php echo esc_html( $row_vendor['label'] ); ?></span>
                                <?php else : ?>
                                    <span style="color:#64748b; font-size:11px;">#<?php echo $row_vid; ?></span>
                                <?php endif; ?>
                            </td>
                            <td><strong style="color: #1e293b;"><?php echo esc_html( $customer_name ); ?></strong></td>
                            <td><?php echo esc_html( $order->order_date ); ?></td>
                            <td><?php echo esc_html( $order->local_status ); ?></td>
                            <td><?php echo esc_html( $order->snapp_status ); ?></td>
                            <td>
                                <?php if ( $order->wc_order_id ) : ?>
                                    <a href="<?php echo get_edit_post_link( $order->wc_order_id ); ?>" target="_blank" style="font-weight:bold;">#<?php echo $order->wc_order_id; ?></a>
                                <?php else : ?>
                                    <span class="error"><?php _e( 'ایجاد نشد', 'woo-snappshop-connector' ); ?></span>
                                <?php endif; ?>
                                <?php if ( $order->sync_errors ) :
                                    $err_lines = array_values( array_unique( array_filter( array_map( 'trim', explode( "\n", $order->sync_errors ) ) ) ) );
                                    $err_title = mb_substr( implode( ' | ', $err_lines ), 0, 300 );
                                ?>
                                    <span class="dashicons dashicons-warning" title="<?php echo esc_attr( $err_title ); ?>" style="color:#d97706; vertical-align:middle;"></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ( ! empty( $order->is_damaged ) ) : ?>
                                    <span style="color:#dc2626; font-weight:bold; font-size:11px; display:block;">[کالای معیوب]</span>
                                    <a href="<?php echo admin_url( 'admin.php?page=wsc-claims&s=' . urlencode( $order->order_number ) ); ?>" style="font-size:11px; color:#2563eb;">پیگیری خسارت &larr;</a>
                                <?php elseif ( $order->return_received_date ) : ?>
                                    <?php echo esc_html( $this->gregorian_to_jalali( $order->return_received_date ) ); ?>
                                <?php else : ?>
                                    <input type="text" class="wsc-jalali-input" data-order-id="<?php echo $order->id; ?>" placeholder="1405-03-29" style="width:90px;" />
                                    <button class="button wsc-set-return" data-order-id="<?php echo $order->id; ?>" title="ثبت بازگشت کالای سالم">ثبت</button>
                                <?php endif; ?>
                            </td>
                            <td>
                                <a href="#" class="wsc-view-order-details button button-secondary button-small" data-order-id="<?php echo $order->id; ?>" data-ordernum="<?php echo esc_attr( $order->order_number ); ?>" data-customer="<?php echo esc_attr( $customer_name ); ?>" data-total="<?php echo esc_attr( $order->total_amount ); ?>" data-items="<?php echo esc_attr( wp_json_encode( $enriched_items ) ); ?>"><?php _e( 'مشاهده جزئیات', 'woo-snappshop-connector' ); ?></a>
                                <?php if ( empty( $order->wc_order_id ) && $order->snapp_status === 'NEW_ORDER' ) : ?>
                                    <br><button type="button" class="button button-primary button-small wsc-retry-wc-order" data-ordernum="<?php echo esc_attr( $order->order_number ); ?>" style="margin-top:4px;"><?php _e( 'ثبت مجدد در ووکامرس', 'woo-snappshop-connector' ); ?></button>
                                <?php endif; ?>
                                <?php if ( empty( $order->is_damaged ) && in_array( $order->local_status, array( 'cancelled', 'returned', 'return_requested' ), true ) ) : ?>
                                    <br><a href="<?php echo admin_url( 'admin.php?page=wsc-claims' ); ?>" style="color:#b91c1c; font-size:11px; margin-top:3px; display:inline-block;"><?php _e( '+ اعلام خرابی / خسارت', 'woo-snappshop-connector' ); ?></a>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>

                <div class="tablenav">
                    <div class="tablenav-pages">
                        <?php
                        echo paginate_links( array(
                            'total' => ceil( $result['total'] / $per_page ),
                            'current' => $page,
                            'format' => '&paged=%#%',
                            'add_args' => array(
                                'vendor_id' => isset($_GET['vendor_id']) ? $_GET['vendor_id'] : '',
                                'local_status' => isset($_GET['local_status']) ? $_GET['local_status'] : '',
                                'order_number' => isset($_GET['order_number']) ? $_GET['order_number'] : '',
                                'return_received' => isset($_GET['return_received']) ? $_GET['return_received'] : '',
                            ),
                        ) );
                        ?>
                    </div>
                </div>
            </form>
        </div>

        <!-- Modal for showing order details -->
        <div id="wsc-order-details-modal" style="display:none; position:fixed; z-index:99999; left:0; top:0; width:100%; height:100%; overflow:auto; background-color:rgba(0,0,0,0.5);">
            <div style="background-color:#fefefe; margin:5% auto; padding:25px; border:1px solid #cbd5e1; width:75%; max-width:950px; border-radius:8px; box-shadow: 0 10px 25px rgba(0,0,0,0.3); direction:rtl; text-align:right; font-family:tahoma,sans-serif; position:relative;">
                <span class="wsc-close-modal" style="color:#64748b; position:absolute; left:20px; top:15px; font-size:28px; font-weight:bold; cursor:pointer; line-height:1;">&times;</span>
                <h2 id="wsc-modal-title" style="margin-top:0; border-bottom:2px solid #e2e8f0; padding-bottom:12px; font-size:18px; color:#1e293b;">جزئیات سفارش</h2>
                <div id="wsc-modal-body" style="margin-top:15px;">
                    <!-- Table of items will be inserted here -->
                </div>
            </div>
        </div>

        <script type="text/javascript">
        jQuery(document).ready(function($) {
            // ثبت تاریخ برگشت فیزیکی سفارش
            $('.wsc-set-return').on('click', function() {
                var btn = $(this);
                var orderId = btn.data('order-id');
                var date = btn.siblings('.wsc-jalali-input').val();
                if (!date) return;
                
                btn.prop('disabled', true);
                $.post(wsc_order_ajax.ajax_url, {
                    action: 'wsc_set_return_date',
                    nonce: wsc_order_ajax.nonce,
                    order_id: orderId,
                    return_date: date
                }, function(res) {
                    btn.prop('disabled', false);
                    if (res.success) {
                        location.reload();
                    } else {
                        var errMsg = (res.data && res.data.message) ? res.data.message : 'خطا در ثبت تاریخ برگشت';
                        alert('خطا: ' + errMsg);
                    }
                }).fail(function() {
                    btn.prop('disabled', false);
                    alert('خطا در ارتباط با سرور.');
                });
            });

            // مشاهده جزئیات سفارش
            $('.wsc-view-order-details').on('click', function(e) {
                e.preventDefault();
                var link = $(this);
                var orderNum = link.data('ordernum');
                var customer = link.data('customer');
                var total = link.data('total');
                var itemsRaw = link.data('items');
                
                var titleText = 'جزئیات سفارش اسنپ‌شاپ #' + orderNum;
                if (customer && customer !== '—') {
                    titleText += ' <span style="font-size:14px; font-weight:normal; color:#475569; margin-right:15px;">(خریدار: <strong style="color:#0f172a;">' + customer + '</strong>)</span>';
                }
                $('#wsc-modal-title').html(titleText);
                
                var html = '<table class="wp-list-table widefat fixed striped" style="margin-top:15px; direction:rtl; text-align:right;">';
                html += '<thead><tr>' +
                    '<th style="font-weight:bold;text-align:right;width:38%;">نام محصول در ووکامرس</th>' +
                    '<th style="font-weight:bold;text-align:right;width:18%;">کد محصول (SKU)</th>' +
                    '<th style="font-weight:bold;text-align:center;width:10%;">تعداد</th>' +
                    '<th style="font-weight:bold;text-align:center;width:10%;">لغو شده</th>' +
                    '<th style="font-weight:bold;text-align:right;width:14%;">قیمت نهایی</th>' +
                    '<th style="font-weight:bold;text-align:center;width:10%;">وضعیت</th>' +
                '</tr></thead>';
                html += '<tbody>';
                
                try {
                    var items = typeof itemsRaw === 'object' ? itemsRaw : JSON.parse(itemsRaw);
                    if (items && items.length > 0) {
                        $.each(items, function(i, item) {
                            var sku = item.sku ? item.sku : '---';
                            var pName = item.product_name ? item.product_name : 'نامشخص';
                            if (item.product_edit_url) {
                                pName = '<a href="' + item.product_edit_url + '" target="_blank" style="text-decoration:none; font-weight:600; color:#2563eb;">' + pName + ' <span class="dashicons dashicons-external" style="font-size:13px; text-decoration:none; vertical-align:middle;"></span></a>';
                            }
                            var qty = item.quantity !== undefined ? item.quantity : 1;
                            var canceledQty = item.canceled_quantity !== undefined ? item.canceled_quantity : 0;
                            var price = item.final_price ? parseInt(item.final_price).toLocaleString('fa-IR') + ' ریال' : '0';
                            var status = item.item_status ? item.item_status : 'CONFIRMED';
                            
                            html += '<tr>';
                            html += '<td style="vertical-align:middle;">' + pName + '</td>';
                            html += '<td style="vertical-align:middle;"><code style="font-weight:bold; background:#f1f5f9; padding:2px 6px; border-radius:4px; font-size:12px;">' + sku + '</code></td>';
                            html += '<td style="vertical-align:middle; text-align:center;">' + qty + '</td>';
                            html += '<td style="vertical-align:middle; text-align:center;' + (canceledQty > 0 ? 'color:#dc2626;font-weight:bold;' : '') + '">' + canceledQty + '</td>';
                            html += '<td style="vertical-align:middle;">' + price + '</td>';
                            html += '<td style="vertical-align:middle; text-align:center;"><span class="badge" style="background:#e2e8f0; padding:2px 6px; border-radius:3px; font-size:11px;">' + status + '</span></td>';
                            html += '</tr>';
                        });
                    } else {
                        html += '<tr><td colspan="6" style="text-align:center;">هیچ آیتمی یافت نشد.</td></tr>';
                    }
                } catch(err) {
                    html += '<tr><td colspan="6" style="text-align:center; color:red;">خطا در خواندن اطلاعات آیتم‌ها: ' + err.message + '</td></tr>';
                }
                
                html += '</tbody></table>';
                html += '<div style="margin-top:20px; padding:10px 15px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:5px; font-weight:bold; font-size:14px; text-align:left; direction:rtl;">جمع کل فاکتور: ' + parseInt(total).toLocaleString('fa-IR') + ' ریال</div>';
                
                $('#wsc-modal-body').html(html);
                $('#wsc-order-details-modal').show();
            });

            $('.wsc-close-modal').on('click', function() {
                $('#wsc-order-details-modal').hide();
            });

            $(window).on('click', function(e) {
                if ($(e.target).is('#wsc-order-details-modal')) {
                    $('#wsc-order-details-modal').hide();
                }
            });

            // دریافت فوری سفارشات
            $('#wsc-fetch-orders-btn').on('click', function() {
                var btn = $(this);
                var progress = $('#wsc-fetch-orders-progress');
                
                btn.prop('disabled', true);
                progress.show();
                
                $.post(wsc_order_ajax.ajax_url, {
                    action: 'wsc_fetch_order_events_immediate',
                    nonce: wsc_order_ajax.nonce,
                    vendor_account_id: $('#wsc-fetch-vendor-select').length ? $('#wsc-fetch-vendor-select').val() : 0
                }, function(res) {
                    btn.prop('disabled', false);
                    progress.hide();
                    if (res.success) {
                        alert(res.data.message || 'سفارشات با موفقیت دریافت و همگام‌سازی شدند.');
                        location.reload();
                    } else {
                        var errMsg = (res.data && res.data.message) ? res.data.message : (res.data || 'خطا در دریافت سفارشات');
                        alert('خطا: ' + errMsg);
                    }
                }).fail(function() {
                    btn.prop('disabled', false);
                    progress.hide();
                    alert('خطا در ارتباط با سرور.');
                });
            });

            // ثبت مجدد سفارش معلق در ووکامرس
            $('.wsc-retry-wc-order').on('click', function() {
                var btn = $(this);
                var orderNum = btn.data('ordernum');
                btn.prop('disabled', true).text('در حال ثبت...');

                $.post(wsc_order_ajax.ajax_url, {
                    action: 'wsc_retry_wc_order',
                    nonce: wsc_order_ajax.nonce,
                    order_number: orderNum
                }, function(res) {
                    if (res.success) {
                        alert(res.data.message || 'سفارش با موفقیت در ووکامرس ثبت شد.');
                        location.reload();
                    } else {
                        btn.prop('disabled', false).text('ثبت مجدد در ووکامرس');
                        var errMsg = (res.data && res.data.message) ? res.data.message : 'خطا در ثبت سفارش';
                        alert('خطا: ' + errMsg);
                    }
                }).fail(function() {
                    btn.prop('disabled', false).text('ثبت مجدد در ووکامرس');
                    alert('خطا در ارتباط با سرور.');
                });
            });

            // تست و عیب‌یابی مستقیم ارتباط و واکشی خام API
            $('#wsc-debug-orders-btn').on('click', function() {
                var btn = $(this);
                btn.prop('disabled', true).text('در حال تست ارتباط و دریافت داده از سرور اسنپ شاپ...');
                
                $.post(wsc_order_ajax.ajax_url, {
                    action: 'wsc_debug_orders_api',
                    nonce: wsc_order_ajax.nonce,
                    vendor_account_id: $('#wsc-fetch-vendor-select').length ? $('#wsc-fetch-vendor-select').val() : 0
                }, function(res) {
                    btn.prop('disabled', false).text('تست و عیب‌یابی مستقیم ارتباط و واکشی خام API');
                    if (res.success) {
                        var msg = "=========================================================\n";
                        msg += "       گزارش عیب‌یابی و پاسخ‌های خام دریافتی از اسنپ شاپ\n";
                        msg += "=========================================================\n\n";
                        
                        msg += "1. پاسخ خام اندپوینت رویدادها (GET .../orders/events) بدون نشانگر:\n";
                        msg += "---------------------------------------------------------\n";
                        msg += JSON.stringify(res.data.events_raw, null, 2) + "\n\n";
                        
                        msg += "2. پاسخ خام اندپوینت کل لیست سفارشات (GET .../orders) بدون نشانگر:\n";
                        msg += "---------------------------------------------------------\n";
                        msg += JSON.stringify(res.data.orders_raw, null, 2) + "\n\n";
                        
                        msg += "3. پاسخ خام اندپوینت لیست سفارشات بازه زمانی (دیروز و امروز):\n";
                        msg += "بازه زمانی تست شده: " + JSON.stringify(res.data.dates_used) + "\n";
                        msg += "---------------------------------------------------------\n";
                        msg += JSON.stringify(res.data.orders_date_raw, null, 2);
                        
                        // باز کردن پنجره جدید و چاپ اطلاعات جهت کپی کردن راحت توسط کاربر
                        var debugWin = window.open("", "_blank");
                        if (debugWin) {
                            debugWin.document.write("<html><head><title>SnappShop API Debugger</title></head><body style='background:#1e1e1e;color:#d4d4d4;padding:20px;font-family:monospace;line-height:1.5;'>");
                            debugWin.document.write("<h2>گزارش عیب‌یابی زنده API سفارشات اسنپ شاپ</h2>");
                            debugWin.document.write("<p style='color:#a8a8a8;'>این گزارش شامل پاسخ مستقیم سرور اسنپ شاپ است. می‌توانید محتوای زیر را کپی کرده و به پشتیبانی ارسال نمایید.</p>");
                            debugWin.document.write("<textarea style='width:100%;height:85%;background:#2d2d2d;color:#9cdcfe;border:1px solid #3c3c3c;padding:15px;font-family:monospace;' readonly>" + msg.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;") + "</textarea>");
                            debugWin.document.write("</body></html>");
                            debugWin.document.close();
                        } else {
                            alert("پنجره پاپ‌آپ مسدود شد! لطفاً دسترسی پاپ‌آپ مرورگر خود را فعال کنید.");
                        }
                    } else {
                        var errMsg = (res.data && res.data.message) ? res.data.message : 'خطا در ارتباط با سرور';
                        alert('خطا: ' + errMsg);
                    }
                }).fail(function() {
                    btn.prop('disabled', false).text('تست و عیب‌یابی مستقیم ارتباط و واکشی خام API');
                    alert('خطا در ارتباط با سرور.');
                });
            });
        });
        </script>
        <?php
    }

    /**
     * تبدیل تاریخ میلادی به شمسی
     */
    private function gregorian_to_jalali( $date_str ) {
        if ( empty( $date_str ) || $date_str === '0000-00-00' ) {
            return '';
        }
        $parts = explode( '-', $date_str );
        if ( count( $parts ) !== 3 ) {
            return $date_str;
        }
        $gy = intval( $parts[0] );
        $gm = intval( $parts[1] );
        $gd = intval( $parts[2] );

        $g_d_m = array( 0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 335 );
        $gy2 = ( $gm > 2 ) ? ( $gy + 1 ) : $gy;
        $g_day_no = 365 * $gy + intval( ( $gy2 + 3 ) / 4 ) - intval( ( $gy2 + 99 ) / 100 ) + intval( ( $gy2 + 399 ) / 400 ) - 80 + $gd + $g_d_m[ $gm - 1 ];
        $jy = 979 + 33 * intval( $g_day_no / 12053 ) + 4 * intval( ( $g_day_no % 12053 ) / 1461 );
        $g_day_no %= 12053;
        if ( $g_day_no >= 366 ) {
            $jy += intval( ( $g_day_no - 1 ) / 365 );
            $g_day_no = ( $g_day_no - 1 ) % 365;
        }
        $jm = ( $g_day_no < 186 ) ? ( 1 + intval( $g_day_no / 31 ) ) : ( 7 + intval( ( $g_day_no - 186 ) / 30 ) );
        $jd = 1 + ( ( $g_day_no < 186 ) ? ( $g_day_no % 31 ) : ( ( $g_day_no - 186 ) % 30 ) );

        return sprintf( '%04d-%02d-%02d', $jy, $jm, $jd );
    }

    /**
     * تبدیل تاریخ شمسی به میلادی
     */
    private function jalali_to_gregorian( $date_str ) {
        $date_str = str_replace( '/', '-', $date_str );
        $parts = explode( '-', $date_str );
        if ( count( $parts ) !== 3 ) {
            return false;
        }
        $jy = intval( $parts[0] );
        $jm = intval( $parts[1] );
        $jd = intval( $parts[2] );

        if ( $jy < 1300 || $jy > 1500 || $jm < 1 || $jm > 12 || $jd < 1 || $jd > 31 ) {
            return false;
        }

        $jy -= 979;
        $jm -= 1;
        $jd -= 1;
        $j_day_no = 365 * $jy + intval( $jy / 33 ) * 8 + intval( ( $jy % 33 + 3 ) / 4 );
        for ( $i = 0; $i < $jm; ++$i ) {
            $j_day_no += ( $i < 6 ) ? 31 : 30;
        }
        $j_day_no += $jd;
        $g_day_no = $j_day_no + 79;
        $gy = 1600 + 400 * intval( $g_day_no / 146097 );
        $g_day_no %= 146097;
        $leap = 1;
        if ( $g_day_no >= 36525 ) {
            $g_day_no--;
            $gy += 100 * intval( $g_day_no / 36524 );
            $g_day_no %= 36524;
            if ( $g_day_no >= 365 ) {
                $g_day_no++;
            } else {
                $leap = 0;
            }
        }
        $gy += 4 * intval( $g_day_no / 1461 );
        $g_day_no %= 1461;
        if ( $g_day_no >= 366 ) {
            $leap = 0;
            $g_day_no--;
            $gy += intval( $g_day_no / 365 );
            $g_day_no %= 365;
        }
        $i = 0;
        $g_d_m = array( 0, 31, 28 + $leap, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31 );
        while ( $g_day_no >= $g_d_m[ $i ] ) {
            $g_day_no -= $g_d_m[ $i ];
            $i++;
        }
        $gm = $i;
        $gd = $g_day_no + 1;

        return sprintf( '%04d-%02d-%02d', $gy, $gm, $gd );
    }

    /**
     * تبدیل اعداد فارسی به انگلیسی
     */
    private function convert_persian_digits( $string ) {
        $persian = array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' );
        $arabic  = array( '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩' );
        $num     = array( '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' );
        $string  = str_replace( $persian, $num, $string );
        return str_replace( $arabic, $num, $string );
    }

    /**
     * AJAX handler برای ثبت تاریخ برگشت فیزیکی (با پشتیبانی از تاریخ شمسی)
     */
    public function ajax_set_return_date() {
        check_ajax_referer( 'wsc_order_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die();
        }
        $order_id = intval( $_POST['order_id'] );
        $date_input = sanitize_text_field( $_POST['return_date'] );
        
        $date_cleaned = $this->convert_persian_digits( $date_input );
        $miladi_date = $this->jalali_to_gregorian( $date_cleaned );
        
        if ( ! $miladi_date ) {
            wp_send_json_error( array( 'message' => 'فرمت تاریخ شمسی نامعتبر است. لطفاً تاریخ را به صورت YYYY-MM-DD وارد کنید (مثال: 1405-03-29).' ) );
        }
        
        $repo = new WSC_Order_Sync_Repository();
        $result = $repo->update_return_received_date( $order_id, $miladi_date );
        if ( $result ) {
            wp_send_json_success();
        } else {
            wp_send_json_error( array( 'message' => 'خطا در ذخیره در دیتابیس.' ) );
        }
    }
}