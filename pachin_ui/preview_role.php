<?php
// pachin_ui/preview_role.php
// Admin-only endpoint to enter or exit "مشاهده با چشم گروه..." (Preview As Role) mode.

session_start();
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/api_client.php';

if (empty($_SESSION['user_logged_in']) || empty($_SESSION['api_session_token'])) {
    header('Location: login.php');
    exit();
}

$actualRole = $_SESSION['actual_user_role'] ?? ($_SESSION['user_role'] ?? '');
if ($actualRole !== 'admin') {
    http_response_code(403);
    die('فقط مدیر کل مجاز به استفاده از حالت مشاهده با چشم گروه است.');
}

$roleId = isset($_REQUEST['role_id']) ? (int) $_REQUEST['role_id'] : 0;
if ($roleId <= 0) {
    unset($_SESSION['preview_role_id'], $_SESSION['is_preview_mode'], $_SESSION['effective_role_name']);
} else {
    $_SESSION['preview_role_id'] = $roleId;
    $_SESSION['is_preview_mode'] = true;
}

$redirect = trim((string) ($_REQUEST['redirect'] ?? ($_SERVER['HTTP_REFERER'] ?? 'online_ops_hub.php')));
$basename = basename(parse_url($redirect, PHP_URL_PATH) ?: 'online_ops_hub.php');
if ($basename === '' || $basename === 'preview_role.php' || !preg_match('/^[A-Za-z0-9_.-]+\.php$/', $basename)) {
    $basename = 'online_ops_hub.php';
}

// If the target page isn't accessible in the previewed role, redirect cleanly to online_ops_hub.php or index.php
header('Location: ' . $basename);
exit();
