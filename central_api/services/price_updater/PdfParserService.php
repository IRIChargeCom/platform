<?php
/**
 * ===================================================================
 * Smart Price Updater - PDF Parser Service
 * ===================================================================
 * سرویس پردازش فایل‌های PDF لیست قیمت تامین‌کنندگان
 * 
 * ویژگی‌ها:
 * ۱. تعامل ایمن با اسکریپت بهینه‌شده پایتون (pdf_extractor.py)
 * ۲. تصحیح خطاهای متن فارسی معکوس‌شده (RTL) و اصلاح ساختار جداول
 * ۳. برگرداندن خروجی استاندارد آرایه‌ای بدون وابستگی به فرمت وب
 * ۴. ثبت کامل خطاها در Logger سیستمی
 */

namespace Services\PriceUpdater;

use Exception;

class PdfParserService {
    private Logger $logger;
    private string $pythonBinary;
    private string $extractorScriptPath;

    public function __construct(?Logger $logger = null) {
        $this->logger = $logger ?? new Logger();
        $this->extractorScriptPath = __DIR__ . '/pdf_extractor.py';

        // تشخیص خودکار مسیر مفسر پایتون در محیط ویندوز یا لینوکس
        $possiblePaths = [
            // Verified Python installation on the current Pachin Windows server.
            'C:\\Users\\Ali King\\AppData\\Local\\Programs\\Python\\Python313\\python.exe',
            'C:\\Python313\\python.exe',
            'C:\\Program Files\\Python313\\python.exe',
            'D:\\Python313\\python.exe',
            // Keep this fallback for installations under another Windows user.
            'C:\\Users\\' . get_current_user() . '\\AppData\\Local\\Programs\\Python\\Python313\\python.exe',
            'python'
        ];

        $this->pythonBinary = 'python';
        foreach ($possiblePaths as $p) {
            if ($p === 'python' || file_exists($p)) {
                $this->pythonBinary = $p;
                break;
            }
        }
    }

    /**
     * استخراج ردیف‌های جدول قیمت از یک فایل PDF
     *
     * @param string $pdfFilePath مسیر مطلق فایل PDF
     * @param array $context اطلاعات زمینه جهت ثبت در لاگ
     * @param array $wordCorrections قوانین و واژه‌نامه تصحیح کلمات دیتابیس
     * @return array ['success' => bool, 'total' => int, 'items' => array, 'error' => string|null]
     */
    public function parsePdf(string $pdfFilePath, array $context = [], array $wordCorrections = []): array {
        if (!file_exists($pdfFilePath)) {
            $err = "فایل PDF در مسیر مشخص شده یافت نشد: " . $pdfFilePath;
            $this->logger->logError('ocr_error', $err, $context);
            return ['success' => false, 'total' => 0, 'items' => [], 'error' => $err];
        }

        $tmpCorrFile = null;
        $corrArg = '';
        if (!empty($wordCorrections)) {
            $tmpCorrFile = tempnam(sys_get_temp_dir(), 'corr_') . '.json';
            file_put_contents($tmpCorrFile, json_encode($wordCorrections, JSON_UNESCAPED_UNICODE));
            $corrArg = ' ' . escapeshellarg($tmpCorrFile);
        }

        $cmd = sprintf(
            '%s %s %s%s',
            escapeshellarg($this->pythonBinary),
            escapeshellarg($this->extractorScriptPath),
            escapeshellarg($pdfFilePath),
            $corrArg
        );

        // اجرای دستور با تنظیم متغیرهای محیطی جهت پشتیبانی کامل از UTF-8
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w']
        ];

        $env = array_merge($_ENV, [
            'PYTHONIOENCODING' => 'utf-8',
            'LANG' => 'en_US.UTF-8'
        ]);

        $process = proc_open($cmd, $descriptors, $pipes, null, $env);

        if (!is_resource($process)) {
            if ($tmpCorrFile && file_exists($tmpCorrFile)) @unlink($tmpCorrFile);
            $err = "امکان اجرای پروسه استخراج PDF توسط پایتون وجود ندارد.";
            $this->logger->logError('ocr_error', $err, $context);
            return ['success' => false, 'total' => 0, 'items' => [], 'error' => $err];
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        if ($tmpCorrFile && file_exists($tmpCorrFile)) {
            @unlink($tmpCorrFile);
        }

        if ($exitCode !== 0 && empty($stdout)) {
            $err = "خطای پایتون در پردازش PDF: " . $stderr;
            $this->logger->logError('ocr_error', $err, array_merge($context, ['stderr' => $stderr]));
            return ['success' => false, 'total' => 0, 'items' => [], 'error' => $err];
        }

        $decoded = json_decode($stdout, true);
        if ($decoded === null) {
            $err = "خروجی اسکریپت استخراج PDF معتبر نبود (خطای JSON): " . substr($stdout, 0, 300);
            $this->logger->logError('ocr_error', $err, array_merge($context, ['stdout' => $stdout]));
            return ['success' => false, 'total' => 0, 'items' => [], 'error' => $err];
        }

        if (isset($decoded['error'])) {
            $this->logger->logError('ocr_error', $decoded['error'], $context);
            return ['success' => false, 'total' => 0, 'items' => [], 'error' => $decoded['error']];
        }

        $this->logger->logInfo("PDF successfully parsed", [
            'file' => basename($pdfFilePath),
            'items_count' => $decoded['total'] ?? count($decoded['items'] ?? [])
        ]);

        return [
            'success' => true,
            'total' => $decoded['total'] ?? count($decoded['items'] ?? []),
            'items' => $decoded['items'] ?? [],
            'error' => null
        ];
    }
}
