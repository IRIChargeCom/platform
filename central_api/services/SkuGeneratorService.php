<?php
/**
 * SkuGeneratorService
 *
 * این سرویس مسئول تولید SKUهای منحصر به فرد بر اساس قوانین تعریف شده
 * برای هر دسته‌بندی محصول است.
 */
class SkuGeneratorService {
    private PDO $db;

    public function __construct($db) {
        $this->db = $db;
    }

    /**
     * نگاشت استاندارد سایزهای رایج فارسی/انگلیسی به کدهای کوتاه انگلیسی بزرگ
     */
    private const SIZE_MAP = [
        'فری سایز'   => 'FS',
        'فریسایز'    => 'FS',
        'free size'  => 'FS',
        'freesize'   => 'FS',
        'free'       => 'FS',
        'تک سایز'    => 'OS',
        'تکسایز'     => 'OS',
        'one size'   => 'OS',
        'onesize'    => 'OS',
        'کوچک'       => 'S',
        'small'      => 'S',
        'متوسط'      => 'M',
        'medium'     => 'M',
        'بزرگ'       => 'L',
        'large'      => 'L',
        'ایکس لارج'  => 'XL',
        '۲ایکس لارج' => 'XXL',
        '2ایکس لارج' => 'XXL',
        'بیگ'        => 'BIG',
        'بیگ سایز'   => 'BIG',
    ];

    /**
     * SKU نهایی را برای یک تنوع محصول جدید تولید می‌کند.
     *
     * @param int $category_id شناسه دسته‌بندی محصول
     * @param int $brand_id شناسه برند
     * @param int $model_id شناسه مدل
     * @param int $color_id شناسه رنگ
     * @param string $size سایز محصول
     * @return string|null SKU تولید شده یا null در صورت نبود قانون برای دسته‌بندی
     * @throws InvalidArgumentException اگر SKU نهایی شامل کاراکتر غیرمجاز یا الگوهای جایگزین‌نشده باشد
     */
    public function generateSku(int $category_id, int $brand_id, int $model_id, int $color_id, string $size): ?string {
        // ۱. الگوی ساخت SKU را از دسته‌بندی مربوطه دریافت کن
        $rule = $this->getRuleForCategory($category_id);
        if (!$rule || !isset($rule['template'])) {
            error_log("SKU generation failed: No rule found for category ID: " . $category_id);
            return null;
        }
        $template = (string)$rule['template'];

        // ۲. کدهای مورد نیاز برای جایگذاری در الگو را از دیتابیس بخوان
        $brand_code = $this->getBrandCode($brand_id);
        $model_code = $this->getModelCode($model_id);
        $color_code = $this->getColorCode($color_id);

        // نرمال‌سازی سایز (اگر الگو شامل {size} باشد و مقدار خالی باشد، پیش‌فرض OS)
        $hasSizeToken = strpos($template, '{size}') !== false;
        $normalized_size = $this->normalizeSize($size, $hasSizeToken);

        // ۳. کدها را در الگو جایگزین کن
        $category_code = isset($rule['category_code']) ? strtoupper(trim((string)$rule['category_code'])) : '';
        $sku = str_replace('{category_code}', $category_code, $template);
        $sku = str_replace('{brand_code}', $brand_code, $sku);
        $sku = str_replace('{model_code}', $model_code, $sku);
        $sku = str_replace('{color_code}', $color_code, $sku);
        $sku = str_replace('{size}', $normalized_size, $sku);

        // ۴. نرمال‌سازی و اعتبارسنجی اجباری خروجی نهایی
        return $this->normalizeAndValidateSku($sku);
    }

    /**
     * نرمال‌سازی مقدار سایز به حروف بزرگ انگلیسی و اعداد
     */
    public function normalizeSize(string $size, bool $defaultOsWhenEmpty = false): string {
        $normalized = trim($size);
        // تبدیل اعداد فارسی و عربی به انگلیسی
        $normalized = str_replace(
            ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹','٠','١','٢','٣','٤','٥','٦','٧','٨','٩','ي','ك','‌'],
            ['0','1','2','3','4','5','6','7','8','9','0','1','2','3','4','5','6','7','8','9','ی','ک',' '],
            $normalized
        );
        // یکسان‌سازی فاصله‌های متعدد
        $normalized = preg_replace('/\s+/u', ' ', $normalized) ?? $normalized;

        if ($normalized === '') {
            return $defaultOsWhenEmpty ? 'OS' : '';
        }

        $lowerKey = mb_strtolower($normalized, 'UTF-8');
        if (isset(self::SIZE_MAP[$lowerKey])) {
            return self::SIZE_MAP[$lowerKey];
        }

        // نرمال‌سازی اسلش به خط تیره (مثل 37/38 -> 37-38) و حذف فاصله کنار cm (مثل 31 cm -> 31CM)
        $normalized = preg_replace('/\s*\/\s*/u', '-', $normalized) ?? $normalized;
        $normalized = preg_replace('/\s*-\s*/u', '-', $normalized) ?? $normalized;
        $normalized = preg_replace('/([0-9])\s+(cm)\b/iu', '$1CM', $normalized) ?? $normalized;
        $normalized = preg_replace('/-+/u', '-', $normalized) ?? $normalized;
        $normalized = trim($normalized, '- ');

        // اگر فقط حروف انگلیسی/عدد/خط تیره باشد به حروف بزرگ تبدیل شود
        $upper = strtoupper($normalized);
        if (!preg_match('/^[A-Z0-9-]+$/', $upper)) {
            throw new InvalidArgumentException(
                "مقدار سایز «{$size}» برای تولید SKU استاندارد نیست. فقط حروف انگلیسی، عدد، خط تیره یا مقادیر استاندارد (مثل فری سایز -> FS، تک سایز -> OS) مجاز است."
            );
        }

        return $upper;
    }

    /**
     * نرمال‌سازی و اعتبارسنجی اجباری SKU نهایی (فقط /^[A-Z0-9-]+$/)
     */
    public function normalizeAndValidateSku(string $sku): string {
        $normalized = strtoupper(trim($sku));
        // پاکسازی خط تیره‌های تکراری و ابتدا/انتها (مثلاً وقتی category_code خالی است)
        $normalized = preg_replace('/-+/', '-', $normalized) ?? $normalized;
        $normalized = trim($normalized, '-');

        if ($normalized === '' || !preg_match('/^[A-Z0-9-]+$/', $normalized)) {
            throw new InvalidArgumentException(
                "SKU تولیدشده «{$sku}» معتبر نیست. فقط حروف بزرگ انگلیسی (A-Z)، اعداد (0-9) و خط تیره (-) مجاز است."
            );
        }

        return $normalized;
    }

    /**
     * الگوی ساخت SKU را برای یک دسته‌بندی خاص (با ارث‌بری از والد) از دیتابیس می‌خواند
     * @param int $category_id
     * @return array|null
     */
    public function getRuleForCategory(int $category_id): ?array {
        $currentId = $category_id;
        $guard = 0;
        while ($currentId > 0 && $guard < 20) {
            $query = "SELECT parent_id, sku_format_rule FROM categories WHERE id = :id LIMIT 1";
            $stmt = $this->db->prepare($query);
            $stmt->bindParam(':id', $currentId, PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) return null;
            if (!empty($row['sku_format_rule'])) {
                $decoded = json_decode($row['sku_format_rule'], true);
                if (is_array($decoded) && !empty($decoded['template'])) {
                    return $decoded;
                }
            }
            $currentId = !empty($row['parent_id']) ? (int)$row['parent_id'] : 0;
            $guard++;
        }
        return null;
    }

    /**
     * (متد داخلی) کد حروفی یک برند را برمی‌گرداند
     * @param int $brand_id
     * @return string
     */
    private function getBrandCode(int $brand_id): string {
        $query = "SELECT code FROM brands WHERE id = :id LIMIT 1";
        $stmt = $this->db->prepare($query);
        $stmt->bindParam(':id', $brand_id, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchColumn() ?: '';
    }

    /**
     * (متد داخلی) کد عددی یک مدل را برمی‌گرداند
     * @param int $model_id
     * @return string
     */
    private function getModelCode(int $model_id): string {
        $query = "SELECT code FROM models WHERE id = :id LIMIT 1";
        $stmt = $this->db->prepare($query);
        $stmt->bindParam(':id', $model_id, PDO::PARAM_INT);
        $stmt->execute();
        return (string)$stmt->fetchColumn() ?: '';
    }

    /**
     * (متد داخلی) کد عددی یک رنگ را برمی‌گرداند
     * @param int $color_id
     * @return string
     */
    private function getColorCode(int $color_id): string {
        $query = "SELECT code FROM colors WHERE id = :id LIMIT 1";
        $stmt = $this->db->prepare($query);
        $stmt->bindParam(':id', $color_id, PDO::PARAM_INT);
        $stmt->execute();
        return (string)$stmt->fetchColumn() ?: '';
    }
}
?>