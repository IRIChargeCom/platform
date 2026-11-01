<?php
/**
 * ===================================================================
 * Smart Price Updater - Logger Service
 * ===================================================================
 * سرویس مدیریت لاگ خطاهای سیستمی و رویدادهای ماژول آپدیت قیمت
 * 
 * ویژگی‌ها:
 * ۱. ثبت همزمان در جدول دیتابیس `price_update_errors` و فایل لاگ `central_api/logs/price_updater.log`
 * ۲. مستقل از محیط وب و آماده اتصال مستقیم به سرورهای MCP / ابزارهای اتوماسیون
 * ۳. تفکیک سطح خطاها (Error, Warning, Info)
 */

namespace Services\PriceUpdater;

use PDO;
use Exception;

class Logger {
    private ?PDO $db;
    private string $logFilePath;

    public function __construct(?PDO $db = null) {
        $this->db = $db;
        $this->logFilePath = __DIR__ . '/../../logs/price_updater.log';
        
        // اطمینان از وجود پوشه لاگ
        $logDir = dirname($this->logFilePath);
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0777, true);
        }
    }

    /**
     * ثبت خطای سیستمی در فایل و دیتابیس
     *
     * @param string $errorType 'ocr_error' | 'matching_error' | 'validation_error' | 'database_error' | 'sync_error'
     * @param string $message متن پیام خطا
     * @param array $context اطلاعات متنی تکمیلی (batch_id, brand_id, category_id, item_identifier, payload)
     * @return void
     */
    public function logError(string $errorType, string $message, array $context = []): void {
        $batchId = $context['batch_id'] ?? null;
        $brandId = $context['brand_id'] ?? null;
        $categoryId = $context['category_id'] ?? null;
        $itemIdentifier = $context['item_identifier'] ?? null;
        $payload = isset($context['payload']) ? json_encode($context['payload'], JSON_UNESCAPED_UNICODE) : null;

        // ۱. ثبت در فایل لاگ
        $timestamp = date('Y-m-d H:i:s');
        $logLine = sprintf(
            "[%s] [ERROR] [%s] Batch: %s | Brand: %s | Item: %s | Message: %s | Payload: %s\n",
            $timestamp,
            $errorType,
            $batchId ?? '-',
            $brandId ?? '-',
            $itemIdentifier ?? '-',
            $message,
            $payload ?? '-'
        );
        @file_put_contents($this->logFilePath, $logLine, FILE_APPEND);

        // ۲. ثبت در دیتابیس (اگر اتصال به دیتابیس در دسترس باشد)
        if ($this->db !== null) {
            try {
                $stmt = $this->db->prepare("
                    INSERT INTO price_update_errors 
                    (batch_id, brand_id, category_id, item_identifier, error_type, error_message, payload_json) 
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$batchId, $brandId, $categoryId, $itemIdentifier, $errorType, $message, $payload]);
            } catch (Exception $e) {
                // اگر دیتابیس با مشکل مواجه شد، خطای دیتابیس هم به فایل لاگ اضافه می‌شود
                @file_put_contents($this->logFilePath, "[$timestamp] [FATAL_DB_LOG_FAIL] " . $e->getMessage() . "\n", FILE_APPEND);
            }
        }
    }

    /**
     * ثبت پیام‌های اطلاع‌رسانی و رویدادهای عادی
     *
     * @param string $message
     * @param array $context
     * @return void
     */
    public function logInfo(string $message, array $context = []): void {
        $timestamp = date('Y-m-d H:i:s');
        $contextStr = !empty($context) ? json_encode($context, JSON_UNESCAPED_UNICODE) : '';
        $logLine = sprintf("[%s] [INFO] %s %s\n", $timestamp, $message, $contextStr);
        @file_put_contents($this->logFilePath, $logLine, FILE_APPEND);
    }
}
