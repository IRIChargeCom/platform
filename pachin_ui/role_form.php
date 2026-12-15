<?php
// pachin_ui/role_form.php
$page_title = "فرم نقش کاربری و تنظیم دسترسی‌ها";
require_once 'includes/header.php';
require_once 'api_client.php';
require_once __DIR__ . '/includes/permissions_config.php';

// کنترل دسترسی
$user_perms = $_SESSION['user_permissions'] ?? [];
$user_role_slug = $_SESSION['user_role'] ?? '';
if (!pachin_has_effective_permission('roles_manage', ['users_manage', 'users_roles'], $user_perms, $user_role_slug)) {
    echo '<div class="container my-5"><div class="alert alert-danger"><i class="bi bi-shield-x me-2"></i> دسترسی غیرمجاز. شما مجوز مدیریت نقش‌ها را ندارید.</div></div>';
    require_once 'includes/footer.php';
    exit();
}

$action = $_GET['action'] ?? 'create';
$id = $_GET['id'] ?? null;

$role = [
    'name' => '',
    'slug' => '',
    'description' => '',
    'permissions' => [],
    'field_permissions' => [],
    'allowed_categories' => [],
    'allowed_location_codes' => null,
    'access_policy' => 'ONLINE',
    'allowed_store_code' => '',
    'allowed_static_ips' => '',
    'require_trusted_device' => 0,
    'work_hours_enabled' => 0,
    'work_hours_start' => '',
    'work_hours_end' => '',
];

if ($action === 'edit' && $id) {
    try {
        $role = array_merge($role, api_get('/roles.php?id=' . $id) ?: []);
    } catch (Exception $e) {
        echo "<div class='alert alert-danger'>خطا: " . htmlspecialchars($e->getMessage()) . "</div>";
    }
}

$field_perms_meta = get_field_permissions_meta();
$role_field_perms = [];
foreach ($field_perms_meta as $fk => $fm) {
    $role_field_perms[$fk] = !isset($role['field_permissions'][$fk]) || (bool) $role['field_permissions'][$fk];
}
$role_allowed_locs = isset($role['allowed_location_codes']) && is_array($role['allowed_location_codes'])
    ? $role['allowed_location_codes']
    : null;

$oms_warehouses = [];
try {
    $polRes = api_get('/rbac_policies.php?action=list');
    $oms_warehouses = $polRes['warehouses'] ?? [];
} catch (Exception $ignoreWh) {
    $oms_warehouses = [
        ['code' => 'W1', 'name' => 'پاندا (انبار ۱)'],
        ['code' => 'W3', 'name' => 'ویانزا (انبار ۳)'],
        ['code' => 'W2', 'name' => 'پژواک (امانی)'],
    ];
}

// اطمینان از اینکه دسترسی‌ها آرایه هستند
$role_perms = [];
if (!empty($role['permissions'])) {
    if (is_array($role['permissions'])) {
        $role_perms = $role['permissions'];
    } elseif (is_string($role['permissions'])) {
        $role_perms = json_decode($role['permissions'], true) ?: [];
    }
}

// ساختار دسته‌بندی‌شده دسترسی‌های سیستم
$perm_structure = get_system_permissions_structure();

// محاسبه کل تعداد دسترسی‌ها
$total_perms_count = 0;
foreach ($perm_structure as $grp) {
    $total_perms_count += count($grp['permissions']);
}

// دریافت دسته‌بندی‌ها جهت تنظیم دسترسی به دسته‌ها
$categories = [];
try {
    $categories = api_get('/categories.php');
} catch (Exception $e) {
    // Ignore error
}

$allowed_cats = !empty($role['allowed_categories']) 
    ? (is_array($role['allowed_categories']) ? $role['allowed_categories'] : (json_decode($role['allowed_categories'], true) ?: [])) 
    : [];
?>

<div class="container-fluid px-0">
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
        <div>
            <h1 class="h3 mb-1 text-primary fw-bold">
                <i class="bi <?= ($action === 'create') ? 'bi-shield-plus' : 'bi-shield-check'; ?> me-2"></i>
                <?= ($action === 'create') ? 'ایجاد نقش جدید' : 'ویرایش دسترسی‌های نقش «' . htmlspecialchars($role['name']) . '»'; ?>
            </h1>
            <p class="text-muted small mb-0">تمامی صفحات منوی هدر و عملیات سیستم را می‌توانید به‌صورت تفکیک‌شده برای این نقش فعال یا غیرفعال نمایید.</p>
        </div>
        <div>
            <a href="roles.php" class="btn btn-outline-secondary rounded-pill px-4">
                <i class="bi bi-arrow-right me-1"></i> بازگشت به لیست نقش‌ها
            </a>
        </div>
    </div>

    <form id="roleForm" novalidate>
        <!-- اطلاعات پایه نقش -->
        <div class="card shadow-sm border-0 rounded-3 mb-4">
            <div class="card-header bg-white py-3 border-0">
                <h5 class="card-title mb-0 fw-bold text-dark">
                    <i class="bi bi-info-circle-fill text-primary me-2"></i>مشخصات عمومی نقش
                </h5>
            </div>
            <div class="card-body pt-0">
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label fw-semibold">نام نقش (فارسی) <span class="text-danger">*</span></label>
                        <input type="text" class="form-control form-control-lg" name="name" value="<?= htmlspecialchars($role['name']); ?>" required placeholder="مثال: اپراتور انبار، مسئول فروش...">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold">شناسه سیستمی (انگلیسی - Slug) <span class="text-danger">*</span></label>
                        <input type="text" class="form-control form-control-lg font-monospace" name="slug" value="<?= htmlspecialchars($role['slug']); ?>" required placeholder="مثال: operator, warehouse_manager" <?= ($role['slug'] === 'admin') ? 'readonly' : ''; ?>>
                        <div class="form-text small">شناسه انگلیسی نقش برای تمایز در سیستم (بدون فاصله).</div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold">توضیحات نقش</label>
                        <input type="text" class="form-control form-control-lg" name="description" value="<?= htmlspecialchars($role['description'] ?? ''); ?>" placeholder="توضیح مختصر درباره وظایف این نقش">
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-4">
            <!-- ستون سمت راست: دسترسی‌های تفکیک‌شده بر اساس منوی هدر -->
            <div class="col-lg-8">
                <!-- نوار ابزار جستجو و عملیات سریع دسترسی‌ها -->
                <div class="card shadow-sm border-0 rounded-3 mb-3 bg-light">
                    <div class="card-body p-3">
                        <div class="row g-2 align-items-center">
                            <div class="col-md-6">
                                <div class="position-relative">
                                    <i class="bi bi-search position-absolute top-50 start-0 translate-middle-y ms-3 text-muted"></i>
                                    <input type="text" id="permSearchInput" class="form-control ps-5 rounded-pill border-0 shadow-sm" placeholder="جستجوی سریع در دسترسی‌ها (مثلاً: اسنپ، انبار، قیمت، فاکتور...)" autocomplete="off">
                                </div>
                            </div>
                            <div class="col-md-6 text-md-end d-flex gap-2 justify-content-md-end align-items-center flex-wrap">
                                <span id="permCounterBadge" class="badge bg-primary rounded-pill px-3 py-2 fw-normal">
                                    <span id="selectedCount">0</span> از <?= $total_perms_count; ?> دسترسی انتخاب شده
                                </span>
                                <button type="button" class="btn btn-sm btn-outline-success rounded-pill px-3" onclick="toggleAllPerms(true)">
                                    <i class="bi bi-check-all me-1"></i> انتخاب همه
                                </button>
                                <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3" onclick="toggleAllPerms(false)">
                                    <i class="bi bi-x-circle me-1"></i> لغو همه
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- کارتهای گروه‌بندی دسترسی‌ها -->
                <div id="permissionsContainer">
                    <?php foreach ($perm_structure as $groupKey => $group): ?>
                        <div class="card shadow-sm border-0 rounded-3 mb-4 perm-group-card" data-group="<?= $groupKey; ?>">
                            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center flex-wrap gap-2 border-bottom">
                                <div class="d-flex align-items-center gap-2">
                                    <span class="badge <?= $group['badge_class']; ?> p-2 rounded-3">
                                        <i class="bi <?= $group['icon']; ?> fs-6"></i>
                                    </span>
                                    <div>
                                        <h6 class="mb-0 fw-bold text-dark"><?= $group['title']; ?></h6>
                                        <small class="text-muted"><?= count($group['permissions']); ?> بخش / صفحه</small>
                                    </div>
                                </div>
                                <div class="btn-group btn-group-sm">
                                    <button type="button" class="btn btn-sm btn-light border group-toggle-btn" onclick="toggleGroupPerms('<?= $groupKey; ?>', true)" title="انتخاب همه در این بخش">
                                        <i class="bi bi-check2-square text-success me-1"></i> انتخاب بخش
                                    </button>
                                    <button type="button" class="btn btn-sm btn-light border group-toggle-btn" onclick="toggleGroupPerms('<?= $groupKey; ?>', false)" title="لغو همه در این بخش">
                                        <i class="bi bi-square text-muted me-1"></i> لغو بخش
                                    </button>
                                </div>
                            </div>
                            <div class="card-body p-3">
                                <div class="row g-2">
                                    <?php foreach ($group['permissions'] as $permKey => $perm): 
                                        $isChecked = in_array($permKey, $role_perms);
                                        $isSpecialSnapp = in_array($permKey, ['snapp_orders', 'snapp_view_prices', 'snapp_view_customers']);
                                    ?>
                                        <div class="col-md-6 perm-item" data-search="<?= strtolower(htmlspecialchars($perm['label'] . ' ' . $perm['desc'] . ' ' . $permKey)); ?>">
                                            <div class="p-2 border rounded-3 h-100 perm-box <?= $isSpecialSnapp ? 'border-success-subtle bg-light-subtle' : 'bg-white'; ?>" style="transition: all 0.2s ease;">
                                                <div class="form-check d-flex align-items-start gap-2 mb-0">
                                                    <input class="form-check-input mt-1 perm-checkbox" type="checkbox" name="permissions[]" value="<?= $permKey; ?>" id="perm_<?= $permKey; ?>" data-group="<?= $groupKey; ?>" <?= $isChecked ? 'checked' : ''; ?>>
                                                    <label class="form-check-label w-100 cursor-pointer" for="perm_<?= $permKey; ?>">
                                                        <div class="d-flex align-items-center justify-content-between">
                                                            <span class="fw-bold text-dark small"><?= $perm['label']; ?></span>
                                                            <?php if ($isSpecialSnapp): ?>
                                                                <span class="badge bg-success-subtle text-success border border-success small" style="font-size: 0.68rem;">اسنپ</span>
                                                            <?php endif; ?>
                                                        </div>
                                                        <div class="text-muted small mt-1" style="font-size: 0.78rem; line-height: 1.4;">
                                                            <?= $perm['desc']; ?>
                                                        </div>
                                                    </label>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- ستون سمت چپ: محدودیت فیلدها، انبارها، سیاست شبکه، دسته‌بندی‌ها و دکمه‌های ذخیره -->
            <div class="col-lg-4">
                <!-- تنظیمات فیلدها و ماسک داده‌ها -->
                <div class="card shadow-sm border-0 rounded-3 mb-3">
                    <div class="card-header bg-dark text-white py-2">
                        <h6 class="mb-0 fw-bold"><i class="bi bi-eye-slash-fill text-warning me-2"></i>نمایش فیلدها و اختیارات عملیاتی</h6>
                    </div>
                    <div class="card-body py-2">
                        <?php foreach ($field_perms_meta as $fk => $fm): ?>
                        <div class="form-check form-switch border-bottom py-2">
                            <input class="form-check-input field-perm-switch" type="checkbox" id="fp_<?= $fk ?>" data-key="<?= $fk ?>" <?= $role_field_perms[$fk] ? 'checked' : ''; ?>>
                            <label class="form-check-label fw-bold small" for="fp_<?= $fk ?>"><?= htmlspecialchars($fm['label']); ?></label>
                            <div class="text-muted" style="font-size:0.74rem;"><?= htmlspecialchars($fm['desc']); ?></div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- محدوده انبارها -->
                <div class="card shadow-sm border-0 rounded-3 mb-3">
                    <div class="card-header bg-info-subtle py-2 d-flex justify-content-between align-items-center">
                        <h6 class="mb-0 fw-bold text-dark"><i class="bi bi-building-lock me-2"></i>محدوده انبار مجاز</h6>
                        <div class="form-check form-switch mb-0">
                            <input class="form-check-input" type="checkbox" id="whAllSwitch" <?= ($role_allowed_locs === null) ? 'checked' : ''; ?>>
                            <label class="form-check-label small fw-bold" for="whAllSwitch">همه انبارها</label>
                        </div>
                    </div>
                    <div class="card-body py-2" id="whScopeBox">
                        <?php foreach ($oms_warehouses as $wh):
                            $wCode = strtoupper((string) ($wh['code'] ?? ''));
                            $wChecked = ($role_allowed_locs === null) || in_array($wCode, $role_allowed_locs, true);
                        ?>
                        <div class="form-check py-1">
                            <input class="form-check-input wh-scope-chk" type="checkbox" value="<?= htmlspecialchars($wCode); ?>" id="wh_<?= htmlspecialchars($wCode); ?>" <?= $wChecked ? 'checked' : ''; ?> <?= ($role_allowed_locs === null) ? 'disabled' : ''; ?>>
                            <label class="form-check-label small fw-semibold" for="wh_<?= htmlspecialchars($wCode); ?>">
                                <?= htmlspecialchars(($wh['name'] ?? $wCode) . " ({$wCode})"); ?>
                            </label>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- سیاست دسترسی شبکه، قفل دستگاه و ساعات کاری -->
                <div class="card shadow-sm border-0 rounded-3 mb-3">
                    <div class="card-header bg-warning-subtle py-2">
                        <h6 class="mb-0 fw-bold text-dark"><i class="bi bi-wifi me-2"></i>سیاست دسترسی شبکه و ساعات کاری</h6>
                    </div>
                    <div class="card-body">
                        <div class="mb-2">
                            <label class="form-label small fw-bold">سیاست اتصال</label>
                            <select id="accessPolicySel" class="form-select form-select-sm" <?= ($role['slug'] === 'admin') ? 'disabled' : ''; ?>>
                                <option value="ONLINE" <?= ($role['access_policy'] ?? 'ONLINE') === 'ONLINE' ? 'selected' : ''; ?>>آنلاین (از همه جا مجاز)</option>
                                <option value="SHOP_NETWORK_ONLY" <?= ($role['access_policy'] ?? '') === 'SHOP_NETWORK_ONLY' ? 'selected' : ''; ?>>فقط شبکه فروشگاه (LAN / IP / ضربان ایجنت)</option>
                                <option value="TRUSTED_DEVICE" <?= ($role['access_policy'] ?? '') === 'TRUSTED_DEVICE' ? 'selected' : ''; ?>>فقط دستگاه تاییدشده (Trusted Device)</option>
                            </select>
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <label class="form-label small fw-bold">کد شعبه (Store Code)</label>
                                <input type="text" id="allowedStoreCode" class="form-control form-control-sm text-uppercase" dir="ltr" value="<?= htmlspecialchars((string)($role['allowed_store_code'] ?? '')); ?>" placeholder="PACHIN / PEZHVAK">
                            </div>
                            <div class="col-6 d-flex align-items-end">
                                <div class="form-check form-switch mb-1">
                                    <input class="form-check-input" type="checkbox" id="requireTrustedDeviceChk" <?= !empty($role['require_trusted_device']) ? 'checked' : ''; ?> <?= ($role['slug'] === 'admin') ? 'disabled' : ''; ?>>
                                    <label class="form-check-label small fw-bold" for="requireTrustedDeviceChk">قفل دستگاه (اختیاری)</label>
                                </div>
                            </div>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-bold">لیست آی‌پی / CIDR مجاز ثابت (جداشده با کاما یا خط جدید)</label>
                            <textarea id="allowedStaticIps" class="form-control form-control-sm font-monospace" rows="2" dir="ltr" placeholder="5.120.10.25, 185.10.20.0/24"><?= htmlspecialchars((string)($role['allowed_static_ips'] ?? '')); ?></textarea>
                        </div>
                        <div class="border-top pt-2 mt-2">
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" id="workHoursEnabledChk" <?= !empty($role['work_hours_enabled']) ? 'checked' : ''; ?> <?= ($role['slug'] === 'admin') ? 'disabled' : ''; ?>>
                                <label class="form-check-label small fw-bold" for="workHoursEnabledChk">محدودیت ساعات کاری (به وقت تهران)</label>
                            </div>
                            <div class="row g-2">
                                <div class="col-6">
                                    <label class="form-label small">شروع</label>
                                    <input type="time" id="workHoursStart" class="form-control form-control-sm" value="<?= htmlspecialchars(substr((string)($role['work_hours_start'] ?? ''), 0, 5)); ?>">
                                </div>
                                <div class="col-6">
                                    <label class="form-label small">پایان</label>
                                    <input type="time" id="workHoursEnd" class="form-control form-control-sm" value="<?= htmlspecialchars(substr((string)($role['work_hours_end'] ?? ''), 0, 5)); ?>">
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- دسترسی به دسته‌بندی‌ها -->
                <div class="card shadow-sm border-0 rounded-3 mb-4">
                    <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                        <div class="d-flex align-items-center gap-2">
                            <i class="bi bi-tags-fill text-warning fs-5"></i>
                            <h6 class="mb-0 fw-bold">دسترسی به دسته‌بندی‌ها</h6>
                        </div>
                        <div class="btn-group btn-group-sm">
                            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="toggleAllCats(true)" title="انتخاب همه">همه</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="toggleAllCats(false)" title="لغو همه">هیچکدام</button>
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="alert alert-warning-subtle text-warning-emphasis small py-2 px-3 rounded-3 mb-3 border-0">
                            <i class="bi bi-info-circle me-1"></i>
                            چنانچه هیچ دسته‌ای انتخاب نشود، این نقش به <b>تمام دسته‌بندی‌ها</b> دسترسی خواهد داشت.
                        </div>

                        <div class="mb-2">
                            <input type="text" id="catSearchInput" class="form-control form-control-sm rounded-pill" placeholder="فیلتر دسته‌بندی‌ها...">
                        </div>

                        <div id="categoriesList" style="max-height: 380px; overflow-y: auto;" class="p-1 border rounded-3 bg-light">
                            <?php if (!empty($categories)): ?>
                                <?php foreach ($categories as $cat): 
                                    $catChecked = is_array($allowed_cats) && in_array($cat['id'], $allowed_cats);
                                ?>
                                    <div class="form-check p-2 border-bottom cat-item" data-cat-name="<?= strtolower(htmlspecialchars($cat['name'])); ?>">
                                        <input class="form-check-input cat-checkbox ms-2" type="checkbox" name="allowed_categories[]" value="<?= $cat['id']; ?>" id="cat_<?= $cat['id']; ?>" <?= $catChecked ? 'checked' : ''; ?>>
                                        <label class="form-check-label w-100 cursor-pointer small fw-semibold" for="cat_<?= $cat['id']; ?>">
                                            <?= htmlspecialchars($cat['name']); ?>
                                        </label>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div class="text-muted text-center py-4 small">دسته‌بندی یافت نشد.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="card-footer bg-white border-top p-3">
                        <div class="d-grid gap-2">
                            <button type="submit" class="btn btn-success btn-lg rounded-pill shadow-sm" id="saveRoleBtn">
                                <i class="bi bi-check-lg me-1"></i> ذخیره تغییرات نقش
                            </button>
                            <a href="roles.php" class="btn btn-light rounded-pill border">
                                انصراف و بازگشت
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </form>
</div>

<style>
.cursor-pointer { cursor: pointer; }
.perm-box:hover {
    border-color: #0d6efd !important;
    background-color: #f8faff !important;
}
.perm-checkbox:checked + label .text-dark {
    color: #0d6efd !important;
}
</style>

<script>
// به‌روزرسانی شمارنده دسترسی‌های انتخاب‌شده
function updateSelectedCounter() {
    const total = document.querySelectorAll('.perm-checkbox').length;
    const checked = document.querySelectorAll('.perm-checkbox:checked').length;
    const counterEl = document.getElementById('selectedCount');
    if (counterEl) counterEl.textContent = checked;
}

// انتخاب یا لغو همه دسترسی‌ها
function toggleAllPerms(check) {
    document.querySelectorAll('.perm-checkbox').forEach(cb => {
        // اگر آیتم در فیلتر پنهان نیست یا در حالت کلی
        const parent = cb.closest('.perm-item');
        if (!parent || parent.style.display !== 'none') {
            cb.checked = check;
        }
    });
    updateSelectedCounter();
}

// انتخاب یا لغو دسترسی‌های یک گروه خاص
function toggleGroupPerms(groupKey, check) {
    document.querySelectorAll(`.perm-checkbox[data-group="${groupKey}"]`).forEach(cb => {
        const parent = cb.closest('.perm-item');
        if (!parent || parent.style.display !== 'none') {
            cb.checked = check;
        }
    });
    updateSelectedCounter();
}

// انتخاب یا لغو همه دسته‌بندی‌ها
function toggleAllCats(check) {
    document.querySelectorAll('.cat-checkbox').forEach(cb => {
        const parent = cb.closest('.cat-item');
        if (!parent || parent.style.display !== 'none') {
            cb.checked = check;
        }
    });
}

// فیلتر آنی دسترسی‌ها
document.getElementById('permSearchInput').addEventListener('input', function() {
    const q = this.value.trim().toLowerCase();
    document.querySelectorAll('.perm-group-card').forEach(card => {
        let hasVisibleChild = false;
        card.querySelectorAll('.perm-item').forEach(item => {
            const searchData = item.getAttribute('data-search') || '';
            if (q === '' || searchData.includes(q)) {
                item.style.display = '';
                hasVisibleChild = true;
            } else {
                item.style.display = 'none';
            }
        });
        card.style.display = hasVisibleChild ? '' : 'none';
    });
});

// فیلتر آنی دسته‌بندی‌ها
document.getElementById('catSearchInput').addEventListener('input', function() {
    const q = this.value.trim().toLowerCase();
    document.querySelectorAll('.cat-item').forEach(item => {
        const catName = item.getAttribute('data-cat-name') || '';
        if (q === '' || catName.includes(q)) {
            item.style.display = '';
        } else {
            item.style.display = 'none';
        }
    });
});

// اتصال لیسنر به همه چک‌باکس‌ها جهت شمارش زنده
document.querySelectorAll('.perm-checkbox').forEach(cb => {
    cb.addEventListener('change', updateSelectedCounter);
});

// مقداردهی اولیه شمارنده
updateSelectedCounter();

// کنترل همه‌انبارها
document.getElementById('whAllSwitch')?.addEventListener('change', function() {
    document.querySelectorAll('.wh-scope-chk').forEach(cb => {
        cb.disabled = this.checked;
        if (this.checked) cb.checked = true;
    });
});

// ارسال فرم
document.getElementById('roleForm').addEventListener('submit', async function(e) {
    e.preventDefault();
    const saveBtn = document.getElementById('saveRoleBtn');
    const originalBtnText = saveBtn.innerHTML;
    saveBtn.disabled = true;
    saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>در حال ذخیره...';

    const formData = new FormData(this);
    
    // جمع‌آوری دسترسی‌ها
    const perms = [];
    this.querySelectorAll('input[name="permissions[]"]:checked').forEach(cb => perms.push(cb.value));
    
    // جمع‌آوری دسته‌بندی‌های مجاز
    const cats = [];
    this.querySelectorAll('input[name="allowed_categories[]"]:checked').forEach(cb => cats.push(cb.value));

    // جمع‌آوری فیلدهای نمایش و اختیارات
    const fieldPerms = {};
    document.querySelectorAll('.field-perm-switch').forEach(sw => {
        fieldPerms[sw.dataset.key] = sw.checked;
    });

    // جمع‌آوری محدوده انبارها
    const whAll = document.getElementById('whAllSwitch')?.checked;
    let allowedLocs = null;
    if (!whAll) {
        allowedLocs = [];
        document.querySelectorAll('.wh-scope-chk:checked').forEach(cb => allowedLocs.push(cb.value));
    }

    const payload = {
        name: formData.get('name'),
        slug: formData.get('slug'),
        description: formData.get('description'),
        permissions: perms,
        field_permissions: fieldPerms,
        allowed_categories: cats,
        allowed_location_codes: allowedLocs,
        access_policy: document.getElementById('accessPolicySel')?.value || 'ONLINE',
        allowed_store_code: document.getElementById('allowedStoreCode')?.value.trim() || null,
        allowed_static_ips: document.getElementById('allowedStaticIps')?.value.trim() || null,
        require_trusted_device: document.getElementById('requireTrustedDeviceChk')?.checked ? 1 : 0,
        work_hours_enabled: document.getElementById('workHoursEnabledChk')?.checked ? 1 : 0,
        work_hours_start: document.getElementById('workHoursStart')?.value || null,
        work_hours_end: document.getElementById('workHoursEnd')?.value || null,
    };

    const method = '<?= ($action === 'create') ? 'POST' : 'PUT'; ?>';
    const url = '<?= API_BASE_URL; ?>/roles.php<?= ($id) ? "?id=$id" : ""; ?>';

    try {
        const res = await fetch(url, {
            method: method,
            headers: {
                'Content-Type': 'application/json',
                'X-Api-Key': '<?= UI_API_KEY; ?>'
            },
            body: JSON.stringify(payload)
        });
        
        const data = await res.json();
        if (res.ok) {
            showToast('نقش و سطوح دسترسی با موفقیت ذخیره شد.');
            setTimeout(() => { window.location.href = 'roles.php'; }, 650);
        } else {
            showToast('خطا: ' + (data.message || 'خطای ناشناخته'), 'error');
            saveBtn.disabled = false;
            saveBtn.innerHTML = originalBtnText;
        }
    } catch (err) {
        console.error(err);
        showToast('خطای ارتباط با سرور.', 'error');
        saveBtn.disabled = false;
        saveBtn.innerHTML = originalBtnText;
    }
});
</script>

<?php require_once 'includes/footer.php'; ?>
