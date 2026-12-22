<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/Phase4OpsService.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
$body = ($method === 'POST') ? oms_read_json_body() : [];
if ($action === '' && isset($body['action'])) {
    $action = strtolower(trim((string) $body['action']));
}

$notifyFastPush = in_array($action, ['confirm_print', 'batch_handover', 'stage_item', 'print_staged', 'gate_scan', 'undo_pick'], true);

oms_handle_endpoint(function (PDO $db, RbacContext $rbac) use ($method, $action, $body): array {
    $rbac->requirePermission('oms_station_1', [], 'شما مجوز دسترسی به ایستگاه ۱ (Normal) را ندارید.');
    $svc = new Phase4OpsService($db);
    $headerActorId = $rbac->getUserId() ?? (!empty($_SERVER['HTTP_X_USER_ID']) ? (int) $_SERVER['HTTP_X_USER_ID'] : null);
    $headerUsername = $rbac->getUsername() ?? (!empty($_SERVER['HTTP_X_USERNAME']) ? trim((string) $_SERVER['HTTP_X_USERNAME']) : null);

    if ($method === 'GET') {
        if ($action === 'print_status') {
            return $svc->normalCheckPrintStatus((string) ($_GET['print_token'] ?? ''));
        }
        if ($action === 'panels_summary') {
            return $svc->getNormalAllPanelsSummary();
        }
        $vendorId = (int) ($_GET['vendor_id'] ?? 1);
        return $svc->getNormalQueue($vendorId);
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
        if (isset($body['source_location_id']) && (int) $body['source_location_id'] > 0) {
            if (!$rbac->getFieldPermission('allow_manual_warehouse_override')) {
                throw new OmsDomainException('تغییر دستی انبار برای گروه کاربری شما مجاز نیست.', 403, 'FIELD_PERMISSION_DENIED');
            }
            $rbac->requireLocationAccess($db, (int) $body['source_location_id']);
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
            case 'detach_rts_unit':
                return $svc->detachUnitFromRtsShipment($body);
            case 'cancel_rts_shipment':
                return $svc->cancelDraftRtsShipment($body);
            case 'undo_pick':
                return $svc->undoPickAndStage($body);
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
