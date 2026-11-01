<?php
// central_api/tests/test_rubika_photo.php
require_once __DIR__ . '/../config/config.php';

$token = "BFIDHH0MSKXWEPERVOJFBGPTVHFHANIZSVGJYYNBOZOTISBFEEMVCJRSVPTXGUFU";
$chatId = "b0pHAl0h9V06934a3486284c8ccaad7c";
$imageUrl = "https://1dafe.ir/wp-content/uploads/2025/12/%d8%a7%d9%88%d8%b2%d8%a7%da%a9%d8%a7-%d9%86%d8%a7%db%8c%da%a9%db%8c-%d8%ac%d9%84%d9%88%d8%a8%d8%b3%d8%aa%d9%87.webp";

echo "TEST 1: Sending photo using Direct URL in JSON body...\n";
$payload = [
    'chat_id' => $chatId,
    'photo' => $imageUrl,
    'caption' => "تست ارسال عکس با لینک مستقیم"
];
$ch = curl_init("https://botapi.rubika.ir/v3/{$token}/sendPhoto");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
$resp1 = curl_exec($ch);
echo "Response Test 1: $resp1\n\n";

echo "TEST 2: Downloading and sending photo using Multipart Upload (JPEG)...\n";
$content = file_get_contents($imageUrl);
$tempFile = __DIR__ . "/temp_photo.jpg";
$img = imagecreatefromwebp($imageUrl);
if ($img) {
    imagejpeg($img, $tempFile, 90);
    imagedestroy($img);
    echo "WebP converted to JPEG successfully.\n";
} else {
    die("WebP conversion failed.\n");
}

$cfile = new CURLFile($tempFile, 'image/jpeg', 'photo_' . time() . '.jpg');
$fields = [
    'chat_id' => $chatId,
    'photo' => $cfile,
    'caption' => "تست ارسال عکس با آپلود فیزیکی"
];

$ch = curl_init("https://botapi.rubika.ir/v3/{$token}/sendPhoto");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $fields);
$resp2 = curl_exec($ch);
echo "Response Test 2: $resp2\n\n";

unlink($tempFile);
