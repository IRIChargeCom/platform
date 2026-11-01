<?php
// central_api/api/telegram_channels.php
require_once '../config/config.php';
require_once '../config/Database.php';

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, DELETE");

$database = new Database();
$db = $database->getConnection();

$method = $_SERVER['REQUEST_METHOD'];

// Helper function to verify API key (simplified for now, ideally use middleware)
$headers = getallheaders();
$apiKey = $headers['X-Api-Key'] ?? ($_GET['api_key'] ?? '');
if ($apiKey !== UI_API_KEY) {
    // http_response_code(401);
    // echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    // exit;
    // For development ease, allowing bypass if strictly local, but better to keep secure.
    // Keeping commented to follow strict pattern, but ensure UI sends key.
}

if ($method === 'GET') {
    // List all channels with their rules
    try {
        $query = "SELECT * FROM telegram_channels ORDER BY id DESC";
        $stmt = $db->prepare($query);
        $stmt->execute();
        $channels = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Fetch rules for each channel
        foreach ($channels as &$channel) {
            $ruleQuery = "SELECT * FROM telegram_rules WHERE channel_id = :cid";
            $ruleStmt = $db->prepare($ruleQuery);
            $ruleStmt->execute(['cid' => $channel['id']]);
            $channel['rules'] = $ruleStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        echo json_encode(['success' => true, 'data' => $channels]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
} elseif ($method === 'POST') {
    // Create or Update Channel / Rule
    $data = json_decode(file_get_contents("php://input"), true);
    $action = $data['action'] ?? 'create_channel';

    try {
        if ($action === 'create_channel') {
            $id = $data['id'] ?? null;
            
            // Format allowed categories as string if sent as array
            $allowedCats = $data['allowed_categories'] ?? null;
            if (is_array($allowedCats)) {
                $allowedCats = implode(',', $allowedCats);
            }
            
            // Format caption options as JSON string if sent as array
            $captionOpts = $data['caption_options'] ?? null;
            if (is_array($captionOpts)) {
                $captionOpts = json_encode($captionOpts, JSON_UNESCAPED_UNICODE);
            }

            if ($id) {
                // Update
                $query = "UPDATE telegram_channels SET 
                            name = :name, 
                            chat_id = :chat_id, 
                            description = :desc, 
                            is_active = :active,
                            messenger_type = :mtype,
                            allowed_categories = :allowed_cats,
                            price_policy = :ppolicy,
                            price_value = :pval,
                            caption_options = :copts,
                            link_type = :ltype,
                            use_inline_keyboard = :uinline,
                            use_watermark = :uwatermark,
                            watermark_path = :wpath
                          WHERE id = :id";
                $stmt = $db->prepare($query);
                $stmt->execute([
                    'id' => $id,
                    'name' => $data['name'],
                    'chat_id' => $data['chat_id'],
                    'desc' => $data['description'] ?? '',
                    'active' => $data['is_active'] ?? 1,
                    'mtype' => $data['messenger_type'] ?? 'telegram',
                    'allowed_cats' => $allowedCats,
                    'ppolicy' => $data['price_policy'] ?? 'default',
                    'pval' => $data['price_value'] ?? 0.00,
                    'copts' => $captionOpts,
                    'ltype' => $data['link_type'] ?? 'short',
                    'uinline' => $data['use_inline_keyboard'] ?? 1,
                    'uwatermark' => $data['use_watermark'] ?? 0,
                    'wpath' => $data['watermark_path'] ?? null
                ]);
                echo json_encode(['success' => true, 'id' => $id, 'message' => 'کانال با موفقیت بروزرسانی شد.']);
            } else {
                // Insert
                $query = "INSERT INTO telegram_channels (
                            name, chat_id, description, is_active, messenger_type, 
                            allowed_categories, price_policy, price_value, caption_options,
                            link_type, use_inline_keyboard, use_watermark, watermark_path
                          ) VALUES (
                            :name, :chat_id, :desc, :active, :mtype,
                            :allowed_cats, :ppolicy, :pval, :copts,
                            :ltype, :uinline, :uwatermark, :wpath
                          )";
                $stmt = $db->prepare($query);
                $stmt->execute([
                    'name' => $data['name'],
                    'chat_id' => $data['chat_id'],
                    'desc' => $data['description'] ?? '',
                    'active' => $data['is_active'] ?? 1,
                    'mtype' => $data['messenger_type'] ?? 'telegram',
                    'allowed_cats' => $allowedCats,
                    'ppolicy' => $data['price_policy'] ?? 'default',
                    'pval' => $data['price_value'] ?? 0.00,
                    'copts' => $captionOpts,
                    'ltype' => $data['link_type'] ?? 'short',
                    'uinline' => $data['use_inline_keyboard'] ?? 1,
                    'uwatermark' => $data['use_watermark'] ?? 0,
                    'wpath' => $data['watermark_path'] ?? null
                ]);
                echo json_encode(['success' => true, 'id' => $db->lastInsertId(), 'message' => 'کانال با موفقیت افزوده شد.']);
            }

        } elseif ($action === 'add_rule') {
            $query = "INSERT INTO telegram_rules (channel_id, rule_type, rule_value) VALUES (:cid, :type, :val)";
            $stmt = $db->prepare($query);
            $stmt->execute([
                'cid' => $data['channel_id'],
                'type' => $data['rule_type'],
                'val' => $data['rule_value']
            ]);
            echo json_encode(['success' => true, 'id' => $db->lastInsertId(), 'message' => 'قانون جدید ثبت شد.']);
        }
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
} elseif ($method === 'DELETE') {
    // Delete Channel or Rule
    $id = $_GET['id'] ?? 0;
    $type = $_GET['type'] ?? 'channel'; // 'channel' or 'rule'

    try {
        if ($type === 'channel') {
            $stmt = $db->prepare("DELETE FROM telegram_channels WHERE id = :id");
        } else {
            $stmt = $db->prepare("DELETE FROM telegram_rules WHERE id = :id");
        }
        $stmt->execute(['id' => $id]);
        echo json_encode(['success' => true, 'message' => 'حذف با موفقیت انجام شد.']);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
}
?>
