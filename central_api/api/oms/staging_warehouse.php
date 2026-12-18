<?php
/**
 * Thin API Endpoint for Virtual Staging Warehouses ("انبار مجازی کنارگذاری / سبد ارسال").
 * Zero raw SQL; delegates all operations to StagingWarehouseService.
 */

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/StagingWarehouseService.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
$body = ($method === 'POST') ? oms_read_json_body() : [];
if ($action === '' && isset($body['action'])) {
    $action = strtolower(trim((string) $body['action']));
}
if ($action === '') {
    $action = 'overview';
}

oms_handle_endpoint(function (PDO $db, RbacContext $rbac) use ($method, $action, $body): array {
    $svc = new StagingWarehouseService($db);

    if ($method === 'GET') {
        $rbac->requirePermission(
            'staging_warehouse',
            ['oms_hub', 'oms_station_1', 'oms_station_2', 'warehouse_management', 'warehouse_transfers'],
            'شما مجوز مشاهده انبار مجازی کنارگذاری را ندارید.'
        );

        switch ($action) {
            case 'overview':
                return $svc->getOverview([
                    'staging_location_id' => $_GET['staging_location_id'] ?? null,
                    'flow_type'           => $_GET['flow_type'] ?? null,
                    'stale_only'          => !empty($_GET['stale_only']),
                    'q'                   => $_GET['q'] ?? '',
                ]);

            case 'movements':
                return $svc->getMovements([
                    'staging_location_id' => $_GET['staging_location_id'] ?? null,
                    'movement_type'       => $_GET['movement_type'] ?? null,
                    'flow_type'           => $_GET['flow_type'] ?? null,
                    'date_from'           => $_GET['date_from'] ?? null,
                    'date_to'             => $_GET['date_to'] ?? null,
                    'q'                   => $_GET['q'] ?? '',
                    'page'                => $_GET['page'] ?? 1,
                    'limit'               => $_GET['limit'] ?? 50,
                ]);

            default:
                throw new OmsValidationException("عملیات GET نامعتبر: {$action}");
        }
    }

    if ($method === 'POST') {
        $rbac->requirePermission(
            'warehouse_management',
            ['warehouse_manage'],
            'فقط مدیر سیستم یا مسئول مدیریت انبارها مجاز به تغییر تنظیمات انبارهای واسط است.'
        );

        switch ($action) {
            case 'save_routing':
                return $svc->saveRoutingConfig($body);

            case 'create_staging_warehouse':
                return $svc->createStagingWarehouse($body);

            default:
                throw new OmsValidationException("عملیات POST نامعتبر: {$action}");
        }
    }

    throw new OmsValidationException("متد درخواست پشتیبانی نمی‌شود: {$method}");
});
