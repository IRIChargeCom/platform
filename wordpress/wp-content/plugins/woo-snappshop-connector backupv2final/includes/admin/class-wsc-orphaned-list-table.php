<?php
// File: woo-snappshop-connector/includes/admin/class-wsc-orphaned-list-table.php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * جدول نمایش محصولات یتیم (موجود در اسنپ‌شاپ، ناموجود در ووکامرس)
 * طراحی موبایل‌فرست و ریسپانسیو
 *
 * @since 2.1.0
 */
class WSC_Orphaned_List_Table extends WP_List_Table {

    private $mapping_repo;
    private $vendor_map = array();

    public function __construct() {
        parent::__construct( array(
            'singular' => 'orphaned_product',
            'plural'   => 'orphaned_products',
            'ajax'     => false,
        ) );

        $this->mapping_repo = new WSC_Mapping_Repository();
        if ( class_exists( 'WSC_Vendor_Repository' ) ) {
            $v_repo = new WSC_Vendor_Repository();
            foreach ( $v_repo->get_all( false ) as $v ) {
                $this->vendor_map[ (int) $v['id'] ] = $v;
            }
        }
    }

    public function get_columns() {
        return array(
            'cb'                 => '<input type="checkbox" />',
            'vendor'             => __( 'پنل فروش', 'woo-snappshop-connector' ),
            'snapp_product_name' => __( 'نام محصول (اسنپ)', 'woo-snappshop-connector' ),
            'snapp_shop_id'      => __( 'Snapp ID', 'woo-snappshop-connector' ),
            'wc_variation_sku'   => __( 'SKU', 'woo-snappshop-connector' ),
            'status_label'       => __( 'وضعیت', 'woo-snappshop-connector' ),
            'last_synced'        => __( 'آخرین بروزرسانی', 'woo-snappshop-connector' ),
            'actions'            => __( 'عملیات', 'woo-snappshop-connector' ),
        );
    }

    protected function get_sortable_columns() {
        return array(
            'snapp_product_name' => array( 'snapp_product_name', false ),
            'last_synced'        => array( 'last_synced', true ),
        );
    }

    protected function column_cb( $item ) {
        return sprintf( '<input type="checkbox" name="mapping_ids[]" value="%d" />', $item->id );
    }

    protected function column_vendor( $item ) {
        $vid = isset( $item->vendor_account_id ) ? (int) $item->vendor_account_id : 1;
        if ( isset( $this->vendor_map[ $vid ] ) ) {
            return '<span style="display:inline-block; background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe; border-radius:4px; padding:2px 6px; font-size:11px; font-weight:600;">' . esc_html( $this->vendor_map[ $vid ]['label'] ) . '</span>';
        }
        return '<span style="color:#64748b; font-size:11px;">#' . $vid . '</span>';
    }

    protected function column_snapp_product_name( $item ) {
        $name = ! empty( $item->snapp_product_name ) ? $item->snapp_product_name : '—';
        $ignored_badge = '';
        if ( ! empty( $item->is_ignored ) ) {
            $ignored_badge = ' <span class="wsc-badge wsc-badge--muted">' . __( 'نادیده', 'woo-snappshop-connector' ) . '</span>';
        }
        return '<strong>' . esc_html( $name ) . '</strong>' . $ignored_badge;
    }

    protected function column_snapp_shop_id( $item ) {
        return '<code>' . esc_html( $item->snapp_shop_id ) . '</code>';
    }

    protected function column_wc_variation_sku( $item ) {
        $sku = $item->wc_variation_sku;
        if ( empty( $sku ) || strpos( $sku, '__no_sku__' ) === 0 ) {
            return '<span class="wsc-badge wsc-badge--danger">' . __( 'بدون SKU', 'woo-snappshop-connector' ) . '</span>';
        }
        return '<code>' . esc_html( $sku ) . '</code>';
    }

    protected function column_status_label( $item ) {
        $sku = $item->wc_variation_sku;
        if ( empty( $sku ) || strpos( $sku, '__no_sku__' ) === 0 ) {
            return '<span class="wsc-badge wsc-badge--danger">' . __( 'بدون SKU', 'woo-snappshop-connector' ) . '</span>';
        }
        return '<span class="wsc-badge wsc-badge--warning">' . __( 'SKU ناموجود', 'woo-snappshop-connector' ) . '</span>';
    }

    protected function column_last_synced( $item ) {
        if ( empty( $item->last_synced ) ) {
            return '—';
        }
        return date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $item->last_synced ) );
    }

    protected function column_actions( $item ) {
        $is_ignored = ! empty( $item->is_ignored );
        $button_text = $is_ignored
            ? __( 'بازگردانی', 'woo-snappshop-connector' )
            : __( 'نادیده بگیر', 'woo-snappshop-connector' );
        $button_class = $is_ignored ? 'wsc-btn--restore' : 'wsc-btn--ignore';
        $action = $is_ignored ? 'unignore' : 'ignore';

        return sprintf(
            '<button type="button" class="button wsc-ignore-btn %s" data-id="%d" data-action="%s">%s</button>',
            esc_attr( $button_class ),
            esc_attr( $item->id ),
            esc_attr( $action ),
            esc_html( $button_text )
        );
    }

    protected function column_default( $item, $column_name ) {
        return isset( $item->$column_name ) ? esc_html( $item->$column_name ) : '';
    }

    protected function get_bulk_actions() {
        return array(
            'ignore_selected'   => __( 'نادیده گرفتن انتخاب‌شده‌ها', 'woo-snappshop-connector' ),
            'unignore_selected' => __( 'بازگردانی انتخاب‌شده‌ها', 'woo-snappshop-connector' ),
        );
    }

    public function prepare_items() {
        $per_page     = $this->get_items_per_page( 'wsc_orphaned_per_page', 20 );
        $current_page = $this->get_pagenum();
        $offset       = ( $current_page - 1 ) * $per_page;

        $show_ignored = isset( $_REQUEST['show_ignored'] ) && $_REQUEST['show_ignored'] === '1';
        $search       = isset( $_REQUEST['s'] ) ? trim( $_REQUEST['s'] ) : '';
        $vendor_id    = isset( $_REQUEST['vendor_id'] ) ? (int) $_REQUEST['vendor_id'] : 0;

        $result = $this->mapping_repo->get_orphaned_mappings( $show_ignored, $per_page, $offset, $search, $vendor_id );

        $this->items = array();
        foreach ( $result['items'] as $row ) {
            $this->items[] = $row;
        }

        $this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );

        $this->set_pagination_args( array(
            'total_items' => $result['total'],
            'per_page'    => $per_page,
            'total_pages' => ceil( $result['total'] / $per_page ),
        ) );
    }

    /**
     * فیلترهای بالای جدول
     */
    protected function extra_tablenav( $which ) {
        if ( $which !== 'top' ) {
            return;
        }
        $show_ignored = isset( $_REQUEST['show_ignored'] ) && $_REQUEST['show_ignored'] === '1';
        $vendor_id    = isset( $_REQUEST['vendor_id'] ) ? (int) $_REQUEST['vendor_id'] : 0;
        ?>
        <div class="alignleft actions wsc-orphaned-filters" style="display:flex; gap:10px; align-items:center;">
            <?php if ( ! empty( $this->vendor_map ) ) : ?>
                <select name="vendor_id" onchange="this.form.submit();">
                    <option value="0"><?php _e( 'همه پنل‌ها', 'woo-snappshop-connector' ); ?></option>
                    <?php foreach ( $this->vendor_map as $vid => $v ) : ?>
                        <option value="<?php echo (int) $vid; ?>" <?php selected( $vendor_id, (int) $vid ); ?>>
                            <?php echo esc_html( $v['label'] . ' (' . $v['vendor_code'] . ')' ); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <label class="wsc-toggle-label">
                <input type="checkbox" name="show_ignored" value="1"
                    <?php checked( $show_ignored ); ?>
                    onchange="this.form.submit();">
                <?php _e( 'نمایش همه (شامل نادیده‌ها)', 'woo-snappshop-connector' ); ?>
            </label>
        </div>
        <?php
    }
}
