<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/OmsLocationService.php';
require_once __DIR__ . '/../../services/oms/LedgerService.php';

oms_require_method('POST');
$body = oms_read_json_body();

oms_handle_endpoint(function (PDO $db) use ($body): array {
    $locSvc = new OmsLocationService($db);
    $ledger = new LedgerService($db);

    $resolveLocationId = static function (?int $id, ?string $code) use ($locSvc): ?int {
        if ($id !== null && $id > 0) {
            return $id;
        }
        if ($code !== null && trim($code) !== '') {
            return $locSvc->getByCode(trim($code))['id'];
        }
        return null;
    };

    $fromId = $resolveLocationId(
        isset($body['from_location_id']) ? (int) $body['from_location_id'] : null,
        $body['from_location_code'] ?? null
    );
    $toId = $resolveLocationId(
        isset($body['to_location_id']) ? (int) $body['to_location_id'] : null,
        $body['to_location_code'] ?? null
    );

    $sku = trim((string) ($body['sku'] ?? ''));
    $qty = (int) ($body['qty'] ?? 0);
    $reason = strtoupper(trim((string) ($body['reason'] ?? '')));
    $ikey = trim((string) ($body['idempotency_key'] ?? ''));
    $actorId = isset($body['actor_id']) ? (int) $body['actor_id'] : null;
    $actorSource = strtoupper(trim((string) ($body['actor_source'] ?? 'PACHIN')));
    $note = $body['note'] ?? null;

    if ($reason === 'INTER_WAREHOUSE_TRANSFER') {
        if ($fromId === null || $toId === null) {
            throw new OmsValidationException('Both from and to locations are required for INTER_WAREHOUSE_TRANSFER.');
        }
        return ['movement' => $ledger->transfer($sku, $fromId, $toId, $qty, $ikey, $actorId, $note, $actorSource)];
    }

    return [
        'movement' => $ledger->move(
            $sku,
            $fromId,
            $toId,
            $qty,
            $reason,
            $ikey,
            isset($body['unit_id']) ? (int) $body['unit_id'] : null,
            $body['transfer_group_id'] ?? null,
            $body['ref_type'] ?? null,
            $body['ref_id'] ?? null,
            $actorId,
            $note,
            $actorSource
        ),
    ];
}, true, false);
