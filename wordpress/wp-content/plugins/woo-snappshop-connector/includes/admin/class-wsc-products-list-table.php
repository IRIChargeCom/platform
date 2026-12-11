<?php
// File: woo-snappshop-connector/includes/admin/class-wsc-products-list-table.php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
// ✅ بارگذاری کلاس WP_List_Table اگر قبلاً بارگذاری نشده باشد
if ( ! class_exists( 'WP_List_Table' ) ) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * کلاس WP_List_Table برای نمایش محصولات قابل همگام‌سازی با اسنپ شاپ
 * با پشتیب از JOIN مستقیم برای فیلترهای has_snapp / no_snapp (کارایی بالا در دیتاست بزرگ)
 * 
 * @since 2.0.0
 */
class WSC_Products_List_Table extends WP_List_Table {

    /**
     * @var WSC_Mapping_Repository
     */
    private $mapping_repo;

    /**
     * @var WSC_Product_Manager
     */
    private $product_manager;

    /**
     * @var array کش برای Snapp IDها
     */
    private $snapp_ids_cache = array();

    /**
     * @var array کالاهای امانی (FBS)
     */
    private $fbs_inventory = array();

    /**
     * @var int پنل فیلترشده (0 = همه پنل‌ها)
     */
    private $vendor_id = 0;

    /**
     * @var array اطلاعات پنل‌ها بر اساس ID
     */
    private $vendor_map = array();

    /**
     * Constructor
     */
    public function __construct() {
        parent::__construct( array(
            'singular' => 'product',
            'plural'   => 'products',
            'ajax'     => false,
        ) );

        $plugin = WSC_Plugin::get_instance();
        $this->mapping_repo   = new WSC_Mapping_Repository();
        $this->product_manager = $plugin->get_product_manager();
        $this->vendor_id      = isset( $_REQUEST['vendor_id'] ) ? (int) $_REQUEST['vendor_id'] : 0;

        if ( class_exists( 'WSC_Vendor_Repository' ) ) {
            $v_repo = new WSC_Vendor_Repository();
            foreach ( $v_repo->get_all( false ) as $v ) {
                $this->vendor_map[ (int) $v['id'] ] = $v;
            }
        }
    }

    /**
     * دریافت Snapp ID با کش (بر اساس پنل فیلترشده)
     */
    private function get_cached_snapp_ids( $sku ) {
        if ( ! isset( $this->snapp_ids_cache[ $sku ] ) ) {
            if ( $this->vendor_id > 0 ) {
                $by_sku = $this->mapping_repo->get_mappings_for_skus( array( $sku ), $this->vendor_id );
                $ids    = array();
                if ( ! empty( $by_sku[ $sku ] ) ) {
                    foreach ( $by_sku[ $sku ] as $m ) {
                        $ids[] = $m['snapp_shop_id'];
                    }
                }
                $this->snapp_ids_cache[ $sku ] = $ids;
            } else {
                $this->snapp_ids_cache[ $sku ] = $this->mapping_repo->get_snapp_ids_for_sku( $sku );
            }
        }
        return $this->snapp_ids_cache[ $sku ];
    }

    /**
     * ستون‌های جدول
     */
    public function get_columns() {
        return array(
            'cb'               => '<input type="checkbox" />',
            'name'             => __( 'نام محصول', 'woo-snappshop-connector' ),
            'sku'              => __( 'SKU', 'woo-snappshop-connector' ),
            'snapp_ids'        => __( 'Snapp ID', 'woo-snappshop-connector' ),
            'price'            => __( 'قیمت', 'woo-snappshop-connector' ),
            'stock'            => __( 'موجودی', 'woo-snappshop-connector' ),
            'last_sync_status' => __( 'وضعیت آخرین همگام‌سازی', 'woo-snappshop-connector' ),
            'sync_button'      => __( 'عملیات', 'woo-snappshop-connector' ),
        );
    }

    /**
     * ستون‌های قابل مرتب‌سازی
     */
    protected function get_sortable_columns() {
        return array(
            'name'  => array( 'name', false ),
            'sku'   => array( 'sku', false ),
            'price' => array( 'price', false ),
            'stock' => array( 'stock', false ),
        );
    }

    /**
     * ستون checkbox
     */
    protected function column_cb( $item ) {
        return sprintf( '<input type="checkbox" name="product_ids[]" value="%d" />', $item['ID'] );
    }

    /**
     * ستون نام محصول (لینک به ویرایش)
     */
    protected function column_name( $item ) {
        $edit_link = get_edit_post_link( $item['ID'] );
        $sku = $item['sku'];
        $has_fbs = isset( $this->fbs_inventory[ $sku ] ) && $this->fbs_inventory[ $sku ] > 0;
        
        $output = sprintf( '<a href="%s">%s</a>', esc_url( $edit_link ), esc_html( $item['name'] ) );
        if ( $has_fbs ) {
            $output .= ' <span style="color: #d97706; font-weight: bold; background-color: #fffbeb; padding: 2px 6px; border-radius: 4px; font-size: 10px; margin-right: 5px; display: inline-block; border: 1px solid #ffe8cc;">' . __( 'امانی (FBS)', 'woo-snappshop-connector' ) . '</span>';
        }
        return $output;
    }

    /**
     * ستون SKU
     */
    protected function column_sku( $item ) {
        return esc_html( $item['sku'] );
    }

    /**
     * ستون Snapp ID (با برچسب پنل و کنترل Active-only)
     */
    protected function column_snapp_ids( $item ) {
        if ( ! empty( $item['mappings'] ) ) {
            $core_ok     = ! class_exists( 'WSC_License_Manager' ) || WSC_License_Manager::is_feature_enabled( 'core_sync' );
            $mv_ok       = ! class_exists( 'WSC_License_Manager' ) || WSC_License_Manager::is_feature_enabled( 'multi_vendor' );
            $primary_vid = class_exists( 'WSC_Vendor_Repository' ) ? (int) ( new WSC_Vendor_Repository() )->get_default_vendor_id() : 1;
            $parts       = array();

            foreach ( $item['mappings'] as $map ) {
                $vid         = isset( $map['vendor_account_id'] ) ? (int) $map['vendor_account_id'] : 1;
                $v_lbl       = isset( $this->vendor_map[ $vid ] ) ? $this->vendor_map[ $vid ]['label'] : '#' . $vid;
                $is_active   = ! isset( $map['snapp_active'] ) || ! empty( $map['snapp_active'] );
                $next_active = $is_active ? 0 : 1;

                $prefix = ( count( $this->vendor_map ) > 1 && $this->vendor_id === 0 )
                    ? '<span style="font-size:10px; color:#1d4ed8; font-weight:600;">[' . esc_html( $v_lbl ) . ']</span> '
                    : '';

                $status_badge = $is_active
                    ? '<span class="wsc-active-badge" style="color:#15803d; background:#dcfce7; padding:1px 5px; border-radius:3px; font-size:10px; font-weight:600;">فعال</span>'
                    : '<span class="wsc-active-badge" style="color:#b91c1c; background:#fee2e2; padding:1px 5px; border-radius:3px; font-size:10px; font-weight:600;">غیرفعال</span>';

                $toggle_btn = '';
                $can_toggle = $core_ok && ( $mv_ok || $vid === $primary_vid );
                if ( $can_toggle ) {
                    $toggle_btn = sprintf(
                        ' <button type="button" class="button button-small wsc-toggle-active-btn" data-snapp-id="%s" data-vendor-id="%d" data-next-active="%d" style="font-size:10px; line-height:18px; min-height:20px; padding:0 5px;">%s</button>',
                        esc_attr( $map['snapp_shop_id'] ),
                        $vid,
                        $next_active,
                        $is_active ? __( 'غیرفعال کن', 'woo-snappshop-connector' ) : __( 'فعال کن', 'woo-snappshop-connector' )
                    );
                }

                $parts[] = '<div style="margin-bottom:4px;">' . $prefix . '<code>' . esc_html( $map['snapp_shop_id'] ) . '</code> ' . $status_badge . $toggle_btn . '</div>';
            }
            return implode( '', $parts );
        }
        $snapp_ids = $this->get_cached_snapp_ids( $item['sku'] );
        if ( empty( $snapp_ids ) ) {
            return '<span style="color:orange;">' . __( 'بدون Snapp ID', 'woo-snappshop-connector' ) . '</span>';
        }
        return '<code>' . esc_html( implode( '</code>, <code>', $snapp_ids ) ) . '</code>';
    }

    /**
     * محاسبه قیمت پایه مورد انتظار یک پنل برای مقایسه
     */
    private function get_expected_vendor_base_price( $item, $vid ) {
        $vid        = max( 1, (int) $vid );
        $primary_id = class_exists( 'WSC_Vendor_Repository' ) ? (int) ( new WSC_Vendor_Repository() )->get_default_vendor_id() : 1;
        $manual_val = get_post_meta( $item['ID'], '_snappshop_manual_price_' . $vid, true );
        if ( ( empty( $manual_val ) || ! is_numeric( $manual_val ) || $manual_val <= 0 ) && $vid === $primary_id ) {
            $manual_val = get_post_meta( $item['ID'], '_snappshop_manual_price', true );
        }
        if ( ! empty( $manual_val ) && is_numeric( $manual_val ) && $manual_val > 0 ) {
            return (int) round( floatval( $manual_val ), -2 );
        }
        $pct = isset( $this->vendor_map[ $vid ] )
            ? (float) $this->vendor_map[ $vid ]['default_price_percent']
            : (float) WSC_Settings::get( 'default_price_percent', 0 );
        $raw_price = isset( $item['raw_price'] ) ? (float) $item['raw_price'] : (float) $item['price'];
        if ( $pct > 0 ) {
            return (int) round( $raw_price * ( 1 + ( $pct / 100 ) ), -2 );
        }
        return (int) round( $raw_price, -2 );
    }

    /**
     * ستون قیمت
     */
    protected function column_price( $item ) {
        $woo_price = $item['price'];
        $output = '<div><strong>' . __( 'ووکامرس (پنل اصلی):', 'woo-snappshop-connector' ) . '</strong> ' . wc_price( $woo_price ) . '</div>';
        
        if ( ! empty( $item['mappings'] ) ) {
            $snapp_prices = array();
            $today = current_time( 'Y-m-d' );
            foreach ( $item['mappings'] as $map ) {
                $vid            = isset( $map['vendor_account_id'] ) ? (int) $map['vendor_account_id'] : 1;
                $v_lbl          = isset( $this->vendor_map[ $vid ] ) ? $this->vendor_map[ $vid ]['label'] : '#' . $vid;
                $snapp_price    = $map['snapp_price'];
                $expected_price = $this->get_expected_vendor_base_price( $item, $vid );
                $has_active_discount = ! empty( $map['discount_enabled'] ) && ! empty( $map['special_price'] ) && ( empty( $map['special_price_end_at'] ) || $map['special_price_end_at'] >= $today );
                if ( $has_active_discount && ! empty( $map['discount_price_markup_percent'] ) && (float) $map['discount_price_markup_percent'] > 0 ) {
                    $expected_price = (int) round( $expected_price * ( 1 + ( (float) $map['discount_price_markup_percent'] / 100 ) ) );
                }
                $has_mismatch = ( (int) $snapp_price !== $expected_price );
                $style = $has_mismatch ? 'color: #d63638; font-weight: bold; background-color: #fcf0f1; padding: 2px 6px; border-radius: 4px; display: inline-block;' : '';
                $v_tag = ( count( $this->vendor_map ) > 1 && $this->vendor_id === 0 )
                    ? '<span style="color:#1d4ed8; font-weight:600;">[' . esc_html( $v_lbl ) . ']</span> '
                    : '';
                $price_html = $v_tag . '<span style="' . $style . '" title="' . esc_attr( 'مورد انتظار: ' . number_format_i18n( $expected_price ) ) . '">' . wc_price( $snapp_price ) . '</span>';
                if ( $has_active_discount ) {
                    $price_html .= ' <span style="color:#047857; background:#ecfdf5; border:1px solid #a7f3d0; padding:1px 5px; border-radius:3px; font-size:10px; display:inline-block;">' . sprintf( __( 'تخفیف: %s', 'woo-snappshop-connector' ), wc_price( $map['special_price'] ) ) . '</span>';
                }
                $snapp_prices[] = $price_html;
            }
            $output .= '<div style="margin-top: 4px; font-size: 11px; color: #666;"><strong>' . __( 'اسنپ:', 'woo-snappshop-connector' ) . '</strong><br>' . implode( '<br>', $snapp_prices ) . '</div>';
        }
        return $output;
    }

    /**
     * ستون موجودی
     */
    protected function column_stock( $item ) {
        $sku = $item['sku'];
        $woo_stock = $item['stock'];
        $woo_stock_display = ( $woo_stock === null || $woo_stock === '' ) ? '—' : (int) $woo_stock;
        
        $has_fbs = isset( $this->fbs_inventory[ $sku ] ) && $this->fbs_inventory[ $sku ] > 0;
        $fbs_qty = $has_fbs ? $this->fbs_inventory[ $sku ] : 0;

        $output = '<div><strong>' . __( 'ووکامرس:', 'woo-snappshop-connector' ) . '</strong> ' . $woo_stock_display . '</div>';
        
        if ( $has_fbs ) {
            $output .= '<div style="margin-top: 4px;">';
            $output .= '<span style="color: #d97706; font-weight: bold; background-color: #fffbeb; padding: 2px 6px; border-radius: 4px; display: inline-block; border: 1px solid #ffe8cc;">';
            $output .= __( 'امانی (FBS):', 'woo-snappshop-connector' ) . ' ' . $fbs_qty;
            $output .= '</span></div>';
        }

        if ( ! empty( $item['mappings'] ) ) {
            $snapp_stocks = array();
            $online_atp   = WSC_Stock_Policy::normalize_stock( $woo_stock );
            foreach ( $item['mappings'] as $map ) {
                $vid          = isset( $map['vendor_account_id'] ) ? (int) $map['vendor_account_id'] : 1;
                $v_cfg        = isset( $this->vendor_map[ $vid ] ) ? $this->vendor_map[ $vid ] : array();
                $v_lbl        = ! empty( $v_cfg['label'] ) ? $v_cfg['label'] : '#' . $vid;
                $snapp_stock  = WSC_Stock_Policy::normalize_stock( $map['snapp_stock'] ?? 0 );
                $api_wh_stock = isset( $map['snapp_warehouse_stock'] ) ? WSC_Stock_Policy::normalize_stock( $map['snapp_warehouse_stock'] ) : 0;
                $desired      = WSC_Stock_Policy::compute_desired_stock( $online_atp, $api_wh_stock, $v_cfg );

                $has_mismatch = WSC_Stock_Policy::is_stock_mismatch( $desired, $snapp_stock );
                $style        = $has_mismatch
                    ? 'color: #d63638; font-weight: bold; background-color: #fcf0f1; padding: 2px 6px; border-radius: 4px; display: inline-block;'
                    : '';

                $v_tag = ( count( $this->vendor_map ) > 1 && $this->vendor_id === 0 )
                    ? '<span style="color:#1d4ed8; font-weight:600;">[' . esc_html( $v_lbl ) . ']</span> '
                    : '';
                $wh_badge = ( $api_wh_stock > 0 )
                    ? ' <span style="color:#0369a1; background:#e0f2fe; border:1px solid #bae6fd; padding:1px 5px; border-radius:3px; font-size:10px; font-weight:600;" title="' . esc_attr__( 'موجودی در انبار اسنپ طبق API (warehouse_stock)', 'woo-snappshop-connector' ) . '">' . sprintf( __( 'انبار اسنپ (API): %d', 'woo-snappshop-connector' ), $api_wh_stock ) . '</span>'
                    : '';
                $target_note = ( $desired !== $online_atp )
                    ? ' <span style="color:#64748b; font-size:10px;" title="' . esc_attr__( 'موجودی هدف طبق سیاست پنل (prefer_fbs_drain / تک‌عددی)', 'woo-snappshop-connector' ) . '">(' . sprintf( __( 'هدف: %d', 'woo-snappshop-connector' ), $desired ) . ')</span>'
                    : '';
                $snapp_stocks[] = $v_tag . '<span style="' . $style . '">' . (int) $snapp_stock . '</span>' . $target_note . $wh_badge;
            }
            $output .= '<div style="margin-top: 4px; font-size: 11px; color: #666;"><strong>' . __( 'اسنپ:', 'woo-snappshop-connector' ) . '</strong><br>' . implode( '<br>', $snapp_stocks ) . '</div>';
        }
        return $output;
    }

    /**
     * ستون وضعیت آخرین همگام‌سازی
     */
    protected function column_last_sync_status( $item ) {
        $time   = get_post_meta( $item['ID'], '_wsc_last_sync_time', true );
        $status = get_post_meta( $item['ID'], '_wsc_last_sync_status', true );
        if ( empty( $time ) ) {
            return '—';
        }
        $time_diff = human_time_diff( strtotime( $time ), current_time( 'timestamp' ) );
        $icon = ( $status === 'success' ) ? '✅' : '❌';
        return sprintf( '%s %s %s', $icon, $time_diff, __( 'پیش', 'woo-snappshop-connector' ) );
    }

    /**
     * دکمه همگام‌سازی تکی
     */
    protected function column_sync_button( $item ) {
        $snapp_ids   = $this->get_cached_snapp_ids( $item['sku'] );
        $disabled    = empty( $snapp_ids ) ? 'disabled' : '';
        $button_text = empty( $snapp_ids ) ? __( 'بدون Snapp ID', 'woo-snappshop-connector' ) : __( 'همگام‌سازی با اسنپ', 'woo-snappshop-connector' );
        
        $sync_btn = sprintf(
            '<button type="button" class="button button-primary wsc-sync-single" data-product-id="%d" data-vendor-id="%d" %s>%s</button>',
            esc_attr( $item['ID'] ),
            (int) $this->vendor_id,
            $disabled,
            esc_html( $button_text )
        );
        
        $live_check_btn = '';
        if ( ! empty( $snapp_ids ) ) {
            $live_check_btn = sprintf(
                '<button type="button" class="button wsc-live-check-single" data-product-id="%d" data-vendor-id="%d" style="margin-right: 4px; background: #e0f2fe; color: #0369a1; border-color: #bae6fd;">%s</button>',
                esc_attr( $item['ID'] ),
                (int) $this->vendor_id,
                __( 'بررسی لایو اسنپ', 'woo-snappshop-connector' )
            );
        }
        
        return $sync_btn . $live_check_btn;
    }

    /**
     * مقدار پیش‌فرض ستون‌ها
     */
    protected function column_default( $item, $column_name ) {
        return isset( $item[ $column_name ] ) ? $item[ $column_name ] : '';
    }

    /**
     * Bulk actions
     */
    protected function get_bulk_actions() {
        return array(
            'sync_selected'       => __( 'همگام‌سازی انتخاب‌شده‌ها', 'woo-snappshop-connector' ),
            'live_check_selected' => __( 'بررسی و بروزرسانی لایو انتخاب‌شده‌ها', 'woo-snappshop-connector' ),
            'activate_selected'   => __( 'فعال‌سازی در اسنپ (Active-only)', 'woo-snappshop-connector' ),
            'deactivate_selected' => __( 'غیرفعال‌سازی در اسنپ (Active-only)', 'woo-snappshop-connector' ),
        );
    }

    /**
     * فیلترهای بالا
     */
    protected function extra_tablenav( $which ) {
        if ( $which !== 'top' ) {
            return;
        }
        $filter_status = isset( $_REQUEST['filter_status'] ) ? $_REQUEST['filter_status'] : 'has_snapp';
        ?>
        <div class="alignleft actions">
            <?php if ( ! empty( $this->vendor_map ) ) : ?>
                <select name="vendor_id" id="wsc-manual-vendor-select" onchange="this.form.submit();" style="font-weight:600; color:#1e3a8a;">
                    <option value="0"><?php _e( 'همه پنل‌های فعال', 'woo-snappshop-connector' ); ?></option>
                    <?php foreach ( $this->vendor_map as $vid => $v ) : ?>
                        <option value="<?php echo (int) $vid; ?>" <?php selected( $this->vendor_id, (int) $vid ); ?>>
                            <?php echo esc_html( $v['label'] . ' (' . $v['vendor_code'] . ')' ); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <select name="filter_status">
                <option value="all" <?php selected( $filter_status, 'all' ); ?>><?php _e( 'همه محصولات', 'woo-snappshop-connector' ); ?></option>
                <option value="has_snapp" <?php selected( $filter_status, 'has_snapp' ); ?>><?php _e( 'دارای Snapp ID', 'woo-snappshop-connector' ); ?></option>
                <option value="no_snapp" <?php selected( $filter_status, 'no_snapp' ); ?>><?php _e( 'بدون Snapp ID', 'woo-snappshop-connector' ); ?></option>
                <option value="sync_failed" <?php selected( $filter_status, 'sync_failed' ); ?>><?php _e( 'همگام‌سازی ناموفق', 'woo-snappshop-connector' ); ?></option>
                <option value="never_synced" <?php selected( $filter_status, 'never_synced' ); ?>><?php _e( 'هرگز همگام‌سازی نشده', 'woo-snappshop-connector' ); ?></option>
                <option value="mismatch" <?php selected( $filter_status, 'mismatch' ); ?>><?php _e( 'دارای مغایرت (قیمت/موجودی)', 'woo-snappshop-connector' ); ?></option>
                <option value="snapp_inactive" <?php selected( $filter_status, 'snapp_inactive' ); ?>><?php _e( 'غیرفعال در اسنپ', 'woo-snappshop-connector' ); ?></option>
                <option value="fbs" <?php selected( $filter_status, 'fbs' ); ?>><?php _e( 'کالاهای امانی (کاردکس FBS)', 'woo-snappshop-connector' ); ?></option>
                <option value="snapp_api_fbs" <?php selected( $filter_status, 'snapp_api_fbs' ); ?>><?php _e( 'موجود در انبار اسنپ (API: warehouse_stock > 0)', 'woo-snappshop-connector' ); ?></option>
            </select>
            <?php submit_button( __( 'فیلتر', 'woo-snappshop-connector' ), 'button', 'filter_action', false ); ?>
        </div>
        <?php
    }

    /* ========== متدهای کمکی برای JOIN با جدول نگاشت ========== */
    private $using_snapp_filter = false;

    public function filter_join_mappings( $join ) {
        global $wpdb;
        $vendors_table = $wpdb->prefix . ( defined( 'WSC_VENDORS_TABLE' ) ? WSC_VENDORS_TABLE : 'wsc_vendors' );
        if ( $this->vendor_id > 0 ) {
            $join .= $wpdb->prepare(
                " LEFT JOIN {$wpdb->prefix}wsc_snappshop_mapping AS wsc_map ON {$wpdb->posts}.ID = wsc_map.wc_product_id AND wsc_map.vendor_account_id = %d",
                $this->vendor_id
            );
        } else {
            $join .= " LEFT JOIN {$wpdb->prefix}wsc_snappshop_mapping AS wsc_map ON {$wpdb->posts}.ID = wsc_map.wc_product_id";
        }
        if ( class_exists( 'WSC_Vendor_Repository' ) ) {
            $join .= " LEFT JOIN {$vendors_table} AS wsc_v ON wsc_v.id = IFNULL(wsc_map.vendor_account_id, 1)";
        }
        return $join;
    }

    public function filter_where_has_snapp( $where ) {
        $where .= " AND wsc_map.snapp_shop_id IS NOT NULL";
        return $where;
    }

    public function filter_where_no_snapp( $where ) {
        $where .= " AND wsc_map.snapp_shop_id IS NULL";
        return $where;
    }

    public function filter_where_snapp_inactive( $where ) {
        $where .= " AND wsc_map.snapp_shop_id IS NOT NULL AND wsc_map.snapp_active = 0";
        return $where;
    }

    public function filter_where_snapp_api_fbs( $where ) {
        $where .= " AND wsc_map.snapp_shop_id IS NOT NULL AND wsc_map.snapp_warehouse_stock > 0";
        return $where;
    }

    public function filter_where_mismatch( $where ) {
        global $wpdb;
        $where .= " AND wsc_map.snapp_shop_id IS NOT NULL AND wsc_map.snapp_shop_id != ''";
        
        $stock_subquery = "COALESCE((SELECT CAST(meta_value AS SIGNED) FROM {$wpdb->postmeta} WHERE post_id = {$wpdb->posts}.ID AND meta_key = '_stock' LIMIT 1), 0)";
        $price_subquery = "COALESCE((SELECT CAST(meta_value AS DECIMAL(10,2)) FROM {$wpdb->postmeta} WHERE post_id = {$wpdb->posts}.ID AND meta_key = '_price' LIMIT 1), 0)";
        $primary_id = class_exists( 'WSC_Vendor_Repository' ) ? (int) ( new WSC_Vendor_Repository() )->get_default_vendor_id() : 1;
        $target_vid = $this->vendor_id > 0 ? $this->vendor_id : $primary_id;
        $manual_key = $target_vid === $primary_id ? '_snappshop_manual_price' : '_snappshop_manual_price_' . $target_vid;
        $manual_price_subquery = $wpdb->prepare(
            "COALESCE((SELECT CAST(meta_value AS DECIMAL(10,2)) FROM {$wpdb->postmeta} WHERE post_id = {$wpdb->posts}.ID AND meta_key = %s LIMIT 1), 0)",
            $manual_key
        );
        
        $default_percent = isset( $this->vendor_map[ $target_vid ] )
            ? (float) $this->vendor_map[ $target_vid ]['default_price_percent']
            : (float) WSC_Settings::get( 'default_price_percent', 0 );
        $today           = current_time( 'Y-m-d' );
        
        $norm_wc_stock_sql = "GREATEST(0, {$stock_subquery})";
        $desired_stock_sql = class_exists( 'WSC_Vendor_Repository' )
            ? WSC_Stock_Policy::build_desired_stock_sql( $stock_subquery, 'wsc_v', 'wsc_map' )
            : $norm_wc_stock_sql;

        // فرمول محاسبه قیمت مورد انتظار با احتساب قیمت دستی، درصد سراسری و گرد کردن به نزدیک‌ترین ۱۰۰
        $base_price_formula = "IF({$manual_price_subquery} > 0, ROUND({$manual_price_subquery}, -2), IF({$default_percent} > 0, ROUND({$price_subquery} * (1 + ({$default_percent} / 100)), -2), ROUND({$price_subquery}, -2)))";
        $expected_price_formula = $wpdb->prepare(
            "IF(wsc_map.discount_enabled = 1 AND wsc_map.special_price > 0 AND (wsc_map.special_price_end_at IS NULL OR wsc_map.special_price_end_at >= %s) AND wsc_map.discount_price_markup_percent > 0 AND {$norm_wc_stock_sql} > 0, ROUND(({$base_price_formula}) * (1 + (wsc_map.discount_price_markup_percent / 100))), {$base_price_formula})",
            $today
        );
        
        $where .= " AND (
            GREATEST(0, wsc_map.snapp_stock) != ({$desired_stock_sql})
            OR (
                NOT (wsc_map.discount_exception_approved = 1 AND wsc_map.discount_base_price > 0 AND wsc_map.discount_base_price = ({$base_price_formula}))
                AND wsc_map.snapp_price != {$expected_price_formula}
            )
        )";
        return $where;
    }

    /**
     * آماده‌سازی داده‌ها با بهینه‌سازی برای دیتاست بزرگ
     * - برای فیلترهای has_snapp/no_snapp از JOIN مستقیم استفاده می‌کند
     * - برای سایر فیلترها از meta_query استاندارد استفاده می‌کند
     * - هرگز posts_per_page=-1 نمی‌دهد (همیشه LIMIT اعمال می‌شود)
     */
    public function prepare_items() {
        $per_page = $this->get_items_per_page( 'wsc_products_per_page', 20 );
        $current_page = $this->get_pagenum();
        $offset = ( $current_page - 1 ) * $per_page;

        $filter_status = isset( $_REQUEST['filter_status'] ) ? $_REQUEST['filter_status'] : 'has_snapp';

        // واکشی لیست کالاهای امانی (بر اساس پنل فیلترشده)
        require_once WSC_PLUGIN_DIR . 'includes/class-wsc-fbs-helper.php';
        $this->fbs_inventory = WSC_FBS_Helper::get_fbs_inventory( $this->vendor_id );

        $args = array(
            'post_type'      => array( 'product', 'product_variation' ),
            'post_status'    => 'publish',
            'posts_per_page' => $per_page,
            'offset'         => $offset,
            'meta_query'     => array(
                'relation' => 'AND',
                array(
                    'key'     => '_sku',
                    'compare' => 'EXISTS',
                ),
                array(
                    'key'     => '_sku',
                    'value'   => '',
                    'compare' => '!=',
                ),
            ),
        );

        // جستجو
        $search = isset( $_REQUEST['s'] ) ? trim( $_REQUEST['s'] ) : '';
        if ( ! empty( $search ) ) {
            $args['s'] = $search;
        }

        // فیلترهای مبتنی بر متا (sync_failed, never_synced)
        if ( $filter_status === 'sync_failed' ) {
            $args['meta_query'][] = array(
                'key'     => '_wsc_last_sync_status',
                'value'   => 'failed',
                'compare' => '=',
            );
        } elseif ( $filter_status === 'never_synced' ) {
            $args['meta_query'][] = array(
                'key'     => '_wsc_last_sync_time',
                'compare' => 'NOT EXISTS',
            );
        }

        // مرتب‌سازی
        $orderby = isset( $_REQUEST['orderby'] ) ? $_REQUEST['orderby'] : 'ID';
        $order   = isset( $_REQUEST['order'] ) ? $_REQUEST['order'] : 'ASC';

        if ( $orderby === 'name' ) {
            $args['orderby'] = 'title';
            $args['order']   = $order;
        } elseif ( $orderby === 'sku' ) {
            $args['meta_key'] = '_sku';
            $args['orderby']  = 'meta_value';
            $args['order']    = $order;
        } elseif ( $orderby === 'price' ) {
            $args['meta_key'] = '_price';
            $args['orderby']  = 'meta_value_num';
            $args['order']    = $order;
        } elseif ( $orderby === 'stock' ) {
            $args['meta_key'] = '_stock';
            $args['orderby']  = 'meta_value_num';
            $args['order']    = $order;
        } else {
            $args['orderby'] = 'ID';
            $args['order']   = $order;
        }

        /* ========== اعمال فیلترهای has_snapp / no_snapp با JOIN ========== */
        if ( $filter_status === 'has_snapp' ) {
            add_filter( 'posts_join', array( $this, 'filter_join_mappings' ) );
            add_filter( 'posts_where', array( $this, 'filter_where_has_snapp' ) );
            $this->using_snapp_filter = true;
        } elseif ( $filter_status === 'no_snapp' ) {
            add_filter( 'posts_join', array( $this, 'filter_join_mappings' ) );
            add_filter( 'posts_where', array( $this, 'filter_where_no_snapp' ) );
            $this->using_snapp_filter = true;
        } elseif ( $filter_status === 'mismatch' ) {
            add_filter( 'posts_join', array( $this, 'filter_join_mappings' ) );
            add_filter( 'posts_where', array( $this, 'filter_where_mismatch' ) );
            $this->using_snapp_filter = true;
        } elseif ( $filter_status === 'snapp_inactive' ) {
            add_filter( 'posts_join', array( $this, 'filter_join_mappings' ) );
            add_filter( 'posts_where', array( $this, 'filter_where_snapp_inactive' ) );
            $this->using_snapp_filter = true;
        } elseif ( $filter_status === 'snapp_api_fbs' ) {
            add_filter( 'posts_join', array( $this, 'filter_join_mappings' ) );
            add_filter( 'posts_where', array( $this, 'filter_where_snapp_api_fbs' ) );
            $this->using_snapp_filter = true;
        } elseif ( $filter_status === 'fbs' ) {
            $fbs_skus = array_keys( $this->fbs_inventory );
            if ( empty( $fbs_skus ) ) {
                $args['post__in'] = array( 0 );
            } else {
                $args['meta_query'][] = array(
                    'key'     => '_sku',
                    'value'   => $fbs_skus,
                    'compare' => 'IN',
                );
            }
        }

        $query = new WP_Query( $args );

        // حذف فیلترها برای جلوگیری از تداخل در کوئری‌های بعدی
        if ( $this->using_snapp_filter ) {
            remove_filter( 'posts_join', array( $this, 'filter_join_mappings' ) );
            remove_filter( 'posts_where', array( $this, 'filter_where_has_snapp' ) );
            remove_filter( 'posts_where', array( $this, 'filter_where_no_snapp' ) );
            remove_filter( 'posts_where', array( $this, 'filter_where_mismatch' ) );
            remove_filter( 'posts_where', array( $this, 'filter_where_snapp_inactive' ) );
            remove_filter( 'posts_where', array( $this, 'filter_where_snapp_api_fbs' ) );
            $this->using_snapp_filter = false;
        }

        $items = array();
        foreach ( $query->posts as $post ) {
            $product = wc_get_product( $post->ID );
            if ( ! $product ) {
                continue;
            }
            $sku = $product->get_sku();
            if ( empty( $sku ) ) {
                continue;
            }

            $items[] = array(
                'ID'        => $post->ID,
                'name'      => $product->get_name(),
                'sku'       => $sku,
                'raw_price' => (float) $product->get_price(),
                'price'     => $this->product_manager->calculate_final_price( $product ),
                'stock'     => $product->get_stock_quantity(),
            );
        }

        // واکشی دسته‌جمعی نگاشت‌ها و الصاق به آیتم‌ها
        if ( ! empty( $items ) ) {
            $skus = wp_list_pluck( $items, 'sku' );
            $mappings = $this->mapping_repo->get_mappings_for_skus( $skus, $this->vendor_id > 0 ? $this->vendor_id : null );
            foreach ( $items as &$item ) {
                $sku = $item['sku'];
                $item['mappings'] = isset( $mappings[ $sku ] ) ? $mappings[ $sku ] : array();
            }
        }

        $total_items = $query->found_posts;

        $this->items = $items;
        $this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );

        $this->set_pagination_args( array(
            'total_items' => $total_items,
            'per_page'    => $per_page,
            'total_pages' => ceil( $total_items / $per_page ),
        ) );
    }
}