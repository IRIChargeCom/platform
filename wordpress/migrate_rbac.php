<?php
// migrate_rbac.php
// اسکریپت مهاجرت به سیستم مدیریت دسترسی داینامیک (RBAC)

require_once 'central_api/config/config.php';
require_once 'central_api/config/Database.php';

header('Content-Type: text/plain; charset=utf-8');

try {
    $database = new Database();
    $db = $database->getConnection();

    echo "شروع عملیات مهاجرت دیتابیس...\n";

    // 1. ایجاد جدول roles
    $sqlRoles = "CREATE TABLE IF NOT EXISTS `roles` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `name` varchar(50) NOT NULL,
        `slug` varchar(50) NOT NULL,
        `permissions` text COMMENT 'JSON array of access keys',
        `description` varchar(255) DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `slug` (`slug`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";
    
    $db->exec($sqlRoles);
    echo "- جدول roles ایجاد یا بررسی شد.\n";

    // 2. تعریف دسترسی‌های سیستم (Permissions)
    // این لیست تمام صفحات و قابلیت‌های کلیدی سیستم است
    $allPermissions = [
        'dashboard_view',       // داشبورد
        'product_create',       // ایجاد محصول
        'base_info_manage',     // مدیریت اطلاعات پایه (برند، مدل، رنگ، تگ)
        'category_manage',      // مدیریت دسته‌بندی‌ها
        'warehouse_manage',     // مدیریت انبارها
        'bulk_operations',      // عملیات گروهی (منوی مادر)
        'bulk_entry',           // ثبت ورودی گروهی
        'product_search',       // جستجوی محصولات
        'product_edit',         // ویرایش محصول (قیمت و ...)
        'product_delete',       // حذف محصول
        'stock_adjust',         // اصلاح موجودی
        'price_update',         // آپدیت گروهی قیمت
        'settings_manage',      // اتصالات و تنظیمات (منوی مادر)
        'mapping_manage',       // اتصال دسته‌بندی و ویژگی
        'queue_manage',         // صف‌ها (همگام‌سازی و ووکامرس)
        'users_manage',         // مدیریت کاربران و نقش‌ها
        'logs_view',            // مشاهده لاگ‌ها
        'orders_manage'         // مدیریت سفارشات
    ];

    // 3. درج نقش‌های پیش‌فرض
    
    // A. مدیر کل (دسترسی کامل)
    $adminPerms = json_encode($allPermissions);
    insertRole($db, 'مدیر کل', 'admin', $adminPerms, 'دسترسی کامل به تمام بخش‌های سیستم');

    // B. اپراتور (دسترسی‌های عملیاتی)
    $operatorPerms = json_encode([
        'dashboard_view', 'product_create', 'base_info_manage', 
        'bulk_operations', 'bulk_entry', 'product_search', 'product_edit', 
        'stock_adjust', 'price_update'
    ]);
    insertRole($db, 'اپراتور', 'operator', $operatorPerms, 'دسترسی به بخش‌های کالا و موجودی');

    // C. همیار (دسترسی محدود - مثلا فقط ثبت ورودی و جستجو)
    $assistantPerms = json_encode([
        'dashboard_view', 'product_search', 'bulk_operations', 'bulk_entry'
    ]);
    insertRole($db, 'همیار', 'assistant', $assistantPerms, 'دسترسی محدود جهت کمک در انبار');

    echo "- نقش‌های پیش‌فرض (مدیر کل، اپراتور، همیار) ایجاد یا به‌روزرسانی شدند.\n";

    // 4. آپدیت جدول users
    // بررسی وجود ستون role_id
    $checkCol = $db->query("SHOW COLUMNS FROM `users` LIKE 'role_id'");
    if (!$checkCol->fetch()) {
        $db->exec("ALTER TABLE `users` ADD COLUMN `role_id` int(11) DEFAULT NULL AFTER `role`");
        $db->exec("ALTER TABLE `users` ADD CONSTRAINT `fk_users_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE SET NULL");
        echo "- ستون role_id به جدول users اضافه شد.\n";
        
        // 5. مهاجرت داده‌های قدیمی (String Role) به جدید (ID)
        $stmt = $db->query("SELECT id FROM roles WHERE slug = 'admin'");
        $adminId = $stmt->fetchColumn();
        
        $stmt = $db->query("SELECT id FROM roles WHERE slug = 'operator'");
        $operatorId = $stmt->fetchColumn();

        // هر کسی که قبلاً admin بوده
        $db->exec("UPDATE `users` SET `role_id` = $adminId WHERE `role` = 'admin'");
        // هر کسی که operator بوده یا نقش نامشخص داشته
        $db->exec("UPDATE `users` SET `role_id` = $operatorId WHERE `role` != 'admin' OR `role` IS NULL");
        
        echo "- کاربران قدیمی به نقش‌های جدید متصل شدند.\n";
    } else {
        echo "- ستون role_id از قبل وجود دارد.\n";
    }

    echo "\nمهاجرت با موفقیت انجام شد!";

} catch (PDOException $e) {
    echo "خطا: " . $e->getMessage();
}

function insertRole($db, $name, $slug, $perms, $desc) {
    $stmt = $db->prepare("INSERT INTO roles (name, slug, permissions, description) VALUES (:name, :slug, :perms, :desc) 
                          ON DUPLICATE KEY UPDATE permissions = :perms, description = :desc"); // Update perms if exists to sync logic
    $stmt->execute([':name' => $name, ':slug' => $slug, ':perms' => $perms, ':desc' => $desc]);
}
?>