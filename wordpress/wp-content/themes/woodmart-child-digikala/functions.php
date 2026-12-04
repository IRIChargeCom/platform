<?php
/**
 * Woodmart Child Digikala Functions
 */

// 1. Enqueue parent and child theme styles
function woodmart_child_enqueue_styles() {
    wp_enqueue_style( 'child-style', get_stylesheet_directory_uri() . '/style.css', array( 'woodmart-style' ), woodmart_get_theme_info( 'Version' ) );
}
add_action( 'wp_enqueue_scripts', 'woodmart_child_enqueue_styles', 10010 );

// Auto-enable Woodmart Text Swatch for all pa_size terms
add_action( 'created_pa_size', 'woodmart_auto_enable_size_text_swatch', 10, 1 );
function woodmart_auto_enable_size_text_swatch( $term_id ) {
    update_term_meta( $term_id, 'not_dropdown', '1' );
}

// 2. Register wholesale_customer role
require_once get_stylesheet_directory() . '/sandals-shortcodes.php'; // Load custom sandals shortcodes on init
add_action( 'init', 'register_wholesale_customer_role' );
function register_wholesale_customer_role() {
    if ( ! get_role( 'wholesale_customer' ) ) {
        // Clone default customer role capabilities
        $customer = get_role( 'customer' );
        $caps = $customer ? $customer->capabilities : array( 'read' => true );
        add_role( 'wholesale_customer', 'خریدار عمده (Wholesale Customer)', $caps );
    }
}

// Helper: Check if current user is wholesale
function is_wholesale_user() {
    if ( ! is_user_logged_in() ) {
        return false;
    }
    $user = wp_get_current_user();
    return in_array( 'wholesale_customer', (array) $user->roles ) || in_array( 'wholesale', (array) $user->roles );
}

// 3. Wholesale Pricing Hooks
// Override retail pricing with the custom wholesale pricing meta '_wholesale_price'
function wholesale_price_override( $price, $product ) {
    if ( ! is_wholesale_user() ) {
        return $price;
    }
    $wholesale_price = $product->get_meta( '_wholesale_price' );
    if ( ! empty( $wholesale_price ) && $wholesale_price > 0 ) {
        return $wholesale_price;
    }
    return $price;
}
add_filter( 'woocommerce_product_get_price', 'wholesale_price_override', 100, 2 );
add_filter( 'woocommerce_product_get_regular_price', 'wholesale_price_override', 100, 2 );
add_filter( 'woocommerce_product_variation_get_price', 'wholesale_price_override', 100, 2 );
add_filter( 'woocommerce_product_variation_get_regular_price', 'wholesale_price_override', 100, 2 );

// Hook variable product internal variation calculations
function wholesale_variation_price_override( $price, $variation, $product ) {
    if ( ! is_wholesale_user() ) {
        return $price;
    }
    $wholesale_price = $variation->get_meta( '_wholesale_price' );
    if ( ! empty( $wholesale_price ) && $wholesale_price > 0 ) {
        return $wholesale_price;
    }
    return $price;
}
add_filter( 'woocommerce_variation_prices_price', 'wholesale_variation_price_override', 100, 3 );
add_filter( 'woocommerce_variation_prices_regular_price', 'wholesale_variation_price_override', 100, 3 );

// Differentiate transient caching hash for variable product prices between retail and wholesale
add_filter( 'woocommerce_get_variation_prices_hash', 'wholesale_variation_prices_hash', 100, 3 );
function wholesale_variation_prices_hash( $hash, $product, $for_display ) {
    if ( is_wholesale_user() ) {
        $hash[] = 'wholesale';
    }
    return $hash;
}

// 4. Welcome Notice for Wholesale Users on Single Product Page
add_action( 'woocommerce_before_single_product', 'wholesale_user_welcome_notice' );
function wholesale_user_welcome_notice() {
    if ( is_wholesale_user() ) {
        echo '<div class="wholesale-user-tag">🎉 شما با پنل همکار (خرید عمده) وارد شده‌اید و قیمت‌های همکار را مشاهده می‌کنید.</div>';
    }
}

// 5. DOM Optimization: Turn off Woodmart Compare & Wishlist Options
add_filter( 'woodmart_get_opt', 'woodmart_disable_compare_wishlist', 99, 2 );
function woodmart_disable_compare_wishlist( $value, $key ) {
    if ( $key === 'compare' || $key === 'wishlist' ) {
        return false;
    }
    return $value;
}

// 6. High-Performance Conditional GSAP Enqueuing
add_action( 'wp_enqueue_scripts', 'enqueue_gsap_animations' );

function enqueue_gsap_animations() {
    // Always allow GSAP on the front page.
    $should_load_gsap = is_front_page();

    // WooCommerce conditional functions are only available when WooCommerce is loaded.
    if ( function_exists( 'is_shop' ) ) {
        if (
            is_shop() ||
            is_product_category() ||
            is_product()
        ) {
            $should_load_gsap = true;
        }
    }

    // Stop if this page does not require GSAP.
    if ( ! $should_load_gsap ) {
        return;
    }

    // Enqueue GSAP Core (local and cached).
    wp_enqueue_script(
        'gsap-core',
        get_stylesheet_directory_uri() . '/assets/js/gsap.min.js',
        array(),
        '3.12.5',
        true
    );

    // Enqueue GSAP ScrollTrigger (local and cached).
    wp_enqueue_script(
        'gsap-scroll-trigger',
        get_stylesheet_directory_uri() . '/assets/js/ScrollTrigger.min.js',
        array( 'gsap-core' ),
        '3.12.5',
        true
    );

    // Enqueue custom animation file.
    wp_enqueue_script(
        'custom-gsap-animations',
        get_stylesheet_directory_uri() . '/assets/js/custom-gsap.js',
        array( 'gsap-core', 'gsap-scroll-trigger' ),
        '1.0.0',
        true
    );
}


// Defer GSAP scripts loading to eliminate render-blocking (improves page speed scores)
add_filter( 'script_loader_tag', 'defer_gsap_scripts', 10, 2 );
function defer_gsap_scripts( $tag, $handle ) {
    $scripts_to_defer = array( 'gsap-core', 'gsap-scroll-trigger', 'custom-gsap-animations' );
    if ( in_array( $handle, $scripts_to_defer ) ) {
        return str_replace( ' src', ' defer src', $tag );
    }
    return $tag;
}
// Enqueue Sandals Countdown script
add_action( 'wp_enqueue_scripts', 'enqueue_sandals_countdown' );
function enqueue_sandals_countdown() {
    // Load on front page or any page that uses sandals shortcodes
    if ( is_front_page() || is_page_template( 'page-digikala-home.php' ) ) {
        wp_enqueue_script( 'sandals-countdown', get_stylesheet_directory_uri() . '/assets/js/sandals-countdown.js', array(), '1.0.0', true );
    }
}



// 7. Inject Critical Digikala Styles directly in head to prevent them from being overridden by late-loading dynamic stylesheets
add_action( 'wp_head', 'inject_critical_digikala_styles', 9999 );
function inject_critical_digikala_styles() {
    ?>
    <style id="critical-digikala-styles">
        :root {
            --dk-red: #ef4056 !important;
            --dk-red-hover: #d13045 !important;
            --wd-primary-color: #ef4056 !important;
            --wd-primary-color-hover: #d13045 !important;
            --wd-link-color: #ef4056 !important;
            --wd-link-color-hover: #d13045 !important;
        }
        /* Force buttons and links to use Digikala red */
        .btn-color-primary,
        .single_add_to_cart_button,
        .wd-buy-now-btn,
        .cart-widget-side .widget_shopping_cart_content .buttons .checkout,
        .woocommerce-mini-cart__buttons .checkout,
        .button.checkout,
        .checkout-button {
            background-color: #ef4056 !important;
            border-color: #ef4056 !important;
            color: #fff !important;
        }
        .btn-color-primary:hover,
        .single_add_to_cart_button:hover,
        .wd-buy-now-btn:hover,
        .cart-widget-side .widget_shopping_cart_content .buttons .checkout:hover,
        .woocommerce-mini-cart__buttons .checkout:hover,
        .button.checkout:hover,
        .checkout-button:hover {
            background-color: #d13045 !important;
            border-color: #d13045 !important;
            color: #fff !important;
        }
    </style>
    <?php
}

// 8. Digikala-style Incredible Deals Shortcode [digikala_incredible_deals]
add_shortcode('digikala_incredible_deals', 'digikala_incredible_deals_shortcode');
function digikala_incredible_deals_shortcode($atts) {
    $atts = shortcode_atts([
        'limit' => 6,
        'link'  => '/shop/',
        'date'  => '', // target date in YYYY-MM-DD HH:MM:SS format
    ], $atts, 'digikala_incredible_deals');

    $limit = intval($atts['limit']);
    $link = esc_url($atts['link']);
    $target_date = sanitize_text_field($atts['date']);

    // Query on-sale products
    $on_sale_ids = wc_get_product_ids_on_sale();
    
    $args = [
        'post_type'      => 'product',
        'posts_per_page' => $limit,
        'status'         => 'publish',
    ];

    if (!empty($on_sale_ids)) {
        $args['post__in'] = $on_sale_ids;
    } else {
        // Fallback: If no products on sale, show latest products
        $args['orderby'] = 'date';
        $args['order']   = 'DESC';
    }

    $query = new WP_Query($args);
    if (!$query->have_posts()) {
        return '';
    }

    ob_start();
    ?>
    <div class="dk-deals-section">
        <div class="dk-deals-container">
            <!-- Sidebar: Title, Icon, Timer, View All -->
            <div class="dk-deals-sidebar">
                <div class="dk-deals-title-img">
                    <svg viewBox="0 0 250 50" class="dk-deals-svg">
                        <text x="50%" y="35" text-anchor="middle" fill="#ffffff" font-size="24" font-weight="bold" font-family="Tahoma, sans-serif">شگفت‌انگیز روز</text>
                    </svg>
                </div>
                <div class="dk-deals-box-img">
                    <span class="dk-deal-box-icon">⚡</span>
                </div>
                <div class="dk-deals-countdown" id="dk-deals-timer" style="direction: ltr;">
                    <div class="timer-segment"><span id="dk-timer-hour">00</span></div>
                    <span class="timer-colon">:</span>
                    <div class="timer-segment"><span id="dk-timer-min">00</span></div>
                    <span class="timer-colon">:</span>
                    <div class="timer-segment"><span id="dk-timer-sec">00</span></div>
                </div>
                <a href="<?php echo $link; ?>" class="dk-deals-view-all">مشاهده همه</a>
            </div>

            <!-- Products Carousel (CSS-based smooth horizontal scroll) -->
            <div class="dk-deals-products-wrapper">
                <div class="dk-deals-products-track">
                    <?php
                    while ($query->have_posts()) : $query->the_post();
                        $product_id = get_the_ID();
                        $product = wc_get_product($product_id);
                        $image = get_the_post_thumbnail_url($product_id, 'woocommerce_thumbnail');
                        $title = get_the_title();
                        $price = $product->get_price();
                        $regular_price = $product->get_regular_price();
                        
                        $discount = 0;
                        if ($regular_price && $price < $regular_price) {
                            $discount = round((($regular_price - $price) / $regular_price) * 100);
                        }
                        
                        $formatted_price = number_format(floatval($price)) . ' <span class="price-currency">تومان</span>';
                        $formatted_regular_price = $regular_price ? number_format(floatval($regular_price)) : '';
                        ?>
                        <div class="dk-deal-card">
                            <a href="<?php the_permalink(); ?>" class="dk-deal-card-link">
                                <div class="dk-deal-image-wrapper">
                                    <img src="<?php echo esc_url($image); ?>" alt="<?php echo esc_attr($title); ?>" class="dk-deal-image">
                                </div>
                                <h3 class="dk-deal-card-title"><?php echo esc_html($title); ?></h3>
                                
                                <div class="dk-deal-pricing-row">
                                    <?php if ($discount > 0) : ?>
                                        <span class="dk-deal-discount-badge"><?php echo $discount; ?>%</span>
                                    <?php endif; ?>
                                    
                                    <div class="dk-deal-prices">
                                        <span class="dk-deal-current-price"><?php echo $formatted_price; ?></span>
                                        <?php if ($discount > 0) : ?>
                                            <del class="dk-deal-old-price"><?php echo $formatted_regular_price; ?></del>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <!-- Progress bar demonstrating stock status -->
                                <?php
                                $stock = $product->get_stock_quantity();
                                if ($stock !== null && $stock <= 5 && $stock > 0) :
                                ?>
                                    <div class="dk-deal-stock-progress">
                                        <div class="dk-stock-bar" style="width: <?php echo ($stock / 5) * 100; ?>%;"></div>
                                        <span class="dk-stock-text">فقط <?php echo $stock; ?> عدد باقی مانده</span>
                                    </div>
                                <?php endif; ?>
                            </a>
                        </div>
                    <?php
                    endwhile;
                    wp_reset_postdata();
                    ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Countdown Timer Script -->
    <script>
    document.addEventListener("DOMContentLoaded", function() {
        const targetDateStr = "<?php echo esc_js($target_date); ?>";
        
        function updateDkTimer() {
            const now = new Date();
            let targetTime = null;

            if (targetDateStr) {
                // Parse standard YYYY-MM-DD HH:MM:SS or ISO format
                targetTime = new Date(targetDateStr.replace(/-/g, "/"));
            }

            // Fallback: End of current day (midnight)
            if (!targetTime || isNaN(targetTime.getTime())) {
                targetTime = new Date(now.getFullYear(), now.getMonth(), now.getDate(), 23, 59, 59);
            }

            const diff = targetTime - now;

            if (diff <= 0) {
                document.getElementById('dk-timer-hour').textContent = '00';
                document.getElementById('dk-timer-min').textContent = '00';
                document.getElementById('dk-timer-sec').textContent = '00';
                return;
            }

            const hours = Math.floor(diff / (1000 * 60 * 60));
            const minutes = Math.floor((diff % (1000 * 60 * 60)) / (1000 * 60));
            const seconds = Math.floor((diff % (1000 * 60)) / 1000);

            document.getElementById('dk-timer-hour').textContent = String(hours).padStart(2, '0');
            document.getElementById('dk-timer-min').textContent = String(minutes).padStart(2, '0');
            document.getElementById('dk-timer-sec').textContent = String(seconds).padStart(2, '0');
        }

        updateDkTimer();
        setInterval(updateDkTimer, 1000);
    });
    </script>
    <?php
    return ob_get_clean();
}

// 9. Digikala-style Circular Categories Shortcode [digikala_categories]
add_shortcode('digikala_categories', 'digikala_categories_shortcode');
function digikala_categories_shortcode($atts) {
    $categories_data = [
        [
            'name' => 'مخصوص آقایان',
            'slug' => 'men-slippers-sandals',
            'emoji' => '🧔',
            'bg' => 'linear-gradient(135deg, #ffedd5, #fed7aa)'
        ],
        [
            'name' => 'مخصوص بانوان',
            'slug' => 'women-slippers-sandals',
            'emoji' => '👩',
            'bg' => 'linear-gradient(135deg, #fce7f3, #fbcfe8)'
        ],
        [
            'name' => 'اسپورت',
            'slug' => 'sandal', 
            'emoji' => '👟',
            'bg' => 'linear-gradient(135deg, #e0f2fe, #bae6fd)'
        ],
        [
            'name' => 'مخصوص بزرگسال',
            'slug' => 'indoor-house-slippers',
            'emoji' => 'Walking',
            'emoji_unicode' => '🚶',
            'bg' => 'linear-gradient(135deg, #dcfce7, #bbf7d0)'
        ],
        [
            'name' => 'مخصوص نوجوان',
            'slug' => 'teen-slippers-sandals',
            'emoji' => '🎒',
            'bg' => 'linear-gradient(135deg, #f3e8ff, #e9d5ff)'
        ],
        [
            'name' => 'مخصوص کودک',
            'slug' => 'kids-slippers-sandals',
            'emoji' => '👶',
            'bg' => 'linear-gradient(135deg, #fef9c3, #fef08a)'
        ],
        [
            'name' => 'مخصوص نوپا',
            'slug' => 'baby-slippers-shoes',
            'emoji' => '🍼',
            'bg' => 'linear-gradient(135deg, #ffe4e6, #fecdd3)'
        ],
        [
            'name' => 'کراکس و رودخانه‌ای',
            'slug' => 'crocs-beach-sandals',
            'emoji' => '🐊',
            'bg' => 'linear-gradient(135deg, #ccfbf1, #99f6e4)'
        ],
        [
            'name' => 'طبی',
            'slug' => 'medical-orthopedic-slippers',
            'emoji' => '🩺',
            'bg' => 'linear-gradient(135deg, #e0e7ff, #c7d2fe)'
        ],
        [
            'name' => 'اکسسوری',
            'slug' => 'accessory',
            'emoji' => '🔑',
            'bg' => 'linear-gradient(135deg, #fae8ff, #f5d0fe)'
        ]
    ];

    ob_start();
    ?>
    <div class="dk-categories-section">
        <h2 class="dk-section-title">دسته‌بندی‌های محبوب</h2>
        <div class="dk-categories-grid">
            <?php foreach ($categories_data as $cat) : 
                $term = get_term_by('slug', $cat['slug'], 'product_cat');
                $link = $term && !is_wp_error($term) ? get_term_link($term) : home_url('/shop/?category=' . $cat['slug']);
                
                $image_url = '';
                if ($term) {
                    $thumbnail_id = get_term_meta($term->term_id, 'thumbnail_id', true);
                    if ($thumbnail_id) {
                        $image_url = wp_get_attachment_image_url($thumbnail_id, 'thumbnail');
                    }
                }
                
                $emoji_char = $cat['emoji_unicode'] ?? $cat['emoji'];
            ?>
                <a href="<?php echo esc_url($link); ?>" class="dk-cat-card">
                    <div class="dk-cat-image-wrapper" style="<?php echo empty($image_url) ? 'background: ' . $cat['bg'] : ''; ?>">
                        <?php if (!empty($image_url)) : ?>
                            <img src="<?php echo esc_url($image_url); ?>" alt="<?php echo esc_attr($cat['name']); ?>" class="dk-cat-image">
                        <?php else : ?>
                            <span class="dk-cat-emoji" style="font-size: 34px; line-height: 1;"><?php echo $emoji_char; ?></span>
                        <?php endif; ?>
                    </div>
                    <span class="dk-cat-name"><?php echo esc_html($cat['name']); ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

// 10. Digikala-style Category Showcase Shortcode [digikala_category_showcase]
add_shortcode('digikala_category_showcase', 'digikala_category_showcase_shortcode');
function digikala_category_showcase_shortcode($atts) {
    $atts = shortcode_atts([
        'category'  => '',
        'attribute' => '', // e.g. pa_gender, pa_range
        'term'      => '', // e.g. ladies, men, adult, kids, baby
        'title'     => 'ویژه‌های ویانزا',
        'limit'     => 8,
        'color'     => '', // orange, rose, teal, yellow, indigo, purple, blue
    ], $atts, 'digikala_category_showcase');

    $limit = intval($atts['limit']);
    $title = esc_html($atts['title']);
    $cat_slug = sanitize_text_field($atts['category']);
    $attribute_name = sanitize_text_field($atts['attribute']);
    $term_slug = sanitize_text_field($atts['term']);
    $color = sanitize_text_field($atts['color']);

    $args = [
        'post_type'      => 'product',
        'posts_per_page' => $limit,
        'status'         => 'publish',
    ];

    $tax_query = [];

    // Query by WooCommerce category
    if (!empty($cat_slug)) {
        $tax_query[] = [
            'taxonomy' => 'product_cat',
            'field'    => 'slug',
            'terms'    => $cat_slug,
        ];
    }

    // Query by WooCommerce attribute term
    if (!empty($attribute_name) && !empty($term_slug)) {
        if (taxonomy_exists($attribute_name)) {
            $tax_query[] = [
                'taxonomy' => $attribute_name,
                'field'    => 'slug',
                'terms'    => $term_slug,
            ];
        }
    }

    // If both are queried, use OR relation as a safe fallback
    if (count($tax_query) > 1) {
        $tax_query['relation'] = 'OR';
    }

    if (!empty($tax_query)) {
        $args['tax_query'] = $tax_query;
    } else {
        // Fallback: latest products
        $args['orderby'] = 'date';
        $args['order']   = 'DESC';
    }

    $query = new WP_Query($args);
    if (!$query->have_posts()) {
        return '';
    }

    ob_start();
    ?>
    <div class="dk-showcase-section<?php echo !empty($color) ? ' dk-showcase-color-' . esc_attr($color) : ''; ?>">
        <div class="dk-showcase-header">
            <h2 class="dk-showcase-title"><?php echo $title; ?></h2>
            <?php 
            $more_link = '';
            if (!empty($cat_slug)) {
                $term = get_term_by('slug', $cat_slug, 'product_cat');
                if ($term && !is_wp_error($term)) {
                    $more_link = get_term_link($term);
                }
            } elseif (!empty($attribute_name) && !empty($term_slug)) {
                $term = get_term_by('slug', $term_slug, $attribute_name);
                if ($term && !is_wp_error($term)) {
                    $more_link = get_term_link($term);
                }
            }
            if (!empty($more_link)) :
            ?>
                <a href="<?php echo esc_url($more_link); ?>" class="dk-showcase-more">مشاهده همه</a>
            <?php endif; ?>
        </div>
        
        <!-- Woodmart Native Grid container -->
        <div class="products wd-products wd-grid-g grid-columns-4 elements-grid" data-columns="4" style="--wd-col-lg:4;--wd-col-md:4;--wd-col-sm:2;--wd-gap-lg:20px;--wd-gap-sm:10px;">
            <?php
            // Configure grid loop columns to exactly 4 columns
            wc_set_loop_prop('columns', 4);
            
            while ($query->have_posts()) : $query->the_post();
                // Render standard Woodmart card with Swatches, Cart button, and Hover effects
                wc_get_template_part('content', 'product');
            endwhile;
            wp_reset_postdata();
            ?>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

