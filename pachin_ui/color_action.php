<?php
session_start();
require_once 'api_client.php';

if (!isset($_SESSION['user_logged_in'])) {
    header('Location: login.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: colors.php');
    exit();
}

$action = $_POST['action'] ?? '';
$id = $_POST['id'] ?? null;
$result = null;

$category_ids = (isset($_POST['category_ids']) && is_array($_POST['category_ids']))
    ? array_values(array_map('intval', $_POST['category_ids']))
    : [];

switch ($action) {
    case 'create':
        $code = !empty($_POST['code']) ? (int)$_POST['code'] : 0; // 0 means auto-generate
        $data = [
            'name' => $_POST['name'],
            'code' => $code,
            'hex_code' => $_POST['hex_code'] ?? null,
            'category_ids' => $category_ids
        ];
        $result = call_api('POST', '/colors.php', $data);
        break;

    case 'edit':
        if ($id) {
            $data = [
                'name' => $_POST['name'],
                'code' => (int)$_POST['code'],
                'hex_code' => $_POST['hex_code'] ?? null,
                'category_ids' => $category_ids
            ];
            $result = call_api('PUT', '/colors.php?id=' . $id, $data);
        }
        break;

    case 'delete':
        if ($id) {
            $result = call_api('DELETE', '/colors.php?id=' . $id);
        }
        break;
}

if ($result && $result['status_code'] >= 200 && $result['status_code'] < 300) {
    $_SESSION['message'] = "عملیات با موفقیت انجام شد.";
    $_SESSION['message_type'] = "success";
} else {
    $error_message = $result['error'] ?? 'خطای نامشخص.';
    $_SESSION['message'] = "خطا در انجام عملیات: " . htmlspecialchars($error_message);
    $_SESSION['message_type'] = "danger";
}

header('Location: colors.php');
exit();
