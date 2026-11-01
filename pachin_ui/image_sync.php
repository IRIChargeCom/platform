<?php
// pachin_ui/image_sync.php

// 1. Handle Ajax requests first (before header.php outputs any HTML)
if (isset($_GET['action'])) {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    
    // Access Control for AJAX
    if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'دسترسی غیرمجاز.']);
        exit();
    }

    header('Content-Type: application/json');
    $action = $_GET['action'];
    $settings_file = __DIR__ . '/../central_api/config/woo_sync_settings.json';

    // Helper function for robust downloading within AJAX context
    function download_image_robust_ajax($url) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/116.0.0.0 Safari/537.36');
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        $data = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        if ($code === 200 && !empty($data)) {
            return $data;
        }
        
        $opts = [
            "http" => [
                "method" => "GET",
                "header" => "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36\r\n"
            ],
            "ssl" => [
                "verify_peer" => false,
                "verify_peer_name" => false,
            ]
        ];
        $context = stream_context_create($opts);
        return @file_get_contents($url, false, $context);
    }

    if ($action === 'get_no_image_products') {
        try {
            define('WP_USE_THEMES', false);
            if (file_exists(__DIR__ . '/../wp-load.php')) {
                require_once __DIR__ . '/../wp-load.php';
            } else {
                throw new Exception('فایل wp-load.php یافت نشد.');
            }

            global $wpdb;
            $query = "SELECT p.ID as woo_id, p.post_title as title 
                      FROM {$wpdb->posts} p
                      WHERE p.post_type = 'product' 
                        AND p.post_status = 'publish'
                        AND NOT EXISTS (
                            SELECT 1 FROM {$wpdb->postmeta} pm 
                            WHERE pm.post_id = p.ID 
                              AND pm.meta_key = '_thumbnail_id'
                        )
                      ORDER BY p.ID DESC LIMIT 40";
            
            $wp_products = $wpdb->get_results($query, ARRAY_A);

            // Establish direct PDO connection to Central Database to bypass constant conflicts
            $pdo = new PDO("mysql:host=localhost;dbname=dafeir_server;charset=utf8mb4", "root", "");
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

            $products = [];
            foreach ($wp_products as $wp_p) {
                $woo_id = (int)$wp_p['woo_id'];
                $stmt = $pdo->prepare("SELECT b.name as brand_name, m.name as model_name, cat.name as category_name
                                      FROM products p
                                      LEFT JOIN brands b ON p.brand_id = b.id
                                      LEFT JOIN models m ON p.model_id = m.id
                                      LEFT JOIN categories cat ON p.category_id = cat.id
                                      WHERE p.woocommerce_product_id = :id LIMIT 1");
                $stmt->execute(['id' => $woo_id]);
                $central_p = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$central_p) {
                    $stmt = $pdo->prepare("SELECT b.name as brand_name, m.name as model_name, cat.name as category_name
                                          FROM product_variants pv
                                          JOIN products p ON pv.product_id = p.id
                                          LEFT JOIN brands b ON p.brand_id = b.id
                                          LEFT JOIN models m ON p.model_id = m.id
                                          LEFT JOIN categories cat ON p.category_id = cat.id
                                          WHERE pv.woocommerce_product_id = :id LIMIT 1");
                    $stmt->execute(['id' => $woo_id]);
                    $central_p = $stmt->fetch(PDO::FETCH_ASSOC);
                }

                $products[] = [
                    'woo_id' => $woo_id,
                    'title' => $wp_p['title'],
                    'brand' => $central_p['brand_name'] ?? '',
                    'model' => $central_p['model_name'] ?? '',
                    'category' => $central_p['category_name'] ?? ''
                ];
            }
            echo json_encode(['success' => true, 'products' => $products]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit();
    }

    if ($action === 'search_images') {
        $query = $_GET['q'] ?? '';
        $source = $_GET['source'] ?? 'digikala';

        if (empty($query)) {
            echo json_encode(['success' => false, 'error' => 'کلمه جستجو خالی است.']);
            exit();
        }

        $results = [];
        if ($source === 'digikala') {
            $url = "https://api.digikala.com/v1/search/?q=" . urlencode($query);
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/116.0.0.0 Safari/537.36');
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_COOKIEFILE, "");
            curl_setopt($ch, CURLOPT_TIMEOUT, 12);
            $res = curl_exec($ch);
            curl_close($ch);

            $data = json_decode($res, true);
            if (is_array($data) && isset($data['data']['products'])) {
                foreach ($data['data']['products'] as $product) {
                    if (!empty($product['images']['main']['url'][0])) {
                        $thumb = $product['images']['main']['url'][0];
                        $highres = preg_replace('/\?.*/', '', $thumb);
                        $results[] = [
                            'title' => $product['title_fa'] ?? 'تصویر دیجی‌کالا',
                            'image' => $highres,
                            'thumbnail' => $thumb
                        ];
                    }
                }
            }
        } elseif ($source === 'kafshcom') {
            $url = "https://kafshcom.com/products?search=" . urlencode($query);
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/116.0.0.0 Safari/537.36');
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 15);
            $html = curl_exec($ch);
            curl_close($ch);

            if (!empty($html)) {
                // Only parse if we actually see product link indicators to avoid generic skeleton templates
                if (strpos($html, '/product/kcp-') !== false) {
                    preg_match_all('/(https?:\/\/api\.kafshcom\.com\/images\/[^\s"\'()]+?\.(?:webp|jpg|png|jpeg))/i', $html, $matches);
                    $unique_urls = array_unique($matches[1] ?? []);
                    foreach ($unique_urls as $img_url) {
                        $results[] = [
                            'title' => 'تصویر کفش‌کام',
                            'image' => $img_url,
                            'thumbnail' => $img_url
                        ];
                    }
                }
            }
        } elseif ($source === 'basalam') {
            $url = "https://basalam.com/search?q=" . urlencode($query);
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/116.0.0.0 Safari/537.36');
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
            curl_setopt($ch, CURLOPT_TIMEOUT, 12);
            $html = curl_exec($ch);
            curl_close($ch);

            if (!empty($html)) {
                preg_match_all('/"(https:\/\/photo\.basalam\.com\/[^\s"\'()]+?\.(?:webp|jpg|png|jpeg))"/i', $html, $matches);
                $unique_urls = array_unique($matches[1] ?? []);
                foreach ($unique_urls as $img_url) {
                    if (strpos($img_url, '/avatar/') === false) {
                        $results[] = [
                            'title' => 'تصویر باسلام',
                            'image' => $img_url,
                            'thumbnail' => $img_url
                        ];
                    }
                }
            }
        } else {
            $url = "https://www.bing.com/images/search?q=" . urlencode($query);
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/116.0.0.0 Safari/537.36');
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            $html = curl_exec($ch);
            curl_close($ch);

            if (!empty($html)) {
                preg_match_all('/class="iusc"[^>]+m="([^"]+)"/i', $html, $matches);
                if (!empty($matches[1])) {
                    foreach (array_slice($matches[1], 0, 20) as $m_attr) {
                        $json_str = html_entity_decode($m_attr, ENT_QUOTES, 'UTF-8');
                        $img_data = json_decode($json_str, true);
                        if (isset($img_data['murl'])) {
                            $results[] = [
                                'title' => $img_data['desc'] ?? 'تصویر بینگ',
                                'image' => $img_data['murl'],
                                'thumbnail' => $img_data['turl'] ?? $img_data['murl']
                            ];
                        }
                    }
                }
            }
        }
        echo json_encode(['success' => true, 'images' => $results]);
        exit();
    }

    if ($action === 'apply_images') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || empty($input['woo_id'])) {
            echo json_encode(['success' => false, 'error' => 'شناسه محصول ووکامرس الزامی است.']);
            exit();
        }

        $woo_id = (int)$input['woo_id'];
        $featured_url = $input['featured_url'] ?? '';
        $gallery_urls = $input['gallery_urls'] ?? [];

        if (empty($featured_url) && empty($gallery_urls)) {
            echo json_encode(['success' => false, 'error' => 'هیچ تصویری برای ثبت انتخاب نشده است.']);
            exit();
        }

        $settings = ['sync_mode' => 'direct_db'];
        if (file_exists($settings_file)) {
            $settings = json_decode(file_get_contents($settings_file), true);
        }
        $sync_mode = $settings['sync_mode'] ?? 'direct_db';

        if ($sync_mode === 'direct_db') {
            try {
                define('WP_USE_THEMES', false);
                if (file_exists(__DIR__ . '/../wp-load.php')) {
                    require_once __DIR__ . '/../wp-load.php';
                } else {
                    throw new Exception('فایل wp-load.php یافت نشد.');
                }
                require_once ABSPATH . 'wp-admin/includes/image.php';
                require_once ABSPATH . 'wp-admin/includes/file.php';
                require_once ABSPATH . 'wp-admin/includes/media.php';

                function sideload_image_ajax($url, $post_id) {
                    $tmp = tempnam(sys_get_temp_dir(), 'woo_img');
                    $img_data = download_image_robust_ajax($url);
                    if (empty($img_data)) {
                        throw new Exception("خطا در دانلود فایل تصویر: " . $url);
                    }
                    file_put_contents($tmp, $img_data);
                    $file_array = [
                        'name' => basename(preg_replace('/\?.*/', '', $url)),
                        'tmp_name' => $tmp
                    ];
                    if (pathinfo($file_array['name'], PATHINFO_EXTENSION) === '') {
                        $file_array['name'] .= '.jpg';
                    }
                    $thumb_id = media_handle_sideload($file_array, $post_id);
                    if (is_wp_error($thumb_id)) {
                        @unlink($tmp);
                        throw new Exception($thumb_id->get_error_message());
                    }
                    return $thumb_id;
                }

                if (!empty($featured_url)) {
                    $thumb_id = sideload_image_ajax($featured_url, $woo_id);
                    set_post_thumbnail($woo_id, $thumb_id);
                }

                if (!empty($gallery_urls)) {
                    $gallery_ids = [];
                    foreach ($gallery_urls as $g_url) {
                        $gallery_ids[] = sideload_image_ajax($g_url, $woo_id);
                    }
                    $existing_gallery = get_post_meta($woo_id, '_product_image_gallery', true);
                    $existing_ids = !empty($existing_gallery) ? explode(',', $existing_gallery) : [];
                    $all_ids = array_unique(array_merge($existing_ids, $gallery_ids));
                    update_post_meta($woo_id, '_product_image_gallery', implode(',', $all_ids));
                }
                clean_post_cache($woo_id);
                echo json_encode(['success' => true, 'message' => 'تصاویر با موفقیت دانلود و به گالری و تصویر شاخص ووکامرس الصاق شدند.']);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'error' => $e->getMessage()]);
            }
        } else {
            $store_url = $settings['store_url'] ?? '';
            $ck = $settings['consumer_key'] ?? '';
            $cs = $settings['consumer_secret'] ?? '';
            if (empty($store_url) || empty($ck) || empty($cs)) {
                echo json_encode(['success' => false, 'error' => 'تنظیمات REST API ووکامرس کامل نیست.']);
                exit();
            }
            try {
                $product_url = $store_url . '/wp-json/wc/v3/products/' . $woo_id;
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $product_url);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_USERPWD, $ck . ":" . $cs);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
                $res = curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                $product = json_decode($res, true);
                $images_payload = [];
                if (!empty($featured_url)) {
                    $images_payload[] = ['src' => $featured_url];
                }
                foreach ($gallery_urls as $g_url) {
                    $images_payload[] = ['src' => $g_url];
                }
                if ($code === 200 && is_array($product) && isset($product['images'])) {
                    foreach ($product['images'] as $existing_img) {
                        $images_payload[] = ['id' => $existing_img['id']];
                    }
                }
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $product_url);
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['images' => $images_payload]));
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_USERPWD, $ck . ":" . $cs);
                curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
                $update_res = curl_exec($ch);
                $update_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                if ($update_code === 200) {
                    echo json_encode(['success' => true, 'message' => 'دستور دانلود تصاویر با موفقیت از طریق WooCommerce API صادر شد.']);
                } else {
                    $body = json_decode($update_res, true);
                    $err = $body['message'] ?? 'خطا در ارتباط با ووکامرس.';
                    echo json_encode(['success' => false, 'error' => "خطای API ووکامرس با کد $update_code: $err"]);
                }
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'error' => $e->getMessage()]);
            }
        }
        exit();
    }
}

$page_title = "تایید و همگام‌سازی تصاویر محصولات";
require_once 'includes/header.php';
require_once 'api_client.php';

// Access Control
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    echo '<div class="alert alert-danger mt-3">دسترسی غیرمجاز. این صفحه مخصوص مدیر سیستم است.</div>';
    require_once 'includes/footer.php';
    exit();
}

$settings_file = __DIR__ . '/../central_api/config/woo_sync_settings.json';
// Fetch settings for frontend variable
$sync_settings = file_exists($settings_file) ? json_decode(file_get_contents($settings_file), true) : [];
$sync_mode = $sync_settings['sync_mode'] ?? 'direct_db';
?>

<style>
    .product-item {
        cursor: pointer;
        transition: all 0.2s ease-in-out;
        border-right: 4px solid transparent;
    }
    .product-item:hover {
        background: rgba(0, 123, 255, 0.05);
    }
    .product-item.active {
        background: rgba(0, 123, 255, 0.1);
        border-right: 4px solid #007bff;
        font-weight: bold;
    }
    .image-card {
        position: relative;
        border-radius: 8px;
        overflow: hidden;
        border: 2px solid transparent;
        transition: all 0.2s;
    }
    .image-card:hover {
        box-shadow: 0 4px 15px rgba(0,0,0,0.15);
    }
    .image-card.selected-featured {
        border-color: #ffc107;
    }
    .image-card.selected-gallery {
        border-color: #28a745;
    }
    .badge-role {
        position: absolute;
        top: 8px;
        right: 8px;
        z-index: 10;
    }
</style>

<div class="row">
    <!-- Left Sidebar: Products List lacking images -->
    <div class="col-md-4">
        <div class="card mb-4" style="height: 650px; display: flex; flex-direction: column; border-radius: 12px; box-shadow: 0 8px 32px 0 rgba(0, 0, 0, 0.05);">
            <div class="card-header bg-danger text-white d-flex justify-content-between align-items-center" style="border-radius: 12px 12px 0 0;">
                <h5 class="mb-0"><i class="bi bi-image-fill"></i> محصولات بدون عکس شاخص</h5>
                <span class="badge bg-white text-danger" id="product-count">0</span>
            </div>
            
            <div class="card-body p-0" style="overflow-y: auto; flex-grow: 1;" id="products-list-container">
                <div class="text-center py-5 text-muted" id="loading-products-status">
                    <span class="spinner-border spinner-border-sm"></span> در حال دریافت لیست محصولات...
                </div>
                <div class="list-group list-group-flush" id="products-list" style="display: none;">
                    <!-- Dynamically populated -->
                </div>
            </div>
        </div>
    </div>

    <!-- Right Panel: Image Search and Select Panel -->
    <div class="col-md-8">
        <!-- Connection Settings Summary (Mini Card) -->
        <div class="card mb-3" style="border-radius: 12px; border: 1px solid rgba(0,0,0,0.1);">
            <div class="card-body py-2 px-3 d-flex justify-content-between align-items-center bg-light" style="border-radius: 12px;">
                <span class="small text-muted">
                    <i class="bi bi-link-45deg"></i> نحوه اتصال فعلی: 
                    <strong id="connection-mode-badge" class="text-primary">بررسی...</strong>
                </span>
                <a href="seo_sync.php" class="btn btn-sm btn-outline-secondary py-0" style="font-size: 11px;">تغییر تنظیمات اتصال</a>
            </div>
        </div>

        <div class="card mb-4" id="main-search-card" style="display: none; border-radius: 12px; box-shadow: 0 8px 32px 0 rgba(0, 0, 0, 0.05);">
            <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center" style="border-radius: 12px 12px 0 0;">
                <h5 class="mb-0" id="current-product-title">انتخاب محصول جهت جستجوی تصاویر</h5>
                <span class="badge bg-secondary" id="current-product-id">#</span>
            </div>
            <div class="card-body">
                <!-- Search Keywords Card -->
                <div class="row align-items-end mb-4">
                    <div class="col-md-8">
                        <label for="search-input" class="form-label font-weight-bold">کلیدواژه جستجو در منابع</label>
                        <input type="text" id="search-input" class="form-control" style="border-radius: 8px;">
                    </div>
                    <div class="col-md-4">
                        <button id="search-btn" class="btn btn-primary w-100" style="border-radius: 8px;">
                            <i class="bi bi-search"></i> جستجوی تصاویر
                        </button>
                    </div>
                </div>

                <!-- Source Selection Tabs -->
                <ul class="nav nav-pills mb-3" id="source-tabs" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active" data-source="digikala" type="button"><i class="bi bi-cart"></i> دیجی‌کالا</button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" data-source="basalam" type="button"><i class="bi bi-shop-window"></i> باسلام</button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" data-source="kafshcom" type="button"><i class="bi bi-shop"></i> کفش‌کام</button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" data-source="bing" type="button"><i class="bi bi-globe"></i> موتور بینگ (فیلترشکن)</button>
                    </li>
                </ul>

                <!-- Images Output Grid -->
                <div class="border rounded p-3 bg-light" style="min-height: 300px; max-height: 450px; overflow-y: auto;">
                    <div class="text-center py-5 text-muted" id="images-status">
                        لطفاً کلمه جستجو را بررسی کرده و روی دکمه جستجو کلیک کنید.
                    </div>
                    <div class="row row-cols-1 row-cols-md-3 g-3" id="images-grid" style="display: none;">
                        <!-- Dynamically populated image cards -->
                    </div>
                </div>
            </div>

            <div class="card-footer bg-white d-flex justify-content-between align-items-center py-3" style="border-radius: 0 0 12px 12px;">
                <div class="small text-muted" id="selected-summary">
                    هیچ تصویری انتخاب نشده است.
                </div>
                <button id="apply-btn" class="btn btn-success px-4" disabled style="border-radius: 20px;">
                    <i class="bi bi-check-circle"></i> تایید و اعمال روی سایت
                </button>
            </div>
        </div>

        <div class="card py-5 text-center text-muted" id="no-product-selected-card" style="border-radius: 12px;">
            <div class="card-body">
                <i class="bi bi-image-alt" style="font-size: 48px;"></i>
                <h5 class="mt-3">هیچ محصولی انتخاب نشده است</h5>
                <p class="small">لطفاً از ستون سمت راست، یکی از محصولات بدون عکس را انتخاب کنید تا فرآیند جستجو آغاز شود.</p>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const productsList = document.getElementById('products-list');
    const productsContainer = document.getElementById('products-list-container');
    const loadingStatus = document.getElementById('loading-products-status');
    const productCountBadge = document.getElementById('product-count');
    
    const mainSearchCard = document.getElementById('main-search-card');
    const noProductSelectedCard = document.getElementById('no-product-selected-card');
    const currentProductTitle = document.getElementById('current-product-title');
    const currentProductId = document.getElementById('current-product-id');
    const searchInput = document.getElementById('search-input');
    const searchBtn = document.getElementById('search-btn');
    
    const imagesGrid = document.getElementById('images-grid');
    const imagesStatus = document.getElementById('images-status');
    const sourceTabs = document.querySelectorAll('#source-tabs button');
    
    const applyBtn = document.getElementById('apply-btn');
    const selectedSummary = document.getElementById('selected-summary');
    const connectionBadge = document.getElementById('connection-mode-badge');

    let currentProduct = null;
    let currentSource = 'digikala';
    let selectedFeaturedUrl = null;
    let selectedGalleryUrls = [];

    // Load connection settings mode badge
    const syncMode = '<?= $sync_mode ?>';
    connectionBadge.textContent = syncMode === 'direct_db' ? 'اتصال مستقیم دیتابیس (SQL)' : 'اتصال WooCommerce REST API';

    // Fetch Products Lacking Images
    function loadNoImageProducts() {
        fetch('image_sync.php?action=get_no_image_products')
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    if (data.products.length > 0) {
                        const products = data.products;
                        productCountBadge.textContent = products.length;
                        loadingStatus.style.display = 'none';
                        productsList.style.display = 'block';
                        productsList.innerHTML = '';

                        products.forEach(p => {
                            const item = document.createElement('a');
                            item.className = 'list-group-item list-group-item-action product-item p-3';
                            item.href = '#';
                            item.innerHTML = `
                                <div class="d-flex justify-content-between mb-1">
                                    <span class="font-weight-bold text-dark">${p.title}</span>
                                    <span class="badge bg-secondary">#${p.woo_id}</span>
                                </div>
                                <div class="small text-muted">
                                    ${p.category ? `<span class="badge bg-light text-dark">${p.category}</span>` : ''}
                                    ${p.brand ? `<span class="badge bg-light text-dark">${p.brand}</span>` : ''}
                                    ${p.model ? `<span class="badge bg-light text-dark">مدل ${p.model}</span>` : ''}
                                </div>
                            `;
                            
                            item.addEventListener('click', function(e) {
                                e.preventDefault();
                                document.querySelectorAll('.product-item').forEach(el => el.classList.remove('active'));
                                item.classList.add('active');
                                selectProduct(p);
                            });
                            
                            productsList.appendChild(item);
                        });
                    } else {
                        loadingStatus.innerHTML = '<i class="bi bi-check-circle text-success" style="font-size: 24px;"></i><br>تمامی محصولات دارای تصویر شاخص هستند!';
                    }
                } else {
                    loadingStatus.innerHTML = '<div class="alert alert-danger p-2 small">خطا در بارگذاری محصولات: ' + data.error + '</div>';
                }
            })
            .catch(err => {
                loadingStatus.innerHTML = 'خطا در بارگذاری لیست محصولات: ' + err.message;
            });
    }

    loadNoImageProducts();

    // Select Product
    function selectProduct(p) {
        currentProduct = p;
        noProductSelectedCard.style.display = 'none';
        mainSearchCard.style.display = 'block';
        currentProductTitle.textContent = p.title;
        currentProductId.textContent = '#' + p.woo_id;
        
        // Auto-construct query (clean up category names to avoid search query failure)
        const queryParts = [];
        let cat = p.category || '';
        if (cat === 'دمپایی و صندل') {
            cat = 'دمپایی';
        } else if (cat === 'شال و روسری') {
            cat = 'شال';
        }
        if (cat) queryParts.push(cat);
        if (p.brand) queryParts.push(p.brand);
        if (p.model) queryParts.push(p.model);
        
        searchInput.value = queryParts.join(' ');
        
        // Reset selections
        selectedFeaturedUrl = null;
        selectedGalleryUrls = [];
        updateSelectionUI();

        // Auto trigger search
        triggerSearch();
    }

    // Source Selection Tabs
    sourceTabs.forEach(tab => {
        tab.addEventListener('click', function() {
            sourceTabs.forEach(t => t.classList.remove('active'));
            this.classList.add('active');
            currentSource = this.dataset.source;
            triggerSearch();
        });
    });

    searchBtn.addEventListener('click', triggerSearch);

    // Search Images
    function triggerSearch() {
        if (!currentProduct) return;
        const query = searchInput.value.trim();
        if (query === '') return;

        imagesGrid.style.display = 'none';
        imagesStatus.style.display = 'block';
        imagesStatus.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال جستجوی تصاویر در منبع...';

        fetch(`image_sync.php?action=search_images&source=${currentSource}&q=${encodeURIComponent(query)}`)
            .then(res => res.json())
            .then(data => {
                if (data.success && data.images.length > 0) {
                    imagesStatus.style.display = 'none';
                    imagesGrid.style.display = 'flex';
                    imagesGrid.innerHTML = '';

                    data.images.forEach((img, index) => {
                        const col = document.createElement('div');
                        col.className = 'col';
                        col.innerHTML = `
                            <div class="card image-card h-100" id="img-card-${index}" data-highres="${img.image}">
                                <div class="badge-role" id="badge-role-${index}"></div>
                                <img src="${img.thumbnail}" class="card-img-top p-1" style="height: 150px; object-fit: contain; cursor: pointer;">
                                <div class="card-body p-2 text-center bg-light">
                                    <div class="btn-group btn-group-sm w-100">
                                        <button class="btn btn-outline-warning btn-set-featured" data-index="${index}">اصلی</button>
                                        <button class="btn btn-outline-success btn-set-gallery" data-index="${index}">آلبوم</button>
                                    </div>
                                </div>
                            </div>
                        `;

                        // Featured click handler
                        col.querySelector('.btn-set-featured').addEventListener('click', function() {
                            if (selectedFeaturedUrl === img.image) {
                                selectedFeaturedUrl = null;
                            } else {
                                selectedFeaturedUrl = img.image;
                                // Remove from gallery if it was there
                                selectedGalleryUrls = selectedGalleryUrls.filter(url => url !== img.image);
                            }
                            updateSelectionUI();
                        });

                        // Gallery click handler
                        col.querySelector('.btn-set-gallery').addEventListener('click', function() {
                            if (selectedGalleryUrls.includes(img.image)) {
                                selectedGalleryUrls = selectedGalleryUrls.filter(url => url !== img.image);
                            } else {
                                selectedGalleryUrls.push(img.image);
                                // Remove from featured if it was there
                                if (selectedFeaturedUrl === img.image) {
                                    selectedFeaturedUrl = null;
                                }
                            }
                            updateSelectionUI();
                        });

                        // Image preview double click
                        col.querySelector('img').addEventListener('dblclick', function() {
                            window.open(img.image, '_blank');
                        });

                        imagesGrid.appendChild(col);
                    });
                    
                    updateSelectionUI();
                } else {
                    imagesStatus.innerHTML = '<i class="bi bi-info-circle text-warning"></i> تصویری یافت نشد. کلمه جستجو را ویرایش کنید.';
                }
            })
            .catch(err => {
                imagesStatus.innerHTML = 'خطا در دریافت اطلاعات تصاویر: ' + err.message;
            });
    }

    // Update Selection Visuals
    function updateSelectionUI() {
        // Redraw summary
        const galleryCount = selectedGalleryUrls.length;
        const hasFeatured = selectedFeaturedUrl !== null;

        if (hasFeatured && galleryCount > 0) {
            selectedSummary.innerHTML = `تصویر اصلی: <span class="text-warning font-weight-bold">انتخاب شده</span> | تصاویر گالری: <span class="text-success font-weight-bold">${galleryCount} عدد</span>`;
            applyBtn.disabled = false;
        } else if (hasFeatured) {
            selectedSummary.innerHTML = `تصویر اصلی: <span class="text-warning font-weight-bold">انتخاب شده</span> | گالری: انتخاب نشده`;
            applyBtn.disabled = false;
        } else if (galleryCount > 0) {
            selectedSummary.innerHTML = `تصویر اصلی: انتخاب نشده | تصاویر گالری: <span class="text-success font-weight-bold">${galleryCount} عدد</span>`;
            applyBtn.disabled = false;
        } else {
            selectedSummary.innerHTML = `هیچ تصویری انتخاب نشده است.`;
            applyBtn.disabled = true;
        }

        // Apply visual borders and classes to the grid cards
        const cards = document.querySelectorAll('.image-card');
        cards.forEach(card => {
            const highres = card.dataset.highres;
            const badge = card.querySelector('.badge-role');
            
            // Reset styles
            card.classList.remove('selected-featured', 'selected-gallery');
            badge.innerHTML = '';
            
            if (selectedFeaturedUrl === highres) {
                card.classList.add('selected-featured');
                badge.innerHTML = '<span class="badge bg-warning text-dark">اصلی</span>';
            } else if (selectedGalleryUrls.includes(highres)) {
                card.classList.add('selected-gallery');
                badge.innerHTML = '<span class="badge bg-success">آلبوم</span>';
            }
        });
    }

    // Apply & Save Selected Images
    applyBtn.addEventListener('click', function() {
        if (!currentProduct) return;

        applyBtn.disabled = true;
        applyBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال دانلود و ثبت...';

        const payload = {
            woo_id: currentProduct.woo_id,
            featured_url: selectedFeaturedUrl,
            gallery_urls: selectedGalleryUrls
        };

        fetch('image_sync.php?action=apply_images', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                showToast(data.message, 'success');
                // Reload list to remove updated product
                loadNoImageProducts();
                // Reset panel
                mainSearchCard.style.display = 'none';
                noProductSelectedCard.style.display = 'block';
                currentProduct = null;
            } else {
                showToast('خطا در ثبت تصاویر: ' + data.error, 'error');
                applyBtn.disabled = false;
                applyBtn.innerHTML = '<i class="bi bi-check-circle"></i> تایید و اعمال روی سایت';
            }
        })
        .catch(err => {
            showToast('خطای شبکه: ' + err.message, 'error');
            applyBtn.disabled = false;
            applyBtn.innerHTML = '<i class="bi bi-check-circle"></i> تایید و اعمال روی سایت';
        });
    });
});
</script>

<?php require_once 'includes/footer.php'; ?>
