<?php
/**
 * API مدیریت نرخ ارز (Currency Dashboard API)
 * 
 * GET  /api/currencies.php           → لیست تمام ارزها و نرخ‌ها
 * PUT  /api/currencies.php           → آپدیت نرخ ارز + تریگر محاسبه مجدد قیمت‌ها
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/auth_check.php';
check_api_key([UI_API_KEY]);
require_once __DIR__ . '/../services/CurrencyService.php';

try {
    $db = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $service = new CurrencyService($db);
    $method = $_SERVER['REQUEST_METHOD'];

    // ── GET: لیست ارزها ──
    if ($method === 'GET') {
        $currencies = $service->listAll();
        echo json_encode(['success' => true, 'data' => $currencies], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ── PUT: آپدیت نرخ ارز + تریگر قیمت‌گذاری ──
    if ($method === 'PUT') {
        $input = json_decode(file_get_contents('php://input'), true);
        $code = trim($input['code'] ?? '');
        $rate = (float)($input['exchange_rate'] ?? 0);
        $applyDownward = (bool)($input['apply_downward'] ?? false);

        if (empty($code) || $rate <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'کد ارز و نرخ تبدیل الزامی است.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $result = $service->updateRateAndReprice($code, $rate, $applyDownward);
        echo json_encode([
            'success' => true,
            'message' => "نرخ {$code} به {$rate} تومان آپدیت شد.",
            'data'    => $result,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed'], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
