<?php
$page_title = "فرم تگ";
require_once 'includes/header.php';

$action = $_GET['action'] ?? 'create';
$tag_id = $_GET['id'] ?? null;

$tag = [
    'id' => '', 
    'name' => '', 
    'tag_type' => '', 
    'slug' => '', 
    'sort_order' => 0, 
    'woo_attribute_id' => ''
];

if ($action === 'edit' && $tag_id) {
    $page_title = "ویرایش تگ";
    $result = call_api('GET', '/tags.php?id=' . $tag_id);
    if ($result['status_code'] == 200 && !empty($result['body'])) {
        $tag = array_merge($tag, $result['body']);
    }
} else {
    $page_title = "افزودن تگ جدید";
    // در صورت ارسال نوع تگ از کوئری استرینگ
    if (!empty($_GET['type'])) {
        $tag['tag_type'] = trim($_GET['type']);
    }
}

// دریافت انواع تگ‌های ثبت‌شده فعلی از API جهت پیشنهاد
$registeredTypes = [];
try {
    $typesRes = call_api('GET', '/tags.php?types=1');
    if ($typesRes['status_code'] == 200 && is_array($typesRes['body'])) {
        $registeredTypes = $typesRes['body'];
    }
} catch (Exception $e) {}

// انواع پیشنهادی استاندارد
$presetTypes = [
    'gender'   => 'جنسیت (gender)',
    'style'    => 'سبک و مدل (style)',
    'usage'    => 'کاربرد (usage)',
    'material' => 'جنس (material)',
    'color'    => 'رنگ (color)',
    'size'     => 'اندازه (size)',
    'brand'    => 'برند (brand)',
    'season'   => 'فصل (season)'
];
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3 mb-0"><?php echo $page_title; ?></h1>
    <a href="tags.php" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-right me-1"></i> بازگشت به لیست تگ‌ها
    </a>
</div>

<div class="card shadow-sm border-0">
    <div class="card-body p-4">
        <form action="tag_action.php" method="POST">
            <input type="hidden" name="action" value="<?php echo $action; ?>">
            <?php if ($tag_id): ?>
                <input type="hidden" name="id" value="<?php echo $tag_id; ?>">
            <?php endif; ?>

            <div class="row g-3">
                <!-- نام تگ -->
                <div class="col-md-6">
                    <label for="name" class="form-label fw-bold">نام تگ <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="name" name="name" 
                           value="<?php echo htmlspecialchars($tag['name']); ?>" 
                           placeholder="مثال: زنانه، کراس‌بادی، ورزشی، چرم طبیعی" required>
                    <div class="form-text">نام نمایشی این ویژگی یا فیلتر در سایت و پنل.</div>
                </div>

                <!-- نوع تگ (آزاد با پیشنهاد) -->
                <div class="col-md-6">
                    <label for="tag_type" class="form-label fw-bold">نوع تگ (دسته‌بندی فیلتر)</label>
                    <input type="text" class="form-control" id="tag_type" name="tag_type" 
                           value="<?php echo htmlspecialchars($tag['tag_type'] ?? ''); ?>" 
                           list="tag_types_list" placeholder="انتخاب یا تایپ نوع دلخواه...">
                    <datalist id="tag_types_list">
                        <?php foreach ($presetTypes as $k => $label): ?>
                            <option value="<?= htmlspecialchars($k) ?>"><?= htmlspecialchars($label) ?></option>
                        <?php endforeach; ?>
                        <?php foreach ($registeredTypes as $rt): ?>
                            <?php if (!isset($presetTypes[$rt])): ?>
                                <option value="<?= htmlspecialchars($rt) ?>"><?= htmlspecialchars($rt) ?></option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </datalist>
                    <div class="form-text">
                        می‌توانید از گزینه‌های پیشنهادی انتخاب کنید یا نوع جدیدی (کاملاً آزاد) تایپ نمایید.
                    </div>
                </div>

                <!-- اسلاگ سئو -->
                <div class="col-md-6">
                    <label for="slug" class="form-label fw-bold">اسلاگ انگلیسی (Slug برای URL)</label>
                    <div class="input-group">
                        <input type="text" class="form-control text-start" dir="ltr" id="slug" name="slug" 
                               value="<?php echo htmlspecialchars($tag['slug'] ?? ''); ?>" 
                               placeholder="مثال: womens, crossbody, sports">
                        <button class="btn btn-outline-secondary" type="button" id="btn-generate-slug" title="تولید اسلاگ از نام">
                            <i class="bi bi-magic"></i> خودکار
                        </button>
                    </div>
                    <div class="form-text">برای ساخت URLهای تمیز فیلتر در سایت (اختیاری).</div>
                </div>

                <!-- اولویت نمایش -->
                <div class="col-md-6">
                    <label for="sort_order" class="form-label fw-bold">ترتیب نمایش</label>
                    <input type="number" class="form-control" id="sort_order" name="sort_order" 
                           value="<?php echo (int)($tag['sort_order'] ?? 0); ?>">
                    <div class="form-text">عدد کمتر در ابتدای لیست فیلترها نمایش داده می‌شود.</div>
                </div>
            </div>

            <hr class="my-4">

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary px-4">
                    <i class="bi bi-check-lg me-1"></i> ذخیره تگ
                </button>
                <a href="tags.php" class="btn btn-secondary px-4">انصراف</a>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const nameInput = document.getElementById('name');
    const slugInput = document.getElementById('slug');
    const genBtn = document.getElementById('btn-generate-slug');

    if (genBtn && nameInput && slugInput) {
        genBtn.addEventListener('click', function() {
            let val = nameInput.value.trim().toLowerCase();
            if (val) {
                // تبدیل فضاهای خالی و کاراکترهای خاص به خط تیره
                let slug = val.replace(/[\s_]+/g, '-').replace(/[^\w\u0600-\u06FF\-]/g, '');
                slugInput.value = slug;
            }
        });
    }
});
</script>

<?php require_once 'includes/footer.php'; ?>