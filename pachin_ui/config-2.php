    <?php
    // config.php

    // Determine protocol (http or https)
    // Assuming internal port 80 means HTTP and internal 443 means HTTPS
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || $_SERVER['SERVER_PORT'] == 443) ? "https" : "http";

    // Get host
    $host = $_SERVER['HTTP_HOST']; // This will be like 'public_ip:8080' if accessed via 8080 externally

    // --- Clarification for API_BASE_URL ---
    // We want the API URL to point to the *internal* API server, which is on port 80.
    // The external port (8080) is for the UI, not the direct API access from this PHP script.
    // So, we should NOT include the external port in API_BASE_URL.
    // We need to determine the correct host part. If the UI is accessed via public_ip:8080,
    // the backend API is likely expected to be at public_ip (on port 80).

    // To reliably get the internal host (without external port), we might need to hardcode or use $_SERVER['SERVER_ADDR'] if it's the correct internal IP.
    // A safer approach for config is often to define the internal API URL directly.
    // Let's assume your internal server IP is accessible via 'localhost' or '127.0.0.1' from where this PHP script runs.
    // If this PHP script runs on the same server as the API, 'localhost' is appropriate.

    // OPTION 1: If PHP script and API are on the same server
    //$api_host = 'localhost'; // Or '127.0.0.1'

    // OPTION 2: If API is on a different internal server, use its internal IP
    $api_host = 'localhost'; // Example internal IP

    // Determine the correct protocol for the API. Since it's internal port 80, it's HTTP.
    $api_protocol = 'http';

    define('API_BASE_URL', $api_protocol . "://" . $api_host . "/central_api/api");
    define('UI_API_KEY', 'P@ch!n_U!_S3cr3t_K$y_2024');

    // --- Authentication ---
    // An array of authorized users ['username' => 'password']
    $GLOBALS['users'] = [

    ];
    ?>
