<?php
// central_api/api/api_connections.php

ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/cors.php';
header("Content-Type: application/json; charset=UTF-8");
require_once __DIR__ . '/auth_check.php';

// Protect endpoint with existing allowed API keys
check_api_key([UI_API_KEY]);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../repositories/ApiConnectionRepository.php';
require_once __DIR__ . '/../services/ApiConnectionService.php';
require_once __DIR__ . '/../services/ActivityLogger.php';

try {
    $database = new Database();
    $db = $database->getConnection();
    $repository = new ApiConnectionRepository($db);
    $logger = new ActivityLogger();
    $service = new ApiConnectionService($repository, $logger);

    $method = $_SERVER['REQUEST_METHOD'];
    $action = $_GET['action'] ?? null;
    $id = isset($_GET['id']) ? (int)$_GET['id'] : null;

    $userId = isset($_SERVER['HTTP_X_USER_ID']) ? (int)$_SERVER['HTTP_X_USER_ID'] : null;
    $username = $_SERVER['HTTP_X_USERNAME'] ?? null;

    switch ($method) {
        case 'GET':
            if ($action === 'sessions') {
                if (!$id) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'شناسه اتصال الزامی است.']);
                    exit;
                }
                $sessions = $service->getSessions($id);
                echo json_encode(['success' => true, 'data' => $sessions]);
            } elseif ($id) {
                $connection = $service->getConnection($id);
                if ($connection) {
                    echo json_encode(['success' => true, 'data' => $connection]);
                } else {
                    http_response_code(404);
                    echo json_encode(['success' => false, 'message' => 'اتصال یافت نشد.']);
                }
            } else {
                $status = $_GET['status'] ?? null;
                $type = $_GET['type'] ?? null;
                $connections = $service->listConnections($status, $type);
                echo json_encode(['success' => true, 'data' => $connections]);
            }
            break;

        case 'POST':
            $data = json_decode(file_get_contents("php://input"), true) ?? [];

            if ($action === 'rotate') {
                if (!$id) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'شناسه اتصال الزامی است.']);
                    exit;
                }
                $result = $service->rotateKey($id, $userId, $username);
                echo json_encode(['success' => true, 'message' => 'کلید با موفقیت چرخش یافت.', 'data' => $result]);
            } elseif ($action === 'revoke_session') {
                $sessionId = isset($data['session_id']) ? (int)$data['session_id'] : (isset($_GET['session_id']) ? (int)$_GET['session_id'] : null);
                if (!$sessionId) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'شناسه سشن الزامی است.']);
                    exit;
                }
                $service->revokeSession($sessionId, $userId, $username);
                echo json_encode(['success' => true, 'message' => 'سشن با موفقیت باطل شد.']);
            } elseif ($action === 'set_status') {
                if (!$id) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'شناسه اتصال الزامی است.']);
                    exit;
                }
                $status = $data['status'] ?? '';
                $service->setStatus($id, $status, $userId, $username);
                echo json_encode(['success' => true, 'message' => 'وضعیت اتصال بروزرسانی شد.']);
            } else {
                // Create connection
                $result = $service->createConnection($data, $userId, $username);
                http_response_code(201);
                echo json_encode(['success' => true, 'message' => 'اتصال با موفقیت ایجاد شد.', 'data' => $result]);
            }
            break;

        case 'PUT':
            if (!$id) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'شناسه اتصال الزامی است.']);
                exit;
            }
            $data = json_decode(file_get_contents("php://input"), true) ?? [];
            $service->updateConnection($id, $data, $userId, $username);
            echo json_encode(['success' => true, 'message' => 'اطلاعات اتصال بروزرسانی شد.']);
            break;

        case 'DELETE':
            if (!$id) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'شناسه اتصال الزامی است.']);
                exit;
            }
            // Soft delete = revoke for auditability
            $service->setStatus($id, 'revoked', $userId, $username);
            echo json_encode(['success' => true, 'message' => 'اتصال با موفقیت باطل (Revoke) شد.']);
            break;

        default:
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'متد مجاز نیست.']);
            break;
    }

} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'خطای سرور: ' . $e->getMessage()]);
}
?>
