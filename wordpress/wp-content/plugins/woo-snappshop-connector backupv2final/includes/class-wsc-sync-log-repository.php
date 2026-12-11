<?php
// File: woo-snappshop-connector/includes/class-wsc-sync-log-repository.php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * کلاس WSC_Sync_Log_Repository
 * 
 * مدیریت جدول لاگ همگام‌سازی (wsc_sync_log).
 * نام ستون‌ها با schema نهایی هماهنگ است: snapp_id (نه snapp_shop_id)
 * 
 * جدول: {prefix}wsc_sync_log
 */
class WSC_Sync_Log_Repository {

    private $table_name;

    public function __construct() {
        global $wpdb;
        $this->table_name = $wpdb->prefix . WSC_SYNC_LOG_TABLE;
    }

    /**
     * ثبت یک لاگ جدید
     */
    public function insert_log( $data ) {
    global $wpdb;

    $defaults = array(
        'vendor_account_id' => 1,
        'product_id'        => 0,
        'parent_id'         => 0,
        'sku'               => '',
        'snapp_id'          => '',          // ← نام ستون در جدول
        'price_sent'        => 0,
        'stock_sent'        => 0,
        'status'            => 'failed',
        'attempt'           => 1,
        'error_message'     => '',
        'created_at'        => current_time( 'mysql' ),
    );

    $data = wp_parse_args( $data, $defaults );

    // Prevent logging during memory crisis
    if (memory_get_usage(true) > 3758096384) { // 3.5GB
        error_log('[WSC-LOG] Skipping log insert - memory critical');
        return false;
    }

    return $wpdb->insert(
        $this->table_name,
        array(
            'vendor_account_id' => max( 1, intval( $data['vendor_account_id'] ) ),
            'product_id'        => intval( $data['product_id'] ),
            'parent_id'         => intval( $data['parent_id'] ),
            'sku'               => sanitize_text_field( $data['sku'] ),
            'snapp_id'          => sanitize_text_field( $data['snapp_id'] ),
            'price_sent'        => intval( $data['price_sent'] ),
            'stock_sent'        => intval( $data['stock_sent'] ),
            'status'            => sanitize_text_field( $data['status'] ),
            'attempt'           => intval( $data['attempt'] ),
            'error_message'     => sanitize_textarea_field( $data['error_message'] ),
            'created_at'        => $data['created_at'],
        ),
        array( '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%s', '%d', '%s', '%s' )
    );
}

    /**
     * به‌روزرسانی وضعیت یک لاگ
     */
    public function update_log_status( $log_id, $status, $error_message = '', $attempt = null ) {
        global $wpdb;

        $data = array( 'status' => sanitize_text_field( $status ) );
        if ( ! empty( $error_message ) ) {
            $data['error_message'] = sanitize_textarea_field( $error_message );
        }
        if ( $attempt !== null ) {
            $data['attempt'] = intval( $attempt );
        }

        return $wpdb->update(
            $this->table_name,
            $data,
            array( 'id' => intval( $log_id ) ),
            array( '%s', '%s', '%d' ),
            array( '%d' )
        ) !== false;
    }

    /**
     * دریافت آخرین لاگ موفق یک محصول
     */
    public function get_last_success_log( $product_id ) {
        global $wpdb;

        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$this->table_name}
             WHERE product_id = %d AND status = 'success'
             ORDER BY created_at DESC
             LIMIT 1",
            $product_id
        ) );
    }

    /**
     * دریافت آخرین لاگ بر اساس snapp_id
     */
    public function get_last_log_by_snapp_id( $snapp_id ) {
        global $wpdb;

        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$this->table_name}
             WHERE snapp_id = %s
             ORDER BY created_at DESC
             LIMIT 1",
            $snapp_id
        ) );
    }

    /**
     * دریافت لاگ‌های یک محصول والد (همه متغیرها)
     */
    public function get_logs_by_parent( $parent_id, $limit = 50, $offset = 0 ) {
        global $wpdb;

        return $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$this->table_name}
             WHERE parent_id = %d
             ORDER BY created_at DESC
             LIMIT %d OFFSET %d",
            $parent_id,
            $limit,
            $offset
        ) );
    }

    /**
     * جستجوی پیشرفته در لاگ‌ها (با پشتیبانی از snapp_id و مرتب‌سازی)
     *
     * @param array  $filters   فیلترها: product_id, parent_id, sku, snapp_id, status, from_date, to_date
     * @param int    $per_page
     * @param int    $page
     * @param string $orderby
     * @param string $order
     * @return array ['items' => array, 'total' => int]
     */
    public function search_logs( $filters = array(), $per_page = 20, $page = 1, $orderby = 'created_at', $order = 'DESC' ) {
        global $wpdb;

        $where = array( '1=1' );
        $params = array();

        if ( ! empty( $filters['vendor_account_id'] ) && (int) $filters['vendor_account_id'] > 0 ) {
            $where[] = 'vendor_account_id = %d';
            $params[] = (int) $filters['vendor_account_id'];
        }

        if ( ! empty( $filters['product_id'] ) ) {
            $where[] = 'product_id = %d';
            $params[] = intval( $filters['product_id'] );
        }

        if ( ! empty( $filters['parent_id'] ) ) {
            $where[] = 'parent_id = %d';
            $params[] = intval( $filters['parent_id'] );
        }

        if ( ! empty( $filters['sku'] ) ) {
            $where[] = 'sku LIKE %s';
            $params[] = '%' . $wpdb->esc_like( trim( $filters['sku'] ) ) . '%';
        }

        if ( ! empty( $filters['snapp_id'] ) ) {
            $where[] = 'snapp_id = %s';
            $params[] = sanitize_text_field( $filters['snapp_id'] );
        }

        if ( ! empty( $filters['status'] ) && in_array( $filters['status'], array( 'success', 'failed', 'permanent_failed' ) ) ) {
            $where[] = 'status = %s';
            $params[] = $filters['status'];
        }

        if ( ! empty( $filters['from_date'] ) ) {
            $where[] = 'created_at >= %s';
            $params[] = $filters['from_date'] . ' 00:00:00';
        }

        if ( ! empty( $filters['to_date'] ) ) {
            $where[] = 'created_at <= %s';
            $params[] = $filters['to_date'] . ' 23:59:59';
        }

        // تأیید orderby معتبر
        $allowed_orderby = array( 'id', 'product_id', 'sku', 'snapp_id', 'status', 'attempt', 'created_at' );
        if ( ! in_array( $orderby, $allowed_orderby ) ) {
            $orderby = 'created_at';
        }
        $order = strtoupper( $order ) === 'ASC' ? 'ASC' : 'DESC';

        $where_sql = implode( ' AND ', $where );

        // شمارش کل
        $count_sql = "SELECT COUNT(*) FROM {$this->table_name} WHERE {$where_sql}";
        if ( ! empty( $params ) ) {
            $count_sql = $wpdb->prepare( $count_sql, $params );
        }
        $total = (int) $wpdb->get_var( $count_sql );

        // دریافت رکوردها
        $offset = ( $page - 1 ) * $per_page;
        $query = "SELECT * FROM {$this->table_name} WHERE {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";
        $params[] = $per_page;
        $params[] = $offset;
        $query = $wpdb->prepare( $query, $params );

        $items = $wpdb->get_results( $query );

        return array(
            'items' => $items,
            'total' => $total,
        );
    }

    /**
     * حذف لاگ‌های قدیمی
     */
    public function delete_old_logs( $days = 30 ) {
        global $wpdb;
        $threshold = date( 'Y-m-d H:i:s', strtotime( "-{$days} days" ) );
        return $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$this->table_name} WHERE created_at < %s",
            $threshold
        ) );
    }

    /**
     * حذف لاگ‌های یک محصول خاص
     */
    public function delete_logs_for_product( $product_id ) {
        global $wpdb;
        return $wpdb->delete( $this->table_name, array( 'product_id' => $product_id ), array( '%d' ) );
    }

    /**
     * حذف لاگ‌های انتخابی (با آرایه ID)
     */
    public function delete_logs_by_ids( $log_ids ) {
        global $wpdb;
        if ( empty( $log_ids ) ) {
            return 0;
        }
        $ids = array_map( 'intval', $log_ids );
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        return $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$this->table_name} WHERE id IN ({$placeholders})",
            $ids
        ) );
    }

    /**
     * آمار سریع لاگ‌ها (برای نمایش در صفحه)
     *
     * @param int $vendor_account_id 0 برای همه پنل‌ها
     */
    public function get_stats( $vendor_account_id = 0 ) {
        global $wpdb;
        $vid = (int) $vendor_account_id;
        $v_where = $vid > 0 ? $wpdb->prepare( ' WHERE vendor_account_id = %d', $vid ) : '';
        $v_and   = $vid > 0 ? $wpdb->prepare( ' AND vendor_account_id = %d', $vid ) : '';

        $total     = $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table_name}{$v_where}" );
        $success   = $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table_name} WHERE status = 'success'{$v_and}" );
        $failed    = $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table_name} WHERE status = 'failed'{$v_and}" );
        $permanent = $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table_name} WHERE status = 'permanent_failed'{$v_and}" );

        return array(
            'total'    => (int) $total,
            'success'  => (int) $success,
            'failed'   => (int) $failed,
            'permanent'=> (int) $permanent,
        );
    }
}
