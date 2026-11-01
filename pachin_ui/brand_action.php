<?php
session_start();
require_once 'api_client.php';

if (!isset($_SESSION['user_logged_in'])) {
    header('Location: login.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: brands.php');
    exit();
}

$action = $_POST['action'] ?? '';
$id = $_POST['id'] ?? null;
$result = null;

switch ($action) {
    case 'create':
        $data = [
            'name' => $_POST['name'],
            'code' => $_POST['code'],
            'category_id' => (int)$_POST['category_id']
        ];
        $result = call_api('POST', '/brands.php', $data);
        break;

    case 'edit':
        if ($id) {
            $data = [
                'name' => $_POST['name'],
                'code' => $_POST['code'],
                'category_id' => (int)$_POST['category_id']
            ];
            $result = call_api('PUT', '/brands.php?id=' . $id, $data);
        }
        break;

    case 'delete':
        if ($id) {
            $result = call_api('DELETE', '/brands.php?id=' . $id);
        }
        break;
}

// Store result message in session to display on the next page
if ($result && $result['status_code'] >= 200 && $result['status_code'] < 300) {
    $_SESSION['message'] = "عملیات با موفقیت انجام شد.";
    $_SESSION['message_type'] = "success";
} else {
    $error_message = $result['error'] ?? 'خطای نامشخص.';
    $_SESSION['message'] = "خطا در انجام عملیات: " . htmlspecialchars($error_message);
    $_SESSION['message_type'] = "danger";
}

// Redirect back to the brands list
header('Location: brands.php');
exit();