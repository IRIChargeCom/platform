<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/OutboxService.php';

oms_handle_endpoint(function (PDO $db): array {
    $outbox = new OutboxService($db);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        $target = strtoupper(trim((string) ($_GET['target'] ?? 'SNAPP')));
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 50;
        $vendorId = isset($_GET['vendor_id']) && $_GET['vendor_id'] !== '' ? (int) $_GET['vendor_id'] : null;
        return [
            'target' => $target,
            'items' => $outbox->getDispatchablePushQueue($target, $limit, $vendorId),
        ];
    }

    if ($method === 'POST') {
        $body = oms_read_json_body();
        $action = strtolower(trim((string) ($_GET['action'] ?? ($body['action'] ?? 'ack'))));
        $outboxId = (int) ($body['outbox_id'] ?? ($body['id'] ?? 0));

        if ($outboxId <= 0) {
            throw new OmsValidationException('outbox_id is required.');
        }

        if ($action === 'claim') {
            return $outbox->validateOrSkipStale($outboxId);
        }

        $status = strtoupper(trim((string) ($body['status'] ?? '')));
        if ($status === '') {
            throw new OmsValidationException('outbox_id and status are required.');
        }

        return [
            'item' => $outbox->markResult(
                $outboxId,
                $status,
                $body['last_error'] ?? ($body['error'] ?? null),
                isset($body['accepted_stock']) ? (int) $body['accepted_stock'] : null
            ),
        ];
    }

    throw new OmsValidationException("Unsupported method: {$method}");
}, false, false);
