<?php
/**
 * API دریافت لیست سفارشات
 * GET /api/orders.php?page=1&limit=25
 */

ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/cors.php';
header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../repositories/OrderRepository.php';
require_once __DIR__ . '/../repositories/OrderItemRepository.php';
require_once __DIR__ . '/../includes/RbacContext.php';

check_api_key([UI_API_KEY, WORDPRESS_PLUGIN_SECRET, LOCAL_AGENT_API_KEY]);

// --- Helper Function: Gregorian to Jalali (Dependency Free) ---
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

    return "$j_y/$j_m/$j_d - $time";
}

try {
    $database = new Database();
    $db = $database->getConnection();

    if ($db === null) {
        http_response_code(500);
        echo json_encode(["message" => "خطا در اتصال به دیتابیس."]);
        exit();
    }

    $rbac = RbacContext::fromRequest($db, false);
    if (!$rbac->isSystemContext()) {
        $rbac->requirePermission('orders_manage', ['oms_hub', 'snapp_orders'], 'شما مجوز مشاهده سفارشات را ندارید.');
    }

    $orderRepository = new OrderRepository($db);
    $orderItemRepository = new OrderItemRepository($db);

    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 25;
        $offset = ($page - 1) * $limit;

        if (isset($_GET['id'])) {
            $id = $_GET['id'];
            $order = $orderRepository->findById($id);
            
            if ($order) {
                $order['formatted_date'] = format_jalali_datetime($order['order_date']);
                $order['items'] = method_exists($orderItemRepository, 'findWithProductDetailsByOrderId') 
                    ? $orderItemRepository->findWithProductDetailsByOrderId((string)$order['id']) 
                    : $orderItemRepository->findByOrderId((string)$order['id']);
                http_response_code(200);
                echo json_encode($rbac->sanitizeOmsResponse($order, $db));
            } else {
                http_response_code(404);
                echo json_encode(["message" => "Order not found."]);
            }
        } elseif (isset($_GET['since_id'])) {
            // Delta Sync: Return only orders newer than since_id
            $sinceId = trim($_GET['since_id']);
            $orders = $orderRepository->findSinceId($sinceId, $limit);
            
            foreach ($orders as &$order) {
                $order['formatted_date'] = format_jalali_datetime($order['order_date']);
                $order['items'] = method_exists($orderItemRepository, 'findWithProductDetailsByOrderId') 
                    ? $orderItemRepository->findWithProductDetailsByOrderId((string)$order['id']) 
                    : $orderItemRepository->findByOrderId((string)$order['id']);
            }
            unset($order);

            http_response_code(200);
            echo json_encode($rbac->sanitizeOmsResponse([
                'data' => $orders,
                'delta' => true,
                'since_id' => $sinceId,
                'count' => count($orders)
            ], $db));
        } else {
            $orders = $orderRepository->findAll($limit, $offset);
            
            foreach ($orders as &$order) {
                $order['formatted_date'] = format_jalali_datetime($order['order_date']);
                $order['items'] = method_exists($orderItemRepository, 'findWithProductDetailsByOrderId') 
                    ? $orderItemRepository->findWithProductDetailsByOrderId((string)$order['id']) 
                    : $orderItemRepository->findByOrderId((string)$order['id']);
            }
            unset($order);

            $total = $orderRepository->countAll();
            
            http_response_code(200);
            echo json_encode($rbac->sanitizeOmsResponse([
                'data' => $orders,
                'pagination' => [
                    'current_page' => $page,
                    'per_page' => $limit,
                    'total_records' => $total,
                    'total_pages' => ceil($total / $limit)
                ]
            ], $db));
        }
    } else {
        http_response_code(405);
        echo json_encode(["message" => "Method not allowed."]);
    }
} catch (OmsDomainException $e) {
    http_response_code($e->getHttpStatus());
    echo json_encode(["success" => false, "error_code" => $e->getErrorCode(), "message" => $e->getMessage()]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["message" => "خطا: " . $e->getMessage()]);
}
?>