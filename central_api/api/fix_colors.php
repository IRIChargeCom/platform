<?php
// central_api/api/fix_colors.php

header("Content-Type: text/plain");
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

try {
    $database = new Database();
    $db = $database->getConnection();

    echo "1. Adding hex_code column to colors table...\n";
    // Check if column exists first (to avoid error)
    $checkCol = $db->query("SHOW COLUMNS FROM colors LIKE 'hex_code'");
    if ($checkCol->rowCount() == 0) {
        $db->exec("ALTER TABLE colors ADD COLUMN hex_code VARCHAR(7) DEFAULT NULL");
        echo "   -> Column 'hex_code' added successfully.\n";
    } else {
        echo "   -> Column 'hex_code' already exists.\n";
    }

    echo "2. Updating colors with hex codes...\n";
    
    // Mapping based on user provided list + standard colors
    $colorMap = [
        'مشکی' => '#000000',
        'کرم' => '#f5f5dc',
        'سبز' => '#008000',
        'سرمه ای' => '#000080',
        'طوسی' => '#808080',
        'نارنجی' => '#ffa500',
        'صورتی' => '#ffc0cb',
        'کالباسی' => '#d98296',
        'بنفش' => '#800080',
        'سفید و شیری' => '#fffff0',
        'عسلی' => '#c68e17',
        'آبی' => '#0000ff',
        'قرمز' => '#ff0000',
        'طلایی' => '#ffd700',
        'سرخابی' => '#ff00ff',
        'قهوه ای' => '#a52a2a',
        'نسکافه ای' => '#9e7e5e',
        'زرشکی' => '#800000',
        'لیمویی' => '#ccff00',
        'گلبهی' => '#ff9999',
        'زرد' => '#ffff00',
        'پلاتینی' => '#e5e4e2',
        'سبزابی فیروزه ای' => '#40e0d0',
        'طوسی کمرنگ' => '#d3d3d3',
        'سیلور' => '#c0c0c0',
        'فسفری' => '#ccff00',
        'صورتی کالباسی' => '#eeb5b6',
        'صورتی سرخابی' => '#ff1493',
        'صورتی گلبهی' => '#ff91a4',
        'لواشکی' => '#8b0000',
        'یشمی' => '#004929',
        'سفید' => '#ffffff',
        'سبز کمرنگ' => '#90ee90',
        'آبی روشن' => '#add8e6',
        'صورتی طوسی' => '#d8bfd8',
        'طوسی صورتی' => '#d8bfd8',
        'صدری' => '#a9ba9d',
        'دودی' => '#696969',
        'زیتونی' => '#808000',
        'کرم زیره زیتونی' => '#f5f5dc',
        'کالباسی زیره کرم' => '#d98296',
        'سفید زیره کرم' => '#ffffff',
        'مشکی زیره کرم' => '#000000',
        'زیتونی زیره زیتونی' => '#808000',
        'مشکی زیره مشکی' => '#000000',
        'عسلی زیره عسلی' => '#c68e17',
        'کالباسی زیره کالباسی' => '#d98296',
        'طوسی زیره طوسی' => '#808080',
        'کرم زیره کرم' => '#f5f5dc',
        'پسته ای' => '#befd73',
        'شتری' => '#c19a6b',
        'مشکی زیره سفید' => '#000000',
        'طوسی سبز' => '#8f9779',
        'آبی طوسی' => '#6699cc',
        'مشکی سفید' => '#000000' // Dominant color
    ];

    $stmt = $db->prepare("UPDATE colors SET hex_code = :hex WHERE name LIKE :name");
    
    foreach ($colorMap as $name => $hex) {
        // Use LIKE to match 'سرمه ای' with 'سرمه ای' (handling spaces)
        // But exact match is better if names are clean.
        // Let's use trim.
        $stmt->bindValue(':hex', $hex);
        $stmt->bindValue(':name', trim($name));
        $stmt->execute();
    }
    
    echo "   -> Colors updated.\n";
    echo "Done.";

} catch (Exception $e) {
    echo "Error: " . $e->getMessage();
}
?>
