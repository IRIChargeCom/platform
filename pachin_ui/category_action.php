<?php
session_start();
require_once 'api_client.php';

if (!isset($_SESSION['user_logged_in'])) {
    header('Location: login.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: categories.php');
    exit();
}

$action = $_POST['action'] ?? '';
$id = $_POST['id'] ?? null;
$result = null;

// آماده‌سازی داده‌های دسته‌بندی
function prepareCategoryData() {
    $tagIds = [];
    if (!empty($_POST['tag_ids']) && is_array($_POST['tag_ids'])) {
        $tagIds = array_map('intval', $_POST['tag_ids']);
    }

    $parentId = !empty($_POST['parent_id']) && (int)$_POST['parent_id'] > 0 ? (int)$_POST['parent_id'] : null;

    $data = [
        'name' => trim($_POST['name'] ?? ''),
        'title_prefix' => isset($_POST['title_prefix']) && trim($_POST['title_prefix']) !== '' ? trim($_POST['title_prefix']) : null,
        'short_prefix' => isset($_POST['short_prefix']) && trim($_POST['short_prefix']) !== '' ? trim($_POST['short_prefix']) : null,
        'parent_id' => $parentId,
        'slug' => !empty($_POST['slug']) ? trim($_POST['slug']) : null,
        'sort_order' => isset($_POST['sort_order']) ? (int)$_POST['sort_order'] : 0,
        'is_active' => isset($_POST['is_active']) ? (int)$_POST['is_active'] : 1,
        'meta_title' => !empty($_POST['meta_title']) ? trim($_POST['meta_title']) : null,
        'meta_description' => !empty($_POST['meta_description']) ? trim($_POST['meta_description']) : null,
        'category_description' => !empty($_POST['category_description']) ? trim($_POST['category_description']) : null,
        'seo_noindex' => isset($_POST['seo_noindex']) ? (int)$_POST['seo_noindex'] : 0,
        'tag_ids' => $tagIds,
        'sku_format_rule' => $_POST['sku_format_rule'] ?? null,
        'shipping_matrix' => $_POST['shipping_matrix'] ?? null,
        'form_schema' => (isset($_POST['form_schema']) && trim((string)$_POST['form_schema']) !== '') ? trim((string)$_POST['form_schema']) : null
    ];
    return $data;
}

switch ($action) {
    case 'create':
        $data = prepareCategoryData();
        $result = call_api('POST', '/categories.php', $data);
        break;

    case 'edit':
        if ($id) {
            $data = prepareCategoryData();
            $result = call_api('PUT', '/categories.php?id=' . $id, $data);
        }
        break;

    case 'delete':
        if ($id) {
            $result = call_api('DELETE', '/categories.php?id=' . $id);
        }
        break;

    case 'move_products':
        $fromCat = (int)($_POST['from_category_id'] ?? 0);
        $toCat = (int)($_POST['to_category_id'] ?? 0);
        $rawProductIds = trim($_POST['product_ids'] ?? '');

        $productIds = [];
        if (!empty($rawProductIds)) {
            // جداسازی بر اساس کاما، فاصله یا خط جدید
            $parts = preg_split('/[\s,]+/', $rawProductIds);
            foreach ($parts as $p) {
                $pid = (int)trim($p);
                if ($pid > 0) $productIds[] = $pid;
            }
        }

        $payload = [
            'from_category_id' => $fromCat,
            'to_category_id' => $toCat
        ];
        if (!empty($productIds)) {
            $payload['product_ids'] = $productIds;
        }

        $result = call_api('POST', '/categories.php?action=move_products', $payload);
        break;

    case 'change_parent':
        $catId = (int)($_POST['category_id'] ?? 0);
        $newParent = !empty($_POST['new_parent_id']) && (int)$_POST['new_parent_id'] > 0 ? (int)$_POST['new_parent_id'] : null;
        $result = call_api('POST', '/categories.php?action=change_parent', [
            'category_id' => $catId,
            'new_parent_id' => $newParent
        ]);
        break;
}

if ($result && $result['status_code'] >= 200 && $result['status_code'] < 300) {
    $successMsg = "عملیات با موفقیت انجام شد.";
    if (isset($result['body']['message'])) {
        $successMsg = $result['body']['message'];
    }
    $_SESSION['message'] = $successMsg;
    $_SESSION['message_type'] = "success";
} else {
    $error_message = $result['error'] ?? ($result['body']['error'] ?? ($result['body']['message'] ?? 'خطای نامشخص.'));
    $_SESSION['message'] = "خطا در انجام عملیات: " . htmlspecialchars($error_message);
    $_SESSION['message_type'] = "danger";
}

header('Location: categories.php');
exit();
?>