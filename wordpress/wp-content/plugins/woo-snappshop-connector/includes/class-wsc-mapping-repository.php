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
        $cache_key = 'wsc_columns_checked_v3';
        if ( wp_cache_get( $cache_key ) ) {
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

        wp_cache_set( $cache_key, true );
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
            "SELECT wc_variation_sku, snapp_shop_id, snapp_price, snapp_stock 
            FROM {$this->table_name} 
            WHERE wc_variation_sku IN ($placeholders)",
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
                'snapp_shop_id' => $row->snapp_shop_id,
                'snapp_price'   => (int) $row->snapp_price,
                'snapp_stock'   => (int) $row->snapp_stock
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
}
