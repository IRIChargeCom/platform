<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/Phase4OpsService.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
$body = ($method === 'POST') ? oms_read_json_body() : [];
if ($action === '' && isset($body['action'])) {
    $action = strtolower(trim((string) $body['action']));
}

$notifyFastPush = in_array($action, ['receive', 'multi_channel_process'], true);

oms_handle_endpoint(function (PDO $db, RbacContext $rbac) use ($method, $action, $body): array {
    $rbac->requirePermission('oms_station_3', [], 'شما مجوز دسترسی به ایستگاه ۳ (مرجوعی‌ها) را ندارید.');
    $svc = new Phase4OpsService($db);
    $headerActorId = $rbac->getUserId() ?? (!empty($_SERVER['HTTP_X_USER_ID']) ? (int) $_SERVER['HTTP_X_USER_ID'] : null);
    $headerUsername = $rbac->getUsername() ?? (!empty($_SERVER['HTTP_X_USERNAME']) ? trim((string) $_SERVER['HTTP_X_USERNAME']) : null);

    if ($method === 'GET') {
        $vendorId = isset($_GET['vendor_id']) && $_GET['vendor_id'] !== '' ? (int) $_GET['vendor_id'] : null;
        if ($action === 'lookup') {
            return $svc->lookupReturnUnit(
                (string) ($_GET['q'] ?? ''),
                $vendorId,
                (string) ($_GET['mode'] ?? 'auto')
            );
        }
        if ($action === 'recent_orders') {
            return $svc->listRecentOrdersForReturns([
                'q' => $_GET['q'] ?? '',
                'channel_code' => $_GET['channel_code'] ?? '',
                'limit' => $_GET['limit'] ?? 40,
            ]);
        }
        return $svc->getReturnsQueue($vendorId);
    }

    if ($method === 'POST') {
        if ($rbac->getUserId() !== null) {
            $body['actor_id'] = $rbac->getUserId();
            $body['actor_username'] = $rbac->getUsername();
        } else {
            if (!isset($body['actor_id']) && $headerActorId !== null) {
                $body['actor_id'] = $headerActorId;
            }
            if (!isset($body['actor_username']) && $headerUsername !== null) {
                $body['actor_username'] = $headerUsername;
            }
        }
        if (isset($body['unit_id']) && (int) $body['unit_id'] > 0) {
            $rbac->requireUnitLocationAccess($db, (int) $body['unit_id']);
        }
        switch ($action) {
            case 'receive':
                return $svc->receiveReturnScan($body);
            case 'mark_lost':
                return $svc->markReturnBatchLost($body);
            case 'declare_in_transit':
                return $svc->declareReturnInTransit($body);
            case 'update_in_transit':
                return $svc->updateInTransitReturn($body);
            case 'cancel_in_transit':
                return $svc->cancelInTransitReturn($body);
            case 'multi_channel_process':
                return $svc->processMultiChannelReturnOrExchange($body);
            default:
                throw new OmsValidationException("عملیات نامعتبر در ایستگاه مرجوعی: {$action}");
        }
    }

    throw new OmsValidationException("متد درخواست پشتیبانی نمی‌شود: {$method}");
}, $notifyFastPush);
