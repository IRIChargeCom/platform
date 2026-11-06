<?php
/**
 * ===================================================================
 * API صدور فاکتور دستی (Manual Invoice Creation API)
 * ===================================================================
 * 
 * این API به هوش مصنوعی یا کلاینت‌های دیگر اجازه می‌دهد یک پیش‌فاکتور صادر کنند.
 * 
 * رفتار سیستم بر اساس نوع انبار:
 * 1. انبار متصل به حسابداری: دستور کسر موجودی و ثبت پیش‌فاکتور به صورت خودکار به سیستم حسابداری ارسال می‌شود.
 * 2. انبار غیرمتصل: سفارش در وضعیت "در انتظار تایید" ذخیره می‌شود تا اپراتور در پنل پاچین آن را تایید کند.
 * 
 * متد: POST
 * ورودی JSON:
 * {
 *   "customer_name": "نام مشتری (اختیاری)",
 *   "customer_id": 123 (اختیاری),
 *   "description": "توضیحات فاکتور",
 *   "items": [
 *     {
 *       "sku": "SHM-10-10-40",
 *       "quantity": 2,
 *       "price": 1500000,
 *       "warehouse_id": 1  // اگر ارسال نشود، از انبار پیش‌فرض کالا استفاده می‌شود
 *     }
 *   ]
 * }
 */

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST");

require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/OrderService.php';

// احراز هویت (کلید UI یا هر کلید مجاز دیگری)
check_api_key([UI_API_KEY]);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Method Not Allowed"]);
    exit();
}

try {
    $input = json_decode(file_get_contents('php://input'), true);

    if (empty($input['items']) || !is_array($input['items'])) {
        throw new Exception("لیست آیتم‌ها (items) الزامی است.");
    }

    $database = new Database();
    $db = $database->getConnection();
    $orderService = new OrderService($db);

    // آماده‌سازی داده‌ها برای سرویس
    $orderData = [
        'customer_id' => $input['customer_id'] ?? null,
        'description' => $input['description'] ?? 'Manual Invoice via AI',
        'invoice_date' => $input['invoice_date'] ?? null,
        'items' => $input['items']
        // ID سفارش به صورت خودکار در سرویس تولید می‌شود
    ];

    $result = $orderService->createManualOrder($orderData);

    http_response_code(201);
    echo json_encode([
        "success" => true,
        "message" => "سفارش(های) شما با موفقیت ثبت شد.",
        "order_ids" => $result['order_ids'],
        "details" => $result['messages']
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "خطا در ثبت سفارش: " . $e->getMessage()
    ]);
}
?>
