<?php
if ( ! defined( 'ABSPATH' ) ) {
    // Allow CLI unit tests to include this pure policy class directly.
    if ( php_sapi_name() !== 'cli' ) {
        exit;
    }
}

/**
 * سیاست محاسبه موجودی هدف (desired_stock)، نرمال‌سازی مغایرت و گارد ارسال به اسنپ‌شاپ.
 *
 * قوانین هسته‌ای (Phase 1):
 * 1. تمام موجودی‌ها قبل از مقایسه با normalize_stock(x) = max(0, (int) x) نرمال می‌شوند.
 * 2. قفل خطرناک «skip sync when local FBS > 0» حذف شده و تصمیم فقط بر اساس live snapp_warehouse_stock است.
 * 3. هرگز api_warehouse_stock به desired_stock اضافه نمی‌شود و هیچ‌گاه stock با (remote + warehouse) مقایسه نمی‌شود.
 */
class WSC_Stock_Policy {

    /**
     * نرمال‌سازی هر مقدار موجودی به عدد صحیح نامنفی.
     *
     * @param mixed $value
     * @return int
     */
    public static function normalize_stock( $value ) {
        return max( 0, (int) $value );
    }

    /**
     * محاسبه موجودی هدف (desired_stock) برای یک (پنل وندور، محصول اسنپ).
     *
     * @param int|float $online_atp          موجودی قابل فروش آنلاین (از پچین / ووکامرس)
     * @param int|float $api_warehouse_stock موجودی زنده امانی (warehouse_stock) خوانده‌شده از API اسنپ
     * @param array     $vendor_config       تنظیمات پنل (prefer_fbs_drain, last_unit_guard_enabled, last_unit_threshold, is_primary)
     * @return int
     */
    public static function compute_desired_stock( $online_atp, $api_warehouse_stock, array $vendor_config = array() ) {
        $normalized_atp     = self::normalize_stock( $online_atp );
        $warehouse_stock    = self::normalize_stock( $api_warehouse_stock );
        $prefer_fbs_drain   = ! empty( $vendor_config['prefer_fbs_drain'] );
        $last_unit_guard    = ! isset( $vendor_config['last_unit_guard_enabled'] ) || ! empty( $vendor_config['last_unit_guard_enabled'] );
        $last_unit_thresh   = isset( $vendor_config['last_unit_threshold'] ) ? max( 0, (int) $vendor_config['last_unit_threshold'] ) : 1;
        $is_primary_vendor  = ! empty( $vendor_config['is_primary'] ) || ! empty( $vendor_config['is_primary_vendor'] );

        if ( $prefer_fbs_drain && $warehouse_stock > 0 ) {
            return 0;
        }

        if ( $last_unit_guard && $normalized_atp <= $last_unit_thresh && ! $is_primary_vendor ) {
            return 0;
        }

        return $normalized_atp;
    }

    /**
     * بررسی مغایرت نرمال‌شده بین موجودی هدف و موجودی ثبت‌شده اسنپ (فقط stock، نه warehouse_stock).
     *
     * @param int|float $desired_stock
     * @param int|float $remote_stock
     * @return bool
     */
    public static function is_stock_mismatch( $desired_stock, $remote_stock ) {
        return self::normalize_stock( $desired_stock ) !== self::normalize_stock( $remote_stock );
    }

    /**
     * آیا باید PATCH برای این محصول ارسال شود؟
     *
     * فقط زمانی ارسال می‌شود که desired_stock نرمال با last_remote_accepted_stock فرق داشته باشد
     * یا موجودی خوانده‌شده از GET /products با desired_stock نرمال مغایر باشد.
     *
     * @param int|float      $desired_stock
     * @param int|float|null $last_remote_accepted_stock
     * @param int|float|null $remote_stock
     * @return bool
     */
    public static function should_push_stock( $desired_stock, $last_remote_accepted_stock = null, $remote_stock = null ) {
        $desired = self::normalize_stock( $desired_stock );

        if ( $remote_stock !== null && $remote_stock !== '' ) {
            if ( $desired !== self::normalize_stock( $remote_stock ) ) {
                return true;
            }
        }

        if ( $last_remote_accepted_stock !== null && $last_remote_accepted_stock !== '' ) {
            if ( $desired !== self::normalize_stock( $last_remote_accepted_stock ) ) {
                return true;
            }
            return false;
        }

        // اگر هنوز last_remote_accepted_stock ثبت نشده و remote_stock هم برابر بود، نیازی به ارسال نیست.
        return ( $remote_stock === null || $remote_stock === '' );
    }

    /**
     * استخراج موجودی پذیرفته‌شده از پاسخ PATCH اسنپ (یا بازگشت به desired_stock نرمال در صورت نبودن فیلد stock).
     *
     * @param array $api_item_response
     * @param int   $desired_stock
     * @return int
     */
    public static function resolve_accepted_stock( array $api_item_response, $desired_stock ) {
        if ( isset( $api_item_response['stock'] ) && is_numeric( $api_item_response['stock'] ) ) {
            return self::normalize_stock( $api_item_response['stock'] );
        }
        if ( isset( $api_item_response['data']['stock'] ) && is_numeric( $api_item_response['data']['stock'] ) ) {
            return self::normalize_stock( $api_item_response['data']['stock'] );
        }
        return self::normalize_stock( $desired_stock );
    }

    /**
     * تولید عبارت SQL هم‌ارز compute_desired_stock() برای کوئری‌های لیست مغایرت و کرون تطبیق.
     *
     * @param string $raw_wc_stock_sql عبارت عددی موجودی خام ووکامرس (مثلاً IFNULL(CAST(... AS SIGNED), 0))
     * @param string $vendor_alias     نام مستعار جدول wp_wsc_vendors
     * @param string $map_alias        نام مستعار جدول wp_wsc_snappshop_mapping
     * @return string
     */
    public static function build_desired_stock_sql( $raw_wc_stock_sql, $vendor_alias = 'v', $map_alias = 'wsc_map' ) {
        $v = $vendor_alias !== '' ? "{$vendor_alias}." : '';
        $m = $map_alias !== '' ? "{$map_alias}." : '';

        return "CASE
            WHEN COALESCE({$v}prefer_fbs_drain, 0) = 1 AND GREATEST(0, COALESCE({$m}snapp_warehouse_stock, 0)) > 0 THEN 0
            WHEN COALESCE({$v}last_unit_guard_enabled, 1) = 1
                 AND GREATEST(0, {$raw_wc_stock_sql}) <= GREATEST(0, COALESCE({$v}last_unit_threshold, 1))
                 AND COALESCE({$v}is_primary, 1) = 0 THEN 0
            ELSE GREATEST(0, {$raw_wc_stock_sql})
        END";
    }
}
