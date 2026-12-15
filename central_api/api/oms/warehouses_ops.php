<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/OmsLocationService.php';
require_once __DIR__ . '/../../services/oms/Phase4OpsService.php';
require_once __DIR__ . '/../../repositories/OrderPrintQueueRepository.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
$body = ($method === 'POST') ? oms_read_json_body() : [];
if ($action === '' && isset($body['action'])) {
    $action = strtolower(trim((string) $body['action']));
}
if ($action === '') {
    $action = ($method === 'GET') ? 'list' : 'reorder';
}

$notifyFastPush = in_array($action, ['toggle_orbit', 'toggle_out_of_orbit'], true);

oms_handle_endpoint(function (PDO $db, RbacContext $rbac) use ($method, $action, $body): array {
    $locSvc = new OmsLocationService($db);
    $opsSvc = new Phase4OpsService($db);
    $printRepo = new OrderPrintQueueRepository($db);
    $headerActorId = $rbac->getUserId() ?? (!empty($_SERVER['HTTP_X_USER_ID']) ? (int) $_SERVER['HTTP_X_USER_ID'] : null);
    $headerUsername = $rbac->getUsername() ?? (!empty($_SERVER['HTTP_X_USERNAME']) ? trim((string) $_SERVER['HTTP_X_USERNAME']) : null);

    if ($method === 'GET') {
        $rbac->requirePermission('warehouse_management', ['warehouse_out_of_orbit', 'warehouse_manage'], 'شما مجوز دسترسی به مدیریت انبارها را ندارید.');
        if ($action === 'settings') {
            return [
                'settings' => $opsSvc->getHubSettings(),
                'label_settings' => $printRepo->getLabelPrintSettings(),
            ];
        }
        $allPhysical = $locSvc->getPhysicalWarehouses();
        $sellableWarehouses = array_values(array_filter($allPhysical, static function (array $loc): bool {
            return in_array($loc['location_type'], ['PHYSICAL_OWN', 'PHYSICAL_CONSIGNMENT_IN'], true)
                && (int) ($loc['is_sellable_online'] ?? 0) === 1;
        }));
        $systemLocations = array_values(array_filter($allPhysical, static function (array $loc): bool {
            return !in_array($loc['location_type'], ['PHYSICAL_OWN', 'PHYSICAL_CONSIGNMENT_IN'], true)
                || (int) ($loc['is_sellable_online'] ?? 0) !== 1;
        }));

        return [
            'warehouses' => $sellableWarehouses,
            'system_locations' => $systemLocations,
            'sellable_active' => $locSvc->getSellableLocationsOrdered(false),
            'settings' => $opsSvc->getHubSettings(),
            'label_settings' => $printRepo->getLabelPrintSettings(),
        ];
    }

    if ($method === 'POST') {
        $actor = [
            'actor_id' => $rbac->getUserId() ?? ($body['actor_id'] ?? $headerActorId),
            'actor_username' => $rbac->getUsername() ?? ($body['actor_username'] ?? $headerUsername),
        ];
        switch ($action) {
            case 'list':
                $rbac->requirePermission('warehouse_management', ['warehouse_out_of_orbit', 'warehouse_manage'], 'شما مجوز دسترسی به مدیریت انبارها را ندارید.');
                $allPhysical = $locSvc->getPhysicalWarehouses();
                $sellableWarehouses = array_values(array_filter($allPhysical, static fn(array $loc): bool =>
                    in_array($loc['location_type'], ['PHYSICAL_OWN', 'PHYSICAL_CONSIGNMENT_IN'], true) && (int) ($loc['is_sellable_online'] ?? 0) === 1
                ));
                return ['warehouses' => $sellableWarehouses];

            case 'settings':
                $rbac->requirePermission('warehouse_management', ['warehouse_manage'], 'شما مجوز دسترسی به تنظیمات انبارها را ندارید.');
                return [
                    'settings' => $opsSvc->getHubSettings(),
                    'label_settings' => $printRepo->getLabelPrintSettings(),
                ];

            case 'reorder':
            case 'update_priorities':
                $rbac->requirePermission('warehouse_management', ['warehouse_manage'], 'شما مجوز تغییر اولویت انبارها را ندارید.');
                $orderedIds = isset($body['ordered_ids']) && is_array($body['ordered_ids']) ? $body['ordered_ids'] : [];
                if (empty($orderedIds) && !empty($body['priorities']) && is_array($body['priorities'])) {
                    $pList = $body['priorities'];
                    usort($pList, static fn($a, $b) => ((int) ($a['allocation_priority'] ?? 999)) <=> ((int) ($b['allocation_priority'] ?? 999)));
                    $orderedIds = array_map(static fn($r) => (int) ($r['id'] ?? 0), $pList);
                }
                $updated = $locSvc->updateAllocationPriorities($orderedIds);
                $sellableOnly = array_values(array_filter($updated, static fn(array $loc): bool =>
                    in_array($loc['location_type'], ['PHYSICAL_OWN', 'PHYSICAL_CONSIGNMENT_IN'], true) && (int) ($loc['is_sellable_online'] ?? 0) === 1
                ));
                return ['warehouses' => $sellableOnly];

            case 'toggle_orbit':
            case 'toggle_out_of_orbit':
                $rbac->requirePermission('warehouse_out_of_orbit', ['warehouse_management', 'warehouse_manage'], 'شما مجوز تغییر وضعیت خارج از مدار انبارها را ندارید.');
                $locId = (int) ($body['location_id'] ?? 0);
                $outOfOrbit = !empty($body['is_out_of_orbit']);
                return $locSvc->setOutOfOrbit($locId, $outOfOrbit);

            case 'create':
                $rbac->requirePermission('warehouse_management', ['warehouse_manage'], 'شما مجوز ایجاد انبار جدید را ندارید.');
                return ['warehouse' => $locSvc->createPhysicalWarehouse($body)];

            case 'save_settings':
                $rbac->requirePermission('warehouse_management', ['warehouse_manage'], 'شما مجوز ذخیره تنظیمات عملیات را ندارید.');
                $hubSettings = $opsSvc->saveHubSettings($body, $actor);
                $labelSettings = !empty($body['label_settings']) && is_array($body['label_settings'])
                    ? $printRepo->saveLabelPrintSettings($body['label_settings'])
                    : $printRepo->getLabelPrintSettings();
                return [
                    'settings' => $hubSettings,
                    'label_settings' => $labelSettings,
                ];

            default:
                throw new OmsValidationException("عملیات نامعتبر در مدیریت انبارها: {$action}");
        }
    }

    throw new OmsValidationException("متد درخواست پشتیبانی نمی‌شود: {$method}");
}, $notifyFastPush);
