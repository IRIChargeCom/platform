<?php
/**
 * Custom shortcodes for Sandals Store homepage
 */

// 1. Hero shortcode
add_shortcode('sandals_home_hero', 'sandals_home_hero_shortcode');
function sandals_home_hero_shortcode($atts) {
    // Simple hero banner with background image and headline
    $atts = shortcode_atts([
        'title' => 'به فروشگاه دمپایی و صندل ویانزا خوش آمدید',
        'subtitle' => 'محصولات باکیفیت و ارگونومیک برای تمامی سنین',
        'bg_image' => get_stylesheet_directory_uri() . '/assets/images/hero-banner.jpg',
        'button_text' => 'مشاهده فروشگاه',
        'button_link' => '/shop/',
    ], $atts, 'sandals_home_hero');

    ob_start();
    ?>
    <section class="sandals-hero" style="background-image:url('<?php echo esc_url($atts['bg_image']); ?>');">
        <div class="hero-content">
            <h1 class="hero-title"><?php echo esc_html($atts['title']); ?></h1>
            <p class="hero-subtitle"><?php echo esc_html($atts['subtitle']); ?></p>
            <a href="<?php echo esc_url($atts['button_link']); ?>" class="hero-btn"><?php echo esc_html($atts['button_text']); ?></a>
        </div>
    </section>
    <?php
    return ob_get_clean();
}

// 2. Discount banner with countdown
add_shortcode('sandals_discount_banner', 'sandals_discount_banner_shortcode');
function sandals_discount_banner_shortcode($atts) {
    // Optional end date attribute. Expected format: YYYY-MM-DD HH:MM:SS (24‑hour)
    $atts = shortcode_atts([
        'end' => '', // if empty, use today 23:59:59
        'title' => 'تخفیف شگفت‌انگیز امروز',
        'bg_color' => '#ef4056',
    ], $atts, 'sandals_discount_banner');

    // Determine target timestamp
    if (!empty($atts['end'])) {
        $target_time = strtotime($atts['end']);
    } else {
        // End of current day (23:59:59) in local timezone
        $now = current_time('timestamp');
        $target_time = strtotime(date('Y-m-d 23:59:59', $now));
    }
    // Pass timestamp to JS via data attribute
    $data_end = esc_attr(date('c', $target_time)); // ISO 8601

    ob_start();
    ?>
    <section class="sandals-discount-banner" style="background:<?php echo esc_attr($atts['bg_color']); ?>;color:#fff;">
        <div class="container">
            <h2 class="banner-title"><?php echo esc_html($atts['title']); ?></h2>
            <div class="countdown" data-end="<?php echo $data_end; ?>">
                <span class="time hour">00</span> :
                <span class="time minute">00</span> :
                <span class="time second">00</span>
            </div>
            <a href="/shop/" class="banner-btn">همین حالا خرید کنید</a>
        </div>
    </section>
    <?php
    return ob_get_clean();
}

// 3. Category grid (reuse existing digikala_categories structure but with our own class)
add_shortcode('sandals_category_grid', 'sandals_category_grid_shortcode');
function sandals_category_grid_shortcode($atts) {
    // Reuse the same $categories_data array from digikala_categories for consistency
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
            'emoji' => '🚶',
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
        ],
    ];

    ob_start();
    ?>
    <section class="sandals-categories">
        <h2 class="section-title">دسته‌بندی‌های محبوب</h2>
        <div class="categories-grid">
            <?php foreach ($categories_data as $cat) :
                $term = get_term_by('slug', $cat['slug'], 'product_cat');
                $link = $term && !is_wp_error($term) ? get_term_link($term) : home_url('/shop/?category=' . $cat['slug']);
                $thumb_id = $term ? get_term_meta($term->term_id, 'thumbnail_id', true) : '';
                $image_url = $thumb_id ? wp_get_attachment_image_url($thumb_id, 'thumbnail') : '';
                $emoji = $cat['emoji'];
            ?>
                <a href="<?php echo esc_url($link); ?>" class="category-card" style="background:<?php echo esc_attr($cat['bg']); ?>;">
                    <?php if ($image_url) : ?>
                        <img src="<?php echo esc_url($image_url); ?>" alt="<?php echo esc_attr($cat['name']); ?>" class="cat-image"/>
                    <?php else : ?>
                        <span class="cat-emoji"><?php echo esc_html($emoji); ?></span>
                    <?php endif; ?>
                    <span class="cat-name"><?php echo esc_html($cat['name']); ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </section>
    <?php
    return ob_get_clean();
}
?>
