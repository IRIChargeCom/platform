<?php
// models/Product.php

class Product {
    public ?int $id = null;
    public int $brand_id;
    public int $model_id;
    public int $category_id;
    public string $product_type = 'single';
    public string $created_at;
}
?>

