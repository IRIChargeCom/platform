<?php
/**
 * فایل: includes/orders/class-wsc-order-sync-repository.php
 * مدیریت جدول سفارشات اسنپ شاپ (CRUD و جستجو)
 * 
 * @package WooCommerce SnappShop Connector
 * @since 2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_Order_Sync_Repository {

    private $table_name;
    private $events_table_name;

    public function __construct() {
        global $wpdb;
        $this->table_name        = $wpdb->prefix . 'wsc_snapp_orders';
        $this->events_table_name = $wpdb->prefix . 'wsc_order_events';
    }

    /**
     * اطمینان از وجود جدول ثبت uuid رویدادهای پردازش‌شده (برای حذف رویداد تکراری)
     */
    public function ensure_events_table() {
        static $checked = false;
        if ( $checked ) {
            return;
        }
        $checked = true;
        if ( function_exists( 'get_option' ) && get_option( 'wsc_order_events_schema_v1' ) === '1' ) {
            return;
        }
        global $wpdb;
        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $this->events_table_name ) );
        if ( $exists !== $this->events_table_name ) {
            $charset = $wpdb->get_charset_collate();
            $sql     = "CREATE TABLE {$this->events_table_name} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                vendor_account_id bigint(20) unsigned NOT NULL DEFAULT 1,
                event_uuid varchar(64) NOT NULL,
                event_type varchar(50) NOT NULL DEFAULT '',
                order_number varchar(100) NOT NULL DEFAULT '',
                source varchar(30) NOT NULL DEFAULT 'polling',
                event_at datetime DEFAULT NULL,
                processed_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_event_uuid (event_uuid),
                KEY idx_vendor_order (vendor_account_id, order_number),
                KEY idx_processed_at (processed_at)
            ) {$charset};";
            $wpdb->query( $sql );
        }

        $orders_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $this->table_name ) );
        if ( $orders_exists === $this->table_name ) {
            $col = $wpdb->get_results( $wpdb->prepare( "SHOW COLUMNS FROM {$this->table_name} LIKE %s", 'last_event_uuid' ) );
            if ( empty( $col ) ) {
                $wpdb->query( "ALTER TABLE {$this->table_name} ADD COLUMN last_event_uuid varchar(64) DEFAULT '' AFTER store_settlement_notes" );
            }
        }

        if ( function_exists( 'update_option' ) ) {
            update_option( 'wsc_order_events_schema_v1', '1', true );
        }
    }

    /**
     * بررسی اینکه آیا رویدادی با این uuid قبلاً پردازش شده است یا خیر
     *
     * @param string $event_uuid
     * @return bool
     */
    public function has_processed_event_uuid( $event_uuid ) {
        $event_uuid = trim( (string) $event_uuid );
        if ( $event_uuid === '' ) {
            return false;
        }
        $this->ensure_events_table();
        global $wpdb;
        $found = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$this->events_table_name} WHERE event_uuid = %s LIMIT 1",
                $event_uuid
            )
        );
        return ! empty( $found );
    }

    /**
     * ثبت uuid رویداد پردازش‌شده در جدول (با INSERT IGNORE جهت ایمنی در اجرای همزمان)
     *
     * @param string      $event_uuid
     * @param int         $vendor_account_id
     * @param string      $event_type
     * @param string      $order_number
     * @param string|null $event_at
     * @param string      $source polling|webhook
     * @return bool
     */
    public function record_processed_event_uuid( $event_uuid, $vendor_account_id = 1, $event_type = '', $order_number = '', $event_at = null, $source = 'polling' ) {
        $event_uuid = trim( (string) $event_uuid );
        if ( $event_uuid === '' ) {
            return false;
        }
        $this->ensure_events_table();
        global $wpdb;

        $clean_event_at = ! empty( $event_at ) ? substr( trim( (string) $event_at ), 0, 19 ) : null;
        $sql            = $wpdb->prepare(
            "INSERT IGNORE INTO {$this->events_table_name} (vendor_account_id, event_uuid, event_type, order_number, source, event_at, processed_at)
             VALUES (%d, %s, %s, %s, %s, %s, %s)",
            max( 1, (int) $vendor_account_id ),
            substr( $event_uuid, 0, 64 ),
            substr( (string) $event_type, 0, 50 ),
            substr( (string) $order_number, 0, 100 ),
            substr( (string) $source, 0, 30 ),
            $clean_event_at,
            current_time( 'mysql' )
        );
        return $wpdb->query( $sql ) !== false;
    }

    /**
     * ذخیره یا به‌روزرسانی سفارش از رویداد API
     *
     * @param array $event_data شامل order_number, event_type, event_at, items, total_amount
     * @return int|WP_Error
     */
    public function save_order_from_event( $event_data ) {
        global $wpdb;

        $order_number = $event_data['order_number'];
        $existing = $wpdb->get_row( $wpdb->prepare( "SELECT id, wc_order_id FROM {$this->table_name} WHERE order_number = %s", $order_number ) );

        $items_with_cost = self::snapshot_items_purchase_price( isset( $event_data['items'] ) && is_array( $event_data['items'] ) ? $event_data['items'] : array() );

        $this->ensure_events_table();

        $data = array(
            'vendor_account_id' => isset( $event_data['vendor_account_id'] ) ? max( 1, (int) $event_data['vendor_account_id'] ) : 1,
            'order_number'      => $order_number,
            'snapp_order_id'    => isset( $event_data['snapp_order_id'] ) ? $event_data['snapp_order_id'] : null,
            'snapp_status'      => $event_data['event_type'],
            'order_date'        => $event_data['event_at'],
            'items_json'        => wp_json_encode( $items_with_cost ),
            'total_amount'      => isset( $event_data['total_amount'] ) ? $event_data['total_amount'] : 0,
            'updated_at'        => current_time( 'mysql' ),
        );
        if ( ! empty( $event_data['event_uuid'] ) ) {
            $data['last_event_uuid'] = substr( trim( (string) $event_data['event_uuid'] ), 0, 64 );
        }

        if ( $existing ) {
            // به‌روزرسانی وضعیت (لغو، مرجوعی)
            if ( $event_data['event_type'] === 'CANCELLATION' ) {
                $data['local_status'] = 'cancelled';
                $data['cancel_date']  = $event_data['event_at'];
            } elseif ( $event_data['event_type'] === 'RETURN_REQUESTED' ) {
                $data['local_status'] = 'return_requested';
                $data['return_request_date'] = $event_data['event_at'];
            } elseif ( $event_data['event_type'] === 'RETURN_CONFIRMED' ) {
                $data['local_status'] = 'returned';
                $data['return_confirmed_date'] = $event_data['event_at'];
            }
            // اگر سفارش قبلاً ایجاد شده در ووکامرس، wc_order_id را نگه دار
            if ( $existing->wc_order_id ) {
                $data['wc_order_id'] = $existing->wc_order_id;
                $data['wc_order_created'] = 1;
            }
            $updated = $wpdb->update( $this->table_name, $data, array( 'id' => $existing->id ) );
            if ( $updated === false ) {
                WSC_Logger::error( "DB Update Error for order {$order_number}: " . $wpdb->last_error );
                return new WP_Error( 'db_update_failed', $wpdb->last_error );
            }
            return $existing->id;
        } else {
            // ثبت سفارش جدید
            $data['local_status'] = 'pending';
            $inserted = $wpdb->insert( $this->table_name, $data );

            if ( $inserted === false ) {
                // اگر به خاطر duplicate بود، رکورد را دوباره بگیر
                $existing_id = $wpdb->get_var(
                    $wpdb->prepare(
                        "SELECT id FROM {$this->table_name} WHERE order_number = %s",
                        $order_number
                    )
                );

                if ( $existing_id ) {
                    return $existing_id;
                }

                WSC_Logger::error( "DB Insert Error for order {$order_number}: " . $wpdb->last_error );
                return new WP_Error( 'db_insert_failed', $wpdb->last_error );
            }

            return $wpdb->insert_id;
        }
    }

    /**
     * ثبت ایجاد سفارش در ووکامرس
     *
     * @param string $order_number
     * @param int    $wc_order_id
     * @return bool
     */
    public function mark_wc_order_created( $order_number, $wc_order_id ) {
        global $wpdb;
        return $wpdb->update(
            $this->table_name,
            array(
                'wc_order_id'      => $wc_order_id,
                'wc_order_created' => 1,
                'local_status'     => 'created',
                'sync_errors'      => null,
            ),
            array( 'order_number' => $order_number ),
            array( '%d', '%d', '%s', '%s' ),
            array( '%s' )
        ) !== false;
    }

    /**
     * بررسی وجود یک پیام خطای مشخص برای سفارش
     *
     * @param string $order_number
     * @param string $error_message
     * @return bool
     */
    public function has_sync_error( $order_number, $error_message ) {
        global $wpdb;
        $existing = $wpdb->get_var( $wpdb->prepare( "SELECT sync_errors FROM {$this->table_name} WHERE order_number = %s", $order_number ) );
        if ( empty( $existing ) ) {
            return false;
        }
        $lines = array_map( 'trim', explode( "\n", $existing ) );
        return in_array( trim( $error_message ), $lines, true );
    }

    /**
     * ثبت خطای sync (مثلاً SKU یافت نشد) با حذف خطوط تکراری و محدودسازی حجم
     *
     * @param string $order_number
     * @param string $error_message
     * @return bool
     */
    public function add_sync_error( $order_number, $error_message ) {
        global $wpdb;
        $existing    = $wpdb->get_var( $wpdb->prepare( "SELECT sync_errors FROM {$this->table_name} WHERE order_number = %s", $order_number ) );
        $clean_error = trim( (string) $error_message );

        $lines = array();
        if ( ! empty( $existing ) ) {
            $raw_lines = array_values( array_filter( array_map( 'trim', explode( "\n", $existing ) ), 'strlen' ) );
            // اگر متن قبلی به سقف ۶۵ کیلوبایت TEXT رسیده و خط آخر بریده شده، خط آخر ناقص را حذف کن
            if ( strlen( $existing ) >= 65000 && count( $raw_lines ) > 1 ) {
                array_pop( $raw_lines );
            }
            $lines = array_values( array_unique( $raw_lines ) );
        }

        if ( $clean_error !== '' && ! in_array( $clean_error, $lines, true ) ) {
            $lines[] = $clean_error;
        }

        // نگهداری حداکثر ۱۰ خط یکتا برای جلوگیری از حجیم‌شدن دیتابیس
        $lines      = array_slice( $lines, -10 );
        $new_errors = implode( "\n", $lines );

        if ( $existing !== null && $new_errors === trim( (string) $existing ) ) {
            return true;
        }

        return $wpdb->update( $this->table_name, array( 'sync_errors' => $new_errors ), array( 'order_number' => $order_number ) ) !== false;
    }

    /**
     * اطمینان از وجود ستون item_origin در جدول سفارشات
     */
    private function ensure_item_origin_column() {
        static $checked = false;
        if ( $checked ) {
            return;
        }
        $checked = true;
        global $wpdb;
        $col = $wpdb->get_results( $wpdb->prepare( "SHOW COLUMNS FROM {$this->table_name} LIKE %s", 'item_origin' ) );
        if ( empty( $col ) ) {
            $wpdb->query( "ALTER TABLE {$this->table_name} ADD COLUMN item_origin varchar(50) DEFAULT NULL AFTER local_status" );
        }
    }

    /**
     * ذخیره مبدأ ارسال سفارش (VENDOR یا انبار اسنپ / FBS) در جدول محلی
     *
     * @param string $order_number
     * @param string $item_origin
     * @return bool
     */
    public function update_item_origin( $order_number, $item_origin ) {
        global $wpdb;
        $this->ensure_item_origin_column();
        $clean = strtoupper( trim( (string) $item_origin ) );
        if ( $clean === '' ) {
            return false;
        }
        return $wpdb->update(
            $this->table_name,
            array( 'item_origin' => $clean ),
            array( 'order_number' => $order_number ),
            array( '%s' ),
            array( '%s' )
        ) !== false;
    }

    /**
     * به‌روزرسانی تاریخ برگشت فیزیکی (دستی توسط ادمین)
     *
     * @param int    $order_id
     * @param string $date (Y-m-d)
     * @return bool
     */
    public function update_return_received_date( $order_id, $date ) {
        global $wpdb;
        return $wpdb->update( $this->table_name, array( 'return_received_date' => $date ), array( 'id' => $order_id ) );
    }

    /**
     * دریافت سفارشات با فیلتر (برای صفحه ادمین)
     *
     * @param array $filters   local_status, order_number, return_received (yes/no)
     * @param int   $per_page
     * @param int   $page
     * @return array ['items' => [], 'total' => int]
     */
    public function get_orders( $filters = array(), $per_page = 20, $page = 1 ) {
        global $wpdb;
        $where = array( '1=1' );
        $params = array();

        if ( ! empty( $filters['local_status'] ) ) {
            $where[] = 'local_status = %s';
            $params[] = $filters['local_status'];
        }
        if ( ! empty( $filters['vendor_account_id'] ) && (int) $filters['vendor_account_id'] > 0 ) {
            $where[] = 'vendor_account_id = %d';
            $params[] = (int) $filters['vendor_account_id'];
        }
        if ( ! empty( $filters['order_number'] ) ) {
            $where[] = 'order_number LIKE %s';
            $params[] = '%' . $wpdb->esc_like( $filters['order_number'] ) . '%';
        }
        if ( isset( $filters['return_received'] ) && $filters['return_received'] === 'yes' ) {
            $where[] = 'return_received_date IS NOT NULL';
        } elseif ( isset( $filters['return_received'] ) && $filters['return_received'] === 'no' ) {
            $where[] = 'return_received_date IS NULL';
        }

        $where_sql = implode( ' AND ', $where );
        $offset = ( $page - 1 ) * $per_page;

        if ( ! empty( $params ) ) {
            $total = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table_name} WHERE {$where_sql}", $params ) );
            $query_params = array_merge( $params, array( $per_page, $offset ) );
            $items = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$this->table_name} WHERE {$where_sql} ORDER BY order_date DESC LIMIT %d OFFSET %d",
                $query_params
            ) );
        } else {
            $total = $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table_name} WHERE {$where_sql}" );
            $items = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$this->table_name} WHERE {$where_sql} ORDER BY order_date DESC LIMIT %d OFFSET %d",
                $per_page, $offset
            ) );
        }

        return array( 'items' => $items, 'total' => $total );
    }

    /**
     * دریافت یک سفارش با شماره سفارش اسنپ
     *
     * @param string $order_number
     * @return object|null
     */
    public function get_order_by_number( $order_number ) {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table_name} WHERE order_number = %s LIMIT 1", $order_number ) );
    }

    /**
     * دریافت یک سفارش با شناسه
     *
     * @param int $id
     * @return object|null
     */
    public function get_order_by_id( $id ) {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table_name} WHERE id = %d", $id ) );
    }
	public function get_wc_order_id_by_snapp_order( $order_number ) {
		global $wpdb;

		return $wpdb->get_var(
			$wpdb->prepare(
				"SELECT wc_order_id
				 FROM {$this->table_name}
				 WHERE order_number = %s
				 LIMIT 1",
				$order_number
			)
		);
	}

    /**
     * ثبت دائمی و فریز کردن قیمت خرید و انبار کالاها در لحظه سفارش
     *
     * @param array $items
     * @return array
     */
    public static function snapshot_items_purchase_price( array $items ) {
        if ( empty( $items ) ) {
            return $items;
        }

        $skus = array();
        foreach ( $items as $it ) {
            $s = isset( $it['sku'] ) ? trim( $it['sku'] ) : '';
            if ( empty( $s ) && ! empty( $it['vendor_product_info_id'] ) ) {
                global $wpdb;
                $map_table = $wpdb->prefix . 'wsc_snappshop_mapping';
                $s = $wpdb->get_var( $wpdb->prepare( "SELECT wc_variation_sku FROM {$map_table} WHERE snapp_shop_id = %s", trim( $it['vendor_product_info_id'] ) ) );
            }
            if ( ! empty( $s ) ) {
                $skus[] = $s;
            }
        }

        if ( empty( $skus ) ) {
            return $items;
        }

        // استخراج قیمت خرید و انبار از پایگاه داده مرکزی dafeir_server
        try {
            $pdo = new PDO( "mysql:host=localhost;dbname=dafeir_server;charset=utf8mb4", "root", "", array(
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ) );
            $placeholders = implode( ',', array_fill( 0, count( $skus ), '?' ) );
            $stmt = $pdo->prepare( "
                SELECT pv.sku, pv.purchase_price, pv.default_accounting_warehouse_id, w.name as warehouse_name
                FROM product_variants pv
                LEFT JOIN warehouses w ON w.id = pv.default_accounting_warehouse_id
                WHERE pv.sku IN ({$placeholders})
            " );
            $stmt->execute( $skus );
            $variant_info = array();
            while ( $r = $stmt->fetch() ) {
                $variant_info[ $r['sku'] ] = $r;
            }

            foreach ( $items as &$it ) {
                $sku = isset( $it['sku'] ) ? trim( $it['sku'] ) : '';
                if ( empty( $sku ) && ! empty( $it['vendor_product_info_id'] ) ) {
                    global $wpdb;
                    $map_table = $wpdb->prefix . 'wsc_snappshop_mapping';
                    $sku = $wpdb->get_var( $wpdb->prepare( "SELECT wc_variation_sku FROM {$map_table} WHERE snapp_shop_id = %s", trim( $it['vendor_product_info_id'] ) ) );
                    $it['sku'] = $sku;
                }

                // اگر قبلاً قیمت خرید فریز نشده بود، قیمت لحظه‌ای فعلی را فریز کن
                if ( ! isset( $it['purchase_price'] ) || $it['purchase_price'] === null ) {
                    if ( isset( $variant_info[ $sku ] ) ) {
                        $it['purchase_price'] = floatval( $variant_info[ $sku ]['purchase_price'] );
                        $it['warehouse_id']   = intval( $variant_info[ $sku ]['default_accounting_warehouse_id'] );
                        $it['warehouse_name'] = $variant_info[ $sku ]['warehouse_name'];
                    } else {
                        $it['purchase_price'] = 0;
                        $it['warehouse_id']   = 2;
                        $it['warehouse_name'] = 'پژواک';
                    }
                }
            }
            unset( $it );
        } catch ( Exception $e ) {
            WSC_Logger::error( "WSC Snapshot purchase price error: " . $e->getMessage() );
        }

        return $items;
    }

}