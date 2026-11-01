<?php
/**
 * Force Sync All Mapped Products to Snapp
 * فایل را در روت وردپرس بسازید و یکبار از مرورگر باز کنید، بعد فایل را حذف کنید.
 */

require_once __DIR__ . '/wp-load.php';

// فقط ادمین سایت می‌تواند اجرا کند
if ( ! current_user_can( 'manage_options' ) ) {
    wp_die( 'دسترسی غیرمجاز' );
}

// بررسی وجود Action Scheduler
if ( ! function_exists( 'as_schedule_single_action' ) ) {
    wp_die( 'Action Scheduler فعال نیست. لطفاً پلاگین را بررسی کنید.' );
}

// دریافت تمام محصولات مپ شده (حتی variations)
$products = wc_get_products( array(
    'limit'  => -1,
    'type'   => array( 'simple', 'variation' ), // شامل متغیرها هم می‌شود
    'meta_key'   => '_wsc_snapp_product_id',
    'meta_compare' => 'EXISTS'
) );

if ( empty( $products ) ) {
    wp_die( 'هیچ محصول مپ شده‌ای یافت نشد.' );
}

$settings = get_option( 'wsc_settings' );
if ( empty( $settings['api_token'] ) ) {
    wp_die( 'تنظیمات API پلاگین کامل نیست. توکن موجود نیست.' );
}

$count = 0;
$errors = 0;

foreach ( $products as $product ) {
    $product_id = $product->get_id();
    
    // زمان‌بندی هر محصول با ۱ ثانیه تأخیر نسبت به قبلی (برای جلوگیری از بار زیاد روی سرور)
    $delay = $count * 1; // تأخیر به ثانیه - 490 محصول = حدود 8 دقیقه
    
    $scheduled = as_schedule_single_action(
        time() + $delay,
        'wsc_run_single_product_sync_job',
        array( $product_id, $settings ),
        'wsc-batch-sync'
    );
    
    if ( $scheduled ) {
        $count++;
    } else {
        $errors++;
    }
}

echo "<h2>نتیجه همگام‌سازی اولیه</h2>";
echo "<p>تعداد کل محصولات مپ شده: " . count( $products ) . "</p>";
echo "<p>تعداد محصولات زمانبندی شده: {$count}</p>";
echo "<p>تعداد خطا: {$errors}</p>";
echo "<p>هر محصول حدود ۶۰ ثانیه بعد از زمانبندی خود پردازش می‌شود. مجموعاً حدود ۸ دقیقه طول می‌کشد تا همه فرستاده شوند.</p>";