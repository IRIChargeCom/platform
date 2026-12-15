<?php
header("Content-Type: application/json");

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/auth_check.php'; // Use the general UI auth check
require_once __DIR__ . '/cors.php';
check_api_key([UI_API_KEY]);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method Not Allowed']);
    exit();
}

try {
    $database = new Database();
    $db = $database->getConnection();

    if ($db === null) {
        throw new Exception('Database connection error');
    }

    // Find items that are in 'SYNCING' state and reset them to 'PENDING_CREATE'
    // We don't add a time constraint, as this is a manual override by an operator.
    $query = "UPDATE product_sync_queue SET status = 'PENDING_CREATE', updated_at = NOW(), attempts = 0 WHERE status = 'SYNCING'";
    
    $stmt = $db->prepare($query);
    $stmt->execute();
    
    $reset_count = $stmt->rowCount();

    http_response_code(200);
    echo json_encode([
        'success' => true, 
        'message' => "تعداد " . $reset_count . " آیتم که در وضعیت SYNCING گیر کرده بودند، برای تلاش مجدد بازنشانی شدند."
    ]);

} catch (Exception $e) {
    error_log("force_retry_stuck_items.php Error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'An internal server error occurred.']);
}
?>