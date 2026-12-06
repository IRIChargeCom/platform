<?php
// File: woo-snappshop-connector/includes/admin/class-wsc-manual-sync-page.php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * صفحه همگام‌سازی دستی محصولات با اسنپ شاپ
 * 
 * @since 2.0.0
 */
class WSC_Manual_Sync_Page {

    /**
     * @var WSC_Products_List_Table
     */
    private $table;

    public function __construct() {
        add_action( 'admin_menu', array( $this, 'add_submenu_page' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
    }

    public function add_submenu_page() {
        add_submenu_page(
            'wsc-main-page',
            __( 'همگام‌سازی دستی', 'woo-snappshop-connector' ),
            __( 'همگام‌سازی دستی', 'woo-snappshop-connector' ),
            'manage_woocommerce',
            'wsc-manual-sync',
            array( $this, 'render_page' )
        );
    }

    public function enqueue_scripts( $hook ) {
        if ( strpos( $hook, 'wsc-manual-sync' ) === false ) {
            return;
        }

        wp_enqueue_script( 'wsc-admin', WSC_PLUGIN_URL . 'assets/js/wsc-admin.js', array( 'jquery' ), WSC_VERSION, true );
        wp_localize_script( 'wsc-admin', 'wsc_ajax', array(
            'ajax_url' => admin_url( 'admin-ajax.php' ),
            'nonce'    => wp_create_nonce( 'wsc_sync_nonce' ),
        ) );
    }

    public function render_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( __( 'شما دسترسی کافی ندارید.', 'woo-snappshop-connector' ) );
        }

        $vendor_id = isset( $_REQUEST['vendor_id'] ) ? (int) $_REQUEST['vendor_id'] : 0;
        $active_vendor = ( $vendor_id > 0 && class_exists( 'WSC_Vendor_Repository' ) ) ? ( new WSC_Vendor_Repository() )->get_by_id( $vendor_id ) : null;
        $this->table = new WSC_Products_List_Table();
        $this->table->prepare_items();

        ?>
        <div class="wrap">
            <h1>
                <?php _e( 'همگام‌سازی دستی محصولات با اسنپ شاپ', 'woo-snappshop-connector' ); ?>
                <?php if ( $active_vendor ) : ?>
                    <span style="display:inline-block; background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe; border-radius:999px; padding:2px 10px; font-size:12px; font-weight:600; vertical-align:middle;">
                        <?php echo esc_html( $active_vendor['label'] . ' (' . $active_vendor['vendor_code'] . ')' ); ?>
                    </span>
                <?php endif; ?>
            </h1>
            
            <div class="tablenav top">
                <div class="alignleft actions">
                    <button type="button" id="wsc-sync-all-btn" class="button button-primary">
                        <?php _e( 'همگام‌سازی همه محصولات (دسته‌جمعی)', 'woo-snappshop-connector' ); ?>
                    </button>
                    <button type="button" id="wsc-sync-mismatch-btn" class="button" style="background: #fef2f2; color: #b91c1c; border-color: #fecaca; margin-right: 5px; font-weight: bold;">
                        <?php _e( 'همگام‌سازی محصولات دارای مغایرت', 'woo-snappshop-connector' ); ?>
                    </button>
                    <button type="button" id="wsc-live-check-all-btn" class="button" style="background: #e0f2fe; color: #0369a1; border-color: #bae6fd; margin-right: 5px;">
                        <?php _e( 'بررسی و بروزرسانی لایو همه محصولات', 'woo-snappshop-connector' ); ?>
                    </button>
                    <span id="wsc-sync-all-progress" style="display:none; margin-right:10px; font-weight:bold;">
                        <span class="spinner is-active" style="float:none; margin-top:0;"></span>
                        <span class="text">0 / 0</span>
                    </span>
                </div>
            </div>

            <form method="get">
                <input type="hidden" name="page" value="wsc-manual-sync" />
                <?php
                $this->table->search_box( __( 'جستجوی محصول', 'woo-snappshop-connector' ), 'wsc-search' );
                $this->table->display();
                ?>
            </form>
        </div>
        <style>
            /* استایل‌های ریسپانسیو و هایلایت مغایرت‌ها */
            .wp-list-table td.column-price span, .wp-list-table td.column-stock span {
                transition: all 0.3s ease;
            }
            @media screen and (max-width: 782px) {
                .wp-list-table tr:not(.inline-edit-row):not(.no-items) td.column-price,
                .wp-list-table tr:not(.inline-edit-row):not(.no-items) td.column-stock {
                    display: block !important;
                    width: auto !important;
                    padding: 8px 10px !important;
                    clear: both;
                    border-bottom: 1px solid #f0f0f1;
                }
                .wp-list-table tr:not(.inline-edit-row):not(.no-items) td.column-price::before {
                    content: "<?php _e( 'قیمت', 'woo-snappshop-connector' ); ?>: ";
                    font-weight: 600;
                    display: inline-block;
                    margin-left: 5px;
                }
                .wp-list-table tr:not(.inline-edit-row):not(.no-items) td.column-stock::before {
                    content: "<?php _e( 'موجودی', 'woo-snappshop-connector' ); ?>: ";
                    font-weight: 600;
                    display: inline-block;
                    margin-left: 5px;
                }
                .wp-list-table tr:not(.inline-edit-row):not(.no-items) td.column-sync_button {
                    padding: 12px 10px !important;
                }
                .wp-list-table tr:not(.inline-edit-row):not(.no-items) td.column-sync_button button {
                    margin-bottom: 5px;
                    display: inline-block;
                }
            }
        </style>
        <?php
    }
}