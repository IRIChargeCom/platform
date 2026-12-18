<?php
/**
 * Idempotent migration: Seed 3rd SnappShop panel "صندل ویانزا" (gyomJw) into oms_vendors.
 * Safe to run multiple times on both dafeir_server and dafeir_oms_sandbox.
 */

require_once __DIR__ . '/../config/config.php';

$targetDbs = ['dafeir_server', 'dafeir_oms_sandbox'];
$vendorCode = 'gyomJw';
$vendorLabel = 'صندل ویانزا';
$results = [];

foreach ($targetDbs as $dbName) {
    $dbRes = [
        'database' => $dbName,
        'action' => 'none',
        'vendors' => [],
    ];

    try {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . $dbName . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        $checkStmt = $pdo->prepare('SELECT id FROM oms_vendors WHERE vendor_code = :vc LIMIT 1');
        $checkStmt->execute([':vc' => $vendorCode]);
        $existingId = $checkStmt->fetchColumn();

        if ($existingId !== false && (int)$existingId > 0) {
            $dbRes['action'] = 'already_exists (id=' . (int)$existingId . ')';
        } elseif ($existingId !== false && (int)$existingId === 0) {
            $nextId = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM oms_vendors')->fetchColumn();
            $updStmt = $pdo->prepare('UPDATE oms_vendors SET id = :nid WHERE vendor_code = :vc AND id = 0');
            $updStmt->execute([':nid' => $nextId, ':vc' => $vendorCode]);
            $dbRes['action'] = 'fixed_id_0_to_' . $nextId;
        } else {
            $nextId = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM oms_vendors')->fetchColumn();
            $insertStmt = $pdo->prepare(
                'INSERT INTO oms_vendors (id, vendor_code, label, is_primary, is_active)
                 VALUES (:id, :vc, :lbl, 0, 1)'
            );
            $insertStmt->execute([
                ':id' => $nextId,
                ':vc' => $vendorCode,
                ':lbl' => $vendorLabel,
            ]);
            $dbRes['action'] = 'inserted (id=' . $nextId . ')';
        }

        $dbRes['vendors'] = $pdo->query(
            'SELECT id, vendor_code, label, is_primary, is_active FROM oms_vendors ORDER BY id ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $dbRes['action'] = 'error';
        $dbRes['error'] = $e->getMessage();
    }

    $results[] = $dbRes;
}

if (PHP_SAPI === 'cli') {
    foreach ($results as $r) {
        echo "=== {$r['database']} ({$r['action']}) ===\n";
        if (!empty($r['error'])) {
            echo "ERROR: {$r['error']}\n";
            continue;
        }
        foreach ($r['vendors'] as $v) {
            echo json_encode($v, JSON_UNESCAPED_UNICODE) . "\n";
        }
    }
} else {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => true, 'results' => $results], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
}
