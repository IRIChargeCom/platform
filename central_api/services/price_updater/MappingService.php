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
            foreach ($mappings as &$m) {
                $m['is_inherited'] = true;
            }
        } else {
            foreach ($mappings as &$m) {
                $m['is_inherited'] = false;
            }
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
        ?int $sizeMax = null,
        ?int $id = null
    ): bool {
        if ($id !== null && $id > 0) {
            $stmt = $this->db->prepare("
                UPDATE price_list_mappings 
                SET brand_id = ?, supplier_term = ?, pachin_suffix = ?, age_group = ?, size_min = ?, size_max = ? 
                WHERE id = ?
            ");
            return $stmt->execute([$brandId, trim($supplierTerm), trim($pachinSuffix), $ageGroup, $sizeMin, $sizeMax, $id]);
        }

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
     * حذف یک سطر مپینگ بر اساس شناسه
     */
    public function deleteMapping(int $id): bool {
        $stmt = $this->db->prepare("DELETE FROM price_list_mappings WHERE id = ?");
        return $stmt->execute([$id]);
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
                $decoded = is_string($row['size_filter']) ? json_decode($row['size_filter'], true) : $row['size_filter'];
                $row['size_filter_array'] = is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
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
        $stringSizes = array_values(array_unique(array_filter(array_map('strval', $sizeFilter), fn($s) => $s !== '')));
        $jsonSizes = json_encode($stringSizes, JSON_UNESCAPED_UNICODE);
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

        // مرتب‌سازی صعودی و منظم سایزها (مثلاً: 37, 38, 39, 40, 4041, 41, ...)
        usort($sizeList, function($a, $b) {
            $numA = (int)preg_replace('/[^0-9]/', '', $a);
            $numB = (int)preg_replace('/[^0-9]/', '', $b);
            $valA = ($numA > 1000) ? (int)substr((string)$numA, 0, 2) : $numA;
            $valB = ($numB > 1000) ? (int)substr((string)$numB, 0, 2) : $numB;
            if ($valA === $valB) {
                return $numA <=> $numB;
            }
            return $valA <=> $valB;
        });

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
            // والد ترکیبی زمانی است که بازه سایز مدل از بیش از یک رده استاندارد عبور کند (مانند زنانه و مردانه ۳۷ تا ۴۵)
            if (($minSize <= 38 && $maxSize >= 42) || ($minSize <= 28 && $maxSize >= 34) || ($minSize <= 32 && $maxSize >= 39)) {
                $isMixed = true;
                $reason = "دامنه سایز از چند رده سنی/جنسیتی ($minSize تا $maxSize) در یک مدل";
            }
        }

        return [
            'model_id' => $modelId,
            'is_mixed' => $isMixed,
            'reason' => $reason,
            'sizes' => array_values(array_map('strval', $sizeList)),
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

    /**
     * دریافت لیست واژه‌نامه و قوانین تصحیح کلمات غلط PDF
     *
     * @param int|null $brandId
     * @return array
     */
    public function getWordCorrections(?int $brandId = null): array {
        if ($brandId !== null && $brandId > 0) {
            $stmt = $this->db->prepare("
                SELECT * FROM price_word_corrections 
                WHERE brand_id = ? OR brand_id IS NULL
                ORDER BY LENGTH(wrong_word) DESC, id ASC
            ");
            $stmt->execute([$brandId]);
        } else {
            $stmt = $this->db->query("
                SELECT * FROM price_word_corrections 
                ORDER BY LENGTH(wrong_word) DESC, id ASC
            ");
        }
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * ذخیره یا بروزرسانی قاعده تصحیح واژگان
     *
     * @param string $wrongWord
     * @param string $correctWord
     * @param int|null $brandId
     * @param bool $isRegex
     * @param string|null $description
     * @return int شناسه رکورد
     */
    public function saveWordCorrection(
        string $wrongWord, 
        string $correctWord, 
        ?int $brandId = null, 
        bool $isRegex = false, 
        ?string $description = null
    ): int {
        $sql = "
            INSERT INTO price_word_corrections 
            (brand_id, wrong_word, correct_word, is_regex, description)
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE 
                correct_word = VALUES(correct_word),
                is_regex = VALUES(is_regex),
                description = VALUES(description),
                updated_at = CURRENT_TIMESTAMP
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ($brandId > 0 ? $brandId : null),
            trim($wrongWord),
            trim($correctWord),
            $isRegex ? 1 : 0,
            $description
        ]);
        return (int)$this->db->lastInsertId();
    }

    /**
     * حذف یک قاعده تصحیح واژه
     *
     * @param int $id
     * @return bool
     */
    public function deleteWordCorrection(int $id): bool {
        $stmt = $this->db->prepare("DELETE FROM price_word_corrections WHERE id = ?");
        return $stmt->execute([$id]);
    }

    /**
     * دریافت نگاشت‌های تأییدشده نهایی توسط کاربر (حافظه سیستم) برای یک برند
     *
     * @param int $brandId
     * @return array
     */
    public function getConfirmedMappings(int $brandId): array {
        $stmt = $this->db->prepare("
            SELECT cm.*, m.name as current_model_name, m.code as current_model_code
            FROM price_confirmed_mappings cm
            JOIN models m ON cm.model_id = m.id
            WHERE cm.brand_id = ? AND cm.is_confirmed = 1
            ORDER BY cm.id ASC
        ");
        $stmt->execute([$brandId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * ذخیره یا بروزرسانی یک نگاشت تأییدشده نهایی (به خاطر سپردن اتصال)
     */
    public function saveConfirmedMapping(
        int $brandId, 
        string $supplierName, 
        ?string $supplierCode, 
        int $modelId, 
        ?string $modelName = null, 
        ?array $selectedSizes = null, 
        bool $isConfirmed = true
    ): bool {
        $supplierName = trim($supplierName);
        if (empty($supplierName) || $brandId <= 0 || $modelId <= 0) {
            return false;
        }

        $code = !empty($supplierCode) ? strtoupper(trim($supplierCode)) : null;
        $sizesJson = !empty($selectedSizes) ? json_encode(array_values(array_unique(array_map('strval', $selectedSizes))), JSON_UNESCAPED_UNICODE) : null;

        $sql = "
            INSERT INTO price_confirmed_mappings 
            (brand_id, supplier_name, supplier_code, model_id, model_name, selected_sizes, is_confirmed)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE 
                supplier_code = COALESCE(VALUES(supplier_code), supplier_code),
                model_id = VALUES(model_id),
                model_name = VALUES(model_name),
                selected_sizes = VALUES(selected_sizes),
                is_confirmed = VALUES(is_confirmed),
                updated_at = CURRENT_TIMESTAMP
        ";
        $stmt = $this->db->prepare($sql);
        $res = $stmt->execute([
            $brandId,
            $supplierName,
            $code,
            $modelId,
            $modelName,
            $sizesJson,
            $isConfirmed ? 1 : 0
        ]);

        $this->logger->logInfo("نگاشت تأییدشده برای قلم '$supplierName' به مدل '$modelName' ($modelId) ذخیره شد.");
        return $res;
    }

    /**
     * ذخیره دسته‌ای نگاشت‌های تأییدشده
     */
    public function batchSaveConfirmedMappings(int $brandId, array $items): int {
        $saved = 0;
        foreach ($items as $item) {
            $name = $item['extracted_name'] ?? ($item['supplier_name'] ?? '');
            $code = $item['supplier_code'] ?? ($item['code'] ?? null);
            $modelId = (int)($item['model_id'] ?? 0);
            $modelName = $item['model_name'] ?? null;
            $sizes = $item['selected_sizes'] ?? null;
            $isConfirmed = isset($item['is_confirmed']) ? (bool)$item['is_confirmed'] : true;

            if ($this->saveConfirmedMapping($brandId, $name, $code, $modelId, $modelName, $sizes, $isConfirmed)) {
                $saved++;
            }
        }
        return $saved;
    }

    /**
     * حذف یا غیرفعال‌سازی یک نگاشت تأییدشده (فراموشی اتصال)
     */
    public function deleteConfirmedMapping(int $brandId, string $supplierName, ?string $supplierCode = null): bool {
        if (!empty($supplierCode)) {
            $code = strtoupper(trim($supplierCode));
            $stmt = $this->db->prepare("
                UPDATE price_confirmed_mappings 
                SET is_confirmed = 0, updated_at = CURRENT_TIMESTAMP 
                WHERE brand_id = ? AND (supplier_name = ? OR supplier_code = ?)
            ");
            return $stmt->execute([$brandId, trim($supplierName), $code]);
        }
        $stmt = $this->db->prepare("
            UPDATE price_confirmed_mappings 
            SET is_confirmed = 0, updated_at = CURRENT_TIMESTAMP 
            WHERE brand_id = ? AND supplier_name = ?
        ");
        return $stmt->execute([$brandId, trim($supplierName)]);
    }
}
