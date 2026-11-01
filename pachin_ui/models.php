<?php
$page_title = "مدیریت مدل‌ها";
require_once 'includes/header.php';
require_once 'api_client.php';

$error_message = null;

// Display feedback message from session
if (isset($_SESSION['message'])) {
    echo "<div class='alert alert-{$_SESSION['message_type']}'>{$_SESSION['message']}</div>";
    unset($_SESSION['message']);
    unset($_SESSION['message_type']);
}

// Get parameters from query string
$selected_category_id = isset($_GET['category_id']) ? (int)$_GET['category_id'] : 0;
$selected_brand_id = isset($_GET['brand_id']) ? (int)$_GET['brand_id'] : 0;
$search_query = isset($_GET['search']) ? trim($_GET['search']) : '';

$categories = [];
$brands = [];
$brand_map = [];
$models = [];
$latest_models = [];

try {
    // 1. Fetch Categories
    $categories = api_get('/categories.php') ?? [];

    // 2. Fetch Brands (Filtered by Category if selected)
    $brand_params = [];
    if ($selected_category_id) {
        $brand_params['category_id'] = $selected_category_id;
    }
    $brands = api_get('/brands.php', $brand_params) ?? [];
    
    // Create map for quick lookup (useful for displaying brand names in lists)
    if (!empty($brands)) {
        $brand_map = array_column($brands, 'name', 'id');
    }

    // 3. Fetch Models
    // Logic: 
    // - If Search is present: Search models (optionally filtered by brand)
    // - Else if Brand is selected: Show models for that brand
    // - Else: Show latest models
    
    if ($search_query) {
        // TODO: The backend API /models.php needs to support 'search' parameter. 
        // Assuming it does or we will just list all and filter in PHP for now if API is limited, 
        // BUT best practice is API search. Let's try sending 'search' param.
        // If selected_brand_id is present, we filter by it too.
        $params = ['search' => $search_query];
        if ($selected_brand_id) {
            $params['brand_id'] = $selected_brand_id;
        }
        $models = api_get('/models.php', $params) ?? [];
        
    } elseif ($selected_brand_id) {
        $models = api_get('/models.php?brand_id=' . $selected_brand_id) ?? [];
        
    } else {
        // Fetch latest models if no specific filter is active
        $latest_models = api_get('/models.php?latest=true&limit=10') ?? [];
        // We need a full brand map for latest models if they can belong to ANY brand
        // The previous $brands fetch might be filtered by category. 
        // If we are showing latest models from ALL categories, we need map for ALL brands.
        // However, for performance, maybe just show ID if map missing, or fetch all brands if $latest_models not empty.
        if (empty($brand_map)) {
             $all_brands = api_get('/brands.php') ?? [];
             $brand_map = array_column($all_brands, 'name', 'id');
        }
    }

} catch (Exception $e) {
    $error_message = "خطا در دریافت اطلاعات از سرور: " . $e->getMessage();
}

?>

<h1 class="mb-4"><?php echo $page_title; ?></h1>

<?php if ($error_message): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($error_message) ?></div>
<?php endif; ?>

<!-- Filter & Search Form -->
<div class="card mb-4 bg-light">
    <div class="card-body">
        <form action="models.php" method="GET" class="row g-3">
            <!-- Category Filter -->
            <div class="col-md-3">
                <label for="category_id" class="form-label fw-bold">۱. دسته‌بندی</label>
                <select name="category_id" id="category_id" class="form-select" onchange="this.form.submit()">
                    <option value="">-- همه --</option>
                    <?php foreach ($categories as $category): ?>
                        <option value="<?= $category['id']; ?>" <?= ($selected_category_id == $category['id']) ? 'selected' : ''; ?>>
                            <?= htmlspecialchars($category['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Brand Filter -->
            <div class="col-md-3">
                <label for="brand_id" class="form-label fw-bold">۲. برند</label>
                <select name="brand_id" id="brand_id" class="form-select" onchange="this.form.submit()">
                    <option value="">-- همه برندها --</option>
                    <?php foreach ($brands as $brand): ?>
                        <option value="<?= $brand['id']; ?>" <?= ($selected_brand_id == $brand['id']) ? 'selected' : ''; ?>>
                            <?= htmlspecialchars($brand['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Search Box -->
            <div class="col-md-4">
                <label for="search" class="form-label fw-bold">جستجو</label>
                <div class="input-group">
                    <input type="text" name="search" id="search" class="form-control" placeholder="نام مدل..." value="<?= htmlspecialchars($search_query); ?>">
                    <button type="submit" class="btn btn-primary"><i class="bi bi-search"></i></button>
                </div>
            </div>

            <!-- Reset Button -->
            <div class="col-md-2 d-flex align-items-end">
                <a href="models.php" class="btn btn-outline-secondary w-100">پاک کردن فیلتر</a>
            </div>
        </form>
    </div>
</div>

<!-- Results: Latest Models (if no filter) -->
<?php if (!$selected_brand_id && !$search_query && !empty($latest_models)): ?>
    <div class="card mb-4">
        <div class="card-header">۱۰ مدل آخر اضافه شده</div>
        <div class="card-body">
            <table class="table table-striped table-hover align-middle">
                <thead>
                    <tr>
                        <th>شناسه</th>
                        <th>نام</th>
                        <th>برند</th>
                        <th>کد</th>
                        <th>عملیات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($latest_models as $model):
                        $brand_name = $brand_map[$model['brand_id']] ?? 'نامشخص';
                    ?>
                        <tr>
                            <td><?= htmlspecialchars($model['id']); ?></td>
                            <td><?= htmlspecialchars($model['name']); ?></td>
                            <td><span class="badge bg-info text-dark"><?= htmlspecialchars($brand_name); ?></span></td>
                            <td><?= htmlspecialchars($model['code']); ?></td>
                            <td>
                                <a href="model_form.php?action=edit&id=<?= $model['id']; ?>" class="btn btn-sm btn-warning">ویرایش</a>
                                <form action="model_action.php" method="POST" class="d-inline" onsubmit="return confirm('آیا از حذف این مدل مطمئن هستید؟');">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= $model['id']; ?>">
                                    <input type="hidden" name="brand_id" value="<?= $model['brand_id']; ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">حذف</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<!-- Results: Filtered Models -->
<?php if ($selected_brand_id || $search_query): ?>
    <?php if ($selected_brand_id): ?>
        <div class="mb-4 text-end">
            <a href="model_form.php?action=create&brand_id=<?= $selected_brand_id; ?>" class="btn btn-success">
                <i class="bi bi-plus-lg"></i> افزودن مدل جدید به این برند
            </a>
        </div>
    <?php endif; ?>

    <!-- Models List -->
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <span>لیست مدل‌ها</span>
            <?php if($search_query): ?>
                <span class="badge bg-warning text-dark">نتایج جستجو برای: <?= htmlspecialchars($search_query); ?></span>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <table class="table table-striped table-hover align-middle">
                <thead>
                    <tr>
                        <th>شناسه</th>
                        <th>نام</th>
                        <?php if(!$selected_brand_id): ?><th>برند</th><?php endif; ?>
                        <th>کد</th>
                        <th>عملیات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($models)): ?>
                        <?php foreach ($models as $model): ?>
                            <tr>
                                <td><?= htmlspecialchars($model['id']); ?></td>
                                <td><strong><?= htmlspecialchars($model['name']); ?></strong></td>
                                <?php if(!$selected_brand_id): ?>
                                    <td><span class="badge bg-info text-dark"><?= htmlspecialchars($brand_map[$model['brand_id']] ?? $model['brand_id']); ?></span></td>
                                <?php endif; ?>
                                <td><span class="badge bg-secondary"><?= htmlspecialchars($model['code']); ?></span></td>
                                <td>
                                    <a href="model_form.php?action=edit&id=<?= $model['id']; ?>" class="btn btn-sm btn-warning">ویرایش</a>
                                    <form action="model_action.php" method="POST" class="d-inline" onsubmit="return confirm('آیا از حذف این مدل مطمئن هستید؟');">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= $model['id']; ?>">
                                        <input type="hidden" name="brand_id" value="<?= $model['brand_id']; ?>">
                                        <button type="submit" class="btn btn-sm btn-danger">حذف</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="<?= ($selected_brand_id) ? 4 : 5; ?>" class="text-center text-muted py-4">مدلی یافت نشد.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php require_once 'includes/footer.php'; ?>
