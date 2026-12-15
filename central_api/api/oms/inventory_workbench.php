<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/Phase4OpsService.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
$body = ($method === 'POST') ? oms_read_json_body() : [];
if ($action === '' && isset($body['action'])) {
    $action = strtolower(trim((string) $body['action']));
}

oms_handle_endpoint(function (PDO $db, RbacContext $rbac) use ($method, $action, $body): array {
    $svc = new Phase4OpsService($db);
    $headerActorId = $rbac->getUserId() ?? (!empty($_SERVER['HTTP_X_USER_ID']) ? (int) $_SERVER['HTTP_X_USER_ID'] : null);

    if ($method === 'GET') {
        $rbac->requirePermission('stock_adjust', ['warehouse_management', 'product_search'], 'شما مجوز دسترسی به کارتابل موجودی را ندارید.');
        return $svc->getNegativeStockWorkbench($_GET);
    }

    if ($method === 'POST') {
        $rbac->requirePermission('stock_adjust', ['warehouse_management'], 'شما مجوز اصلاح موجودی را ندارید.');
        if ($rbac->getUserId() !== null) {
            $body['actor_id'] = $rbac->getUserId();
        } elseif (!isset($body['actor_id']) && $headerActorId !== null) {
            $body['actor_id'] = $headerActorId;
        }
        if (!empty($body['location_id'])) {
            $rbac->requireLocationAccess($db, (int) $body['location_id']);
        }
        switch ($action) {
            case 'reconcile_sibling':
                return $svc->reconcileSiblingMismatch($body);
            case 'manual_adjust':
                return $svc->manualAuditAdjust($body);
            default:
                throw new OmsValidationException("عملیات نامعتبر در کارتابل موجودی: {$action}");
        }
    }

    throw new OmsValidationException("متد درخواست نامعتبر است: {$method}");
}, true);
