<?php
// setup_assets.php
// اسکریپت خودکار برای دانلود و نصب فایل‌های استاتیک (CSS, JS, Fonts)
// جهت رفع وابستگی به CDN و افزایش سرعت در ایران

set_time_limit(300); // افزایش زمان اجرا به ۵ دقیقه

function downloadFile($url, $path) {
    echo "Downloading: " . basename($path) . "... ";
    
    // Ensure directory exists
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }

    $fp = fopen($path, 'w+');
    $ch = curl_init(str_replace(" ", "%20", $url));
    curl_setopt($ch, CURLOPT_TIMEOUT, 50);
    curl_setopt($ch, CURLOPT_FILE, $fp); 
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); // برای جلوگیری از خطای SSL در برخی سرورها
    curl_exec($ch); 
    $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    fclose($fp);

    if ($statusCode == 200 && filesize($path) > 0) {
        echo "<span style='color:green'>OK</span><br>";
        return true;
    } else {
        echo "<span style='color:red'>FAILED (Status: $statusCode)</span><br>";
        if (file_exists($path)) unlink($path); // حذف فایل ناقص
        return false;
    }
}

function writeCssFile($path, $content) {
    $dir = dirname($path);
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    file_put_contents($path, $content);
    echo "Created CSS: " . basename($path) . " ... <span style='color:green'>OK</span><br>";
}

echo "<h1>Pachin Assets Downloader</h1>";
echo "<hr>";

$baseDir = __DIR__ . '/assets';

// 1. Bootstrap CSS & JS
downloadFile('https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css', $baseDir . '/css/bootstrap.min.css');
downloadFile('https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js', $baseDir . '/js/bootstrap.bundle.min.js');

// 2. Animate.css
downloadFile('https://cdnjs.cloudflare.com/ajax/libs/animate.css/4.1.1/animate.min.css', $baseDir . '/css/animate.min.css');

// 3. Bootstrap Icons
// دانلود فونت‌ها
downloadFile('https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/fonts/bootstrap-icons.woff2', $baseDir . '/fonts/bootstrap-icons.woff2');
downloadFile('https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/fonts/bootstrap-icons.woff', $baseDir . '/fonts/bootstrap-icons.woff');

// دانلود و اصلاح CSS آیکون‌ها برای اشاره به پوشه فونت محلی
$biCssUrl = 'https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css';
$biCssContent = file_get_contents($biCssUrl);
if ($biCssContent) {
    // تغییر مسیر فونت‌ها از نسبی CDN به نسبی محلی (../fonts/)
    // فایل اصلی CDN مسیرش "./fonts/..." است، اما ما css را در /css/ میگذاریم و فونت را در /fonts/
    // پس باید بشود "../fonts/"
    // اما در CDN، ساختار font/bootstrap-icons.css و font/fonts/... است.
    // ما میخواهیم assets/css/bi.css و assets/fonts/...
    // پس آدرس باید "../fonts/bootstrap-icons.woff2" باشد.
    
    // بوت استرپ آیکون در فایل min شده معمولاً url("./fonts/...") دارد.
    $biCssContent = str_replace('url("./fonts/', 'url("../fonts/', $biCssContent);
    $biCssContent = str_replace("url('./fonts/", 'url("../fonts/', $biCssContent);
    
    writeCssFile($baseDir . '/css/bootstrap-icons.min.css', $biCssContent);
} else {
    echo "Failed to fetch Bootstrap Icons CSS.<br>";
}

// 4. Vazirmatn Font (Farsi Digits)
// دانلود فونت‌ها (فقط وزن‌های اصلی)
$vazirBase = 'https://cdn.jsdelivr.net/gh/rastikerdar/vazirmatn@v33.003/misc/Farsi-Digits/fonts/webfonts';
downloadFile("$vazirBase/Vazirmatn-FD-Regular.woff2", $baseDir . '/fonts/Vazirmatn-FD-Regular.woff2');
downloadFile("$vazirBase/Vazirmatn-FD-Bold.woff2", $baseDir . '/fonts/Vazirmatn-FD-Bold.woff2');
downloadFile("$vazirBase/Vazirmatn-FD-Medium.woff2", $baseDir . '/fonts/Vazirmatn-FD-Medium.woff2');

// ساخت فایل CSS اختصاصی برای وزیر
$vazirCss = "
@font-face {
  font-family: 'Vazirmatn';
  src: url('../fonts/Vazirmatn-FD-Regular.woff2') format('woff2');
  font-weight: 400;
  font-style: normal;
  font-display: swap;
}
@font-face {
  font-family: 'Vazirmatn';
  src: url('../fonts/Vazirmatn-FD-Medium.woff2') format('woff2');
  font-weight: 500;
  font-style: normal;
  font-display: swap;
}
@font-face {
  font-family: 'Vazirmatn';
  src: url('../fonts/Vazirmatn-FD-Bold.woff2') format('woff2');
  font-weight: 700;
  font-style: normal;
  font-display: swap;
}
";
writeCssFile($baseDir . '/css/vazir.css', $vazirCss);

echo "<hr>";
echo "<h3>All operations completed.</h3>";
echo "<p>Now update your header.php to link to:</p>";
echo "<ul>
<li>assets/css/bootstrap.min.css</li>
<li>assets/js/bootstrap.bundle.min.js</li>
<li>assets/css/animate.min.css</li>
<li>assets/css/bootstrap-icons.min.css</li>
<li>assets/css/vazir.css</li>
</ul>";
?>
