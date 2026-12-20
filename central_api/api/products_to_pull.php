<?php
header("Content-Type: application/json");

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/ProductService.php';

if (!function_exists('getallheaders')) {
    function getallheaders() {
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (substr($name, 0, 5) == 'HTTP_') {
                $headers[str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($name, 5)))))] = $value;
            }
        }
        return $headers;
    }
}

$allHeaders = array_change_key_case(getallheaders(), CASE_LOWER);
$apiKey = $allHeaders['x-api-key'] ?? $_SERVER['HTTP_X_API_KEY'] ?? null;

if ($apiKey === null || trim($apiKey) !== trim(LOCAL_AGENT_API_KEY)) {
    http_response_code(401);
    echo json_encode(["message" => "Unauthorized. Invalid or missing API Key."]);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['message' => 'Method Not Allowed']);
    exit();
}

try {
    $database = new Database();
    $db = $database->getConnection();

    if ($db === null) {
        http_response_code(500);
        echo json_encode(['message' => 'Database connection error']);
        exit();
    }

    $productService = new ProductService($db);
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 50;

    $queuedItems = $productService->getProductsForLocalPull($limit);

    $tasksToSync = [];
    foreach ($queuedItems as $item) {
        if (!empty($item['payload']) && isset($item['original_status'])) {
            $payload = json_decode($item['payload'], true);
            if (is_array($payload)) {
                $taskType = $item['original_status'];
                $cleanPayload = [];

                // Aggregated manual-sale proformas must be recognized before the legacy
                // adjustment_type heuristic, otherwise they would be downgraded to a per-SKU stock task.
                $isOrderProforma = (($payload['task_type'] ?? '') === 'PENDING_ORDER_PROFORMA')
                    && !empty($payload['order_id'])
                    && isset($payload['items']) && is_array($payload['items']);

                // --- DETECT STOCK ADJUSTMENT ---
                // Check for new 'type' field or legacy 'adjustment_type'
                $isStockAdjustment = (isset($payload['type']) && strpos($payload['type'], 'STOCK') !== false) ||
                                     isset($payload['adjustment_type']);

                if ($isOrderProforma) {
                    $taskType = 'PENDING_ORDER_PROFORMA';
                    $cleanItems = [];
                    foreach ($payload['items'] as $line) {
                        if (!is_array($line)) continue;
                        $lineSku = trim((string)($line['sku'] ?? ''));
                        $lineQuantity = abs((int)($line['quantity'] ?? 0));
                        if ($lineSku === '' || $lineQuantity <= 0) continue;
                        $purchasePrice = (float)($line['purchase_price'] ?? $line['unit_price'] ?? 0);
                        $unitPrice = (float)($line['unit_price'] ?? $purchasePrice);
                        $cleanLine = [
                            'sku' => $lineSku,
                            'quantity' => -$lineQuantity,
                            'unit_price' => $unitPrice,
                            'purchase_price' => $purchasePrice,
                            'item_code' => isset($line['item_code']) ? (int)$line['item_code'] : null,
                            'warehouse_id' => (int)($line['warehouse_id'] ?? $payload['primary_warehouse_id'] ?? 1),
                        ];
                        if (isset($line['comment']) && trim((string)$line['comment']) !== '') {
                            $cleanLine['comment'] = mb_substr(trim((string)$line['comment']), 0, 50, 'UTF-8');
                        }
                        if (isset($line['maliat_percent']) && $line['maliat_percent'] !== null) {
                            $cleanLine['maliat_percent'] = (float)$line['maliat_percent'];
                        }
                        $cleanItems[] = $cleanLine;
                    }
                    $cleanPayload = [
                        'order_id' => (string)$payload['order_id'],
                        'primary_warehouse_id' => (int)($payload['primary_warehouse_id'] ?? 1),
                        'comment' => mb_substr((string)($payload['comment'] ?? ''), 0, 120, 'UTF-8'),
                        'adjustment_type' => 'order_proforma',
                        'is_delta' => true,
                        'items' => $cleanItems
                    ];
                    if (isset($payload['tcode']) && (int)$payload['tcode'] > 0) {
                        $cleanPayload['tcode'] = (int)$payload['tcode'];
                    }
                    if (isset($payload['maliat_percent']) && $payload['maliat_percent'] !== null) {
                        $cleanPayload['maliat_percent'] = (float)$payload['maliat_percent'];
                    }
                    
                    if (isset($payload['invoice_date'])) {
                        $cleanPayload['invoice_date'] = $payload['invoice_date'];
                    }
                } elseif ($isStockAdjustment) {
                    $taskType = 'PENDING_STOCK_ADJUSTMENT';
                    
                    // --- ADAPT & CLEAN PAYLOAD FOR LOCAL AGENT (StockAdjustmentServiceRequest) ---
                    $cleanPayload['sku'] = $payload['sku'] ?? $item['sku'];
                    
                    // Map 'quantity_change' to 'quantity'
                    $cleanPayload['quantity'] = $payload['quantity_change'] ?? $payload['quantity'] ?? 0;
                    
                    // Map 'warehouse_id' to 'primary_warehouse_id'
                    $cleanPayload['primary_warehouse_id'] = $payload['warehouse_id'] ?? $payload['primary_warehouse_id'] ?? 1;
                    $cleanPayload['secondary_warehouse_id'] = $payload['secondary_warehouse_id'] ?? null;
                    
                    // Map 'reason' to 'comment' AND TRUNCATE TO 30 CHARS (Critical Fix)
                    $rawReason = $payload['reason'] ?? $payload['comment'] ?? 'Manual';
                    $cleanPayload['comment'] = mb_substr($rawReason, 0, 30, 'UTF-8'); 
                    
                    $cleanPayload['adjustment_type'] = $payload['adjustment_type'] ?? 'stock_adjustment';
                    $cleanPayload['allow_secondary_consumption'] = $payload['allow_secondary_consumption'] ?? false;
                    // Critical Fix: Pass is_delta flag
                    $cleanPayload['is_delta'] = $payload['is_delta'] ?? false;

                    if (isset($payload['tcode']) && (int)$payload['tcode'] > 0) {
                        $cleanPayload['tcode'] = (int)$payload['tcode'];
                    }
                    if (isset($payload['maliat_percent']) && $payload['maliat_percent'] !== null) {
                        $cleanPayload['maliat_percent'] = (float)$payload['maliat_percent'];
                    }
                    
                    // (Add purchase_price if available, though agent might fetch it)
                    if (isset($payload['purchase_price'])) {
                        $cleanPayload['purchase_price'] = $payload['purchase_price'];
                    }

                    // --- BULK ITEMS SUPPORT ---
                    if (isset($payload['items']) && is_array($payload['items'])) {
                        $cleanAdjItems = [];
                        foreach ($payload['items'] as $adjLine) {
                            if (!is_array($adjLine)) continue;
                            if (isset($adjLine['comment']) && trim((string)$adjLine['comment']) !== '') {
                                $adjLine['comment'] = mb_substr(trim((string)$adjLine['comment']), 0, 50, 'UTF-8');
                            }
                            if (isset($adjLine['maliat_percent']) && $adjLine['maliat_percent'] !== null) {
                                $adjLine['maliat_percent'] = (float)$adjLine['maliat_percent'];
                            }
                            $cleanAdjItems[] = $adjLine;
                        }
                        $cleanPayload['items'] = $cleanAdjItems;
                    }

                } elseif (isset($payload['purchase_order_id']) && isset($payload['items'])) {
                    // --- رسید خرید خرده‌فروشی (از ویزارد پاچین) ---
                    // این نوع رویداد توسط PurchaseOrderService درج می‌شود.
                    // تمام آیتم‌ها در یک payload هستند → مامور محلی یک سند واحد ثبت می‌کند.
                    $taskType    = 'PENDING_RETAIL_PURCHASE';
                    $cleanPayload = [
                        'purchase_order_id'    => $payload['purchase_order_id'],
                        'warehouse_id'         => $payload['warehouse_id'],
                        'supplier_name'        => mb_substr($payload['supplier_name'] ?? '', 0, 50, 'UTF-8'),
                        'supplier_invoice_ref' => mb_substr($payload['supplier_invoice_ref'] ?? '', 0, 30, 'UTF-8'),
                        'items'                => $payload['items'], // همه آیتم‌ها یکجا
                    ];

                } else {
                    // --- PRODUCT CREATION / UPDATE ---
                    // Assume PENDING_CREATE / PENDING_UPDATE if not stock adjustment
                    // If status was stuck (SYNCING/FAILED), revert to PENDING_CREATE
                    if ($taskType === 'SYNCING' || $taskType === 'FAILED') {
                        $taskType = 'PENDING_CREATE';
                    }

                    // --- CLEAN PAYLOAD FOR LOCAL AGENT (ProductSyncRequest) ---
                    // Only keep fields the Local Agent actually uses to prevent noise and errors
                    $cleanPayload['sku'] = $payload['sku'] ?? $item['sku'];
                    $cleanPayload['full_name'] = !empty($payload['accounting_name'])
                        ? $payload['accounting_name']
                        : ($payload['full_name'] ?? '');
                    $cleanPayload['item_code'] = $payload['item_code'] ?? null;
                    $cleanPayload['default_accounting_warehouse_id'] = $payload['default_accounting_warehouse_id'] ?? 1;
                    $cleanPayload['purchase_price'] = $payload['purchase_price'] ?? 0;
                    $cleanPayload['base_selling_price'] = $payload['base_selling_price'] ?? 0;
                    $cleanPayload['initial_stock'] = $payload['initial_stock'] ?? 0;
                    
                    // --- Add Secondary Warehouse Fields ---
                    $cleanPayload['initial_stock_secondary'] = $payload['initial_stock_secondary'] ?? 0;
                    $cleanPayload['secondary_accounting_warehouse_id'] = $payload['secondary_accounting_warehouse_id'] ?? null;
                    
                    // Remove huge descriptions and WC specific fields that confuse the user/logs
                    // The agent uses 'full_name', 'sku', 'price', 'stock', 'warehouse'.
                }

                $tasksToSync[] = [
                    'queue_id' => isset($item['id']) ? (int)$item['id'] : null,
                    'sku' => $item['sku'],
                    'TaskType' => $taskType,
                    'payload' => $cleanPayload // Send the cleaned, adapted payload
                ];
            }
        }
    }


    http_response_code(200);
    echo json_encode($tasksToSync);

} catch (Exception $e) {
    http_response_code(500);
    error_log("products_to_pull.php Error: " . $e->getMessage() . " in " . $e->getFile() . " on line " . $e->getLine());
    echo json_encode(['message' => 'An internal server error occurred.']);
}
?>