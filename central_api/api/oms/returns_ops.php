<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/Phase4OpsService.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
$body = ($method === 'POST') ? oms_read_json_body() : [];
if ($action === '' && isset($body['action'])) {
    $action = strtolower(trim((string) $body['action']));
}

$notifyFastPush = ($action === 'receive');

oms_handle_endpoint(function (PDO $db) use ($method, $action, $body): array {
    $svc = new Phase4OpsService($db);
    $headerActorId = !empty($_SERVER['HTTP_X_USER_ID']) ? (int) $_SERVER['HTTP_X_USER_ID'] : null;

    if ($method === 'GET') {
        $vendorId = isset($_GET['vendor_id']) && $_GET['vendor_id'] !== '' ? (int) $_GET['vendor_id'] : null;
        if ($action === 'lookup') {
            return $svc->lookupReturnUnit(
                (string) ($_GET['q'] ?? ''),
                $vendorId,
                (string) ($_GET['mode'] ?? 'auto')
            );
        }
        return $svc->getReturnsQueue($vendorId);
    }

    if ($method === 'POST') {
        if (!isset($body['actor_id']) && $headerActorId !== null) {
            $body['actor_id'] = $headerActorId;
        }
        switch ($action) {
            case 'receive':
                return $svc->receiveReturnScan($body);
            case 'mark_lost':
                return $svc->markReturnBatchLost($body);
            default:
                throw new OmsValidationException("Unsupported Returns action: {$action}");
        }
    }

    throw new OmsValidationException("Unsupported method: {$method}");
}, $notifyFastPush);
