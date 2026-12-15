<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/BerelianSyncService.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
$body = ($method === 'POST') ? oms_read_json_body() : [];
if ($action === '' && isset($body['action'])) {
    $action = strtolower(trim((string) $body['action']));
}
if ($action === '') {
    $action = ($method === 'GET') ? 'dashboard' : 'preview_batch';
}

oms_handle_endpoint(function (PDO $db, RbacContext $rbac) use ($method, $action, $body): array {
    $rbac->requirePermission('berelian_settlement', ['accounting_documents'], 'شما مجوز دسترسی به بخش حسابداری برلیان را ندارید.');
    $svc = new BerelianSyncService($db);
    $headerActorId = $rbac->getUserId() ?? (!empty($_SERVER['HTTP_X_USER_ID']) ? (int) $_SERVER['HTTP_X_USER_ID'] : null);
    $headerUsername = $rbac->getUsername() ?? (!empty($_SERVER['HTTP_X_USERNAME']) ? trim((string) $_SERVER['HTTP_X_USERNAME']) : null);

    if ($method === 'GET') {
        switch ($action) {
            case 'settings':
                return ['settings' => $svc->getSettings()];
            case 'preview_batch':
                return $svc->previewDailyBatch([
                    'batch_date' => $_GET['batch_date'] ?? null,
                ]);
            case 'batch_detail':
                return ['batch' => $svc->getBatchDetail((int) ($_GET['batch_id'] ?? 0))];
            case 'dashboard':
            default:
                return $svc->getWorkbenchDashboard([
                    'batch_date' => $_GET['batch_date'] ?? null,
                ]);
        }
    }

    if ($method === 'POST') {
        $actor = [
            'actor_id' => $rbac->getUserId() ?? ($body['actor_id'] ?? $headerActorId),
            'actor_username' => $rbac->getUsername() ?? ($body['actor_username'] ?? $headerUsername),
        ];
        switch ($action) {
            case 'save_settings':
            case 'settings':
                return $svc->saveSettings($body, $actor);
            case 'preview_batch':
                return $svc->previewDailyBatch($body);
            case 'dispatch_batch':
                $dryRun = array_key_exists('dry_run', $body) ? (bool) $body['dry_run'] : true;
                return $svc->dispatchDailyBatch(array_merge($body, $actor, ['dry_run' => $dryRun]));
            case 'resolve_alert':
                return $svc->resolveEditAlert(
                    (int) ($body['alert_id'] ?? 0),
                    (string) ($body['decision'] ?? ''),
                    $actor,
                    (string) ($body['note'] ?? '')
                );
            default:
                throw new OmsValidationException("Unsupported Berelian action: {$action}");
        }
    }

    throw new OmsValidationException("Unsupported method: {$method}");
});
