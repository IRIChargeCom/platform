<?php
// pachin_ui/telegram_action.php
session_start();
require_once 'api_client.php';

header('Content-Type: application/json');

// Enable error reporting for debugging response
ini_set('display_errors', 0); 
error_reporting(E_ALL);

if (!isset($_SESSION['user_logged_in'])) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$inputRaw = file_get_contents('php://input');
$input = json_decode($inputRaw, true);

if (!$input) {
    echo json_encode(['success' => false, 'error' => 'Invalid JSON Input', 'raw' => $inputRaw]);
    exit;
}

$sku = $input['sku'] ?? '';
$action = $input['action'] ?? '';

if ($action === 'broadcast' && !empty($sku)) {
    try {
        // Log locally for debug
        error_log("Telegram Action: Broadcasting SKU $sku");
        
        // Pass API Key in URL to avoid header stripping issues
        $endpoint = '/telegram_broadcast.php?api_key=' . UI_API_KEY;
        // Always force resend when manually triggered from UI
        $res = api_post($endpoint, ['sku' => $sku, 'force_resend' => true]);
        
        if ($res === null) {
             // Handle empty response gracefully
             echo json_encode(['success' => false, 'error' => 'API Error: Empty response from Central API (Check server logs)']);
        } else {
             echo json_encode($res);
        }
    } catch (Exception $e) {
        error_log("Telegram Action Error: " . $e->getMessage());
        echo json_encode(['success' => false, 'error' => 'API Error: ' . $e->getMessage()]);
    }
} else {
    echo json_encode(['success' => false, 'error' => 'Invalid Request Params']);
}
?>