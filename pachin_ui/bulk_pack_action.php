<?php
// ⚠️ DEPRECATED: This action handler uses the OLD bulk_pack_inventory system.
// New architecture: BulkPackService + bulk_packs table + warehouse_panel.php
error_log("[DEPRECATED] bulk_pack_action.php called at " . date('Y-m-d H:i:s') . " - Consider migrating to warehouse_panel.php");

session_start();
require_once 'api_client.php';
if (!isset($_SESSION['user_logged_in'])) {
    header('Location: login.php');
    exit();
}

$bulk_product_id = isset($_POST['bulk_product_id']) ? (int)$_POST['bulk_product_id'] : 0;
$redirect = 'bulk_products.php';
if ($bulk_product_id) {
    $redirect = 'bulk_pack_inventory.php?bulk_product_id=' . $bulk_product_id;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $redirect);
    exit();
}

$action = $_POST['action'] ?? '';

try {
    if ($action === 'add_packs') {
        $pack_size = (int)($_POST['pack_size'] ?? 0);
        $number_of_packs = (int)($_POST['number_of_packs'] ?? 1);
        $payload = [
            'action' => 'add_packs',
            'bulk_product_id' => $bulk_product_id,
            'pack_size' => $pack_size,
            'number_of_packs' => $number_of_packs
        ];
        $resp = call_api('POST', '/bulk_pack_inventory.php', $payload);
        if (!empty($resp['success'])) {
            $_SESSION['message'] = "تعداد " . ($resp['added'] ?? $number_of_packs) . " بسته اضافه شد.";
            $_SESSION['message_type'] = 'success';
        } else {
            throw new Exception($resp['error'] ?? 'خطا در افزودن بسته');
        }
    } elseif ($action === 'sell_single') {
        $pack_id = (int)($_POST['pack_id'] ?? 0);
        $quantity = (int)($_POST['quantity'] ?? 1);
        $payload = ['action' => 'sell_single', 'pack_id' => $pack_id, 'quantity' => $quantity];
        $resp = call_api('POST', '/bulk_pack_inventory.php', $payload);
        if (!empty($resp['success'])) {
            $_SESSION['message'] = "فروش تک ثبت شد (تعداد: $quantity).";
            $_SESSION['message_type'] = 'success';
        } else {
            throw new Exception($resp['error'] ?? 'خطا در ثبت فروش تک');
        }
    } elseif ($action === 'sell_full_pack') {
        $pack_id = (int)($_POST['pack_id'] ?? 0);
        $payload = ['action' => 'sell_full_pack', 'pack_id' => $pack_id];
        $resp = call_api('POST', '/bulk_pack_inventory.php', $payload);
        if (!empty($resp['success'])) {
            $_SESSION['message'] = "فروش بسته کامل ثبت شد.";
            $_SESSION['message_type'] = 'success';
        } else {
            throw new Exception($resp['error'] ?? 'خطا در ثبت فروش بسته');
        }
    }
} catch (Exception $e) {
    $_SESSION['message'] = $e->getMessage();
    $_SESSION['message_type'] = 'danger';
}

header('Location: ' . $redirect);
exit();
