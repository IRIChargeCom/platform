<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/Phase4OpsService.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
$body = ($method === 'POST') ? oms_read_json_body() : [];
if ($action === '' && isset($body['action'])) {
    $action = strtolower(trim((string) $body['action']));
}

$notifyFastPush = in_array($action, ['confirm_print', 'batch_handover', 'stage_item', 'print_staged', 'gate_scan'], true);

oms_handle_endpoint(function (PDO $db) use ($method, $action, $body): array {
    $svc = new Phase4OpsService($db);
    $headerActorId = !empty($_SERVER['HTTP_X_USER_ID']) ? (int) $_SERVER['HTTP_X_USER_ID'] : null;
    $headerUsername = !empty($_SERVER['HTTP_X_USERNAME']) ? trim((string) $_SERVER['HTTP_X_USERNAME']) : null;

    if ($method === 'GET') {
        if ($action === 'print_status') {
            return $svc->normalCheckPrintStatus((string) ($_GET['print_token'] ?? ''));
        }
        $vendorId = (int) ($_GET['vendor_id'] ?? 1);
        return $svc->getNormalQueue($vendorId);
    }

    if ($method === 'POST') {
        if (!isset($body['actor_id']) && $headerActorId !== null) {
            $body['actor_id'] = $headerActorId;
        }
        if (!isset($body['actor_username']) && $headerUsername !== null) {
            $body['actor_username'] = $headerUsername;
        }
        switch ($action) {
            case 'scan_lock':
                return $svc->normalScanLock($body);
            case 'stage_item':
                return $svc->stageNormalItem($body);
            case 'print_staged':
                return $svc->printStagedNormal($body);
            case 'confirm_print':
                return $svc->normalConfirmPrint($body);
            case 'rollback_print':
                return $svc->normalRollbackPrint($body);
            case 'reprint_label':
                return $svc->normalReprintLabel($body);
            case 'create_rts_shipment':
                return $svc->normalCreateRtsShipment($body);
            case 'gate_scan':
                return $svc->normalGateScan($body);
            case 'batch_handover':
                return $svc->normalBatchHandover($body);
            default:
                throw new OmsValidationException("عملیات نامعتبر در ایستگاه ۱: {$action}");
        }
    }

    throw new OmsValidationException("متد درخواست پشتیبانی نمی‌شود: {$method}");
}, $notifyFastPush);
