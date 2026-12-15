<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/Phase4OpsService.php';

oms_require_method('POST');
$body = oms_read_json_body();

oms_handle_endpoint(function (PDO $db, RbacContext $rbac) use ($body): array {
    $rbac->requirePermission('oms_station_1', ['oms_station_4', 'warehouse_management'], 'شما مجوز نگاشت VPI و بازپخش صف خطا را ندارید.');
    $svc = new Phase4OpsService($db);
    return $svc->mapVpiAndReplayDeadLetter($body);
}, true);
