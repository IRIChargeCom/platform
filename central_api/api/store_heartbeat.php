<?php
/**
 * Dynamic Store IP Heartbeat Endpoint for pachin_agent.
 *
 * Accepts authenticated heartbeats from store agents (LOCAL_AGENT_API_KEY)
 * and records the real incoming public IP for that store_code in
 * `store_network_heartbeats` so SHOP_NETWORK_ONLY users work seamlessly
 * even when the shop ISP rotates its dynamic IP.
 */

ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/cors.php';
header('Content-Type: application/json; charset=UTF-8');

require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../includes/RbacContext.php';

$allowedKeys = [LOCAL_AGENT_API_KEY, UI_API_KEY];
if (defined('STORE_HEARTBEAT_API_KEY')) {
    $allowedKeys[] = STORE_HEARTBEAT_API_KEY;
}
check_api_key($allowedKeys);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method Not Allowed'], JSON_UNESCAPED_UNICODE);
    exit();
}

try {
    $raw = file_get_contents('php://input');
    $body = json_decode((string) $raw, true);
    if (!is_array($body)) {
        $body = $_POST ?: [];
    }

    $storeCode = strtoupper(trim((string) ($body['store_code'] ?? ($_GET['store_code'] ?? ''))));
    if ($storeCode === '' || !preg_match('/^[A-Z0-9_-]{2,32}$/', $storeCode)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'کد فروشگاه (store_code) نامعتبر است.'], JSON_UNESCAPED_UNICODE);
        exit();
    }

    $agentLabel = trim((string) ($body['agent_label'] ?? 'pachin_agent'));
    $realIp = RbacContext::extractRealClientIp();

    $database = new Database();
    $db = $database->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $stmt = $db->prepare("
        INSERT INTO store_network_heartbeats (store_code, public_ip, updated_at, agent_label)
        VALUES (:sc, :ip, NOW(), :lbl)
        ON DUPLICATE KEY UPDATE
            public_ip = VALUES(public_ip),
            updated_at = NOW(),
            agent_label = VALUES(agent_label)
    ");
    $stmt->execute([
        ':sc' => $storeCode,
        ':ip' => $realIp,
        ':lbl' => mb_substr($agentLabel !== '' ? $agentLabel : 'pachin_agent', 0, 100, 'UTF-8'),
    ]);

    echo json_encode([
        'success' => true,
        'store_code' => $storeCode,
        'public_ip' => $realIp,
        'ttl_seconds' => RbacContext::HEARTBEAT_TTL_SECONDS,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
