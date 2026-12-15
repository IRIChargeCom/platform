<?php
/**
 * SalesAnalyticsService
 *
 * لایه منطق کسب‌وکار برای تحلیل فروش برلیان (روند فروش، مدل‌های پرفروش، تفکیک رنگ، کسر مرجوعی‌ها).
 */
require_once __DIR__ . '/../repositories/SalesAnalyticsRepository.php';

class SalesAnalyticsService
{
    private SalesAnalyticsRepository $repository;

    private const JALALI_MONTH_NAMES = [
        1 => 'فروردین',
        2 => 'اردیبهشت',
        3 => 'خرداد',
        4 => 'تیر',
        5 => 'مرداد',
        6 => 'شهریور',
        7 => 'مهر',
        8 => 'آبان',
        9 => 'آذر',
        10 => 'دی',
        11 => 'بهمن',
        12 => 'اسفند',
    ];

    public function __construct(PDO $db)
    {
        $this->repository = new SalesAnalyticsRepository($db);
    }

    /**
     * محاسبه و برگرداندن گزارش کامل تحلیل فروش.
     *
     * @param string   $period        current_month | last_30_days | last_3_months | last_6_months | current_year
     * @param int|null $warehouseId   شناسه انبار (اختیاری)
     * @param bool     $deductReturns کسر مرجوعی‌های فروش از آمار (پیش‌فرض true)
     * @return array
     */
    public function getAnalytics(string $period = 'current_month', ?int $warehouseId = null, bool $deductReturns = true): array
    {
        $allowedPeriods = ['current_month', 'last_30_days', 'last_3_months', 'last_6_months', 'current_year'];
        if (!in_array($period, $allowedPeriods, true)) {
            $period = 'current_month';
        }

        [$fromDate, $toDate, $granularity] = $this->resolvePeriodRange($period);

        $snapshots = $this->repository->findDocumentSnapshotsByDateRange($fromDate, $toDate, $warehouseId);
        $lookup = $this->repository->getVariantLookupMaps();
        $warehouses = $this->repository->getWarehouses();

        // Pre-fill continuous trend buckets
        $trendBuckets = $this->buildEmptyTrendBuckets($fromDate, $toDate, $granularity);

        $salesPairs = 0.0;
        $salesRevenue = 0.0;
        $returnPairs = 0.0;
        $returnRevenue = 0.0;
        $invoiceCount = 0;

        $modelAgg = [];
        $colorAgg = [];

        foreach ($snapshots as $row) {
            $snapshot = json_decode((string)$row['snapshot_data'], true);
            if (!is_array($snapshot)) {
                continue;
            }

            $header = $snapshot['Header'] ?? [];
            $items = $snapshot['Items'] ?? [];
            $docDate = isset($header['Date']) ? (int)$header['Date'] : 0;
            if ($docDate < $fromDate || $docDate > $toDate) {
                continue;
            }

            $docType = (string)$row['document_type'];
            $status = $this->normalizePersian((string)($header['Status'] ?? ''));

            $isSale = false;
            $isSaleReturn = false;

            if ($docType === 'khoroj') {
                // Actual sales: khoroj where Header.Status does NOT contain برگشت or مرجوع
                if (!$this->containsAny($status, ['برگشت', 'مرجوع'])) {
                    $isSale = true;
                }
            } elseif ($docType === 'vorod') {
                // Sales returns: vorod where Header.Status contains برگشت or مرجوع or فروش
                if ($this->containsAny($status, ['برگشت', 'مرجوع', 'فروش'])) {
                    $isSaleReturn = true;
                }
            }

            if (!$isSale && !$isSaleReturn) {
                continue;
            }

            if ($isSale) {
                $invoiceCount++;
            }

            $bucketKey = $granularity === 'daily'
                ? (string)$docDate
                : substr((string)$docDate, 0, 6);

            $sign = $isSale ? 1 : -1;

            foreach ($items as $item) {
                $qty = (float)($item['Quantity'] ?? 0);
                $price = (float)($item['Price'] ?? 0);
                if ($qty == 0.0) {
                    continue;
                }
                $lineRevenue = $qty * $price;

                if ($isSale) {
                    $salesPairs += $qty;
                    $salesRevenue += $lineRevenue;
                } else {
                    $returnPairs += $qty;
                    $returnRevenue += $lineRevenue;
                }

                // Skip return deduction in trend/breakdowns if deduct_returns=false
                if ($isSaleReturn && !$deductReturns) {
                    continue;
                }

                if (isset($trendBuckets[$bucketKey])) {
                    $trendBuckets[$bucketKey]['pairs'] += $sign * $qty;
                    $trendBuckets[$bucketKey]['revenue'] += $sign * $lineRevenue;
                }

                $variantMeta = $this->resolveVariantMeta($item, $lookup);

                // Aggregate by Parent Model
                $mKey = $variantMeta['model_id'] > 0
                    ? 'id_' . $variantMeta['model_id']
                    : 'name_' . $variantMeta['model_name'];

                if (!isset($modelAgg[$mKey])) {
                    $modelAgg[$mKey] = [
                        'model_id' => $variantMeta['model_id'],
                        'model_name' => $variantMeta['model_name'],
                        'brand_name' => $variantMeta['brand_name'],
                        'pairs' => 0.0,
                        'revenue' => 0.0,
                    ];
                }
                $modelAgg[$mKey]['pairs'] += $sign * $qty;
                $modelAgg[$mKey]['revenue'] += $sign * $lineRevenue;

                // Aggregate by Color
                $cKey = $variantMeta['color_id'] > 0
                    ? 'id_' . $variantMeta['color_id']
                    : 'name_' . $variantMeta['color_name'];

                if (!isset($colorAgg[$cKey])) {
                    $colorAgg[$cKey] = [
                        'color_id' => $variantMeta['color_id'],
                        'color_name' => $variantMeta['color_name'],
                        'color_hex' => $variantMeta['color_hex'],
                        'pairs' => 0.0,
                        'revenue' => 0.0,
                    ];
                }
                $colorAgg[$cKey]['pairs'] += $sign * $qty;
                $colorAgg[$cKey]['revenue'] += $sign * $lineRevenue;
            }
        }

        $netPairs = $deductReturns ? ($salesPairs - $returnPairs) : $salesPairs;
        $netRevenue = $deductReturns ? ($salesRevenue - $returnRevenue) : $salesRevenue;

        // Format trend
        $trend = [];
        foreach ($trendBuckets as $b) {
            $trend[] = [
                'label' => $b['label'],
                'pairs' => (int)round($b['pairs']),
                'revenue' => (float)round($b['revenue']),
            ];
        }

        // Top 10 models
        $topModels = array_values(array_filter($modelAgg, static fn(array $m): bool => $m['pairs'] > 0 || $m['revenue'] > 0));
        usort($topModels, static function (array $a, array $b): int {
            $cmp = $b['pairs'] <=> $a['pairs'];
            return $cmp !== 0 ? $cmp : ($b['revenue'] <=> $a['revenue']);
        });
        $topModels = array_slice($topModels, 0, 10);
        $shareBasePairs = max(1.0, $netPairs > 0 ? $netPairs : $salesPairs);
        foreach ($topModels as &$m) {
            $m['pairs'] = (int)round($m['pairs']);
            $m['revenue'] = (float)round($m['revenue']);
            $m['share_pct'] = round(($m['pairs'] / $shareBasePairs) * 100, 1);
        }
        unset($m);

        // Top 8 colors
        $topColors = array_values(array_filter($colorAgg, static fn(array $c): bool => $c['pairs'] > 0 || $c['revenue'] > 0));
        usort($topColors, static function (array $a, array $b): int {
            $cmp = $b['pairs'] <=> $a['pairs'];
            return $cmp !== 0 ? $cmp : ($b['revenue'] <=> $a['revenue']);
        });
        $topColors = array_slice($topColors, 0, 8);
        foreach ($topColors as &$c) {
            $c['pairs'] = (int)round($c['pairs']);
            $c['revenue'] = (float)round($c['revenue']);
            $c['share_pct'] = round(($c['pairs'] / $shareBasePairs) * 100, 1);
        }
        unset($c);

        return [
            'summary' => [
                'net_pairs' => (int)round($netPairs),
                'net_revenue' => (float)round($netRevenue),
                'invoice_count' => $invoiceCount,
                'return_pairs' => (int)round($returnPairs),
            ],
            'trend' => $trend,
            'top_models' => $topModels,
            'top_colors' => $topColors,
            'warehouses' => array_map(static fn(array $w): array => [
                'id' => (int)$w['id'],
                'name' => $w['name'],
                'is_linked_to_accounting' => (bool)$w['is_linked_to_accounting'],
            ], $warehouses),
            'meta' => [
                'period' => $period,
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'granularity' => $granularity,
                'deduct_returns' => $deductReturns,
                'warehouse_id' => $warehouseId,
            ],
        ];
    }

    /**
     * جستجوی O(1) مشخصات مدل و رنگ از نقشه کاتالوگ.
     */
    private function resolveVariantMeta(array $item, array $lookup): array
    {
        $sku = trim((string)($item['SKU'] ?? ''));
        if ($sku !== '') {
            if (isset($lookup['by_sku'][$sku])) {
                return $lookup['by_sku'][$sku];
            }
            $upper = strtoupper($sku);
            if (isset($lookup['by_sku'][$upper])) {
                return $lookup['by_sku'][$upper];
            }
        }

        $itemCode = isset($item['ItemCode']) ? (int)$item['ItemCode'] : 0;
        if ($itemCode > 0 && isset($lookup['by_item_code'][$itemCode])) {
            return $lookup['by_item_code'][$itemCode];
        }

        return [
            'model_id' => 0,
            'model_name' => $sku !== '' ? "کد $sku (تعریف‌نشده)" : 'کالای تعریف‌نشده',
            'brand_name' => '',
            'color_id' => 0,
            'color_name' => 'نامشخص',
            'color_hex' => '#94A3B8',
        ];
    }

    private function normalizePersian(string $text): string
    {
        return trim(str_replace(['ي', 'ك', 'ة'], ['ی', 'ک', 'ه'], $text));
    }

    private function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if ($needle !== '' && mb_strpos($haystack, $needle, 0, 'UTF-8') !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * محاسبه بازه تاریخ شمسی ۸ رقمی و نوع نمودار (daily / monthly) بر اساس پیش‌تنظیم.
     *
     * @return array{0: int, 1: int, 2: string}
     */
    private function resolvePeriodRange(string $period): array
    {
        $nowTs = time();
        [$jy, $jm, $jd] = $this->gregorianToJalali(
            (int)date('Y', $nowTs),
            (int)date('n', $nowTs),
            (int)date('j', $nowTs)
        );
        $toDate = $this->formatJalaliInt($jy, $jm, $jd);

        switch ($period) {
            case 'last_30_days':
                $fromTs = strtotime('-29 days', $nowTs);
                [$fy, $fm, $fd] = $this->gregorianToJalali(
                    (int)date('Y', $fromTs),
                    (int)date('n', $fromTs),
                    (int)date('j', $fromTs)
                );
                return [$this->formatJalaliInt($fy, $fm, $fd), $toDate, 'daily'];

            case 'last_3_months':
                [$fy, $fm] = $this->shiftJalaliMonth($jy, $jm, -2);
                return [$this->formatJalaliInt($fy, $fm, 1), $toDate, 'monthly'];

            case 'last_6_months':
                [$fy, $fm] = $this->shiftJalaliMonth($jy, $jm, -5);
                return [$this->formatJalaliInt($fy, $fm, 1), $toDate, 'monthly'];

            case 'current_year':
                return [$this->formatJalaliInt($jy, 1, 1), $toDate, 'monthly'];

            case 'current_month':
            default:
                return [$this->formatJalaliInt($jy, $jm, 1), $toDate, 'daily'];
        }
    }

    /**
     * ساخت سطل‌های خالی پیوسته برای محور زمان نمودار.
     */
    private function buildEmptyTrendBuckets(int $fromDate, int $toDate, string $granularity): array
    {
        $buckets = [];

        if ($granularity === 'daily') {
            $fromStr = str_pad((string)$fromDate, 8, '0', STR_PAD_LEFT);
            $toStr = str_pad((string)$toDate, 8, '0', STR_PAD_LEFT);
            [$gy1, $gm1, $gd1] = $this->jalaliToGregorian((int)substr($fromStr, 0, 4), (int)substr($fromStr, 4, 2), (int)substr($fromStr, 6, 2));
            [$gy2, $gm2, $gd2] = $this->jalaliToGregorian((int)substr($toStr, 0, 4), (int)substr($toStr, 4, 2), (int)substr($toStr, 6, 2));

            $curTs = mktime(12, 0, 0, $gm1, $gd1, $gy1);
            $endTs = mktime(12, 0, 0, $gm2, $gd2, $gy2);

            while ($curTs <= $endTs) {
                [$jy, $jm, $jd] = $this->gregorianToJalali((int)date('Y', $curTs), (int)date('n', $curTs), (int)date('j', $curTs));
                $key = (string)$this->formatJalaliInt($jy, $jm, $jd);
                $buckets[$key] = [
                    'label' => str_pad((string)$jm, 2, '0', STR_PAD_LEFT) . '/' . str_pad((string)$jd, 2, '0', STR_PAD_LEFT),
                    'pairs' => 0.0,
                    'revenue' => 0.0,
                ];
                $curTs = strtotime('+1 day', $curTs);
            }
        } else {
            $curYm = (int)substr((string)$fromDate, 0, 6);
            $endYm = (int)substr((string)$toDate, 0, 6);
            $cy = (int)floor($curYm / 100);
            $cm = $curYm % 100;

            while (($cy * 100 + $cm) <= $endYm) {
                $key = (string)($cy * 100 + $cm);
                $mName = self::JALALI_MONTH_NAMES[$cm] ?? (string)$cm;
                $buckets[$key] = [
                    'label' => $mName . ' ' . $cy,
                    'pairs' => 0.0,
                    'revenue' => 0.0,
                ];
                [$cy, $cm] = $this->shiftJalaliMonth($cy, $cm, 1);
            }
        }

        return $buckets;
    }

    private function formatJalaliInt(int $jy, int $jm, int $jd): int
    {
        return ($jy * 10000) + ($jm * 100) + $jd;
    }

    private function shiftJalaliMonth(int $jy, int $jm, int $delta): array
    {
        $totalMonths = ($jy * 12) + ($jm - 1) + $delta;
        $newY = (int)floor($totalMonths / 12);
        $newM = ($totalMonths % 12) + 1;
        return [$newY, $newM];
    }

    private function gregorianToJalali(int $gy, int $gm, int $gd): array
    {
        $g_d_m = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
        if ($gy > 1600) {
            $jy = 979;
            $gy -= 1600;
        } else {
            $jy = 0;
            $gy -= 621;
        }
        $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
        $days = (365 * $gy) + ((int)(($gy2 + 3) / 4)) - ((int)(($gy2 + 99) / 100)) + ((int)(($gy2 + 399) / 400)) - 80 + $gd + $g_d_m[$gm - 1];
        $jy += 33 * ((int)($days / 12053));
        $days %= 12053;
        $jy += 4 * ((int)($days / 1461));
        $days %= 1461;
        if ($days > 365) {
            $jy += (int)(($days - 1) / 365);
            $days = ($days - 1) % 365;
        }
        $jm = ($days < 186) ? 1 + (int)($days / 31) : 7 + (int)(($days - 186) / 30);
        $jd = 1 + (($days < 186) ? ($days % 31) : (($days - 186) % 30));
        return [$jy, $jm, $jd];
    }

    private function jalaliToGregorian(int $jy, int $jm, int $jd): array
    {
        if ($jy > 979) {
            $gy = 1600;
            $jy -= 979;
        } else {
            $gy = 621;
        }
        $days = (365 * $jy) + (((int)($jy / 33)) * 8) + ((int)((($jy % 33) + 3) / 4)) + 78 + $jd + (($jm < 7) ? ($jm - 1) * 31 : (($jm - 7) * 30) + 186);
        $gy += 400 * ((int)($days / 146097));
        $days %= 146097;
        if ($days > 36524) {
            $gy += 100 * ((int)(--$days / 36524));
            $days %= 36524;
            if ($days >= 365) {
                $days++;
            }
        }
        $gy += 4 * ((int)($days / 1461));
        $days %= 1461;
        if ($days > 365) {
            $gy += (int)(($days - 1) / 365);
            $days = ($days - 1) % 365;
        }
        $gd = $days + 1;
        $sal_a = [0, 31, (($gy % 4 === 0 && $gy % 100 !== 0) || ($gy % 400 === 0)) ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        $gm = 0;
        for ($gm = 1; $gm <= 12; $gm++) {
            $v = $sal_a[$gm];
            if ($gd <= $v) {
                break;
            }
            $gd -= $v;
        }
        return [$gy, $gm, $gd];
    }
}
