<?php
/**
 * فایل: includes/class-wsc-vendor-repository.php
 * مدیریت پنل‌های اسنپ‌شاپ (Multi-Vendor) و مهاجرت خودکار تنظیمات پنل اول
 *
 * @package WooCommerce SnappShop Connector
 * @since 2.4.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_Vendor_Repository {

    private $table_name;
    private static $syncing_legacy = false;

    public static function is_syncing_legacy() {
        return self::$syncing_legacy;
    }

    public function __construct() {
        global $wpdb;
        $tbl              = defined( 'WSC_VENDORS_TABLE' ) ? WSC_VENDORS_TABLE : 'wsc_vendors';
        $this->table_name = $wpdb->prefix . $tbl;
        $this->ensure_multi_vendor_schema();
    }

    /**
     * اطمینان از وجود جدول پنل‌ها، ستون‌های vendor_account_id و مهاجرت پنل اول
     */
    public function ensure_multi_vendor_schema() {
        global $wpdb;

        if ( wp_cache_get( 'wsc_mv_schema_v5' ) && get_option( 'wsc_mv_schema_v5_migrated' ) === '1' ) {
            return;
        }

        // ۱) ایجاد جدول wp_wsc_vendors در صورت نبود
        $table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $this->table_name ) );
        if ( $table_exists !== $this->table_name ) {
            $charset = $wpdb->get_charset_collate();
            $sql = "CREATE TABLE {$this->table_name} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                vendor_code varchar(64) NOT NULL,
                label varchar(120) NOT NULL DEFAULT '',
                is_primary tinyint(1) DEFAULT 0,
                is_active tinyint(1) DEFAULT 1,
                api_user_agent varchar(255) DEFAULT '',
                api_token text,
                default_price_percent decimal(6,2) DEFAULT 0,
                max_discount_alert_percent decimal(5,2) DEFAULT 5,
                store_commission_percent decimal(5,2) DEFAULT 14,
                min_net_profit_percent decimal(6,2) DEFAULT 0,
                buybox_undercut_step int(11) DEFAULT 1000,
                reprice_cooldown_minutes int(11) DEFAULT 30,
                enable_auto_reprice tinyint(1) DEFAULT 0,
                auto_reprice_mode varchar(20) DEFAULT 'dry_run',
                auto_reprice_interval varchar(40) DEFAULT 'every_hour',
                reprice_max_step_percent decimal(5,2) DEFAULT 5,
                reprice_max_total_discount_percent decimal(5,2) DEFAULT 20,
                reprice_discount_days int(11) DEFAULT 7,
                reprice_batch_limit int(11) DEFAULT 20,
                anti_self_compete tinyint(1) DEFAULT 1,
                prefer_fbs_drain tinyint(1) DEFAULT 0,
                last_unit_guard_enabled tinyint(1) DEFAULT 1,
                last_unit_threshold int(11) DEFAULT 1,
                last_order_cursor varchar(100) DEFAULT '',
                bb_cron_next_page int(11) DEFAULT 1,
                last_reprice_report longtext,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_vendor_code (vendor_code),
                KEY idx_active (is_active)
            ) {$charset};";
            $wpdb->query( $sql );
        }

        // ۲) افزودن ستون vendor_account_id به جدول‌های مرتبط
        $map_table   = $wpdb->prefix . ( defined( 'WSC_MAPPING_TABLE' ) ? WSC_MAPPING_TABLE : 'wsc_snappshop_mapping' );
        $log_table   = $wpdb->prefix . ( defined( 'WSC_SYNC_LOG_TABLE' ) ? WSC_SYNC_LOG_TABLE : 'wsc_sync_log' );
        $order_table = $wpdb->prefix . 'wsc_snapp_orders';

        foreach ( array( $map_table, $log_table, $order_table ) as $tbl ) {
            $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl ) );
            if ( $exists !== $tbl ) {
                continue;
            }
            $col = $wpdb->get_results( "SHOW COLUMNS FROM {$tbl} LIKE 'vendor_account_id'" );
            if ( empty( $col ) ) {
                $wpdb->query( "ALTER TABLE {$tbl} ADD COLUMN vendor_account_id bigint(20) unsigned NOT NULL DEFAULT 1 AFTER id" );
            }
        }

        // ۳) اصلاح ایندکس جدول نگاشت برای پذیرش SKU مشترک بین چند پنل
        $map_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $map_table ) );
        if ( $map_exists === $map_table ) {
            $old_u1 = $wpdb->get_results( "SHOW INDEX FROM {$map_table} WHERE Key_name = 'unique_snapp_id'" );
            if ( ! empty( $old_u1 ) ) {
                $wpdb->query( "ALTER TABLE {$map_table} DROP INDEX unique_snapp_id" );
            }
            $old_u2 = $wpdb->get_results( "SHOW INDEX FROM {$map_table} WHERE Key_name = 'unique_mapping'" );
            if ( ! empty( $old_u2 ) && count( $old_u2 ) < 3 ) {
                $wpdb->query( "ALTER TABLE {$map_table} DROP INDEX unique_mapping" );
            }
            $new_u1 = $wpdb->get_results( "SHOW INDEX FROM {$map_table} WHERE Key_name = 'unique_vendor_snapp'" );
            if ( empty( $new_u1 ) ) {
                $wpdb->query( "ALTER TABLE {$map_table} ADD UNIQUE KEY unique_vendor_snapp (vendor_account_id, snapp_shop_id)" );
            }
            $new_i1 = $wpdb->get_results( "SHOW INDEX FROM {$map_table} WHERE Key_name = 'idx_vendor_wc'" );
            if ( empty( $new_i1 ) ) {
                $wpdb->query( "ALTER TABLE {$map_table} ADD KEY idx_vendor_wc (vendor_account_id, wc_product_id)" );
            }
        }

        // ۴) انتقال خودکار تنظیمات فعلی به پنل شماره ۱ در صورت خالی بودن جدول
        $count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table_name}" );
        if ( $count === 0 ) {
            $opts = get_option( 'wsc_settings', array() );
            if ( ! is_array( $opts ) ) {
                $opts = array();
            }
            $legacy_vendor_code = ! empty( $opts['api_vendor_id'] ) ? trim( (string) $opts['api_vendor_id'] ) : 'default_vendor';
            $legacy_report      = get_option( 'wsc_last_reprice_report', null );

            $wpdb->insert(
                $this->table_name,
                array(
                    'id'                                 => 1,
                    'vendor_code'                        => $legacy_vendor_code,
                    'label'                              => __( 'پنل اصلی', 'woo-snappshop-connector' ) . ( $legacy_vendor_code !== 'default_vendor' ? " ({$legacy_vendor_code})" : '' ),
                    'is_primary'                         => 1,
                    'is_active'                          => 1,
                    'api_user_agent'                     => isset( $opts['api_user_agent'] ) ? (string) $opts['api_user_agent'] : '',
                    'api_token'                          => isset( $opts['api_token'] ) ? (string) $opts['api_token'] : '',
                    'default_price_percent'              => isset( $opts['default_price_percent'] ) ? (float) $opts['default_price_percent'] : 0,
                    'max_discount_alert_percent'         => isset( $opts['max_discount_alert_percent'] ) ? (float) $opts['max_discount_alert_percent'] : 10,
                    'store_commission_percent'           => isset( $opts['store_commission_percent'] ) ? (float) $opts['store_commission_percent'] : 14,
                    'min_net_profit_percent'             => isset( $opts['min_net_profit_percent'] ) ? (float) $opts['min_net_profit_percent'] : 0,
                    'buybox_undercut_step'               => isset( $opts['buybox_undercut_step'] ) ? max( 100, (int) $opts['buybox_undercut_step'] ) : 1000,
                    'reprice_cooldown_minutes'           => isset( $opts['reprice_cooldown_minutes'] ) ? max( 5, (int) $opts['reprice_cooldown_minutes'] ) : 30,
                    'enable_auto_reprice'                => ! empty( $opts['enable_auto_reprice'] ) ? 1 : 0,
                    'auto_reprice_mode'                  => ( isset( $opts['auto_reprice_mode'] ) && $opts['auto_reprice_mode'] === 'live' ) ? 'live' : 'dry_run',
                    'auto_reprice_interval'              => isset( $opts['auto_reprice_interval'] ) ? (string) $opts['auto_reprice_interval'] : 'every_hour',
                    'reprice_max_step_percent'           => isset( $opts['reprice_max_step_percent'] ) ? (float) $opts['reprice_max_step_percent'] : 5,
                    'reprice_max_total_discount_percent' => isset( $opts['reprice_max_total_discount_percent'] ) ? (float) $opts['reprice_max_total_discount_percent'] : 20,
                    'reprice_discount_days'              => isset( $opts['reprice_discount_days'] ) ? max( 1, (int) $opts['reprice_discount_days'] ) : 7,
                    'reprice_batch_limit'                => isset( $opts['reprice_batch_limit'] ) ? max( 1, (int) $opts['reprice_batch_limit'] ) : 20,
                    'anti_self_compete'                  => 1,
                    'prefer_fbs_drain'                   => 0,
                    'last_unit_guard_enabled'            => 1,
                    'last_unit_threshold'                => 1,
                    'last_order_cursor'                  => (string) get_option( 'wsc_last_order_cursor', '' ),
                    'bb_cron_next_page'                  => max( 1, (int) get_option( 'wsc_bb_cron_next_page', 1 ) ),
                    'last_reprice_report'                => $legacy_report ? wp_json_encode( $legacy_report ) : '',
                )
            );
        }

        // ۵) افزودن ستون‌های سیاست موجودی روی جداول موجود
        $vendor_policy_cols = array(
            'prefer_fbs_drain'        => "ALTER TABLE {$this->table_name} ADD COLUMN prefer_fbs_drain tinyint(1) DEFAULT 0 AFTER anti_self_compete",
            'last_unit_guard_enabled' => "ALTER TABLE {$this->table_name} ADD COLUMN last_unit_guard_enabled tinyint(1) DEFAULT 1 AFTER prefer_fbs_drain",
            'last_unit_threshold'     => "ALTER TABLE {$this->table_name} ADD COLUMN last_unit_threshold int(11) DEFAULT 1 AFTER last_unit_guard_enabled",
        );
        foreach ( $vendor_policy_cols as $col_name => $alter_sql ) {
            $col_exists = $wpdb->get_results( $wpdb->prepare( "SHOW COLUMNS FROM {$this->table_name} LIKE %s", $col_name ) );
            if ( empty( $col_exists ) ) {
                $wpdb->query( $alter_sql );
            }
        }

        wp_cache_set( 'wsc_mv_schema_v5', true );
        update_option( 'wsc_mv_schema_v5_migrated', '1', true );
    }

    /**
     * تبدیل ردیف دیتابیس به آرایه استاندارد و تایپ‌شده
     */
    private static function normalize_row( $row ) {
        if ( ! $row ) {
            return null;
        }
        $r = (array) $row;
        $report = null;
        if ( ! empty( $r['last_reprice_report'] ) ) {
            $decoded = json_decode( (string) $r['last_reprice_report'], true );
            if ( is_array( $decoded ) ) {
                $report = $decoded;
            }
        }
        return array(
            'id'                                 => (int) $r['id'],
            'vendor_code'                        => (string) $r['vendor_code'],
            'api_vendor_id'                      => (string) $r['vendor_code'],
            'label'                              => (string) $r['label'],
            'is_primary'                         => ! empty( $r['is_primary'] ),
            'is_active'                          => ! empty( $r['is_active'] ),
            'api_user_agent'                     => (string) ( $r['api_user_agent'] ?? '' ),
            'api_token'                          => (string) ( $r['api_token'] ?? '' ),
            'default_price_percent'              => (float) ( $r['default_price_percent'] ?? 0 ),
            'max_discount_alert_percent'         => (float) ( $r['max_discount_alert_percent'] ?? 10 ),
            'store_commission_percent'           => (float) ( $r['store_commission_percent'] ?? 14 ),
            'min_net_profit_percent'             => (float) ( $r['min_net_profit_percent'] ?? 0 ),
            'buybox_undercut_step'               => max( 100, (int) ( $r['buybox_undercut_step'] ?? 1000 ) ),
            'reprice_cooldown_minutes'           => max( 5, (int) ( $r['reprice_cooldown_minutes'] ?? 30 ) ),
            'enable_auto_reprice'                => ! empty( $r['enable_auto_reprice'] ),
            'auto_reprice_mode'                  => ( isset( $r['auto_reprice_mode'] ) && $r['auto_reprice_mode'] === 'live' ) ? 'live' : 'dry_run',
            'auto_reprice_interval'              => (string) ( $r['auto_reprice_interval'] ?? 'every_hour' ),
            'reprice_max_step_percent'           => (float) ( $r['reprice_max_step_percent'] ?? 5 ),
            'reprice_max_total_discount_percent' => (float) ( $r['reprice_max_total_discount_percent'] ?? 20 ),
            'reprice_discount_days'              => max( 1, (int) ( $r['reprice_discount_days'] ?? 7 ) ),
            'reprice_batch_limit'                => max( 1, min( 50, (int) ( $r['reprice_batch_limit'] ?? 20 ) ) ),
            'anti_self_compete'                  => ! isset( $r['anti_self_compete'] ) || ! empty( $r['anti_self_compete'] ),
            'prefer_fbs_drain'                   => ! empty( $r['prefer_fbs_drain'] ),
            'last_unit_guard_enabled'            => ! isset( $r['last_unit_guard_enabled'] ) || ! empty( $r['last_unit_guard_enabled'] ),
            'last_unit_threshold'                => isset( $r['last_unit_threshold'] ) ? max( 0, (int) $r['last_unit_threshold'] ) : 1,
            'last_order_cursor'                  => (string) ( $r['last_order_cursor'] ?? '' ),
            'bb_cron_next_page'                  => max( 1, (int) ( $r['bb_cron_next_page'] ?? 1 ) ),
            'last_reprice_report'                => $report,
        );
    }

    /**
     * لیست تمام پنل‌ها (یا فقط پنل‌های فعال)
     *
     * @param bool $only_active
     * @return array
     */
    public function get_all( $only_active = false ) {
        global $wpdb;
        $where = $only_active ? 'WHERE is_active = 1' : '';
        $rows  = $wpdb->get_results( "SELECT * FROM {$this->table_name} {$where} ORDER BY is_primary DESC, id ASC", ARRAY_A );
        if ( empty( $rows ) ) {
            return array();
        }
        $out = array();
        foreach ( $rows as $row ) {
            $out[] = self::normalize_row( $row );
        }
        return $out;
    }

    /**
     * دریافت اطلاعات یک پنل با شناسه
     */
    public function get_by_id( $vendor_account_id ) {
        global $wpdb;
        $id  = (int) $vendor_account_id;
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table_name} WHERE id = %d", $id ), ARRAY_A );
        return self::normalize_row( $row );
    }

    /**
     * دریافت پنل اصلی
     */
    public function get_primary() {
        global $wpdb;
        $row = $wpdb->get_row( "SELECT * FROM {$this->table_name} ORDER BY is_primary DESC, id ASC LIMIT 1", ARRAY_A );
        return self::normalize_row( $row );
    }

    /**
     * دریافت شناسه پنل پیش‌فرض (اصلی)
     */
    public function get_default_vendor_id() {
        $p = $this->get_primary();
        return $p ? (int) $p['id'] : 1;
    }

    /**
     * پاکسازی و آماده کردن فیلدهای ورودی پنل برای درج یا ویرایش
     */
    private function sanitize_vendor_fields( array $data, $is_create = false ) {
        $out = array();

        if ( isset( $data['vendor_code'] ) ) {
            $out['vendor_code'] = sanitize_text_field( trim( (string) $data['vendor_code'] ) );
        }
        if ( isset( $data['label'] ) ) {
            $out['label'] = sanitize_text_field( trim( (string) $data['label'] ) );
        }
        if ( isset( $data['is_active'] ) ) {
            $out['is_active'] = ! empty( $data['is_active'] ) ? 1 : 0;
        } elseif ( $is_create ) {
            $out['is_active'] = 1;
        }
        if ( isset( $data['api_user_agent'] ) ) {
            $out['api_user_agent'] = sanitize_text_field( trim( (string) $data['api_user_agent'] ) );
        }
        if ( isset( $data['api_token'] ) && trim( (string) $data['api_token'] ) !== '' ) {
            $out['api_token'] = trim( (string) $data['api_token'] );
        }
        if ( isset( $data['default_price_percent'] ) ) {
            $out['default_price_percent'] = round( (float) $data['default_price_percent'], 2 );
        }
        if ( isset( $data['max_discount_alert_percent'] ) ) {
            $out['max_discount_alert_percent'] = max( 0.0, min( 99.9, (float) $data['max_discount_alert_percent'] ) );
        }
        if ( isset( $data['store_commission_percent'] ) ) {
            $out['store_commission_percent'] = max( 0.0, min( 99.0, (float) $data['store_commission_percent'] ) );
        }
        if ( isset( $data['min_net_profit_percent'] ) ) {
            $out['min_net_profit_percent'] = max( 0.0, min( 200.0, (float) $data['min_net_profit_percent'] ) );
        }
        if ( isset( $data['buybox_undercut_step'] ) ) {
            $out['buybox_undercut_step'] = max( 100, (int) $data['buybox_undercut_step'] );
        }
        if ( isset( $data['reprice_cooldown_minutes'] ) ) {
            $out['reprice_cooldown_minutes'] = max( 5, (int) $data['reprice_cooldown_minutes'] );
        }
        if ( isset( $data['enable_auto_reprice'] ) ) {
            $out['enable_auto_reprice'] = ! empty( $data['enable_auto_reprice'] ) ? 1 : 0;
        }
        if ( isset( $data['auto_reprice_mode'] ) ) {
            $out['auto_reprice_mode'] = ( $data['auto_reprice_mode'] === 'live' ) ? 'live' : 'dry_run';
        }
        if ( isset( $data['auto_reprice_interval'] ) ) {
            $allowed = array( 'every_thirty_minutes', 'every_hour', 'every_two_hours', 'every_six_hours' );
            $out['auto_reprice_interval'] = in_array( $data['auto_reprice_interval'], $allowed, true ) ? $data['auto_reprice_interval'] : 'every_hour';
        }
        if ( isset( $data['reprice_max_step_percent'] ) ) {
            $out['reprice_max_step_percent'] = max( 0.0, min( 50.0, (float) $data['reprice_max_step_percent'] ) );
        }
        if ( isset( $data['reprice_max_total_discount_percent'] ) ) {
            $out['reprice_max_total_discount_percent'] = max( 1.0, min( 80.0, (float) $data['reprice_max_total_discount_percent'] ) );
        }
        if ( isset( $data['reprice_discount_days'] ) ) {
            $out['reprice_discount_days'] = max( 1, min( 60, (int) $data['reprice_discount_days'] ) );
        }
        if ( isset( $data['reprice_batch_limit'] ) ) {
            $out['reprice_batch_limit'] = max( 1, min( 50, (int) $data['reprice_batch_limit'] ) );
        }
        if ( isset( $data['anti_self_compete'] ) ) {
            $out['anti_self_compete'] = ! empty( $data['anti_self_compete'] ) ? 1 : 0;
        }
        if ( isset( $data['prefer_fbs_drain'] ) ) {
            $out['prefer_fbs_drain'] = ! empty( $data['prefer_fbs_drain'] ) ? 1 : 0;
        }
        if ( isset( $data['last_unit_guard_enabled'] ) ) {
            $out['last_unit_guard_enabled'] = ! empty( $data['last_unit_guard_enabled'] ) ? 1 : 0;
        }
        if ( isset( $data['last_unit_threshold'] ) ) {
            $out['last_unit_threshold'] = max( 0, min( 50, (int) $data['last_unit_threshold'] ) );
        }

        return $out;
    }

    /**
     * افزودن پنل جدید با یک کلیک (بدون نیاز به هیچ تغییر جدول دستی)
     *
     * @param array $data
     * @return int|WP_Error شناسه پنل ایجادشده یا خطا
     */
    public function create_vendor( array $data ) {
        global $wpdb;

        $current_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table_name}" );
        $can_add       = WSC_License_Manager::can_add_vendor( $current_count );
        if ( is_wp_error( $can_add ) ) {
            return $can_add;
        }

        $clean = $this->sanitize_vendor_fields( $data, true );
        if ( empty( $clean['vendor_code'] ) || empty( $clean['api_user_agent'] ) || empty( $clean['api_token'] ) ) {
            return new WP_Error(
                'missing_vendor_credentials',
                __( 'لطفاً شناسه فروشگاه (Vendor ID)، User-Agent و توکن دسترسی را کامل وارد کنید.', 'woo-snappshop-connector' )
            );
        }

        $dup = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$this->table_name} WHERE vendor_code = %s", $clean['vendor_code'] ) );
        if ( $dup ) {
            return new WP_Error(
                'duplicate_vendor_code',
                sprintf( __( 'پنلی با شناسه فروشگاه %s از قبل ثبت شده است.', 'woo-snappshop-connector' ), $clean['vendor_code'] )
            );
        }

        if ( empty( $clean['label'] ) ) {
            $clean['label'] = sprintf( __( 'پنل %s', 'woo-snappshop-connector' ), $clean['vendor_code'] );
        }
        $clean['is_primary'] = ( $current_count === 0 ) ? 1 : 0;

        $inserted = $wpdb->insert( $this->table_name, $clean );
        if ( $inserted === false ) {
            return new WP_Error( 'db_insert_failed', $wpdb->last_error ? $wpdb->last_error : __( 'خطا در ذخیره پنل جدید.', 'woo-snappshop-connector' ) );
        }

        return (int) $wpdb->insert_id;
    }

    /**
     * ویرایش تنظیمات یک پنل
     *
     * @param int   $vendor_account_id
     * @param array $data
     * @return true|WP_Error
     */
    public function update_vendor( $vendor_account_id, array $data ) {
        global $wpdb;

        $id       = (int) $vendor_account_id;
        $existing = $this->get_by_id( $id );
        if ( ! $existing ) {
            return new WP_Error( 'vendor_not_found', __( 'پنل مورد نظر یافت نشد.', 'woo-snappshop-connector' ) );
        }

        $clean = $this->sanitize_vendor_fields( $data, false );
        if ( empty( $clean ) ) {
            return true;
        }

        if ( isset( $clean['vendor_code'] ) && $clean['vendor_code'] !== $existing['vendor_code'] ) {
            $dup = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$this->table_name} WHERE vendor_code = %s AND id != %d", $clean['vendor_code'], $id ) );
            if ( $dup ) {
                return new WP_Error( 'duplicate_vendor_code', __( 'شناسه فروشگاه تکراری است.', 'woo-snappshop-connector' ) );
            }
        }

        $res = $wpdb->update( $this->table_name, $clean, array( 'id' => $id ) );
        if ( $res === false ) {
            return new WP_Error( 'db_update_failed', $wpdb->last_error ? $wpdb->last_error : __( 'خطا در بروزرسانی پنل.', 'woo-snappshop-connector' ) );
        }

        if ( ! empty( $existing['is_primary'] ) ) {
            $this->sync_primary_row_to_legacy_settings( $id );
        }

        return true;
    }

    /**
     * تغییر پنل اصلی سیستم به یکی از پنل‌های موجود (بدون از دست رفتن نگاشت‌ها و سفارش‌های قبلی)
     *
     * @param int $vendor_account_id
     * @return true|WP_Error
     */
    public function set_primary( $vendor_account_id ) {
        global $wpdb;

        $id  = (int) $vendor_account_id;
        $row = $this->get_by_id( $id );
        if ( ! $row ) {
            return new WP_Error( 'vendor_not_found', __( 'پنل مورد نظر یافت نشد.', 'woo-snappshop-connector' ) );
        }

        $wpdb->query( "UPDATE {$this->table_name} SET is_primary = 0" );
        $res = $wpdb->update(
            $this->table_name,
            array( 'is_primary' => 1, 'is_active' => 1 ),
            array( 'id' => $id ),
            array( '%d', '%d' ),
            array( '%d' )
        );
        if ( $res === false ) {
            return new WP_Error( 'db_update_failed', $wpdb->last_error ? $wpdb->last_error : __( 'خطا در تغییر پنل اصلی.', 'woo-snappshop-connector' ) );
        }

        $updated = $this->get_by_id( $id );
        if ( $updated ) {
            update_option( 'wsc_last_order_cursor', (string) $updated['last_order_cursor'] );
            update_option( 'wsc_bb_cron_next_page', max( 1, (int) $updated['bb_cron_next_page'] ) );
            if ( is_array( $updated['last_reprice_report'] ) ) {
                update_option( 'wsc_last_reprice_report', $updated['last_reprice_report'] );
            } else {
                delete_option( 'wsc_last_reprice_report' );
            }
            $this->sync_primary_row_to_legacy_settings( $id );
        }

        return true;
    }

    /**
     * حذف یک پنل غیراصلی (همراه با پاکسازی نگاشت‌های همان پنل)
     *
     * @param int $vendor_account_id
     * @return true|WP_Error
     */
    public function delete_vendor( $vendor_account_id ) {
        global $wpdb;

        $id       = (int) $vendor_account_id;
        $existing = $this->get_by_id( $id );
        if ( ! $existing ) {
            return new WP_Error( 'vendor_not_found', __( 'پنل مورد نظر یافت نشد.', 'woo-snappshop-connector' ) );
        }
        if ( ! empty( $existing['is_primary'] ) ) {
            return new WP_Error( 'cannot_delete_primary', __( 'پنل اصلی قابل حذف نیست.', 'woo-snappshop-connector' ) );
        }

        $map_table = $wpdb->prefix . ( defined( 'WSC_MAPPING_TABLE' ) ? WSC_MAPPING_TABLE : 'wsc_snappshop_mapping' );
        $wpdb->delete( $map_table, array( 'vendor_account_id' => $id ), array( '%d' ) );
        $wpdb->delete( $this->table_name, array( 'id' => $id ), array( '%d' ) );

        return true;
    }

    /**
     * بروزرسانی وضعیت اجرایی پنل (کرسر سفارش، صفحه اسکن بعدی، گزارش رپرایس)
     *
     * @param int   $vendor_account_id
     * @param array $fields
     * @return bool
     */
    public function update_runtime_state( $vendor_account_id, array $fields ) {
        global $wpdb;

        $id     = (int) $vendor_account_id;
        $update = array();

        if ( array_key_exists( 'last_order_cursor', $fields ) ) {
            $update['last_order_cursor'] = (string) $fields['last_order_cursor'];
        }
        if ( array_key_exists( 'bb_cron_next_page', $fields ) ) {
            $update['bb_cron_next_page'] = max( 1, (int) $fields['bb_cron_next_page'] );
        }
        if ( array_key_exists( 'last_reprice_report', $fields ) ) {
            $update['last_reprice_report'] = is_array( $fields['last_reprice_report'] )
                ? wp_json_encode( $fields['last_reprice_report'] )
                : (string) $fields['last_reprice_report'];
        }

        if ( empty( $update ) ) {
            return false;
        }

        $ok = $wpdb->update( $this->table_name, $update, array( 'id' => $id ) ) !== false;

        // حفظ همگامی آپشن‌های قدیمی برای پنل اصلی
        if ( $ok ) {
            $row = $this->get_by_id( $id );
            if ( $row && ! empty( $row['is_primary'] ) ) {
                if ( isset( $update['last_order_cursor'] ) ) {
                    update_option( 'wsc_last_order_cursor', $update['last_order_cursor'] );
                }
                if ( isset( $update['bb_cron_next_page'] ) ) {
                    update_option( 'wsc_bb_cron_next_page', $update['bb_cron_next_page'] );
                }
                if ( isset( $fields['last_reprice_report'] ) && is_array( $fields['last_reprice_report'] ) ) {
                    update_option( 'wsc_last_reprice_report', $fields['last_reprice_report'] );
                }
            }
        }

        return $ok;
    }

    /**
     * همگام‌سازی پنل اصلی به آپشن قدیمی wsc_settings برای سازگاری کامل با کدهای موجود
     */
    public function sync_primary_row_to_legacy_settings( $primary_id = null ) {
        $row = $primary_id ? $this->get_by_id( $primary_id ) : $this->get_primary();
        if ( ! $row || empty( $row['is_primary'] ) ) {
            return;
        }
        $opts = get_option( 'wsc_settings', array() );
        if ( ! is_array( $opts ) ) {
            $opts = array();
        }
        $sync_keys = array(
            'api_user_agent',
            'api_token',
            'default_price_percent',
            'max_discount_alert_percent',
            'store_commission_percent',
            'min_net_profit_percent',
            'buybox_undercut_step',
            'reprice_cooldown_minutes',
            'auto_reprice_mode',
            'auto_reprice_interval',
            'reprice_max_step_percent',
            'reprice_max_total_discount_percent',
            'reprice_discount_days',
            'reprice_batch_limit',
        );
        foreach ( $sync_keys as $k ) {
            if ( isset( $row[ $k ] ) ) {
                $opts[ $k ] = $row[ $k ];
            }
        }
        $opts['api_vendor_id']       = $row['vendor_code'];
        $opts['enable_auto_reprice'] = ! empty( $row['enable_auto_reprice'] ) ? 1 : 0;
        self::$syncing_legacy = true;
        update_option( 'wsc_settings', $opts );
        self::$syncing_legacy = false;
    }

    /**
     * همگام‌سازی برعکس: هنگام ذخیره صفحه تنظیمات قدیمی، مقادیر روی رکورد پنل اصلی هم اعمال شوند
     */
    public function sync_legacy_settings_to_primary() {
        if ( self::$syncing_legacy ) {
            return;
        }
        $primary = $this->get_primary();
        if ( ! $primary ) {
            return;
        }
        $opts = get_option( 'wsc_settings', array() );
        if ( ! is_array( $opts ) ) {
            return;
        }
        $map = $opts;
        if ( ! empty( $opts['api_vendor_id'] ) ) {
            $map['vendor_code'] = trim( (string) $opts['api_vendor_id'] );
        }
        global $wpdb;
        $clean = $this->sanitize_vendor_fields( $map, false );
        if ( ! empty( $clean ) ) {
            $wpdb->update( $this->table_name, $clean, array( 'id' => (int) $primary['id'] ) );
        }
    }
}
