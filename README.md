# پروژه پاچین (نسخه دمو و محیط توسعه هوش مصنوعی)

این مخزن حاوی کلیه فایل‌های برنامه‌نویسی‌شده پروژه یکپارچه‌سازی پاچین، وردپرس/ووکامرس، عامل محلی حسابداری برلیان و دیتابیس‌های مرتبط با داده‌های نمونه واقعی می‌باشد.

---

## 🏗️ ساختار پروژه

`	ext
├── central_api/          # وب‌سرویس و هسته مرکزی پاچین (PHP)
│   ├── api/              # اندپوینت‌های API برای وب‌هوک‌ها، تلگرام، بله، روبیکا، کالاها و انبار
│   ├── services/         # سرویس‌های همگام‌سازی، قیمت‌گذاری و اتصال به هوش مصنوعی (Atria / Gemini)
│   └── config/           # فایل‌های پیکربندی و اتصال به دیتابیس
├── pachin_ui/            # پنل مدیریت و رابط کاربری وب پاچین (PHP + Bootstrap + JS)
│   ├── assets/           # استایل‌ها، فونت‌ها و اسکریپت‌ها
│   ├── includes/         # هدر، فوتر و کامپوننت‌های مشترک
│   └── price_updater_components/ # ماژول به‌روزرسانی قیمت و تطبیق اکسل/PDF
├── pachin_agent/         # عامل محلی ویندوز (C# .NET WinForms)
│   ├── Services/         # سرویس‌های ارتباط با SQL Server حسابداری، صف مرکزی و پرینتر حرارتی
│   ├── MainForm.cs       # فرم اصلی مانیتورینگ ایجنت محلی
│   └── appsettings.json  # تنظیمات اتصال به SQL Server و Central API
├── app/                  # میکروسرویس پایتون
│   ├── main.py           # وب‌سرویس سریع پایتون
│   └── requirements.txt  # نیازمندی‌های پایتون
├── wordpress/            # وب‌سایت اصلی وردپرس و ووکامرس
│   ├── wp-content/       # افزونه‌ها (پلاگین‌های سفارشی پاچین، اتصال اسنپ‌شاپ، بله و...) و قالب فعال Woodmart
│   └── wp-config.php     # تنظیمات اتصال به دیتابیس وردپرس
└── database/             # اسکریپت‌های ساختار و نمونه داده‌های واقعی
    ├── 01_dafeir_server_pachin_sample.sql           # ساختار کامل دیتابیس پاچین + نمونه رکوردها
    ├── 02_dafeir_siteasli_wordpress_sample.sql      # ساختار کامل دیتابیس وردپرس + نمونه محصولات و تنظیمات
    ├── 03_brilliant_accounting_sqlserver_sample.sql # ساختار ۱۴۱ جدول حسابداری برلیان + نمونه اسناد واقعی
    └── 04_pachin_queue_sqlserver_sample.sql         # ساختار صف مرکزی در SQL Server
`

---

## 🗄️ اطلاعات دیتابیس‌ها و نحوه ایمپورت

### ۱. دیتابیس پاچین (MySQL - dafeir_server):
- شامل جداول محصولات، تنوع‌ها (product_variants)، موجودی انبارها (inventory)، صف‌های پیام‌رسان‌ها (messenger_queue) و لاگ‌ها.
- **ایمپورت**: فایل database/01_dafeir_server_pachin_sample.sql در دیتابیس با نام dafeir_server.

### ۲. دیتابیس وردپرس و ووکامرس (MySQL - dafeir_siteasli):
- شامل جداول پیش‌فرض وردپرس و افزونه‌های ووکامرس، اسنپ‌شاپ، و تنظیمات تم Woodmart همراه با محصولات و متادیتاهای نمونه.
- **ایمپورت**: فایل database/02_dafeir_siteasli_wordpress_sample.sql در دیتابیس با نام dafeir_siteasli.

### ۳. دیتابیس حسابداری برلیان (SQL Server - as90_data_E##brilliant1#bas90_sql):
- شامل تعاریف انبار (nbar, nbar1)، کالاها (kala, kalasa)، اسناد ورود و خروج (orod, orodr, khoroj, khorojr)، طرف‌حساب‌ها (	araf) و شماره‌اندازها (counter).
- **ایمپورت**: اجرای فایل database/03_brilliant_accounting_sqlserver_sample.sql در SQL Server.

### ۴. دیتابیس صف تبادل محلی (SQL Server - pachin):
- جدول CentralSyncQueue برای ارتباط محلی با حسابداری.
- **ایمپورت**: اجرای فایل database/04_pachin_queue_sqlserver_sample.sql.

---

## 🔐 فایل‌های حساس و امنیت
برای حفظ امنیت، فایل‌های حجیم مدیا (wp-content/uploads)، فایل‌های کامپایل‌شده باینری (in/, obj/)، و لاگ‌های قدیمی نادیده گرفته شده‌اند تا مخزن سبک و آماده توسعه باشد.
