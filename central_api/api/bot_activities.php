<?php
// E:\proje\my_api\central_api\api\bot_activities.php
// API V4.0 - Bot Live Activity Tracker and Dashboard Stats

require_once __DIR__ . '/cors.php';
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, DELETE");

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

// Auth Check
$apiKey = '';
if (isset($_SERVER['HTTP_X_API_KEY'])) {
    $apiKey = $_SERVER['HTTP_X_API_KEY'];
} elseif (function_exists('getallheaders')) {
    $headers = getallheaders();
    $apiKey = $headers['X-Api-Key'] ?? ($headers['x-api-key'] ?? '');
} else {
    $apiKey = $_GET['api_key'] ?? '';
}

if ($apiKey !== UI_API_KEY) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized: Invalid API Key']);
    exit;
}

try {
    $database = new Database();
    $db = $database->getConnection();
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 100;
        
        // 1. Get Live Stats (Today's counters)
        // Counters are calculated for today (Persian/Server local time)
        
        // Starts / New Registrations Today
        $stmtStart = $db->query("
            SELECT COUNT(DISTINCT chat_id) 
            FROM bot_activities 
            WHERE DATE(created_at) = CURDATE() 
              AND event_type IN ('join_start', 'register_complete')
        ");
        $startsToday = (int)$stmtStart->fetchColumn();

        // Inquiries Today
        $stmtInq = $db->query("
            SELECT COUNT(*) 
            FROM bot_activities 
            WHERE DATE(created_at) = CURDATE() 
              AND event_type IN ('stock_check_click', 'stock_check_complete', 'stock_check_start')
        ");
        $inquiriesToday = (int)$stmtInq->fetchColumn();

        // Order Trackings Today
        $stmtTrack = $db->query("
            SELECT COUNT(*) 
            FROM bot_activities 
            WHERE DATE(created_at) = CURDATE() 
              AND event_type IN ('order_track_auto', 'order_track_code', 'order_track_start')
        ");
        $trackingsToday = (int)$stmtTrack->fetchColumn();

        $stats = [
            'starts_today' => $startsToday,
            'inquiries_today' => $inquiriesToday,
            'trackings_today' => $trackingsToday
        ];

        // 2. Fetch recent events with dynamic limit
        $stmtEvents = $db->prepare("
            SELECT ba.*, 
                   COALESCE(tu.first_name, 'همراه جدید') as first_name, 
                   tu.phone_number, 
                   tu.username,
                   tu.user_type
            FROM bot_activities ba
            LEFT JOIN telegram_users tu ON ba.chat_id = tu.chat_id
            ORDER BY ba.created_at DESC
            LIMIT :limit
        ");
        $stmtEvents->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmtEvents->execute();
        $activities = $stmtEvents->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'success' => true,
            'stats' => $stats,
            'data' => $activities
        ], JSON_UNESCAPED_UNICODE);

    } elseif ($method === 'DELETE') {
        // Clear all activities or clear only old logs
        $days = isset($_GET['days']) ? (int)$_GET['days'] : 0;
        
        if ($days > 0) {
            $stmt = $db->prepare("DELETE FROM bot_activities WHERE created_at < NOW() - INTERVAL :days DAY");
            $stmt->bindParam(':days', $days, PDO::PARAM_INT);
            $stmt->execute();
            $message = "لاگ‌های قدیمی‌تر از $days روز با موفقیت پاک شدند.";
        } else {
            $db->exec("TRUNCATE TABLE bot_activities");
            $message = "تمام لاگ‌های فعالیت کاربران با موفقیت پاک‌سازی شدند.";
        }

        echo json_encode(['success' => true, 'message' => $message], JSON_UNESCAPED_UNICODE);
    }

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
}
?>
