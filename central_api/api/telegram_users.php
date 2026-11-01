<?php
// central_api/api/telegram_users.php
require_once '../config/config.php';
require_once '../config/Database.php';

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, DELETE");

$database = new Database();
$db = $database->getConnection();

$method = $_SERVER['REQUEST_METHOD'];

// Auth Check
$apiKey = '';
if (isset($_SERVER['HTTP_X_API_KEY'])) {
    $apiKey = $_SERVER['HTTP_X_API_KEY'];
} elseif (function_exists('getallheaders')) {
    $headers = getallheaders();
    $apiKey = $headers['X-Api-Key'] ?? ($headers['x-api-key'] ?? '');
} else {
    $apiKey = $_GET['api_key'] ?? '';
}

if ($apiKey !== UI_API_KEY) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized: Invalid API Key']);
    exit;
}

if ($method === 'GET') {
    // List Users
    try {
        $stmt = $db->query("SELECT * FROM telegram_users ORDER BY created_at DESC");
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true, 'data' => $users]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
} elseif ($method === 'POST') {
    $data = json_decode(file_get_contents("php://input"), true);
    $action = $data['action'] ?? 'update_type';
    $id = $data['id'] ?? 0;

    try {
        if ($action === 'update_type') {
            $type = $data['user_type'] ?? 'retail';
            $stmt = $db->prepare("UPDATE telegram_users SET user_type = :type WHERE id = :id");
            $stmt->execute(['type' => $type, 'id' => $id]);
            
            // Optional: Clear request flag if needed
            if (!empty($data['clear_request'])) {
                $db->prepare("UPDATE telegram_users SET request_wholesale = 0 WHERE id = :id")->execute(['id' => $id]);
            }
            
            echo json_encode(['success' => true, 'message' => 'وضعیت کاربر تغییر کرد.']);
        }
        elseif ($action === 'toggle_block') {
            $isBlocked = $data['is_blocked'] ? 1 : 0;
            $stmt = $db->prepare("UPDATE telegram_users SET is_blocked = :bk WHERE id = :id");
            $stmt->execute(['bk' => $isBlocked, 'id' => $id]);
            echo json_encode(['success' => true, 'message' => 'وضعیت مسدودی تغییر کرد.']);
        }
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
} elseif ($method === 'DELETE') {
    $id = $_GET['id'] ?? 0;
    try {
        $stmt = $db->prepare("DELETE FROM telegram_users WHERE id = :id");
        $stmt->execute(['id' => $id]);
        echo json_encode(['success' => true, 'message' => 'کاربر حذف شد.']);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
}
?>