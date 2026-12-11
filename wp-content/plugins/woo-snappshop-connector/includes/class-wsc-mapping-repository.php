<?php
/**
 * فایل: class-wsc-mapping-repository.php
 * مسیر: woo-snappshop-connector/includes/class-wsc-mapping-repository.php
 * 
 * کلاس مدیریت جدول نگاشت SKU به Snapp ID
 * 
 * این کلاس مسئول تمام عملیات دیتابیسی روی جدول {prefix}wsc_snappshop_mapping است.
 * جدول، ارتباط بین SKU محصولات در ووکامرس و شناسه یکتای محصول در اسنپ شاپ را نگهداری می‌کند.
 * 
 * با افزودن UNIQUE KEY روی snapp_shop_id، مشکل Race Condition حل شده است.
 * 
 * @package WooCommerce SnappShop Connector
 * @since 2.0.0
 * @author علی احمدزاده
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // جلوگیری از دسترسی مستقیم
}

class WSC_Mapping_Repository {

    /**
     * @var string نام کامل جدول (با پیشوند وردپرس)
     */
    private $table_name;

    /**
     * سازنده: نام جدول را با استفاده از ثابت WSC_MAPPING_TABLE می‌سازد.
     */
    public function __construct() {
        global $wpdb;
        $this->table_name = $wpdb->prefix . WSC_MAPPING_TABLE;
        $this->ensure_columns();
    }

    /**
     * اطمینان از وجود ستون‌های جدید (بدون نیاز به deactivate/activate)
     */
    private function ensure_columns() {
        global $wpdb;
        $cache_key = 'wsc_columns_checked_v11';
        if ( wp_cache_get( $cache_key ) || get_option( 'wsc_mapping_discount_cols_v8' ) === '1' ) {
            return;
        }
        // بررسی وجود ستون snapp_product_name
        $col = $wpdb->get_results( "SHOW COLUMNS FROM {$this->table_name} LIKE 'snapp_product_name'" );
        if ( empty( $col ) ) {
            $wpdb->query( "ALTER TABLE {$this->table_name} ADD COLUMN snapp_product_name varchar(255) DEFAULT '' AFTER snapp_shop_id" );
        }
        // بررسی وجود ستون is_ignored
        $col2 = $wpdb->get_results( "SHOW COLUMNS FROM {$this->table_name} LIKE 'is_ignored'" );
        if ( empty( $col2 ) ) {
            $wpdb->query( "ALTER TABLE {$this->table_name} ADD COLUMN is_ignored tinyint(1) DEFAULT 0 AFTER snapp_product_name" );
        }
        
        $col3 = $wpdb->get_results( "SHOW COLUMNS FROM {$this->table_name} LIKE 'snapp_price'" );
        if ( empty( $col3 ) ) {
            $wpdb->query( "ALTER TABLE {$this->table_name} ADD COLUMN snapp_price bigint(20) unsigned DEFAULT 0 AFTER is_ignored" );
        }
        
        $col4 = $wpdb->get_results( "SHOW COLUMNS FROM {$this->table_name} LIKE 'snapp_stock'" );
        if ( empty( $col4 ) ) {
            $wpdb->query( "ALTER TABLE {$this->table_name} ADD COLUMN snapp_stock int(11) DEFAULT 0 AFTER snapp_price" );
        }

        $discount_cols = array(
            'snapp_warehouse_stock'         => "ALTER TABLE {$this->table_name} ADD COLUMN snapp_warehouse_stock int(11) DEFAULT 0 AFTER snapp_stock",
            'warehouse_stock_updated_at'    => "ALTER TABLE {$this->table_name} ADD COLUMN warehouse_stock_updated_at datetime DEFAULT NULL AFTER buy_box_updated_at",
            'last_pushed_stock'             => "ALTER TABLE {$this->table_name} ADD COLUMN last_pushed_stock int(11) DEFAULT NULL AFTER warehouse_stock_updated_at",
            'last_remote_accepted_stock'    => "ALTER TABLE {$this->table_name} ADD COLUMN last_remote_accepted_stock int(11) DEFAULT NULL AFTER last_pushed_stock",
            'last_pushed_at'                => "ALTER TABLE {$this->table_name} ADD COLUMN last_pushed_at datetime DEFAULT NULL AFTER last_remote_accepted_stock",
            'vendor_account_id'             => "ALTER TABLE {$this->table_name} ADD COLUMN vendor_account_id bigint(20) unsigned NOT NULL DEFAULT 1 AFTER id",
            'discount_enabled'              => "ALTER TABLE {$this->table_name} ADD COLUMN discount_enabled tinyint(1) DEFAULT 0 AFTER snapp_stock",
            'special_price'                 => "ALTER TABLE {$this->table_name} ADD COLUMN special_price bigint(20) unsigned DEFAULT 0 AFTER discount_enabled",
            'special_price_stock'           => "ALTER TABLE {$this->table_name} ADD COLUMN special_price_stock int(11) DEFAULT 0 AFTER special_price",
            'special_price_start_at'        => "ALTER TABLE {$this->table_name} ADD COLUMN special_price_start_at date DEFAULT NULL AFTER special_price_stock",
            'special_price_end_at'          => "ALTER TABLE {$this->table_name} ADD COLUMN special_price_end_at date DEFAULT NULL AFTER special_price_start_at",
            'discount_price_markup_percent' => "ALTER TABLE {$this->table_name} ADD COLUMN discount_price_markup_percent decimal(5,2) DEFAULT 0 AFTER special_price_end_at",
            'discount_exception_approved'   => "ALTER TABLE {$this->table_name} ADD COLUMN discount_exception_approved tinyint(1) DEFAULT 0 AFTER discount_price_markup_percent",
            'approved_effective_price'      => "ALTER TABLE {$this->table_name} ADD COLUMN approved_effective_price bigint(20) unsigned DEFAULT 0 AFTER discount_exception_approved",
            'discount_base_price'           => "ALTER TABLE {$this->table_name} ADD COLUMN discount_base_price bigint(20) unsigned DEFAULT 0 AFTER approved_effective_price",
            'vendor_product_info_id'        => "ALTER TABLE {$this->table_name} ADD COLUMN vendor_product_info_id varchar(100) DEFAULT '' AFTER discount_base_price",
            'parent_product_number'         => "ALTER TABLE {$this->table_name} ADD COLUMN parent_product_number varchar(50) DEFAULT '' AFTER vendor_product_info_id",
            'product_number'                => "ALTER TABLE {$this->table_name} ADD COLUMN product_number varchar(50) DEFAULT '' AFTER parent_product_number",
            'buy_box_price'                 => "ALTER TABLE {$this->table_name} ADD COLUMN buy_box_price bigint(20) unsigned DEFAULT NULL AFTER product_number",
            'is_buy_box'                    => "ALTER TABLE {$this->table_name} ADD COLUMN is_buy_box tinyint(1) DEFAULT 0 AFTER buy_box_price",
            'is_blacklist'                  => "ALTER TABLE {$this->table_name} ADD COLUMN is_blacklist tinyint(1) DEFAULT 0 AFTER is_buy_box",
            'reference_price'               => "ALTER TABLE {$this->table_name} ADD COLUMN reference_price bigint(20) unsigned DEFAULT 0 AFTER is_blacklist",
            'snapp_active'                  => "ALTER TABLE {$this->table_name} ADD COLUMN snapp_active tinyint(1) DEFAULT 1 AFTER reference_price",
            'buy_box_updated_at'            => "ALTER TABLE {$this->table_name} ADD COLUMN buy_box_updated_at datetime DEFAULT NULL AFTER snapp_active",
            'auto_reprice_locked'           => "ALTER TABLE {$this->table_name} ADD COLUMN auto_reprice_locked tinyint(1) DEFAULT 0 AFTER buy_box_updated_at",
            'last_reprice_at'               => "ALTER TABLE {$this->table_name} ADD COLUMN last_reprice_at datetime DEFAULT NULL AFTER auto_reprice_locked",
            'last_reprice_price'            => "ALTER TABLE {$this->table_name} ADD COLUMN last_reprice_price bigint(20) unsigned DEFAULT 0 AFTER last_reprice_at",
            'last_reprice_note'             => "ALTER TABLE {$this->table_name} ADD COLUMN last_reprice_note varchar(255) DEFAULT '' AFTER last_reprice_price",
        );

        foreach ( $discount_cols as $col_name => $alter_sql ) {
            $exists = $wpdb->get_results( $wpdb->prepare( "SHOW COLUMNS FROM {$this->table_name} LIKE %s", $col_name ) );
            if ( empty( $exists ) ) {
                $wpdb->query( $alter_sql );
            }
        }

        $idx_exists = $wpdb->get_results( "SHOW INDEX FROM {$this->table_name} WHERE Key_name = 'idx_parent_prod'" );
        if ( empty( $idx_exists ) ) {
            $wpdb->query( "ALTER TABLE {$this->table_name} ADD INDEX idx_parent_prod (parent_product_number)" );
        }

        wp_cache_set( $cache_key, true );
        update_option( 'wsc_mapping_discount_cols_v8', '1', true );
    }

    // ======================== متدهای اصلی (Upsert) ========================

    /**
     * درج یا به‌روزرسانی یک رکورد نگاشت (Upsert) – عملیات اتمی
     * 
     * اگر ترکیب (wc_variation_sku, snapp_shop_id) از قبل وجود داشته باشد,
     * رکورد را به‌روز می‌کند (wc_product_id و last_synced را تغییر می‌دهد).
     * 
     * همچنین به لطف UNIQUE KEY روی snapp_shop_id, اگر snapp_id تکراری باشد (با SKU متفاوت)
     * باز هم رکورد به‌روز می‌شود و در نتیجه یک snapp_id فقط یک بار در جدول ظاهر می‌شود.
     * این ویژگی Race Condition را به طور کامل حل می‌کند.
     * 
     * @param int    $product_id آیدی محصول/متغیر در ووکامرس
     * @param string $sku        SKU محصول/متغیر
     * @param string $snapp_id   شناسه محصول در اسنپ شاپ
     * @param string $snapp_product_name نام محصول در اسنپ
     * @param int    $snapp_price قیمت محصول در اسنپ
     * @param int    $snapp_stock موجودی محصول در اسنپ
     * @return bool              true در صورت موفقیت, false در صورت خطا
     */
    public function insert_or_update_mapping( $product_id, $sku, $snapp_id, $snapp_product_name = '', $snapp_price = 0, $snapp_stock = 0, $vendor_account_id = null ) {
        global $wpdb;

        $product_id        = (int) $product_id;
        $sku               = trim( $sku );
        $snapp_id          = trim( $snapp_id );
        $snapp_product_name = trim( $snapp_product_name );
        $vendor_account_id = $vendor_account_id ? max( 1, (int) $vendor_account_id ) : 1;

        if ( empty( $snapp_id ) ) {
            error_log( "WSC Mapping Error: snapp_id is empty (product_id={$product_id}, sku={$sku})" );
            return false;
        }

        // اگر SKU خالی باشد, یک placeholder قرار بده تا UNIQUE KEY مشکل نسازد
        if ( empty( $sku ) ) {
            $sku = '__no_sku__' . $snapp_id;
        }

        $sql = $wpdb->prepare(
            "INSERT INTO {$this->table_name} 
            (vendor_account_id, wc_product_id, wc_variation_sku, snapp_shop_id, snapp_product_name, snapp_price, snapp_stock, last_synced)
            VALUES (%d, %d, %s, %s, %s, %d, %d, %s)
            ON DUPLICATE KEY UPDATE
            vendor_account_id = VALUES(vendor_account_id),
            wc_product_id = VALUES(wc_product_id),
            wc_variation_sku = VALUES(wc_variation_sku),
            snapp_shop_id = VALUES(snapp_shop_id),
            snapp_product_name = VALUES(snapp_product_name),
            snapp_price = VALUES(snapp_price),
            snapp_stock = VALUES(snapp_stock),
            last_synced = VALUES(last_synced)",
            $vendor_account_id,
            $product_id,
            $sku,
            $snapp_id,
            $snapp_product_name,
            $snapp_price,
            $snapp_stock,
            current_time( 'mysql' )
        );

        $result = $wpdb->query( $sql );
        if ( $result === false ) {
            error_log( "WSC Mapping DB Error: " . $wpdb->last_error );
            return false;
        }
        return true;
    }

    public function update_or_replace_mapping( $product_id, $sku, $snapp_id, $snapp_product_name = '', $snapp_price = 0, $snapp_stock = 0, $vendor_account_id = null ) {
        return $this->insert_or_update_mapping( $product_id, $sku, $snapp_id, $snapp_product_name, $snapp_price, $snapp_stock, $vendor_account_id );
    }

    public function get_mappings_for_skus( $skus, $vendor_account_id = null ) {
        global $wpdb;

        if ( empty( $skus ) || ! is_array( $skus ) ) {
            return array();
        }

        $skus = array_unique( array_filter( array_map( 'trim', $skus ) ) );
        if ( empty( $skus ) ) {
            return array();
        }

        $placeholders = implode( ',', array_fill( 0, count( $skus ), '%s' ) );
        $params       = $skus;
        $vendor_sql   = '';
        if ( $vendor_account_id !== null && (int) $vendor_account_id > 0 ) {
            $vendor_sql = ' AND vendor_account_id = %d';
            $params[]   = (int) $vendor_account_id;
        }

        $query = $wpdb->prepare(
            "SELECT IFNULL(vendor_account_id, 1) AS vendor_account_id, wc_variation_sku, snapp_shop_id, snapp_price, snapp_stock,
                    snapp_warehouse_stock, warehouse_stock_updated_at,
                    last_pushed_stock, last_remote_accepted_stock, last_pushed_at,
                    vendor_product_info_id, snapp_active,
                    discount_enabled, special_price, special_price_stock,
                    special_price_start_at, special_price_end_at, discount_price_markup_percent,
                    discount_exception_approved, approved_effective_price, discount_base_price
            FROM {$this->table_name} 
            WHERE wc_variation_sku IN ($placeholders)
              AND snapp_shop_id IS NOT NULL
              AND snapp_shop_id != ''{$vendor_sql}",
            $params
        );

        $results = $wpdb->get_results( $query );
        if ( empty( $results ) ) {
            return array();
        }

        $map = array();
        foreach ( $results as $row ) {
            $sku = $row->wc_variation_sku;
            if ( ! isset( $map[ $sku ] ) ) {
                $map[ $sku ] = array();
            }
            $map[ $sku ][] = array(
                'vendor_account_id'             => isset( $row->vendor_account_id ) ? (int) $row->vendor_account_id : 1,
                'snapp_shop_id'                 => $row->snapp_shop_id,
                'vendor_product_info_id'        => isset( $row->vendor_product_info_id ) ? (string) $row->vendor_product_info_id : '',
                'snapp_active'                  => isset( $row->snapp_active ) ? (int) $row->snapp_active : 1,
                'snapp_price'                   => (int) $row->snapp_price,
                'snapp_stock'                   => (int) $row->snapp_stock,
                'snapp_warehouse_stock'         => isset( $row->snapp_warehouse_stock ) ? (int) $row->snapp_warehouse_stock : 0,
                'warehouse_stock_updated_at'    => ! empty( $row->warehouse_stock_updated_at ) ? (string) $row->warehouse_stock_updated_at : '',
                'last_pushed_stock'             => ( isset( $row->last_pushed_stock ) && $row->last_pushed_stock !== null ) ? (int) $row->last_pushed_stock : null,
                'last_remote_accepted_stock'    => ( isset( $row->last_remote_accepted_stock ) && $row->last_remote_accepted_stock !== null ) ? (int) $row->last_remote_accepted_stock : null,
                'last_pushed_at'                => ! empty( $row->last_pushed_at ) ? (string) $row->last_pushed_at : '',
                'discount_enabled'              => (int) $row->discount_enabled,
                'special_price'                 => (int) $row->special_price,
                'special_price_stock'           => (int) $row->special_price_stock,
                'special_price_start_at'        => $row->special_price_start_at ? (string) $row->special_price_start_at : '',
                'special_price_end_at'          => $row->special_price_end_at ? (string) $row->special_price_end_at : '',
                'discount_price_markup_percent' => isset( $row->discount_price_markup_percent ) ? (float) $row->discount_price_markup_percent : 0.0,
                'discount_exception_approved'   => isset( $row->discount_exception_approved ) ? (int) $row->discount_exception_approved : 0,
                'approved_effective_price'      => isset( $row->approved_effective_price ) ? (int) $row->approved_effective_price : 0,
                'discount_base_price'           => isset( $row->discount_base_price ) ? (int) $row->discount_base_price : 0,
            );
        }

        return $map;
    }

    /**
     * دریافت Snapp IDهای یک SKU
     * 
     * @param string $sku
     * @return array لیست snapp_id ها (ممکن است خالی باشد)
     */
    public function get_snapp_ids_for_sku( $sku ) {
        global $wpdb;

        if ( empty( $sku ) ) {
            return array();
        }

        $results = $wpdb->get_col( $wpdb->prepare(
            "SELECT snapp_shop_id FROM {$this->table_name} WHERE wc_variation_sku = %s",
            $sku
        ) );

        return is_array( $results ) ? $results : array();
    }

    /**
     * دریافت Snapp ID برای چندین SKU به صورت یکجا (Bulk Lookup)
     * 
     * این متد مشکل N+1 را حل می‌کند و برای پردازش دسته‌ای مناسب است.
     * 
     * @param array $skus لیست SKUها (حداکثر ۵۰ عدد توصیه می‌شود)
     * @return array آرایه‌ای با کلید = SKU و مقدار = لیست snapp_id ها
     */
    public function get_snapp_ids_for_skus( $skus ) {
    global $wpdb;

    if ( empty( $skus ) || ! is_array( $skus ) ) {
        return array();
    }

    $skus = array_unique( array_filter( array_map( 'trim', $skus ) ) );
    if ( empty( $skus ) ) {
        return array();
    }

    error_log('[WSC-MAPPING] get_snapp_ids_for_skus | input_skus=' . count($skus) . ' | mem=' . round(memory_get_usage(true)/1048576, 1) . 'MB');

    $placeholders = implode( ',', array_fill( 0, count( $skus ), '%s' ) );
    $query = $wpdb->prepare(
        "SELECT wc_variation_sku, snapp_shop_id 
        FROM {$this->table_name} 
        WHERE wc_variation_sku IN ($placeholders)
          AND snapp_shop_id IS NOT NULL 
          AND snapp_shop_id != ''",
        $skus
    );

    error_log('[WSC-MAPPING] Before query execution | mem=' . round(memory_get_usage(true)/1048576, 1) . 'MB');
    $results = $wpdb->get_results( $query );
    error_log('[WSC-MAPPING] After query execution | rows=' . count($results) . ' | mem=' . round(memory_get_usage(true)/1048576, 1) . 'MB');

    if ( empty( $results ) ) {
        return array();
    }

    $map = array();
    foreach ( $results as $row ) {
        $sku = $row->wc_variation_sku;
        if ( ! isset( $map[ $sku ] ) ) {
            $map[ $sku ] = array();
        }
        $map[ $sku ][] = $row->snapp_shop_id;
    }

    error_log('[WSC-MAPPING] Mapping built | unique_skus=' . count($map) . ' | mem=' . round(memory_get_usage(true)/1048576, 1) . 'MB');

    return $map;
}

    /**
     * دریافت product_id وردپرس بر اساس SKU
     * 
     * این متد جایگزین سریع‌تری برای wc_get_product_id_by_sku() است
     * و از جدول نگاشت برای lookup استفاده می‌کند (بدون نیاز به جدول postmeta).
     * 
     * @param string $sku
     * @return int|null آیدی محصول یا null در صورت عدم وجود
     */
    public function get_product_id_by_sku( $sku ) {
        global $wpdb;

        if ( empty( $sku ) ) {
            return null;
        }

        $product_id = $wpdb->get_var( $wpdb->prepare(
            "SELECT wc_product_id FROM {$this->table_name} WHERE wc_variation_sku = %s LIMIT 1",
            $sku
        ) );

        return $product_id ? (int) $product_id : null;
    }

    /**
     * دریافت رکورد نگاشت با استفاده از Snapp ID (vendor_product_info_id)
     * 
     * زمانی استفاده می‌شود که SKU در رویداد سفارش ارسال نشده باشد.
     * 
     * @param string $snapp_id  شناسه محصول در اسنپ شاپ (vendor_product_info_id)
     * @return object|null  رکورد کامل جدول نگاشت یا null
     */
    public function get_by_snapp_id( $snapp_id ) {
        global $wpdb;

        if ( empty( $snapp_id ) ) {
            return null;
        }

        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$this->table_name} WHERE snapp_shop_id = %s LIMIT 1",
            trim( $snapp_id )
        ) );
    }

    public function get_by_vpi( $vpi, $vendor_account_id = null ) {
        global $wpdb;

        $vpi = trim( (string) $vpi );
        if ( $vpi === '' ) {
            return null;
        }

        if ( $vendor_account_id !== null && (int) $vendor_account_id > 0 ) {
            return $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$this->table_name} WHERE vendor_account_id = %d AND vendor_product_info_id = %s LIMIT 1",
                (int) $vendor_account_id,
                $vpi
            ) );
        }

        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$this->table_name} WHERE vendor_product_info_id = %s LIMIT 1",
            $vpi
        ) );
    }

    // ======================== به‌روزرسانی زمان (Last Synced) ========================

    /**
     * به‌روزرسانی زمان آخرین همگام‌سازی برای یک جفت (SKU, Snapp ID) خاص
     * 
     * @param string $sku
     * @param string $snapp_id
     * @return bool
     */
    public function update_last_synced( $sku, $snapp_id ) {
        global $wpdb;

        if ( empty( $sku ) || empty( $snapp_id ) ) {
            return false;
        }

        $result = $wpdb->update(
            $this->table_name,
            array( 'last_synced' => current_time( 'mysql' ) ),
            array(
                'wc_variation_sku' => $sku,
                'snapp_shop_id'    => $snapp_id
            ),
            array( '%s' ),
            array( '%s', '%s' )
        );

        return ( $result !== false );
    }

    /**
     * به‌روزرسانی زمان آخرین همگام‌سازی برای **همه** Snapp IDهای یک SKU
     * 
     * @param string $sku
     * @return bool|int تعداد رکوردهای به‌روز شده یا false در صورت خطا
     */
    public function update_last_synced_for_sku( $sku ) {
        global $wpdb;

        if ( empty( $sku ) ) {
            return false;
        }

        return $wpdb->update(
            $this->table_name,
            array( 'last_synced' => current_time( 'mysql' ) ),
            array( 'wc_variation_sku' => $sku ),
            array( '%s' ),
            array( '%s' )
        );
    }

    // ======================== عملیات پاکسازی (Safe Cleanup) ========================

    /**
     * پاک کردن تمام رکوردهای جدول نگاشت (تنها در مواقع ضروری, مثل بازنشانی کامل)
     * 
     * ⚠️ با احتیاط استفاده شود.
     * 
     * @return void
     */
    public function clear_all_mappings() {
        global $wpdb;
        $wpdb->query( "TRUNCATE TABLE {$this->table_name}" );
        error_log( "WSC Mapping: All mappings cleared." );
    }

    /**
     * پاکسازی نگاشت‌های یتیم (محصولاتی که در وردپرس حذف شده‌اند)
     * 
     * این متد جایگزین امن delete_old_mappings است و فقط رکوردهایی را حذف می‌کند
     * که product_id آن دیگر در جداول posts وجود ندارد.
     * 
     * @return int تعداد رکوردهای حذف شده
     */
    public function cleanup_orphaned_mappings() {
        global $wpdb;

        $deleted = $wpdb->query(
            "DELETE m FROM {$this->table_name} m
            LEFT JOIN {$wpdb->posts} p ON m.wc_product_id = p.ID
            WHERE p.ID IS NULL AND m.wc_product_id > 0"
        );

        if ( $deleted !== false && $deleted > 0 ) {
            error_log( "WSC Mapping: Cleaned up {$deleted} orphaned mappings." );
        }
        return $deleted === false ? 0 : $deleted;
    }

    // ======================== محصولات یتیم (Orphaned) ========================

    /**
     * دریافت محصولات یتیم (در اسنپ هست ولی در ووکامرس نیست)
     * شامل: بدون SKU, SKU نامعتبر (wc_product_id = 0)
     *
     * @param bool   $show_ignored نمایش نادیده‌گرفته‌شده‌ها
     * @param int    $per_page
     * @param int    $offset
     * @param string $search عبارت جستجو
     * @return array ['items' => [...], 'total' => int]
     */
    public function get_orphaned_mappings( $show_ignored = false, $per_page = 20, $offset = 0, $search = '', $vendor_account_id = 0 ) {
        global $wpdb;

        $where = "WHERE wc_product_id = 0";
        if ( (int) $vendor_account_id > 0 ) {
            $where .= $wpdb->prepare( " AND vendor_account_id = %d", (int) $vendor_account_id );
        }
        if ( ! $show_ignored ) {
            $where .= " AND is_ignored = 0";
        }
        if ( ! empty( $search ) ) {
            $like = '%' . $wpdb->esc_like( $search ) . '%';
            $where .= $wpdb->prepare(
                " AND (snapp_product_name LIKE %s OR wc_variation_sku LIKE %s OR snapp_shop_id LIKE %s)",
                $like, $like, $like
            );
        }

        $total = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$this->table_name} {$where}"
        );

        $items = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$this->table_name} {$where} ORDER BY last_synced DESC LIMIT %d OFFSET %d",
            $per_page, $offset
        ) );

        return array(
            'items' => $items ? $items : array(),
            'total' => $total,
        );
    }

    /**
     * تغییر وضعیت نادیده‌گرفتن یک رکورد
     *
     * @param int  $mapping_id
     * @param bool $ignored
     * @return bool
     */
    public function set_ignored( $mapping_id, $ignored = true ) {
        global $wpdb;
        $result = $wpdb->update(
            $this->table_name,
            array( 'is_ignored' => $ignored ? 1 : 0 ),
            array( 'id' => (int) $mapping_id ),
            array( '%d' ),
            array( '%d' )
        );
        return $result !== false;
    }

    /**
     * شمارش تعداد محصولات یتیم (برای نمایش بج در منو)
     *
     * @return int
     */
    public function count_orphaned( $vendor_account_id = 0 ) {
        global $wpdb;
        $v_sql = (int) $vendor_account_id > 0
            ? $wpdb->prepare( " AND vendor_account_id = %d", (int) $vendor_account_id )
            : '';
        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$this->table_name} WHERE wc_product_id = 0 AND is_ignored = 0{$v_sql}"
        );
    }

    /**
     * به‌روزرسانی قیمت و موجودی اسنپ برای یک شناسه خاص
     * 
     * @param string   $snapp_id          شناسه محصول در اسنپ
     * @param int      $price             قیمت
     * @param int      $stock             موجودی ارسالی (desired_stock)
     * @param int|null $accepted_stock    موجودی تاییدشده توسط پاسخ PATCH
     * @param int|null $vendor_account_id شناسه پنل وندور (اختیاری)
     * @return bool
     */
    public function update_snapp_price_stock( $snapp_id, $price, $stock, $accepted_stock = null, $vendor_account_id = null ) {
        global $wpdb;
        $snapp_id = trim( (string) $snapp_id );
        if ( $snapp_id === '' ) {
            return false;
        }
        $pushed   = max( 0, (int) $stock );
        $accepted = ( $accepted_stock === null ) ? $pushed : max( 0, (int) $accepted_stock );
        $now      = current_time( 'mysql' );
        $where    = array( 'snapp_shop_id' => $snapp_id );
        $where_fmt = array( '%s' );
        if ( $vendor_account_id !== null && (int) $vendor_account_id > 0 ) {
            $where['vendor_account_id'] = (int) $vendor_account_id;
            $where_fmt[]                = '%d';
        }
        $result = $wpdb->update(
            $this->table_name,
            array(
                'snapp_price'                => (int) $price,
                'snapp_stock'                => $accepted,
                'last_pushed_stock'          => $pushed,
                'last_remote_accepted_stock' => $accepted,
                'last_pushed_at'             => $now,
                'last_synced'                => $now,
            ),
            $where,
            array( '%d', '%d', '%d', '%d', '%s', '%s' ),
            $where_fmt
        );
        return ( $result !== false );
    }

    /**
     * به‌روزرسانی فقط موجودی اسنپ (بدون دست زدن به قیمت یا تخفیف، همراه با سقف‌گذاری موجودی تخفیفی)
     *
     * @param string   $snapp_id
     * @param int      $stock
     * @param int|null $vendor_account_id
     * @param int|null $accepted_stock
     * @return bool
     */
    public function update_snapp_stock_only( $snapp_id, $stock, $vendor_account_id = null, $accepted_stock = null ) {
        global $wpdb;
        $snapp_id = trim( (string) $snapp_id );
        if ( $snapp_id === '' ) {
            return false;
        }
        $pushed     = max( 0, (int) $stock );
        $accepted   = ( $accepted_stock === null ) ? $pushed : max( 0, (int) $accepted_stock );
        $now        = current_time( 'mysql' );
        $params     = array( $accepted, $pushed, $accepted, $now, $accepted, $accepted, $now, $snapp_id );
        $vendor_sql = '';
        if ( $vendor_account_id !== null && (int) $vendor_account_id > 0 ) {
            $vendor_sql = ' AND vendor_account_id = %d';
            $params[]   = (int) $vendor_account_id;
        }

        $sql = $wpdb->prepare(
            "UPDATE {$this->table_name}
             SET snapp_stock = %d,
                 last_pushed_stock = %d,
                 last_remote_accepted_stock = %d,
                 last_pushed_at = %s,
                 special_price_stock = CASE WHEN special_price_stock > %d THEN %d ELSE special_price_stock END,
                 last_synced = %s
             WHERE snapp_shop_id = %s{$vendor_sql}",
            $params
        );
        return $wpdb->query( $sql ) !== false;
    }

    /**
     * ثبت رکورد آخرین موجودی ارسال‌شده و پذیرفته‌شده پس از PATCH موفق.
     *
     * @param string   $snapp_id
     * @param int      $pushed_stock
     * @param int|null $accepted_stock
     * @param int|null $vendor_account_id
     * @return bool
     */
    public function record_pushed_stock( $snapp_id, $pushed_stock, $accepted_stock = null, $vendor_account_id = null ) {
        return $this->update_snapp_stock_only( $snapp_id, $pushed_stock, $vendor_account_id, $accepted_stock );
    }

    /**
     * به‌روزرسانی وضعیت فعال/غیرفعال محصول در جدول نگاشت (Active-only)
     *
     * @param string   $snapp_id
     * @param bool|int $active
     * @param int|null $vendor_account_id
     * @return bool
     */
    public function update_snapp_active( $snapp_id, $active, $vendor_account_id = null ) {
        global $wpdb;
        $snapp_id = trim( (string) $snapp_id );
        if ( $snapp_id === '' ) {
            return false;
        }
        $where  = array( 'snapp_shop_id' => $snapp_id );
        $format = array( '%s' );
        if ( $vendor_account_id !== null && (int) $vendor_account_id > 0 ) {
            $where['vendor_account_id'] = (int) $vendor_account_id;
            $format[]                   = '%d';
        }
        $res = $wpdb->update(
            $this->table_name,
            array(
                'snapp_active' => ! empty( $active ) ? 1 : 0,
                'last_synced'  => current_time( 'mysql' ),
            ),
            $where,
            array( '%d', '%s' ),
            $format
        );
        return $res !== false;
    }

    /**
     * جستجوی نگاشت‌های تعریف‌شده در اسنپ بر اساس کد SKU مدل (یا پیشوند SKU)
     *
     * @param string      $sku_query   عبارت جستجو (مثلاً ARF-25-11)
     * @param bool|string $filter_mode false/'all' | true/'active' | 'expired'
     * @param int         $limit       حداکثر تعداد نتایج
     * @return array
     */
    public function search_mappings_by_sku( $sku_query = '', $filter_mode = false, $limit = 200, $vendor_account_id = null ) {
        global $wpdb;

        $where  = array( "snapp_shop_id IS NOT NULL", "snapp_shop_id != ''", "is_ignored = 0", "wc_variation_sku NOT LIKE '\\_\\_no\\_sku\\_\\_%'" );
        $params = array();
        if ( $vendor_account_id !== null && (int) $vendor_account_id > 0 ) {
            $where[]  = "vendor_account_id = %d";
            $params[] = (int) $vendor_account_id;
        }
        $order_by = "wc_variation_sku ASC, id ASC";
        $order_param = null;

        $sku_query = trim( (string) $sku_query );
        if ( $sku_query !== '' ) {
            $like_any    = '%' . $wpdb->esc_like( $sku_query ) . '%';
            $like_prefix = $wpdb->esc_like( $sku_query ) . '%';
            $where[]     = "(wc_variation_sku LIKE %s OR snapp_shop_id = %s)";
            $params[]    = $like_any;
            $params[]    = $sku_query;
            $order_by    = "CASE WHEN wc_variation_sku LIKE %s THEN 0 ELSE 1 END ASC, wc_variation_sku ASC, id ASC";
            $order_param = $like_prefix;
        }

        $today = current_time( 'Y-m-d' );
        if ( $filter_mode === true || $filter_mode === 'active' ) {
            $where[]  = "discount_enabled = 1 AND special_price > 0 AND (special_price_end_at IS NULL OR special_price_end_at >= %s)";
            $params[] = $today;
        } elseif ( $filter_mode === 'expired' ) {
            $where[]  = "special_price > 0 AND (discount_enabled = 0 OR (special_price_end_at IS NOT NULL AND special_price_end_at < %s))";
            $params[] = $today;
            $order_by = "special_price_end_at DESC, wc_variation_sku ASC, id ASC";
        }

        if ( $order_param !== null ) {
            $params[] = $order_param;
        }

        $where_sql = implode( ' AND ', $where );
        $limit     = max( 1, min( 500, (int) $limit ) );
        $params[]  = $limit;

        $sql = "SELECT * FROM {$this->table_name} WHERE {$where_sql} ORDER BY {$order_by} LIMIT %d";
        $prepared = $wpdb->prepare( $sql, $params );
        $results  = $wpdb->get_results( $prepared );

        return is_array( $results ) ? $results : array();
    }

    /**
     * دریافت نگاشت‌ها بر اساس لیست snapp_shop_id
     *
     * @param array $snapp_ids
     * @return array آرایه‌ای با کلید = snapp_shop_id
     */
    public function get_mappings_by_snapp_ids( $snapp_ids ) {
        global $wpdb;

        if ( empty( $snapp_ids ) || ! is_array( $snapp_ids ) ) {
            return array();
        }

        $snapp_ids = array_values( array_unique( array_filter( array_map( 'trim', $snapp_ids ) ) ) );
        if ( empty( $snapp_ids ) ) {
            return array();
        }

        $placeholders = implode( ',', array_fill( 0, count( $snapp_ids ), '%s' ) );
        $query = $wpdb->prepare(
            "SELECT * FROM {$this->table_name} WHERE snapp_shop_id IN ({$placeholders})",
            $snapp_ids
        );

        $results = $wpdb->get_results( $query );
        if ( empty( $results ) ) {
            return array();
        }

        $map = array();
        foreach ( $results as $row ) {
            $map[ $row->snapp_shop_id ] = $row;
        }
        return $map;
    }

    /**
     * ذخیره یا به‌روزرسانی اطلاعات تخفیف یک محصول در جدول نگاشت
     *
     * @param string $snapp_id
     * @param int    $special_price
     * @param int    $special_price_stock
     * @param string $start_at YYYY-MM-DD
     * @param string $end_at   YYYY-MM-DD
     * @param int    $enabled  1 یا 0
     * @return bool
     */
    /**
     * ذخیره یا به‌روزرسانی اطلاعات تخفیف یک محصول در جدول نگاشت
     *
     * @param string $snapp_id
     * @param int    $special_price
     * @param int    $special_price_stock
     * @param string $start_at       YYYY-MM-DD
     * @param string $end_at         YYYY-MM-DD
     * @param int    $enabled        1 یا 0
     * @param float  $markup_percent درصد افزایش قیمت پایه در زمان تخفیف
     * @return bool
     */
    public function update_snapp_discount( $snapp_id, $special_price, $special_price_stock, $start_at, $end_at, $enabled = 1, $markup_percent = 0, $reset_exception = true, $discount_base_price = null ) {
        global $wpdb;

        $snapp_id = trim( (string) $snapp_id );
        if ( empty( $snapp_id ) ) {
            return false;
        }

        $data = array(
            'discount_enabled'              => $enabled ? 1 : 0,
            'special_price'                 => max( 0, (int) $special_price ),
            'special_price_stock'           => max( 0, (int) $special_price_stock ),
            'special_price_start_at'        => ! empty( $start_at ) ? $start_at : null,
            'special_price_end_at'          => ! empty( $end_at ) ? $end_at : null,
            'discount_price_markup_percent' => max( 0, min( 500, round( (float) $markup_percent, 2 ) ) ),
            'last_synced'                   => current_time( 'mysql' ),
        );
        $formats = array( '%d', '%d', '%d', '%s', '%s', '%f', '%s' );

        if ( $discount_base_price !== null ) {
            $data['discount_base_price'] = max( 0, (int) $discount_base_price );
            $formats[] = '%d';
        }

        if ( $reset_exception ) {
            $data['discount_exception_approved'] = 0;
            $data['approved_effective_price']    = 0;
            $formats[] = '%d';
            $formats[] = '%d';
        }

        $result = $wpdb->update(
            $this->table_name,
            $data,
            array( 'snapp_shop_id' => $snapp_id ),
            $formats,
            array( '%s' )
        );

        return ( $result !== false );
    }

    /**
     * پاک کردن تخفیف یک محصول در جدول نگاشت
     *
     * @param string $snapp_id
     * @return bool
     */
    public function clear_snapp_discount( $snapp_id ) {
        global $wpdb;

        $snapp_id = trim( (string) $snapp_id );
        if ( empty( $snapp_id ) ) {
            return false;
        }

        $result = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$this->table_name}
                 SET discount_enabled = 0,
                     special_price = 0,
                     special_price_stock = 0,
                     special_price_start_at = NULL,
                     special_price_end_at = NULL,
                     discount_price_markup_percent = 0,
                     discount_exception_approved = 0,
                     approved_effective_price = 0,
                     discount_base_price = 0,
                     last_synced = %s
                 WHERE snapp_shop_id = %s",
                current_time( 'mysql' ),
                $snapp_id
            )
        );

        return ( $result !== false );
    }

    /**
     * محاسبه قیمت پایه مورد انتظار اسنپ از روی محصول ووکامرس برای یک ردیف نگاشت
     *
     * @param object $row
     * @return int
     */
    public function get_expected_base_price_for_mapping( $row ) {
        if ( ! $row ) {
            return 0;
        }

        $vid         = isset( $row->vendor_account_id ) ? max( 1, (int) $row->vendor_account_id ) : 1;
        $vendor_pct  = null;
        if ( class_exists( 'WSC_Vendor_Repository' ) ) {
            $v_repo = new WSC_Vendor_Repository();
            $v_row  = $v_repo->get_by_id( $vid );
            if ( $v_row ) {
                $vendor_pct = (float) $v_row['default_price_percent'];
            }
        }
        if ( $vendor_pct === null ) {
            $vendor_pct = class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'default_price_percent', 0 ) : 0.0;
        }

        $wc_id = isset( $row->wc_product_id ) ? (int) $row->wc_product_id : 0;
        if ( $wc_id > 0 ) {
            global $wpdb;
            $manual_key_v = '_snappshop_manual_price_' . $vid;
            $metas        = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ('_price', '_snappshop_manual_price', %s)",
                    $wc_id,
                    $manual_key_v
                )
            );
            $raw_price      = 0.0;
            $manual_price   = 0.0;
            $manual_price_v = 0.0;
            if ( is_array( $metas ) ) {
                foreach ( $metas as $meta ) {
                    if ( $meta->meta_key === $manual_key_v ) {
                        $manual_price_v = (float) $meta->meta_value;
                    } elseif ( $meta->meta_key === '_snappshop_manual_price' ) {
                        $manual_price = (float) $meta->meta_value;
                    } elseif ( $meta->meta_key === '_price' ) {
                        $raw_price = (float) $meta->meta_value;
                    }
                }
            }
            if ( $manual_price_v > 0 ) {
                return (int) round( $manual_price_v, -2 );
            }
            $primary_vid = class_exists( 'WSC_Vendor_Repository' ) ? (int) ( new WSC_Vendor_Repository() )->get_default_vendor_id() : 1;
            if ( $vid === $primary_vid && $manual_price > 0 ) {
                return (int) round( $manual_price, -2 );
            }
            if ( $raw_price > 0 ) {
                return $vendor_pct > 0
                    ? (int) round( $raw_price * ( 1 + ( $vendor_pct / 100 ) ), -2 )
                    : (int) round( $raw_price, -2 );
            }
        }

        if ( $wc_id > 0 && function_exists( 'wc_get_product' ) ) {
            $product = wc_get_product( $wc_id );
            if ( $product && class_exists( 'WSC_Plugin' ) ) {
                return (int) WSC_Plugin::get_instance()->get_product_manager()->calculate_final_price( $product );
            }
        }

        return 0;
    }

    /**
     * شمارش تعداد محصولات دارای تخفیف فعال
     *
     * @param int|null $vendor_account_id
     * @return int
     */
    public function count_active_discounts( $vendor_account_id = null ) {
        global $wpdb;
        $today      = current_time( 'Y-m-d' );
        $params     = array( $today );
        $vendor_sql = '';
        if ( $vendor_account_id !== null && (int) $vendor_account_id > 0 ) {
            $vendor_sql = ' AND vendor_account_id = %d';
            $params[]   = (int) $vendor_account_id;
        }
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->table_name}
                 WHERE discount_enabled = 1
                   AND special_price > 0
                   AND (special_price_end_at IS NULL OR special_price_end_at >= %s){$vendor_sql}",
                $params
            )
        );
    }

    /**
     * همگام‌سازی اطلاعات تخفیف دریافتی از پاسخ API اسنپ با جدول نگاشت
     *
     * @param string     $snapp_id
     * @param array|null $api_discount فیلد discount از پاسخ API اسنپ
     * @return void
     */
    public function sync_discount_from_api_payload( $snapp_id, $api_discount ) {
        global $wpdb;

        $today    = current_time( 'Y-m-d' );
        $existing = $this->get_by_snapp_id( $snapp_id );
        $live_snapp_price      = $existing ? (int) $existing->snapp_price : 0;
        $current_expected_base = $existing ? $this->get_expected_base_price_for_mapping( $existing ) : 0;

        if ( is_array( $api_discount ) && ! empty( $api_discount['special_price'] ) && (int) $api_discount['special_price'] > 0 ) {
            $sp       = (int) $api_discount['special_price'];
            $sp_stock = isset( $api_discount['stock'] ) ? (int) $api_discount['stock'] : 0;
            $start    = ! empty( $api_discount['start_at'] ) ? substr( trim( (string) $api_discount['start_at'] ), 0, 10 ) : $today;
            $end      = ! empty( $api_discount['end_at'] ) ? substr( trim( (string) $api_discount['end_at'] ), 0, 10 ) : '';

            if ( empty( $end ) || $end >= $today ) {
                $existing_markup = ( $existing && isset( $existing->discount_price_markup_percent ) ) ? (float) $existing->discount_price_markup_percent : 0;
                $live_effective  = ( $live_snapp_price > 0 && $live_snapp_price < $sp ) ? $live_snapp_price : $sp;
                $saved_base      = ( $existing && ! empty( $existing->discount_base_price ) ) ? (int) $existing->discount_base_price : 0;
                $base_to_save    = $saved_base > 0 ? $saved_base : ( $current_expected_base > 0 ? $current_expected_base : $live_snapp_price );
                $wc_changed      = ( $saved_base > 0 && $current_expected_base > 0 && $current_expected_base !== $saved_base );
                $keep_exception  = ( ! $wc_changed && $existing && ! empty( $existing->discount_exception_approved ) && (int) $existing->approved_effective_price === $live_effective );
                $this->update_snapp_discount( $snapp_id, $sp, $sp_stock, $start, $end, 1, $existing_markup, ! $keep_exception, $base_to_save );
                return;
            }
        }

        // اگر تخفیف در پاسخ اسنپ وجود ندارد یا منقضی شده، فقط در صورتی اقدام کن که تاریخ شروع آینده (زمان‌بندی شده) نباشد
        if ( $existing && ! empty( $existing->discount_enabled ) ) {
            $local_start = ! empty( $existing->special_price_start_at ) ? (string) $existing->special_price_start_at : '';
            $local_end   = ! empty( $existing->special_price_end_at ) ? (string) $existing->special_price_end_at : '';
            if ( empty( $local_start ) || $local_start <= $today ) {
                // اگر تخفیف به دلیل رسیدن تاریخ پایان منقضی شده، سابقه آن را برای تمدید مجدد حفظ کن
                if ( ! empty( $local_end ) && $local_end < $today ) {
                    $wpdb->update(
                        $this->table_name,
                        array(
                            'discount_enabled'            => 0,
                            'discount_exception_approved' => 0,
                            'approved_effective_price'    => 0,
                            'discount_base_price'         => 0,
                        ),
                        array( 'snapp_shop_id' => trim( (string) $snapp_id ) ),
                        array( '%d', '%d', '%d', '%d' ),
                        array( '%s' )
                    );
                } else {
                    $this->clear_snapp_discount( $snapp_id );
                }
                return;
            }
        }

        // اگر محصول قبلاً به‌عنوان استثنای افت قیمت پایه تایید شده ولی قیمت لایو اسنپ یا قیمت پایه ووکامرس تغییر کرده، نیاز به بررسی مجدد دارد
        $saved_base = ( $existing && ! empty( $existing->discount_base_price ) ) ? (int) $existing->discount_base_price : 0;
        $wc_changed = ( $saved_base > 0 && $current_expected_base > 0 && $current_expected_base !== $saved_base );
        if ( $existing && ! empty( $existing->discount_exception_approved ) && ( (int) $existing->approved_effective_price !== $live_snapp_price || $wc_changed ) ) {
            $wpdb->update(
                $this->table_name,
                array(
                    'discount_exception_approved' => 0,
                    'approved_effective_price'    => 0,
                ),
                array( 'snapp_shop_id' => trim( (string) $snapp_id ) ),
                array( '%d', '%d' ),
                array( '%s' )
            );
        }
    }

    /**
     * محاسبه قیمت مؤثر فعلی روی اسنپ برای یک رکورد نگاشت
     *
     * @param object      $row
     * @param string|null $today
     * @return int
     */
    public function get_effective_snapp_price_for_row( $row, $today = null ) {
        if ( ! $row ) {
            return 0;
        }
        if ( $today === null ) {
            $today = current_time( 'Y-m-d' );
        }
        $snapp_price = isset( $row->snapp_price ) ? (int) $row->snapp_price : 0;
        $sp          = isset( $row->special_price ) ? (int) $row->special_price : 0;
        $end_at      = ! empty( $row->special_price_end_at ) ? (string) $row->special_price_end_at : '';
        $is_active   = ! empty( $row->discount_enabled ) && $sp > 0 && ( $end_at === '' || $end_at >= $today );

        if ( $is_active ) {
            if ( $snapp_price > 0 && $snapp_price < $sp ) {
                return $snapp_price;
            }
            return $sp;
        }

        return $snapp_price;
    }

    /**
     * ساخت زیرکوئری بررسی تخفیف‌ها و قیمت‌های مشکوک اسنپ نسبت به قیمت پایه مورد انتظار
     *
     * @param float|null $threshold_percent
     * @param string     $status               'pending' | 'approved' | 'all'
     * @param string     $search
     * @param bool       $include_out_of_stock شامل کالاهایی که هم در ووکامرس و هم در اسنپ موجودی صفر دارند
     * @return array ['inner_sql' => string, 'where_sql' => string, 'params' => array]
     */
    private function build_excessive_discounts_query_parts( $threshold_percent = null, $status = 'pending', $search = '', $include_out_of_stock = false, $vendor_account_id = null ) {
        global $wpdb;

        $vendor_cfg = null;
        if ( $vendor_account_id !== null && (int) $vendor_account_id > 0 && class_exists( 'WSC_Vendor_Repository' ) ) {
            $v_repo     = new WSC_Vendor_Repository();
            $vendor_cfg = $v_repo->get_by_id( (int) $vendor_account_id );
        }

        if ( $threshold_percent === null ) {
            $threshold_percent = $vendor_cfg
                ? (float) $vendor_cfg['max_discount_alert_percent']
                : ( class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'max_discount_alert_percent', 10 ) : 10.0 );
        } else {
            $threshold_percent = max( 0.0, (float) $threshold_percent );
        }

        $default_percent = $vendor_cfg
            ? (float) $vendor_cfg['default_price_percent']
            : ( class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'default_price_percent', 0 ) : 0.0 );
        $today           = current_time( 'Y-m-d' );

        $expected_base_sql = "
            CASE
                WHEN IFNULL(CAST(pm_manual.meta_value AS DECIMAL(15,2)), 0) > 0
                    THEN ROUND(CAST(pm_manual.meta_value AS DECIMAL(15,2)), -2)
                WHEN {$default_percent} > 0
                    THEN ROUND(CAST(pm_price.meta_value AS DECIMAL(15,2)) * (1 + ({$default_percent} / 100)), -2)
                ELSE ROUND(CAST(pm_price.meta_value AS DECIMAL(15,2)), -2)
            END
        ";

        $effective_snapp_sql = "
            CASE
                WHEN m.discount_enabled = 1
                     AND m.special_price > 0
                     AND (m.special_price_end_at IS NULL OR m.special_price_end_at >= %s)
                    THEN CASE
                        WHEN m.snapp_price > 0 AND m.snapp_price < m.special_price THEN m.snapp_price
                        ELSE m.special_price
                    END
                ELSE m.snapp_price
            END
        ";

        $inner_where = "
            WHERE m.snapp_shop_id IS NOT NULL
              AND m.snapp_shop_id != ''
              AND m.is_ignored = 0
              AND m.wc_product_id > 0
        ";
        $params = array( $today );

        if ( $vendor_account_id !== null && (int) $vendor_account_id > 0 ) {
            $inner_where .= " AND m.vendor_account_id = %d";
            $params[]     = (int) $vendor_account_id;
        }

        $search = trim( (string) $search );
        if ( $search !== '' ) {
            $like = '%' . $wpdb->esc_like( $search ) . '%';
            $inner_where .= " AND (m.wc_variation_sku LIKE %s OR m.snapp_shop_id LIKE %s OR m.snapp_product_name LIKE %s OR p.post_title LIKE %s)";
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $inner_sql = "
            SELECT
                m.*,
                p.post_title AS wc_post_title,
                p.post_parent AS wc_parent_id,
                IFNULL(CAST(pm_stock.meta_value AS SIGNED), 0) AS wc_stock,
                IFNULL(CAST(pm_price.meta_value AS DECIMAL(15,2)), 0) AS wc_raw_price,
                IFNULL(CAST(pm_manual.meta_value AS DECIMAL(15,2)), 0) AS wc_manual_price,
                ({$expected_base_sql}) AS expected_base_price,
                ({$effective_snapp_sql}) AS effective_snapp_price
            FROM {$this->table_name} m
            INNER JOIN {$wpdb->posts} p ON (p.ID = m.wc_product_id AND p.post_type IN ('product', 'product_variation') AND p.post_status = 'publish')
            LEFT JOIN {$wpdb->postmeta} pm_stock ON (p.ID = pm_stock.post_id AND pm_stock.meta_key = '_stock')
            LEFT JOIN {$wpdb->postmeta} pm_price ON (p.ID = pm_price.post_id AND pm_price.meta_key = '_price')
            LEFT JOIN {$wpdb->postmeta} pm_manual ON (p.ID = pm_manual.post_id AND pm_manual.meta_key = '_snappshop_manual_price')
            {$inner_where}
        ";

        $outer_where = "
            WHERE t.expected_base_price > 0
              AND t.effective_snapp_price > 0
              AND t.effective_snapp_price < t.expected_base_price
              AND ROUND(((t.expected_base_price - t.effective_snapp_price) / t.expected_base_price) * 100, 2) > %f
        ";
        $params[] = $threshold_percent;

        if ( ! $include_out_of_stock ) {
            $outer_where .= " AND (t.wc_stock > 0 OR t.snapp_stock > 0)";
        }

        if ( $status === 'pending' ) {
            $outer_where .= " AND (t.discount_exception_approved = 0 OR t.approved_effective_price != t.effective_snapp_price OR t.discount_base_price != t.expected_base_price)";
        } elseif ( $status === 'approved' ) {
            $outer_where .= " AND t.discount_exception_approved = 1 AND t.approved_effective_price = t.effective_snapp_price AND t.discount_base_price = t.expected_base_price";
        }

        return array(
            'inner_sql' => $inner_sql,
            'where_sql' => $outer_where,
            'params'    => $params,
        );
    }

    public function count_excessive_discounts( $threshold_percent = null, $status = 'pending', $include_out_of_stock = false, $vendor_account_id = null ) {
        global $wpdb;

        $parts = $this->build_excessive_discounts_query_parts( $threshold_percent, $status, '', $include_out_of_stock, $vendor_account_id );
        $sql   = "SELECT COUNT(*) FROM ({$parts['inner_sql']}) AS t {$parts['where_sql']}";
        $count = $wpdb->get_var( $wpdb->prepare( $sql, $parts['params'] ) );

        return (int) $count;
    }

    public function get_excessive_discounts( $threshold_percent = null, $status = 'pending', $search = '', $limit = 200, $include_out_of_stock = false, $vendor_account_id = null ) {
        global $wpdb;

        $parts    = $this->build_excessive_discounts_query_parts( $threshold_percent, $status, $search, $include_out_of_stock, $vendor_account_id );
        $limit    = max( 1, min( 500, (int) $limit ) );
        $params   = $parts['params'];
        $params[] = $limit;

        $sql = "
            SELECT t.*,
                   ROUND(((t.expected_base_price - t.effective_snapp_price) / t.expected_base_price) * 100, 2) AS drop_percent
            FROM ({$parts['inner_sql']}) AS t
            {$parts['where_sql']}
            ORDER BY drop_percent DESC, t.id ASC
            LIMIT %d
        ";

        $results = $wpdb->get_results( $wpdb->prepare( $sql, $params ) );
        return is_array( $results ) ? $results : array();
    }

    /**
     * تایید استثنا یا لغو تایید استثنا برای یک یا چند محصول
     *
     * @param array|string $snapp_ids
     * @param bool         $approve
     * @return int تعداد رکوردهای به‌روزشده
     */
    public function approve_discount_exception( $snapp_ids, $approve = true ) {
        global $wpdb;

        if ( ! is_array( $snapp_ids ) ) {
            $snapp_ids = array( $snapp_ids );
        }
        $snapp_ids = array_values( array_unique( array_filter( array_map( 'trim', $snapp_ids ) ) ) );
        if ( empty( $snapp_ids ) ) {
            return 0;
        }

        if ( ! $approve ) {
            $placeholders = implode( ',', array_fill( 0, count( $snapp_ids ), '%s' ) );
            $updated = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$this->table_name}
                     SET discount_exception_approved = 0,
                         approved_effective_price = 0
                     WHERE snapp_shop_id IN ({$placeholders})",
                    $snapp_ids
                )
            );
            return $updated === false ? 0 : (int) $updated;
        }

        $mappings = $this->get_mappings_by_snapp_ids( $snapp_ids );
        if ( empty( $mappings ) ) {
            return 0;
        }

        $today   = current_time( 'Y-m-d' );
        $updated = 0;

        foreach ( $mappings as $sid => $row ) {
            $effective_price     = $this->get_effective_snapp_price_for_row( $row, $today );
            $expected_base_price = $this->get_expected_base_price_for_mapping( $row );
            if ( $expected_base_price <= 0 && ! empty( $row->snapp_price ) ) {
                $expected_base_price = (int) $row->snapp_price;
            }
            $res = $wpdb->update(
                $this->table_name,
                array(
                    'discount_exception_approved' => 1,
                    'approved_effective_price'    => max( 0, (int) $effective_price ),
                    'discount_base_price'         => max( 0, (int) $expected_base_price ),
                ),
                array( 'snapp_shop_id' => $sid ),
                array( '%d', '%d', '%d' ),
                array( '%s' )
            );
            if ( $res !== false ) {
                $updated++;
            }
        }

        return $updated;
    }

    /**
     * ذخیره اطلاعات بای باکس، قیمت مرجع، بلک‌لیست، موجودی انبار اسنپ (warehouse_stock) و شناسه‌های محصول دریافتی از API اسنپ
     *
     * @param string   $snapp_id
     * @param array    $api_product آرایه محصول دریافتی از API اسنپ
     * @param int|null $vendor_account_id
     * @return bool
     */
    public function update_snapp_market_meta( $snapp_id, $api_product, $vendor_account_id = null ) {
        global $wpdb;

        $snapp_id = trim( (string) $snapp_id );
        if ( $snapp_id === '' || ! is_array( $api_product ) ) {
            return false;
        }

        $vpi         = isset( $api_product['vendor_product_info_id'] ) ? trim( (string) $api_product['vendor_product_info_id'] ) : '';
        $parent_no   = isset( $api_product['parent_product_number'] ) ? trim( (string) $api_product['parent_product_number'] ) : '';
        $prod_no     = isset( $api_product['product_number'] ) ? trim( (string) $api_product['product_number'] ) : '';
        $has_buy_box = isset( $api_product['buy_box'] ) && $api_product['buy_box'] !== null && (int) $api_product['buy_box'] > 0;
        $buy_box     = $has_buy_box ? (int) $api_product['buy_box'] : null;
        $is_buy_box  = ! empty( $api_product['is_buy_box'] ) ? 1 : 0;
        $is_bl       = ! empty( $api_product['is_blacklist'] ) ? 1 : 0;
        $ref_price   = isset( $api_product['reference_price']['price'] ) ? max( 0, (int) $api_product['reference_price']['price'] ) : 0;
        $has_active  = array_key_exists( 'active', $api_product );
        $active      = $has_active ? ( $api_product['active'] ? 1 : 0 ) : 1;
        $has_wh      = array_key_exists( 'warehouse_stock', $api_product );
        $wh_stock    = ( $has_wh && $api_product['warehouse_stock'] !== null ) ? max( 0, (int) $api_product['warehouse_stock'] ) : 0;
        $now         = current_time( 'mysql' );

        $set_parts = array();
        $params    = array();
        if ( $vpi !== '' ) {
            $set_parts[] = 'vendor_product_info_id = %s';
            $params[]    = $vpi;
        }
        if ( $parent_no !== '' ) {
            $set_parts[] = 'parent_product_number = %s';
            $params[]    = $parent_no;
        }
        if ( $prod_no !== '' ) {
            $set_parts[] = 'product_number = %s';
            $params[]    = $prod_no;
        }
        if ( $buy_box === null ) {
            $set_parts[] = 'buy_box_price = NULL';
        } else {
            $set_parts[] = 'buy_box_price = %d';
            $params[]    = $buy_box;
        }
        $set_parts[] = 'is_buy_box = %d';
        $params[]    = $is_buy_box;
        $set_parts[] = 'is_blacklist = %d';
        $params[]    = $is_bl;
        $set_parts[] = 'reference_price = %d';
        $params[]    = $ref_price;
        if ( $has_active ) {
            $set_parts[] = 'snapp_active = %d';
            $params[]    = $active;
        }
        if ( $has_wh ) {
            $set_parts[] = 'snapp_warehouse_stock = %d';
            $params[]    = $wh_stock;
            $set_parts[] = 'warehouse_stock_updated_at = %s';
            $params[]    = $now;
        }
        $set_parts[] = 'buy_box_updated_at = %s';
        $params[]    = $now;
        $params[]    = $snapp_id;

        $where_sql = 'snapp_shop_id = %s';
        if ( $vendor_account_id !== null && (int) $vendor_account_id > 0 ) {
            $where_sql .= ' AND vendor_account_id = %d';
            $params[]   = (int) $vendor_account_id;
        }

        $sql = $wpdb->prepare(
            "UPDATE {$this->table_name} SET " . implode( ', ', $set_parts ) . " WHERE {$where_sql}",
            $params
        );

        $res = $wpdb->query( $sql );
        return ( $res !== false );
    }

    /**
     * شمارش تعداد تخفیف‌های منقضی‌شده قابل تمدید
     *
     * @return int
     */
    public function count_expired_discounts( $vendor_account_id = null ) {
        global $wpdb;
        $today      = current_time( 'Y-m-d' );
        $params     = array( $today );
        $vendor_sql = '';
        if ( $vendor_account_id !== null && (int) $vendor_account_id > 0 ) {
            $vendor_sql = ' AND vendor_account_id = %d';
            $params[]   = (int) $vendor_account_id;
        }
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->table_name}
                 WHERE special_price > 0
                   AND (discount_enabled = 0 OR (special_price_end_at IS NOT NULL AND special_price_end_at < %s)){$vendor_sql}",
                $params
            )
        );
    }

    /**
     * دریافت بهای خرید و انبار پیش‌فرض از دیتابیس مرکزی (dafeir_server)
     *
     * @param array $skus
     * @return array [sku => ['purchase_price' => float, 'warehouse_id' => int, 'warehouse_name' => string]]
     */
    public function get_dafeir_variants_cost( array $skus ) {
        $skus = array_values( array_unique( array_filter( array_map( 'trim', $skus ) ) ) );
        if ( empty( $skus ) ) {
            return array();
        }

        try {
            $pdo = new PDO( 'mysql:host=localhost;dbname=dafeir_server;charset=utf8mb4', 'root', '', array(
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ) );

            $results = array();
            foreach ( array_chunk( $skus, 400 ) as $chunk ) {
                $placeholders = implode( ',', array_fill( 0, count( $chunk ), '?' ) );
                $sql = "
                    SELECT pv.sku,
                           pv.purchase_price,
                           pv.default_accounting_warehouse_id AS warehouse_id,
                           w.name AS warehouse_name
                    FROM product_variants pv
                    LEFT JOIN warehouses w ON w.id = pv.default_accounting_warehouse_id
                    WHERE pv.sku IN ({$placeholders})
                ";
                $stmt = $pdo->prepare( $sql );
                $stmt->execute( $chunk );
                while ( $row = $stmt->fetch() ) {
                    $results[ $row['sku'] ] = array(
                        'purchase_price' => (float) $row['purchase_price'],
                        'warehouse_id'   => (int) $row['warehouse_id'],
                        'warehouse_name' => (string) ( $row['warehouse_name'] ?? '' ),
                    );
                }
            }
            return $results;
        } catch ( Exception $e ) {
            return array();
        }
    }

    /**
     * محاسبه کف قیمت فروش ایمن روی اسنپ (نقطه سر‌به‌سر + حداقل سود خالص مجاز)
     * با در نظر گرفتن کسورات اسنپ (کارمزد، مالیات کارمزد، ارسال با کف، زیرساخت) و کارمزد انبار پژواک
     *
     * @param float      $purchase_price
     * @param bool       $is_pezhvak
     * @param float|null $min_profit_percent
     * @return array ['effective_cost' => int, 'min_safe_price' => int]
     */
    public static function calculate_min_safe_price( $purchase_price, $is_pezhvak = false, $min_profit_percent = null, $store_comm_override = null ) {
        $purchase_price = (float) $purchase_price;
        if ( $purchase_price <= 0 ) {
            return array( 'effective_cost' => 0, 'min_safe_price' => 0 );
        }

        if ( $store_comm_override !== null ) {
            $store_comm_pct = $is_pezhvak ? max( 0.0, (float) $store_comm_override ) / 100.0 : 0.0;
        } else {
            $store_comm_pct = $is_pezhvak && class_exists( 'WSC_Settings' )
                ? (float) WSC_Settings::get( 'store_commission_percent', 14 ) / 100.0
                : 0.0;
        }
        $effective_cost = $purchase_price * ( 1.0 + $store_comm_pct );

        if ( $min_profit_percent === null ) {
            $min_profit_percent = class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'min_net_profit_percent', 0 ) : 0.0;
        }
        $target_net = $effective_cost * ( 1.0 + max( 0.0, (float) $min_profit_percent ) / 100.0 );

        $comm_pct   = ( class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'snapp_commission_percent', 15 ) : 15.0 ) / 100.0;
        $vat_pct    = ( class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'snapp_vat_commission_percent', 10 ) : 10.0 ) / 100.0;
        $ship_pct   = ( class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'snapp_shipping_percent', 7 ) : 7.0 ) / 100.0;
        $ship_floor = class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'snapp_shipping_min_floor', 70000 ) : 70000.0;
        $infra_pct  = ( class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'snapp_infrastructure_percent', 1 ) : 1.0 ) / 100.0;

        $r_comm      = $comm_pct * ( 1.0 + $vat_pct );
        $denom_pct   = 1.0 - $r_comm - $infra_pct - $ship_pct;
        $denom_floor = 1.0 - $r_comm - $infra_pct;

        if ( $denom_pct <= 0.05 || $denom_floor <= 0.05 ) {
            return array( 'effective_cost' => (int) round( $effective_cost ), 'min_safe_price' => 0 );
        }

        $p_pct = $target_net / $denom_pct;
        if ( ( $p_pct * $ship_pct ) >= $ship_floor ) {
            $raw_safe = $p_pct;
        } else {
            $raw_safe = ( $target_net + $ship_floor ) / $denom_floor;
        }

        $min_safe_price = (int) ( ceil( $raw_safe / 100 ) * 100 );

        return array(
            'effective_cost' => (int) round( $effective_cost ),
            'min_safe_price' => $min_safe_price,
        );
    }

    /**
     * محاسبه دریافتی خالص اسنپ به ازای یک قیمت فروش مشخص
     *
     * @param float $selling_price
     * @return int
     */
    public static function calculate_net_after_snapp( $selling_price ) {
        if ( class_exists( 'WSC_FBS_Report_Page' ) ) {
            return (int) WSC_FBS_Report_Page::calculate_snapp_claim_amount( $selling_price );
        }
        $price = (float) $selling_price;
        if ( $price <= 0 ) {
            return 0;
        }
        $comm_pct   = ( class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'snapp_commission_percent', 15 ) : 15.0 ) / 100.0;
        $vat_pct    = ( class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'snapp_vat_commission_percent', 10 ) : 10.0 ) / 100.0;
        $ship_pct   = ( class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'snapp_shipping_percent', 7 ) : 7.0 ) / 100.0;
        $ship_floor = class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'snapp_shipping_min_floor', 70000 ) : 70000.0;
        $infra_pct  = ( class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'snapp_infrastructure_percent', 1 ) : 1.0 ) / 100.0;

        $commission = $comm_pct * $price;
        $deductions = $commission + ( $vat_pct * $commission ) + max( $ship_floor, $ship_pct * $price ) + ( $infra_pct * $price );
        return (int) round( max( 0, $price - $deductions ) );
    }

    /**
     * دریافت لیست رصد بای باکس و تحلیل کف سود ایمن (با آگاهی از مدل والد چندسایزی)
     *
     * @param array $args ['filter' => ..., 'search' => ..., 'only_in_stock' => bool, 'limit' => int]
     * @return array ['items' => array, 'stats' => array]
     */
    public function get_buybox_monitor_data( $args = array() ) {
        global $wpdb;

        $filter        = isset( $args['filter'] ) ? (string) $args['filter'] : 'losing_profitable';
        $search        = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';
        $only_in_stock = ! isset( $args['only_in_stock'] ) || ! empty( $args['only_in_stock'] );
        $limit         = isset( $args['limit'] ) ? max( 1, min( 500, (int) $args['limit'] ) ) : 200;

        $vendor_id = isset( $args['vendor_account_id'] ) && (int) $args['vendor_account_id'] > 0
            ? (int) $args['vendor_account_id']
            : ( class_exists( 'WSC_Vendor_Repository' ) ? ( new WSC_Vendor_Repository() )->get_default_vendor_id() : 1 );

        $vendor_cfg = null;
        if ( class_exists( 'WSC_Vendor_Repository' ) ) {
            $v_repo     = new WSC_Vendor_Repository();
            $vendor_cfg = $v_repo->get_by_id( $vendor_id );
        }

        $default_percent   = $vendor_cfg ? (float) $vendor_cfg['default_price_percent'] : ( class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'default_price_percent', 0 ) : 0.0 );
        $undercut_step     = $vendor_cfg ? max( 100, (int) $vendor_cfg['buybox_undercut_step'] ) : ( class_exists( 'WSC_Settings' ) ? max( 100, (int) WSC_Settings::get( 'buybox_undercut_step', 1000 ) ) : 1000 );
        $min_profit_pct    = $vendor_cfg ? (float) $vendor_cfg['min_net_profit_percent'] : ( class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'min_net_profit_percent', 0 ) : 0.0 );
        $store_comm_pct    = $vendor_cfg ? (float) $vendor_cfg['store_commission_percent'] : ( class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'store_commission_percent', 14 ) : 14.0 );
        $anti_self_compete = $vendor_cfg ? ! empty( $vendor_cfg['anti_self_compete'] ) : true;
        $today             = current_time( 'Y-m-d' );

        // استخراج کدهای والد برنده در همین پنل
        $winning_parents_col = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT parent_product_number
                 FROM {$this->table_name}
                 WHERE vendor_account_id = %d
                   AND is_buy_box = 1
                   AND parent_product_number IS NOT NULL
                   AND parent_product_number != ''",
                $vendor_id
            )
        );
        $winning_parents = is_array( $winning_parents_col ) ? array_flip( $winning_parents_col ) : array();

        // استخراج موارد برنده در سایر پنل‌های خودمان (برای جلوگیری از خودرقابتی)
        $other_win_skus    = array();
        $other_win_parents = array();
        $other_winners     = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT wc_variation_sku, parent_product_number
                 FROM {$this->table_name}
                 WHERE vendor_account_id != %d
                   AND is_buy_box = 1",
                $vendor_id
            )
        );
        if ( is_array( $other_winners ) ) {
            foreach ( $other_winners as $ow ) {
                if ( ! empty( $ow->wc_variation_sku ) ) {
                    $other_win_skus[ (string) $ow->wc_variation_sku ] = true;
                }
                if ( ! empty( $ow->parent_product_number ) ) {
                    $other_win_parents[ (string) $ow->parent_product_number ] = true;
                }
            }
        }

        $where = "
            WHERE m.vendor_account_id = %d
              AND m.snapp_shop_id IS NOT NULL
              AND m.snapp_shop_id != ''
              AND m.is_ignored = 0
              AND m.wc_product_id > 0
              AND m.wc_variation_sku NOT LIKE '\\_\\_no\\_sku\\_\\_%'
        ";
        $params = array( $vendor_id );

        if ( $only_in_stock ) {
            $where .= " AND (IFNULL(CAST(pm_stock.meta_value AS SIGNED), 0) > 0 OR m.snapp_stock > 0)";
        }
        if ( $search !== '' ) {
            $like = '%' . $wpdb->esc_like( $search ) . '%';
            $where .= " AND (m.wc_variation_sku LIKE %s OR m.snapp_shop_id LIKE %s OR m.parent_product_number LIKE %s OR m.snapp_product_name LIKE %s OR p.post_title LIKE %s)";
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $manual_meta_key = '_snappshop_manual_price_' . $vendor_id;
        $sql = "
            SELECT
                m.*,
                p.post_title AS wc_post_title,
                p.post_parent AS wc_parent_id,
                IFNULL(CAST(pm_stock.meta_value AS SIGNED), 0) AS wc_stock,
                IFNULL(CAST(pm_price.meta_value AS DECIMAL(15,2)), 0) AS wc_raw_price,
                IFNULL(CAST(pm_manual_v.meta_value AS DECIMAL(15,2)), IFNULL(CAST(pm_manual.meta_value AS DECIMAL(15,2)), 0)) AS wc_manual_price
            FROM {$this->table_name} m
            INNER JOIN {$wpdb->posts} p ON (p.ID = m.wc_product_id AND p.post_type IN ('product', 'product_variation') AND p.post_status = 'publish')
            LEFT JOIN {$wpdb->postmeta} pm_stock ON (p.ID = pm_stock.post_id AND pm_stock.meta_key = '_stock')
            LEFT JOIN {$wpdb->postmeta} pm_price ON (p.ID = pm_price.post_id AND pm_price.meta_key = '_price')
            LEFT JOIN {$wpdb->postmeta} pm_manual ON (p.ID = pm_manual.post_id AND pm_manual.meta_key = '_snappshop_manual_price')
            LEFT JOIN {$wpdb->postmeta} pm_manual_v ON (p.ID = pm_manual_v.post_id AND pm_manual_v.meta_key = '{$manual_meta_key}')
            {$where}
            ORDER BY m.parent_product_number ASC, m.wc_variation_sku ASC
        ";

        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) );

        if ( ! is_array( $rows ) ) {
            $rows = array();
        }

        $all_skus = array();
        foreach ( $rows as $r ) {
            $all_skus[] = (string) $r->wc_variation_sku;
        }
        $costs_map = $this->get_dafeir_variants_cost( $all_skus );

        $stats = array(
            'scanned_total'       => 0,
            'with_buybox'         => 0,
            'winners'             => 0,
            'self_panel_won'      => 0,
            'losing_profitable'   => 0,
            'losing_unprofitable' => 0,
            'tied'                => 0,
            'blacklisted'         => 0,
            'last_scan_at'        => '',
        );

        $last_scan_ts          = 0;
        $filtered_items        = array();
        $losing_profit_cands   = array();
        $losing_no_cost_count  = 0;

        foreach ( $rows as $r ) {
            if ( ! empty( $r->buy_box_updated_at ) ) {
                $stats['scanned_total']++;
                $ts = strtotime( $r->buy_box_updated_at );
                if ( $ts > $last_scan_ts ) {
                    $last_scan_ts = $ts;
                    $stats['last_scan_at'] = (string) $r->buy_box_updated_at;
                }
            }

            $sku         = (string) $r->wc_variation_sku;
            $parent_no   = (string) ( $r->parent_product_number ?? '' );
            $buy_box     = isset( $r->buy_box_price ) && $r->buy_box_price !== null ? (int) $r->buy_box_price : 0;
            $is_buy_box  = ! empty( $r->is_buy_box );
            $is_bl       = ! empty( $r->is_blacklist );
            $ref_price   = isset( $r->reference_price ) ? (int) $r->reference_price : 0;
            $parent_won  = ( $parent_no !== '' && isset( $winning_parents[ $parent_no ] ) );

            $wc_manual = (float) $r->wc_manual_price;
            $wc_raw    = (float) $r->wc_raw_price;
            if ( $wc_manual > 0 ) {
                $expected_base = (int) round( $wc_manual, -2 );
            } elseif ( $default_percent > 0 ) {
                $expected_base = (int) round( $wc_raw * ( 1 + ( $default_percent / 100 ) ), -2 );
            } else {
                $expected_base = (int) round( $wc_raw, -2 );
            }

            $snapp_price     = (int) $r->snapp_price;
            $sp              = (int) $r->special_price;
            $end_at          = ! empty( $r->special_price_end_at ) ? (string) $r->special_price_end_at : '';
            $has_active_disc = ! empty( $r->discount_enabled ) && $sp > 0 && ( $end_at === '' || $end_at >= $today );
            $effective_snapp = $has_active_disc
                ? ( ( $snapp_price > 0 && $snapp_price < $sp ) ? $snapp_price : $sp )
                : $snapp_price;
            if ( $effective_snapp <= 0 ) {
                $effective_snapp = $expected_base;
            }

            // محاسبه کف قیمت ایمن بر اساس قیمت خرید و کارمزد انبار
            $cost_info      = isset( $costs_map[ $sku ] ) ? $costs_map[ $sku ] : null;
            $purchase_price = $cost_info ? (float) $cost_info['purchase_price'] : 0.0;
            $wh_id          = $cost_info ? (int) $cost_info['warehouse_id'] : 0;
            $wh_name        = $cost_info ? (string) $cost_info['warehouse_name'] : '';
            $is_pezhvak     = ( $wh_id === 2 );

            $safe_calc      = self::calculate_min_safe_price( $purchase_price, $is_pezhvak, $min_profit_pct, $store_comm_pct );
            $effective_cost = $safe_calc['effective_cost'];
            $min_safe_price = $safe_calc['min_safe_price'];

            if ( $is_bl ) {
                $stats['blacklisted']++;
            }
            if ( $buy_box > 0 ) {
                $stats['with_buybox']++;
            }

            // دسته‌بندی وضعیت بای باکس (همراه با بررسی برنده بودن در پنل دیگر خودمان)
            $bb_status           = 'no_buybox';
            $can_compete         = false;
            $suggested_price     = 0;
            $other_self_won      = isset( $other_win_skus[ $sku ] ) || ( $parent_no !== '' && isset( $other_win_parents[ $parent_no ] ) );

            if ( $buy_box > 0 ) {
                if ( $effective_snapp > $buy_box ) {
                    if ( $anti_self_compete && $other_self_won ) {
                        $bb_status = 'self_panel_won';
                        $stats['self_panel_won']++;
                    } else {
                        $bb_status = 'losing_clear';
                        $target    = max( 1000, $buy_box - $undercut_step );
                        if ( $purchase_price > 0 && $effective_cost > 0 ) {
                            $losing_profit_cands[] = array(
                                'purchase_price' => $purchase_price,
                                'is_pezhvak'     => $is_pezhvak,
                                'effective_cost' => $effective_cost,
                                'target'         => $target,
                            );
                        } else {
                            $losing_no_cost_count++;
                        }
                        if ( $min_safe_price > 0 ) {
                            if ( $target >= $min_safe_price ) {
                                $can_compete     = true;
                                $suggested_price = $target;
                                $stats['losing_profitable']++;
                            } else {
                                $can_compete     = false;
                                $suggested_price = $min_safe_price;
                                $stats['losing_unprofitable']++;
                            }
                        } else {
                            // بدون بهای خرید در دیتابیس مرکزی: فقط محاسبه بدون کف قفل‌شده
                            $can_compete     = true;
                            $suggested_price = $target;
                            $stats['losing_profitable']++;
                        }
                    }
                } elseif ( $is_buy_box || $parent_won ) {
                    $bb_status = 'winner';
                    $stats['winners']++;
                } elseif ( $anti_self_compete && $other_self_won ) {
                    $bb_status = 'self_panel_won';
                    $stats['self_panel_won']++;
                } else {
                    $bb_status = 'tied_losing';
                    $target    = max( 1000, $buy_box - $undercut_step );
                    $can_compete = ( $min_safe_price <= 0 || $target >= $min_safe_price );
                    $suggested_price = $can_compete ? $target : $min_safe_price;
                    $stats['tied']++;
                }
            } elseif ( $is_buy_box ) {
                $bb_status = 'winner';
                $stats['winners']++;
            }

            $net_at_current   = self::calculate_net_after_snapp( $effective_snapp );
            $profit_at_curr   = $effective_cost > 0 ? ( $net_at_current - $effective_cost ) : null;
            $net_at_suggested = $suggested_price > 0 ? self::calculate_net_after_snapp( $suggested_price ) : 0;
            $profit_at_sugg   = ( $effective_cost > 0 && $suggested_price > 0 ) ? ( $net_at_suggested - $effective_cost ) : null;

            $match = false;
            switch ( $filter ) {
                case 'losing_profitable':
                    $match = ( $bb_status === 'losing_clear' && $can_compete );
                    break;
                case 'losing_unprofitable':
                    $match = ( $bb_status === 'losing_clear' && ! $can_compete );
                    break;
                case 'losing_all':
                    $match = ( $bb_status === 'losing_clear' );
                    break;
                case 'tied':
                    $match = ( $bb_status === 'tied_losing' );
                    break;
                case 'winners':
                    $match = ( $bb_status === 'winner' || $bb_status === 'self_panel_won' );
                    break;
                case 'self_won':
                    $match = ( $bb_status === 'self_panel_won' );
                    break;
                case 'blacklist':
                    $match = $is_bl;
                    break;
                case 'all':
                default:
                    $match = ( $buy_box > 0 || $is_buy_box || $is_bl );
                    break;
            }

            if ( ! $match ) {
                continue;
            }

            $parent_id = ! empty( $r->wc_parent_id ) ? (int) $r->wc_parent_id : (int) $r->wc_product_id;
            $edit_url  = $parent_id > 0 && function_exists( 'get_edit_post_link' ) ? (string) get_edit_post_link( $parent_id, 'raw' ) : '';

            $filtered_items[] = array(
                'snapp_id'             => (string) $r->snapp_shop_id,
                'vpi'                  => (string) ( $r->vendor_product_info_id ?? '' ),
                'sku'                  => $sku,
                'wc_product_id'        => (int) $r->wc_product_id,
                'wc_title'             => (string) $r->wc_post_title,
                'snapp_name'           => (string) $r->snapp_product_name,
                'edit_url'             => $edit_url,
                'parent_product_number'=> $parent_no,
                'wc_stock'             => (int) $r->wc_stock,
                'snapp_stock'          => (int) $r->snapp_stock,
                'expected_base_price'  => $expected_base,
                'snapp_price'          => $snapp_price,
                'special_price'        => $has_active_disc ? $sp : 0,
                'has_active_discount'  => $has_active_disc,
                'effective_snapp_price'=> $effective_snapp,
                'buy_box_price'        => $buy_box,
                'is_buy_box'           => $is_buy_box,
                'parent_has_winner'    => $parent_won,
                'other_self_won'       => $other_self_won,
                'vendor_account_id'    => $vendor_id,
                'is_blacklist'         => $is_bl,
                'reference_price'      => $ref_price,
                'diff_to_buybox'       => $buy_box > 0 ? ( $effective_snapp - $buy_box ) : 0,
                'bb_status'            => $bb_status,
                'purchase_price'       => (int) round( $purchase_price ),
                'warehouse_name'       => $wh_name,
                'is_pezhvak'           => $is_pezhvak,
                'effective_cost'       => $effective_cost,
                'min_safe_price'       => $min_safe_price,
                'can_compete'          => $can_compete,
                'suggested_price'      => $suggested_price,
                'profit_at_current'    => $profit_at_curr,
                'profit_at_suggested'  => $profit_at_sugg,
                'buy_box_updated_at'   => (string) ( $r->buy_box_updated_at ?? '' ),
                'snapp_active'         => isset( $r->snapp_active ) ? (bool) $r->snapp_active : true,
                'auto_reprice_locked'  => ! empty( $r->auto_reprice_locked ),
                'last_reprice_at'      => (string) ( $r->last_reprice_at ?? '' ),
                'last_reprice_price'   => isset( $r->last_reprice_price ) ? (int) $r->last_reprice_price : 0,
                'last_reprice_note'    => (string) ( $r->last_reprice_note ?? '' ),
                'markup_percent'       => isset( $r->discount_price_markup_percent ) ? (float) $r->discount_price_markup_percent : 0.0,
            );
        }

        // مرتب‌سازی: ابتدا قابل رقابت‌ها با بیشترین حاشیه سود/اختلاف
        usort( $filtered_items, function( $a, $b ) {
            if ( $a['can_compete'] !== $b['can_compete'] ) {
                return $a['can_compete'] ? -1 : 1;
            }
            return $b['diff_to_buybox'] <=> $a['diff_to_buybox'];
        } );

        $profit_ladder = self::build_profit_sensitivity_ladder( $losing_profit_cands, $min_profit_pct, $losing_no_cost_count, $store_comm_pct );

        return array(
            'items'         => array_slice( $filtered_items, 0, $limit ),
            'total'         => count( $filtered_items ),
            'stats'         => $stats,
            'profit_ladder' => $profit_ladder,
        );
    }

    public static function build_profit_sensitivity_ladder( array $losing_cands, $current_min_profit_pct, $no_cost_count = 0, $store_comm_override = null ) {
        if ( empty( $losing_cands ) && $no_cost_count <= 0 ) {
            return array();
        }

        $cur_pct = round( max( 0.0, (float) $current_min_profit_pct ), 1 );
        $hist    = array();
        $max_p   = (int) ceil( $cur_pct );

        foreach ( $losing_cands as $c ) {
            $net     = self::calculate_net_after_snapp( $c['target'] );
            $eff     = max( 1.0, (float) $c['effective_cost'] );
            $pct_val = ( ( $net - $eff ) / $eff ) * 100.0;
            if ( $pct_val >= 0 ) {
                $b = min( 200, (int) floor( $pct_val ) );
                $hist[ $b ] = ( $hist[ $b ] ?? 0 ) + 1;
                if ( $b > $max_p ) {
                    $max_p = $b;
                }
            }
        }

        // پله‌های پرش هوشمند در بازه ۱۵ درصد زیر درصد فعلی (و در صورت وجود، پرش‌های کلیدی تا ۰٪)
        $smart_jumps = array();
        $window_low  = max( 1, (int) floor( $cur_pct ) - 15 );
        for ( $p = (int) floor( $cur_pct ) - 1; $p >= $window_low; $p-- ) {
            if ( ! empty( $hist[ $p ] ) ) {
                $smart_jumps[ $p ] = (int) $hist[ $p ];
            }
        }
        // نگه‌داشتن حداکثر ۵ پله هوشمند نزدیک به درصد فعلی (بیشترین پرش یا اولین پله‌ها)
        $selected_smart = array();
        if ( ! empty( $smart_jumps ) ) {
            // ۲ پله بلافاصله زیر درصد فعلی + بزرگ‌ترین پرش‌های بعدی تا ۵ مورد
            $immediate = array_slice( array_keys( $smart_jumps ), 0, 2 );
            foreach ( $immediate as $sp ) {
                $selected_smart[] = (float) $sp;
            }
            arsort( $smart_jumps );
            foreach ( array_keys( $smart_jumps ) as $sp ) {
                if ( count( $selected_smart ) >= 5 ) {
                    break;
                }
                if ( ! in_array( (float) $sp, $selected_smart, true ) ) {
                    $selected_smart[] = (float) $sp;
                }
            }
        }

        $anchors    = array( 50.0, 40.0, 30.0, 25.0, 20.0, 15.0, 10.0, 5.0, 0.0 );
        $candidates = array( $cur_pct, 0.0 );
        foreach ( $selected_smart as $sp ) {
            $candidates[] = $sp;
        }
        foreach ( $anchors as $anc ) {
            if ( $anc <= max( $cur_pct, (float) $max_p ) ) {
                $candidates[] = $anc;
            }
        }

        // حذف تکراری و مرتب‌سازی نزولی
        $unique_pcts = array();
        foreach ( $candidates as $cand ) {
            $key = number_format( (float) $cand, 1, '.', '' );
            $unique_pcts[ $key ] = (float) $cand;
        }
        rsort( $unique_pcts, SORT_NUMERIC );

        $count_exact_at = function( $pct ) use ( $losing_cands, $no_cost_count, $store_comm_override ) {
            $cnt = $no_cost_count;
            foreach ( $losing_cands as $c ) {
                $calc = self::calculate_min_safe_price( $c['purchase_price'], $c['is_pezhvak'], $pct, $store_comm_override );
                if ( $calc['min_safe_price'] > 0 && $c['target'] >= $calc['min_safe_price'] ) {
                    $cnt++;
                }
            }
            return $cnt;
        };

        $current_count = $count_exact_at( $cur_pct );
        $rows          = array();
        $prev_count    = null;
        $smart_lookup  = array_flip( array_map( 'intval', $selected_smart ) );

        foreach ( $unique_pcts as $pct ) {
            $cnt        = $count_exact_at( $pct );
            $is_current = abs( $pct - $cur_pct ) < 0.05;
            $is_zero    = abs( $pct ) < 0.05;
            $is_smart   = ( ! $is_current && ! $is_zero && isset( $smart_lookup[ (int) round( $pct ) ] ) && abs( $pct - round( $pct ) ) < 0.05 );

            // حذف پله‌های میانی تکراری که هیچ تغییری در تعداد ایجاد نکرده‌اند (جز درصد فعلی، ۰٪ و لنگرهای اصلی)
            $is_major_anchor = in_array( (int) round( $pct ), array( 50, 40, 30, 20, 10, 0 ), true );
            if ( $prev_count !== null && $cnt === $prev_count && ! $is_current && ! $is_zero && ! $is_major_anchor ) {
                continue;
            }

            $rows[] = array(
                'profit_percent'   => $pct,
                'competable_count' => $cnt,
                'delta_current'    => $cnt - $current_count,
                'delta_prev'       => $prev_count !== null ? ( $cnt - $prev_count ) : 0,
                'is_current'       => $is_current,
                'is_smart_step'    => $is_smart,
                'is_breakeven'     => $is_zero,
            );
            $prev_count = $cnt;
        }

        return $rows;
    }

    /**
     * ثبت یا بروزرسانی یکپارچه اطلاعات محصول دریافتی از API اسنپ (قیمت، موجودی، تخفیف و بای باکس)
     *
     * @param array $product      آرایه محصول دریافتی از API اسنپ
     * @param bool  $full_mapping اگر true باشد SKU در ووکامرس جستجو و نگاشت کامل ثبت/بروزرسانی می‌شود
     * @return array|false اطلاعات خلاصه محصول ثبت‌شده یا false در صورت نامعتبر بودن ورودی
     */
    public function ingest_api_product_item( array $product, $full_mapping = true, $vendor_account_id = null ) {
        $snapp_id = isset( $product['id'] ) ? trim( (string) $product['id'] ) : '';
        if ( $snapp_id === '' ) {
            return false;
        }

        $vendor_id    = $vendor_account_id ? max( 1, (int) $vendor_account_id ) : 1;
        $sku          = isset( $product['sku'] ) ? trim( (string) $product['sku'] ) : '';
        $snapp_name   = isset( $product['name'] ) ? trim( (string) $product['name'] ) : ( isset( $product['title'] ) ? trim( (string) $product['title'] ) : '' );
        $live_price   = isset( $product['price'] ) ? (int) $product['price'] : 0;
        $live_stock   = isset( $product['stock'] ) ? (int) $product['stock'] : 0;
        $live_wh_stock = array_key_exists( 'warehouse_stock', $product ) && $product['warehouse_stock'] !== null
            ? max( 0, (int) $product['warehouse_stock'] )
            : null;
        $api_discount = isset( $product['discount'] ) && is_array( $product['discount'] ) ? $product['discount'] : null;
        $wc_product_id = 0;

        if ( $full_mapping ) {
            if ( $sku === '' ) {
                global $wpdb;
                $existing_row = $wpdb->get_row(
                    $wpdb->prepare(
                        "SELECT wc_product_id, wc_variation_sku FROM {$this->table_name} WHERE vendor_account_id = %d AND snapp_shop_id = %s LIMIT 1",
                        $vendor_id,
                        $snapp_id
                    )
                );
                if ( $existing_row ) {
                    if ( ! empty( $existing_row->wc_variation_sku ) && strpos( $existing_row->wc_variation_sku, '__no_sku__' ) !== 0 ) {
                        $sku = (string) $existing_row->wc_variation_sku;
                    }
                    $wc_product_id = (int) $existing_row->wc_product_id;
                }
            }
            if ( $wc_product_id <= 0 && $sku !== '' && function_exists( 'wc_get_product_id_by_sku' ) ) {
                $wc_product_id = (int) wc_get_product_id_by_sku( $sku );
            }
            $this->update_or_replace_mapping( $wc_product_id, $sku, $snapp_id, $snapp_name, $live_price, $live_stock, $vendor_id );
        } else {
            $this->update_snapp_price_stock( $snapp_id, $live_price, $live_stock );
            $existing = $this->get_by_snapp_id( $snapp_id );
            if ( $existing && ! empty( $existing->wc_product_id ) ) {
                $wc_product_id = (int) $existing->wc_product_id;
            }
        }

        $this->sync_discount_from_api_payload( $snapp_id, $api_discount );
        $this->update_snapp_market_meta( $snapp_id, $product, $vendor_id );

        if ( $wc_product_id > 0 && isset( $product['buy_box'] ) && $product['buy_box'] !== null && (int) $product['buy_box'] > 0 && function_exists( 'update_post_meta' ) ) {
            update_post_meta( $wc_product_id, '_competitor_lowest_price_' . $vendor_id, (int) $product['buy_box'] );
            $primary_id = class_exists( 'WSC_Vendor_Repository' ) ? (int) ( new WSC_Vendor_Repository() )->get_default_vendor_id() : 1;
            if ( $vendor_id === $primary_id ) {
                update_post_meta( $wc_product_id, '_competitor_lowest_price', (int) $product['buy_box'] );
            }
        }

        return array(
            'snapp_id'        => $snapp_id,
            'sku'             => $sku,
            'snapp_name'      => $snapp_name,
            'wc_product_id'   => $wc_product_id,
            'price'           => $live_price,
            'stock'           => $live_stock,
            'warehouse_stock' => $live_wh_stock,
        );
    }

    /**
     * دریافت لیست کالاهایی که به روایت API اسنپ دارای موجودی انبار اسنپ (warehouse_stock > 0) هستند
     *
     * @param int $vendor_account_id 0 = همه پنل‌ها
     * @return array
     */
    public function get_snapp_api_fbs_rows( $vendor_account_id = 0 ) {
        global $wpdb;

        $where  = array( "m.snapp_shop_id IS NOT NULL", "m.snapp_shop_id != ''", "m.snapp_warehouse_stock > 0" );
        $params = array();
        if ( (int) $vendor_account_id > 0 ) {
            $where[]  = 'm.vendor_account_id = %d';
            $params[] = (int) $vendor_account_id;
        }

        $where_sql = implode( ' AND ', $where );
        $sql       = "
            SELECT
                m.id,
                IFNULL(m.vendor_account_id, 1) AS vendor_account_id,
                m.wc_product_id,
                m.wc_variation_sku,
                m.snapp_shop_id,
                m.vendor_product_info_id,
                m.snapp_product_name,
                m.snapp_price,
                m.snapp_stock,
                m.snapp_warehouse_stock,
                m.snapp_active,
                m.warehouse_stock_updated_at,
                p.post_title AS wc_title,
                p.post_parent AS wc_parent_id,
                pm_stock.meta_value AS wc_stock
            FROM {$this->table_name} m
            LEFT JOIN {$wpdb->posts} p ON m.wc_product_id = p.ID
            LEFT JOIN {$wpdb->postmeta} pm_stock ON (m.wc_product_id = pm_stock.post_id AND pm_stock.meta_key = '_stock')
            WHERE {$where_sql}
            ORDER BY m.snapp_warehouse_stock DESC, m.vendor_account_id ASC, m.snapp_product_name ASC
        ";

        if ( ! empty( $params ) ) {
            $rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) );
        } else {
            $rows = $wpdb->get_results( $sql );
        }

        return is_array( $rows ) ? $rows : array();
    }

    /**
     * دریافت آخرین زمان استعلام موجودی انبار اسنپ (warehouse_stock)
     *
     * @param int $vendor_account_id
     * @return string|null
     */
    public function get_warehouse_stock_last_scan_at( $vendor_account_id = 0 ) {
        global $wpdb;
        if ( (int) $vendor_account_id > 0 ) {
            return $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT MAX(warehouse_stock_updated_at) FROM {$this->table_name} WHERE vendor_account_id = %d",
                    (int) $vendor_account_id
                )
            );
        }
        return $wpdb->get_var( "SELECT MAX(warehouse_stock_updated_at) FROM {$this->table_name}" );
    }

    /**
     * صفر کردن رکوردهای قدیمی warehouse_stock یک پنل پس از اتمام اسکن کامل صفحات
     *
     * @param int    $vendor_account_id
     * @param string $scan_started_at
     * @return int
     */
    public function reset_stale_warehouse_stock( $vendor_account_id, $scan_started_at ) {
        global $wpdb;
        $vid = max( 1, (int) $vendor_account_id );
        $ts  = trim( (string) $scan_started_at );
        if ( $ts === '' ) {
            return 0;
        }
        $res = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$this->table_name}
                 SET snapp_warehouse_stock = 0
                 WHERE vendor_account_id = %d
                   AND snapp_warehouse_stock > 0
                   AND (warehouse_stock_updated_at IS NULL OR warehouse_stock_updated_at < %s)",
                $vid,
                $ts
            )
        );
        return $res === false ? 0 : (int) $res;
    }

    /**
     * قفل کردن یا آزادسازی یک یا چند محصول از کاهش قیمت خودکار (Auto Reprice)
     *
     * @param array|string $snapp_ids
     * @param bool         $locked
     * @return int تعداد رکوردهای بروزشده
     */
    public function set_auto_reprice_lock( $snapp_ids, $locked = true ) {
        global $wpdb;

        if ( ! is_array( $snapp_ids ) ) {
            $snapp_ids = array( $snapp_ids );
        }
        $snapp_ids = array_values( array_unique( array_filter( array_map( 'trim', $snapp_ids ) ) ) );
        if ( empty( $snapp_ids ) ) {
            return 0;
        }

        $placeholders = implode( ',', array_fill( 0, count( $snapp_ids ), '%s' ) );
        $params       = array_merge( array( $locked ? 1 : 0 ), $snapp_ids );
        $updated      = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$this->table_name} SET auto_reprice_locked = %d WHERE snapp_shop_id IN ({$placeholders})",
                $params
            )
        );
        return $updated === false ? 0 : (int) $updated;
    }

    /**
     * ثبت زمان و نتیجه آخرین اقدام کاهش قیمت خودکار روی محصول (جهت کنترل فاصله انتظار/Cooldown)
     *
     * @param string $snapp_id
     * @param int    $new_price
     * @param string $note
     * @return bool
     */
    public function record_reprice_attempt( $snapp_id, $new_price, $note = '' ) {
        global $wpdb;

        $snapp_id = trim( (string) $snapp_id );
        if ( $snapp_id === '' ) {
            return false;
        }

        $res = $wpdb->update(
            $this->table_name,
            array(
                'last_reprice_at'    => current_time( 'mysql' ),
                'last_reprice_price' => max( 0, (int) $new_price ),
                'last_reprice_note'  => mb_substr( sanitize_text_field( (string) $note ), 0, 250 ),
            ),
            array( 'snapp_shop_id' => $snapp_id ),
            array( '%s', '%d', '%s' ),
            array( '%s' )
        );
        return $res !== false;
    }
}
