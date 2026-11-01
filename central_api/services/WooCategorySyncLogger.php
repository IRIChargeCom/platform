<?php
/**
 * WooCategorySyncLogger
 * 
 * سرویس اختصاصی لاگینگ، پیگیری و مانیتورینگ عملکرد تطبیق دسته‌بندی‌ها
 * و تگ‌های فیلتر در زمان ارسال محصولات به ووکامرس.
 * 
 * دارای قابلیت فعال/غیرفعال‌سازی سریع (Toggle) توسط مدیر سیستم.
 */
require_once __DIR__ . '/../config/Database.php';

class WooCategorySyncLogger {
    private PDO $db;

    public function __construct(?PDO $db = null) {
        $this->db = $db ?? (new Database())->getConnection();
    }

    /**
     * بررسی فعال بودن سیستم لاگینگ تطبیق دسته‌بندی
     */
    public function isLoggingEnabled(): bool {
        try {
            $stmt = $this->db->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'woo_category_sync_logging' LIMIT 1");
            $stmt->execute();
            $val = $stmt->fetchColumn();
            return ($val === false || $val === null || $val === '1' || $val === 1);
        } catch (Exception $e) {
            return true; // در صورت بروز هرگونه استثنا، پیش‌فرض روشن باشد
        }
    }

    /**
     * فعال یا غیرفعال‌سازی لاگینگ تطبیق دسته‌بندی
     */
    public function setLoggingEnabled(bool $enabled): bool {
        try {
            $val = $enabled ? '1' : '0';
            $stmt = $this->db->prepare("INSERT INTO system_settings (setting_key, setting_value, description) 
                                        VALUES ('woo_category_sync_logging', :val, 'وضعیت لاگینگ دسته‌بندی ووکامرس')
                                        ON DUPLICATE KEY UPDATE setting_value = :val2");
            $stmt->bindParam(':val', $val);
            $stmt->bindParam(':val2', $val);
            return $stmt->execute();
        } catch (Exception $e) {
            error_log("Failed to setLoggingEnabled: " . $e->getMessage());
            return false;
        }
    }

    /**
     * ثبت رکورد تطبیق دسته‌بندی برای یک محصول
     */
    public function logSync(
        int $productId,
        string $sku,
        ?string $productName,
        int $centralCatId,
        ?string $centralCatName,
        ?int $wooCatId,
        ?string $wooCatName,
        bool $isFallback,
        ?string $fallbackParentName = null,
        string $actionType = 'CATEGORY_SYNC',
        ?array $appliedTags = null,
        string $status = 'SUCCESS',
        ?string $details = null
    ): bool {
        if (!$this->isLoggingEnabled()) {
            return false; // لاگینگ توسط کاربر خاموش شده است
        }

        try {
            $query = "INSERT INTO woo_category_sync_logs (
                        product_id, sku, product_name, central_category_id, central_category_name,
                        woo_category_id, woo_category_name, is_fallback, fallback_parent_name,
                        action_type, applied_tags, status, details
                      ) VALUES (
                        :product_id, :sku, :product_name, :central_cat_id, :central_cat_name,
                        :woo_cat_id, :woo_cat_name, :is_fallback, :fallback_parent_name,
                        :action_type, :applied_tags, :status, :details
                      )";

            $stmt = $this->db->prepare($query);
            $tagsJson = !empty($appliedTags) ? json_encode($appliedTags, JSON_UNESCAPED_UNICODE) : null;
            $fallbackInt = $isFallback ? 1 : 0;

            $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
            $stmt->bindValue(':sku', $sku);
            $stmt->bindValue(':product_name', $productName);
            $stmt->bindValue(':central_cat_id', $centralCatId, PDO::PARAM_INT);
            $stmt->bindValue(':central_cat_name', $centralCatName);
            $stmt->bindValue(':woo_cat_id', $wooCatId, $wooCatId !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $stmt->bindValue(':woo_cat_name', $wooCatName);
            $stmt->bindValue(':is_fallback', $fallbackInt, PDO::PARAM_INT);
            $stmt->bindValue(':fallback_parent_name', $fallbackParentName);
            $stmt->bindValue(':action_type', $actionType);
            $stmt->bindValue(':applied_tags', $tagsJson);
            $stmt->bindValue(':status', $status);
            $stmt->bindValue(':details', $details);

            return $stmt->execute();
        } catch (Exception $e) {
            error_log("Failed to insert woo_category_sync_logs: " . $e->getMessage());
            return false;
        }
    }

    /**
     * واکشی لاگ‌ها با قابلیت جستجو، فیلتر و صفحه‌بندی
     */
    public function getLogs(int $limit = 50, int $offset = 0, ?string $search = null, ?bool $onlyFallback = null): array {
        try {
            $conditions = [];
            $params = [];

            if ($search !== null && trim($search) !== '') {
                $conditions[] = "(sku LIKE :search OR product_name LIKE :search2 OR central_category_name LIKE :search3)";
                $searchTerm = '%' . trim($search) . '%';
                $params[':search'] = $searchTerm;
                $params[':search2'] = $searchTerm;
                $params[':search3'] = $searchTerm;
            }

            if ($onlyFallback === true) {
                $conditions[] = "is_fallback = 1";
            }

            $where = !empty($conditions) ? "WHERE " . implode(' AND ', $conditions) : "";

            // شمارش کل رکوردهای منطبق
            $countQuery = "SELECT COUNT(*) FROM woo_category_sync_logs {$where}";
            $countStmt = $this->db->prepare($countQuery);
            $countStmt->execute($params);
            $totalCount = (int)$countStmt->fetchColumn();

            // دریافت لاگ‌ها با محدودیت
            $dataQuery = "SELECT * FROM woo_category_sync_logs {$where} ORDER BY created_at DESC LIMIT :limit OFFSET :offset";
            $dataStmt = $this->db->prepare($dataQuery);

            foreach ($params as $k => $v) {
                $dataStmt->bindValue($k, $v);
            }
            $dataStmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $dataStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $dataStmt->execute();
            $logs = $dataStmt->fetchAll(PDO::FETCH_ASSOC);

            // آمار کلی
            $fallbackCount = (int)$this->db->query("SELECT COUNT(*) FROM woo_category_sync_logs WHERE is_fallback = 1")->fetchColumn();

            return [
                'total' => $totalCount,
                'fallback_count' => $fallbackCount,
                'logging_enabled' => $this->isLoggingEnabled(),
                'data' => $logs
            ];
        } catch (Exception $e) {
            error_log("Error in getLogs: " . $e->getMessage());
            return ['total' => 0, 'fallback_count' => 0, 'logging_enabled' => true, 'data' => []];
        }
    }

    /**
     * پاکسازی لاگ‌های قدیمی
     */
    public function cleanOldLogs(int $days = 60): int {
        try {
            $stmt = $this->db->prepare("DELETE FROM woo_category_sync_logs WHERE created_at < NOW() - INTERVAL :days DAY");
            $stmt->bindValue(':days', $days, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->rowCount();
        } catch (Exception $e) {
            return 0;
        }
    }
}
?>
