<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/UnitLifecycleService.php';

oms_require_method('POST');
$body = oms_read_json_body();

oms_handle_endpoint(function (PDO $db) use ($body): array {
    $lifecycle = new UnitLifecycleService($db);
    return $lifecycle->cancelUnit(
        (int) ($body['unit_id'] ?? 0),
        trim((string) ($body['idempotency_key'] ?? '')),
        isset($body['actor_id']) ? (int) $body['actor_id'] : null,
        $body['note'] ?? null,
        strtoupper(trim((string) ($body['actor_source'] ?? 'PACHIN')))
    );
}, true, false);
