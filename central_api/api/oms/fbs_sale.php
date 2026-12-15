<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/UnitLifecycleService.php';

oms_require_method('POST');
$body = oms_read_json_body();

oms_handle_endpoint(function (PDO $db) use ($body): array {
    $lifecycle = new UnitLifecycleService($db);
    return $lifecycle->processFbsWarehouseSale(
        (int) ($body['vendor_id'] ?? 0),
        trim((string) ($body['ordered_sku'] ?? '')),
        trim((string) ($body['order_number'] ?? '')),
        trim((string) ($body['idempotency_key'] ?? '')),
        !isset($body['auto_deliver']) || !empty($body['auto_deliver']),
        isset($body['actor_id']) ? (int) $body['actor_id'] : null,
        strtoupper(trim((string) ($body['actor_source'] ?? 'SYSTEM')))
    );
}, false, false);
