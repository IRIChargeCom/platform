<?php
/**
 * API بسته‌های عمده (LPN / Warehouse)
 * 
 * GET    /api/bulk_packs.php                  → لیست بسته‌ها
 * GET    /api/bulk_packs.php?id=5             → جزئیات بسته
 * GET    /api/bulk_packs.php?scan=LPN-xxx     → اسکن بارکد
 * GET    /api/bulk_packs.php?stats=1&wid=2    → آمار انبار
 * GET    /api/bulk_packs.php?generate_uid=1&product_id=5 → تولید LPN هوشمند
 * POST   /api/bulk_packs.php                  → ثبت بسته جدید
 * PUT    /api/bulk_packs.php                  → آپدیت بسته
 * POST   /api/bulk_packs.php?action=decompose → باز کردن بسته
 * POST   /api/bulk_packs.php?action=sell      → فروش بسته عمده (با فاکتور)
 * POST   /api/bulk_packs.php?action=split     → شکستن بسته مادر به فرزندان
 * POST   /api/bulk_packs.php?action=deduct_single → فروش تکی سریع از بسته
 * DELETE /api/bulk_packs.php?id=5             → حذف نرم
 */

header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/BulkPackService.php';

check_api_key([UI_API_KEY]);

$database = new Database();
$db = $database->getConnection();
$service = new BulkPackService($db);

$method = $_SERVER['REQUEST_METHOD'];

try {
    // ==================== GET ====================
    if ($method === 'GET') {

        // اسکن بارکد
        if (isset($_GET['scan'])) {
            $pack = $service->scanPack($_GET['scan']);
            if ($pack) {
                echo json_encode(['success' => true, 'data' => $pack], JSON_UNESCAPED_UNICODE);
            } else {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'بسته‌ای با این بارکد یافت نشد.'], JSON_UNESCAPED_UNICODE);
            }
            exit;
        }

        // آمار انبار
        if (isset($_GET['stats'])) {
            $wid = (int)($_GET['wid'] ?? $_GET['warehouse_id'] ?? 0);
            if ($wid <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'شناسه انبار الزامی است.'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $stats = $service->getWarehouseStats($wid);
            echo json_encode(['success' => true, 'data' => $stats], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // تولید بارکد جدید (هوشمند)
        if (isset($_GET['generate_uid'])) {
            $prefix = $_GET['prefix'] ?? '';
            $productId = isset($_GET['product_id']) ? (int)$_GET['product_id'] : null;
            $bulkProductId = isset($_GET['bulk_product_id']) ? (int)$_GET['bulk_product_id'] : null;
            echo json_encode(['success' => true, 'pack_uid' => $service->generatePackUid($prefix, $productId, $bulkProductId)], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // جزئیات بسته
        if (isset($_GET['id'])) {
            $pack = $service->scanPack(''); // ابتدا fallback
            // اگر id داده شده، از findById استفاده کن
            $packRepo = new BulkPackRepository($db);
            $pack = $packRepo->findById((int)$_GET['id']);
            if ($pack) {
                $pack['items'] = $packRepo->getPackItems($pack['id']);
                echo json_encode(['success' => true, 'data' => $pack], JSON_UNESCAPED_UNICODE);
            } else {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'بسته یافت نشد.'], JSON_UNESCAPED_UNICODE);
            }
            exit;
        }

        // لیست بسته‌ها
        $filters = [];
        if (!empty($_GET['warehouse_id'])) $filters['warehouse_id'] = (int)$_GET['warehouse_id'];
        if (!empty($_GET['product_id']))   $filters['product_id'] = (int)$_GET['product_id'];
        if (!empty($_GET['status']))       $filters['status'] = $_GET['status'];
        if (!empty($_GET['search']))       $filters['search'] = $_GET['search'];

        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = max(1, min(100, (int)($_GET['per_page'] ?? 20)));

        $result = $service->listPacks($filters, $page, $perPage);
        echo json_encode(['success' => true] + $result, JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ==================== POST ====================
    if ($method === 'POST') {
        $input = json_decode(file_get_contents("php://input"), true);
        if (!$input) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'داده ورودی نامعتبر.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $action = $_GET['action'] ?? $input['action'] ?? 'create';

        // --- باز کردن بسته ---
        if ($action === 'decompose') {
            $packId = (int)($input['pack_id'] ?? 0);
            if ($packId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'شناسه بسته الزامی است.'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $result = $service->decomposePack($packId);
            echo json_encode(['success' => true, 'message' => 'بسته با موفقیت باز شد.', 'data' => $result], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // --- فروش بسته عمده (با فاکتور) ---
        if ($action === 'sell') {
            $packId = (int)($input['pack_id'] ?? 0);
            $version = (int)($input['version'] ?? 0);
            if ($packId <= 0 || $version <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'شناسه بسته و نسخه الزامی است.'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $customerName = $input['customer_name'] ?? '';
            $description = $input['description'] ?? '';
            
            $result = $service->sellWholePack($packId, $version, $customerName, $description);
            echo json_encode(['success' => true, 'message' => 'بسته با موفقیت فروخته شد.', 'data' => $result], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // --- شکستن بسته (Split) ---
        if ($action === 'split') {
            $parentPackId = (int)($input['pack_id'] ?? 0);
            $children = $input['children'] ?? [];
            if ($parentPackId <= 0 || empty($children)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'شناسه بسته والد و لیست فرزندان الزامی است.'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $result = $service->splitPack($parentPackId, $children);
            echo json_encode(['success' => true, 'message' => 'بسته با موفقیت شکسته شد.', 'data' => $result], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // --- فروش تکی سریع از بسته ---
        if ($action === 'deduct_single') {
            $packId = (int)($input['pack_id'] ?? 0);
            $size   = trim($input['size'] ?? '');
            $color  = trim($input['color'] ?? '');
            $qty    = (int)($input['quantity'] ?? 1);
            if ($packId <= 0 || empty($size) || empty($color)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'شناسه بسته، سایز و رنگ الزامی است.'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $result = $service->deductSingleItem($packId, $size, $color, $qty);
            echo json_encode(['success' => true, 'message' => 'کسر تکی از بسته انجام شد.', 'data' => $result], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // --- ثبت بسته جدید ---
        $required = ['pack_uid', 'warehouse_id', 'initial_quantity', 'calculated_toman_price'];
        foreach ($required as $field) {
            if (empty($input[$field]) && $input[$field] !== 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => "فیلد {$field} الزامی است."], JSON_UNESCAPED_UNICODE);
                exit;
            }
        }

        if (empty($input['product_id']) && empty($input['bulk_product_id'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => "ورود حداقل یکی از ویژگی‌های محصول تکی یا محصول عمده مستقل الزامی است."], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $items = $input['items'] ?? [];
        unset($input['items'], $input['action']);

        $pack = $service->registerPack($input, $items);
        http_response_code(201);
        echo json_encode(['success' => true, 'message' => 'بسته با موفقیت ثبت شد.', 'data' => $pack], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ==================== DELETE ====================
    if ($method === 'DELETE') {
        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'شناسه بسته الزامی است.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $packRepo = new BulkPackRepository($db);
        $packRepo->softDelete($id);
        echo json_encode(['success' => true, 'message' => 'بسته حذف شد.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // متد غیرمجاز
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'متد غیرمجاز.'], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
?>
