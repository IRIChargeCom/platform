<?php
/**
 * Shared bootstrap for central_api/api/oms/*.php internal REST endpoints.
 */

require_once __DIR__ . '/../cors.php';
header('Content-Type: application/json; charset=UTF-8');

require_once __DIR__ . '/../auth_check.php';
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/Database.php';
require_once __DIR__ . '/../../services/oms/OmsExceptions.php';

check_api_key([UI_API_KEY, WORDPRESS_PLUGIN_SECRET]);

function oms_require_method(string $expectedMethod): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $expectedMethod) {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'error_code' => 'METHOD_NOT_ALLOWED',
            'message' => "Method not allowed; expected {$expectedMethod}.",
        ]);
        exit();
    }
}

function oms_read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error_code' => 'INVALID_JSON',
            'message' => 'Request body must be a valid JSON object.',
        ]);
        exit();
    }
    return $decoded;
}

function oms_get_db(): PDO
{
    $database = new Database();
    $db = $database->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $db;
}

function oms_send_json(int $statusCode, array $payload): void
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function oms_trigger_fast_push_wakeup(PDO $db): void
{
    $wakeupUrl = '';
    if (defined('WSC_PUSH_WAKEUP_URL') && WSC_PUSH_WAKEUP_URL !== '') {
        $wakeupUrl = (string) WSC_PUSH_WAKEUP_URL;
    } else {
        $settingsFile = __DIR__ . '/../../config/woo_sync_settings.json';
        if (is_file($settingsFile)) {
            $decoded = json_decode((string) @file_get_contents($settingsFile), true);
            if (is_array($decoded) && !empty($decoded['wsc_push_wakeup_url'])) {
                $wakeupUrl = trim((string) $decoded['wsc_push_wakeup_url']);
            }
        }
    }
    if ($wakeupUrl === '' || !function_exists('curl_init')) {
        return;
    }

    try {
        $hasHigh = (int) $db->query(
            "SELECT EXISTS(
                SELECT 1 FROM oms_integration_outbox
                WHERE target IN ('SNAPP','WOO')
                  AND status = 'PENDING'
                  AND priority = 'HIGH'
                  AND next_retry_at <= NOW()
            )"
        )->fetchColumn();
        if ($hasHigh !== 1) {
            return;
        }
        $ch = curl_init($wakeupUrl);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['priority' => 'HIGH']),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-API-KEY: ' . (defined('WORDPRESS_PLUGIN_SECRET') ? WORDPRESS_PLUGIN_SECRET : ''),
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => 400,
            CURLOPT_CONNECTTIMEOUT_MS => 250,
        ]);
        @curl_exec($ch);
        @curl_close($ch);
    } catch (Throwable $ignore) {
    }
}

function oms_handle_endpoint(callable $handler, bool $notifyFastPush = false): void
{
    try {
        $db = oms_get_db();
        $result = $handler($db);
        if ($notifyFastPush && !$db->inTransaction()) {
            oms_trigger_fast_push_wakeup($db);
        }
        oms_send_json(200, array_merge(['success' => true], $result));
    } catch (OmsDomainException $e) {
        oms_send_json($e->getHttpStatus(), [
            'success' => false,
            'error_code' => $e->getErrorCode(),
            'message' => $e->getMessage(),
            'context' => $e->getContext(),
        ]);
    } catch (Throwable $e) {
        error_log('OMS API Error: ' . $e->getMessage());
        oms_send_json(500, [
            'success' => false,
            'error_code' => 'INTERNAL_ERROR',
            'message' => $e->getMessage(),
        ]);
    }
}
