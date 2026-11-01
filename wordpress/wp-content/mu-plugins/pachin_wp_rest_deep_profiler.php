<?php
/**
 * Temporary, targeted WordPress REST profiler for Pachin.
 *
 * Install in the active site's wp-content/mu-plugins/ directory. Replace/remove
 * the earlier pachin-rest-timing-diagnostic.php while this file is active.
 * Run the read-only order REST benchmark, then inspect wp-content/pachin_rest_deep_profile.log.
 * Remove this profiler after diagnosis.
 *
 * GET only; this file does not mutate orders, products, inventory, or queues.
 * It enables $wpdb->save_queries only for selected GET routes, but logs NO SQL text,
 * request query string, order/customer data, credentials, or response bodies.
 */

if (!defined('ABSPATH')) {
    exit;
}

$__pachin_profiler_uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
$__pachin_profiler_path = (string)(parse_url($__pachin_profiler_uri, PHP_URL_PATH) ?: '/');
$__pachin_profiler_method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$__pachin_profiler_target = $__pachin_profiler_method === 'GET' && (
    rtrim($__pachin_profiler_path, '/') === '/wp-json'
    || rtrim($__pachin_profiler_path, '/') === '/wp-json/wc/v3/orders'
);

if (!$__pachin_profiler_target) {
    return;
}

$__pachin_profiler_started = microtime(true);
$__pachin_profiler_last_plugin_event = $__pachin_profiler_started;
$__pachin_profiler_state = [
    'method' => $__pachin_profiler_method,
    // Intentionally record the path only; never record the query string.
    'path' => $__pachin_profiler_path,
    'status_code' => null,
    'milestones_ms' => [],
    'plugin_load_gaps_over_20ms' => [],
    'hooks' => [],
    'slow_callbacks_over_5ms' => [],
    'route_handler' => null,
    'route_handler_ms' => null,
    'query_count_at_load' => null,
    'query_count_at_pre_dispatch' => null,
    'query_count_at_handler_start' => null,
    'query_count_at_handler_end' => null,
    'query_count_at_shutdown' => null,
    'sql_ms_total_since_mu_plugin' => null,
    'sql_ms_before_dispatch' => null,
    'sql_ms_during_handler' => null,
    'sql_ms_after_dispatch' => null,
    'slow_queries_top_15' => [],
    'memory_peak_mb' => null,
    'savequeries_enabled' => false,
];
$__pachin_profiler_wrapped = [];
$__pachin_profiler_internal_ids = [];
$__pachin_profiler_log = defined('WP_CONTENT_DIR')
    ? WP_CONTENT_DIR . '/pachin_rest_deep_profile.log'
    : dirname(__DIR__) . '/pachin_rest_deep_profile.log';

$__pachin_profiler_elapsed = static function () use (&$__pachin_profiler_started): float {
    return round((microtime(true) - $__pachin_profiler_started) * 1000, 3);
};

$__pachin_profiler_relative_file = static function (?string $file): ?string {
    if (!$file) {
        return null;
    }
    $normalized = str_replace('\\', '/', $file);
    $root = defined('ABSPATH') ? rtrim(str_replace('\\', '/', ABSPATH), '/') . '/' : '';
    if ($root !== '' && str_starts_with($normalized, $root)) {
        return substr($normalized, strlen($root));
    }
    return basename($normalized);
};

$__pachin_profiler_describe_callback = static function ($callback) use ($__pachin_profiler_relative_file): array {
    $name = 'unknown callback';
    $file = null;
    $line = null;
    try {
        if (is_string($callback)) {
            $name = $callback;
            if (function_exists($callback)) {
                $r = new ReflectionFunction($callback);
                $file = $r->getFileName() ?: null;
                $line = $r->getStartLine() ?: null;
            }
        } elseif (is_array($callback) && count($callback) === 2) {
            $class = is_object($callback[0]) ? get_class($callback[0]) : (string)$callback[0];
            $method = (string)$callback[1];
            $name = $class . '::' . $method;
            $r = new ReflectionMethod($callback[0], $method);
            $file = $r->getFileName() ?: null;
            $line = $r->getStartLine() ?: null;
        } elseif ($callback instanceof Closure) {
            $r = new ReflectionFunction($callback);
            $name = 'Closure';
            $file = $r->getFileName() ?: null;
            $line = $r->getStartLine() ?: null;
        } elseif (is_object($callback) && is_callable($callback)) {
            $name = get_class($callback) . '::__invoke';
            $r = new ReflectionMethod($callback, '__invoke');
            $file = $r->getFileName() ?: null;
            $line = $r->getStartLine() ?: null;
        }
    } catch (Throwable $e) {
        // Keep diagnosis running if an extension exposes a non-reflectable callback.
    }
    return ['callback' => $name, 'file' => $__pachin_profiler_relative_file($file), 'line' => $line];
};

$__pachin_profiler_record_hook_time = static function (string $hook, int $priority, array $description, float $elapsedMs) use (&$__pachin_profiler_state): void {
    if (!isset($__pachin_profiler_state['hooks'][$hook])) {
        $__pachin_profiler_state['hooks'][$hook] = ['callback_count' => 0, 'sum_ms' => 0.0, 'max_ms' => 0.0];
    }
    $__pachin_profiler_state['hooks'][$hook]['callback_count']++;
    $__pachin_profiler_state['hooks'][$hook]['sum_ms'] += $elapsedMs;
    $__pachin_profiler_state['hooks'][$hook]['max_ms'] = max($__pachin_profiler_state['hooks'][$hook]['max_ms'], $elapsedMs);
    if ($elapsedMs >= 5.0) {
        $__pachin_profiler_state['slow_callbacks_over_5ms'][] = [
            'hook' => $hook,
            'priority' => $priority,
            'elapsed_ms' => round($elapsedMs, 3),
            'callback' => $description['callback'],
            'file' => $description['file'],
            'line' => $description['line'],
        ];
    }
};

$__pachin_profiler_wrap_hook = static function (string $hookName, ?int $skipPriority = null) use (
    &$__pachin_profiler_wrapped,
    &$__pachin_profiler_internal_ids,
    $__pachin_profiler_describe_callback,
    $__pachin_profiler_record_hook_time
): void {
    global $wp_filter;
    if (!isset($wp_filter[$hookName]) || !is_object($wp_filter[$hookName]) || !isset($wp_filter[$hookName]->callbacks) || !is_array($wp_filter[$hookName]->callbacks)) {
        return;
    }
    foreach ($wp_filter[$hookName]->callbacks as $priority => &$callbacks) {
        $priorityInt = (int)$priority;
        if ($skipPriority !== null && $priorityInt === $skipPriority) {
            continue;
        }
        foreach ($callbacks as $callbackId => &$entry) {
            $key = $hookName . '|' . $priorityInt . '|' . (string)$callbackId;
            if (isset($__pachin_profiler_wrapped[$key])) {
                continue;
            }
            if (!isset($entry['function']) || !is_callable($entry['function'])) {
                continue;
            }
            $original = $entry['function'];
            if ($original instanceof Closure && isset($__pachin_profiler_internal_ids[spl_object_id($original)])) {
                continue;
            }
            $description = $__pachin_profiler_describe_callback($original);
            $wrapper = static function (...$args) use ($original, $hookName, $priorityInt, $description, $__pachin_profiler_record_hook_time) {
                $started = microtime(true);
                try {
                    return call_user_func_array($original, $args);
                } finally {
                    $elapsedMs = (microtime(true) - $started) * 1000;
                    $__pachin_profiler_record_hook_time($hookName, $priorityInt, $description, $elapsedMs);
                }
            };
            $__pachin_profiler_internal_ids[spl_object_id($wrapper)] = true;
            $entry['function'] = $wrapper;
            $__pachin_profiler_wrapped[$key] = true;
        }
        unset($entry);
    }
    unset($callbacks);
};

$__pachin_profiler_plugin_marker = static function ($pluginFile = null) use (
    &$__pachin_profiler_last_plugin_event,
    &$__pachin_profiler_state,
    $__pachin_profiler_elapsed,
    $__pachin_profiler_relative_file
): void {
    $now = microtime(true);
    $gapMs = round(($now - $__pachin_profiler_last_plugin_event) * 1000, 3);
    $relative = is_string($pluginFile) ? $__pachin_profiler_relative_file($pluginFile) : null;
    if ($gapMs >= 20.0) {
        $__pachin_profiler_state['plugin_load_gaps_over_20ms'][] = [
            'plugin_file' => $relative,
            'elapsed_ms_since_previous_plugin_loaded_event' => $gapMs,
            'milestone_ms' => $__pachin_profiler_elapsed(),
        ];
    }
    $__pachin_profiler_last_plugin_event = $now;
};

// The WordPress database object exists by MU-plugin load; enable timing for this request only.
global $wpdb;
if (isset($wpdb) && is_object($wpdb) && property_exists($wpdb, 'save_queries')) {
    $wpdb->save_queries = true;
    $__pachin_profiler_state['savequeries_enabled'] = true;
    $__pachin_profiler_state['query_count_at_load'] = isset($wpdb->num_queries) ? (int)$wpdb->num_queries : null;
}

// Track approximate time spent loading regular plugins. This does not log plugin settings or contents.
add_action('plugin_loaded', $__pachin_profiler_plugin_marker, PHP_INT_MAX, 1);
$__pachin_profiler_internal_ids[spl_object_id($__pachin_profiler_plugin_marker)] = true;
add_action('mu_plugin_loaded', $__pachin_profiler_plugin_marker, PHP_INT_MAX, 1);

// Profile callbacks on key bootstrap hooks before their regular-priority callbacks execute.
$__pachin_profiler_plugins_loaded_start = static function () use (&$__pachin_profiler_state, $__pachin_profiler_elapsed, $__pachin_profiler_wrap_hook): void {
    $__pachin_profiler_state['milestones_ms']['plugins_loaded_hook_start_ms'] = $__pachin_profiler_elapsed();
    $__pachin_profiler_wrap_hook('plugins_loaded', PHP_INT_MIN);
};
$__pachin_profiler_internal_ids[spl_object_id($__pachin_profiler_plugins_loaded_start)] = true;
add_action('plugins_loaded', $__pachin_profiler_plugins_loaded_start, PHP_INT_MIN, 0);

$__pachin_profiler_plugins_loaded_end = static function () use (&$__pachin_profiler_state, $__pachin_profiler_elapsed, $__pachin_profiler_wrap_hook): void {
    $__pachin_profiler_state['milestones_ms']['plugins_loaded_hook_end_ms'] = $__pachin_profiler_elapsed();
    $__pachin_profiler_wrap_hook('init', PHP_INT_MIN);
};
$__pachin_profiler_internal_ids[spl_object_id($__pachin_profiler_plugins_loaded_end)] = true;
add_action('plugins_loaded', $__pachin_profiler_plugins_loaded_end, PHP_INT_MAX, 0);

$__pachin_profiler_init_end = static function () use (&$__pachin_profiler_state, $__pachin_profiler_elapsed, $__pachin_profiler_wrap_hook): void {
    $__pachin_profiler_state['milestones_ms']['init_hook_end_ms'] = $__pachin_profiler_elapsed();
    $__pachin_profiler_wrap_hook('rest_api_init', PHP_INT_MIN);
};
$__pachin_profiler_internal_ids[spl_object_id($__pachin_profiler_init_end)] = true;
add_action('init', $__pachin_profiler_init_end, PHP_INT_MAX, 0);

$__pachin_profiler_rest_init = static function ($server = null) use (&$__pachin_profiler_state, $__pachin_profiler_elapsed): void {
    $__pachin_profiler_state['milestones_ms']['rest_api_init_hook_start_ms'] = $__pachin_profiler_elapsed();
    if (is_object($server) && method_exists($server, 'get_routes')) {
        $routes = $server->get_routes();
        $__pachin_profiler_state['route_count'] = is_array($routes) ? count($routes) : null;
    }
};
$__pachin_profiler_internal_ids[spl_object_id($__pachin_profiler_rest_init)] = true;
add_action('rest_api_init', $__pachin_profiler_rest_init, PHP_INT_MIN, 1);

// At REST dispatch, record query position and profile relevant post-dispatch hooks.
$__pachin_profiler_pre_dispatch = static function ($result, $server, $request) use (&$__pachin_profiler_state, $__pachin_profiler_elapsed, $__pachin_profiler_wrap_hook) {
    if (is_object($request) && method_exists($request, 'get_route')) {
        $__pachin_profiler_state['actual_route'] = (string)$request->get_route();
    }
    $__pachin_profiler_state['milestones_ms']['rest_pre_dispatch_ms'] = $__pachin_profiler_elapsed();
    global $wpdb;
    if (isset($wpdb) && is_object($wpdb)) {
        $__pachin_profiler_state['query_count_at_pre_dispatch'] = isset($wpdb->num_queries) ? (int)$wpdb->num_queries : null;
        $__pachin_profiler_state['_query_index_at_pre_dispatch'] = isset($wpdb->queries) && is_array($wpdb->queries) ? count($wpdb->queries) : null;
    }
    $__pachin_profiler_wrap_hook('rest_pre_dispatch', PHP_INT_MIN);
    $__pachin_profiler_wrap_hook('rest_post_dispatch');
    $__pachin_profiler_wrap_hook('rest_pre_serve_request');
    $__pachin_profiler_wrap_hook('rest_request_before_callbacks');
    $__pachin_profiler_wrap_hook('rest_request_after_callbacks');
    return $result;
};
$__pachin_profiler_internal_ids[spl_object_id($__pachin_profiler_pre_dispatch)] = true;
add_filter('rest_pre_dispatch', $__pachin_profiler_pre_dispatch, PHP_INT_MIN, 3);

$__pachin_profiler_before_route_callback = static function ($response, $handler, $request) use (&$__pachin_profiler_state, $__pachin_profiler_elapsed, $__pachin_profiler_describe_callback) {
    $__pachin_profiler_state['_route_callback_start'] = microtime(true);
    $__pachin_profiler_state['milestones_ms']['route_callback_start_ms'] = $__pachin_profiler_elapsed();
    if (is_array($handler) && isset($handler['callback'])) {
        $__pachin_profiler_state['route_handler'] = $__pachin_profiler_describe_callback($handler['callback']);
    }
    global $wpdb;
    if (isset($wpdb) && is_object($wpdb)) {
        $__pachin_profiler_state['query_count_at_handler_start'] = isset($wpdb->num_queries) ? (int)$wpdb->num_queries : null;
        $__pachin_profiler_state['_query_index_at_handler_start'] = isset($wpdb->queries) && is_array($wpdb->queries) ? count($wpdb->queries) : null;
    }
    return $response;
};
$__pachin_profiler_internal_ids[spl_object_id($__pachin_profiler_before_route_callback)] = true;
add_filter('rest_request_before_callbacks', $__pachin_profiler_before_route_callback, PHP_INT_MAX, 3);

$__pachin_profiler_after_route_callback = static function ($response, $handler, $request) use (&$__pachin_profiler_state, $__pachin_profiler_elapsed) {
    if (isset($__pachin_profiler_state['_route_callback_start'])) {
        $__pachin_profiler_state['route_handler_ms'] = round((microtime(true) - $__pachin_profiler_state['_route_callback_start']) * 1000, 3);
        $__pachin_profiler_state['milestones_ms']['route_callback_end_ms'] = $__pachin_profiler_elapsed();
    }
    global $wpdb;
    if (isset($wpdb) && is_object($wpdb)) {
        $__pachin_profiler_state['query_count_at_handler_end'] = isset($wpdb->num_queries) ? (int)$wpdb->num_queries : null;
        $__pachin_profiler_state['_query_index_at_handler_end'] = isset($wpdb->queries) && is_array($wpdb->queries) ? count($wpdb->queries) : null;
    }
    return $response;
};
$__pachin_profiler_internal_ids[spl_object_id($__pachin_profiler_after_route_callback)] = true;
add_filter('rest_request_after_callbacks', $__pachin_profiler_after_route_callback, PHP_INT_MIN, 3);

$__pachin_profiler_post_dispatch_marker = static function ($response) use (&$__pachin_profiler_state, $__pachin_profiler_elapsed) {
    $__pachin_profiler_state['milestones_ms']['rest_post_dispatch_ms'] = $__pachin_profiler_elapsed();
    if (is_object($response) && method_exists($response, 'get_status')) {
        $__pachin_profiler_state['status_code'] = (int)$response->get_status();
    }
    return $response;
};
$__pachin_profiler_internal_ids[spl_object_id($__pachin_profiler_post_dispatch_marker)] = true;
add_filter('rest_post_dispatch', $__pachin_profiler_post_dispatch_marker, PHP_INT_MAX, 3);

register_shutdown_function(static function () use (&$__pachin_profiler_state, $__pachin_profiler_elapsed, $__pachin_profiler_log): void {
    global $wpdb;
    $queries = (isset($wpdb) && isset($wpdb->queries) && is_array($wpdb->queries)) ? $wpdb->queries : [];
    $numQueries = (isset($wpdb) && isset($wpdb->num_queries)) ? (int)$wpdb->num_queries : null;
    $__pachin_profiler_state['query_count_at_shutdown'] = $numQueries;

    $queryIndexes = [
        'total' => [0, count($queries)],
        'before_dispatch' => [0, (int)($__pachin_profiler_state['_query_index_at_pre_dispatch'] ?? count($queries))],
        'during_handler' => [
            (int)($__pachin_profiler_state['_query_index_at_handler_start'] ?? count($queries)),
            (int)($__pachin_profiler_state['_query_index_at_handler_end'] ?? count($queries)),
        ],
        'after_dispatch' => [
            (int)($__pachin_profiler_state['_query_index_at_handler_end'] ?? count($queries)),
            count($queries),
        ],
    ];
    foreach ($queryIndexes as $label => [$start, $end]) {
        $sum = 0.0;
        $start = max(0, min(count($queries), $start));
        $end = max($start, min(count($queries), $end));
        for ($i = $start; $i < $end; $i++) {
            if (isset($queries[$i][1]) && is_numeric($queries[$i][1])) {
                $sum += (float)$queries[$i][1] * 1000;
            }
        }
        $key = match ($label) {
            'total' => 'sql_ms_total_since_mu_plugin',
            'before_dispatch' => 'sql_ms_before_dispatch',
            'during_handler' => 'sql_ms_during_handler',
            'after_dispatch' => 'sql_ms_after_dispatch',
        };
        $__pachin_profiler_state[$key] = round($sum, 3);
    }

    $slow = [];
    foreach ($queries as $index => $q) {
        if (!isset($q[1]) || !is_numeric($q[1])) {
            continue;
        }
        $elapsedMs = (float)$q[1] * 1000;
        if ($elapsedMs < 3.0) {
            continue;
        }
        $sql = (string)($q[0] ?? '');
        preg_match_all('/\b(?:FROM|JOIN|UPDATE|INTO|TABLE)\s+[`"]?([A-Za-z0-9_]+)/i', $sql, $m);
        $tables = array_values(array_unique(array_slice($m[1] ?? [], 0, 6)));
        $operation = strtoupper((string)(strtok(ltrim($sql), " \t\r\n") ?: 'SQL'));
        $caller = (string)($q[2] ?? '');
        // Keep only compact function/file basenames, not SQL text or query values.
        $caller = preg_replace('#[A-Z]:[/\\\\][^\s():]+#i', '[path]', $caller) ?? $caller;
        $slow[] = ['elapsed_ms' => round($elapsedMs, 3), 'operation' => $operation, 'tables' => $tables, 'caller' => substr($caller, 0, 300)];
    }
    usort($slow, static fn($a, $b) => $b['elapsed_ms'] <=> $a['elapsed_ms']);
    $__pachin_profiler_state['slow_queries_top_15'] = array_slice($slow, 0, 15);

    usort($__pachin_profiler_state['slow_callbacks_over_5ms'], static fn($a, $b) => $b['elapsed_ms'] <=> $a['elapsed_ms']);
    $__pachin_profiler_state['slow_callbacks_over_5ms'] = array_slice($__pachin_profiler_state['slow_callbacks_over_5ms'], 0, 50);

    foreach ($__pachin_profiler_state['hooks'] as &$h) {
        $h['sum_ms'] = round($h['sum_ms'], 3);
        $h['max_ms'] = round($h['max_ms'], 3);
    }
    unset($h);
    uasort($__pachin_profiler_state['hooks'], static fn($a, $b) => $b['sum_ms'] <=> $a['sum_ms']);

    $__pachin_profiler_state['total_ms_from_mu_plugin'] = $__pachin_profiler_elapsed();
    $__pachin_profiler_state['memory_peak_mb'] = round(memory_get_peak_usage(true) / 1048576, 2);
    unset($__pachin_profiler_state['_query_index_at_pre_dispatch'], $__pachin_profiler_state['_query_index_at_handler_start'], $__pachin_profiler_state['_query_index_at_handler_end'], $__pachin_profiler_state['_route_callback_start']);

    $record = array_merge(['timestamp' => date('Y-m-d H:i:s')], $__pachin_profiler_state);
    $json = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (is_string($json)) {
        @file_put_contents($__pachin_profiler_log, $json . PHP_EOL, FILE_APPEND | LOCK_EX);
    }
});
