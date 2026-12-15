<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/SnappEventProcessorService.php';

oms_require_method('POST');
$body = oms_read_json_body();

oms_handle_endpoint(function (PDO $db) use ($body): array {
    $processor = new SnappEventProcessorService($db);
    return $processor->processOrderDetails($body);
}, true, false);
