<?php
require_once __DIR__ . '/cors.php'; // Add CORS support
header('Content-Type: application/json');
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../repositories/ProductSyncQueueRepository.php';
require_once 'auth_check.php'; // This line handles authentication and exits on failure.
check_api_key([UI_API_KEY, LOCAL_AGENT_API_KEY]);

// --- DEBUGGING: Log incoming request ---
$raw_input = file_get_contents('php://input');
error_log("enqueue_task.php: Raw input: " . $raw_input);
$input = json_decode($raw_input, true);
error_log("enqueue_task.php: Decoded input: " . print_r($input, true));
// --- END DEBUGGING ---

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method Not Allowed']);
    exit();
}

$sku = $input['sku'] ?? null;
$task_type = $input['task_type'] ?? null;

// More robust check: ensure the keys exist, especially 'payload'.
if (empty($sku) || empty($task_type) || !isset($input['payload'])) {
    http_response_code(400);
    // We add a version marker to the error to see if the new file is running
    error_log("[V2] enqueue_task.php: Missing required fields. SKU: {$sku}, Task Type: {$task_type}");
    echo json_encode(['error' => '[V2] Missing required fields: sku, task_type, or payload key.']);
    exit();
}

try {
    $database = new Database();
    $db = $database->getConnection();

    $success = false;

    // --- Conditional Logic to use the correct queue ---
    if ($task_type === 'WOOCOMMERCE_SYNC') {
        require_once __DIR__ . '/../repositories/WooCommerceSyncQueueRepository.php';
        $wooQueueRepo = new WooCommerceSyncQueueRepository($db);
        // The payload for a simple enqueue might be just the product data,
        // but for now, we follow the existing JS which sends an empty payload.
        // The service layer will fetch the full data later.
        $success = $wooQueueRepo->enqueueProduct($sku, $input['payload']);
    } else {
        // Keep original logic for other task types (e.g., local sync)
        $queueRepo = new ProductSyncQueueRepository($db);
        // Pass the payload as a PHP array, the repository will handle JSON encoding.
        $success = $queueRepo->enqueueOrUpdateProduct($sku, $input['payload'], $task_type);
    }
    // --- End Conditional Logic ---

    if ($success) {
        http_response_code(201); // Created
        echo json_encode(['success' => true, 'message' => 'Task enqueued successfully.']);
    } else {
        throw new Exception("The repository method returned false for task type: {$task_type}.");
    }
} catch (Exception $e) {
    http_response_code(500);
    // Log the detailed error on the server for debugging
    error_log("Enqueue Task Error: " . $e->getMessage());
    // Send a generic error to the client
    echo json_encode(['error' => 'An internal error occurred while trying to enqueue the task.']);
}
