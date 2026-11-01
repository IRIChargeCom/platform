<?php
/**
 * کلاس مدل برای نمایش ارتباط بین یک دسته‌بندی و تگ‌های فیلتر اختصاصی آن (CategoryTag)
 * 
 * این مدل مشخص می‌کند کدام تگ‌ها (مثلا: زنانه، کراس‌بادی، ورزشی) به عنوان فیلتر
 * در صفحه این دسته‌بندی مجاز و فعال هستند.
 * ارث‌بری تگ‌های والد توسط فرزندان نیز پشتیبانی می‌شود.
 */
class CategoryTag {
    /**
     * @var int شناسه منحصر به فرد رکورد
     */
    public int $id;

    /**
     * @var int شناسه دسته‌بندی
     */
    public int $category_id;

    /**
     * @var int شناسه تگ فیلتر
     */
    public int $tag_id;

    /**
     * @var int وضعیت ارث‌بری (0 = مستقیماً برای همین دسته تعریف شده، 1 = به ارث رسیده از والد)
     */
    public int $is_inherited = 0;

    /**
     * @var int ترتیب نمایش فیلتر در صفحه دسته‌بندی
     */
    public int $sort_order = 0;

    /**
     * @var string تاریخ و زمان ایجاد اتصال
     */
    public string $created_at;

    // اطلاعات تکمیلی تگ جهت راحتی در خروجی‌های API
    public ?string $tag_name = null;
    public ?string $tag_type = null;
    public ?string $tag_slug = null;
}
?>
