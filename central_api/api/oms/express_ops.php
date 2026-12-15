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
    $headerUsername = !empty($_SERVER['HTTP_X_USERNAME']) ? trim((string) $_SERVER['HTTP_X_USERNAME']) : null;

    if ($method === 'GET') {
        if ($action === 'unit_history') {
            return $svc->getUnitActorHistory((int) ($_GET['unit_id'] ?? 0));
        }
        if ($action === 'snapp_details') {
            return $svc->fetchExpressSnappDetails((int) ($_GET['unit_id'] ?? 0));
        }
        $vendorId = isset($_GET['vendor_id']) && $_GET['vendor_id'] !== '' ? (int) $_GET['vendor_id'] : null;
        return $svc->getExpressQueue($vendorId);
    }

    if ($method === 'POST') {
        if (!isset($body['actor_id']) && $headerActorId !== null) {
            $body['actor_id'] = $headerActorId;
        }
        if (!isset($body['actor_username']) && $headerUsername !== null) {
            $body['actor_username'] = $headerUsername;
        }
        switch ($action) {
            case 'scan':
                return $svc->expressScanBox($body);
            case 'basket_check':
                return $svc->expressBasketCheckUnit($body);
            case 'print_initial':
                return $svc->enqueueStation2InitialLabelsAndReceipt($body);
            case 'verify_pop':
                return $svc->expressVerifyPop($body);
            case 'correct_mistake':
                return $svc->expressCorrectMistake($body);
            case 'update_crm':
                return $svc->updateOrderCustomerCrm($body);
            default:
                throw new OmsValidationException("عملیات نامعتبر در ایستگاه ۲: {$action}");
        }
    }

    throw new OmsValidationException("متد درخواست پشتیبانی نمی‌شود: {$method}");
}, $notifyFastPush);
