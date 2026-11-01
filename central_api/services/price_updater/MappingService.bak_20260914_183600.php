<?php
/**
 * ===================================================================
 * Smart Price Updater - Mapping Service
 * ===================================================================
 * سرویس مدیریت مپینگ اصطلاحات تامین‌کننده به سیستم پاچین
 * و مدیریت والدهای ترکیبی (Mixed Parents) و قوانین تفکیک سایز
 * 
 * ویژگی‌ها:
 * ۱. تبدیل واژگان شرکت (مردانه، زنانه، پسرانه...) به پسوند مدل در پاچین ("", "میانه", "نوجوان"...)
 * ۲. ذخیره و بازیابی فیلتر سایزهای اختصاصی برای والدهای ترکیبی (مثل کاسپین)
 * ۳. تشخیص خودکار والدهای ترکیبی بر اساس تنوع سایز و رده‌های سنی
 * ۴. مدیریت استراتژی حل تداخل سایزهای مشترک (مثل ۴۰-۴۱)
 */

namespace Services\PriceUpdater;

use PDO;
use Exception;

class MappingService {
    private PDO $db;
    private Logger $logger;

    public function __construct(PDO $db, ?Logger $logger = null) {
        $this->db = $db;
        $this->logger = $logger ?? new Logger($db);
    }

    /**
     * دریافت تمام مپینگ‌های نام برای یک برند خاص
     *
     * @param int $brandId
     * @return array
     */
    public function getMappingsForBrand(int $brandId): array {
        $stmt = $this->db->prepare("
            SELECT * FROM price_list_mappings 
            WHERE brand_id = ? 
            ORDER BY id ASC
        ");
        $stmt->execute([$brandId]);
        $mappings = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // اگر مپینگی برای این برند ثبت نشده بود، از پیش‌فرض‌های سراسری (پاپا ۵۱ یا نگاران ۵۷) الگو می‌گیریم
        if (empty($mappings)) {
            $fallbackStmt = $this->db->prepare("
                SELECT * FROM price_list_mappings 
                WHERE brand_id IN (51, 57) 
                GROUP BY supplier_term 
                ORDER BY id ASC
            ");
            $fallbackStmt->execute();
            $mappings = $fallbackStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        return $mappings;
    }

    /**
     * ذخیره یا بروزرسانی یک سطر مپینگ برای برند
     */
    public function saveMapping(
        int $brandId, 
        string $supplierTerm, 
        string $pachinSuffix, 
        ?string $ageGroup = null, 
        ?int $sizeMin = null, 
        ?int $sizeMax = null
    ): bool {
        $sql = "
            INSERT INTO price_list_mappings 
            (brand_id, supplier_term, pachin_suffix, age_group, size_min, size_max)
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE 
                pachin_suffix = VALUES(pachin_suffix),
                age_group = VALUES(age_group),
                size_min = VALUES(size_min),
                size_max = VALUES(size_max)
        ";
        $stmt = $this->db->prepare($sql);
        return $stmt->execute([$brandId, trim($supplierTerm), trim($pachinSuffix), $ageGroup, $sizeMin, $sizeMax]);
    }

    /**
     * واکشی تنظیمات اختصاصی سایز برای والدهای ترکیبی (Model Size Overrides)
     *
     * @param int $brandId
     * @param int|null $modelId
     * @return array
     */
    public function getModelSizeOverrides(int $brandId, ?int $modelId = null): array {
        if ($modelId !== null) {
            $stmt = $this->db->prepare("
                SELECT * FROM price_model_size_overrides 
                WHERE brand_id = ? AND model_id = ?
            ");
            $stmt->execute([$brandId, $modelId]);
        } else {
            $stmt = $this->db->prepare("
                SELECT o.*, m.name as model_name 
                FROM price_model_size_overrides o
                JOIN models m ON o.model_id = m.id
                WHERE o.brand_id = ?
            ");
            $stmt->execute([$brandId]);
        }
        
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            if (!empty($row['size_filter'])) {
                $row['size_filter_array'] = is_string($row['size_filter']) ? json_decode($row['size_filter'], true) : $row['size_filter'];
            } else {
                $row['size_filter_array'] = [];
            }
        }
        return $rows;
    }

    /**
     * ذخیره فیلتر سایز و سیاست حل تداخل برای یک مدل خاص (والد ترکیبی)
     */
    public function saveModelSizeOverride(
        int $brandId, 
        int $modelId, 
        string $supplierTerm, 
        array $sizeFilter, 
        string $conflictResolution = 'manual'
    ): bool {
        $jsonSizes = json_encode(array_values(array_unique(array_filter($sizeFilter))), JSON_UNESCAPED_UNICODE);
        $sql = "
            INSERT INTO price_model_size_overrides 
            (brand_id, model_id, supplier_term, size_filter, conflict_resolution)
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE 
                size_filter = VALUES(size_filter),
                conflict_resolution = VALUES(conflict_resolution),
                updated_at = CURRENT_TIMESTAMP
        ";
        $stmt = $this->db->prepare($sql);
        return $stmt->execute([$brandId, $modelId, trim($supplierTerm), $jsonSizes, $conflictResolution]);
    }

    /**
     * بررسی اینکه آیا این مدل، یک والد ترکیبی (حاوی طیف گسترده سایزها یا چند رده سنی) است یا خیر
     *
     * @param int $modelId
     * @return array ['is_mixed' => bool, 'sizes' => array, 'age_groups' => array, 'reason' => string]
     */
    public function inspectModelStructure(int $modelId): array {
        $stmt = $this->db->prepare("
            SELECT DISTINCT pv.size, pv.age_group
            FROM product_variants pv
            JOIN products p ON pv.product_id = p.id
            WHERE p.model_id = ?
        ");
        $stmt->execute([$modelId]);
        $variants = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $sizes = [];
        $ageGroups = [];
        foreach ($variants as $v) {
            if (!empty($v['size'])) $sizes[$v['size']] = true;
            if (!empty($v['age_group'])) $ageGroups[$v['age_group']] = true;
        }

        $sizeList = array_keys($sizes);
        $ageGroupList = array_keys($ageGroups);

        // تحلیل عددی سایزها
        $numericSizes = [];
        foreach ($sizeList as $s) {
            if (is_numeric($s)) {
                $val = (int)$s;
                // اگر ۴ رقمی بود مثل 4041
                if ($val > 1000) {
                    $numericSizes[] = (int)substr((string)$val, 0, 2);
                    $numericSizes[] = (int)substr((string)$val, 2, 2);
                } else {
                    $numericSizes[] = $val;
                }
            }
        }

        $isMixed = false;
        $reason = '';

        if (count($ageGroupList) > 1) {
            $isMixed = true;
            $reason = 'چند رده سنی مختلف در این والد وجود دارد (' . implode(', ', $ageGroupList) . ')';
        } elseif (!empty($numericSizes)) {
            $minSize = min($numericSizes);
            $maxSize = max($numericSizes);
            if (($maxSize - $minSize) >= 7) {
                $isMixed = true;
                $reason = "دامنه سایز وسیع از $minSize تا $maxSize (مردانه و زنانه یکجا)";
            }
        }

        return [
            'model_id' => $modelId,
            'is_mixed' => $isMixed,
            'reason' => $reason,
            'sizes' => $sizeList,
            'age_groups' => $ageGroupList
        ];
    }

    /**
     * دریافت لیست کدهای اختصاصی تامین‌کننده متصل‌شده به مدل‌ها (مخصوص برندهایی مثل پاپا)
     *
     * @param int $brandId
     * @return array
     */
    public function getSupplierCodes(int $brandId): array {
        $stmt = $this->db->prepare("
            SELECT sc.*, m.name as model_name, m.code as model_code 
            FROM price_supplier_codes sc
            JOIN models m ON sc.model_id = m.id
            WHERE sc.brand_id = ?
            ORDER BY sc.supplier_code ASC
        ");
        $stmt->execute([$brandId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * ذخیره یا بروزرسانی اتصال کد اختصاصی کارخانه به مدل پاچین
     *
     * @param int $brandId
     * @param string $supplierCode
     * @param int $modelId
     * @param string|null $notes
     * @return bool
     */
    public function saveSupplierCode(int $brandId, string $supplierCode, int $modelId, ?string $notes = null): bool {
        $sql = "
            INSERT INTO price_supplier_codes 
            (brand_id, supplier_code, model_id, notes)
            VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE 
                model_id = VALUES(model_id),
                notes = VALUES(notes),
                updated_at = CURRENT_TIMESTAMP
        ";
        $stmt = $this->db->prepare($sql);
        return $stmt->execute([$brandId, strtoupper(trim($supplierCode)), $modelId, $notes]);
    }
}
