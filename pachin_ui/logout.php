<?php
session_start();
require_once 'config.php';

if (!empty($_SESSION['api_session_token'])) {
    $apiBase = defined('INTERNAL_API_BASE') ? INTERNAL_API_BASE : API_BASE_URL;
    $ch = curl_init($apiBase . '/users.php');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'action' => 'logout',
        'token' => $_SESSION['api_session_token'],
    ]));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 2);
    @curl_exec($ch);
    @curl_close($ch);
}

session_unset();
session_destroy();

$redirect = 'login.php';
if (!empty($_GET['policy_msg'])) {
    $redirect .= '?policy_msg=' . urlencode((string) $_GET['policy_msg']);
}
header('Location: ' . $redirect);
exit();
