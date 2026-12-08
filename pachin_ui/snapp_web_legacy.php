<?php
/**
 * pachin_ui/snapp_web_legacy.php
 * آرشیو مرجع کدهای قدیمی مبتنی بر «توکن وب ۷ روزه اسنپ‌شاپ» (https://apix.snappshop.ir/vendors/v1)
 *
 * این فایل صرفاً جهت نگهداری و استفاده احتمالی در آینده (برای قابلیت‌هایی که در API اتوماسیون وجود ندارند
 * مثل ثبت محصول جدید، امور مالی/تسویه یا درخواست‌های اختصاصی پنل وب) نگهداری می‌شود و به صورت مستقیم اجرا نمی‌شود.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Legacy Web-Token reference file.');
}

// آدرس پایه پنل وب قدیمی:
// define('SNAPPSHOP_API_BASE', 'https://apix.snappshop.ir/vendors/v1');

/**
 * دیکود کردن اطلاعات Payload از JWT
 */
function legacy_decode_jwt_payload($jwt) {
    if (empty($jwt)) return null;
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) return null;
    $payload = base64_decode(strtr($parts[1], '-_', '+/'));
    return json_decode($payload, true);
}

/**
 * ارسال درخواست به سرور وب اسنپ‌شاپ با توکن پنل وب و هدرهای شبیه‌ساز مرورگر
 */
function legacy_snapp_web_request($method, $path, $token, $sellerCode, $data = null) {
    $url = 'https://apix.snappshop.ir/vendors/v1/' . ltrim($path, '/');

    $headers = [
        'Accept: application/json',
        'Content-Type: application/json',
        'Authorization: Bearer ' . trim($token),
        'snappshop-seller-code: ' . trim($sellerCode),
        'x-client-type: seller',
        'Origin: https://seller.snappshop.ir',
        'Referer: https://seller.snappshop.ir/',
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
    ];

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);

    if (strtoupper($method) === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        if ($data !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($data) ? $data : json_encode($data));
        }
    } elseif (in_array(strtoupper($method), ['PUT', 'PATCH', 'DELETE'], true)) {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
        if ($data !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($data) ? $data : json_encode($data));
        }
    }

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($curlError) {
        return ['status' => 500, 'success' => false, 'message' => $curlError];
    }

    return [
        'status'  => $httpCode,
        'success' => ($httpCode >= 200 && $httpCode < 300),
        'data'    => json_decode($response, true),
        'raw'     => $response,
    ];
}

/*
 * خلاصه مسیرهای قدیمی پنل وب (vendors/v1) در صورت نیاز مجدد:
 * - جستجوی بسته تحویل پیک:  GET  {sellerCode}/orders/express/pop/batches/?query={query}
 * - لیست سفارش‌های اکسپرس:   GET  {sellerCode}/orders/express?page={page}
 * - جزئیات سفارش با ID داخلی: GET  {sellerCode}/orders/express/{orderInternalId}
 * - تایید کد تحویل با Batch:  POST {sellerCode}/orders/express/{batchToken}/pop/verify  {"code": "123456"}
 *
 * و نحوه ذخیره پنل وب در snapp_config.json:
 * save_snapp_config(['id' => $panelId, 'seller_code' => $sellerCode, 'panel_label' => $panelLabel, 'token' => $token, 'token_updated_at' => ..., 'token_expires_at' => ...]);
 */
