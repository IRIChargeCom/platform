<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/Phase4OpsService.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
$body = ($method === 'POST') ? oms_read_json_body() : [];
if ($action === '' && isset($body['action'])) {
    $action = strtolower(trim((string) $body['action']));
}
if ($action === '') {
    $action = ($method === 'GET') ? 'list' : 'create_order';
}

$notifyFastPush = ($action === 'create_order');

oms_handle_endpoint(function (PDO $db) use ($method, $action, $body): array {
    $svc = new Phase4OpsService($db);
    $headerActorId = !empty($_SERVER['HTTP_X_USER_ID']) ? (int) $_SERVER['HTTP_X_USER_ID'] : null;
    $headerUsername = !empty($_SERVER['HTTP_X_USERNAME']) ? trim((string) $_SERVER['HTTP_X_USERNAME']) : null;

    if ($method === 'GET') {
        if ($action === 'orders') {
            return $svc->listRecentOrdersForReturns([
                'q' => $_GET['q'] ?? '',
                'channel_code' => $_GET['channel_code'] ?? '',
                'limit' => $_GET['limit'] ?? 40,
            ]);
        }
        $activeOnly = !empty($_GET['active_only']);
        return ['channels' => $svc->listSalesChannels($activeOnly)];
    }

    if ($method === 'POST') {
        if (!isset($body['actor_id']) && $headerActorId !== null) {
            $body['actor_id'] = $headerActorId;
        }
        if (!isset($body['actor_username']) && $headerUsername !== null) {
            $body['actor_username'] = $headerUsername;
        }
        switch ($action) {
            case 'save':
                return $svc->saveSalesChannel($body, [
                    'actor_id' => $body['actor_id'] ?? null,
                    'actor_username' => $body['actor_username'] ?? null,
                ]);
            case 'create_order':
                return $svc->createManualChannelOrder($body);
            default:
                throw new OmsValidationException("عملیات نامعتبر در بخش کانال‌های فروش: {$action}");
        }
    }

    throw new OmsValidationException("متد درخواست نامعتبر است: {$method}");
}, $notifyFastPush);
