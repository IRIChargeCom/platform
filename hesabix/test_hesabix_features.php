<?php
declare(strict_types=1);

/**
 * Pachin ↔ Hesabix Feature & Subscription Capability Probe (Verified Payload Schema)
 */

$BASE_URL = 'https://hsxn.hesabix.ir';
$API_KEY = 'hsx_-pc6pDK_P1uyKbB9btNiLrx6aIye30_fjcz3gu5MAnE';
$BUSINESS_ID = '7018';

function hx_request(string $method, string $path, ?array $payload = null): array {
    global $BASE_URL, $API_KEY, $BUSINESS_ID;

    $url = rtrim($BASE_URL, '/') . '/' . ltrim($path, '/');
    $ch = curl_init($url);

    $headers = [
        'Accept: application/json',
        'Authorization: ApiKey ' . $API_KEY,
        'X-Business-ID: ' . $BUSINESS_ID,
        'Accept-Language: fa'
    ];

    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
    }

    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

    $raw = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    $json = null;
    if ($raw && str_contains((string)$contentType, 'application/json')) {
        $json = json_decode($raw, true);
    }

    return [
        'status' => $status,
        'error' => $curlErr,
        'json' => $json,
        'raw' => $raw
    ];
}

echo "========================================================\n";
echo "       PACHIN ↔ HESABIX LIVE CAPABILITY PROBE\n";
echo "========================================================\n\n";

// 1. Account & Subscription
echo "[1] Account Identity & Settings:\n";
$me = hx_request('GET', '/api/v1/auth/me');
echo "    Auth Status: HTTP {$me['status']}\n";
if (!empty($me['json']['data'])) {
    echo "    User Name: " . ($me['json']['data']['first_name'] ?? '') . " " . ($me['json']['data']['last_name'] ?? '') . "\n";
    echo "    Email: " . ($me['json']['data']['email'] ?? '') . "\n";
}

// 2. Checking Add-on/Subscription Gates
echo "\n[2] Module & License Availability Gates:\n";

// Distribution module
$dist = hx_request('GET', "/api/v1/distribution/business/{$BUSINESS_ID}/summary");
echo "    * Native Distribution Module: HTTP {$dist['status']} " . ($dist['status'] === 403 ? "❌ [نیاز به خرید ماژول پخش]" : "✅ [فعال]") . "\n";

// CRM module
$crm = hx_request('GET', "/api/v1/crm/businesses/{$BUSINESS_ID}/summary");
echo "    * CRM Module: HTTP {$crm['status']} " . ($crm['status'] === 200 ? "✅ [فعال]" : "HTTP {$crm['status']}") . "\n";

// Customer Club module
$club = hx_request('GET', "/api/v1/customer-club/business/{$BUSINESS_ID}/stats");
echo "    * Customer Club Module: HTTP {$club['status']} " . ($club['status'] === 200 ? "✅ [فعال]" : "HTTP {$club['status']}") . "\n";

// Bale Messenger
$bale = hx_request('GET', '/api/v1/integrations/bale/status');
echo "    * Bale Messenger Integration: HTTP {$bale['status']} " . ($bale['status'] === 200 ? "✅ [آماده اتصال]" : "HTTP {$bale['status']}") . "\n";

// Telegram Messenger
$tele = hx_request('GET', '/api/v1/integrations/telegram/status');
echo "    * Telegram Messenger Integration: HTTP {$tele['status']} " . ($tele['status'] === 200 ? "✅ [آماده اتصال]" : "HTTP {$tele['status']}") . "\n";

// 3. Testing Product Creation & Search
echo "\n[3] Testing Product Catalog API:\n";
$productPayload = [
    'name' => 'کفش ورزشی تستی پاچین',
    'item_type' => 'کالا',
    'main_unit' => 'عدد',
    'base_sales_price' => 1500000,
    'barcode' => 'TEST-SKU-' . time(),
    'track_inventory' => true,
    'is_active' => true
];
$prodRes = hx_request('POST', "/api/v1/products/business/{$BUSINESS_ID}", $productPayload);
echo "    Product Create: HTTP {$prodRes['status']}\n";
$productId = $prodRes['json']['data']['id'] ?? null;
if ($productId) {
    echo "    Created Product ID: {$productId}\n";
} else {
    echo "    Response: " . substr((string)$prodRes['raw'], 0, 200) . "\n";
}

// 4. Testing Person Creation (Reseller / همکار)
echo "\n[4] Testing Person/Reseller (همکار/بازاریاب) API:\n";
$personPayload = [
    'first_name' => 'نماینده',
    'last_name' => 'پاچین',
    'alias_name' => 'همکار تستی پاچین',
    'mobile_number' => '09' . mt_rand(100000000, 999999999),
    'person_type' => 'همکار' // Validated Iranian person type
];
$personRes = hx_request('POST', "/api/v1/persons/businesses/{$BUSINESS_ID}/persons/create", $personPayload);
echo "    Reseller (همکار) Create: HTTP {$personRes['status']}\n";
$personId = $personRes['json']['data']['id'] ?? null;
if ($personId) {
    echo "    Created Person ID: {$personId}\n";

    // Test Balance
    $bal = hx_request('GET', "/api/v1/persons/persons/{$personId}/balances-by-currency");
    echo "    Reseller Balance Query: HTTP {$bal['status']}\n";

    // Test Share-Link
    $share = hx_request('GET', "/api/v1/persons/persons/{$personId}/share-link");
    echo "    Reseller Share-Link Query: HTTP {$share['status']}\n";
} else {
    echo "    Response: " . substr((string)$personRes['raw'], 0, 200) . "\n";
}

// 5. Clean up created test items
echo "\n[5] Cleaning up test data:\n";
if ($productId) {
    $delP = hx_request('DELETE', "/api/v1/products/business/{$BUSINESS_ID}/{$productId}");
    echo "    Deleted Test Product: HTTP {$delP['status']}\n";
}
if ($personId) {
    $delPer = hx_request('DELETE', "/api/v1/persons/persons/{$personId}");
    echo "    Deleted Test Person: HTTP {$delPer['status']}\n";
}

echo "\n========================================================\n";
echo "                     TEST SUMMARY\n";
echo "========================================================\n";
