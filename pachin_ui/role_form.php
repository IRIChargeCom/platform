<?php
// pachin_ui/role_form.php
$page_title = "فرم نقش کاربری و تنظیم دسترسی‌ها";
require_once 'includes/header.php';
require_once 'api_client.php';
require_once __DIR__ . '/includes/permissions_config.php';

// کنترل دسترسی
$user_perms = $_SESSION['user_permissions'] ?? [];
$user_role_slug = $_SESSION['user_role'] ?? '';
if (!in_array('roles_manage', $user_perms) && !in_array('users_manage', $user_perms) && $user_role_slug !== 'admin') {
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
    'allowed_categories' => []
];

if ($action === 'edit' && $id) {
    try {
        $role = api_get('/roles.php?id=' . $id);
    } catch (Exception $e) {
        echo "<div class='alert alert-danger'>خطا: " . htmlspecialchars($e->getMessage()) . "</div>";
    }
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

            <!-- ستون سمت چپ: محدودیت دسته‌بندی‌ها و دکمه‌های ذخیره -->
            <div class="col-lg-4">
                <!-- دسترسی به دسته‌بندی‌ها -->
                <div class="card shadow-sm border-0 rounded-3 mb-4 sticky-top" style="top: 85px; z-index: 10;">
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

    const payload = {
        name: formData.get('name'),
        slug: formData.get('slug'),
        description: formData.get('description'),
        permissions: perms,
        allowed_categories: cats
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
            alert('نقش و سطوح دسترسی با موفقیت ذخیره شد.');
            window.location.href = 'roles.php';
        } else {
            alert('خطا: ' + (data.message || 'خطای ناشناخته'));
            saveBtn.disabled = false;
            saveBtn.innerHTML = originalBtnText;
        }
    } catch (err) {
        console.error(err);
        alert('خطای ارتباط با سرور.');
        saveBtn.disabled = false;
        saveBtn.innerHTML = originalBtnText;
    }
});
</script>

<?php require_once 'includes/footer.php'; ?>
