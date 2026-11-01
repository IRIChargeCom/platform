<?php
$page_title = "فرم برند";
require_once 'includes/header.php';

$action = $_GET['action'] ?? 'create';
$brand_id = $_GET['id'] ?? null;

// مقادیر پیش‌فرض برای فرم ایجاد
$brand = [
    'id' => '',
    'name' => '',
    'code' => '',
    'category_id' => null
];

// دریافت لیست دسته‌بندی‌ها برای نمایش در dropdown
$categories_result = call_api('GET', '/categories.php');
$categories = $categories_result['body'] ?? [];

// اگر در حالت ویرایش هستیم، اطلاعات برند را دریافت کن
if ($action === 'edit' && $brand_id) {
    $page_title = "ویرایش برند";
    $brand_result = call_api('GET', '/brands.php?id=' . $brand_id);
    if ($brand_result['status_code'] == 200 && !empty($brand_result['body'])) {
        $brand = $brand_result['body'];
    }
} else {
    $page_title = "افزودن برند جدید";
}

?>

<h1 class="mb-4"><?php echo $page_title; ?></h1>

<div class="card">
    <div class="card-body">
        <form action="brand_action.php" method="POST">
            <input type="hidden" name="action" value="<?php echo $action; ?>">
            <?php if ($brand_id): ?>
                <input type="hidden" name="id" value="<?php echo $brand_id; ?>">
            <?php endif; ?>

            <div class="mb-3">
                <label for="name" class="form-label">نام برند</label>
                <input type="text" class="form-control" id="name" name="name" value="<?php echo htmlspecialchars($brand['name']); ?>" required>
            </div>

            <div class="mb-3">
                <label for="code" class="form-label">کد برند</label>
                <input type="text" class="form-control" id="code" name="code" value="<?php echo htmlspecialchars($brand['code']); ?>" required>
            </div>

            <div class="mb-3">
                <label for="category_id" class="form-label">دسته‌بندی</label>
                <select class="form-select" id="category_id" name="category_id" required>
                    <option value="">یک دسته‌بندی انتخاب کنید</option>
                    <?php foreach ($categories as $category): ?>
                        <option value="<?php echo $category['id']; ?>" <?php echo ($brand['category_id'] == $category['id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($category['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <button type="submit" class="btn btn-primary">ذخیره</button>
            <a href="brands.php" class="btn btn-secondary">انصراف</a>
        </form>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
