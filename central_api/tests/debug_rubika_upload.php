<?php
// central_api/tests/debug_rubika_upload.php
$token = "BFIDHH0MSKXWEPERVOJFBGPTVHFHANIZSVGJYYNBOZOTISBFEEMVCJRSVPTXGUFU";
$chatId = "b0pHAl0h9V06934a3486284c8ccaad7c";
$localWebpPath = "d:/xampp/htdocs/wp-content/uploads/2025/12/اوزاکا-نایکی-جلوبسته.webp";

if (!file_exists($localWebpPath)) {
    die("Local file not found at: $localWebpPath\n");
}

$tempFile = __DIR__ . "/temp_debug.jpg";
$img = imagecreatefromwebp($localWebpPath);
if (!$img) {
    die("GD failed to load webp.\n");
}
imagejpeg($img, $tempFile, 90);
imagedestroy($img);

$cfile = new CURLFile($tempFile, 'image/jpeg', 'photo.jpg');
$fields = [
    'chat_id' => $chatId,
    'photo' => $cfile,
    'caption' => "تست آپلود دیباگ"
];

$ch = curl_init("https://botapi.rubika.ir/v3/{$token}/sendPhoto");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $fields);
curl_setopt($ch, CURLOPT_VERBOSE, true);

$verboseLog = fopen('php://temp', 'w+');
curl_setopt($ch, CURLOPT_STDERR, $verboseLog);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

rewind($verboseLog);
$logContent = stream_get_contents($verboseLog);
fclose($verboseLog);

echo "HTTP Code: $httpCode\n";
echo "Response: $response\n\n";
echo "Verbose Log:\n$logContent\n";

unlink($tempFile);
