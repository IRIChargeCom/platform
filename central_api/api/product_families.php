<?php
/**
 * API خانواده محصولات
 * 
 * GET    ?action=list                → لیست خانواده‌ها
 * GET    ?action=get&id=5            → جزئیات + اعضا
 * POST   action=create              → ایجاد خانواده
 * POST   action=update              → ویرایش خانواده
 * POST   action=delete              → حذف خانواده
 * POST   action=add_member          → افزودن عضو
 * POST   action=remove_member       → حذف عضو
 */

header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../repositories/ProductFamilyRepository.php';

check_api_key([UI_API_KEY]);

$database = new Database();
$db = $database->getConnection();
$repo = new ProductFamilyRepository($db);

$action = $_GET['action'] ?? $_POST['action'] ?? 'list';
$input = json_decode(file_get_contents("php://input"), true) ?? $_POST;

try {
    switch ($action) {
        case 'list':
            $filters = [];
            if (!empty($_GET['brand_id'])) $filters['brand_id'] = (int)$_GET['brand_id'];
            if (!empty($_GET['search'])) $filters['search'] = $_GET['search'];
            $page = max(1, (int)($_GET['page'] ?? 1));
            $perPage = 30;
            $offset = ($page - 1) * $perPage;

            $families = $repo->findAll($filters, $perPage, $offset);
            $total = $repo->countAll($filters);
            echo json_encode([
                'success' => true,
                'data' => $families,
                'pagination' => [
                    'current_page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                    'total_pages' => ceil($total / $perPage),
                ]
            ], JSON_UNESCAPED_UNICODE);
            break;

        case 'get':
            $id = (int)($_GET['id'] ?? $input['id'] ?? 0);
            $family = $repo->findById($id);
            if (!$family) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'خانواده یافت نشد.'], JSON_UNESCAPED_UNICODE);
                break;
            }
            $family['members'] = $repo->getMembers($id);
            echo json_encode(['success' => true, 'data' => $family], JSON_UNESCAPED_UNICODE);
            break;

        case 'create':
            $name = $input['name'] ?? '';
            $brandId = !empty($input['brand_id']) ? (int)$input['brand_id'] : null;
            if (empty($name)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'نام خانواده الزامی است.'], JSON_UNESCAPED_UNICODE);
                break;
            }
            $id = $repo->create($name, $brandId);
            echo json_encode(['success' => true, 'message' => 'خانواده ایجاد شد.', 'id' => $id], JSON_UNESCAPED_UNICODE);
            break;

        case 'update':
            $id = (int)($input['id'] ?? 0);
            $name = $input['name'] ?? '';
            $brandId = !empty($input['brand_id']) ? (int)$input['brand_id'] : null;
            if ($id <= 0 || empty($name)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'شناسه و نام الزامی است.'], JSON_UNESCAPED_UNICODE);
                break;
            }
            $repo->update($id, $name, $brandId);
            echo json_encode(['success' => true, 'message' => 'خانواده بروزرسانی شد.'], JSON_UNESCAPED_UNICODE);
            break;

        case 'delete':
            $id = (int)($input['id'] ?? 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'شناسه الزامی است.'], JSON_UNESCAPED_UNICODE);
                break;
            }
            $repo->delete($id);
            echo json_encode(['success' => true, 'message' => 'خانواده حذف شد.'], JSON_UNESCAPED_UNICODE);
            break;

        case 'add_member':
            $familyId = (int)($input['family_id'] ?? 0);
            $productId = !empty($input['product_id']) ? (int)$input['product_id'] : null;
            $bulkPackId = !empty($input['bulk_pack_id']) ? (int)$input['bulk_pack_id'] : null;
            $modelLabel = $input['model_label'] ?? null;
            $sizeRange = $input['size_range'] ?? null;

            if ($familyId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'شناسه خانواده الزامی است.'], JSON_UNESCAPED_UNICODE);
                break;
            }
            $memberId = $repo->addMember($familyId, $productId, $bulkPackId, $modelLabel, $sizeRange);
            echo json_encode(['success' => true, 'message' => 'عضو اضافه شد.', 'member_id' => $memberId], JSON_UNESCAPED_UNICODE);
            break;

        case 'remove_member':
            $memberId = (int)($input['member_id'] ?? 0);
            if ($memberId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'شناسه عضو الزامی است.'], JSON_UNESCAPED_UNICODE);
                break;
            }
            $repo->removeMember($memberId);
            echo json_encode(['success' => true, 'message' => 'عضو حذف شد.'], JSON_UNESCAPED_UNICODE);
            break;

        default:
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'اکشن نامعتبر.'], JSON_UNESCAPED_UNICODE);
    }

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
?>
