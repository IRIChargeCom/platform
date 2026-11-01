<?php
// pachin_ui/role_form.php
$page_title = "فرم نقش کاربری";
require_once 'includes/header.php';
require_once 'api_client.php';

$action = $_GET['action'] ?? 'create';
$id = $_GET['id'] ?? null;

$role = [
    'name' => '',
    'slug' => '',
    'description' => '',
    'permissions' => []
];

if ($action === 'edit' && $id) {
    try {
        $role = api_get('/roles.php?id=' . $id);
    } catch (Exception $e) {
        echo "<div class='alert alert-danger'>خطا: " . $e->getMessage() . "</div>";
    }
}

// تعریف تمام دسترسی‌های ممکن سیستم (باید با migrate_rbac.php هماهنگ باشد + موارد جدید)
// این لیست را می‌توانید بعداً از یک فایل کانفیگ یا دیتابیس بخوانید
$system_permissions = [
    'dashboard_view' => 'مشاهده داشبورد',
    'product_create' => 'ایجاد محصول جدید',
    'product_edit' => 'ویرایش محصولات',
    'product_delete' => 'حذف محصولات',
    'product_search' => 'جستجو و مشاهده محصولات',
    'bulk_operations' => 'منوی عملیات گروهی',
    'bulk_entry' => 'ثبت ورودی گروهی (ماتریسی)',
    'stock_adjust' => 'اصلاح موجودی',
    'price_update' => 'آپدیت گروهی قیمت',
    'price_settings_manage' => 'مدیریت اصول و فرمول‌های قیمت‌گذاری (دسته‌بندی و برند)',
    'price_mapping_manage' => 'مدیریت مپینگ نام‌ها و تطبیق سایزهای ترکیبی',
    'base_info_manage' => 'مدیریت اطلاعات پایه (برند، مدل، رنگ...)',
    'category_manage' => 'مدیریت دسته‌بندی‌ها',
    'warehouse_manage' => 'مدیریت انبارها',
    'settings_manage' => 'منوی اتصالات و تنظیمات',
    'users_manage' => 'مدیریت کاربران و نقش‌ها',
    'logs_view' => 'مشاهده لاگ‌ها',
    'orders_manage' => 'مدیریت سفارشات',
    'view_purchase_price' => 'مشاهده قیمت خرید',
    'snapp_view_prices' => 'تحویل اسنپ: مشاهده قیمت‌های فروش و فاکتور',
    'snapp_view_customers' => 'تحویل اسنپ: مشاهده جدول بانک مشتریان و دانلود اکسل'
];

// Fetch Categories for Permission
$categories = [];
try {
    $categories = api_get('/categories.php');
} catch (Exception $e) {
    // Ignore error
}

// Decode allowed_categories from role if exists
$allowed_cats = !empty($role['allowed_categories']) ? $role['allowed_categories'] : []; 
?>

<h1 class="mb-4"><?php echo ($action === 'create') ? 'ایجاد نقش جدید' : 'ویرایش نقش ' . htmlspecialchars($role['name']); ?></h1>

<div class="card shadow-sm mb-5">
    <div class="card-body">
        <form id="roleForm">
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label">نام نقش (فارسی)</label>
                    <input type="text" class="form-control" name="name" value="<?= htmlspecialchars($role['name']); ?>" required placeholder="مثال: انباردار">
                </div>
                <div class="col-md-6">
                    <label class="form-label">شناسه (انگلیسی - Slug)</label>
                    <input type="text" class="form-control" name="slug" value="<?= htmlspecialchars($role['slug']); ?>" required placeholder="ex: inventory_manager" <?= ($role['slug'] === 'admin') ? 'readonly' : ''; ?>>
                </div>
                <div class="col-12">
                    <label class="form-label">توضیحات</label>
                    <input type="text" class="form-control" name="description" value="<?= htmlspecialchars($role['description']); ?>">
                </div>
            </div>

            <hr class="my-4">
            <div class="row">
                <div class="col-md-8">
                    <h5 class="mb-3 text-primary">دسترسی‌های سیستمی</h5>
                    <div class="row">
                        <?php foreach ($system_permissions as $key => $label): ?>
                            <div class="col-md-6 mb-2">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="permissions[]" value="<?= $key; ?>" id="perm_<?= $key; ?>" 
                                        <?= in_array($key, $role['permissions']) ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="perm_<?= $key; ?>">
                                        <?= $label; ?>
                                    </label>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="col-md-4 border-start">
                    <h5 class="mb-3 text-warning">دسترسی به دسته‌بندی‌ها</h5>
                    <div class="alert alert-light small mb-2">
                        اگر هیچ موردی انتخاب نشود، به <b>همه</b> دسته‌بندی‌ها دسترسی خواهد داشت.
                    </div>
                    <div style="max-height: 300px; overflow-y: auto;">
                        <?php foreach ($categories as $cat): ?>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="allowed_categories[]" value="<?= $cat['id']; ?>" id="cat_<?= $cat['id']; ?>"
                                    <?= (is_array($allowed_cats) && in_array($cat['id'], $allowed_cats)) ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="cat_<?= $cat['id']; ?>">
                                    <?= htmlspecialchars($cat['name']); ?>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <div class="mt-4 text-end">
                <a href="roles.php" class="btn btn-secondary">انصراف</a>
                <button type="submit" class="btn btn-success px-5">ذخیره</button>
            </div>
        </form>
    </div>
</div>

<script>
document.getElementById('roleForm').addEventListener('submit', async function(e) {
    e.preventDefault();
    const formData = new FormData(this);
    
    // Collect permissions
    const perms = [];
    this.querySelectorAll('input[name="permissions[]"]:checked').forEach(cb => perms.push(cb.value));
    
    // Collect allowed categories
    const cats = [];
    this.querySelectorAll('input[name="allowed_categories[]"]:checked').forEach(cb => cats.push(cb.value));

    const payload = {
        name: formData.get('name'),
        slug: formData.get('slug'),
        description: formData.get('description'),
        permissions: perms,
        allowed_categories: cats // Send categories to API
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
            alert('عملیات با موفقیت انجام شد.');
            window.location.href = 'roles.php';
        } else {
            alert('خطا: ' + (data.message || 'Unknown error'));
        }
    } catch (err) {
        console.error(err);
        alert('خطای شبکه.');
    }
});
</script>

<?php require_once 'includes/footer.php'; ?>