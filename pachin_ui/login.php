<?php
session_start();
require_once 'config.php';

// If user is already logged in with a valid session token, redirect to index
if (isset($_SESSION['user_logged_in']) && !empty($_SESSION['api_session_token'])) {
    header('Location: index.php');
    exit();
}

$error_message = '';
if (!empty($_GET['policy_msg'])) {
    $error_message = trim((string) $_GET['policy_msg']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = $_POST['username'] ?? '';
    $password = $_POST['password'] ?? '';

    $api_base_for_curl = defined('INTERNAL_API_BASE') ? INTERNAL_API_BASE : API_BASE_URL;
    $api_url = $api_base_for_curl . '/users.php';
    $realClientIp = pachin_extract_client_ip();

    $data = [
        'action' => 'login',
        'username' => $username,
        'password' => $password,
        'device_info' => $_SERVER['HTTP_USER_AGENT'] ?? 'Pachin UI Browser',
    ];

    $headers = [
        'Content-Type: application/json',
        'X-API-KEY: ' . UI_API_KEY,
        'X-Forwarded-For: ' . $realClientIp,
    ];
    if (!empty($_COOKIE['pachin_trusted_device'])) {
        $headers[] = 'X-Trusted-Device-Token: ' . $_COOKIE['pachin_trusted_device'];
    }

    $ch = curl_init($api_url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);

    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $result = json_decode((string) $response, true);

    if ($http_code === 200 && isset($result['success']) && $result['success']) {
        session_regenerate_id(true);
        $_SESSION['user_logged_in'] = true;
        $_SESSION['api_session_token'] = $result['token'] ?? '';
        $_SESSION['user_id'] = $result['user']['id'];
        $_SESSION['username'] = $result['user']['username'];
        $_SESSION['actual_user_role'] = $result['user']['role'];
        $_SESSION['user_role'] = $result['user']['role'];
        $_SESSION['user_role_id'] = $result['user']['role_id'] ?? null;
        $_SESSION['effective_role_name'] = $result['user']['role_name'] ?? '';
        $_SESSION['full_name'] = $result['user']['full_name'];
        unset($_SESSION['preview_role_id'], $_SESSION['is_preview_mode']);

        $perms = $result['user']['permissions'] ?? [];
        if (is_string($perms)) {
            $perms = json_decode($perms, true);
        }
        $_SESSION['user_permissions'] = is_array($perms) ? $perms : [];

        $fperms = $result['user']['field_permissions'] ?? [];
        $_SESSION['user_field_permissions'] = is_array($fperms) ? $fperms : [];

        $locs = $result['user']['allowed_location_codes'] ?? null;
        $_SESSION['user_allowed_location_codes'] = is_array($locs) ? $locs : null;

        $cats = $result['user']['allowed_categories'] ?? [];
        if (is_string($cats)) {
            $cats = json_decode($cats, true);
        }
        $_SESSION['user_allowed_categories'] = is_array($cats) ? $cats : [];

        header('Location: index.php');
        exit();
    } else {
        $error_message = $result['error'] ?? ($result['message'] ?? "نام کاربری یا رمز عبور اشتباه است.");
    }
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ورود به پنل مدیریت</title>
    <meta name="description" content="ورود به پنل مدیریت سیستم یکپارچه فروش و موجودی">

    <!-- Local Assets Only (No CDN) -->
    <link href="assets/Vazirmatn-FD-font-face.css" rel="stylesheet">
    <link href="assets/css/bootstrap-icons.min.css" rel="stylesheet">
    <link href="assets/css/login.css" rel="stylesheet">
</head>
<body class="login-page">

    <!-- Background Orbs -->
    <div class="orb orb-1"></div>
    <div class="orb orb-2"></div>
    <div class="orb orb-3"></div>

    <!-- Floating Particles -->
    <div class="particles-container" id="particles"></div>

    <!-- Login Card -->
    <div class="login-card" id="login-card">

        <!-- Animated Lock Icon -->
        <div class="lock-icon-wrapper">
            <div class="lock-icon">
                <i class="bi bi-shield-lock"></i>
            </div>
        </div>

        <!-- Title with Typing Effect -->
        <h1 class="login-title" id="login-title" data-text="ورود به پنل مدیریت"></h1>
        <p class="login-subtitle">اطلاعات حساب کاربری خود را وارد کنید</p>

        <!-- Error Alert -->
        <?php if ($error_message): ?>
            <div class="login-error">
                <i class="bi bi-exclamation-triangle-fill"></i>
                <span><?php echo htmlspecialchars($error_message); ?></span>
            </div>
        <?php endif; ?>

        <!-- Login Form -->
        <form action="login.php" method="POST" id="login-form" autocomplete="off">

            <!-- Username -->
            <div class="login-form-group">
                <label for="username" class="login-label">نام کاربری</label>
                <div class="login-input-wrapper">
                    <input
                        type="text"
                        class="login-input"
                        id="username"
                        name="username"
                        placeholder="نام کاربری را وارد کنید"
                        required
                        autofocus
                    >
                    <i class="bi bi-person login-input-icon"></i>
                    <span class="input-focus-line"></span>
                </div>
            </div>

            <!-- Password -->
            <div class="login-form-group">
                <label for="password" class="login-label">رمز عبور</label>
                <div class="login-input-wrapper">
                    <input
                        type="password"
                        class="login-input"
                        id="password"
                        name="password"
                        placeholder="رمز عبور را وارد کنید"
                        required
                    >
                    <i class="bi bi-lock login-input-icon"></i>
                    <span class="input-focus-line"></span>
                    <button type="button" class="password-toggle" id="password-toggle" tabindex="-1" title="نمایش رمز عبور">
                        <i class="bi bi-eye"></i>
                    </button>
                </div>
            </div>

            <!-- Submit Button -->
            <button type="submit" class="login-btn" id="login-btn">
                <span>ورود به پنل</span>
            </button>
        </form>

        <!-- Footer -->
        <div class="login-footer">
            <p class="login-footer-text">
                <span class="login-footer-brand">Pachin</span> — سیستم یکپارچه مدیریت
            </p>
        </div>
    </div>

    <!-- Local JS -->
    <script src="assets/js/login.js"></script>
</body>
</html>
