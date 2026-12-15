<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/UnitLifecycleService.php';

oms_require_method('POST');
$body = oms_read_json_body();

oms_handle_endpoint(function (PDO $db) use ($body): array {
    $lifecycle = new UnitLifecycleService($db);
    $eventType = strtoupper(trim((string) ($body['event_type'] ?? 'RETURN_CONFIRMED')));
    $unitId = (int) ($body['unit_id'] ?? 0);
    $idempotencyKey = trim((string) ($body['idempotency_key'] ?? ''));
    $actorId = isset($body['actor_id']) ? (int) $body['actor_id'] : null;
    $actorSource = strtoupper(trim((string) ($body['actor_source'] ?? 'SYSTEM')));
    $note = $body['note'] ?? null;

    return match ($eventType) {
        'RETURN_CONFIRMED' => $lifecycle->markReturnConfirmed($unitId, $idempotencyKey, $actorId, $note, $actorSource),
        'RETURN_REQUESTED' => $lifecycle->markReturnRequested($unitId, $idempotencyKey, $actorId, $note, $actorSource),
        'DELIVERED'        => $lifecycle->markDelivered($unitId, $idempotencyKey, $actorId, $actorSource),
        'FBS_ARRIVAL'      => $lifecycle->confirmFbsArrival($unitId, $idempotencyKey, $actorId, $actorSource),
        default            => throw new OmsValidationException("Unsupported event_type: {$eventType}"),
    };
}, false, false);
