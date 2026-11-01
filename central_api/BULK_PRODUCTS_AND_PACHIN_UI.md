# محصولات عمده و رابط Pachin UI — سند صورت مساله و طرح

## ۱. صورت مساله و خواسته‌ها

### ۱.۱ دو بخش فروش
- **بخش تکی (واریانت‌ها)**: محصولات با برند، مدل، رنگ، سایز و غیره که به وردپرس هم sync می‌شوند.
- **بخش عمده**: محصولات عمده که در سرویس مرکزی و Pachin UI مدیریت می‌شوند و **به وردپرس ارسال نمی‌شوند** (کاملاً جدا).

### ۱.۲ دو نوع محصول عمده
1. **مرتبط با تکی (واریانت)**  
   مثال: برند شیما، مدل استانبول، سایزهای 40 تا 44 با تگ 4045. یک محصول عمده به نام «شیما مدل استانبول 40–44» داریم که به همان والد محصول متغیر (`products.id`) وابسته است.
2. **فقط عمده**  
   اصلاً به‌صورت تکی فروخته نمی‌شوند؛ فقط عمده. این‌ها فیلدهای مجزا می‌خواهند مثل **تعداد در بسته** و **بسته‌بندی‌های مختلف**.

### ۱.۳ بسته‌بندی و تعداد در بسته
- یک محصول می‌تواند **چند نوع بسته‌بندی** داشته باشد:
  - مثلاً یک بسته ۱۲ تایی و دو بسته ۱۵ تایی.
  - محصول دیگر فقط بسته ۲۰ تایی.
- هر «بسته» یک موجودی جدا دارد (تعداد باقی‌مانده در آن بسته).  
  یعنی ردیف‌های موجودی در سطح **بسته** (پک) نگه‌داری می‌شوند، نه فقط یک عدد کلی.

### ۱.۴ فروش تک از عمده و کاهش از بسته
- وقتی یک عدد به‌صورت **تک** از محصول عمده فروخته می‌شود، باید مشخص شود از **کدام بسته** برداشته شده تا همان بسته یک عدد کم شود.
- مثال: دو بسته ۱۵ تایی داریم. یک جفت (۲ عدد) تک فروخته می‌شود → نتیجه: یک بسته ۱۴ تایی و یک بسته ۱۵ تایی.
- اگر دوباره یک جفت تک فروخته شود، سیستم/کاربر باید بتواند انتخاب کند از بسته ۱۴ تایی کم شود یا از ۱۵ تایی (تا موقع فروش عمده در تعداد بسته مشکلی پیش نیاید).

### ۱.۵ قیمت تک برای محصول عمده
- محصولات عمده می‌توانند یک **قیمت تک** داشته باشند (برای وقتی که از بسته به‌صورت تک فروخته می‌شود).
- این قیمت تک به‌صورت **درصدی** یا **ثابت** نسبت به قیمت عمده تعریف می‌شود.

### ۱.۶ امکان فروش تک (تیک)
- هر محصول عمده یک **تیک/فلگ** دارد: **امکان فروش به‌صورت تک** (allow_single_sale).
- اگر این تیک برداشته شود، آن محصول **فقط** به‌صورت عمده (بسته) فروخته می‌شود و در UI بخش تکی قابل فروش نیست.

### ۱.۷ Pachin UI
- در **Pachin UI** باید مدیریت کامل روی:
  - ایجاد و ویرایش محصولات عمده،
  - تعریف بسته‌بندی‌ها و موجودی بسته‌ها،
  - فروش عمده و فروش تک از عمده،  
  به‌صورت **مستقل از بخش تکی** وجود داشته باشد؛ در عین حال در صورت نیاز بتوان به محصول تکی (واریانت) **ارتباط** داد.

---

## ۲. آنچه تا الان انجام شده (وضعیت فعلی)

### ۲.۱ دیتابیس
- جدول **`bulk_products`** با فیلدها:
  - `id`, `product_id` (FK به `products.id`، **nullable** برای محصولات فقط عمده)، `name`, `sku` (یکتا)،
  - `wholesale_selling_price`, `purchase_price`, `sync_status`, `ItemCode`,
  - `default_accounting_warehouse_id`, `description`,
  - **`allow_single_sale`**, **`single_price_type`** (percent/fixed), **`single_price_value`**,
  - `created_at`, `updated_at`.
- جدول **`bulk_pack_inventory`**: هر ردیف = یک بسته فیزیکی (`bulk_product_id`, `pack_size`, `current_count`, `warehouse_id`).
- اسکریپت‌ها (یک بار اجرا شوند): ابتدا `api/fix_schema_bulk_products.php`، سپس `api/fix_schema_bulk_products_v2.php`.

### ۲.۲ مدل و لایه داده
- **مدل**: `models/BulkProduct.php`.
- **ریپازیتوری**: `repositories/BulkProductRepository.php` (لیست، findById, findBySku, findPendingSync, createOrUpdate, updateSyncStatusAndItemCode, delete).
- **سرویس**: `services/BulkProductService.php` (لیست، ایجاد/ویرایش، getBulkProductsForSync، حذف).

### ۲.۳ APIهای موجود
- **`api/bulk_products.php`**: GET (لیست + فیلتر `product_id`, `search`, `sync_status`, **`allow_single_sale`**؛ `?id=` برای یک مورد؛ `?with_computed_single_price=1` برای قیمت تک محاسبه‌شده)، POST (ایجاد/ویرایش با فیلدهای allow_single_sale، single_price_type، single_price_value)، DELETE ?id=.
- **`api/bulk_products_to_sync.php`**: GET — فقط رکوردهای با `sync_status = PENDING_SYNC` برای حسابداری.
- **`api/bulk_pack_inventory.php`**: GET لیست بسته‌ها با `bulk_product_id`؛ POST با `action`: `add_packs`, `sell_single`, `sell_full_pack`.
- تگ‌ها: **`api/taggables.php`** با `taggable_type=bulk` و `taggable_id=<id bulk_products>`.

### ۲.۴ وردپرس
- فقط **product_variants** به صف وردپرس می‌روند؛ **bulk_products** به وردپرس ارسال نمی‌شوند (بخش عمده در سایت وردپرس جدا است).

---

## ۳. طراحی داده (برای ادامه کار)

### ۳.۱ توسعه جدول `bulk_products`
- **`product_id`**: nullable شود تا محصولات **فقط عمده** بدون ارتباط به والد تکی داشته باشیم.
- **`allow_single_sale`**: BOOLEAN — آیا امکان فروش به‌صورت تک وجود دارد.
- **`single_price_type`**: ENUM('percent','fixed') NULL — نوع تعیین قیمت تک (درصدی یا ثابت).
- **`single_price_value`**: DECIMAL NULL — مقدار درصد یا مبلغ ثابت برای قیمت تک.

### ۳.۲ جدول `bulk_pack_inventory` (موجودی در سطح بسته)
هر ردیف = یک **بسته فیزیکی** با تعداد باقی‌مانده در همان بسته.

| فیلد | نوع | توضیح |
|------|-----|--------|
| id | PK | |
| bulk_product_id | FK | محصول عمده |
| pack_size | INT | تعداد در بسته (مثلاً 12، 15، 20) |
| current_count | INT | تعداد باقی‌مانده در این بسته |
| warehouse_id | INT NULL | انبار (در صورت نیاز) |
| created_at, updated_at | | |

مثال: دو بسته ۱۵ تایی → دو ردیف با `pack_size=15`, `current_count=15`. فروش ۲ عدد تک از یکی → یک ردیف `current_count=13` و یکی `15` (یا ۱۴ و ۱۴ بسته به انتخاب). فروش یک بسته کامل عمده → حذف یک ردیف یا `current_count=0`.

### ۳.۳ جریان فروش
- **فروش تک از عمده**: انتخاب بسته (مثلاً با id ردیف در `bulk_pack_inventory`) و کم کردن `current_count` به اندازه تعداد فروخته‌شده.
- **فروش عمده (بسته کامل)**: کم کردن یک یا چند «بسته» (حذف ردیف یا صفر کردن current_count).

---

## ۴. TODO List — کارهای انجام‌شده و باقی‌مانده

### فاز ۱ — اسکیما و مدل پایه ✅
- [x] **۱.۱** اجرای اسکیمای جدید: `product_id` در `bulk_products` nullable؛ فیلدهای `allow_single_sale`, `single_price_type`, `single_price_value` اضافه شد.
- [x] **۱.۲** جدول `bulk_pack_inventory` و اسکریپت `api/fix_schema_bulk_products_v2.php` ایجاد شد.
- [x] **۱.۳** مدل `BulkProduct` و `BulkProductRepository` و `BulkProductService` به‌روز شدند (product_id اختیاری، فیلدهای جدید).

### فاز ۲ — موجودی بسته ✅
- [x] **۲.۱** مدل `BulkPackInventory` و `BulkPackInventoryRepository` و `BulkPackInventoryService` اضافه شد.
- [x] **۲.۲** سرویس: لیست بسته‌ها، افزودن بسته، فروش تک از بسته (decrement)، فروش بسته کامل (حذف ردیف بسته).
- [x] **۲.۳** API `api/bulk_pack_inventory.php`: GET لیست بسته‌ها با `bulk_product_id`؛ POST با `action`: `add_packs`, `sell_single`, `sell_full_pack`.

### فاز ۳ — Pachin UI و یکپارچه‌سازی
- [x] **۳.۱** مستندسازی endpointها در زیر آمده.
- [x] **۳.۲** فیلتر `allow_single_sale` و پارامتر `with_computed_single_price=1` در GET لیست محصولات عمده اضافه شد؛ `computed_single_unit_price` در پاسخ برگردانده می‌شود.

### فاز ۴ — تست و به‌روزرسانی نهایی
- [ ] **۴.۱** تست سناریو: محصول فقط عمده، محصول عمده+تک، چند بسته‌بندی، فروش تک و فروش بسته.
- [ ] **۴.۲** پس از اتمام کارهای روز، این بخش به‌روز شود.

---

## ۴.۱ endpointهای Pachin UI (مدیریت عمده و فروش)

| کار | متد | Endpoint | پارامترها / بدنه |
|-----|-----|----------|-------------------|
| لیست محصولات عمده | GET | `api/bulk_products.php` | `product_id`, `search`, `sync_status`, `limit`, `offset` |
| یک محصول عمده | GET | `api/bulk_products.php?id=` | |
| ایجاد/ویرایش محصول عمده | POST | `api/bulk_products.php` | `product_id` (اختیاری), `name`, `sku`, `wholesale_selling_price`, `allow_single_sale`, `single_price_type`, `single_price_value`, ... |
| حذف محصول عمده | DELETE | `api/bulk_products.php?id=` | |
| لیست بسته‌های یک محصول | GET | `api/bulk_pack_inventory.php?bulk_product_id=` | اختیاری: `warehouse_id` |
| افزودن بسته | POST | `api/bulk_pack_inventory.php` | `action: add_packs`, `bulk_product_id`, `pack_size`, `number_of_packs`, `warehouse_id`? |
| فروش تک از بسته | POST | `api/bulk_pack_inventory.php` | `action: sell_single`, `pack_id`, `quantity` |
| فروش بسته کامل | POST | `api/bulk_pack_inventory.php` | `action: sell_full_pack`, `pack_id` |
| فیلتر «فقط قابل فروش تک» | GET | `api/bulk_products.php?allow_single_sale=1` | |
| قیمت تک محاسبه‌شده | GET | `api/bulk_products.php?with_computed_single_price=1` | در هر رکورد `computed_single_unit_price` بر اساس percent/fixed برگردانده می‌شود. |

**قیمت تک محاسبه‌شده (در UI):** اگر `single_price_type` = `percent` و `single_price_value` = 10 و `wholesale_selling_price` = 1000 → قیمت تک = 1000 * (1 + 10/100) یا طبق تعریف شما. اگر `fixed` و `single_price_value` = 50 → قیمت تک = 1000 + 50. منطق دقیق (مثلاً درصد روی قیمت عمده یا روی هزینه) را در پچین UI یا در یک helper API مرکزی تعیین کنید.

---

## ۵. نحوه ادامه کار (از فردا)

1. این فایل را باز کنید و از بخش **۴. TODO List** ببینید آخرین کار انجام‌شده کدام است.
2. در کد، با جستجوی `bulk_pack_inventory` یا `BulkPackInventory` می‌توانید فایل‌های مرتبط را پیدا کنید.
3. باقی‌مانده: تست سناریوها (فاز ۴.۱) و در صورت نیاز اتصال به سفارش/فاکتور در Pachin UI.

---

## ۶. فهرست فایل‌های اضافه/تغییر یافته

| فایل | وضعیت |
|------|--------|
| `BULK_PRODUCTS_AND_PACHIN_UI.md` | سند صورت مساله و TODO |
| `api/fix_schema_bulk_products.php` | ایجاد اولیه جدول bulk_products |
| `api/fix_schema_bulk_products_v2.php` | توسعه bulk_products + ایجاد bulk_pack_inventory |
| `models/BulkProduct.php` | فیلدهای allow_single_sale، single_price_type، single_price_value |
| `models/BulkPackInventory.php` | **جدید** |
| `repositories/BulkProductRepository.php` | فیلدهای جدید + فیلتر allow_single_sale |
| `repositories/BulkPackInventoryRepository.php` | **جدید** |
| `services/BulkProductService.php` | product_id اختیاری، computeSingleUnitPrice، list با with_computed_single_price |
| `services/BulkPackInventoryService.php` | **جدید** |
| `api/bulk_products.php` | فیلدهای جدید، فیلتر allow_single_sale، with_computed_single_price |
| `api/bulk_pack_inventory.php` | **جدید** |

### صفحات Pachin UI (برای تست با API)

| فایل | توضیح |
|------|--------|
| `pachin_ui/bulk_products.php` | لیست محصولات عمده، فیلتر جستجو و فروش تک، لینک افزودن/ویرایش/بسته‌ها |
| `pachin_ui/bulk_product_form.php` | فرم ایجاد/ویرایش محصول عمده (نام، SKU، والد، قیمت، امکان فروش تک، قیمت تک) |
| `pachin_ui/bulk_product_action.php` | ارسال فرم به API (ذخیره / حذف) |
| `pachin_ui/bulk_pack_inventory.php` | لیست بسته‌های یک محصول عمده، افزودن بسته، فروش تک از بسته، فروش بسته کامل |
| `pachin_ui/bulk_pack_action.php` | ارسال عملیات بسته به API |
| منوی سایدبار | زیر «عملیات گروهی» لینک «محصولات عمده» اضافه شده است. |

---

*آخرین به‌روزرسانی: فازهای ۱ و ۲ و ۳ (به‌جز تست) انجام شد. صفحات مدیریت در pachin_ui برای تست با API اضافه شدند.*
