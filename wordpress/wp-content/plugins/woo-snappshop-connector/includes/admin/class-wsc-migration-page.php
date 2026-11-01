<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * صفحه مدیریت وضعیت مهاجرت دیتابیس (نسخه AJAX)
 * @since 3.0.0
 */

class WSC_Migration_Page {

    public function __construct() {
        add_action( 'admin_menu', array( $this, 'add_submenu' ) );
        add_action( 'admin_post_wsc_run_migration', array( $this, 'handle_run_migration' ) );
        add_action( 'admin_post_wsc_reset_migration', array( $this, 'handle_reset_migration' ) );
    }

    /**
     * افزودن زیرمنوی صفحه مهاجرت
     */
    public function add_submenu() {
        add_submenu_page(
            'wsc-main-page',
            __( 'وضعیت مهاجرت دیتابیس', 'woo-snappshop-connector' ),
            __( 'مهاجرت دیتابیس', 'woo-snappshop-connector' ),
            'manage_woocommerce',
            'wsc-migration',
            array( $this, 'render_page' )
        );
    }

    /**
     * صفحه اصلی UI
     */
    public function render_page() {

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( __( 'دسترسی کافی ندارید.', 'woo-snappshop-connector' ) );
        }

        $state = get_option( 'wsc_migration_state', array() );

        $mapping = isset( $state['mapping'] )
            ? $state['mapping']
            : array(
                'status'      => 'unknown',
                'last_offset' => 0
            );

        global $wpdb;
        $table = $wpdb->prefix . WSC_MAPPING_TABLE;

        $total = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$table} WHERE wc_product_id = 0"
        );

        $status_label = $this->status_label( $mapping['status'] );

        $progress = $total > 0
            ? round( ( $mapping['last_offset'] / $total ) * 100 )
            : 100;

        ?>

        <div class="wrap">

            <h1><?php _e( 'وضعیت مهاجرت دیتابیس افزونه', 'woo-snappshop-connector' ); ?></h1>

            <table class="widefat fixed striped">

                <tr>
                    <th><?php _e( 'نسخه قبلی دیتابیس', 'woo-snappshop-connector' ); ?></th>
                    <td>
                        <?php echo esc_html(
                            isset( $state['version_from'] ) ? $state['version_from'] : '-'
                        ); ?>
                    </td>
                </tr>

                <tr>
                    <th><?php _e( 'نسخه جدید دیتابیس', 'woo-snappshop-connector' ); ?></th>
                    <td>
                        <?php echo esc_html(
                            isset( $state['version_to'] ) ? $state['version_to'] : '-'
                        ); ?>
                    </td>
                </tr>

                <tr>
                    <th><?php _e( 'وضعیت مهاجرت', 'woo-snappshop-connector' ); ?></th>
                    <td id="wsc-mig-status-text"><?php echo $status_label; ?></td>
                </tr>

                <tr>
                    <th><?php _e( 'پیشرفت', 'woo-snappshop-connector' ); ?></th>
                    <td>
                        <div id="wsc-mig-progress-wrapper" style="background:#eee; width:300px;">
                            <div id="wsc-mig-progress-bar" style="width:<?php echo $progress; ?>%; background:#0073aa; color:#fff; padding:4px 0; text-align:center;">
                                <?php echo $progress; ?>%
                            </div>
                        </div>
                    </td>
                </tr>

                <tr>
                    <th><?php _e( 'آخرین Offset پردازش‌شده', 'woo-snappshop-connector' ); ?></th>
                    <td>
                        <span id="wsc-mig-offset"><?php echo intval( $mapping['last_offset'] ); ?></span>
                        /
                        <span id="wsc-mig-total"><?php echo $total; ?></span>
                    </td>
                </tr>

            </table>

            <br>

            <?php if ( $mapping['status'] !== 'completed' ) : ?>
                <button id="wsc-start-migration" class="button button-primary">
                    <?php _e( 'شروع / ادامه مهاجرت (AJAX)', 'woo-snappshop-connector' ); ?>
                </button>
            <?php endif; ?>

            <form method="post" action="<?php echo admin_url( 'admin-post.php' ); ?>" style="margin-top:15px;">
                <?php wp_nonce_field( 'wsc_reset_migration_action' ); ?>
                <input type="hidden" name="action" value="wsc_reset_migration">

                <button class="button button-secondary" onclick="return confirm('آیا مطمئن هستید؟');">
                    <?php _e( 'حذف وضعیت مهاجرت (Reset)', 'woo-snappshop-connector' ); ?>
                </button>
            </form>

        </div>

        <script>
            jQuery(document).ready(function($){

                let nonce = '<?php echo wp_create_nonce("wsc_sync_nonce"); ?>';

                function fetchStatus() {

                    $.post(ajaxurl, {
                        action: 'wsc_get_migration_status',
                        nonce: nonce
                    }, function(res){

                        if (!res.success) return;

                        let d = res.data;

                        $('#wsc-mig-progress-bar')
                            .css('width', d.progress + '%')
                            .text(d.progress + '%');

                        $('#wsc-mig-offset').text(d.offset);
                        $('#wsc-mig-total').text(d.total);

                        let s = d.status;

                        if (s === 'pending') $('#wsc-mig-status-text').html('<span style="color:orange;">در انتظار</span>');
                        if (s === 'running') $('#wsc-mig-status-text').html('<span style="color:blue;">در حال اجرا</span>');
                        if (s === 'completed') $('#wsc-mig-status-text').html('<span style="color:green;">تکمیل شده</span>');

                        if (s !== 'completed') {
                            setTimeout(fetchStatus, 3000);
                        }

                    });

                }

                $('#wsc-start-migration').on('click', function(e){
                    e.preventDefault();

                    $.post(ajaxurl, {
                        action: 'wsc_run_migration_ajax',
                        nonce: nonce

                    }, function(){
                        fetchStatus();
                    });

                });

                fetchStatus();

            });
        </script>

        <?php
    }

    /**
     * لیبل نمایشی وضعیت
     */
    private function status_label( $status ) {

        switch( $status ) {

            case 'pending':
                return '<span style="color:orange;">در انتظار</span>';

            case 'running':
                return '<span style="color:blue;">در حال اجرا</span>';

            case 'completed':
                return '<span style="color:green;">تکمیل شده</span>';

            default:
                return '<span style="color:red;">نامشخص</span>';
        }

    }

    /**
     * اجرای مهاجرت با post-back (غیر AJAX)
     */
    public function handle_run_migration() {

        if ( ! check_admin_referer( 'wsc_run_migration_action' ) ) {
            wp_die( 'Nonce failed!' );
        }

        $old_version = get_option( 'wsc_db_version', '0' );

        as_schedule_single_action(
            time() + 3,
            'wsc_run_background_migration',
            array( $old_version ),
            'wsc-migrations'
        );

        wp_redirect( admin_url( 'admin.php?page=wsc-migration&scheduled=1' ) );
        exit;
    }

    /**
     * ریست وضعیت مهاجرت
     */
    public function handle_reset_migration() {

        if ( ! check_admin_referer( 'wsc_reset_migration_action' ) ) {
            wp_die( 'Nonce failed!' );
        }

        delete_option( 'wsc_migration_state' );

        wp_redirect( admin_url( 'admin.php?page=wsc-migration&reset=1' ) );
        exit;
    }

}
