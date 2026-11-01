<?php
// models/BulkPackInventory.php
// هر ردیف = یک بسته فیزیکی با تعداد باقی‌مانده در آن بسته.

class BulkPackInventory {
    public ?int $id = null;
    public int $bulk_product_id;
    /** تعداد در بسته (مثلاً 12، 15، 20) */
    public int $pack_size;
    /** تعداد باقی‌مانده در این بسته */
    public int $current_count;
    public ?int $warehouse_id = null;
    public ?string $created_at = null;
    public ?string $updated_at = null;
}
?>
