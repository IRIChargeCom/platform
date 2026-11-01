<?php
/**
 * sync_queue.php — API endpoint for managing the `sync_queue` table
 * 
 * GET:  List items with filters (entity_type, status, target_system) + pagination
 * POST: Actions (retry, delete, clear_all, process_now)
 *
 * Used by: pachin_ui/wholesale_sync_queue.php
 */

require_once __DIR__ . '/cors.php';
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../repositories/SyncQueueRepository.php';

// Auth
$providedKey = $_SERVER['HTTP_X_API_KEY'] ?? $_GET['key'] ?? '';
if ($providedKey !== (defined('UI_API_KEY') ? UI_API_KEY : '')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$database = new Database();
$db = $database->getConnection();
$repo = new SyncQueueRepository($db);

// ────────────────────────────────────────
//  POST: Actions
// ────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    $action = $input['action'] ?? '';

    try {
        switch ($action) {
            case 'retry':
                $id = (int) ($input['id'] ?? 0);
                if ($id <= 0) throw new Exception("شناسه نامعتبر");
                $repo->retryItem($id);
                echo json_encode(['success' => true, 'message' => "آیتم #{$id} برای تلاش مجدد بازنشانی شد."]);
                break;

            case 'delete':
                $id = (int) ($input['id'] ?? 0);
                if ($id <= 0) throw new Exception("شناسه نامعتبر");
                $repo->deleteItem($id);
                echo json_encode(['success' => true, 'message' => "آیتم #{$id} حذف شد."]);
                break;

            case 'clear_all':
                $target = $input['target_system'] ?? 'woocommerce';
                $stmt = $db->prepare("DELETE FROM sync_queue WHERE target_system = :target AND status IN ('completed', 'failed')");
                $stmt->execute([':target' => $target]);
                $count = $stmt->rowCount();
                echo json_encode(['success' => true, 'message' => "{$count} آیتم تکمیل/خطا پاک شد."]);
                break;

            case 'process_now':
                // Trigger the sync worker inline
                require_once __DIR__ . '/../services/WooCommerceService.php';
                require_once __DIR__ . '/../services/SyncQueueWorker.php';
                
                if (!defined('WOOCOMMERCE_API_URL') || !defined('WOOCOMMERCE_CONSUMER_KEY')) {
                    throw new Exception("تنظیمات WooCommerce یافت نشد.");
                }
                $wooService = new WooCommerceService(WOOCOMMERCE_API_URL, WOOCOMMERCE_CONSUMER_KEY, WOOCOMMERCE_CONSUMER_SECRET);
                $limit = (int) ($input['limit'] ?? 10);
                $worker = new SyncQueueWorker($db, $repo, $wooService, $limit);
                $result = $worker->processBatch();
                echo json_encode([
                    'success' => true,
                    'message' => "پردازش شد: {$result['succeeded']} موفق، {$result['failed']} خطا، {$result['skipped']} رد شده",
                    'data' => $result,
                ]);
                break;

            default:
                throw new Exception("عملیات نامعتبر: {$action}");
        }
    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// ────────────────────────────────────────
//  GET: List with filters + pagination
// ────────────────────────────────────────
$page = max(1, (int) ($_GET['page'] ?? 1));
$limit = min(100, max(1, (int) ($_GET['limit'] ?? 20)));
$offset = ($page - 1) * $limit;

$filters = [
    'limit'  => $limit,
    'offset' => $offset,
];
if (!empty($_GET['target_system']))  $filters['target_system'] = $_GET['target_system'];
if (!empty($_GET['entity_type']))    $filters['entity_type']   = $_GET['entity_type'];
if (!empty($_GET['status']))         $filters['status']        = $_GET['status'];

$items = $repo->findAll($filters);

// Count total for pagination
$countFilters = $filters;
unset($countFilters['limit'], $countFilters['offset']);
$allItems = $repo->findAll($countFilters);
$totalItems = count($allItems);
$totalPages = max(1, ceil($totalItems / $limit));

// Status summary
$statusSummary = $repo->countByStatus($filters['target_system'] ?? 'woocommerce');

echo json_encode([
    'items'        => $items,
    'total_items'  => $totalItems,
    'page'         => $page,
    'total_pages'  => $totalPages,
    'status_summary' => $statusSummary,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
