<?php
/**
 * WSC Watchdog - MU Plugin
 * Monitors hook count and memory usage to detect runaway processes.
 */

// Global state
$GLOBALS['wsc_wd_count']    = 0;
$GLOBALS['wsc_wd_last_mem'] = memory_get_usage(true);
$GLOBALS['wsc_wd_logging']  = false;
$GLOBALS['wsc_wd_hook_freq'] = array(); // Track hook frequency

// Initial log
$init_mem = memory_get_usage(true);
error_log('[WSC-WATCHDOG] Loaded | mem=' . round($init_mem/1048576, 1) . 'MB');

// Main hook monitor
add_action('all', function() {
    // Prevent recursion
    if ($GLOBALS['wsc_wd_logging']) return;

    $GLOBALS['wsc_wd_count']++;
    $hook = current_filter();
    $mem  = memory_get_usage(true);

    // Track hook frequency
    if (!isset($GLOBALS['wsc_wd_hook_freq'][$hook])) {
        $GLOBALS['wsc_wd_hook_freq'][$hook] = 0;
    }
    $GLOBALS['wsc_wd_hook_freq'][$hook]++;

    // Log every 10,000 hooks
    if ($GLOBALS['wsc_wd_count'] % 10000 === 0) {
        $GLOBALS['wsc_wd_logging'] = true;
        error_log(sprintf(
            '[WSC-WATCHDOG] hooks=%d | current=%s | mem=%dMB | peak=%dMB',
            $GLOBALS['wsc_wd_count'],
            $hook,
            round($mem/1048576),
            round(memory_get_peak_usage(true)/1048576)
        ));
        $GLOBALS['wsc_wd_logging'] = false;
    }

    // Detect memory spike > 30MB
    $diff = $mem - $GLOBALS['wsc_wd_last_mem'];
    if ($diff > 31457280) { // 30MB
        $GLOBALS['wsc_wd_logging'] = true;
        
        // Get top 5 most frequent hooks
        arsort($GLOBALS['wsc_wd_hook_freq']);
        $top_hooks = array_slice($GLOBALS['wsc_wd_hook_freq'], 0, 5, true);
        $hook_summary = '';
        foreach ($top_hooks as $h => $count) {
            $hook_summary .= "{$h}({$count}) ";
        }
        
        error_log(sprintf(
            '[WSC-WATCHDOG] SPIKE +%dMB | %dMB→%dMB | hook#%d:%s | top5: %s',
            round($diff/1048576),
            round($GLOBALS['wsc_wd_last_mem']/1048576),
            round($mem/1048576),
            $GLOBALS['wsc_wd_count'],
            $hook,
            trim($hook_summary)
        ));
        
        $GLOBALS['wsc_wd_last_mem'] = $mem;
        $GLOBALS['wsc_wd_logging'] = false;
    }

    // Emergency exit
    if ($GLOBALS['wsc_wd_count'] > 300000) {
        $GLOBALS['wsc_wd_logging'] = true;
        error_log('[WSC-WATCHDOG] ABORT: 300k hooks exceeded');
        $GLOBALS['wsc_wd_logging'] = false;
        exit(1);
    }
}, 1);

// Shutdown handler to log final state
register_shutdown_function(function() {
    if ($GLOBALS['wsc_wd_logging']) return;
    
    $GLOBALS['wsc_wd_logging'] = true;
    $error = error_get_last();
    
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        error_log(sprintf(
            '[WSC-WATCHDOG] FATAL | peak=%dMB | file=%s:%d | msg=%s',
            round(memory_get_peak_usage(true)/1048576),
            $error['file'],
            $error['line'],
            $error['message']
        ));
    } else {
        error_log(sprintf(
            '[WSC-WATCHDOG] Shutdown | hooks=%d | peak=%dMB',
            $GLOBALS['wsc_wd_count'],
            round(memory_get_peak_usage(true)/1048576)
        ));
    }
});
