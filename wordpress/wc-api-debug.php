<?php
/**
 * WooCommerce REST API Debug v2 - با hash درست
 * بعد از بررسی این فایل را پاک کن!
 */
require_once( dirname(__FILE__) . '/wp-load.php' );
header('Content-Type: application/json; charset=utf-8');

$consumer_key    = 'ck_edc0f452bbb40d87c336cd0b8dd09ca04a4f6057';
$consumer_secret = 'cs_0fe431b1ac15a6a1292fa3c784f0a8015aa7889d';

global $wpdb;

// WooCommerce از این تابع استفاده می‌کند - نه hash() ساده!
if ( ! function_exists('wc_api_hash') ) {
    function wc_api_hash( $data ) {
        return hash_hmac( 'sha256', $data, 'wc-api' );
    }
}

$results = [];

// ---- 1. بررسی hash درست consumer_key ----
$correct_hash = wc_api_hash( $consumer_key );
$results['correct_hash'] = [
    'consumer_key_raw'  => $consumer_key,
    'correct_hmac_hash' => $correct_hash,
    'wrong_sha256_hash' => hash('sha256', $consumer_key), // این اشتباه است
];

// ---- 2. بررسی با hash درست در دیتابیس ----
$key_data = $wpdb->get_row(
    $wpdb->prepare(
        "SELECT key_id, user_id, permissions, consumer_key, consumer_secret, truncated_key
         FROM {$wpdb->prefix}woocommerce_api_keys
         WHERE consumer_key = %s",
        $correct_hash
    )
);

if ( $key_data ) {
    $stored_secret = $key_data->consumer_secret;
    $expected_secret_hash = wc_api_hash( $consumer_secret );
    
    $results['authentication'] = [
        'key_found'     => true,
        'key_id'        => $key_data->key_id,
        'permissions'   => $key_data->permissions,
        'user_id'       => $key_data->user_id,
        'secret_match'  => hash_equals( $stored_secret, $expected_secret_hash ),
        'secret_stored' => substr($stored_secret, 0, 12) . '...',
        'secret_expect' => substr($expected_secret_hash, 0, 12) . '...',
    ];
    
    if ( $results['authentication']['secret_match'] ) {
        $results['authentication']['conclusion'] = '✅ احراز هویت باید کار کند';
    } else {
        $results['authentication']['conclusion'] = '❌ consumer_secret اشتباه است';
        $results['authentication']['fix_sql'] = "UPDATE {$wpdb->prefix}woocommerce_api_keys SET consumer_secret = '{$expected_secret_hash}' WHERE key_id = {$key_data->key_id};";
    }
} else {
    // کلید با hash درست هم پیدا نشد - باید hash را در DB آپدیت کنیم
    $by_truncated = $wpdb->get_row(
        "SELECT key_id, consumer_key, consumer_secret, truncated_key, permissions 
         FROM {$wpdb->prefix}woocommerce_api_keys 
         WHERE truncated_key = 'a4f6057'"
    );
    
    $results['authentication'] = [
        'key_found' => false,
        'reason'    => 'hash در DB با hash محاسبه‌شده match نمی‌کند',
    ];
    
    if ($by_truncated) {
        $expected_secret_hash = wc_api_hash( $consumer_secret );
        $results['authentication']['fix'] = [
            'description' => 'باید consumer_key و consumer_secret در DB آپدیت شوند',
            'sql_fix' => sprintf(
                "UPDATE %swoocommerce_api_keys SET consumer_key = '%s', consumer_secret = '%s' WHERE key_id = %d;",
                $wpdb->prefix,
                $correct_hash,
                $expected_secret_hash,
                $by_truncated->key_id
            ),
        ];
    }
}

// ---- 3. بررسی WC API enabled ----
$results['wc_api_enabled'] = get_option('woocommerce_api_enabled', 'not set');
$results['wc_api_enabled_note'] = ($results['wc_api_enabled'] === 'yes') 
    ? '✅ فعال است' 
    : '❌ غیرفعال است - باید yes شود';

// ---- 4. تست مستقیم WC authentication ----
if (class_exists('WC_REST_Authentication')) {
    $results['wc_auth_class'] = '✅ WC_REST_Authentication موجود است';
} else {
    $results['wc_auth_class'] = '❌ WC_REST_Authentication موجود نیست';
}

// ---- 5. بررسی is_ssl() ----
$results['is_ssl'] = is_ssl() ? 'true (مشکل!)' : 'false (درست)';
$results['https_server_var'] = $_SERVER['HTTPS'] ?? 'not set';

echo json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
