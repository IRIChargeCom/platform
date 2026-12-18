<?php
/**
 * Standalone Idempotent CLI Opening Balance Seeder for Pachin OMS (Phase 2).
 *
 * Reads legacy `inventory` rows for warehouses 1 (W1/Panda), 2 (W2/Pezhvak), 3 (W3/Vianza),
 * preserving signed negative balances via LedgerService::move() with reason = INITIAL_OPENING.
 *
 * Defaults to --dry-run (reads only, writes nothing).
 * Usage:
 *   php scripts/oms_seed_opening_balances.php [--dry-run | --apply] [--db=dafeir_server] [--limit=0]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../services/oms/OmsLocationService.php';
require_once __DIR__ . '/../services/oms/LedgerService.php';

function seedOmsOpeningBalances(PDO $db, bool $apply = false, int $limit = 0): array
{
    $locSvc = new OmsLocationService($db);
    $ledger = new LedgerService($db);

    $locMap = [
        1 => $locSvc->getByCode(OmsLocationService::CODE_W1),
        2 => $locSvc->getByCode(OmsLocationService::CODE_W2),
        3 => $locSvc->getByCode(OmsLocationService::CODE_W3),
    ];

    $sql = "SELECT i.warehouse_id, i.sku, i.quantity
            FROM inventory i
            INNER JOIN product_variants pv ON pv.sku = i.sku
            WHERE i.warehouse_id IN (1, 2, 3)
            ORDER BY i.sku ASC, i.warehouse_id ASC";
    if ($limit > 0) {
        $sql .= " LIMIT " . (int) $limit;
    }

    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    $stats = [
        'mode' => $apply ? 'APPLY' : 'DRY_RUN',
        'scanned_rows' => count($rows),
        'positive_rows' => 0,
        'negative_rows' => 0,
        'zero_rows' => 0,
        'seeded_movements' => 0,
        'skipped_existing' => 0,
        'zero_rows_ensured' => 0,
    ];

    $ensureZeroStmt = $db->prepare(
        "INSERT IGNORE INTO oms_stock_balances (sku, location_id, on_hand, stock_version) VALUES (:sku, :loc_id, 0, 1)"
    );

    foreach ($rows as $row) {
        $wid = (int) $row['warehouse_id'];
        $sku = (string) $row['sku'];
        $qty = (int) $row['quantity'];
        $loc = $locMap[$wid] ?? null;
        if (!$loc) {
            continue;
        }

        if ($qty > 0) {
            $stats['positive_rows']++;
        } elseif ($qty < 0) {
            $stats['negative_rows']++;
        } else {
            $stats['zero_rows']++;
        }

        if (!$apply) {
            $ikey = "initial_opening:{$sku}:{$loc['code']}";
            if ($qty !== 0 && $ledger->findByIdempotencyKey($ikey) !== null) {
                $stats['skipped_existing']++;
            }
            continue;
        }

        if ($qty === 0) {
            $ensureZeroStmt->execute([':sku' => $sku, ':loc_id' => $loc['id']]);
            if ($ensureZeroStmt->rowCount() > 0) {
                $stats['zero_rows_ensured']++;
            }
            continue;
        }

        $ikey = "initial_opening:{$sku}:{$loc['code']}";
        $fromLocId = $qty < 0 ? $loc['id'] : null;
        $toLocId = $qty > 0 ? $loc['id'] : null;

        $res = $ledger->move(
            $sku,
            $fromLocId,
            $toLocId,
            abs($qty),
            'INITIAL_OPENING',
            $ikey,
            null,
            null,
            'LEGACY_INVENTORY_SEED',
            "wh:{$wid}",
            null,
            "Initial opening from legacy inventory warehouse_id={$wid} (raw_qty={$qty})",
            'SYSTEM',
            false
        );

        if (!empty($res['idempotent_replay'])) {
            $stats['skipped_existing']++;
        } else {
            $stats['seeded_movements']++;
        }
    }

    return $stats;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    $apply = in_array('--apply', $argv, true);
    $dbName = DB_NAME;
    $limit = 0;

    foreach ($argv as $arg) {
        if (str_starts_with($arg, '--db=')) {
            $dbName = substr($arg, 5);
        } elseif (str_starts_with($arg, '--limit=')) {
            $limit = max(0, (int) substr($arg, 8));
        }
    }

    try {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . $dbName . ';charset=utf8mb4';
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $summary = seedOmsOpeningBalances($pdo, $apply, $limit);
        echo json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    } catch (Throwable $e) {
        fwrite(STDERR, "Opening balance seeder failed: " . $e->getMessage() . "\n");
        exit(1);
    }
}
