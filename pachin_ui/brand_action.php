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

$shortName = isset($_POST['short_name']) && trim($_POST['short_name']) !== '' ? trim($_POST['short_name']) : null;
$showInTitle = isset($_POST['show_in_title']) ? ((int)$_POST['show_in_title'] ? 1 : 0) : 1;

switch ($action) {
    case 'create':
        $data = [
            'name' => trim($_POST['name'] ?? ''),
            'short_name' => $shortName,
            'code' => trim($_POST['code'] ?? ''),
            'show_in_title' => $showInTitle,
            'category_id' => (int)($_POST['category_id'] ?? 0)
        ];
        $result = call_api('POST', '/brands.php', $data);
        break;

    case 'edit':
        if ($id) {
            $data = [
                'name' => trim($_POST['name'] ?? ''),
                'short_name' => $shortName,
                'code' => trim($_POST['code'] ?? ''),
                'show_in_title' => $showInTitle,
                'category_id' => (int)($_POST['category_id'] ?? 0)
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
    $error_message = $result['body']['results'][0]['error']
        ?? ($result['body']['error']
        ?? ($result['body']['message']
        ?? ($result['error'] ?? 'خطای نامشخص.')));
    $_SESSION['message'] = "خطا در انجام عملیات: " . htmlspecialchars($error_message);
    $_SESSION['message_type'] = "danger";
}

// Redirect back to the brands list
header('Location: brands.php');
exit();
