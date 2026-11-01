<?php
$page_title = "فرم رنگ";
require_once 'includes/header.php';

$action = $_GET['action'] ?? 'create';
$color_id = $_GET['id'] ?? null;

$color = ['id' => '', 'name' => '', 'code' => '', 'hex_code' => '#000000'];

if ($action === 'edit' && $color_id) {
    $page_title = "ویرایش رنگ";
    $result = call_api('GET', '/colors.php?id=' . $color_id);
    if ($result['status_code'] == 200 && !empty($result['body'])) {
        $color = $result['body'];
        if (empty($color['hex_code'])) { $color['hex_code'] = '#000000'; }
    }
} else {
    $page_title = "افزودن رنگ جدید";
}
?>

<h1 class="mb-4"><?php echo $page_title; ?></h1>

<div class="card">
    <div class="card-body">
        <form action="color_action.php" method="POST">
            <input type="hidden" name="action" value="<?php echo $action; ?>">
            <?php if ($color_id): ?>
                <input type="hidden" name="id" value="<?php echo $color_id; ?>">
            <?php endif; ?>

            <div class="mb-3">
                <label for="name" class="form-label">نام رنگ</label>
                <input type="text" class="form-control" id="name" name="name" value="<?php echo htmlspecialchars($color['name']); ?>" required>
            </div>

            <div class="mb-3">
                <label for="code" class="form-label">کد عددی (سیستمی)</label>
                <input type="number" class="form-control" id="code" name="code" value="<?php echo htmlspecialchars($color['code']); ?>" placeholder="اگر خالی بماند، به صورت خودکار تولید می‌شود">
                <div class="form-text">در صورت خالی گذاشتن، سیستم کد بعدی را اختصاص می‌دهد.</div>
            </div>

            <div class="mb-3">
                <label for="hex_code" class="form-label">کد هگز (نمایش گرافیکی)</label>
                <div class="input-group">
                    <input type="color" class="form-control form-control-color" id="hex_picker" value="<?php echo htmlspecialchars($color['hex_code']); ?>" title="انتخاب رنگ" onchange="document.getElementById('hex_code').value = this.value;">
                    <input type="text" class="form-control" id="hex_code" name="hex_code" value="<?php echo htmlspecialchars($color['hex_code']); ?>" placeholder="#000000" pattern="^#+([a-fA-F0-9]{6}|[a-fA-F0-9]{3})$" onchange="document.getElementById('hex_picker').value = this.value;">
                </div>
                <div class="form-text">از ابزار انتخاب رنگ استفاده کنید یا کد هگز را دستی وارد کنید.</div>
            </div>

            <button type="submit" class="btn btn-primary">ذخیره</button>
            <a href="colors.php" class="btn btn-secondary">انصراف</a>
        </form>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
