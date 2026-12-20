<?php
/**
 * Helper utilities for EXTERNAL_SYNC_DRY_RUN mode.
 * When EXTERNAL_SYNC_DRY_RUN === true, external sync queues (Berelian & WooCommerce)
 * skip database inserts / external calls and log payloads to logs/sync_dry_run.log instead.
 */

if (!function_exists('is_external_sync_dry_run')) {
    function is_external_sync_dry_run(): bool {
        return defined('EXTERNAL_SYNC_DRY_RUN') && EXTERNAL_SYNC_DRY_RUN === true;
    }
}

if (!function_exists('log_external_sync_dry_run')) {
    function log_external_sync_dry_run(string $channel, string $action, string $sku, array $payload): void {
        $logDir = __DIR__ . '/../logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        $logFile = $logDir . '/sync_dry_run.log';

        $entry = [
            'timestamp' => date('Y-m-d H:i:s'),
            'channel' => $channel,
            'action' => $action,
            'sku' => $sku,
            'product_name' => $payload['full_name'] ?? ($payload['name'] ?? null),
            'payload' => $payload,
        ];

        $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
    }
}
