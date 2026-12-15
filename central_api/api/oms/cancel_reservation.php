<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/AllocationService.php';

oms_require_method('POST');
$body = oms_read_json_body();

oms_handle_endpoint(function (PDO $db) use ($body): array {
    $alloc = new AllocationService($db);
    $orderItemId = (int) ($body['order_item_id'] ?? 0);
    $idempotencyKey = trim((string) ($body['idempotency_key'] ?? ''));
    $actorId = isset($body['actor_id']) ? (int) $body['actor_id'] : null;
    $actorSource = strtoupper(trim((string) ($body['actor_source'] ?? 'PACHIN')));

    if ($orderItemId <= 0 && !empty($body['order_number']) && !empty($body['channel'])) {
        return $alloc->releaseOrderReservationsByOrderNumber(
            strtoupper(trim((string) $body['channel'])),
            trim((string) $body['order_number']),
            $idempotencyKey,
            $actorId,
            $actorSource
        );
    }

    return $alloc->releasePartialReservation(
        $orderItemId,
        (int) ($body['cancel_qty'] ?? 0),
        $idempotencyKey,
        isset($body['channel']) ? strtoupper(trim((string) $body['channel'])) : null,
        $actorId,
        $actorSource
    );
}, true, false);
