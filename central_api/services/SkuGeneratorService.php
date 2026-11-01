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
     * SKU نهایی را برای یک تنوع محصول جدید تولید می‌کند.
     *
     * @param int $category_id شناسه دسته‌بندی محصول
     * @param int $brand_id شناسه برند
     * @param int $model_id شناسه مدل
     * @param int $color_id شناسه رنگ
     * @param string $size سایز محصول
     * @return string|null SKU تولید شده یا null در صورت شکست (مثلا اگر قانونی برای دسته‌بندی تعریف نشده باشد)
     */
    public function generateSku(int $category_id, int $brand_id, int $model_id, int $color_id, string $size): ?string {
        // ۱. الگوی ساخت SKU را از دسته‌بندی مربوطه دریافت کن
        $rule = $this->getRuleForCategory($category_id);
        if (!$rule || !isset($rule['template'])) {
            // اگر قانونی برای این دسته‌بندی تعریف نشده باشد، امکان ساخت SKU وجود ندارد
            error_log("SKU generation failed: No rule found for category ID: " . $category_id);
            return null;
        }
        $template = $rule['template'];

        // ۲. کدهای مورد نیاز برای جایگذاری در الگو را از دیتابیس بخوان
        $brand_code = $this->getBrandCode($brand_id);
        $model_code = $this->getModelCode($model_id);
        $color_code = $this->getColorCode($color_id);
        
        // سایز نیازی به کدینگ ندارد و مستقیما استفاده می‌شود

        // ۳. کدها را در الگو جایگزین کن
        $sku = str_replace('{brand_code}', $brand_code, $template);
        $sku = str_replace('{model_code}', $model_code, $sku);
        $sku = str_replace('{color_code}', $color_code, $sku);
        $sku = str_replace('{size}', $size, $sku);

        return $sku;
    }

    /**
     * (متد داخلی) الگوی ساخت SKU را برای یک دسته‌بندی خاص از دیتابیس می‌خواند
     * @param int $category_id
     * @return array|null
     */
    private function getRuleForCategory(int $category_id): ?array {
        // نکته: در یک معماری کامل‌تر، این کوئری باید در CategoryRepository قرار گیرد
        $query = "SELECT sku_format_rule FROM categories WHERE id = :id LIMIT 1";
        $stmt = $this->db->prepare($query);
        $stmt->bindParam(':id', $category_id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        
        return $row ? json_decode($row['sku_format_rule'], true) : null;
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