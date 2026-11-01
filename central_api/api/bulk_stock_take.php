<?php
// central_api/api/bulk_stock_take.php

header('Content-Type: application/json');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/InventoryService.php';
require_once __DIR__ . '/../repositories/ProductSyncQueueRepository.php';
require_once __DIR__ . '/auth_check.php';

// Authenticate the request
check_api_key([UI_API_KEY]);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method Not Allowed']);
    exit();
}

$data = json_decode(file_get_contents('php://input'), true);

if (empty($data['items']) || !isset($data['warehouse_id']) || !is_numeric($data['warehouse_id'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid input. warehouse_id and items array are required.']);
    exit();
}

$warehouse_id = (int)$data['warehouse_id'];
$sync_accounting = !empty($data['sync_with_accounting']);
$items = $data['items'];

try {
    $database = new Database();
    $db = $database->getConnection();
    
    $inventoryService = new InventoryService($db);
    
    // Delegate to Service Layer
    $result = $inventoryService->processBulkStockTake($warehouse_id, $items, $sync_accounting);

    echo json_encode([
        'success' => true, 
        'message' => "انبارگردانی {$result['updated_count']} مورد با موفقیت ثبت شد." . ($sync_accounting ? " و در صف نرم افزار حسابداری قرار گرفت." : "")
    ]);

} catch (Exception $e) {
    error_log('Bulk Stock Take Error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Internal Server Error: ' . $e->getMessage()]);
}
?>
