<?php
// central_api/api/manual_invoices_list.php

header("Content-Type: application/json; charset=UTF-8");
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/OrderService.php';

check_api_key([UI_API_KEY]);

try {
    $database = new Database();
    $db = $database->getConnection();
    $orderService = new OrderService($db);

    $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 20;
    $offset = ($page - 1) * $limit;

    // دریافت داده‌ها از طریق سرویس
    $result = $orderService->getManualOrders($limit, $offset);
    $orders = $result['data'];
    $total = $result['total'];

    // --- Helper Functions (Copied to avoid including executable orders.php) ---
    if (!function_exists('gregorian_to_jalali')) {
        function gregorian_to_jalali($gy, $gm, $gd, $mod = '') {
            $g_d_m = array(0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334);
            if ($gy > 1600) {
                $jy = 979;
                $gy -= 1600;
            } else {
                $jy = 0;
                $gy -= 621;
            }
            $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
            $days = (365 * $gy) + ((int)(($gy2 + 3) / 4)) - ((int)(($gy2 + 99) / 100)) + ((int)(($gy2 + 399) / 400)) - 80 + $gd + $g_d_m[$gm - 1];
            $jy += 33 * ((int)($days / 12053));
            $days %= 12053;
            $jy += 4 * ((int)($days / 1461));
            $days %= 1461;
            if ($days > 365) {
                $jy += (int)(($days - 1) / 365);
                $days = ($days - 1) % 365;
            }
            $jm = ($days < 186) ? 1 + (int)($days / 31) : 7 + (int)(($days - 186) / 30);
            $jd = 1 + (($days < 186) ? ($days % 31) : (($days - 186) % 30));
            return ($mod == '') ? array($jy, $jm, $jd) : $jy . $mod . $jm . $mod . $jd;
        }
    }

    if (!function_exists('format_jalali_datetime')) {
        function format_jalali_datetime($mysql_datetime) {
            if (empty($mysql_datetime) || $mysql_datetime === '0000-00-00 00:00:00' || $mysql_datetime === '0000-00-00') {
                return 'نامعتبر';
            }
            $timestamp = strtotime($mysql_datetime);
            if ($timestamp === false) return 'نامعتبر';
            $g_y = date('Y', $timestamp);
            $g_m = date('n', $timestamp);
            $g_d = date('j', $timestamp);
            $time = date('H:i', $timestamp);
            list($j_y, $j_m, $j_d) = gregorian_to_jalali($g_y, $g_m, $g_d);
            $j_m = str_pad($j_m, 2, '0', STR_PAD_LEFT);
            $j_d = str_pad($j_d, 2, '0', STR_PAD_LEFT);
            return "$j_y/$j_m/$j_d $time";
        }
    }
    // -----------------------------------------------------------

    foreach ($orders as &$order) {
        $order['formatted_date'] = format_jalali_datetime($order['order_date']);
        // وضعیت فارسی
        $statusMap = [
            'pending_approval' => 'در انتظار تایید',
            'processing' => 'ارسال شده به حسابداری',
            'completed' => 'تکمیل شده',
            'cancelled' => 'لغو شده'
        ];
        $order['status_label'] = $statusMap[$order['current_status']] ?? $order['current_status'];
    }

    echo json_encode([
        'success' => true,
        'data' => $orders,
        'pagination' => [
            'total' => $total,
            'page' => $page,
            'pages' => ceil($total / $limit)
        ]
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>