<?php
// pachin_ui/trusted_device_cookie.php
// Server-side helper for Admin to approve THIS browser as a Trusted Device
// by setting an HttpOnly, SameSite=Lax cookie whose SHA-256 hash lives in trusted_devices.

session_start();
header('Content-Type: application/json; charset=UTF-8');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/api_client.php';

if (empty($_SESSION['user_logged_in']) || empty($_SESSION['api_session_token'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'نیاز به ورود مجدد است.'], JSON_UNESCAPED_UNICODE);
    exit();
}

$actualRole = $_SESSION['actual_user_role'] ?? ($_SESSION['user_role'] ?? '');
if ($actualRole !== 'admin') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'فقط مدیر کل مجاز به تایید دستگاه است.'], JSON_UNESCAPED_UNICODE);
    exit();
}

$input = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
$roleId = isset($input['role_id']) && (int) $input['role_id'] > 0 ? (int) $input['role_id'] : null;
$userId = isset($input['user_id']) && (int) $input['user_id'] > 0 ? (int) $input['user_id'] : null;
$label = trim((string) ($input['device_label'] ?? 'دستگاه فروشگاه تاییدشده'));

try {
    $res = api_post('/rbac_policies.php?action=approve_device', [
        'role_id' => $roleId,
        'user_id' => $userId,
        'device_label' => $label,
    ]);

    $rawToken = $res['raw_token'] ?? '';
    if ($rawToken !== '') {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? 80) == 443)
            || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');

        setcookie('pachin_trusted_device', $rawToken, [
            'expires' => time() + (86400 * 365 * 2),
            'path' => '/',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    unset($res['raw_token']);
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
