<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/FbsReconciliationService.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
$body = ($method === 'POST') ? oms_read_json_body() : [];
if ($action === '' && isset($body['action'])) {
    $action = strtolower(trim((string) $body['action']));
}

$notifyFastPush = ($action === 'ingest_snapshots' || $action === 'claim_reverse_found');
$requireUserSessionOnUiKey = !($method === 'POST' && $action === 'ingest_snapshots');

oms_handle_endpoint(function (PDO $db, RbacContext $rbac) use ($method, $action, $body): array {
    $rbac->requirePermission('oms_station_4', [], 'شما مجوز دسترسی به ایستگاه ۴ (تطبیق FBS و خسارت) را ندارید.');
    $svc = new FbsReconciliationService($db);
    $headerActorId = $rbac->getUserId() ?? (!empty($_SERVER['HTTP_X_USER_ID']) ? (int) $_SERVER['HTTP_X_USER_ID'] : null);

    if ($method === 'GET') {
        $vendorId = isset($_GET['vendor_id']) && $_GET['vendor_id'] !== '' ? (int) $_GET['vendor_id'] : null;
        switch ($action) {
            case 'config':
                return ['config' => $svc->getReconcileConfig()];
            case 'dashboard':
            case '':
                return $svc->getFbsAuditDashboard($vendorId);
            default:
                throw new OmsValidationException("عملیات نامعتبر در ایستگاه ۴: {$action}");
        }
    }

    if ($method === 'POST') {
        if ($rbac->getUserId() !== null) {
            $body['actor_id'] = $rbac->getUserId();
        } elseif (!isset($body['actor_id']) && $headerActorId !== null) {
            $body['actor_id'] = $headerActorId;
        }

        switch ($action) {
            case 'ingest_snapshots':
                $items = [];
                if (isset($body['snapshots']) && is_array($body['snapshots'])) {
                    $items = $body['snapshots'];
                } elseif (isset($body['items']) && is_array($body['items'])) {
                    $items = $body['items'];
                } elseif (isset($body['vendor_id'], $body['vendor_product_info_id'])) {
                    $items = [$body];
                } else {
                    throw new OmsValidationException('آرایه اسنپ‌شات‌ها یا اطلاعات اسنپ‌شات الزامی است.');
                }
                $opts = isset($body['options']) && is_array($body['options']) ? $body['options'] : [];
                return $svc->ingestSnapshotsBatch($items, $opts);

            case 'config':
                return ['config' => $svc->updateReconcileConfig($body)];

            case 'promote_grace':
                $vid = isset($body['vendor_id']) && $body['vendor_id'] !== '' ? (int) $body['vendor_id'] : null;
                $grace = isset($body['grace_hours']) && $body['grace_hours'] !== '' ? (int) $body['grace_hours'] : null;
                $asOf = isset($body['as_of']) ? (string) $body['as_of'] : null;
                return $svc->promoteExpiredDiscrepanciesToLostSuspected($vid, $grace, $asOf);

            case 'cutover':
                if (!array_key_exists('dry_run', $body)) {
                    $body['dry_run'] = true;
                }
                return $svc->runCutover($body);

            case 'claim_request':
                return ['claim' => $svc->requestClaim($body)];

            case 'claim_approve':
                $claimId = (int) ($body['claim_id'] ?? 0);
                $amount = (float) ($body['amount_approved'] ?? 0);
                return $svc->approveClaim($claimId, $amount, $body);

            case 'claim_reject':
                $claimId = (int) ($body['claim_id'] ?? 0);
                return $svc->rejectClaim($claimId, $body);

            case 'claim_paid':
                $claimId = (int) ($body['claim_id'] ?? 0);
                $amount = (float) ($body['amount_paid'] ?? 0);
                return $svc->markClaimPaid($claimId, $amount, $body);

            case 'claim_reverse_found':
                $unitId = (int) ($body['unit_id'] ?? 0);
                return $svc->reverseClaimForFoundReturn($unitId, $body);

            default:
                throw new OmsValidationException("عملیات نامعتبر در ایستگاه ۴: {$action}");
        }
    }

    throw new OmsValidationException("متد درخواست پشتیبانی نمی‌شود: {$method}");
}, $notifyFastPush, $requireUserSessionOnUiKey);
