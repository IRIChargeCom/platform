<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/InterWarehouseTransferService.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
$body = ($method === 'POST') ? oms_read_json_body() : [];
if ($action === '' && isset($body['action'])) {
    $action = strtolower(trim((string) $body['action']));
}
if ($action === '') {
    $action = ($method === 'GET') ? 'list' : 'execute';
}

$notifyFastPush = ($action === 'execute');

oms_handle_endpoint(function (PDO $db) use ($method, $action, $body): array {
    $svc = new InterWarehouseTransferService($db);
    $headerActorId = !empty($_SERVER['HTTP_X_USER_ID']) ? (int) $_SERVER['HTTP_X_USER_ID'] : null;
    $headerUsername = !empty($_SERVER['HTTP_X_USERNAME']) ? trim((string) $_SERVER['HTTP_X_USERNAME']) : null;

    if ($method === 'GET') {
        if ($action === 'locations') {
            return ['locations' => $svc->listTransferLocations()];
        }
        return [
            'locations' => $svc->listTransferLocations(),
            'transfers' => $svc->listTransfers([
                'from_location_id' => $_GET['from_location_id'] ?? '',
                'to_location_id' => $_GET['to_location_id'] ?? '',
                'date_from' => $_GET['date_from'] ?? '',
                'date_to' => $_GET['date_to'] ?? '',
                'q' => $_GET['q'] ?? '',
                'limit' => $_GET['limit'] ?? 60,
            ])['transfers'],
        ];
    }

    if ($method === 'POST') {
        if (!isset($body['actor_id']) && $headerActorId !== null) {
            $body['actor_id'] = $headerActorId;
        }
        if (!isset($body['actor_username']) && $headerUsername !== null) {
            $body['actor_username'] = $headerUsername;
        }
        if ($action === 'execute') {
            return $svc->executeTransfer($body);
        }
        throw new OmsValidationException("عملیات نامعتبر در انتقال بین انبارها: {$action}");
    }

    throw new OmsValidationException("متد درخواست پشتیبانی نمی‌شود: {$method}");
}, $notifyFastPush);
