<?php
session_start();
require_once 'api_client.php';

if (!isset($_SESSION['user_logged_in'])) {
    header('Location: login.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: models.php');
    exit();
}

$action = $_POST['action'] ?? '';
$id = $_POST['id'] ?? null;
$brand_id = $_POST['brand_id'] ?? null;
$result = null;

// --- AJAX Support ---
if ($action === 'create_ajax') {
    header('Content-Type: application/json');
    try {
        if (!$brand_id || empty($_POST['name'])) {
            throw new Exception('نام مدل و برند الزامی است.');
        }
        $data = [
            'name' => $_POST['name'],
            'brand_id' => (int)$brand_id
        ];
        $result = call_api('POST', '/models.php', $data);
        
        if ($result && $result['status_code'] >= 200 && $result['status_code'] < 300) {
            echo json_encode(['success' => true, 'data' => $result['body']]);
        } else {
            throw new Exception($result['body']['message'] ?? 'خطا در ایجاد مدل');
        }
    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit();
}
// --------------------

switch ($action) {
    case 'create':
        if ($brand_id) {
            $data = [
                'name' => $_POST['name'],
                'brand_id' => (int)$brand_id
            ];
            // اگر کد به صورت دستی وارد شده بود، آن را به دیتا اضافه کن
            if (!empty($_POST['code'])) {
                $data['code'] = (int)$_POST['code'];
            }
            $result = call_api('POST', '/models.php', $data);
        }
        break;

    case 'edit':
        if ($id && $brand_id) {
            $data = [
                'name' => $_POST['name'],
                'code' => (int)$_POST['code'], // در ویرایش، کد همیشه باید ارسال شود
                'brand_id' => (int)$brand_id
            ];
            $result = call_api('PUT', '/models.php?id=' . $id, $data);
        }
        break;

    case 'delete':
        if ($id) {
            $result = call_api('DELETE', '/models.php?id=' . $id);
        }
        break;
}

if ($result && $result['status_code'] >= 200 && $result['status_code'] < 300) {
    $_SESSION['message'] = "مدل با موفقیت ایجاد شد.";
    $_SESSION['message_type'] = "success";
} else {
    $error_message = $result['error'] ?? 'خطای نامشخص در ایجاد مدل.';
    $_SESSION['message'] = "خطا: " . htmlspecialchars($error_message);
    $_SESSION['message_type'] = "danger";
}

// Redirect back to the models page, preserving the selected brand
$redirect_url = $brand_id ? 'models.php?brand_id=' . $brand_id : 'models.php';
header('Location: ' . $redirect_url);
exit();
