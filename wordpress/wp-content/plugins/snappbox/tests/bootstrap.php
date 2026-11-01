<?php

define('ABSPATH', __DIR__ . '/');
define('SNAPPBOX_API_BASE_URL', 'https://api.example.test');

function wp_remote_get($url, $args = [])
{
    $GLOBALS['snappbox_test_last_request'] = [
        'url'  => $url,
        'args' => $args,
    ];

    return $GLOBALS['snappbox_test_response'];
}

function is_wp_error($value)
{
    return $value instanceof SnappboxTestWpError;
}

function wp_remote_retrieve_body($response)
{
    return $response['body'] ?? '';
}

final class SnappboxTestWpError
{
}

require_once dirname(__DIR__) . '/includes/api/wallet-balance-class.php';
