<?php
/**
 * api_purchase_order_action.php
 * ----------------------------
 * اکشن ثبت رسید خرید (Purchase Order) از ویزارد رابط کاربری.
 * این فایل در پوشه pachin_ui قرار دارد و مانند سایر اکشن‌های فرم‌های UI،
 * با Session احراز هویت می‌کند (نه API Key).
 *
 * وابستگی‌ها:
 *   - api_client.php    : کانفیگ پایه, توابع کمکی API
 *   - PurchaseOrderService.php  : منطق ثبت فاکتور خرید
 *
 * مسیر: /pachin_ui/api_purchase_order_action.php
 */

// --- محافظت از خروجی JSON ---
// جلوگیری از آلوده شدن JSON خروجی با Warning/Notice های PHP
ini_set('display_errors', 0);
error_reporting(0);
ob_start(); // شروع بافر خروجی

// --- مدیریت Session ---
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// --- لود وابستگی‌های UI ---
require_once __DIR__ . '/api_client.php'; // این فایل config.php پوشه pachin_ui را لود می‌کند

// --- هدر JSON ---
header('Content-Type: application/json; charset=UTF-8');

// --- احراز هویت ---
// مانند سایر فرم‌های UI، با Session چک می‌کنیم
if (!isset($_SESSION['user_logged_in']) || $_SESSION['user_logged_in'] !== true) {
    ob_end_clean();
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'دسترسی غیرمجاز. لطفاً ابتدا وارد شوید.']);
    exit;
}

// --- دریافت و اعتبارسنجی JSON ورودی ---
$rawInput = file_get_contents('php://input');
$payload  = json_decode($rawInput, true);

if (!$payload || json_last_error() !== JSON_ERROR_NONE) {
    ob_end_clean();
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'داده ارسالی معتبر نیست (Invalid JSON).']);
    exit;
}

// --- استخراج فیلدها ---
$warehouse_id         = isset($payload['warehouse_id']) ? (int)$payload['warehouse_id'] : 0;
$supplier_name        = trim($payload['supplier_name'] ?? '');
$supplier_invoice_ref = trim($payload['supplier_invoice_ref'] ?? '');
$notes                = trim($payload['notes'] ?? '');
$items                = $payload['items'] ?? [];

if ($warehouse_id <= 0 || empty($items)) {
    ob_end_clean();
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'شناسه انبار یا لیست اقلام نامعتبر است.']);
    exit;
}

// --- منطق اصلی ثبت فاکتور ---
try {
    
    // اتصال به دیتابیس - کانفیگ از central_api/config/config.php خوانده می‌شود
    // توجه: این فایل را نمی‌توانیم دوباره require_once کنیم چون UI_API_KEY قبلاً توسط
    // api_client.php تعریف شده. پس مستقیماً از ثابت‌های از پیش تعریف‌شده استفاده می‌کنیم.
    //
    // ثابت‌های DB_HOST, DB_NAME, DB_USER, DB_PASS در central_api/config/config.php تعریف
    // شده‌اند اما توسط api_client.php لود نشده‌اند. پس آن‌ها را یک بار با بررسی تعریف لود می‌کنیم.
    if (!defined('DB_HOST')) {
        require_once __DIR__ . '/../central_api/config/config.php';
    }
    
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER,
        DB_PASS
    );
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // بررسی نوع انبار (آیا به حسابداری متصل است یا خیر)
    $stmt = $pdo->prepare("SELECT is_linked_to_accounting FROM warehouses WHERE id = ? LIMIT 1");
    $stmt->execute([$warehouse_id]);
    $warehouse = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$warehouse) {
        throw new Exception("انبار با شناسه {$warehouse_id} یافت نشد.");
    }
    $isLinked = (bool)$warehouse['is_linked_to_accounting'];

    // لود سرویس و ریپازیتوری مورد نیاز از لایه مرکزی
    require_once __DIR__ . '/../central_api/repositories/InventoryRepository.php';
    require_once __DIR__ . '/../central_api/repositories/PurchaseOrderRepository.php';
    require_once __DIR__ . '/../central_api/services/PurchaseOrderService.php';

    // ایجاد سرویس و ثبت رسید خرید
    $poService = new PurchaseOrderService($pdo);
    $poId      = $poService->createRetailPurchaseOrder(
        $warehouse_id,
        $supplier_name,
        $supplier_invoice_ref,
        $notes,
        $items,
        $isLinked
    );

    // ارسال پاسخ موفقیت‌آمیز
    ob_end_clean();
    echo json_encode([
        'success'   => true,
        'message'   => 'رسید خرید با موفقیت ثبت شد.',
        'po_id'     => $poId,
        'status'    => $isLinked ? 'pending_sync' : 'local_only'
    ]);

} catch (PDOException $e) {
    ob_end_clean();
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'خطای دیتابیس: ' . $e->getMessage()]);
} catch (Exception $e) {
    ob_end_clean();
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'خطا در ثبت رسید خرید: ' . $e->getMessage()]);
}
?>
