<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/SnappEventProcessorService.php';

oms_require_method('POST');
$body = oms_read_json_body();

oms_handle_endpoint(function (PDO $db) use ($body): array {
    $processor = new SnappEventProcessorService($db);

    if (isset($body['events']) && is_array($body['events'])) {
        return $processor->ingestAndProcessBatch($body['events']);
    }

    if (array_is_list($body) && !empty($body) && is_array($body[0] ?? null)) {
        return $processor->ingestAndProcessBatch($body);
    }

    return $processor->ingestAndProcessEvent($body);
}, true, false);
