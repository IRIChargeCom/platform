# مستندات جامع فنی و راهنمای توسعه افزونه اتصال ووکامرس به اسنپ‌شاپ (WooCommerce SnappShop Connector)

**نسخه افزونه:** 2.1.5  
**نویسنده:** علی احمدزاده  
**دامنه ترجمه (Text Domain):** `woo-snappshop-connector`  
**حداقل نسخه ووکامرس:** 5.0 (تست شده تا 8.0+)  
**پیش‌نیازها:** PHP 7.4+ (پیشنهادی PHP 8.0+)، WooCommerce، فعال بودن Action Scheduler  

---

## فهرست مطالب
1. [معرفی و هدف سیستم](#1-معرفی-و-هدف-سیستم)
2. [معماری کلی و الگوهای طراحی](#2-معماری-کلی-و-الگوهای-طراحی)
3. [ساختار فایل‌ها و دایرکتوری‌ها](#3-ساختار-فایل‌ها-و-دایرکتوری‌ها)
4. [طراحی پایگاه داده (Database Schema)](#4-طراحی-پایگاه-داده-database-schema)
5. [فرایند همگام‌سازی قیمت و موجودی (Price & Inventory Sync)](#5-فرایند-همگام‌سازی-قیمت-و-موجودی-price--inventory-sync)
6. [فرایند مدیریت و همگام‌سازی سفارشات (Orders Synchronization)](#6-فرایند-مدیریت-و-همگام‌سازی-سفارشات-orders-synchronization)
7. [کرون خودکار مغایرت‌گیری و ناموجودی (Reconciliation Cron)](#7-کرون-خودکار-مغایرت‌گیری-و-ناموجودی-reconciliation-cron)
8. [مدیریت کالاهای امانی انبار اسنپ (FBS Inventory)](#8-مدیریت-کالاهای-امانی-انبار-اسنپ-fbs-inventory)
9. [سرویس ارتباط با API اسنپ‌شاپ (API Service & Resiliency)](#9-سرویس-ارتباط-با-api-اسنپ‌شاپ-api-service--resiliency)
10. [محصولات یتیم (Orphaned Products)](#10-محصولات-یتیم-orphaned-products)
11. [سیستم لاگ‌گیری و اعلان‌ها (Logging & Notifications)](#11-سیستم-لاگ‌گیری-و-اعلان‌ها-logging--notifications)
12. [ماژول نگهبان و مدیریت حافظه (Watchdog & Performance)](#12-ماژول-نگهبان-و-مدیریت-حافظه-watchdog--performance)
13. [صفحات و منوهای پنل مدیریت (Admin UI)](#13-صفحات-و-منوهای-پنل-مدیریت-admin-ui)
14. [فهرست متادیتاها و تنظیمات وردپرس (Options & Postmeta)](#14-فهرست-متادیتاها-و-تنظیمات-وردپرس-options--postmeta)
15. [راهنمای توسعه و نگهداری (Developer Guide)](#15-راهنمای-توسعه-و-نگهداری-developer-guide)
16. [مستندات تحقیق و توسعه (R&D Incident Reports)](docs/R_AND_D_INVENTORY_SYNC_AND_RECONCILIATION.md)

---

## 1. معرفی و هدف سیستم

افزونه **Snapp!Shop Connector** با هدف برقراری ارتباط دوطرفه، پایدار و بلادرنگ میان فروشگاه آنلاین ووکامرس و پلتفرم **اسنپ‌شاپ (Snapp! Shop)** توسعه یافته است.

### اهداف کلیدی:
* **همگام‌سازی خودکار موجودی و قیمت:** به محض تغییر قیمت، موجودی یا فروش کالا در ووکامرس، تغییرات فوراً به اسنپ‌شاپ ارسال می‌شوند.
* **دریافت خودکار سفارشات اسنپ‌شاپ:** دریافت رویدادهای سفارش جدید، کنسلی و مرجوعی، و ایجاد خودکار سفارش در ووکامرس جهت کسر موجودی و ثبت حسابداری.
* **حل مشکل چندگانگی اسنپ‌شاپ برای یک کالا:** نگاشت SKUهای ووکامرس به چندین `snapp_shop_id` بدون بروز Race Condition.
* **مدیریت کالاهای امانی (FBS):** رهگیری کالاهای مرجوعی یا کنسلی که در انبار فیزیکی اسنپ مانده‌اند و جلوگیری از کسر مجدد موجودی انبار فروشگاه در فروش‌های بعدی.
* **مقاومت در برابر خطا (Resilience):** مجهز به صف‌بندی Action Scheduler، سیستم ریتارای با Exponential Backoff و مانیتورینگ منابع سرور.

---

## 2. معماری کلی و الگوهای طراحی

```mermaid
graph TD
    subgraph WooCommerce Hooks
        WH1[تغییر موجودی / قیمت در ووکامرس] --> ProductHooks[WSC_Product_Hooks]
    end

    subgraph Action Scheduler Queue
        ProductHooks -->|realtime / batch| QueueMgr[WSC_Queue_Manager]
        CronJob[WSC_Order_Cron - هر ۵ دقیقه] --> OrderSync[WSC_Order_Sync]
    end

    subgraph Core Engine
        QueueMgr --> Jobs[wsc-jobs.php]
        Jobs --> SyncCoord[WSC_Sync_Coordinator]
        SyncCoord --> ProdMgr[WSC_Product_Manager]
        SyncCoord --> MapRepo[WSC_Mapping_Repository]
        SyncCoord --> LogRepo[WSC_Sync_Log_Repository]
        SyncCoord --> APIService[WSC_API_Service]
        OrderSync --> APIService
        OrderSync --> OrderRepo[WSC_Order_Sync_Repository]
        OrderSync --> NotifMgr[WSC_Notification_Manager]
        OrderSync --> OrderMgr[WSC_Order_Manager]
    end

    subgraph SnappShop Cloud
        APIService <==> SnappAPI[(SnappShop API v1)]
    end
```

### اصول طراحی:
1. **الگوی Singleton:** کلاس اصلی `WSC_Plugin` به عنوان کانتینر مرکزی عمل کرده و نمونه یکتای کلاس‌ها را مدیریت می‌کند.
2. **Lazy Loading:** برای بهینه‌سازی مصرف حافظه RAM، کلاس‌های سنگین مانند UI ادمین، ریپازیتوری‌ها و سرویس‌ها فقط در صورت نیاز (`is_admin()`, AJAX یا اجرای Job) لود می‌شوند.
3. **لایه تفکیک داده (Repository Pattern):** تمام تعاملات دیتابیسی از طریق ریپازیتوری‌های اختصاصی (`WSC_Mapping_Repository`, `WSC_Sync_Log_Repository`, `WSC_Order_Sync_Repository`) انجام می‌شود.
4. **جلوگیری از حلقه بازگشتی (Loop Prevention):** استفاده از ثابت `DOING_WSC_SYNC` و ترنزینت‌های قفل `wsc_syncing_{product_id}`.

---

## 3. ساختار فایل‌ها و دایرکتوری‌ها

```text
woo-snappshop-connector/
├── assets/
│   └── js/
│       └── wsc-admin.js                # لاجیک‌های AJAX صفحه ادمین، سینک دسته‌ای، لایو چک و لاگ‌ها
├── includes/
│   ├── admin/
│   │   ├── class-wsc-admin-menus.php           # ایجاد منوها و زیرمنوهای وردپرس با Lazy Loading
│   │   ├── class-wsc-csv-import-page.php       # درون‌ریزی CSV قیمت بای‌باکس رقبا
│   │   ├── class-wsc-fbs-report-page.php       # صفحه گزارش کالاهای امانی در انبار اسنپ
│   │   ├── class-wsc-manual-order-page.php     # فرم ثبت دستی سفارش اسنپ
│   │   ├── class-wsc-manual-sync-page.php      # صفحه همگام‌سازی دستی و عملیات گروهی
│   │   ├── class-wsc-migration-page.php        # صفحه پیشرفت مهاجرت دیتابیس
│   │   ├── class-wsc-notifications-page.php    # صفحه نمایش اعلان‌های اسنپ‌شاپ
│   │   ├── class-wsc-order-list-page.php       # صفحه لیست و وضعیت سفارشات اسنپ
│   │   ├── class-wsc-orphaned-list-table.php   # جدول WP_List_Table برای کالاهای یتیم
│   │   ├── class-wsc-orphaned-products-page.php# صفحه مدیریت کالاهای بدون تطابق (یتیم)
│   │   ├── class-wsc-product-admin.php         # متاباکس قیمت دستی در ویرایش محصول و ستون قیمت رقبا
│   │   ├── class-wsc-products-list-table.php   # جدول WP_List_Table محصولات قابل سینک با فیلتر مغایرت
│   │   ├── class-wsc-sync-logs-list-table.php  # جدول WP_List_Table لاگ‌های همگام‌سازی
│   │   └── class-wsc-sync-logs-page.php        # صفحه گزارش و جستجوی لاگ‌ها
│   ├── orders/
│   │   ├── class-wsc-order-cron.php            # راه‌اندازی کرون ۵ دقیقه‌ای همگام‌سازی رویدادها
│   │   ├── class-wsc-order-sync-repository.php # ریپازیتوری CRUD جدول سفارشات اسنپ
│   │   └── class-wsc-order-sync.php            # موتور اصلی دریافت و پردازش سفارشات، کنسلی و مرجوعی
│   ├── class-wsc-activator.php                 # اکتیویتور سریع افزونه و ساخت جداول دیتابیس
│   ├── class-wsc-ajax-handlers.php             # تمام اندپوینت‌های wp_ajax افزونه
│   ├── class-wsc-api-service.php               # کلاینت ارتباط با API اسنپ با Retry و Rate Limit
│   ├── class-wsc-fbs-helper.php                # محاسبات لایو موجودی کالاهای امانی (FBS)
│   ├── class-wsc-logger.php                    # کلاس لاگ‌نویسی استاندارد وردپرس
│   ├── class-wsc-mapping-repository.php        # مدیریت جدول نگاشت SKU به شناسه اسنپ
│   ├── class-wsc-migration-runner.php          # اجرای مهاجرت‌های پس‌زمینه دیتابیس
│   ├── class-wsc-notification-manager.php      # ذخیره و ارسال ایمیل اعلان‌ها
│   ├── class-wsc-order-manager.php             # وضعیت‌های سفارشی ووکامرس، یادداشت‌ها و هوک‌های انبار
│   ├── class-wsc-plugin.php                    # کلاس Singleton اصلی و کانتینر وابستگی‌ها
│   ├── class-wsc-product-hooks.php             # شنونده رویدادهای تغییر قیمت و موجودی در ووکامرس
│   ├── class-wsc-product-manager.php           # قوانین و محاسبات قیمت نهایی محصول
│   ├── class-wsc-queue-manager.php             # زمان‌بند صف‌های Action Scheduler
│   ├── class-wsc-settings.php                  # ثبت تنظیمات در Settings API وردپرس
│   ├── class-wsc-sync-coordinator.php          # هماهنگ‌کننده اصلی آماده‌سازی و ارسال داده محصولات
│   ├── class-wsc-sync-log-repository.php       # ریپازیتوری لاگ‌های سینک قیمت و موجودی
│   └── wsc-jobs.php                            # اکشن‌های اجرا شونده توسط Action Scheduler
├── languages/                                  # فایل‌های ترجمه (mo/po)
├── uninstall.php                               # پاک‌سازی جداول و تنظیمات هنگام حذف افزونه
├── woo-snappshop-connector.php                 # فایل اصلی و Bootstrap افزونه
└── wsc-watchdog.php                            # اسکریپت مانیتورینگ مصرف حافظه و پیشگیری از کرش
```

---

## 4. طراحی پایگاه داده (Database Schema)

افزونه از ۴ جدول اختصاصی با پیشوند جداول وردپرس (`{$wpdb->prefix}`) استفاده می‌کند:

### ۱. جدول نگاشت: `wsc_snappshop_mapping`
این جدول ارتباط بین یک SKU در ووکامرس و شناسه یکتای محصول در اسنپ‌شاپ (`snapp_shop_id`) را حفظ می‌کند.

| فیلد | نوع داده | توضیحات |
| :--- | :--- | :--- |
| `id` | `bigint(20) unsigned AUTO_INCREMENT` | کلید اصلی |
| `wc_product_id` | `bigint(20) unsigned` | آیدی محصول/متغیر در ووکامرس (برای یتیم‌ها 0 است) |
| `wc_variation_sku` | `varchar(100)` | کد محصول (SKU) در ووکامرس |
| `snapp_shop_id` | `varchar(100)` | شناسه محصول در اسنپ‌شاپ |
| `snapp_product_name` | `varchar(255)` | عنوان محصول در اسنپ‌شاپ |
| `is_ignored` | `tinyint(1)` | نادیده‌گرفتن در لیست یتیم‌ها (0 یا 1) |
| `snapp_price` | `bigint(20) unsigned` | آخرین قیمت ثبت‌شده در اسنپ (تومان) |
| `snapp_stock` | `int(11)` | آخرین موجودی ثبت‌شده در اسنپ |
| `last_synced` | `timestamp` | زمان آخرین همگام‌سازی موفق |

**کلیدها و ایندکس‌ها:**
* `PRIMARY KEY (id)`
* `UNIQUE KEY unique_mapping (wc_variation_sku, snapp_shop_id)`
* `UNIQUE KEY unique_snapp_id (snapp_shop_id)` *(حل قطعی Race Condition)*
* ایندکس روی `wc_product_id`، `wc_variation_sku` و `last_synced`.

---

### ۲. جدول لاگ‌های همگام‌سازی: `wsc_sync_log`
ثبت تاریخچه دقیق هر درخواست تغییر قیمت یا موجودی به تفکیک محصول و شناسه اسنپ.

| فیلد | نوع داده | توضیحات |
| :--- | :--- | :--- |
| `id` | `bigint(20) unsigned AUTO_INCREMENT` | کلید اصلی |
| `product_id` | `bigint(20) unsigned` | شناسه محصول/متغیر در وردپرس |
| `parent_id` | `bigint(20) unsigned` | شناسه محصول والد (در صورت متغیر بودن) |
| `sku` | `varchar(100)` | کد محصول |
| `snapp_id` | `varchar(100)` | شناسه اسنپ‌شاپ |
| `price_sent` | `bigint(20) unsigned` | قیمت ارسال شده (تومان) |
| `stock_sent` | `int(11)` | موجودی ارسال شده |
| `status` | `varchar(20)` | `success` / `failed` / `permanent_failed` |
| `attempt` | `tinyint(1)` | شماره تلاش (1، 2، 3) |
| `error_message` | `text` | متن پیام خطای دریافتی از اسنپ یا وردپرس |
| `created_at` | `datetime` | تاریخ و زمان ثبت لاگ |

---

### ۳. جدول سفارشات اسنپ‌شاپ: `wsc_snapp_orders`
نگهداری سوابق تمامی سفارشات، کنسلی‌ها و مرجوعی‌های دریافت شده از API اسنپ‌شاپ.

| فیلد | نوع داده | توضیحات |
| :--- | :--- | :--- |
| `id` | `bigint(20) unsigned AUTO_INCREMENT` | کلید اصلی |
| `order_number` | `varchar(100) UNIQUE` | شماره سفارش اسنپ‌شاپ |
| `snapp_order_id` | `varchar(100)` | شناسه داخلی سفارش در اسنپ |
| `wc_order_id` | `bigint(20) unsigned` | شناسه سفارش متناظر در ووکامرس |
| `wc_order_created` | `tinyint(1)` | آیا فاکتور در ووکامرس ایجاد شده است؟ |
| `snapp_status` | `varchar(50)` | نوع رویداد اسنپ (`NEW_ORDER`, `CANCELLATION`, ...) |
| `local_status` | `varchar(50)` | وضعیت محلی (`pending`, `created`, `cancelled`, `return_requested`, `returned`) |
| `order_date` | `datetime` | تاریخ ثبت سفارش |
| `cancel_date` | `datetime` | تاریخ لغو سفارش |
| `return_request_date` | `datetime` | تاریخ ثبت درخواست مرجوعی |
| `return_confirmed_date`| `datetime` | تاریخ تأیید مرجوعی توسط اسنپ |
| `return_received_date` | `date` | تاریخ بازگشت فیزیکی کالا به فروشگاه (ورود دستی ادمین) |
| `items_json` | `longtext` | محتوای کامل اقلام سفارش در قالب JSON |
| `total_amount` | `bigint(20) unsigned` | مبلغ کل سفارش |
| `sync_errors` | `text` | خطاهای رخ داده در حین پردازش (مثل SKU یافت نشد) |
| `stock_manually_adjusted`| `tinyint(1)` | پرچم تنظیم دستی موجودی |

---

### ۴. جدول اعلان‌ها: `wsc_notifications`
مدیریت هشدارهای ادمین برای رویدادهای بحرانی.

| فیلد | نوع داده | توضیحات |
| :--- | :--- | :--- |
| `id` | `bigint(20) unsigned AUTO_INCREMENT` | کلید اصلی |
| `type` | `varchar(50)` | نوع اعلان (`new_order`, `return_requested`, `return_confirmed`, `sync_error`) |
| `title` | `varchar(255)` | عنوان اعلان |
| `message` | `text` | متن کامل پیام |
| `order_id` | `bigint(20) unsigned` | شناسه سفارش در جدول `wsc_snapp_orders` |
| `is_read` | `tinyint(1)` | وضعیت خوانده شدن (0 یا 1) |
| `created_at` | `datetime` | تاریخ ایجاد |

---

## 5. فرایند همگام‌سازی قیمت و موجودی (Price & Inventory Sync)

### گام‌های اجرای همگام‌سازی:
1. **شنود هوک‌ها (`WSC_Product_Hooks`):**
   * هنگام کاهش موجودی در ثبت سفارش ووکامرس (`woocommerce_reduce_stock`) ➔ با اولویت `realtime`
   * هنگام تغییر موجودی محصول/متغیر (`woocommerce_product_set_stock`, `woocommerce_variation_set_stock`) ➔ با اولویت `batch`
   * هنگام ویرایش قیمت یا مشخصات محصول (`woocommerce_update_product`, `woocommerce_update_product_variation`) ➔ با اولویت `batch`
2. **زمان‌بندی در Action Scheduler (`WSC_Queue_Manager`):**
   * اکشن‌های `realtime` با `as_enqueue_async_action` فوراً در پس‌زمینه اجرا می‌شوند.
   * اکشن‌های `batch` با تأخیر ۶۰ ثانیه‌ای ثبت می‌شوند تا تغییرات متوالی تجمیع شوند.
   * جلوگیری از ثبت کارهای تکراری (Duplicate prevention).
3. **اجرای Job در پس‌زمینه (`wsc_run_single_product_sync_job`):**
   * فراخوانی `WSC_Sync_Coordinator::sync_product($product_id)`.
   * **محاسبه قیمت نهایی (`WSC_Product_Manager::calculate_final_price`):**
     1. اولویت ۱: قیمت دستی وارد شده در متاباکس اسنپ محصول (`_snappshop_manual_price`)
     2. اولویت ۲: در صورت وجود درصد افزایش سراسری (`default_price_percent`) ➔ $\text{Price} \times (1 + \frac{\text{percent}}{100})$
     3. اولویت ۳: قیمت عادی ووکامرس (`get_price()`)
     4. تمامی قیمت‌ها به نزدیک‌ترین **۱۰۰ تومان** گرد می‌شوند (`round($price, -2)`).
   * **بررسی وضعیت FBS:** اگر کالا دارای موجودی امانی در انبار اسنپ باشد، موجودی فروشگاه به عنوان موجودی اسنپ ارسال نمی‌شود و موجودی انبار اسنپ حفظ می‌گردد.
4. **ارسال به API اسنپ‌شاپ به صورت دسته‌ای (۵۰ تایی):**
   * فراخوانی متد `PATCH /vendors/{vendor_id}/products`.
   * بررسی نتیجه هر آیتم، بروزرسانی قیمت و موجودی در جدول نگاشت (`wsc_snappshop_mapping`) و ثبت لاگ در `wsc_sync_log`.
5. **مکانیسم تلاش مجدد (Smart Retry):**
   * در صورت بروز خطاهای موقت (سرور اسنپ، تایم‌اوت)، ریتارای با فرمول Exponential Backoff و Jitter تصادفی تا حداکثر ۳ بار انجام می‌شود ($60 \times 2^{\text{attempt}-1} + \text{jitter}$).

---

## 6. فرایند مدیریت و همگام‌سازی سفارشات (Orders Synchronization)

```mermaid
sequenceDiagram
    autonumber
    participant Cron as WSC_Order_Cron (هر ۵ دقیقه)
    participant Sync as WSC_Order_Sync
    participant API as SnappShop API
    participant DB as wsc_snapp_orders
    participant Woo as WooCommerce Orders

    Cron->>Sync: فراخوانی sync_events()
    Sync->>API: GET /orders/events?cursor={last_cursor}
    API-->>Sync: بازگشت لیست رویدادها + next_cursor
    
    loop روی هر رویداد (Event)
        alt NEW_ORDER
            Sync->>API: استعلام جزئیات سفارش (بررسی FBS و نوع ارسال)
            Sync->>DB: ذخیره اطلاعات سفارش (وضعیت pending)
            Sync->>Woo: ایجاد سفارش با وضعیت wc-snapp-pending
            Woo-->>Sync: بازگشت wc_order_id (کاهش خودکار موجودی ووکامرس)
            Sync->>DB: بروزرسانی با wc_order_id (وضعیت created)
        else CANCELLATION
            Sync->>DB: تغییر local_status به cancelled
            Sync->>Woo: تغییر وضعیت سفارش به wc-snapp-cancelled
        else RETURN_REQUESTED / RETURN_CONFIRMED
            Sync->>DB: تغییر local_status به returned
            Sync->>Woo: تغییر وضعیت سفارش به wc-snapp-returned
            Sync->>Sync: ثبت اعلان هشدار مرجوعی برای ادمین
        end
    end
    
    Sync->>Sync: ذخیره next_cursor در تنظیمات
```

### ویژگی‌های کلیدی پردازش سفارشات:
* **محدودیت تاریخ حسابداری (`accounting_sync_start_date`):** سفارشات ثبت شده قبل از تاریخ تعیین شده در تنظیمات، وارد ووکامرس نمی‌شوند تا موجودی‌های قدیمی دستخوش تغییر نشوند.
* **مکانیسم Fallback خودکار:** اگر اندپوینت رویدادها پاسخی نداد یا رویدادی برنگرداند، سیستم به طور خودکار اندپوینت لیست سفارشات ۳ روز اخیر (`GET /orders`) را فراخوانی می‌کند.
* **وضعیت‌های سفارشی سفارش ووکامرس:**
  * `wc-snapp-pending`: در انتظار (اسنپ‌شاپ)
  * `wc-snapp-shipped`: ارسال شده (اسنپ‌شاپ)
  * `wc-snapp-cancelled`: لغو شده (اسنپ‌شاپ) - بدون بازگشت خودکار موجودی به انبار فروشگاه
  * `wc-snapp-returned`: مرجوعی (اسنپ‌شاپ)
* **ثبت تاریخ بازگشت فیزیکی کالا:** در صفحه سفارشات، ادمین می‌تواند تاریخ شمسی بازگشت فیزیکی کالا به مغازه را ثبت کند تا به موجودی ووکامرس اضافه شود.

---

## 7. مدیریت کالاهای امانی انبار اسنپ (FBS Inventory)

وقتی سفارشی در اسنپ لغو شده یا مرجوع می‌شود، کالا در انبار فیزیکی اسنپ باقی می‌ماند (تا زمانی که به فروشگاه عودت داده شود).

کلاس کمکی `WSC_FBS_Helper::get_fbs_inventory()` با فرمول زیر موجودی امانی لایو هر SKU را محاسبه می‌کند:

$$\text{FBS Inventory} = \text{Cancelled \& Returned Items} - \text{Returned to Store} - \text{FBS Sales}$$

* **هنگام سفارش جدید:** اگر در API اسنپ مقدار `item_origin != 'VENDOR'` باشد، سفارش به عنوان **ارسال از انبار اسنپ** علامت‌گذاری شده (`_snapp_fulfilled_by_warehouse = 'yes'`) و هوک `woocommerce_can_reduce_order_stock` مانع از کسر مجدد موجودی انبار ووکامرس می‌گردد.
* **باکس هشدار در پنل مدیریت:** در صفحه ویرایش چنین سفارشاتی، یک کادر هشدار زرد رنگ به متصدی انبار اطلاع می‌دهد که این سفارش قبلاً در انبار اسنپ بوده و نیازی به بسته‌بندی و ارسال فیزیکی ندارد.

---

## 8. سرویس ارتباط با API اسنپ‌شاپ (API Service & Resiliency)

کلاس `WSC_API_Service` لایه ارتباطی با `https://apix.snappshop.ir/automation/v1` است.

### اندپوینت‌های استفاده‌شده:
1. `GET /vendors/{vendor_id}/products?page={page}`: دریافت لیست محصولات جهت ساخت جدول نگاشت.
2. `GET /vendors/{vendor_id}/products/{product_id}`: بررسی لایو یک محصول در اسنپ.
3. `PATCH /vendors/{vendor_id}/products`: به‌روزرسانی قیمت و موجودی دسته‌ای.
4. `GET /vendors/{vendor_id}/orders/events?cursor={cursor}`: دریافت رویدادهای بلادرنگ سفارشات.
5. `GET /vendors/{vendor_id}/orders/{order_number}`: دریافت جزئیات کامل سفارش (نوع ارسال، انبار مبدأ).
6. `GET /vendors/{vendor_id}/orders`: دریافت لیست کلی سفارشات در یک بازه تاریخی (Fallback).

### مکانیسم‌های حفاظتی کلاینت HTTP:
* **احراز هویت:** هدرهای `Authorization: Bearer {token}` و `User-Agent: {custom_agent}`.
* **مدیریت Rate Limit (HTTP 429):** خواندن هدر `Retry-After` و توقف اجرای اسکریپت به مدت لازم قبل از تلاش مجدد.
* **خطاهای شبکه و سرور (5xx, Timeouts):** تلاش مجدد تا ۳ بار با تاخیر فزاینده.
* **اعتبارسنجی Schema:** اطمینان از صحت ساختار پاسخ JSON قبل از تحویل به لایه‌های بالاتر.

---

## 9. محصولات یتیم (Orphaned Products)

کالاهایی که در پنل اسنپ‌شاپ وجود دارند اما در ووکامرس یافت نمی‌شوند (یا فاقد SKU هستند و یا SKU آنها با محصولات سایت همخوانی ندارد):
* در جدول `wsc_snappshop_mapping` با `wc_product_id = 0` ذخیره می‌شوند.
* در منوی **«محصولات ناموجود»** با بج تعداد نمایش داده می‌شوند.
* ادمین می‌تواند آنها را نادیده بگیرد (`is_ignored = 1`) یا با ایجاد کالا در ووکامرس و همگام‌سازی مجدد، آنها را مپ کند.

---

## 10. سیستم لاگ‌گیری و اعلان‌ها (Logging & Notifications)

### لاگ‌های همگام‌سازی:
* کلاس `WSC_Sync_Log_Repository` تمام تلاش‌های سینک را ذخیره می‌کند.
* صفحه اختصاصی **گزارش همگام‌سازی** در منوی ادمین با قابلیت جستجو بر اساس SKU، شناسه اسنپ، وضعیت (موفق/ناموفق) و بازه تاریخی.
* حذف دسته‌ای یا خودکار لاگ‌های قدیمی‌تر از ۳۰ روز.

### اعلان‌های پنل و ایمیل:
* کلاس `WSC_Notification_Manager` برای ثبت سفارش جدید، خطای سینک و درخواست‌های مرجوعی اعلان ایجاد می‌کند.
* در صورت فعال بودن چک‌باکس تنظیمات، همزمان به ایمیل ادمین سایت اطلاعیه ارسال می‌شود.

---

## 11. ماژول نگهبان و مدیریت حافظه (Watchdog & Performance)

برای جلوگیری از Fatal Error ناشی از کمبود حافظه در سرورهای با حجم بالای محصول:
1. **اسکریپت `wsc-watchdog.php`:**
   * پایش تعداد اجرای هوک‌ها (در صورت فراتر رفتن از ۳۰۰ هزار، پروسه متوقف می‌شود).
   * شناسایی جهش‌های ناگهانی حافظه (> 30MB) و ثبت در لاگ.
2. **غیرفعال‌سازی کش در عملیات سنگین:**
   * استفاده از `wp_suspend_cache_addition(true)` در پردازش‌های دسته‌ای.
   * نوشتن کوئری‌های مستقیم SQL در `prepare_products_data` به جای استفاده از `wc_get_product` برای جلوگیری از لود کل متادیتاها در RAM.
3. **تغییر تنظیمات Action Scheduler در `wsc-jobs.php`:**
   * افزایش محدودیت زمانی پردازش هر بچ به ۹۰ ثانیه.
   * افزایش سایز هر بچ به ۱۰۰ اکشن.

---

## 12. صفحات و منوهای پنل مدیریت (Admin UI)

تمامی صفحات زیرمنوی «اسنپ شاپ» به شرح زیر هستند:

1. **داشبورد (`wsc-main-page`):** نمایش وضعیت کلی و دکمه دریافت اولیه شناسه محصولات از اسنپ.
2. **تنظیمات (`wsc-settings-page`):** تنظیم Token، User-Agent، Vendor ID، درصد سراسری افزایش قیمت، تاریخ شروع همگام‌سازی و نوتیفیکیشن ایمیل.
3. **همگام‌سازی دستی (`wsc-manual-sync`):**
   * جدول کلیه محصولات مپ شده به همراه قیمت و موجودی اسنپ و ووکامرس.
   * دکمه‌های همگام‌سازی تکی، همگام‌سازی همگانی، **همگام‌سازی فقط محصولات دارای مغایرت**، و **بررسی و بروزرسانی لایو از اسنپ**.
4. **لیست سفارشات (`wsc-order-list`):** جدول سفارشات اسنپ، وضعیت ثبت در ووکامرس، خطاهای SKU، مودال جزئیات اقلام، فیلد ثبت تاریخ شمسی عودت فیزیکی و لینک ثبت کالای معیوب/خسارت.
5. **کالاهای امانی اسنپ (`wsc-fbs-report`):** گزارش آماری کاردکسی اقلام موجود در انبار اسنپ، کالاهای فروخته شده و ریز تراکنش‌ها.
6. **پیگیری خسارت‌ها و مطالبات اسنپ (`wsc-claims`):** ماژول مدیریت کالاهای آسیب‌دیده حین حمل یا مرجوعی معیوب مشتری، ثبت شماره تیکت اسنپ، مبالغ خسارت، وضعیت تسویه/واریز غرامت یا مرجوعی به کارخانه با دکمه‌های اقدام سریع.
7. **محصولات ناموجود (`wsc-orphaned-products`):** مدیریت کالاهای یتیم در اسنپ.
8. **گزارش همگام‌سازی (`wsc-sync-logs`):** جدول لاگ‌ها و فیلترهای پیشرفته.
9. **اعلان‌ها (`wsc-notifications`):** مرکز هشدارهای سفارشات و مرجوعی‌ها.
10. **ثبت سفارش دستی (`wsc-manual-order`):** فرم ایجاد سفارش دستی برای اسنپ‌شاپ جهت مغایرت‌گیری انبار.
11. **درون‌ریزی CSV (`wsc-csv-import`):** آپلود فایل قیمت رقبا و ثبت متادیتای `_competitor_lowest_price`.
12. **مهاجرت (`wsc-migration`):** مشاهده پیشرفت ارتقای ساختار دیتابیس.
13. **تسویه حساب و سود و زیان (`wsc-store-settlement`):** ماژول مالی اختصاصی جهت تسویه حساب با فروشگاه برای اقلام انبار پژواک (محاسبه کارمزد ۱۴٪ از بهای خرید و بدهی فروشگاه) به همراه تب گزارش سود و زیان، کسورات اسنپ و سود ناخالص سایر انبارها (پاندا، ویانزا و...).

---

## 13. فهرست متادیتاها و تنظیمات وردپرس (Options & Postmeta)

### مقادیر جدول `wp_options`:
* `wsc_settings`: آرایه تنظیمات اصلی (توکن، شناسه فروشگاه، درصد و ...).
* `wsc_db_version`: نسخه اسکیما دیتابیس (در حال حاضر `3.0.0`).
* `wsc_last_order_cursor`: نشانگر آخرین صفحه رویدادهای سفارش خوانده شده از اسنپ.
* `wsc_migration_state`: وضعیت جاری مهاجرت ناهمگام دیتابیس.

### متادیتاهای محصولات (`wp_postmeta`):
* `_snappshop_manual_price`: قیمت دستی اختصاصی اسنپ برای این محصول (اولویت بالاتر از درصد سراسری).
* `_competitor_lowest_price`: کمترین قیمت رقبا (بای‌باکس اسنپ) درون‌ریزی شده از CSV.
* `_wsc_last_sync_time`: تاریخ و ساعت آخرین همگام‌سازی موفق با اسنپ.
* `_wsc_last_sync_status`: وضعیت آخرین همگام‌سازی (`success`, `failed`, `partial`).
* `_wsc_sync_attempt`: تعداد تلاش‌های ناموفق در صف ریتارای.

### متادیتاهای سفارشات (`wp_postmeta` برای سفارشات ووکامرس):
* `_is_snapp_order`: با مقدار `yes` نشان‌دهنده سفارش اسنپ‌شاپ است.
* `_snapp_order_number`: شماره سفارش در اسنپ‌شاپ.
* `_snapp_fulfilled_by_warehouse`: مقدار `yes` مشخص می‌کند کالا از انبار اسنپ صادر شده و موجودی فروشگاه نباید کسر شود.
* `_snapp_delivery_type`: نوع تحویل (`EXPRESS`, `NORMAL`, `NEXT_DAY`).
* `_snapp_item_origin`: مبدأ کالا (`VENDOR`, `WAREHOUSE`).

---

## 14. راهنمای توسعه و نگهداری (Developer Guide)

### افزودن یک فیلد یا تغییر رفتار در همگام‌سازی قیمت:
* منطق قیمت‌گذاری در `includes/class-wsc-product-manager.php` متمرکز است.
* در صورتی که نیاز به محاسبه مالیات، تخفیف‌های زمان‌دار یا فرمول‌های پیچیده‌تر دارید، متد `calculate_final_price` و همچنین کوئری SQL در `WSC_Sync_Coordinator::prepare_products_data` باید همگام شوند.

### نحوه اجرای دستی یک Job در کد:
```php
// ارسال فوری یک محصول به صف همگام‌سازی
$queue = WSC_Plugin::get_instance()->get_queue_manager();
$queue->schedule_product_sync( $product_id, 'realtime' );

// فراخوانی مستقیم همگام‌سازی یک محصول بدون صف
$coordinator = WSC_Plugin::get_instance()->get_sync_coordinator();
$result = $coordinator->sync_product( $product_id );
```

### فراخوانی دستی دریافت سفارشات:
```php
$order_sync = WSC_Plugin::get_instance()->get_order_sync();
$result = $order_sync->sync_events();
```

### نکات امنیتی و کارایی در توسعه‌های آینده:
1. **همواره از کوئری‌های بهینه استفاده کنید:** از لود کردن آرایه کامل محصولات با `wc_get_products( ['limit' => -1] )` اکیداً خودداری کنید؛ همیشه از chunking و ریپازیتوری‌ها استفاده فرمایید.
2. **بررسی Nonce و دسترسی ادمین:** تمامی اکشن‌های AJAX باید با `check_permission_and_nonce()` اعتبارسنجی شوند.
3. **تغییرات دیتابیس:** در صورت نیاز به افزودن ستون یا ایندکس جدید، نسخه `WSC_Activator::DB_SCHEMA_VERSION` را افزایش داده و متد مربوطه را در `WSC_Migration_Runner` ثبت کنید.
