<?php
session_start();

if (empty($_SESSION['user_id']) && empty($_SESSION['username'])) {
    header('Location: login.php');
    exit();
}

$enable = isset($_POST['enable']) ? ($_POST['enable'] === '1') : (empty($_SESSION['oms_sandbox_mode']));
$_SESSION['oms_sandbox_mode'] = $enable;

$redirect = trim((string) ($_POST['redirect'] ?? ($_SERVER['HTTP_REFERER'] ?? 'online_ops_hub.php')));
// Restrict redirect to local relative pachin_ui pages
$basename = basename(parse_url($redirect, PHP_URL_PATH) ?: 'online_ops_hub.php');
if (!in_array($basename, ['online_ops_hub.php', 'berelian_settlement.php'], true)) {
    $basename = 'online_ops_hub.php';
}

header('Location: ' . $basename);
exit();
