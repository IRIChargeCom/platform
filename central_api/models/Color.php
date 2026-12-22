<?php
// models/Color.php

/**
 * کلاس مدل برای نمایش یک رنگ در سیستم
 */
class Color {
    /**
     * @var int شناسه منحصر به فرد رنگ
     */
    public int $id;

    /**
     * @var string نام رنگ (مثال: مشکی)
     */
    public string $name;

    /**
     * @var int کد عددی رنگ
     */
    public int $code;

    /**
     * @var string|null کد رنگ هگزادسیمال (مثال: #000000)
     */
    public ?string $hex_code = null;

    /**
     * @var int[]|null شناسه‌های دسته‌بندی مجاز (خالی = عمومی)
     */
    public ?array $category_ids = [];
}
?>

