<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/Phase4OpsService.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
$body = ($method === 'POST') ? oms_read_json_body() : [];
if ($action === '' && isset($body['action'])) {
    $action = strtolower(trim((string) $body['action']));
}

oms_handle_endpoint(function (PDO $db) use ($method, $action, $body): array {
    $svc = new Phase4OpsService($db);
    $headerActorId = !empty($_SERVER['HTTP_X_USER_ID']) ? (int) $_SERVER['HTTP_X_USER_ID'] : null;

    if ($method === 'GET') {
        return $svc->getNegativeStockWorkbench($_GET);
    }

    if ($method === 'POST') {
        if (!isset($body['actor_id']) && $headerActorId !== null) {
            $body['actor_id'] = $headerActorId;
        }
        switch ($action) {
            case 'reconcile_sibling':
                return $svc->reconcileSiblingMismatch($body);
            case 'manual_adjust':
                return $svc->manualAuditAdjust($body);
            default:
                throw new OmsValidationException("Unsupported Inventory Workbench action: {$action}");
        }
    }

    throw new OmsValidationException("Unsupported method: {$method}");
}, true);
