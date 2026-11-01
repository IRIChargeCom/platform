<?php
/**
 * API دریافت سفارش جدید از کانال‌های فروش (مانند وب‌هوک ووکامرس)
 */

header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../models/Order.php';
require_once __DIR__ . '/../models/OrderItem.php';
require_once __DIR__ . '/../services/OrderService.php';

try {
    $raw_body = file_get_contents("php://input");

    // --- Authentication ---
    $isAuthenticated = false;
    $pachinSecret = $_SERVER['HTTP_X_PACHIN_SECRET'] ?? '';

    // 1. Check Internal Plugin Secret (allow either WORDPRESS_PLUGIN_SECRET or UI_API_KEY)
    if (!empty($pachinSecret)) {
        if (defined('WORDPRESS_PLUGIN_SECRET') && $pachinSecret === WORDPRESS_PLUGIN_SECRET) {
            $isAuthenticated = true;
        } elseif (defined('UI_API_KEY') && $pachinSecret === UI_API_KEY) {
            $isAuthenticated = true;
        }
    } 
    // 2. Check WooCommerce Webhook Signature
    else {
        $webhook_secret = defined('WOOCOMMERCE_WEBHOOK_SECRET') ? WOOCOMMERCE_WEBHOOK_SECRET : '';
        $signature = $_SERVER['HTTP_X_WC_WEBHOOK_SIGNATURE'] ?? '';

        if (!empty($webhook_secret) && !empty($signature)) {
            $calculated_signature = base64_encode(hash_hmac('sha256', $raw_body, $webhook_secret, true));
            if (hash_equals($signature, $calculated_signature)) {
                $isAuthenticated = true;
            }
        }
    }

    if (!$isAuthenticated) {
        http_response_code(401);
        echo json_encode(["message" => "Unauthorized access."]);
        exit();
    }
    // --- End of Authentication ---

    $database = new Database();
    $db = $database->getConnection();
    $service = new OrderService($db);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'POST') {
        $data = json_decode($raw_body);

        if (empty($data) || !isset($data->id) || !isset($data->line_items)) {
            http_response_code(400);
            echo json_encode(["message" => "داده‌های سفارش ناقص است."]);
            exit();
        }

        if ($service->createOrderFromWebhook($data)) {
            http_response_code(200);
            echo json_encode(["message" => "سفارش با موفقیت دریافت شد."]);
        } else {
            http_response_code(500);
            echo json_encode(["message" => "خطا در پردازش سفارش."]);
        }
    } else {
        http_response_code(405);
        echo json_encode(["message" => "متد درخواست نامعتبر است."]);
    }

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["message" => "خطای داخلی سرور: " . $e->getMessage()]);
}
?>