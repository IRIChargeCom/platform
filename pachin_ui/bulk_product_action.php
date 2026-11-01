<?php
session_start();
require_once 'api_client.php';

if (!isset($_SESSION['user_logged_in'])) {
    header('Location: login.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: bulk_products.php');
    exit();
}

$action = $_POST['action'] ?? '';
$result = null;

if ($action === 'delete') {
    $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
    if ($id) {
        try {
            call_api('DELETE', '/bulk_products.php?id=' . $id);
            $result = ['ok' => true];
        } catch (Exception $e) {
            $result = ['ok' => false, 'error' => $e->getMessage()];
        }
    }
    if ($result && !empty($result['ok'])) {
        $_SESSION['message'] = "محصول عمده حذف شد.";
        $_SESSION['message_type'] = "success";
    } else {
        $_SESSION['message'] = "خطا: " . ($result['error'] ?? 'ناموفق');
        $_SESSION['message_type'] = "danger";
    }
    header('Location: bulk_products.php');
    exit();
}

$data = [
    'name' => trim($_POST['name'] ?? ''),
    'sku' => trim($_POST['sku'] ?? ''),
    'product_id' => isset($_POST['product_id']) && $_POST['product_id'] !== '' ? (int)$_POST['product_id'] : null,
    'category_id' => isset($_POST['category_id']) && $_POST['category_id'] !== '' ? (int)$_POST['category_id'] : null,
    'brand_id' => isset($_POST['brand_id']) && $_POST['brand_id'] !== '' ? (int)$_POST['brand_id'] : null,
    'wholesale_selling_price' => isset($_POST['wholesale_selling_price']) && $_POST['wholesale_selling_price'] !== '' ? (float)$_POST['wholesale_selling_price'] : null,
    'purchase_price' => isset($_POST['purchase_price']) && $_POST['purchase_price'] !== '' ? (float)$_POST['purchase_price'] : null,
    'allow_single_sale' => !empty($_POST['allow_single_sale']),
    'single_price_type' => in_array($_POST['single_price_type'] ?? '', ['percent', 'fixed'], true) ? $_POST['single_price_type'] : null,
    'single_price_value' => isset($_POST['single_price_value']) && $_POST['single_price_value'] !== '' ? (float)$_POST['single_price_value'] : null,
    'description' => trim($_POST['description'] ?? ''),
];

if ($action === 'edit' && !empty($_POST['id'])) {
    $data['id'] = (int)$_POST['id'];
}

try {
    $resp = call_api('POST', '/bulk_products.php', $data);
    if (is_array($resp) && isset($resp['body']) && !empty($resp['body']['success'])) {
        $_SESSION['message'] = "ذخیره شد.";
        $_SESSION['message_type'] = "success";
        header('Location: bulk_products.php');
        exit();
    }
    // Extract error from body or generic
    $err = $resp['body']['error'] ?? $resp['body']['message'] ?? 'خطای نامشخص (وضعیت: ' . ($resp['status_code'] ?? 'N/A') . ')';
    throw new Exception($err);
} catch (Exception $e) {
    $_SESSION['message'] = "خطا: " . $e->getMessage();
    $_SESSION['message_type'] = "danger";
    if ($action === 'edit' && !empty($_POST['id'])) {
        header('Location: bulk_product_form.php?action=edit&id=' . (int)$_POST['id']);
    } else {
        header('Location: bulk_product_form.php?action=create');
    }
    exit();
}
