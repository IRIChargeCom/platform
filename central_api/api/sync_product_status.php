<?php
header("Content-Type: application/json");

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/ProductService.php';
require_once __DIR__ . '/../repositories/ProductSyncQueueRepository.php';
require_once __DIR__ . '/../services/oms/BerelianSyncService.php';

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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['message' => 'Method Not Allowed']);
    exit();
}

$input = file_get_contents("php://input");
$data = json_decode($input, true);

if (empty($data)) {
    http_response_code(400);
    echo json_encode(['message' => 'Empty payload']);
    exit();
}

try {
    $database = new Database();
    $db = $database->getConnection();
    if ($db === null) throw new Exception('Database connection error');

    $productService = new ProductService($db);
    $queueRepo = new ProductSyncQueueRepository($db);
    $berelianSyncService = new BerelianSyncService($db);

    // Helper function to process a single item
    $processItem = function($item) use ($productService, $queueRepo, $berelianSyncService, $db) {
        if (!isset($item['sku']) || !isset($item['TaskType'])) return false;

        $sku = $item['sku'];
        $queueId = isset($item['queue_id']) ? (int)$item['queue_id'] : 0;
        $orderId = trim((string)($item['order_id'] ?? ''));

        // New aggregated order tasks are keyed by queue row ID, never by SKU.
        // A SKU may simultaneously have a price-update task or another inventory task.
        if ($queueId > 0 && $orderId !== '') {
            $status = $item['TaskType'];
            $error = $item['error_message'] ?? null;

            if ($status === 'FAILED') {
                $db->beginTransaction();
                try {
                    $berelianSyncService->markBatchSyncedFromAgent($queueId, $orderId, null, null, 'FAILED', $error);
                    $res = $queueRepo->updateItemStatus($queueId, 'FAILED', $error);
                    $db->commit();
                    return $res;
                } catch (Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    throw $e;
                }
            }
            if ($status !== 'SYNCED') return false;

            $documentCode = (int)($item['document_code'] ?? 0);
            $documentNumber = (int)($item['document_number'] ?? 0);
            if ($documentCode <= 0 || $documentNumber <= 0) {
                return $queueRepo->updateItemStatus(
                    $queueId,
                    'FAILED',
                    'Agent reported SYNCED without a valid Brilian document code and number.'
                );
            }

            $db->beginTransaction();
            try {
                // Phase 6 daily Brilian batches use PCHDAY-* order_id keys
                $batchMatched = $berelianSyncService->markBatchSyncedFromAgent(
                    $queueId,
                    $orderId,
                    $documentCode,
                    $documentNumber,
                    'SYNCED',
                    $error
                );

                if (!$batchMatched) {
                    $orderStmt = $db->prepare('SELECT id FROM orders WHERE id = :id LIMIT 1');
                    $orderStmt->execute([':id' => $orderId]);
                    if (!$orderStmt->fetchColumn()) {
                        throw new Exception('Pachin order not found while linking the Brilian document: ' . $orderId);
                    }

                    $linkStmt = $db->prepare(
                        "UPDATE orders
                         SET accounting_document_code = :document_code,
                             accounting_document_number = :document_number,
                             accounting_document_type = 'khoroj_order'
                         WHERE id = :id"
                    );
                    $linkStmt->execute([
                        ':document_code' => $documentCode,
                        ':document_number' => $documentNumber,
                        ':id' => $orderId
                    ]);
                }

                if (!$queueRepo->deleteItem($queueId)) {
                    throw new Exception('Could not remove completed aggregated order task #' . $queueId);
                }
                $db->commit();
                return true;
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                throw $e;
            }
        }
        // Purchase order receipts (Retail PO) from wizard are reported as "PO-{id}"
        if (strpos($sku, 'PO-') === 0) {
            $poId = (int)substr($sku, 3);
            $status = $item['TaskType'];
            $error = $item['error_message'] ?? null;

            if ($status === 'SYNCED') {
                $db->beginTransaction();
                try {
                    if ($poId > 0) {
                        $stmtPo = $db->prepare("UPDATE purchase_orders SET status = 'synced', updated_at = NOW() WHERE id = ?");
                        $stmtPo->execute([$poId]);
                    }
                    if ($queueId > 0) {
                        $queueRepo->deleteItem($queueId);
                    }
                    $db->commit();
                    return true;
                } catch (Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    throw $e;
                }
            } elseif ($status === 'FAILED') {
                if ($queueId > 0) {
                    return $queueRepo->updateItemStatus($queueId, 'FAILED', $error);
                }
                return false;
            }
        }

        $status = $item['TaskType'];
        $itemCode = $item['item_code'] ?? null;
        $error = $item['error_message'] ?? null;

        if ($queueId > 0) {
            try {
                $berelianSyncService->markBatchSyncedFromAgent(
                    $queueId,
                    null,
                    isset($item['document_code']) ? (int)$item['document_code'] : null,
                    isset($item['document_number']) ? (int)$item['document_number'] : null,
                    $status,
                    $error
                );
            } catch (Throwable $e) {
                error_log('Berelian batch queue status update skipped: ' . $e->getMessage());
            }
        }

        if ($status === 'SYNCED') {
            return $productService->finalizeSuccessfulSync(
                $sku,
                $itemCode ? (int)$itemCode : null,
                $error,
                $queueId > 0 ? $queueId : null
            );
        } elseif ($status === 'FAILED') {
            if ($queueId > 0) {
                return $queueRepo->updateItemStatus($queueId, 'FAILED', $error);
            }
            $qItem = $queueRepo->findBySku($sku);
            if ($qItem) {
                return $queueRepo->updateItemStatus($qItem['id'], 'FAILED', $error);
            }
        }
        return false;
    };

    // Check if Batch (list of items) or Single
    if (isset($data[0])) {
        // Batch Mode
        $results = [];
        foreach ($data as $item) {
            $sku = $item['sku'] ?? 'unknown';
            $results[$sku] = $processItem($item);
        }
        echo json_encode(['message' => 'Batch processed', 'results' => $results]);
    } else {
        // Single Mode (Legacy)
        $success = $processItem($data);
        echo json_encode(['message' => $success ? 'Status updated successfully' : 'Status processed', 'success' => $success]);
    }

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['message' => 'Server error', 'error' => $e->getMessage()]);
}
?>