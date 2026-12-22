<?php
/**
 * ===================================================================
 *  variant_form.php - فرم ایجاد و ویرایش محصول
 * ===================================================================
 */

$page_title = "فرم محصول (SKU)";
require_once 'includes/header.php';
require_once 'config.php';
require_once 'api_client.php';

$errors = [];
$action = $_GET['action'] ?? 'create';
$variant_sku = $_GET['sku'] ?? null;

// ساختار پیش‌فرض
$variant = [
    'sku' => '', 'ItemCode' => '', 'product_id' => '', 'size' => '', 
    'full_name' => '', 'accounting_name' => '', 'purchase_price' => '0', 'base_selling_price' => '0', 'wholesale_selling_price' => '0', 
    'sales_type' => 'RETAIL', 'pack_size' => '1',
    'brand_id' => '', 'brand_name' => '', 'model_id' => '', 'model_name' => '', 
    'category_id' => '', 
    'color_id' => '', 'color_name' => '', 'color_ids' => [], 'tag_ids' => [],
    'default_accounting_warehouse_id' => '', 'default_accounting_warehouse_name' => '',
    'secondary_accounting_warehouse_id' => '', 'secondary_accounting_warehouse_name' => '',
    'gender' => '', 'age_group' => '', 'description' => '', 'custom_specs' => ''
];

// مقداردهی اولیه آرایه‌ها
$brands = [];
$colors = [];
$all_tags = [];
$accounting_warehouses = [];
$categories = [];
$edit_parent_variants = [];
$edit_variant_index = [];
$edit_category_root_id = null;
$edit_category_root_name = '';
$edit_allowed_categories = [];
$edit_parent_tag_ids = [];

try {
    // --- دریافت داده‌ها ---
    $brands = api_get('/brands.php') ?? [];
    // بارگذاری ساختار درختی دسته‌بندی‌ها (والد+فرزند) برای انتخاب پلکانی
    $categories_tree = api_get('/categories.php', ['tree' => '1']) ?? [];
    $colors_data = api_get('/colors.php', ['limit' => 500]);
    $colors = $colors_data['data'] ?? [];
    $all_tags = api_get('/tags.php') ?? [];
    // Fetch ALL warehouses, not just linked ones, per user requirement
    $accounting_warehouses = api_get('/warehouses.php') ?? [];

    // --- حالت ویرایش ---
    if ($action === 'edit' && $variant_sku) {
        $page_title = "ویرایش محصول: " . htmlspecialchars($variant_sku);
        $variant_result = api_get('/variants.php', ['sku' => $variant_sku]);
        
        if (!empty($variant_result)) {
            $variant_data = $variant_result[0];
            $variant = array_merge($variant, $variant_data);

            // Direct Edit links open on the exact Variant, not on Parent Mode.
            // The page title is updated again by JavaScript when the user switches scope.
            $variantTitleParts = array_filter([
                (string)($variant['brand_name'] ?? ''),
                (string)($variant['model_name'] ?? ''),
                (string)($variant['color_name'] ?? ''),
                (string)($variant['size'] ?? '')
            ]);
            if (!empty($variantTitleParts)) {
                $page_title = "ویرایش محصول: " . implode(' ', $variantTitleParts);
            } else {
                $page_title = "ویرایش محصول: " . $variant_sku;
            }

            $variant['color_ids'] = isset($variant['color_id']) ? [$variant['color_id']] : [];

            // Parent tags are preferred. Fall back to legacy Variant tags so existing data is not hidden.
            $parent_product_id = (int)($variant['product_id'] ?? 0);
            $parent_tags = [];
            if ($parent_product_id > 0) {
                try {
                    $parent_tags = api_get('/taggables.php', [
                        'taggable_type' => 'product',
                        'taggable_id' => (string)$parent_product_id
                    ]);
                } catch (Exception $tagEx) {
                    $parent_tags = [];
                }
            }

            if (is_array($parent_tags) && !empty($parent_tags)) {
                $variant['tag_ids'] = array_column($parent_tags, 'id');
                $edit_parent_tag_ids = array_map('strval', $variant['tag_ids']);
            } else {
                $current_tags = api_get('/taggables.php', [
                    'taggable_type' => 'variant',
                    'taggable_id' => $variant['sku']
                ]);
                if (is_array($current_tags)) {
                    $variant['tag_ids'] = array_column($current_tags, 'id');
                    $edit_parent_tag_ids = array_map('strval', $variant['tag_ids']);
                }
            }

            // Load all Variants of this exact Parent Product. This is the source for the
            // Color + Size selector and prevents mixing another Parent with the same Model.
            if ($parent_product_id > 0) {
                $edit_parent_variants = api_get('/variants.php', [
                    'product_id' => $parent_product_id,
                    'limit' => 5000
                ]) ?? [];

                if (isset($edit_parent_variants['data']) && is_array($edit_parent_variants['data'])) {
                    $edit_parent_variants = $edit_parent_variants['data'];
                }

                if (is_array($edit_parent_variants)) {
                    foreach ($edit_parent_variants as $pv) {
                        if (!is_array($pv) || empty($pv['sku'])) {
                            continue;
                        }
                        $edit_variant_index[] = [
                            'sku' => (string)$pv['sku'],
                            'color_id' => (string)($pv['color_id'] ?? ''),
                            'color_name' => (string)($pv['color_name'] ?? ''),
                            'size' => (string)($pv['size'] ?? '')
                        ];
                    }
                }
            }

            // Find the root category of the current Parent and flatten its whole subtree.
            $find_root_node = function(array $nodes, int $targetId) use (&$find_root_node) {
                foreach ($nodes as $node) {
                    $nodeId = (int)($node['id'] ?? 0);
                    if ($nodeId === $targetId) {
                        return $node;
                    }
                    if (!empty($node['children'])) {
                        $found = $find_root_node($node['children'], $targetId);
                        if ($found !== null) {
                            return ['_found_root' => true, '_root_node' => $node, '_target_node' => $found];
                        }
                    }
                }
                return null;
            };

            $rootSearch = $find_root_node($categories_tree, (int)($variant['category_id'] ?? 0));
            if (is_array($rootSearch)) {
                if (isset($rootSearch['_found_root'])) {
                    $rootNode = $rootSearch['_root_node'];
                } else {
                    $rootNode = $rootSearch;
                }
                $edit_category_root_id = (int)($rootNode['id'] ?? 0);
                $edit_category_root_name = (string)($rootNode['name'] ?? '');

                $flatten = function(array $nodes, array $path = []) use (&$flatten, &$edit_allowed_categories) {
                    foreach ($nodes as $node) {
                        $nodeId = (int)($node['id'] ?? 0);
                        if ($nodeId <= 0) continue;
                        $nodePath = array_merge($path, [(string)($node['name'] ?? '')]);
                        $edit_allowed_categories[] = [
                            'id' => $nodeId,
                            'name' => (string)($node['name'] ?? ''),
                            'path' => implode(' ← ', array_filter($nodePath))
                        ];
                        if (!empty($node['children'])) {
                            $flatten($node['children'], $nodePath);
                        }
                    }
                };
                $flatten([$rootNode]);
            }

        } else {
            throw new Exception("محصولی با SKU مورد نظر یافت نشد.");
        }
        echo '<style>#product_mode_wrapper { display: none; }</style>';
    } else {
        $page_title = "افزودن محصول جدید";
    }

} catch (Exception $e) {
    $errors[] = "خطا در ارتباط با سرور: " . $e->getMessage();
}

// نمایش پیام‌های نشست
if (isset($_SESSION['message'])) {
    echo '<div class="alert alert-' . ($_SESSION['message_type'] ?? 'info') . ' alert-dismissible fade show" role="alert">';
    echo htmlspecialchars($_SESSION['message']);
    echo '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>';
    unset($_SESSION['message']);
    unset($_SESSION['message_type']);
}
// Prepare unique Color/Size choices for Edit mode from the exact Parent's variants.
$edit_colors = [];
$edit_sizes = [];
if ($action === 'edit' && !empty($edit_variant_index)) {
    foreach ($edit_variant_index as $pv) {
        if ($pv['color_id'] !== '') {
            $edit_colors[$pv['color_id']] = $pv['color_name'] !== '' ? $pv['color_name'] : $pv['color_id'];
        }
        if ($pv['size'] !== '') {
            $edit_sizes[$pv['size']] = $pv['size'];
        }
    }
    uksort($edit_colors, 'strnatcmp');
    $edit_sizes = array_values($edit_sizes);
    natsort($edit_sizes);
}
?>

<style>
    .selector-button{text-align:right!important;justify-content:space-between;display:flex!important;align-items:center; width: 100%;}
    .item-swatch-wrapper{display:inline-block;transition:opacity .3s ease,transform .2s ease}
    .item-swatch{margin:4px;border-radius:20px;font-size:.9rem;transition:all .2s ease-in-out;border-width:1px}
    .item-swatch-wrapper.hidden{display: none !important;}
    .item-swatch-wrapper.hidden-by-category { display: none !important; }
    .btn-check:checked+.item-swatch{background-color:#0d6efd;color:#fff;border-color:#0d6efd;transform:scale(1.05);box-shadow:0 4px 12px rgba(13,110,253,.3)}
    .modal-header .form-control{flex-grow:1}
    .mode-card { transition: all 0.2s; border-width: 2px; cursor: pointer; }
    .btn-check:checked + .mode-card { background-color: #e7f1ff; border-color: #0d6efd; color: #0d6efd; }
    .btn-check:checked + .mode-card.mode-var { background-color: #e6fffa; border-color: #198754; color: #198754; }

    /* Modern enhancements */
    .color-used-badge {
        font-size: 0.68rem;
        background: #ffc107;
        color: #000;
        border-radius: 8px;
        padding: 1px 6px;
        margin-right: 4px;
        font-weight: bold;
    }
    .status-badge {
        font-size: 0.75rem;
        border-radius: 12px;
        padding: 3px 8px;
        transition: all 0.2s ease;
    }
    .price-toman-preview {
        font-size: 0.78rem;
        font-weight: bold;
        min-height: 18px;
    }
    .tag-chip {
        display: inline-block;
        background-color: #e9ecef;
        color: #495057;
        padding: 3px 10px;
        border-radius: 15px;
        font-size: 0.8rem;
        margin: 2px;
        border: 1px solid #ced4da;
    }
    .tag-chip.active {
        background-color: #cfe2ff;
        color: #084298;
        border-color: #b6d4fe;
    }
    .form-progress-box {
        background: #f8f9fa;
        border: 1px solid #e9ecef;
        border-radius: 10px;
        padding: 10px 15px;
    }
</style>

<div class="container-fluid py-3">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h1 id="page_title" class="h3 mb-0"><?php echo htmlspecialchars($page_title); ?></h1>
        <div id="draft_container" class="d-flex align-items-center gap-2">
            <button type="button" id="btn_restore_draft" class="btn btn-sm btn-outline-primary shadow-sm d-none">
                <i class="bi bi-arrow-clockwise"></i> بازیابی از پیش‌نویس
            </button>
            <button type="button" id="btn_clear_draft" class="btn btn-sm btn-outline-danger shadow-sm d-none" title="حذف پیش‌نویس ذخیره‌شده">
                <i class="bi bi-trash"></i>
            </button>
            <div id="draft_indicator" class="badge bg-light text-muted border px-2 py-2" style="font-size: 0.8rem;">
                <i class="bi bi-cloud-check"></i> وضعیت: آماده
            </div>
        </div>
    </div>

    <!-- بنر اطلاع‌رسانی وجود پیش‌نویس -->
    <div id="draft_alert_banner" class="alert alert-warning alert-dismissible fade show shadow-sm d-none mb-3" role="alert">
        <div class="d-flex align-items-center justify-content-between">
            <div class="d-flex align-items-center gap-2">
                <i class="bi bi-info-circle-fill fs-5 text-warning"></i>
                <div>
                    <strong>پیش‌نویس ذخیره‌شده یافت شد!</strong>
                    <span class="d-block small text-muted" id="draft_alert_details">اطلاعات یک محصول ثبت‌نشده قبلی در مرورگر شما موجود است.</span>
                </div>
            </div>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-sm btn-success" id="btn_banner_restore">
                    <i class="bi bi-arrow-clockwise me-1"></i> بازیابی اطلاعات
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="btn_banner_discard">
                    نادیده گرفتن
                </button>
            </div>
        </div>
    </div>

    <!-- Progress Bar -->
    <div class="form-progress-box mb-4 shadow-sm">
        <div class="d-flex justify-content-between align-items-center mb-1">
            <span class="small fw-bold text-secondary"><i class="bi bi-list-check me-1"></i> روند تکمیل اطلاعات محصول</span>
            <span class="small fw-bold text-primary" id="progress_percentage_text">0% (0 از 6 مورد اصلی)</span>
        </div>
        <div class="progress" style="height: 7px;">
            <div id="form_progress_bar" class="progress-bar bg-success progress-bar-striped progress-bar-animated" role="progressbar" style="width: 0%;" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"></div>
        </div>
    </div>

    <!-- بنر اعلان کپی خودکار اطلاعات از والد -->
    <div id="parent_autofill_alert" class="alert alert-info alert-dismissible fade show shadow-sm d-none mb-4" role="alert">
        <div class="d-flex align-items-center">
            <i class="bi bi-stars fs-4 me-2 text-warning"></i>
            <div>
                <strong class="d-block text-primary" id="parent_autofill_title">اطلاعات والد اعمال شد!</strong>
                <small id="parent_autofill_desc">آخرین قیمت خرید، تگ‌ها و تنظیمات این مدل به صورت هوشمند پر شد تا نیاز به ثبت دوباره نباشد.</small>
            </div>
            <button type="button" class="btn btn-sm btn-outline-secondary ms-auto" id="btn_reset_autofill">پاک‌سازی مقادیر</button>
        </div>
    </div>

    <?php
    if (!empty($errors)) {
        echo '<div class="alert alert-danger"><strong><i class="bi bi-exclamation-triangle-fill"></i> بروز خطا:</strong><ul>';
        foreach ($errors as $error) {
            echo '<li>' . htmlspecialchars($error) . '</li>';
        }
        echo '</ul></div>';
    }
    ?>

    <!-- انتخاب حالت محصول -->
    <div id="product_mode_wrapper" class="card mb-4 border-0 shadow-sm">
        <div class="card-header bg-transparent border-bottom-0 pt-3">
            <h5 class="mb-0 text-muted"><i class="bi bi-sliders me-2"></i>انتخاب نوع محصول</h5>
        </div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-6 order-md-2">
                    <input type="radio" class="btn-check" name="product_mode" id="mode_simple" value="simple" autocomplete="off">
                    <label class="btn btn-outline-secondary w-100 p-3 d-flex align-items-center justify-content-center gap-3 mode-card" for="mode_simple">
                        <i class="bi bi-box-seam fs-1"></i>
                        <div class="text-end">
                            <div class="fw-bold fs-5">محصول ساده</div>
                            <small class="opacity-75">یک محصول تکی با رنگ و سایز مشخص</small>
                        </div>
                    </label>
                </div>
                <div class="col-md-6 order-md-1">
                    <input type="radio" class="btn-check" name="product_mode" id="mode_variable" value="variable" autocomplete="off" checked>
                    <label class="btn btn-outline-secondary w-100 p-3 d-flex align-items-center justify-content-center gap-3 mode-card mode-var" for="mode_variable">
                        <i class="bi bi-collection fs-1"></i>
                        <div class="text-end">
                            <div class="fw-bold fs-5">محصول متغیر</div>
                            <small class="opacity-75">تولید انبوه (ترکیب رنگ‌ها و سایزها)</small>
                        </div>
                    </label>
                </div>
            </div>

            <div id="variable_options_container" class="mt-3 p-3 bg-light border rounded animate__animated animate__fadeIn">
                 <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" name="is_truly_variable" id="is_truly_variable" value="1" checked>
                    <label class="form-check-label fw-bold text-success" for="is_truly_variable">
                        ثبت سیستمی به عنوان "محصول متغیر" (Parent Product)
                    </label>
                    <small class="form-text text-muted d-block mt-1">
                        با فعال کردن این گزینه، سیستم یک شناسه گروهی برای این مدل ایجاد کرده و محصولات بعدی را به آن متصل می‌کند.
                    </small>
                </div>
            </div>
        </div>
    </div>

    <div class="card shadow-sm">
        <div class="card-body">
            <form id="variant_form" action="variant_action_legacy.php" method="POST">
                <input type="hidden" name="action" value="<?php echo $action; ?>">
                <input type="hidden" name="sku" value="<?php echo htmlspecialchars($variant['sku']); ?>">
                <input type="hidden" id="parent_product_id" name="parent_product_id" value="<?php echo htmlspecialchars($variant['product_id'] ?? ''); ?>">
                <input type="hidden" id="edit_scope" name="edit_scope" value="parent">
                <input type="hidden" id="brand_id" name="brand_id" value="<?php echo htmlspecialchars($variant['brand_id']); ?>">
                <input type="hidden" id="model_id" name="model_id" value="<?php echo htmlspecialchars($variant['model_id']); ?>">
                <input type="hidden" id="category_id" name="category_id" value="<?php echo htmlspecialchars($variant['category_id']); ?>">
                <input type="hidden" id="color_id" name="color_id" value="<?php echo htmlspecialchars($variant['color_id']); ?>">

                <div class="row">
                    <!-- ستون راست: مشخصات پایه -->
                    <div class="col-md-6 border-end">
                        <h5 class="text-primary mb-3 border-bottom pb-2">اطلاعات پایه</h5>
                        
<?php if ($action === 'edit'): ?>
                        <!-- Edit Category: only the current root and its descendants are allowed. -->
                        <div class="mb-3" id="edit_category_selector_wrapper">
                            <label class="form-label small fw-bold">
                                <i class="bi bi-diagram-3 me-1 text-primary"></i>دسته‌بندی
                            </label>
                            <div class="alert alert-light border py-2 px-3 small mb-2">
                                دسته اصلی فعلی:
                                <strong class="text-primary"><?php echo htmlspecialchars($edit_category_root_name); ?></strong>
                                <span class="text-muted"> — فقط دسته‌های همین شاخه قابل انتخاب هستند.</span>
                            </div>
                            <div class="d-flex flex-wrap gap-2" id="edit_category_options">
                                <?php foreach ($edit_allowed_categories as $cat): ?>
                                    <input type="radio"
                                           class="btn-check edit-category-radio"
                                           name="edit_category_option"
                                           id="edit_cat_<?php echo (int)$cat['id']; ?>"
                                           value="<?php echo (int)$cat['id']; ?>"
                                           data-root-id="<?php echo (int)$edit_category_root_id; ?>"
                                           autocomplete="off"
                                           <?php echo ((int)$variant['category_id'] === (int)$cat['id']) ? 'checked' : ''; ?>>
                                    <label class="btn btn-outline-primary btn-sm" for="edit_cat_<?php echo (int)$cat['id']; ?>">
                                        <?php echo htmlspecialchars($cat['path']); ?>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                            <div class="mt-2 small text-muted">
                                <i class="bi bi-lock-fill me-1"></i>در حالت انتخاب یک متغیر، این بخش فقط نمایش داده می‌شود و امکان تغییر ندارد.
                            </div>
                        </div>
<?php endif; ?>

                        <!-- 1. دسته‌بندی - انتخاب پلکانی (Cascading) -->
                        <div class="mb-3" id="category_selector_wrapper"<?php echo $action === 'edit' ? ' style="display:none;"' : ''; ?>>
                            <label class="form-label small fw-bold">
                                <i class="bi bi-diagram-3 me-1 text-primary"></i>دسته‌بندی
                            </label>

                            <?php
                            // آماده‌سازی داده‌های درختی دسته‌بندی برای انتقال به جاوا اسکریپت
                            $cat_json = json_encode($categories_tree, JSON_UNESCAPED_UNICODE);
                            // یافتن دسته انتخاب‌شده (در حالت ویرایش)
                            $selected_cat_id = $variant['category_id'] ?? '';
                            $selected_parent_id = null;
                            // تعیین والد دسته انتخاب‌شده برای پیش‌نمایش پلکانی
                            foreach ($categories_tree as $root) {
                                if ($root['id'] == $selected_cat_id) {
                                    // دسته انتخاب‌شده، خودش یک Root است
                                    $selected_parent_id = null;
                                    break;
                                }
                                if (!empty($root['children'])) {
                                    foreach ($root['children'] as $child) {
                                        if ($child['id'] == $selected_cat_id) {
                                            $selected_parent_id = $root['id'];
                                            break 2;
                                        }
                                    }
                                }
                            }
                            ?>

                            <!-- مرحله ۱: انتخاب دسته اصلی -->
                            <div class="mb-2">
                                <small class="text-muted d-block mb-1">مرحله ۱: دسته اصلی</small>
                                <div class="d-flex flex-wrap gap-2" id="cat_level1_container">
                                    <?php if (!empty($categories_tree)): ?>
                                        <?php foreach ($categories_tree as $root): ?>
                                            <?php
                                            // در حالت ویرایش، والد دسته فعلی را انتخاب‌شده نشان می‌دهیم
                                            $lvl1_checked = '';
                                            if ($selected_parent_id !== null && $root['id'] == $selected_parent_id) {
                                                $lvl1_checked = 'checked';
                                            } elseif ($selected_parent_id === null && $root['id'] == $selected_cat_id) {
                                                $lvl1_checked = 'checked';
                                            }
                                            $has_children = !empty($root['children']);
                                            ?>
                                            <input type="radio" class="btn-check cat-lvl1-radio"
                                                   name="cat_level1_radio"
                                                   id="catL1_<?= $root['id'] ?>"
                                                   value="<?= $root['id'] ?>"
                                                   autocomplete="off"
                                                   data-has-children="<?= $has_children ? '1' : '0' ?>"
                                                   <?= $lvl1_checked ?>>
                                            <label class="btn btn-outline-secondary btn-sm" for="catL1_<?= $root['id'] ?>">
                                                <?= htmlspecialchars($root['name']) ?>
                                                <?php if ($has_children): ?>
                                                    <i class="bi bi-chevron-left ms-1 small opacity-50"></i>
                                                <?php endif; ?>
                                            </label>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <div class="text-muted small">دسته‌بندی یافت نشد.</div>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <!-- مرحله ۲: انتخاب زیرمجموعه (فقط اگر دسته انتخاب‌شده فرزند داشته باشد) -->
                            <div id="cat_level2_wrapper" class="<?= ($selected_parent_id !== null) ? '' : 'd-none' ?> mb-2 p-2 border rounded bg-light animate__animated animate__fadeIn">
                                <small class="text-muted d-block mb-1">
                                    <i class="bi bi-arrow-return-left me-1"></i>مرحله ۲: زیرمجموعه
                                    <span id="cat_level2_parent_name" class="fw-bold text-primary ms-1"></span>
                                </small>
                                <div class="d-flex flex-wrap gap-2" id="cat_level2_container">
                                    <!-- زیرمجموعه‌ها به صورت پویا توسط JS پر می‌شوند -->
                                </div>
                            </div>

                            <!-- خلاصه انتخاب نهایی -->
                            <div id="cat_selection_summary" class="<?= $selected_cat_id ? '' : 'd-none' ?> mt-1">
                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle px-2 py-1">
                                    <i class="bi bi-check-circle-fill me-1"></i>
                                    <span id="cat_selection_label">
                                        <?php
                                        // پیش‌نمایش انتخاب در حالت ویرایش
                                        if ($selected_cat_id) {
                                            $label_parts = [];
                                            foreach ($categories_tree as $root) {
                                                if ($root['id'] == $selected_cat_id) {
                                                    $label_parts[] = $root['name'];
                                                    break;
                                                }
                                                if (!empty($root['children'])) {
                                                    foreach ($root['children'] as $child) {
                                                        if ($child['id'] == $selected_cat_id) {
                                                            $label_parts[] = $root['name'];
                                                            $label_parts[] = $child['name'];
                                                            break 2;
                                                        }
                                                    }
                                                }
                                            }
                                            echo htmlspecialchars(implode(' ← ', $label_parts));
                                        }
                                        ?>
                                    </span>
                                </span>
                            </div>
                        </div>
                        <!-- داده‌های درختی دسته‌بندی برای JavaScript -->
                        <script>
                            window._categoriesTree = <?= $cat_json ?>;
                            window._selectedCatId   = <?= json_encode((int)($variant['category_id'] ?? 0)) ?>;
                        </script>


                        <!-- 2. برند -->
                        <div class="mb-3">
                            <label class="form-label small fw-bold">برند</label>
                            <button type="button" id="brand_selector_button" class="btn btn-outline-primary selector-button" data-bs-toggle="modal" data-bs-target="#brandSelectorModal" <?php echo $action === 'edit' ? 'disabled' : ''; ?>>
                                <span id="brand_selector_text">انتخاب برند...</span>
                                <div class="d-flex align-items-center gap-1">
                                    <span id="brand_status_badge" class="badge bg-secondary status-badge">انتخاب نشده</span>
                                    <i class="bi bi-chevron-down"></i>
                                </div>
                            </button>
                        </div>

                        <!-- 3. مدل -->
                        <div class="mb-3">
                            <label class="form-label small fw-bold">مدل</label>
                            <button type="button" id="model_selector_button" class="btn btn-outline-primary selector-button" data-bs-toggle="modal" data-bs-target="#modelSelectorModal" disabled>
                                <span id="model_selector_text">ابتدا برند را انتخاب کنید</span>
                                <div class="d-flex align-items-center gap-1">
                                    <span id="model_status_badge" class="badge bg-secondary status-badge">انتخاب نشده</span>
                                    <i class="bi bi-chevron-down"></i>
                                </div>
                            </button>
                        </div>

<?php if ($action === 'edit'): ?>
                        <!-- Edit scope selector: All Colors + All Sizes = Parent Mode; both specific = Variant Mode. -->
                        <div id="edit_variant_selector" class="mb-3 p-3 border rounded bg-light">
                            <div class="alert alert-info py-2 px-3 small mb-3">
                                <strong><i class="bi bi-info-circle me-1"></i>راهنمای ویرایش</strong>
                                <div id="edit_scope_help" class="mt-1">
                                    «همه رنگ‌ها» و «همه سایزها» یعنی ویرایش محصول اصلی. برای ویرایش یک متغیر، <strong>رنگ و سایز را همزمان</strong> انتخاب کنید.
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label small fw-bold">رنگ</label>
                                <div class="d-flex flex-wrap gap-2" id="edit_color_options">
                                    <input type="radio" class="btn-check edit-color-radio" name="edit_color_selector" id="edit_color_all" value="__all__" autocomplete="off"<?php echo empty($variant['color_id']) ? ' checked' : ''; ?>>
                                    <label class="btn btn-outline-secondary btn-sm" for="edit_color_all">همه رنگ‌ها</label>
                                    <?php foreach ($edit_colors as $colorId => $colorName): ?>
                                        <input type="radio" class="btn-check edit-color-radio" name="edit_color_selector" id="edit_color_<?php echo htmlspecialchars($colorId); ?>" value="<?php echo htmlspecialchars($colorId); ?>" autocomplete="off"<?php echo (string)$variant['color_id'] === (string)$colorId ? ' checked' : ''; ?>>
                                        <label class="btn btn-outline-secondary btn-sm" for="edit_color_<?php echo htmlspecialchars($colorId); ?>">
                                            <?php echo htmlspecialchars($colorName); ?>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <div class="mb-2">
                                <label class="form-label small fw-bold">سایز</label>
                                <div class="d-flex flex-wrap gap-2" id="edit_size_options">
                                    <input type="radio" class="btn-check edit-size-radio" name="edit_size_selector" id="edit_size_all" value="__all__" autocomplete="off"<?php echo empty($variant['size']) ? ' checked' : ''; ?>>
                                    <label class="btn btn-outline-secondary btn-sm" for="edit_size_all">همه سایزها</label>
                                    <?php foreach ($edit_sizes as $size): ?>
                                        <input type="radio" class="btn-check edit-size-radio" name="edit_size_selector" id="edit_size_<?php echo htmlspecialchars(preg_replace('/[^a-zA-Z0-9_-]+/u','_', $size)); ?>" value="<?php echo htmlspecialchars($size); ?>" autocomplete="off"<?php echo (string)$variant['size'] === (string)$size ? ' checked' : ''; ?>>
                                        <label class="btn btn-outline-secondary btn-sm" for="edit_size_<?php echo htmlspecialchars(preg_replace('/[^a-zA-Z0-9_-]+/u','_', $size)); ?>">
                                            <?php echo htmlspecialchars($size); ?>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <div id="edit_variant_status" class="small mt-3 p-2 rounded border bg-white">
                                <i class="bi bi-pencil-square me-1 text-primary"></i>
                                <strong>ویرایش محصول اصلی</strong>
                                <span class="text-muted">— تمام سایزها و رنگ‌ها در سطح انتخاب باقی مانده‌اند.</span>
                            </div>
                        </div>
<?php else: ?>
                        <!-- 4. رنگ (ساده / متغیر) -->
                        <div id="simple_mode_controls">
                            <div class="mb-3">
                                <label class="form-label small fw-bold">رنگ</label>
                                <button type="button" id="color_selector_button_simple" class="btn btn-outline-primary selector-button" data-bs-toggle="modal" data-bs-target="#colorSelectorModal">
                                    <span id="color_selector_text_simple">انتخاب رنگ...</span>
                                    <div class="d-flex align-items-center gap-1">
                                        <span id="color_status_badge" class="badge bg-secondary status-badge">انتخاب نشده</span>
                                        <i class="bi bi-palette"></i>
                                    </div>
                                </button>
                            </div>
                            <!-- 5. سایز (ساده) -->
                            <div class="mb-3" id="size_section_simple">
                                <label for="size" id="lbl_size_simple" class="form-label small fw-bold">سایز</label>
                                <input type="text" class="form-control" id="size" name="size" placeholder="مثلا: 41" value="<?php echo htmlspecialchars($variant['size']); ?>">
                                <div id="size_presets_simple" class="mt-1 d-flex flex-wrap gap-1 align-items-center"></div>
                                <div id="parent_sizes_simple_hint" class="mt-1 d-flex flex-wrap gap-1 align-items-center"></div>
                            </div>
                        </div>

                        <div id="variable_mode_controls">
                            <div class="mb-3">
                                <label class="form-label small fw-bold">رنگ‌ها (چند انتخاب)</label>
                                <button type="button" class="btn btn-outline-primary selector-button" data-bs-toggle="modal" data-bs-target="#colorSelectorModal">
                                    <span id="color_selector_button_text_multi">انتخاب رنگ‌ها...</span>
                                    <div class="d-flex align-items-center gap-1">
                                        <span id="color_multi_status_badge" class="badge bg-secondary status-badge">0 رنگ</span>
                                        <i class="bi bi-palette"></i>
                                    </div>
                                </button>
                            </div>
                            <!-- 5. سایز (متغیر) -->
                            <div class="mb-3" id="size_section_variable">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <label for="sizes" id="lbl_size_variable" class="form-label small fw-bold mb-0">
                                        <i class="bi bi-rulers me-1 text-primary"></i>سایزها (جداشده با ستاره * ، نقطه . ، کاما یا فاصله)
                                    </label>
                                    <span id="sizes_count_badge" class="badge bg-success-subtle text-success border border-success-subtle d-none">0 سایز</span>
                                </div>
                                <input type="text" class="form-control" id="sizes" name="sizes" placeholder="مثلا: 40*41*42 یا 40.41.42 یا 40,41,42 یا 40 41 42" autocomplete="off">
                                <div id="size_presets_variable" class="mt-1 d-flex flex-wrap gap-1 align-items-center"></div>
                                <div id="sizes_live_preview" class="mt-1 d-flex flex-wrap gap-1 align-items-center"></div>
                                <div id="parent_sizes_multi_hint" class="mt-1 d-flex flex-wrap gap-1 align-items-center"></div>
                                <small id="size_optional_hint" class="text-muted d-block mt-1" style="font-size: 0.76rem;">
                                    <i class="bi bi-info-circle me-1"></i>برای راحتی در تایپ، می‌توانید از کلیدهای <b>ستاره (*)</b> یا <b>نقطه (.)</b> یا <b>کاما</b> و <b>فاصله</b> استفاده کنید.
                                </small>
                            </div>
                        </div>
                        <div id="size_auto_os_notice" class="d-none alert alert-light border py-2 px-3 small mb-3">
                            <i class="bi bi-check-circle text-success me-1"></i>این دسته‌بندی تک‌سایز است — شناسه سایز (OS) به صورت خودکار ثبت می‌شود.
                        </div>


<?php endif; ?>

                        <!-- 6. جنسیت و رده سنی -->
                        <div class="row mb-3">
                            <div class="col-6" id="gender_section_wrapper">
                                <label class="form-label small fw-bold">جنسیت</label>
                                <div class="btn-group w-100 flex-wrap" role="group" id="gender_options_container">
                                    <?php
                                    $gender_options = ['آقایان', 'بانوان', 'اسپورت'];
                                    $current_gender_raw = (string)($variant['gender'] ?? '');
                                    $current_genders = array_values(array_filter(array_map('trim', preg_split('/[,،]+/u', $current_gender_raw) ?: [])));
                                    foreach ($gender_options as $index => $opt) {
                                        $id = 'gender_' . $index;
                                        $checked = in_array($opt, $current_genders, true) ? 'checked' : '';
                                        echo "<input type=\"radio\" class=\"btn-check\" name=\"gender\" id=\"$id\" value=\"$opt\" autocomplete=\"off\" $checked>";
                                        echo "<label class=\"btn btn-outline-secondary btn-sm\" for=\"$id\">$opt</label>";
                                    }
                                    ?>
                                </div>
                            </div>
                            <div class="col-6" id="age_group_section_wrapper">
                                <label class="form-label small fw-bold">رده سنی</label>
                                <div class="btn-group w-100 flex-wrap" role="group" id="age_group_options_container">
                                    <?php
                                    $age_options = ['بزرگسال', 'نوجوان', 'بچه گانه', 'نوپا'];
                                    $current_age_raw = (string)($variant['age_group'] ?? '');
                                    $current_ages = array_values(array_filter(array_map('trim', preg_split('/[,،]+/u', $current_age_raw) ?: [])));
                                    foreach ($age_options as $index => $opt) {
                                        $id = 'age_' . $index;
                                        $checked = in_array($opt, $current_ages, true) ? 'checked' : '';
                                        echo "<input type=\"radio\" class=\"btn-check\" name=\"age_group\" id=\"$id\" value=\"$opt\" autocomplete=\"off\" $checked>";
                                        echo "<label class=\"btn btn-outline-secondary btn-sm\" for=\"$id\">$opt</label>";
                                    }
                                    ?>
                                </div>
                            </div>
                        </div>

                        <!-- 7. نام کامل (سایت/پاچین) و نام برلیان (حسابداری) -->
                        <div id="full_name_wrapper" class="mb-3 bg-light p-3 rounded border">
                            <div class="mb-3">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <label for="full_name" class="form-label small fw-bold mb-0">
                                        <i class="bi bi-globe me-1 text-primary"></i>نام کامل محصول (سایت / پاچین)
                                    </label>
                                    <button type="button" id="btn_regen_full_name" class="btn btn-link btn-sm p-0 text-decoration-none" style="font-size: 0.72rem;">
                                        <i class="bi bi-arrow-clockwise"></i> تولید خودکار
                                    </button>
                                </div>
                                <input type="text" class="form-control fw-bold" id="full_name" name="full_name" value="<?php echo htmlspecialchars($variant['full_name']); ?>" placeholder="تولید خودکار و قابل ویرایش دستی...">
                                <div class="form-text" style="font-size: 0.72rem;">بدون محدودیت طول — با پیشوند سئویی دسته، برند (در صورت فعال بودن) و مدل.</div>
                            </div>
                            <div>
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <label for="accounting_name" class="form-label small fw-bold mb-0">
                                        <i class="bi bi-calculator me-1 text-success"></i>نام برلیان (حسابداری)
                                    </label>
                                    <div class="d-flex align-items-center gap-2">
                                        <button type="button" id="btn_regen_accounting_name" class="btn btn-link btn-sm p-0 text-decoration-none" style="font-size: 0.72rem;">
                                            <i class="bi bi-arrow-clockwise"></i> تولید خودکار
                                        </button>
                                        <span id="accounting_name_counter" class="badge bg-success" dir="ltr">0 / 50</span>
                                    </div>
                                </div>
                                <input type="text" class="form-control fw-bold" id="accounting_name" name="accounting_name" maxlength="50" value="<?php echo htmlspecialchars($variant['accounting_name'] ?? ''); ?>" placeholder="حداکثر ۵۰ کاراکتر (حفظ کامل رنگ و سایز)...">
                                <div id="accounting_name_hint" class="form-text" style="font-size: 0.72rem;">در صورت خالی بودن برای دسته‌های قدیمی، همان نام کامل به برلیان ارسال می‌شود.</div>
                            </div>
                        </div>

                        <!-- ویژگی‌های پویا و فیلدهای اختصاصی دسته -->
                        <div id="dynamic_facets_section" class="d-none mb-3">
                            <div id="dynamic_facets_container"></div>
                        </div>

                        <div id="dynamic_custom_fields_section" class="d-none mb-3 p-3 border rounded bg-light">
                            <h6 class="small fw-bold text-primary mb-3"><i class="bi bi-ui-checks-grid me-1"></i>مشخصات تخصصی دسته‌بندی</h6>
                            <div id="dynamic_custom_fields_container" class="row g-3"></div>
                            <input type="hidden" id="custom_specs_json" name="custom_specs" value="">
                        </div>

                        <!-- 8. تگ‌ها -->
                        <div class="mb-3">
                            <label class="form-label small fw-bold">تگ‌ها</label>
                            <button type="button" id="tag_selector_button" class="btn btn-outline-secondary w-100" data-bs-toggle="modal" data-bs-target="#tagSelectorModal">
                                <span id="tag_selector_button_text">انتخاب تگ...</span>
                            </button>
                            <div id="selected_tags_container" class="mt-2 d-flex flex-wrap gap-1"></div>
                        </div>

                        <!-- 9. توضیحات -->
                        <div class="mb-3">
                            <label for="description" class="form-label d-flex justify-content-between align-items-center">
                                <span class="small fw-bold">توضیحات محصول</span>
                                <button type="button" id="ai_generate_btn" class="btn btn-sm btn-outline-warning text-dark" style="font-size: 0.7rem;">
                                    <i class="bi bi-stars"></i> هوش مصنوعی
                                </button>
                            </label>
                            <textarea class="form-control" id="description" name="description" rows="4" placeholder="توضیحات محصول..."><?php echo htmlspecialchars($variant['description'] ?? ''); ?></textarea>
                        </div>
                    </div>

                    <!-- ستون چپ: فروش و حسابداری -->
                    <div class="col-md-6">
                        <h5 class="text-primary mb-3 border-bottom pb-2">فروش و حسابداری</h5>
                        
                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <label for="ItemCode" class="form-label small fw-bold">کد حسابداری</label>
                                <input type="number" class="form-control" id="ItemCode" name="ItemCode" value="<?php echo htmlspecialchars($variant['ItemCode']); ?>">
                            </div>
                            <div class="col-6">
                                <label for="pack_size" class="form-label small fw-bold">تعداد در بسته</label>
                                <input type="number" class="form-control" id="pack_size" name="pack_size" value="<?php echo htmlspecialchars($variant['pack_size']); ?>" required>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="sales_type" class="form-label small fw-bold">نوع فروش</label>
                            <select id="sales_type" name="sales_type" class="form-select">
                                <option value="RETAIL" <?php echo ($variant['sales_type'] == 'RETAIL') ? 'selected' : ''; ?>>تکی (خرده فروشی)</option>
                                <option value="WHOLESALE" <?php echo ($variant['sales_type'] == 'WHOLESALE') ? 'selected' : ''; ?>>عمده فروشی</option>
                            </select>
                        </div>

                        <div id="initial_stock_container" class="row g-2 mb-3 p-3 border rounded bg-light">
                            <div class="col-12 mb-2 border-bottom pb-2">
                                <label class="form-label fw-bold m-0 small text-primary">موجودی اولیه</label>
                            </div>
                            <div class="col-6">
                                <label for="initial_stock" class="form-label small">انبار اصلی</label>
                                <?php if ($action === 'edit'): ?>
                                    <input type="number" class="form-control" id="initial_stock" name="initial_stock" value="<?php echo htmlspecialchars($variant['initial_stock'] ?? '0'); ?>" disabled>
                                <?php else: ?>
                                    <input type="number" class="form-control" id="initial_stock" name="initial_stock" value="0" required>
                                <?php endif; ?>
                            </div>
                            <div class="col-6">
                                <label for="initial_stock_2" class="form-label small text-muted" id="lbl_initial_stock_2">انبار پشتیبان</label>
                                <?php if ($action === 'edit'): ?>
                                    <input type="number" class="form-control" id="initial_stock_2" name="initial_stock_2" value="0" disabled>
                                <?php else: ?>
                                    <input type="number" class="form-control" id="initial_stock_2" name="initial_stock_2" value="0" disabled>
                                <?php endif; ?>
                            </div>
                            <div class="col-12">
                                <?php if ($action === 'edit'): ?>
                                    <small class="text-muted d-block mt-2">
                                        <?php 
                                        if (!empty($variant['inventory'])) {
                                            $inventory_data = json_decode($variant['inventory'], true);
                                            if (is_array($inventory_data)) {
                                                foreach($inventory_data as $inv) {
                                                    echo ($inv['warehouse_name'] ?? $inv['warehouse_id']) . ': <strong>' . $inv['quantity'] . '</strong> '; 
                                                }
                                            }
                                        }
                                        ?>
                                    </small>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- بخش هوشمند قیمت‌ها با درصد سود خودکار -->
                        <div class="p-3 border rounded mb-3 bg-light">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <label class="form-label small fw-bold text-primary m-0"><i class="bi bi-calculator me-1"></i> قیمت‌گذاری هوشمند</label>
                                <small class="text-muted" id="last_parent_price_hint"></small>
                            </div>
                            <div class="row g-2 align-items-center">
                                <div class="<?php echo $action === 'edit' ? 'col-4' : 'col-5'; ?>">
                                    <label for="purchase_price" class="form-label small fw-bold">قیمت خرید (تومان/ریال)</label>
                                    <input type="number" class="form-control" id="purchase_price" name="purchase_price" value="<?php echo htmlspecialchars((int)$variant['purchase_price']); ?>" placeholder="0">
                                    <div id="purchase_price_preview" class="price-toman-preview text-muted mt-1"></div>
                                </div>
                                <div class="col-2 text-center">
                                    <label for="profit_margin_percent" class="form-label small fw-bold text-success mb-1">٪ سود</label>
                                    <input type="number" class="form-control text-center fw-bold text-success px-1" id="profit_margin_percent" value="80" min="0" max="999" title="درصد پیش‌فرض سود روی قیمت خرید">
                                </div>
                                <div class="<?php echo $action === 'edit' ? 'col-3' : 'col-5'; ?>">
                                    <label for="base_selling_price" class="form-label small fw-bold">قیمت فروش</label>
                                    <input type="number" class="form-control" id="base_selling_price" name="base_selling_price" value="<?php echo htmlspecialchars((int)$variant['base_selling_price']); ?>" placeholder="0">
                                    <div id="selling_price_preview" class="price-toman-preview text-success mt-1"></div>
                                </div>
<?php if ($action === 'edit'): ?>
                                <div class="col-3">
                                    <label for="wholesale_selling_price" class="form-label small fw-bold">قیمت عمده</label>
                                    <input type="number" class="form-control" id="wholesale_selling_price" name="wholesale_selling_price" value="<?php echo htmlspecialchars((int)($variant['wholesale_selling_price'] ?? 0)); ?>" placeholder="0">
                                </div>
<?php endif; ?>
                            </div>
                            <div class="mt-2 text-end">
                                <small class="text-muted" id="profit_amount_preview"></small>
                            </div>
                        </div>

                        <div class="card border-secondary mb-3">
                            <div class="card-header bg-secondary text-white py-1 small">تنظیمات انبار</div>
                            <div class="card-body p-2">
                                <div class="mb-2">
                                    <label class="form-label small fw-bold">انبار پیش‌فرض</label>
                                    <div class="d-flex flex-wrap gap-2">
                                        <?php
                                        if(!empty($accounting_warehouses)) {
                                            foreach ($accounting_warehouses as $wh) {
                                                $id = 'def_wh_' . $wh['id'];
                                                $checked = ($variant['default_accounting_warehouse_id'] == $wh['id']) ? 'checked' : '';
                                                echo "<input type=\"radio\" class=\"btn-check\" name=\"default_accounting_warehouse_id\" id=\"$id\" value=\"{$wh['id']}\" autocomplete=\"off\" $checked>";
                                                echo "<label class=\"btn btn-outline-primary btn-sm py-0\" for=\"$id\">{$wh['name']}</label>";
                                            }
                                        }
                                        ?>
                                    </div>
                                </div>
                                <div>
                                    <label class="form-label small fw-bold">انبار پشتیبان</label>
                                    <div class="d-flex flex-wrap gap-2">
                                        <input type="radio" class="btn-check" name="secondary_accounting_warehouse_id" id="sec_wh_none" value="" <?php echo empty($variant['secondary_accounting_warehouse_id']) ? 'checked' : ''; ?> autocomplete="off">
                                        <label class="btn btn-outline-secondary btn-sm py-0" for="sec_wh_none">ندارد</label>
                                        <?php
                                        if(!empty($accounting_warehouses)) {
                                            foreach ($accounting_warehouses as $wh) {
                                                $id = 'sec_wh_' . $wh['id'];
                                                $checked = ($variant['secondary_accounting_warehouse_id'] == $wh['id']) ? 'checked' : '';
                                                echo "<input type=\"radio\" class=\"btn-check\" name=\"secondary_accounting_warehouse_id\" id=\"$id\" value=\"{$wh['id']}\" autocomplete=\"off\" $checked>";
                                                echo "<label class=\"btn btn-outline-info btn-sm py-0\" for=\"$id\">{$wh['name']}</label>";
                                            }
                                        }
                                        ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                
                <div class="d-flex justify-content-end gap-2 mt-4 pt-3 border-top">
                    <a href="products.php" class="btn btn-secondary">انصراف</a>
                    <button type="submit" class="btn btn-success px-5">ذخیره تغییرات</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modals -->
<?php
// تابع کمکی برای ساخت مودال‌ها
function render_modal($id, $title, $items, $name_field, $id_field, $is_multi_select = false) {
    echo sprintf('<div class="modal fade" id="%s" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">', $id);
    echo '<div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">';
    echo sprintf('<div class="modal-header bg-light"><h5 class="modal-title">%s</h5><div class="ms-auto w-50"><input type="search" class="form-control modal-search-input" placeholder="جستجو..."></div><button type="button" class="btn-close ms-2" data-bs-dismiss="modal"></button></div>', $title);
    
    // --- ADD NEW MODEL FORM (Only for model modal) ---
    // Moved OUTSIDE modal-body so JS updates don't wipe it
    if ($id === 'modelSelectorModal') {
        echo '<div class="p-2 bg-light border-bottom">';
        echo '<div class="input-group">';
        echo '<input type="text" class="form-control" id="new_model_name" placeholder="مدل جدید..." aria-label="New Model">';
        echo '<button class="btn btn-success" type="button" id="btn_create_model"><i class="bi bi-plus-lg"></i> افزودن</button>';
        echo '</div></div>';
    }
    // --------------------------------------------------

    echo sprintf('<div class="modal-body" id="%s_body">', $id);
    
    if (!empty($items) && is_array($items)) {
        foreach ($items as $item) {
            if (!is_array($item) || !isset($item[$id_field]) || !isset($item[$name_field])) {
                continue; 
            }
            $item_id = htmlspecialchars($item[$id_field]);
            $item_name = htmlspecialchars($item[$name_field]);
            $input_type = $is_multi_select ? 'checkbox' : 'radio';
            $input_name = $id . '_modal';
            
            // استایل مخصوص رنگ‌ها
            $style = '';
            if ($id === 'colorSelectorModal' && !empty($item['hex_code'])) {
               $hex = htmlspecialchars($item['hex_code']);
               // برای رنگ سفید، حاشیه خاکستری می‌گذاریم که دیده شود
               if (strtolower($hex) === '#ffffff' || strtolower($hex) === '#fff') {
                   $style = "border: 1px solid #ced4da; border-right: 10px solid #f8f9fa;";
               } else {
                   // برای سایر رنگ‌ها، حاشیه به رنگ خودشان
                   $style = "border: 1px solid $hex; border-right: 10px solid $hex;";
               }
            }

            $data_attrs = '';
            if (isset($item['category_id'])) {
                $data_attrs .= ' data-category-id="' . htmlspecialchars($item['category_id']) . '"';
            }
            if ($id === 'colorSelectorModal') {
                $catIdsArr = array_values(array_map('intval', $item['category_ids'] ?? []));
                $data_attrs .= ' data-category-ids="' . htmlspecialchars(json_encode($catIdsArr)) . '"';
            }

            echo sprintf(
                '<div class="item-swatch-wrapper" %s><input type="%s" class="btn-check" id="item_%s_%s" value="%s" name="%s" autocomplete="off"><label class="btn btn-outline-secondary item-swatch" for="item_%s_%s" style="%s">%s</label></div>',
                $data_attrs, $input_type, $id, $item_id, $item_id, $input_name, $id, $item_id, $style, $item_name
            );
        }
    } else {
        echo '<div class="text-center text-muted p-4">موردی یافت نشد.</div>';
    }
    echo '</div>';
    echo '<div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">بستن</button><button type="button" class="btn btn-primary modal-confirm-btn" data-bs-dismiss="modal">تایید انتخاب</button></div>';
    echo '</div></div></div>';
}

render_modal('brandSelectorModal', 'انتخاب برند', $brands, 'name', 'id');
render_modal('modelSelectorModal', 'انتخاب مدل', [], 'name', 'id');
render_modal('colorSelectorModal', 'انتخاب رنگ', $colors, 'name', 'id', true);
render_modal('tagSelectorModal', 'انتخاب تگ', $all_tags, 'name', 'id', true);
?>

<!-- Toast Container for Notifications -->
<div id="toastContainer" class="toast-container position-fixed top-0 end-0 p-3" style="z-index: 1090;"></div>

<script>
    <?php
    $brands_meta_map = [];
    if (is_array($brands)) {
        foreach ($brands as $b) {
            if (!is_array($b) || !isset($b['id'])) continue;
            $brands_meta_map[(string)$b['id']] = [
                'id' => (int)$b['id'],
                'name' => (string)($b['name'] ?? ''),
                'short_name' => (string)($b['short_name'] ?? ''),
                'show_in_title' => isset($b['show_in_title']) ? (int)$b['show_in_title'] : 1,
            ];
        }
    }
    ?>
    window._brandsMetaMap = <?php echo json_encode($brands_meta_map, JSON_UNESCAPED_UNICODE); ?>;
    window.variantFormConfig = {
        apiBaseUrl: '<?php echo API_BASE_URL; ?>',
        apiKey: '<?php echo UI_API_KEY; ?>',
        action: '<?php echo $action; ?>',
        legacyRootCategoryIds: [1, 2, 6],
        initialState: {
            brand_id: '<?php echo $variant["brand_id"]; ?>',
            brand_name: '<?php echo $variant["brand_name"]; ?>',
            model_id: '<?php echo $variant["model_id"]; ?>',
            model_name: '<?php echo $variant["model_name"]; ?>',
            category_id: '<?php echo $variant["category_id"] ?? ""; ?>',
            color_id: '<?php echo $variant["color_id"]; ?>',
            color_name: '<?php echo $variant["color_name"]; ?>',
            color_ids: <?php echo json_encode(array_map('strval', $variant['color_ids'])); ?>,
            size: '<?php echo addslashes((string)($variant['size'] ?? '')); ?>',
            full_name: <?php echo json_encode((string)($variant['full_name'] ?? ''), JSON_UNESCAPED_UNICODE); ?>,
            accounting_name: <?php echo json_encode((string)($variant['accounting_name'] ?? ''), JSON_UNESCAPED_UNICODE); ?>,
            description: <?php echo json_encode((string)($variant['description'] ?? ''), JSON_UNESCAPED_UNICODE); ?>,
            custom_specs: <?php
                $rawCsInit = $variant['custom_specs'] ?? '';
                if (is_string($rawCsInit) && trim($rawCsInit) !== '') {
                    $decCsInit = json_decode($rawCsInit, true);
                    echo json_encode(is_array($decCsInit) ? $decCsInit : new stdClass(), JSON_UNESCAPED_UNICODE);
                } elseif (is_array($rawCsInit)) {
                    echo json_encode($rawCsInit, JSON_UNESCAPED_UNICODE);
                } else {
                    echo '{}';
                }
            ?>,
            purchase_price: <?php echo json_encode((float)($variant['purchase_price'] ?? 0)); ?>,
            base_selling_price: <?php echo json_encode((float)($variant['base_selling_price'] ?? 0)); ?>,
            wholesale_selling_price: <?php echo json_encode((float)($variant['wholesale_selling_price'] ?? 0)); ?>,
            ItemCode: <?php echo json_encode($variant['ItemCode'] ?? null); ?>,
            pack_size: <?php echo json_encode((int)($variant['pack_size'] ?? 1)); ?>,
            sales_type: '<?php echo addslashes((string)($variant['sales_type'] ?? 'RETAIL')); ?>',
            gender: <?php echo json_encode((string)($variant['gender'] ?? ''), JSON_UNESCAPED_UNICODE); ?>,
            age_group: <?php echo json_encode((string)($variant['age_group'] ?? ''), JSON_UNESCAPED_UNICODE); ?>,
            parent_product_id: '<?php echo addslashes((string)($variant['product_id'] ?? '')); ?>',
            parent_category_id: '<?php echo addslashes((string)($variant['category_id'] ?? '')); ?>',
            parent_tag_ids: <?php echo json_encode($edit_parent_tag_ids, JSON_UNESCAPED_UNICODE); ?>,
            edit_parent_variants: <?php echo json_encode($edit_variant_index, JSON_UNESCAPED_UNICODE); ?>,
            edit_category_root_id: '<?php echo addslashes((string)($edit_category_root_id ?? '')); ?>',
            tag_ids: <?php echo json_encode(array_map('strval', $variant["tag_ids"])); ?>,
            default_accounting_warehouse_id: '<?php echo $variant["default_accounting_warehouse_id"]; ?>',
            default_accounting_warehouse_name: '<?php echo $variant["default_accounting_warehouse_name"]; ?>',
            secondary_accounting_warehouse_id: '<?php echo $variant["secondary_accounting_warehouse_id"] ?? ""; ?>',
            secondary_accounting_warehouse_name: '<?php echo $variant["secondary_accounting_warehouse_name"] ?? ""; ?>',
        }
    };
</script>
<script src="js/variant_form.js?v=<?= filemtime(__DIR__ . '/js/variant_form.js') ?>"></script>

<script>
/**
 * ========================================================
 * انتخابگر پلکانی دسته‌بندی (Cascading Category Selector)
 * --------------------------------------------------------
 * منطق کار:
 *  ۱. وقتی کاربر یک دسته‌ی والد (Root) را انتخاب می‌کند:
 *     - اگر آن دسته فرزند دارد → مرحله ۲ ظاهر شده و زیرمجموعه‌ها نمایش داده می‌شوند.
 *       (مقدار نهایی category_id تا انتخاب زیردسته، خالی می‌ماند)
 *     - اگر آن دسته فرزند ندارد → همان مرحله ۱ به عنوان انتخاب نهایی ثبت می‌شود.
 *  ۲. وقتی کاربر یک زیردسته را انتخاب می‌کند:
 *     - مقدار نهایی category_id با id آن زیردسته به‌روز می‌شود.
 *  ۳. در حالت ویرایش (edit): وضعیت اولیه از _selectedCatId خوانده و UI پر می‌شود.
 * ========================================================
 */
(function() {
    'use strict';
    const catInput     = document.getElementById('category_id');        // فیلد hidden فرم
    const lvl2Wrapper  = document.getElementById('cat_level2_wrapper');
    const lvl2Cont     = document.getElementById('cat_level2_container');
    const lvl2ParentLbl= document.getElementById('cat_level2_parent_name');
    const summaryBox   = document.getElementById('cat_selection_summary');
    const summaryLabel = document.getElementById('cat_selection_label');
    const tree         = window._categoriesTree || [];
    const initCatId    = window._selectedCatId  || 0;

    /**
     * یافتن داده‌های یک node در درخت
     */
    function findNode(id) {
        const targetId = Number.parseInt(id, 10);
        if (!Number.isFinite(targetId)) return null;

        for (const root of tree) {
            if (Number.parseInt(root.id, 10) === targetId) {
                return { node: root, parent: null };
            }

            if (Array.isArray(root.children)) {
                for (const child of root.children) {
                    if (Number.parseInt(child.id, 10) === targetId) {
                        return { node: child, parent: root };
                    }
                }
            }
        }

        return null;
    }

    /**
     * نمایش زیرمجموعه‌های یک دسته‌ی والد
     * @param {Object} rootNode  داده‌های دسته‌ی والد
     * @param {number} selectedChildId  id زیردسته‌ای که باید پیش‌انتخاب باشد (0 = ندارد)
     */
    function renderLevel2(rootNode, selectedChildId = 0) {
        lvl2Cont.innerHTML = '';
        lvl2ParentLbl.textContent = rootNode.name;

        if (!rootNode.children || rootNode.children.length === 0) {
            lvl2Wrapper.classList.add('d-none');
            return;
        }

        rootNode.children.forEach(child => {
            const uid = 'catL2_' + child.id;
            const radio = document.createElement('input');
            radio.type = 'radio';
            radio.className = 'btn-check cat-lvl2-radio';
            radio.name = 'cat_level2_radio';
            radio.id = uid;
            radio.value = child.id;
            radio.autocomplete = 'off';
            if (child.id === selectedChildId) radio.checked = true;

            const label = document.createElement('label');
            label.className = 'btn btn-outline-primary btn-sm';
            label.setAttribute('for', uid);
            label.textContent = child.name;

            lvl2Cont.appendChild(radio);
            lvl2Cont.appendChild(label);

            // رویداد انتخاب زیردسته
            radio.addEventListener('change', () => {
                setFinalCategory(child.id, rootNode.name + ' ← ' + child.name);
            });
        });

        lvl2Wrapper.classList.remove('d-none');
        lvl2Wrapper.classList.add('animate__fadeIn');
    }

    /**
     * ثبت انتخاب نهایی در فیلد hidden فرم و نمایش برچسب
     */
    function setFinalCategory(id, label) {
        catInput.value = String(id);
        const found = findNode(id);
        const rootId = found ? (found.parent ? found.parent.id : found.node.id) : id;
        catInput.dataset.rootId = String(rootId);
        // Keep the main variant form state synchronized with the cascading selector.
        catInput.dispatchEvent(new Event('input', { bubbles: true }));
        catInput.dispatchEvent(new Event('change', { bubbles: true }));
        summaryLabel.textContent = label;
        summaryBox.classList.remove('d-none');
    }

    /**
     * پاک کردن مرحله ۲ و انتخاب نهایی
     */
    function clearLevel2() {
        lvl2Cont.innerHTML = '';
        lvl2Wrapper.classList.add('d-none');
        lvl2ParentLbl.textContent = '';
    }

    // ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
    // رویداد انتخاب دسته‌ی اصلی (مرحله ۱)
    // ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
    document.querySelectorAll('.cat-lvl1-radio').forEach(radio => {
        radio.addEventListener('change', function() {
            const hasChildren = this.dataset.hasChildren === '1';
            const rootId = parseInt(this.value);
            const rootData = findNode(rootId);

            if (!hasChildren || !rootData) {
                // دسته بدون فرزند → مستقیم ثبت شود
                clearLevel2();
                const rootName = rootData ? rootData.node.name : this.nextElementSibling.textContent.trim();
                setFinalCategory(rootId, rootName);
            } else {
                // دسته با فرزند → نمایش مرحله ۲
                catInput.value = '';  // تا کاربر زیردسته را انتخاب کند
                catInput.dataset.rootId = String(rootId);
                catInput.dispatchEvent(new Event('input', { bubbles: true }));
                catInput.dispatchEvent(new Event('change', { bubbles: true }));
                summaryBox.classList.add('d-none');
                renderLevel2(rootData.node, 0);
            }
        });
    });

    // ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
    // بازیابی حالت اولیه در حالت ویرایش
    // ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
    if (initCatId > 0) {
        const found = findNode(initCatId);

        if (found) {
            if (found.parent) {
                // Child category: restore its parent and selected child.
                renderLevel2(found.parent, found.node.id);
                setFinalCategory(
                    found.node.id,
                    found.parent.name + ' ← ' + found.node.name
                );
            } else {
                // Root category: handle it according to whether it has children.
                const hasChildren =
                    found.node.children &&
                    found.node.children.length > 0;

                if (hasChildren) {
                    // A root with children requires a child selection.
                    renderLevel2(found.node, 0);
                    catInput.value = '';
                    summaryBox.classList.add('d-none');
                } else {
                    // A root without children is the final category.
                    setFinalCategory(found.node.id, found.node.name);
                    clearLevel2();
                }
            }
        }
    }

})();
</script>

<?php require_once 'includes/footer.php'; ?>