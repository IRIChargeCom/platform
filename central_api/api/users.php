<?php
// central_api/api/users.php
ob_start();
require_once __DIR__ . '/cors.php';
header('Content-Type: application/json; charset=UTF-8');

if (!function_exists('sendJsonResponse')) {
    function sendJsonResponse($data, $statusCode = 200) {
        while (ob_get_level()) {
            ob_end_clean();
        }
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit();
    }
}

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../includes/RbacContext.php';
require_once __DIR__ . '/../services/ActivityLogger.php';

$logger = new ActivityLogger();

$method = $_SERVER['REQUEST_METHOD'];
$input = json_decode((string) file_get_contents('php://input'), true) ?: [];

$database = new Database();
$db = $database->getConnection();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$realIp = RbacContext::extractRealClientIp();

// --- LOGIN ACTION (Publicly accessible with correct credentials) ---
if ($method === 'POST' && isset($input['action']) && $input['action'] === 'login') {
    $username = trim((string) ($input['username'] ?? ''));
    $password = (string) ($input['password'] ?? '');
    $deviceInfo = substr((string) ($input['device_info'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? 'Assistant Pachin App')), 0, 250);

    if ($username === '' || $password === '') {
        sendJsonResponse(['success' => false, 'error' => 'نام کاربری و رمز عبور الزامی است.'], 400);
    }

    // Rate Limiting: Check failed attempts in last 15 minutes
    try {
        $stmtRate = $db->prepare("SELECT COUNT(*) FROM login_attempts WHERE (ip_address = :ip OR username = :username) AND attempt_time > DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
        $stmtRate->execute([':ip' => $realIp, ':username' => $username]);
        if ((int) $stmtRate->fetchColumn() >= 5) {
            sendJsonResponse(['success' => false, 'error' => 'تعداد تلاش‌های ناموفق بیش از حد مجاز است. لطفاً ۱۵ دقیقه صبر کنید.'], 429);
        }
    } catch (Exception $e) {
        error_log("Rate limit check error: " . $e->getMessage());
    }

    // Never trust client-submitted $input['client_ip']; always use server-extracted $realIp
    $query = "SELECT u.id, u.username, u.password_hash, u.full_name, u.is_local_only,
                     u.access_policy_override, u.require_trusted_device_override, u.role_id,
                     r.id AS r_id, r.name AS role_name, r.slug AS role_slug,
                     r.permissions, r.field_permissions, r.allowed_categories,
                     r.allowed_location_codes, r.access_policy, r.allowed_store_code,
                     r.allowed_static_ips, r.require_trusted_device,
                     r.work_hours_enabled, r.work_hours_start, r.work_hours_end
              FROM users u
              LEFT JOIN roles r ON u.role_id = r.id
              WHERE u.username = :username
              LIMIT 1";

    $stmt = $db->prepare($query);
    $stmt->bindParam(':username', $username);
    $stmt->execute();
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user && password_verify($password, $user['password_hash'])) {
        $roleRow = [
            'id' => $user['r_id'] !== null ? (int) $user['r_id'] : null,
            'name' => $user['role_name'] ?? '',
            'slug' => $user['role_slug'] ?? '',
            'access_policy' => $user['access_policy'] ?? 'ONLINE',
            'allowed_store_code' => $user['allowed_store_code'] ?? null,
            'allowed_static_ips' => $user['allowed_static_ips'] ?? null,
            'require_trusted_device' => (int) ($user['require_trusted_device'] ?? 0),
            'work_hours_enabled' => (int) ($user['work_hours_enabled'] ?? 0),
            'work_hours_start' => $user['work_hours_start'] ?? null,
            'work_hours_end' => $user['work_hours_end'] ?? null,
        ];
        $userRow = [
            'id' => (int) $user['id'],
            'username' => $user['username'],
            'is_local_only' => (int) ($user['is_local_only'] ?? 0),
            'access_policy_override' => $user['access_policy_override'] ?? 'INHERIT',
            'require_trusted_device_override' => $user['require_trusted_device_override'],
        ];

        $trustedDeviceToken = $_COOKIE[RbacContext::TRUSTED_DEVICE_COOKIE]
            ?? ($_SERVER['HTTP_X_TRUSTED_DEVICE_TOKEN'] ?? null);

        try {
            RbacContext::enforceSessionPolicy($db, $userRow, $roleRow, $realIp, $trustedDeviceToken, null);
        } catch (OmsDomainException $e) {
            $logger->log('login_blocked_policy', $e->getMessage() . " (IP: {$realIp})", $user['username'], $user['id']);
            sendJsonResponse([
                'success' => false,
                'error_code' => $e->getErrorCode(),
                'error' => $e->getMessage(),
            ], $e->getHttpStatus());
        }

        // Clear failed attempts
        try {
            $stmtClear = $db->prepare("DELETE FROM login_attempts WHERE ip_address = :ip OR username = :username");
            $stmtClear->execute([':ip' => $realIp, ':username' => $username]);
        } catch (Exception $e) {
            error_log("Clear login attempts error: " . $e->getMessage());
        }

        $sessionToken = bin2hex(random_bytes(32));
        try {
            $stmtSess = $db->prepare("INSERT INTO user_sessions (user_id, token, device_info) VALUES (:user_id, :token, :device_info)");
            $stmtSess->execute([
                ':user_id' => $user['id'],
                ':token' => $sessionToken,
                ':device_info' => $deviceInfo,
            ]);
        } catch (Exception $e) {
            error_log("Session insert error: " . $e->getMessage());
        }

        $logger->log('login', "ورود موفق (IP: {$realIp})", $user['username'], $user['id']);

        sendJsonResponse([
            'success' => true,
            'token' => $sessionToken,
            'user' => [
                'id' => (int) $user['id'],
                'username' => $user['username'],
                'full_name' => $user['full_name'],
                'role' => $user['role_slug'],
                'role_id' => $user['role_id'] !== null ? (int) $user['role_id'] : null,
                'role_name' => $user['role_name'] ?? '',
                'permissions' => $user['permissions'],
                'field_permissions' => RbacContext::decodeFieldPermissions($user['field_permissions'] ?? null),
                'allowed_location_codes' => RbacContext::decodeAllowedLocationCodes($user['allowed_location_codes'] ?? null),
                'allowed_categories' => $user['allowed_categories'],
            ],
        ], 200);
    } else {
        try {
            $stmtRecord = $db->prepare("INSERT INTO login_attempts (ip_address, username) VALUES (:ip, :username)");
            $stmtRecord->execute([':ip' => $realIp, ':username' => $username]);
        } catch (Exception $e) {
            error_log("Record failed attempt error: " . $e->getMessage());
        }

        $logger->log('login_failed', "تلاش ناموفق برای کاربر: {$username} (IP: {$realIp})");
        sendJsonResponse(['success' => false, 'error' => 'نام کاربری یا رمز عبور اشتباه است.'], 401);
    }
}

// --- VERIFY SESSION ACTION (Enforces Real-Time Policy & Returns Fresh Permissions + Optional Admin Preview) ---
if ($method === 'POST' && isset($input['action']) && $input['action'] === 'verify_session') {
    $token = trim((string) ($input['token'] ?? ''));
    if ($token === '') {
        $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/Bearer\s+(\S+)/i', $authHeader, $matches)) {
            $token = $matches[1];
        }
    }
    if ($token === '') {
        sendJsonResponse(['success' => false, 'valid' => false, 'error' => 'توکن الزامی است.'], 400);
    }

    $trustedDeviceToken = $_COOKIE[RbacContext::TRUSTED_DEVICE_COOKIE]
        ?? ($_SERVER['HTTP_X_TRUSTED_DEVICE_TOKEN'] ?? null);

    $previewRoleId = null;
    if (isset($input['preview_role_id']) && (int) $input['preview_role_id'] > 0) {
        $previewRoleId = (int) $input['preview_role_id'];
    } elseif (!empty($_SERVER['HTTP_X_PREVIEW_ROLE_ID']) && ctype_digit((string) $_SERVER['HTTP_X_PREVIEW_ROLE_ID'])) {
        $previewRoleId = (int) $_SERVER['HTTP_X_PREVIEW_ROLE_ID'];
    }

    try {
        $ctx = RbacContext::resolveFromSessionToken($db, $token, $realIp, $trustedDeviceToken, $previewRoleId, true);
        $u = $ctx->getUser();
        $effRole = $ctx->getEffectiveRole();

        sendJsonResponse([
            'success' => true,
            'valid' => true,
            'is_preview_mode' => $ctx->isPreviewMode(),
            'preview_role_id' => $ctx->getPreviewRoleId(),
            'is_true_super_admin' => $ctx->isTrueSuperAdmin(),
            'client_ip' => $ctx->getClientIp(),
            'user' => [
                'id' => (int) ($u['id'] ?? 0),
                'username' => $u['username'] ?? '',
                'full_name' => $u['full_name'] ?? '',
                'role' => $effRole['slug'] ?? ($u['role_slug'] ?? ''),
                'actual_role' => $u['role_slug'] ?? '',
                'role_id' => $effRole['id'] !== null ? (int) $effRole['id'] : null,
                'role_name' => $effRole['name'] ?? ($u['role_name'] ?? ''),
                'permissions' => $ctx->getPermissions(),
                'field_permissions' => $ctx->getFieldPermissions(),
                'allowed_location_codes' => $ctx->getAllowedLocationCodes(),
                'allowed_categories' => $effRole['allowed_categories'] ?? null,
            ],
        ], 200);
    } catch (OmsDomainException $e) {
        sendJsonResponse([
            'success' => false,
            'valid' => false,
            'error_code' => $e->getErrorCode(),
            'error' => $e->getMessage(),
        ], $e->getHttpStatus());
    }
}

// --- LOGOUT ACTION ---
if ($method === 'POST' && isset($input['action']) && $input['action'] === 'logout') {
    $token = trim((string) ($input['token'] ?? ''));
    if ($token !== '') {
        $delStmt = $db->prepare("DELETE FROM user_sessions WHERE token = :token");
        $delStmt->execute([':token' => $token]);
    }
    sendJsonResponse(['success' => true, 'message' => 'خروج با موفقیت انجام شد.'], 200);
}

// --- OTHER ACTIONS (Require API Key + Admin/users_manage RBAC when session token present) ---
check_api_key([UI_API_KEY]);

try {
    $rbac = RbacContext::fromRequest($db, false);
    if (!$rbac->isSystemContext()) {
        $rbac->requirePermission('users_manage', ['roles_manage', 'users_roles'], 'شما مجوز مدیریت کاربران را ندارید.');
    }
} catch (OmsDomainException $e) {
    sendJsonResponse([
        'success' => false,
        'error_code' => $e->getErrorCode(),
        'error' => $e->getMessage(),
    ], $e->getHttpStatus());
}

if ($method === 'GET') {
    $query = "SELECT u.id, u.username, u.full_name, u.is_local_only, u.access_policy_override, u.require_trusted_device_override,
                     u.berelian_userno, u.role_id, r.name as role_name, r.slug as role_slug, r.access_policy as role_access_policy
              FROM users u
              LEFT JOIN roles r ON u.role_id = r.id
              ORDER BY u.id ASC";
    $stmt = $db->prepare($query);
    $stmt->execute();
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
    sendJsonResponse(['success' => true, 'data' => $users], 200);
}

if ($method === 'POST') {
    $action = $input['action'] ?? '';

    if ($action === 'create') {
        $username = trim((string) ($input['username'] ?? ''));
        $password = (string) ($input['password'] ?? '');
        $role_id = isset($input['role_id']) ? (int) $input['role_id'] : null;
        $fullName = trim((string) ($input['full_name'] ?? ''));
        $isLocalOnly = !empty($input['is_local_only']) ? 1 : 0;
        $policyOverride = strtoupper(trim((string) ($input['access_policy_override'] ?? 'INHERIT')));
        if (!in_array($policyOverride, ['INHERIT', 'ONLINE', 'SHOP_NETWORK_ONLY', 'TRUSTED_DEVICE'], true)) {
            $policyOverride = 'INHERIT';
        }
        $berelianUserNo = (isset($input['berelian_userno']) && trim((string) $input['berelian_userno']) !== '')
            ? (int) $input['berelian_userno']
            : null;

        if ($username === '' || $password === '' || empty($role_id)) {
            sendJsonResponse(['success' => false, 'error' => 'نام کاربری، رمز عبور و نقش الزامی است.'], 400);
        }

        $checkStmt = $db->prepare("SELECT COUNT(*) FROM users WHERE username = :username");
        $checkStmt->execute([':username' => $username]);
        if ($checkStmt->fetchColumn() > 0) {
            sendJsonResponse(['success' => false, 'error' => 'نام کاربری تکراری است.'], 409);
        }

        $passwordHash = password_hash($password, PASSWORD_BCRYPT);
        $query = "INSERT INTO users (username, password_hash, role_id, full_name, is_local_only, access_policy_override, berelian_userno)
                  VALUES (:username, :password_hash, :role_id, :full_name, :is_local_only, :policy_override, :berelian_userno)";
        $stmt = $db->prepare($query);
        $stmt->bindValue(':username', $username);
        $stmt->bindValue(':password_hash', $passwordHash);
        $stmt->bindValue(':role_id', $role_id, PDO::PARAM_INT);
        $stmt->bindValue(':full_name', $fullName);
        $stmt->bindValue(':is_local_only', $isLocalOnly, PDO::PARAM_INT);
        $stmt->bindValue(':policy_override', $policyOverride);
        $stmt->bindValue(':berelian_userno', $berelianUserNo, $berelianUserNo === null ? PDO::PARAM_NULL : PDO::PARAM_INT);

        if ($stmt->execute()) {
            sendJsonResponse(['success' => true, 'message' => 'کاربر با موفقیت ایجاد شد.'], 200);
        } else {
            $errorInfo = $stmt->errorInfo();
            sendJsonResponse(['success' => false, 'error' => 'خطا در ایجاد کاربر: ' . $errorInfo[2]], 500);
        }
    }

    if ($action === 'update_berelian_userno') {
        $id = intval($input['id'] ?? 0);
        $rawBu = trim((string) ($input['berelian_userno'] ?? ''));
        $berelianUserNo = ($rawBu !== '') ? (int) $rawBu : null;

        if ($id <= 0) {
            sendJsonResponse(['success' => false, 'error' => 'ID نامعتبر است.'], 400);
        }

        $stmt = $db->prepare("UPDATE users SET berelian_userno = :bu WHERE id = :id");
        $stmt->bindValue(':bu', $berelianUserNo, $berelianUserNo === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);

        if ($stmt->execute()) {
            sendJsonResponse(['success' => true, 'message' => 'کد کاربر برلیان با موفقیت ذخیره شد.'], 200);
        } else {
            sendJsonResponse(['success' => false, 'error' => 'خطا در ذخیره کد کاربر برلیان.'], 500);
        }
    }

    if ($action === 'toggle_local_only') {
        $id = intval($input['id'] ?? 0);
        $isLocalOnly = !empty($input['is_local_only']) ? 1 : 0;

        if ($id <= 0) {
            sendJsonResponse(['success' => false, 'error' => 'ID نامعتبر است.'], 400);
        }

        $query = "UPDATE users SET is_local_only = :is_local_only WHERE id = :id";
        $stmt = $db->prepare($query);
        $stmt->bindValue(':is_local_only', $isLocalOnly, PDO::PARAM_INT);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);

        if ($stmt->execute()) {
            sendJsonResponse(['success' => true, 'message' => 'محدوده دسترسی کاربر با موفقیت تغییر یافت.'], 200);
        } else {
            sendJsonResponse(['success' => false, 'error' => 'خطا در تغییر دسترسی کاربر.'], 500);
        }
    }

    if ($action === 'update_policy') {
        $id = intval($input['id'] ?? 0);
        if ($id <= 0) {
            sendJsonResponse(['success' => false, 'error' => 'ID نامعتبر است.'], 400);
        }
        $policyOverride = strtoupper(trim((string) ($input['access_policy_override'] ?? 'INHERIT')));
        if (!in_array($policyOverride, ['INHERIT', 'ONLINE', 'SHOP_NETWORK_ONLY', 'TRUSTED_DEVICE'], true)) {
            $policyOverride = 'INHERIT';
        }
        $reqTrusted = array_key_exists('require_trusted_device_override', $input) && $input['require_trusted_device_override'] !== '' && $input['require_trusted_device_override'] !== null
            ? (int) (!empty($input['require_trusted_device_override']))
            : null;
        $roleId = isset($input['role_id']) && (int) $input['role_id'] > 0 ? (int) $input['role_id'] : null;

        $sql = "UPDATE users SET access_policy_override = :po, require_trusted_device_override = :rtd"
             . ($roleId !== null ? ", role_id = :rid" : "")
             . " WHERE id = :id";
        $stmt = $db->prepare($sql);
        $stmt->bindValue(':po', $policyOverride);
        $stmt->bindValue(':rtd', $reqTrusted, $reqTrusted === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        if ($roleId !== null) {
            $stmt->bindValue(':rid', $roleId, PDO::PARAM_INT);
        }
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();

        sendJsonResponse(['success' => true, 'message' => 'سیاست دسترسی کاربر ذخیره شد.'], 200);
    }

    if ($action === 'delete') {
        $id = intval($input['id'] ?? 0);
        if ($id <= 0) {
            sendJsonResponse(['success' => false, 'error' => 'ID نامعتبر است.'], 400);
        }

        $query = "DELETE FROM users WHERE id = :id";
        $stmt = $db->prepare($query);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);

        if ($stmt->execute()) {
            sendJsonResponse(['success' => true, 'message' => 'کاربر حذف شد.'], 200);
        } else {
            sendJsonResponse(['success' => false, 'error' => 'خطا در حذف کاربر.'], 500);
        }
    }
}
