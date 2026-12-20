<?php
$page_title = "فرم دسته‌بندی";
require_once 'includes/header.php';
require_once 'api_client.php';

$action = $_GET['action'] ?? 'create';
$category_id = $_GET['id'] ?? null;

$category = [
    'id' => '', 
    'name' => '', 
    'title_prefix' => '',
    'short_prefix' => '',
    'parent_id' => null,
    'slug' => '',
    'sort_order' => 0,
    'is_active' => 1,
    'meta_title' => '',
    'meta_description' => '',
    'category_description' => '',
    'seo_noindex' => 0,
    'sku_format_rule' => '',
    'shipping_matrix' => ''
];

$assignedTagIds = [];
$inheritedTags = [];

if ($action === 'edit' && $category_id) {
    $page_title = "ویرایش دسته‌بندی";
    // دریافت جزئیات کامل به همراه تگ‌های ارث‌بری شده
    $result = call_api('GET', '/categories.php?id=' . $category_id . '&details=1');
    if ($result['status_code'] == 200 && !empty($result['body'])) {
        $details = $result['body'];
        if (isset($details['category'])) {
            $category = array_merge($category, $details['category']);
            if (!empty($details['tags'])) {
                foreach ($details['tags'] as $t) {
                    if (!empty($t['is_inherited'])) {
                        $inheritedTags[] = $t;
                    } else {
                        $assignedTagIds[] = (int)$t['tag_id'];
                    }
                }
            }
        } else {
            $category = array_merge($category, $details);
        }
    }
} else {
    $page_title = "افزودن دسته‌بندی جدید";
    if (!empty($_GET['parent_id'])) {
        $category['parent_id'] = (int)$_GET['parent_id'];
    }
}

// دریافت لیست تمام دسته‌ها برای انتخاب والد
$allCategories = [];
try {
    $catRes = api_get('/categories.php?tree=1') ?? [];
    $allCategories = $catRes;
} catch (Exception $e) {}

// دریافت تمام تگ‌های سیستم برای انتخاب تگ‌های فیلتر مجاز
$allTags = [];
$tagsByType = [];
try {
    $tagRes = api_get('/tags.php') ?? [];
    $allTags = $tagRes;
    foreach ($allTags as $t) {
        $type = !empty($t['tag_type']) ? $t['tag_type'] : 'other';
        $tagsByType[$type][] = $t;
    }
} catch (Exception $e) {}

// دریافت لیست کدهای برند موجود جهت جلوگیری از تداخل category_code با برندها
$existingBrandCodes = [];
try {
    $brandRes = api_get('/brands.php') ?? [];
    if (is_array($brandRes)) {
        foreach ($brandRes as $b) {
            if (!empty($b['code'])) {
                $existingBrandCodes[] = strtoupper(trim((string)$b['code']));
            }
        }
        $existingBrandCodes = array_values(array_unique($existingBrandCodes));
    }
} catch (Exception $e) {}

// برچسب‌های فارسی برای انواع تگ
$typeLabels = [
    'gender'   => 'جنسیت (Gender)',
    'style'    => 'سبک و مدل (Style)',
    'usage'    => 'کاربرد (Usage)',
    'material' => 'جنس (Material)',
    'color'    => 'رنگ',
    'size'     => 'اندازه و ابعاد',
    'brand'    => 'برند',
    'season'   => 'فصل',
    'other'    => 'سایر ویژگی‌ها'
];

// تابع کمکی برای رندر گزینه‌های والد به صورت سلسله‌مراتبی
function renderParentOptions($categories, $currentId, $selectedParentId, $depth = 0) {
    $html = '';
    $indent = str_repeat('&nbsp;&nbsp;&nbsp;&nbsp;↳ ', $depth);
    foreach ($categories as $cat) {
        // دسته‌بندی نمی‌تواند والد خودش باشد
        if ($currentId && (int)$cat['id'] === (int)$currentId) {
            continue;
        }
        $selected = ($selectedParentId !== null && (int)$cat['id'] === (int)$selectedParentId) ? 'selected' : '';
        $html .= '<option value="' . $cat['id'] . '" ' . $selected . '>' . $indent . htmlspecialchars($cat['name']) . '</option>';
        if (!empty($cat['children'])) {
            $html .= renderParentOptions($cat['children'], $currentId, $selectedParentId, $depth + 1);
        }
    }
    return $html;
}
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h1 class="h3 mb-1"><?php echo $page_title; ?></h1>
        <p class="text-muted mb-0">تعریف ساختار درختی، مشخصات سئو و تگ‌های فیلتر اختصاصی</p>
    </div>
    <a href="categories.php" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-right me-1"></i> بازگشت به لیست دسته‌بندی‌ها
    </a>
</div>

<form action="category_action.php" method="POST" id="categoryForm">
    <input type="hidden" name="action" value="<?php echo $action; ?>">
    <?php if ($category_id): ?>
        <input type="hidden" name="id" value="<?php echo $category_id; ?>">
    <?php endif; ?>

    <!-- تب‌های دسته‌بندی فرم -->
    <ul class="nav nav-pills mb-4" id="catFormTabs" role="tablist">
        <li class="nav-item">
            <button class="nav-link active" id="general-tab" data-bs-toggle="pill" data-bs-target="#tab-general" type="button">
                <i class="bi bi-info-circle me-1"></i> اطلاعات اصلی و والد
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link" id="seo-tab" data-bs-toggle="pill" data-bs-target="#tab-seo" type="button">
                <i class="bi bi-search me-1"></i> سئو و متادیتا (SEO)
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link" id="facets-tab" data-bs-toggle="pill" data-bs-target="#tab-facets" type="button">
                <i class="bi bi-funnel me-1"></i> تگ‌های فیلتر اختصاصی (Faceted)
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link" id="advanced-tab" data-bs-toggle="pill" data-bs-target="#tab-advanced" type="button">
                <i class="bi bi-gear me-1"></i> SKU و ارسال
            </button>
        </li>
    </ul>

    <div class="tab-content" id="catFormTabsContent">
        <!-- تب ۱: اطلاعات اصلی و سلسله‌مراتب -->
        <div class="tab-pane fade show active" id="tab-general">
            <div class="card shadow-sm border-0 mb-4">
                <div class="card-body p-4">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="name" class="form-label fw-bold">نام دسته‌بندی <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="name" name="name" 
                                   value="<?php echo htmlspecialchars($category['name']); ?>" 
                                   placeholder="مثال: کیف‌های ورزشی، کوله‌پشتی، کفش" required>
                        </div>

                        <div class="col-md-6">
                            <label for="parent_id" class="form-label fw-bold">دسته‌بندی والد (شاخه اصلی)</label>
                            <select class="form-select" id="parent_id" name="parent_id">
                                <option value="">-- دسته اصلی (Root / بدون والد) --</option>
                                <?php echo renderParentOptions($allCategories, $category['id'], $category['parent_id']); ?>
                            </select>
                            <div class="form-text">برای زیردسته‌ها (مثلاً «کیف ورزشی» زیرمجموعه «کیف») والد را مشخص کنید.</div>
                        </div>

                        <div class="col-md-6">
                            <label for="title_prefix" class="form-label fw-bold">
                                پیشوند سئویی نام محصول (<code>title_prefix</code>)
                            </label>
                            <input type="text" class="form-control" id="title_prefix" name="title_prefix" maxlength="100"
                                   value="<?php echo htmlspecialchars($category['title_prefix'] ?? ''); ?>"
                                   placeholder="مثال: کوله‌پشتی (نه کیف کوله‌پشتی)">
                            <div class="form-text">در ابتدای نام کامل سایت و پاچین می‌آید. در صورت خالی بودن، از دسته والد به ارث می‌رسد.</div>
                        </div>

                        <div class="col-md-6">
                            <label for="short_prefix" class="form-label fw-bold">
                                پیشوند کوتاه برلیان (<code>short_prefix</code>)
                            </label>
                            <input type="text" class="form-control" id="short_prefix" name="short_prefix" maxlength="30"
                                   value="<?php echo htmlspecialchars($category['short_prefix'] ?? ''); ?>"
                                   placeholder="مثال: کیف، کوله، عروسک">
                            <div class="form-text">پیشوند کوتاه یک‌کلمه‌ای مخصوص حسابداری برلیان (سقف ۵۰ کاراکتر). در صورت خالی بودن، از والد ارث‌بری می‌شود.</div>
                        </div>

                        <div class="col-md-6">
                            <label for="sort_order" class="form-label fw-bold">ترتیب نمایش</label>
                            <input type="number" class="form-control" id="sort_order" name="sort_order" 
                                   value="<?php echo (int)$category['sort_order']; ?>">
                            <div class="form-text">عدد کمتر در اولویت اول قرار می‌گیرد.</div>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-bold d-block">وضعیت نمایش</label>
                            <div class="form-check form-switch mt-2">
                                <input class="form-check-input" type="checkbox" id="is_active" name="is_active" value="1" 
                                       <?php echo (!isset($category['is_active']) || $category['is_active'] == 1) ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="is_active">دسته فعال باشد (نمایش در سایت و فروشگاه)</label>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- تب ۲: سئو و متادیتا -->
        <div class="tab-pane fade" id="tab-seo">
            <div class="card shadow-sm border-0 mb-4">
                <div class="card-body p-4">
                    <div class="row g-3">
                        <div class="col-md-8">
                            <label for="slug" class="form-label fw-bold">آدرس URL تمیز (Slug برای سئو)</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light text-muted" dir="ltr">1dafe.ir/</span>
                                <input type="text" class="form-control text-start" dir="ltr" id="slug" name="slug" 
                                       value="<?php echo htmlspecialchars($category['slug'] ?? ''); ?>" 
                                       placeholder="bags/sports-bags">
                                <button class="btn btn-outline-secondary" type="button" id="btn-generate-cat-slug" title="تولید خودکار از نام">
                                    <i class="bi bi-magic"></i> خودکار
                                </button>
                            </div>
                            <div class="form-text">مانند: <code>bags/sports-bags</code> یا <code>backpacks</code> برای رتبه اول در گوگل.</div>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fw-bold d-block">سئو فیلترها (Indexing)</label>
                            <div class="form-check mt-2">
                                <input class="form-check-input" type="checkbox" id="seo_noindex" name="seo_noindex" value="1" 
                                       <?php echo (!empty($category['seo_noindex'])) ? 'checked' : ''; ?>>
                                <label class="form-check-label text-danger" for="seo_noindex">
                                    <i class="bi bi-shield-slash me-1"></i> تگ NoIndex (جلوگیری از ایندکس صفحات فیلتر شده بی‌ارزش)
                                </label>
                            </div>
                        </div>

                        <div class="col-md-12">
                            <label for="meta_title" class="form-label fw-bold">عنوان سئو (Meta Title)</label>
                            <input type="text" class="form-control" id="meta_title" name="meta_title" 
                                   value="<?php echo htmlspecialchars($category['meta_title'] ?? ''); ?>" 
                                   placeholder="خرید انواع کیف ورزشی زنانه و مردانه | ۱دافه">
                            <div class="form-text">عنوان جذاب تا ۶۰ کاراکتر برای نمایش در نتایج گوگل.</div>
                        </div>

                        <div class="col-md-12">
                            <label for="meta_description" class="form-label fw-bold">توضیحات متا (Meta Description)</label>
                            <textarea class="form-control" id="meta_description" name="meta_description" rows="2" 
                                      placeholder="بهترین مدل‌های کیف ورزشی اورجینال زنانه، مردانه و یونیسکس با امکان ارسال سریع و ضمانت بازگشت..."><?php echo htmlspecialchars($category['meta_description'] ?? ''); ?></textarea>
                            <div class="form-text">خلاصه متن صفحه تا ۱۶۰ کاراکتر جهت ترغیب به کلیک در موتورهای جستجو.</div>
                        </div>

                        <div class="col-md-12">
                            <label for="category_description" class="form-label fw-bold">
                                متن توضیحی غنی صفحه دسته (Category Description)
                                <span class="badge bg-primary ms-1">برای سئو و خریداران</span>
                            </label>
                            <textarea class="form-control" id="category_description" name="category_description" rows="6" 
                                      placeholder="متن کامل و مفید (حدود ۱۵۰ تا ۳۰۰ کلمه) درباره راهنمای خرید این دسته، نکات کلیدی، انواع سبک‌ها و متریال..."><?php echo htmlspecialchars($category['category_description'] ?? ''); ?></textarea>
                            <div class="form-text">این متن در پایین یا بالای محصولات صفحه دسته نمایش یافته و سیگنال قوی برای رتبه‌گیری در گوگل است.</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- تب ۳: تگ‌های فیلتر اختصاصی (Faceted Filters) -->
        <div class="tab-pane fade" id="tab-facets">
            <div class="card shadow-sm border-0 mb-4">
                <div class="card-body p-4">
                    <p class="text-muted">
                        در این بخش تگ‌های فیلتر مجاز برای این دسته‌بندی را مشخص کنید.
                        <strong>زیردسته‌ها به صورت خودکار تگ‌های فیلتر دسته والد خود را به ارث می‌برند.</strong>
                    </p>

                    <!-- تگ‌های ارث‌بری شده از والد (اگر وجود دارند) -->
                    <?php if (!empty($inheritedTags)): ?>
                        <div class="alert alert-info border-info mb-4">
                            <h6 class="fw-bold mb-2">
                                <i class="bi bi-diagram-2 me-1"></i> تگ‌های فیلتر به ارث رسیده از دسته‌های والد:
                            </h6>
                            <div class="d-flex flex-wrap gap-2">
                                <?php foreach ($inheritedTags as $it): ?>
                                    <span class="badge bg-light text-dark border px-3 py-2">
                                        <i class="bi bi-arrow-return-left text-primary me-1"></i>
                                        <strong><?= htmlspecialchars($it['tag_name']) ?></strong>
                                        <small class="text-muted ms-1">(<?= htmlspecialchars($it['tag_type'] ?? 'عمومی') ?> - از <?= htmlspecialchars($it['origin_category_name']) ?>)</small>
                                    </span>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <h6 class="fw-bold mb-3">انتخاب تگ‌های اختصاصی این دسته:</h6>
                    <div class="row g-4">
                        <?php foreach ($tagsByType as $type => $typeTags): ?>
                            <div class="col-md-6 col-lg-4">
                                <div class="card h-100 border">
                                    <div class="card-header bg-light py-2 fw-bold text-dark d-flex justify-content-between">
                                        <span><?= htmlspecialchars($typeLabels[$type] ?? ucfirst($type)) ?></span>
                                        <span class="badge bg-secondary"><?= count($typeTags) ?></span>
                                    </div>
                                    <div class="card-body p-3" style="max-height: 220px; overflow-y: auto;">
                                        <?php foreach ($typeTags as $t): ?>
                                            <?php 
                                                $tId = (int)$t['id'];
                                                $isChecked = in_array($tId, $assignedTagIds, true);
                                            ?>
                                            <div class="form-check mb-2">
                                                <input class="form-check-input" type="checkbox" name="tag_ids[]" 
                                                       value="<?= $tId ?>" id="tag_chk_<?= $tId ?>" <?= $isChecked ? 'checked' : '' ?>>
                                                <label class="form-check-label" for="tag_chk_<?= $tId ?>">
                                                    <?= htmlspecialchars($t['name']) ?>
                                                    <?php if (!empty($t['slug'])): ?>
                                                        <small class="text-muted" dir="ltr">(<?= htmlspecialchars($t['slug']) ?>)</small>
                                                    <?php endif; ?>
                                                </label>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- تب ۴: تنظیمات پیشرفته (SKU و ماتریس ارسال قبلی) -->
        <div class="tab-pane fade" id="tab-advanced">
            <div class="card shadow-sm border-0 mb-4">
                <div class="card-body p-4">
                    <div class="mb-3" id="category_code_group">
                        <label for="category_code_input" class="form-label fw-bold">کد دسته‌بندی ریشه (<code>category_code</code>)</label>
                        <input type="text" id="category_code_input" class="form-control text-start" dir="ltr"
                               maxlength="5" pattern="[A-Z0-9]{1,5}" placeholder="مثال: BAG یا DOL"
                               style="max-width: 220px; text-transform: uppercase;">
                        <div id="category_code_feedback" class="invalid-feedback"></div>
                        <div class="form-text">
                            فقط برای <strong>دسته‌های ریشه (بدون والد)</strong> تعریف می‌شود. فقط حروف بزرگ انگلیسی و عدد (حداکثر ۵ کاراکتر) و نباید با هیچ کد برند موجود برابر باشد.
                        </div>
                    </div>

                    <div class="mb-4">
                        <label class="form-label fw-bold">قانون ساخت SKU</label>
                        <input type="text" id="sku_template_display" class="form-control mb-2" dir="ltr">
                        <input type="hidden" name="sku_format_rule" id="sku_format_rule_hidden">
                        <div class="form-text mb-2">
                            برای ساخت الگو، در کادر بالا کلیک کرده و از دکمه‌های زیر استفاده کنید.
                        </div>
                        <div class="btn-group flex-wrap" role="group">
                            <button type="button" class="btn btn-outline-primary btn-sm sku-tag-btn" data-tag="{category_code}">کد دسته</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm sku-tag-btn" data-tag="{brand_code}">کد برند</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm sku-tag-btn" data-tag="{model_code}">کد مدل</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm sku-tag-btn" data-tag="{color_code}">کد رنگ</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm sku-tag-btn" data-tag="{size}">سایز</button>
                        </div>
                    </div>

                    <div class="card border-info">
                        <div class="card-header bg-info text-white">
                            <i class="bi bi-truck me-2"></i> ماتریس هزینه ارسال (اختیاری)
                        </div>
                        <div class="card-body">
                            <p class="form-text">تعیین هزینه ارسال کارتن‌های این دسته بر اساس تعداد در کارتن.</p>
                            <input type="hidden" name="shipping_matrix" id="shipping_matrix_hidden">
                            <div id="shipping_matrix_container"></div>
                            <button type="button" class="btn btn-sm btn-outline-primary mt-3" id="add_shipping_row_btn">
                                <i class="bi bi-plus-circle me-1"></i> افزودن ردیف هزینه
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="d-flex gap-2">
        <button type="submit" class="btn btn-primary px-4 py-2" onclick="prepareShippingMatrix()">
            <i class="bi bi-check-lg me-1"></i> ذخیره دسته‌بندی
        </button>
        <a href="categories.php" class="btn btn-secondary px-4 py-2">انصراف</a>
    </div>
</form>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // --- اسلاگ خودکار ---
    const nameInput = document.getElementById('name');
    const slugInput = document.getElementById('slug');
    const genSlugBtn = document.getElementById('btn-generate-cat-slug');

    if (genSlugBtn && nameInput && slugInput) {
        genSlugBtn.addEventListener('click', function() {
            let val = nameInput.value.trim().toLowerCase();
            if (val) {
                let slug = val.replace(/[\s_]+/g, '-').replace(/[^\w\u0600-\u06FF\/-]/g, '');
                slugInput.value = slug;
            }
        });
    }

    // --- منطق سازنده SKU ---
    const parentSelect = document.getElementById('parent_id');
    const categoryCodeGroup = document.getElementById('category_code_group');
    const categoryCodeInput = document.getElementById('category_code_input');
    const categoryCodeFeedback = document.getElementById('category_code_feedback');
    const displayInput = document.getElementById('sku_template_display');
    const hiddenInput = document.getElementById('sku_format_rule_hidden');
    const tagButtons = document.querySelectorAll('.sku-tag-btn');
    const categoryForm = document.getElementById('categoryForm');
    const existingBrandCodes = <?php echo json_encode($existingBrandCodes, JSON_UNESCAPED_UNICODE); ?>;

    function isRootCategory() {
        return !parentSelect || !parentSelect.value;
    }

    function toggleCategoryCodeVisibility() {
        if (!categoryCodeGroup || !categoryCodeInput) return;
        const root = isRootCategory();
        categoryCodeGroup.style.display = root ? '' : 'none';
        if (!root) {
            categoryCodeInput.classList.remove('is-invalid');
            if (categoryCodeFeedback) categoryCodeFeedback.textContent = '';
        }
        updateHiddenInput();
    }

    function validateCategoryCode() {
        if (!categoryCodeInput || !isRootCategory()) return true;
        const raw = categoryCodeInput.value.trim().toUpperCase();
        categoryCodeInput.value = raw;
        if (raw === '') {
            categoryCodeInput.classList.remove('is-invalid');
            if (categoryCodeFeedback) categoryCodeFeedback.textContent = '';
            return true;
        }
        if (!/^[A-Z0-9]{1,5}$/.test(raw)) {
            categoryCodeInput.classList.add('is-invalid');
            if (categoryCodeFeedback) categoryCodeFeedback.textContent = 'کد دسته باید فقط شامل حروف بزرگ انگلیسی و عدد (۱ تا ۵ کاراکتر) باشد.';
            return false;
        }
        if (existingBrandCodes.includes(raw)) {
            categoryCodeInput.classList.add('is-invalid');
            if (categoryCodeFeedback) categoryCodeFeedback.textContent = `کد دسته «${raw}» با کد یک برند موجود تداخل دارد و ممکن است تشخیص SKU را مختل کند.`;
            return false;
        }
        categoryCodeInput.classList.remove('is-invalid');
        if (categoryCodeFeedback) categoryCodeFeedback.textContent = '';
        return true;
    }

    function updateHiddenInput() {
        const template = displayInput.value.trim();
        const catCode = (categoryCodeInput && isRootCategory())
            ? categoryCodeInput.value.trim().toUpperCase()
            : '';

        if (template || catCode) {
            const rule = {};
            if (catCode) {
                rule.category_code = catCode;
            }
            if (template) {
                rule.template = template;
            }
            hiddenInput.value = JSON.stringify(rule);
        } else {
            hiddenInput.value = '';
        }
    }

    const initialRuleJson = '<?php echo addslashes($category["sku_format_rule"] ?? ""); ?>';
    if (initialRuleJson) {
        try {
            const initialRule = JSON.parse(initialRuleJson);
            if (initialRule.category_code && categoryCodeInput) {
                categoryCodeInput.value = String(initialRule.category_code).toUpperCase();
            }
            if (initialRule.template) {
                displayInput.value = initialRule.template;
            }
            updateHiddenInput();
        } catch (e) {}
    }

    if (parentSelect) {
        parentSelect.addEventListener('change', toggleCategoryCodeVisibility);
    }
    toggleCategoryCodeVisibility();

    if (categoryCodeInput) {
        categoryCodeInput.addEventListener('input', function() {
            this.value = this.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 5);
            validateCategoryCode();
            updateHiddenInput();
        });
    }

    if (categoryForm) {
        categoryForm.addEventListener('submit', function(e) {
            updateHiddenInput();
            if (!validateCategoryCode()) {
                e.preventDefault();
                const advTabBtn = document.getElementById('advanced-tab');
                if (advTabBtn && typeof bootstrap !== 'undefined') {
                    new bootstrap.Tab(advTabBtn).show();
                }
                categoryCodeInput.focus();
            }
        });
    }

    tagButtons.forEach(button => {
        button.addEventListener('click', function() {
            const tag = this.getAttribute('data-tag');
            displayInput.value += tag;
            displayInput.focus();
            updateHiddenInput();
        });
    });

    displayInput.addEventListener('input', updateHiddenInput);

    // --- منطق ماتریس ارسال ---
    const shippingContainer = document.getElementById('shipping_matrix_container');
    const addShippingRowBtn = document.getElementById('add_shipping_row_btn');
    const shippingHiddenInput = document.getElementById('shipping_matrix_hidden');
    
    let shippingData = {};
    const initialShippingJson = '<?php echo addslashes($category["shipping_matrix"] ?? ""); ?>';
    
    if (initialShippingJson) {
        try {
            shippingData = JSON.parse(initialShippingJson);
            if (typeof shippingData === 'object' && shippingData !== null) {
                for (const [qty, cost] of Object.entries(shippingData)) {
                    addShippingRow(qty, cost);
                }
            }
        } catch(e) {}
    }

    if (shippingContainer && shippingContainer.children.length === 0) {
        addShippingRow();
    }

    if (addShippingRowBtn) {
        addShippingRowBtn.addEventListener('click', () => addShippingRow());
    }

    function addShippingRow(qty = '', cost = '') {
        const rowId = 'row_' + Date.now() + Math.floor(Math.random() * 100);
        const rowHtml = `
            <div class="row g-2 mb-2 align-items-center shipping-row" id="${rowId}">
                <div class="col-md-5">
                    <div class="input-group">
                        <span class="input-group-text">تعداد در کارتن</span>
                        <input type="number" class="form-control shipping-qty" value="${qty}" placeholder="مثلا 60">
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="input-group">
                        <span class="input-group-text">هزینه کل کارتن</span>
                        <input type="number" class="form-control shipping-cost" value="${cost}" placeholder="تومان">
                        <span class="input-group-text">تومان</span>
                    </div>
                </div>
                <div class="col-md-1 text-center">
                    <button type="button" class="btn btn-outline-danger btn-sm" onclick="removeShippingRow('${rowId}')">
                        <i class="bi bi-trash"></i>
                    </button>
                </div>
            </div>
        `;
        shippingContainer.insertAdjacentHTML('beforeend', rowHtml);
    }
    
    window.removeShippingRow = function(id) {
        const row = document.getElementById(id);
        if (row) row.remove();
    }

    window.prepareShippingMatrix = function() {
        const rows = document.querySelectorAll('.shipping-row');
        const matrix = {};
        rows.forEach(row => {
            const qty = row.querySelector('.shipping-qty').value.trim();
            const cost = row.querySelector('.shipping-cost').value.trim();
            if (qty !== '' && cost !== '') {
                matrix[qty] = parseInt(cost);
            }
        });

        if (Object.keys(matrix).length > 0) {
            shippingHiddenInput.value = JSON.stringify(matrix);
        } else {
            shippingHiddenInput.value = '';
        }
    };
});
</script>

<?php require_once 'includes/footer.php'; ?>