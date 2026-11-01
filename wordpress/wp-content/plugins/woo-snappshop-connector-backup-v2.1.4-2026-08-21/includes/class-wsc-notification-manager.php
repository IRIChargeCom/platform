<?php
/**
 * فایل: includes/class-wsc-notification-manager.php
 * مدیریت اعلان‌های ادمین (ذخیره، نمایش، ایمیل)
 * 
 * @package WooCommerce SnappShop Connector
 * @since 2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_Notification_Manager {

    private $table_name;

    public function __construct() {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'wsc_notifications';
    }

    /**
     * افزودن اعلان جدید
     *
     * @param string $type     new_order, return_requested, return_confirmed, sync_error
     * @param string $title
     * @param string $message
     * @param int    $order_id (اختیاری) آیدی سفارش در جدول wsc_snapp_orders
     * @return bool
     */
    public function add( $type, $title, $message, $order_id = null ) {
        global $wpdb;
        $result = $wpdb->insert(
            $this->table_name,
            array(
                'type'      => $type,
                'title'     => $title,
                'message'   => $message,
                'order_id'  => $order_id,
                'is_read'   => 0,
                'created_at'=> current_time( 'mysql' ),
            ),
            array( '%s', '%s', '%s', '%d', '%d', '%s' )
        );

        if ( $result ) {
            wp_cache_delete( 'wsc_unread_notifs_count', 'wsc_plugin' );
            $this->maybe_send_email( $type, $title, $message );
            return true;
        }
        return false;
    }

    /**
     * ارسال ایمیل به ادمین (در صورت فعال بودن تنظیمات)
     * برای سادگی، ایمیل به admin_email ارسال می‌شود.
     *
     * @param string $type
     * @param string $title
     * @param string $message
     */
    private function maybe_send_email( $type, $title, $message ) {
        // بررسی می‌کنیم آیا گزینه ارسال ایمیل فعال است (اختیاری)
        $settings = get_option( 'wsc_settings', array() );
        if ( empty( $settings['enable_email_notification'] ) ) {
            return;
        }

        $admin_email = get_option( 'admin_email' );
        $subject = sprintf( '[Snapp! Shop] %s', $title );
        $body = sprintf( "زمان: %s\nنوع: %s\nپیام: %s", current_time( 'mysql' ), $type, $message );
        wp_mail( $admin_email, $subject, $body );
    }

    /**
     * دریافت اعلان‌های خوانده نشده
     *
     * @param int $limit
     * @return array
     */
        public function get_unread( $limit = 20 ) {
        global $wpdb;
        $cache_key = 'wsc_unread_notifs_count';
        $unread = wp_cache_get( $cache_key, 'wsc_plugin' );

        if ( false === $unread ) {
            $unread = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$this->table_name} WHERE is_read = 0 ORDER BY created_at DESC LIMIT %d",
                $limit
            ) );
            wp_cache_set( $cache_key, $unread, 'wsc_plugin', 300 );
        }
        return $unread;
    }



    /**
     * دریافت همه اعلان‌ها با صفحه‌بندی
     *
     * @param int $per_page
     * @param int $page
     * @return array ['items', 'total']
     */
    public function get_all( $per_page = 20, $page = 1 ) {
        global $wpdb;
        $offset = ( $page - 1 ) * $per_page;
        $total = $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table_name}" );
        $items = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$this->table_name} ORDER BY created_at DESC LIMIT %d OFFSET %d",
            $per_page, $offset
        ) );
        return array( 'items' => $items, 'total' => $total );
    }

    /**
     * علامت‌گذاری اعلان به عنوان خوانده شده
     *
     * @param int $id
     * @return bool
     */
    public function mark_as_read( $id ) {
        global $wpdb;
        return $wpdb->update( $this->table_name, array( 'is_read' => 1 ), array( 'id' => $id ) ) !== false;
    }

    /**
     * علامت‌گذاری همه اعلان‌های یک سفارش به عنوان خوانده شده
     *
     * @param int $order_id
     * @return bool
     */
    public function mark_read_by_order( $order_id ) {
        global $wpdb;
        return $wpdb->update( $this->table_name, array( 'is_read' => 1 ), array( 'order_id' => $order_id ) ) !== false;
    }

    /**
     * حذف اعلان‌های قدیمی (اختیاری)
     *
     * @param int $days
     * @return int
     */
    public function delete_old( $days = 30 ) {
        global $wpdb;
        $threshold = date( 'Y-m-d H:i:s', strtotime( "-{$days} days" ) );
        return $wpdb->query( $wpdb->prepare( "DELETE FROM {$this->table_name} WHERE created_at < %s", $threshold ) );
    }
}