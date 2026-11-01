<?php
// central_api/tests/test_rubika_photo_formats.php
$token = "BFIDHH0MSKXWEPERVOJFBGPTVHFHANIZSVGJYYNBOZOTISBFEEMVCJRSVPTXGUFU";
$chatId = "b0pHAl0h9V06934a3486284c8ccaad7c";
$imageUrl = "https://1dafe.ir/wp-content/uploads/2025/12/%d8%a7%d9%88%d8%b2%d8%a7%da%a9%d8%a7-%d9%86%d8%a7%db%8c%da%a9%db%8c-%d8%ac%d9%84%d9%88%d8%a8%d8%b3%d8%aa%d9%87.webp";

echo "TEST A: Sending photo URL via multipart/form-data POST...\n";
$fields = [
    'chat_id' => $chatId,
    'photo' => $imageUrl,
    'caption' => "تست ارسال عکس با آدرس مستقیم در multipart"
];
$ch = curl_init("https://botapi.rubika.ir/v3/{$token}/sendPhoto");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $fields); // Passing array directly uses multipart/form-data
$respA = curl_exec($ch);
echo "Response Test A: $respA\n\n";

echo "TEST B: Sending photo URL via application/x-www-form-urlencoded (http_build_query)...\n";
$ch = curl_init("https://botapi.rubika.ir/v3/{$token}/sendPhoto");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields)); // urlencoded
$respB = curl_exec($ch);
echo "Response Test B: $respB\n\n";

echo "TEST C: Sending photo URL via Query Parameters in GET...\n";
$url = "https://botapi.rubika.ir/v3/{$token}/sendPhoto?" . http_build_query($fields);
$ch = curl_init($url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
$respC = curl_exec($ch);
echo "Response Test C: $respC\n\n";
