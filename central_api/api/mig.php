<?php
// E:\proje\my_api\central_api\api\mig_007_varchar_chat_ids.php
// Migration V0.7 - Change Chat ID datatypes to VARCHAR(100) to support Rubika string IDs

ini_set('display_errors', 1);
error_reporting(E_ALL);

header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

try {
    $database = new Database();
    $db = $database->getConnection();

    // 1. Alter telegram_users table chat_id to VARCHAR(100)
    $db->exec("ALTER TABLE `telegram_users` MODIFY COLUMN `chat_id` VARCHAR(100) NOT NULL");
    
    // 2. Alter bot_activities table chat_id to VARCHAR(100)
    $db->exec("ALTER TABLE `bot_activities` MODIFY COLUMN `chat_id` VARCHAR(100) NOT NULL");
    
    // 3. Alter telegram_referrals table referrer_chat_id and referred_chat_id to VARCHAR(100)
    $db->exec("ALTER TABLE `telegram_referrals` MODIFY COLUMN `referrer_chat_id` VARCHAR(100) NOT NULL");
    $db->exec("ALTER TABLE `telegram_referrals` MODIFY COLUMN `referred_chat_id` VARCHAR(100) NOT NULL");
    
    // 4. Alter telegram_rewards table chat_id to VARCHAR(100)
    $db->exec("ALTER TABLE `telegram_rewards` MODIFY COLUMN `chat_id` VARCHAR(100) NOT NULL");

    // Clean up any row in telegram_users with chat_id = '0' if it was accidentally inserted during failed tests
    $db->exec("DELETE FROM `telegram_users` WHERE `chat_id` = '0'");
    $db->exec("DELETE FROM `bot_activities` WHERE `chat_id` = '0'");

    echo json_encode([
        'success' => true,
        'message' => 'تغییر نوع داده ستون‌های chat_id به VARCHAR(100) با موفقیت انجام شد تا ربات روبیکا بدون مشکل کار کند. ✅'
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString()
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
}
?>
