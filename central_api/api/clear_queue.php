<?php
// central_api/api/clear_queue.php
header('Content-Type: application/json');
require_once __DIR__ . '/../config/Database.php';
require_once 'auth_check.php';
require_once __DIR__ . '/cors.php';
check_api_key([UI_API_KEY]);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method Not Allowed']);
    exit();
}

try {
    $database = new Database();
    $db = $database->getConnection();

    $query = "DELETE FROM product_sync_queue";
    $stmt = $db->prepare($query);
    $success = $stmt->execute();

    if ($success) {
        http_response_code(200);
        echo json_encode(['success' => true, 'message' => 'Queue cleared successfully.']);
    } else {
        throw new Exception("Failed to clear the queue.");
    }
} catch (Exception $e) {
    http_response_code(500);
    error_log("Clear Queue Error: " . $e->getMessage());
    echo json_encode(['error' => 'An internal error occurred while trying to clear the queue.']);
}
?>