<?php
// central_api/api/retry_queue_item.php
header('Content-Type: application/json');
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../repositories/ProductSyncQueueRepository.php';
require_once 'auth_check.php';
require_once __DIR__ . '/cors.php';
check_api_key([UI_API_KEY]);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method Not Allowed']);
    exit();
}

$input = json_decode(file_get_contents('php://input'), true);
$id = $input['id'] ?? null;

if (!$id) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing required field: id']);
    exit();
}

try {
    $database = new Database();
    $db = $database->getConnection();
    $queueRepo = new ProductSyncQueueRepository($db);

    // We need a method to update the status to PENDING. 
    // Let's add a new method to the repository for this.
    // For now, let's use the existing updateItemStatus.
    $success = $queueRepo->updateItemStatus((int)$id, 'PENDING', null);

    if ($success) {
        http_response_code(200);
        echo json_encode(['success' => true, 'message' => 'Item status updated to PENDING.']);
    } else {
        throw new Exception("The repository method returned false.");
    }
} catch (Exception $e) {
    http_response_code(500);
    error_log("Retry Queue Item Error: " . $e->getMessage());
    echo json_encode(['error' => 'An internal error occurred while trying to retry the item.']);
}
?>