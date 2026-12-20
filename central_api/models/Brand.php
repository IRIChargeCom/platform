<?php
// models/Brand.php

class Brand {
    public int $id;
    public string $name;
    public ?string $short_name = null; // نام کوتاه برند مخصوص حسابداری برلیان
    public string $code;
    public int $show_in_title = 1; // نمایش نام برند در عنوان سئویی محصول (1=بله، 0=خیر)
    public ?int $category_id; // شناسه دسته‌بندی که این برند به آن تعلق دارد
}
?>