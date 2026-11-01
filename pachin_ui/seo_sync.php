<?php
// pachin_ui/seo_sync.php

// 1. Handle Ajax requests first (before header.php outputs any HTML)
if (isset($_GET['action'])) {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    
    // Access Control for AJAX (Allow Session or UI API Key Token)
    $is_authorized = false;
    if (isset($_SESSION['user_role']) && $_SESSION['user_role'] === 'admin') {
        $is_authorized = true;
    } elseif (isset($_GET['token']) && $_GET['token'] === 'P@ch!n_U!_S3cr3t_K$y_2024') {
        $is_authorized = true;
    }

    if (!$is_authorized) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'دسترسی غیرمجاز.']);
        exit();
    }

    header('Content-Type: application/json');
    $action = $_GET['action'];
    $settings_file = __DIR__ . '/../central_api/config/woo_sync_settings.json';

    if ($action === 'save_settings') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) {
            echo json_encode(['success' => false, 'error' => 'اطلاعات نامعتبر است.']);
            exit();
        }

        $settings = [
            'sync_mode' => $input['sync_mode'] ?? 'direct_db',
            'seo_method' => $input['seo_method'] ?? 'template',
            'skip_existing' => isset($input['skip_existing']) && ($input['skip_existing'] === '1' || $input['skip_existing'] === true || $input['skip_existing'] === 'true') ? '1' : '0',
            'store_url' => rtrim($input['store_url'] ?? '', '/'),
            'consumer_key' => $input['consumer_key'] ?? '',
            'consumer_secret' => $input['consumer_secret'] ?? ''
        ];

        if (file_put_contents($settings_file, json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT))) {
            echo json_encode(['success' => true, 'message' => 'تنظیمات با موفقیت ذخیره شد.']);
        } else {
            echo json_encode(['success' => false, 'error' => 'خطا در نوشتن فایل تنظیمات. دسترسی فایل را بررسی کنید.']);
        }
        exit();
    }

    if ($action === 'get_products') {
        // Query products with WooCommerce IDs from Central DB
        try {
            require_once __DIR__ . '/../central_api/config/config.php';
            require_once __DIR__ . '/../central_api/config/database.php';
            $db = new Database();
            $pdo = $db->getConnection();

            $sql = "SELECT DISTINCT p.woocommerce_product_id as woo_id, b.name as brand_name, m.name as model_name, cat.name as category_name, 'variable' as type, 'N/A' as gender, 'N/A' as age_group 
                    FROM products p 
                    LEFT JOIN brands b ON p.brand_id = b.id 
                    LEFT JOIN models m ON p.model_id = m.id 
                    LEFT JOIN categories cat ON p.category_id = cat.id 
                    WHERE p.woocommerce_product_id IS NOT NULL AND p.woocommerce_product_id > 0";

            $stmt = $pdo->prepare($sql);
            $stmt->execute();
            $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode(['success' => true, 'products' => $products]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit();
    }

    // ========================================================
    // HELPER: تشخیص دسته‌بندی‌های چندگانه بر اساس کلیدواژه
    // ========================================================
    function resolve_extra_categories(string $category_name, string $model_name, string $gender, string $age_group): array {
        $haystack = mb_strtolower($category_name . ' ' . $model_name . ' ' . $gender . ' ' . $age_group);

        $extra = [];

        // دمپایی و صندل (عمومی)
        $slipper_words = ['دمپایی', 'صندل', 'کراکس', 'پاپوش', 'اسلیپر', 'crocs', 'slipper'];
        foreach ($slipper_words as $w) {
            if (mb_strpos($haystack, $w) !== false) {
                $extra[] = 'دمپایی و صندل';
                break;
            }
        }

        // دمپایی کراکس و ساحلی
        $crocs_words = ['کراکس', 'ساحلی', 'crocs'];
        foreach ($crocs_words as $w) {
            if (mb_strpos($haystack, $w) !== false) {
                $extra[] = 'دمپایی کراکس و ساحلی';
                break;
            }
        }

        // مردانه
        if (mb_strpos($haystack, 'مردانه') !== false || mb_strpos($haystack, ' مرد') !== false) {
            $extra[] = 'دمپایی و صندل مردانه';
        }
        // زنانه
        if (mb_strpos($haystack, 'زنانه') !== false || mb_strpos($haystack, ' زن') !== false) {
            $extra[] = 'دمپایی و صندل زنانه';
        }
        // طبی و ارتوپدی
        if (mb_strpos($haystack, 'طبی') !== false || mb_strpos($haystack, 'ارتوپدی') !== false) {
            $extra[] = 'دمپایی طبی و ارتوپدی';
        }
        // روفرشی و مجلسی
        if (mb_strpos($haystack, 'روفرشی') !== false || mb_strpos($haystack, 'مجلسی') !== false) {
            $extra[] = 'دمپایی روفرشی و مجلسی';
        }
        // حمام و استخری
        if (mb_strpos($haystack, 'حمام') !== false || mb_strpos($haystack, 'استخر') !== false) {
            $extra[] = 'دمپایی حمام و استخری';
        }
        // خزدار و گرم
        if (mb_strpos($haystack, 'خز') !== false || mb_strpos($haystack, 'گرم') !== false) {
            $extra[] = 'دمپایی خزدار و گرم';
        }
        // لاانگشتی
        if (mb_strpos($haystack, 'لاانگشتی') !== false || mb_strpos($haystack, 'لا انگشتی') !== false || mb_strpos($haystack, 'انگشتی') !== false) {
            $extra[] = 'دمپایی لاانگشتی';
        }
        // بچه‌گانه
        if (mb_strpos($haystack, 'بچه') !== false || mb_strpos($haystack, 'کودک') !== false || mb_strpos($haystack, 'نوزاد') !== false) {
            $extra[] = 'دمپایی و صندل بچه گانه';
        }
        // نوجوان
        if (mb_strpos($haystack, 'نوجوان') !== false) {
            $extra[] = 'دمپایی و صندل نوجوان';
        }

        // مد و پوشاک - همیشه اضافه می‌شود
        $extra[] = 'مد و پوشاک';

        return array_unique($extra);
    }

    if ($action === 'sync_product') {
        $woo_id = isset($_GET['woo_id']) ? (int)$_GET['woo_id'] : 0;
        if ($woo_id <= 0) {
            echo json_encode(['success' => false, 'error' => 'شناسه محصول ووکامرس نامعتبر است.']);
            exit();
        }

        $brand_name = $_GET['brand'] ?? '';
        $model_name = $_GET['model'] ?? '';
        $category_name = $_GET['category'] ?? '';
        $gender = $_GET['gender'] ?? '';
        $age_group = $_GET['age_group'] ?? '';

        // Read settings
        $settings = ['sync_mode' => 'direct_db', 'seo_method' => 'template'];
        if (file_exists($settings_file)) {
            $settings = json_decode(file_get_contents($settings_file), true);
        }

        $sync_mode = $settings['sync_mode'] ?? 'direct_db';
        $seo_method = $settings['seo_method'] ?? 'template';
        $skip_existing = isset($_GET['skip_existing']) && $_GET['skip_existing'] == '1';

        // Check if focus keyword already exists and skip if check is requested
        if ($skip_existing) {
            if ($sync_mode === 'direct_db') {
                define('WP_USE_THEMES', false);
                if (file_exists(__DIR__ . '/../wp-load.php')) {
                    require_once __DIR__ . '/../wp-load.php';
                    $existing_focus = get_post_meta($woo_id, 'rank_math_focus_keyword', true);
                    if (!empty($existing_focus)) {
                        echo json_encode(['success' => true, 'message' => "محصول از قبل دارای کلمه کلیدی سئو ('{$existing_focus}') است. همگام‌سازی رد شد.", 'skipped' => true]);
                        exit();
                    }
                }
            } else {
                $store_url = $settings['store_url'] ?? '';
                $ck = $settings['consumer_key'] ?? '';
                $cs = $settings['consumer_secret'] ?? '';
                if (!empty($store_url) && !empty($ck) && !empty($cs)) {
                    $product_get_url = $store_url . '/wp-json/wc/v3/products/' . $woo_id;
                    $prod_res = call_woo_api('GET', $product_get_url, $ck, $cs);
                    if ($prod_res['code'] === 200 && is_array($prod_res['body'])) {
                        $meta = $prod_res['body']['meta_data'] ?? [];
                        foreach ($meta as $item) {
                            if ($item['key'] === 'rank_math_focus_keyword' && !empty($item['value'])) {
                                $existing_focus = $item['value'];
                                echo json_encode(['success' => true, 'message' => "محصول از قبل دارای کلمه کلیدی سئو ('{$existing_focus}') است. همگام‌سازی رد شد.", 'skipped' => true]);
                                exit();
                            }
                        }
                    }
                }
            }
        }

        $focus_keyword = '';
        $seo_title = '';
        $seo_desc = '';
        $seo_meta = [];

        if ($seo_method === 'gemini') {
            try {
                require_once __DIR__ . '/../central_api/config/config.php';
                require_once __DIR__ . '/../central_api/services/AIService.php';
                $ai = new AIService();
                $seo_meta = $ai->generateProductSEOMeta(
                    "$category_name $brand_name $model_name",
                    $brand_name,
                    $model_name,
                    $category_name,
                    $gender,
                    $age_group
                );
                
                $focus_keyword = $seo_meta['focus_keyword'] ?? '';
                $seo_title = $seo_meta['seo_title'] ?? '';
                $seo_desc = $seo_meta['seo_description'] ?? '';
            } catch (Exception $e) {
                // Fallback to template on AI error
                $focus_keyword = ''; 
            }
        }

        // Fallback or Template Mode
        if (empty($focus_keyword)) {
            $focus_keyword = trim("$category_name $brand_name مدل $model_name");
            $seo_title = "$category_name $brand_name مدل $model_name | قیمت و خرید آنلاین";
            $gender_desc = ($gender !== 'N/A' && !empty($gender)) ? " مناسب برای " . $gender : "";
            $age_desc = ($age_group !== 'N/A' && !empty($age_group)) ? " " . $age_group : "";
            $seo_desc = "خرید و مشخصات قیمت $category_name $brand_name مدل $model_name{$gender_desc}{$age_desc}. دارای طراحی شیک و با کیفیت، کفی طبی ارگونومیک، نرم، سبک و ضد لغزش. ارسال سریع و ضمانت بازگشت.";
        }

        // تولید توضیحات کامل محصول با کلمه کلیدی در ابتدا (برطرف‌سازی خطای RankMath)
        $product_description = "";
        if (!empty($seo_meta['product_content'] ?? '')) {
            $product_description = $seo_meta['product_content'];
        } else {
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
        }

        // ساخت عنوان بهینه شده برای ووکامرس
        $product_title = "$category_name $brand_name مدل $model_name";
        if (mb_strlen($product_title) < 5) {
            $product_title = $seo_title;
        }

        if ($sync_mode === 'direct_db') {
            // DIRECT DATABASE MODE (SQL)
            try {
                define('WP_USE_THEMES', false);
                if (file_exists(__DIR__ . '/../wp-load.php')) {
                    require_once __DIR__ . '/../wp-load.php';
                } else {
                    throw new Exception('فایل wp-load.php پیدا نشد.');
                }

                // 1. Process primary category
                $cat_id = null;
                if (!empty($category_name)) {
                    $term = get_term_by('name', $category_name, 'product_cat');
                    if ($term) {
                        $cat_id = $term->term_id;
                    } else {
                        $new_term = wp_insert_term($category_name, 'product_cat');
                        if (!is_wp_error($new_term)) {
                            $cat_id = $new_term['term_id'];
                        }
                    }
                }

                // 2. Process extra categories (multi-category assignment)
                $extra_cat_names = resolve_extra_categories($category_name, $model_name, $gender, $age_group);
                $all_cat_ids = $cat_id ? [(int)$cat_id] : [];
                foreach ($extra_cat_names as $extra_name) {
                    if (mb_strtolower($extra_name) === mb_strtolower($category_name)) continue; // skip duplicate
                    $extra_term = get_term_by('name', $extra_name, 'product_cat');
                    if ($extra_term) {
                        $all_cat_ids[] = (int)$extra_term->term_id;
                    } else {
                        $new_extra = wp_insert_term($extra_name, 'product_cat');
                        if (!is_wp_error($new_extra)) {
                            $all_cat_ids[] = (int)$new_extra['term_id'];
                        }
                    }
                }
                $all_cat_ids = array_unique($all_cat_ids);

                // 3. Process brand
                $brand_id = null;
                if (!empty($brand_name)) {
                    $term = get_term_by('name', $brand_name, 'product_brand');
                    if ($term) {
                        $brand_id = $term->term_id;
                    } else {
                        $new_term = wp_insert_term($brand_name, 'product_brand');
                        if (!is_wp_error($new_term)) {
                            $brand_id = $new_term['term_id'];
                        }
                    }
                }

                // 4. Set WooCommerce taxonomies (all categories at once)
                if (!empty($all_cat_ids)) {
                    wp_set_object_terms($woo_id, $all_cat_ids, 'product_cat');
                }
                if ($cat_id) {
                    // دسته اصلی را به عنوان Primary در رنک‌مث ثبت می‌کنیم
                    update_post_meta($woo_id, 'rank_math_primary_product_cat', $cat_id);
                }
                if ($brand_id) {
                    wp_set_object_terms($woo_id, [(int)$brand_id], 'product_brand');
                    update_post_meta($woo_id, 'rank_math_primary_product_brand', $brand_id);
                }

                // 5. Generate Rank Math SEO Meta
                update_post_meta($woo_id, 'rank_math_focus_keyword', $focus_keyword);
                update_post_meta($woo_id, 'rank_math_title', $seo_title);
                update_post_meta($woo_id, 'rank_math_description', $seo_desc);

                // 6. Update product title and description with focus keyword in content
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

                $method_label = ($seo_method === 'gemini' && !empty($seo_meta)) ? "هوش مصنوعی" : "الگوی متنی";
                $cats_count = count($all_cat_ids);
                echo json_encode([
                    'success' => true, 
                    'message' => "برند [{$brand_name}]، {$cats_count} دسته و رنک‌مث از طریق [{$method_label}] اعمال شدند."
                ]);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'error' => $e->getMessage()]);
            }
        } else {
            // WOOCOMMERCE REST API MODE
            $store_url = $settings['store_url'] ?? '';
            $ck = $settings['consumer_key'] ?? '';
            $cs = $settings['consumer_secret'] ?? '';

            if (empty($store_url) || empty($ck) || empty($cs)) {
                echo json_encode(['success' => false, 'error' => 'تنظیمات REST API ووکامرس کامل نیست.']);
                exit();
            }

            // Helper function for cURL requests to WooCommerce REST API
            function call_woo_api($method, $url, $ck, $cs, $data = null) {
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $url);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_USERPWD, $ck . ":" . $cs);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
                curl_setopt($ch, CURLOPT_TIMEOUT, 15);

                if ($method === 'POST') {
                    curl_setopt($ch, CURLOPT_POST, true);
                    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
                    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
                } elseif ($method === 'PUT') {
                    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
                    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
                    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
                }

                $res = curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);

                return ['code' => $code, 'body' => json_decode($res, true)];
            }

            try {
                // 1. Find or create Category via REST API
                $cat_id = null;
                if (!empty($category_name)) {
                    $cat_url = $store_url . '/wp-json/wc/v3/products/categories?search=' . urlencode($category_name);
                    $cat_res = call_woo_api('GET', $cat_url, $ck, $cs);
                    if ($cat_res['code'] === 200 && is_array($cat_res['body']) && !empty($cat_res['body'])) {
                        foreach ($cat_res['body'] as $term) {
                            if (trim($term['name']) === trim($category_name)) {
                                $cat_id = $term['id'];
                                break;
                            }
                        }
                    }

                    if (!$cat_id) {
                        $create_cat_url = $store_url . '/wp-json/wc/v3/products/categories';
                        $create_res = call_woo_api('POST', $create_cat_url, $ck, $cs, ['name' => $category_name]);
                        if ($create_res['code'] === 201 && isset($create_res['body']['id'])) {
                            $cat_id = $create_res['body']['id'];
                        }
                    }
                }

                // 2. Find or create Brand via WordPress custom taxonomy REST API
                $brand_id = null;
                if (!empty($brand_name)) {
                    $brand_url = $store_url . '/wp-json/wp/v2/product_brand?search=' . urlencode($brand_name);
                    $brand_res = call_woo_api('GET', $brand_url, $ck, $cs);
                    
                    if ($brand_res['code'] === 200 && is_array($brand_res['body']) && !empty($brand_res['body'])) {
                        foreach ($brand_res['body'] as $term) {
                            if (trim($term['name']) === trim($brand_name)) {
                                $brand_id = $term['id'];
                                break;
                            }
                        }
                    }

                    if (!$brand_id) {
                        $create_brand_url = $store_url . '/wp-json/wp/v2/product_brand';
                        $create_res = call_woo_api('POST', $create_brand_url, $ck, $cs, ['name' => $brand_name]);
                        if ($create_res['code'] === 201 && isset($create_res['body']['id'])) {
                            $brand_id = $create_res['body']['id'];
                        }
                    }
                }

                // 3. Resolve extra categories via REST API
                $extra_cat_names_api = resolve_extra_categories($category_name, $model_name, $gender, $age_group);
                $all_cats_payload = [];
                // اضافه کردن دسته اصلی
                if ($cat_id) {
                    $all_cats_payload[] = ['id' => (int)$cat_id];
                }
                // اضافه کردن دسته‌های اضافی
                foreach ($extra_cat_names_api as $extra_name_api) {
                    if (mb_strtolower($extra_name_api) === mb_strtolower($category_name)) continue;
                    $extra_url = $store_url . '/wp-json/wc/v3/products/categories?search=' . urlencode($extra_name_api) . '&per_page=5';
                    $extra_res = call_woo_api('GET', $extra_url, $ck, $cs);
                    $found_extra_id = null;
                    if ($extra_res['code'] === 200 && is_array($extra_res['body'])) {
                        foreach ($extra_res['body'] as $t) {
                            if (trim($t['name']) === trim($extra_name_api)) {
                                $found_extra_id = $t['id'];
                                break;
                            }
                        }
                    }
                    if (!$found_extra_id) {
                        $cr = call_woo_api('POST', $store_url . '/wp-json/wc/v3/products/categories', $ck, $cs, ['name' => $extra_name_api]);
                        if ($cr['code'] === 201 && isset($cr['body']['id'])) {
                            $found_extra_id = $cr['body']['id'];
                        }
                    }
                    if ($found_extra_id) {
                        $all_cats_payload[] = ['id' => (int)$found_extra_id];
                    }
                }

                // 4. Update product using WooCommerce API PUT endpoint
                $product_update_url = $store_url . '/wp-json/wc/v3/products/' . $woo_id;
                
                $meta_data = [
                    ['key' => 'rank_math_focus_keyword', 'value' => $focus_keyword],
                    ['key' => 'rank_math_title', 'value' => $seo_title],
                    ['key' => 'rank_math_description', 'value' => $seo_desc],
                ];

                if ($cat_id) {
                    $meta_data[] = ['key' => 'rank_math_primary_product_cat', 'value' => $cat_id];
                }
                if ($brand_id) {
                    $meta_data[] = ['key' => 'rank_math_primary_product_brand', 'value' => $brand_id];
                }

                $update_payload = [
                    'name'        => $product_title,
                    'description' => $product_description,
                    'meta_data'   => $meta_data
                ];

                if (!empty($all_cats_payload)) {
                    $update_payload['categories'] = $all_cats_payload;
                }

                // Woodmart custom taxonomy or general taxonomies assignment via API if supported
                if ($brand_id) {
                    $update_payload['product_brand'] = [(int)$brand_id];
                    $update_payload['brands'] = [(int)$brand_id];
                }

                $update_res = call_woo_api('PUT', $product_update_url, $ck, $cs, $update_payload);

                if ($update_res['code'] === 200) {
                    $method_label = ($seo_method === 'gemini' && !empty($seo_meta)) ? "هوش مصنوعی" : "الگوی متنی";
                    echo json_encode([
                        'success' => true,
                        'message' => "محصول با موفقیت آپدیت شد. شناسه: {$woo_id} | برند: {$brand_name} | دسته: {$category_name} | روش: {$method_label}"
                    ]);
                } else {
                    $err_msg = $update_res['body']['message'] ?? 'خطای اتصال API.';
                    echo json_encode(['success' => false, 'error' => "خطا در بروزرسانی محصول با کد {$update_res['code']}: $err_msg"]);
                }
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'error' => $e->getMessage()]);
            }
        }
        exit();
    }
}

$page_title = "همگام‌سازی سئو، برند و دسته‌بندی";
require_once 'includes/header.php';
require_once 'api_client.php';

// Access Control
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    echo '<div class="alert alert-danger mt-3">دسترسی غیرمجاز. این صفحه مخصوص مدیر سیستم است.</div>';
    require_once 'includes/footer.php';
    exit();
}

$settings_file = __DIR__ . '/../central_api/config/woo_sync_settings.json';

// Load current settings for display
$current_settings = [
    'sync_mode' => 'direct_db',
    'seo_method' => 'template',
    'store_url' => '',
    'consumer_key' => '',
    'consumer_secret' => ''
];
if (file_exists($settings_file)) {
    $current_settings = array_merge($current_settings, json_decode(file_get_contents($settings_file), true) ?: []);
}
?>

<div class="row">
    <!-- Configuration Panel -->
    <div class="col-md-5">
        <div class="card mb-4" style="backdrop-filter: blur(10px); background: rgba(255,255,255,0.85); border-radius: 12px; border: 1px solid rgba(255,255,255,0.4); box-shadow: 0 8px 32px 0 rgba(0, 0, 0, 0.05);">
            <div class="card-header bg-primary text-white" style="border-radius: 12px 12px 0 0;">
                <h5 class="mb-0"><i class="bi bi-gear-fill"></i> پیکربندی نحوه اتصال به ووکامرس</h5>
            </div>
            <div class="card-body">
                <form id="settings-form">
                    <div class="mb-3">
                        <label for="sync_mode" class="form-label font-weight-bold">شیوه همگام‌سازی و اتصال</label>
                        <select id="sync_mode" name="sync_mode" class="form-select" style="border-radius: 8px;">
                            <option value="direct_db" <?= $current_settings['sync_mode'] === 'direct_db' ? 'selected' : '' ?>>اتصال مستقیم پایگاه‌داده (SQL محلی - فوق سریع)</option>
                            <option value="rest_api" <?= $current_settings['sync_mode'] === 'rest_api' ? 'selected' : '' ?>>اتصال از راه دور (WooCommerce REST API)</option>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="seo_method" class="form-label font-weight-bold">روش تولید اطلاعات سئو (Focus Key & Meta)</label>
                        <select id="seo_method" name="seo_method" class="form-select" style="border-radius: 8px;">
                            <option value="template" <?= ($current_settings['seo_method'] ?? 'template') === 'template' ? 'selected' : '' ?>>الگوی متنی آماده (قالب پیش‌فرض - بسیار سریع)</option>
                            <option value="gemini" <?= ($current_settings['seo_method'] ?? 'template') === 'gemini' ? 'selected' : '' ?>>تولید هوشمند با هوش مصنوعی (Gemini AI - بهینه‌سازی دقیق)</option>
                        </select>
                    </div>

                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" id="skip_existing" name="skip_existing" <?= ($current_settings['skip_existing'] ?? '0') === '1' ? 'checked' : '' ?>>
                        <label class="form-check-label font-weight-bold" for="skip_existing">
                            فقط محصولات بدون کلمه کلیدی سئو شوند (عدم بازنویسی سئوهای قبلی)
                        </label>
                    </div>

                    <div id="api-fields" style="display: <?= $current_settings['sync_mode'] === 'rest_api' ? 'block' : 'none' ?>;">
                        <hr>
                        <div class="mb-3">
                            <label for="store_url" class="form-label">آدرس فروشگاه (URL)</label>
                            <input type="url" id="store_url" name="store_url" class="form-control" placeholder="https://example.com" value="<?= htmlspecialchars($current_settings['store_url']) ?>" style="border-radius: 8px;">
                        </div>
                        <div class="mb-3">
                            <label for="consumer_key" class="form-label">Consumer Key</label>
                            <input type="text" id="consumer_key" name="consumer_key" class="form-control" placeholder="ck_..." value="<?= htmlspecialchars($current_settings['consumer_key']) ?>" style="border-radius: 8px;">
                        </div>
                        <div class="mb-3">
                            <label for="consumer_secret" class="form-label">Consumer Secret</label>
                            <input type="text" id="consumer_secret" name="consumer_secret" class="form-control" placeholder="cs_..." value="<?= htmlspecialchars($current_settings['consumer_secret']) ?>" style="border-radius: 8px;">
                        </div>
                    </div>

                    <button type="button" id="save-settings-btn" class="btn btn-success w-100" style="border-radius: 8px;">
                        <i class="bi bi-save"></i> ذخیره پیکربندی اتصال
                    </button>
                </form>
            </div>
        </div>
    </div>

    <!-- Actions & Progress Panel -->
    <div class="col-md-7">
        <div class="card mb-4" style="backdrop-filter: blur(10px); background: rgba(255,255,255,0.85); border-radius: 12px; border: 1px solid rgba(255,255,255,0.4); box-shadow: 0 8px 32px 0 rgba(0, 0, 0, 0.05);">
            <div class="card-header bg-dark text-white" style="border-radius: 12px 12px 0 0;">
                <h5 class="mb-0"><i class="bi bi-arrow-repeat"></i> عملیات همگام‌سازی گروهی</h5>
            </div>
            <div class="card-body text-center py-4">
                <p class="text-muted">
                    این ابزار برند، دسته‌بندی و اطلاعات سئوی Rank Math (شامل فوکوس کیورد و متای توضیحات اختصاصی) را برای تمامی محصولات منتشر شده در سایت که به سیستم حسابداری مرکزی متصل هستند همگام‌سازی می‌کند.
                </p>

                <div class="alert alert-info py-2" id="db-connection-status">
                    در حال اتصال به سیستم مرکزی جهت دریافت آمار محصولات...
                </div>

                <div class="d-flex justify-content-center my-3">
                    <button id="start-sync-btn" class="btn btn-primary btn-lg px-5 shadow-sm" disabled style="border-radius: 25px;">
                        <i class="bi bi-play-circle-fill"></i> شروع فرآیند همگام‌سازی سئو
                    </button>
                </div>

                <!-- Progress Bar -->
                <div id="progress-container" class="mt-4" style="display: none;">
                    <div class="d-flex justify-content-between mb-1">
                        <span id="progress-label" class="font-weight-bold">در حال پردازش...</span>
                        <span id="progress-percent" class="text-primary font-weight-bold">0%</span>
                    </div>
                    <div class="progress" style="height: 20px; border-radius: 10px;">
                        <div id="progress-bar" class="progress-bar progress-bar-striped progress-bar-animated" role="progressbar" style="width: 0%;" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"></div>
                    </div>
                    <div class="mt-2 text-muted small" id="sync-stats">
                        موفق: 0 | ناموفق: 0 | کل محصولات: 0
                    </div>
                </div>
            </div>
        </div>

        <!-- Real-time Console Log -->
        <div class="card" style="border-radius: 12px; border: 1px solid rgba(0,0,0,0.1);">
            <div class="card-header bg-light d-flex justify-content-between align-items-center" style="border-radius: 12px 12px 0 0;">
                <span class="font-weight-bold"><i class="bi bi-terminal"></i> گزارش لحظه‌ای فرآیند</span>
                <button class="btn btn-sm btn-outline-secondary" id="clear-log-btn" style="border-radius: 5px;">پاک کردن لاگ</button>
            </div>
            <div class="card-body p-0">
                <div id="console-log" style="height: 250px; overflow-y: scroll; background: #1e1e1e; color: #39ff14; font-family: monospace; padding: 15px; font-size: 13px; line-height: 1.6; border-radius: 0 0 12px 12px;">
                    [INFO] آماده جهت شروع عملیات. لطفاً تنظیمات اتصال را ذخیره کرده و روی دکمه شروع کلیک کنید.
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const syncModeSelect = document.getElementById('sync_mode');
    const apiFields = document.getElementById('api-fields');
    const saveSettingsBtn = document.getElementById('save-settings-btn');
    const startSyncBtn = document.getElementById('start-sync-btn');
    const dbStatus = document.getElementById('db-connection-status');
    const consoleLog = document.getElementById('console-log');
    const clearLogBtn = document.getElementById('clear-log-btn');
    
    const progressContainer = document.getElementById('progress-container');
    const progressBar = document.getElementById('progress-bar');
    const progressLabel = document.getElementById('progress-label');
    const progressPercent = document.getElementById('progress-percent');
    const syncStats = document.getElementById('sync-stats');

    let productsToSync = [];
    let successCount = 0;
    let failCount = 0;
    let currentIndex = 0;

    // Toggle fields based on mode Selection
    syncModeSelect.addEventListener('change', function() {
        if (this.value === 'rest_api') {
            apiFields.style.display = 'block';
        } else {
            apiFields.style.display = 'none';
        }
    });

    // Write to console log helper
    function logToConsole(message, type = 'info') {
        const timestamp = new Date().toLocaleTimeString();
        let color = '#39ff14'; // Green for normal info/success
        if (type === 'error') color = '#ff0033'; // Red
        if (type === 'warning') color = '#ffcc00'; // Yellow

        consoleLog.innerHTML += `<div>[${timestamp}] <span style="color: ${color}">${message}</span></div>`;
        consoleLog.scrollTop = consoleLog.scrollHeight;
    }

    // Clear Console Log
    clearLogBtn.addEventListener('click', function() {
        consoleLog.innerHTML = '<div>[INFO] لاگ پاکسازی شد.</div>';
    });

    // Save Settings
    saveSettingsBtn.addEventListener('click', function() {
        const payload = {
            sync_mode: syncModeSelect.value,
            seo_method: document.getElementById('seo_method').value,
            skip_existing: document.getElementById('skip_existing').checked ? '1' : '0',
            store_url: document.getElementById('store_url').value,
            consumer_key: document.getElementById('consumer_key').value,
            consumer_secret: document.getElementById('consumer_secret').value
        };

        saveSettingsBtn.disabled = true;
        saveSettingsBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال ذخیره...';

        fetch('seo_sync.php?action=save_settings', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                logToConsole(data.message, 'info');
                showToast(data.message, 'success');
            } else {
                logToConsole('خطا در ذخیره تنظیمات: ' + data.error, 'error');
                showToast(data.error, 'error');
            }
        })
        .catch(err => {
            logToConsole('خطای ارتباط با سرور: ' + err.message, 'error');
        })
        .finally(() => {
            saveSettingsBtn.disabled = false;
            saveSettingsBtn.innerHTML = '<i class="bi bi-save"></i> ذخیره پیکربندی اتصال';
        });
    });

    // Fetch Products initially
    function loadProducts() {
        fetch('seo_sync.php?action=get_products')
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                productsToSync = data.products || [];
                dbStatus.className = 'alert alert-success py-2';
                dbStatus.innerHTML = `<i class="bi bi-check-circle-fill"></i> اتصال موفق! تعداد <strong>${productsToSync.length}</strong> محصول متصل به سایت آماده همگام‌سازی می‌باشند.`;
                startSyncBtn.disabled = false;
                logToConsole(`یافت شدن ${productsToSync.length} محصول برای پردازش.`, 'info');
            } else {
                dbStatus.className = 'alert alert-danger py-2';
                dbStatus.innerHTML = `<i class="bi bi-exclamation-triangle-fill"></i> خطا در ارتباط با دیتابیس مرکزی: ` + data.error;
                logToConsole(`خطا در بارگذاری محصولات: ` + data.error, 'error');
            }
        })
        .catch(err => {
            dbStatus.className = 'alert alert-danger py-2';
            dbStatus.innerHTML = `<i class="bi bi-exclamation-triangle-fill"></i> خطای سرور: ` + err.message;
            logToConsole(`خطای سرور در بارگذاری محصولات: ` + err.message, 'error');
        });
    }

    loadProducts();

    // Start Syncing Products Process
    startSyncBtn.addEventListener('click', function() {
        if (productsToSync.length === 0) return;

        // Reset counters
        successCount = 0;
        failCount = 0;
        currentIndex = 0;

        startSyncBtn.disabled = true;
        saveSettingsBtn.disabled = true;
        syncModeSelect.disabled = true;

        progressContainer.style.display = 'block';
        updateProgress();

        logToConsole('--- شروع فرآیند همگام‌سازی محصولات ---', 'warning');
        processNextProduct();
    });

    function updateProgress() {
        const total = productsToSync.length;
        const percent = total > 0 ? Math.round((currentIndex / total) * 100) : 0;
        
        progressBar.style.width = percent + '%';
        progressBar.setAttribute('aria-valuenow', percent);
        progressPercent.textContent = percent + '%';
        
        if (currentIndex < total) {
            progressLabel.textContent = `در حال همگام‌سازی (${currentIndex + 1} از ${total})...`;
        } else {
            progressLabel.textContent = `همگام‌سازی کامل شد!`;
            progressBar.classList.remove('progress-bar-animated');
            progressBar.classList.add('bg-success');
        }

        syncStats.innerHTML = `موفق: <span class="text-success font-weight-bold">${successCount}</span> | ناموفق: <span class="text-danger font-weight-bold">${failCount}</span> | کل محصولات: <strong>${total}</strong>`;
    }

    function processNextProduct() {
        if (currentIndex >= productsToSync.length) {
            // Finished
            logToConsole('--- فرآیند به پایان رسید ---', 'warning');
            logToConsole(`خلاصه کار: ${successCount} موفق، ${failCount} ناموفق از مجموع ${productsToSync.length} محصول.`, 'info');
            
            startSyncBtn.disabled = false;
            saveSettingsBtn.disabled = false;
            syncModeSelect.disabled = false;
            return;
        }

        const product = productsToSync[currentIndex];
        const params = new URLSearchParams({
            action: 'sync_product',
            woo_id: product.woo_id,
            brand: product.brand_name || '',
            model: product.model_name || '',
            category: product.category_name || '',
            gender: product.gender || 'N/A',
            age_group: product.age_group || 'N/A',
            skip_existing: document.getElementById('skip_existing').checked ? '1' : '0'
        });

        logToConsole(`در حال پردازش محصول شماره ${product.woo_id} | ${product.brand_name || 'بدون برند'} مدل ${product.model_name || 'بدون مدل'}...`, 'info');

        fetch('seo_sync.php?' + params.toString())
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                successCount++;
                logToConsole(`محصول ${product.woo_id} موفق: ${data.message}`, 'info');
            } else {
                failCount++;
                logToConsole(`محصول ${product.woo_id} خطا: ${data.error}`, 'error');
            }
        })
        .catch(err => {
            failCount++;
            logToConsole(`محصول ${product.woo_id} خطای شبکه: ${err.message}`, 'error');
        })
        .finally(() => {
            currentIndex++;
            updateProgress();
            // Process next with a small sleep delay of 150ms to prevent browser overloading
            setTimeout(processNextProduct, 150);
        });
    }
});
</script>

<?php require_once 'includes/footer.php'; ?>
