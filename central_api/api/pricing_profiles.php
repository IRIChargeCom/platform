<?php
/**
 * API پروفایل‌های قیمت‌گذاری
 * 
 * GET    ?action=list              → لیست پروفایل‌ها
 * GET    ?action=get&id=5          → جزئیات پروفایل
 * POST   action=create             → ایجاد پروفایل
 * POST   action=update             → ویرایش پروفایل
 * POST   action=delete             → حذف پروفایل
 * POST   action=toggle             → فعال/غیرفعال
 * POST   action=calculate          → محاسبه قیمت آزمایشی
 * POST   action=calculate_reverse  → استخراج قیمت ارزی از تومان
 */

header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../repositories/PricingProfileRepository.php';

check_api_key([UI_API_KEY]);

$database = new Database();
$db = $database->getConnection();
$repo = new PricingProfileRepository($db);

$action = $_GET['action'] ?? $_POST['action'] ?? 'list';
$input = json_decode(file_get_contents("php://input"), true) ?? $_POST;

try {
    switch ($action) {
        case 'list':
            $activeOnly = isset($_GET['active']);
            $profiles = $repo->findAll($activeOnly);
            echo json_encode(['success' => true, 'data' => $profiles], JSON_UNESCAPED_UNICODE);
            break;

        case 'get':
            $id = (int)($_GET['id'] ?? $input['id'] ?? 0);
            $profile = $repo->findById($id);
            if (!$profile) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'پروفایل یافت نشد.'], JSON_UNESCAPED_UNICODE);
                break;
            }
            echo json_encode(['success' => true, 'data' => $profile], JSON_UNESCAPED_UNICODE);
            break;

        case 'create':
            if (empty($input['name'])) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'نام پروفایل الزامی است.'], JSON_UNESCAPED_UNICODE);
                break;
            }
            $id = $repo->create($input);
            echo json_encode(['success' => true, 'message' => 'پروفایل ایجاد شد.', 'id' => $id], JSON_UNESCAPED_UNICODE);
            break;

        case 'update':
            $id = (int)($input['id'] ?? 0);
            if ($id <= 0 || empty($input['name'])) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'شناسه و نام الزامی است.'], JSON_UNESCAPED_UNICODE);
                break;
            }
            $repo->update($id, $input);
            echo json_encode(['success' => true, 'message' => 'پروفایل بروزرسانی شد.'], JSON_UNESCAPED_UNICODE);
            break;

        case 'delete':
            $id = (int)($input['id'] ?? 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'شناسه الزامی است.'], JSON_UNESCAPED_UNICODE);
                break;
            }
            $repo->delete($id);
            echo json_encode(['success' => true, 'message' => 'پروفایل حذف شد.'], JSON_UNESCAPED_UNICODE);
            break;

        case 'toggle':
            $id = (int)($input['id'] ?? 0);
            $active = (bool)($input['is_active'] ?? false);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'شناسه الزامی است.'], JSON_UNESCAPED_UNICODE);
                break;
            }
            $repo->toggleActive($id, $active);
            echo json_encode(['success' => true, 'message' => $active ? 'فعال شد.' : 'غیرفعال شد.'], JSON_UNESCAPED_UNICODE);
            break;

        case 'calculate':
            $profileId = (int)($input['profile_id'] ?? 0);
            $foreignPrice = (float)($input['foreign_price'] ?? 0);
            if ($profileId <= 0 || $foreignPrice <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'شناسه پروفایل و قیمت ارزی الزامی است.'], JSON_UNESCAPED_UNICODE);
                break;
            }
            $profile = $repo->findById($profileId);
            if (!$profile) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'پروفایل یافت نشد.'], JSON_UNESCAPED_UNICODE);
                break;
            }
            // Get exchange rate
            $stmt = $db->prepare("SELECT exchange_rate FROM currencies WHERE code = :code");
            $stmt->execute([':code' => $profile['currency_code']]);
            $profile['exchange_rate'] = $stmt->fetchColumn() ?: 1;

            $finalPrice = $repo->calculatePrice($profile, $foreignPrice);
            echo json_encode([
                'success' => true,
                'data' => [
                    'foreign_price' => $foreignPrice,
                    'currency' => $profile['currency_code'],
                    'exchange_rate' => $profile['exchange_rate'],
                    'final_toman_price' => $finalPrice,
                    'formatted' => number_format($finalPrice) . ' تومان',
                ]
            ], JSON_UNESCAPED_UNICODE);
            break;

        case 'calculate_reverse':
            $profileId = (int)($input['profile_id'] ?? 0);
            $finalTomanPrice = (float)($input['toman_price'] ?? 0);
            
            if ($profileId <= 0 || $finalTomanPrice <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'شناسه پروفایل و قیمت تومانی الزامی است.'], JSON_UNESCAPED_UNICODE);
                break;
            }
            $profile = $repo->findById($profileId);
            if (!$profile) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'پروفایل یافت نشد.'], JSON_UNESCAPED_UNICODE);
                break;
            }
            // Get exchange rate
            $stmt = $db->prepare("SELECT exchange_rate FROM currencies WHERE code = :code");
            $stmt->execute([':code' => $profile['currency_code']]);
            $profile['exchange_rate'] = $stmt->fetchColumn() ?: 1;

            $foreignPrice = $repo->calculateReversePrice($profile, $finalTomanPrice);
            echo json_encode([
                'success' => true,
                'data' => [
                    'toman_price' => $finalTomanPrice,
                    'currency' => $profile['currency_code'],
                    'exchange_rate' => $profile['exchange_rate'],
                    'foreign_price' => $foreignPrice
                ]
            ], JSON_UNESCAPED_UNICODE);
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
