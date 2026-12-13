<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/Phase4OpsService.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
$body = ($method === 'POST') ? oms_read_json_body() : [];
if ($action === '' && isset($body['action'])) {
    $action = strtolower(trim((string) $body['action']));
}

$notifyFastPush = in_array($action, ['scan', 'correct_mistake'], true);

oms_handle_endpoint(function (PDO $db) use ($method, $action, $body): array {
    $svc = new Phase4OpsService($db);
    $headerActorId = !empty($_SERVER['HTTP_X_USER_ID']) ? (int) $_SERVER['HTTP_X_USER_ID'] : null;

    if ($method === 'GET') {
        $vendorId = isset($_GET['vendor_id']) && $_GET['vendor_id'] !== '' ? (int) $_GET['vendor_id'] : null;
        return $svc->getExpressQueue($vendorId);
    }

    if ($method === 'POST') {
        if (!isset($body['actor_id']) && $headerActorId !== null) {
            $body['actor_id'] = $headerActorId;
        }
        switch ($action) {
            case 'scan':
                return $svc->expressScanBox($body);
            case 'verify_pop':
                return $svc->expressVerifyPop($body);
            case 'correct_mistake':
                return $svc->expressCorrectMistake($body);
            default:
                throw new OmsValidationException("Unsupported Express action: {$action}");
        }
    }

    throw new OmsValidationException("Unsupported method: {$method}");
}, $notifyFastPush);
