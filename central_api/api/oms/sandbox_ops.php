<?php
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
if ($action === 'init_or_reset') {
    define('OMS_ALLOW_SANDBOX_BOOTSTRAP', true);
}

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/OmsSandboxService.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$body = ($method === 'POST') ? oms_read_json_body() : [];
if ($action === '' && isset($body['action'])) {
    $action = strtolower(trim((string) $body['action']));
}

oms_handle_endpoint(function (PDO $db, RbacContext $rbac) use ($method, $action, $body): array {
    $rbac->requirePermission('oms_hub', ['snapp_orders', 'orders_manage'], 'شما مجوز استفاده از محیط آموزش را ندارید.');
    $svc = new OmsSandboxService();

    if ($method === 'POST') {
        if ($action === 'init_or_reset') {
            return $svc->initOrReset();
        }
        if (!oms_is_sandbox() && !OmsDb::isSandbox($db)) {
            throw new OmsDomainException('برای این عملیات هدر X-OMS-SANDBOX: 1 الزامی است.', 403, 'SANDBOX_HEADER_REQUIRED');
        }
        switch ($action) {
            case 'seed_scenarios':
                return $svc->seedScenarios($db);
            case 'spawn_order':
                return $svc->spawnOrder($db, (string) ($body['type'] ?? 'express'));
            case 'unlock_staged_barcodes':
                return $svc->unlockStagedBarcodes($db);
            case 'simulate_express_cancel':
                return $svc->simulatePostHandoverCancel($db, 'EXPRESS');
            case 'simulate_normal_cancel':
                return $svc->simulatePostHandoverCancel($db, 'NORMAL');
            default:
                throw new OmsValidationException("عملیات شبیه‌ساز نامعتبر است: {$action}");
        }
    }

    throw new OmsValidationException("متد درخواست نامعتبر است: {$method}");
}, false);
