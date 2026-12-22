<?php
/**
 * ProductNameService
 *
 * سرویس مرکزی تولید نام محصول برای دو کانال:
 * ۱) نام کامل و سئویی (سایت ووکامرس و پاچین) — بدون محدودیت طول
 * ۲) نام فشرده و استاندارد حسابداری برلیان — سقف قطعی ۵۰ کاراکتر UTF-8
 *
 * خط قرمز: برای دسته‌های قدیمی (دمپایی و صندل=1، کفش=2، چکمه و بوت=6)
 * تا زمانی که title_prefix/short_prefix اختصاصی تعریف نشده باشد، فرمت نام قدیمی حفظ می‌شود.
 */
class ProductNameService {
    public const MAX_BERELIAN_LENGTH = 50;

    /**
     * شناسه‌های ریشه دسته‌های قدیمی که نام‌گذاری آن‌ها نباید به هم بخورد.
     * 1 = دمپایی و صندل, 2 = کفش, 6 = چکمه و بوت
     */
    public const LEGACY_ROOT_CATEGORY_IDS = [1, 2, 6];

    private ?PDO $db;
    private array $categoryCache = [];

    public function __construct(?PDO $db = null) {
        $this->db = $db;
    }

    /**
     * آیا دسته‌بندی متعلق به یکی از شاخه‌های قدیمی است؟
     */
    public function isLegacyCategory(?int $categoryId): bool {
        if ($categoryId === null || $categoryId <= 0) {
            return false;
        }
        $meta = $this->resolveCategoryPrefixes($categoryId);
        return in_array($meta['root_category_id'], self::LEGACY_ROOT_CATEGORY_IDS, true);
    }

    /**
     * پیمایش سلسله‌مراتبی دسته از فرزند به ریشه برای ارث‌بری title_prefix و short_prefix
     *
     * @return array{root_category_id: ?int, category_name: string, title_prefix: ?string, short_prefix: ?string}
     */
    public function resolveCategoryPrefixes(int $categoryId): array {
        if ($this->db === null || $categoryId <= 0) {
            return [
                'root_category_id' => null,
                'category_name' => '',
                'title_prefix' => null,
                'short_prefix' => null,
            ];
        }

        $titlePrefix = null;
        $shortPrefix = null;
        $rootId = $categoryId;
        $targetName = '';

        $currentId = $categoryId;
        $guard = 0;

        while ($currentId > 0 && $guard < 20) {
            $row = $this->fetchCategoryRow($currentId);
            if (!$row) {
                break;
            }
            if ($guard === 0) {
                $targetName = (string)($row['name'] ?? '');
            }
            if ($titlePrefix === null && isset($row['title_prefix']) && trim((string)$row['title_prefix']) !== '') {
                $titlePrefix = trim((string)$row['title_prefix']);
            }
            if ($shortPrefix === null && isset($row['short_prefix']) && trim((string)$row['short_prefix']) !== '') {
                $shortPrefix = trim((string)$row['short_prefix']);
            }
            $rootId = (int)$row['id'];
            $parentId = isset($row['parent_id']) && $row['parent_id'] !== null ? (int)$row['parent_id'] : 0;
            if ($parentId <= 0 || $parentId === $currentId) {
                break;
            }
            $currentId = $parentId;
            $guard++;
        }

        return [
            'root_category_id' => $rootId,
            'category_name' => $targetName,
            'title_prefix' => $titlePrefix,
            'short_prefix' => $shortPrefix,
        ];
    }

    /**
     * متد الف) ساخت نام کامل و سئویی (سایت و پاچین — بدون محدودیت ۵۰ کاراکتر)
     *
     * ورودی‌های پشتیبانی‌شده در $params:
     * - category_id (int|null): برای ارث‌بری خودکار title_prefix و تشخیص دسته قدیمی
     * - title_prefix (string|null): مقدار صریح (اولویت بالاتر از DB)
     * - brand_name (string)
     * - show_in_title (int|bool): پیش‌فرض 1 (اگر 0 باشد برند وارد عنوان نمی‌شود)
     * - model_name (string)
     * - color_name (string|null)
     * - size (string|null)
     * - extra_specs (string|null): مشخصات تکمیلی اختیاری
     * - is_legacy (bool|null): override اختیاری
     * - include_variant_attrs (bool): پیش‌فرض true (برای نام والد متغیر می‌توانید false بدهید)
     */
    public function buildSeoName(array $params): string {
        $params = $this->hydrateParamsFromDb($params);
        return self::formatSeoName($params);
    }

    /**
     * متد ب) ساخت نام فشرده برلیان با سقف قطعی ۵۰ کاراکتر UTF-8
     *
     * اولویت حفظ اجزا (از حیاتی‌ترین به کم‌اهمیت‌ترین):
     * 1. [color] + [size] (غیرقابل حذف در انتها)
     * 2. [model]
     * 3. [brand_short] (یا brand_name اگر short_name خالی بود؛ اگر show_in_title=0 باشد حذف می‌شود)
     * 4. [short_prefix] دسته
     */
    public function buildBerelianName(array $params): string {
        $params = $this->hydrateParamsFromDb($params);
        return self::formatBerelianName($params);
    }

    public const HIDDEN_TITLE_SIZES = ['OS'];

    private static function isHiddenTitleSize(string $size): bool {
        return in_array(strtoupper(trim($size)), self::HIDDEN_TITLE_SIZES, true);
    }

    /**
     * نسخه استاتیک و بدون وابستگی به دیتابیس برای ساخت نام سئویی (قابل استفاده در API و UI)
     */
    public static function formatSeoName(array $params): string {
        $titlePrefix = self::cleanSeoText((string)($params['title_prefix'] ?? ''));
        $brandName = self::cleanSeoText((string)($params['brand_name'] ?? ''));
        $showInTitle = array_key_exists('show_in_title', $params) ? (int)$params['show_in_title'] : 1;
        $modelName = self::cleanSeoText((string)($params['model_name'] ?? ''));
        $colorName = self::cleanSeoText((string)($params['color_name'] ?? ''));
        $size = self::cleanSeoText((string)($params['size'] ?? ''));
        if (self::isHiddenTitleSize($size)) {
            $size = '';
        }
        $extraSpecs = self::cleanSeoText((string)($params['extra_specs'] ?? ''));
        $isLegacy = !empty($params['is_legacy']);
        $includeVariantAttrs = array_key_exists('include_variant_attrs', $params)
            ? (bool)$params['include_variant_attrs']
            : true;

        // حفظ ساختار قدیمی برای دسته‌های «دمپایی و صندل»، «کفش» و «چکمه و بوت»
        if ($isLegacy && $titlePrefix === '') {
            $legacyParts = [$brandName, $modelName];
            if ($includeVariantAttrs) {
                $legacyParts[] = $colorName;
                $legacyParts[] = $size;
                $legacyParts[] = $extraSpecs;
            }
            return self::collapseSpaces(implode(' ', array_filter($legacyParts, fn($v) => $v !== '')));
        }

        $parts = [];

        // ۱. پیشوند سئویی دسته (عنوان سئو همیشه با نوع کالا شروع می‌شود)
        if ($titlePrefix !== '') {
            $parts[] = $titlePrefix;
        }

        // پاک‌سازی ابتدای مدل: حذف «مدل» و پیشوند تکراری از ابتدای نام مدل
        $cleanModel = $modelName;
        if ($cleanModel !== '') {
            $cleanModel = preg_replace('/^مدل[\s\x{200C}]+/u', '', $cleanModel) ?? $cleanModel;
            $cleanModel = trim($cleanModel);
            if ($titlePrefix !== '') {
                $cleanModel = self::stripLeadingNormalized($cleanModel, $titlePrefix);
                $cleanModel = preg_replace('/^مدل[\s\x{200C}]+/u', '', $cleanModel) ?? $cleanModel;
                $cleanModel = trim($cleanModel);
            }
        }

        // ۲. نام برند (فقط اگر show_in_title = 1؛ حذف پیشوند تکراری از ابتدای نام برند)
        $effectiveBrandName = $brandName;
        if ($effectiveBrandName !== '' && $titlePrefix !== '') {
            $effectiveBrandName = self::stripLeadingNormalized($effectiveBrandName, $titlePrefix);
        }
        if ($showInTitle === 1 && $effectiveBrandName !== '' && !self::containsNormalized($cleanModel, $effectiveBrandName)) {
            $parts[] = $effectiveBrandName;
        }

        // ۳. نام مدل با کلمه «مدل» (جلوگیری از تکرار «مدل مدل» یا «مدل» خالی)
        if ($cleanModel !== '') {
            $parts[] = 'مدل ' . $cleanModel;
        }

        // ۴. مشخصات/رنگ/سایز
        if ($includeVariantAttrs) {
            if ($extraSpecs !== '') {
                $parts[] = $extraSpecs;
            }
            if ($colorName !== '') {
                $parts[] = $colorName;
            }
            if ($size !== '') {
                $parts[] = $size;
            }
        }

        return self::collapseSpaces(implode(' ', $parts));
    }

    /**
     * نسخه استاتیک و بدون وابستگی به دیتابیس برای ساخت نام برلیان (<= 50 کاراکتر UTF-8)
     */
    public static function formatBerelianName(array $params): string {
        $normalizeChars = array_key_exists('normalize_chars', $params) ? (bool)$params['normalize_chars'] : true;

        // گام ۱: حذف کلمات زائد («مدل»)، فاصله‌ها و نیم‌فاصله‌های اضافه
        $shortPrefix = self::cleanBerelianToken((string)($params['short_prefix'] ?? ''), $normalizeChars, false);
        $showInTitle = array_key_exists('show_in_title', $params) ? (int)$params['show_in_title'] : 1;
        $brandShortRaw = trim((string)($params['brand_short_name'] ?? ''));
        $brandNameRaw = trim((string)($params['brand_name'] ?? ''));
        $brandEffective = ($showInTitle === 1)
            ? ($brandShortRaw !== '' ? $brandShortRaw : $brandNameRaw)
            : '';
        $brandShort = self::cleanBerelianToken($brandEffective, $normalizeChars, false);

        $model = self::cleanBerelianToken((string)($params['model_name'] ?? ''), $normalizeChars, true);
        $color = self::cleanBerelianToken((string)($params['color_name'] ?? ''), $normalizeChars, false);
        $size = self::cleanBerelianToken((string)($params['size'] ?? ''), $normalizeChars, false);
        if (self::isHiddenTitleSize($size)) {
            $size = '';
        }

        // جلوگیری از تکرار پیشوند دسته در ابتدای نام برند
        $cleanedBrandShort = $brandShort;
        if ($cleanedBrandShort !== '' && $shortPrefix !== '') {
            $cleanedBrandShort = self::stripLeadingNormalized($cleanedBrandShort, $shortPrefix);
        }

        // جلوگیری از تکرار پیشوند دسته یا برند درون مدل
        $effectivePrefix = ($shortPrefix !== '' && !self::containsNormalized($model, $shortPrefix))
            ? $shortPrefix
            : '';
        $effectiveBrand = ($cleanedBrandShort !== '' && !self::containsNormalized($model, $cleanedBrandShort))
            ? $cleanedBrandShort
            : '';

        // اولویت ۱ (غیرقابل حذف در انتها): [رنگ] [سایز]
        $tailParts = array_filter([$color, $size], fn($v) => $v !== '');
        $tail = self::collapseSpaces(implode(' ', $tailParts));

        // گام ۲: [short_prefix] [brand_short] [model] [color] [size]
        $candidate = self::joinNonEmpty([$effectivePrefix, $effectiveBrand, $model, $tail]);
        if (mb_strlen($candidate, 'UTF-8') <= self::MAX_BERELIAN_LENGTH) {
            return $candidate;
        }

        // گام ۳: حذف short_prefix
        $candidate = self::joinNonEmpty([$effectiveBrand, $model, $tail]);
        if (mb_strlen($candidate, 'UTF-8') <= self::MAX_BERELIAN_LENGTH) {
            return $candidate;
        }

        // گام ۴: نگه‌داشتن فقط کلمه اول برند (اگر چندکلمه‌ای است)، سپس حذف کامل برند
        if ($effectiveBrand !== '') {
            $brandWords = preg_split('/\s+/u', $effectiveBrand, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($brandWords) > 1) {
                $brandFirstWord = $brandWords[0];
                $candidate = self::joinNonEmpty([$brandFirstWord, $model, $tail]);
                if (mb_strlen($candidate, 'UTF-8') <= self::MAX_BERELIAN_LENGTH) {
                    return $candidate;
                }
            }
        }

        // بدون برند
        $candidate = self::joinNonEmpty([$model, $tail]);
        if (mb_strlen($candidate, 'UTF-8') <= self::MAX_BERELIAN_LENGTH) {
            return $candidate;
        }

        // گام ۵: کوتاه‌کردن فقط model تا رنگ و سایز در انتها هرگز قطع نشوند
        if ($tail === '') {
            return rtrim(mb_substr($model, 0, self::MAX_BERELIAN_LENGTH, 'UTF-8'));
        }

        $tailLen = mb_strlen($tail, 'UTF-8');
        $availableForModel = self::MAX_BERELIAN_LENGTH - $tailLen - 1; // 1 برای فاصله بین مدل و رنگ/سایز

        if ($availableForModel <= 0) {
            // حالت بسیار نادر: خود [رنگ] [سایز] >= ۵۰ کاراکتر
            return mb_strlen($tail, 'UTF-8') <= self::MAX_BERELIAN_LENGTH
                ? $tail
                : mb_substr($tail, 0, self::MAX_BERELIAN_LENGTH, 'UTF-8');
        }

        $trimmedModel = self::trimToLengthAtWordBoundary($model, $availableForModel);
        $final = self::joinNonEmpty([$trimmedModel, $tail]);

        // ضمانت سخت سقف ۵۰ کاراکتر
        if (mb_strlen($final, 'UTF-8') > self::MAX_BERELIAN_LENGTH) {
            $trimmedModel = rtrim(mb_substr($model, 0, $availableForModel, 'UTF-8'));
            $final = self::joinNonEmpty([$trimmedModel, $tail]);
        }

        return $final;
    }

    /**
     * نرمال‌سازی نام برلیان ورودی دستی اپراتور (حفظ سقف قطعی ۵۰ کاراکتر)
     */
    public static function sanitizeAccountingName(?string $name, bool $normalizeChars = true): ?string {
        if ($name === null) {
            return null;
        }
        $cleaned = self::cleanBerelianToken($name, $normalizeChars, false);
        if ($cleaned === '') {
            return null;
        }
        if (mb_strlen($cleaned, 'UTF-8') > self::MAX_BERELIAN_LENGTH) {
            return rtrim(mb_substr($cleaned, 0, self::MAX_BERELIAN_LENGTH, 'UTF-8'));
        }
        return $cleaned;
    }

    /**
     * تبدیل کاراکترها به استاندارد جستجوی برلیان (مطابق الگوی قبلی سیستم)
     */
    public static function normalizeAccountingChars(string $text): string {
        return strtr($text, [
            'ی' => 'ي',
            'ك' => 'ک',
            '٤' => '۴',
            '٥' => '۵',
            '٦' => '۶',
            'ة' => 'ه',
            'ـ' => '',
        ]);
    }

    /**
     * استانداردسازی متن سئویی (ی و ک فارسی، حذف کاراکترهای نامرئی اضافه)
     */
    private static function cleanSeoText(string $text): string {
        if ($text === '') {
            return '';
        }
        $text = strtr($text, [
            'ي' => 'ی',
            'ك' => 'ک',
            'ـ' => '',
        ]);
        // حذف نیم‌فاصله‌های تکراری یا چسبیده به فاصله (با regex یونیکد، نه trim بایتی!)
        $text = preg_replace('/\x{200C}+/u', "\u{200C}", $text) ?? $text;
        $text = preg_replace('/\s*\x{200C}\s*/u', "\u{200C}", $text) ?? $text;
        $text = preg_replace('/^[\s\x{200C}]+|[\s\x{200C}]+$/u', '', $text) ?? $text;
        return self::collapseSpaces($text);
    }

    /**
     * پاک‌سازی توکن برای نام برلیان
     */
    private static function cleanBerelianToken(string $text, bool $normalizeChars, bool $removeModelWord): string {
        if ($text === '') {
            return '';
        }
        // تبدیل نیم‌فاصله به فاصله (مثل «نسکافه‌ای» -> «نسکافه ای» و «کوله‌پشتی» -> «کوله پشتی»)
        $text = preg_replace('/\x{200C}+/u', ' ', $text) ?? $text;
        if ($removeModelWord) {
            $text = preg_replace('/(^|\s)مدل(\s|$)/u', ' ', $text) ?? $text;
        }
        if ($normalizeChars) {
            $text = self::normalizeAccountingChars($text);
        }
        return self::collapseSpaces($text);
    }

    /**
     * یکسان‌سازی متن برای مقایسه هوشمند عدم تکرار
     */
    private static function normalizeForCompare(string $text): string {
        $text = strtr($text, [
            'ي' => 'ی',
            'ك' => 'ک',
            'ئ' => 'ی',
            'آ' => 'ا',
            'أ' => 'ا',
            'إ' => 'ا',
            'ة' => 'ه',
            'ـ' => '',
            "\u{200C}" => ' ',
        ]);
        $text = mb_strtolower($text, 'UTF-8');
        return self::collapseSpaces($text);
    }

    /**
     * حذف پیشوند از ابتدای متن با در نظر گرفتن نیم‌فاصله، فاصله و حروف هم‌ارز فارسی/عربی
     */
    private static function stripLeadingNormalized(string $text, string $prefix): string {
        $text = ltrim($text);
        $normPrefix = self::normalizeForCompare($prefix);
        if ($text === '' || $normPrefix === '') {
            return $text;
        }

        $charMap = [
            'ی' => '[یيئ]',
            'ک' => '[کك]',
            'ا' => '[اآأإ]',
            'ه' => '[هة]',
        ];

        $words = preg_split('/\s+/u', $normPrefix, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $wordPatterns = [];
        foreach ($words as $word) {
            $chars = preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $p = '';
            foreach ($chars as $ch) {
                $p .= $charMap[$ch] ?? preg_quote($ch, '/');
                $p .= 'ـ*';
            }
            $wordPatterns[] = $p;
        }

        $pattern = '/^' . implode('[\s\x{200C}]*', $wordPatterns) . '(?=$|[\s\x{200C}\-–—_\/\(\)])[\s\x{200C}\-–—]*/iu';
        $stripped = preg_replace($pattern, '', $text, 1);
        return $stripped === null ? $text : trim($stripped);
    }

    private static function containsNormalized(string $haystack, string $needle): bool {
        $h = self::normalizeForCompare($haystack);
        $n = self::normalizeForCompare($needle);
        if ($h === '' || $n === '') {
            return false;
        }
        // تطبیق دقیق کلمه‌ای یا ابتدایی (تا «کیف» داخل «کیفیت» به اشتباه حذف نشود)
        $pattern = '/(^|\s)' . preg_quote($n, '/') . '(\s|$)/u';
        if (preg_match($pattern, $h) === 1) {
            return true;
        }
        // یا تطبیق در حالت حذف فاصله‌ها برای عبارات مرکب مثل «کوله‌پشتی» vs «کوله پشتی»
        $hNoSpace = str_replace(' ', '', $h);
        $nNoSpace = str_replace(' ', '', $n);
        if (mb_strlen($nNoSpace, 'UTF-8') >= 3 && mb_strpos($hNoSpace, $nNoSpace, 0, 'UTF-8') === 0) {
            return true;
        }
        return false;
    }

    private static function trimToLengthAtWordBoundary(string $text, int $maxLen): string {
        if ($maxLen <= 0) {
            return '';
        }
        if (mb_strlen($text, 'UTF-8') <= $maxLen) {
            return $text;
        }
        $slice = mb_substr($text, 0, $maxLen, 'UTF-8');
        $lastSpace = mb_strrpos($slice, ' ', 0, 'UTF-8');
        // فقط در صورتی روی مرز کلمه قطع کن که بخش باقی‌مانده معنادار باشد (حداقل ۶۵٪ فضای مجاز)
        if ($lastSpace !== false && $lastSpace >= (int)floor($maxLen * 0.65)) {
            $slice = mb_substr($slice, 0, $lastSpace, 'UTF-8');
        }
        return rtrim($slice, " \t\n\r\0\x0B-_");
    }

    private static function collapseSpaces(string $text): string {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    private static function joinNonEmpty(array $parts): string {
        $filtered = [];
        foreach ($parts as $p) {
            $p = self::collapseSpaces((string)$p);
            if ($p !== '') {
                $filtered[] = $p;
            }
        }
        return implode(' ', $filtered);
    }

    /**
     * تکمیل خودکار پیشوندهای دسته و اطلاعات برند از دیتابیس (فقط فیلدهایی که صریح ارسال نشده‌اند)
     */
    private function hydrateParamsFromDb(array $params): array {
        if ($this->db === null) {
            return $params;
        }

        if (!empty($params['category_id'])) {
            $catMeta = $this->resolveCategoryPrefixes((int)$params['category_id']);
            if (!array_key_exists('title_prefix', $params)) {
                $params['title_prefix'] = $catMeta['title_prefix'];
            }
            if (!array_key_exists('short_prefix', $params)) {
                $params['short_prefix'] = $catMeta['short_prefix'];
            }
            if (!array_key_exists('is_legacy', $params)) {
                $params['is_legacy'] = in_array($catMeta['root_category_id'], self::LEGACY_ROOT_CATEGORY_IDS, true);
            }
        }

        if (!empty($params['brand_id'])) {
            $brand = $this->fetchBrandRow((int)$params['brand_id']);
            if ($brand) {
                if (!array_key_exists('brand_name', $params)) {
                    $params['brand_name'] = $brand['name'] ?? '';
                }
                if (!array_key_exists('brand_short_name', $params)) {
                    $params['brand_short_name'] = $brand['short_name'] ?? '';
                }
                if (!array_key_exists('show_in_title', $params)) {
                    $params['show_in_title'] = isset($brand['show_in_title']) ? (int)$brand['show_in_title'] : 1;
                }
            }
        }

        if (!empty($params['model_id']) && !array_key_exists('model_name', $params)) {
            $stmt = $this->db->prepare("SELECT name FROM models WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => (int)$params['model_id']]);
            $params['model_name'] = (string)($stmt->fetchColumn() ?: '');
        }

        if (!empty($params['color_id']) && !array_key_exists('color_name', $params)) {
            $stmt = $this->db->prepare("SELECT name FROM colors WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => (int)$params['color_id']]);
            $params['color_name'] = (string)($stmt->fetchColumn() ?: '');
        }

        return $params;
    }

    private function fetchCategoryRow(int $categoryId): ?array {
        if (array_key_exists($categoryId, $this->categoryCache)) {
            return $this->categoryCache[$categoryId];
        }
        $stmt = $this->db->prepare("SELECT id, parent_id, name, title_prefix, short_prefix FROM categories WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $categoryId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $this->categoryCache[$categoryId] = $row;
        return $row;
    }

    private function fetchBrandRow(int $brandId): ?array {
        $stmt = $this->db->prepare("SELECT id, name, short_name, show_in_title FROM brands WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $brandId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
?>
