<?php
/**
 * ===================================================================
 * Migration 009: گسترش سیستم دسته‌بندی‌ها
 * ===================================================================
 *
 * این migration ساختار دسته‌بندی‌ها را از یک سطح ساده به یک سیستم
 * سلسله‌مراتبی (درختی) کامل ارتقا می‌دهد.
 *
 * تغییرات اعمال شده:
 * ─────────────────────────────────────────────────────────────────
 * ۱. جدول `categories` — ستون‌های جدید:
 *    - parent_id       : شناسه والد (برای ساختار درختی)
 *    - slug            : آدرس URL (مثال: bags/sports-bags)
 *    - sort_order      : ترتیب نمایش
 *    - is_active       : فعال/غیرفعال
 *    - meta_title      : عنوان سئو
 *    - meta_description: توضیحات سئو
 *    - category_description: متن غنی دسته (۱۵۰-۳۰۰ کلمه)
 *    - seo_noindex     : جلوگیری از ایندکس صفحات فیلتر شده
 *    - woo_category_id : شناسه دسته در WooCommerce
 *    - woo_synced_at   : آخرین زمان همگام‌سازی با WooCommerce
 *    - shipping_matrix : حذف نشده، برای سازگاری با کدهای قدیمی
 *
 * ۲. جدول `tags` — ستون‌های جدید:
 *    - tag_type        : نوع تگ (VARCHAR آزاد: gender/style/usage/...)
 *    - slug            : آدرس URL تگ
 *    - sort_order      : ترتیب نمایش
 *    - woo_attribute_id: شناسه attribute در WooCommerce
 *
 * ۳. جدول جدید `category_tags`:
 *    - رابطه بین دسته‌بندی‌ها و تگ‌های filter مخصوص آنها
 *    - فرزندان تگ‌های والد خود را به‌ارث می‌برند (در لایه Service)
 *    - is_required: آیا این فیلتر برای این دسته اجباری است؟
 *
 * پیش‌نیازها:
 *    - جدول `categories` از قبل وجود دارد
 *    - جدول `tags` از قبل وجود دارد
 *
 * ایمن برای اجرای مجدد: بله (بررسی SHOW COLUMNS قبل از ALTER)
 *
 * بکاپ قبل از اجرا: backup_before_cat_expansion_1405-07-09.sql
 * تاریخ: ۱۴۰۵/۰۷/۰۹
 * ===================================================================
 */

header('Content-Type: text/plain; charset=utf-8');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

// ─────────────────────────────────────────────────────────────────
// Helper: بررسی وجود ستون قبل از اضافه کردن آن
// ─────────────────────────────────────────────────────────────────
function columnExists(PDO $db, string $table, string $column): bool {
    $stmt = $db->prepare("SHOW COLUMNS FROM `{$table}` LIKE :col");
    $stmt->execute([':col' => $column]);
    return $stmt->rowCount() > 0;
}

// ─────────────────────────────────────────────────────────────────
// Helper: بررسی وجود جدول قبل از ساخت آن
// ─────────────────────────────────────────────────────────────────
function tableExists(PDO $db, string $dbName, string $table): bool {
    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM information_schema.tables 
         WHERE table_schema = :db AND table_name = :tbl"
    );
    $stmt->execute([':db' => $dbName, ':tbl' => $table]);
    return (int)$stmt->fetchColumn() > 0;
}

try {
    $database = new Database();
    $db = $database->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // نام دیتابیس از config
    $dbName = defined('DB_NAME') ? DB_NAME : 'dafeir_server';

    echo "=================================================================\n";
    echo "Migration 009: گسترش سیستم دسته‌بندی‌ها\n";
    echo "=================================================================\n\n";

    // ─────────────────────────────────────────────────────────────────
    // بخش ۱: بهبود جدول `categories`
    // ─────────────────────────────────────────────────────────────────
    echo "--- بخش ۱: بهبود جدول categories ---\n";

    // ۱.۱ parent_id — پشتیبانی از ساختار درختی
    if (!columnExists($db, 'categories', 'parent_id')) {
        $db->exec("ALTER TABLE categories 
                   ADD COLUMN parent_id INT NULL DEFAULT NULL 
                   COMMENT 'شناسه دسته والد — NULL یعنی دسته ریشه (Root)'
                   AFTER id");
        echo " ✓ ستون parent_id اضافه شد.\n";
    } else {
        echo " - ستون parent_id از قبل وجود دارد.\n";
    }

    // ۱.۲ slug — URL تمیز (مثال: bags, bags/sports-bags)
    if (!columnExists($db, 'categories', 'slug')) {
        $db->exec("ALTER TABLE categories 
                   ADD COLUMN slug VARCHAR(255) NULL DEFAULT NULL 
                   COMMENT 'آدرس URL دسته — مثال: bags/sports-bags'
                   AFTER name");
        // ایندکس unique برای slug (جلوگیری از تکرار URL)
        $db->exec("ALTER TABLE categories ADD UNIQUE INDEX idx_cat_slug (slug)");
        echo " ✓ ستون slug اضافه شد.\n";
    } else {
        echo " - ستون slug از قبل وجود دارد.\n";
    }

    // ۱.۳ sort_order — ترتیب نمایش دسته‌ها
    if (!columnExists($db, 'categories', 'sort_order')) {
        $db->exec("ALTER TABLE categories 
                   ADD COLUMN sort_order INT NOT NULL DEFAULT 0 
                   COMMENT 'ترتیب نمایش — عدد کمتر = اولویت بالاتر'");
        echo " ✓ ستون sort_order اضافه شد.\n";
    } else {
        echo " - ستون sort_order از قبل وجود دارد.\n";
    }

    // ۱.۴ is_active — فعال یا غیرفعال کردن دسته
    if (!columnExists($db, 'categories', 'is_active')) {
        $db->exec("ALTER TABLE categories 
                   ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 
                   COMMENT '1=فعال، 0=غیرفعال (پنهان از سایت)'");
        echo " ✓ ستون is_active اضافه شد.\n";
    } else {
        echo " - ستون is_active از قبل وجود دارد.\n";
    }

    // ۱.۵ meta_title — عنوان سئو
    if (!columnExists($db, 'categories', 'meta_title')) {
        $db->exec("ALTER TABLE categories 
                   ADD COLUMN meta_title VARCHAR(255) NULL DEFAULT NULL 
                   COMMENT 'عنوان SEO صفحه دسته — حداکثر ۶۰ کاراکتر توصیه می‌شود'");
        echo " ✓ ستون meta_title اضافه شد.\n";
    } else {
        echo " - ستون meta_title از قبل وجود دارد.\n";
    }

    // ۱.۶ meta_description — توضیحات سئو
    if (!columnExists($db, 'categories', 'meta_description')) {
        $db->exec("ALTER TABLE categories 
                   ADD COLUMN meta_description TEXT NULL DEFAULT NULL 
                   COMMENT 'توضیحات SEO صفحه دسته — حداکثر ۱۶۰ کاراکتر توصیه می‌شود'");
        echo " ✓ ستون meta_description اضافه شد.\n";
    } else {
        echo " - ستون meta_description از قبل وجود دارد.\n";
    }

    // ۱.۷ category_description — متن غنی دسته برای سئو (۱۵۰-۳۰۰ کلمه)
    if (!columnExists($db, 'categories', 'category_description')) {
        $db->exec("ALTER TABLE categories 
                   ADD COLUMN category_description TEXT NULL DEFAULT NULL 
                   COMMENT 'متن توضیحی غنی صفحه دسته — ۱۵۰ تا ۳۰۰ کلمه برای سئو'");
        echo " ✓ ستون category_description اضافه شد.\n";
    } else {
        echo " - ستون category_description از قبل وجود دارد.\n";
    }

    // ۱.۸ seo_noindex — جلوگیری از ایندکس صفحات فیلتر شده
    if (!columnExists($db, 'categories', 'seo_noindex')) {
        $db->exec("ALTER TABLE categories 
                   ADD COLUMN seo_noindex TINYINT(1) NOT NULL DEFAULT 0 
                   COMMENT '0=ایندکس (پیش‌فرض)، 1=noindex برای صفحات فیلتر شده بی‌ارزش'");
        echo " ✓ ستون seo_noindex اضافه شد.\n";
    } else {
        echo " - ستون seo_noindex از قبل وجود دارد.\n";
    }

    // ۱.۹ woo_category_id — شناسه دسته در WooCommerce
    if (!columnExists($db, 'categories', 'woo_category_id')) {
        $db->exec("ALTER TABLE categories 
                   ADD COLUMN woo_category_id INT NULL DEFAULT NULL 
                   COMMENT 'شناسه دسته‌بندی در WooCommerce برای همگام‌سازی'");
        echo " ✓ ستون woo_category_id اضافه شد.\n";
    } else {
        echo " - ستون woo_category_id از قبل وجود دارد.\n";
    }

    // ۱.۱۰ woo_synced_at — آخرین زمان همگام‌سازی با WooCommerce
    if (!columnExists($db, 'categories', 'woo_synced_at')) {
        $db->exec("ALTER TABLE categories 
                   ADD COLUMN woo_synced_at TIMESTAMP NULL DEFAULT NULL 
                   COMMENT 'آخرین زمان همگام‌سازی با WooCommerce'");
        echo " ✓ ستون woo_synced_at اضافه شد.\n";
    } else {
        echo " - ستون woo_synced_at از قبل وجود دارد.\n";
    }

    // ۱.۱۱ shipping_matrix — از قبل وجود دارد، فقط بررسی می‌کنیم
    if (!columnExists($db, 'categories', 'shipping_matrix')) {
        $db->exec("ALTER TABLE categories 
                   ADD COLUMN shipping_matrix LONGTEXT NULL DEFAULT NULL 
                   COMMENT 'ماتریس هزینه‌های ارسال به صورت JSON'");
        echo " ✓ ستون shipping_matrix اضافه شد.\n";
    } else {
        echo " - ستون shipping_matrix از قبل وجود دارد.\n";
    }

    // ایندکس برای parent_id (جستجوی فرزندان سریع)
    $idxCheck = $db->query("SHOW INDEX FROM categories WHERE Key_name = 'idx_cat_parent'")->rowCount();
    if ($idxCheck == 0) {
        $db->exec("ALTER TABLE categories ADD INDEX idx_cat_parent (parent_id)");
        echo " ✓ ایندکس idx_cat_parent اضافه شد.\n";
    }

    echo "\n";

    // ─────────────────────────────────────────────────────────────────
    // بخش ۲: بهبود جدول `tags`
    // ─────────────────────────────────────────────────────────────────
    echo "--- بخش ۲: بهبود جدول tags ---\n";

    // ۲.۱ tag_type — نوع تگ (VARCHAR آزاد: gender, style, usage, material, ...)
    if (!columnExists($db, 'tags', 'tag_type')) {
        $db->exec("ALTER TABLE tags 
                   ADD COLUMN tag_type VARCHAR(50) NULL DEFAULT NULL 
                   COMMENT 'نوع تگ — آزاد: gender, style, usage, material, color, brand, size'
                   AFTER name");
        echo " ✓ ستون tag_type اضافه شد.\n";
    } else {
        echo " - ستون tag_type از قبل وجود دارد.\n";
    }

    // ۲.۲ slug — آدرس URL تگ
    if (!columnExists($db, 'tags', 'slug')) {
        $db->exec("ALTER TABLE tags 
                   ADD COLUMN slug VARCHAR(100) NULL DEFAULT NULL 
                   COMMENT 'آدرس URL تگ برای فیلتر — مثال: womens, crossbody'");
        $db->exec("ALTER TABLE tags ADD UNIQUE INDEX idx_tag_slug (slug)");
        echo " ✓ ستون slug اضافه شد.\n";
    } else {
        echo " - ستون slug از قبل وجود دارد.\n";
    }

    // ۲.۳ sort_order — ترتیب نمایش تگ‌ها در فیلتر
    if (!columnExists($db, 'tags', 'sort_order')) {
        $db->exec("ALTER TABLE tags 
                   ADD COLUMN sort_order INT NOT NULL DEFAULT 0 
                   COMMENT 'ترتیب نمایش در بخش فیلترها'");
        echo " ✓ ستون sort_order اضافه شد.\n";
    } else {
        echo " - ستون sort_order از قبل وجود دارد.\n";
    }

    // ۲.۴ woo_attribute_id — شناسه attribute در WooCommerce
    if (!columnExists($db, 'tags', 'woo_attribute_id')) {
        $db->exec("ALTER TABLE tags 
                   ADD COLUMN woo_attribute_id INT NULL DEFAULT NULL 
                   COMMENT 'شناسه attribute متناظر در WooCommerce برای همگام‌سازی فیلترها'");
        echo " ✓ ستون woo_attribute_id اضافه شد.\n";
    } else {
        echo " - ستون woo_attribute_id از قبل وجود دارد.\n";
    }

    echo "\n";

    // ─────────────────────────────────────────────────────────────────
    // بخش ۳: ساخت جدول جدید `category_tags`
    // ─────────────────────────────────────────────────────────────────
    echo "--- بخش ۳: ساخت جدول category_tags ---\n";

    if (!tableExists($db, $dbName, 'category_tags')) {
        $db->exec("CREATE TABLE category_tags (
            id          INT AUTO_INCREMENT PRIMARY KEY            COMMENT 'شناسه منحصر به فرد',
            category_id INT NOT NULL                              COMMENT 'شناسه دسته‌بندی',
            tag_id      INT NOT NULL                              COMMENT 'شناسه تگ فیلتر',
            is_inherited TINYINT(1) NOT NULL DEFAULT 0            COMMENT 'رکورد اضافه‌شده از والد (۰=مستقیم، ۱=ارث‌بری)',
            sort_order  INT NOT NULL DEFAULT 0                    COMMENT 'ترتیب نمایش این تگ در این دسته',
            created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'تاریخ افزودن',

            UNIQUE KEY uq_category_tag (category_id, tag_id),
            KEY idx_ct_category  (category_id),
            KEY idx_ct_tag       (tag_id),
            KEY idx_ct_inherited (is_inherited),

            CONSTRAINT fk_ct_category FOREIGN KEY (category_id) 
                REFERENCES categories(id) ON DELETE CASCADE ON UPDATE CASCADE,
            CONSTRAINT fk_ct_tag FOREIGN KEY (tag_id) 
                REFERENCES tags(id) ON DELETE CASCADE ON UPDATE CASCADE

        ) ENGINE=InnoDB 
          DEFAULT CHARSET=utf8mb4 
          COLLATE=utf8mb4_unicode_ci
          COMMENT='تگ‌های filter اختصاصی هر دسته‌بندی — ارث‌بری در لایه Service انجام می‌شود'
        ");
        echo " ✓ جدول category_tags ساخته شد.\n";
    } else {
        echo " - جدول category_tags از قبل وجود دارد.\n";
    }

    echo "\n";
    echo "=================================================================\n";
    echo "✅ Migration 009 با موفقیت اجرا شد.\n";
    echo "=================================================================\n\n";

    // خلاصه وضعیت نهایی
    echo "وضعیت جداول:\n";
    $result = $db->query("SHOW COLUMNS FROM categories")->fetchAll(PDO::FETCH_ASSOC);
    echo "  categories: " . count($result) . " ستون\n";
    $result = $db->query("SHOW COLUMNS FROM tags")->fetchAll(PDO::FETCH_ASSOC);
    echo "  tags: " . count($result) . " ستون\n";
    $result = $db->query("SHOW COLUMNS FROM category_tags")->fetchAll(PDO::FETCH_ASSOC);
    echo "  category_tags: " . count($result) . " ستون (جدید)\n";

} catch (PDOException $e) {
    http_response_code(500);
    echo "\n❌ Migration با خطا مواجه شد:\n";
    echo $e->getMessage() . "\n";
}
?>
