<?php
// File: woo-snappshop-connector/includes/admin/class-wsc-sync-logs-page.php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * صفحه گزارش لاگ‌های همگام‌سازی
 * 
 * @since 2.0.0
 */
class WSC_Sync_Logs_Page {

    /**
     * @var WSC_Sync_Logs_List_Table
     */
    private $table;

    public function __construct() {
        add_action( 'admin_menu', array( $this, 'add_submenu_page' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
    }

    public function add_submenu_page() {
        add_submenu_page(
            'wsc-main-page',
            __( 'گزارش همگام‌سازی', 'woo-snappshop-connector' ),
            __( 'گزارش همگام‌سازی', 'woo-snappshop-connector' ),
            'manage_woocommerce',
            'wsc-sync-logs',
            array( $this, 'render_page' )
        );
    }

    public function enqueue_scripts( $hook ) {
        if ( strpos( $hook, 'wsc-sync-logs' ) === false ) {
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

        $vendor_id = isset( $_REQUEST['vendor_id'] ) ? intval( $_REQUEST['vendor_id'] ) : 0;
        $this->table = new WSC_Sync_Logs_List_Table();
        $this->table->prepare_items();

        ?>
        <div class="wrap">
            <h1><?php _e( 'گزارش همگام‌سازی با اسنپ شاپ', 'woo-snappshop-connector' ); ?></h1>
            <?php $this->render_stats( $vendor_id ); ?>
            <form method="get">
                <input type="hidden" name="page" value="wsc-sync-logs" />
                <?php
                $this->table->search_box( __( 'جستجوی لاگ', 'woo-snappshop-connector' ), 'wsc-log-search' );
                $this->table->display();
                ?>
            </form>
        </div>
        <?php
    }

    private function render_stats( $vendor_id = 0 ) {
        $log_repo = new WSC_Sync_Log_Repository();
        $stats = $log_repo->get_stats( $vendor_id );
        ?>
        <div class="wsc-stats" style="margin: 20px 0; padding: 10px; background: #f5f5f5; border-radius: 5px;">
            <strong><?php echo $vendor_id > 0 ? sprintf( __( 'آمار پنل #%d:', 'woo-snappshop-connector' ), $vendor_id ) : __( 'آمار کلی (همه پنل‌ها):', 'woo-snappshop-connector' ); ?></strong>
            <?php echo sprintf(
                __( 'کل: %d | موفق: %d | خطا: %d | خطای دائمی: %d', 'woo-snappshop-connector' ),
                $stats['total'],
                $stats['success'],
                $stats['failed'],
                $stats['permanent']
            ); ?>
        </div>
        <?php
    }
}