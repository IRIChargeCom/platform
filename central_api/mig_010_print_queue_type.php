<?php
/**
 * مایگریشن افزودن نوع چاپ (print_type) به جدول order_print_queue
 * و ثبت تنظیمات پیش‌فرض لیبل انبار اسنپ در system_settings
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/Database.php';

try {
    $database = new Database();
    $db = $database->getConnection();
    if (!$db) {
        throw new Exception("خطا در اتصال به پایگاه داده مرکزی.");
    }

    // ۱. افزودن ستون print_type به order_print_queue در صورت نبودن
    $colCheck = $db->query("SHOW COLUMNS FROM `order_print_queue` LIKE 'print_type'")->fetch(PDO::FETCH_ASSOC);
    if (!$colCheck) {
        $db->exec("ALTER TABLE `order_print_queue` ADD COLUMN `print_type` VARCHAR(30) NOT NULL DEFAULT 'ORDER_RECEIPT' COMMENT 'نوع تسک چاپ: ORDER_RECEIPT یا WAREHOUSE_LABEL' AFTER `id`");
        $db->exec("ALTER TABLE `order_print_queue` ADD INDEX `idx_print_type` (`print_type`)");
        echo "✅ ستون print_type به جدول order_print_queue اضافه شد.\n";
    } else {
        echo "ℹ️ ستون print_type از قبل وجود دارد.\n";
    }

    // ۲. ثبت تنظیمات پیش‌فرض لیبل انبار در system_settings
    $defaultSettings = [
        'roll_mode'         => 'CONTINUOUS_ROLL', // CONTINUOUS_ROLL | DIE_CUT_LABEL
        'paper_width_mm'    => 55,
        'label_width_mm'    => 50,
        'label_height_mm'   => 30,
        'columns'           => 1,
        'gap_x_mm'          => 2,
        'gap_y_mm'          => 2,
        'margin_top_mm'     => 1,
        'margin_left_mm'    => 1,
        'show_product_name' => true,
        'show_sku'          => true,
        'show_panel_label'  => false,
        'font_size_pt'      => 7.5,
        'barcode_height_px' => 54,
    ];

    $stmt = $db->prepare("INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`, `description`) VALUES (:k, :v, :d)");
    $stmt->execute([
        ':k' => 'snapp_warehouse_label_settings',
        ':v' => json_encode($defaultSettings, JSON_UNESCAPED_UNICODE),
        ':d' => 'تنظیمات چاپ لیبل انبار اسنپ روی پرینتر حرارتی (رول پیوسته یا برچسب تکی/دوتایی)'
    ]);

    echo "✅ تنظیمات پیش‌فرض لیبل انبار اسنپ در system_settings ثبت شد.\n";
} catch (Exception $e) {
    echo "❌ خطا در اجرای مایگریشن: " . $e->getMessage() . "\n";
    exit(1);
}
