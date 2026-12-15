<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/PezhvakSettlementService.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
$body = ($method === 'POST') ? oms_read_json_body() : [];
if ($action === '' && isset($body['action'])) {
    $action = strtolower(trim((string) $body['action']));
}
if ($action === '') {
    $action = ($method === 'GET') ? 'dashboard' : 'settle';
}

oms_handle_endpoint(function (PDO $db, RbacContext $rbac) use ($method, $action, $body): array {
    $rbac->requirePermission('pezhvak_ledger', ['berelian_settlement', 'accounting_documents'], 'شما مجوز دسترسی به دفتر معین و تسویه حساب پژواک را ندارید.');
    $svc = new PezhvakSettlementService($db);
    $headerActorId = $rbac->getUserId() ?? (!empty($_SERVER['HTTP_X_USER_ID']) ? (int) $_SERVER['HTTP_X_USER_ID'] : null);
    $headerUsername = $rbac->getUsername() ?? (!empty($_SERVER['HTTP_X_USERNAME']) ? trim((string) $_SERVER['HTTP_X_USERNAME']) : null);

    if ($method === 'GET') {
        $filters = [
            'status' => $_GET['status'] ?? 'ALL',
            'entry_type' => $_GET['entry_type'] ?? 'ALL',
            'date_from' => $_GET['date_from'] ?? '',
            'date_to' => $_GET['date_to'] ?? '',
            'vendor_id' => $_GET['vendor_id'] ?? '',
        ];
        if ($action === 'ledger') {
            return $svc->getLedgerStatement($filters);
        }
        return $svc->getDashboard($filters);
    }

    if ($method === 'POST') {
        $actor = [
            'actor_id' => $rbac->getUserId() ?? ($body['actor_id'] ?? $headerActorId),
            'actor_username' => $rbac->getUsername() ?? ($body['actor_username'] ?? $headerUsername),
        ];
        switch ($action) {
            case 'payment':
                return $svc->recordPayment($body, $actor);
            case 'voucher':
                return $svc->recordManualVoucher($body, $actor);
            case 'settle':
                $ids = isset($body['payable_ids']) && is_array($body['payable_ids']) ? $body['payable_ids'] : [];
                return $svc->settlePayables($ids, $actor, $body);
            case 'reverse':
                return $svc->reversePayableByAgreement((int) ($body['payable_id'] ?? 0), $actor, $body);
            default:
                throw new OmsValidationException("Unsupported Pezhvak action: {$action}");
        }
    }

    throw new OmsValidationException("Unsupported method: {$method}");
});
