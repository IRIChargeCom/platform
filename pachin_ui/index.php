<?php
$page_title = "داشبورد";
require_once 'includes/header.php';
require_once 'api_client.php';

// --- Fetch data for dashboard widgets ---

$error_messages = [];
$stats = [
    'products' => 0,
    'brands' => 0,
    'models' => 0,
    'colors' => 0,
    'warehouses' => 0,
    'sync_pending' => 0,
    'sync_failed' => 0,
    'total_inventory' => 0,
    'inventory_valuation' => 0,
    'woocommerce_pending' => 0
];

try {
    $result = api_get('/dashboard_stats.php');
    if (isset($result['success']) && $result['success']) {
        $stats = array_merge($stats, $result['data']);
    } else {
        throw new Exception($result['error'] ?? 'خطای نامشخص در دریافت آمار');
    }
} catch (Exception $e) {
    $error_messages[] = "Dashboard Stats: " . $e->getMessage();
}

// Permissions check
$eff_perms_dash = $_SESSION['user_permissions'] ?? [];
$eff_role_dash = $_SESSION['user_role'] ?? '';
$can_view_purchase_price = in_array('view_purchase_price', $eff_perms_dash) || $eff_role_dash === 'admin';
$can_oms_hub_dash = function_exists('pachin_has_effective_permission')
    ? pachin_has_effective_permission('oms_hub', ['oms_station_1', 'oms_station_2'], $eff_perms_dash, $eff_role_dash)
    : true;
$can_wh_dash = function_exists('pachin_has_effective_permission')
    ? pachin_has_effective_permission('warehouse_management', ['warehouse_out_of_orbit'], $eff_perms_dash, $eff_role_dash)
    : true;
$can_ber_dash = function_exists('pachin_has_effective_permission')
    ? pachin_has_effective_permission('berelian_settlement', ['pezhvak_ledger'], $eff_perms_dash, $eff_role_dash)
    : true;
$can_acc_docs_dash = function_exists('pachin_has_effective_permission')
    ? pachin_has_effective_permission('accounting_documents', [], $eff_perms_dash, $eff_role_dash)
    : false;
$field_perms_dash = $_SESSION['user_field_permissions'] ?? [];
$show_prices_dash = ($eff_role_dash === 'admin') || (($field_perms_dash['show_prices'] ?? true) !== false);
$can_view_sales_analytics = $show_prices_dash && ($eff_role_dash === 'admin' || $can_ber_dash || $can_acc_docs_dash || $can_view_purchase_price);

// Assign to variables for template compatibility
$brands_count = $stats['brands'];
$colors_count = $stats['colors'];
$products_count = $stats['products'];
$models_count = $stats['models'];
$warehouses_count = $stats['warehouses'];
$sync_queue_count = $stats['sync_pending'];
$failed_items_count = $stats['sync_failed'];
$total_inventory = $stats['total_inventory'];
$inventory_valuation = $stats['inventory_valuation'];
$woocommerce_pending = $stats['woocommerce_pending'];
?>

<div class="ops-hub-header mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <h4 class="mb-1 fw-bold d-flex align-items-center gap-2">
                <i class="bi bi-grid-1x2-fill" style="color: var(--oms-accent);"></i>
                <span>داشبورد مدیریتی پاچین</span>
            </h4>
            <div class="small text-white-50">نمای کلی موجودی، صف همگام‌سازی و دسترسی سریع به ایستگاه‌های عملیاتی</div>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($can_oms_hub_dash): ?>
            <a href="online_ops_hub.php" class="btn btn-primary btn-sm px-3 py-2">
                <i class="bi bi-upc-scan me-1"></i> مرکز عملیات آنلاین (OMS)
            </a>
            <?php endif; ?>
            <?php if ($can_wh_dash): ?>
            <a href="warehouses.php" class="btn btn-outline-light btn-sm px-3 py-2">
                <i class="bi bi-building-gear me-1"></i> انبارها و اولویت
            </a>
            <?php endif; ?>
            <?php if ($can_ber_dash): ?>
            <a href="berelian_settlement.php" class="btn btn-outline-light btn-sm px-3 py-2">
                <i class="bi bi-bank2 me-1"></i> تسویه برلیان و پژواک
            </a>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if(!empty($error_messages)): ?>
<div class="alert alert-danger rounded-3 border-0 shadow-sm mb-4">
    <strong>خطا در دریافت اطلاعات داشبورد:</strong>
    <ul class="mb-0 mt-1">
        <?php foreach($error_messages as $msg): ?>
            <li><?= htmlspecialchars($msg) ?></li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<div class="row g-3 mb-3">
    <!-- Total Inventory Widget -->
    <div class="col-6 col-lg-3">
        <div class="oms-kpi-card">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                <div>
                    <div class="oms-kpi-label mb-1">موجودی کل انبارها</div>
                    <div class="oms-kpi-value"><?= number_format($total_inventory); ?> <small class="fs-6 fw-normal" style="color:var(--oms-muted);">جفت</small></div>
                </div>
                <span class="oms-kpi-icon" style="background: var(--oms-accent-soft); color: var(--oms-accent);">
                    <i class="bi bi-boxes"></i>
                </span>
            </div>
            <a href="products.php" class="oms-kpi-link">جستجوی کالاها <i class="bi bi-arrow-left-short"></i></a>
        </div>
    </div>

    <!-- Products Widget -->
    <div class="col-6 col-lg-3">
        <div class="oms-kpi-card">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                <div>
                    <div class="oms-kpi-label mb-1">تعداد کل محصولات</div>
                    <div class="oms-kpi-value"><?= number_format($products_count); ?></div>
                </div>
                <span class="oms-kpi-icon" style="background: var(--oms-info-soft); color: var(--oms-info);">
                    <i class="bi bi-box-seam"></i>
                </span>
            </div>
            <a href="products.php" class="oms-kpi-link">مشاهده کاتالوگ <i class="bi bi-arrow-left-short"></i></a>
        </div>
    </div>

    <!-- Warehouses Widget -->
    <div class="col-6 col-lg-3">
        <div class="oms-kpi-card">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                <div>
                    <div class="oms-kpi-label mb-1">تعداد کل انبارها</div>
                    <div class="oms-kpi-value"><?= number_format($warehouses_count); ?></div>
                </div>
                <span class="oms-kpi-icon" style="background: var(--oms-warning-soft); color: var(--oms-warning);">
                    <i class="bi bi-houses"></i>
                </span>
            </div>
            <a href="warehouses.php" class="oms-kpi-link">مدیریت انبارها <i class="bi bi-arrow-left-short"></i></a>
        </div>
    </div>

    <!-- Models Widget -->
    <div class="col-6 col-lg-3">
        <div class="oms-kpi-card">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                <div>
                    <div class="oms-kpi-label mb-1">تعداد کل مدل‌ها</div>
                    <div class="oms-kpi-value"><?= number_format($models_count); ?></div>
                </div>
                <span class="oms-kpi-icon" style="background: var(--oms-success-soft); color: var(--oms-success);">
                    <i class="bi bi-layers"></i>
                </span>
            </div>
            <a href="models.php" class="oms-kpi-link">مشاهده مدل‌ها <i class="bi bi-arrow-left-short"></i></a>
        </div>
    </div>
</div>

<div class="row g-3 mb-3">
    <!-- Unsynced Products Widget -->
    <div class="col-6 col-lg-4">
        <div class="oms-kpi-card">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                <div>
                    <div class="oms-kpi-label mb-1">در صف ارسال به حسابداری</div>
                    <div class="oms-kpi-value" style="color: <?= $sync_queue_count > 0 ? 'var(--oms-warning)' : 'var(--oms-text)'; ?>;"><?= number_format($sync_queue_count); ?></div>
                </div>
                <span class="oms-kpi-icon" style="background: var(--oms-warning-soft); color: var(--oms-warning);">
                    <i class="bi bi-clock-history"></i>
                </span>
            </div>
            <a href="queue.php?status=PENDING" class="oms-kpi-link">بررسی صف حسابداری <i class="bi bi-arrow-left-short"></i></a>
        </div>
    </div>

    <!-- Failed Items Widget -->
    <div class="col-6 col-lg-4">
        <div class="oms-kpi-card">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                <div>
                    <div class="oms-kpi-label mb-1">موارد ناموفق در صف</div>
                    <div class="oms-kpi-value" style="color: <?= $failed_items_count > 0 ? 'var(--oms-danger)' : 'var(--oms-text)'; ?>;"><?= number_format($failed_items_count); ?></div>
                </div>
                <span class="oms-kpi-icon" style="background: var(--oms-danger-soft); color: var(--oms-danger);">
                    <i class="bi bi-exclamation-triangle"></i>
                </span>
            </div>
            <a href="queue.php?status=FAILED" class="oms-kpi-link">بررسی موارد ناموفق <i class="bi bi-arrow-left-short"></i></a>
        </div>
    </div>

    <!-- WooCommerce Sync Widget -->
    <div class="col-12 col-lg-4">
        <div class="oms-kpi-card">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                <div>
                    <div class="oms-kpi-label mb-1">صف همگام‌سازی ووکامرس</div>
                    <div class="oms-kpi-value"><?= number_format($woocommerce_pending); ?> <small class="fs-6 fw-normal" style="color:var(--oms-muted);">محصول</small></div>
                </div>
                <span class="oms-kpi-icon" style="background: var(--oms-accent-soft); color: var(--oms-accent);">
                    <i class="bi bi-arrow-repeat"></i>
                </span>
            </div>
            <a href="woocommerce_queue.php" class="oms-kpi-link">مشاهده صف ووکامرس <i class="bi bi-arrow-left-short"></i></a>
        </div>
    </div>
</div>

<div class="row g-3">
    <!-- Brands Widget -->
    <div class="col-6 col-lg-4">
        <div class="oms-kpi-card">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                <div>
                    <div class="oms-kpi-label mb-1">تعداد کل برندها</div>
                    <div class="oms-kpi-value"><?= number_format($brands_count); ?></div>
                </div>
                <span class="oms-kpi-icon" style="background: var(--oms-accent-soft); color: var(--oms-accent);">
                    <i class="bi bi-tags"></i>
                </span>
            </div>
            <a href="brands.php" class="oms-kpi-link">مشاهده جزئیات <i class="bi bi-arrow-left-short"></i></a>
        </div>
    </div>

    <!-- Colors Widget -->
    <div class="col-6 col-lg-4">
        <div class="oms-kpi-card">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                <div>
                    <div class="oms-kpi-label mb-1">تعداد کل رنگ‌ها</div>
                    <div class="oms-kpi-value"><?= number_format($colors_count); ?></div>
                </div>
                <span class="oms-kpi-icon" style="background: var(--oms-success-soft); color: var(--oms-success);">
                    <i class="bi bi-palette"></i>
                </span>
            </div>
            <a href="colors.php" class="oms-kpi-link">مشاهده جزئیات <i class="bi bi-arrow-left-short"></i></a>
        </div>
    </div>

    <?php if ($can_view_purchase_price): ?>
    <!-- Inventory Valuation Widget -->
    <div class="col-12 col-lg-4">
        <div class="oms-kpi-card" style="border-color: var(--oms-success) !important;">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                <div>
                    <div class="oms-kpi-label mb-1">ارزش ریالی کل انبار (خرید)</div>
                    <div class="oms-kpi-value" style="color: var(--oms-success); font-size: 1.45rem;"><?= number_format($inventory_valuation); ?> <small class="fs-6 fw-normal" style="color:var(--oms-muted);">تومان</small></div>
                </div>
                <span class="oms-kpi-icon" style="background: var(--oms-success-soft); color: var(--oms-success);">
                    <i class="bi bi-cash-coin"></i>
                </span>
            </div>
            <a href="products.php" class="oms-kpi-link">بررسی قیمت‌ها <i class="bi bi-arrow-left-short"></i></a>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php if ($can_view_sales_analytics): ?>
<style>
    .brilian-analytics-section {
        margin-top: 1.75rem;
    }
    .brilian-panel {
        background: var(--oms-surface);
        border: 1px solid var(--oms-border);
        border-radius: 16px;
        box-shadow: var(--card-shadow);
        padding: 1.25rem;
    }
    .brilian-filter-bar {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 0.75rem;
        margin-bottom: 1rem;
    }
    .brilian-period-group .btn {
        border-color: var(--oms-border);
        color: var(--oms-text-secondary);
        background: var(--oms-surface-soft);
        font-size: 0.82rem;
        font-weight: 600;
        padding: 0.4rem 0.75rem;
    }
    .brilian-period-group .btn.active {
        background: var(--oms-accent);
        border-color: var(--oms-accent);
        color: #fff;
    }
    .brilian-metric-group .btn {
        border-color: var(--oms-border);
        color: var(--oms-text-secondary);
        background: var(--oms-surface-soft);
        font-size: 0.82rem;
        font-weight: 600;
        padding: 0.4rem 0.75rem;
    }
    .brilian-metric-group .btn.active {
        background: var(--oms-success);
        border-color: var(--oms-success);
        color: #fff;
    }
    .brilian-select {
        background-color: var(--oms-surface-soft);
        color: var(--oms-text);
        border: 1px solid var(--oms-border);
        border-radius: 10px;
        font-size: 0.84rem;
        padding: 0.4rem 0.75rem;
        min-width: 155px;
    }
    .brilian-progress-track {
        height: 7px;
        border-radius: 999px;
        background: var(--oms-surface-soft);
        overflow: hidden;
    }
    .brilian-progress-fill {
        height: 100%;
        border-radius: 999px;
        transition: width 0.35s ease;
    }
    .brilian-color-dot {
        width: 14px;
        height: 14px;
        border-radius: 50%;
        display: inline-block;
        border: 1px solid var(--oms-border-strong);
        flex-shrink: 0;
    }
    .brilian-list-item {
        padding: 0.65rem 0;
        border-bottom: 1px dashed var(--oms-border);
    }
    .brilian-list-item:last-child {
        border-bottom: none;
        padding-bottom: 0;
    }
    .brilian-chart-wrap {
        position: relative;
        height: 290px;
        width: 100%;
    }
</style>

<section class="brilian-analytics-section" id="brilianAnalyticsSection">
    <div class="brilian-panel mb-3">
        <div class="brilian-filter-bar">
            <div>
                <h5 class="mb-1 fw-bold d-flex align-items-center gap-2" style="color: var(--oms-text);">
                    <i class="bi bi-graph-up-arrow" style="color: var(--oms-accent);"></i>
                    <span>تحلیل فروش برلیان</span>
                </h5>
                <div class="small" style="color: var(--oms-muted);" id="brilianRangeSubtitle">در حال بارگذاری بازه زمانی...</div>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2">
                <div class="btn-group brilian-period-group" role="group" aria-label="بازه زمانی">
                    <button type="button" class="btn active" data-period="current_month">ماه جاری</button>
                    <button type="button" class="btn" data-period="last_30_days">۳۰ روز اخیر</button>
                    <button type="button" class="btn" data-period="last_3_months">۳ ماهه</button>
                    <button type="button" class="btn" data-period="last_6_months">۶ ماهه</button>
                    <button type="button" class="btn" data-period="current_year">امسال</button>
                </div>

                <select id="brilianWarehouseSelect" class="brilian-select" aria-label="فیلتر انبار">
                    <option value="">همه انبارها</option>
                </select>

                <div class="btn-group brilian-metric-group" role="group" aria-label="معیار نمودار">
                    <button type="button" class="btn active" data-metric="pairs">تعداد جفت</button>
                    <button type="button" class="btn" data-metric="revenue">مبلغ تومان</button>
                </div>

                <div class="form-check form-switch m-0 d-flex align-items-center gap-2 px-2 py-1 rounded-3" style="background: var(--oms-surface-soft); border: 1px solid var(--oms-border);">
                    <input class="form-check-input m-0" type="checkbox" role="switch" id="brilianDeductReturns" checked>
                    <label class="form-check-label small fw-semibold" for="brilianDeductReturns" style="color: var(--oms-text-secondary); cursor: pointer;">کسر مرجوعی‌ها</label>
                </div>
            </div>
        </div>

        <div id="brilianAnalyticsError" class="alert alert-danger d-none rounded-3 border-0 py-2 px-3 small mb-3"></div>

        <!-- Summary KPI Row -->
        <div class="row g-3 mb-3">
            <div class="col-6 col-lg-3">
                <div class="oms-kpi-card h-100">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <div class="oms-kpi-label mb-1" id="brilianPairsLabel">خالص جفت فروش‌رفته</div>
                            <div class="oms-kpi-value" id="brilianSumPairs">—</div>
                        </div>
                        <span class="oms-kpi-icon" style="background: var(--oms-accent-soft); color: var(--oms-accent);">
                            <i class="bi bi-bag-check"></i>
                        </span>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="oms-kpi-card h-100">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <div class="oms-kpi-label mb-1" id="brilianRevenueLabel">خالص مبلغ فروش (تومان)</div>
                            <div class="oms-kpi-value" style="font-size: 1.35rem; color: var(--oms-success);" id="brilianSumRevenue">—</div>
                        </div>
                        <span class="oms-kpi-icon" style="background: var(--oms-success-soft); color: var(--oms-success);">
                            <i class="bi bi-currency-dollar"></i>
                        </span>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="oms-kpi-card h-100">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <div class="oms-kpi-label mb-1">تعداد فاکتور فروش</div>
                            <div class="oms-kpi-value" id="brilianSumInvoices">—</div>
                        </div>
                        <span class="oms-kpi-icon" style="background: var(--oms-info-soft); color: var(--oms-info);">
                            <i class="bi bi-receipt"></i>
                        </span>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="oms-kpi-card h-100">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <div class="oms-kpi-label mb-1">جفت مرجوعی فروش</div>
                            <div class="oms-kpi-value" style="color: var(--oms-danger);" id="brilianSumReturns">—</div>
                        </div>
                        <span class="oms-kpi-icon" style="background: var(--oms-danger-soft); color: var(--oms-danger);">
                            <i class="bi bi-arrow-return-left"></i>
                        </span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Trend Chart -->
        <div class="p-3 rounded-4 mb-3" style="background: var(--oms-surface-soft); border: 1px solid var(--oms-border);">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="fw-bold small" style="color: var(--oms-text);" id="brilianChartTitle">روند فروش روزانه</span>
                <span class="small" style="color: var(--oms-muted);" id="brilianChartGranularityBadge"></span>
            </div>
            <div class="brilian-chart-wrap">
                <canvas id="brilianTrendChart"></canvas>
            </div>
        </div>

        <!-- Top Models & Top Colors -->
        <div class="row g-3">
            <div class="col-12 col-lg-7">
                <div class="p-3 rounded-4 h-100" style="background: var(--oms-surface-soft); border: 1px solid var(--oms-border);">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <h6 class="mb-0 fw-bold" style="color: var(--oms-text);">
                            <i class="bi bi-trophy me-1" style="color: var(--oms-warning);"></i>
                            ۱۰ مدل پرفروش (تجمیع سایز و رنگ)
                        </h6>
                    </div>
                    <div id="brilianTopModelsList" class="small" style="color: var(--oms-muted);">در حال بارگذاری...</div>
                </div>
            </div>

            <div class="col-12 col-lg-5">
                <div class="p-3 rounded-4 h-100" style="background: var(--oms-surface-soft); border: 1px solid var(--oms-border);">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <h6 class="mb-0 fw-bold" style="color: var(--oms-text);">
                            <i class="bi bi-palette2 me-1" style="color: var(--oms-info);"></i>
                            ۸ رنگ پرفروش
                        </h6>
                    </div>
                    <div id="brilianTopColorsList" class="small" style="color: var(--oms-muted);">در حال بارگذاری...</div>
                </div>
            </div>
        </div>
    </div>
</section>

<script src="assets/js/chart.umd.min.js"></script>
<script>
(function () {
    const apiBase = (window.PACHIN_AUTH_CONTEXT && window.PACHIN_AUTH_CONTEXT.apiBaseUrl)
        ? window.PACHIN_AUTH_CONTEXT.apiBaseUrl
        : <?php echo json_encode(rtrim(API_BASE_URL, '/')); ?>;
    const apiKey = <?php echo json_encode(UI_API_KEY); ?>;

    const state = {
        period: 'current_month',
        warehouseId: '',
        metric: 'pairs',
        deductReturns: true,
        warehousesLoaded: false,
        lastPayload: null,
        chart: null
    };

    const elError = document.getElementById('brilianAnalyticsError');
    const elSubtitle = document.getElementById('brilianRangeSubtitle');
    const elWarehouse = document.getElementById('brilianWarehouseSelect');
    const elDeduct = document.getElementById('brilianDeductReturns');
    const elPairsLabel = document.getElementById('brilianPairsLabel');
    const elRevenueLabel = document.getElementById('brilianRevenueLabel');
    const elSumPairs = document.getElementById('brilianSumPairs');
    const elSumRevenue = document.getElementById('brilianSumRevenue');
    const elSumInvoices = document.getElementById('brilianSumInvoices');
    const elSumReturns = document.getElementById('brilianSumReturns');
    const elChartTitle = document.getElementById('brilianChartTitle');
    const elChartBadge = document.getElementById('brilianChartGranularityBadge');
    const elTopModels = document.getElementById('brilianTopModelsList');
    const elTopColors = document.getElementById('brilianTopColorsList');

    function fmtNum(val) {
        return Number(val || 0).toLocaleString('fa-IR');
    }

    function fmtJalaliInt(d) {
        const s = String(d || '');
        if (s.length !== 8) return s;
        return s.slice(0, 4) + '/' + s.slice(4, 6) + '/' + s.slice(6, 8);
    }

    function escHtml(str) {
        return String(str ?? '').replace(/[&<>"']/g, (ch) => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        }[ch]));
    }

    function getCssVar(name, fallback) {
        const val = getComputedStyle(document.body).getPropertyValue(name).trim();
        return val || fallback;
    }

    function renderSummary(data) {
        const s = data.summary || {};
        const meta = data.meta || {};
        elPairsLabel.textContent = state.deductReturns ? 'خالص جفت فروش‌رفته' : 'کل جفت فروش‌رفته (بدون کسر مرجوعی)';
        elRevenueLabel.textContent = state.deductReturns ? 'خالص مبلغ فروش (تومان)' : 'کل مبلغ فروش (تومان)';
        elSumPairs.innerHTML = fmtNum(s.net_pairs) + ' <small class="fs-6 fw-normal" style="color:var(--oms-muted);">جفت</small>';
        elSumRevenue.textContent = fmtNum(s.net_revenue);
        elSumInvoices.textContent = fmtNum(s.invoice_count);
        elSumReturns.innerHTML = fmtNum(s.return_pairs) + ' <small class="fs-6 fw-normal" style="color:var(--oms-muted);">جفت</small>';

        if (meta.from_date && meta.to_date) {
            elSubtitle.textContent = 'بازه گزارش: ' + fmtJalaliInt(meta.from_date) + ' تا ' + fmtJalaliInt(meta.to_date);
        }
    }

    function renderChart(data) {
        const trend = data.trend || [];
        const meta = data.meta || {};
        const isRevenue = state.metric === 'revenue';

        elChartTitle.textContent = (meta.granularity === 'monthly' ? 'روند فروش ماهانه' : 'روند فروش روزانه')
            + ' (' + (isRevenue ? 'مبلغ تومان' : 'تعداد جفت') + ')';
        elChartBadge.textContent = meta.granularity === 'monthly' ? 'نمای ماهانه' : 'نمای روزانه';

        const labels = trend.map((pt) => pt.label);
        const values = trend.map((pt) => isRevenue ? Number(pt.revenue || 0) : Number(pt.pairs || 0));

        const accent = getCssVar('--oms-accent', '#4F46E5');
        const success = getCssVar('--oms-success', '#059669');
        const lineColor = isRevenue ? success : accent;
        const fillColor = isRevenue ? 'rgba(5, 150, 105, 0.14)' : 'rgba(79, 70, 229, 0.14)';
        const tickColor = getCssVar('--oms-text-secondary', '#475569');
        const gridColor = getCssVar('--oms-border', '#E2E8F0');

        const ctx = document.getElementById('brilianTrendChart').getContext('2d');
        if (state.chart) {
            state.chart.destroy();
        }

        state.chart = new Chart(ctx, {
            type: 'line',
            data: {
                labels: labels,
                datasets: [{
                    label: isRevenue ? 'فروش (تومان)' : 'تعداد (جفت)',
                    data: values,
                    borderColor: lineColor,
                    backgroundColor: fillColor,
                    borderWidth: 2.5,
                    pointRadius: trend.length > 20 ? 2 : 4,
                    pointHoverRadius: 6,
                    fill: true,
                    tension: 0.3
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        rtl: true,
                        callbacks: {
                            label: (ctxItem) => {
                                const v = ctxItem.parsed.y || 0;
                                return (isRevenue ? 'مبلغ: ' : 'تعداد: ') + fmtNum(v) + (isRevenue ? ' تومان' : ' جفت');
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: { color: tickColor, maxRotation: 45, autoSkip: true, maxTicksLimit: 12 }
                    },
                    y: {
                        beginAtZero: true,
                        grid: { color: gridColor },
                        ticks: {
                            color: tickColor,
                            callback: (value) => fmtNum(value)
                        }
                    }
                }
            }
        });
    }

    function renderTopModels(data) {
        const isRevenue = state.metric === 'revenue';
        const rawModels = Array.isArray(data.top_models) ? data.top_models : [];
        if (!rawModels.length) {
            elTopModels.innerHTML = '<div class="text-center py-4" style="color:var(--oms-muted);">داده‌ای برای نمایش در این بازه وجود ندارد.</div>';
            return;
        }
        const models = [...rawModels].sort((a, b) =>
            isRevenue
                ? (Number(b.revenue || 0) - Number(a.revenue || 0))
                : (Number(b.pairs || 0) - Number(a.pairs || 0))
        );
        const totalRev = Number((data.summary && data.summary.net_revenue) || 0)
            || models.reduce((acc, m) => acc + Number(m.revenue || 0), 0);
        const maxVal = Math.max(1, ...models.map((m) => isRevenue ? Number(m.revenue || 0) : Number(m.pairs || 0)));
        const barColor = isRevenue ? 'var(--oms-success)' : 'var(--oms-accent)';

        elTopModels.innerHTML = models.map((m, idx) => {
            const val = isRevenue ? Number(m.revenue || 0) : Number(m.pairs || 0);
            const pct = Math.min(100, Math.round((val / maxVal) * 100));
            const sharePct = isRevenue
                ? (totalRev > 0 ? Math.round((Number(m.revenue || 0) / totalRev) * 1000) / 10 : 0)
                : Number(m.share_pct || 0);
            const brandHtml = m.brand_name
                ? '<span class="badge rounded-pill ms-1" style="background:var(--oms-accent-soft);color:var(--oms-accent-text);font-weight:600;">' + escHtml(m.brand_name) + '</span>'
                : '';
            const primaryMetricHtml = isRevenue
                ? '<span style="color:var(--oms-success);">' + fmtNum(m.revenue) + ' ت</span>'
                  + ' <span class="fw-normal ms-1" style="color:var(--oms-muted);">(' + fmtNum(sharePct) + '٪)</span>'
                : fmtNum(m.pairs) + ' جفت'
                  + ' <span class="fw-normal ms-1" style="color:var(--oms-muted);">(' + fmtNum(sharePct) + '٪)</span>';
            const secondaryMetricHtml = isRevenue
                ? '<span class="small text-nowrap" style="color:var(--oms-muted); min-width: 80px; text-align: left;">' + fmtNum(m.pairs) + ' جفت</span>'
                : '<span class="small text-nowrap" style="color:var(--oms-success); min-width: 110px; text-align: left;">' + fmtNum(m.revenue) + ' ت</span>';

            return '<div class="brilian-list-item">'
                + '<div class="d-flex justify-content-between align-items-center gap-2 mb-1">'
                +   '<div class="fw-semibold text-truncate" style="color:var(--oms-text);">'
                +     '<span class="me-1" style="color:var(--oms-muted);">' + fmtNum(idx + 1) + '.</span>'
                +     escHtml(m.model_name) + ' ' + brandHtml
                +   '</div>'
                +   '<div class="text-nowrap small fw-bold" style="color:var(--oms-text);">'
                +     primaryMetricHtml
                +   '</div>'
                + '</div>'
                + '<div class="d-flex align-items-center gap-2">'
                +   '<div class="brilian-progress-track flex-grow-1">'
                +     '<div class="brilian-progress-fill" style="width:' + pct + '%; background: ' + barColor + ';"></div>'
                +   '</div>'
                +   secondaryMetricHtml
                + '</div>'
                + '</div>';
        }).join('');
    }

    function renderTopColors(data) {
        const isRevenue = state.metric === 'revenue';
        const rawColors = Array.isArray(data.top_colors) ? data.top_colors : [];
        if (!rawColors.length) {
            elTopColors.innerHTML = '<div class="text-center py-4" style="color:var(--oms-muted);">داده‌ای برای نمایش در این بازه وجود ندارد.</div>';
            return;
        }
        const colors = [...rawColors].sort((a, b) =>
            isRevenue
                ? (Number(b.revenue || 0) - Number(a.revenue || 0))
                : (Number(b.pairs || 0) - Number(a.pairs || 0))
        );
        const totalRev = Number((data.summary && data.summary.net_revenue) || 0)
            || colors.reduce((acc, c) => acc + Number(c.revenue || 0), 0);
        const maxVal = Math.max(1, ...colors.map((c) => isRevenue ? Number(c.revenue || 0) : Number(c.pairs || 0)));
        const barColor = isRevenue ? 'var(--oms-success)' : 'var(--oms-info)';

        elTopColors.innerHTML = colors.map((c) => {
            const val = isRevenue ? Number(c.revenue || 0) : Number(c.pairs || 0);
            const pct = Math.min(100, Math.round((val / maxVal) * 100));
            const sharePct = isRevenue
                ? (totalRev > 0 ? Math.round((Number(c.revenue || 0) / totalRev) * 1000) / 10 : 0)
                : Number(c.share_pct || 0);
            const hex = /^#[0-9A-Fa-f]{3,8}$/.test(c.color_hex || '') ? c.color_hex : '#94A3B8';
            const primaryMetricHtml = isRevenue
                ? '<span style="color:var(--oms-success);">' + fmtNum(c.revenue) + ' ت</span>'
                  + ' <span class="fw-normal ms-1" style="color:var(--oms-muted);">(' + fmtNum(sharePct) + '٪)</span>'
                : fmtNum(c.pairs) + ' جفت'
                  + ' <span class="fw-normal ms-1" style="color:var(--oms-muted);">(' + fmtNum(sharePct) + '٪)</span>';
            const secondaryMetricHtml = isRevenue
                ? '<span class="small text-nowrap" style="color:var(--oms-muted); min-width: 75px; text-align: left;">' + fmtNum(c.pairs) + ' جفت</span>'
                : '<span class="small text-nowrap" style="color:var(--oms-muted); min-width: 95px; text-align: left;">' + fmtNum(c.revenue) + ' ت</span>';

            return '<div class="brilian-list-item">'
                + '<div class="d-flex justify-content-between align-items-center gap-2 mb-1">'
                +   '<div class="d-flex align-items-center gap-2 fw-semibold" style="color:var(--oms-text);">'
                +     '<span class="brilian-color-dot" style="background:' + hex + ';"></span>'
                +     '<span>' + escHtml(c.color_name) + '</span>'
                +   '</div>'
                +   '<div class="text-nowrap small fw-bold" style="color:var(--oms-text);">'
                +     primaryMetricHtml
                +   '</div>'
                + '</div>'
                + '<div class="d-flex align-items-center gap-2">'
                +   '<div class="brilian-progress-track flex-grow-1">'
                +     '<div class="brilian-progress-fill" style="width:' + pct + '%; background: ' + barColor + ';"></div>'
                +   '</div>'
                +   secondaryMetricHtml
                + '</div>'
                + '</div>';
        }).join('');
    }

    function populateWarehouses(warehouses) {
        if (state.warehousesLoaded || !Array.isArray(warehouses)) return;
        state.warehousesLoaded = true;
        warehouses.forEach((w) => {
            const opt = document.createElement('option');
            opt.value = String(w.id);
            opt.textContent = w.name;
            elWarehouse.appendChild(opt);
        });
    }

    async function loadAnalytics() {
        elError.classList.add('d-none');
        const params = new URLSearchParams({
            period: state.period,
            deduct_returns: state.deductReturns ? '1' : '0'
        });
        if (state.warehouseId) {
            params.set('warehouse_id', state.warehouseId);
        }

        try {
            const resp = await fetch(apiBase + '/dashboard_analytics.php?' + params.toString(), {
                headers: { 'X-API-KEY': apiKey }
            });
            const json = await resp.json();
            if (!resp.ok || !json.success) {
                throw new Error(json.error || 'خطا در دریافت تحلیل فروش');
            }
            const data = json.data;
            state.lastPayload = data;
            populateWarehouses(data.warehouses);
            renderSummary(data);
            renderChart(data);
            renderTopModels(data);
            renderTopColors(data);
        } catch (err) {
            elError.textContent = err.message || 'خطا در ارتباط با سرور';
            elError.classList.remove('d-none');
        }
    }

    document.querySelectorAll('.brilian-period-group .btn').forEach((btn) => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('.brilian-period-group .btn').forEach((b) => b.classList.remove('active'));
            btn.classList.add('active');
            state.period = btn.getAttribute('data-period') || 'current_month';
            loadAnalytics();
        });
    });

    document.querySelectorAll('.brilian-metric-group .btn').forEach((btn) => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('.brilian-metric-group .btn').forEach((b) => b.classList.remove('active'));
            btn.classList.add('active');
            state.metric = btn.getAttribute('data-metric') || 'pairs';
            if (state.lastPayload) {
                renderChart(state.lastPayload);
                renderTopModels(state.lastPayload);
                renderTopColors(state.lastPayload);
            }
        });
    });

    elWarehouse.addEventListener('change', () => {
        state.warehouseId = elWarehouse.value;
        loadAnalytics();
    });

    elDeduct.addEventListener('change', () => {
        state.deductReturns = elDeduct.checked;
        loadAnalytics();
    });

    const themeObserver = new MutationObserver(() => {
        if (state.lastPayload) {
            renderChart(state.lastPayload);
        }
    });
    themeObserver.observe(document.body, { attributes: true, attributeFilter: ['class', 'data-bs-theme'] });
    themeObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['data-bs-theme'] });

    loadAnalytics();
})();
</script>
<?php endif; ?>

<?php require_once 'includes/footer.php'; ?>
