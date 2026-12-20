<?php
/**
 * SnappShop Webhook Receiver (V2.5.0 compatible)
 *
 * - Verifies X-Webhook-Signature: v1=<lowercase-hex HMAC-SHA256(timestamp + "." + rawBody, secret)>
 * - Enforces 300-second replay tolerance on X-Webhook-Timestamp
 * - Deduplicates strictly by events[].id (uuid) via SnappInboxService
 * - Returns 2xx promptly
 */

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/Database.php';
require_once __DIR__ . '/../../services/oms/SnappEventProcessorService.php';

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

$rawBody = (string) file_get_contents('php://input');
$sigHeader = trim((string) ($_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? ''));
$tsHeader = trim((string) ($_SERVER['HTTP_X_WEBHOOK_TIMESTAMP'] ?? ''));

$secret = defined('SNAPPSHOP_WEBHOOK_SECRET')
    ? (string) SNAPPSHOP_WEBHOOK_SECRET
    : (string) (getenv('SNAPPSHOP_WEBHOOK_SECRET') ?: '');

if ($secret === '') {
    http_response_code(503);
    echo json_encode(['success' => false, 'message' => 'Webhook secret not configured']);
    exit;
}

if ($sigHeader === '' || $tsHeader === '' || !ctype_digit($tsHeader)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Missing webhook signature headers']);
    exit;
}

if (abs(time() - (int) $tsHeader) > 300) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Webhook timestamp outside replay window']);
    exit;
}

$expected = 'v1=' . strtolower(hash_hmac('sha256', $tsHeader . '.' . $rawBody, $secret));
if (!hash_equals($expected, $sigHeader)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Invalid webhook signature']);
    exit;
}

$payload = json_decode($rawBody, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid JSON payload']);
    exit;
}

try {
    $db = (new Database())->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $processor = new SnappEventProcessorService($db);

    $events = isset($payload['events']) && is_array($payload['events']) ? $payload['events'] : [$payload];
    $defaultVendor = $payload['vendor_code'] ?? $payload['vendor_id'] ?? null;

    $processed = 0;
    $duplicates = 0;
    foreach ($events as $ev) {
        if (!is_array($ev)) {
            continue;
        }
        if (empty($ev['vendor_id']) && empty($ev['vendor_code']) && $defaultVendor !== null) {
            $ev['vendor_code'] = $defaultVendor;
        }
        if (isset($ev['id']) && empty($ev['event_id'])) {
            $ev['event_id'] = (string) $ev['id'];
        }
        $ev['event_source'] = 'WEBHOOK';
        $res = $processor->ingestAndProcessEvent($ev);
        if (($res['status'] ?? '') === 'IGNORED_DUPLICATE') {
            $duplicates++;
        } else {
            $processed++;
        }
    }

    http_response_code(200);
    echo json_encode([
        'success' => true,
        'processed' => $processed,
        'duplicates' => $duplicates,
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Webhook processing error']);
}
