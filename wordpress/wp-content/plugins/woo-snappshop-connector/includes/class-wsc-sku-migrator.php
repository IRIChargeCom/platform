<?php
/**
 * فایل: includes/class-wsc-sku-migrator.php
 * ابزار کمکی تطبیق و تبدیل SKUهای قدیمی پنل‌های اسنپ‌شاپ بر اساس پنل مرجع و ووکامرس
 * (فقط با درخواست دستی ادمین از باکس اختصاصی فراخوانی می‌شود)
 *
 * @package WooCommerce SnappShop Connector
 * @since 2.4.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_SKU_Migrator {

    /**
     * نرمال‌سازی ارقام فارسی/عربی و متون برای مقایسه دقیق نام و سایز
     */
    public static function normalize_text( $text ) {
        $text = trim( (string) $text );
        $fa   = array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩', 'ي', 'ك', '‌' );
        $en   = array( '0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9', 'ی', 'ک', ' ' );
        $text = str_replace( $fa, $en, $text );
        $text = preg_replace( '/\s+/u', ' ', $text );
        return mb_strtolower( trim( $text ) );
    }

    /**
     * نرمال‌سازی سایز (مثلاً "44 - 45" => "4445")
     */
    public static function normalize_size( $size_str ) {
        $s = self::normalize_text( $size_str );
        if ( preg_match_all( '/\d+/', $s, $m ) ) {
            return implode( '', $m[0] );
        }
        return $s;
    }

    /**
     * بررسی شباهت دقیق بین دو نام محصول (اسنپ مقصد در برابر اسنپ مبدا / ووکامرس)
     */
    private static function check_name_similarity( $name_a, $name_b ) {
        $a = self::normalize_text( $name_a );
        $b = self::normalize_text( $name_b );
        if ( $a === '' || $b === '' ) {
            return false;
        }
        if ( $a === $b || mb_strpos( $b, $a ) !== false || mb_strpos( $a, $b ) !== false ) {
            return true;
        }
        similar_text( $a, $b, $pct );
        return $pct >= 78.0;
    }

    /**
     * بارگذاری شاخص محصولات پنل مرجع بر اساس شناسه مدل (parent_product_number)
     */
    private function get_source_index_by_model( $source_vendor_id = 0 ) {
        global $wpdb;
        $map_tbl = $wpdb->prefix . ( defined( 'WSC_MAPPING_TABLE' ) ? WSC_MAPPING_TABLE : 'wsc_snappshop_mapping' );

        $where = "m.wc_product_id > 0 AND m.parent_product_number != '' AND m.wc_variation_sku != ''";
        if ( (int) $source_vendor_id > 0 ) {
            $where .= $wpdb->prepare( ' AND m.vendor_account_id = %d', (int) $source_vendor_id );
        }

        $rows = $wpdb->get_results(
            "SELECT m.vendor_account_id, m.wc_product_id, m.wc_variation_sku, m.snapp_shop_id,
                    m.snapp_product_name, m.parent_product_number,
                    p.post_title AS wc_title, p.post_parent AS wc_parent_id
             FROM {$map_tbl} m
             INNER JOIN {$wpdb->posts} p ON (p.ID = m.wc_product_id AND p.post_status = 'publish')
             WHERE {$where}"
        );

        $by_model = array();
        if ( is_array( $rows ) ) {
            foreach ( $rows as $r ) {
                $model = trim( (string) $r->parent_product_number );
                if ( $model !== '' ) {
                    $by_model[ $model ][] = $r;
                }
            }
        }
        return $by_model;
    }

    /**
     * جستجوی متغیر هم‌سایز داخل محصول والد ووکامرس با رعایت دقیق پیشوند مدل و رنگ (مثلاً SHM-21-11- برای کرم)
     */
    private function find_wc_sibling_by_size( $parent_id, $norm_size, $ref_sku = '' ) {
        global $wpdb;
        $parent_id = (int) $parent_id;
        if ( $parent_id <= 0 || $norm_size === '' ) {
            return null;
        }

        $children = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.ID, p.post_title,
                        MAX(CASE WHEN pm.meta_key = '_sku' THEN pm.meta_value END) AS sku
                 FROM {$wpdb->posts} p
                 INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
                 WHERE p.post_parent = %d AND p.post_type = 'product_variation' AND p.post_status = 'publish'
                   AND pm.meta_key = '_sku' AND pm.meta_value != ''
                 GROUP BY p.ID",
                $parent_id
            )
        );

        if ( ! is_array( $children ) || empty( $children ) ) {
            return null;
        }

        // استخراج پیشوند مدل+رنگ از SKU مرجع (همه بخش‌های قبل از آخرین خط تیره؛ مثل SHM-21-11 از SHM-21-11-41)
        $ref_parts  = explode( '-', trim( (string) $ref_sku ) );
        $ref_prefix = '';
        if ( count( $ref_parts ) >= 2 ) {
            array_pop( $ref_parts );
            $ref_prefix = strtoupper( implode( '-', $ref_parts ) );
        }

        $same_prefix_match = null;
        $distinct_prefixes = array();
        $size_matches      = array();

        foreach ( $children as $ch ) {
            $ch_parts  = explode( '-', trim( (string) $ch->sku ) );
            $last_raw  = array_pop( $ch_parts );
            $last_size = self::normalize_size( $last_raw );
            $ch_prefix = strtoupper( implode( '-', $ch_parts ) );
            if ( $ch_prefix !== '' ) {
                $distinct_prefixes[ $ch_prefix ] = true;
            }
            if ( $last_size === '' || $last_size !== $norm_size ) {
                continue;
            }
            $size_matches[] = $ch;
            if ( $ref_prefix !== '' && $ch_prefix === $ref_prefix ) {
                $same_prefix_match = $ch;
                break;
            }
        }

        if ( $same_prefix_match ) {
            return $same_prefix_match;
        }

        // اگر محصول والد بیش از یک رنگ/پیشوند دارد و دقیقاً همان پیشوند رنگ پیدا نشد، رنگ اشتباه را پیشنهاد نده
        if ( $ref_prefix !== '' && count( $distinct_prefixes ) > 1 ) {
            return null;
        }

        return count( $size_matches ) === 1 ? $size_matches[0] : null;
    }

    /**
     * اسکن یک صفحه از API پنل مقصد و استخراج کاندیداهای تبدیل SKU
     */
    public function scan_page( $target_vendor_id, $source_vendor_id = 0, $page = 1, $per_page = 50 ) {
        $target_vendor_id = max( 1, (int) $target_vendor_id );
        $source_vendor_id = (int) $source_vendor_id;
        $page             = max( 1, (int) $page );
        $per_page         = max( 10, min( 50, (int) $per_page ) );

        $api = WSC_Plugin::get_instance()->get_api_service( $target_vendor_id );
        $res = $api->get_products_page( $page, 1, $per_page );
        if ( is_wp_error( $res ) ) {
            return $res;
        }

        $products   = $res['data']['products'] ?? ( $res['data'] ?? array() );
        $pagination = $res['meta']['pagination'] ?? array();
        $total      = (int) ( $pagination['total'] ?? count( $products ) );
        $total_pgs  = max( 1, (int) ( $pagination['total_pages'] ?? 1 ) );

        $by_model          = $this->get_source_index_by_model( $source_vendor_id );
        $already_synced    = 0;
        $exact_name_cnt    = 0;
        $review_cnt        = 0;
        $unmatched_cnt     = 0;
        $candidates        = array();

        foreach ( $products as $it ) {
            $snapp_id = trim( (string) ( $it['id'] ?? '' ) );
            $old_sku  = trim( (string) ( $it['sku'] ?? '' ) );
            if ( $snapp_id === '' ) {
                continue;
            }

            // اگر همین الان در ووکامرس وجود دارد نیازی به تبدیل نیست
            $existing_wc_id = $old_sku !== '' && function_exists( 'wc_get_product_id_by_sku' )
                ? (int) wc_get_product_id_by_sku( $old_sku )
                : 0;
            if ( $existing_wc_id > 0 ) {
                $already_synced++;
                continue;
            }

            $title = trim( (string) ( $it['title'] ?? '' ) );
            $model = trim( (string) ( $it['parent_product_number'] ?? '' ) );
            $size_val  = '';
            $attr_bits = array();
            if ( ! empty( $it['variation_attributes'] ) && is_array( $it['variation_attributes'] ) ) {
                foreach ( $it['variation_attributes'] as $va ) {
                    $a_t = trim( (string) ( $va['attribute']['title'] ?? '' ) );
                    $v_t = trim( (string) ( $va['value']['title'] ?? '' ) );
                    if ( $v_t !== '' ) {
                        $attr_bits[] = ( $a_t !== '' ? $a_t . ': ' : '' ) . $v_t;
                    }
                    if ( mb_strpos( $a_t, 'سایز' ) !== false ) {
                        $size_val = $v_t;
                    }
                }
            }
            $norm_size  = self::normalize_size( $size_val );
            $attrs_lbl  = implode( ' | ', $attr_bits );

            $matched_row = null;
            $match_kind  = '';
            $source_row  = null;

            if ( $model !== '' && ! empty( $by_model[ $model ] ) ) {
                $cands = $by_model[ $model ];
                if ( count( $cands ) === 1 && $norm_size === '' ) {
                    $source_row  = $cands[0];
                    $matched_row = $cands[0];
                    $match_kind  = 'source_single';
                } elseif ( $norm_size !== '' ) {
                    foreach ( $cands as $cand ) {
                        $parts     = explode( '-', (string) $cand->wc_variation_sku );
                        $last_part = self::normalize_size( end( $parts ) );
                        if ( $last_part !== '' && $last_part === $norm_size ) {
                            $source_row  = $cand;
                            $matched_row = $cand;
                            $match_kind  = 'source_model_size';
                            break;
                        }
                    }
                    if ( ! $matched_row ) {
                        $parent_ids = array();
                        foreach ( $cands as $cand ) {
                            if ( ! empty( $cand->wc_parent_id ) ) {
                                $parent_ids[ (int) $cand->wc_parent_id ] = $cand;
                            }
                        }
                        foreach ( $parent_ids as $p_id => $ref_cand ) {
                            $sib = $this->find_wc_sibling_by_size( $p_id, $norm_size, (string) $ref_cand->wc_variation_sku );
                            if ( $sib ) {
                                $source_row  = $ref_cand;
                                $matched_row = (object) array(
                                    'wc_product_id'         => (int) $sib->ID,
                                    'wc_variation_sku'      => (string) $sib->sku,
                                    'wc_title'              => (string) $sib->post_title,
                                    'wc_parent_id'          => $p_id,
                                    'snapp_product_name'    => (string) $ref_cand->snapp_product_name,
                                    'snapp_shop_id'         => (string) $ref_cand->snapp_shop_id,
                                    'parent_product_number' => $model,
                                );
                                $match_kind  = 'wc_sibling_size';
                                break;
                            }
                        }
                    }
                }
            }

            if ( ! $matched_row ) {
                $unmatched_cnt++;
                continue;
            }

            $wc_id       = (int) $matched_row->wc_product_id;
            $parent_id   = ! empty( $matched_row->wc_parent_id ) ? (int) $matched_row->wc_parent_id : $wc_id;
            $edit_url    = $parent_id > 0 && function_exists( 'get_edit_post_link' ) ? (string) get_edit_post_link( $parent_id, 'raw' ) : '';
            $source_name = $source_row ? (string) $source_row->snapp_product_name : '';
            $wc_name     = (string) $matched_row->wc_title;

            $snapp_names_match = self::check_name_similarity( $title, $source_name );
            $wc_name_match     = self::check_name_similarity( $title, $wc_name );
            $is_strict_match   = $snapp_names_match && $wc_name_match;

            if ( $is_strict_match ) {
                $exact_name_cnt++;
            } else {
                $review_cnt++;
            }

            $disc_info = null;
            if ( ! empty( $it['discount'] ) && is_array( $it['discount'] ) && ! empty( $it['discount']['value'] ) ) {
                $disc_info = array(
                    'special_price'          => (int) $it['discount']['value'],
                    'special_price_start_at' => (string) ( $it['discount']['started_at'] ?? '' ),
                    'special_price_end_at'   => (string) ( $it['discount']['expired_at'] ?? '' ),
                );
            }

            $candidates[] = array(
                'snapp_id'          => $snapp_id,
                'old_sku'           => $old_sku,
                'target_title'      => $title,
                'attrs_label'       => $attrs_lbl,
                'model'             => $model,
                'price'             => (int) ( $it['price'] ?? 0 ),
                'stock'             => (int) ( $it['stock'] ?? 0 ),
                'active'            => ! empty( $it['active'] ),
                'discount'          => $disc_info,
                'source_snapp_id'   => $source_row ? (string) $source_row->snapp_shop_id : '',
                'source_sku'        => $source_row ? (string) $source_row->wc_variation_sku : '',
                'source_title'      => $source_name,
                'wc_product_id'     => $wc_id,
                'wc_title'          => $wc_name,
                'wc_edit_url'       => $edit_url,
                'new_sku'           => (string) $matched_row->wc_variation_sku,
                'match_kind'        => $match_kind,
                'is_strict_match'   => $is_strict_match,
                'snapp_names_match' => $snapp_names_match,
                'wc_name_match'     => $wc_name_match,
            );
        }

        return array(
            'page'            => $page,
            'total_pages'     => $total_pgs,
            'total_products'  => $total,
            'fetched_count'   => count( $products ),
            'already_synced'  => $already_synced,
            'exact_name_cnt'  => $exact_name_cnt,
            'review_cnt'      => $review_cnt,
            'unmatched_cnt'   => $unmatched_cnt,
            'candidates'      => $candidates,
        );
    }

    /**
     * اعمال دسته‌ای تغییر SKU در اسنپ‌شاپ (PATCH) و بروزرسانی نگاشت ووکامرس
     */
    public function apply_batch( $target_vendor_id, array $items ) {
        $target_vendor_id = max( 1, (int) $target_vendor_id );
        if ( empty( $items ) ) {
            return new WP_Error( 'empty_items', __( 'هیچ آیتمی برای تغییر انتخاب نشده است.', 'woo-snappshop-connector' ) );
        }

        $api          = WSC_Plugin::get_instance()->get_api_service( $target_vendor_id );
        $mapping_repo = new WSC_Mapping_Repository();

        $payload  = array();
        $meta_map = array();

        foreach ( $items as $it ) {
            $sid     = sanitize_text_field( (string) ( $it['snapp_id'] ?? '' ) );
            $new_sku = trim( sanitize_text_field( (string) ( $it['new_sku'] ?? '' ) ) );
            if ( $sid === '' || $new_sku === '' ) {
                continue;
            }
            $wc_id = function_exists( 'wc_get_product_id_by_sku' ) ? (int) wc_get_product_id_by_sku( $new_sku ) : 0;
            if ( $wc_id <= 0 && ! empty( $it['wc_product_id'] ) ) {
                $wc_id = (int) $it['wc_product_id'];
            }

            $entry = array(
                'id'    => $sid,
                'price' => (int) ( $it['price'] ?? 0 ),
                'stock' => (int) ( $it['stock'] ?? 0 ),
                'sku'   => $new_sku,
            );
            if ( ! empty( $it['discount']['special_price'] ) && ! empty( $it['discount']['special_price_end_at'] ) ) {
                $entry['special_price']          = (int) $it['discount']['special_price'];
                $entry['special_price_start_at'] = substr( (string) $it['discount']['special_price_start_at'], 0, 10 );
                $entry['special_price_end_at']   = substr( (string) $it['discount']['special_price_end_at'], 0, 10 );
                $entry['special_price_stock']    = max( 0, (int) ( $it['stock'] ?? 0 ) );
            }

            $payload[]        = $entry;
            $meta_map[ $sid ] = array(
                'wc_product_id' => $wc_id,
                'new_sku'       => $new_sku,
                'target_title'  => sanitize_text_field( (string) ( $it['target_title'] ?? '' ) ),
                'price'         => (int) ( $it['price'] ?? 0 ),
                'stock'         => (int) ( $it['stock'] ?? 0 ),
            );
        }

        if ( empty( $payload ) ) {
            return new WP_Error( 'invalid_payload', __( 'آیتم معتبری برای ارسال به اسنپ‌شاپ وجود ندارد.', 'woo-snappshop-connector' ) );
        }

        $api_res = $api->patch_products( $payload );
        if ( is_wp_error( $api_res ) ) {
            return $api_res;
        }

        $res_rows  = isset( $api_res['data'] ) && is_array( $api_res['data'] ) ? $api_res['data'] : array();
        $succeeded = array();
        $failed    = array();

        foreach ( $res_rows as $r ) {
            $sid = (string) ( $r['id'] ?? '' );
            $ok  = ! empty( $r['status'] );
            if ( $ok && isset( $meta_map[ $sid ] ) ) {
                $m = $meta_map[ $sid ];
                $mapping_repo->insert_or_update_mapping(
                    $m['wc_product_id'],
                    $m['new_sku'],
                    $sid,
                    $m['target_title'],
                    $m['price'],
                    $m['stock'],
                    $target_vendor_id
                );
                $succeeded[] = $sid;
            } else {
                $msgs     = isset( $r['messages'] ) && is_array( $r['messages'] ) ? implode( ' | ', $r['messages'] ) : __( 'خطا در اسنپ‌شاپ', 'woo-snappshop-connector' );
                $failed[] = array( 'snapp_id' => $sid, 'message' => $msgs );
            }
        }

        return array(
            'success_count' => count( $succeeded ),
            'failed_count'  => count( $failed ),
            'succeeded'     => $succeeded,
            'failed'        => $failed,
        );
    }
}
