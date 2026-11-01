<?php
// central_api/api/auth_check.php

/**
 * A flexible, reusable authentication checker for API endpoints.
 */

require_once __DIR__ . '/../config/config.php';

if (!function_exists('check_api_key')) {
    /**
     * Checks the incoming API key against a list of allowed keys.
     * Exits with a 401 error if authentication fails.
     *
     * @param array $allowed_keys An array of defined constants holding the valid API keys.
     */
    function check_api_key(array $allowed_keys) {
        
        $log_file = __DIR__ . '/events_EXECUTION.log';
        
        // --- Robust case-insensitive header extraction ---
        $submitted_key = $_SERVER['HTTP_X_API_KEY'] ?? $_SERVER['HTTP_X_API_KEY'] ?? $_GET['api_key'] ?? $_POST['api_key'] ?? null;
        if ($submitted_key === null) {
            if (!function_exists('getallheaders')) {
                function getallheaders() {
                    $headers = [];
                    foreach ($_SERVER as $name => $value) {
                        if (substr($name, 0, 5) == 'HTTP_') {
                            $headers[str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($name, 5)))))] = $value;
                        }
                    }
                    return $headers;
                }
            }
            $allHeaders = array_change_key_case(getallheaders(), CASE_LOWER);
            $submitted_key = $allHeaders['x-api-key'] ?? null;
        }
        
        // --- Detailed Logging ---
        $allowed_keys_str = implode(", ", $allowed_keys);
        file_put_contents($log_file, "AUTH_CHECK: Attempting to read header. Submitted Key: '" . ($submitted_key ?? 'NULL') . "'\n", FILE_APPEND);
        file_put_contents($log_file, "AUTH_CHECK: Allowed Keys: [" . $allowed_keys_str . "]\n", FILE_APPEND);
        // --- End Detailed Logging ---

        if ($submitted_key === null || !in_array($submitted_key, $allowed_keys, true)) {
            file_put_contents($log_file, "AUTH_CHECK: Result: FAILED. Exiting script.\n", FILE_APPEND);
            http_response_code(401);
            echo json_encode(["message" => "Unauthorized: Invalid or missing API Key."]);
            exit();
        }

        file_put_contents($log_file, "AUTH_CHECK: Result: SUCCESS. Continuing script.\n", FILE_APPEND);
    }
}
