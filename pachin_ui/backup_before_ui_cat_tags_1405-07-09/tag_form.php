<?php
$page_title = "فرم تگ";
require_once 'includes/header.php';

$action = $_GET['action'] ?? 'create';
$tag_id = $_GET['id'] ?? null;

$tag = ['id' => '', 'name' => ''];

if ($action === 'edit' && $tag_id) {
    $page_title = "ویرایش تگ";
    $result = call_api('GET', '/tags.php?id=' . $tag_id);
    if ($result['status_code'] == 200 && !empty($result['body'])) {
        $tag = $result['body'];
    }
} else {
    $page_title = "افزودن تگ جدید";
}
?>

<h1 class="mb-4"><?php echo $page_title; ?></h1>

<div class="card">
    <div class="card-body">
        <form action="tag_action.php" method="POST">
            <input type="hidden" name="action" value="<?php echo $action; ?>">
            <?php if ($tag_id): ?>
                <input type="hidden" name="id" value="<?php echo $tag_id; ?>">
            <?php endif; ?>

            <div class="mb-3">
                <label for="name" class="form-label">نام تگ</label>
                <input type="text" class="form-control" id="name" name="name" value="<?php echo htmlspecialchars($tag['name']); ?>" required>
            </div>

            <button type="submit" class="btn btn-primary">ذخیره</button>
            <a href="tags.php" class="btn btn-secondary">انصراف</a>
        </form>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>