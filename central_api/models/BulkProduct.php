<?php
// models/BulkProduct.php
// محصول عمده: مرتبط با والد متغیر (product_id) یا فقط عمده (product_id خالی).
// فیلدهای allow_single_sale و single_price_* برای فروش تک از عمده و قیمت تک.

class BulkProduct {
    public ?int $id = null;
    /** محصول والد (products.id)؛ برای فقط عمده null است */
    public ?int $product_id = null;
    public ?int $category_id = null;
    public ?int $brand_id = null;
    public string $name = '';
    public string $sku = '';
    public ?float $wholesale_selling_price = null;
    public ?float $purchase_price = null;
    public string $sync_status = 'NOT_APPLICABLE';
    public ?int $ItemCode = null;
    public ?int $default_accounting_warehouse_id = null;
    public ?string $description = null;
    /** آیا امکان فروش به‌صورت تک وجود دارد */
    public bool $allow_single_sale = false;
    /** percent یا fixed */
    public ?string $single_price_type = null;
    public ?float $single_price_value = null;
    public ?string $created_at = null;
    public ?string $updated_at = null;
}
?>
