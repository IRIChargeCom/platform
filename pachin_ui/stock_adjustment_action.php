<?php
// pachin_ui/stock_adjustment_action.php

session_start();
require_once 'api_client.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: stock_adjustment_form.php');
    exit();
}

$sku = $_POST['sku'] ?? '';
$warehouse_id = $_POST['warehouse_id'] ?? '';
$quantity = $_POST['quantity'] ?? '';
$reason = $_POST['reason'] ?? 'Manual adjustment from Pachin UI';
$adjustment_type = $_POST['adjustment_type'] ?? 'stock_adjustment'; 
$price = $_POST['price'] ?? '';
$skip_accounting = (isset($_POST['skip_accounting']) && $_POST['skip_accounting'] == '1');

// Handle new multi-warehouse fields
$secondary_warehouse_id = (!empty($_POST['secondary_warehouse_id'])) ? (int)$_POST['secondary_warehouse_id'] : null;
$allow_secondary_consumption = (isset($_POST['allow_secondary_consumption']) && $_POST['allow_secondary_consumption'] == '1');
$is_delta = (isset($_POST['is_delta']) && $_POST['is_delta'] == '1');

if (empty($sku) || empty($warehouse_id) || !is_numeric($quantity)) {
    $_SESSION['message'] = 'SKU، انبار اصلی و تعداد موجودی الزامی هستند.';
    $_SESSION['message_type'] = 'danger';
    header('Location: stock_adjustment_form.php');
    exit();
}

if (!is_numeric($price) || $price < 0) {
    $_SESSION['message'] = 'قیمت واحد وارد شده نامعتبر است.';
    $_SESSION['message_type'] = 'danger';
    header('Location: stock_adjustment_form.php');
    exit();
}

if ($skip_accounting) {
    // 1. Skip Accounting: apply directly to the central database
    $adjustment_payload = [
        'sku' => $sku,
        'warehouse_id' => (int)$warehouse_id,
        'quantity' => (int)$quantity,
        // Log the manual price in the reason description for central database audit
        'reason' => "اصلاح محلی (قیمت واحد: " . number_format((float)$price) . " تومان) - " . $reason,
        'is_delta' => $is_delta,
        'is_actual_delta' => $is_delta,
        'skip_accounting' => true,
        'purchase_price' => (float)$price,
        'adjustment_type' => $adjustment_type,
        'primary_warehouse_id' => (int)$warehouse_id,
        'secondary_warehouse_id' => $secondary_warehouse_id,
        'allow_secondary_consumption' => $allow_secondary_consumption
    ];

    try {
        api_post('/stock_adjustment.php', $adjustment_payload);
        $_SESSION['message'] = "موجودی SKU: {$sku} فقط در سیستم مرکزی با موفقیت اصلاح شد (به حسابداری ارسال نشد).";
        $_SESSION['message_type'] = 'success';
    } catch (Exception $e) {
        $_SESSION['message'] = "خطا در ثبت اصلاحیه محلی: " . $e->getMessage();
        $_SESSION['message_type'] = 'danger';
    }
} else {
    // 2. Standard flow: send to accounting (local agent)
    $adjustment_payload = [
        'sku' => $sku,
        'warehouse_id' => (int)$warehouse_id,
        'quantity' => (int)$quantity,
        'reason' => $reason,
        'is_delta' => $is_delta,
        'is_actual_delta' => $is_delta,
        'skip_accounting' => false,
        'purchase_price' => (float)$price,
        'adjustment_type' => $adjustment_type,
        'primary_warehouse_id' => (int)$warehouse_id,
        'secondary_warehouse_id' => $secondary_warehouse_id,
        'allow_secondary_consumption' => $allow_secondary_consumption
    ];

    try {
        api_post('/stock_adjustment.php', $adjustment_payload);
        $_SESSION['message'] = "موجودی SKU: {$sku} در سیستم مرکزی اصلاح شد و وظیفه آن در صف حسابداری قرار گرفت.";
        $_SESSION['message_type'] = 'success';
    } catch (Exception $e) {
        $_SESSION['message'] = "خطا در ثبت اصلاحیه و صف‌گذاری: " . $e->getMessage();
        $_SESSION['message_type'] = 'danger';
    }
}

header('Location: stock_adjustment_form.php');
exit();
?>