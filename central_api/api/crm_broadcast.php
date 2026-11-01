<?php
// E:\proje\my_api\central_api\api\crm_broadcast.php
// API V4.0 - Bot Targeted Broadcaster with Variable Placeholders

require_once __DIR__ . '/cors.php';
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST");

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/MessengerService.php';

// Prevent timeout for large broadcasts
set_time_limit(0);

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
    $input = file_get_contents("php://input");
    $data = json_decode($input, true);
    
    if (!$data) {
        throw new Exception("ورودی نامعتبر است.");
    }

    $action = $data['action'] ?? 'count'; // count or send
    $messageTemplate = $data['message'] ?? '';
    $filters = $data['filters'] ?? [];

    if ($action === 'send' && empty($messageTemplate)) {
        throw new Exception("متن پیام برای ارسال الزامی است.");
    }

    $database = new Database();
    $db = $database->getConnection();

    // 1. Build Dynamic SQL Query
    $query = "SELECT chat_id, messenger_type, first_name, phone_number, region, user_type FROM telegram_users WHERE is_blocked = 0 AND onboard_step = 0";
    $params = [];

    // Filter by Messenger Platform
    if (!empty($filters['messenger_types']) && is_array($filters['messenger_types'])) {
        $inArr = [];
        foreach ($filters['messenger_types'] as $idx => $val) {
            $key = ":mt_" . $idx;
            $inArr[] = $key;
            $params[$key] = $val;
        }
        $query .= " AND messenger_type IN (" . implode(', ', $inArr) . ")";
    }

    // Filter by Gender
    if (!empty($filters['genders']) && is_array($filters['genders'])) {
        $inArr = [];
        foreach ($filters['genders'] as $idx => $val) {
            $key = ":gd_" . $idx;
            $inArr[] = $key;
            $params[$key] = $val;
        }
        $query .= " AND gender IN (" . implode(', ', $inArr) . ")";
    }

    // Filter by Region
    if (!empty($filters['regions']) && is_array($filters['regions'])) {
        $inArr = [];
        foreach ($filters['regions'] as $idx => $val) {
            $key = ":rg_" . $idx;
            $inArr[] = $key;
            $params[$key] = $val;
        }
        $query .= " AND region IN (" . implode(', ', $inArr) . ")";
    }

    // Filter by Buyer Type
    if (!empty($filters['user_types']) && is_array($filters['user_types'])) {
        $inArr = [];
        foreach ($filters['user_types'] as $idx => $val) {
            $key = ":ut_" . $idx;
            $inArr[] = $key;
            $params[$key] = $val;
        }
        $query .= " AND user_type IN (" . implode(', ', $inArr) . ")";
    }

    // Filter by Preferred Categories (stored as CSV)
    if (!empty($filters['preferred_categories']) && is_array($filters['preferred_categories'])) {
        $catConditions = [];
        foreach ($filters['preferred_categories'] as $idx => $val) {
            $key = ":cat_" . $idx;
            $catConditions[] = "preferred_categories LIKE " . $key;
            $params[$key] = "%" . $val . "%";
        }
        $query .= " AND (" . implode(' OR ', $catConditions) . ")";
    }

    // Filter by Preferred Sizes (stored as CSV)
    if (!empty($filters['preferred_sizes']) && is_array($filters['preferred_sizes'])) {
        $szConditions = [];
        foreach ($filters['preferred_sizes'] as $idx => $val) {
            $key = ":sz_" . $idx;
            $szConditions[] = "preferred_sizes LIKE " . $key;
            $params[$key] = "%" . $val . "%";
        }
        $query .= " AND (" . implode(' OR ', $szConditions) . ")";
    }

    // 2. Perform actions
    if ($action === 'count') {
        // Convert SELECT to COUNT query
        $countQuery = str_replace(
            "SELECT chat_id, messenger_type, first_name, phone_number, region, user_type", 
            "SELECT COUNT(*)", 
            $query
        );
        $stmt = $db->prepare($countQuery);
        $stmt->execute($params);
        $count = (int)$stmt->fetchColumn();

        echo json_encode([
            'success' => true,
            'count' => $count
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'send') {
        $stmt = $db->prepare($query);
        $stmt->execute($params);
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($users)) {
            echo json_encode([
                'success' => true,
                'sent_count' => 0,
                'message' => 'هیچ مخاطبی با مشخصات فیلتر شده یافت نشد.'
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $messenger = new MessengerService();
        $sentCount = 0;
        $failedCount = 0;

        foreach ($users as $u) {
            $chatId = $u['chat_id'];
            $platform = $u['messenger_type'];
            
            // Format variables
            $firstName = !empty($u['first_name']) ? $u['first_name'] : 'همراه عزیز';
            $lastName = 'گرامی'; // Since full name is stored in first_name, use default
            $phone = !empty($u['phone_number']) ? $u['phone_number'] : 'نامشخص';
            $region = !empty($u['region']) ? $u['region'] : 'نامشخص';
            
            $platformFarsi = 'تلگرام';
            if ($platform === 'bale') $platformFarsi = 'بله';
            elseif ($platform === 'rubika') $platformFarsi = 'روبیکا';

            // Replace variables
            $personalizedMessage = $messageTemplate;
            $personalizedMessage = str_replace('#اسم', $firstName, $personalizedMessage);
            $personalizedMessage = str_replace('#فامیلی', $lastName, $personalizedMessage);
            $personalizedMessage = str_replace('#تلفن', $phone, $personalizedMessage);
            $personalizedMessage = str_replace('#منطقه', $region, $personalizedMessage);
            $personalizedMessage = str_replace('#پلتفرم', $platformFarsi, $personalizedMessage);

            // Send via MessengerService
            $res = $messenger->sendMessage($personalizedMessage, $chatId, $platform, 'HTML');
            
            if ($res['success']) {
                $sentCount++;
            } else {
                $failedCount++;
            }

            // Small delay to prevent API flooding / rate limits
            usleep(50000); // 50ms delay
        }

        echo json_encode([
            'success' => true,
            'sent_count' => $sentCount,
            'failed_count' => $failedCount,
            'message' => "کمپین با موفقیت اجرا شد. تعداد ارسال موفق: {$sentCount}، ناموفق: {$failedCount}"
        ], JSON_UNESCAPED_UNICODE);
    }

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
}
?>
