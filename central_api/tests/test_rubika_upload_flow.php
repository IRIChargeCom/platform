<?php
// central_api/tests/test_rubika_upload_flow.php

ini_set('display_errors', 1);
error_reporting(E_ALL);
header("Content-Type: text/plain; charset=UTF-8");

require_once __DIR__ . '/../config/config.php';

$token = "BFIDHH0MSKXWEPERVOJFBGPTVHFHANIZSVGJYYNBOZOTISBFEEMVCJRSVPTXGUFU";
$chatId = "b0pHAl0h9V06934a3486284c8ccaad7c"; // Ali
$baseUrl = "https://botapi.rubika.ir/v3/{$token}";

// Step 1: requestSendFile
echo "=== STEP 1: requestSendFile ===\n";
$requestSendFileUrl = "{$baseUrl}/requestSendFile";
$payload = [
    'type' => 'Image'
];

$ch = curl_init($requestSendFileUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
$resp1 = curl_exec($ch);
$httpCode1 = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

echo "HTTP Code: $httpCode1\n";
echo "Response:\n$resp1\n\n";

$data = json_decode($resp1, true);
if (empty($data['data']['upload_url'])) {
    die("Failed to get upload_url from requestSendFile. Exiting.\n");
}

$uploadUrl = $data['data']['upload_url'];

// Create a dummy/test image to upload
$tempImage = __DIR__ . "/temp_test_upload.png";
$im = imagecreatetruecolor(200, 200);
$bg = imagecolorallocate($im, 76, 175, 80); // Green color
imagefill($im, 0, 0, $bg);
$textColor = imagecolorallocate($im, 255, 255, 255);
imagestring($im, 5, 20, 90, "Rubika Upload Test", $textColor);
imagepng($im, $tempImage);
imagedestroy($im);

if (!file_exists($tempImage)) {
    die("Failed to create temporary test image.\n");
}

echo "Created test image of size: " . filesize($tempImage) . " bytes\n\n";

// Step 2: Upload file to uploadUrl
echo "=== STEP 2: Upload File to upload_url ===\n";
$cfile = new CURLFile($tempImage, 'image/png', 'test_upload.png');
$uploadFields = [
    'file' => $cfile
];

$chUpload = curl_init($uploadUrl);
curl_setopt($chUpload, CURLOPT_RETURNTRANSFER, true);
curl_setopt($chUpload, CURLOPT_POST, true);
curl_setopt($chUpload, CURLOPT_POSTFIELDS, $uploadFields); // This automatically sets Content-Type to multipart/form-data
$resp2 = curl_exec($chUpload);
$httpCode2 = curl_getinfo($chUpload, CURLINFO_HTTP_CODE);
curl_close($chUpload);

echo "HTTP Code: $httpCode2\n";
echo "Response:\n$resp2\n\n";

$uploadData = json_decode($resp2, true);
// Let's print out all keys to see what is returned
print_r($uploadData);

// Clean up
if (file_exists($tempImage)) {
    unlink($tempImage);
}
echo "Cleaned up temp image file.\nDone.\n";
