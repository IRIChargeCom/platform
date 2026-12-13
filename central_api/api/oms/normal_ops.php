<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/Phase4OpsService.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
$body = ($method === 'POST') ? oms_read_json_body() : [];
if ($action === '' && isset($body['action'])) {
    $action = strtolower(trim((string) $body['action']));
}

$notifyFastPush = in_array($action, ['confirm_print', 'batch_handover'], true);

oms_handle_endpoint(function (PDO $db) use ($method, $action, $body): array {
    $svc = new Phase4OpsService($db);
    $headerActorId = !empty($_SERVER['HTTP_X_USER_ID']) ? (int) $_SERVER['HTTP_X_USER_ID'] : null;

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
        switch ($action) {
            case 'scan_lock':
                return $svc->normalScanLock($body);
            case 'confirm_print':
                return $svc->normalConfirmPrint($body);
            case 'rollback_print':
                return $svc->normalRollbackPrint($body);
            case 'reprint_label':
                return $svc->normalReprintLabel($body);
            case 'batch_handover':
                return $svc->normalBatchHandover($body);
            default:
                throw new OmsValidationException("Unsupported Normal action: {$action}");
        }
    }

    throw new OmsValidationException("Unsupported method: {$method}");
}, $notifyFastPush);
