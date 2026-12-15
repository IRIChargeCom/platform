<?php
// api/inventory.php

require_once __DIR__ . '/cors.php';
header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/auth_check.php';

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../repositories/InventoryRepository.php';
require_once __DIR__ . '/../services/InventoryService.php';
require_once __DIR__ . '/../includes/RbacContext.php';

check_api_key([UI_API_KEY, WORDPRESS_PLUGIN_SECRET, LOCAL_AGENT_API_KEY]);

try {
    $database = new Database();
    $db = $database->getConnection();
    $rbac = RbacContext::fromRequest($db, false);
    $inventoryService = new InventoryService($db);
    
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        if (empty($_GET['sku'])) {
            http_response_code(400);
            echo json_encode(["message" => "پارامتر sku الزامی است."]);
            exit();
        }
        $sku = htmlspecialchars(strip_tags($_GET['sku']));
        $stock = $inventoryService->getStockBySku($sku);
        if (is_array($stock) && $rbac->getAllowedLocationCodes() !== null) {
            $allowed = $rbac->getAllowedLocationCodes();
            $whMap = [1 => 'W1', 2 => 'W2', 3 => 'W3'];
            $stock = array_values(array_filter($stock, static function ($row) use ($allowed, $whMap): bool {
                $code = $whMap[(int) ($row['warehouse_id'] ?? 0)] ?? '';
                return $code !== '' && in_array($code, $allowed, true);
            }));
        }
        http_response_code(200);
        echo json_encode($stock);

    } elseif ($method === 'POST') {
        if (!$rbac->isSystemContext()) {
            $rbac->requirePermission('stock_adjust', ['warehouse_management']);
        }
        $input = file_get_contents("php://input");
        $data = json_decode($input);
        
        if (empty($data)) {
            http_response_code(400);
            echo json_encode(["message" => "داده‌های ورودی نامعتبر یا خالی است."]);
            exit();
        }

        // Check if data is an array (batch) or a single object
        $updates = is_array($data) ? $data : [$data];
        $results = [];
        $overallSuccess = true;

        foreach ($updates as $update) {
            if (empty($update->sku) || !isset($update->warehouse_id) || !isset($update->quantity)) {
                $results[] = ["sku" => $update->sku ?? 'unknown', "success" => false, "message" => "داده‌های ناقص"];
                $overallSuccess = false;
                continue;
            }

            $success = $inventoryService->updateStock($update->sku, (int)$update->warehouse_id, (int)$update->quantity);
            $results[] = ["sku" => $update->sku, "success" => $success];
            if (!$success) $overallSuccess = false;
        }

        if ($overallSuccess) {
            http_response_code(200);
            echo json_encode(["message" => "موجودی با موفقیت به‌روز شد.", "results" => $results]);
        } else {
            http_response_code(207); // Multi-Status
            echo json_encode(["message" => "برخی از به‌روزرسانی‌ها با خطا مواجه شدند.", "results" => $results]);
        }
    }

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["message" => "خطای سرور: " . $e->getMessage()]);
}
?>
