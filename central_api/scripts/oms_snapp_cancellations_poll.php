<?php
/**
 * CLI Cron: Poll SnappShop /orders/events + Express canceled/nfc/auto_nfc safety net.
 * Usage: php central_api/scripts/oms_snapp_cancellations_poll.php [--vendor=1] [--max-pages=8]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/oms/CancellationTrackingService.php';

$vendorFilter = 0;
$maxPages = 8;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--vendor=')) {
        $vendorFilter = (int) substr($arg, 9);
    } elseif (str_starts_with($arg, '--max-pages=')) {
        $maxPages = max(1, min(15, (int) substr($arg, 12)));
    }
}

$db = (new Database())->getConnection();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$svc = new CancellationTrackingService($db);

if ($vendorFilter > 0) {
    $vendorIds = [$vendorFilter];
} else {
    $vendorIds = array_map('intval', $db->query("SELECT id FROM oms_vendors WHERE is_active = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN));
}

$summary = [];
foreach ($vendorIds as $vid) {
    try {
        $res = $svc->syncVendorCancellations($vid, false, $maxPages, true);
        $summary[] = $res;
    } catch (Throwable $e) {
        $summary[] = [
            'vendor_id' => $vid,
            'error' => $e->getMessage(),
        ];
    }
}

echo json_encode(['ran_at' => date('Y-m-d H:i:s'), 'results' => $summary], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
