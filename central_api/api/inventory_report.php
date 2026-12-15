<?php
/**
 * API گزارش موجودی (Inventory Report)
 * 
 * GET /api/inventory_report.php
 * خروجی: مقایسه موجودی بسته‌های عمده و وضعیت آنها به تفکیک محصول
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/auth_check.php';
check_api_key([UI_API_KEY]);
require_once __DIR__ . '/../services/BulkPackService.php';

try {
    $db = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'Only GET allowed'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $warehouseId = isset($_GET['warehouse_id']) && $_GET['warehouse_id'] !== '' ? (int)$_GET['warehouse_id'] : null;

    $service = new BulkPackService($db);
    $reportData = $service->getInventoryReport($warehouseId);

    echo json_encode([
        'success' => true,
        'data'    => $reportData,
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
