<?php
// central_api/api/users.php
ob_start();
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

if (!function_exists('isClientIpLocal')) {
    function isClientIpLocal($ip) {
        if (empty($ip)) return false;
        if ($ip === '127.0.0.1' || $ip === '::1' || $ip === 'localhost') {
            return true;
        }
        // FILTER_FLAG_NO_PRIV_RANGE: fails if IP is in private range (10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16)
        // FILTER_FLAG_NO_RES_RANGE: fails if IP is in reserved range
        $isPublic = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        return ($isPublic === false && filter_var($ip, FILTER_VALIDATE_IP) !== false);
    }
}

require_once __DIR__ . '/../config/Database.php';
require_once 'auth_check.php'; // To secure admin actions later

require_once __DIR__ . '/../services/ActivityLogger.php';
$logger = new ActivityLogger();

$method = $_SERVER['REQUEST_METHOD'];
$input = json_decode(file_get_contents('php://input'), true);

$database = new Database();
$db = $database->getConnection();

// --- LOGIN ACTION (Publicly accessible with correct credentials) ---
if ($method === 'POST' && isset($input['action']) && $input['action'] === 'login') {
    $username = trim($input['username'] ?? '');
    $password = $input['password'] ?? '';
    $deviceInfo = substr($input['device_info'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? 'Assistant Pachin App'), 0, 250);
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

    if (empty($username) || empty($password)) {
        sendJsonResponse(['success' => false, 'error' => 'نام کاربری و رمز عبور الزامی است.'], 400);
    }

    // Rate Limiting: Check failed attempts in last 15 minutes
    try {
        $stmtRate = $db->prepare("SELECT COUNT(*) FROM login_attempts WHERE (ip_address = :ip OR username = :username) AND attempt_time > DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
        $stmtRate->execute([':ip' => $ip, ':username' => $username]);
        if ((int)$stmtRate->fetchColumn() >= 5) {
            sendJsonResponse(['success' => false, 'error' => 'تعداد تلاش‌های ناموفق بیش از حد مجاز است. لطفاً ۱۵ دقیقه صبر کنید.'], 429);
        }
    } catch (Exception $e) {
        error_log("Rate limit check error: " . $e->getMessage());
    }

    // Query to fetch user with role permissions
    $query = "SELECT u.id, u.username, u.password_hash, u.full_name, u.is_local_only, r.slug as role_slug, r.permissions, r.allowed_categories 
              FROM users u 
              LEFT JOIN roles r ON u.role_id = r.id 
              WHERE u.username = :username LIMIT 1";
              
    $stmt = $db->prepare($query);
    $stmt->bindParam(':username', $username);
    $stmt->execute();
    
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user && password_verify($password, $user['password_hash'])) {
        // Enforce Local-Only access restriction
        if (!empty($user['is_local_only'])) {
            $clientIp = trim($input['client_ip'] ?? $ip);
            if (!isClientIpLocal($clientIp)) {
                $logger->log('login_blocked_ip', "ورود مسدود شد: کاربر {$user['username']} فقط از شبکه محلی مجاز است. آی‌پی کلاینت: $clientIp", $user['username'], $user['id']);
                sendJsonResponse([
                    'success' => false,
                    'error' => 'دسترسی غیرمجاز: این حساب کاربری فقط از داخل شبکه محلی (لوکال) مجاز به ورود است.'
                ], 403);
            }
        }

        // Password is correct - Clear failed attempts
        try {
            $stmtClear = $db->prepare("DELETE FROM login_attempts WHERE ip_address = :ip OR username = :username");
            $stmtClear->execute([':ip' => $ip, ':username' => $username]);
        } catch (Exception $e) {
            error_log("Clear login attempts error: " . $e->getMessage());
        }

        // Generate secure 64-char hex session token
        $sessionToken = bin2hex(random_bytes(32));
        try {
            $stmtSess = $db->prepare("INSERT INTO user_sessions (user_id, token, device_info) VALUES (:user_id, :token, :device_info)");
            $stmtSess->execute([
                ':user_id' => $user['id'],
                ':token' => $sessionToken,
                ':device_info' => $deviceInfo
            ]);
        } catch (Exception $e) {
            error_log("Session insert error: " . $e->getMessage());
        }

        $logger->log('login', 'ورود موفق', $user['username'], $user['id']);
        
        sendJsonResponse([
            'success' => true,
            'token' => $sessionToken,
            'user' => [
                'id' => (int)$user['id'],
                'username' => $user['username'],
                'full_name' => $user['full_name'],
                'role' => $user['role_slug'], // For backward compatibility in UI displays
                'permissions' => $user['permissions'], // JSON string
                'allowed_categories' => $user['allowed_categories'] // JSON string
            ]
        ], 200);
    } else {
        // Record failed attempt
        try {
            $stmtRecord = $db->prepare("INSERT INTO login_attempts (ip_address, username) VALUES (:ip, :username)");
            $stmtRecord->execute([':ip' => $ip, ':username' => $username]);
        } catch (Exception $e) {
            error_log("Record failed attempt error: " . $e->getMessage());
        }

        $logger->log('login_failed', "تلاش ناموفق برای کاربر: $username");
        sendJsonResponse(['success' => false, 'error' => 'نام کاربری یا رمز عبور اشتباه است.'], 401);
    }
}

// --- VERIFY SESSION ACTION (Publicly accessible with session token) ---
if ($method === 'POST' && isset($input['action']) && $input['action'] === 'verify_session') {
    $token = trim($input['token'] ?? '');
    if (empty($token)) {
        // Try Authorization header
        $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/Bearer\s+(\S+)/i', $authHeader, $matches)) {
            $token = $matches[1];
        }
    }

    if (empty($token)) {
        sendJsonResponse(['success' => false, 'valid' => false, 'error' => 'توکن الزامی است.'], 400);
    }

    $sessQuery = "SELECT s.id as session_id, s.token, u.id as user_id, u.username, u.full_name, r.slug as role_slug, r.permissions, r.allowed_categories 
                  FROM user_sessions s
                  JOIN users u ON s.user_id = u.id
                  LEFT JOIN roles r ON u.role_id = r.id
                  WHERE s.token = :token LIMIT 1";
    $sessStmt = $db->prepare($sessQuery);
    $sessStmt->bindParam(':token', $token);
    $sessStmt->execute();
    $session = $sessStmt->fetch(PDO::FETCH_ASSOC);

    if ($session) {
        // Update last used timestamp
        try {
            $upd = $db->prepare("UPDATE user_sessions SET last_used_at = NOW() WHERE id = :id");
            $upd->execute([':id' => $session['session_id']]);
        } catch (Exception $e) {}

        sendJsonResponse([
            'success' => true,
            'valid' => true,
            'user' => [
                'id' => (int)$session['user_id'],
                'username' => $session['username'],
                'full_name' => $session['full_name'],
                'role' => $session['role_slug'],
                'permissions' => $session['permissions'],
                'allowed_categories' => $session['allowed_categories']
            ]
        ], 200);
    } else {
        sendJsonResponse(['success' => false, 'valid' => false, 'error' => 'نشست منقضی شده یا تغییر کرده است.'], 401);
    }
}

// --- LOGOUT ACTION ---
if ($method === 'POST' && isset($input['action']) && $input['action'] === 'logout') {
    $token = trim($input['token'] ?? '');
    if (!empty($token)) {
        $delStmt = $db->prepare("DELETE FROM user_sessions WHERE token = :token");
        $delStmt->execute([':token' => $token]);
    }
    sendJsonResponse(['success' => true, 'message' => 'خروج با موفقیت انجام شد.'], 200);
}

// --- OTHER ACTIONS (Require API Key) ---
check_api_key([UI_API_KEY]); 

if ($method === 'GET') {
    // List users with Role Name, Local-Only status, and Brilian UserNo mapping
    $query = "SELECT u.id, u.username, u.full_name, u.is_local_only, u.berelian_userno, r.name as role_name, r.slug as role_slug 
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
        $username = trim($input['username'] ?? '');
        $password = $input['password'] ?? '';
        $role_id = isset($input['role_id']) ? (int)$input['role_id'] : null;
        $fullName = trim($input['full_name'] ?? '');
        $isLocalOnly = !empty($input['is_local_only']) ? 1 : 0;
        $berelianUserNo = (isset($input['berelian_userno']) && trim((string)$input['berelian_userno']) !== '')
            ? (int)$input['berelian_userno']
            : null;

        if (empty($username) || empty($password) || empty($role_id)) {
            sendJsonResponse(['success' => false, 'error' => 'نام کاربری، رمز عبور و نقش الزامی است.'], 400);
        }

        // Check if username exists
        $checkQuery = "SELECT COUNT(*) FROM users WHERE username = :username";
        $checkStmt = $db->prepare($checkQuery);
        $checkStmt->bindParam(':username', $username);
        $checkStmt->execute();
        if ($checkStmt->fetchColumn() > 0) {
            sendJsonResponse(['success' => false, 'error' => 'نام کاربری تکراری است.'], 409);
        }

        $passwordHash = password_hash($password, PASSWORD_BCRYPT);

        // Insert with role_id, is_local_only, and optional berelian_userno
        $query = "INSERT INTO users (username, password_hash, role_id, full_name, is_local_only, berelian_userno) VALUES (:username, :password_hash, :role_id, :full_name, :is_local_only, :berelian_userno)";
        $stmt = $db->prepare($query);
        $stmt->bindParam(':username', $username);
        $stmt->bindParam(':password_hash', $passwordHash);
        $stmt->bindParam(':role_id', $role_id, PDO::PARAM_INT);
        $stmt->bindParam(':full_name', $fullName);
        $stmt->bindParam(':is_local_only', $isLocalOnly, PDO::PARAM_INT);
        $stmt->bindValue(':berelian_userno', $berelianUserNo, $berelianUserNo === null ? PDO::PARAM_NULL : PDO::PARAM_INT);

        if ($stmt->execute()) {
            sendJsonResponse(['success' => true, 'message' => 'کاربر با موفقیت ایجاد شد.'], 200);
        } else {
            $errorInfo = $stmt->errorInfo();
            error_log("User create error: " . print_r($errorInfo, true));
            sendJsonResponse(['success' => false, 'error' => 'خطا در ایجاد کاربر: ' . $errorInfo[2]], 500);
        }
    }

    if ($action === 'update_berelian_userno') {
        $id = intval($input['id'] ?? 0);
        $rawBu = trim((string)($input['berelian_userno'] ?? ''));
        $berelianUserNo = ($rawBu !== '') ? (int)$rawBu : null;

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
        $stmt->bindParam(':is_local_only', $isLocalOnly, PDO::PARAM_INT);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);

        if ($stmt->execute()) {
            sendJsonResponse(['success' => true, 'message' => 'محدوده دسترسی کاربر با موفقیت تغییر یافت.'], 200);
        } else {
            sendJsonResponse(['success' => false, 'error' => 'خطا در تغییر دسترسی کاربر.'], 500);
        }
    }

    if ($action === 'delete') {
        $id = intval($input['id'] ?? 0);
        
        if ($id <= 0) {
            sendJsonResponse(['success' => false, 'error' => 'ID نامعتبر است.'], 400);
        }

        // Prevent deleting the last admin (optional but recommended)
        // For now, just delete
        $query = "DELETE FROM users WHERE id = :id";
        $stmt = $db->prepare($query);
        $stmt->bindParam(':id', $id);

        if ($stmt->execute()) {
            sendJsonResponse(['success' => true, 'message' => 'کاربر حذف شد.'], 200);
        } else {
            sendJsonResponse(['success' => false, 'error' => 'خطا در حذف کاربر.'], 500);
        }
    }
}
