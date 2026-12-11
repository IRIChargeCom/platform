<?php
/**
 * Phase 1 Automated Verification Runner
 *
 * Tests all 7 mandatory scenarios for Per-Warehouse Clamped ATP (central_api)
 * and Per-Vendor SnappShop Stock Policy / Mismatch Normalization (woo-snappshop-connector).
 */

require_once __DIR__ . '/../services/AtpCalculator.php';
$wscPolicyCandidates = [
    __DIR__ . '/../../wp-content/plugins/woo-snappshop-connector/includes/class-wsc-stock-policy.php',
    __DIR__ . '/../../wordpress/wp-content/plugins/woo-snappshop-connector/includes/class-wsc-stock-policy.php',
];
$wscPolicyPath = null;
foreach ($wscPolicyCandidates as $cand) {
    if (is_file($cand)) {
        $wscPolicyPath = $cand;
        break;
    }
}
if ($wscPolicyPath === null) {
    fwrite(STDERR, "Could not locate class-wsc-stock-policy.php\n");
    exit(1);
}
require_once $wscPolicyPath;

$passed = 0;
$failed = 0;

function assertSameStrict($expected, $actual, string $label): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        $expStr = var_export($expected, true);
        $actStr = var_export($actual, true);
        echo "[FAIL] {$label} | expected={$expStr}, actual={$actStr}\n";
    }
}

echo "=== Phase 1 Verification Suite ===\n\n";

// -----------------------------------------------------------------------------
// Case 1: WH1 = -2, WH2 = 0 -> online_atp = 0, WC _stock = 0, remote = 0 -> no mismatch, raw DB -2 preserved
// -----------------------------------------------------------------------------
$rawRowsCase1 = [
    ['warehouse_id' => 1, 'quantity' => -2],
    ['warehouse_id' => 2, 'quantity' => 0],
];
$atpCase1 = AtpCalculator::calculateFromInventoryRows($rawRowsCase1, 0);
$wcStockCase1 = WSC_Stock_Policy::normalize_stock($atpCase1['online_atp']);
$desiredCase1 = WSC_Stock_Policy::compute_desired_stock($wcStockCase1, 0, ['is_primary' => true, 'prefer_fbs_drain' => false]);
$mismatchCase1 = WSC_Stock_Policy::is_stock_mismatch($desiredCase1, 0);
$mismatchLegacyNeg = WSC_Stock_Policy::is_stock_mismatch(-2, 0);
$pushCase1 = WSC_Stock_Policy::should_push_stock($desiredCase1, 0, 0);

assertSameStrict(0, $atpCase1['online_atp'], 'Case 1a: online_atp is 0 when WH1=-2, WH2=0');
assertSameStrict(-2, $atpCase1['wh1_raw'], 'Case 1b: raw wh1_raw=-2 preserved intact for Pachin audit');
assertSameStrict(0, $atpCase1['wh1_avail'], 'Case 1c: wh1_avail is clamped to 0');
assertSameStrict(0, $wcStockCase1, 'Case 1d: WooCommerce _stock normalized to 0');
assertSameStrict(false, $mismatchCase1, 'Case 1e: is_mismatch is false against Snapp remote_stock=0');
assertSameStrict(false, $mismatchLegacyNeg, 'Case 1f: normalized comparison treats legacy -2 == remote 0');
assertSameStrict(false, $pushCase1, 'Case 1g: NO PATCH queued when desired=0, accepted=0, remote=0');

// -----------------------------------------------------------------------------
// Case 2: WH1 = +1, WH2 = -1, pezhvak_safety_buffer = 0 -> online_atp = 1 (NOT 0)
// -----------------------------------------------------------------------------
$atpCase2 = AtpCalculator::calculateFromInventoryRows([
    ['warehouse_id' => 1, 'quantity' => 1],
    ['warehouse_id' => 2, 'quantity' => -1],
], 0);
assertSameStrict(1, $atpCase2['online_atp'], 'Case 2a: WH1=+1 + clamped WH2(-1 -> 0) yields online_atp=1');
assertSameStrict(1, $atpCase2['wh1_avail'], 'Case 2b: wh1_avail=1');
assertSameStrict(0, $atpCase2['wh2_safe'], 'Case 2c: wh2_safe=0');
assertSameStrict(-1, $atpCase2['wh2_raw'], 'Case 2d: wh2_raw=-1 preserved intact');

// -----------------------------------------------------------------------------
// Case 3: WH1 = 0, WH2 = +1, pezhvak_safety_buffer = 1 -> online_atp = 0
// -----------------------------------------------------------------------------
$atpCase3 = AtpCalculator::calculateFromInventoryRows([
    ['warehouse_id' => 1, 'quantity' => 0],
    ['warehouse_id' => 2, 'quantity' => 1],
], 1);
assertSameStrict(0, $atpCase3['online_atp'], 'Case 3a: WH1=0, WH2=+1 with pezhvak_safety_buffer=1 yields online_atp=0');
assertSameStrict(0, $atpCase3['wh2_safe'], 'Case 3b: wh2_safe=0 after subtracting safety buffer');
assertSameStrict(1, $atpCase3['wh2_raw'], 'Case 3c: wh2_raw=+1 preserved');

// -----------------------------------------------------------------------------
// Case 4: WH1 = +3, WH2 = 0, local_fbs_guess = 2 (irrelevant), api_warehouse_stock = 0 -> desired_stock = 3 (NOT skipped)
// -----------------------------------------------------------------------------
$atpCase4 = AtpCalculator::calculate(3, 0, 0, 0, 0);
$localFbsGuess = 2; // intentionally ignored by Phase 1 policy
$apiWarehouseStock4 = 0;
$desiredCase4 = WSC_Stock_Policy::compute_desired_stock($atpCase4['online_atp'], $apiWarehouseStock4, [
    'is_primary'              => true,
    'prefer_fbs_drain'        => false,
    'last_unit_guard_enabled' => true,
    'last_unit_threshold'     => 1,
]);
$pushCase4 = WSC_Stock_Policy::should_push_stock($desiredCase4, 0, 0);
assertSameStrict(3, $desiredCase4, 'Case 4a: desired_stock=3 when api_warehouse_stock=0 (local_fbs_guess=2 ignored)');
assertSameStrict(true, $pushCase4, 'Case 4b: sync is NOT skipped when desired=3 and accepted/remote=0');

// -----------------------------------------------------------------------------
// Case 5: WH1 = +3, WH2 = 0, api_warehouse_stock = 2, prefer_fbs_drain = true -> desired_stock = 0 (explicitly pushed)
// -----------------------------------------------------------------------------
$atpCase5 = AtpCalculator::calculate(3, 0, 0, 0, 0);
$desiredCase5 = WSC_Stock_Policy::compute_desired_stock($atpCase5['online_atp'], 2, [
    'is_primary'              => true,
    'prefer_fbs_drain'        => true,
    'last_unit_guard_enabled' => true,
    'last_unit_threshold'     => 1,
]);
$pushCase5 = WSC_Stock_Policy::should_push_stock($desiredCase5, 3, 3);
assertSameStrict(0, $desiredCase5, 'Case 5a: prefer_fbs_drain=true + api_warehouse_stock=2 forces desired_stock=0');
assertSameStrict(true, $pushCase5, 'Case 5b: PATCH 0 is explicitly pushed when previous accepted/remote was 3');

// -----------------------------------------------------------------------------
// Case 6: WH1 = +3, WH2 = 0, api_warehouse_stock = 2, prefer_fbs_drain = false -> desired_stock = 3 (never adds warehouse_stock)
// -----------------------------------------------------------------------------
$desiredCase6 = WSC_Stock_Policy::compute_desired_stock($atpCase5['online_atp'], 2, [
    'is_primary'              => true,
    'prefer_fbs_drain'        => false,
    'last_unit_guard_enabled' => true,
    'last_unit_threshold'     => 1,
]);
assertSameStrict(3, $desiredCase6, 'Case 6: prefer_fbs_drain=false + api_warehouse_stock=2 keeps desired_stock=3 (does NOT add warehouse_stock)');

// -----------------------------------------------------------------------------
// Case 7: online_atp = 1, last_unit_threshold = 1 -> primary=1, secondary=0
// -----------------------------------------------------------------------------
$primaryDesired7 = WSC_Stock_Policy::compute_desired_stock(1, 0, [
    'is_primary'              => true,
    'prefer_fbs_drain'        => false,
    'last_unit_guard_enabled' => true,
    'last_unit_threshold'     => 1,
]);
$secondaryDesired7 = WSC_Stock_Policy::compute_desired_stock(1, 0, [
    'is_primary'              => false,
    'prefer_fbs_drain'        => false,
    'last_unit_guard_enabled' => true,
    'last_unit_threshold'     => 1,
]);
assertSameStrict(1, $primaryDesired7, 'Case 7a: online_atp=1 gives primary vendor desired_stock=1');
assertSameStrict(0, $secondaryDesired7, 'Case 7b: online_atp=1 gives secondary vendor desired_stock=0');

// -----------------------------------------------------------------------------
// Extra Policy & Persistence Guards
// -----------------------------------------------------------------------------
assertSameStrict(3, WSC_Stock_Policy::resolve_accepted_stock(['id' => 'abc', 'status' => true], 3), 'Extra 1: resolve_accepted_stock falls back to normalized desired when PATCH omits stock');
assertSameStrict(2, WSC_Stock_Policy::resolve_accepted_stock(['id' => 'abc', 'status' => true, 'stock' => 2], 3), 'Extra 2: resolve_accepted_stock uses response stock when present');
assertSameStrict(true, WSC_Stock_Policy::should_push_stock(0, 0, 2), 'Extra 3: should_push_stock=true when GET remote_stock drifts (2 != 0) even if last_accepted=0');
assertSameStrict(false, WSC_Stock_Policy::should_push_stock(0, 0, 0), 'Extra 4: should_push_stock=false when desired==accepted==remote==0');

$atpReserved = AtpCalculator::calculate(3, 2, 1, 1, 1);
assertSameStrict(2, $atpReserved['wh1_avail'], 'Extra 5a: wh1_avail = max(0, 3 - 1) = 2');
assertSameStrict(0, $atpReserved['wh2_safe'], 'Extra 5b: wh2_safe = max(0, max(0, 2 - 1) - 1) = 0');
assertSameStrict(2, $atpReserved['online_atp'], 'Extra 5c: online_atp with reservations + buffer = 2');

$sqlExpr = WSC_Stock_Policy::build_desired_stock_sql('IFNULL(CAST(pm_stock.meta_value AS SIGNED), 0)', 'v', 'm');
assertSameStrict(true, strpos($sqlExpr, 'GREATEST(0,') !== false && strpos($sqlExpr, 'prefer_fbs_drain') !== false && strpos($sqlExpr, 'last_unit_threshold') !== false, 'Extra 6: SQL desired_stock builder contains clamped GREATEST(0, ...) and per-vendor policy columns');

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
