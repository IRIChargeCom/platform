<?php
// pachin_ui/cert_install.php
// راهنمای نصب گواهی امنیتی شبکه لوکال برای کارمندان (اندروید، آیفون، ویندوز)

// اگر کاربر روی دانلود کلیک کرد، فایل را با هدر رسمی گواهی CA بفرست
if (isset($_GET['download'])) {
    $certFile = __DIR__ . '/rootCA.crt';
    if (file_exists($certFile)) {
        header('Content-Description: File Transfer');
        header('Content-Type: application/x-x509-ca-cert');
        header('Content-Disposition: attachment; filename="rootCA.crt"');
        header('Expires: 0');
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
        header('Pragma: public');
        header('Content-Length: ' . filesize($certFile));
        readfile($certFile);
        exit;
    } else {
        http_response_code(404);
        die('فایل گواهی یافت نشد.');
    }
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>راهنمای نصب گواهی امنیتی شبکه داخلی پاچین</title>

    <!-- استایل‌ها و فونت‌های لوکال پروژه -->
    <link href="assets/Vazirmatn-FD-font-face.css" rel="stylesheet">
    <link href="assets/css/bootstrap.rtl.min.css" rel="stylesheet">
    <link href="assets/css/bootstrap-icons.min.css" rel="stylesheet">

    <style>
        body {
            background-color: #f0f2f5;
            font-family: 'Vazirmatn FD', Tahoma, sans-serif;
            color: #212529;
            padding-bottom: 40px;
        }
        .header-box {
            background: linear-gradient(135deg, #0d6efd 0%, #0a58ca 100%);
            color: white;
            padding: 30px 20px;
            border-radius: 0 0 24px 24px;
            box-shadow: 0 4px 15px rgba(13, 110, 253, 0.2);
            text-align: center;
            margin-bottom: 25px;
        }
        .main-card {
            background: white;
            border-radius: 18px;
            box-shadow: 0 2px 12px rgba(0,0,0,0.06);
            border: 1px solid rgba(0,0,0,0.05);
            overflow: hidden;
            margin-bottom: 20px;
        }
        .download-btn {
            background: #198754;
            color: white;
            font-weight: bold;
            font-size: 1.15rem;
            padding: 14px 28px;
            border-radius: 50px;
            box-shadow: 0 4px 14px rgba(25, 135, 84, 0.35);
            transition: all 0.2s ease;
            display: inline-flex;
            align-items: center;
            gap: 10px;
            text-decoration: none;
        }
        .download-btn:hover, .download-btn:focus {
            background: #157347;
            color: white;
            transform: translateY(-2px);
            box-shadow: 0 6px 18px rgba(25, 135, 84, 0.45);
        }
        .step-circle {
            width: 32px;
            height: 32px;
            background-color: #0d6efd;
            color: white;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            font-size: 0.95rem;
            flex-shrink: 0;
        }
        .step-item {
            display: flex;
            align-items: flex-start;
            gap: 14px;
            padding: 14px 0;
            border-bottom: 1px dashed #e9ecef;
        }
        .step-item:last-child {
            border-bottom: none;
        }
        .nav-pills .nav-link {
            font-weight: bold;
            padding: 10px 20px;
            border-radius: 12px;
            color: #495057;
            background: #e9ecef;
            margin: 4px;
            transition: all 0.2s;
        }
        .nav-pills .nav-link.active {
            background-color: #0d6efd;
            color: white;
            box-shadow: 0 4px 10px rgba(13, 110, 253, 0.25);
        }
        .badge-pill {
            border-radius: 50px;
            padding: 6px 14px;
            font-weight: normal;
        }
        .warning-card {
            background-color: #fff3cd;
            border-right: 4px solid #ffc107;
            border-radius: 10px;
            padding: 12px 16px;
            margin-bottom: 20px;
        }
    </style>
</head>
<body>

    <!-- هدر صفحه -->
    <div class="header-box">
        <div class="container" style="max-width: 760px;">
            <i class="bi bi-shield-check display-4 mb-2 d-inline-block"></i>
            <h2 class="fw-bold mb-2">اتصال امن به شبکه داخلی پاچین</h2>
            <p class="mb-0 opacity-75 small">
                راهنمای نصب گواهی امنیتی SSL برای دسترسی پرسرعت به پنل فروشگاهی از داخل مغازه
            </p>
        </div>
    </div>

    <div class="container" style="max-width: 760px;">

        <!-- کارت دکمه دانلود -->
        <div class="main-card p-4 text-center">
            <h5 class="fw-bold mb-2 text-dark">قدم اول: دانلود فایل گواهی امنیتی</h5>
            <p class="text-muted small mb-3">
                برای شروع، روی دکمه زیر کلیک کنید تا فایل امنیتی روی گوشی شما ذخیره شود:
            </p>
            <a href="cert_install.php?download=1" class="download-btn">
                <i class="bi bi-cloud-arrow-down-fill fs-4"></i>
                دانلود گواهی امنیتی (rootCA.crt)
            </a>
            <div class="mt-2 text-muted small">حجم فایل: حدود ۲ کیلوبایت</div>
        </div>

        <!-- پیش‌نیازهای مهم -->
        <div class="warning-card">
            <h6 class="fw-bold text-dark mb-1"><i class="bi bi-exclamation-triangle-fill text-warning me-1"></i> دو نکته بسیار مهم قبل از شروع:</h6>
            <ul class="mb-0 small text-muted pe-3 mt-2">
                <li><strong>وای‌فای فروشگاه:</strong> حتماً باید به وای‌فای داخلی مغازه متصل باشید (نه اینترنت سیم‌کارت).</li>
                <li><strong>فیلترشکن (VPN):</strong> در هنگام کار با سامانه در مغازه، فیلترشکن باید <strong>خاموش</strong> باشد.</li>
            </ul>
        </div>

        <!-- تب‌های راهنمای نصب برای هر سیستم‌عامل -->
        <div class="main-card p-3 p-md-4">
            <h5 class="fw-bold mb-3 text-dark">
                <i class="bi bi-phone-fill text-primary me-2"></i>قدم دوم: راهنمای نصب بر اساس نوع دستگاه شما
            </h5>

            <ul class="nav nav-pills nav-fill mb-4" id="certTabs" role="tablist">
                <li class="nav-item" role="presentation">
                    <button class="nav-link active" id="android-tab" data-bs-toggle="pill" data-bs-target="#android-pane" type="button" role="tab">
                        <i class="bi bi-android2 me-1"></i> گوشی‌های اندروید
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" id="ios-tab" data-bs-toggle="pill" data-bs-target="#ios-pane" type="button" role="tab">
                        <i class="bi bi-apple me-1"></i> آیفون (iOS)
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" id="windows-tab" data-bs-toggle="pill" data-bs-target="#windows-pane" type="button" role="tab">
                        <i class="bi bi-windows me-1"></i> کامپیوتر / لپ‌تاپ
                    </button>
                </li>
            </ul>

            <div class="tab-content" id="certTabContent">
                
                <!-- راهنمای اندروید -->
                <div class="tab-pane fade show active" id="android-pane" role="tabpanel">
                    <div class="alert alert-info py-2 small mb-3">
                        <i class="bi bi-info-circle me-1"></i> مخصوص گوشی‌های سامسونگ، شیائومی، هواوی و سایر اندرویدها
                    </div>

                    <div class="step-item">
                        <div class="step-circle">۱</div>
                        <div>
                            <strong>فایل را باز کنید:</strong>
                            <p class="text-muted small mb-0 mt-1">پس از دانلود، از نوار اعلان‌ها روی فایل <code>rootCA.crt</code> بزنید. اگر مستقیم باز شد، نامی مانند <code>Pachin</code> بگذارید و ذخیره کنید.</p>
                        </div>
                    </div>

                    <div class="step-item">
                        <div class="step-circle">۲</div>
                        <div>
                            <strong>اگر فایل مستقیم باز نشد (روش تنظیمات):</strong>
                            <p class="text-muted small mb-1 mt-1">به بخش <strong>تنظیمات (Settings)</strong> گوشی بروید و در کادر جستجوی بالای تنظیمات عبارت <strong>گواهی</strong> یا <strong>Certificate</strong> یا <strong>CA</strong> را سرچ کنید.</p>
                            <span class="badge bg-light text-dark border">یا مسیر: امنیت (Security) &gt; تنظیمات بیشتر &gt; نصب از حافظه (Install a certificate) &gt; گواهی CA</span>
                        </div>
                    </div>

                    <div class="step-item">
                        <div class="step-circle">۳</div>
                        <div>
                            <strong>تأیید نصب:</strong>
                            <p class="text-muted small mb-0 mt-1">پیام هشداری مبنی بر نصب گواهی نمایش داده می‌شود؛ دکمه <strong>Install Anyway (در هر حال نصب شود)</strong> را بزنید و سپس فایل <code>rootCA.crt</code> را از پوشه Downloads انتخاب کنید.</p>
                        </div>
                    </div>

                    <div class="step-item">
                        <div class="step-circle">۴</div>
                        <div>
                            <strong>پایان:</strong>
                            <p class="text-muted small mb-0 mt-1">مرورگر خود (کروم یا سامسونگ اینترنت) را ببندید و دوباره باز کنید. حالا سامانه با قفل سبز و با سرعت بالا باز می‌شود.</p>
                        </div>
                    </div>
                </div>

                <!-- راهنمای آیفون (iOS) -->
                <div class="tab-pane fade" id="ios-pane" role="tabpanel">
                    <div class="alert alert-warning py-2 small mb-3">
                        <i class="bi bi-exclamation-circle me-1"></i> حتماً از مرورگر <strong>Safari (سافاری)</strong> برای دانلود استفاده کنید (نه گوگل کروم).
                    </div>

                    <div class="step-item">
                        <div class="step-circle">۱</div>
                        <div>
                            <strong>دانلود در Safari:</strong>
                            <p class="text-muted small mb-0 mt-1">روی دکمه سبز دانلود در بالای همین صفحه بزنید. پیامی ظاهر می‌شود: <em>"This website is trying to download a configuration profile..."</em>؛ گزینه <strong>Allow</strong> را انتخاب کرده و سپس <strong>Close</strong> بزنید.</p>
                        </div>
                    </div>

                    <div class="step-item">
                        <div class="step-circle">۲</div>
                        <div>
                            <strong>نصب در Settings:</strong>
                            <p class="text-muted small mb-1 mt-1">وارد برنامه <strong>Settings (تنظیمات)</strong> آیفون شوید. در همان بالای صفحه گزینه جدیدی به نام <strong>Profile Downloaded</strong> ظاهر شده است، روی آن بزنید.</p>
                            <p class="text-muted small mb-0">در بالا سمت راست روی <strong>Install</strong> بزنید، رمز ورود گوشی خود را وارد کرده و مجدداً <strong>Install</strong> را بزنید.</p>
                        </div>
                    </div>

                    <div class="step-item">
                        <div class="step-circle">۳</div>
                        <div>
                            <strong>فعال‌سازی نهایی (بسیار مهم):</strong>
                            <p class="text-muted small mb-1 mt-1">در برنامه <strong>Settings</strong> به این مسیر بروید:</p>
                            <span class="badge bg-light text-dark border mb-2">General &gt; About &gt; Certificate Trust Settings</span>
                            <p class="text-muted small mb-0">در پایین صفحه، سوئیچ مربوط به <strong>mkcert</strong> را <strong>روشن (سبز)</strong> کنید و دکمه <strong>Continue</strong> را بزنید.</p>
                        </div>
                    </div>

                    <div class="step-item">
                        <div class="step-circle">۴</div>
                        <div>
                            <strong>پایان:</strong>
                            <p class="text-muted small mb-0 mt-1">سافاری را ببندید و دوباره باز کنید. آدرس <code>https://1dafe.ir</code> بدون هیچ اخطاری باز خواهد شد.</p>
                        </div>
                    </div>
                </div>

                <!-- راهنمای ویندوز -->
                <div class="tab-pane fade" id="windows-pane" role="tabpanel">
                    <div class="alert alert-secondary py-2 small mb-3">
                        <i class="bi bi-laptop me-1"></i> مخصوص سایر کامپیوترها و لپ‌تاپ‌های ویندوزی در مغازه
                    </div>

                    <div class="step-item">
                        <div class="step-circle">۱</div>
                        <div>
                            <strong>اجرای فایل:</strong>
                            <p class="text-muted small mb-0 mt-1">روی فایل <code>rootCA.crt</code> دانلود شده دوبار کلیک کنید و در پنجره باز شده روی <strong>Install Certificate...</strong> کلیک کنید.</p>
                        </div>
                    </div>

                    <div class="step-item">
                        <div class="step-circle">۲</div>
                        <div>
                            <strong>انتخاب مخزن امنیتی:</strong>
                            <p class="text-muted small mb-1 mt-1">گزینه <strong>Local Machine</strong> (یا Current User) را انتخاب و Next را بزنید.</p>
                            <p class="text-muted small mb-0">گزینه دوم: <strong>Place all certificates in the following store</strong> را بزنید، دکمه <strong>Browse</strong> را کلیک کرده و پوشه <strong>Trusted Root Certification Authorities</strong> را انتخاب کنید.</p>
                        </div>
                    </div>

                    <div class="step-item">
                        <div class="step-circle">۳</div>
                        <div>
                            <strong>تأیید و پایان:</strong>
                            <p class="text-muted small mb-0 mt-1">روی Next و سپس Finish بزنید و پیام امنیتی ویندوز را با <strong>Yes</strong> تأیید کنید. یک‌بار مرورگر را ببندید و باز کنید.</p>
                        </div>
                    </div>
                </div>

            </div>
        </div>

        <!-- دکمه ورود به سیستم پس از نصب -->
        <div class="text-center mt-4">
            <a href="login.php" class="btn btn-outline-primary px-4 py-2 rounded-pill fw-bold">
                <i class="bi bi-box-arrow-in-right me-1"></i> ورود به صفحه لاگین پاچین
            </a>
            <div class="text-muted small mt-2">
                در صورت بروز هرگونه مشکل با ادمین سیستم تماس بگیرید.
            </div>
        </div>

    </div>

    <!-- Bootstrap Bundle JS (پشتیبانی از تب‌ها بدون نیاز به اینترنت) -->
    <script src="assets/js/bootstrap.bundle.min.js"></script>
</body>
</html>
