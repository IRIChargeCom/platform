<?php
// central_api/api/telegram_broadcast.php

// Debug Mode (Turn off in production if needed, but useful for now)
ini_set('display_errors', 1);
error_reporting(E_ALL);

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST");

try {
    // --- Requirements with robust paths ---
    require_once __DIR__ . '/../config/config.php';
    require_once __DIR__ . '/../config/Database.php';
    require_once __DIR__ . '/../services/TelegramProductService.php';
    require_once __DIR__ . '/../repositories/ProductVariantRepository.php';

    // Auth Check
    $headers = getallheaders();
    $apiKey = $headers['X-Api-Key'] ?? ($_GET['api_key'] ?? '');
    
    if (!defined('UI_API_KEY')) {
        throw new Exception("Config Error: UI_API_KEY not defined.");
    }

    if ($apiKey !== UI_API_KEY) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Unauthorized']);
        exit;
    }

    $input = file_get_contents("php://input");
    $data = json_decode($input, true);
    
    if (!$data) {
        // If input is empty or invalid JSON
        throw new Exception("Invalid JSON Input or Empty Body.");
    }

    $sku = $data['sku'] ?? '';

    if (empty($sku)) {
        echo json_encode(['success' => false, 'error' => 'SKU is required']);
        exit;
    }

    $database = new Database();
    $db = $database->getConnection();
    
    $productRepo = new ProductVariantRepository($db);
    $tgService = new TelegramProductService($db);

    $product = $productRepo->findBySku($sku);
    if (!$product) {
        throw new Exception("Product not found: $sku");
    }

    // Need Woo Response structure?
    // Since this is manual broadcast, we might not have fresh Woo response.
    // But broadcastProduct uses it for PHOTO and LINK.
    // We can simulate it or fetch from DB if we stored it.
    // Or we can update broadcastProduct to handle missing fields gracefully.
    
    // Construct minimal Woo Response
    // Assuming 'image_url' might be stored somewhere, or we fetch from Woo?
    // For now, let's try to get image from our DB if we had it, or just send text.
    // Actually, TelegramProductService->extractPhotoUrl checks $wooResponse['images'][0]['src'].
    
    // Better Approach: Fetch from Woo via API? (Slow)
    // Or just use what we have. If we don't have image URL in DB, we send text.
    
    $wooResponse = [
        'permalink' => "#", // Fallback link will be handled by service
        'images' => [] 
    ];

    $forceResend = $data['force_resend'] ?? false; // Check for force_resend flag

    $tgService->broadcastProduct($product, $wooResponse, $forceResend);

    echo json_encode(['success' => true, 'message' => 'عملیات ارسال به کانال‌ها آغاز شد.']);

} catch (Throwable $e) { // Catch Errors and Exceptions
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
}
?>