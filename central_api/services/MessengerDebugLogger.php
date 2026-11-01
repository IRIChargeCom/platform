<?php
// E:\proje\my_api\central_api\services\MessengerDebugLogger.php

class MessengerDebugLogger {
    /**
     * Writes a structured log line to central_api/logs/messenger_debug.log
     *
     * @param string $step      The name of the current step/milestone
     * @param string $sku       The SKU of the product being processed
     * @param string $message   A human-readable description of what happened
     * @param array|null $context Additional array context (will be logged as JSON)
     */
    public static function log(string $step, string $sku, string $message, ?array $context = null) {
        // اگر ثابت دیباگ تعریف نشده یا غیرفعال (false) باشد، بلافاصله خارج شو تا هیچ منابع یا حجم دیسکی مصرف نشود
        if (!defined('MESSENGER_DEBUG') || !MESSENGER_DEBUG) {
            return;
        }

        try {
            $logDir = dirname(__DIR__) . '/logs';
            if (!is_dir($logDir)) {
                @mkdir($logDir, 0755, true);
            }
            $logFile = $logDir . '/messenger_debug.log';
            $timestamp = date('Y-m-d H:i:s');
            
            $contextStr = '';
            if (!empty($context)) {
                $contextStr = ' | Context: ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            
            $logLine = "[{$timestamp}] [{$step}] [SKU: {$sku}] {$message}{$contextStr}\n";
            @file_put_contents($logFile, $logLine, FILE_APPEND);
        } catch (Throwable $e) {
            error_log("MessengerDebugLogger Error: " . $e->getMessage());
        }
    }
}
?>
