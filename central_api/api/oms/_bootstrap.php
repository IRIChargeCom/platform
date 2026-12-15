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
require_once __DIR__ . '/../../services/oms/OmsDb.php';
require_once __DIR__ . '/../../includes/RbacContext.php';

$allowedOmsKeys = [UI_API_KEY, WORDPRESS_PLUGIN_SECRET];
if (defined('LOCAL_AGENT_API_KEY')) {
    $allowedOmsKeys[] = LOCAL_AGENT_API_KEY;
}
check_api_key($allowedOmsKeys);

function oms_is_sandbox(): bool
{
    if (PHP_SAPI === 'cli') {
        return false;
    }
    if (defined('OMS_SANDBOX_ACTIVE')) {
        return OMS_SANDBOX_ACTIVE === true;
    }
    return (trim((string) ($_SERVER['HTTP_X_OMS_SANDBOX'] ?? '')) === '1');
}

function oms_require_method(string $expectedMethod): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $expectedMethod) {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'error_code' => 'METHOD_NOT_ALLOWED',
            'message' => "متد درخواست مجاز نیست؛ متد مورد انتظار {$expectedMethod} است.",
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
            'message' => 'بدنه درخواست باید یک آبجکت JSON معتبر باشد.',
        ]);
        exit();
    }
    return $decoded;
}

function oms_get_db(): PDO
{
    $wantsSandbox = (PHP_SAPI !== 'cli' && trim((string) ($_SERVER['HTTP_X_OMS_SANDBOX'] ?? '')) === '1');
    if ($wantsSandbox && !defined('OMS_ALLOW_SANDBOX_BOOTSTRAP')) {
        $probe = (new Database())->getConnection();
        $chk = $probe->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = :sn"
        );
        $chk->execute([':sn' => OmsDb::SANDBOX_DB_NAME]);
        if ((int) $chk->fetchColumn() <= 0) {
            throw new OmsDomainException(
                'دیتابیس محیط آموزش هنوز ساخته نشده است. ابتدا روی «ریست / راه‌اندازی محیط آموزش» کلیک کنید.',
                409,
                'SANDBOX_NOT_INITIALIZED'
            );
        }
        if (!defined('OMS_SANDBOX_ACTIVE')) {
            define('OMS_SANDBOX_ACTIVE', true);
        }
        $db = (new Database(OmsDb::SANDBOX_DB_NAME))->getConnection();
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $db;
    }

    if (!defined('OMS_SANDBOX_ACTIVE')) {
        define('OMS_SANDBOX_ACTIVE', false);
    }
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
    if (oms_is_sandbox() || OmsDb::isSandbox($db)) {
        return;
    }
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

function oms_handle_endpoint(
    callable $handler,
    bool $notifyFastPush = false,
    bool $requireUserSessionOnUiKey = true
): void {
    try {
        $db = oms_get_db();
        $rbac = RbacContext::fromRequest($db, $requireUserSessionOnUiKey);
        $GLOBALS['OMS_RBAC_CONTEXT'] = $rbac;

        $result = $handler($db, $rbac);
        $result = $rbac->sanitizeOmsResponse($result, $db);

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
