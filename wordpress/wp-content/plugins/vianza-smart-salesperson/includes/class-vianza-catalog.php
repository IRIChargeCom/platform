<?php
/**
 * Live & Cached WooCommerce Inventory Engine for Vianza Smart Salesperson.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Vianza_Catalog {

	const CACHE_PREFIX = 'vianza_cache_';

	/**
	 * Register automatic cache invalidation hooks on stock/product/order/settings changes.
	 */
	public static function init_cache_hooks() {
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'flush_cache' ) );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'flush_cache' ) );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'flush_cache' ) );
		add_action( 'save_post_product', array( __CLASS__, 'flush_cache' ) );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'flush_cache' ) );
		add_action( 'update_option_' . Vianza_Settings::OPTION_KEY, array( __CLASS__, 'flush_cache' ) );
	}

	/**
	 * Delete all Vianza studio cached transients (both DB and in-memory wp_cache).
	 */
	public static function flush_cache() {
		global $wpdb;

		$like_key = $wpdb->esc_like( '_transient_' . self::CACHE_PREFIX ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$option_names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$like_key
			)
		);

		foreach ( (array) $option_names as $opt_name ) {
			$transient_name = substr( $opt_name, strlen( '_transient_' ) );
			if ( $transient_name ) {
				delete_transient( $transient_name );
			}
		}

		// Also remove any orphaned timeout rows.
		$like_timeout = $wpdb->esc_like( '_transient_timeout_' . self::CACHE_PREFIX ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
				$like_timeout
			)
		);
	}

	/**
	 * Resolve category term IDs (including all child subcategories) for a studio category key.
	 *
	 * @param string $studio_cat Studio category key: slippers | shoes | bags.
	 * @param array  $settings   Plugin settings.
	 * @return int[]
	 */
	public static function resolve_category_term_ids( $studio_cat, $settings ) {
		$slugs = array();

		if ( 'slippers' === $studio_cat ) {
			$slugs[] = $settings['cat_slippers_slug'];
		} elseif ( 'shoes' === $studio_cat ) {
			$slugs[] = $settings['cat_shoes_slug'];
			if ( ! empty( $settings['cat_shoes_include_boots'] ) ) {
				$slugs[] = 'shoes';
				$slugs[] = sanitize_title( 'چکمه-و-بوت' );
				$slugs[] = 'boot';
			}
		} elseif ( 'bags' === $studio_cat ) {
			$slugs[] = $settings['cat_bags_slug'];
		}

		$term_ids = array();
		foreach ( array_unique( array_filter( $slugs ) ) as $slug ) {
			$term = get_term_by( 'slug', $slug, 'product_cat' );
			if ( ! $term ) {
				$term = get_term_by( 'slug', sanitize_title( urldecode( $slug ) ), 'product_cat' );
			}
			if ( $term && ! is_wp_error( $term ) ) {
				$term_ids[] = (int) $term->term_id;
				$children   = get_term_children( (int) $term->term_id, 'product_cat' );
				if ( ! is_wp_error( $children ) && ! empty( $children ) ) {
					foreach ( $children as $child_id ) {
						$term_ids[] = (int) $child_id;
					}
				}
			}
		}

		return array_values( array_unique( $term_ids ) );
	}

	/**
	 * Fast lightweight SQL query for published, in-stock product IDs in a category & optional gender.
	 *
	 * @param string $studio_cat Studio category key.
	 * @param string $gender     Optional gender key.
	 * @param array  $settings   Plugin settings.
	 * @return int[]
	 */
	public static function fast_instock_product_ids( $studio_cat, $gender = 'all', $settings = null ) {
		global $wpdb;

		if ( null === $settings ) {
			$settings = Vianza_Settings::get_settings();
		}

		$cat_ids = self::resolve_category_term_ids( $studio_cat, $settings );
		if ( empty( $cat_ids ) ) {
			return array();
		}

		$cat_placeholders = implode( ',', array_fill( 0, count( $cat_ids ), '%d' ) );
		$lookup_table     = $wpdb->prefix . 'wc_product_meta_lookup';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$has_lookup = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $lookup_table ) ) === $lookup_table );

		if ( $has_lookup ) {
			$stock_join = "INNER JOIN {$lookup_table} wcl ON p.ID = wcl.product_id AND wcl.stock_status = 'instock'";
		} else {
			$stock_join = "INNER JOIN {$wpdb->postmeta} pm_st ON p.ID = pm_st.post_id AND pm_st.meta_key = '_stock_status' AND pm_st.meta_value = 'instock'";
		}

		$gender_join = '';
		$params      = $cat_ids;

		if ( ! empty( $gender ) && 'all' !== $gender ) {
			if ( 'kids_teen' === $gender ) {
				$range_slugs = array( sanitize_title( 'بچه-گانه' ), 'teenager', 'kids', 'baby' );
				$r_ph        = implode( ',', array_fill( 0, count( $range_slugs ), '%s' ) );
				$gender_join = "
					INNER JOIN {$wpdb->term_relationships} tr_g ON p.ID = tr_g.object_id
					INNER JOIN {$wpdb->term_taxonomy} tt_g ON tr_g.term_taxonomy_id = tt_g.term_taxonomy_id AND tt_g.taxonomy = 'pa_range'
					INNER JOIN {$wpdb->terms} t_g ON tt_g.term_id = t_g.term_id AND t_g.slug IN ({$r_ph})";
				$params      = array_merge( $params, $range_slugs );
			} else {
				$gender_join = "
					INNER JOIN {$wpdb->term_relationships} tr_g ON p.ID = tr_g.object_id
					INNER JOIN {$wpdb->term_taxonomy} tt_g ON tr_g.term_taxonomy_id = tt_g.term_taxonomy_id AND tt_g.taxonomy = 'pa_gender'
					INNER JOIN {$wpdb->terms} t_g ON tt_g.term_id = t_g.term_id AND t_g.slug = %s";
				$params[]    = sanitize_title( $gender );
			}
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $wpdb->prepare(
			"SELECT DISTINCT p.ID
			FROM {$wpdb->posts} p
			{$stock_join}
			INNER JOIN {$wpdb->term_relationships} tr_c ON p.ID = tr_c.object_id
			INNER JOIN {$wpdb->term_taxonomy} tt_c ON tr_c.term_taxonomy_id = tt_c.term_taxonomy_id AND tt_c.taxonomy = 'product_cat'
			{$gender_join}
			WHERE p.post_type = 'product'
				AND p.post_status = 'publish'
				AND tt_c.term_id IN ({$cat_placeholders})",
			$params
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_map( 'intval', $wpdb->get_col( $sql ) );
	}

	/**
	 * Step 1 summary: cached (10m) lightweight count of in-stock products per category.
	 *
	 * @return array
	 */
	public static function get_category_summary() {
		$cache_key = self::CACHE_PREFIX . 'summary';
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$settings = Vianza_Settings::get_settings();
		$out      = array();

		foreach ( array( 'slippers', 'shoes', 'bags' ) as $cat ) {
			$ids         = self::fast_instock_product_ids( $cat, 'all', $settings );
			$out[ $cat ] = count( $ids );
		}

		set_transient( $cache_key, $out, 10 * MINUTE_IN_SECONDS );
		return $out;
	}

	/**
	 * Get excluded pa_size slugs mapped from excluded_size_terms setting.
	 *
	 * @param array $settings Plugin settings.
	 * @return array<string,bool>
	 */
	public static function get_excluded_size_slugs( $settings ) {
		$ids = array_map( 'intval', (array) ( $settings['excluded_size_terms'] ?? array() ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$size_attr = $settings['size_attribute'] ?: 'pa_size';
		$terms     = get_terms(
			array(
				'taxonomy'   => $size_attr,
				'include'    => $ids,
				'hide_empty' => false,
			)
		);

		$map = array();
		if ( ! is_wp_error( $terms ) && is_array( $terms ) ) {
			foreach ( $terms as $t ) {
				$map[ $t->slug ]              = true;
				$map[ urldecode( $t->slug ) ] = true;
			}
		}
		return $map;
	}

	/**
	 * Get excluded pa_gender slugs mapped from excluded_gender_terms setting.
	 *
	 * @param array $settings Plugin settings.
	 * @return array<string,bool>
	 */
	public static function get_excluded_gender_slugs( $settings ) {
		$ids = array_map( 'intval', (array) ( $settings['excluded_gender_terms'] ?? array() ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$terms = get_terms(
			array(
				'taxonomy'   => 'pa_gender',
				'include'    => $ids,
				'hide_empty' => false,
			)
		);

		$map = array();
		if ( ! is_wp_error( $terms ) && is_array( $terms ) ) {
			foreach ( $terms as $t ) {
				$map[ $t->slug ]              = true;
				$map[ urldecode( $t->slug ) ] = true;
			}
		}
		return $map;
	}

	/**
	 * Preload taxonomy term slug => name map in one query.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return array<string,string>
	 */
	private static function get_term_name_map( $taxonomy ) {
		static $cache = array();
		if ( isset( $cache[ $taxonomy ] ) ) {
			return $cache[ $taxonomy ];
		}
		$terms = get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'number' => 0 ) );
		$map   = array();
		if ( ! is_wp_error( $terms ) && is_array( $terms ) ) {
			foreach ( $terms as $t ) {
				$map[ $t->slug ]              = $t->name;
				$map[ urldecode( $t->slug ) ] = $t->name;
			}
		}
		$cache[ $taxonomy ] = $map;
		return $map;
	}

	/**
	 * Format raw size slug into readable Persian-friendly label (e.g. "3839" => "38-39").
	 *
	 * @param string             $slug      Raw pa_size term slug.
	 * @param string             $size_attr Size taxonomy name.
	 * @param array<string,string> $name_map Optional preloaded slug => name map.
	 * @return array{label:string,sort:int}
	 */
	public static function format_size_meta( $slug, $size_attr, $name_map = null ) {
		$decoded = urldecode( $slug );
		if ( null === $name_map ) {
			$name_map = self::get_term_name_map( $size_attr );
		}
		$name = $name_map[ $slug ] ?? ( $name_map[ $decoded ] ?? $decoded );

		if ( preg_match( '/^(\d{2})(\d{2})$/', $name, $m ) ) {
			$a = (int) $m[1];
			$b = (int) $m[2];
			if ( $b >= $a && ( $b - $a ) <= 5 ) {
				return array(
					'label' => $a . '-' . $b,
					'sort'  => $a * 100 + $b,
				);
			}
		}

		if ( preg_match( '/^\d+$/', $name ) ) {
			$n = (int) $name;
			return array(
				'label' => (string) $n,
				'sort'  => $n * 100,
			);
		}

		return array(
			'label' => $name,
			'sort'  => 99999,
		);
	}

	/**
	 * Step 2 filters: fast SQL + 10m Transient cache + admin term exclusion.
	 *
	 * @param string $studio_cat Studio category key.
	 * @param string $gender     Gender filter slug or 'all'.
	 * @return array
	 */
	public static function get_step2_filters( $studio_cat, $gender = 'all' ) {
		global $wpdb;

		$settings   = Vianza_Settings::get_settings();
		$studio_cat = sanitize_key( $studio_cat ?: 'slippers' );
		$gender     = sanitize_title( $gender ?: 'all' );

		$cache_key = self::CACHE_PREFIX . 'filters_' . $studio_cat . '_' . md5( $gender );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$size_attr       = $settings['size_attribute'] ?: 'pa_size';
		$meta_key        = 'attribute_' . $size_attr;
		$excl_sizes      = self::get_excluded_size_slugs( $settings );
		$excl_genders    = self::get_excluded_gender_slugs( $settings );
		$hide_outofstock = ! empty( $settings['hide_outofstock_sizes'] );

		$all_cat_ids = self::fast_instock_product_ids( $studio_cat, 'all', $settings );

		$gender_counts = array(
			'all'       => count( $all_cat_ids ),
			'ladies'    => 0,
			'men'       => 0,
			'sport'     => 0,
			'kids_teen' => 0,
		);

		if ( ! empty( $all_cat_ids ) ) {
			$id_ph = implode( ',', array_fill( 0, count( $all_cat_ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$g_sql = $wpdb->prepare(
				"SELECT tt.taxonomy, t.slug, COUNT(DISTINCT tr.object_id) AS cnt
				FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
				INNER JOIN {$wpdb->terms} t ON tt.term_id = t.term_id
				WHERE tr.object_id IN ({$id_ph})
					AND tt.taxonomy IN ('pa_gender', 'pa_range')
				GROUP BY tt.taxonomy, t.slug",
				$all_cat_ids
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$g_rows = $wpdb->get_results( $g_sql );

			$kids_slugs = array( sanitize_title( 'بچه-گانه' ), 'teenager', 'kids', 'baby' );
			$kids_sum   = 0;
			foreach ( $g_rows as $gr ) {
				if ( 'pa_gender' === $gr->taxonomy && isset( $gender_counts[ $gr->slug ] ) ) {
					if ( ! isset( $excl_genders[ $gr->slug ] ) ) {
						$gender_counts[ $gr->slug ] = (int) $gr->cnt;
					}
				} elseif ( 'pa_range' === $gr->taxonomy && in_array( $gr->slug, $kids_slugs, true ) ) {
					$kids_sum = max( $kids_sum, (int) $gr->cnt );
				}
			}
			if ( $kids_sum > 0 ) {
				$gender_counts['kids_teen'] = count( self::fast_instock_product_ids( $studio_cat, 'kids_teen', $settings ) );
			}
		}

		foreach ( array_keys( $excl_genders ) as $eslug ) {
			if ( isset( $gender_counts[ $eslug ] ) ) {
				unset( $gender_counts[ $eslug ] );
			}
		}

		$parent_ids = ( 'all' === $gender || empty( $gender ) )
			? $all_cat_ids
			: self::fast_instock_product_ids( $studio_cat, $gender, $settings );

		if ( 'bags' === $studio_cat ) {
			$result = array(
				'category'     => 'bags',
				'totalModels'  => count( $parent_ids ),
				'genders'      => $gender_counts,
				'bagOccasions' => self::compute_bag_occasions( $parent_ids ),
				'sizes'        => array(),
			);
			set_transient( $cache_key, $result, 10 * MINUTE_IN_SECONDS );
			return $result;
		}

		$sizes = array();

		if ( ! empty( $parent_ids ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $parent_ids ), '%d' ) );

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$sql = $wpdb->prepare(
				"SELECT pm_size.meta_value AS size_slug, COUNT(DISTINCT p.post_parent) AS model_count
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} pm_status
					ON p.ID = pm_status.post_id AND pm_status.meta_key = '_stock_status' AND pm_status.meta_value = 'instock'
				INNER JOIN {$wpdb->postmeta} pm_size
					ON p.ID = pm_size.post_id AND pm_size.meta_key = %s AND pm_size.meta_value <> ''
				LEFT JOIN {$wpdb->postmeta} pm_manage
					ON p.ID = pm_manage.post_id AND pm_manage.meta_key = '_manage_stock'
				LEFT JOIN {$wpdb->postmeta} pm_qty
					ON p.ID = pm_qty.post_id AND pm_qty.meta_key = '_stock'
				WHERE p.post_type = 'product_variation'
					AND p.post_status = 'publish'
					AND p.post_parent IN ({$placeholders})
					AND ( pm_manage.meta_value IS NULL OR pm_manage.meta_value <> 'yes' OR CAST(pm_qty.meta_value AS SIGNED) > 0 )
				GROUP BY pm_size.meta_value",
				array_merge( array( $meta_key ), $parent_ids )
			);

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $sql );

			$count_by_slug = array();
			foreach ( $rows as $row ) {
				$slug = (string) $row->size_slug;
				if ( isset( $excl_sizes[ $slug ] ) || isset( $excl_sizes[ urldecode( $slug ) ] ) ) {
					continue;
				}
				$count_by_slug[ $slug ] = (int) $row->model_count;
			}

			if ( ! $hide_outofstock ) {
				$all_size_terms = get_terms(
					array(
						'taxonomy'   => $size_attr,
						'hide_empty' => false,
					)
				);
				if ( ! is_wp_error( $all_size_terms ) && is_array( $all_size_terms ) ) {
					foreach ( $all_size_terms as $st ) {
						if ( isset( $excl_sizes[ $st->slug ] ) || isset( $excl_sizes[ urldecode( $st->slug ) ] ) ) {
							continue;
						}
						if ( ! isset( $count_by_slug[ $st->slug ] ) ) {
							$count_by_slug[ $st->slug ] = 0;
						}
					}
				}
			}

			$size_name_map = self::get_term_name_map( $size_attr );
			foreach ( $count_by_slug as $slug => $cnt ) {
				$meta    = self::format_size_meta( $slug, $size_attr, $size_name_map );
				$sizes[] = array(
					'slug'  => $slug,
					'label' => $meta['label'],
					'sort'  => $meta['sort'],
					'count' => $cnt,
				);
			}

			usort(
				$sizes,
				function ( $a, $b ) {
					if ( $a['sort'] === $b['sort'] ) {
						return strcmp( $a['label'], $b['label'] );
					}
					return $a['sort'] <=> $b['sort'];
				}
			);
		}

		$result = array(
			'category'    => $studio_cat,
			'totalModels' => count( $parent_ids ),
			'genders'     => $gender_counts,
			'sizes'       => $sizes,
		);

		set_transient( $cache_key, $result, 10 * MINUTE_IN_SECONDS );
		return $result;
	}

	/**
	 * Map bag products to practical occasions based on titles.
	 *
	 * @param int[] $product_ids In-stock bag product IDs.
	 * @return array
	 */
	private static function compute_bag_occasions( $product_ids ) {
		$occasions = array(
			array(
				'key'   => 'all',
				'label' => 'همه مدل‌های کیف',
				'desc'  => 'نمایش تمام مدل‌های موجود انبار',
				'count' => count( $product_ids ),
			),
			array(
				'key'   => 'daily',
				'label' => 'روزمره و جادار',
				'desc'  => 'مناسب استفاده روزانه و دانشگاه',
				'count' => 0,
			),
			array(
				'key'   => 'passport',
				'label' => 'پاسپورتی و سبک',
				'desc'  => 'کوچک، سبک و کاربردی برای سفر و پیاده‌روی',
				'count' => 0,
			),
			array(
				'key'   => 'formal',
				'label' => 'مجلسی و شیک',
				'desc'  => 'استایل رسمی و مهمانی',
				'count' => 0,
			),
			array(
				'key'   => 'backpack',
				'label' => 'کوله‌پشتی',
				'desc'  => 'راحت و استاندارد برای حمل وسایل',
				'count' => 0,
			),
		);

		foreach ( $product_ids as $pid ) {
			$key = self::detect_bag_occasion( get_the_title( $pid ) );
			foreach ( $occasions as &$occ ) {
				if ( $occ['key'] === $key ) {
					++$occ['count'];
				}
			}
		}

		return $occasions;
	}

	/**
	 * Detect bag occasion key from product title.
	 *
	 * @param string $title Product title.
	 * @return string
	 */
	private static function detect_bag_occasion( $title ) {
		if ( mb_strpos( $title, 'کوله' ) !== false ) {
			return 'backpack';
		}
		if ( mb_strpos( $title, 'پاسپورتی' ) !== false || mb_strpos( $title, 'مینی' ) !== false || mb_strpos( $title, 'دوشی' ) !== false ) {
			return 'passport';
		}
		if ( mb_strpos( $title, 'مجلسی' ) !== false || mb_strpos( $title, 'چرم' ) !== false ) {
			return 'formal';
		}
		return 'daily';
	}

	/**
	 * Step 3 & 4: Query WooCommerce products with short-lived (2m) Transient cache.
	 *
	 * @param array $params Filter parameters.
	 * @return array
	 */
	public static function get_live_products( $params ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return array(
				'products'   => array(),
				'crossSell'  => null,
				'dealsCount' => 0,
			);
		}

		$settings     = Vianza_Settings::get_settings();
		$size_attr    = $settings['size_attribute'] ?: 'pa_size';
		$studio_cat   = sanitize_key( $params['category'] ?? 'slippers' );
		$gender       = sanitize_title( $params['gender'] ?? 'all' );
		$size_slug    = sanitize_text_field( $params['size'] ?? '' );
		$bag_occasion = sanitize_key( $params['bag_occasion'] ?? 'all' );
		$tab          = sanitize_key( $params['tab'] ?? 'bestsellers' );
		$limit        = max( 1, min( 40, absint( $params['limit'] ?? 24 ) ) );

		$is_wholesale = ( function_exists( 'is_wholesale_user' ) && is_wholesale_user() ) ? '1' : '0';
		$cache_key    = self::CACHE_PREFIX . 'prods_' . md5(
			wp_json_encode( array( $studio_cat, $gender, $size_slug, $bag_occasion, $tab, $limit, $is_wholesale ) )
		);

		$cached = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$excl_sizes    = self::get_excluded_size_slugs( $settings );
		$candidate_ids = self::fast_instock_product_ids( $studio_cat, $gender, $settings );

		if ( ! empty( $candidate_ids ) ) {
			$candidate_ids = self::order_candidate_ids( $candidate_ids, $tab );
		}

		$deals_count = 0;
		$all_items   = array();

		foreach ( $candidate_ids as $pid ) {
			$product = wc_get_product( $pid );
			if ( ! $product || 'publish' !== $product->get_status() || ! $product->is_in_stock() ) {
				continue;
			}

			$item = self::build_product_payload( $product, $studio_cat, $size_attr, $size_slug, $excl_sizes );
			if ( null === $item ) {
				continue;
			}

			if ( 'bags' === $studio_cat && 'all' !== $bag_occasion && $item['bagOccasion'] !== $bag_occasion ) {
				continue;
			}

			if ( $item['discountPct'] > 0 ) {
				++$deals_count;
			}

			$all_items[] = $item;

			if ( count( $all_items ) >= $limit && 'deals' !== $tab ) {
				break;
			}
		}

		if ( 'deals' === $tab ) {
			$discounted = array_values(
				array_filter(
					$all_items,
					function ( $it ) {
						return $it['discountPct'] > 0;
					}
				)
			);
			if ( ! empty( $discounted ) ) {
				usort(
					$discounted,
					function ( $a, $b ) {
						return $b['discountPct'] <=> $a['discountPct'];
					}
				);
				$all_items = array_slice( $discounted, 0, $limit );
			} else {
				$all_items = array();
			}
		}

		$cross_sell = self::find_cross_sell_product( $studio_cat, $settings, $size_attr, $excl_sizes );

		$result = array(
			'products'   => $all_items,
			'dealsCount' => $deals_count,
			'crossSell'  => $cross_sell,
			'timestamp'  => current_time( 'timestamp' ),
		);

		set_transient( $cache_key, $result, 2 * MINUTE_IN_SECONDS );
		return $result;
	}

	/**
	 * Order product IDs by tab (seasonal = newest, deals = onsale first, bestsellers = total_sales).
	 *
	 * @param int[]  $ids Candidate product IDs.
	 * @param string $tab Tab key.
	 * @return int[]
	 */
	private static function order_candidate_ids( $ids, $tab ) {
		global $wpdb;

		if ( empty( $ids ) ) {
			return array();
		}

		$ph = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		if ( 'seasonal' === $tab ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$sql = $wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE ID IN ({$ph}) ORDER BY post_date DESC",
				$ids
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return array_map( 'intval', $wpdb->get_col( $sql ) );
		}

		if ( 'deals' === $tab && function_exists( 'wc_get_product_ids_on_sale' ) ) {
			$sale_ids = array_map( 'intval', wc_get_product_ids_on_sale() );
			$on_sale  = array_values( array_intersect( $ids, $sale_ids ) );
			if ( ! empty( $on_sale ) ) {
				return $on_sale;
			}
		}

		$lookup_table = $wpdb->prefix . 'wc_product_meta_lookup';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $wpdb->prepare(
			"SELECT p.ID
			FROM {$wpdb->posts} p
			LEFT JOIN {$lookup_table} wcl ON p.ID = wcl.product_id
			WHERE p.ID IN ({$ph})
			ORDER BY COALESCE(wcl.total_sales, 0) DESC, p.post_date DESC",
			$ids
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_map( 'intval', $wpdb->get_col( $sql ) );
	}

	/**
	 * Build deduplicated gallery items ({ thumb, display, full, alt }) for a product/variation.
	 *
	 * @param \WC_Product $product          Parent product.
	 * @param int         $variation_id     Variation ID (0 for simple).
	 * @param int         $variation_img_id Variation thumbnail ID.
	 * @return array[]
	 */
	private static function build_gallery_list( $product, $variation_id = 0, $variation_img_id = 0 ) {
		$att_ids = array();

		$primary_id = $variation_img_id ? (int) $variation_img_id : (int) $product->get_image_id();
		if ( $primary_id > 0 ) {
			$att_ids[] = $primary_id;
		}

		if ( $variation_id > 0 ) {
			$wd_extra = get_post_meta( $variation_id, 'wd_additional_variation_images_data', true );
			if ( ! empty( $wd_extra ) ) {
				if ( is_array( $wd_extra ) ) {
					foreach ( $wd_extra as $eid ) {
						if ( absint( $eid ) > 0 ) {
							$att_ids[] = absint( $eid );
						}
					}
				} elseif ( is_string( $wd_extra ) ) {
					foreach ( explode( ',', $wd_extra ) as $eid ) {
						$eid = absint( trim( $eid ) );
						if ( $eid > 0 ) {
							$att_ids[] = $eid;
						}
					}
				}
			}
		}

		$parent_gallery = $product->get_gallery_image_ids();
		if ( is_array( $parent_gallery ) ) {
			foreach ( $parent_gallery as $gid ) {
				if ( absint( $gid ) > 0 ) {
					$att_ids[] = absint( $gid );
				}
			}
		}

		$att_ids   = array_values( array_unique( array_filter( $att_ids ) ) );
		$gallery   = array();
		$seen_urls = array();
		$fallback_alt = $product->get_name();

		foreach ( $att_ids as $aid ) {
			$full = wp_get_attachment_image_url( $aid, 'full' );
			if ( ! $full || isset( $seen_urls[ $full ] ) ) {
				continue;
			}
			$seen_urls[ $full ] = true;

			$display = wp_get_attachment_image_url( $aid, 'woocommerce_single' );
			if ( ! $display ) {
				$display = wp_get_attachment_image_url( $aid, 'large' ) ?: $full;
			}

			$thumb = wp_get_attachment_image_url( $aid, 'woocommerce_gallery_thumbnail' );
			if ( ! $thumb ) {
				$thumb = wp_get_attachment_image_url( $aid, 'thumbnail' ) ?: $display;
			}

			$alt       = get_post_meta( $aid, '_wp_attachment_image_alt', true );
			$gallery[] = array(
				'thumb'   => $thumb,
				'display' => $display,
				'full'    => $full,
				'alt'     => $alt ? $alt : $fallback_alt,
			);
		}

		return $gallery;
	}

	/**
	 * Build single product payload from WC_Product and real variations.
	 *
	 * @param \WC_Product        $product     Product object.
	 * @param string             $studio_cat  Studio category key.
	 * @param string             $size_attr   Size taxonomy slug.
	 * @param string             $filter_size Selected size slug.
	 * @param array<string,bool> $excl_sizes  Excluded size slugs.
	 * @return array|null
	 */
	private static function build_product_payload( $product, $studio_cat, $size_attr, $filter_size = '', $excl_sizes = array() ) {
		$product_id     = $product->get_id();
		$parent_img_id  = (int) $product->get_image_id();
		$parent_img     = $parent_img_id ? ( wp_get_attachment_image_url( $parent_img_id, 'woocommerce_single' ) ?: wp_get_attachment_image_url( $parent_img_id, 'large' ) ) : '';
		$variations     = array();
		$total_stock    = 0;
		$size_name_map  = self::get_term_name_map( $size_attr );
		$color_name_map = self::get_term_name_map( 'pa_color' );

		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $vid ) {
				$var = wc_get_product( $vid );
				if ( ! $var || 'publish' !== $var->get_status() ) {
					continue;
				}
				if ( ! $var->is_in_stock() || 'instock' !== $var->get_stock_status() ) {
					continue;
				}
				$qty = $var->managing_stock() ? (int) $var->get_stock_quantity() : 5;
				if ( $var->managing_stock() && $qty <= 0 ) {
					continue;
				}

				$attrs   = $var->get_attributes();
				$v_size  = '';
				$v_color = '';
				foreach ( $attrs as $ak => $av ) {
					if ( $ak === $size_attr || false !== strpos( $ak, 'size' ) ) {
						$v_size = (string) $av;
					}
					if ( 'pa_color' === $ak || false !== strpos( $ak, 'color' ) ) {
						$v_color = (string) $av;
					}
				}

				if ( '' !== $v_size && ( isset( $excl_sizes[ $v_size ] ) || isset( $excl_sizes[ urldecode( $v_size ) ] ) ) ) {
					continue;
				}

				if ( '' !== $filter_size && $v_size !== $filter_size ) {
					continue;
				}

				$color_name = 'استاندارد';
				if ( '' !== $v_color ) {
					$color_name = $color_name_map[ $v_color ] ?? ( $color_name_map[ urldecode( $v_color ) ] ?? urldecode( $v_color ) );
				}

				$size_meta = self::format_size_meta( $v_size, $size_attr, $size_name_map );
				$v_price   = (float) $var->get_price();
				$v_reg     = (float) $var->get_regular_price();
				if ( $v_reg <= 0 ) {
					$v_reg = $v_price;
				}
				$v_img_id  = (int) $var->get_image_id();
				$v_gallery = self::build_gallery_list( $product, (int) $vid, $v_img_id );
				$v_img     = ! empty( $v_gallery ) ? $v_gallery[0]['display'] : $parent_img;
				$v_sku     = $var->get_sku() ? $var->get_sku() : ( $product->get_sku() ? $product->get_sku() : 'VNZ-' . $vid );

				$total_stock += $qty;
				$variations[] = array(
					'variationId'  => (int) $vid,
					'sku'          => $v_sku,
					'sizeSlug'     => $v_size,
					'sizeLabel'    => $size_meta['label'],
					'colorSlug'    => $v_color,
					'colorName'    => $color_name,
					'stockQty'     => $qty,
					'price'        => $v_price,
					'regularPrice' => $v_reg,
					'image'        => $v_img,
					'gallery'      => $v_gallery,
					'attributes'   => $attrs,
				);
			}

			if ( empty( $variations ) ) {
				return null;
			}

			$first_var = $variations[0];
			$price     = $first_var['price'];
			$regular   = $first_var['regularPrice'];
			$sku       = $first_var['sku'];
			$img_url   = $first_var['image'] ? $first_var['image'] : $parent_img;
			$gallery   = ! empty( $first_var['gallery'] ) ? $first_var['gallery'] : self::build_gallery_list( $product );
		} else {
			$qty = $product->managing_stock() ? (int) $product->get_stock_quantity() : 5;
			if ( $product->managing_stock() && $qty <= 0 ) {
				return null;
			}
			$total_stock = $qty;
			$price       = (float) $product->get_price();
			$regular     = (float) $product->get_regular_price();
			if ( $regular <= 0 ) {
				$regular = $price;
			}
			$sku        = $product->get_sku() ? $product->get_sku() : 'VNZ-' . $product_id;
			$gallery    = self::build_gallery_list( $product );
			$img_url    = ! empty( $gallery ) ? $gallery[0]['display'] : $parent_img;
			$variations = array(
				array(
					'variationId'  => 0,
					'sku'          => $sku,
					'sizeSlug'     => '',
					'sizeLabel'    => 'تک‌سایز',
					'colorSlug'    => '',
					'colorName'    => 'استاندارد',
					'stockQty'     => $qty,
					'price'        => $price,
					'regularPrice' => $regular,
					'image'        => $img_url,
					'gallery'      => $gallery,
					'attributes'   => array(),
				),
			);
		}

		$discount = ( $regular > $price && $price > 0 ) ? (int) round( ( ( $regular - $price ) / $regular ) * 100 ) : 0;

		$short = wp_strip_all_tags( $product->get_short_description() );
		if ( empty( $short ) ) {
			$short = 'طراحی ارگونومیک و سبک برای راحتی تمام روز همراه با ضمانت تعویض سایز نامحدود ویانزا.';
		}

		$highlights = self::extract_fab_highlights( $product );

		return array(
			'id'            => (int) $product_id,
			'category'      => $studio_cat,
			'bagOccasion'   => ( 'bags' === $studio_cat ) ? self::detect_bag_occasion( $product->get_name() ) : 'all',
			'name'          => $product->get_name(),
			'sku'           => $sku,
			'price'         => $price,
			'oldPrice'      => $regular,
			'discountPct'   => $discount,
			'stockLeft'     => $total_stock,
			'image'         => $img_url,
			'gallery'       => $gallery,
			'permalink'     => get_permalink( $product_id ),
			'fabBenefit'    => wp_trim_words( $short, 24, '...' ),
			'fabHighlights' => $highlights,
			'variations'    => $variations,
		);
	}

	/**
	 * Build 3 concise FAB feature bullets from product tags/attributes.
	 *
	 * @param \WC_Product $product Product object.
	 * @return string[]
	 */
	private static function extract_fab_highlights( $product ) {
		$bullets = array();
		$tags    = wp_get_post_terms( $product->get_id(), 'product_tag', array( 'fields' => 'names' ) );
		if ( ! is_wp_error( $tags ) && ! empty( $tags ) ) {
			foreach ( array_slice( $tags, 0, 2 ) as $tag ) {
				$bullets[] = 'ویژگی تاییدشده: ' . $tag;
			}
		}

		$brand_terms = wp_get_post_terms( $product->get_id(), 'pa_brand', array( 'fields' => 'names' ) );
		if ( ! is_wp_error( $brand_terms ) && ! empty( $brand_terms ) ) {
			$bullets[] = 'برند اصل ' . $brand_terms[0];
		}

		$bullets[] = 'موجودی لحظه‌ای تاییدشده در انبار ویانزا';
		$bullets[] = 'ضمانت تعویض سایز نامحدود بدون دردسر';

		return array_slice( array_values( array_unique( $bullets ) ), 0, 3 );
	}

	/**
	 * Find 1 complementary in-stock cross-sell product for Step 4.
	 *
	 * @param string             $current_cat Current studio category.
	 * @param array              $settings    Plugin settings.
	 * @param string             $size_attr   Size taxonomy.
	 * @param array<string,bool> $excl_sizes  Excluded size slugs.
	 * @return array|null
	 */
	private static function find_cross_sell_product( $current_cat, $settings, $size_attr, $excl_sizes = array() ) {
		$order = ( 'slippers' === $current_cat )
			? array( 'shoes', 'bags', 'slippers' )
			: ( 'shoes' === $current_cat ? array( 'slippers', 'bags', 'shoes' ) : array( 'slippers', 'shoes' ) );

		foreach ( $order as $cat ) {
			$ids = self::fast_instock_product_ids( $cat, 'all', $settings );
			foreach ( array_slice( $ids, 0, 4 ) as $pid ) {
				$p = wc_get_product( $pid );
				if ( ! $p || ! $p->is_in_stock() ) {
					continue;
				}
				$payload = self::build_product_payload( $p, $cat, $size_attr, '', $excl_sizes );
				if ( $payload ) {
					return array(
						'id'          => $payload['id'],
						'variationId' => $payload['variations'][0]['variationId'],
						'name'        => $payload['name'],
						'price'       => $payload['price'],
						'image'       => $payload['image'],
						'permalink'   => $payload['permalink'],
						'sku'         => $payload['sku'],
					);
				}
			}
		}

		return null;
	}
}
