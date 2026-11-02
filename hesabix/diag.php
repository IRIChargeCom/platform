<?php
$endpoints = [
    '/api/v1/auth/me',
    '/api/v1/distribution/business/7018/summary',
    '/api/v1/crm/businesses/7018/summary',
    '/api/v1/integrations/bale/status'
];

foreach ($endpoints as $ep) {
    $ch = curl_init('https://hsxn.hesabix.ir' . $ep);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: ApiKey hsx_-pc6pDK_P1uyKbB9btNiLrx6aIye30_fjcz3gu5MAnE',
        'X-Business-ID: 7018',
        'Accept: application/json',
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64)'
    ]);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    $res = curl_exec($ch);
    $err = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    echo "$ep => Code: $code | Err: $err | Resp: " . substr((string)$res, 0, 100) . "\n";
    sleep(1);
}
