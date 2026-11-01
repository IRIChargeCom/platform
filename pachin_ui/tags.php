<?php
$page_title = "مدیریت تگ‌ها و فیلترها";
require_once 'includes/header.php';
require_once 'api_client.php';

if (isset($_SESSION['message'])) {
    echo "<div class='alert alert-{$_SESSION['message_type']} alert-dismissible fade show' role='alert'>
            {$_SESSION['message']}
            <button type='button' class='btn-close' data-bs-dismiss='alert'></button>
          </div>";
    unset($_SESSION['message']);
    unset($_SESSION['message_type']);
}

$selectedType = isset($_GET['type']) ? trim($_GET['type']) : '';

$tags = [];
$distinctTypes = [];
$error_message = null;

try {
    // دریافت لیست تگ‌ها (با فیلتر نوع اختیاری)
    $url = '/tags.php';
    if (!empty($selectedType)) {
        $url .= '?tag_type=' . urlencode($selectedType);
    }
    $tags = api_get($url) ?? [];

    // دریافت لیست انواع متمایز جهت فیلتر
    $typesRes = call_api('GET', '/tags.php?types=1');
    if ($typesRes['status_code'] == 200 && is_array($typesRes['body'])) {
        $distinctTypes = $typesRes['body'];
    }
} catch (Exception $e) {
    $error_message = "خطا در برقراری ارتباط با سرور: " . $e->getMessage();
}

// برچسب‌های فارسی برای انواع شناخته‌شده
$typeLabels = [
    'gender'   => ['label' => 'جنسیت', 'badge' => 'bg-primary'],
    'style'    => ['label' => 'سبک و مدل', 'badge' => 'bg-info text-dark'],
    'usage'    => ['label' => 'کاربرد', 'badge' => 'bg-success'],
    'material' => ['label' => 'جنس', 'badge' => 'bg-warning text-dark'],
    'color'    => ['label' => 'رنگ', 'badge' => 'bg-danger'],
    'size'     => ['label' => 'اندازه', 'badge' => 'bg-secondary'],
    'brand'    => ['label' => 'برند', 'badge' => 'bg-dark'],
    'season'   => ['label' => 'فصل', 'badge' => 'bg-light text-dark border']
];
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h1 class="h3 mb-1"><?php echo $page_title; ?></h1>
        <p class="text-muted mb-0">تعریف ویژگی‌ها و تگ‌های فیلتر چندبعدی (Faceted Navigation) برای محصولات و دسته‌ها</p>
    </div>
    <div class="d-flex gap-2">
        <a href="categories.php" class="btn btn-outline-primary">
            <i class="bi bi-diagram-3 me-1"></i> مدیریت دسته‌بندی‌ها
        </a>
        <a href="tag_form.php?action=create<?= !empty($selectedType) ? '&type=' . urlencode($selectedType) : '' ?>" class="btn btn-primary">
            <i class="bi bi-plus-lg me-1"></i> افزودن تگ جدید
        </a>
    </div>
</div>

<?php if ($error_message): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($error_message) ?></div>
<?php endif; ?>

<!-- تب‌ها یا فیلتر انواع تگ -->
<div class="card shadow-sm border-0 mb-4">
    <div class="card-body p-3">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <span class="fw-bold text-muted me-2"><i class="bi bi-funnel me-1"></i> فیلتر نوع:</span>
            <a href="tags.php" class="btn btn-sm <?= empty($selectedType) ? 'btn-dark' : 'btn-outline-secondary' ?>">
                همه انواع (<?= count($tags) ?>)
            </a>
            <?php foreach ($distinctTypes as $type): ?>
                <?php 
                    $tInfo = $typeLabels[$type] ?? ['label' => $type, 'badge' => 'bg-secondary'];
                    $isActive = ($selectedType === $type);
                ?>
                <a href="tags.php?type=<?= urlencode($type) ?>" 
                   class="btn btn-sm <?= $isActive ? 'btn-dark' : 'btn-outline-secondary' ?>">
                    <?= htmlspecialchars($tInfo['label']) ?>
                    <?php if ($tInfo['label'] !== $type): ?>
                        <small class="opacity-75">(<?= htmlspecialchars($type) ?>)</small>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- جدول لیست تگ‌ها -->
<div class="card shadow-sm border-0">
    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
        <span class="fw-bold">
            لیست تگ‌های ثبت‌شده <?= !empty($selectedType) ? 'در گروه «' . htmlspecialchars($typeLabels[$selectedType]['label'] ?? $selectedType) . '»' : '' ?>
        </span>
        <span class="badge bg-secondary"><?= count($tags) ?> مورد</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th style="width: 80px;">شناسه</th>
                        <th>نام تگ</th>
                        <th>نوع تگ (دسته‌بندی فیلتر)</th>
                        <th>اسلاگ (URL)</th>
                        <th style="width: 100px;">ترتیب</th>
                        <th style="width: 160px;" class="text-center">عملیات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($tags)): ?>
                        <?php foreach ($tags as $tag): ?>
                            <?php 
                                $typeKey = $tag['tag_type'] ?? '';
                                $typeBadge = $typeLabels[$typeKey] ?? ['label' => $typeKey ?: 'تعیین نشده', 'badge' => 'bg-light text-muted border'];
                            ?>
                            <tr>
                                <td class="text-muted fw-bold">#<?= htmlspecialchars($tag['id']); ?></td>
                                <td>
                                    <span class="fw-bold fs-6 text-dark"><?= htmlspecialchars($tag['name']); ?></span>
                                </td>
                                <td>
                                    <span class="badge <?= $typeBadge['badge'] ?> px-2 py-1">
                                        <?= htmlspecialchars($typeBadge['label']); ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if (!empty($tag['slug'])): ?>
                                        <code class="text-muted" dir="ltr"><?= htmlspecialchars($tag['slug']); ?></code>
                                    <?php else: ?>
                                        <span class="text-muted small">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge bg-light text-dark border"><?= (int)($tag['sort_order'] ?? 0); ?></span>
                                </td>
                                <td class="text-center">
                                    <a href="tag_form.php?action=edit&id=<?= $tag['id']; ?>" class="btn btn-sm btn-outline-warning me-1" title="ویرایش">
                                        <i class="bi bi-pencil"></i>
                                    </a>
                                    <form action="tag_action.php" method="POST" class="d-inline" onsubmit="return confirm('آیا از حذف این تگ مطمئن هستید؟');">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= $tag['id']; ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger" title="حذف">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="6" class="text-center py-5 text-muted">
                                <i class="bi bi-tags fs-1 d-block mb-2 text-secondary opacity-50"></i>
                                تگی در این بخش یافت نشد.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>