<?php
$url = 'https://hsxn.hesabix.ir/api/v1/products/business/7018/search';
$ch = curl_init($url);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Authorization: ApiKey hsx_-pc6pDK_P1uyKbB9btNiLrx6aIye30_fjcz3gu5MAnE',
    'X-Business-ID: 7018',
    'Content-Type: application/json',
    'Accept: application/json'
]);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['take' => 2, 'skip' => 0]));
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
$res = curl_exec($ch);
$err = curl_error($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

echo "HTTP Code: $code\n";
echo "Curl Error: $err\n";
echo "Response: $res\n";
