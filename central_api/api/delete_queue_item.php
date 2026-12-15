<?php
// central_api/api/delete_queue_item.php
header('Content-Type: application/json');
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/ProductService.php';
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
    $productService = new ProductService($db);

    $success = $productService->cancelQueueItem((int)$id);

    if ($success) {
        http_response_code(200);
        echo json_encode(['success' => true, 'message' => 'Item deleted successfully (with rollback if applicable).']);
    } else {
        throw new Exception("Failed to cancel the item. It might not exist.");
    }
} catch (Exception $e) {
    http_response_code(500);
    error_log("Delete Queue Item Error: " . $e->getMessage());
    echo json_encode(['error' => 'An internal error occurred while trying to delete the item: ' . $e->getMessage()]);
}
?>