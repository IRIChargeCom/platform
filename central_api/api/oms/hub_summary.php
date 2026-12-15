<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/Phase4OpsService.php';

oms_handle_endpoint(function (PDO $db): array {
    $svc = new Phase4OpsService($db);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = strtolower(trim((string) ($_GET['action'] ?? 'summary')));

    if ($method === 'GET') {
        if ($action === 'sku_search') {
            $q = trim((string) ($_GET['q'] ?? ''));
            $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 20;
            return ['items' => $svc->searchSkus($q, $limit)];
        }
        return $svc->getHubSummary();
    }

    if ($method === 'POST') {
        $body = oms_read_json_body();
        $postAction = strtolower(trim((string) ($_GET['action'] ?? ($body['action'] ?? 'ack_recall'))));
        if ($postAction === 'ack_recall') {
            $actorId = isset($body['actor_id']) ? (int) $body['actor_id'] : (!empty($_SERVER['HTTP_X_USER_ID']) ? (int) $_SERVER['HTTP_X_USER_ID'] : null);
            return $svc->acknowledgeUrgentRecall(
                (int) ($body['unit_id'] ?? 0),
                $actorId,
                $body['note'] ?? null
            );
        }
        throw new OmsValidationException("عملیات POST نامعتبر است: {$postAction}");
    }

    throw new OmsValidationException("متد درخواست نامعتبر است: {$method}");
});
