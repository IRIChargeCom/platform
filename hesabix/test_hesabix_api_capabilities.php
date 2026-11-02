<?php
declare(strict_types=1);

/**
 * Pachin ↔ Hesabix current API capability probe (read-only).
 *
 * Based on the current official source repository:
 * https://source.hesabix.ir/hesabix/arc.git
 *
 * IMPORTANT:
 * - This replaces the old PHP/Symfony API assumptions.
 * - Authentication for the current API is: Authorization: ApiKey <API_KEY>
 *   (not the legacy api-key, X-AUTH-TOKEN, or Bearer scheme).
 * - API routes are versioned under /api/v1/.
 * - Business-scoped routes use a business_id path parameter; activeBid is legacy.
 * - Only GET requests are made. This file never creates invoices, contacts,
 *   products, journal entries, messages, API keys, or other records.
 * - Response bodies are held in memory only for parsing and are never saved.
 * - The report omits the API key, business names, and actual business IDs.
 *
 * Run from the repository root:
 *   C:\xampp\php\php.exe central_api\tests\test_hesabix_api_capabilities.php
 */

/* ============================ CONFIGURE BEFORE RUNNING ============================ */

$HESABIX_BASE_URL = 'https://hsxn.hesabix.ir'; // Replace if your account/docs show another API host; host only, no /api/v1.
$HESABIX_API_KEY = 'hsx_-pc6pDK_P1uyKbB9btNiLrx6aIye30_fjcz3gu5MAnE';        // Current API key (personal key or session API key).
$HESABIX_BUSINESS_ID = '7018';                      // Optional override. Normally the script tries to discover a business ID safely.

/* ================================ SAFETY SETTINGS ================================ */

$CONNECT_TIMEOUT_SECONDS = 8;
$REQUEST_TIMEOUT_SECONDS = 20;
$MAX_RESPONSE_BYTES = 2 * 1024 * 1024;
$VERIFY_TLS_CERTIFICATE = true;
$REPORT_DIRECTORY = sys_get_temp_dir();

$startedAt = gmdate('c');
$results = [];
$warnings = [];
$spec = null;
$specPath = null;
$discoveredBusinessId = '';
$businessListPath = null;
$inventory = [
    'openapi_found' => false,
    'openapi_version' => null,
    'path_count' => 0,
    'operation_count' => 0,
    'groups' => [],
    'read_only_candidates' => [],
];

function hx_clean_url(string $url): string
{
    return rtrim(trim($url), '/');
}

function hx_api_request(
    string $baseUrl,
    string $path,
    string $apiKey,
    bool $sendAuth,
    int $connectTimeout,
    int $timeout,
    int $maxBytes,
    bool $verifyTls
): array {
    if (!function_exists('curl_init')) {
        return [
            'status' => 0,
            'error' => 'PHP cURL extension is not enabled',
            'elapsed_ms' => 0,
            'bytes' => 0,
            'content_type' => '',
            'headers' => [],
            'body' => '',
            'too_large' => false,
        ];
    }

    // Only call relative paths on the configured origin. Do not follow redirects,
    // so the Authorization header cannot be forwarded to another host.
    if (preg_match('~^https?://~i', $path)) {
        return [
            'status' => 0,
            'error' => 'Absolute URL rejected; only same-origin relative paths are allowed',
            'elapsed_ms' => 0,
            'bytes' => 0,
            'content_type' => '',
            'headers' => [],
            'body' => '',
            'too_large' => false,
        ];
    }

    $url = hx_clean_url($baseUrl) . '/' . ltrim($path, '/');
    $headers = [
        'Accept: application/json',
        'User-Agent: Pachin-Hesabix-Capability-Test/2.0',
    ];
    if ($sendAuth && $apiKey !== '') {
        $headers[] = 'Authorization: ApiKey ' . $apiKey;
    }

    $responseHeaders = [];
    $responseBody = '';
    $tooLarge = false;
    $ch = curl_init($url);

    curl_setopt_array($ch, [
        CURLOPT_HTTPGET => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => $connectTimeout,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_MAXREDIRS => 0,
        CURLOPT_SSL_VERIFYPEER => $verifyTls,
        CURLOPT_SSL_VERIFYHOST => $verifyTls ? 2 : 0,
        CURLOPT_ENCODING => '',
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
            $length = strlen($line);
            $trimmed = trim($line);
            if (str_contains($trimmed, ':')) {
                [$name, $value] = explode(':', $trimmed, 2);
                $responseHeaders[strtolower(trim($name))] = trim($value);
            }
            return $length;
        },
        CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$responseBody, &$tooLarge, $maxBytes): int {
            $length = strlen($chunk);
            if (strlen($responseBody) + $length > $maxBytes) {
                $tooLarge = true;
                return 0;
            }
            $responseBody .= $chunk;
            return $length;
        },
    ]);

    $started = microtime(true);
    $ok = curl_exec($ch);
    $elapsedMs = (int) round((microtime(true) - $started) * 1000);
    $curlError = $ok === false ? curl_error($ch) : '';
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);

    if ($tooLarge) {
        $curlError = 'Response exceeded the configured safety limit of ' . $maxBytes . ' bytes';
    }

    return [
        'status' => $status,
        'error' => $curlError,
        'elapsed_ms' => $elapsedMs,
        'bytes' => strlen($responseBody),
        'content_type' => $contentType,
        'headers' => $responseHeaders,
        'body' => $responseBody,
        'too_large' => $tooLarge,
        'url' => $url,
    ];
}

function hx_json(array $response): ?array
{
    if (!empty($response['too_large'])) {
        return null;
    }
    $data = json_decode((string)($response['body'] ?? ''), true);
    return is_array($data) ? $data : null;
}

function hx_body_summary(array $response): array
{
    $data = hx_json($response);
    $summary = [
        'json' => $data !== null,
        'top_level_keys' => [],
        'array_count' => null,
    ];

    if (!is_array($data)) {
        return $summary;
    }

    if (array_is_list($data)) {
        $summary['array_count'] = count($data);
        if (isset($data[0]) && is_array($data[0])) {
            $summary['first_item_keys'] = array_slice(array_map('strval', array_keys($data[0])), 0, 30);
        }
        return $summary;
    }

    $summary['top_level_keys'] = array_slice(array_map('strval', array_keys($data)), 0, 40);
    foreach (['items', 'data', 'results', 'businesses', 'records'] as $key) {
        if (isset($data[$key]) && is_array($data[$key])) {
            $summary['array_count'] = count($data[$key]);
            break;
        }
    }
    return $summary;
}

function hx_add_result(array &$results, array $item): void
{
    $results[] = $item;
    $icons = [
        'PASS' => '[PASS]',
        'WARN' => '[WARN]',
        'FAIL' => '[FAIL]',
        'SKIP' => '[SKIP]',
        'INFO' => '[INFO]',
    ];
    $state = $icons[$item['outcome'] ?? 'INFO'] ?? '[INFO]';
    $status = isset($item['http_status']) ? ' HTTP ' . $item['http_status'] : '';
    $time = isset($item['elapsed_ms']) ? ' ' . $item['elapsed_ms'] . ' ms' : '';
    echo $state . ' ' . ($item['label'] ?? $item['id'] ?? 'Test') . $status . $time . PHP_EOL;
    if (!empty($item['message'])) {
        echo '       ' . $item['message'] . PHP_EOL;
    }
}

function hx_outcome_for_response(array $response, string $kind = 'normal'): array
{
    $status = (int)($response['status'] ?? 0);
    if (!empty($response['error'])) {
        return ['FAIL', (string)$response['error']];
    }

    if ($status >= 200 && $status < 300) {
        if ($kind === 'openapi' && hx_json($response) === null) {
            return ['WARN', 'The URL responded successfully, but the response was not a usable JSON OpenAPI document.'];
        }
        return ['PASS', 'Endpoint responded successfully.'];
    }
    if ($status === 401) {
        return ['FAIL', '401 Unauthorized: verify the API key and the Authorization: ApiKey scheme.'];
    }
    if ($status === 403) {
        return ['WARN', '403 Forbidden: the key may be valid but lack the required permission or business access.'];
    }
    if ($status === 404) {
        return ['WARN', '404 Not Found: check the configured API host and deployed route version.'];
    }
    if ($status === 422) {
        return ['WARN', '422 Unprocessable Entity: the endpoint exists but the request contract may require parameters.'];
    }
    if ($status === 429) {
        return ['WARN', '429 Too Many Requests: inspect rate-limit or Retry-After headers.'];
    }
    if ($status >= 500 || $status === 0) {
        return ['FAIL', 'Server/network error. This does not by itself prove the whole Hesabix service is unavailable.'];
    }
    return ['WARN', 'Unexpected HTTP status.'];
}

function hx_test(
    array &$results,
    string $baseUrl,
    string $apiKey,
    string $id,
    string $label,
    string $path,
    bool $auth,
    string $category,
    int $connectTimeout,
    int $timeout,
    int $maxBytes,
    bool $verifyTls,
    string $kind = 'normal'
): array {
    $response = hx_api_request(
        $baseUrl, $path, $apiKey, $auth,
        $connectTimeout, $timeout, $maxBytes, $verifyTls
    );
    [$outcome, $message] = hx_outcome_for_response($response, $kind);

    $safeHeaders = [];
    foreach (($response['headers'] ?? []) as $name => $value) {
        if (
            str_contains($name, 'ratelimit')
            || str_starts_with($name, 'x-ratelimit')
            || in_array($name, ['retry-after', 'server', 'content-type'], true)
        ) {
            $safeHeaders[$name] = $value;
        }
    }

    $item = [
        'id' => $id,
        'label' => $label,
        'category' => $category,
        'method' => 'GET',
        'path' => preg_replace('~(/business(?:es)?/)[^/]+~i', '$1{business_id}', $path),
        'auth_sent' => $auth,
        'outcome' => $outcome,
        'http_status' => $response['status'],
        'elapsed_ms' => $response['elapsed_ms'],
        'response_bytes' => $response['bytes'],
        'content_type' => $response['content_type'],
        'message' => $message,
        'response_summary' => hx_body_summary($response),
        'diagnostic_headers' => $safeHeaders,
    ];

    // Never save the raw response body or API key; those can contain private data.
    hx_add_result($results, $item);
    return $response;
}

function hx_path_text(string $path, array $operation): string
{
    $parts = [
        $path,
        (string)($operation['summary'] ?? ''),
        (string)($operation['operationId'] ?? ''),
        (string)($operation['description'] ?? ''),
        implode(' ', array_map('strval', $operation['tags'] ?? [])),
    ];
    return strtolower(implode(' ', $parts));
}

function hx_category_for_route(string $path, array $operation = []): string
{
    $text = hx_path_text($path, $operation);
    if (preg_match('~quick.?sales|invoice|receipt|payment|documents?~', $text)) {
        return 'invoices-and-finance';
    }
    if (preg_match('~accounts?|ledger|fiscal.?years?|kardex|transfers?|expense|income|tax.?reports?~', $text)) {
        return 'accounting-and-ledger';
    }
    if (preg_match('~products?|catalog|categories|price.?lists?~', $text)) {
        return 'products-and-catalog';
    }
    if (preg_match('~persons?|customers?|suppliers?|business.?users?~', $text)) {
        return 'people-and-parties';
    }
    if (preg_match('~notifications?|telegram|bale|messenger|webhook~', $text)) {
        return 'notifications-and-messaging';
    }
    if (preg_match('~jobs?|queue|worker|background~', $text)) {
        return 'background-jobs';
    }
    if (preg_match('~businesses?~', $text)) {
        return 'businesses';
    }
    if (preg_match('~auth|health|users?~', $text)) {
        return 'auth-and-health';
    }
    return 'other';
}

function hx_has_only_supported_path_params(string $path): bool
{
    preg_match_all('~\{([^}]+)\}~', $path, $matches);
    $params = $matches[1] ?? [];
    foreach ($params as $param) {
        if ($param !== 'business_id') {
            return false;
        }
    }
    return true;
}

function hx_is_safe_read_candidate(string $path, array $pathItem, array $operation): bool
{
    if (!isset($operation['responses']) || !is_array($operation['responses'])) {
        return false;
    }
    if (!hx_has_only_supported_path_params($path)) {
        return false;
    }

    $lower = hx_path_text($path, $operation);
    // Exclude potentially state-changing or heavy GET actions and privileged routes.
    if (preg_match('~admin|superadmin|delete|remove|cancel|retry|resolve|send|approve|reject|create|import|export|download|upload|execute|trigger|run|generate|refresh|reset|close|mark.?read|sign.?out|logout~', $lower)) {
        return false;
    }

    $parameters = array_merge(
        is_array($pathItem['parameters'] ?? null) ? $pathItem['parameters'] : [],
        is_array($operation['parameters'] ?? null) ? $operation['parameters'] : []
    );
    foreach ($parameters as $parameter) {
        if (!is_array($parameter)) {
            continue;
        }
        if (($parameter['in'] ?? '') === 'query' && !empty($parameter['required'])) {
            return false;
        }
        if (($parameter['in'] ?? '') === 'path' && !empty($parameter['required'])) {
            if (($parameter['name'] ?? '') !== 'business_id') {
                return false;
            }
        }
    }
    return true;
}

function hx_select_get_route(array $paths, string $category, string $businessIdAvailable): ?array
{
    $candidates = [];
    foreach ($paths as $path => $pathItem) {
        if (!is_array($pathItem) || !isset($pathItem['get']) || !is_array($pathItem['get'])) {
            continue;
        }
        $operation = $pathItem['get'];
        if (!hx_is_safe_read_candidate((string)$path, $pathItem, $operation)) {
            continue;
        }
        if (hx_category_for_route((string)$path, $operation) !== $category) {
            continue;
        }
        if (str_contains((string)$path, '{business_id}') && $businessIdAvailable === '') {
            continue;
        }

        $summary = strtolower((string)($operation['summary'] ?? '') . ' ' . (string)($operation['operationId'] ?? ''));
        $score = 0;
        if (preg_match('~list|search|overview|dashboard|status|current|me|لیست|جستجو|وضعیت~u', $summary)) {
            $score += 10;
        }
        if (!str_contains((string)$path, '{')) {
            $score += 8;
        }
        if (preg_match('~/(list|search|overview|dashboard|status|me)/?$~', strtolower((string)$path))) {
            $score += 4;
        }
        if (preg_match('~/(get|info|detail|{id})~', strtolower((string)$path))) {
            $score -= 5;
        }
        if (preg_match('~/(businesses|products|accounts|invoices|persons|customers|notifications)/?$~', strtolower((string)$path))) {
            $score += 5;
        }

        $candidates[] = [
            'score' => $score,
            'path' => (string)$path,
            'summary' => (string)($operation['summary'] ?? $operation['operationId'] ?? ''),
        ];
    }

    if (!$candidates) {
        return null;
    }

    usort($candidates, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
    return $candidates[0];
}

function hx_find_business_id($value, int $depth = 0): string
{
    if ($depth > 6 || !is_array($value)) {
        return '';
    }

    if (array_is_list($value)) {
        foreach ($value as $item) {
            $id = hx_find_business_id($item, $depth + 1);
            if ($id !== '') {
                return $id;
            }
        }
        return '';
    }

    $id = $value['business_id'] ?? $value['businessId'] ?? null;
    if ($id === null && isset($value['id'])) {
        $id = $value['id'];
    }

    $looksLikeBusiness = isset($value['name'])
        || isset($value['business_name'])
        || isset($value['businessName'])
        || isset($value['legal_name'])
        || isset($value['slug']);

    if ($id !== null && $looksLikeBusiness && (is_string($id) || is_int($id))) {
        return trim((string)$id);
    }

    foreach (['data', 'items', 'results', 'businesses', 'records', 'result'] as $key) {
        if (isset($value[$key]) && is_array($value[$key])) {
            $found = hx_find_business_id($value[$key], $depth + 1);
            if ($found !== '') {
                return $found;
            }
        }
    }
    return '';
}

function hx_doc_summary(array $spec): array
{
    $paths = is_array($spec['paths'] ?? null) ? $spec['paths'] : [];
    $groups = [];
    $operations = 0;

    foreach ($paths as $path => $pathItem) {
        if (!is_array($pathItem)) {
            continue;
        }
        foreach ($pathItem as $method => $operation) {
            if (!in_array(strtolower((string)$method), ['get', 'post', 'put', 'patch', 'delete', 'head', 'options'], true) || !is_array($operation)) {
                continue;
            }
            $operations++;
            $category = hx_category_for_route((string)$path, $operation);
            $groups[$category] = ($groups[$category] ?? 0) + 1;
        }
    }

    ksort($groups);
    return [
        'openapi_found' => true,
        'openapi_version' => (string)($spec['openapi'] ?? $spec['swagger'] ?? 'unknown'),
        'path_count' => count($paths),
        'operation_count' => $operations,
        'groups' => $groups,
    ];
}

echo "Pachin / Hesabix current API capability probe\n";
echo "Started (UTC): " . $startedAt . "\n";
echo "Configured host: " . (parse_url(hx_clean_url((string)$HESABIX_BASE_URL), PHP_URL_HOST) ?: '(invalid)') . "\n";
echo "Auth scheme: Authorization: ApiKey <key>\n";
echo "Business ID: " . (trim((string)$HESABIX_BUSINESS_ID) !== '' ? 'manual override configured' : 'will attempt safe discovery') . "\n";
echo "Mode: GET-only; no records will be created or changed.\n\n";

if (!filter_var(hx_clean_url((string)$HESABIX_BASE_URL), FILTER_VALIDATE_URL)) {
    fwrite(STDERR, "ERROR: Configure HESABIX_BASE_URL as a valid HTTPS host URL.\n");
    exit(2);
}
if (strtolower((string)parse_url(hx_clean_url((string)$HESABIX_BASE_URL), PHP_URL_SCHEME)) !== 'https') {
    fwrite(STDERR, "ERROR: HTTPS is required for this test.\n");
    exit(2);
}
if (!$VERIFY_TLS_CERTIFICATE) {
    fwrite(STDERR, "ERROR: TLS certificate verification must remain enabled.\n");
    exit(2);
}
if (trim((string)$HESABIX_API_KEY) === '' || $HESABIX_API_KEY === 'PASTE_API_KEY_HERE') {
    fwrite(STDERR, "ERROR: Paste the current Hesabix API key into HESABIX_API_KEY at the beginning of the file.\n");
    exit(2);
}
if (!extension_loaded('curl')) {
    fwrite(STDERR, "ERROR: PHP cURL extension is not enabled.\n");
    exit(2);
}

$baseUrl = hx_clean_url((string)$HESABIX_BASE_URL);
$apiKey = trim((string)$HESABIX_API_KEY);

echo "1) Public health check\n";
$healthResponse = hx_test(
    $results, $baseUrl, $apiKey, 'health', 'API health', '/api/v1/health', false,
    'auth-and-health', $CONNECT_TIMEOUT_SECONDS, $REQUEST_TIMEOUT_SECONDS,
    $MAX_RESPONSE_BYTES, $VERIFY_TLS_CERTIFICATE
);

echo "\n2) OpenAPI discovery\n";
$openapiCandidates = ['/openapi.json', '/api/v1/openapi.json', '/api/openapi.json'];
foreach ($openapiCandidates as $candidate) {
    $response = hx_api_request(
        $baseUrl, $candidate, '', false,
        $CONNECT_TIMEOUT_SECONDS, $REQUEST_TIMEOUT_SECONDS,
        $MAX_RESPONSE_BYTES, $VERIFY_TLS_CERTIFICATE
    );
    $body = hx_json($response);
    if ($response['status'] >= 200 && $response['status'] < 300 && is_array($body) && is_array($body['paths'] ?? null)) {
        $spec = $body;
        $specPath = $candidate;
        $inventory = hx_doc_summary($spec);
        $inventory['source_path'] = $specPath;
        hx_add_result($results, [
            'id' => 'openapi',
            'label' => 'OpenAPI document discovered',
            'category' => 'documentation',
            'method' => 'GET',
            'path' => $candidate,
            'auth_sent' => false,
            'outcome' => 'PASS',
            'http_status' => $response['status'],
            'elapsed_ms' => $response['elapsed_ms'],
            'response_bytes' => $response['bytes'],
            'content_type' => $response['content_type'],
            'message' => 'Discovered the deployed API schema; route inventory will be derived from this response.',
            'response_summary' => [
                'openapi_version' => $inventory['openapi_version'],
                'path_count' => $inventory['path_count'],
                'operation_count' => $inventory['operation_count'],
            ],
        ]);
        echo "       Paths: " . $inventory['path_count'] . "; operations: " . $inventory['operation_count'] . "\n";
        foreach ($inventory['groups'] as $group => $count) {
            echo "       " . $group . ": " . $count . "\n";
        }
        break;
    }
}

if (!is_array($spec)) {
    // Some installations restrict OpenAPI to authenticated users. Retry with the configured key.
    foreach ($openapiCandidates as $candidate) {
        $response = hx_api_request(
            $baseUrl, $candidate, $apiKey, true,
            $CONNECT_TIMEOUT_SECONDS, $REQUEST_TIMEOUT_SECONDS,
            $MAX_RESPONSE_BYTES, $VERIFY_TLS_CERTIFICATE
        );
        $body = hx_json($response);
        if ($response['status'] >= 200 && $response['status'] < 300 && is_array($body) && is_array($body['paths'] ?? null)) {
            $spec = $body;
            $specPath = $candidate;
            $inventory = hx_doc_summary($spec);
            $inventory['source_path'] = $specPath;
            hx_add_result($results, [
                'id' => 'openapi',
                'label' => 'Authenticated OpenAPI document discovered',
                'category' => 'documentation',
                'method' => 'GET',
                'path' => $candidate,
                'auth_sent' => true,
                'outcome' => 'PASS',
                'http_status' => $response['status'],
                'elapsed_ms' => $response['elapsed_ms'],
                'response_bytes' => $response['bytes'],
                'content_type' => $response['content_type'],
                'message' => 'Discovered the deployed API schema using the configured API key.',
                'response_summary' => [
                    'openapi_version' => $inventory['openapi_version'],
                    'path_count' => $inventory['path_count'],
                    'operation_count' => $inventory['operation_count'],
                ],
            ]);
            echo "       OpenAPI access required authentication; discovered schema at " . $candidate . "\n";
            break;
        }
    }
}

if (!is_array($spec)) {
    hx_add_result($results, [
        'id' => 'openapi',
        'label' => 'OpenAPI discovery',
        'category' => 'documentation',
        'method' => 'GET',
        'path' => implode(', ', $openapiCandidates),
        'outcome' => 'WARN',
        'http_status' => null,
        'message' => 'No candidate returned a usable OpenAPI JSON document. Check the deployed API host and docs configuration.',
    ]);
} else {
    $paths = $spec['paths'];

    echo "\n3) Authentication check\n";
    $authMePath = null;
    foreach ($paths as $routePath => $pathItem) {
        if (!is_array($pathItem) || !isset($pathItem['get'])) {
            continue;
        }
        if (preg_match('~(^|/)auth/me/?$~i', (string)$routePath)) {
            $authMePath = (string)$routePath;
            break;
        }
    }
    if ($authMePath === null) {
        $authMePath = '/api/v1/auth/me';
    }
    hx_test(
        $results, $baseUrl, $apiKey, 'auth-me', 'Authenticated user identity', $authMePath, true,
        'auth-and-health', $CONNECT_TIMEOUT_SECONDS, $REQUEST_TIMEOUT_SECONDS,
        $MAX_RESPONSE_BYTES, $VERIFY_TLS_CERTIFICATE
    );

    echo "\n4) Business discovery (GET only)\n";
    $businessRoute = hx_select_get_route($paths, 'businesses', '');
    if ($businessRoute !== null && !str_contains($businessRoute['path'], '{')) {
        $businessListPath = $businessRoute['path'];
        $businessResponse = hx_test(
            $results, $baseUrl, $apiKey, 'business-list', 'List accessible businesses',
            $businessListPath, true, 'businesses', $CONNECT_TIMEOUT_SECONDS,
            $REQUEST_TIMEOUT_SECONDS, $MAX_RESPONSE_BYTES, $VERIFY_TLS_CERTIFICATE
        );
        $discoveredBusinessId = hx_find_business_id(hx_json($businessResponse) ?? []);
        if ($discoveredBusinessId !== '') {
            echo "       A business ID was discovered (value intentionally not printed or saved).\n";
        } else {
            echo "       Could not safely extract a business ID; set HESABIX_BUSINESS_ID manually if needed.\n";
        }
    } else {
        hx_add_result($results, [
            'id' => 'business-list',
            'label' => 'List accessible businesses',
            'category' => 'businesses',
            'method' => 'GET',
            'path' => null,
            'outcome' => 'SKIP',
            'message' => 'The OpenAPI document did not expose a safe static GET business-list route.',
        ]);
    }

    $effectiveBusinessId = trim((string)$HESABIX_BUSINESS_ID) !== ''
        ? trim((string)$HESABIX_BUSINESS_ID)
        : $discoveredBusinessId;

    echo "\n5) Read-only domain capability checks\n";
    if ($effectiveBusinessId === '') {
        foreach (['products-and-catalog', 'accounting-and-ledger', 'invoices-and-finance', 'people-and-parties', 'notifications-and-messaging'] as $category) {
            hx_add_result($results, [
                'id' => 'domain-' . $category,
                'label' => 'Read-only route: ' . $category,
                'category' => $category,
                'method' => 'GET',
                'path' => null,
                'outcome' => 'SKIP',
                'message' => 'A business_id is required for safe route probing; set HESABIX_BUSINESS_ID or allow discovery from the business list.',
            ]);
        }
    } else {
        foreach (['products-and-catalog', 'accounting-and-ledger', 'invoices-and-finance', 'people-and-parties', 'notifications-and-messaging'] as $category) {
            $route = hx_select_get_route($paths, $category, $effectiveBusinessId);
            if ($route === null) {
                hx_add_result($results, [
                    'id' => 'domain-' . $category,
                    'label' => 'Read-only route: ' . $category,
                    'category' => $category,
                    'method' => 'GET',
                    'path' => null,
                    'outcome' => 'SKIP',
                    'message' => 'No safe GET route without additional required parameters was found in the current OpenAPI document.',
                ]);
                continue;
            }

            $testPath = str_replace('{business_id}', rawurlencode($effectiveBusinessId), $route['path']);
            hx_test(
                $results, $baseUrl, $apiKey, 'domain-' . $category,
                'Read-only ' . $category . ' capability', $testPath, true, $category,
                $CONNECT_TIMEOUT_SECONDS, $REQUEST_TIMEOUT_SECONDS,
                $MAX_RESPONSE_BYTES, $VERIFY_TLS_CERTIFICATE
            );
        }
    }

    echo "\n6) Capability inventory\n";
    foreach ($inventory['groups'] as $group => $count) {
        echo "       " . $group . ': ' . $count . " documented operations\n";
    }
    echo "       API-key prefix: " . (str_starts_with($apiKey, 'hsx_') ? 'personal API key style' : (str_starts_with($apiKey, 'ak_live_') ? 'session API key style' : 'unrecognized prefix; server response is authoritative')) . "\n";
}

if (strtolower((string)parse_url($baseUrl, PHP_URL_HOST)) !== 'agent.hesabix.ir') {
    $warnings[] = 'A non-default API host was configured. This is expected if the account explicitly provides another host.';
}
$counts = ['PASS' => 0, 'WARN' => 0, 'FAIL' => 0, 'SKIP' => 0, 'INFO' => 0];
foreach ($results as $item) {
    $outcome = $item['outcome'] ?? 'INFO';
    $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
}

$report = [
    'report_type' => 'pachin_hesabix_current_api_capability_probe',
    'generated_at_utc' => gmdate('c'),
    'started_at_utc' => $startedAt,
    'configured_host' => parse_url($baseUrl, PHP_URL_HOST),
    'auth_scheme' => 'Authorization: ApiKey <redacted>',
    'api_key_configured' => true,
    'business_id_configured_manually' => trim((string)$HESABIX_BUSINESS_ID) !== '',
    'business_id_discovered' => $discoveredBusinessId !== '',
    'business_id_saved' => false,
    'mode' => 'GET-only-read-only',
    'warnings' => $warnings,
    'openapi' => $inventory,
    'results' => $results,
    'summary' => $counts,
];

$reportPath = rtrim($REPORT_DIRECTORY, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
    . 'hesabix_current_api_capability_report_' . gmdate('Ymd_His') . '.json';
$jsonReport = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if ($jsonReport !== false && @file_put_contents($reportPath, $jsonReport . PHP_EOL) !== false) {
    echo "\nJSON report saved outside the repository: " . $reportPath . "\n";
} else {
    echo "\n[WARN] Could not save JSON report to the system temporary directory.\n";
}

echo "\n=============================== SUMMARY ===============================\n";
echo 'PASS: ' . $counts['PASS']
    . ' | WARN: ' . $counts['WARN']
    . ' | FAIL: ' . $counts['FAIL']
    . ' | SKIP: ' . $counts['SKIP'] . "\n";
echo "All requests in this run were GET-only. No test invoice or notification was created or sent.\n";
echo "A successful read check does not prove that invoice creation, background workers, storage quotas, or messaging delivery are enabled in your account.\n";

exit($counts['FAIL'] > 0 ? 1 : 0);
