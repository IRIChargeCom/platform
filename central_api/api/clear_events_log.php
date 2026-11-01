<?php
header("Content-Type: application/json");
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
// Use the centralized API key checker
require_once __DIR__ . '/auth_check.php';

// Allow only requests with the UI API key to proceed.
check_api_key([UI_API_KEY]);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['message' => 'Method Not Allowed']);
    exit();
}

try {
    $database = new Database();
    $db = $database->getConnection();

    if ($db === null) {
        http_response_code(500);
        echo json_encode(['message' => 'Database connection error.']);
        exit();
    }

    $query = "TRUNCATE TABLE events_log";
    $stmt = $db->prepare($query);

    if ($stmt->execute()) {
        http_response_code(200);
        echo json_encode(['success' => true, 'message' => 'Events log has been cleared successfully.']);
    } else {
        throw new Exception("Failed to execute TRUNCATE query.");
    }
} catch (Exception $e) {
    http_response_code(500);
    // Log the detailed error to the server's error log for debugging
    error_log("clear_events_log.php Error: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'An internal server error occurred while clearing the log.']);
}
?>