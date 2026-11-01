<?php
/**
 * فایل: includes/class-wsc-fbs-helper.php
 * کلاس کمکی برای محاسبات و مدیریت کالاهای امانی (FBS)
 * 
 * @package WooCommerce SnappShop Connector
 * @since 2.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_FBS_Helper {

    /**
     * دریافت لیست موجودی کالاهای امانی (FBS) در انبار اسنپ
     *
     * @return array آرایه‌ای از [sku => fbs_quantity]
     */
    public static function get_fbs_inventory() {
        global $wpdb;
        $table_orders = $wpdb->prefix . 'wsc_snapp_orders';

        // ۱. دریافت تمامی سفارشات لغو شده یا مرجوع شده اسنپ که فاکتور ووکامرسی داشتند (ورودی انبار اسنپ)
        $cancelled_orders = $wpdb->get_results(
            "SELECT items_json, local_status, return_received_date 
             FROM {$table_orders} 
             WHERE local_status IN ('cancelled', 'returned') AND wc_order_created = 1"
        );

        // ۲. دریافت تمامی سفارشات ووکامرس که از انبار اسنپ فروخته شده‌اند (خروجی انبار اسنپ)
        $fbs_sales_args = array(
            'limit' => -1,
            'meta_key' => '_snapp_fulfilled_by_warehouse',
            'meta_value' => 'yes',
            'status' => array( 'wc-processing', 'wc-completed', 'wc-on-hold', 'wc-pending' ),
        );
        $fbs_sales = wc_get_orders( $fbs_sales_args );

        $inventory = array();

        // محاسبه ورودی‌ها
        foreach ( $cancelled_orders as $ord ) {
            $items = json_decode( $ord->items_json, true );
            if ( ! is_array( $items ) ) {
                continue;
            }

            $is_returned_to_store = ! empty( $ord->return_received_date );

            foreach ( $items as $item ) {
                $sku = isset( $item['sku'] ) ? trim( $item['sku'] ) : '';
                if ( empty( $sku ) && ! empty( $item['vendor_product_info_id'] ) ) {
                    $map_table = $wpdb->prefix . 'wsc_snappshop_mapping';
                    $sku = $wpdb->get_var( $wpdb->prepare( "SELECT wc_variation_sku FROM {$map_table} WHERE snapp_shop_id = %s", trim( $item['vendor_product_info_id'] ) ) );
                }
                if ( empty( $sku ) ) {
                    continue;
                }

                $qty = isset( $item['quantity'] ) ? intval( $item['quantity'] ) : 1;

                if ( ! isset( $inventory[ $sku ] ) ) {
                    $inventory[ $sku ] = 0;
                }

                // اگر کالا فیزیکاً به مغازه بازنگشته باشد، در انبار اسنپ امانی است.
                if ( ! $is_returned_to_store ) {
                    $inventory[ $sku ] += $qty;
                }
            }
        }

        // کسر کالاهای فروخته شده از انبار اسنپ (FBS sales)
        foreach ( $fbs_sales as $wc_order ) {
            foreach ( $wc_order->get_items() as $item ) {
                $product = $item->get_product();
                $sku = $product ? $product->get_sku() : '';
                if ( empty( $sku ) ) {
                    continue;
                }

                $qty = $item->get_quantity();

                if ( ! isset( $inventory[ $sku ] ) ) {
                    $inventory[ $sku ] = 0;
                }

                $inventory[ $sku ] -= $qty;
            }
        }

        // فیلتر مقادیر بزرگتر از صفر
        return array_filter( $inventory, function( $qty ) {
            return $qty > 0;
        } );
    }
}
