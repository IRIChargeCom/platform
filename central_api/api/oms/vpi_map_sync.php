<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/SnappInboxService.php';

oms_require_method('POST');
$body = oms_read_json_body();

oms_handle_endpoint(function (PDO $db) use ($body): array {
    $inbox = new SnappInboxService($db);

    if (isset($body['mappings']) && is_array($body['mappings'])) {
        $rows = $body['mappings'];
    } elseif (array_is_list($body)) {
        $rows = $body;
    } elseif (!empty($body)) {
        $rows = [$body];
    } else {
        $rows = [];
    }

    return $inbox->bulkSyncVpiMap($rows);
}, false, false);
