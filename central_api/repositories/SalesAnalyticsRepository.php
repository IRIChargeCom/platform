<?php
/**
 * SalesAnalyticsRepository
 *
 * لایه دسترسی به داده‌ها برای تحلیل فروش برلیان از اسناد حسابداری و کاتالوگ محصولات.
 */
class SalesAnalyticsRepository
{
    private PDO $conn;

    public function __construct(PDO $db)
    {
        $this->conn = $db;
    }

    /**
     * دریافت اسناد حسابداری (خروج و ورود) در بازه تاریخ شمسی ۸ رقمی و انبار اختیاری.
     *
     * @param int $fromJalaliDate تاریخ شروع به فرمت YYYYMMDD (مثلا 14050901)
     * @param int $toJalaliDate   تاریخ پایان به فرمت YYYYMMDD (مثلا 14050930)
     * @param int|null $warehouseId شناسه انبار (اختیاری)
     * @return array
     */
    public function findDocumentSnapshotsByDateRange(int $fromJalaliDate, int $toJalaliDate, ?int $warehouseId = null): array
    {
        $where = "WHERE s.document_type IN ('khoroj', 'vorod')
                  AND CAST(JSON_UNQUOTE(JSON_EXTRACT(s.snapshot_data, '$.Header.Date')) AS UNSIGNED) BETWEEN :from_date AND :to_date";

        $params = [
            ':from_date' => $fromJalaliDate,
            ':to_date' => $toJalaliDate,
        ];

        if ($warehouseId !== null && $warehouseId > 0) {
            $where .= " AND CAST(COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(s.snapshot_data, '$.Items[0].WarehouseId')), 'null'), JSON_UNQUOTE(JSON_EXTRACT(s.snapshot_data, '$.Header.WarehouseId'))) AS UNSIGNED) = :warehouse_id";
            $params[':warehouse_id'] = $warehouseId;
        }

        $sql = "SELECT s.id, s.document_code, s.document_type, s.snapshot_data
                FROM accounting_document_snapshots s
                $where
                ORDER BY CAST(JSON_UNQUOTE(JSON_EXTRACT(s.snapshot_data, '$.Header.Date')) AS UNSIGNED) ASC, s.id ASC";

        $stmt = $this->conn->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * بارگذاری نقشه جستجوی سریع O(1) برای تنوع‌های محصول (مدل، برند، رنگ) بر اساس sku و ItemCode.
     *
     * @return array{by_sku: array<string, array>, by_item_code: array<int, array>}
     */
    public function getVariantLookupMaps(): array
    {
        $sql = "SELECT
                    pv.sku,
                    pv.ItemCode,
                    pv.color_id,
                    p.model_id,
                    m.name AS model_name,
                    b.name AS brand_name,
                    c.name AS color_name,
                    c.hex_code AS color_hex
                FROM product_variants pv
                LEFT JOIN products p ON pv.product_id = p.id
                LEFT JOIN models m ON p.model_id = m.id
                LEFT JOIN brands b ON COALESCE(m.brand_id, p.brand_id) = b.id
                LEFT JOIN colors c ON pv.color_id = c.id";

        $stmt = $this->conn->query($sql);
        $bySku = [];
        $byItemCode = [];

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $meta = [
                'model_id' => $row['model_id'] !== null ? (int)$row['model_id'] : 0,
                'model_name' => $row['model_name'] ?: 'مدل نامشخص',
                'brand_name' => $row['brand_name'] ?: '',
                'color_id' => $row['color_id'] !== null ? (int)$row['color_id'] : 0,
                'color_name' => $row['color_name'] ?: 'رنگ نامشخص',
                'color_hex' => $row['color_hex'] ?: '#94A3B8',
            ];

            $sku = trim((string)($row['sku'] ?? ''));
            if ($sku !== '') {
                $bySku[$sku] = $meta;
                $bySku[strtoupper($sku)] = $meta;
            }

            $itemCode = $row['ItemCode'] !== null ? (int)$row['ItemCode'] : 0;
            if ($itemCode > 0) {
                $byItemCode[$itemCode] = $meta;
            }
        }

        return [
            'by_sku' => $bySku,
            'by_item_code' => $byItemCode,
        ];
    }

    /**
     * دریافت لیست انبارهای متصل به حسابداری (یا همه انبارها در صورت نبود).
     *
     * @return array
     */
    public function getWarehouses(): array
    {
        $stmt = $this->conn->query("SELECT id, name, is_linked_to_accounting FROM warehouses ORDER BY is_linked_to_accounting DESC, id ASC");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
