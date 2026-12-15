<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/AllocationService.php';
require_once __DIR__ . '/../../services/oms/SnappInboxService.php';

oms_require_method('POST');
$body = oms_read_json_body();

oms_handle_endpoint(function (PDO $db) use ($body): array {
    $alloc = new AllocationService($db);
    $inbox = new SnappInboxService($db);

    $channel = strtoupper(trim((string) ($body['channel'] ?? 'SNAPP')));
    $vendorId = isset($body['vendor_id']) && $body['vendor_id'] !== '' ? (int) $body['vendor_id'] : null;
    $orderNumber = trim((string) ($body['order_number'] ?? ''));
    $sku = trim((string) ($body['sku'] ?? ''));
    $qty = (int) ($body['qty'] ?? 0);
    $kind = strtoupper(trim((string) ($body['reservation_kind'] ?? 'CONFIRMED')));
    $idempotencyKey = trim((string) ($body['idempotency_key'] ?? ''));
    $bypassSafetyBuffer = !empty($body['bypass_safety_buffer']);
    $orderItemId = isset($body['order_item_id']) && $body['order_item_id'] !== '' ? (int) $body['order_item_id'] : null;

    if ($channel === 'SNAPP' && $orderItemId === null && !empty($body['external_item_id']) && !empty($body['vendor_product_info_id'])) {
        $snappItem = $inbox->upsertOrderItem([
            'vendor_id' => $vendorId,
            'order_number' => $orderNumber,
            'external_item_id' => $body['external_item_id'],
            'vendor_product_info_id' => $body['vendor_product_info_id'],
            'ordered_sku' => $sku,
            'item_origin' => $body['item_origin'] ?? 'VENDOR',
            'shipping_type' => $body['shipping_type'] ?? 'EXPRESS',
            'normal_kind' => $body['normal_kind'] ?? 'NONE',
            'pop_enabled' => $body['pop_enabled'] ?? 1,
            'qty' => $qty,
            'unit_price' => $body['unit_price'] ?? 0,
            'discount_amount' => $body['discount_amount'] ?? 0,
        ]);
        $orderItemId = $snappItem['id'];
    }

    return $alloc->reserveForOrderItem(
        $orderItemId,
        $sku,
        $qty,
        $channel,
        $vendorId,
        $orderNumber,
        $kind,
        $idempotencyKey,
        $bypassSafetyBuffer
    );
}, true, false);
