<?php
$page_title = "فرم انبار";
require_once 'includes/header.php';

$action = $_GET['action'] ?? 'create';
$warehouse_id = $_GET['id'] ?? null;

$warehouse = ['id' => '', 'name' => '', 'is_linked_to_accounting' => 0];

if ($action === 'edit' && $warehouse_id) {
    $page_title = "ویرایش انبار";
    $result = call_api('GET', '/warehouses.php?id=' . $warehouse_id);
    if ($result['status_code'] == 200 && !empty($result['body'])) {
        $warehouse = $result['body'];
    }
} else {
    $page_title = "افزودن انبار جدید";
}
?>

<h1 class="mb-4"><?php echo $page_title; ?></h1>

<div class="card">
    <div class="card-body">
        <form action="warehouse_action.php" method="POST">
            <input type="hidden" name="action" value="<?php echo $action; ?>">
            <?php if ($warehouse_id): ?>
                <input type="hidden" name="id" value="<?php echo $warehouse_id; ?>">
            <?php endif; ?>

            <div class="mb-3">
                <label for="name" class="form-label">نام انبار</label>
                <input type="text" class="form-control" id="name" name="name" value="<?php echo htmlspecialchars($warehouse['name']); ?>" required>
            </div>

            <div class="mb-3 form-check">
                <input type="checkbox" class="form-check-input" id="is_linked" name="is_linked_to_accounting" value="1" <?php echo !empty($warehouse['is_linked_to_accounting']) ? 'checked' : ''; ?>>
                <label class="form-check-label" for="is_linked">به سیستم حسابداری متصل است</label>
            </div>

            <button type="submit" class="btn btn-primary">ذخیره</button>
            <a href="warehouses.php" class="btn btn-secondary">انصراف</a>
        </form>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>