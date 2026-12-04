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
        $cache_key = 'wsc_columns_checked_v7';
        if ( wp_cache_get( $cache_key ) || get_option( 'wsc_mapping_discount_cols_v4' ) === '1' ) {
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
            'discount_enabled'              => "ALTER TABLE {$this->table_name} ADD COLUMN discount_enabled tinyint(1) DEFAULT 0 AFTER snapp_stock",
            'special_price'                 => "ALTER TABLE {$this->table_name} ADD COLUMN special_price bigint(20) unsigned DEFAULT 0 AFTER discount_enabled",
            'special_price_stock'           => "ALTER TABLE {$this->table_name} ADD COLUMN special_price_stock int(11) DEFAULT 0 AFTER special_price",
            'special_price_start_at'        => "ALTER TABLE {$this->table_name} ADD COLUMN special_price_start_at date DEFAULT NULL AFTER special_price_stock",
            'special_price_end_at'          => "ALTER TABLE {$this->table_name} ADD COLUMN special_price_end_at date DEFAULT NULL AFTER special_price_start_at",
            'discount_price_markup_percent' => "ALTER TABLE {$this->table_name} ADD COLUMN discount_price_markup_percent decimal(5,2) DEFAULT 0 AFTER special_price_end_at",
            'discount_exception_approved'   => "ALTER TABLE {$this->table_name} ADD COLUMN discount_exception_approved tinyint(1) DEFAULT 0 AFTER discount_price_markup_percent",
            'approved_effective_price'      => "ALTER TABLE {$this->table_name} ADD COLUMN approved_effective_price bigint(20) unsigned DEFAULT 0 AFTER discount_exception_approved",
            'discount_base_price'           => "ALTER TABLE {$this->table_name} ADD COLUMN discount_base_price bigint(20) unsigned DEFAULT 0 AFTER approved_effective_price",
        );

        foreach ( $discount_cols as $col_name => $alter_sql ) {
            $exists = $wpdb->get_results( $wpdb->prepare( "SHOW COLUMNS FROM {$this->table_name} LIKE %s", $col_name ) );
            if ( empty( $exists ) ) {
                $wpdb->query( $alter_sql );
            }
        }

        wp_cache_set( $cache_key, true );
        update_option( 'wsc_mapping_discount_cols_v4', '1', true );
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
    public function insert_or_update_mapping( $product_id, $sku, $snapp_id, $snapp_product_name = '', $snapp_price = 0, $snapp_stock = 0 ) {
        global $wpdb;

        $product_id = (int) $product_id;
        $sku        = trim( $sku );
        $snapp_id   = trim( $snapp_id );
        $snapp_product_name = trim( $snapp_product_name );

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
            (wc_product_id, wc_variation_sku, snapp_shop_id, snapp_product_name, snapp_price, snapp_stock, last_synced)
            VALUES (%d, %s, %s, %s, %d, %d, %s)
            ON DUPLICATE KEY UPDATE
            wc_product_id = VALUES(wc_product_id),
            wc_variation_sku = VALUES(wc_variation_sku),
            snapp_shop_id = VALUES(snapp_shop_id),
            snapp_product_name = VALUES(snapp_product_name),
            snapp_price = VALUES(snapp_price),
            snapp_stock = VALUES(snapp_stock),
            last_synced = VALUES(last_synced)",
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

    /**
     * به‌روزرسانی یا جایگزینی نگاشت (برای دریافت از API)
     * 
     * از آنجا که UNIQUE KEY روی snapp_shop_id وجود دارد, این متد تنها کافی است.
     * نیازی به SELECT و DELETE جداگانه نیست. Race Condition حل شده است.
     * 
     * این متد برای استفاده در wsc_run_id_fetch_job طراحی شده است.
     * 
     * @param int    $product_id آیدی محصول در ووکامرس
     * @param string $sku        SKU محصول
     * @param string $snapp_id   شناسه اسنپ شاپ
     * @param string $snapp_product_name نام محصول در اسنپ
     * @param int    $snapp_price قیمت محصول در اسنپ
     * @param int    $snapp_stock موجودی محصول در اسنپ
     * @return bool
     */
    public function update_or_replace_mapping( $product_id, $sku, $snapp_id, $snapp_product_name = '', $snapp_price = 0, $snapp_stock = 0 ) {
        return $this->insert_or_update_mapping( $product_id, $sku, $snapp_id, $snapp_product_name, $snapp_price, $snapp_stock );
    }

    // ======================== عملیات خواندن (Lookup) ========================

    /**
     * دریافت نگاشت‌های کامل برای چندین SKU به صورت یکجا
     * 
     * @param array $skus لیست SKUها
     * @return array
     */
    public function get_mappings_for_skus( $skus ) {
        global $wpdb;

        if ( empty( $skus ) || ! is_array( $skus ) ) {
            return array();
        }

        $skus = array_unique( array_filter( array_map( 'trim', $skus ) ) );
        if ( empty( $skus ) ) {
            return array();
        }

        $placeholders = implode( ',', array_fill( 0, count( $skus ), '%s' ) );
        $query = $wpdb->prepare(
            "SELECT wc_variation_sku, snapp_shop_id, snapp_price, snapp_stock,
                    discount_enabled, special_price, special_price_stock,
                    special_price_start_at, special_price_end_at, discount_price_markup_percent,
                    discount_exception_approved, approved_effective_price, discount_base_price
            FROM {$this->table_name} 
            WHERE wc_variation_sku IN ($placeholders)
              AND snapp_shop_id IS NOT NULL
              AND snapp_shop_id != ''",
            $skus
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
                'snapp_shop_id'                 => $row->snapp_shop_id,
                'snapp_price'                   => (int) $row->snapp_price,
                'snapp_stock'                   => (int) $row->snapp_stock,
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
    public function get_orphaned_mappings( $show_ignored = false, $per_page = 20, $offset = 0, $search = '' ) {
        global $wpdb;

        $where = "WHERE wc_product_id = 0";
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
    public function count_orphaned() {
        global $wpdb;
        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$this->table_name} WHERE wc_product_id = 0 AND is_ignored = 0"
        );
    }

    /**
     * به‌روزرسانی قیمت و موجودی اسنپ برای یک شناسه خاص
     * 
     * @param string $snapp_id شناسه محصول در اسنپ
     * @param int    $price    قیمت
     * @param int    $stock    موجودی
     * @return bool
     */
    public function update_snapp_price_stock( $snapp_id, $price, $stock ) {
        global $wpdb;
        $result = $wpdb->update(
            $this->table_name,
            array(
                'snapp_price' => (int) $price,
                'snapp_stock' => (int) $stock,
                'last_synced' => current_time( 'mysql' )
            ),
            array( 'snapp_shop_id' => trim( $snapp_id ) ),
            array( '%d', '%d', '%s' ),
            array( '%s' )
        );
        return ( $result !== false );
    }

    /**
     * جستجوی نگاشت‌های تعریف‌شده در اسنپ بر اساس کد SKU مدل (یا پیشوند SKU)
     *
     * @param string $sku_query      عبارت جستجو (مثلاً ARF-25-11)
     * @param bool   $only_discounted فقط مواردی که تخفیف فعال/ثبت‌شده دارند
     * @param int    $limit          حداکثر تعداد نتایج
     * @return array
     */
    public function search_mappings_by_sku( $sku_query = '', $only_discounted = false, $limit = 200 ) {
        global $wpdb;

        $where  = array( "snapp_shop_id IS NOT NULL", "snapp_shop_id != ''", "is_ignored = 0", "wc_variation_sku NOT LIKE '\\_\\_no\\_sku\\_\\_%'" );
        $params = array();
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

        if ( $only_discounted ) {
            $today   = current_time( 'Y-m-d' );
            $where[] = "discount_enabled = 1 AND special_price > 0 AND (special_price_end_at IS NULL OR special_price_end_at >= %s)";
            $params[] = $today;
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

        $wc_id = isset( $row->wc_product_id ) ? (int) $row->wc_product_id : 0;
        if ( $wc_id > 0 && function_exists( 'wc_get_product' ) ) {
            $product = wc_get_product( $wc_id );
            if ( $product && class_exists( 'WSC_Plugin' ) ) {
                return (int) WSC_Plugin::get_instance()->get_product_manager()->calculate_final_price( $product );
            }
        }

        if ( $wc_id > 0 ) {
            global $wpdb;
            $metas = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ('_price', '_snappshop_manual_price')",
                    $wc_id
                )
            );
            $raw_price    = 0.0;
            $manual_price = 0.0;
            if ( is_array( $metas ) ) {
                foreach ( $metas as $meta ) {
                    if ( $meta->meta_key === '_snappshop_manual_price' ) {
                        $manual_price = (float) $meta->meta_value;
                    } elseif ( $meta->meta_key === '_price' ) {
                        $raw_price = (float) $meta->meta_value;
                    }
                }
            }
            if ( $manual_price > 0 ) {
                return (int) round( $manual_price, -2 );
            }
            $default_percent = class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'default_price_percent', 0 ) : 0.0;
            if ( $raw_price > 0 ) {
                return $default_percent > 0
                    ? (int) round( $raw_price * ( 1 + ( $default_percent / 100 ) ), -2 )
                    : (int) round( $raw_price, -2 );
            }
        }

        return 0;
    }

    /**
     * شمارش تعداد محصولات دارای تخفیف فعال
     *
     * @return int
     */
    public function count_active_discounts() {
        global $wpdb;
        $today = current_time( 'Y-m-d' );
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->table_name}
                 WHERE discount_enabled = 1
                   AND special_price > 0
                   AND (special_price_end_at IS NULL OR special_price_end_at >= %s)",
                $today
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

        // اگر تخفیف در پاسخ اسنپ وجود ندارد یا منقضی شده، فقط در صورتی پاک کن که تاریخ شروع آینده (زمان‌بندی شده) نباشد
        if ( $existing && ! empty( $existing->discount_enabled ) ) {
            $local_start = ! empty( $existing->special_price_start_at ) ? (string) $existing->special_price_start_at : '';
            if ( empty( $local_start ) || $local_start <= $today ) {
                $this->clear_snapp_discount( $snapp_id );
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
    private function build_excessive_discounts_query_parts( $threshold_percent = null, $status = 'pending', $search = '', $include_out_of_stock = false ) {
        global $wpdb;

        if ( $threshold_percent === null ) {
            $threshold_percent = class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'max_discount_alert_percent', 10 ) : 10.0;
        } else {
            $threshold_percent = max( 0.0, (float) $threshold_percent );
        }

        $default_percent = class_exists( 'WSC_Settings' ) ? (float) WSC_Settings::get( 'default_price_percent', 0 ) : 0.0;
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

    /**
     * شمارش تعداد محصولات دارای تخفیف یا افت قیمت بیش از آستانه مجاز
     *
     * @param float|null $threshold_percent
     * @param string     $status               'pending' | 'approved' | 'all'
     * @param bool       $include_out_of_stock
     * @return int
     */
    public function count_excessive_discounts( $threshold_percent = null, $status = 'pending', $include_out_of_stock = false ) {
        global $wpdb;

        $parts = $this->build_excessive_discounts_query_parts( $threshold_percent, $status, '', $include_out_of_stock );
        $sql   = "SELECT COUNT(*) FROM ({$parts['inner_sql']}) AS t {$parts['where_sql']}";
        $count = $wpdb->get_var( $wpdb->prepare( $sql, $parts['params'] ) );

        return (int) $count;
    }

    /**
     * دریافت لیست محصولات دارای تخفیف یا افت قیمت بیش از آستانه مجاز
     *
     * @param float|null $threshold_percent
     * @param string     $status               'pending' | 'approved' | 'all'
     * @param string     $search
     * @param int        $limit
     * @param bool       $include_out_of_stock
     * @return array
     */
    public function get_excessive_discounts( $threshold_percent = null, $status = 'pending', $search = '', $limit = 200, $include_out_of_stock = false ) {
        global $wpdb;

        $parts    = $this->build_excessive_discounts_query_parts( $threshold_percent, $status, $search, $include_out_of_stock );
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
}
