<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/Phase4OpsService.php';
require_once __DIR__ . '/../../repositories/OrderPrintQueueRepository.php';

oms_handle_endpoint(function (PDO $db): array {
    $svc = new Phase4OpsService($db);
    $printRepo = new OrderPrintQueueRepository($db);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = strtolower(trim((string) ($_GET['action'] ?? 'summary')));

    if ($method === 'GET') {
        if ($action === 'sku_search') {
            $q = trim((string) ($_GET['q'] ?? ''));
            $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 20;
            return ['items' => $svc->searchSkus($q, $limit)];
        }
        if ($action === 'settings') {
            return [
                'settings' => $svc->getHubSettings(),
                'label_settings' => $printRepo->getLabelPrintSettings(),
            ];
        }
        $summary = $svc->getHubSummary();
        $summary['label_settings'] = $printRepo->getLabelPrintSettings();
        return $summary;
    }

    if ($method === 'POST') {
        $body = oms_read_json_body();
        $postAction = strtolower(trim((string) ($_GET['action'] ?? ($body['action'] ?? 'ack_recall'))));
        $actorId = isset($body['actor_id']) ? (int) $body['actor_id'] : (!empty($_SERVER['HTTP_X_USER_ID']) ? (int) $_SERVER['HTTP_X_USER_ID'] : null);
        $actorUsername = !empty($body['actor_username']) ? trim((string) $body['actor_username']) : (!empty($_SERVER['HTTP_X_USERNAME']) ? trim((string) $_SERVER['HTTP_X_USERNAME']) : null);

        if ($postAction === 'ack_recall') {
            return $svc->acknowledgeUrgentRecall(
                (int) ($body['unit_id'] ?? 0),
                $actorId,
                $body['note'] ?? null
            );
        }
        if ($postAction === 'save_settings') {
            $hubSettings = $svc->saveHubSettings($body, ['id' => $actorId, 'username' => $actorUsername]);
            $labelSettings = !empty($body['label_settings']) && is_array($body['label_settings'])
                ? $printRepo->saveLabelPrintSettings($body['label_settings'])
                : $printRepo->getLabelPrintSettings();
            return [
                'settings' => $hubSettings,
                'label_settings' => $labelSettings,
            ];
        }
        throw new OmsValidationException("عملیات POST نامعتبر است: {$postAction}");
    }

    throw new OmsValidationException("متد درخواست نامعتبر است: {$method}");
});
