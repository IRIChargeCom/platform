<?php
session_start();
require_once 'api_client.php';

if (!isset($_SESSION['user_logged_in'])) {
    header('Location: login.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: warehouses.php');
    exit();
}

$action = $_POST['action'] ?? '';
$id = $_POST['id'] ?? null;
$result = null;

// مقدار چک‌باکس را به درستی مدیریت کن
$is_linked = isset($_POST['is_linked_to_accounting']) ? true : false;

switch ($action) {
    case 'create':
        $data = ['name' => $_POST['name'], 'is_linked_to_accounting' => $is_linked];
        $result = call_api('POST', '/warehouses.php', $data);
        break;

    case 'edit':
        if ($id) {
            $data = ['name' => $_POST['name'], 'is_linked_to_accounting' => $is_linked];
            $result = call_api('PUT', '/warehouses.php?id=' . $id, $data);
        }
        break;

    case 'delete':
        if ($id) {
            $result = call_api('DELETE', '/warehouses.php?id=' . $id);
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

header('Location: warehouses.php');
exit();
?>