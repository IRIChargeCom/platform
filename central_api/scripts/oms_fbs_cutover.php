<?php
/**
 * Phase 5 Clean Day-1 FBS Cutover CLI Tool.
 *
 * Defaults to --dry-run (preview only, zero DB mutations).
 * Usage:
 *   php scripts/oms_fbs_cutover.php [--dry-run] [--apply] [--vendor-id=1] [--allow-cached-fallback] [--json]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only.\n";
    exit(1);
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/oms/FbsReconciliationService.php';

$opts = getopt('', ['dry-run', 'apply', 'vendor-id:', 'allow-cached-fallback', 'json']);
$dryRun = !isset($opts['apply']);
if (isset($opts['dry-run'])) {
    $dryRun = true;
}

$vendorId = isset($opts['vendor-id']) ? (int) $opts['vendor-id'] : null;
$allowCached = isset($opts['allow-cached-fallback']);
$asJson = isset($opts['json']);

$db = (new Database())->getConnection();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$svc = new FbsReconciliationService($db);
$report = $svc->runCutover([
    'dry_run' => $dryRun,
    'vendor_id' => $vendorId,
    'allow_cached_fallback' => $allowCached,
]);

if ($asJson) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    exit(0);
}

echo "=== Pachin OMS Phase 5 FBS Day-1 Cutover (" . ($report['dry_run'] ? 'DRY-RUN PREVIEW' : 'APPLIED LIVE') . ") ===\n";
if (!empty($report['warnings'])) {
    echo "\n[WARNINGS]\n";
    foreach ($report['warnings'] as $w) {
        echo "  * [{$w['code']}] {$w['message']}\n";
    }
}

echo "\n[PER-VENDOR RECONCILIATION REPORT]\n";
foreach ($report['vendors'] as $v) {
    echo sprintf(
        "  Vendor #%d (%s - %s):\n"
        . "    - Opening live AT_FBS units:     %d (value: %s)\n"
        . "    - Legacy local-guessed total:    %d\n"
        . "    - Quarantined LEGACY_CUTOVER_AUDIT: %d (value: %s)\n",
        $v['vendor_id'],
        $v['vendor_code'],
        $v['vendor_label'],
        $v['opening_live_fbs_count'],
        number_format((float) $v['opening_live_fbs_value']),
        $v['legacy_guessed_total'],
        $v['quarantined_legacy_count'],
        number_format((float) $v['quarantined_legacy_value'])
    );
}

echo "\n[TOTALS]\n";
echo "  Opening Live AT_FBS:      " . $report['totals']['opening_live_fbs_count'] . " (value: " . number_format((float) $report['totals']['opening_live_fbs_value']) . ")\n";
echo "  Quarantined Legacy Audit: " . $report['totals']['quarantined_legacy_count'] . " (value: " . number_format((float) $report['totals']['quarantined_legacy_value']) . ")\n";
echo "  Unmapped Snapp items:     " . $report['unmapped_count'] . "\n";
echo $report['dry_run'] ? "\nNo database changes made (--dry-run). Re-run with --apply to execute.\n" : "\nCutover executed cleanly.\n";
