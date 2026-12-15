<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/SnappInboxService.php';
require_once __DIR__ . '/../../services/oms/SnappEventProcessorService.php';

oms_handle_endpoint(function (PDO $db, RbacContext $rbac): array {
    $rbac->requirePermission('oms_station_1', ['oms_station_4', 'warehouse_management'], 'شما مجوز دسترسی به صف خطاهای همگام‌سازی (DLQ) را ندارید.');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        $inbox = new SnappInboxService($db);
        $vendorId = isset($_GET['vendor_id']) && $_GET['vendor_id'] !== '' ? (int) $_GET['vendor_id'] : null;
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 50;
        return [
            'items' => $inbox->listDeadLetters($vendorId, $limit),
        ];
    }

    if ($method === 'POST') {
        $body = oms_read_json_body();
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        if ($id <= 0 && !empty($_SERVER['PATH_INFO'])) {
            if (preg_match('#^/(\d+)(?:/replay)?/?$#', (string) $_SERVER['PATH_INFO'], $m)) {
                $id = (int) $m[1];
            }
        }
        if ($id <= 0 && !empty($_SERVER['REQUEST_URI'])) {
            if (preg_match('#/dead-letter/(\d+)/replay#', (string) $_SERVER['REQUEST_URI'], $m)) {
                $id = (int) $m[1];
            }
        }
        if ($id <= 0) {
            $id = (int) ($body['id'] ?? ($body['raw_event_id'] ?? 0));
        }
        if ($id <= 0) {
            throw new OmsValidationException('شناسه رویداد ناموفق برای بازپخش الزامی است.');
        }

        $processor = new SnappEventProcessorService($db);
        return $processor->replayDeadLetter($id);
    }

    throw new OmsValidationException("متد درخواست نامعتبر است: {$method}");
});
