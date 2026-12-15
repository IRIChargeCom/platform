<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/UnitLifecycleService.php';

oms_require_method('POST');
$body = oms_read_json_body();

oms_handle_endpoint(function (PDO $db) use ($body): array {
    $lifecycle = new UnitLifecycleService($db);
    $action = strtolower(trim((string) ($body['action'] ?? 'assign')));
    $unitId = (int) ($body['unit_id'] ?? 0);
    $actorId = isset($body['actor_id']) ? (int) $body['actor_id'] : null;
    $actorSource = strtoupper(trim((string) ($body['actor_source'] ?? 'PACHIN')));

    if ($action === 'void') {
        return $lifecycle->voidLabel($unitId, $actorId, $actorSource, $body['reason'] ?? null);
    }

    return $lifecycle->assignOrReprintLabel(
        $unitId,
        trim((string) ($body['label_serial'] ?? '')),
        $actorId,
        $body['idempotency_key'] ?? null,
        $actorSource
    );
}, false, false);
