<?php
// models/Brand.php

class Brand {
    public int $id;
    public string $name;
    public string $code;
    public ?int $category_id; // شناسه دسته‌بندی که این برند به آن تعلق دارد
}
?>