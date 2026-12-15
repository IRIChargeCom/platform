<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/OmsLocationService.php';
require_once __DIR__ . '/../../services/oms/Phase4OpsService.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
$body = ($method === 'POST') ? oms_read_json_body() : [];
if ($action === '' && isset($body['action'])) {
    $action = strtolower(trim((string) $body['action']));
}
if ($action === '') {
    $action = ($method === 'GET') ? 'list' : 'reorder';
}

$notifyFastPush = ($action === 'toggle_orbit');

oms_handle_endpoint(function (PDO $db) use ($method, $action, $body): array {
    $locSvc = new OmsLocationService($db);
    $opsSvc = new Phase4OpsService($db);
    $headerActorId = !empty($_SERVER['HTTP_X_USER_ID']) ? (int) $_SERVER['HTTP_X_USER_ID'] : null;
    $headerUsername = !empty($_SERVER['HTTP_X_USERNAME']) ? trim((string) $_SERVER['HTTP_X_USERNAME']) : null;

    if ($method === 'GET') {
        if ($action === 'settings') {
            return ['settings' => $opsSvc->getHubSettings()];
        }
        return [
            'warehouses' => $locSvc->getPhysicalWarehouses(),
            'sellable_active' => $locSvc->getSellableLocationsOrdered(false),
            'settings' => $opsSvc->getHubSettings(),
        ];
    }

    if ($method === 'POST') {
        $actor = [
            'actor_id' => $body['actor_id'] ?? $headerActorId,
            'actor_username' => $body['actor_username'] ?? $headerUsername,
        ];
        switch ($action) {
            case 'reorder':
            case 'update_priorities':
                $orderedIds = isset($body['ordered_ids']) && is_array($body['ordered_ids']) ? $body['ordered_ids'] : [];
                if (empty($orderedIds) && !empty($body['priorities']) && is_array($body['priorities'])) {
                    $pList = $body['priorities'];
                    usort($pList, static fn($a, $b) => ((int) ($a['allocation_priority'] ?? 999)) <=> ((int) ($b['allocation_priority'] ?? 999)));
                    $orderedIds = array_map(static fn($r) => (int) ($r['id'] ?? 0), $pList);
                }
                return ['warehouses' => $locSvc->updateAllocationPriorities($orderedIds)];
            case 'toggle_orbit':
                $locId = (int) ($body['location_id'] ?? 0);
                $outOfOrbit = !empty($body['is_out_of_orbit']);
                return $locSvc->setOutOfOrbit($locId, $outOfOrbit);
            case 'create':
                return ['warehouse' => $locSvc->createPhysicalWarehouse($body)];
            case 'save_settings':
                return ['settings' => $opsSvc->saveHubSettings($body, $actor)];
            default:
                throw new OmsValidationException("عملیات نامعتبر در مدیریت انبارها: {$action}");
        }
    }

    throw new OmsValidationException("متد درخواست پشتیبانی نمی‌شود: {$method}");
}, $notifyFastPush);
