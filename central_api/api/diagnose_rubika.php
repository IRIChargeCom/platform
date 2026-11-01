<?php
// E:\proje\my_api\central_api\api\diagnose_rubika.php
// Diagnostic tool for Rubika bot integration

ini_set('display_errors', 1);
error_reporting(E_ALL);
header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/MessengerService.php';

$providedKey = $_GET['key'] ?? '';
if ($providedKey !== UI_API_KEY) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Access Denied']);
    exit;
}

try {
    $database = new Database();
    $db = $database->getConnection();
    
    $diagnostics = [];

    // 1. Check Database Schema for telegram_users
    $stmt = $db->query("SHOW COLUMNS FROM `telegram_users` LIKE 'chat_id'");
    $col = $stmt->fetch(PDO::FETCH_ASSOC);
    $diagnostics['schema']['telegram_users_chat_id_type'] = $col['Type'] ?? 'Not Found';

    // 2. Check Database Schema for bot_activities
    $stmt = $db->query("SHOW COLUMNS FROM `bot_activities` LIKE 'chat_id'");
    $col = $stmt->fetch(PDO::FETCH_ASSOC);
    $diagnostics['schema']['bot_activities_chat_id_type'] = $col['Type'] ?? 'Not Found';

    // 3. Check for users with chat_id = '0'
    $stmt = $db->query("SELECT COUNT(*) FROM `telegram_users` WHERE `chat_id` = '0'");
    $diagnostics['data']['users_with_id_zero'] = (int)$stmt->fetchColumn();

    // 4. Check for the specific Rubika user
    $rubikaChatId = 'b0pHAl0h9V06934a3486284c8ccaad7c';
    $stmt = $db->prepare("SELECT * FROM `telegram_users` WHERE `chat_id` = :id");
    $stmt->execute(['id' => $rubikaChatId]);
    $userRow = $stmt->fetch(PDO::FETCH_ASSOC);
    $diagnostics['data']['rubika_user_row'] = $userRow ? [
        'id' => $userRow['id'],
        'chat_id' => $userRow['chat_id'],
        'onboard_step' => $userRow['onboard_step'],
        'phone_number' => $userRow['phone_number'],
        'messenger_type' => $userRow['messenger_type'] ?? 'N/A'
    ] : 'User Not Found';

    // 5. Test sending message to Rubika
    $messenger = new MessengerService();
    $testMsg = "👋 تست تشخیصی سیستم روبیکا\n\nاگر این پیام را دریافت کردید، اتصال خروجی هاست به روبیکا برقرار است.";
    
    $sendResult = $messenger->sendMessage($testMsg, $rubikaChatId, 'rubika', 'HTML');
    $diagnostics['api_test']['send_message_result'] = $sendResult;

    // Test 6: Send message with Chat Keypad (Object)
    $kb = [
        'keyboard' => [
            [[
                'text' => '📱 تست کیبورد شیء',
                'request_contact' => true
            ]]
        ],
        'resize_keyboard' => true,
        'one_time_keyboard' => true
    ];
    $sendObjectResult = $messenger->sendMessage("تست ارسال کیبورد به صورت شیء JSON", $rubikaChatId, 'rubika', 'HTML', $kb);
    $diagnostics['api_test']['send_keyboard_object_result'] = $sendObjectResult;

    // Test 7: Send message with Chat Keypad (Stringified JSON inside payload)
    $rubikaToken = RUBIKA_BOT_TOKEN;
    $url = "https://botapi.rubika.ir/v3/{$rubikaToken}/sendMessage";
    $rubikaKeyboard = [
        'chat_keypad' => [
            'rows' => [
                [
                    'buttons' => [
                        [
                            'id' => 'phone_test_1',
                            'type' => 'AskMyPhoneNumber',
                            'button_text' => '📱 تست کیبورد رشته‌ای'
                        ]
                    ]
                ]
            ],
            'resize_keyboard' => true,
            'one_time_keyboard' => true
        ]
    ];
    
    $payloadString = [
        'chat_id' => $rubikaChatId,
        'text' => 'تست ارسال کیبورد به صورت رشته JSON کدگذاری شده',
        'chat_keypad' => json_encode($rubikaKeyboard['chat_keypad'])
    ];
    
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payloadString));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    $responseString = curl_exec($ch);
    $httpCodeString = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    $diagnostics['api_test']['send_keyboard_string_result'] = [
        'http_code' => $httpCodeString,
        'response' => json_decode($responseString, true) ?: $responseString
    ];

    echo json_encode([
        'success' => true,
        'diagnostics' => $diagnostics
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString()
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}
?>
