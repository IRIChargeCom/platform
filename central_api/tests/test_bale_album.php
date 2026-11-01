<?php
// E:\proje\my_api\central_api\tests\test_bale_album.php
// Dedicated test script for Bale album (sendMediaGroup) - Browser Executable

ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/config.php';

$token  = defined('BALE_BOT_TOKEN') ? BALE_BOT_TOKEN : '';
$chatId = defined('BALE_NOTIFICATION_CHAT_ID') ? BALE_NOTIFICATION_CHAT_ID : '';

if (empty($token) || empty($chatId)) {
    die("Bale Token or Chat ID not defined in config.php");
}

$action = $_GET['action'] ?? 'run_all';

echo "<pre>";
echo "=============================================\n";
echo "BALE ALBUM (sendMediaGroup) DIAGNOSTIC TEST\n";
echo "=============================================\n";
echo "Bot Token: " . substr($token, 0, 10) . "...\n";
echo "Chat ID: " . $chatId . "\n\n";

$images = [
    'https://images.unsplash.com/photo-1542291026-7eec264c27ff?w=600',
    'https://images.unsplash.com/photo-1505740420928-5e560c06d30e?w=600'
];

// Option 1: Direct HTTP URLs (JSON Payload)
if ($action === 'run_all' || $action === 'url') {
    echo "--- TESTING OPTION 1: Direct HTTP URLs via JSON ---\n";
    $apiUrl = "https://tapi.bale.ai/bot{$token}/sendMediaGroup";
    
    $media = [];
    foreach ($images as $index => $url) {
        $item = [
            'type' => 'photo',
            'media' => $url
        ];
        if ($index === 0) {
            $item['caption'] = "تست آلبوم بله با آدرس مستقیم URL (گزینه ۱)";
        }
        $media[] = $item;
    }
    
    $payload = [
        'chat_id' => $chatId,
        'media' => $media
    ];
    
    $ch = curl_init($apiUrl);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    
    echo "HTTP Code: {$httpCode}\n";
    if ($error) {
        echo "Curl Error: {$error}\n";
    }
    echo "Response:\n";
    $decoded = json_decode($response, true);
    echo json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n\n";
}

// Option 2: Multipart upload using local download (like current logic but with raw response debugging)
if ($action === 'run_all' || $action === 'multipart') {
    echo "--- TESTING OPTION 2: Multipart Upload (attach://) ---\n";
    $tempDir = __DIR__ . '/../temp';
    if (!is_dir($tempDir)) {
        @mkdir($tempDir, 0755, true);
    }
    
    $postFields = [
        'chat_id' => $chatId
    ];
    $media = [];
    $tempFiles = [];
    
    foreach ($images as $index => $url) {
        $tempFile = $tempDir . '/bale_test_alb_' . $index . '.jpg';
        $content = file_get_contents($url);
        if ($content !== false) {
            file_put_contents($tempFile, $content);
            $tempFiles[] = $tempFile;
            
            $fieldName = "photo_" . $index;
            $postFields[$fieldName] = new CURLFile($tempFile, 'image/jpeg', basename($tempFile));
            
            $item = [
                'type' => 'photo',
                'media' => 'attach://' . $fieldName
            ];
            if ($index === 0) {
                $item['caption'] = "تست آلبوم بله با آپلود فایل (گزینه ۲)";
            }
            $media[] = $item;
        }
    }
    
    $postFields['media'] = json_encode($media);
    
    $apiUrl = "https://tapi.bale.ai/bot{$token}/sendMediaGroup";
    
    $ch = curl_init($apiUrl);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields); // multipart/form-data
    curl_setopt($ch, CURLOPT_TIMEOUT, 40);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    
    // Cleanup
    foreach ($tempFiles as $file) {
        @unlink($file);
    }
    
    echo "HTTP Code: {$httpCode}\n";
    if ($error) {
        echo "Curl Error: {$error}\n";
    }
    echo "Response:\n";
    $decoded = json_decode($response, true);
    echo json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n\n";
}

echo "=============================================\n";
echo "Done.\n";
echo "</pre>";
