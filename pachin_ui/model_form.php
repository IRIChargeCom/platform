<?php
$page_title = "فرم مدل";
require_once 'includes/header.php';

$action = $_GET['action'] ?? 'create';
$model_id = $_GET['id'] ?? null;
$brand_id = $_GET['brand_id'] ?? null;

$model = ['id' => '', 'name' => '', 'code' => '', 'brand_id' => $brand_id];

if ($action === 'edit' && $model_id) {
    $page_title = "ویرایش مدل";
    $result = call_api('GET', '/models.php?id=' . $model_id);
    if ($result['status_code'] == 200 && !empty($result['body'])) {
        $model = $result['body'];
    }
} else {
    $page_title = "افزودن مدل جدید";
}

// Fetch brands for dropdown if needed
$brands_result = call_api('GET', '/brands.php');
$brands = ($brands_result['status_code'] == 200) ? $brands_result['body'] : [];
?>

<h1 class="mb-4"><?php echo $page_title; ?></h1>

<div class="card">
    <div class="card-body">
        <form action="model_action.php" method="POST">
            <input type="hidden" name="action" value="<?php echo $action; ?>">
            <?php if ($model_id): ?>
                <input type="hidden" name="id" value="<?php echo $model_id; ?>">
            <?php endif; ?>

            <div class="mb-3">
                <label for="brand_id" class="form-label">برند</label>
                <select id="brand_id" name="brand_id" class="form-select" required>
                    <option value="">یک برند را انتخاب کنید</option>
                    <?php foreach ($brands as $brand): ?>
                        <option value="<?php echo $brand['id']; ?>" <?php echo ($model['brand_id'] == $brand['id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($brand['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="mb-3">
                <label for="name" class="form-label">نام مدل</label>
                <input type="text" class="form-control" id="name" name="name" value="<?php echo htmlspecialchars($model['name']); ?>" required>
            </div>

            <div class="mb-3">
                <label for="code" class="form-label">کد مدل</label>
                <input type="text" class="form-control" id="code" name="code" value="<?php echo htmlspecialchars($model['code']); ?>">
            </div>

            <button type="submit" class="btn btn-primary">ذخیره</button>
            <a href="models.php?brand_id=<?php echo $model['brand_id']; ?>" class="btn btn-secondary">انصراف</a>
        </form>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
