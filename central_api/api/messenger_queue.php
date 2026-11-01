<?php
/**
 * API: Messenger Queue Monitor (GET)
 * 
 * Fetches the messenger queue items with advanced filtering.
 * Used by Pachin UI Dashboard.
 */
header('Content-Type: application/json');
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../repositories/MessengerQueueRepository.php';
require_once __DIR__ . '/../services/MessengerQueueService.php';
require_once __DIR__ . '/../services/TelegramProductService.php'; // Required for service instantiation

check_api_key([UI_API_KEY]);

try {
    $database = new Database();
    $db = $database->getConnection();
    
    // Dependencies
    $repo = new MessengerQueueRepository($db);
    // Note: We don't strictly need TelegramProductService just for fetching, 
    // but the service constructor requires it. For a pure fetch, we can pass null or mock if it was decoupled,
    // but we'll instantiate it properly.
    $productService = new TelegramProductService($db, null); // WooCommerceService not needed for fetching
    $service = new MessengerQueueService($repo, $productService);

    $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
    $limit = isset($_GET['limit']) ? max(1, (int)$_GET['limit']) : 10;
    $offset = ($page - 1) * $limit;

    $filters = [
        'sku' => $_GET['sku'] ?? null,
        'status' => $_GET['status'] ?? null,
        'messenger_type' => $_GET['messenger_type'] ?? null,
        'channel_id' => $_GET['channel_id'] ?? null,
        'date_from' => $_GET['date_from'] ?? null,
        'date_to' => $_GET['date_to'] ?? null,
        'category' => $_GET['category'] ?? null
    ];

    $result = $service->getQueue($filters, $limit, $offset);

    echo json_encode([
        'success' => true,
        'total_items' => $result['total'],
        'items' => $result['items'],
        'page' => $page,
        'limit' => $limit
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
