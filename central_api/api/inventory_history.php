<?php
/**
 * API Endpoint: /inventory_history.php
 * 
 * این API برای دریافت تاریخچه تغییرات موجودی یک کالا استفاده می‌شود.
 * هدف: کالبدشکافی تراکنش‌ها و یافتن علت مغایرت‌ها.
 * 
 * ورودی‌ها (GET):
 * - sku: شناسه کالا (الزامی)
 * - limit: تعداد رکوردها (اختیاری، پیش‌فرض ۵۰)
 */

header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/InventoryService.php';
require_once __DIR__ . '/auth_check.php';

// Authenticate (UI Key or Agent Key is allowed)
// We allow UI to access this for the report page.
check_api_key([UI_API_KEY, LOCAL_AGENT_API_KEY]);

try {
    if (!isset($_GET['sku']) || empty($_GET['sku'])) {
        http_response_code(400);
        echo json_encode(["message" => "SKU parameter is required."]);
        exit();
    }

    $sku = $_GET['sku'];
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 50;

    $database = new Database();
    $db = $database->getConnection();
    
    $inventoryService = new InventoryService($db);
    
    $history = $inventoryService->getHistory($sku, $limit);

    http_response_code(200);
    echo json_encode([
        "sku" => $sku,
        "count" => count($history),
        "history" => $history
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["message" => "Server Error: " . $e->getMessage()]);
}
?>
