<?php
// api_client.php

require_once 'config.php';

/**
 * A generic function to make API calls using cURL.
 */
function call_api($method, $endpoint, $data = null) {
	
    // اگر ثابت INTERNAL_API_BASE تعریف شده باشد (محیط لوکال) از آن استفاده کن
    // در غیر این صورت از API_BASE_URL معمولی (روی هاست) استفاده کن
    $base = defined('INTERNAL_API_BASE') ? INTERNAL_API_BASE : API_BASE_URL;
    $url = $base . $endpoint;
    $curl = curl_init();

    switch ($method) {
        case "POST":
            curl_setopt($curl, CURLOPT_POST, 1);
            if ($data) {
                curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($data));
            }
            break;
        case "PUT":
            curl_setopt($curl, CURLOPT_CUSTOMREQUEST, "PUT");
            if ($data) {
                curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($data));
            }
            break;
        case "DELETE":
            curl_setopt($curl, CURLOPT_CUSTOMREQUEST, "DELETE");
            break;
        default: // GET
            if ($data) {
                $url = sprintf("%s?%s", $url, http_build_query($data));
            }
    }

    curl_setopt($curl, CURLOPT_URL, $url);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
    
    $headers = [
        'Content-Type: application/json',
        'Accept: application/json',
        'X-Api-Key: ' . UI_API_KEY
    ];

    // Add User ID to headers for logging
    if (isset($_SESSION['user_id'])) {
        $headers[] = 'X-User-Id: ' . $_SESSION['user_id'];
    }

    curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
	
	// Disable SSL validation for local HTTPS (self-signed certificate)
	//دستی اضافه کردیم برای چک نکردن SSL در لوکال
	curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
	curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, false);

	
    $response_body = curl_exec($curl);
    $status_code = curl_getinfo($curl, CURLINFO_HTTP_CODE);

    if (curl_errno($curl)) {
        $error_msg = curl_error($curl);
        curl_close($curl);
        throw new Exception("cURL Error: " . $error_msg);
    }

    curl_close($curl);

    $decoded_body = json_decode($response_body, true);

    if ($status_code >= 400) {
        $error_message = $decoded_body['message'] ?? $decoded_body['error'] ?? 'An API error occurred with status code ' . $status_code;
        throw new Exception($error_message);
    }

    return [
        'body' => $decoded_body,
        'status_code' => $status_code
    ];
}

/**
 * Helper function for GET requests.
 */
function api_get($endpoint, $data = []) {
    $result = call_api('GET', $endpoint, $data);
    return $result['body']; // Return only body for existing calls
}

/**
 * Helper function for POST requests.
 */
function api_post($endpoint, $data) {
    $result = call_api('POST', $endpoint, $data);
    return $result['body']; // Return only body for existing calls
}

