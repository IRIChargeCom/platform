<?php
/**
 * کلاس مدل برای نمایش یک تگ در سیستم
 */
class Tag {
    /**
     * @var int شناسه منحصر به فرد تگ
     */
    public int $id;

    /**
     * @var string نام تگ (مثال: حراج، طبی، تابستانه، زنانه، کراس‌بادی)
     */
    public string $name;

    /**
     * @var string|null نوع یا گروه تگ (مثال: gender, style, usage, material, color, size, brand و غیره - آزاد و انعطاف‌پذیر)
     */
    public ?string $tag_type = null;

    /**
     * @var string|null آدرس slug برای URL فیلترها (مثال: womens, crossbody)
     */
    public ?string $slug = null;

    /**
     * @var int ترتیب نمایش در لیست فیلترها (عدد کمتر = اولویت بالاتر)
     */
    public int $sort_order = 0;

    /**
     * @var int|null شناسه ویژگی متناظر در ووکامرس (WooCommerce Attribute / Term ID)
     */
    public ?int $woo_attribute_id = null;
}
?>