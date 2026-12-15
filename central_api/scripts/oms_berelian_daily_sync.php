<?php
/**
 * Phase 6 Brilian Daily Batch Accounting CLI Runner.
 *
 * CRITICAL LIVE ACCOUNTING SAFETY:
 * - Defaults strictly to --dry-run (pass --apply to enqueue).
 * - Respects system_settings.berelian_sync_enabled ('0' blocks live enqueue unless --force).
 * - Respects system_settings.berelian_daily_sync_time (default '23:59' unless --ignore-cutoff).
 *
 * Usage:
 *   php central_api/scripts/oms_berelian_daily_sync.php [--dry-run] [--apply] [--date=YYYY-MM-DD] [--ignore-cutoff] [--force]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo json_encode(['message' => 'CLI only']);
    exit(1);
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/oms/BerelianSyncService.php';

$dryRun = true;
$batchDate = null;
$ignoreCutoff = false;
$force = false;

foreach ($argv as $arg) {
    if ($arg === '--apply') {
        $dryRun = false;
    } elseif ($arg === '--dry-run') {
        $dryRun = true;
    } elseif ($arg === '--ignore-cutoff') {
        $ignoreCutoff = true;
    } elseif ($arg === '--force') {
        $force = true;
    } elseif (str_starts_with($arg, '--date=')) {
        $batchDate = substr($arg, 7);
    }
}

try {
    $db = (new Database())->getConnection();
    $svc = new BerelianSyncService($db);
    $settings = $svc->getSettings();
    $dbNow = $db->query("SELECT CURDATE() AS d, DATE_FORMAT(NOW(), '%H:%i') AS hm")->fetch(PDO::FETCH_ASSOC);
    $effectiveDate = $batchDate ?: $dbNow['d'];

    if (!$dryRun && !$settings['berelian_sync_enabled'] && !$force) {
        echo json_encode([
            'status' => 'skipped',
            'reason' => 'BERELIAN_SYNC_DISABLED',
            'dry_run' => false,
            'message' => 'berelian_sync_enabled is 0; skipping live enqueue.',
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
        exit(0);
    }

    if (!$dryRun && !$ignoreCutoff && $effectiveDate === $dbNow['d']) {
        $nowHm = $dbNow['hm'];
        if ($nowHm < $settings['berelian_daily_sync_time']) {
            echo json_encode([
                'status' => 'skipped',
                'reason' => 'BEFORE_CUTOFF_TIME',
                'current_time' => $nowHm,
                'cutoff_time' => $settings['berelian_daily_sync_time'],
                'dry_run' => false,
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
            exit(0);
        }
    }

    $result = $svc->dispatchDailyBatch([
        'batch_date' => $effectiveDate,
        'dry_run' => $dryRun,
        'force_bypass_enabled_flag' => $force,
        'actor_username' => 'cli_daily_sync',
    ]);

    echo json_encode([
        'status' => 'ok',
        'result' => $result,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
