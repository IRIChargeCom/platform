<?php
$page_title = "مدیریت و جستجوی محصولات";
require_once 'includes/header.php';
require_once 'api_client.php';

$error_message = null;
$variants = [];
$brands = [];
$categories = [];

// --- ۱. دریافت پارامترهای جستجو از URL ---
$filters = [];
if (!empty($_GET['search'])) {
    $filters['search'] = $_GET['search'];
}
if (!empty($_GET['brand_id'])) {
    $filters['brand_id'] = (int)$_GET['brand_id'];
}
if (!empty($_GET['category_id'])) {
    $filters['category_id'] = (int)$_GET['category_id'];
}
if (!empty($_GET['sales_type'])) {
    $filters['sales_type'] = $_GET['sales_type'];
}
$negative_stock = !empty($_GET['negative_stock']) ? 1 : 0;
if ($negative_stock) {
    $filters['negative_stock'] = 1;
}

try {
    // RBAC: Check Allowed Categories BEFORE calling API
    $user_allowed_cats = $_SESSION['user_allowed_categories'] ?? [];
    if (!empty($user_allowed_cats)) {
        $filters['allowed_cats'] = implode(',', $user_allowed_cats);
    }

    // --- ۲. فراخوانی API برای دریافت نتایج ---
    $variants = api_get('/variants.php', $filters) ?? [];

    // --- ۳. دریافت لیست برندها برای فیلتر ---
    $brands = api_get('/brands.php') ?? [];
    
    // --- ۴. دریافت لیست درختی دسته‌بندی‌ها برای فیلتر ---
    $categories_res = api_get('/categories.php', ['tree' => 1]) ?? [];
    $categories_tree = is_array($categories_res) && isset($categories_res['data'])
        ? $categories_res['data']
        : (is_array($categories_res) ? $categories_res : []);

} catch (Exception $e) {
    $error_message = "خطا در دریافت اطلاعات: " . $e->getMessage();
}

// Resolve initial root/subcategory selection for ?category_id=X backward compatibility
$selected_parent_cat_id = '';
$selected_sub_cat_id = '';
$initial_cat_id = !empty($_GET['category_id']) ? (int)$_GET['category_id'] : 0;
if ($initial_cat_id > 0 && !empty($categories_tree)) {
    $findInTree = function($nodes, $targetId) use (&$findInTree) {
        foreach ($nodes as $n) {
            if ((int)$n['id'] === $targetId) return true;
            if (!empty($n['children']) && $findInTree($n['children'], $targetId)) return true;
        }
        return false;
    };
    foreach ($categories_tree as $root) {
        if ((int)$root['id'] === $initial_cat_id) {
            $selected_parent_cat_id = (string)$root['id'];
            break;
        }
        if (!empty($root['children']) && $findInTree($root['children'], $initial_cat_id)) {
            $selected_parent_cat_id = (string)$root['id'];
            $selected_sub_cat_id = (string)$initial_cat_id;
            break;
        }
    }
}

// Permissions
$eff_fields = $_SESSION['user_field_permissions'] ?? [];
$is_eff_admin = (($_SESSION['user_role'] ?? '') === 'admin');
$show_prices = $is_eff_admin || (($eff_fields['show_prices'] ?? true) !== false);
$can_view_purchase_price = $show_prices && ($is_eff_admin || in_array('view_purchase_price', $_SESSION['user_permissions'] ?? []));

?>

<h1 class="mb-4" data-rbac-section="module_products"><?php echo $page_title; ?></h1>

<?php if ($error_message): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($error_message) ?></div>
<?php endif; ?>

<!-- دکمه افزودن محصول جدید، نمایش موجودی منفی و چاپ لیست -->
<div class="mb-4 d-flex gap-2 align-items-center flex-wrap">
    <a href="variant_form.php?action=create" class="btn btn-primary">افزودن محصول جدید</a>
    <button type="button" id="btnShowNegativeStock" class="btn <?= $negative_stock ? 'btn-danger' : 'btn-outline-danger' ?>">
        <i class="bi bi-exclamation-octagon"></i> نمایش موجودی منفی (صف کار هوشمند)
    </button>
    <button type="button" id="btnPrintList" class="btn btn-outline-secondary"><i class="bi bi-printer"></i> چاپ لیست</button>
    <a href="online_ops_hub.php" class="btn btn-outline-primary ms-auto"><i class="bi bi-upc-scan"></i> مرکز عملیات سفارشات آنلاین</a>
</div>

<!-- فرم جستجو و فیلتر -->
<div class="card mb-4">
    <div class="card-header">فیلتر و جستجو</div>
    <div class="card-body">
        <form action="products.php" method="GET">
            <div class="row align-items-end g-3">
                <div class="col-md-3">
                    <label for="search" class="form-label">جستجو</label>
                    <input type="text" id="search" class="form-control" name="search" value="<?= htmlspecialchars($_GET['search'] ?? ''); ?>" placeholder="نام، SKU، ...">
                </div>
                <div class="col-md-2">
                    <label for="parent_category_id" class="form-label">دسته‌بندی</label>
                    <select id="parent_category_id" name="category_id" class="form-select">
                        <option value="">همه دسته‌ها</option>
                        <?php foreach ($categories_tree as $cat) {
                            if (!empty($user_allowed_cats) && !in_array($cat['id'], $user_allowed_cats)) continue;
                            $selected = ((string)$cat['id'] === $selected_parent_cat_id) ? 'selected' : '';
                            echo "<option value='" . (int)$cat['id'] . "' {$selected}>" . htmlspecialchars($cat['name']) . "</option>";
                        } ?>
                    </select>
                </div>
                <div class="col-md-2" id="subcategoryFilterCol" style="display:none;">
                    <label for="subcategory_id" class="form-label">زیردسته</label>
                    <select id="subcategory_id" class="form-select" disabled>
                        <option value="">همه زیردسته‌ها</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label for="brand_id" class="form-label">برند</label>
                    <select id="brand_id" name="brand_id" class="form-select">
                        <option value="">همه برندها</option>
                        <?php foreach ($brands as $brand) {
                            $selected = ($brand['id'] == ($_GET['brand_id'] ?? '')) ? 'selected' : '';
                            echo "<option value='{$brand['id']}' {$selected}>" . htmlspecialchars($brand['name']) . "</option>";
                        } ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label for="sales_type" class="form-label">نوع فروش</label>
                    <select id="sales_type" name="sales_type" class="form-select">
                        <option value="">همه انواع</option>
                        <option value="RETAIL" <?= (($_GET['sales_type'] ?? '') == 'RETAIL') ? 'selected' : ''; ?>>تکی</option>
                        <option value="WHOLESALE" <?= (($_GET['sales_type'] ?? '') == 'WHOLESALE') ? 'selected' : ''; ?>>عمده</option>
                    </select>
                </div>
                <div class="col-md-1">
                    <button type="submit" class="btn btn-primary w-100">بگرد</button>
                </div>
                 <div class="col-md-2">
                    <a href="products.php" class="btn btn-secondary w-100">پاک کردن</a>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- فیلترهای ثانویه (موجودی و سایز) -->
<div class="card mb-4" id="secondaryFiltersCard" style="display:none;">
    <div class="card-body py-3">
        <div class="row align-items-center g-3">
            <!-- تیک فیلتر موجودی -->
            <div class="col-auto">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" id="filterInStock" checked>
                    <label class="form-check-label fw-bold" for="filterInStock">
                        <i class="bi bi-box-seam text-success"></i> فقط کالاهای موجود
                    </label>
                </div>
            </div>
            <!-- شمارنده نتایج -->
            <div class="col-auto ms-auto">
                <span class="badge bg-info rounded-pill fs-6" id="filteredCount"></span>
            </div>
        </div>
        <!-- سایزها -->
        <div id="sizeFilterContainer" class="mt-3" style="display:none;">
            <div class="d-flex align-items-center gap-2 mb-2">
                <span class="fw-bold small"><i class="bi bi-rulers text-primary"></i> فیلتر سایز:</span>
                <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" id="checkAllSizes">همه</button>
                <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" id="uncheckAllSizes">هیچ‌کدام</button>
            </div>
            <div id="sizeBadgesWrapper" class="d-flex flex-wrap gap-2"></div>
        </div>
    </div>
</div>

<!-- صف کار هوشمند موجودی منفی (Screen 4) -->
<div id="negativeWorkbenchSection" class="mb-4" style="display: <?= $negative_stock ? 'block' : 'none'; ?>;">
    <div class="card border-danger shadow-sm mb-3">
        <div class="card-body py-3 d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <h5 class="mb-1 fw-bold text-danger"><i class="bi bi-tools"></i> صف کار هوشمند مغایرت و موجودی منفی</h5>
                <small class="text-muted">موجودی خام انبارهای ۱، ۳ و ۲ در کنار موجودی آنلاین غیرمنفی (ATP) و تشخیص خودکار مازاد سایز هم‌مدل</small>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <span class="badge bg-danger fs-6 rounded-pill" id="wbCountNegative">0 ردیف منفی</span>
                <span class="badge bg-success fs-6 rounded-pill" id="wbCountFixable">0 قابل اصلاح با سایز هم‌مدل</span>
                <span class="badge bg-secondary rounded-pill" id="wbSourceMode">-</span>
                <div class="form-check form-switch ms-2 mb-0">
                    <input class="form-check-input" type="checkbox" id="wbFilterFixableOnly">
                    <label class="form-check-label small fw-bold" for="wbFilterFixableOnly">فقط موارد قابل اصلاح هم‌مدل</label>
                </div>
            </div>
        </div>
    </div>

    <div class="card shadow-sm">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>کالا / SKU / سایز منفی</th>
                            <th>موجودی خام انبارها + ATP آنلاین</th>
                            <th>تشخیص هوشمند سایز هم‌مدل / اقدام</th>
                        </tr>
                    </thead>
                    <tbody id="negative-workbench-body">
                        <tr><td colspan="3" class="text-center text-muted py-4">در حال بارگذاری صف کار هوشمند...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- جدول نتایج جستجو -->
<div class="card" id="standardProductsCard" style="display: <?= $negative_stock ? 'none' : 'block'; ?>;">
    <div class="card-header bg-white border-bottom-0 fw-bold text-primary">نتایج جستجو</div>
    <div class="card-body p-0">
        <table class="table table-striped table-hover mb-0 table-responsive-card">
            <thead class="table-light">
                <tr>
                    <th>SKU</th>
                    <th>نام محصول</th>
                    <th>موجودی</th>
                    <?php if ($can_view_purchase_price): ?><th>قیمت خرید</th><?php endif; ?>
                    <?php if ($show_prices): ?><th>قیمت فروش</th><?php endif; ?>
                    <th>عملیات</th>
                    <th>همگام سازی</th>
                </tr>
            </thead>
            <tbody id="products-table-body">
                <?php if (!empty($variants)): ?>
                    <?php foreach ($variants as $variant): ?>
                        <tr>
                            <td data-label="SKU"><span class="badge bg-light text-dark border"><?= htmlspecialchars($variant['sku']); ?></span></td>
                            <td data-label="نام محصول" class="fw-bold"><?= htmlspecialchars($variant['full_name']); ?></td>
                            <td data-label="موجودی">
                                <?php 
                                $inventory_data = json_decode($variant['inventory'], true);
                                $valid_inventory = [];
                                if (is_array($inventory_data)) {
                                    foreach ($inventory_data as $inv) {
                                        if (is_array($inv) && isset($inv['warehouse_id']) && $inv['warehouse_id'] !== null && $inv['warehouse_id'] !== '' && isset($inv['quantity']) && $inv['quantity'] !== null) {
                                            $valid_inventory[] = $inv;
                                        }
                                    }
                                }
                                if (!empty($valid_inventory)) {
                                    foreach($valid_inventory as $inv) {
                                        $warehouse_display = !empty($inv['warehouse_name']) 
                                            ? htmlspecialchars($inv['warehouse_name']) 
                                            : 'انبار ' . htmlspecialchars($inv['warehouse_id']);
                                        $qty = htmlspecialchars($inv['quantity']);
                                        $badge_class = ($qty > 0) ? 'bg-success' : 'bg-danger';
                                        echo "<div class='d-flex justify-content-between align-items-center mb-1 gap-2'><small class='text-muted'>$warehouse_display</small> <span class='badge $badge_class rounded-pill'>$qty</span></div>";
                                    }
                                } else {
                                    echo "<span class='badge bg-secondary'>بدون موجودی</span>";
                                }
                                ?>
                            </td>
                            <?php if ($can_view_purchase_price): ?>
                                <td data-label="قیمت خرید" class="text-muted"><?= number_format((float)$variant['purchase_price']); ?> <small>تومان</small></td>
                            <?php endif; ?>
                            <?php if ($show_prices): ?>
                                <td data-label="قیمت فروش" class="text-success fw-bold"><?= number_format((float)$variant['base_selling_price']); ?> <small>تومان</small></td>
                            <?php endif; ?>
                            <td data-label="عملیات">
                                <div class="d-flex gap-1">
                                    <a href="variant_form.php?action=edit&sku=<?= htmlspecialchars($variant['sku']); ?>" class="btn btn-sm btn-outline-warning flex-grow-1"><i class="bi bi-pencil-square"></i> ویرایش</a>
                                    <?php
                                        $hasItemCode = !empty($variant['ItemCode']) ? 'true' : 'false';
                                    ?>
                                    <button type="button" class="btn btn-sm btn-outline-danger delete-btn" 
                                            data-sku="<?= htmlspecialchars($variant['sku']); ?>" 
                                            data-has-item-code="<?= $hasItemCode; ?>">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </div>
                            </td>
                            <td data-label="همگام سازی">
                                <div class="d-flex gap-1">
                                    <button class="btn btn-sm btn-outline-info w-50 sync-btn" data-sku="<?= htmlspecialchars($variant['sku']); ?>" title="ارسال به ووکامرس">
                                        <i class="bi bi-wordpress fs-5"></i>
                                    </button>
                                    <button class="btn btn-sm btn-outline-primary w-50 telegram-btn" data-sku="<?= htmlspecialchars($variant['sku']); ?>" title="ارسال به تلگرام">
                                        <i class="bi bi-telegram fs-5"></i>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="<?= $can_view_purchase_price ? 7 : 6; ?>" class="text-center text-muted py-5">محصولی با این مشخصات یافت نشد.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
</div>
</div>

<!-- مودال ثبت سند تعدیل انبارگردانی (نیازمند دلیل و تایید مدیر) -->
<div class="modal fade" id="manualAuditModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-warning-subtle">
                <h5 class="modal-title fw-bold"><i class="bi bi-shield-lock"></i> ثبت سند تعدیل انبارگردانی</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="manualAuditForm">
                <div class="modal-body">
                    <div class="alert alert-warning small py-2">
                        تغییر موجودی بدون رسید خرید یا اصلاح هم‌مدل نیازمند ثبت دلیل شفاف در دفترکل و تایید پین/رمز مدیر است.
                    </div>
                    <input type="hidden" id="auditSku">
                    <div class="mb-2">
                        <label class="form-label small fw-bold">کالا</label>
                        <input type="text" class="form-control form-control-sm" id="auditProductLabel" readonly>
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label class="form-label small fw-bold">انبار</label>
                            <select class="form-select form-select-sm" id="auditLocationCode" required>
                                <option value="W1">پاندا (W1)</option>
                                <option value="W3">ویانزا (W3)</option>
                                <option value="W2">پژواک (W2)</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">تعداد تعدیل (+ افزایش / - کاهش)</label>
                            <input type="number" class="form-control form-control-sm" id="auditDeltaQty" required value="1">
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">دلیل الزامی تعدیل</label>
                        <textarea class="form-control form-control-sm" id="auditReason" rows="2" required minlength="3" placeholder="مثال: شمارش انبارگردانی تایید شده / اصلاح ثبت نشده قبلی"></textarea>
                    </div>
                    <div class="mb-0">
                        <label class="form-label small fw-bold">پین یا رمز تایید مدیر</label>
                        <input type="password" class="form-control form-control-sm" id="auditManagerPin" required placeholder="پین مدیر">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-warning btn-sm fw-bold" id="btnSubmitManualAudit">ثبت سند تعدیل در دفترکل</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- پنجره تنظیمات چاپ -->
<div class="modal fade" id="printSettingsModal" tabindex="-1" aria-labelledby="printSettingsModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="printSettingsModalLabel">تنظیمات چاپ لیست (فیش ۵۷ میلی‌متری)</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" id="printShowSku" checked>
                    <label class="form-check-label fw-bold" for="printShowSku">
                        نمایش شناسه کالا (SKU)
                    </label>
                </div>
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" id="printShowWarehouse" checked>
                    <label class="form-check-label fw-bold" for="printShowWarehouse">
                        نمایش نام انبار (بدون کلمه "انبار")
                    </label>
                </div>
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" id="printShowQty" checked>
                    <label class="form-check-label fw-bold" for="printShowQty">
                        نمایش تعداد موجودی (در ستون تراز شده سمت چپ)
                    </label>
                </div>
                <div class="alert alert-info py-2 small mb-0">
                    <i class="bi bi-info-circle"></i> عرض فیش به طور خودکار بر اساس استانداردهای فیش‌پرینتر ۵۷ میلی‌متری تنظیم و برای چاپ حرارتی بهینه‌سازی می‌شود.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">لغو</button>
                <button type="button" id="btnConfirmPrint" class="btn btn-primary">تأیید و چاپ</button>
            </div>
        </div>
    </div>
</div>

<script>
// Note: For the 'delete-btn' logic, see previous blocks. 
// Since we injected new PHP logic, we ensure the JS part (which is below in the file) works with the new table structure.
// The JS uses 'closest("tr")' and 'data-sku', so column count change won't break it.
// ...
</script>

<script>
(function() {
    const initProductsPage = function() {
        const apiBaseUrl = '<?php echo API_BASE_URL; ?>';
        const apiKey = '<?php echo UI_API_KEY; ?>';
        const currentUserId = <?php echo isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 'null'; ?>;
        const canViewPurchasePrice = <?php echo $can_view_purchase_price ? 'true' : 'false'; ?>;
        const showPrices = <?php echo $show_prices ? 'true' : 'false'; ?>;
        const totalColumns = canViewPurchasePrice ? 7 : 6;
        
        // Live Search Elements
        const searchInput = document.getElementById('search');
        const brandSelect = document.getElementById('brand_id');
        const categoriesTree = <?= json_encode($categories_tree, JSON_UNESCAPED_UNICODE) ?>;
        const initialSubCategoryId = <?= json_encode($selected_sub_cat_id) ?>;
        const parentCatSelect = document.getElementById('parent_category_id');
        const subCatSelect = document.getElementById('subcategory_id');
        const subcategoryFilterCol = document.getElementById('subcategoryFilterCol');
        const catSelect = parentCatSelect;

        function flattenCategoryChildren(children, depth = 0) {
            let out = [];
            if (!Array.isArray(children)) return out;
            children.forEach(ch => {
                const prefix = depth > 0 ? '↳ '.repeat(depth) : '';
                out.push({ id: String(ch.id), label: prefix + ch.name });
                if (Array.isArray(ch.children) && ch.children.length > 0) {
                    out = out.concat(flattenCategoryChildren(ch.children, depth + 1));
                }
            });
            return out;
        }

        function populateSubcategories(preselectId = '') {
            if (!parentCatSelect || !subCatSelect) return;
            const parentId = parentCatSelect.value;
            subCatSelect.innerHTML = '<option value="">همه زیردسته‌ها</option>';
            if (!parentId) {
                subCatSelect.disabled = true;
                if (subcategoryFilterCol) subcategoryFilterCol.style.display = 'none';
                return;
            }
            const rootNode = categoriesTree.find(c => String(c.id) === String(parentId));
            const flatChildren = rootNode && Array.isArray(rootNode.children) ? flattenCategoryChildren(rootNode.children) : [];
            if (flatChildren.length === 0) {
                subCatSelect.disabled = true;
                if (subcategoryFilterCol) subcategoryFilterCol.style.display = 'none';
                return;
            }
            flatChildren.forEach(ch => {
                const opt = document.createElement('option');
                opt.value = ch.id;
                opt.textContent = ch.label;
                if (preselectId && String(preselectId) === ch.id) opt.selected = true;
                subCatSelect.appendChild(opt);
            });
            subCatSelect.disabled = false;
            if (subcategoryFilterCol) subcategoryFilterCol.style.display = '';
        }

        function getEffectiveCategoryId() {
            if (subCatSelect && !subCatSelect.disabled && subCatSelect.value) {
                return subCatSelect.value;
            }
            return parentCatSelect ? parentCatSelect.value : '';
        }

        populateSubcategories(initialSubCategoryId);
        const typeSelect = document.getElementById('sales_type');
        const tableBody = document.getElementById('products-table-body');
        let debounceTimer;

        // --- Sync Logic ---
        // We delegate event listener to body/table to handle dynamic rows
        tableBody.addEventListener('click', function(e) {
            // --- Sync Button Logic ---
            const syncButton = e.target.closest('.sync-btn');
            if (syncButton) {
                const sku = syncButton.dataset.sku;
                if (!sku) return;

                const taskData = {
                    sku: sku,
                    task_type: 'WOOCOMMERCE_SYNC',
                    payload: {} 
                };

                if (confirm(`آیا مطمئن هستید که می‌خواهید محصول با SKU: ${sku} را به ووکامرس ارسال کنید؟`)) {
                    // Visual feedback
                    const originalText = syncButton.innerHTML;
                    syncButton.disabled = true;
                    syncButton.innerHTML = '<span class="spinner-border spinner-border-sm"></span> صبر کنید...';

                    fetch(`${apiBaseUrl}/enqueue_task.php`, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-Api-Key': apiKey
                        },
                        body: JSON.stringify(taskData)
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            alert('محصول با موفقیت در صف همگام‌سازی ووکامرس قرار گرفت.');
                            syncButton.textContent = 'در صف';
                            syncButton.classList.remove('btn-outline-info');
                            syncButton.classList.add('btn-secondary');
                        } else {
                            alert('خطا: ' + (data.message || 'خطای نامشخص'));
                            syncButton.disabled = false;
                            syncButton.innerHTML = originalText;
                        }
                    })
                    .catch(error => {
                        console.error('Error:', error);
                        alert('خطای شبکه.');
                        syncButton.disabled = false;
                        syncButton.innerHTML = originalText;
                    });
                }
                return; // Exit after handling sync
            }

            // --- Telegram Button Logic ---
            const telegramBtn = e.target.closest('.telegram-btn');
            if (telegramBtn) {
                const sku = telegramBtn.dataset.sku;
                if (!sku) return;

                if (confirm(`آیا مطمئن هستید که می‌خواهید محصول با SKU: ${sku} را به کانال‌های تلگرام ارسال کنید؟`)) {
                    const originalHtml = telegramBtn.innerHTML;
                    telegramBtn.disabled = true;
                    telegramBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';

                    fetch(`telegram_action.php`, { // Local PHP Action
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ action: 'broadcast', sku: sku })
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            alert(data.message || 'ارسال با موفقیت انجام شد.');
                        } else {
                            alert('خطا: ' + (data.error || 'خطای نامشخص'));
                        }
                    })
                    .catch(error => {
                        console.error('Error:', error);
                        alert('خطای شبکه.');
                    })
                    .finally(() => {
                        telegramBtn.disabled = false;
                        telegramBtn.innerHTML = originalHtml;
                    });
                }
                return;
            }

            // --- Delete Button Logic ---
            const deleteButton = e.target.closest('.delete-btn');
            if (deleteButton) {
                const sku = deleteButton.dataset.sku;
                const hasItemCode = deleteButton.dataset.hasItemCode === 'true';
                if (!sku) return;

                let confirmMessage = `هشدار: آیا از حذف محصول با SKU: ${sku} اطمینان دارید؟ این عملیات غیرقابل بازگشت است.`;
                
                if (hasItemCode) {
                    confirmMessage = `هشدار مهم:\n\nاین محصول در سیستم حسابداری دارای کد (ItemCode) است.\n\nحذف آن از اینجا، آن را از سیستم حسابداری پاک نمی‌کند.\nشما باید این کالا را به صورت دستی در نرم‌افزار حسابداری حذف یا غیرفعال کنید.\n\nآیا با آگاهی از این موضوع، از حذف اطمینان دارید؟`;
                }

                if (confirm(confirmMessage)) {
                    const originalHtml = deleteButton.innerHTML;
                    deleteButton.disabled = true;
                    deleteButton.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';

                    fetch(`${apiBaseUrl}/variants.php`, {
                        method: 'DELETE',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-Api-Key': apiKey
                        },
                        body: JSON.stringify({ sku: sku })
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (response.ok || data.message.includes('deleted')) { // Looser check for success
                            // Remove row from table with animation
                            const row = deleteButton.closest('tr');
                            row.style.transition = 'all 0.5s';
                            row.style.opacity = '0';
                            setTimeout(() => row.remove(), 500);
                        } else {
                            alert('خطا در حذف: ' + (data.message || 'خطای نامشخص'));
                            deleteButton.disabled = false;
                            deleteButton.innerHTML = originalHtml;
                        }
                    })
                    .catch(error => {
                        console.error('Delete Error:', error);
                        alert('خطای شبکه در حذف محصول.');
                        deleteButton.disabled = false;
                        deleteButton.innerHTML = originalHtml;
                    });
                }
            }
        });

        // --- Live Search Logic ---
        let currentVariants = []; // Raw data from API
        let selectedSizes = new Set(); // Currently selected sizes
        let negativeStockActive = <?php echo $negative_stock ? 'true' : 'false'; ?>;

        // Secondary filter elements
        const secondaryFiltersCard = document.getElementById('secondaryFiltersCard');
        const filterInStock = document.getElementById('filterInStock');
        if (negativeStockActive && filterInStock) {
            filterInStock.checked = false;
        }
        const filteredCountBadge = document.getElementById('filteredCount');
        const sizeFilterContainer = document.getElementById('sizeFilterContainer');
        const sizeBadgesWrapper = document.getElementById('sizeBadgesWrapper');
        const checkAllSizesBtn = document.getElementById('checkAllSizes');
        const uncheckAllSizesBtn = document.getElementById('uncheckAllSizes');

        const negWorkbenchSection = document.getElementById('negativeWorkbenchSection');
        const standardProductsCard = document.getElementById('standardProductsCard');
        const negWorkbenchBody = document.getElementById('negative-workbench-body');
        const wbCountNegative = document.getElementById('wbCountNegative');
        const wbCountFixable = document.getElementById('wbCountFixable');
        const wbSourceMode = document.getElementById('wbSourceMode');
        const wbFilterFixableOnly = document.getElementById('wbFilterFixableOnly');
        let currentWorkbenchData = null;

        function playWorkbenchBeep(ok = true) {
            try {
                const ctx = new (window.AudioContext || window.webkitAudioContext)();
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.type = ok ? 'sine' : 'sawtooth';
                osc.frequency.setValueAtTime(ok ? 880 : 210, ctx.currentTime);
                gain.gain.setValueAtTime(0.12, ctx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + (ok ? 0.16 : 0.32));
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start();
                osc.stop(ctx.currentTime + (ok ? 0.17 : 0.34));
            } catch (e) {}
        }

        function fetchNegativeWorkbench() {
            const params = new URLSearchParams();
            if (searchInput.value) params.append('search', searchInput.value);
            if (brandSelect.value) params.append('brand_id', brandSelect.value);
            const effectiveCat = getEffectiveCategoryId();
            if (effectiveCat) params.append('category_id', effectiveCat);

            negWorkbenchBody.innerHTML = '<tr><td colspan="3" class="text-center text-muted py-4"><span class="spinner-border spinner-border-sm"></span> در حال تحلیل موجودی منفی و سایزهای هم‌مدل...</td></tr>';

            fetch(`${apiBaseUrl}/oms/inventory_workbench.php?action=list&${params.toString()}`, {
                headers: { 'X-Api-Key': apiKey }
            })
            .then(res => res.json())
            .then(data => {
                if (!data.success) throw new Error(data.message || 'خطا در دریافت صف کار');
                currentWorkbenchData = data;
                renderNegativeWorkbench();
            })
            .catch(err => {
                negWorkbenchBody.innerHTML = `<tr><td colspan="3" class="text-center text-danger py-4">${escapeHtml(err.message)}</td></tr>`;
            });
        }

        function renderNegativeWorkbench() {
            if (!currentWorkbenchData) return;
            const items = currentWorkbenchData.items || [];
            const fixableOnly = wbFilterFixableOnly && wbFilterFixableOnly.checked;
            const filtered = fixableOnly ? items.filter(it => (it.sibling_surpluses || []).length > 0) : items;

            wbCountNegative.textContent = `${currentWorkbenchData.summary?.negative_rows ?? items.length} ردیف منفی`;
            wbCountFixable.textContent = `${currentWorkbenchData.summary?.sibling_fixable ?? 0} قابل اصلاح با سایز هم‌مدل`;
            wbSourceMode.textContent = currentWorkbenchData.source_mode === 'OMS_LEDGER' ? 'منبع: دفترکل OMS' : 'منبع: انبار پاچین (زنده)';

            if (filtered.length === 0) {
                negWorkbenchBody.innerHTML = '<tr><td colspan="3" class="text-center text-success py-4 fw-bold">هیچ مورد منفی مطابق فیلتر یافت نشد.</td></tr>';
                return;
            }

            const fmtSigned = (n) => (n > 0 ? `+${n}` : String(n));
            const whBadge = (label, qty, highlightNeg) => {
                const cls = qty < 0 ? 'bg-danger' : (qty > 0 ? 'bg-success-subtle text-success border border-success' : 'bg-light text-muted border');
                const ring = highlightNeg ? 'ring-2 fw-bold' : '';
                return `<span class="badge ${cls} ${ring} px-2 py-1">${label}: ${fmtSigned(qty)}</span>`;
            };

            negWorkbenchBody.innerHTML = filtered.map(it => {
                const siblings = it.sibling_surpluses || [];
                let actionHtml = '';
                if (siblings.length > 0) {
                    actionHtml = siblings.map(sib => `
                        <button type="button"
                                class="btn btn-sm btn-success fw-bold mb-1 me-1 btn-reconcile-sibling"
                                data-neg-sku="${escapeHtml(it.sku)}"
                                data-sur-sku="${escapeHtml(sib.sku)}"
                                data-loc="${escapeHtml(it.negative_location_code)}"
                                data-neg-size="${escapeHtml(it.size || it.sku)}"
                                data-sur-size="${escapeHtml(sib.size || sib.sku)}">
                            <i class="bi bi-magic"></i>
                            اصلاح جایگزینی ثبت‌نشده (تبدیل ۱ جفت ${escapeHtml(sib.size || sib.sku)} به ${escapeHtml(it.size || it.sku)} — مازاد: ${sib.surplus_qty})
                        </button>
                    `).join('');
                } else {
                    actionHtml = `
                        <div class="d-flex flex-wrap gap-2">
                            <a href="purchase_order_wizard.php?sku=${encodeURIComponent(it.sku)}" class="btn btn-sm btn-outline-primary">
                                <i class="bi bi-bag-plus"></i> ثبت رسید خرید معوق
                            </a>
                            <button type="button"
                                    class="btn btn-sm btn-outline-warning text-dark fw-bold btn-open-manual-audit"
                                    data-sku="${escapeHtml(it.sku)}"
                                    data-name="${escapeHtml(it.full_name)}"
                                    data-loc="${escapeHtml(it.negative_location_code)}"
                                    data-neg-qty="${Math.abs(parseInt(it.negative_qty || 1, 10))}">
                                <i class="bi bi-shield-check"></i> ثبت سند تعدیل انبارگردانی (نیازمند دلیل و تایید مدیر)
                            </button>
                        </div>
                    `;
                }

                return `
                    <tr>
                        <td>
                            <div class="fw-bold">${escapeHtml(it.full_name)}</div>
                            <div class="d-flex gap-2 align-items-center mt-1">
                                <span class="badge bg-light text-dark border font-monospace">${escapeHtml(it.sku)}</span>
                                ${it.size ? `<span class="badge bg-dark">سایز ${escapeHtml(it.size)}</span>` : ''}
                                <span class="badge bg-danger-subtle text-danger border border-danger">منفی در ${escapeHtml(it.negative_location_label)}</span>
                            </div>
                        </td>
                        <td>
                            <div class="d-flex flex-wrap gap-1 align-items-center">
                                ${whBadge('W1 پاندا', it.w1_on_hand, it.negative_location_code === 'W1')}
                                ${whBadge('W3 ویانزا', it.w3_on_hand, it.negative_location_code === 'W3')}
                                ${whBadge('W2 پژواک', it.w2_on_hand, it.negative_location_code === 'W2')}
                                <span class="ms-1 text-muted">→</span>
                                <span class="badge bg-primary fs-6">آنلاین (ATP): ${it.online_atp}</span>
                            </div>
                        </td>
                        <td>${actionHtml}</td>
                    </tr>
                `;
            }).join('');
        }

        function fetchProducts() {
            if (negativeStockActive) {
                if (negWorkbenchSection) negWorkbenchSection.style.display = 'block';
                if (standardProductsCard) standardProductsCard.style.display = 'none';
                if (secondaryFiltersCard) secondaryFiltersCard.style.display = 'none';
                fetchNegativeWorkbench();
                return;
            }
            if (negWorkbenchSection) negWorkbenchSection.style.display = 'none';
            if (standardProductsCard) standardProductsCard.style.display = 'block';

            const query = searchInput.value;
            const brand = brandSelect.value;
            const cat = getEffectiveCategoryId();
            const type = typeSelect.value;

            // Show loading state
            tableBody.style.opacity = '0.5';

            // Construct URL params
            const params = new URLSearchParams();
            if (query) params.append('search', query);
            if (brand) params.append('brand_id', brand);
            if (cat) params.append('category_id', cat);
            if (type) params.append('sales_type', type);
            if (negativeStockActive) params.append('negative_stock', '1');

            fetch(`${apiBaseUrl}/variants.php?${params.toString()}`, {
                headers: { 'X-Api-Key': apiKey }
            })
            .then(res => res.json())
            .then(data => {
                currentVariants = Array.isArray(data) ? data : [];
                buildSizeFilters(currentVariants);
                secondaryFiltersCard.style.display = currentVariants.length > 0 ? '' : 'none';
                filterAndRender();
            })
            .catch(err => {
                console.error(err);
                currentVariants = [];
                secondaryFiltersCard.style.display = 'none';
                tableBody.innerHTML = `<tr><td colspan="${totalColumns}" class="text-center text-danger py-3">خطا در دریافت اطلاعات</td></tr>`;
            })
            .finally(() => {
                tableBody.style.opacity = '1';
            });
        }

        // --- Extract unique sizes and build toggle badges ---
        function buildSizeFilters(variants) {
            const sizesMap = {};
            variants.forEach(v => {
                const size = (v.size || '').trim();
                if (size !== '') {
                    sizesMap[size] = (sizesMap[size] || 0) + 1;
                }
            });

            const sizes = Object.keys(sizesMap);
            // Natural sort for numeric sizes
            sizes.sort((a, b) => a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' }));

            if (sizes.length === 0) {
                sizeFilterContainer.style.display = 'none';
                selectedSizes = new Set();
                return;
            }

            sizeFilterContainer.style.display = '';
            selectedSizes = new Set(sizes); // All selected by default

            sizeBadgesWrapper.innerHTML = sizes.map(size => {
                const count = sizesMap[size];
                return `<label class="btn btn-sm btn-outline-primary rounded-pill px-3 py-1 size-badge-label" style="cursor:pointer;">
                    <input type="checkbox" class="size-badge-check d-none" value="${escapeHtml(size)}" checked>
                    <span class="size-label">${escapeHtml(size)}</span>
                    <span class="badge bg-white text-primary border ms-1">${count}</span>
                </label>`;
            }).join('');

            // Style active badges
            updateSizeBadgeStyles();
        }

        function escapeHtml(value) {
            return String(value ?? '').replace(/[&<>"']/g, char => ({
                '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
            }[char]));
        }

        function updateSizeBadgeStyles() {
            sizeBadgesWrapper.querySelectorAll('.size-badge-label').forEach(label => {
                const cb = label.querySelector('.size-badge-check');
                if (cb.checked) {
                    label.classList.remove('btn-outline-primary');
                    label.classList.add('btn-primary');
                } else {
                    label.classList.remove('btn-primary');
                    label.classList.add('btn-outline-primary');
                }
            });
        }

        // --- Get total inventory for a variant ---
        function getTotalInventory(variant) {
            try {
                const invData = typeof variant.inventory === 'string' ? JSON.parse(variant.inventory) : variant.inventory;
                if (Array.isArray(invData)) {
                    const valid = invData.filter(inv => inv && inv.warehouse_id !== null && inv.warehouse_id !== '' && inv.quantity !== null);
                    if (valid.length > 0) {
                        return valid.reduce((sum, inv) => sum + (parseInt(inv.quantity, 10) || 0), 0);
                    }
                }
            } catch(e) {}
            return 0;
        }

        // --- Central filter + render pipeline ---
        function filterAndRender() {
            let filtered = currentVariants;

            // Filter by stock (only if negative stock filter is not active)
            if (filterInStock.checked && !negativeStockActive) {
                filtered = filtered.filter(v => getTotalInventory(v) > 0);
            }

            // Filter by selected sizes
            if (selectedSizes.size > 0 && sizeFilterContainer.style.display !== 'none') {
                filtered = filtered.filter(v => {
                    const size = (v.size || '').trim();
                    return size === '' || selectedSizes.has(size);
                });
            }

            // Update count badge
            filteredCountBadge.textContent = `${filtered.length} از ${currentVariants.length} محصول`;

            renderTable(filtered);
        }

        function renderTable(variants) {
            if (!variants || variants.length === 0) {
                tableBody.innerHTML = `<tr><td colspan="${totalColumns}" class="text-center text-muted py-5">محصولی با این مشخصات یافت نشد.</td></tr>`;
                return;
            }

            let html = '';
            variants.forEach(variant => {
                // Inventory Rendering Logic
                let inventoryHtml = "<span class='badge bg-secondary'>بدون موجودی</span>";
                try {
                    const invData = typeof variant.inventory === 'string' ? JSON.parse(variant.inventory) : variant.inventory;
                    if (Array.isArray(invData)) {
                        const valid = invData.filter(inv => inv && inv.warehouse_id !== null && inv.warehouse_id !== '' && inv.quantity !== null);
                        if (valid.length > 0) {
                            inventoryHtml = '';
                            valid.forEach(inv => {
                                const whName = inv.warehouse_name || `انبار ${inv.warehouse_id}`;
                                const qty = parseInt(inv.quantity, 10) || 0;
                                const badgeClass = qty > 0 ? 'bg-success' : 'bg-danger';
                                inventoryHtml += `<div class='d-flex justify-content-between align-items-center mb-1 gap-2'><small class='text-muted'>${whName}</small> <span class='badge ${badgeClass} rounded-pill'>${qty}</span></div>`;
                            });
                        }
                    }
                } catch(e) { console.error(e); }

                // Price Formatting
                const sellingPrice = new Intl.NumberFormat('fa-IR').format(variant.base_selling_price);
                const hasItemCode = (variant.ItemCode && variant.ItemCode !== '0' && variant.ItemCode !== 0) ? 'true' : 'false';

                // Purchase Price (conditional)
                let purchasePriceHtml = '';
                if (canViewPurchasePrice) {
                    const purchasePrice = new Intl.NumberFormat('fa-IR').format(variant.purchase_price);
                    purchasePriceHtml = `<td data-label="قیمت خرید" class="text-muted">${purchasePrice} <small>تومان</small></td>`;
                }

                // Size badge
                const sizeDisplay = variant.size ? `<span class="badge bg-light text-dark border">${escapeHtml(variant.size)}</span>` : '';

                const sellingPriceHtml = showPrices
                    ? `<td data-label="قیمت فروش" class="text-success fw-bold">${sellingPrice} <small>تومان</small></td>`
                    : '';

                html += `
                    <tr>
                        <td data-label="SKU"><span class="badge bg-light text-dark border">${variant.sku}</span></td>
                        <td data-label="نام محصول" class="fw-bold">${variant.full_name} ${sizeDisplay}</td>
                        <td data-label="موجودی">${inventoryHtml}</td>
                        ${purchasePriceHtml}
                        ${sellingPriceHtml}
                        <td data-label="عملیات">
                            <div class="d-flex gap-1">
                                <a href="variant_form.php?action=edit&sku=${variant.sku}" class="btn btn-sm btn-outline-warning flex-grow-1"><i class="bi bi-pencil-square"></i> ویرایش</a>
                                <button type="button" class="btn btn-sm btn-outline-danger delete-btn" data-sku="${variant.sku}" data-has-item-code="${hasItemCode}"><i class="bi bi-trash"></i></button>
                            </div>
                        </td>
                        <td data-label="همگام سازی">
                            <div class="d-flex gap-1">
                                <button class="btn btn-sm btn-outline-info w-50 sync-btn" data-sku="${variant.sku}" title="ارسال به ووکامرس">
                                    <i class="bi bi-wordpress fs-5"></i>
                                </button>
                                <button class="btn btn-sm btn-outline-primary w-50 telegram-btn" data-sku="${variant.sku}" title="ارسال به تلگرام">
                                    <i class="bi bi-telegram fs-5"></i>
                                </button>
                            </div>
                        </td>
                    </tr>
                `;
            });
            tableBody.innerHTML = html;
        }

        function handleInput() {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(fetchProducts, 500);
        }

        // --- Attach Listeners ---
        if(searchInput) searchInput.addEventListener('input', handleInput);
        if(brandSelect) brandSelect.addEventListener('change', fetchProducts);
        if(parentCatSelect) parentCatSelect.addEventListener('change', () => { populateSubcategories(''); fetchProducts(); });
        if(subCatSelect) subCatSelect.addEventListener('change', fetchProducts);
        if(typeSelect) typeSelect.addEventListener('change', fetchProducts);

        // Negative stock toggle button listener
        const btnShowNegativeStock = document.getElementById('btnShowNegativeStock');
        if (btnShowNegativeStock) {
            btnShowNegativeStock.addEventListener('click', function() {
                negativeStockActive = !negativeStockActive;
                if (negativeStockActive) {
                    btnShowNegativeStock.classList.remove('btn-outline-danger');
                    btnShowNegativeStock.classList.add('btn-danger');
                    if (filterInStock) {
                        filterInStock.checked = false;
                    }
                } else {
                    btnShowNegativeStock.classList.remove('btn-danger');
                    btnShowNegativeStock.classList.add('btn-outline-danger');
                }
                fetchProducts();
            });
        }

        if (wbFilterFixableOnly) {
            wbFilterFixableOnly.addEventListener('change', renderNegativeWorkbench);
        }

        if (negWorkbenchBody) {
            negWorkbenchBody.addEventListener('click', async function(e) {
                const recBtn = e.target.closest('.btn-reconcile-sibling');
                if (recBtn) {
                    const negSku = recBtn.dataset.negSku;
                    const surSku = recBtn.dataset.surSku;
                    const locCode = recBtn.dataset.loc;
                    const prevHtml = recBtn.innerHTML;
                    recBtn.disabled = true;
                    recBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال ثبت سند متوازن...';
                    try {
                        const res = await fetch(`${apiBaseUrl}/oms/inventory_workbench.php?action=reconcile_sibling`, {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-Api-Key': apiKey,
                                ...(currentUserId ? { 'X-User-Id': String(currentUserId) } : {})
                            },
                            body: JSON.stringify({
                                negative_sku: negSku,
                                surplus_sku: surSku,
                                location_code: locCode,
                                qty: 1,
                                actor_id: currentUserId,
                                sync_legacy_inventory: true,
                                note: `اصلاح جایگزینی ثبت‌نشده از صف کار منفی (${recBtn.dataset.surSize} -> ${recBtn.dataset.negSize})`
                            })
                        });
                        const data = await res.json();
                        if (!res.ok || !data.success) {
                            throw new Error(data.message || 'خطا در اصلاح هم‌مدل');
                        }
                        playWorkbenchBeep(true);
                        fetchNegativeWorkbench();
                    } catch (err) {
                        playWorkbenchBeep(false);
                        alert('❌ ' + err.message);
                        recBtn.disabled = false;
                        recBtn.innerHTML = prevHtml;
                    }
                    return;
                }

                const auditBtn = e.target.closest('.btn-open-manual-audit');
                if (auditBtn) {
                    document.getElementById('auditSku').value = auditBtn.dataset.sku;
                    document.getElementById('auditProductLabel').value = `${auditBtn.dataset.name} (${auditBtn.dataset.sku})`;
                    document.getElementById('auditLocationCode').value = auditBtn.dataset.loc || 'W1';
                    document.getElementById('auditDeltaQty').value = auditBtn.dataset.negQty || '1';
                    document.getElementById('auditReason').value = '';
                    document.getElementById('auditManagerPin').value = '';
                    bootstrap.Modal.getOrCreateInstance(document.getElementById('manualAuditModal')).show();
                }
            });
        }

        const manualAuditForm = document.getElementById('manualAuditForm');
        if (manualAuditForm) {
            manualAuditForm.addEventListener('submit', async function(e) {
                e.preventDefault();
                const btn = document.getElementById('btnSubmitManualAudit');
                const prev = btn.innerHTML;
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> در حال ثبت...';
                try {
                    const res = await fetch(`${apiBaseUrl}/oms/inventory_workbench.php?action=manual_adjust`, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-Api-Key': apiKey,
                            ...(currentUserId ? { 'X-User-Id': String(currentUserId) } : {})
                        },
                        body: JSON.stringify({
                            sku: document.getElementById('auditSku').value,
                            location_code: document.getElementById('auditLocationCode').value,
                            delta_qty: parseInt(document.getElementById('auditDeltaQty').value, 10),
                            reason: document.getElementById('auditReason').value.trim(),
                            manager_pin: document.getElementById('auditManagerPin').value,
                            actor_id: currentUserId,
                            sync_legacy_inventory: true
                        })
                    });
                    const data = await res.json();
                    if (!res.ok || !data.success) {
                        throw new Error(data.message || 'خطا در ثبت سند تعدیل');
                    }
                    playWorkbenchBeep(true);
                    bootstrap.Modal.getOrCreateInstance(document.getElementById('manualAuditModal')).hide();
                    fetchNegativeWorkbench();
                } catch (err) {
                    playWorkbenchBeep(false);
                    alert('❌ ' + err.message);
                } finally {
                    btn.disabled = false;
                    btn.innerHTML = prev;
                }
            });
        }

        if (negativeStockActive) {
            fetchNegativeWorkbench();
        }

        // Stock filter toggle
        filterInStock.addEventListener('change', filterAndRender);

        // Print Settings Modal & Trigger
        const btnPrintList = document.getElementById('btnPrintList');
        const printSettingsModalEl = document.getElementById('printSettingsModal');
        const btnConfirmPrint = document.getElementById('btnConfirmPrint');
        const printShowSku = document.getElementById('printShowSku');
        const printShowWarehouse = document.getElementById('printShowWarehouse');
        const printShowQty = document.getElementById('printShowQty');
        
        let printModal = null;
        if (printSettingsModalEl && typeof bootstrap !== 'undefined') {
            printModal = new bootstrap.Modal(printSettingsModalEl);
        }

        if (btnPrintList && printModal) {
            btnPrintList.addEventListener('click', function() {
                // Check if table is empty
                const rows = tableBody.querySelectorAll('tr');
                if (rows.length === 1 && rows[0].querySelector('td[colspan]')) {
                    alert('لیست محصولات خالی است و امکان چاپ وجود ندارد.');
                    return;
                }
                printModal.show();
            });
        }

        if (btnConfirmPrint && printModal) {
            btnConfirmPrint.addEventListener('click', function() {
                printModal.hide();
                executePrint(printShowSku.checked, printShowWarehouse.checked, printShowQty.checked);
            });
        }

        function executePrint(showSku, showWarehouse, showQty) {
            const rows = tableBody.querySelectorAll('tr');
            const items = [];
            rows.forEach(row => {
                if (row.querySelector('td[colspan]')) return;
                
                const skuTd = row.querySelector('td[data-label="SKU"]');
                const nameTd = row.querySelector('td[data-label="نام محصول"]');
                const invTd = row.querySelector('td[data-label="موجودی"]');
                if (!nameTd) return;
                
                const name = nameTd.textContent.trim();
                const sku = skuTd ? skuTd.textContent.trim() : '';
                const inventory = [];
                if (invTd) {
                    const invLines = invTd.querySelectorAll('.d-flex');
                    invLines.forEach(line => {
                        const rawWhName = line.querySelector('small')?.textContent.trim() || '';
                        // Remove "انبار " prefix from warehouse name
                        const whName = rawWhName.replace(/^انبار\s+/, '');
                        const qty = line.querySelector('.badge')?.textContent.trim() || '';
                        if (whName || qty) {
                            inventory.push({ warehouse: whName, quantity: qty });
                        }
                    });
                }
                items.push({ name, sku, inventory });
            });

            // Open new print window
            const printWin = window.open('', '_blank');
            if (!printWin) {
                alert('پاپ‌آپ مسدود شده است. لطفا دسترسی پاپ‌آپ را در مرورگر خود فعال کنید.');
                return;
            }

            // Build HTML
            const dateStr = new Intl.DateTimeFormat('fa-IR', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date());
            
            let itemsHtml = '';
            items.forEach((item, index) => {
                let skuHtml = '';
                if (showSku && item.sku) {
                    skuHtml = `<div class="item-sku">شناسه: ${item.sku}</div>`;
                }

                let invHtml = '';
                if ((showWarehouse || showQty) && item.inventory.length > 0) {
                    invHtml += '<div class="item-inventory">';
                    item.inventory.forEach(inv => {
                        if (showWarehouse && showQty) {
                            invHtml += `<div><span>${inv.warehouse}</span> <span class="qty">${inv.quantity}</span></div>`;
                        } else if (showWarehouse) {
                            invHtml += `<div><span>${inv.warehouse}</span></div>`;
                        } else if (showQty) {
                            invHtml += `<div style="justify-content: flex-end;"><span class="qty">${inv.quantity}</span></div>`;
                        }
                    });
                    invHtml += '</div>';
                }

                itemsHtml += `
                    <div class="item">
                        <div class="item-header">
                            <span class="index">${index + 1}.</span>
                            <span class="name">${item.name}</span>
                        </div>
                        ${skuHtml}
                        ${invHtml}
                    </div>
                `;
            });

            const html = `
                <!DOCTYPE html>
                <html lang="fa" dir="rtl">
                <head>
                    <meta charset="UTF-8">
                    <title>چاپ لیست محصولات</title>
                    <style>
                        @page {
                            size: 57mm auto;
                            margin: 0;
                        }
                        html, body {
                            width: 57mm;
                            margin: 0;
                            padding: 0;
                        }
                        body {
                            padding: 2mm;
                            font-family: 'Tahoma', sans-serif;
                            font-size: 11px;
                            line-height: 1.4;
                            color: #000;
                            background: #fff;
                            direction: rtl;
                            text-align: right;
                            box-sizing: border-box;
                        }
                        .header {
                            text-align: center;
                            margin-bottom: 3mm;
                            border-bottom: 1px dashed #000;
                            padding-bottom: 2mm;
                        }
                        .header h1 {
                            font-size: 13px;
                            margin: 0 0 1mm 0;
                            font-weight: bold;
                        }
                        .header .date {
                            font-size: 9px;
                            color: #444;
                        }
                        .item {
                            margin-bottom: 2.5mm;
                            border-bottom: 0.5px dotted #ccc;
                            padding-bottom: 2mm;
                            page-break-inside: avoid;
                        }
                        .item:last-child {
                            border-bottom: none;
                        }
                        .item-header {
                            display: flex;
                            align-items: flex-start;
                            font-weight: bold;
                        }
                        .index {
                            margin-left: 1.5mm;
                            flex-shrink: 0;
                        }
                        .name {
                            word-wrap: break-word;
                            word-break: break-word;
                            white-space: normal;
                        }
                        .item-sku {
                            font-size: 9.5px;
                            color: #555;
                            margin-right: 4.5mm;
                            margin-top: 0.5mm;
                        }
                        .item-inventory {
                            margin-top: 1mm;
                            margin-right: 4.5mm;
                            font-size: 9.5px;
                            color: #333;
                            display: flex;
                            flex-direction: column;
                            gap: 0.5mm;
                        }
                        .item-inventory div {
                            display: flex;
                            justify-content: space-between;
                            border-bottom: 0.5px dashed #f0f0f0;
                            padding-bottom: 0.5mm;
                        }
                        .item-inventory div:last-child {
                            border-bottom: none;
                        }
                        .qty {
                            font-weight: bold;
                        }
                        .footer {
                            text-align: center;
                            margin-top: 4mm;
                            border-top: 1px dashed #000;
                            padding-top: 2mm;
                            font-size: 9px;
                        }
                    </style>
                </head>
                <body>
                    <div class="header">
                        <h1>لیست کالاها (پاچین)</h1>
                        <div class="date">${dateStr}</div>
                    </div>
                    <div class="content">
                        ${itemsHtml}
                    </div>
                    <div class="footer">
                        تعداد کل اقلام: ${items.length}
                    </div>
                    <script>
                        window.onload = function() {
                            window.print();
                            setTimeout(function() { window.close(); }, 500);
                        };
                    <\/script>
                </body>
                </html>
            `;

            printWin.document.write(html);
            printWin.document.close();
        }

        // Size badge clicks
        sizeBadgesWrapper.addEventListener('change', function(e) {
            if (e.target.classList.contains('size-badge-check')) {
                if (e.target.checked) {
                    selectedSizes.add(e.target.value);
                } else {
                    selectedSizes.delete(e.target.value);
                }
                updateSizeBadgeStyles();
                filterAndRender();
            }
        });

        // Select All / None sizes
        checkAllSizesBtn.addEventListener('click', function() {
            sizeBadgesWrapper.querySelectorAll('.size-badge-check').forEach(cb => {
                cb.checked = true;
                selectedSizes.add(cb.value);
            });
            updateSizeBadgeStyles();
            filterAndRender();
        });
        uncheckAllSizesBtn.addEventListener('click', function() {
            sizeBadgesWrapper.querySelectorAll('.size-badge-check').forEach(cb => {
                cb.checked = false;
            });
            selectedSizes.clear();
            updateSizeBadgeStyles();
            filterAndRender();
        });
        
        // Prevent form submission (Enter key) from reloading page
        const form = document.querySelector('form[action="products.php"]');
        if(form) {
            form.onsubmit = (e) => {
                e.preventDefault();
                fetchProducts();
            };
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initProductsPage);
    } else {
        initProductsPage();
    }
})();
</script>

<?php require_once 'includes/footer.php'; ?>