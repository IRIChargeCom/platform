<?php
// central_api/api/stock_adjustment.php

header('Content-Type: application/json');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/InventoryService.php';
require_once __DIR__ . '/../repositories/ProductSyncQueueRepository.php'; // For fallback queueing
require_once __DIR__ . '/auth_check.php';

check_api_key([UI_API_KEY]);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
    exit();
}

$data = json_decode(file_get_contents('php://input'), true);

// Basic validation
if (empty($data['sku']) || !isset($data['warehouse_id']) || !is_numeric($data['warehouse_id']) || !isset($data['quantity']) || !is_numeric($data['quantity']) || empty($data['reason'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid input. SKU, warehouse_id, quantity, and reason are required.']);
    exit();
}

$is_delta = isset($data['is_delta']) ? (bool)$data['is_delta'] : true;
$skip_accounting = isset($data['skip_accounting']) ? (bool)$data['skip_accounting'] : false;
$is_actual_delta = isset($data['is_actual_delta']) ? (bool)$data['is_actual_delta'] : false;

try {
    $database = new Database();
    $db = $database->getConnection();

    $inventoryService = new InventoryService($db);

    $success = true;
    if ($skip_accounting) {
        // Local only adjustment (does not go to accounting queue/agent at all)
        if ($is_actual_delta) {
            $success = $inventoryService->adjustStock(
                $data['sku'],
                (int)$data['warehouse_id'],
                (int)$data['quantity'],
                'MANUAL_ADJUSTMENT',
                null,
                true // skipQueue = true
            );
        } else {
            $success = $inventoryService->setStock(
                $data['sku'],
                (int)$data['warehouse_id'],
                (int)$data['quantity'],
                $data['reason'],
                true // skipQueue = true
            );
        }

        if ($success) {
            http_response_code(200);
            echo json_encode(['success' => true, 'message' => 'Stock adjusted locally (central database only).']);
            exit();
        } else {
            throw new Exception('Failed to adjust stock locally.');
        }
    }

    // Update Central DB immediately (with skipQueue = true since we handle enqueuing/pushing below)
    if ($is_delta) {
        $success = $inventoryService->adjustStock(
            $data['sku'],
            (int)$data['warehouse_id'],
            (int)$data['quantity'],
            'MANUAL_ADJUSTMENT',
            null,
            true // skipQueue = true
        );
    } else {
        $success = $inventoryService->setStock(
            $data['sku'],
            (int)$data['warehouse_id'],
            (int)$data['quantity'],
            $data['reason'],
            true // skipQueue = true
        );
    }

    if ($success) {
        // HYBRID PUSH/PULL MODEL
        // Fetch ItemCode for accurate mapping in C# Agent
        $stmt_itemcode = $db->prepare("SELECT ItemCode FROM product_variants WHERE sku = :sku LIMIT 1");
        $stmt_itemcode->execute([':sku' => $data['sku']]);
        $itemCode = $stmt_itemcode->fetchColumn();

        // If NOT delta, it MUST go to accounting. If it IS delta, we push it to accounting ONLY if it's meant to be synced.
        // For standard manual adjustments ($is_delta = true usually), the legacy behavior pushed it anyway.
        // We will preserve sending it to the agent, but flag whether it's delta or not.
        
        // 1. Attempt to PUSH the adjustment directly to the local agent.
        try {
            $localApiUrl = defined('LOCAL_API_URL') ? LOCAL_API_URL : 'http://localhost:5000';
            $adjustStockEndpoint = $localApiUrl . '/api/adjust-stock';
            $apiKey = defined('LOCAL_AGENT_API_KEY') ? LOCAL_AGENT_API_KEY : '';

            $payload = [
                'sku' => $data['sku'],
                'warehouse_id' => (int)$data['warehouse_id'],
                'quantity' => (int)$data['quantity'],
                'comment' => $data['reason'],
                'item_code' => $itemCode ? (int)$itemCode : null,
                'is_delta' => $is_delta,
                'adjustment_type' => $data['adjustment_type'] ?? 'stock_adjustment'
            ];

            // Add new parameters if available
            if (isset($data['primary_warehouse_id'])) $payload['primary_warehouse_id'] = (int)$data['primary_warehouse_id'];
            if (isset($data['secondary_warehouse_id'])) $payload['secondary_warehouse_id'] = $data['secondary_warehouse_id'] ? (int)$data['secondary_warehouse_id'] : null;
            if (isset($data['allow_secondary_consumption'])) $payload['allow_secondary_consumption'] = (bool)$data['allow_secondary_consumption'];
            if (isset($data['purchase_price'])) $payload['purchase_price'] = (float)$data['purchase_price'];

            $ch = curl_init($adjustStockEndpoint);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Content-Type: application/json',
                'X-API-KEY: ' . $apiKey
            ]);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5); // 5-second connection timeout
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);      // 10-second total timeout

            $response = curl_exec($ch);
            $httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($httpcode < 200 || $httpcode >= 300) {
                throw new Exception("Local API returned non-success status: {$httpcode}. Response: {$response}");
            }

            http_response_code(200);
            $msg = $is_delta ? 'Stock updated and adjustment PUSHED' : 'Adjustment PUSHED (no immediate local change)';
            echo json_encode(['success' => true, 'message' => $msg . ' to local agent successfully.']);

        } catch (Exception $e) {
            // 2. If PUSH fails, FALLBACK to queueing the adjustment for the PULL model.
            error_log("Direct PUSH for stock adjustment failed: " . $e->getMessage() . ". Queueing for next PULL.");

            $productSyncQueueRepo = new ProductSyncQueueRepository($db);
            
            $queuePayload = [
                'sku' => $data['sku'],
                'warehouse_id' => (int)$data['warehouse_id'],
                'quantity' => (int)$data['quantity'],
                'comment' => $data['reason'],
                'item_code' => $itemCode ? (int)$itemCode : null,
                'is_delta' => $is_delta,
                'adjustment_type' => $data['adjustment_type'] ?? 'stock_adjustment'
            ];

            // Add new parameters if available
            if (isset($data['primary_warehouse_id'])) $queuePayload['primary_warehouse_id'] = (int)$data['primary_warehouse_id'];
            if (isset($data['secondary_warehouse_id'])) $queuePayload['secondary_warehouse_id'] = $data['secondary_warehouse_id'] ? (int)$data['secondary_warehouse_id'] : null;
            if (isset($data['allow_secondary_consumption'])) $queuePayload['allow_secondary_consumption'] = (bool)$data['allow_secondary_consumption'];
            if (isset($data['purchase_price'])) $queuePayload['purchase_price'] = (float)$data['purchase_price'];

            $productSyncQueueRepo->enqueueOrUpdateProduct(
                $data['sku'],
                $queuePayload,
                'PENDING_STOCK_ADJUSTMENT' // Use a specific status
            );

            http_response_code(202); // Accepted for later processing
            $msg = $is_delta ? 'Central stock updated and adjustment queued' : 'Adjustment queued (no immediate local change)';
            echo json_encode(['success' => true, 'message' => $msg . ' for the local agent.']);
        }

    } else {
        throw new Exception('Failed to update stock in the database.');
    }

} catch (Exception $e) {
    http_response_code(500);
    error_log('Stock Adjustment Error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Internal Server Error: ' . $e->getMessage()]);
}

?>