<?php
/**
 * فایل: includes/admin/class-wsc-notifications-page.php
 * صفحه اعلان‌های ادمین
 * 
 * @package WooCommerce SnappShop Connector
 * @since 2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_Notifications_Page {

    private $notification_manager;

    public function __construct() {
        $this->notification_manager = new WSC_Notification_Manager();
        add_action( 'admin_menu', array( $this, 'add_submenu_page' ) );
        add_action( 'admin_post_wsc_mark_notification_read', array( $this, 'mark_read' ) );
        add_action( 'admin_post_wsc_mark_all_notifications_read', array( $this, 'mark_all_read' ) );
    }

    public function add_submenu_page() {
        add_submenu_page(
            'wsc-main-page',
            __( 'اعلان‌های اسنپ شاپ', 'woo-snappshop-connector' ),
            __( 'اعلان‌ها', 'woo-snappshop-connector' ),
            'manage_woocommerce',
            'wsc-notifications',
            array( $this, 'render_page' )
        );
    }

    private function get_unread_badge() {
        $unread = $this->notification_manager->get_unread();
        $count = count( $unread );
        if ( $count > 0 ) {
            return '<span class="awaiting-mod">' . $count . '</span>';
        }
        return '';
    }

    public function render_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( __( 'شما دسترسی کافی ندارید.', 'woo-snappshop-connector' ) );
        }

        $per_page = 20;
        $page = isset( $_GET['paged'] ) ? max( 1, intval( $_GET['paged'] ) ) : 1;
        $data = $this->notification_manager->get_all( $per_page, $page );

        ?>
        <div class="wrap">
            <h1><?php _e( 'اعلان‌های اسنپ شاپ', 'woo-snappshop-connector' ); ?></h1>
            <form method="post" action="<?php echo admin_url( 'admin-post.php' ); ?>">
                <input type="hidden" name="action" value="wsc_mark_all_notifications_read" />
                <?php wp_nonce_field( 'wsc_mark_all_read' ); ?>
                <input type="submit" class="button" value="<?php esc_attr_e( 'علامت‌گذاری همه به عنوان خوانده شده', 'woo-snappshop-connector' ); ?>" />
            </form>
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr><th><?php _e( 'شناسه', 'woo-snappshop-connector' ); ?></th>
                    <th><?php _e( 'نوع', 'woo-snappshop-connector' ); ?></th>
                    <th><?php _e( 'عنوان', 'woo-snappshop-connector' ); ?></th>
                    <th><?php _e( 'پیام', 'woo-snappshop-connector' ); ?></th>
                    <th><?php _e( 'تاریخ', 'woo-snappshop-connector' ); ?></th>
                    <th><?php _e( 'وضعیت', 'woo-snappshop-connector' ); ?></th>
                    <th><?php _e( 'عملیات', 'woo-snappshop-connector' ); ?></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ( $data['items'] as $notif ) : ?>
                    <tr <?php echo $notif->is_read ? '' : 'style="background:#fef5e8;"'; ?>>
                        <td><?php echo $notif->id; ?></td>
                        <td><?php echo esc_html( $notif->type ); ?></td>
                        <td><?php echo esc_html( $notif->title ); ?></td>
                        <td><?php echo nl2br( esc_html( $notif->message ) ); ?></td>
                        <td><?php echo esc_html( $notif->created_at ); ?></td>
                        <td><?php echo $notif->is_read ? 'خوانده شده' : 'جدید'; ?></td>
                        <td>
                            <?php if ( ! $notif->is_read ) : ?>
                                <form method="post" action="<?php echo admin_url( 'admin-post.php' ); ?>" style="display:inline;">
                                    <input type="hidden" name="action" value="wsc_mark_notification_read" />
                                    <input type="hidden" name="notif_id" value="<?php echo $notif->id; ?>" />
                                    <?php wp_nonce_field( 'wsc_mark_read_' . $notif->id ); ?>
                                    <input type="submit" class="button button-small" value="<?php esc_attr_e( 'خوانده شد', 'woo-snappshop-connector' ); ?>" />
                                </form>
                            <?php endif; ?>
                            <?php if ( $notif->order_id ) : ?>
                                <a href="<?php echo admin_url( 'admin.php?page=wsc-orders&order_id=' . $notif->order_id ); ?>" class="button button-small">مشاهده سفارش</a>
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
                        'total' => ceil( $data['total'] / $per_page ),
                        'current' => $page,
                        'format' => '&paged=%#%',
                    ) );
                    ?>
                </div>
            </div>
        </div>
        <?php
    }

    public function mark_read() {
        if ( ! isset( $_GET['notif_id'] ) || ! wp_verify_nonce( $_GET['_wpnonce'], 'wsc_mark_read_' . $_GET['notif_id'] ) ) {
            wp_die( 'Invalid nonce' );
        }
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( 'Access denied' );
        }
        $this->notification_manager->mark_as_read( intval( $_GET['notif_id'] ) );
        wp_redirect( admin_url( 'admin.php?page=wsc-notifications' ) );
        exit;
    }

    public function mark_all_read() {
        // پیاده‌سازی ساده: همه را خوانده کن (در کلاس manager متد getAll و حلقه)
        // برای سادگی، می‌توانید یک کوئری UPDATE کلی بنویسید.
        global $wpdb;
        check_admin_referer( 'wsc_mark_all_read' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( 'Access denied' );
        }
        $wpdb->query( "UPDATE {$wpdb->prefix}wsc_notifications SET is_read = 1 WHERE is_read = 0" );
        wp_redirect( admin_url( 'admin.php?page=wsc-notifications' ) );
        exit;
    }
}