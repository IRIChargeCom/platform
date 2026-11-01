<?php
/**
 * API: Messenger Queue Action (POST)
 * 
 * Handles bulk actions like retry, immediate retry, and delete.
 * Used by Pachin UI Dashboard.
 */
header('Content-Type: application/json');
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../repositories/MessengerQueueRepository.php';
require_once __DIR__ . '/../services/MessengerQueueService.php';
require_once __DIR__ . '/../services/TelegramProductService.php';
require_once __DIR__ . '/../services/MessengerService.php'; // Needed for TelegramProductService
require_once __DIR__ . '/../repositories/TelegramPostRepository.php'; // Needed for TelegramProductService

check_api_key([UI_API_KEY]);

// Only accept POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
    exit();
}

$input = json_decode(file_get_contents('php://input'), true);
$action = $input['action'] ?? '';
$ids = $input['ids'] ?? [];

if (empty($action) || empty($ids) || !is_array($ids)) {
    echo json_encode(['success' => false, 'error' => 'Invalid input. Action and an array of IDs are required.']);
    exit();
}

try {
    $database = new Database();
    $db = $database->getConnection();
    
    // Instantiate all required dependencies for Immediate Retry
    $telegramPostRepo = new TelegramPostRepository($db);
    $messengerService = new MessengerService();
    $productService = new TelegramProductService($db, null, $telegramPostRepo, $messengerService);
    
    $repo = new MessengerQueueRepository($db);
    $service = new MessengerQueueService($repo, $productService);

    $affected = 0;
    $results = [];

    switch ($action) {
        case 'delete':
            $affected = $service->bulkDelete($ids);
            break;
            
        case 'retry_normal':
            $affected = $service->bulkRetryNormal($ids);
            break;
            
        case 'retry_immediate':
            // This bypasses the cron worker and executes immediately.
            $results = $service->bulkRetryImmediate($ids);
            $affected = count($results['success']);
            break;
            
        default:
            throw new Exception("Unknown action: {$action}");
    }

    $response = [
        'success' => true,
        'action' => $action,
        'affected_rows' => $affected
    ];

    if ($action === 'retry_immediate') {
        $response['details'] = $results;
    }

    echo json_encode($response);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
