<?php
// models/ProductVariant.php

class ProductVariant {
    public string $sku;
    public ?int $ItemCode;
    public string $sync_status;
    public int $product_id;
    public ?int $color_id;
    public ?string $size;
    public string $full_name;
    public ?string $accounting_name = null;
    public ?float $purchase_price;
    public ?float $base_selling_price;
    public ?float $wholesale_selling_price;
    public string $sales_type;
    public ?string $gender;
    public ?string $age_group;
    public int $pack_size;
    public int $initial_stock; // New field for initial stock
    public ?int $default_accounting_warehouse_id; // New field for accounting sync
    public ?int $secondary_accounting_warehouse_id;
}
?>

