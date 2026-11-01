<?php
// api_variant_parent_info.php
header('Content-Type: application/json; charset=utf-8');
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

session_start();
require_once 'api_client.php';

if (!isset($_SESSION['user_logged_in'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'لطفا ابتدا وارد شوید.']);
    exit();
}

$model_id = $_GET['model_id'] ?? null;

if (!$model_id) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'شناسه مدل مشخص نشده است.']);
    exit();
}

try {
    $variants_response = api_get('/variants.php', [
        'model_id' => $model_id,
        'limit' => 500
    ]);

    $variants = [];
    if (isset($variants_response['data']) && is_array($variants_response['data'])) {
        $variants = $variants_response['data'];
    } elseif (is_array($variants_response)) {
        $variants = $variants_response;
    }

    if (empty($variants)) {
        echo json_encode([
            'success' => true,
            'has_parent' => false,
            'message' => 'این مدل هنوز هیچ محصول ثبتی ندارد.'
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    usort($variants, function($a, $b) {
        $idA = $a['id'] ?? $a['sku'] ?? 0;
        $idB = $b['id'] ?? $b['sku'] ?? 0;
        return $idB <=> $idA;
    });

    $latest = $variants[0];

    $used_color_ids = [];
    $existing_combinations = [];
    $existing_sizes = [];

    foreach ($variants as $v) {
        if (!empty($v['color_id'])) {
            $used_color_ids[] = (string)$v['color_id'];
        }
        $c_id = (string)($v['color_id'] ?? '');
        $sz = trim((string)($v['size'] ?? ''));
        if ($sz !== '') {
            $existing_sizes[] = $sz;
        }
        if ($c_id !== '' && $sz !== '') {
            $existing_combinations[$c_id . '_' . mb_strtolower($sz)] = true;
        }
    }
    $used_color_ids = array_values(array_unique($used_color_ids));
    
    // Unique and natural sort sizes (e.g., 38, 39, 40, 41, ...)
    $existing_sizes = array_values(array_unique($existing_sizes));
    natsort($existing_sizes);
    $existing_sizes = array_values($existing_sizes);

    $tag_ids = [];
    $sku = $latest['sku'] ?? null;
    if ($sku) {
        try {
            $current_tags = api_get('/taggables.php', [
                'taggable_type' => 'variant',
                'taggable_id' => $sku
            ]);
            if (is_array($current_tags)) {
                $tag_ids = array_map('strval', array_column($current_tags, 'id'));
            }
        } catch (Exception $tagEx) {
            // Ignore tag fetch error and continue
        }
    }

    $response_data = [
        'success' => true,
        'has_parent' => true,
        'parent_sku' => $latest['sku'] ?? '',
        'parent_full_name' => $latest['full_name'] ?? '',
        'category_id' => (string)($latest['category_id'] ?? ''),
        'purchase_price' => (float)($latest['purchase_price'] ?? 0),
        'base_selling_price' => (float)($latest['base_selling_price'] ?? 0),
        'sales_type' => $latest['sales_type'] ?? 'RETAIL',
        'pack_size' => (int)($latest['pack_size'] ?? 1),
        'gender' => $latest['gender'] ?? '',
        'age_group' => $latest['age_group'] ?? '',
        'default_accounting_warehouse_id' => (string)($latest['default_accounting_warehouse_id'] ?? ''),
        'secondary_accounting_warehouse_id' => (string)($latest['secondary_accounting_warehouse_id'] ?? ''),
        'tag_ids' => $tag_ids,
        'used_color_ids' => $used_color_ids,
        'existing_combinations' => $existing_combinations,
        'existing_sizes' => $existing_sizes,
        'sizes_string' => implode(',', $existing_sizes),
        'latest_size' => (string)($latest['size'] ?? ''),
        'variants_count' => count($variants)
    ];

    echo json_encode($response_data, JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'خطا در دریافت اطلاعات والد: ' . $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
}
