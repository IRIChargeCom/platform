<?php
session_start();
require_once 'api_client.php';

if (!isset($_SESSION['user_logged_in'])) {
    header('Location: login.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: tags.php');
    exit();
}

$action = $_POST['action'] ?? '';
$id = $_POST['id'] ?? null;
$result = null;

// آماده‌سازی داده‌های تگ با پشتیبانی از فیلدهای جدید
function prepareTagData() {
    $data = [
        'name' => trim($_POST['name'] ?? ''),
        'tag_type' => !empty($_POST['tag_type']) ? trim($_POST['tag_type']) : null,
        'slug' => !empty($_POST['slug']) ? trim($_POST['slug']) : null,
        'sort_order' => isset($_POST['sort_order']) ? (int)$_POST['sort_order'] : 0,
        'woo_attribute_id' => !empty($_POST['woo_attribute_id']) ? (int)$_POST['woo_attribute_id'] : null
    ];
    return $data;
}

switch ($action) {
    case 'create':
        $data = prepareTagData();
        $result = call_api('POST', '/tags.php', $data);
        break;

    case 'edit':
        if ($id) {
            $data = prepareTagData();
            $result = call_api('PUT', '/tags.php?id=' . $id, $data);
        }
        break;

    case 'delete':
        if ($id) {
            $result = call_api('DELETE', '/tags.php?id=' . $id);
        }
        break;
}

if ($result && $result['status_code'] >= 200 && $result['status_code'] < 300) {
    $_SESSION['message'] = "عملیات با موفقیت انجام شد.";
    $_SESSION['message_type'] = "success";
} else {
    $error_message = $result['error'] ?? ($result['body']['error'] ?? ($result['body']['message'] ?? 'خطای نامشخص.'));
    $_SESSION['message'] = "خطا در انجام عملیات: " . htmlspecialchars($error_message);
    $_SESSION['message_type'] = "danger";
}

header('Location: tags.php');
exit();
?>