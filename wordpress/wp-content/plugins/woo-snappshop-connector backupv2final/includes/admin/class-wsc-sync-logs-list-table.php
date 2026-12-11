<?php
// File: woo-snappshop-connector/includes/admin/class-wsc-sync-logs-list-table.php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
// ✅ بارگذاری کلاس WP_List_Table اگر قبلاً بارگذاری نشده باشد
if ( ! class_exists( 'WP_List_Table' ) ) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}
/**
 * کلاس WP_List_Table برای نمایش لاگ‌های همگام‌سازی
 * 
 * @since 2.0.0
 */
class WSC_Sync_Logs_List_Table extends WP_List_Table {

    /**
     * @var WSC_Sync_Log_Repository
     */
    private $log_repo;

    /**
     * @var array
     */
    private $vendor_map = array();

    /**
     * Constructor
     */
    public function __construct() {
        parent::__construct( array(
            'singular' => 'log',
            'plural'   => 'logs',
            'ajax'     => false,
        ) );

        $this->log_repo = new WSC_Sync_Log_Repository();
        if ( class_exists( 'WSC_Vendor_Repository' ) ) {
            $v_repo = new WSC_Vendor_Repository();
            foreach ( $v_repo->get_all( false ) as $v ) {
                $this->vendor_map[ (int) $v['id'] ] = $v;
            }
        }
    }

    /**
     * ستون‌های جدول
     */
    public function get_columns() {
        return array(
            'cb'            => '<input type="checkbox" />',
            'id'            => __( 'ID', 'woo-snappshop-connector' ),
            'vendor'        => __( 'پنل فروش', 'woo-snappshop-connector' ),
            'product'       => __( 'محصول', 'woo-snappshop-connector' ),
            'sku'           => __( 'SKU', 'woo-snappshop-connector' ),
            'snapp_id'      => __( 'Snapp ID', 'woo-snappshop-connector' ),
            'price_sent'    => __( 'قیمت ارسالی', 'woo-snappshop-connector' ),
            'stock_sent'    => __( 'موجودی ارسالی', 'woo-snappshop-connector' ),
            'status'        => __( 'وضعیت', 'woo-snappshop-connector' ),
            'attempt'       => __( 'تلاش', 'woo-snappshop-connector' ),
            'error_message' => __( 'خطا', 'woo-snappshop-connector' ),
            'created_at'    => __( 'تاریخ', 'woo-snappshop-connector' ),
        );
    }

    /**
     * ستون‌های قابل مرتب‌سازی
     */
    protected function get_sortable_columns() {
        return array(
            'id'         => array( 'id', false ),
            'status'     => array( 'status', false ),
            'attempt'    => array( 'attempt', false ),
            'created_at' => array( 'created_at', true ),
        );
    }

    /**
     * ستون checkbox
     */
    protected function column_cb( $item ) {
        return sprintf( '<input type="checkbox" name="log_ids[]" value="%d" />', $item->id );
    }

    /**
     * ستون پنل فروش
     */
    protected function column_vendor( $item ) {
        $vid = isset( $item->vendor_account_id ) ? (int) $item->vendor_account_id : 1;
        if ( isset( $this->vendor_map[ $vid ] ) ) {
            return '<span style="display:inline-block; background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe; border-radius:4px; padding:2px 6px; font-size:11px; font-weight:600;">' . esc_html( $this->vendor_map[ $vid ]['label'] ) . '</span>';
        }
        return '<span style="color:#64748b; font-size:11px;">#' . $vid . '</span>';
    }

    /**
     * ستون محصول (لینک به ویرایش محصول)
     */
    protected function column_product( $item ) {
        $product_id = $item->product_id;
        $product = wc_get_product( $product_id );
        if ( $product ) {
            $edit_link = get_edit_post_link( $product_id );
            $name = $product->get_name();
            return sprintf( '<a href="%s">%s</a> (ID: %d)', esc_url( $edit_link ), esc_html( $name ), $product_id );
        }
        return sprintf( __( 'محصول حذف شده (ID: %d)', 'woo-snappshop-connector' ), $product_id );
    }

    /**
     * ستون SKU (با لینک جستجو در محصولات)
     */
    protected function column_sku( $item ) {
        $sku = esc_html( $item->sku );
        $search_url = admin_url( 'admin.php?page=wsc-manual-sync&s=' . urlencode( $sku ) );
        return sprintf( '<a href="%s">%s</a>', esc_url( $search_url ), $sku );
    }

    /**
     * ستون Snapp ID
     */
    protected function column_snapp_id( $item ) {
        return '<code>' . esc_html( $item->snapp_id ) . '</code>';
    }

    /**
     * ستون قیمت ارسالی
     */
    protected function column_price_sent( $item ) {
        return wc_price( $item->price_sent );
    }

    /**
     * ستون موجودی ارسالی
     */
    protected function column_stock_sent( $item ) {
        return (int) $item->stock_sent;
    }

    /**
     * ستون وضعیت (رنگ‌بندی شده)
     */
    protected function column_status( $item ) {
        $status = $item->status;
        if ( $status === 'success' ) {
            return '<span style="color:green;">✅ ' . __( 'موفق', 'woo-snappshop-connector' ) . '</span>';
        } elseif ( $status === 'permanent_failed' ) {
            return '<span style="color:darkred;">❌ ' . __( 'خطای دائمی', 'woo-snappshop-connector' ) . '</span>';
        } else {
            return '<span style="color:red;">❌ ' . __( 'خطا', 'woo-snappshop-connector' ) . '</span>';
        }
    }

    /**
     * ستون تعداد تلاش
     */
    protected function column_attempt( $item ) {
        return (int) $item->attempt;
    }

    /**
     * ستون پیغام خطا (خلاصه‌شده)
     */
    protected function column_error_message( $item ) {
        $msg = $item->error_message;
        if ( empty( $msg ) ) {
            return '—';
        }
        if ( strlen( $msg ) > 80 ) {
            $msg = substr( $msg, 0, 80 ) . '...';
        }
        return esc_html( $msg );
    }

    /**
     * ستون تاریخ
     */
    protected function column_created_at( $item ) {
        $time = strtotime( $item->created_at );
        return sprintf( '%s (%s)', 
            date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ),
            human_time_diff( $time, current_time( 'timestamp' ) ) . ' ' . __( 'پیش', 'woo-snappshop-connector' )
        );
    }

    /**
     * مقدار پیش‌فرض برای ستون‌ها
     */
    protected function column_default( $item, $column_name ) {
        return isset( $item->$column_name ) ? esc_html( $item->$column_name ) : '';
    }

    /**
     * Bulk actions
     */
    protected function get_bulk_actions() {
        return array(
            'delete' => __( 'حذف انتخاب‌شده‌ها', 'woo-snappshop-connector' ),
        );
    }

    /**
     * نمایش فیلترهای بالا (وضعیت، جستجو، محصول، تاریخ)
     */
    protected function extra_tablenav( $which ) {
        if ( $which !== 'top' ) {
            return;
        }
        $vendor_filter     = isset( $_REQUEST['vendor_id'] ) ? intval( $_REQUEST['vendor_id'] ) : 0;
        $status_filter     = isset( $_REQUEST['status_filter'] ) ? $_REQUEST['status_filter'] : '';
        $product_id_filter = isset( $_REQUEST['product_id_filter'] ) ? intval( $_REQUEST['product_id_filter'] ) : '';
        $date_from         = isset( $_REQUEST['date_from'] ) ? sanitize_text_field( $_REQUEST['date_from'] ) : '';
        $date_to           = isset( $_REQUEST['date_to'] ) ? sanitize_text_field( $_REQUEST['date_to'] ) : '';
        ?>
        <div class="alignleft actions">
            <?php if ( ! empty( $this->vendor_map ) ) : ?>
                <select name="vendor_id">
                    <option value="0"><?php _e( 'همه پنل‌ها', 'woo-snappshop-connector' ); ?></option>
                    <?php foreach ( $this->vendor_map as $vid => $v ) : ?>
                        <option value="<?php echo (int) $vid; ?>" <?php selected( $vendor_filter, (int) $vid ); ?>>
                            <?php echo esc_html( $v['label'] . ' (' . $v['vendor_code'] . ')' ); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <select name="status_filter">
                <option value=""><?php _e( 'همه وضعیت‌ها', 'woo-snappshop-connector' ); ?></option>
                <option value="success" <?php selected( $status_filter, 'success' ); ?>><?php _e( 'موفق', 'woo-snappshop-connector' ); ?></option>
                <option value="failed" <?php selected( $status_filter, 'failed' ); ?>><?php _e( 'خطا', 'woo-snappshop-connector' ); ?></option>
                <option value="permanent_failed" <?php selected( $status_filter, 'permanent_failed' ); ?>><?php _e( 'خطای دائمی', 'woo-snappshop-connector' ); ?></option>
            </select>

            <input type="number" name="product_id_filter" placeholder="<?php esc_attr_e( 'شناسه محصول', 'woo-snappshop-connector' ); ?>" value="<?php echo esc_attr( $product_id_filter ); ?>" style="width:120px;" />

            <input type="text" name="date_from" placeholder="<?php esc_attr_e( 'از تاریخ (YYYY-MM-DD)', 'woo-snappshop-connector' ); ?>" value="<?php echo esc_attr( $date_from ); ?>" style="width:150px;" />
            <input type="text" name="date_to" placeholder="<?php esc_attr_e( 'تا تاریخ (YYYY-MM-DD)', 'woo-snappshop-connector' ); ?>" value="<?php echo esc_attr( $date_to ); ?>" style="width:150px;" />

            <?php submit_button( __( 'فیلتر', 'woo-snappshop-connector' ), 'button', 'filter_action', false ); ?>
            <a href="<?php echo esc_url( remove_query_arg( array( 'vendor_id', 'status_filter', 'product_id_filter', 'date_from', 'date_to', 'paged' ) ) ); ?>" class="button"><?php _e( 'پاک کردن فیلترها', 'woo-snappshop-connector' ); ?></a>
        </div>
        <?php
    }

    /**
     * آماده‌سازی داده‌ها (با استفاده از search_logs ریپازیتوری)
     */
    public function prepare_items() {
        $per_page = $this->get_items_per_page( 'wsc_logs_per_page', 20 );
        $current_page = $this->get_pagenum();

        // دریافت فیلترها از REQUEST
        $filters = array();

        if ( isset( $_REQUEST['vendor_id'] ) && intval( $_REQUEST['vendor_id'] ) > 0 ) {
            $filters['vendor_account_id'] = intval( $_REQUEST['vendor_id'] );
        }
        if ( isset( $_REQUEST['status_filter'] ) && ! empty( $_REQUEST['status_filter'] ) ) {
            $filters['status'] = sanitize_text_field( $_REQUEST['status_filter'] );
        }
        if ( isset( $_REQUEST['s'] ) && ! empty( $_REQUEST['s'] ) ) {
            $filters['sku'] = sanitize_text_field( $_REQUEST['s'] );
        }
        if ( isset( $_REQUEST['product_id_filter'] ) && ! empty( $_REQUEST['product_id_filter'] ) ) {
            $filters['product_id'] = intval( $_REQUEST['product_id_filter'] );
        }
        if ( isset( $_REQUEST['date_from'] ) && ! empty( $_REQUEST['date_from'] ) ) {
            $filters['from_date'] = sanitize_text_field( $_REQUEST['date_from'] );
        }
        if ( isset( $_REQUEST['date_to'] ) && ! empty( $_REQUEST['date_to'] ) ) {
            $filters['to_date'] = sanitize_text_field( $_REQUEST['date_to'] );
        }

        // مرتب‌سازی
        $orderby = isset( $_REQUEST['orderby'] ) ? $_REQUEST['orderby'] : 'created_at';
        $order   = isset( $_REQUEST['order'] ) ? $_REQUEST['order'] : 'DESC';

        $logs_data = $this->log_repo->search_logs( $filters, $per_page, $current_page, $orderby, $order );

        $this->items = $logs_data['items'];
        $this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );

        $this->set_pagination_args( array(
            'total_items' => $logs_data['total'],
            'per_page'    => $per_page,
            'total_pages' => ceil( $logs_data['total'] / $per_page ),
        ) );
    }
}