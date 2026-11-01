<?php
/**
 * ===================================================================
 * Smart Price Updater - CSV / Text Parser Service
 * ===================================================================
 * سرویس پردازش فایل‌های CSV، اکسل و متن دستی لیست قیمت
 * 
 * ویژگی‌ها:
 * ۱. پردازش فایل‌های CSV با جداکننده‌های مختلف (, ; \t)
 * ۲. پردازش خط‌به‌خط ورودی متنی مستقیم (کپی-پیست از واتساپ/پیامک/تلگرام)
 * ۳. خروجی استاندارد همسان با خروجی PdfParserService
 */

namespace Services\PriceUpdater;

class CsvParserService {
    private Logger $logger;

    public function __construct(?Logger $logger = null) {
        $this->logger = $logger ?? new Logger();
    }

    /**
     * پردازش فایل CSV یا متن خام
     *
     * @param string $filePathOrRawContent مسیر فایل یا متن مستقیم
     * @param bool $isFile اگر true باشد مسیر فایل است، اگر false متن مستقیم
     * @param array $wordCorrections قواعد اصلاح املایی برند
     * @param string $expectedUnit واحد پولی مورد انتظار ('rial' یا 'toman')
     * @return array
     */
    public function parse(
        string $filePathOrRawContent, 
        bool $isFile = true, 
        array $wordCorrections = [], 
        string $expectedUnit = 'rial'
    ): array {
        $items = [];
        $lines = [];

        if ($isFile) {
            if (!file_exists($filePathOrRawContent)) {
                return ['success' => false, 'total' => 0, 'items' => [], 'error' => 'فایل یافت نشد.'];
            }
            $content = file_get_contents($filePathOrRawContent);
            $lines = preg_split('/\r\n|\r|\n/', $content);
        } else {
            $lines = preg_split('/\r\n|\r|\n/', $filePathOrRawContent);
        }

        foreach ($lines as $lineIndex => $rawLine) {
            $line = trim($rawLine);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            // حذف بالت‌ها و شماره‌گذاری‌های ابتدای سطر (مانند - یا * یا • یا 1- یا 1.)
            $line = preg_replace('/^[\s\-\*•\+~]+\s*/u', '', $line);
            $line = preg_replace('/^\s*\d+[\.\-\)]\s*/u', '', $line);
            $line = trim($line);
            if ($line === '') continue;

            $item = $this->parseSingleLine($line, $lineIndex, $wordCorrections, $expectedUnit);
            if ($item !== null) {
                $items[] = $item;
            }
        }

        $this->logger->logInfo("پردازش ورودی CSV/متن انجام شد: " . count($items) . " قلم شناسایی شد.");

        return [
            'success' => true,
            'total' => count($items),
            'items' => $items,
            'error' => null
        ];
    }

    /**
     * پردازش یک سطر ورودی متنی
     */
    public function parseSingleLine(
        string $line, 
        int $lineIndex = 0, 
        array $wordCorrections = [], 
        string $expectedUnit = 'rial'
    ): ?array {
        // تبدیل ارقام فارسی و عربی به انگلیسی و حذف جداکننده‌های هزارگان
        $lineNorm = $this->normalizeDigitsAndSeparators($line);

        // بررسی آیا سطر هدر است
        if ($this->isHeaderLine($lineNorm)) {
            return null;
        }

        // الف) بررسی جدول ساختاریافته (Tab اکسل یا سمیکالن)
        if (strpos($lineNorm, "\t") !== false) {
            $parts = explode("\t", $lineNorm);
            return $this->parseStructuredParts($parts, $lineNorm, $wordCorrections, $expectedUnit);
        } elseif (strpos($lineNorm, ';') !== false) {
            $parts = explode(";", $lineNorm);
            return $this->parseStructuredParts($parts, $lineNorm, $wordCorrections, $expectedUnit);
        } elseif (strpos($lineNorm, ',') !== false) {
            $parts = str_getcsv($lineNorm, ',');
            if (count(array_filter(array_map('trim', $parts))) >= 2) {
                return $this->parseStructuredParts($parts, $lineNorm, $wordCorrections, $expectedUnit);
            }
        }

        // ب) پردازش متن نیمه‌ساختاریافته یا آزاد (پیامک، واتساپ، ورود دستی)
        $code = '';
        $sizeRange = '';
        $price = null;

        // ۱. استخراج کد تامین‌کننده
        if (preg_match('~(?:کد|code|cd)\s*[:\-_]?\s*([A-Za-z0-9_-]{2,10})~iu', $lineNorm, $m)) {
            $code = strtoupper(trim($m[1]));
            $lineNorm = str_replace($m[0], ' ', $lineNorm);
        } elseif (preg_match('~\(([A-Za-z]{1,4}-?\d{1,5})\)~i', $lineNorm, $m)) {
            $code = strtoupper(trim($m[1]));
            $lineNorm = str_replace($m[0], ' ', $lineNorm);
        } elseif (preg_match('~\[([A-Za-z]{1,4}-?\d{1,5})\]~i', $lineNorm, $m)) {
            $code = strtoupper(trim($m[1]));
            $lineNorm = str_replace($m[0], ' ', $lineNorm);
        } elseif (preg_match('~^([A-Za-z]{1,4}-?\d{1,5})\s+~i', $lineNorm, $m)) {
            $code = strtoupper(trim($m[1]));
            $lineNorm = substr($lineNorm, strlen($m[0]));
        }

        // ۱.۵. استخراج اطلاعات کارتن/بسته
        $packInfo = '';
        $packQty = null;
        $packUnit = 'جفت';

        if (preg_match('~(?:کارتن|بسته|تعداد|pack|carton|qty)\s*[:\-_=]?\s*(\d+)\s*(جفت|عدد|بسته|زوج|جوز|تایی)?~iu', $lineNorm, $pm)) {
            $packQty = (int)$pm[1];
            $packUnit = !empty($pm[2]) ? trim($pm[2]) : 'جفت';
            if (in_array($packUnit, ['جوز', 'زوج', 'تایی'])) $packUnit = 'جفت';
            $packInfo = "{$packQty} {$packUnit}";
            $lineNorm = str_replace($pm[0], ' ', $lineNorm);
        } elseif (preg_match('~\b(\d{1,3})\s*(جفت|عدد|بسته|زوج|جوز|تایی)\b~iu', $lineNorm, $pm)) {
            $packQty = (int)$pm[1];
            $packUnit = trim($pm[2]);
            if (in_array($packUnit, ['جوز', 'زوج', 'تایی'])) $packUnit = 'جفت';
            $packInfo = "{$packQty} {$packUnit}";
            $lineNorm = str_replace($pm[0], ' ', $lineNorm);
        }

        // ۲. استخراج رنج سایز (مثلاً 40-45 یا 37-40 یا 22/25)
        if (preg_match('~\b(1[89]|[2-4]\d)\s*[\-_/]\s*(1[89]|[2-4]\d)\b~', $lineNorm, $m)) {
            $sizeRange = trim($m[1]) . '-' . trim($m[2]);
            $lineNorm = str_replace($m[0], ' ', $lineNorm);
        }

        // ۳. بررسی عبارات واحد پولی قبل از پاکسازی
        $hasToman = (bool)preg_match('~(?:تومان|تمن|ت)\b~u', $lineNorm);
        $hasRial  = (bool)preg_match('~(?:ریال)\b~u', $lineNorm);

        // تمیزکاری کلمات واحد و قیمت جهت استخراج عدد
        $cleanForPrice = preg_replace('~(ریال|تومان|تمن|قیمت|fee|price)\s*:?~u', ' ', $lineNorm);

        // یافتن عدد قیمت (حداقل ۴ رقمی و حداقل ۱۰۰۰۰)
        if (preg_match_all('~\b(\d{4,9})\b~', $cleanForPrice, $matches)) {
            $candidateNumbers = $matches[1];
            // انتخاب آخرین عدد بزرگ منطقی به عنوان قیمت
            for ($i = count($candidateNumbers) - 1; $i >= 0; $i--) {
                $numVal = (float)$candidateNumbers[$i];
                if ($numVal >= 10000) {
                    $price = $numVal;
                    $pos = strrpos($lineNorm, $candidateNumbers[$i]);
                    if ($pos !== false) {
                        $lineNorm = substr_replace($lineNorm, ' ', $pos, strlen($candidateNumbers[$i]));
                    }
                    break;
                }
            }
        }

        // در صورت عدم یافتن، بررسی بخش‌های جداشده با : یا = یا -
        if ($price === null) {
            foreach ([':', '=', '-'] as $sep) {
                if (strpos($lineNorm, $sep) !== false) {
                    $parts = explode($sep, $lineNorm);
                    $lastPart = trim(end($parts));
                    $cleanNum = preg_replace('/[^0-9]/', '', $lastPart);
                    if (is_numeric($cleanNum) && (float)$cleanNum >= 1000) {
                        $price = (float)$cleanNum;
                        array_pop($parts);
                        $lineNorm = implode($sep, $parts);
                        break;
                    }
                }
            }
        }

        if ($price === null) {
            return null;
        }

        // هماهنگ‌سازی واحد پولی بر اساس تصریح متنی
        if ($hasToman && $expectedUnit === 'rial') {
            $price = $price * 10;
        } elseif ($hasRial && $expectedUnit === 'toman') {
            $price = round($price / 10);
        }

        // ۴. تمیزسازی نام مدل
        $name = preg_replace('~(ریال|تومان|تمن|قیمت|fee|price|کارتن|بسته|تعداد)\s*:?~u', ' ', $lineNorm);
        $name = preg_replace('~[\(\)\[\]]~', ' ', $name);
        $name = trim(preg_replace('#[:=\-|~]#u', ' ', $name));
        $name = preg_replace('~\s+~', ' ', $name);
        $name = trim($name);

        if (empty($name) || mb_strlen($name) < 2) {
            return null;
        }

        $rawName = $name;
        $cleanName = $this->applyWordCorrections($name, $wordCorrections);

        return [
            'raw_name' => $rawName,
            'name' => $cleanName,
            'code' => $code,
            'supplier_code' => $code,
            'size_range' => $sizeRange,
            'pack_info' => $packInfo,
            'pack_qty' => $packQty,
            'pack_unit' => $packUnit,
            'raw_price' => $price,
            'page' => 'دستی'
        ];
    }

    /**
     * پردازش ستون‌های ساختاریافته (Tab / CSV / Semicolon)
     */
    private function parseStructuredParts(
        array $parts, 
        string $lineNorm, 
        array $wordCorrections = [], 
        string $expectedUnit = 'rial'
    ): ?array {
        $parts = array_values(array_filter(array_map('trim', $parts), fn($p) => $p !== ''));
        if (count($parts) < 2) {
            return null;
        }

        $price = null;
        $sizeRange = '';
        $code = '';
        $name = '';

        $hasToman = (bool)preg_match('~(?:تومان|تمن|ت)\b~u', $lineNorm);
        $hasRial  = (bool)preg_match('~(?:ریال)\b~u', $lineNorm);

        $nonPriceParts = [];
        foreach ($parts as $part) {
            // ۱. بررسی رنج سایز
            if (preg_match('~\b(1[89]|[2-4]\d)\s*[\-_/]\s*(1[89]|[2-4]\d)\b~', $part, $m)) {
                $sizeRange = trim($m[1]) . '-' . trim($m[2]);
                continue;
            }

            // ۲. بررسی قیمت
            $cleanedNum = preg_replace('/[^0-9]/', '', $part);
            if (is_numeric($cleanedNum) && (float)$cleanedNum >= 10000 && $price === null) {
                $price = (float)$cleanedNum;
                continue;
            }

            // ۳. بررسی کد کالا با پیشوند کد
            if (preg_match('~^(?:کد|code|cd)?\s*[:\-_]?\s*([A-Za-z]{1,4}-?\d{1,5})$~iu', $part, $m) && empty($code)) {
                $code = strtoupper(trim($m[1]));
                continue;
            }

            $nonPriceParts[] = $part;
        }

        if ($price === null) {
            foreach ($nonPriceParts as $k => $part) {
                $cleanedNum = preg_replace('/[^0-9]/', '', $part);
                if (is_numeric($cleanedNum) && (float)$cleanedNum >= 1000) {
                    $price = (float)$cleanedNum;
                    unset($nonPriceParts[$k]);
                    break;
                }
            }
        }

        if ($price === null) {
            return null;
        }

        if ($hasToman && $expectedUnit === 'rial') {
            $price = $price * 10;
        } elseif ($hasRial && $expectedUnit === 'toman') {
            $price = round($price / 10);
        }

        // شناسایی ستون کد بدون حروف فارسی
        foreach ($nonPriceParts as $k => $part) {
            if (empty($code) && preg_match('~^[A-Za-z0-9_-]{2,8}$~i', $part) && !preg_match('~\p{Arabic}~u', $part)) {
                if (is_numeric($part) && (int)$part < 100) {
                    unset($nonPriceParts[$k]);
                    continue;
                }
                $code = strtoupper($part);
                unset($nonPriceParts[$k]);
                break;
            }
        }

        // شناسایی ستون کارتن/بسته
        $packInfo = '';
        $packQty = null;
        $packUnit = 'جفت';
        foreach ($nonPriceParts as $k => $part) {
            if (preg_match('~(?:کارتن|بسته|تعداد|pack|carton|qty)\s*[:\-_=]?\s*(\d+)\s*(جفت|عدد|بسته|زوج|جوز|تایی)?~iu', $part, $pm)) {
                $packQty = (int)$pm[1];
                $packUnit = !empty($pm[2]) ? trim($pm[2]) : 'جفت';
                if (in_array($packUnit, ['جوز', 'زوج', 'تایی'])) $packUnit = 'جفت';
                $packInfo = "{$packQty} {$packUnit}";
                unset($nonPriceParts[$k]);
                break;
            } elseif (preg_match('~^\s*(\d{1,3})\s*(جفت|عدد|بسته|زوج|جوز|تایی)?\s*$~iu', $part, $pm) && (int)$pm[1] <= 100) {
                $packQty = (int)$pm[1];
                $packUnit = !empty($pm[2]) ? trim($pm[2]) : 'جفت';
                if (in_array($packUnit, ['جوز', 'زوج', 'تایی'])) $packUnit = 'جفت';
                $packInfo = "{$packQty} {$packUnit}";
                unset($nonPriceParts[$k]);
                break;
            }
        }

        // انتخاب نام مدل (طولانی‌ترین ستون دارای حروف فارسی)
        $persianParts = array_filter($nonPriceParts, fn($p) => preg_match('~\p{Arabic}~u', $p));
        if (!empty($persianParts)) {
            usort($persianParts, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
            $name = reset($persianParts);
        } elseif (!empty($nonPriceParts)) {
            usort($nonPriceParts, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
            $name = reset($nonPriceParts);
        }

        $name = trim(preg_replace('#[:=\-|~]#u', ' ', $name));
        $name = preg_replace('~\s+~', ' ', $name);

        if (empty($name) || mb_strlen($name) < 2) {
            return null;
        }

        $rawName = $name;
        $cleanName = $this->applyWordCorrections($name, $wordCorrections);

        return [
            'raw_name' => $rawName,
            'name' => $cleanName,
            'code' => $code,
            'supplier_code' => $code,
            'size_range' => $sizeRange,
            'pack_info' => $packInfo,
            'pack_qty' => $packQty,
            'pack_unit' => $packUnit,
            'raw_price' => $price,
            'page' => 'دستی'
        ];
    }

    /**
     * تبدیل اعداد فارسی و عربی به انگلیسی و تبدیل هزار/میلیون متنی و حذف کاما
     */
    public function normalizeDigitsAndSeparators(string $str): string {
        $persian = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
        $arabic  = ['٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
        $english = ['0','1','2','3','4','5','6','7','8','9'];
        $str = str_replace($persian, $english, $str);
        $str = str_replace($arabic, $english, $str);

        // تبدیل عبارات متنی مثل "۳۵۰ هزار" یا "۳.۵ میلیون" به رقم
        $str = preg_replace_callback('~(\d+(?:[\.\/]\d+)?)\s*(میلیون|هزار)\s*(تومان|تمن|ریال)?~u', function($m) {
            $val = (float)str_replace('/', '.', $m[1]);
            $multiplier = ($m[2] === 'میلیون') ? 1000000 : 1000;
            $res = $val * $multiplier;
            $currency = !empty($m[3]) ? ' ' . $m[3] : '';
            return $res . $currency;
        }, $str);

        // حذف جداکننده‌های هزارگان از اعداد (مانند 3,120,000 یا 3،120،000)
        while (preg_match('~(?<=\d)[,،\x{066C}](?=\d{3}\b)~u', $str)) {
            $str = preg_replace('~(?<=\d)[,،\x{066C}](?=\d{3}\b)~u', '', $str);
        }

        return $str;
    }

    /**
     * بررسی آیا سطر ورودی هدر است یا خیر
     */
    private function isHeaderLine(string $line): bool {
        $clean = preg_replace('/[^0-9]/', '', $line);
        if (is_numeric($clean) && (float)$clean >= 10000) {
            return false;
        }
        $headerWords = ['نام کالا', 'نام مدل', 'شرح کالا', 'قیمت', 'فی', 'مبلغ', 'کد کالا', 'ردیف', 'سایز', 'unit price', 'product name'];
        foreach ($headerWords as $hw) {
            if (mb_stripos($line, $hw) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * اعمال تصحیحات واژگانی و نرمال‌سازی ترکیبات متنی
     */
    private function applyWordCorrections(string $text, array $wordCorrections): string {
        $text = str_replace(["\r", "\n", "\t"], ' ', $text);
        $text = preg_replace('~\s+~', ' ', $text);

        // نرمال‌سازی کلمات مرکب رایج
        $compoundFixes = [
            '~\bپسر\s+انه\b~u' => 'پسرانه',
            '~\bدختر\s+انه\b~u' => 'دخترانه',
            '~\bدخ\s+ترانه\b~u' => 'دخترانه',
            '~\bبی\s+بی\b~u'   => 'بیبی',
            '~\bبچه\s+گانه\b~u' => 'بچه‌گانه',
        ];
        $text = preg_replace(array_keys($compoundFixes), array_values($compoundFixes), $text);

        foreach ($wordCorrections as $rule) {
            $wrong = trim($rule['wrong_word'] ?? '');
            $correct = trim($rule['correct_word'] ?? '');
            if ($wrong !== '') {
                $pattern = '~\b' . preg_quote($wrong, '~') . '\b~u';
                $text = preg_replace($pattern, $correct, $text);
            }
        }

        return trim(preg_replace('~\s+~', ' ', $text));
    }
}
