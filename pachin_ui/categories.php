<?php
$page_title = "مدیریت دسته‌بندی‌ها";
require_once 'includes/header.php';
require_once 'api_client.php';

// کنترل دسترسی
if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    echo '<div class="alert alert-danger mt-3">دسترسی غیرمجاز. این صفحه مخصوص مدیر سیستم است.</div>';
    require_once 'includes/footer.php';
    exit();
}

if (isset($_SESSION['message'])) {
    echo "<div class='alert alert-{$_SESSION['message_type']} alert-dismissible fade show' role='alert'>
            {$_SESSION['message']}
            <button type='button' class='btn-close' data-bs-dismiss='alert'></button>
          </div>";
    unset($_SESSION['message']);
    unset($_SESSION['message_type']);
}

$treeCategories = [];
$flatCategories = [];
$error_message = null;

try {
    // دریافت ساختار درختی و لیست فلت
    $treeCategories = api_get('/categories.php?tree=1') ?? [];
    $flatCategories = api_get('/categories.php') ?? [];
} catch (Exception $e) {
    $error_message = "خطا در برقراری ارتباط با سرور: " . $e->getMessage();
}

// نگاشت شناسه‌ها به نام دسته جهت نمایش سریع والد
$catNamesMap = [];
foreach ($flatCategories as $fc) {
    $catNamesMap[$fc['id']] = $fc['name'];
}
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h1 class="h3 mb-1"><?php echo $page_title; ?></h1>
        <p class="text-muted mb-0">مدیریت ساختار درختی، مشخصات سئو و فیلترهای هر دسته‌بندی</p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <!-- گزارش پیگیری تطبیق ووکامرس -->
        <a href="woo_category_sync_logs.php" class="btn btn-outline-info">
            <i class="bi bi-journal-check me-1"></i> لاگ تطبیق ووکامرس
        </a>
        <!-- دکمه انتقال محصولات -->
        <button type="button" class="btn btn-outline-warning" data-bs-toggle="modal" data-bs-target="#moveProductsModal">
            <i class="bi bi-arrow-left-right me-1"></i> انتقال کالاها بین دسته‌ها
        </button>
        <!-- مدیریت تگ‌ها -->
        <a href="tags.php" class="btn btn-outline-secondary">
            <i class="bi bi-tags me-1"></i> مدیریت تگ‌ها و فیلترها
        </a>
        <!-- افزودن دسته جدید -->
        <a href="category_form.php?action=create" class="btn btn-primary">
            <i class="bi bi-plus-lg me-1"></i> افزودن دسته‌بندی جدید
        </a>
    </div>
</div>

<?php if ($error_message): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($error_message) ?></div>
<?php endif; ?>

<!-- جدول درختی دسته‌بندی‌ها -->
<div class="card shadow-sm border-0 mb-4">
    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
        <span class="fw-bold">ساختار سلسله‌مراتبی دسته‌بندی‌ها</span>
        <span class="badge bg-primary"><?= count($flatCategories) ?> دسته تعریف‌شده</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th style="width: 80px;">شناسه</th>
                        <th>نام دسته‌بندی (ساختار درختی)</th>
                        <th>والد (Parent)</th>
                        <th>آدرس سئو (Slug)</th>
                        <th>سئو NoIndex</th>
                        <th>وضعیت</th>
                        <th style="width: 220px;" class="text-center">عملیات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($treeCategories)): ?>
                        <?php 
                        // تابع بازگشتی برای نمایش ردیف‌های جدول به صورت درختی
                        function renderCategoryRows($categories, $catNamesMap, $depth = 0) {
                            foreach ($categories as $cat) {
                                $indent = $depth * 28;
                                $isChild = $depth > 0;
                                ?>
                                <tr>
                                    <td class="text-muted fw-bold">#<?= htmlspecialchars($cat['id']); ?></td>
                                    <td>
                                        <div style="padding-right: <?= $indent ?>px;" class="d-flex align-items-center">
                                            <?php if ($isChild): ?>
                                                <i class="bi bi-arrow-return-left text-muted me-2"></i>
                                            <?php else: ?>
                                                <i class="bi bi-folder2-open text-primary me-2 fs-5"></i>
                                            <?php endif; ?>
                                            <div>
                                                <span class="fw-bold text-dark <?= $isChild ? 'fs-6' : 'fs-5' ?>">
                                                    <?= htmlspecialchars($cat['name']); ?>
                                                </span>
                                                <?php if (!empty($cat['form_schema'])): ?>
                                                    <span class="badge bg-info-subtle text-info border ms-1" title="دارای تنظیمات اختصاصی فرم محصول"><i class="bi bi-ui-checks-grid"></i> فرم اختصاصی</span>
                                                <?php endif; ?>
                                                <?php if (!empty($cat['meta_title'])): ?>
                                                    <small class="text-muted d-block" style="font-size: 0.78rem;">
                                                        <?= htmlspecialchars($cat['meta_title']); ?>
                                                    </small>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if (!empty($cat['parent_id']) && isset($catNamesMap[$cat['parent_id']])): ?>
                                            <span class="badge bg-light text-dark border">
                                                <?= htmlspecialchars($catNamesMap[$cat['parent_id']]) ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary-subtle text-secondary">دسته اصلی</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($cat['slug'])): ?>
                                            <code class="text-muted small" dir="ltr"><?= htmlspecialchars($cat['slug']); ?></code>
                                        <?php else: ?>
                                            <span class="text-muted small">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($cat['seo_noindex'])): ?>
                                            <span class="badge bg-danger-subtle text-danger border border-danger">NoIndex</span>
                                        <?php else: ?>
                                            <span class="badge bg-success-subtle text-success">Index</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (isset($cat['is_active']) && $cat['is_active'] == 0): ?>
                                            <span class="badge bg-secondary">غیرفعال</span>
                                        <?php else: ?>
                                            <span class="badge bg-success">فعال</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <!-- دکمه افزودن زیردسته مستقیم -->
                                        <a href="category_form.php?action=create&parent_id=<?= $cat['id']; ?>" 
                                           class="btn btn-sm btn-outline-success me-1" title="افزودن زیردسته برای این شاخه">
                                            <i class="bi bi-plus"></i> زیردسته
                                        </a>
                                        <!-- دکمه ویرایش -->
                                        <a href="category_form.php?action=edit&id=<?= $cat['id']; ?>" 
                                           class="btn btn-sm btn-outline-warning me-1" title="ویرایش">
                                            <i class="bi bi-pencil"></i>
                                        </a>
                                        <!-- دکمه حذف -->
                                        <form action="category_action.php" method="POST" class="d-inline" 
                                              onsubmit="return confirm('آیا از حذف این دسته‌بندی مطمئن هستید؟ (در صورت داشتن کالا، کالاها حذف نمی‌شوند ولی ابتدا باید آن‌ها را منتقل کنید)');">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="id" value="<?= $cat['id']; ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="حذف">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                                <?php
                                if (!empty($cat['children'])) {
                                    renderCategoryRows($cat['children'], $catNamesMap, $depth + 1);
                                }
                            }
                        }
                        renderCategoryRows($treeCategories, $catNamesMap, 0);
                        ?>
                    <?php else: ?>
                        <tr><td colspan="7" class="text-center py-5 text-muted">دسته‌بندی ثبت‌نشده است.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- ============================================================== -->
<!-- مودال انتقال محصولات بین دسته‌بندی‌ها (Move Products Modal) -->
<!-- ============================================================== -->
<div class="modal fade" id="moveProductsModal" tabindex="-1" aria-labelledby="moveProductsModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow">
            <form action="category_action.php" method="POST">
                <input type="hidden" name="action" value="move_products">
                
                <div class="modal-header bg-warning bg-opacity-10">
                    <h5 class="modal-title fw-bold text-dark" id="moveProductsModalLabel">
                        <i class="bi bi-arrow-left-right text-warning me-2"></i> انتقال کالاها بین دسته‌بندی‌ها
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                
                <div class="modal-body p-4">
                    <p class="text-muted small mb-3">
                        از این ابزار می‌توانید برای سازماندهی کالاها (مثلاً انتقال کالاهای شاخه اصلی <strong>کیف</strong> به زیرمجموعه‌هایی مانند <strong>کیف ورزشی</strong> یا <strong>کیف دستی</strong>) استفاده کنید.
                    </p>

                    <!-- دسته مبدا -->
                    <div class="mb-3">
                        <label for="from_category_id" class="form-label fw-bold">دسته‌بندی مبدا (کالاهای فعلی)</label>
                        <select class="form-select" id="from_category_id" name="from_category_id" required>
                            <option value="">-- انتخاب دسته‌بندی مبدا --</option>
                            <?php foreach ($flatCategories as $fc): ?>
                                <option value="<?= $fc['id'] ?>">
                                    <?= htmlspecialchars($fc['name']) ?> (شناسه #<?= $fc['id'] ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- دسته مقصد -->
                    <div class="mb-3">
                        <label for="to_category_id" class="form-label fw-bold">دسته‌بندی مقصد (انتقال به)</label>
                        <select class="form-select" id="to_category_id" name="to_category_id" required>
                            <option value="">-- انتخاب دسته‌بندی مقصد --</option>
                            <?php foreach ($flatCategories as $fc): ?>
                                <option value="<?= $fc['id'] ?>">
                                    <?= htmlspecialchars($fc['name']) ?> (شناسه #<?= $fc['id'] ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- حالت انتقال -->
                    <div class="mb-3">
                        <label class="form-label fw-bold">محدوده انتقال</label>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="radio" name="move_scope" id="scope_all" value="all" checked onchange="toggleScopeInputs()">
                            <label class="form-check-label" for="scope_all">
                                <strong>انتقال تمام کالاهای موجود</strong> در دسته مبدا
                            </label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="move_scope" id="scope_specific" value="specific" onchange="toggleScopeInputs()">
                            <label class="form-check-label" for="scope_specific">
                                انتقال فقط کالاهای انتخابی (بر اساس شناسه‌های ID)
                            </label>
                        </div>
                    </div>

                    <!-- باکس ورود شناسه‌های کالا -->
                    <div class="mb-3" id="specific_products_box" style="display: none;">
                        <label for="product_ids" class="form-label fw-bold small">شناسه‌های کالاها (Product IDs)</label>
                        <textarea class="form-control text-start" dir="ltr" id="product_ids" name="product_ids" rows="3" 
                                  placeholder="مثال: 101, 102, 105 یا با فاصله و اینتر"></textarea>
                        <div class="form-text">شناسه‌های کالا را با کاما (,) یا اینتر جدا کنید.</div>
                    </div>
                </div>
                
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-warning px-4" onclick="return validateMoveProducts()">
                        <i class="bi bi-check-lg me-1"></i> تایید و انجام انتقال
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function toggleScopeInputs() {
    const isSpecific = document.getElementById('scope_specific').checked;
    const box = document.getElementById('specific_products_box');
    box.style.display = isSpecific ? 'block' : 'none';
    if (!isSpecific) {
        document.getElementById('product_ids').value = '';
    }
}

function validateMoveProducts() {
    const fromCat = document.getElementById('from_category_id').value;
    const toCat = document.getElementById('to_category_id').value;
    if (!fromCat || !toCat) {
        alert('لطفاً دسته‌بندی مبدا و مقصد را انتخاب کنید.');
        return false;
    }
    if (fromCat === toCat) {
        alert('دسته‌بندی مبدا و مقصد نمی‌توانند یکسان باشند.');
        return false;
    }
    return confirm('آیا از انتقال کالاها از دسته‌بندی مبدا به مقصد اطمینان دارید؟');
}
</script>

<?php require_once 'includes/footer.php'; ?>