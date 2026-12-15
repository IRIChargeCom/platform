<?php
// pachin_ui/api_client.php

require_once 'config.php';

/**
 * A generic function to make API calls using cURL.
 */
function call_api($method, $endpoint, $data = null) {
    $base = defined('INTERNAL_API_BASE') ? INTERNAL_API_BASE : API_BASE_URL;
    $url = $base . $endpoint;
    $curl = curl_init();

    switch ($method) {
        case "POST":
            curl_setopt($curl, CURLOPT_POST, 1);
            if ($data !== null) {
                curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($data));
            }
            break;
        case "PUT":
            curl_setopt($curl, CURLOPT_CUSTOMREQUEST, "PUT");
            if ($data !== null) {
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
        'X-Api-Key: ' . UI_API_KEY,
        'X-Forwarded-For: ' . pachin_extract_client_ip(),
    ];

    if (isset($_SESSION['user_id'])) {
        $headers[] = 'X-User-Id: ' . $_SESSION['user_id'];
    }
    if (!empty($_SESSION['api_session_token'])) {
        $headers[] = 'X-User-Session-Token: ' . $_SESSION['api_session_token'];
    }
    if (!empty($_SESSION['preview_role_id']) && ($_SESSION['actual_user_role'] ?? ($_SESSION['user_role'] ?? '')) === 'admin') {
        $headers[] = 'X-Preview-Role-Id: ' . (int) $_SESSION['preview_role_id'];
    }
    if (!empty($_COOKIE['pachin_trusted_device'])) {
        $headers[] = 'X-Trusted-Device-Token: ' . $_COOKIE['pachin_trusted_device'];
    }
    if (!empty($_SESSION['oms_sandbox_mode'])) {
        $headers[] = 'X-OMS-SANDBOX: 1';
    }

    curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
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
        $error_message = $decoded_body['message'] ?? $decoded_body['error'] ?? ('An API error occurred with status code ' . $status_code);
        throw new Exception($error_message, $status_code);
    }

    return [
        'body' => $decoded_body,
        'status_code' => $status_code
    ];
}

function api_get($endpoint, $data = []) {
    $result = call_api('GET', $endpoint, $data);
    return $result['body'];
}

function api_post($endpoint, $data) {
    $result = call_api('POST', $endpoint, $data);
    return $result['body'];
}
