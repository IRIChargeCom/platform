<?php
// central_api/api/woocommerce_queue.php
require_once __DIR__ . '/cors.php'; // Added CORS
header('Content-Type: application/json');
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../repositories/WooCommerceSyncQueueRepository.php';
require_once 'auth_check.php';
check_api_key([UI_API_KEY]);

try {
    $database = new Database();
    $db = $database->getConnection();
    $repo = new WooCommerceSyncQueueRepository($db);

    // Handle POST requests for actions
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $rawInput = file_get_contents('php://input');
        $input = json_decode($rawInput, true);
        $action = $input['action'] ?? null;
        $id = $input['id'] ?? null;

        // Debug logging
        error_log("WooCommerce Queue Action: " . ($action ?? 'NULL') . " | Input: " . $rawInput);

        switch ($action) {
            case 'retry':
                if (!$id) throw new InvalidArgumentException('Item ID is required for retry.');
                $success = $repo->retryItem((int)$id);
                break;
            case 'delete':
                if (!$id) throw new InvalidArgumentException('Item ID is required for delete.');
                $success = $repo->deleteItem((int)$id);
                break;
            case 'clear_all':
                $success = $repo->clearAll();
                break;
            case 'process_manual':
                // Manual processing trigger
                try {
                    require_once __DIR__ . '/../config/config.php';
                    require_once __DIR__ . '/../services/ProductService.php';
                    
                    // Check credentials again just in case
                    if (WOOCOMMERCE_API_URL === 'https://your-woocommerce-site.com' || WOOCOMMERCE_CONSUMER_KEY === 'ck_XXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX') {
                        throw new Exception("تنظیمات اتصال به ووکامرس در فایل کانفیگ انجام نشده است.");
                    }

                    $productService = new ProductService($db);
                    // Process up to 5 items manually to prevent timeouts in the UI
                    $result = $productService->processWooCommerceSyncQueue(
                        WOOCOMMERCE_API_URL,
                        WOOCOMMERCE_CONSUMER_KEY,
                        WOOCOMMERCE_CONSUMER_SECRET,
                        5
                    );
                    
                    $success = true; // If code reached here without exception
                    $message = "پردازش انجام شد. موفق: {$result['success']}، ناموفق: {$result['failed']}.";
                    if (!empty($result['errors'])) {
                        $message .= " خطاها: " . implode(' | ', $result['errors']);
                    }
                    // Also write full errors to a dedicated log for easy diagnosis
                    if (!empty($result['errors'])) {
                        $logDir = __DIR__ . '/../logs';
                        if (!is_dir($logDir)) mkdir($logDir, 0755, true);
                        file_put_contents(
                            $logDir . '/woo_queue_manual_process.log',
                            date('Y-m-d H:i:s') . " - Errors:\n" . implode("\n", $result['errors']) . "\n\n",
                            FILE_APPEND
                        );
                    }
                    echo json_encode(['success' => true, 'message' => $message]);
                } catch (Throwable $t) {
                    $errorMsg = $t->getMessage() . " in " . $t->getFile() . " on line " . $t->getLine();
                    error_log("Manual Process Error: " . $errorMsg);
                    file_put_contents(__DIR__ . '/manual_process_error.log', $errorMsg);
                    echo json_encode(['success' => false, 'error' => "خطای داخلی سرور: " . $t->getMessage()]);
                }
                exit();
                break;
            default:
                throw new InvalidArgumentException('Invalid action specified.');
        }

        if ($success) {
            echo json_encode(['success' => true, 'message' => "Action '{$action}' completed successfully."]);
        } else {
            throw new Exception("Action '{$action}' failed.");
        }
        exit();
    }

    // Handle GET requests for fetching data
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $filters = [];
        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 15;
        $offset = ($page - 1) * $limit;

        $filters['limit'] = $limit;
        $filters['offset'] = $offset;

        if (!empty($_GET['search'])) {
            $filters['search'] = $_GET['search'];
        }
        if (!empty($_GET['status'])) {
            $filters['status'] = $_GET['status'];
        }

        $total_items = $repo->countAll($filters);
        $items = $repo->findAll($filters);

        echo json_encode([
            'total_items' => $total_items,
            'items' => $items,
            'page' => $page,
            'limit' => $limit,
            'total_pages' => ceil($total_items / $limit)
        ]);
        exit();
    }

    // If method is not GET or POST
    http_response_code(405);
    echo json_encode(['error' => 'Method Not Allowed']);

} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
} catch (Exception $e) {
    http_response_code(500);
    error_log("WooCommerce Queue API Error: " . $e->getMessage());
    echo json_encode(['error' => 'An internal server error occurred.']);
}
?>
