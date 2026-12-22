<?php
/**
 * کلاس مدل برای نمایش یک دسته‌بندی در سیستم
 */
class Category {
    /**
     * @var int شناسه منحصر به فرد دسته‌بندی
     */
    public int $id;

    /**
     * @var int|null شناسه دسته‌بندی والد (برای ساختار سلسله‌مراتبی و درختی)
     */
    public ?int $parent_id = null;

    /**
     * @var string نام دسته‌بندی (مثال: پوشاک)
     */
    public string $name;

    /**
     * @var string|null پیشوند سئویی نام محصول (مثال: کوله‌پشتی)
     */
    public ?string $title_prefix = null;

    /**
     * @var string|null پیشوند کوتاه یک‌کلمه‌ای مخصوص حسابداری برلیان (مثال: کوله، کیف، عروسک)
     */
    public ?string $short_prefix = null;

    /**
     * @var string|null آدرس URL تمیز دسته برای سئو (مثال: bags/sports-bags)
     */
    public ?string $slug = null;

    /**
     * @var int ترتیب نمایش دسته‌بندی (عدد کمتر = اولویت بالاتر)
     */
    public int $sort_order = 0;

    /**
     * @var int وضعیت فعال یا غیرفعال بودن (1 = فعال، 0 = غیرفعال)
     */
    public int $is_active = 1;

    /**
     * @var string|null عنوان سئو برای صفحه دسته‌بندی (Meta Title)
     */
    public ?string $meta_title = null;

    /**
     * @var string|null توضیحات متای سئو برای موتورهای جستجو (Meta Description)
     */
    public ?string $meta_description = null;

    /**
     * @var string|null توضیحات غنی و تفصیلی دسته‌بندی (۱۵۰ تا ۳۰۰ کلمه جهت رتبه‌گیری سئو)
     */
    public ?string $category_description = null;

    /**
     * @var int جلوگیری از ایندکس صفحات فیلتر شده (0 = ایندکس، 1 = noindex)
     */
    public int $seo_noindex = 0;

    /**
     * @var int|null شناسه متناظر این دسته‌بندی در ووکامرس (WooCommerce Category ID)
     */
    public ?int $woo_category_id = null;

    /**
     * @var string|null تاریخ و زمان آخرین همگام‌سازی با ووکامرس
     */
    public ?string $woo_synced_at = null;

    /**
     * @var string|null الگوی ساخت SKU برای این دسته به صورت JSON
     */
    public ?string $sku_format_rule = null;

    /**
     * @var string|null ماتریس هزینه‌های ارسال به صورت JSON
     */
    public ?string $shipping_matrix = null;

    /**
     * @var string|null اسکیمای تنظیمات فرم محصول به صورت JSON (قابل ارث‌بری)
     */
    public ?string $form_schema = null;

    /**
     * @var array|null لیست زیرمجموعه‌ها (فرزندان) در ساختار درختی
     */
    public ?array $children = null;

    /**
     * @var array|null لیست تگ‌های اختصاصی و ارث‌بری شده این دسته
     */
    public ?array $tags = null;
}
?>