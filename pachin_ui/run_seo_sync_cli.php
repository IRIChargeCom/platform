<?php
// run_seo_sync_cli.php
// This script runs the SEO, title, and multi-category sync for all products.

if (php_sapi_name() !== 'cli') {
    die("This script can only be run via CLI.\n");
}

echo "Starting Pachin SEO & Category Sync CLI...\n";

// 1. Load WordPress
$wp_load_path = __DIR__ . '/../wp-load.php';
if (!file_exists($wp_load_path)) {
    die("Error: wp-load.php not found at $wp_load_path\n");
}
require_once $wp_load_path;
echo "WordPress bootstrapped successfully.\n";

// 2. Load Central Database
require_once __DIR__ . '/../central_api/config/config.php';
require_once __DIR__ . '/../central_api/config/database.php';

$db = new Database();
$pdo = $db->getConnection();

// 3. Query all products
$sql = "SELECT DISTINCT p.woocommerce_product_id as woo_id, b.name as brand_name, m.name as model_name, cat.name as category_name, 'variable' as type, 'N/A' as gender, 'N/A' as age_group 
        FROM products p 
        LEFT JOIN brands b ON p.brand_id = b.id 
        LEFT JOIN models m ON p.model_id = m.id 
        LEFT JOIN categories cat ON p.category_id = cat.id 
        WHERE p.woocommerce_product_id IS NOT NULL AND p.woocommerce_product_id > 0
        UNION
        SELECT DISTINCT pv.woocommerce_product_id as woo_id, b.name as brand_name, m.name as model_name, cat.name as category_name, 'simple' as type, pv.gender, pv.age_group 
        FROM product_variants pv 
        JOIN products p ON pv.product_id = p.id 
        LEFT JOIN brands b ON p.brand_id = b.id 
        LEFT JOIN models m ON p.model_id = m.id 
        LEFT JOIN categories cat ON p.category_id = cat.id 
        WHERE pv.woocommerce_product_id IS NOT NULL AND pv.woocommerce_product_id > 0";

$stmt = $pdo->prepare($sql);
$stmt->execute();
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);

$total = count($products);
echo "Found $total products with WooCommerce IDs to sync.\n";

// Helper function for extra categories
function resolve_extra_categories(string $category_name, string $model_name, string $gender, string $age_group): array {
    $haystack = mb_strtolower($category_name . ' ' . $model_name . ' ' . $gender . ' ' . $age_group);
    $extra = [];

    $slipper_words = ['دمپایی', 'صندل', 'کراکس', 'پاپوش', 'اسلیپر', 'crocs', 'slipper'];
    foreach ($slipper_words as $w) {
        if (mb_strpos($haystack, $w) !== false) {
            $extra[] = 'دمپایی و صندل';
            break;
        }
    }

    $crocs_words = ['کراکس', 'ساحلی', 'crocs'];
    foreach ($crocs_words as $w) {
        if (mb_strpos($haystack, $w) !== false) {
            $extra[] = 'دمپایی کراکس و ساحلی';
            break;
        }
    }

    if (mb_strpos($haystack, 'مردانه') !== false || mb_strpos($haystack, ' مرد') !== false) {
        $extra[] = 'دمپایی و صندل مردانه';
    }
    if (mb_strpos($haystack, 'زنانه') !== false || mb_strpos($haystack, ' زن') !== false) {
        $extra[] = 'دمپایی و صندل زنانه';
    }
    if (mb_strpos($haystack, 'طبی') !== false || mb_strpos($haystack, 'ارتوپدی') !== false) {
        $extra[] = 'دمپایی طبی و ارتوپدی';
    }
    if (mb_strpos($haystack, 'روفرشی') !== false || mb_strpos($haystack, 'مجلسی') !== false) {
        $extra[] = 'دمپایی روفرشی و مجلسی';
    }
    if (mb_strpos($haystack, 'حمام') !== false || mb_strpos($haystack, 'استخر') !== false) {
        $extra[] = 'دمپایی حمام و استخری';
    }
    if (mb_strpos($haystack, 'خز') !== false || mb_strpos($haystack, 'گرم') !== false) {
        $extra[] = 'دمپایی خزدار و گرم';
    }
    if (mb_strpos($haystack, 'لاانگشتی') !== false || mb_strpos($haystack, 'لا انگشتی') !== false || mb_strpos($haystack, 'انگشتی') !== false) {
        $extra[] = 'دمپایی لاانگشتی';
    }
    if (mb_strpos($haystack, 'بچه') !== false || mb_strpos($haystack, 'کودک') !== false || mb_strpos($haystack, 'نوزاد') !== false) {
        $extra[] = 'دمپایی و صندل بچه گانه';
    }
    if (mb_strpos($haystack, 'نوجوان') !== false) {
        $extra[] = 'دمپایی و صندل نوجوان';
    }

    $extra[] = 'مد و پوشاک';
    return array_unique($extra);
}

function get_or_create_term_id($name, $taxonomy) {
    if (empty($name)) return null;
    $term = get_term_by('name', $name, $taxonomy);
    if ($term) {
        return (int)$term->term_id;
    }
    $new_term = wp_insert_term($name, $taxonomy);
    if (!is_wp_error($new_term)) {
        return (int)$new_term['term_id'];
    }
    return null;
}

$success = 0;
$failed = 0;

foreach ($products as $index => $p) {
    $current_num = $index + 1;
    $woo_id = (int)$p['woo_id'];
    $brand_name = $p['brand_name'] ?? '';
    $model_name = $p['model_name'] ?? '';
    $category_name = $p['category_name'] ?? '';
    $gender = $p['gender'] ?? 'N/A';
    $age_group = $p['age_group'] ?? 'N/A';

    echo "[$current_num/$total] Processing Product WooCommerce ID: $woo_id ($brand_name $model_name)... ";

    try {
        // Build focus keyword and SEO fields
        $focus_keyword = trim("$category_name $brand_name مدل $model_name");
        $seo_title = "$category_name $brand_name مدل $model_name | قیمت و خرید آنلاین";
        $gender_desc = ($gender !== 'N/A' && !empty($gender)) ? " مناسب برای " . $gender : "";
        $age_desc = ($age_group !== 'N/A' && !empty($age_group)) ? " " . $age_group : "";
        $seo_desc = "خرید و مشخصات قیمت $category_name $brand_name مدل $model_name{$gender_desc}{$age_desc}. دارای طراحی شیک و با کیفیت، کفی طبی ارگونومیک، نرم، سبک و ضد لغزش. ارسال سریع و ضمانت بازگشت.";

        // Build HTML description (places focus keyword at beginning)
        $gender_label = ($gender !== 'N/A' && !empty($gender)) ? $gender : '';
        $age_label = ($age_group !== 'N/A' && !empty($age_group)) ? $age_group : '';
        $audience = trim("$gender_label $age_label");
        $audience_text = $audience ? " مناسب $audience" : '';
        $product_description = "<p><strong>$focus_keyword</strong> – یکی از محبوب‌ترین محصولات برند $brand_name است که با طراحی منحصربه‌فرد و کیفیت بالا برای استفاده روزانه ایده‌آل است.</p>\n"
            . "<h3>ویژگی‌های برجسته:</h3>\n"
            . "<ul>\n"
            . "<li>رویه و زیره باکیفیت برای دوام و راحتی بلندمدت</li>\n"
            . "<li>کفی طبی ارگونومیک مناسب سلامت کف پا</li>\n"
            . "<li>سبک، نرم و ضد لغزش برای استفاده ایمن</li>\n"
            . "<li>طراحی شیک و مدرن$audience_text</li>\n"
            . "</ul>\n"
            . "<h3>چرا $focus_keyword را بخریم؟</h3>\n"
            . "<p>$focus_keyword با ترکیب زیبایی و کارایی، گزینه‌ای عالی برای خریداران هوشمند است. کیفیت ساخت برند $brand_name تضمین‌کننده رضایت شما خواهد بود. با خرید $focus_keyword از فروشگاه ما از ارسال سریع و ضمانت بازگشت کالا بهره‌مند شوید.</p>";

        $product_title = "$category_name $brand_name مدل $model_name";
        if (mb_strlen($product_title) < 5) {
            $product_title = $seo_title;
        }

        // 1. Process primary category
        $cat_id = get_or_create_term_id($category_name, 'product_cat');

        // 2. Process extra categories (multi-category assignment)
        $extra_cat_names = resolve_extra_categories($category_name, $model_name, $gender, $age_group);
        $all_cat_ids = $cat_id ? [(int)$cat_id] : [];
        foreach ($extra_cat_names as $extra_name) {
            if (mb_strtolower($extra_name) === mb_strtolower($category_name)) continue;
            $extra_id = get_or_create_term_id($extra_name, 'product_cat');
            if ($extra_id) {
                $all_cat_ids[] = $extra_id;
            }
        }
        $all_cat_ids = array_unique($all_cat_ids);

        // 3. Process brand
        $brand_id = get_or_create_term_id($brand_name, 'product_brand');

        // 4. Set WooCommerce taxonomies
        if (!empty($all_cat_ids)) {
            wp_set_object_terms($woo_id, $all_cat_ids, 'product_cat');
        }
        if ($cat_id) {
            update_post_meta($woo_id, 'rank_math_primary_product_cat', $cat_id);
        }
        if ($brand_id) {
            wp_set_object_terms($woo_id, [(int)$brand_id], 'product_brand');
            update_post_meta($woo_id, 'rank_math_primary_product_brand', $brand_id);
        }

        // 5. Update Rank Math SEO Meta
        update_post_meta($woo_id, 'rank_math_focus_keyword', $focus_keyword);
        update_post_meta($woo_id, 'rank_math_title', $seo_title);
        update_post_meta($woo_id, 'rank_math_description', $seo_desc);

        // 6. Update product title and description in WordPress database
        global $wpdb;
        $wpdb->update(
            $wpdb->posts,
            [
                'post_title'   => $product_title,
                'post_content' => $product_description,
            ],
            ['ID' => $woo_id],
            ['%s', '%s'],
            ['%d']
        );

        clean_post_cache($woo_id);

        $success++;
        echo "SUCCESS (Cats: " . count($all_cat_ids) . ")\n";
    } catch (Exception $e) {
        $failed++;
        echo "FAILED: " . $e->getMessage() . "\n";
    }
}

echo "\nSync Completed!\nTotal: $total | Success: $success | Failed: $failed\n";
