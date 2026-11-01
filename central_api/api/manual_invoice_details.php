<?php
// central_api/api/manual_invoice_details.php
// Returns details only for a manually-created Pachin invoice (channel_id = 99).

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-Api-Key");

require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../repositories/OrderRepository.php';
require_once __DIR__ . '/../repositories/OrderItemRepository.php';

check_api_key([UI_API_KEY]);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'Method not allowed.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$orderId = trim((string)($_GET['order_id'] ?? ''));
if ($orderId === '' || strlen($orderId) > 100) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'پارامتر order_id نامعتبر است.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function manual_invoice_gregorian_to_jalali(int $gy, int $gm, int $gd): array {
    $gDaysInMonth = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
    if ($gy > 1600) {
        $jy = 979;
        $gy -= 1600;
    } else {
        $jy = 0;
        $gy -= 621;
    }

    $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
    $days = (365 * $gy)
        + (int)(($gy2 + 3) / 4)
        - (int)(($gy2 + 99) / 100)
        + (int)(($gy2 + 399) / 400)
        - 80 + $gd + $gDaysInMonth[$gm - 1];

    $jy += 33 * (int)($days / 12053);
    $days %= 12053;
    $jy += 4 * (int)($days / 1461);
    $days %= 1461;

    if ($days > 365) {
        $jy += (int)(($days - 1) / 365);
        $days = ($days - 1) % 365;
    }

    $jm = ($days < 186) ? 1 + (int)($days / 31) : 7 + (int)(($days - 186) / 30);
    $jd = 1 + (($days < 186) ? ($days % 31) : (($days - 186) % 30));

    return [$jy, $jm, $jd];
}

function manual_invoice_format_jalali_datetime(?string $value): string {
    if (empty($value) || $value === '0000-00-00 00:00:00' || $value === '0000-00-00') {
        return 'نامعتبر';
    }

    $timestamp = strtotime($value);
    if ($timestamp === false) {
        return 'نامعتبر';
    }

    [$jy, $jm, $jd] = manual_invoice_gregorian_to_jalali(
        (int)date('Y', $timestamp),
        (int)date('n', $timestamp),
        (int)date('j', $timestamp)
    );

    return sprintf('%d/%02d/%02d %s', $jy, $jm, $jd, date('H:i', $timestamp));
}

try {
    $database = new Database();
    $db = $database->getConnection();
    if (!$db) {
        throw new RuntimeException('اتصال به پایگاه داده برقرار نشد.');
    }

    $orderRepository = new OrderRepository($db);
    $itemRepository = new OrderItemRepository($db);

    $order = $orderRepository->findById($orderId);

    // Do not expose unrelated channel orders from the manual-invoice detail endpoint.
    if (!$order || (int)($order['channel_id'] ?? 0) !== 99) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'فاکتور دستی پیدا نشد.'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $order['formatted_date'] = manual_invoice_format_jalali_datetime(
        isset($order['order_date']) ? (string)$order['order_date'] : null
    );
    $order['items'] = $itemRepository->findWithProductDetailsByOrderId((string)$order['id']);

    $statusMap = [
        'pending_approval' => 'در انتظار تأیید',
        'processing' => 'ارسال شده به حسابداری',
        'completed' => 'تکمیل شده',
        'cancelled' => 'لغو شده'
    ];
    $order['status_label'] = $statusMap[$order['current_status']] ?? (string)$order['current_status'];
    $order['items_count'] = count($order['items']);

    echo json_encode([
        'success' => true,
        'data' => $order
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

} catch (Throwable $e) {
    error_log('manual_invoice_details.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'خطا در دریافت جزئیات فاکتور.'
    ], JSON_UNESCAPED_UNICODE);
}
